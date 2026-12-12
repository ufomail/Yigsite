<?php

namespace base;

use data\model\Access;
use data\model\Role;
use data\service\PolicyLogService;
use data\service\PolicyService;
use think\facade\Db;

/**
 * 授权决策门面（PDP 入口）
 *
 * ============================================================================
 * ## 为什么要有这个类
 *
 * 授权判定原本分散在 `app/common.php` 的三个全局函数里：
 *   · `has_node()`            —— 视图/控制器，读 session（会话轨道）
 *   · `has_node_for_user()`   —— JWT/API 轨，按 uid 查库
 *   · `data_scope_where()`    —— 行级数据范围，编译成 SQL 片段
 *
 * 三者互不通信，改一处权限规则要在多处同步。本类把它们收成**唯一决策入口**：
 * 三个全局函数保留原签名、内部改为薄转发，于是控制器 16 处调用、视图 340 处
 * `{if has_node()}` 表达式、12 个业务应用里 `data_scope_where()` 的手写调用、
 * 以及全部生成产物，**一行都不用改**。
 *
 * ## 能力阶段
 *
 * | 阶段 | 内容 | 状态 |
 * |---|---|---|
 * | S0 | 三入口收口、行为零变化 | 已落地（2026-11-24） |
 * | S1 | 接 `cd_policy`：subject + action 匹配、deny-overrides、explain | 已落地（2026-11-24） |
 * | S2 | 条件 AST + 行级条件化（resource/condition 两段生效） | 未启动 |
 *
 * ## 求值顺序（S1）
 *
 * ```
 * ① 取启用策略（PolicyService::enabled，按 app 过滤、priority 升序）
 * ② 任一 deny 命中 → 拒绝（deny-overrides，不因 priority 被推翻）
 * ③ 任一 allow 命中 → 放行
 * ④ 无策略命中 → 回落现行 RBAC 节点 + data_scope 档位（双轨，存量零变化）
 * ```
 *
 * **`null` 与 `false` 必须严格区分**：`null` = 策略层没意见、回落；`false` = 明确拒绝。
 * 若把空策略返回成 `false`，未配策略的应用会瞬间失去全部权限。
 *
 * ## 表不存在时的姿态（重要）
 *
 * 派生项目未必跑过 `table import` 建 `cd_policy`。此时 `loadPolicies()` 捕获异常、
 * 返回空策略集 ⇒ 回落现行 RBAC。**这与"策略 JSON 损坏"不同**：坏 JSON 只跳过该条并记
 * `PolicyService::invalidRows()`，不整体拒绝——表缺失是部署形态，不该锁死全站。
 *
 * ## 为什么本类**不加** `declare(strict_types=1)`（刻意为之，勿"修正"）
 *
 * 被转发的三个函数位于 `app/common.php`——那是个**弱类型**文件。若本类声明严格类型，
 * `data_scope_where($field=null)` 一类历史调用会从"转成空串后早退 null"变成抛 `TypeError`。
 *
 * @see \data\service\PolicyService           策略存取与规范化
 * @see \app\sys\command\Policy               CLI（list/add/edit/delete/test/doctor）
 * @see docs/abac-design.md                   设计正文
 * @see docs/abac-s0-checklist.md             S0 改动清单与边界矩阵
 * @author guangtui
 */
final class PolicyGate
{
    /** `cd_policy` 表不存在（派生项目未升级）：本进程内不再重试查询 */
    private static bool $policyTableMissing = false;

    /** 最近一次决策的可解释轨迹（命中策略时非空；回落/未命中时为 []） */
    private static array $explain = [];

    /**
     * 演练模式：为真时不写 `cd_policy_log`
     *
     * 为什么需要：`policy test`（CLI 与后台演练按钮）走的是**真实判定链**，
     * 但它只是"问一下会怎样"，不是真实请求。若不屏蔽，演练一次就落一条 deny，
     * 会让真正的排障日志混入噪声（实测：一次演练 + 一次访问 = 两条一模一样的记录）。
     */
    private static bool $simulating = false;

    /**
     * 页面级判定 · 会话轨道（等价 `has_node()`，S1 叠加策略）
     *
     * 三处必须原样保留的细节（改动即破坏双轨语义）：
     *   ① `role_is_super($roleIds)` **不传第二个参数**——原 `has_node()` 就是这样，
     *      它内部按当前应用取 `login_super_role`；补传 app 会改变多应用场景的结果；
     *   ② `in_array(..., true)` 必须严格比较；
     *   ③ 短路顺序：`$isSuper` 为真时不再调 `role_is_super()`。
     *
     * @param string      $node    节点串（`node_url()` 产物）
     * @param bool        $isSuper 会话里的超管标记
     * @param mixed       $roleIds 会话里的角色值（字符串/数组，原样透传）
     * @param array       $nodes   会话里的节点集合
     * @param mixed       $uid     会话用户主键（S1 新增：供 users 段策略匹配；null=不参与）
     * @param string|null $app     应用目录（S1 新增：应用级策略过滤；null=只看全局策略）
     * @return bool
     */
    public static function allowFromSession(
        string $node,
        bool $isSuper,
        mixed $roleIds,
        array $nodes,
        mixed $uid = null,
        ?string $app = null
    ): bool {
        // ① 策略层
        $hit = self::matchPolicyForNode($node, [
            'is_super' => $isSuper,
            'role_ids' => $roleIds,
            'uid'      => $uid,
        ], $app);
        if ($hit !== null) {
            return $hit;
        }

        // ② 现行逻辑，逐字保留
        if ($isSuper || \role_is_super($roleIds)) {
            return true;
        }
        return in_array($node, $nodes, true);
    }

    /**
     * 页面级判定 · uid 轨道（等价 `has_node_for_user()`，S1 叠加策略）
     *
     * 与会话轨道的**刻意差异**（不许"统一"掉）：
     *   · 超管判定带 `$app`（原函数如此；两条轨道的应用来源本就不同）；
     *   · 节点来源是实时查 `cd_access`，不是会话快照；
     *   · 空 uid / 空节点早退 `false`。
     *
     * @param mixed       $uid  用户主键
     * @param string      $node 节点串
     * @param string|null $app  应用目录；缺省取 login_app_dir()
     * @return bool
     */
    public static function allowForUser(mixed $uid, string $node, ?string $app = null): bool
    {
        $uid = trim((string) $uid);
        if ($uid === '' || $node === '') {
            return false;
        }
        $app = $app !== null ? $app : \login_app_dir();
        if ($app === '') {
            return false;
        }
        $roleIds = \user_role_ids($uid);
        if (!$roleIds) {
            return false;
        }

        // ① 策略层
        $hit = self::matchPolicyForNode($node, [
            'is_super' => false,
            'role_ids' => $roleIds,
            'uid'      => $uid,
        ], $app);
        if ($hit !== null) {
            return $hit;
        }

        // ② 现行逻辑
        if (\role_is_super($roleIds, $app)) {
            return true;
        }
        return Access::whereIn('role_id', $roleIds)
            ->where('purviewval', $node)
            ->whereNull('delete_time')
            ->count() > 0;
    }

    /**
     * 行级数据范围（等价 `data_scope_where()`）
     *
     * 整体搬迁自 `app/common.php::data_scope_where()`，五种档位语义与全部 fail-closed
     * 分支必须保持：**未知值一律按最严格处理，绝不回落成"不限"**。
     *
     * S1 **未接策略**：行级仍是纯档位判定；S2 条件 AST 落地后才在此前置策略条件。
     *
     * @param string      $field   归属列名（生成期来自 cd_table.data_scope_field）
     * @param string|null $app     应用目录；缺省取当前应用
     * @param string|null $connect 目标表所在连接；非默认连接时子查询要限库名
     * @param mixed       $uid     显式用户主键（测试/跨用户任务用）
     * @return mixed null=不限；[字段, '=', 值]=等值；Raw=子查询
     */
    public static function rowCondition(string $field, ?string $app = null, ?string $connect = null, mixed $uid = null): mixed
    {
        $field = trim($field);
        if ($field === '' || preg_match('/^[A-Za-z0-9_]{1,64}$/', $field) !== 1) {
            return null;
        }

        // 多租户模式（2026-11-24）：`data_scope_field=tenant_id` 的表**无条件**先加租户谓词，
        // 角色档位只在本租户内再收窄。没有这一段，角色 0=全部 会直接跨租户漏数据。
        $multiTenant   = \function_exists('tenant_is_multi') && \tenant_is_multi();
        $isTenantField = $field === 'tenant_id';

        $app = $app !== null ? $app : \login_app_dir();
        if ($app === '') {
            // CLI / 队列无应用上下文：multi 下租户表必须由调用方显式给租户，不能"不限"
            return ($multiTenant && $isTenantField) ? \raw('1 = 0') : null;
        }

        // 当前用户主键：显式参数 → 会话 → JWT 请求上下文（api 段无会话）
        if ($uid === null || trim((string) $uid) === '') {
            $cfgUid = \app_login_cfg($app);
            $uid = \session($app . '.' . $cfgUid['login_pk']);
            if (empty($uid)) {
                try {
                    $req = \request();
                    if (!empty($req->uid)) {
                        $uid = $req->uid;
                    }
                } catch (\Throwable $e) {
                    // CLI / 无 HTTP 请求上下文：保持"未登录不限"的历史口径
                }
            }
        }
        if (is_string($uid)) {
            $uid = trim($uid);
        }
        $uidStr = (string) $uid;

        // 客户端凭证不是自然人身份，行级无法判定归属 ⇒ fail closed
        if (str_starts_with($uidStr, 'c:')) {
            return \raw('1 = 0');
        }

        // ⚠ 用 empty 而非 <=0：ULID 会话值与 0 比较无意义
        if (empty($uidStr)) {
            // 未登录：multi 下租户表不能"不限"
            return ($multiTenant && $isTenantField) ? \raw('1 = 0') : null;
        }

        $roleIds = \user_role_ids($uid);
        if (\role_is_super($roleIds, $app)) {
            if ($multiTenant && $isTenantField) {
                // 应用超管不等于平台管理员：只有在 cd_user_platform 有授权时才跨租户
                return \current_platform_ids($app) === []
                    ? self::tenantCondition($field, $app, $connect)
                    : null;
            }
            return null; // 超管不限（行级 allow 策略也不应缩小超管的可见范围）
        }
        if (!$roleIds) {
            return ($multiTenant && $isTenantField) ? self::tenantCondition($field, $app, $connect) : null;
        }

        // S2：行级策略优先于档位（allow 定义"能看见哪些行"；无条件/deny 型被 PolicyService 过滤掉）
        $policyCond = self::policyRowCondition($field, $app, $uid, $roleIds);
        if ($policyCond !== null) {
            return $policyCond;
        }

        $scopes = Role::whereIn('role_id', $roleIds)
            ->whereNull('delete_time')
            ->column('data_scope');
        if (!$scopes) {
            // 2026-12-03：**有角色关联但角色查不到**（已软删 / 被清理）—— 这是配置残缺，**不同于"无角色"**。
            // 走到这里说明 `cd_user_role` 里有行、但这些角色在 `cd_role` 里查不到（或已软删）。
            // 该账号登录会话里的权限节点可能仍在（登录时算好的），若在此回落"不限"就是**越权**；
            // 故 fail closed（宁可看不到数据、现象显眼会被报障）。租户归属列仍按租户口径收口。
            return ($multiTenant && $isTenantField)
                ? self::tenantCondition($field, $app, $connect)
                : \raw('1 = 0');
        }

        // 多角色取最宽松：0 全部 > 4 本平台 > 3 本租户 > 1 本角色 > 2 本人
        // ⚠ 不能直接 min() 数值：档位编号是历史顺序（1 本角色 早于 3 本租户）
        $rankOf = static function (int $v): int {
            return match ($v) {
                0       => 0,
                4       => 1,
                3       => 2,
                1       => 3,
                default => 4,   // 本人及其它未知值按最严格处理
            };
        };
        $scope = 0;
        $best  = PHP_INT_MAX;
        foreach ($scopes as $rawScope) {
            $v = (int) $rawScope;
            $r = $rankOf($v);
            if ($r < $best) {
                $best  = $r;
                $scope = $v;
            }
        }

        // 多租户：租户表在角色档位之前先按租户收口。4=本平台保留跨租户；0/1/2/3 一律先限本租户。
        if ($multiTenant && $isTenantField && $scope !== 4) {
            return self::tenantCondition($field, $app, $connect);
        }

        if ($scope === 4) {
            // 本平台：平台下所有租户的数据（平台维度在元数据库，故子查询恒用默认库名）
            $platformIds = \current_platform_ids($app);
            if ($platformIds === []) {
                return \raw('1 = 0'); // 未绑平台 fail closed
            }
            $platformIn = implode(',', array_map(
                static fn ($v): string => "'" . addslashes((string) $v) . "'",
                $platformIds
            ));
            $tenantTable = Db::name('tenant')->getTable();
            $qualified   = null;
            if ($connect !== null && trim($connect) !== ''
                && DataSource::driver($connect) !== 'sqlite') {
                $metaDb = trim((string) (DataSource::configOf(null)['database'] ?? ''));
                if ($metaDb !== '') {
                    $qualified = $metaDb . '.' . $tenantTable;
                }
            }
            return \raw('`' . $field . '` IN (SELECT tenant_id FROM `' . ($qualified ?? $tenantTable) . '`'
                . " WHERE platform_id IN ({$platformIn}) AND delete_time IS NULL)");
        }
        if ($scope === 3) {
            return self::tenantCondition($field, $app, $connect);
        }
        if ($scope >= 2) {
            return [$field, '=', $uid]; // 本人（`>=2` 是历史容错，勿收窄成 `=== 2`）
        }
        if ($scope === 1) {
            // 本角色：归属用户属于当前用户的任一角色（中间表子查询）
            $pivot = Db::name('user_role')->getTable();
            // 跨库时必须限定**默认库名**（cd_user_role 是系统表，权威副本在元数据库）
            $qualified = null;
            if ($connect !== null && trim($connect) !== ''
                && DataSource::driver($connect) !== 'sqlite') {
                $metaDb = trim((string) (DataSource::configOf(null)['database'] ?? ''));
                if ($metaDb !== '') {
                    $qualified = $metaDb . '.' . $pivot;
                }
            }
            // 主键原生类型透传：ULID 角色 id 不得 intval（会压成 1 → 范围放大）
            $roleIn = implode(',', array_map(static fn ($v) => "'" . addslashes((string) $v) . "'", $roleIds));
            return \raw('`' . $field . '` IN (SELECT user_id FROM `' . ($qualified ?? $pivot) . '` WHERE role_id IN (' . $roleIn . ') AND delete_time IS NULL)');
        }
        return null; // 0 = 全部
    }

    /**
     * 租户谓词（multi 模式与 data_scope=3 共用）
     *
     * 非默认连接分两种：旧库纳管（翻 legacy id）/ 新平台库（owner 即 ULID）；
     * 未绑租户一律 fail closed（1 = 0），绝不回落成"不限"。
     *
     * @return array|\think\db\Raw
     */
    private static function tenantCondition(string $field, string $app, ?string $connect): mixed
    {
        if ($connect !== null && trim($connect) !== '') {
            $legacyId = \current_tenant_legacy_id(trim($connect), $app);
            if ($legacyId !== '') {
                return [$field, '=', $legacyId];
            }
            // 非 `_local` 按旧库处理 ⇒ fail closed（owner 是 int 型，拿 ULID 匹配必然 0 行）
            if (!preg_match('/_local$/', trim($connect))) {
                return \raw('1 = 0');
            }
            $tenantId = \current_tenant_id($app);
            return $tenantId !== '' ? [$field, '=', $tenantId] : \raw('1 = 0');
        }

        $tenantId = \current_tenant_id($app);
        return $tenantId !== '' ? [$field, '=', $tenantId] : \raw('1 = 0');
    }

    /**
     * 字段级判定（S3 才实现）
     *
     * 现行字段级权限只在 `protocol\FieldPolicy` 里，四段产物零引用，故不接线。
     *
     * @return bool 恒 true（不改变任何现存行为）
     */
    public static function fieldAllowed(string $table, string $field, array $subject): bool
    {
        return true;
    }

    /**
     * 最近一次决策的可解释轨迹
     *
     * 命中策略时返回 `['node','effect','policy','priority']`；回落/未命中返回 `[]`。
     * **这是排障唯一手段**：行级被 `1 = 0` 拦掉时，日志要能区分"策略拒绝"与"档位/租户问题"。
     *
     * @return array
     */
    public static function explain(): array
    {
        return self::$explain;
    }

    /** 清可解释轨迹（长进程 / 测试用） */
    public static function resetExplain(): void
    {
        self::$explain = [];
    }

    /** 进入演练模式（不写决策日志）；配对调用 endSimulation() */
    public static function beginSimulation(): void
    {
        self::$simulating = true;
    }

    /** 退出演练模式 */
    public static function endSimulation(): void
    {
        self::$simulating = false;
    }

    /** 写决策日志的唯一入口（演练模式短路，其余情况转 PolicyLogService） */
    private static function logDeny(array $entry): void
    {
        if (self::$simulating) {
            return;
        }
        PolicyLogService::record($entry);
    }

    // ── 内部：策略匹配 ────────────────────────────────────────────────────

    /**
     * 取启用策略（表不存在时静默回落为空）
     *
     * @return array<int,array<string,mixed>>
     */
    private static function loadPolicies(?string $app = null): array
    {
        if (self::$policyTableMissing) {
            return [];
        }
        try {
            return PolicyService::enabled($app);
        } catch (\Throwable $e) {
            // 派生项目没建 cd_policy：策略层不介入，回落现行 RBAC（不是拒绝）
            self::$policyTableMissing = true;
            return [];
        }
    }

    /**
     * 按节点匹配策略
     *
     * 返回值语义是**三态**，不能拍平成 bool：
     *   · `null`  —— 策略层没意见 ⇒ 调用方回落现行逻辑
     *   · `true`  —— 明确放行
     *   · `false` —— 明确拒绝（deny-overrides，不因 priority 被推翻）
     *
     * @param array       $subject `['is_super'=>bool, 'role_ids'=>mixed, 'uid'=>mixed]`
     * @return bool|null
     */
    private static function matchPolicyForNode(string $node, array $subject, ?string $app): ?bool
    {
        self::$explain = [];

        $policies = self::loadPolicies($app);
        if ($policies === []) {
            return null;
        }

        $action = self::actionOf($node);
        $deny   = null;
        $allow  = null;

        foreach ($policies as $p) {
            if (!self::subjectMatches($p['subject'], $subject)) {
                continue;
            }
            if (!self::actionMatches($p['action'], $node, $action)) {
                continue;
            }
            // S2：条件段（页面级 resource = 节点派生属性，env = 应用/来源端）
            if (!self::conditionMatches($p['condition'], $subject, $node, $app)) {
                continue;
            }
            if ((int) $p['effect'] === PolicyService::EFFECT_DENY) {
                if ($deny === null || (int) $p['priority'] < (int) $deny['priority']) {
                    $deny = $p;
                }
            } elseif ($allow === null || (int) $p['priority'] < (int) $allow['priority']) {
                $allow = $p;
            }
        }

        if ($deny !== null) {
            self::$explain = [
                'node'     => $node,
                'effect'   => 'deny',
                'policy'   => (string) $deny['code'],
                'priority' => (int) $deny['priority'],
            ];
            // 可解释性：deny 必须留痕（用户说"打不开"时，日志要能指出是哪条策略）
            self::logDeny([
                'uid'         => (string) ($subject['uid'] ?? ''),
                'node'        => $node,
                'scope'       => 'node',
                'effect'      => 'deny',
                'policy_code' => (string) $deny['code'],
                'policy_id'   => (string) ($deny['id'] ?? ''),
                'app_dir'     => (string) ($app ?? ''),
                'channel'     => self::channel(),
            ]);
            return false;
        }
        if ($allow !== null) {
            self::$explain = [
                'node'     => $node,
                'effect'   => 'allow',
                'policy'   => (string) $allow['code'],
                'priority' => (int) $allow['priority'],
            ];
            return true;
        }

        return null; // 未命中：explain 保持空
    }

    /**
     * 主体段匹配
     *
     * 语义（与 docs/abac-design.md §4.3 一致）：
     *   · 空对象 = 不限制主体
     *   · `all=true` = 不限制（显式声明，供内置策略用）
     *   · 同一对象内多个键是 **AND**；键内数组是 **OR**
     *   · `roles` 与 `role_ids` 求交集；`users` 与 `uid` 精确相等
     */
    private static function subjectMatches(array $spec, array $subject): bool
    {
        if ($spec === []) {
            return true;
        }
        if (!empty($spec['all'])) {
            return true;
        }

        if (array_key_exists('is_super', $spec)) {
            if ((bool) $spec['is_super'] !== (bool) ($subject['is_super'] ?? false)) {
                return false;
            }
        }

        if (!empty($spec['roles'])) {
            $owned = self::subjectRoleIds($subject);
            $want  = array_map('strval', (array) $spec['roles']);
            if (array_intersect($want, $owned) === []) {
                return false;
            }
        }

        if (!empty($spec['users'])) {
            $uid = trim((string) ($subject['uid'] ?? ''));
            if ($uid === '') {
                return false; // 会话轨道没带 uid 时，users 段策略不命中（保守）
            }
            $want = array_map('strval', (array) $spec['users']);
            if (!in_array($uid, $want, true)) {
                return false;
            }
        }

        return true;
    }

    /** 主体角色 ID 列表（统一走全局 `role_ids()` 解析，禁止各处 explode） */
    private static function subjectRoleIds(array $subject): array
    {
        $raw = $subject['role_ids'] ?? [];
        if (function_exists('role_ids')) {
            return array_map('strval', \role_ids($raw));
        }
        if (is_array($raw)) {
            return array_map('strval', $raw);
        }
        $raw = trim((string) $raw);
        return $raw === '' ? [] : array_map('strval', explode(',', $raw));
    }

    /**
     * 动作段匹配
     *
     * · `nodes` 为空 = 不限定节点；非空则节点必须命中其一（末尾 `*` 前缀匹配）
     * · `actions` 为空 = 不限定动作；非空则节点最后一段必须命中其一
     * · 两段是 **AND**
     */
    private static function actionMatches(array $spec, string $node, string $action): bool
    {
        if ($spec === []) {
            return true;
        }

        if (!empty($spec['nodes'])) {
            $hit = false;
            foreach ((array) $spec['nodes'] as $pattern) {
                if (self::nodeMatches($node, (string) $pattern)) {
                    $hit = true;
                    break;
                }
            }
            if (!$hit) {
                return false;
            }
        }

        if (!empty($spec['actions'])) {
            $want = array_map(static fn ($v): string => strtolower((string) $v), (array) $spec['actions']);
            if (!in_array(strtolower($action), $want, true)) {
                return false;
            }
        }

        return true;
    }

    /** 节点匹配：末尾 `*` 为前缀匹配，其余严格相等（两端已由 PolicyService 校验格式） */
    private static function nodeMatches(string $node, string $pattern): bool
    {
        $node    = strtolower($node);
        $pattern = strtolower(trim($pattern));
        if ($pattern === '') {
            return false;
        }
        if (str_ends_with($pattern, '*')) {
            return str_starts_with($node, substr($pattern, 0, -1));
        }
        return $node === $pattern;
    }

    // ── 内部：条件段与行级策略（S2） ─────────────────────────────────────

    /** 页面级条件：resource = 节点派生属性，env = 应用 / 来源端 */
    private static function conditionMatches(array $condition, array $subject, string $node, ?string $app): bool
    {
        if ($condition === []) {
            return true;
        }
        try {
            return PolicyCondition::evaluate(
                $condition,
                self::enrichSubject($subject, $app),
                self::nodeResource($node),
                ['app_dir' => (string) ($app ?? ''), 'channel' => self::channel()]
            );
        } catch (\Throwable $e) {
            // 条件求值失败 ⇒ 该条策略不命中（不是整体拒绝）；坏策略由 doctor 兜底
            return false;
        }
    }

    /** 节点串 → 页面级资源属性（供 condition 引用 resource.node / app / controller / action） */
    private static function nodeResource(string $node): array
    {
        $parts = explode('/', strtolower($node));
        return [
            'node'       => strtolower($node),
            'app'        => $parts[0] ?? '',
            'controller' => $parts[1] ?? '',
            'action'     => count($parts) >= 3 ? (string) end($parts) : 'index',
        ];
    }

    /**
     * 补全主体属性（条件里可能引用 subject.tenant_id / platform_ids / app_dir）
     *
     * 只在策略**带条件**时走到这里；无条件的策略不触发这两次查询。
     */
    private static function enrichSubject(array $subject, ?string $app): array
    {
        $appDir = (string) ($app ?? '');
        $subject['app_dir'] = $subject['app_dir'] ?? $appDir;

        if (!array_key_exists('tenant_id', $subject)) {
            try {
                $subject['tenant_id'] = $appDir !== '' ? \current_tenant_id($appDir) : '';
            } catch (\Throwable $e) {
                $subject['tenant_id'] = '';
            }
        }
        if (!array_key_exists('platform_ids', $subject)) {
            try {
                $subject['platform_ids'] = $appDir !== '' ? \current_platform_ids($appDir) : [];
            } catch (\Throwable $e) {
                $subject['platform_ids'] = [];
            }
        }
        return $subject;
    }

    /** 请求来源端（条件里可引用 env.channel） */
    private static function channel(): string
    {
        try {
            return !empty(\request()->uid) ? 'api' : 'web';
        } catch (\Throwable $e) {
            return 'cli';
        }
    }

    /**
     * 行级策略编译（S2）
     *
     * 语义：`PolicyService::rowPolicies()` 已过滤掉"无条件 / deny 型"，这里只处理
     * "allow + 有 condition"的那一条（多条取 priority 最小，doctor 提示）。
     *
     * 编译失败必须 **fail closed**（`1 = 0`），绝不回落成"不限"。
     *
     * @return \think\db\Raw|null null = 没有行级策略，交给档位逻辑
     */
    private static function policyRowCondition(string $field, string $app, mixed $uid, array $roleIds): ?\think\db\Raw
    {
        $policies = PolicyService::rowPolicies($app, $field);
        if ($policies === []) {
            return null;
        }

        $subject = ['uid' => (string) $uid, 'role_ids' => $roleIds, 'is_super' => false];

        // 行级策略同样受 subject 段约束（"只对某角色生效的行级过滤"是常见诉求）
        $p = null;
        foreach ($policies as $candidate) {
            if (self::subjectMatches($candidate['subject'], $subject)) {
                $p = $candidate;
                break;
            }
        }
        if ($p === null) {
            return null;
        }

        try {
            $raw = PolicyCondition::compileSql($p['condition'], [
                'subject'   => self::enrichSubject($subject, $app),
                'owner_col' => $field,
            ]);
        } catch (\Throwable $e) {
            self::$explain = [
                'scope'   => 'row',
                'field'   => $field,
                'effect'  => 'deny',
                'policy'  => (string) $p['code'],
                'reason'  => 'condition 编译失败：' . $e->getMessage(),
            ];
            // fail-closed 也要留痕：行级"看不到数据"是最难排的一类问题
            self::logDeny([
                'uid'         => (string) $uid,
                'scope'       => 'row',
                'effect'      => 'deny',
                'policy_code' => (string) $p['code'],
                'policy_id'   => (string) ($p['id'] ?? ''),
                'owner_field' => $field,
                'reason'      => 'condition 编译失败：' . $e->getMessage(),
                'app_dir'     => $app,
                'channel'     => self::channel(),
            ]);
            return Db::raw('1 = 0');
        }

        if ($raw === null) {
            return null;
        }

        self::$explain = [
            'scope'    => 'row',
            'field'    => $field,
            'effect'   => 'allow',
            'policy'   => (string) $p['code'],
            'priority' => (int) $p['priority'],
        ];
        return $raw;
    }

    /** 节点串的最后一段（动作名）；无 `/` 时按 index */
    private static function actionOf(string $node): string
    {
        $pos = strrpos($node, '/');
        return $pos === false ? 'index' : substr($node, $pos + 1);
    }
}
