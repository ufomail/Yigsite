<?php

namespace data\service;

use base\PolicyCondition;
use data\model\Policy;
use think\facade\Db;

/**
 * 授权策略服务（cd_policy，2026-11-24 S1）
 *
 * ============================================================================
 * ## 职责边界
 *
 * 本类只做「策略的**存取与规范化**」，**不做授权判定**：
 *   · 运行期判定在 `base\PolicyGate`（它调 `enabled()` 拿策略集，再自己匹配）；
 *   · CLI 在 `app\sys\command\Policy`（它调本类的 CRUD）。
 *
 * 这么分的原因：判定要能在没有 HTTP 上下文（CLI / 队列 / 单测）里跑，
 * 而 CRUD 需要参数校验与角色名解析——两者的依赖方向相反，混在一起会互相拖累。
 *
 * ## S1 的匹配范围（写在这里，避免读代码猜）
 *
 * | 段 | S1 | 说明 |
 * |---|---|---|
 * | subject | ✅ | roles / users / is_super / all |
 * | action | ✅ | nodes（末尾 `*` 通配）/ actions |
 * | resource | — | S2：行级条件化时才参与 |
 * | condition | — | S2：条件 AST |
 *
 * ## 删除口径
 *
 * `code` 有唯一索引，**软删行仍占键位**（cd_access 的教训）⇒ 删除一律物理删。
 * 故 `delete()` 用 `Db::name()->delete()`，不用模型的 `SoftDelete`。
 *
 * @see \base\PolicyGate
 * @author guangtui
 */
class PolicyService
{
    /** 效果：放行 */
    public const EFFECT_ALLOW = 1;
    /** 效果：拒绝 */
    public const EFFECT_DENY = 2;

    /** 最近一次 `enabled()` 跳过的坏行（`doctor()` 与 explain 用） */
    private static array $invalidRows = [];

    /** 本应用策略集缓存（key = app_dir；CLI 长进程内也安全，改策略后需显式 clearCache） */
    private static array $cache = [];

    // ── 运行期读取 ────────────────────────────────────────────────────────

    /**
     * 取启用策略（已解析 JSON、按优先级升序）
     *
     * 应用过滤口径：`app_id` 为空 = 全局策略（对所有应用生效）；
     * 非空则只对该应用生效（`$appDir` 为空时只看全局）。
     *
     * @param string|null $appDir 应用目录（如 sys / admin）；空 = 只看全局策略
     * @return array<int,array<string,mixed>> 解析后的策略行
     */
    public static function enabled(?string $appDir = null): array
    {
        $key = (string) $appDir;
        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }

        self::$invalidRows = [];
        $appId = self::appIdOf($appDir);

        $rows = Db::name('policy')
            ->where('status', 1)
            ->whereNull('delete_time')
            ->where(function ($q) use ($appId) {
                $q->whereNull('app_id')->whereOr('app_id', '');
                if ($appId !== '') {
                    $q->whereOr('app_id', $appId);
                }
            })
            ->order('priority asc')
            ->select()
            ->toArray();

        $out = [];
        foreach ($rows as $row) {
            $parsed = self::parseRow($row);
            if ($parsed === null) {
                // 坏 JSON 的策略**跳过**（记入 invalidRows 供 doctor / explain）；
                // 不整体 deny —— 一条坏策略不该锁死全站
                self::$invalidRows[] = (string) ($row['code'] ?? $row['id'] ?? '?');
                continue;
            }
            $out[] = $parsed;
        }

        return self::$cache[$key] = $out;
    }

    /** 最近一次 `enabled()` 跳过的坏策略 code 列表 */
    public static function invalidRows(): array
    {
        return self::$invalidRows;
    }

    /**
     * 取某归属列上的**行级策略**（S2）
     *
     * 行级策略用 `resource_json.owner_field` 定位作用列（不是表名）：
     * `data_scope_where($field)` 只拿得到列名、拿不到表名，按表匹配会失配。
     *
     * 语义（S2 刻意做窄）：
     *   · 只支持 `effect=allow`（定义"能看见哪些行"）；deny 行级策略由 doctor 提示不支持；
     *   · 无条件（condition 为空）的行级策略**不生效**——那等于放开整表，不如不配；
     *   · 多条命中时只取 `priority` 最小的一条（其余由 doctor 提示），不做 OR 合并。
     *
     * @param string|null $appDir    应用目录
     * @param string      $ownerField 归属列名（`cd_table.data_scope_field` 的值）
     * @return array<int,array<string,mixed>> 按 priority 升序
     */
    public static function rowPolicies(?string $appDir, string $ownerField): array
    {
        $ownerField = strtolower(trim($ownerField));
        if ($ownerField === '') {
            return [];
        }

        $out = [];
        foreach (self::enabled($appDir) as $p) {
            if (($p['resource']['owner_field'] ?? '') !== $ownerField) {
                continue;
            }
            if ((int) $p['effect'] !== self::EFFECT_ALLOW) {
                continue;
            }
            if (($p['condition'] ?? []) === []) {
                continue;
            }
            $out[] = $p;
        }

        usort($out, static fn (array $a, array $b): int => (int) $a['priority'] <=> (int) $b['priority']);
        return $out;
    }

    /** 清缓存（CLI 写完策略、或长进程内需要即时生效时调用） */
    public static function clearCache(): void
    {
        self::$cache = [];
        self::$invalidRows = [];
    }

    // ── CRUD ─────────────────────────────────────────────────────────────

    /**
     * 列表（CLI / 排障用）
     *
     * @param array{app_dir?:string,status?:int,effect?:int} $filter
     * @return array<int,array<string,mixed>>
     */
    public static function list(array $filter = []): array
    {
        $q = Db::name('policy')->whereNull('delete_time');
        if (!empty($filter['app_dir'])) {
            $q->where('app_id', self::appIdOf((string) $filter['app_dir']));
        }
        if (isset($filter['status']) && $filter['status'] !== '') {
            $q->where('status', (int) $filter['status']);
        }
        if (isset($filter['effect']) && $filter['effect'] !== '') {
            $q->where('effect', (int) $filter['effect']);
        }
        return $q->order('priority asc, code asc')->select()->toArray();
    }

    /** 按 id 或 code 取一行（未软删） */
    public static function find(string $idOrCode): ?array
    {
        $idOrCode = trim($idOrCode);
        if ($idOrCode === '') {
            return null;
        }
        $row = Db::name('policy')->where('id', $idOrCode)->whereNull('delete_time')->find();
        if (!$row) {
            $row = Db::name('policy')->where('code', $idOrCode)->whereNull('delete_time')->find();
        }
        return $row ?: null;
    }

    /**
     * 库内行 → 表单规格（CLI `edit` 与后台表单共用，避免两套解析漂移）
     *
     * 返回的键与 `normalizeSpec()` 接受的键一致；`app_id` 转回 `app_dir`（可移植）。
     *
     * @return array<string,mixed>
     */
    public static function toSpec(array $row): array
    {
        $subject   = json_decode((string) ($row['subject_json'] ?? ''), true);
        $action    = json_decode((string) ($row['action_json'] ?? ''), true);
        $resource  = json_decode((string) ($row['resource_json'] ?? ''), true);
        $condition = json_decode((string) ($row['condition_json'] ?? ''), true);
        $subject   = is_array($subject) ? $subject : [];
        $action    = is_array($action) ? $action : [];
        $resource  = is_array($resource) ? $resource : [];
        $condition = is_array($condition) ? $condition : [];

        $appDir = '';
        if (!empty($row['app_id'])) {
            $appDir = (string) Db::name('application')->where('app_id', $row['app_id'])->value('app_dir');
        }

        return [
            'code'        => (string) ($row['code'] ?? ''),
            'name'        => (string) ($row['name'] ?? ''),
            'effect'      => (int) ($row['effect'] ?? 1) === self::EFFECT_DENY ? 'deny' : 'allow',
            'nodes'       => $action['nodes'] ?? [],
            'actions'     => $action['actions'] ?? [],
            'roles'       => $subject['roles'] ?? [],
            'users'       => $subject['users'] ?? [],
            'is_super'    => array_key_exists('is_super', $subject) ? ((bool) $subject['is_super'] ? 1 : 0) : '',
            'all_subject' => !empty($subject['all']) ? 1 : 0,
            'owner_field' => (string) ($resource['owner_field'] ?? ''),
            'condition'   => $condition,
            'priority'    => (int) ($row['priority'] ?? 100),
            'status'      => (int) ($row['status'] ?? 1),
            'app_dir'     => $appDir,
            'note'        => (string) ($row['note'] ?? ''),
        ];
    }

    /**
     * 表单/CLI 展示用：把角色 ID 列表转成**名字**（编辑页直接显示名字，保存时再解析回 ID）
     *
     * @param string[] $ids
     * @return string[]
     */
    public static function roleNames(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        return array_values(Db::name('role')
            ->whereIn('role_id', array_map('strval', $ids))
            ->whereNull('delete_time')
            ->column('name'));
    }

    /** 同上：用户 ID → 用户名 */
    public static function userNameList(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        return array_values(Db::name('user')
            ->whereIn('user_id', array_map('strval', $ids))
            ->whereNull('delete_time')
            ->column('user'));
    }

    /**
     * 新增策略
     *
     * @param array $spec 见 `normalizeSpec()` 接受的键
     * @return string 新策略 id
     * @throws \InvalidArgumentException 校验失败
     */
    public static function add(array $spec): string
    {
        $data = self::normalizeSpec($spec);

        // code 唯一性（含软删行：唯一索引不认软删，提前给出人话错误）
        $exists = Db::name('policy')->where('code', $data['code'])->find();
        if ($exists) {
            throw new \InvalidArgumentException('策略键已存在：' . $data['code']);
        }

        $id = \base\Ulid::generate();
        $now = time();
        Policy::create($data + [
            'id'          => $id,
            'create_time' => $now,
            'update_time' => $now,
            'is_sys'      => (int) ($spec['is_sys'] ?? 0),
        ]);

        self::clearCache();
        return $id;
    }

    /**
     * 修改策略（`$spec` 为**完整**规格；CLI 负责先 find → 合并）
     *
     * @throws \InvalidArgumentException 策略不存在 / 校验失败
     */
    public static function update(string $idOrCode, array $spec): void
    {
        $row = self::find($idOrCode);
        if (!$row) {
            throw new \InvalidArgumentException('策略不存在：' . $idOrCode);
        }
        $data = self::normalizeSpec($spec);

        $conflict = Db::name('policy')->where('code', $data['code'])->where('id', '<>', $row['id'])->find();
        if ($conflict) {
            throw new \InvalidArgumentException('策略键已被其它策略占用：' . $data['code']);
        }

        $data['update_time'] = time();
        Policy::update($data, ['id' => $row['id']]);
        self::clearCache();
    }

    /** 物理删除（`code` 唯一索引不认软删，见类注释） */
    public static function delete(string $idOrCode): bool
    {
        $row = self::find($idOrCode);
        if (!$row) {
            return false;
        }
        Db::name('policy')->where('id', $row['id'])->delete();
        self::clearCache();
        return true;
    }

    // ── 规范化与校验 ─────────────────────────────────────────────────────

    /**
     * 把"扁平规格"规范化为可落库的列数组
     *
     * 接受键：
     *   code / name / effect(allow|deny|1|2) / nodes(数组|逗号串) / actions /
     *   roles / users / is_super / all_subject / priority / status / app_dir / note
     *
     * @throws \InvalidArgumentException
     */
    public static function normalizeSpec(array $spec): array
    {
        $code = strtolower(trim((string) ($spec['code'] ?? '')));
        if (!preg_match('/^[a-z][a-z0-9_]{1,63}$/', $code)) {
            throw new \InvalidArgumentException('策略键非法：只允许小写字母开头的字母/数字/下划线，长度 2~64（收到：' . $code . '）');
        }

        $effectRaw = $spec['effect'] ?? self::EFFECT_ALLOW;
        $effect = match (true) {
            $effectRaw === 'deny', (int) $effectRaw === self::EFFECT_DENY => self::EFFECT_DENY,
            $effectRaw === 'allow', (int) $effectRaw === self::EFFECT_ALLOW => self::EFFECT_ALLOW,
            default => throw new \InvalidArgumentException('effect 只接受 allow / deny（收到：' . var_export($effectRaw, true) . '）'),
        };

        $nodes   = self::splitList($spec['nodes'] ?? []);
        $actions = self::splitList($spec['actions'] ?? []);
        $roles   = self::splitList($spec['roles'] ?? []);
        $users   = self::splitList($spec['users'] ?? []);

        // 主体：未填任何一项 = 不限制（等价 all）
        $subject = [];
        if ($roles !== []) {
            $subject['roles'] = self::resolveRoles($roles, $spec['app_dir'] ?? null);
        }
        if ($users !== []) {
            $subject['users'] = self::resolveUsers($users);
        }
        if (array_key_exists('is_super', $spec) && $spec['is_super'] !== '' && $spec['is_super'] !== null) {
            $subject['is_super'] = (bool) (int) $spec['is_super'];
        }
        if (!empty($spec['all_subject'])) {
            $subject['all'] = true;
        }

        $action = [];
        if ($nodes !== []) {
            $action['nodes'] = self::normalizeNodes($nodes);
        }
        if ($actions !== []) {
            $action['actions'] = array_map('strtolower', $actions);
        }

        // 资源段（S2）：行级策略用 owner_field 定位作用列；页面级不使用
        $resource = [];
        if (!empty($spec['owner_field'])) {
            $ownerField = strtolower(trim((string) $spec['owner_field']));
            if (preg_match('/^[a-z0-9_]{1,64}$/', $ownerField) !== 1) {
                throw new \InvalidArgumentException('owner_field 非法（只允许小写字母/数字/下划线）：' . $ownerField);
            }
            $resource['owner_field'] = $ownerField;
        }

        // 条件段（S2）：保存期就校验 AST，错声明绝不落库
        $condition = [];
        if (!empty($spec['condition'])) {
            $raw = $spec['condition'];
            if (is_string($raw)) {
                $decoded = json_decode($raw, true);
                if (!is_array($decoded)) {
                    throw new \InvalidArgumentException('condition 不是合法 JSON：' . $raw);
                }
                $raw = $decoded;
            }
            if (!is_array($raw)) {
                throw new \InvalidArgumentException('condition 必须是 JSON 对象或数组');
            }
            $condition = PolicyCondition::normalize($raw);
        }

        return [
            'code'           => $code,
            'name'           => (string) ($spec['name'] ?? $code),
            'effect'         => $effect,
            'subject_json'   => json_encode($subject, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'action_json'    => json_encode($action, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'resource_json'  => json_encode($resource, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'condition_json' => json_encode($condition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'priority'       => (int) ($spec['priority'] ?? 100),
            'status'         => (int) ($spec['status'] ?? 1),
            'app_id'         => self::appIdOf($spec['app_dir'] ?? null),
            'note'           => (string) ($spec['note'] ?? ''),
        ];
    }

    /**
     * 体检：列出"配了但不会生效"的策略（S1 范围外的段、坏 JSON、空动作）
     *
     * @return array<int,array{code:string,issue:string}>
     */
    public static function doctor(): array
    {
        $issues = [];
        $rows = self::list();

        foreach ($rows as $row) {
            $code = (string) ($row['code'] ?? $row['id']);

            foreach (['subject_json', 'action_json', 'resource_json', 'condition_json'] as $col) {
                $raw = trim((string) ($row[$col] ?? ''));
                if ($raw === '') {
                    continue;
                }
                if (!is_array(json_decode($raw, true))) {
                    $issues[] = ['code' => $code, 'issue' => "{$col} 不是合法 JSON 对象"];
                }
            }

            $resource = json_decode((string) ($row['resource_json'] ?? ''), true);
            $condition = json_decode((string) ($row['condition_json'] ?? ''), true);

            if (is_array($resource) && isset($resource['owner_field'])) {
                // 行级策略（S2）：owner_field 定位作用列
                if ((int) ($row['effect'] ?? self::EFFECT_ALLOW) === self::EFFECT_DENY) {
                    $issues[] = ['code' => $code, 'issue' => '行级 deny 策略暂不支持（S2 只支持 allow 定义可见行），该策略已被忽略'];
                }
                if (!is_array($condition) || $condition === []) {
                    $issues[] = ['code' => $code, 'issue' => '行级策略没有 condition：等同放开整表，已被忽略'];
                } else {
                    try {
                        PolicyCondition::normalize($condition);
                    } catch (\InvalidArgumentException $e) {
                        $issues[] = ['code' => $code, 'issue' => 'condition 非法：' . $e->getMessage()];
                    }
                }
            } elseif (is_array($condition) && $condition !== []) {
                // 页面级策略的条件（S2）：页面级没有行数据，只能引用 subject / env / resource.node 等
                try {
                    PolicyCondition::normalize($condition);
                } catch (\InvalidArgumentException $e) {
                    $issues[] = ['code' => $code, 'issue' => 'condition 非法：' . $e->getMessage()];
                }
            }

            $action = json_decode((string) ($row['action_json'] ?? ''), true);
            if (!is_array($action) || $action === []) {
                $issues[] = ['code' => $code, 'issue' => 'action_json 为空：该策略会命中**所有**动作，通常不是本意'];
            }

            if ((string) ($row['app_id'] ?? '') !== ''
                && !Db::name('application')->where('app_id', $row['app_id'])->whereNull('delete_time')->count()) {
                $issues[] = ['code' => $code, 'issue' => 'app_id 指向不存在的应用'];
            }
        }

        return $issues;
    }

    // ── 内部 ─────────────────────────────────────────────────────────────

    /** 解析一行策略；坏 JSON 返回 null */
    private static function parseRow(array $row): ?array
    {
        $subject   = self::decodeJson($row['subject_json'] ?? '');
        $action    = self::decodeJson($row['action_json'] ?? '');
        $resource  = self::decodeJson($row['resource_json'] ?? '');
        $condition = self::decodeJson($row['condition_json'] ?? '');

        if ($subject === false || $action === false || $resource === false || $condition === false) {
            return null;
        }

        return [
            'id'        => (string) ($row['id'] ?? ''),
            'code'      => (string) ($row['code'] ?? ''),
            'name'      => (string) ($row['name'] ?? ''),
            'effect'    => (int) ($row['effect'] ?? self::EFFECT_ALLOW),
            'priority'  => (int) ($row['priority'] ?? 100),
            'subject'   => is_array($subject) ? $subject : [],
            'action'    => is_array($action) ? $action : [],
            'resource'  => is_array($resource) ? $resource : [],
            'condition' => is_array($condition) ? $condition : [],
        ];
    }

    /** @return array|false 空串视为 []；非法 JSON 返回 false */
    private static function decodeJson(mixed $raw): array|false
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : false;
    }

    /** 逗号串 / 数组 → 去空去重的字符串数组 */
    private static function splitList(mixed $v): array
    {
        if (is_string($v)) {
            $v = preg_split('/[,，]/u', $v) ?: [];
        }
        if (!is_array($v)) {
            return [];
        }
        $out = [];
        foreach ($v as $item) {
            $item = trim((string) $item);
            if ($item !== '') {
                $out[] = $item;
            }
        }
        return array_values(array_unique($out));
    }

    /** 节点通配校验：`*` 只允许末尾且只能一个 */
    private static function normalizeNodes(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $n) {
            $n = strtolower(trim((string) $n));
            if ($n === '') {
                continue;
            }
            if (substr_count($n, '*') > 1 || (str_contains($n, '*') && !str_ends_with($n, '*'))) {
                throw new \InvalidArgumentException('节点通配只允许末尾单个 *（收到：' . $n . '）');
            }
            $base = rtrim($n, '*');
            if (preg_match('#^[a-z0-9_]+(/[a-z0-9_.]+)+/*$#', $base) !== 1) {
                throw new \InvalidArgumentException('节点格式非法（应形如 app/controller/action 或 app/controller/*）：' . $n);
            }
            $out[] = $n;
        }
        if ($out === []) {
            throw new \InvalidArgumentException('nodes 不能为空（策略必须限定节点，否则等同于全局开关）');
        }
        return array_values(array_unique($out));
    }

    /**
     * 角色引用 → 角色 ID
     *
     * 先按 ID 精确匹配，再按同应用内**唯一**名称解析；同名多角色直接报错（不猜）。
     */
    private static function resolveRoles(array $refs, ?string $appDir): array
    {
        $appId = self::appIdOf($appDir);
        $out   = [];
        foreach ($refs as $ref) {
            $id = Db::name('role')->where('role_id', $ref)->whereNull('delete_time')->value('role_id');
            if (!$id) {
                $q = Db::name('role')->where('name', $ref)->whereNull('delete_time');
                if ($appId !== '') {
                    $q->where('app_id', $appId);
                }
                $ids = $q->column('role_id');
                if (count($ids) !== 1) {
                    throw new \InvalidArgumentException(
                        "角色无法唯一解析：{$ref}（命中 " . count($ids) . ' 条；请改用角色 ID，或加 --app 限定应用）'
                    );
                }
                $id = $ids[0];
            }
            $out[] = (string) $id;
        }
        return array_values(array_unique($out));
    }

    /** 用户引用 → 用户 ID（用户名在 cd_user.user，可能非唯一时直接报错） */
    private static function resolveUsers(array $refs): array
    {
        $out = [];
        foreach ($refs as $ref) {
            $id = Db::name('user')->where('user_id', $ref)->whereNull('delete_time')->value('user_id');
            if (!$id) {
                $ids = Db::name('user')->where('user', $ref)->whereNull('delete_time')->column('user_id');
                if (count($ids) !== 1) {
                    throw new \InvalidArgumentException(
                        "用户无法唯一解析：{$ref}（命中 " . count($ids) . ' 条；请改用用户 ID）'
                    );
                }
                $id = $ids[0];
            }
            $out[] = (string) $id;
        }
        return array_values(array_unique($out));
    }

    /** app_dir → app_id；空返回空串（= 全局策略） */
    private static function appIdOf(?string $appDir): string
    {
        $appDir = trim((string) $appDir);
        if ($appDir === '') {
            return '';
        }
        return (string) Db::name('application')
            ->where('app_dir', $appDir)
            ->whereNull('delete_time')
            ->value('app_id');
    }
}
