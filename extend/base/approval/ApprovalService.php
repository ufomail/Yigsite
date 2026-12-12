<?php

namespace base\approval;

use base\TableNaming;
use data\model\ApprovalConnection;
use data\model\ApprovalEvent;
use data\model\ApprovalInstance;
use data\model\ApprovalSnapshot;
use data\model\ApprovalUserMap;
use data\model\User;

/**
 * 审批编排服务：发起 → 跟踪 → 回写 → 快照
 *
 * 本类是审批能力的**唯一对外入口**：业务侧只需要 `submit()` 一行，不需要知道钉钉/企微的存在；
 * 回调接收端只需要 `handleCallback()` 一行，不需要知道厂商协议。厂商差异全部由适配器消化。
 *
 * 四条设计口径（都是踩过坑才这么定的）：
 *   1. **状态机用条件更新推进**（`where(status=旧值)->update(新值)` 看影响行数）——
 *      防"回调与轮询同时到达 → 同一实例处理两次"（同 `StagingWorker::hookClaim` 范式）；
 *   2. **审批状态会回写业务表，但回写失败不阻断状态机** —— 回写是"表现层同步"，
 *      它的失败（列被删/表被改名）不该让审批结果丢失，只记 `fail_msg` 供人工处置；
 *   3. **外部原始报文不落日志**：回调体含审批意见/金额/手机号，只落 `cd_approval_event` 的内容摘要，
 *      排障需要的原始报文由调用方按需单独留档（与 `cd_integration_log` 同口径）；
 *   4. **任何失败都收口成异常或 fail_msg，绝不静默**：静默的后果是"点了按钮、什么都没发生"。
 *
 * 交付红线：本类在 extend/base/（交付物），不得引用 app\sys\* / app\api\*（R5）。
 */
class ApprovalService
{
    /** 实例状态口径（与业务表回写值解耦，回写值由流程配置的 writeback.map 决定） */
    public const ST_PENDING  = 0;   // 审批中
    public const ST_DRAFT    = 1;   // 待提交（本地占位，尚未发起）
    public const ST_APPROVED = 2;   // 已通过
    public const ST_REJECTED = 3;   // 已驳回
    public const ST_REVOKED  = 4;   // 已撤销
    public const ST_FAILED   = 9;   // 发起失败（可在台账上看到原因并重试）

    /**
     * 发起一条审批
     *
     * 流程：解析流程定义 → 解析发起人外部 id → 组装表单 → 调外部 OA → 落实例 → 回写业务表状态。
     *
     * @param string $flowCode  流程编码（cd_approval_flow.code，业务键）
     * @param string $bizId     业务记录主键值
     * @param array  $context   业务上下文：
     *                          - `form`      array 表单值（键为**外部平台控件名/label**；空则用流程 form_map 从业务行取）
     *                          - `title`     string 审批标题（缺省用流程名 + 业务主键）
     *                          - `local_uid` int|string 本地发起人 id（缺省取会话 user_id）
     *                          - `dept_id`   string 发起人部门（钉钉未指定审批人时必填）
     *                          - `biz_url`   string 回跳本系统详情页地址（钉钉 OA 高级版专享）
     *                          - `approvers` array 直接指定审批人（给定即覆盖外部后台流程）
     *                          - `biz_table` string 业务表名覆盖（行内按钮场景由 `ApprovalAction` 反查菜单得到；
     *                            给定时本方法不再回头读流程定义的 `biz_table`，避免两处推导口径不一致）
     *                          - `biz_connect` string 业务表连接覆盖（同上）
     * @return array{instance_id:string, ext_instance_id:string, status:int}
     * @throws \RuntimeException 流程/连接/映射/外部调用任一环节失败
     */
    public static function submit(string $flowCode, string $bizId, array $context = []): array
    {
        $flow = ApprovalManager::flowByCode($flowCode);
        $flowId = (string) ($flow['id'] ?? '');
        $bizId  = trim($bizId);
        if ($bizId === '') {
            throw new \RuntimeException('业务记录主键为空，无法发起审批');
        }

        // 业务表名/连接：调用方给了就用它的（行内按钮按菜单反查的结果），否则用流程定义里的
        $flow['biz_table']   = trim((string) ($context['biz_table'] ?? '')) ?: (string) ($flow['biz_table'] ?? '');
        $flow['biz_connect'] = trim((string) ($context['biz_connect'] ?? '')) ?: (string) ($flow['biz_connect'] ?? '');

        // 提交前置守卫：**放在引擎层**，这样所有入口（行内按钮 / 审批中心通用入口 / 二开直调）
        // 都受同一把闸门约束 —— 曾出现"通用入口绕过守卫"的缺口（界面直调 submit 不经 ApprovalAction）。
        self::assertSubmitGuard($flow, $flow['biz_table'], $flow['biz_connect'],
            trim((string) ($flow['biz_pk'] ?? '')) ?: 'id', $bizId);

        // 同一业务记录不允许重复挂"审批中"的实例（否则回调回来分不清是哪一单）
        $exists = ApprovalInstance::where('flow_id', $flowId)
            ->where('biz_pk_value', $bizId)
            ->where('status', self::ST_PENDING)
            ->find();
        if ($exists) {
            throw new \RuntimeException('该记录已有一条审批中的实例（实例号 ' . (string) $exists['id'] . '），请先等待其结束');
        }

        $adapter = ApprovalManager::adapterFor($flow);

        // 发起人：本地 user_id → 外部 userId（走映射表，缺映射一律报错，不猜）
        // 会话键是应用级的：admin 应用写 `session('admin')`，故按 `{app_dir}.user_id` 取
        $localUid = trim((string) ($context['local_uid'] ?? ''));
        if ($localUid === '' && function_exists('session')) {
            $appDir = function_exists('app') ? trim((string) app('http')->getName()) : '';
            $localUid = $appDir !== '' ? trim((string) session($appDir . '.user_id')) : '';
            if ($localUid === '') {
                $localUid = trim((string) session('user_id'));
            }
        }
        $applyUid = self::resolveExtUid((string) ($flow['connection_id'] ?? ''), $localUid);
        if ($applyUid === '') {
            throw new \RuntimeException("未找到发起人的外部账号映射（本地用户 {$localUid}）—— 请先在「审批用户映射」里绑定");
        }

        // 表单值：显式传入优先，否则按流程的 form_map 从业务行取
        $formValues = $context['form'] ?? [];
        if (!is_array($formValues) || $formValues === []) {
            $formValues = self::buildFormFromBiz($flow, $bizId);
        }

        $processCode = trim((string) ($flow['ext_process_code'] ?? ''));
        $title       = trim((string) ($context['title'] ?? '')) ?: ((string) ($flow['name'] ?? '审批') . ' · ' . $bizId);

        $opts = [
            'dept_id'   => (string) ($context['dept_id'] ?? ''),
            'approvers' => $context['approvers'] ?? [],
            'biz_url'   => (string) ($context['biz_url'] ?? ''),
        ];

        // —— 调外部 OA（失败即抛，不落脏实例）——
        $extInstanceId = $adapter->submit($processCode, $applyUid, $formValues, $opts);

        // —— 落实例台账 ——
        $instance = ApprovalInstance::create([
            'flow_id'         => $flowId,
            'biz_table'       => (string) ($flow['biz_table'] ?? ''),
            'biz_connect'     => (string) ($flow['biz_connect'] ?? ''),
            'biz_pk_value'    => $bizId,
            'ext_instance_id' => $extInstanceId,
            'status'          => self::ST_PENDING,
            'result'          => '',
            'apply_name'      => (string) ($context['apply_name'] ?? self::localUserName($localUid)),
            'apply_ext_uid'   => $applyUid,
            'title'           => $title,
            'form_snapshot'   => json_encode($formValues, JSON_UNESCAPED_UNICODE),
            'submit_time'     => time(),
            'sync_time'       => time(),
        ]);

        $instanceId = (string) $instance['id'];

        // —— 回写业务表：审批中（失败只记 fail_msg，不回滚已发起的审批）——
        self::writeBack($flow, $bizId, self::ST_PENDING, $instanceId);

        return [
            'instance_id'     => $instanceId,
            'ext_instance_id' => $extInstanceId,
            'status'          => self::ST_PENDING,
        ];
    }

    /**
     * 处理外部回调：验签 → 解密 → 幂等入库 → 同步详情 → 回写业务表
     *
     * 性能纪律（厂商硬要求）：钉钉要求 1200~2500ms 内应答、企微 5 秒内且失败重试 3 次。
     * 因此本方法**只做必要的事**：验签解密（快）、幂等落库（一次 insert）、
     * 查详情同步（一次出站请求）。若将来同步变重，应改为先落事件再异步消费，而不是拉长应答时间。
     *
     * @param string $connectionId 连接 id（回调入口已按 URL/令牌定位到具体连接）
     * @param array  $query        回调查询参数
     * @param string $body         回调体原文
     * @return array{ok:bool,msg:string,event_id:string,instance_id:string,status:int,ack:array}
     *         `ack` 是**厂商要求的应答体**（含加密 success），由入口原样回给厂商 —— 放在这里返回，
     *         是为了让入口只需一次适配器解析（少一次连接读库，回调对时延敏感）。
     */
    public static function handleCallback(string $connectionId, array $query, string $body): array
    {
        $connection = ApprovalManager::connection($connectionId);

        // 回调不依赖具体流程，故 processCode 留空；适配器只用到 connection 级配置
        $adapter = ApprovalManager::adapterFor([
            'connection_id'    => $connectionId,
            'ext_process_code' => '',
        ]);
        $ack = $adapter->callbackAck();

        // ① 验签 + 解密 + 归一化（厂商差异在适配器里）
        $parsed = $adapter->parseCallback($query, $body);
        if (empty($parsed['ok'])) {
            // 验签失败是**安全事件**：必须留痕，但错误细节不回显给外部
            self::recordEvent([
                'idem_key'   => 'invalid:' . md5($connectionId . '|' . $body),
                'event_type' => 'invalid_callback',
                'ext_no'     => '',
                'sp_status'  => '',
                'handled'    => 2,
                'err_msg'    => mb_substr((string) $parsed['ok_msg'], 0, 255),
            ]);
            return ['ok' => false, 'msg' => (string) $parsed['ok_msg'], 'event_id' => '', 'instance_id' => '', 'status' => 0, 'ack' => $ack];
        }

        // ② 幂等：同一事件重复推送直接返回成功（厂商会重推，不能重复处理）
        //    用 INSERT 唯一索引兜底：并发下两个请求同时插入，后者会被数据库拒绝，同样达到幂等效果
        $idemKey = (string) $parsed['idem_key'];
        if ($idemKey !== '' && ApprovalEvent::where('idem_key', $idemKey)->find()) {
            return ['ok' => true, 'msg' => '重复事件，已忽略', 'event_id' => (string) $parsed['event_id'], 'instance_id' => '', 'status' => 0, 'ack' => $ack];
        }

        // ③ 找到本地实例（用外部实例 id 反查；找不到也要落事件，供排障）
        $extInstanceId = (string) $parsed['ext_instance_id'];
        $instance = $extInstanceId !== ''
            ? ApprovalInstance::where('ext_instance_id', $extInstanceId)->find()
            : null;

        $eventRow = self::recordEvent([
            'idem_key'   => $idemKey,
            'event_type' => (string) $parsed['event_type'],
            'ext_no'     => $extInstanceId,
            'sp_status'  => (string) $parsed['status'],
            'handled'    => $instance ? 0 : 3,   // 3 = 未匹配到本地实例（可能不是本系统发起的单）
            'instance_id' => $instance ? (string) $instance['id'] : '',
            'err_msg'    => $instance ? '' : '未匹配到本地审批实例',
            'recv_time'  => time(),
        ]);

        if (!$instance) {
            return ['ok' => true, 'msg' => '事件已入库，但未匹配到本地实例', 'event_id' => (string) $parsed['event_id'], 'instance_id' => '', 'status' => (int) $parsed['status'], 'ack' => $ack];
        }

        // ④ 同步详情（事件体里没有表单值与审批意见，必须回查一次）
        $instanceId = (string) $instance['id'];
        try {
            $synced = self::syncInstance($instanceId);
            ApprovalEvent::where('id', (string) $eventRow['id'])->update(['handled' => 1, 'err_msg' => '', 'update_time' => time()]);
            return [
                'ok'          => true,
                'msg'         => '已同步',
                'event_id'    => (string) $parsed['event_id'],
                'instance_id' => $instanceId,
                'status'      => (int) $synced['status'],
                'ack'         => $ack,
            ];
        } catch (\Throwable $e) {
            ApprovalEvent::where('id', (string) $eventRow['id'])
                ->update(['handled' => 2, 'err_msg' => mb_substr($e->getMessage(), 0, 255), 'update_time' => time()]);
            // 事件已落库，重推时会被幂等拦住 —— 但轮询兜底会补上，故这里不抛给外部（外部只该看到 200）
            return ['ok' => false, 'msg' => $e->getMessage(), 'event_id' => (string) $parsed['event_id'], 'instance_id' => $instanceId, 'status' => 0, 'ack' => $ack];
        }
    }

    /**
     * 回调查询参数是否齐全（入口侧做廉价预检，避免把明显非法的请求送进解密流程）
     */
    public static function callbackAck(string $connectionId): array
    {
        $adapter = ApprovalManager::adapterFor([
            'connection_id'    => $connectionId,
            'ext_process_code' => '',
        ]);
        return $adapter->callbackAck();
    }

    /**
     * 同步单个实例：查详情 → 更新台账 → 通过则回写业务表
     *
     * 状态推进用**条件更新**：只有当前仍是"审批中"才推进，影响行数 0 说明已被别的路径处理过，
     * 直接返回当前值（幂等，不重复回写业务表）。
     *
     * @return array{status:int,changed:bool,finish_time:int}
     * @throws \RuntimeException
     */
    public static function syncInstance(string $instanceId): array
    {
        $instance = ApprovalInstance::find(trim($instanceId));
        if (!$instance) {
            throw new \RuntimeException("审批实例不存在或已删除（id={$instanceId}）");
        }
        $row = $instance->toArray();

        $flow    = ApprovalManager::flow((string) ($row['flow_id'] ?? ''));
        $adapter = ApprovalManager::adapterFor($flow);

        $detail = $adapter->query((string) ($row['ext_instance_id'] ?? ''));
        $status = (int) $detail['status'];
        $now    = time();

        // 已是终态则不再推进（防"撤销后又收到 finish"这类乱序事件把结果改回去）
        $current = (int) ($row['status'] ?? self::ST_PENDING);
        if (in_array($current, [self::ST_APPROVED, self::ST_REJECTED, self::ST_REVOKED], true)) {
            return ['status' => $current, 'changed' => false, 'finish_time' => (int) ($row['finish_time'] ?? 0)];
        }

        $changed = ($status !== $current);
        $affected = ApprovalInstance::where('id', $instanceId)
            ->where('status', $current)
            ->update([
                'status'        => $status,
                'result'        => (string) $detail['result'],
                'title'         => (string) $detail['title'] ?: (string) ($row['title'] ?? ''),
                'form_snapshot' => json_encode($detail['form'], JSON_UNESCAPED_UNICODE),
                'finish_time'   => $status === self::ST_PENDING ? (int) ($row['finish_time'] ?? 0) : ($detail['finish_time'] ?: $now),
                'sync_time'     => $now,
                'update_time'   => $now,
            ]);

        if ((int) $affected !== 1) {
            // 被并发路径抢先推进了：以库内现值返回，不重复回写业务表
            $fresh = ApprovalInstance::find($instanceId);
            return ['status' => (int) ($fresh['status'] ?? $current), 'changed' => false, 'finish_time' => (int) ($fresh['finish_time'] ?? 0)];
        }

        // 生成/更新快照（无论是否终态都刷新，审批中也能看进度）
        self::saveSnapshot($flow, $instanceId, $detail);

        // 终态 → 回写业务表
        if (in_array($status, [self::ST_APPROVED, self::ST_REJECTED, self::ST_REVOKED], true)) {
            self::writeBack($flow, (string) ($row['biz_pk_value'] ?? ''), $status, $instanceId);
        } elseif ($changed) {
            // 中途状态（如任务级变化）也刷新一次业务表，保持一致
            self::writeBack($flow, (string) ($row['biz_pk_value'] ?? ''), $status, $instanceId);
        }

        return ['status' => $status, 'changed' => $changed, 'finish_time' => (int) ($detail['finish_time'] ?: 0)];
    }

    /**
     * 撤回（撤销）审批实例
     *
     * 语义：由**发起人**把自己提交的审批单撤下来（不是"审批人拒绝"——拒绝由审批人在外部 OA 完成）。
     * 典型场景：单据填错/重复提交，需要立即停掉流程，否则审批人会继续处理错单。
     *
     * 与 `syncInstance` 的分工：本方法是**主动写外部**，失败即抛（不静默假装成功，
     * 否则本地显示"已撤销"而外部仍在审批中，真相对不上）；外部撤回成功后本地状态**立即**置为撤销，
     * 不等回调（回调仍会到，届时因已是终态不再改写）。
     *
     * @param string $instanceId 本地实例 id
     * @param string|null $remark     撤回说明（可选；`input()` 缺失时给 null，故此参数**允许 null**）
     * @param string $localUid   操作人本地 id（空则按会话取；必须是发起人本人，否则外部平台会拒）
     * @return array{status:int,status_text:string}
     * @throws \RuntimeException 实例不存在 / 已是终态 / 未配撤回端点 / 外部拒绝
     */
    public static function withdraw(string $instanceId, ?string $remark = '', string $localUid = ''): array
    {
        $remark = (string) $remark;   // 归一：调用方（type16 产物）可能直传 input() 的 null
        $instance = ApprovalInstance::find(trim($instanceId));
        if (!$instance) {
            throw new \RuntimeException("审批实例不存在或已删除（id={$instanceId}）");
        }
        $row = $instance->toArray();

        $current = (int) ($row['status'] ?? self::ST_PENDING);
        if ($current !== self::ST_PENDING) {
            throw new \RuntimeException('只有「审批中」的实例可以撤回，当前状态：' . self::statusText($current));
        }

        $flow    = ApprovalManager::flow((string) ($row['flow_id'] ?? ''));
        $adapter = ApprovalManager::adapterFor($flow);

        // 操作人：优先显式传入；否则用会话（与发起同一口径，应用级 session 键）
        $localUid = trim($localUid);
        if ($localUid === '' && function_exists('session')) {
            $appDir = function_exists('app') ? trim((string) app('http')->getName()) : '';
            $localUid = $appDir !== '' ? trim((string) session($appDir . '.user_id')) : '';
            if ($localUid === '') {
                $localUid = trim((string) session('user_id'));
            }
        }
        $extUid = self::resolveExtUid((string) ($flow['connection_id'] ?? ''), $localUid);
        if ($extUid === '') {
            throw new \RuntimeException("撤回需要操作人的外部账号映射（本地用户 {$localUid}）—— 请先在「审批用户映射」里绑定");
        }

        $adapter->withdraw(
            (string) ($flow['ext_process_code'] ?? ''),
            (string) ($row['ext_instance_id'] ?? ''),
            $extUid,
            $remark
        );

        // 条件更新推进状态：只有仍为"审批中"才改（防与回调/轮询并发互相覆盖）
        $affected = ApprovalInstance::where('id', (string) $row['id'])
            ->where('status', self::ST_PENDING)
            ->update([
                'status'      => self::ST_REVOKED,
                'result'      => 'withdraw',
                'finish_time' => time(),
                'sync_time'   => time(),
                'remark'      => trim($remark) !== '' ? $remark : (string) ($row['remark'] ?? ''),
                'update_time' => time(),
            ]);

        if ((int) $affected === 1) {
            // 回写业务表：撤回后业务单据通常要回到"可再提交"的状态（由流程 writeback.map 的 '4' 决定）
            self::writeBack($flow, (string) ($row['biz_pk_value'] ?? ''), self::ST_REVOKED, (string) $row['id']);
        }

        return ['status' => self::ST_REVOKED, 'status_text' => self::statusText(self::ST_REVOKED)];
    }

    /**
     * 状态码 → 中文（与 `ApprovalAction::statusLabel()` 同源的兜底副本）
     *
     * 刻意不调用 Action 层：`ApprovalAction` 依赖 HTTP 请求上下文（控制器/会话），
     * 而本服务也可能被 CLI/定时任务调用 —— 引擎层不反向依赖界面层。
     */
    protected static function statusText(int $status): string
    {
        return match ($status) {
            self::ST_PENDING  => '审批中',
            self::ST_DRAFT    => '待提交',
            self::ST_APPROVED => '已通过',
            self::ST_REJECTED => '已驳回',
            self::ST_REVOKED  => '已撤销',
            self::ST_FAILED   => '发起失败',
            default           => '未知',
        };
    }

    /**
     * 轮询兜底：扫"审批中"的实例逐个同步（cron 驱动，`tools/approval-poll.php` 的引擎入口）
     *
     * 为什么必须有它：**厂商都不保证回调 100% 到达**（企微官方原文"建议不要强依赖回调"），
     * 没有兜底就会出现"审批早批完了、系统里还显示审批中"。
     *
     * 配额纪律：只扫审批中的实例（终态不再消耗接口配额），且 `--limit` 由调用方控制节奏。
     *
     * @param int $limit 单次最多处理几条
     * @param int $olderThan 只处理"最后同步时间早于 N 秒前"的实例（避免高频重复查同一单）
     * @return array{scanned:int,synced:int,failed:int,failed_ids:array<int,string>}
     */
    public static function poll(int $limit = 20, int $olderThan = 0): array
    {
        $query = ApprovalInstance::where('status', self::ST_PENDING);
        if ($olderThan > 0) {
            $query->where(function ($q) use ($olderThan) {
                $q->whereNull('sync_time')->whereOr('sync_time', '<', time() - $olderThan);
            });
        }
        // 按 id 升序保证处理顺序稳定（同 StagingWorker 的取行口径）
        $rows = $query->order('id', 'asc')->limit(max(1, $limit))->select();

        $synced = 0;
        $failed = 0;
        $failedIds = [];
        foreach ($rows as $row) {
            $id = (string) $row['id'];
            try {
                $r = self::syncInstance($id);
                if (!empty($r['changed'])) {
                    $synced++;
                }
            } catch (\Throwable $e) {
                $failed++;
                $failedIds[] = $id;
                // 失败只记在实例上，不中断整轮（与 StagingWorker 的"逐条独立"口径一致）
                ApprovalInstance::where('id', $id)->update([
                    'fail_msg'    => mb_substr($e->getMessage(), 0, 255),
                    'sync_time'   => time(),
                    'update_time' => time(),
                ]);
            }
        }

        return ['scanned' => count($rows), 'synced' => $synced, 'failed' => $failed, 'failed_ids' => $failedIds];
    }

    /**
     * 生成/更新审批内容快照（免登录临时链接的载体）
     *
     * @param array  $flow       流程定义
     * @param string $instanceId 本地实例 id
     * @param array  $detail     适配器返回的归一化详情
     * @return string 快照 id
     */
    public static function saveSnapshot(array $flow, string $instanceId, array $detail): string
    {
        $records = self::decorateRecords((string) ($flow['connection_id'] ?? ''), $detail['records'] ?? []);

        $payload = [
            'title'    => (string) ($detail['title'] ?? ''),
            'status'   => (int) ($detail['status'] ?? 0),
            'result'   => (string) ($detail['result'] ?? ''),
            'form'     => $detail['form'] ?? [],
            'records'  => $records,
            'task_urls' => $detail['task_urls'] ?? [],
            'synced_at' => time(),
        ];

        $row = ApprovalSnapshot::where('instance_id', $instanceId)->find();
        if ($row) {
            ApprovalSnapshot::where('id', (string) $row['id'])->update([
                'ext_no'      => (string) ($detail['ext_no'] ?? ''),
                'content'     => json_encode($payload, JSON_UNESCAPED_UNICODE),
                'records'     => json_encode($records, JSON_UNESCAPED_UNICODE),
                'update_time' => time(),
            ]);
            return (string) $row['id'];
        }

        $created = ApprovalSnapshot::create([
            'instance_id' => $instanceId,
            'ext_no'      => (string) ($detail['ext_no'] ?? ''),
            'content'     => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'records'     => json_encode($records, JSON_UNESCAPED_UNICODE),
            'revoked'     => 0,
            'view_count'  => 0,
        ]);

        return (string) $created['id'];
    }

    /**
     * 签发免登录临时链接
     *
     * @param string $instanceId 本地实例 id
     * @param int    $ttl        有效期秒数（<=0 用 SnapshotSigner 默认 7 天）
     * @return array{snapshot_id:string,url:string,token:string,expire_at:int}
     * @throws \RuntimeException 快照不存在（先同步一次再签发）
     */
    public static function issueSnapshotUrl(string $instanceId, int $ttl = 0): array
    {
        $instance = ApprovalInstance::find(trim($instanceId));
        if (!$instance) {
            throw new \RuntimeException("审批实例不存在（id={$instanceId}）");
        }
        $flow = ApprovalManager::flow((string) $instance['flow_id']);

        $snapshot = ApprovalSnapshot::where('instance_id', $instanceId)->find();
        if (!$snapshot) {
            throw new \RuntimeException('该实例还没有内容快照，请先执行一次「同步审批状态」');
        }

        $signKey = ApprovalManager::signKeyOf((string) ($flow['connection_id'] ?? ''));
        $issued  = SnapshotSigner::issue((string) $snapshot['id'], $signKey, $ttl);

        ApprovalSnapshot::where('id', (string) $snapshot['id'])->update([
            'link_expire' => $issued['expire_at'],
            'update_time' => time(),
        ]);

        return [
            'snapshot_id' => (string) $snapshot['id'],
            'token'       => $issued['token'],
            'expire_at'   => $issued['expire_at'],
            'url'         => '/api/Approval/snapshot?token=' . $issued['token'],
        ];
    }

    /**
     * 按令牌读取快照内容（免登录页的数据入口）
     *
     * 三重校验：令牌签名 + 时效（SnapshotSigner 内） + 快照未被撤销。
     * 通过后累加访问次数 —— 这是"链接被谁看过"的最低成本留痕。
     *
     * @return array|null 合法返回 ['snapshot'=>行, 'payload'=>解析后的内容]，否则 null
     */
    public static function readSnapshotByToken(string $token, string $signKey): ?array
    {
        $snapshotId = SnapshotSigner::verify($token, $signKey);
        if ($snapshotId === null) {
            return null;
        }

        $snapshot = ApprovalSnapshot::find($snapshotId);
        if (!$snapshot) {
            return null;
        }
        $row = $snapshot->toArray();
        if ((int) ($row['revoked'] ?? 0) === 1) {
            return null;
        }

        // 访问计数：用自增表达式避免"读改写"丢计数（并发访问时不敏感，但不必故意丢）
        ApprovalSnapshot::where('id', $snapshotId)->inc('view_count')->update(['update_time' => time()]);

        $payload = json_decode((string) ($row['content'] ?? ''), true);
        return ['snapshot' => $row, 'payload' => is_array($payload) ? $payload : []];
    }

    /**
     * 撤销一条快照链接（审批内容含敏感信息时，事后可一键失效）
     */
    public static function revokeSnapshot(string $instanceId): bool
    {
        $affected = ApprovalSnapshot::where('instance_id', trim($instanceId))
            ->where('revoked', 0)
            ->update(['revoked' => 1, 'update_time' => time()]);
        return (int) $affected > 0;
    }

    // ─────────────────────────── 内部实现 ───────────────────────────

    /**
     * 提交前置守卫：按流程定义的 `submit_guard` 判断该单据当前是否允许发起审批
     *
     * 配置形如：`{"field":"status","allow":[2,3],"message":"仅已确认/已审核的单据可提交审批"}`
     * 未配置 = 不限制（默认放行）。**服务端强校验**：按钮显隐（`cd_action.visible_rule`）只是体验层，
     * 不能当准入；放在引擎层还保证"行内按钮"与"审批中心通用入口"走同一把闸门
     * （曾有缺口：通用入口直调 submit、绕过只在界面层做的守卫）。
     *
     * 直接查库（不绕模型）的理由：这里只需要"读一个列做比较"，而目标表是**运行期才知道**的业务表；
     * 软删语义用 `delete_time IS NULL` 显式表达（与生成产物同口径）。
     *
     * @throws \RuntimeException 状态不允许 / 记录不存在 / 配置非法
     */
    protected static function assertSubmitGuard(array $flow, string $bizTable, string $bizConnect, string $bizPk, string $bizId): void
    {
        $raw   = trim((string) ($flow['submit_guard'] ?? ''));
        $guard = $raw === '' ? [] : (json_decode($raw, true) ?: []);
        $field = trim((string) ($guard['field'] ?? ''));
        if ($field === '') {
            return;   // 未配置守卫：默认放行
        }

        if ($bizTable === '') {
            throw new \RuntimeException('流程未配置业务表名，无法执行提交前置校验');
        }
        if (!preg_match('/^[A-Za-z0-9_]+$/', $field)) {
            throw new \RuntimeException("提交前置校验配置的字段名非法：{$field}");
        }

        // 走数据层模型（R4：业务数据访问必须经模型；`Model::where()` 是查询构造器，
        // 不吃 SoftDelete 的自动过滤，故软删条件显式写 `delete_time IS NULL`）
        $modelClass = TableNaming::modelClass($bizTable, $bizConnect);
        if (!class_exists($modelClass)) {
            throw new \RuntimeException("业务表模型类不存在：{$modelClass}（表 {$bizTable}）");
        }
        $record = $modelClass::where($bizPk, $bizId)->whereNull('delete_time')->find();
        if (!$record) {
            throw new \RuntimeException("业务记录不存在或已删除（{$bizTable}.{$bizPk}={$bizId}）");
        }

        $allow = $guard['allow'] ?? [];
        if (!is_array($allow) || $allow === []) {
            return;   // 只声明了字段没声明允许值：视为"该字段必须存在"，不拦
        }

        $current = $record[$field] ?? null;
        foreach ($allow as $v) {
            // 宽松比较：表单/接口传进来的状态值可能是字符串 '2' 而库里是 int 2
            if ((string) $current === (string) $v) {
                return;
            }
        }

        $msg = trim((string) ($guard['message'] ?? ''));
        throw new \RuntimeException($msg !== '' ? $msg : "当前单据状态（{$field}={$current}）不允许提交审批");
    }

    /**
     * 回写业务表的审批状态列（本需求"只加一个状态列"的落点）
     *
     * 流程配置 `writeback` 形如：{"column":"audit_status","map":{"0":0,"2":2,"3":3,"4":0}}
     * 语义：`column` 是业务表的列名，`map` 把本系统的实例状态映射成业务列的值。
     * **配置为空即不回写**（有些业务表只想留台账，不想改状态）。
     *
     * 走 `TableNaming::modelClass()` + `class_exists` fail-closed：表名/连接只要有一处不对就报错，
     * 绝不"猜一个类来更新"（那样会更新错表）。更新用**条件更新**避免与业务侧并发写冲突。
     */
    protected static function writeBack(array $flow, string $bizId, int $status, string $instanceId): void
    {
        $cfg = self::jsonArray((string) ($flow['writeback'] ?? ''));
        $column = trim((string) ($cfg['column'] ?? ''));
        if ($column === '' || $bizId === '') {
            return;   // 未配置回写列：只留台账，属正常用法
        }

        $table   = trim((string) ($flow['biz_table'] ?? ''));
        $connect = trim((string) ($flow['biz_connect'] ?? ''));
        $pk      = trim((string) ($flow['biz_pk'] ?? '')) ?: 'id';

        // 状态值映射：没写 map 时直接用实例状态码（约定式默认）
        $map = $cfg['map'] ?? [];
        $value = is_array($map) && array_key_exists((string) $status, $map)
            ? $map[(string) $status]
            : $status;

        try {
            $modelClass = TableNaming::modelClass($table, $connect);
            if (!class_exists($modelClass)) {
                throw new \RuntimeException("业务表模型类不存在：{$modelClass}（表 {$table}）");
            }

            // 回写前先确认目标行**未被软删**：对已删除的记录写审批状态没有意义，
            // 而 `Model::where()->update()` 是查询构造器、不吃 SoftDelete 的自动过滤，必须自己加条件。
            $exists = $modelClass::where($pk, $bizId)->whereNull('delete_time')->find();
            if (!$exists) {
                throw new \RuntimeException("业务记录不存在或已删除（{$table}.{$pk}={$bizId}），审批状态未回写");
            }

            $modelClass::where($pk, $bizId)->whereNull('delete_time')->update([
                $column       => $value,
                'update_time' => time(),
            ]);

            ApprovalInstance::where('id', $instanceId)->update(['fail_msg' => '', 'update_time' => time()]);
        } catch (\Throwable $e) {
            // 回写是表现层同步，失败不能阻断审批状态机（否则一次列名写错就再也同步不了）
            ApprovalInstance::where('id', $instanceId)->update([
                'fail_msg'    => mb_substr('回写业务表失败：' . $e->getMessage(), 0, 255),
                'update_time' => time(),
            ]);
        }
    }

    /**
     * 按流程 `form_map` 从业务行组装表单值
     *
     * `form_map` 形如：{"标题":"title","金额":["total_amount","money"],"部门":"dept_name"}
     * 键 = 外部平台**控件名（label）**；值 = 业务表列名，或 [业务列名, 控件类型]。
     * 取不到值的键**不出现在结果里**（钉钉对"模板没有的控件名"会直接报 formConverterError）。
     */
    protected static function buildFormFromBiz(array $flow, string $bizId): array
    {
        $map = self::jsonArray((string) ($flow['form_map'] ?? ''));
        if ($map === []) {
            return [];
        }

        $table   = trim((string) ($flow['biz_table'] ?? ''));
        $connect = trim((string) ($flow['biz_connect'] ?? ''));
        $pk      = trim((string) ($flow['biz_pk'] ?? '')) ?: 'id';

        $modelClass = TableNaming::modelClass($table, $connect);
        if (!class_exists($modelClass)) {
            throw new \RuntimeException("业务表模型类不存在：{$modelClass}（表 {$table}）");
        }
        $row = $modelClass::where($pk, $bizId)->find();
        if (!$row) {
            throw new \RuntimeException("业务记录不存在（{$table}.{$pk}={$bizId}）");
        }
        $data = $row->toArray();

        $out = [];
        foreach ($map as $componentName => $spec) {
            if (is_array($spec)) {
                $column = (string) ($spec[0] ?? '');
                $type   = (string) ($spec[1] ?? '');
            } else {
                $column = (string) $spec;
                $type   = '';
            }
            if ($column === '' || !array_key_exists($column, $data)) {
                continue;
            }
            $out[$componentName] = $type !== ''
                ? ['value' => $data[$column], 'componentType' => $type]
                : $data[$column];
        }

        return $out;
    }

    /**
     * 本地用户 → 外部平台 userId
     *
     * 找不到返回空串（由调用方决定是报错还是跳过），**不猜、不回落**。
     */
    protected static function resolveExtUid(string $connectionId, string $localUid): string
    {
        $localUid = trim($localUid);
        if ($localUid === '') {
            return '';
        }
        $row = ApprovalUserMap::where('connection_id', $connectionId)
            ->where('local_uid', $localUid)   // 本地主键可能是 ULID 字符串，**不得转 int**（会截断成 0）
            ->where('status', 1)
            ->find();
        return $row ? (string) $row['ext_uid'] : '';
    }

    /**
     * 审批记录补人名：适配器只给 userId，这里按映射表翻成 ext_name（翻不到就留 userId）
     */
    protected static function decorateRecords(string $connectionId, array $records): array
    {
        if ($records === []) {
            return [];
        }
        $uids = array_values(array_unique(array_filter(array_map(
            fn($r) => is_array($r) ? (string) ($r['user'] ?? '') : '',
            $records
        ))));
        if ($uids === []) {
            return $records;
        }

        $maps = ApprovalUserMap::where('connection_id', $connectionId)->whereIn('ext_uid', $uids)->select();
        $nameOf = [];
        foreach ($maps as $m) {
            $nameOf[(string) $m['ext_uid']] = (string) ($m['ext_name'] ?? '');
        }

        foreach ($records as &$r) {
            if (!is_array($r)) {
                continue;
            }
            $uid = (string) ($r['user'] ?? '');
            $r['name'] = $uid !== '' ? ($nameOf[$uid] ?? $uid) : '';
        }
        unset($r);

        return $records;
    }

    /**
     * 本地用户名（仅用于台账展示；取不到就空着，不影响流程）
     *
     * 走数据层模型而非 Db::（红线 R4 要求业务数据访问必须经模型，绕过模型会丢软删/事件/数据权限）。
     */
    protected static function localUserName(string $localUid): string
    {
        if ($localUid === '') {
            return '';
        }
        try {
            $row = User::find($localUid);
            if (!$row) {
                return '';
            }
            // `cd_user.name` 是真实姓名、`user` 是登录名：台账要给人看，优先姓名，
            // 未填姓名（或历史数据只有登录名）时退回登录名，不要两者都不给（2026-11-26 修）。
            $name = trim((string) ($row['name'] ?? ''));
            return $name !== '' ? $name : (string) ($row['user'] ?? '');
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * 落一条回调事件（幂等键唯一，重复插入被唯一索引挡下 → 返回已存在行）
     *
     * 注意：这里存的是**内容摘要与结构化字段**，不存原始报文（含审批意见/金额），
     * 与 `cd_integration_log` 的"不落 payload"口径一致。
     */
    protected static function recordEvent(array $data): array
    {
        $exists = !empty($data['idem_key'])
            ? ApprovalEvent::where('idem_key', $data['idem_key'])->find()
            : null;
        if ($exists) {
            return $exists->toArray();
        }

        try {
            $row = ApprovalEvent::create($data);
            return $row->toArray();
        } catch (\Throwable $e) {
            // 并发插入撞唯一索引：回读那一行（等价于幂等命中）
            if (!empty($data['idem_key'])) {
                $row = ApprovalEvent::where('idem_key', $data['idem_key'])->find();
                if ($row) {
                    return $row->toArray();
                }
            }
            throw $e;
        }
    }

    /**
     * JSON 文本 → 数组（非法/空一律给空数组，不抛：配置写坏时退化为"不映射"，不阻断主流程）
     */
    protected static function jsonArray(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }
}
