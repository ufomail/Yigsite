<?php

namespace base\approval;

use base\TableNaming;
use data\model\ApprovalFlow;
use data\model\ApprovalInstance;
use think\facade\Db;

/**
 * 行内动作的"上下文推导层"：把「当前请求」翻译成审批引擎需要的「流程 + 业务行」
 *
 * ## 为什么需要这一层
 *
 * 真实交互是：**单据填完后，在列表/详情行内直接点「提交审批」**。而 type16（调用服务）动作的生成产物
 * 形如 `{本菜单业务 Service}::submitApproval(input('post.id'))` —— 只会传**本行 id**，
 * 不会传"这是哪张表、哪条审批流程"。这一层就负责把缺失的上下文补出来：
 *
 * | 上下文 | 来源（按优先级） |
 * |--------|------------------|
 * | 业务记录 id | 显式传参 → `input('post.id')` → `input('post.ids')`（行内按钮的既有契约） |
 * | 审批流程编码 | 显式传参 → 当前动作 `cd_action.config.approval_flow_code` |
 * | **业务表名** | 流程定义 `biz_table` → **按当前控制器反查菜单**（`cd_menu.controller_name` → `cd_table.table_name`） |
 *
 * 反查菜单能成立，是因为菜单的 `table_id` 本来就是"这个控制器操作哪张表"的登记处；
 * 多级控制器（`Approval/Connection`）在库里存成点号形态（`Approval.Connection`，与 `node_url()` 同源）。
 * **推导不出就报错，不猜** —— 猜错会往错表回写状态，那比直接报错难查得多。
 *
 * ## 按钮怎么接（纯元数据，零二开）
 *
 * ```bash
 * php gtsys action add --menu_id=<业务菜单id> --type=16 --action_name=submitApproval \
 *   --name="提交审批" --row_button=1 --row_check=1 --confirm_text="确定提交审批？" \
 *   --config_file=<含 {"service_method":"submitApproval","approval_flow_code":"xxx"} 的 .php> \
 *   --input_schema_file=<含 {"params":[{"field":"id","required":1}]} 的 .php>
 * php gtsys gen view <menu_id> --force
 * ```
 *
 * 交付红线：本类在 extend/base/（交付物），不得引用 app\sys\* / app\api\*（R5）。
 */
class ApprovalAction
{
    /**
     * 行内「提交审批」
     *
     * ⚠ **参数顺序是契约**：type16 的生成产物按 `input_schema.params` 的声明顺序**位置传参**，
     * 行内按钮只声明了一个 `id`，故第一位必须是业务主键、流程编码只能靠动作 config 提供。
     * （实测踩坑：把 $flowCode 放第一位时，生成的 `submitApproval(input('post.id'))`
     * 会把业务 id 当成流程编码 → 报"未找到审批流程定义（code=业务id）"。）
     *
     * @param string $bizId    业务记录主键值（空则取 POST 的 id/ids）
     * @param string $flowCode 流程编码（空则读当前动作 config）
     * @return array{instance_id:string,ext_instance_id:string,status:int}
     * @throws \RuntimeException 上下文推导失败 / 状态守卫不通过 / 引擎侧任一失败
     */
    public static function submit(string $bizId = '', string $flowCode = ''): array
    {
        $flowCode = trim($flowCode) !== '' ? trim($flowCode) : self::flowCodeFromAction();
        if ($flowCode === '') {
            throw new \RuntimeException('未指定审批流程：请在按钮的 config 里配 approval_flow_code，或直接传入流程编码');
        }

        $flow = ApprovalManager::flowByCode($flowCode);

        // 业务行定位：表名与主键列都以**流程定义**为准（它是这条审批链的权威登记处）
        $bizTable = self::resolveBizTable($flow);
        $bizPk    = trim((string) ($flow['biz_pk'] ?? '')) ?: 'id';
        $bizConnect = trim((string) ($flow['biz_connect'] ?? ''));

        $bizId = trim($bizId) !== '' ? trim($bizId) : self::bizIdFromRequest();
        if ($bizId === '') {
            throw new \RuntimeException('未获取到业务记录 id：行内按钮请显式声明 input_schema.params 的 id 参数');
        }
        // 多选（批量）场景：审批是"一单一流程"，多选一律拒绝（避免只给第一条发起、其余静默丢弃）
        if (str_contains($bizId, ',')) {
            throw new \RuntimeException('提交审批一次只能选一条记录（当前传入多条 id）');
        }

        // 状态守卫**不在本层做**：已下沉到 `ApprovalService::submit()`（引擎层），
        // 这样"行内按钮"与"审批中心通用入口"走同一把闸门，不会出现某个入口绕过守卫的缺口。
        // 本层只负责把业务表名/主键推出来，然后交给引擎（引擎拿到 biz_table 后会自己校验）。

        // 显式把 biz_table 传给引擎，避免引擎再次自行推导（两处推导口径不一致会很难查）
        return ApprovalService::submit($flowCode, $bizId, [
            'biz_table' => $bizTable,
            'local_uid' => self::currentUserId(),
        ]);
    }

    /**
     * 行内「查看审批进度」：返回该单据的审批实例与免登录快照链接
     *
     * 无实例时**不抛错**（这是查询语义，单据还没发起审批是正常状态），给空值让前端决定展示什么。
     * 参数顺序同 `submit()`：第一位是 $bizId。
     *
     * @return array{instance_id:string,status:int,status_text:string,result:string,ext_instance_id:string,snapshot_url:string,finish_time:int}
     * @throws \RuntimeException 业务表推导失败
     */
    public static function progress(string $bizId = '', string $flowCode = ''): array
    {
        $empty = [
            'instance_id' => '', 'status' => -1, 'status_text' => '未发起', 'result' => '',
            'ext_instance_id' => '', 'snapshot_url' => '', 'finish_time' => 0,
        ];

        $flowCode = trim($flowCode) !== '' ? trim($flowCode) : self::flowCodeFromAction();
        $bizId    = trim($bizId) !== '' ? trim($bizId) : self::bizIdFromRequest();
        if ($bizId === '' || str_contains($bizId, ',')) {
            return $empty;
        }

        // 流程编码缺省时按"业务表"反查该表的流程定义（查看进度这类动作往往不关心具体是哪条流程）
        if ($flowCode !== '') {
            $flow = ApprovalManager::flowByCode($flowCode);
        } else {
            $bizTable = self::resolveBizTable([]);
            $rows     = ApprovalFlow::where('biz_table', $bizTable)->where('status', 1)->limit(2)->select();
            if (count($rows) !== 1) {
                // 0 条=该表没接审批；多条=有歧义（不猜）
                return $empty;
            }
            $flow = $rows[0]->toArray();
        }

        $instance = ApprovalInstance::where('flow_id', (string) $flow['id'])
            ->where('biz_pk_value', $bizId)
            ->order('create_time', 'desc')
            ->find();
        if (!$instance) {
            return $empty;
        }

        $row    = $instance->toArray();
        $status = (int) ($row['status'] ?? 0);

        // 快照链接按需签发；还没同步过快照时给空串（不阻断"看状态"这个主用途）
        $url = '';
        try {
            $url = (string) ApprovalService::issueSnapshotUrl((string) $row['id'])['url'];
        } catch (\Throwable $e) {
            $url = '';
        }

        return [
            'instance_id'     => (string) $row['id'],
            'status'          => $status,
            'status_text'     => self::statusLabel($status),
            'result'          => (string) ($row['result'] ?? ''),
            'ext_instance_id' => (string) ($row['ext_instance_id'] ?? ''),
            'snapshot_url'    => $url,
            'finish_time'     => (int) ($row['finish_time'] ?? 0),
        ];
    }

    // ─────────────────────────── 上下文推导 ───────────────────────────

    /**
     * 业务逻辑表名：流程定义优先，其次按当前控制器反查菜单
     *
     * @param array $flow 流程定义行（可空数组 = 只走反查）
     * @throws \RuntimeException 两处都取不到时 fail-closed
     */
    public static function resolveBizTable(array $flow): string
    {
        $fromFlow = trim((string) ($flow['biz_table'] ?? ''));
        if ($fromFlow !== '') {
            return $fromFlow;
        }

        $menuTable = self::tableNameFromCurrentMenu();
        if ($menuTable !== '') {
            return $menuTable;
        }

        $controller = self::currentController();
        throw new \RuntimeException(
            "无法确定业务表：流程定义未填 biz_table，且按当前控制器（{$controller}）反查不到菜单/数据表。"
            . '请在该审批流程定义里显式填写「业务表名」'
        );
    }

    /**
     * 按当前请求的控制器反查菜单 → 数据表（逻辑表名）
     *
     * 两级匹配：先用请求原始控制器名（单级 `User`），再用点号形态（多级 `Approval.Connection`），
     * 与 `node_url()` 的控制器归一化口径同源。同一应用下同名控制器不唯一时**返回空**（交回上层报错），
     * 不做"取第一条"这种猜测。
     */
    protected static function tableNameFromCurrentMenu(): string
    {
        $controller = self::currentController();
        if ($controller === '') {
            return '';
        }

        $appId = self::currentAppId();
        if ($appId === '') {
            return '';
        }

        // 大小写不敏感匹配（`LOWER(controller_name)`）：`request()->controller()` 取的是**类名**形态
        // （如 `Approvaldemobiz`），而菜单里录的可能是 `ApprovalDemoBiz` 或 `approvaldemobiz` ——
        // 严格相等匹配会漏（实测踩到：漏了以后流程编码推导为空、反查全失效）。
        // cd_menu 是元数据表（百余行），函数包裹导致的扫表成本可忽略。
        $menuIds = Db::name('menu')
            ->where('app_id', $appId)
            ->whereRaw('LOWER(controller_name) = ?', [strtolower(str_replace('\\', '.', $controller))])
            ->whereNull('delete_time')
            ->limit(2)
            ->column('menu_id');

        // 命中多条 = 歧义（同应用下同名控制器本不该出现），不猜：交回上层报错
        if (count($menuIds) !== 1) {
            return '';
        }

        $tableId = (string) Db::name('menu')->where('menu_id', $menuIds[0])->value('table_id');
        if (trim($tableId) === '') {
            return '';
        }

        $table = Db::name('table')->where('id', $tableId)->whereNull('delete_time')->find();
        return $table ? trim((string) ($table['table_name'] ?? '')) : '';
    }

    /**
     * 当前动作 config 里的 `approval_flow_code`
     *
     * 取法：运行时按"控制器 + 方法 + 菜单"反查 `cd_action`，读 config JSON。
     * 这样按钮配置只需写一次元数据，不必在业务代码里硬编码流程编码。
     */
    protected static function flowCodeFromAction(): string
    {
        $controller = self::currentController();
        $action     = self::currentAction();
        if ($controller === '' || $action === '') {
            return '';
        }

        $appId = self::currentAppId();
        if ($appId === '') {
            return '';
        }

        $candidates = strtolower(str_replace('\\', '.', $controller));
        $menuIds = Db::name('menu')
            ->where('app_id', $appId)
            ->whereRaw('LOWER(controller_name) = ?', [$candidates])
            ->whereNull('delete_time')
            ->column('menu_id');
        if (!$menuIds) {
            return '';
        }

        $row = Db::name('action')
            ->whereIn('menu_id', $menuIds)
            ->where('action_name', $action)
            ->whereNull('delete_time')
            ->find();
        if ($row) {
            $cfg = json_decode((string) ($row['config'] ?? ''), true);
            if (is_array($cfg) && trim((string) ($cfg['approval_flow_code'] ?? '')) !== '') {
                return trim((string) $cfg['approval_flow_code']);
            }
        }

        return '';
    }

    /**
     * 业务记录 id：显式传参之外，按行内按钮的既有契约取 POST 的 id / ids
     */
    protected static function bizIdFromRequest(): string
    {
        if (!function_exists('input')) {
            return '';
        }
        $id  = trim((string) (input('post.id') ?: ''));
        if ($id !== '') {
            return $id;
        }
        return trim((string) (input('post.ids') ?: ''));
    }

    // ─────────────────────────── 请求上下文小工具 ───────────────────────────

    /** 当前请求的控制器名（原样，多级为 `Approval/Connection` 或 `Approval.Connection`） */
    protected static function currentController(): string
    {
        if (!function_exists('app') || !function_exists('request')) {
            return '';
        }
        try {
            return trim((string) request()->controller());
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** 当前请求的动作名（即控制器方法名） */
    protected static function currentAction(): string
    {
        if (!function_exists('request')) {
            return '';
        }
        try {
            return trim((string) request()->action());
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** 当前应用 id（按 app_dir 查，避免跨应用同名控制器串味） */
    protected static function currentAppId(): string
    {
        if (!function_exists('app')) {
            return '';
        }
        try {
            $appDir = trim((string) app('http')->getName());
            if ($appDir === '') {
                return '';
            }
            $row = Db::name('application')->where('app_dir', $appDir)->whereNull('delete_time')->find();
            return $row ? (string) $row['app_id'] : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * 当前登录用户 id
     *
     * 会话键是**应用级**的：admin 应用登录后写 `session('admin')`（见 `app/admin/controller/Login.php`），
     * 故按 `{app_dir}.user_id` 取；兼容 `user_id` 裸键（其它应用/历史写法）。取不到返回空串，
     * 由上层给出"未绑定外部账号"的明确报错，而不是在这里猜一个用户。
     */
    protected static function currentUserId(): string
    {
        if (!function_exists('session')) {
            return '';
        }
        try {
            $appDir = function_exists('app') ? trim((string) app('http')->getName()) : '';
            if ($appDir !== '') {
                $uid = trim((string) session($appDir . '.user_id'));
                if ($uid !== '') {
                    return $uid;
                }
            }
            return trim((string) session('user_id'));
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * 状态码 → 中文（**public**：界面动作/快照页/前端提示共用一处映射，避免各处各写一份）
     */
    public static function statusLabel(int $status): string
    {
        return match ($status) {
            ApprovalService::ST_PENDING  => '审批中',
            ApprovalService::ST_DRAFT    => '待提交',
            ApprovalService::ST_APPROVED => '已通过',
            ApprovalService::ST_REJECTED => '已驳回',
            ApprovalService::ST_REVOKED  => '已撤销',
            ApprovalService::ST_FAILED   => '发起失败',
            default                      => '未知',
        };
    }

    /** JSON 文本 → 数组（非法/空给空数组，配置写坏时退化为"不守卫"而非崩） */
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
