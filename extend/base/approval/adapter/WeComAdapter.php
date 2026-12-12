<?php

namespace base\approval\adapter;

use base\approval\CallbackCrypto;

/**
 * 企业微信（审批应用）适配器
 *
 * 覆盖的能力（每条都按官方文档核对过，文档路径写在方法注释里）：
 *   ① 发起审批申请   POST /cgi-bin/oa/applyevent          （返回 sp_no 审批单号）
 *   ② 查申请详情     POST /cgi-bin/oa/getapprovaldetail   （{sp_no} → info.sp_status / apply_data / process_list）
 *   ③ 批量取单号     POST /cgi-bin/oa/getapprovalinfo     （轮询兜底；时间窗 ≤31 天、size ≤100）
 *   ④ 撤回           企业微信**没有**撤回接口 → 明确报错（不静默假装成功）
 *   ⑤ 回调事件       sys_approval_change（自建应用走 XML + msg_signature + EncodingAESKey）
 *
 * 五条实机差异（写在这里免后人重踩）：
 *   1. **表单靠"控件 id"填，不靠控件名**：`apply_data.contents[].id` 必须是模板里的控件 id（形如
 *      `Text-1688000000000`），且每个控件的 value 形状截然不同（text / new_number / new_money /
 *      date.s_timestamp / selector.options[].key …）。控件 id 与选项 key **只能**用
 *      `/cgi-bin/oa/gettemplatedetail` 现查（对接中心接口 `wecom_approval_template`），不能凭名字猜。
 *   2. **令牌在 URL 查询串**（`?access_token=`），不是 Authorization 头 —— 由对接中心认证方式注入，
 *      本适配器不碰令牌。
 *   3. **批准人模式二选一**：`use_template_approver=1` 走管理后台配置的流程（该流程里不能有
 *      "申请人自选"节点）；`=0` 时才由接口传 `process.node_list`。
 *   4. **状态有三套编号**：申请单 `sp_status`(1/2/3/4/6/7/10)、审批节点 `sp_record.sp_status`、
 *      新流程 `process_list.sp_yj` —— 只有第一套是"这张单的结果"，另两套是节点状态，勿混用。
 *   5. **撤回无接口**：官方 API 清单里没有撤销/撤回，只能在客户端由申请人操作。
 *
 * 交付红线：本类在 extend/base/（交付物），不得引用 app\sys\* / app\api\*（R5）。
 */
class WeComAdapter implements AdapterInterface
{
    /** 本适配器对应的驱动标识（与 cd_approval_connection.driver 的取值一致） */
    public const DRIVER = 'wecom';

    /**
     * 申请单状态 `info.sp_status` → 本系统口径（0 审批中 / 2 通过 / 3 驳回 / 4 撤销）
     *
     * 6=通过后撤销、7=已删除 都归到「撤销」：对业务来说都是"这张单不再有效"；
     * 10=已支付 属于通过之后的后续态，仍是有效单据，归「通过」。
     */
    protected const STATUS_MAP = [
        1  => 0,
        2  => 2,
        3  => 3,
        4  => 4,
        6  => 4,
        7  => 4,
        10 => 2,
    ];

    /** 控件 id 前缀 → 官方 control 名（企业微信的 id 一律以控件类型开头，可安全反推） */
    protected const CONTROL_PREFIX = [
        'text' => 'Text', 'textarea' => 'Textarea', 'number' => 'Number', 'money' => 'Money',
        'date' => 'Date', 'selector' => 'Selector', 'contact' => 'Contact', 'tips' => 'Tips',
        'file' => 'File', 'table' => 'Table', 'location' => 'Location',
        'relatedapproval' => 'RelatedApproval', 'formula' => 'Formula', 'daterange' => 'DateRange',
        'vacation' => 'Vacation', 'attendance' => 'Attendance', 'punchcorrection' => 'PunchCorrection',
        'bankaccount' => 'BankAccount',
    ];

    /** 连接配置（connect() 注入） */
    protected array $cfg = [];

    /**
     * 注入连接配置
     *
     * fail-closed：发起/查详情两个接口 code 是最小必需项，缺了当场报错，
     * 而不是等用户点"提交审批"时才 500。
     */
    public function connect(array $cfg): void
    {
        $this->cfg = $cfg;

        foreach (['submit_endpoint_id' => '发起审批接口', 'detail_endpoint_id' => '查详情接口'] as $key => $label) {
            if (trim((string) ($cfg[$key] ?? '')) === '') {
                throw new \RuntimeException("企业微信连接未配置「{$label}」（{$key}）");
            }
        }
    }

    /** {@inheritdoc} */
    public function supported(): string
    {
        return self::DRIVER;
    }

    /**
     * 连通性自检：只验证"能换到 access_token"这一件事
     *
     * 为什么这一点就够：令牌由对接中心的认证方式换取（corpid + corpsecret），
     * 拿到令牌说明**企业 ID / 应用 Secret / 网络 / CA 证书**四条全通；
     * 审批业务接口是否可用还取决于客户在「审批 → API → 可调用接口的应用」里授权（错误码 301055），
     * 那是权限配置问题，不该混进"连通性"判定里（否则永远显示连不上）。
     */
    public function test(): array
    {
        $endpointId = (string) ($this->cfg['detail_endpoint_id'] ?? '');
        try {
            $token = self::fetchToken($endpointId);
            if ($token === '') {
                return ['ok' => false, 'msg' => '换取 access_token 失败：返回为空'];
            }
            return ['ok' => true, 'msg' => '连通正常，access_token 已获取（掩码 ' . self::maskToken($token) . '）'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'msg' => '连通失败：' . $e->getMessage()];
        }
    }

    /**
     * 发起审批申请（/cgi-bin/oa/applyevent）
     *
     * @param string $processCode 审批模板 id（cd_approval_flow.ext_process_code）
     * @param string $originator  申请人的企业微信 userid（须在应用可见范围内）
     * @param array  $formValues  表单值：键 = **模板控件 id**（如 `Text-1688000000000`），值 = 业务值；
     *                            也可直接给 `['contents' => [...]]` 完整结构（调用方自行拼装）
     * @param array  $opts        `approvers`（给了即 use_template_approver=0 并组 node_list）、
     *                            `apv_rel`（1会签/2或签/3依次，默认 2）、`summary`（摘要行字符串数组）、
     *                            `choose_department`（提单部门 id）
     */
    public function submit(string $processCode, string $originator, array $formValues, array $opts = []): string
    {
        if (trim($processCode) === '') {
            throw new \RuntimeException('审批模板 id（template_id）为空');
        }
        if (trim($originator) === '') {
            throw new \RuntimeException('申请人在企业微信的 userid 为空（请检查审批用户映射）');
        }

        $body = [
            'creator_userid' => $originator,
            'template_id'    => $processCode,
            'apply_data'     => ['contents' => $this->buildContents($formValues)],
            'summary_list'   => $this->buildSummary($formValues, $opts, $processCode),
        ];

        // 审批人模式：默认 1（走管理后台流程，支持条件审批）；传了 approvers 才由接口指定
        $approvers = $opts['approvers'] ?? [];
        if (is_array($approvers) && $approvers !== []) {
            $body['use_template_approver'] = 0;
            $body['process'] = [
                'node_list' => [[
                    'type'    => 1,
                    'apv_rel' => (int) ($opts['apv_rel'] ?? 2),   // 2=或签（不指定时最不容易卡单）
                    'userid'  => array_values(array_map('strval', $approvers)),
                ]],
            ];
        } else {
            $body['use_template_approver'] = 1;
        }

        $deptId = trim((string) ($opts['choose_department'] ?? $opts['dept_id'] ?? ''));
        if ($deptId !== '') {
            $body['choose_department'] = (int) $deptId;
        }

        $resp = $this->call('submit_endpoint_id', [], $body);

        // 成功体是 {"errcode":0,"errmsg":"ok","sp_no":"202001010001"}；没有 sp_no 就无法跟踪
        $spNo = trim((string) ($resp['sp_no'] ?? ''));
        if ($spNo === '') {
            throw new \RuntimeException('企业微信未返回审批单号（sp_no），无法后续跟踪');
        }

        return $spNo;
    }

    /**
     * 查询审批申请详情并归一化（/cgi-bin/oa/getapprovaldetail）
     *
     * 归一化：sp_status → 本系统口径；apply_data.contents → 「控件名 => 值」；
     * process_list/sub_node_list（新版）优先、sp_record.details（旧版）兜底 → 审批记录。
     */
    public function query(string $extInstanceId): array
    {
        if (trim($extInstanceId) === '') {
            throw new \RuntimeException('审批单号（sp_no）为空');
        }

        $resp = $this->call('detail_endpoint_id', [], ['sp_no' => $extInstanceId]);
        $info = is_array($resp['info'] ?? null) ? $resp['info'] : [];

        $statusRaw = (int) ($info['sp_status'] ?? 0);
        $mapped    = self::STATUS_MAP[$statusRaw] ?? 0;
        $records   = $this->flattenRecords($info);

        // 完成时间：终态时取审批记录里最晚的操作时间（企业微信不直接给 finish_time）
        $finishAt = 0;
        if (in_array($mapped, [2, 3, 4], true)) {
            foreach ($records as $r) {
                $finishAt = max($finishAt, (int) ($r['time'] ?? 0));
            }
        }

        return [
            'status'      => $mapped,
            'result'      => (string) $statusRaw,       // 原始 sp_status，仅留痕
            'title'       => (string) ($info['sp_name'] ?? ''),
            'form'        => $this->flattenApplyData($info['apply_data']['contents'] ?? []),
            'records'     => $records,
            'finish_time' => $finishAt,
            'ext_no'      => $extInstanceId,
            'raw'         => $resp,
        ];
    }

    /**
     * 批量取审批单号（/cgi-bin/oa/getapprovalinfo）
     *
     * 官方硬限制：`endtime > starttime` 且**跨度不超过 31 天**；`size` 上限 100。
     * 超了不会自动帮你缩，直接回 301112「请缩小查询时间范围重试」——故这里主动钳制。
     */
    public function listIds(int $startTime, int $endTime, int $max = 20): array
    {
        $endpointId = trim((string) ($this->cfg['list_endpoint_id'] ?? ''));
        if ($endpointId === '') {
            // 未配列表接口不算错误：轮询兜底是可选能力
            return [];
        }

        $processCode = trim((string) ($this->cfg['process_code'] ?? ''));
        if ($processCode === '') {
            throw new \RuntimeException('未指定审批模板 id（process_code），无法按模板拉取单号');
        }

        // 时间窗钳制到 31 天（官方上限）
        $endTime   = $endTime > 0 ? $endTime : time();
        $startTime = $startTime > 0 ? $startTime : $endTime - 86400;
        if ($startTime >= $endTime) {
            $startTime = $endTime - 60;
        }
        $startTime = max($startTime, $endTime - 31 * 86400);

        $body = [
            'starttime'  => $startTime,
            'endtime'    => $endTime,
            'new_cursor' => '',                       // 旧字段 cursor 已废弃
            'size'       => max(1, min(100, $max)),
            'filters'    => [['key' => 'template_id', 'value' => $processCode]],
        ];

        $resp = $this->call('list_endpoint_id', [], $body);
        $list = $resp['sp_no_list'] ?? [];

        return is_array($list) ? array_values(array_filter(array_map('strval', $list))) : [];
    }

    /**
     * 撤回审批：**企业微信没有这个接口**
     *
     * 官方「审批」API 清单里只有 提交 / 详情 / 单号列表 / 模板详情 / 状态回调，没有撤销。
     * 按契约"不支持就抛"，由界面回 `status=01` 提示用户去企业微信客户端撤回 ——
     * **绝不静默假装成功**（那会让本地显示已撤销、而外部流程还在审批人手里）。
     */
    public function withdraw(string $processCode, string $extInstanceId, string $operatorUserId, string $remark = ''): void
    {
        throw new \RuntimeException(
            '企业微信未提供审批撤销接口（官方 API 无此能力）：请在「企业微信 → 审批」里由申请人在客户端撤回，'
            . '本系统会在下一次同步/回调时把状态更新为「已撤销」'
        );
    }

    /**
     * 解析审批回调（自建应用：XML + msg_signature + EncodingAESKey）
     *
     * 协议要点（官方「审批申请状态变化回调通知」+「接收消息」通用加密）：
     *   · 请求头/查询串带 `msg_signature` / `timestamp` / `nonce`（旧参数名 `signature` 也兼容）；
     *   · 体是 XML：`<xml><ToUserName/><AgentID/><Encrypt>密文</Encrypt></xml>`（第三方应用为 JSON，本题一并兼容）；
     *   · 验签 = sha1( token/timestamp/nonce/encrypt 字典序排序后拼接 )；
     *   · 解密 = AES-256-CBC（key = base64_decode(43 位 EncodingAESKey + '=')），
     *     明文结构 = random(16B) + msg_len(4B,网络字节序) + msg + CorpId。
     *
     * 失败一律返回 ok=false（由调用方落 `invalid_callback` 事件），**不回显细节给外部**。
     */
    public function parseCallback(array $query, string $body): array
    {
        $token  = trim((string) ($this->cfg['callback_token'] ?? ''));
        $aesKey = trim((string) ($this->cfg['callback_aes_key'] ?? ''));
        $corpId = trim((string) ($this->cfg['corp_id'] ?? ''));

        if ($token === '' || $aesKey === '') {
            return $this->fail('连接未配置回调 Token / EncodingAESKey，无法验签解密');
        }

        // ① 取出密文：XML 优先，其次 JSON
        $encrypt = $this->extractEncrypt($body);
        if ($encrypt === '') {
            return $this->fail('回调体缺少 Encrypt 字段');
        }

        // ② 验签（企业微信用 msg_signature；兼容 signature 写法）
        $timestamp = (string) ($query['timestamp'] ?? '');
        $nonce     = (string) ($query['nonce'] ?? '');
        $signature = (string) ($query['msg_signature'] ?? $query['signature'] ?? '');
        if (!CallbackCrypto::verifySignature($token, $timestamp, $nonce, $encrypt, $signature)) {
            return $this->fail('回调签名校验失败');
        }

        // ③ 解密（EncodingAESKey 的 43 位补位与 AES-256-CBC 由 CallbackCrypto 统一处理）
        try {
            $plain = CallbackCrypto::decrypt($encrypt, $aesKey, $corpId);
        } catch (\Throwable $e) {
            return $this->fail('回调解密失败：' . $e->getMessage());
        }

        $event = $this->parseXmlOrJson($plain);
        if ($event === []) {
            return $this->fail('回调明文不是合法 XML/JSON');
        }

        // ④ 归一化：审批单号 + 状态
        //    审批回调（Event=sys_approval_change）关键字段：SpNo / SpStatus / CreateTime
        //    SpStatus 与「获取审批申请详情」的 info.sp_status 同一套编号（1/2/3/4/6/7/10）
        $eventType = (string) ($event['Event'] ?? $event['event'] ?? '');
        $msgType   = (string) ($event['MsgType'] ?? '');
        $spNo      = (string) ($event['SpNo'] ?? $event['sp_no'] ?? '');
        $statusRaw = (int) ($event['SpStatus'] ?? $event['sp_status'] ?? 0);
        $status    = self::STATUS_MAP[$statusRaw] ?? 0;
        $eventTime = (int) ($event['CreateTime'] ?? 0);
        $userId    = (string) ($event['FromUserName'] ?? '');

        // 幂等键：企业微信回调**不给事件 id**，用「单号 + 原始状态 + 时间」组合（同一事件重推同键）
        $idemKey = 'wecom:' . ($spNo !== '' ? $spNo : md5($plain)) . ':' . $statusRaw . ':' . $eventTime;

        return [
            'ok'              => true,
            'ok_msg'          => '',
            'event_type'      => $eventType !== '' ? $eventType : $msgType,
            'ext_instance_id' => $spNo,
            'status'          => $status,
            'event_id'        => '',
            'idem_key'        => $idemKey,
            'idem_ttl'        => 604800,
            'event_time'      => $eventTime,
            'user_id'         => $userId,
            'raw'             => $event,
        ];
    }

    /**
     * 回调应答体
     *
     * 企业微信自建应用的「接收消息」回调只要求 HTTP 200 + 空串或 `success`（明文，不加密）——
     * 与钉钉"回加密的 success"完全不同，别照抄钉钉那段。
     */
    public function callbackAck(): array
    {
        return ['content_type' => 'text/plain', 'body' => 'success'];
    }

    /**
     * 「接收消息服务器配置」的 URL 校验（带 echostr 的那次 GET）
     *
     * 企业微信保存回调地址时会先发一次请求：`?msg_signature=..&timestamp=..&nonce=..&echostr=..`，
     * 要求把 echostr **解密后的明文**原样回给它（HTTP 200 + text/plain），否则保存不成功。
     * 校验口径与事件回调完全一致（先验签、再解密），失败抛异常由控制器回 400。
     */
    public function verifyUrl(array $query): string
    {
        $token  = trim((string) ($this->cfg['callback_token'] ?? ''));
        $aesKey = trim((string) ($this->cfg['callback_aes_key'] ?? ''));
        $corpId = trim((string) ($this->cfg['corp_id'] ?? ''));

        if ($token === '' || $aesKey === '') {
            throw new \RuntimeException('连接未配置回调 Token / EncodingAESKey，无法完成 URL 校验');
        }

        $encrypt   = trim((string) ($query['echostr'] ?? ''));
        $timestamp = (string) ($query['timestamp'] ?? '');
        $nonce     = (string) ($query['nonce'] ?? '');
        $signature = (string) ($query['msg_signature'] ?? $query['signature'] ?? '');
        if ($encrypt === '') {
            throw new \RuntimeException('缺少 echostr');
        }
        if (!CallbackCrypto::verifySignature($token, $timestamp, $nonce, $encrypt, $signature)) {
            throw new \RuntimeException('URL 校验签名不通过');
        }

        return CallbackCrypto::decrypt($encrypt, $aesKey, $corpId);
    }

    // ────────────────────────── 内部实现 ──────────────────────────

    /**
     * 统一 HTTP 出口：走对接中心内核（连接/认证/限速/闸门/流水都在那层）
     *
     * 这里仍显式判 `errcode`：内核只按接口行的 `response_schema` 判定，
     * 万一某条接口漏配了 response_schema.error，错误体就会被当成成功（301055 之类）。
     * 双保险的成本极低，收益是"失败一定有异常"。
     *
     * @param string $cfgKey 连接配置里接口 code 的键名
     * @param array  $params URL 参数（本适配器的企业微信接口都用不到 {pk}）
     * @param array  $body   请求体（企业微信审批接口一律 POST + JSON 体）
     */
    protected function call(string $cfgKey, array $params, array $body): array
    {
        $endpointId = trim((string) ($this->cfg[$cfgKey] ?? ''));
        if ($endpointId === '') {
            throw new \RuntimeException("企业微信连接未配置接口（{$cfgKey}）");
        }

        $resp = \base\interop\Interop::api(self::resolveCode($endpointId))->call($params, $body === [] ? null : $body);

        $errcode = $resp['errcode'] ?? null;
        if ($errcode !== null && (string) $errcode !== '0') {
            throw new \RuntimeException(
                '企业微信接口返回错误（errcode=' . (string) $errcode . '）：'
                . (string) ($resp['errmsg'] ?? '未知错误') . self::hintOf((string) $errcode)
            );
        }

        return $resp;
    }

    /**
     * 常见错误码的人话补充（只在异常消息里追加，不改判定）
     *
     * 301055 是接企业微信审批**最常见的拦路虎**：应用没被加进「审批 → API → 可调用接口的应用」。
     * 光看 errcode 没人能推出该怎么配，故直接把处置写进报错里。
     */
    protected static function hintOf(string $errcode): string
    {
        return match ($errcode) {
            '301055' => '（该应用没有审批 API 权限：到「企业微信管理后台 → 应用管理 → 审批 → API → 可调用接口的应用」把本应用加进去）',
            '301025' => '（参数错误：多为 template_id 非法，或该应用尚未获得审批 API 权限）',
            '301056' => '（审批应用已停用，请在企业微信后台启用）',
            '42001'  => '（access_token 已过期，请到对接中心 state 清空后重试）',
            '40013'  => '（CorpID 不合法，检查对接中心凭据的 corp_id）',
            '40001'  => '（Secret 不合法，检查对接中心凭据的 corp_secret）',
            default  => '',
        };
    }

    /**
     * 把「连接里存的接口引用」解析成对接中心的接口 code
     *
     * 兼容存量两形态：已是 code → 原样；旧端点 ULID → 按 remark 迁移标记反查。
     * 都找不到即抛（fail-closed，绝不静默调错接口）。
     */
    protected static function resolveCode(string $ref): string
    {
        $ref = trim($ref);
        if ($ref === '') {
            throw new \RuntimeException('接口引用为空');
        }
        if (\data\model\InteropApi::whereNull('delete_time')->where('code', $ref)->find()) {
            return $ref;
        }
        $hit = \data\model\InteropApi::whereNull('delete_time')->whereLike('remark', '%' . $ref . '%')->find();
        if ($hit) {
            return (string) $hit['code'];
        }
        throw new \RuntimeException(
            "接口「{$ref}」在对接中心找不到：请在「对接中心 → 外部接口」确认，"
            . '并把审批连接的接口配置改为该接口的 code'
        );
    }

    /**
     * 取 access_token：复用对接中心的认证方式（令牌三级链、提前刷新都在那层）
     *
     * 只取令牌、不发业务请求 —— 企业微信取令牌本身不消耗审批配额，是最廉价的连通判据。
     */
    protected static function fetchToken(string $ref): string
    {
        $code   = self::resolveCode($ref);
        $apiRow = \data\model\InteropApi::whereNull('delete_time')->where('code', $code)->find();
        if (!$apiRow) {
            throw new \RuntimeException("接口「{$code}」不存在");
        }
        $authRow = \data\model\InteropAuth::whereNull('delete_time')
            ->where('id', (string) $apiRow['auth_id'])->find();
        if (!$authRow) {
            throw new \RuntimeException("接口「{$code}」未配置认证方式，无法换取令牌");
        }
        $connRow  = \data\model\InteropConnection::whereNull('delete_time')
            ->where('id', (string) $authRow['connection_id'])->find();
        $strategy = \base\interop\Auth\AuthFactory::make(
            $authRow->toArray(),
            $connRow ? $connRow->toArray() : []
        );
        if (!method_exists($strategy, 'token')) {
            throw new \RuntimeException('该认证方式是无状态注入类，不支持换取令牌');
        }
        return (string) $strategy->token(true);
    }

    /** 令牌掩码（不泄露明文） */
    protected static function maskToken(string $token): string
    {
        $len = strlen($token);
        return $len <= 12
            ? str_repeat('*', $len)
            : substr($token, 0, 4) . str_repeat('*', 6) . substr($token, -4);
    }

    /**
     * 组装 apply_data.contents
     *
     * 入参三形态：
     *   ① `['contents' => [...]]`            —— 调用方已拼好完整结构，原样使用
     *   ② `['Text-1688…' => '值', ...]`       —— 键是**控件 id**，按 id 前缀推断控件类型后按官方形状编码
     *   ③ `['控件名' => 值]`                 —— 企业微信没有"按名字填"的口径，直接 fail-closed 报错
     *                                           并提示去 `wecom_approval_template` 接口取控件 id
     */
    protected function buildContents(array $formValues): array
    {
        if (isset($formValues['contents']) && is_array($formValues['contents'])) {
            return array_values($formValues['contents']);
        }

        $contents = [];
        foreach ($formValues as $key => $val) {
            $id = trim((string) $key);
            if ($id === '') {
                continue;
            }

            $control = $this->controlOf($id, $val);
            if ($control === '') {
                throw new \RuntimeException(
                    "无法识别控件「{$id}」：企业微信要求 apply_data 的键是**控件 id**（形如 Text-1688000000000）。"
                    . '请先用对接中心接口 wecom_approval_template（GET 模板详情）取得控件 id，再把审批流程的 form_map 键改成它'
                );
            }

            // Tips / Formula 由后台自动填充，不需要赋值
            if (in_array($control, ['Tips', 'Formula'], true)) {
                continue;
            }

            $contents[] = [
                'control' => $control,
                'id'      => $id,
                'value'   => $this->encodeValue($control, $val, $id),
            ];
        }

        if ($contents === []) {
            throw new \RuntimeException('审批表单内容为空：企业微信要求至少提交模板里的必填控件值');
        }

        return $contents;
    }

    /**
     * 判定控件类型：调用方显式给 `control` 优先，否则按 id 前缀推断
     */
    protected function controlOf(string $id, mixed $val): string
    {
        if (is_array($val) && isset($val['control']) && is_string($val['control'])) {
            return (string) $val['control'];
        }
        $pos = strpos($id, '-');
        if ($pos === false || $pos === 0) {
            return '';   // 不含 '-' → 不是控件 id（多半是人填的控件名）
        }
        $prefix = strtolower(substr($id, 0, $pos));
        return self::CONTROL_PREFIX[$prefix] ?? '';
    }

    /**
     * 按控件类型编码 value（形状严格照官方附录，写错会被判"必填项没有值"）
     *
     * 调用方已给正确形状（数组且含该控件的键）时原样透传 —— 明细表、假勤、附件这类复杂结构
     * 交给业务侧自己拼，强转反而会丢字段。
     */
    protected function encodeValue(string $control, mixed $val, string $id): array
    {
        if (is_array($val)) {
            $passthrough = [
                'Text' => 'text', 'Textarea' => 'text', 'Number' => 'new_number', 'Money' => 'new_money',
                'Date' => 'date', 'Selector' => 'selector', 'Contact' => 'members',
                'File' => 'files', 'Table' => 'children', 'Location' => 'location',
                'RelatedApproval' => 'related_approval', 'DateRange' => 'date_range',
                'Vacation' => 'vacation', 'Attendance' => 'attendance', 'BankAccount' => 'bank_account',
            ];
            foreach ([$passthrough[$control] ?? '', 'control', 'id'] as $k) {
                if ($k !== '' && array_key_exists($k, $val)) {
                    unset($val['control'], $val['id']);
                    return $val;
                }
            }
        }

        switch ($control) {
            case 'Text':
            case 'Textarea':
                // Text 控件内容不支持换行符（官方原文），这里顺手规整
                return ['text' => $control === 'Text'
                    ? str_replace(["\r\n", "\r", "\n"], ' ', (string) $val)
                    : (string) $val];

            case 'Number':
                return ['new_number' => (string) $val];

            case 'Money':
                return ['new_money' => (string) $val];

            case 'Date':
                // s_timestamp 必须是**字符串**；type 与模板控件属性一致（day/hour）
                return ['date' => ['type' => 'day', 's_timestamp' => (string) $val]];

            case 'Selector':
                $keys = is_array($val) ? array_values($val) : [$val];
                $opts = [];
                foreach ($keys as $k) {
                    $k = is_scalar($k) ? trim((string) $k) : '';
                    if ($k !== '') {
                        $opts[] = ['key' => $k];
                    }
                }
                return ['selector' => ['type' => count($opts) > 1 ? 'multi' : 'single', 'options' => $opts]];

            case 'Contact':
                $members = [];
                foreach ((array) $val as $one) {
                    $uid = is_array($one) ? (string) ($one['userid'] ?? '') : (string) $one;
                    if ($uid !== '') {
                        $members[] = ['userid' => $uid];
                    }
                }
                return ['members' => $members];

            default:
                // 其余控件（Table/File/Location/假勤…）必须由调用方给完整结构
                throw new \RuntimeException(
                    "控件「{$id}」（{$control}）需要完整结构：请直接给该控件对应键的数组，例如 Table 给 ['children'=>[...]]"
                );
        }
    }

    /**
     * 摘要行：显示在审批通知卡片与列表里（官方上限 3 行、每行 ≤20 字）
     *
     * 优先用调用方给的 `opts.summary`；否则用表单前两个值兜底（让人一眼看出是哪张单）。
     */
    protected function buildSummary(array $formValues, array $opts, string $processCode): array
    {
        $lines = [];
        foreach ((array) ($opts['summary'] ?? []) as $one) {
            $one = trim((string) $one);
            if ($one !== '') {
                $lines[] = mb_substr($one, 0, 20);
            }
        }

        if ($lines === []) {
            foreach ($formValues as $k => $v) {
                if ($k === 'contents' || !is_scalar($v)) {
                    continue;
                }
                $v = trim((string) $v);
                if ($v !== '') {
                    $lines[] = mb_substr($v, 0, 20);
                }
                if (count($lines) >= 2) {
                    break;
                }
            }
        }
        if ($lines === []) {
            $lines[] = mb_substr('审批申请 ' . $processCode, 0, 20);
        }

        $out = [];
        foreach (array_slice($lines, 0, 3) as $one) {
            // lang 必须是 zh_CN（下划线），写成 zh-CN 会被判参数错误
            $out[] = ['summary_info' => [['text' => $one, 'lang' => 'zh_CN']]];
        }
        return $out;
    }

    /**
     * apply_data.contents → 「控件名 => 值」（快照页展示用）
     *
     * 控件名取 title 里的中文项（多语言时优先 zh_CN），取不到退回控件 id。
     */
    protected function flattenApplyData(mixed $contents): array
    {
        if (!is_array($contents)) {
            return [];
        }
        $out = [];
        foreach ($contents as $c) {
            if (!is_array($c)) {
                continue;
            }
            $name = $this->titleText($c['title'] ?? []);
            if ($name === '') {
                $name = (string) ($c['id'] ?? '');
            }
            if ($name === '') {
                continue;
            }
            $out[$name] = $this->plainValue($c['value'] ?? null);
        }
        return $out;
    }

    /**
     * 控件值 → 标量/数组（各类控件的 value 形状见官方附录，这里只做"能读"的归一）
     */
    protected function plainValue(mixed $val): mixed
    {
        if (!is_array($val)) {
            return $val === null ? '' : (string) $val;
        }
        // 常见扁平键直接取值
        foreach (['text', 'new_number', 'new_money'] as $k) {
            if (array_key_exists($k, $val)) {
                return (string) $val[$k];
            }
        }
        if (isset($val['date']['s_timestamp'])) {
            return (string) $val['date']['s_timestamp'];
        }
        if (isset($val['selector']['options']) && is_array($val['selector']['options'])) {
            $texts = [];
            foreach ($val['selector']['options'] as $o) {
                $t = $this->titleText($o['value'] ?? []);
                $texts[] = $t !== '' ? $t : (string) ($o['key'] ?? '');
            }
            return implode('、', $texts);
        }
        if (isset($val['members']) && is_array($val['members'])) {
            $names = [];
            foreach ($val['members'] as $m) {
                $names[] = (string) ($m['name'] ?? $m['userid'] ?? '');
            }
            return implode('、', array_filter($names));
        }
        if (isset($val['files']) && is_array($val['files'])) {
            return count($val['files']) . ' 个附件';
        }
        return $val;
    }

    /**
     * 审批记录：process_list（新版，支持办理人/转交）优先，sp_record（旧版）兜底
     *
     * 只取"审批人/办理人节点"（node_type 1、3），抄送节点（2）不是审批动作。
     */
    protected function flattenRecords(array $info): array
    {
        $out = [];

        $nodes = $info['process_list']['node_list'] ?? [];
        if (is_array($nodes) && $nodes !== []) {
            foreach ($nodes as $node) {
                $type = (int) ($node['node_type'] ?? 0);
                if (!in_array($type, [1, 3], true)) {
                    continue;
                }
                foreach ((array) ($node['sub_node_list'] ?? []) as $sub) {
                    $out[] = [
                        'user'   => (string) ($sub['userid'] ?? ''),
                        'name'   => '',
                        'type'   => $type === 3 ? 'handler' : 'approver',
                        'result' => $this->resultText((int) ($sub['sp_yj'] ?? 0)),
                        'remark' => (string) ($sub['speech'] ?? ''),
                        'time'   => (int) ($sub['sptime'] ?? 0),
                    ];
                }
            }
        }

        if ($out !== []) {
            return $out;
        }

        // 旧字段 sp_record：sp_record[] -> details[]（一个节点多个审批人）
        foreach ((array) ($info['sp_record'] ?? []) as $rec) {
            foreach ((array) ($rec['details'] ?? []) as $d) {
                $out[] = [
                    'user'   => (string) ($d['approver']['userid'] ?? ''),
                    'name'   => '',
                    'type'   => 'approver',
                    'result' => $this->resultText((int) ($d['sp_status'] ?? 0)),
                    'remark' => (string) ($d['speech'] ?? ''),
                    'time'   => (int) ($d['sptime'] ?? 0),
                ];
            }
        }

        return $out;
    }

    /** 节点/分支状态 → 文案（与引擎 statusText 口径保持一致的语感） */
    protected function resultText(int $code): string
    {
        return match ($code) {
            2, 13  => 'agree',
            3      => 'refuse',
            4      => 'transfer',
            11     => 'return',
            12     => 'add_sign',
            14     => 'handle',
            15     => 'hand_over',
            default => 'pending',
        };
    }

    /** 多语言数组取中文（取不到退第一个） */
    protected function titleText(mixed $arr): string
    {
        if (!is_array($arr)) {
            return is_scalar($arr) ? (string) $arr : '';
        }
        $fallback = '';
        foreach ($arr as $one) {
            if (!is_array($one)) {
                continue;
            }
            $text = (string) ($one['text'] ?? '');
            $lang = (string) ($one['lang'] ?? '');
            if ($text === '') {
                continue;
            }
            if ($lang === 'zh_CN' || $lang === 'zh-CN') {
                return $text;
            }
            if ($fallback === '') {
                $fallback = $text;
            }
        }
        return $fallback;
    }

    /** 从回调体取 Encrypt（自建应用 XML / 第三方 JSON 两形态都认） */
    protected function extractEncrypt(string $body): string
    {
        $body = trim($body);
        if ($body === '') {
            return '';
        }
        if (str_starts_with($body, '{')) {
            $j = json_decode($body, true);
            return is_array($j) ? trim((string) ($j['Encrypt'] ?? $j['encrypt'] ?? '')) : '';
        }
        $xml = $this->parseXmlOrJson($body);
        return trim((string) ($xml['Encrypt'] ?? $xml['encrypt'] ?? ''));
    }

    /**
     * XML/JSON 双解析（企业微信自建应用回调是 XML，第三方是 JSON）
     *
     * 用 simplexml 而非正则：企业微信的明文里带 CDATA 与中文审批意见，正则容易截断。
     */
    protected function parseXmlOrJson(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }
        if (str_starts_with($raw, '{')) {
            $j = json_decode($raw, true);
            return is_array($j) ? $j : [];
        }
        if (!str_starts_with($raw, '<')) {
            return [];
        }
        $prev = libxml_use_internal_errors(true);
        $xml  = simplexml_load_string($raw, 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_NOENT);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if ($xml === false) {
            return [];
        }
        $arr = json_decode((string) json_encode($xml), true);
        return is_array($arr) ? $arr : [];
    }

    /** 构造 parseCallback 的失败返回（结构统一，调用方只判 ok） */
    protected function fail(string $msg): array
    {
        return [
            'ok'              => false,
            'ok_msg'          => $msg,
            'event_type'      => '',
            'ext_instance_id' => '',
            'status'          => 0,
            'event_id'        => '',
            'idem_key'        => '',
            'idem_ttl'        => 0,
            'event_time'      => 0,
            'user_id'         => '',
            'raw'             => [],
        ];
    }
}