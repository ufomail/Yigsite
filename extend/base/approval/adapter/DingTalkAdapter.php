<?php

namespace base\approval\adapter;

// 2026-10-08 迁移：本类不再使用旧 HTTP 引擎（该引擎已于 2026-10-09 随旧「API接口管理」删除）——
// 出站统一走 `\base\interop\Interop::api($code)`（认证注入/限速/闸门/重试/流水都在内核那层）
use base\approval\CallbackCrypto;

/**
 * 钉钉（OA 审批）适配器
 *
 * 覆盖的能力（每条都对应钉钉开放平台一个接口，按官方文档核对过）：
 *   ① 发起审批实例   POST /v1.0/workflow/processInstances            （返回 instanceId）
 *   ② 查实例详情     GET  /v1.0/workflow/processInstances            （?processInstanceId=）
 *   ③ 批量实例 id    POST /v1.0/workflow/processes/instanceIds/query （轮询兜底，maxResults ≤ 20）
 *   ④ 回调事件       bpms_instance_change / bpms_task_change         （AES 解密 + SHA1 验签）
 *
 * 三条实机踩坑（写在这里免得后人重踩）：
 *   1. **字段名不一致**：发起返回 `instanceId`，而查询接口的入参叫 `processInstanceId` —— 同一个 id 两个名字；
 *   2. **令牌只能注入 header**：钉钉新版服务端 API 用 `x-acs-dingtalk-access-token`，而接口 path 的
 *      `{token}` 占位**只在 URL 里替换**（POST 接口不拼 URL），故必须靠认证方式的 `inject` 注入 header；
 *   3. **pcUrl/mobileUrl 在 `result.tasks[]` 里、是任务级 URL**，且官方**没给格式样例**（社区反馈"不能直接用"）
 *      —— 所以本系统不依赖它渲染审批内容（自建快照页），只在有值时作为"去钉钉里处理"的辅助入口。
 *
 * 交付红线：本类在 extend/base/（交付物），不得引用 app\sys\* / app\api\*（R5）。
 */
class DingTalkAdapter implements AdapterInterface
{
    /** 本适配器对应的驱动标识 */
    public const DRIVER = 'dingtalk';

    /** 钉钉审批实例状态 → 本系统状态口径（0 审批中 / 2 通过 / 3 驳回 / 4 撤销） */
    protected const STATUS_MAP = [
        'RUNNING'    => 0,
        'COMPLETED'  => 2,   // 完成时分 agree/refuse，由 result 再细分
        'TERMINATED' => 4,
    ];

    /** 连接配置（connect() 注入） */
    protected array $cfg = [];

    /** 表单控件类型默认值：钉钉要求 formComponentValues[].componentType 与模板控件一致 */
    protected string $defaultComponentType = 'TextField';

    /**
     * 注入连接配置
     *
     * fail-closed 校验：发起/查详情两个端点 id 是本适配器的最小必需项 —— 缺了它们无法工作，
     * 宁可现在报错，也不要等到用户点按钮时才 500。
     */
    public function connect(array $cfg): void
    {
        $this->cfg = $cfg;

        foreach (['submit_endpoint_id' => '发起审批端点', 'detail_endpoint_id' => '查详情端点'] as $key => $label) {
            if (trim((string) ($cfg[$key] ?? '')) === '') {
                throw new \RuntimeException("钉钉连接未配置「{$label}」（{$key}）");
            }
        }
    }

    /** {@inheritdoc} */
    public function supported(): string
    {
        return self::DRIVER;
    }

    /**
     * 连通性自检：只做"端点存在且启用 + 能取到 access_token"这一件事
     *
     * 取 token 成功即证明 appKey/appSecret 与授权接口链路都通 —— 这是最有价值的单点判据，
     * 且不消耗钉钉的业务接口配额（取 token 不在每月调用量限制内）。
     */
    public function test(): array
    {
        $endpointId = (string) ($this->cfg['detail_endpoint_id'] ?? '');
        try {
            $token = self::fetchToken($endpointId);   // 阶段 1c：改走对接中心的「认证方式」
            if ($token === '') {
                return ['ok' => false, 'msg' => '换取 access_token 失败：返回为空'];
            }
            return ['ok' => true, 'msg' => '连通正常，access_token 已获取（掩码 ' . self::maskToken($token) . '）'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'msg' => '连通失败：' . $e->getMessage()];
        }
    }

    /**
     * 发起审批实例
     *
     * 两种模式（与钉钉文档一致，**互斥**）：
     *   - 不传 approvers：复用钉钉后台配置的审批流程（支持或签/会签/条件审批），此时 deptId 必填；
     *   - 传 approvers：覆盖后台默认流程，但**失去审批模板的高级设置**（手写签名、表单操作权限等）。
     * 本实现默认走第一种（"流程由外部 OA 定制"正是本需求的出发点）。
     */
    public function submit(string $processCode, string $originator, array $formValues, array $opts = []): string
    {
        if (trim($processCode) === '') {
            throw new \RuntimeException('审批模板编码（processCode）为空');
        }
        if (trim($originator) === '') {
            throw new \RuntimeException('发起人在钉钉的 userId 为空（请检查审批用户映射）');
        }

        $body = [
            'processCode'          => $processCode,
            'originatorUserId'     => $originator,
            'formComponentValues'  => $this->buildFormComponents($formValues),
        ];

        // 部门：approvers 未传时钉钉必填；根部门填 -1
        $deptId = (string) ($opts['dept_id'] ?? '');
        if ($deptId !== '') {
            $body['deptId'] = (int) $deptId;
        }

        // 应用标识：多应用企业必须带，否则钉钉可能认不出用哪个微应用发起
        $agentId = trim((string) ($this->cfg['agent_id'] ?? ''));
        if ($agentId !== '') {
            $body['microappAgentId'] = (int) $agentId;
        }

        // 审批人：传了即覆盖后台流程（本实现默认不传，保留后台流程的或签/会签/条件分支能力）
        $approvers = $opts['approvers'] ?? [];
        if (is_array($approvers) && $approvers !== []) {
            $body['approvers'] = $this->normalizeApprovers($approvers);
        }

        // 回跳地址：钉钉侧点待办/卡片直接跳本系统详情页（OA 高级版专享，未开通会报 benefitStatusInvalid）
        $bizUrl = trim((string) ($opts['biz_url'] ?? ''));
        if ($bizUrl !== '') {
            $body['bizDetailPageUrl'] = $bizUrl;
        }

        $resp = $this->call('submit_endpoint_id', [], $body);

        // 发起接口返回体是 {"instanceId":"..."}，**不叫 processInstanceId**（查询时才叫那个名字）
        $instanceId = (string) ($resp['instanceId'] ?? '');
        if ($instanceId === '') {
            throw new \RuntimeException('钉钉未返回审批实例 id（instanceId），无法后续跟踪');
        }

        return $instanceId;
    }

    /**
     * 查询审批实例详情并归一化
     *
     * 归一化动作：把钉钉的 status/result 映射成本系统口径、把 operationRecords 拍平成审批记录、
     * 把 formComponentValues 拍平成键值对。**原始响应一并带回**（raw），排障时不用再猜。
     */
    public function query(string $extInstanceId): array
    {
        if (trim($extInstanceId) === '') {
            throw new \RuntimeException('审批实例 id 为空');
        }

        // 查询接口的入参名是 processInstanceId（与发起返回的 instanceId 不是同一个名字）
        $resp = $this->call('detail_endpoint_id', ['id' => $extInstanceId], null);

        $status   = (string) ($resp['status'] ?? '');
        $result   = strtolower((string) ($resp['result'] ?? ''));
        $mapped   = self::STATUS_MAP[$status] ?? 0;

        // 完成态要用 result 再细分：agree → 通过；refuse → 驳回
        if ($mapped === 2 && $result === 'refuse') {
            $mapped = 3;
        }

        $finishAt = $this->parseDingTime((string) ($resp['finishTime'] ?? ''));

        return [
            'status'      => $mapped,
            'result'      => $result,
            'title'       => (string) ($resp['title'] ?? ''),
            'form'        => $this->flattenForm($resp['formComponentValues'] ?? []),
            'records'     => $this->flattenRecords($resp['operationRecords'] ?? []),
            'finish_time' => $finishAt,
            'ext_no'      => $extInstanceId,   // 供快照留痕（快照页对外只显示业务信息，不显示它）
            // 任务级 URL：仅作"去钉钉里处理"的辅助入口（官方无格式样例，缺失不算异常）
            'task_urls'   => $this->collectTaskUrls($resp['tasks'] ?? []),
            'raw'         => $resp,
        ];
    }

    /**
     * 批量拉取审批实例 id（轮询兜底用）
     *
     * 钉钉硬限制（官方文档）：`maxResults ≤ 20`；时间窗 ≤ 120 天；总量 ≤ 10000。
     * 这里只钳制 maxResults（其余由调用方按低频对账的策略自然满足）。
     */
    public function listIds(int $startTime, int $endTime, int $max = 20): array
    {
        $endpointId = trim((string) ($this->cfg['list_endpoint_id'] ?? ''));
        if ($endpointId === '') {
            // 未配列表端点不算错误：轮询兜底是可选能力，缺失时静默返回空（调用方日志留痕即可）
            return [];
        }

        $processCode = trim((string) ($this->cfg['process_code'] ?? ''));
        if ($processCode === '') {
            throw new \RuntimeException('未指定审批模板编码（processCode），无法按模板拉取实例列表');
        }

        $body = [
            'processCode' => $processCode,
            'startTime'   => $startTime * 1000,   // 钉钉要毫秒
            'endTime'     => $endTime * 1000,
            'maxResults'  => max(1, min(20, $max)),
            'nextToken'   => 0,
        ];

        $resp = $this->callRaw($endpointId, [], $body);
        $list = $resp['result']['list'] ?? [];
        return is_array($list) ? array_values(array_filter(array_map('strval', $list))) : [];
    }

    /**
     * 解析回调事件（验签 + 解密 + 归一化）
     *
     * 事件口径（官方文档）：
     *   - `bpms_instance_change`：审批**实例**开始/结束/终止，`type` = start/finish/terminate，
     *     正常结束时 `result` = agree/refuse，终止时无 result；
     *   - 事件体里**没有表单值、没有审批意见**，要拿全量数据必须回调后再查一次详情（由调用方负责）。
     */
    public function parseCallback(array $query, string $body): array
    {
        $aesKey = trim((string) ($this->cfg['callback_aes_key'] ?? ''));
        $token  = trim((string) ($this->cfg['callback_token'] ?? ''));
        $corpId = trim((string) ($this->cfg['corp_id'] ?? ''));

        if ($aesKey === '' || $token === '') {
            return $this->fail('连接未配置回调 Token / AES 密钥，无法验签解密');
        }

        // ① 验签：sha1(字典序排序(token, timestamp, nonce, encrypt))，防伪造
        $timestamp = (string) ($query['timestamp'] ?? '');
        $nonce     = (string) ($query['nonce'] ?? '');
        $signature = (string) ($query['signature'] ?? '');
        $payload   = json_decode($body, true);
        $encrypt   = is_array($payload) ? (string) ($payload['encrypt'] ?? '') : '';
        if ($encrypt === '') {
            return $this->fail('回调体缺少 encrypt 字段');
        }
        if (!CallbackCrypto::verifySignature($token, $timestamp, $nonce, $encrypt, $signature)) {
            return $this->fail('回调签名校验失败');
        }

        // ② 解密：AES-256-CBC，明文结构 = random(16B) + msg_len(4B,网络字节序) + msg + CorpId
        //    钉钉的 aes_key 是「AES 密钥的 Base64 编码」，故解密前先 base64 解出 32 字节密钥
        try {
            $plain = CallbackCrypto::decrypt($encrypt, $aesKey, $corpId);
        } catch (\Throwable $e) {
            return $this->fail('回调解密失败：' . $e->getMessage());
        }

        $event = json_decode($plain, true);
        if (!is_array($event)) {
            return $this->fail('回调明文不是合法 JSON');
        }

        // ③ 归一化：事件类型 + 实例 id + 状态
        $eventType = (string) ($event['EventType'] ?? '');
        $type      = strtolower((string) ($event['type'] ?? ''));
        $status    = 0;
        if ($type === 'finish') {
            $status = strtolower((string) ($event['result'] ?? '')) === 'refuse' ? 3 : 2;
        } elseif ($type === 'terminate') {
            $status = 4;
        }

        $instanceId = (string) ($event['processInstanceId'] ?? '');
        $eventTime  = $this->parseMilliTime($event['EventTime'] ?? 0);

        // ④ 幂等键：厂商 eventId 优先，缺失时用「类型|实例|时间」组合（同批推送重复时同键）
        $vendorEventId = (string) ($event['eventId'] ?? '');
        $idemKey = $vendorEventId !== ''
            ? $eventType . ':' . $vendorEventId
            : $eventType . ':' . $instanceId . ':' . $type . ':' . (string) ($event['EventTime'] ?? '');

        return [
            'ok'              => true,
            'ok_msg'          => '',
            'event_type'      => $eventType,
            'ext_instance_id' => $instanceId,
            'status'          => $status,
            'event_id'        => $vendorEventId,
            'idem_key'        => $idemKey,
            'idem_ttl'        => 604800,   // 幂等键保留 7 天，足够覆盖厂商重试窗口
            'event_time'      => $eventTime,
            'user_id'         => (string) ($event['staffId'] ?? ''),
            'raw'             => $event,
        ];
    }

    /**
     * 撤回审批实例
     *
     * 钉钉接口：`POST /v1.0/workflow/processInstances/terminate`
     * 入参：`processInstanceId` + `originatorUserId`（**必须与发起人一致**，否则钉钉拒绝）
     * 前置：实例处于 `RUNNING`；已完成/已终止的单子撤回会报错（由本方法原样抛出原因）。
     *
     * 端点取 `detail_endpoint_id` 所在端点的**同厂配置**——但撤回是另一个 URL，
     * 故这里要求连接额外提供 `withdraw_endpoint_id`（未配则明确报错，不猜端点）。
     * 这样设计的原因：端点表里每个 URL 一行，撤回与查详情是不同的 URL，混用会打到查详情接口。
     */
    public function withdraw(string $processCode, string $extInstanceId, string $operatorUserId, string $remark = ''): void
    {
        if (trim($extInstanceId) === '') {
            throw new \RuntimeException('审批实例 id 为空，无法撤回');
        }
        if (trim($operatorUserId) === '') {
            throw new \RuntimeException('撤回需要操作人的钉钉 userId（一般须为发起人本人）');
        }

        $endpointId = trim((string) ($this->cfg['withdraw_endpoint_id'] ?? ''));
        if ($endpointId === '') {
            throw new \RuntimeException('连接未配置「撤回审批端点」（withdraw_endpoint_id），无法从系统内撤回；请到钉钉客户端撤回，或补配该端点');
        }

        $body = [
            'processInstanceId' => $extInstanceId,
            'originatorUserId'  => $operatorUserId,
            // 钉钉该接口要求传 processCode（部分版本），一并带上；remark 作为撤回说明
            'processCode'       => $processCode,
        ];
        if (trim($remark) !== '') {
            $body['remark'] = $remark;
        }

        // 无返回内容（HTTP 200 即成功）；失败会带 code/message，由 callRaw 收口成异常
        $this->callRaw($endpointId, [], $body);
    }

    /**
     * 回调应答体
     *
     * 钉钉要求：HTTP 200 + JSON，且 `encrypt` 字段是**把字符串 success 加密后**的密文，
     * 同时带 msg_signature / timeStamp / nonce。回错格式钉钉会判为"失败的回调信息"并重推。
     */
    public function callbackAck(): array
    {
        $aesKey = trim((string) ($this->cfg['callback_aes_key'] ?? ''));
        $token  = trim((string) ($this->cfg['callback_token'] ?? ''));
        $corpId = trim((string) ($this->cfg['corp_id'] ?? ''));

        if ($aesKey === '' || $token === '') {
            // 配置不全时回纯文本，至少让钉钉能收到 200（业务结果已入库，不因应答格式丢失）
            return ['content_type' => 'text/plain', 'body' => 'success'];
        }

        $encrypted = CallbackCrypto::encrypt('success', $aesKey, $corpId);
        $nonce     = (string) random_int(100000, 999999);
        $timeStamp = (string) round(microtime(true) * 1000);
        $sig       = CallbackCrypto::signature($token, $timeStamp, $nonce, $encrypted);

        return [
            'content_type' => 'application/json',
            'body'         => json_encode([
                'msg_signature' => $sig,
                'timeStamp'     => $timeStamp,
                'nonce'         => $nonce,
                'encrypt'       => $encrypted,
            ], JSON_UNESCAPED_UNICODE),
        ];
    }

    /**
     * 统一 HTTP 调用出口：走对接中心内核 + 业务错误码收口
     *
     * 为什么必须在适配器里判 `code`：内核只管 HTTP 层与 JSON 解析，
     * **不看业务错误码**（钉钉 200 里带 `code != 0` 是常态），不判就会把失败当成功。
     *
     * @param string     $cfgKey 连接配置里接口 code 的键名
     * @param array      $params URL 参数（`id` 会替换接口 path 的 {pk}）
     * @param array|null $body   POST 体（表单数据放这里；注意 $params 与 $body 二选一，见 `ApiClient::call()`）
     */
    protected function call(string $cfgKey, array $params, ?array $body): array
    {
        $endpointId = trim((string) ($this->cfg[$cfgKey] ?? ''));
        if ($endpointId === '') {
            throw new \RuntimeException("钉钉连接未配置端点（{$cfgKey}）");
        }

        return $this->callRaw($endpointId, $params, $body);
    }

    /**
     * 把「端点引用」解析成对接中心的接口 code（阶段 1c，2026-10-08，HTTP 端口下线）
     *
     * 兼容两种形态，**存量配置零改动**：
     *   · 已是新 code（如 `dingtalk_submit`）→ 原样返回；
     *   · 旧端点的 ULID（`cd_http_credential.id`）→ 按迁移时打的
     *     `迁移自 http_credential:<旧id>` 标记反查新 code。
     * 两种都找不到即抛 —— **fail-closed**，绝不静默调错接口。
     */
    protected static function resolveCode(string $ref): string
    {
        $ref = trim($ref);
        if ($ref === '') {
            throw new \RuntimeException('端点引用为空');
        }
        if (\data\model\InteropApi::whereNull('delete_time')->where('code', $ref)->find()) {
            return $ref;
        }
        $hit = \data\model\InteropApi::whereNull('delete_time')->whereLike('remark', '%' . $ref . '%')->find();
        if ($hit) {
            return (string) $hit['code'];
        }
        throw new \RuntimeException(
            "端点「{$ref}」在对接中心找不到对应接口：请在「对接中心 → 外部接口」确认，"
            . '并把审批连接的端点配置改为该接口的 code（旧端点 id 同样兼容）'
        );
    }

    /**
     * 取 access_token（阶段 1c）：改走对接中心的**认证方式**，不再走旧端点 + 旧引擎
     *
     * 只取令牌、不发业务请求 —— 钉钉的取 token **不占每月调用量配额**，故这是最有价值的连通判据。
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

    /** 令牌掩码（阶段 1c：原旧引擎 `maskToken()` 的内核替代实现） */
    protected static function maskToken(string $token): string
    {
        $len = strlen($token);
        return $len <= 12
            ? str_repeat('*', $len)
            : substr($token, 0, 4) . str_repeat('*', 6) . substr($token, -4);
    }

    /**
     * 按端点 id 直调（listIds 走这条，因为它用的是另一个端点）
     */
    protected function callRaw(string $endpointId, array $params, ?array $body): array
    {
        // 阶段 1c（2026-10-08）：由旧 HTTP 引擎换到**对接中心内核**。
        // 换过去拿到的不只是新引擎：连接的超时/代理/TLS、限速、并发闸门、重试、流水，
        // 以及**认证注入**（钉钉令牌注入 header）都内建在那一层。
        // `$endpointId` 兼容新旧两形态（见 resolveCode()），**存量配置无需改动**。
        $resp = \base\interop\Interop::api(self::resolveCode($endpointId))->call($params, $body);

        // 钉钉 v1.0 失败时返回 {"code":"...","message":"...","requestid":"..."}
        // 成功响应**不含 code**（或 code 为空），故只在 code 非空且非 0 时判定失败
        $code = $resp['code'] ?? '';
        if ($code !== '' && $code !== null && (string) $code !== '0') {
            $msg = (string) ($resp['message'] ?? $resp['errmsg'] ?? '未知错误');
            throw new \RuntimeException("钉钉接口返回错误（code={$code}）：{$msg}");
        }

        return $resp;
    }

    /**
     * 组装表单组件值
     *
     * 钉钉的 `formComponentValues` 约定（官方文档）：
     *   - `name` 必须与模板控件的 **label（控件名称）一致**，不是 id；
     *   - `value` 全部是字符串，复杂控件（多选/明细/附件）要自己拼 JSON 串；
     *   - 单次最多 150 项。
     * 本实现接受三种入参形态并原样透传，把"值怎么拼"留给业务侧（审批流程定义的 form_map）：
     *   ① `['字段名' => '值']`             —— 标量直传（最常见）
     *   ② `['字段名' => ['value'=>..,'componentType'=>..,'id'=>..]]` —— 需要精确控制时才展开
     *   ③ 已是完整组件数组（含 name 键）—— 直接使用
     */
    protected function buildFormComponents(array $formValues): array
    {
        $items = [];
        foreach ($formValues as $key => $val) {
            // 形态③：调用方给了完整组件结构
            if (is_array($val) && isset($val['name'])) {
                $items[] = $val;
                continue;
            }

            $component = [
                'name'          => (string) $key,
                'value'         => '',
                'componentType' => $this->defaultComponentType,
            ];

            // 形态②：细粒度控制
            if (is_array($val) && array_key_exists('value', $val)) {
                $component['value'] = $this->stringifyValue($val['value']);
                if (isset($val['componentType'])) {
                    $component['componentType'] = (string) $val['componentType'];
                }
                if (isset($val['id'])) {
                    $component['id'] = (string) $val['id'];
                }
                if (isset($val['bizAlias'])) {
                    $component['bizAlias'] = (string) $val['bizAlias'];
                }
                if (isset($val['details'])) {
                    $component['details'] = $val['details'];
                }
            } else {
                // 形态①：标量
                $component['value'] = $this->stringifyValue($val);
            }

            $items[] = $component;
        }

        // 钉钉上限 150 项：超了直接报错，别让钉钉返回含糊的 formConverterError
        if (count($items) > 150) {
            throw new \RuntimeException('审批表单控件数超过钉钉上限（150 项），当前 ' . count($items) . ' 项');
        }

        return $items;
    }

    /**
     * 值转字符串：数组转 JSON（钉钉所有控件值都是字符串）
     */
    protected function stringifyValue(mixed $val): string
    {
        if (is_array($val)) {
            return json_encode($val, JSON_UNESCAPED_UNICODE);
        }
        if (is_bool($val)) {
            return $val ? '1' : '0';
        }
        return (string) $val;
    }

    /**
     * 审批人列表归一化：支持 ['userId1','userId2'] 与 [['userIds'=>[...],'actionType'=>'AND']]
     */
    protected function normalizeApprovers(array $approvers): array
    {
        // 已是结构化形态（含 actionType/userIds）则原样使用
        if (isset($approvers[0]) && is_array($approvers[0])) {
            return $approvers;
        }
        // 纯 userId 列表 → 默认会签（AND）语义最保守：宁可多签，不漏签
        return [[
            'actionType' => 'AND',
            'userIds'    => array_values(array_map('strval', $approvers)),
        ]];
    }

    /**
     * 表单值拍平为「控件名 => 值」键值对（存快照/展示用）
     */
    protected function flattenForm(mixed $components): array
    {
        if (!is_array($components)) {
            return [];
        }
        $out = [];
        foreach ($components as $c) {
            if (!is_array($c)) {
                continue;
            }
            $name = (string) ($c['name'] ?? $c['id'] ?? '');
            if ($name === '') {
                continue;
            }
            $val = $c['value'] ?? '';
            // 明细表等复杂值保持原样（前端按字符串展示即可，不在这里做二次解析）
            $out[$name] = is_scalar($val) || $val === null ? (string) $val : $val;
        }
        return $out;
    }

    /**
     * 操作记录拍平：审批人 / 结果 / 意见 / 时间
     *
     * 用户 id 到姓名的翻译**不在这里做**：适配器不查本地库（保持分层干净），
     * 由服务层按审批用户映射补 `name`。
     */
    protected function flattenRecords(mixed $records): array
    {
        if (!is_array($records)) {
            return [];
        }
        $out = [];
        foreach ($records as $r) {
            if (!is_array($r)) {
                continue;
            }
            $out[] = [
                'user'   => (string) ($r['userId'] ?? ''),
                'name'   => '',
                'type'   => (string) ($r['type'] ?? ''),
                'result' => strtolower((string) ($r['result'] ?? '')),
                'remark' => (string) ($r['remark'] ?? ''),
                'time'   => $this->parseDingTime((string) ($r['date'] ?? '')),
            ];
        }
        return $out;
    }

    /**
     * 收集任务级 URL（pc/mobile）：仅作辅助入口，官方无格式样例故不做任何拼接假设
     */
    protected function collectTaskUrls(mixed $tasks): array
    {
        if (!is_array($tasks)) {
            return [];
        }
        $out = [];
        foreach ($tasks as $t) {
            if (!is_array($t)) {
                continue;
            }
            $pc     = (string) ($t['pcUrl'] ?? '');
            $mobile = (string) ($t['mobileUrl'] ?? '');
            if ($pc !== '' || $mobile !== '') {
                $out[] = ['pc' => $pc, 'mobile' => $mobile];
            }
        }
        return $out;
    }

    /**
     * 解析钉钉时间字符串（形如 2022-08-31T11:52Z）为时间戳
     */
    protected function parseDingTime(string $raw): int
    {
        $raw = trim($raw);
        if ($raw === '') {
            return 0;
        }
        // 纯数字按毫秒/秒自适应
        if (ctype_digit($raw)) {
            return $this->parseMilliTime((int) $raw);
        }
        $ts = strtotime($raw);
        return $ts === false ? 0 : $ts;
    }

    /**
     * 毫秒时间戳转秒（钉钉事件与新接口多用毫秒；已是秒级则原样返回）
     */
    protected function parseMilliTime(mixed $raw): int
    {
        $v = (int) $raw;
        if ($v <= 0) {
            return 0;
        }
        // 大于 1e11 视为毫秒（1e11 秒 ≈ 公元 5138 年，真实秒级时间戳不会这么大）
        return $v > 100000000000 ? (int) floor($v / 1000) : $v;
    }

    /**
     * 构造 parseCallback 的失败返回（结构统一，调用方只判 ok）
     */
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
