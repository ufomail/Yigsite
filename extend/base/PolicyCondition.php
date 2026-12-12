<?php

namespace base;

use think\db\Raw;
use think\facade\Db;

/**
 * 授权条件 AST 引擎（S2，2026-11-24）
 *
 * ============================================================================
 * ## 一句话
 *
 * 把「主体 / 资源 / 环境」上的属性比较，编译成**同一份语义**的两种形态：
 *   · `compileSql()` → 行级 `WHERE` 片段（`think\db\Raw`）
 *   · `evaluate()`   → 逐行布尔判定（页面级 / 字段级 / 测试对照）
 *
 * ## 为什么必须两路同源
 *
 * 不同源必然出现两类事故：列表过滤了、导出没过滤；列表能看、详情 403。
 * 故 `tests/Unit/Base/PolicyConditionTest.php` 用真表做**集合对照**：
 * `SELECT id WHERE compileSql(ast)` 的结果集 == 逐行 `evaluate(ast, row)` 为 true 的集合。
 *
 * ## 三值逻辑（本类最关键的实现决定）
 *
 * SQL 的 `NULL` 让否定运算与 PHP 语义分叉：`col <> 2` 在 col 为 NULL 时是 **NULL（不成立）**，
 * 而 PHP 的 `null !== 2` 是 **true**。若两边各写各的，对照测试会在第一张含 NULL 的表上炸。
 *
 * 因此 `evaluate()` 内部一律走**三值逻辑**：返回 `true / false / null`，
 * `null` 与 SQL 的"未知"等价；最终只有 `=== true` 才算命中。
 * `not` 对 `null` 仍返回 `null`（`NOT NULL` 还是 NULL），与 SQL 完全一致。
 *
 * ## 属性白名单（不在清单里的一律拒绝，不做"猜"）
 *
 * | 前缀 | 行级 | 页面级 | 取值来源 |
 * |---|---|---|---|
 * | `subject.uid` | ✅ | ✅ | 会话 / uid 轨 |
 * | `subject.role_ids` | ✅ | ✅ | 角色 ID 数组 |
 * | `subject.is_super` | ✅ | ✅ | 会话超管标记 |
 * | `subject.tenant_id` | ✅ | ✅ | 当前租户 |
 * | `subject.platform_ids` | ✅ | ✅ | 当前平台集合 |
 * | `subject.app_dir` | ✅ | ✅ | 应用目录 |
 * | `resource.owner` | ✅ | — | 行级：归属列的值 |
 * | `resource.<列>` | ✅ | — | 行级：该行列的值（列名受正则白名单约束） |
 * | `resource.node / app / controller / action` | — | ✅ | 页面级：由节点串派生 |
 * | `env.app_dir / channel / time / ip` | ✅ | ✅ | 请求环境 |
 *
 * ## 值与注入
 *
 * `compileSql()` **内联转义后拼串**、返回**无 bind** 的 `Raw`——与既有
 * `data_scope_where()` 的产物同型（业务代码没有任何 `getValue()` 消费，见 S0 调研）。
 * 转义统一走 `Db::getPdo()->quote()`；值只来自策略配置（管理员）与主体属性（受控），
 * **不接受任何前端输入直接进入条件**。
 *
 * @see \base\PolicyGate
 * @see \data\service\PolicyService
 * @author guangtui
 */
final class PolicyCondition
{
    /** 组合符 */
    private const GROUPS = ['all', 'any', 'not'];

    /** 比较符（is_null 系列不需要右值） */
    private const OPS = [
        'eq', 'ne', 'in', 'not_in', 'gt', 'ge', 'lt', 'le',
        'like', 'is_null', 'is_not_null', 'between',
    ];

    /** 允许出现在条件里的属性前缀 */
    private const ATTR_PREFIXES = ['subject.', 'resource.', 'env.'];

    /** 页面级可用的 resource 派生属性 */
    private const NODE_ATTRS = ['resource.node', 'resource.app', 'resource.controller', 'resource.action'];

    /** 递归深度上限（防构造超深 AST 拖死请求） */
    private const MAX_DEPTH = 5;

    /**
     * 属性白名单（CLI 帮助 / doctor / 文档共用一份，避免三处漂移）
     *
     * @return array<int,string>
     */
    public static function attributes(): array
    {
        return [
            'subject.uid', 'subject.role_ids', 'subject.is_super',
            'subject.tenant_id', 'subject.platform_ids', 'subject.app_dir',
            'resource.owner', 'resource.node', 'resource.app',
            'resource.controller', 'resource.action',
            'env.app_dir', 'env.channel', 'env.time', 'env.ip',
        ];
    }

    // ── 校验 ──────────────────────────────────────────────────────────────

    /**
     * 校验并规范化 AST（保存期调用；错声明比没声明更危险，故一律抛错）
     *
     * @param array $ast 原始 AST（空数组 = 无条件，返回 []）
     * @return array 规范化后的 AST
     * @throws \InvalidArgumentException
     */
    public static function normalize(array $ast): array
    {
        if ($ast === []) {
            return [];
        }
        return self::normalizeNode($ast, 1);
    }

    private static function normalizeNode(array $node, int $depth): array
    {
        if ($depth > self::MAX_DEPTH) {
            throw new \InvalidArgumentException('条件嵌套超过 ' . self::MAX_DEPTH . ' 层');
        }
        if (count($node) !== 1) {
            throw new \InvalidArgumentException('条件节点必须恰好有一个键（收到 ' . count($node) . ' 个）');
        }

        $key = (string) array_key_first($node);
        $val = $node[$key];

        if (in_array($key, self::GROUPS, true)) {
            return [$key => self::normalizeGroup($key, $val, $depth)];
        }
        if (in_array($key, self::OPS, true)) {
            return [$key => self::normalizeOp($key, $val)];
        }

        throw new \InvalidArgumentException(
            '未知条件键：' . $key . '（可用：' . implode('/', array_merge(self::GROUPS, self::OPS)) . '）'
        );
    }

    private static function normalizeGroup(string $key, mixed $val, int $depth): mixed
    {
        if ($key === 'not') {
            if (!is_array($val) || $val === []) {
                throw new \InvalidArgumentException('not 的值必须是条件对象');
            }
            return self::normalizeNode($val, $depth + 1);
        }

        // all / any：数组，至少一项
        if (!is_array($val) || !array_is_list($val) || $val === []) {
            throw new \InvalidArgumentException($key . ' 的值必须是非空条件数组');
        }
        $out = [];
        foreach ($val as $child) {
            if (!is_array($child)) {
                throw new \InvalidArgumentException($key . ' 的子项必须是条件对象');
            }
            $out[] = self::normalizeNode($child, $depth + 1);
        }
        return $out;
    }

    private static function normalizeOp(string $op, mixed $val): array
    {
        if (!is_array($val) || !isset($val['l'])) {
            throw new \InvalidArgumentException($op . ' 的值必须是 {l: 属性, r: 值} 对象');
        }

        // 左值：属性引用（字符串）。必须是资源列——主体/环境属性作左值等价于
        // 对整表恒真/恒假的常量，没有信息量，且会让"条件"看起来像"判定"，故一律拒绝。
        $l = (string) $val['l'];
        self::assertAttr($l, true);
        if (!str_starts_with($l, 'resource.')) {
            throw new \InvalidArgumentException('条件左值必须是资源列（resource.*）：' . $l);
        }

        // is_null / is_not_null 不需要右值
        if ($op === 'is_null' || $op === 'is_not_null') {
            return ['l' => $l];
        }

        if (!array_key_exists('r', $val)) {
            throw new \InvalidArgumentException($op . ' 缺少右值 r');
        }
        $r = $val['r'];

        // 右值三形态：标量 / 属性引用对象 / 数组（in/not_in/between）
        if (is_array($r)) {
            if (!array_is_list($r)) {
                $attr = (string) ($r['attr'] ?? '');
                if ($attr === '') {
                    throw new \InvalidArgumentException($op . ' 的对象右值只接受 {"attr":"…"}');
                }
                self::assertAttr($attr, false);
                // 右值只允许标量属性：数组属性（role_ids / platform_ids）作 IN 右值会引入
                // "展开成列表还是整数组比较"的歧义，S2 明确不支持
                if (in_array($attr, ['subject.role_ids', 'subject.platform_ids'], true)) {
                    throw new \InvalidArgumentException('数组属性不能作右值：' . $attr . '（请改用 subject 段匹配）');
                }
                return ['l' => $l, 'r' => ['attr' => $attr]];
            }
            if ($r === []) {
                throw new \InvalidArgumentException($op . ' 的数组右值不能为空');
            }
            foreach ($r as $item) {
                if (!is_scalar($item) && $item !== null) {
                    throw new \InvalidArgumentException($op . ' 的数组右值只能含标量');
                }
            }
            if ($op === 'between' && count($r) !== 2) {
                throw new \InvalidArgumentException('between 的数组右值必须恰好两个元素');
            }
            if (in_array($op, ['in', 'not_in'], true)) {
                return ['l' => $l, 'r' => array_values($r)];
            }
            if ($op === 'between') {
                return ['l' => $l, 'r' => array_values($r)];
            }
            throw new \InvalidArgumentException($op . ' 不接受数组右值');
        }

        if (!is_scalar($r) && $r !== null) {
            throw new \InvalidArgumentException($op . ' 的右值必须是标量、{"attr":"…"} 或数组');
        }

        // eq/ne 允许 null（编译成 IS NULL / IS NOT NULL）；其余操作符不接受 null
        if ($r === null && !in_array($op, ['eq', 'ne'], true)) {
            throw new \InvalidArgumentException($op . ' 的右值不能是 null（只有 eq / ne 可用 null）');
        }

        return ['l' => $l, 'r' => $r];
    }

    /** 属性引用校验：前缀白名单 + 段名正则 */
    private static function assertAttr(string $attr, bool $isLeft): void
    {
        $ok = false;
        foreach (self::ATTR_PREFIXES as $prefix) {
            if (str_starts_with($attr, $prefix)) {
                $ok = true;
                break;
            }
        }
        if (!$ok) {
            throw new \InvalidArgumentException(
                '属性必须以 ' . implode(' / ', self::ATTR_PREFIXES) . ' 开头（收到：' . $attr . '）'
            );
        }
        if (in_array($attr, self::NODE_ATTRS, true)) {
            return;
        }
        // resource.<列> / subject.<字段> / env.<字段>：段名只允许字母数字下划线
        if (preg_match('/^(subject|resource|env)\.[a-z0-9_]{1,64}$/', $attr) !== 1) {
            throw new \InvalidArgumentException('属性名非法（只允许小写字母/数字/下划线）：' . $attr);
        }
    }

    // ── 编译为 SQL（行级） ─────────────────────────────────────────────────

    /**
     * 编译成 WHERE 片段
     *
     * @param array $ast  已 normalize 的 AST（空 = 无条件）
     * @param array $ctx  `['subject'=>array, 'cols'=>array|null, 'prefix'=>string]`
     *                    `cols=null` 表示不校验列名（行级拿不到表结构，靠外层保证）
     * @return Raw|null null = 无条件
     * @throws \InvalidArgumentException
     */
    public static function compileSql(array $ast, array $ctx): ?Raw
    {
        if ($ast === []) {
            return null;
        }
        $sql = self::sqlNode($ast, $ctx);
        return $sql === null ? null : Db::raw('(' . $sql . ')');
    }

    private static function sqlNode(array $node, array $ctx): ?string
    {
        $key = (string) array_key_first($node);
        $val = $node[$key];

        if ($key === 'all' || $key === 'any') {
            $parts = [];
            foreach ($val as $child) {
                $part = self::sqlNode($child, $ctx);
                if ($part === null) {
                    continue;
                }
                $parts[] = $part;
            }
            if ($parts === []) {
                return null;
            }
            return '(' . implode($key === 'all' ? ' AND ' : ' OR ', $parts) . ')';
        }

        if ($key === 'not') {
            $inner = self::sqlNode($val, $ctx);
            /*
             * 直接 `NOT (expr)`，**不加 COALESCE**：
             * SQL 的三值逻辑下 `NOT NULL` 仍是 NULL（不命中），与 evaluate() 的
             * "not(null) = null" 一致。曾加过 `NOT COALESCE(expr, 0)`，结果把
             * NULL 行折成 0 再取反 → 命中，与 PHP 侧分叉（对照测试当场抓到）。
             */
            return $inner === null ? null : 'NOT (' . $inner . ')';
        }

        return self::sqlOp($key, $val, $ctx);
    }

    private static function sqlOp(string $op, array $val, array $ctx): string
    {
        $l = self::sqlOperand((string) $val['l'], $ctx, true);

        if ($op === 'is_null') {
            return $l . ' IS NULL';
        }
        if ($op === 'is_not_null') {
            return $l . ' IS NOT NULL';
        }

        $r = $val['r'];

        if ($op === 'eq' || $op === 'ne') {
            if ($r === null) {
                return $l . ($op === 'eq' ? ' IS NULL' : ' IS NOT NULL');
            }
            $rv = self::sqlOperand($r, $ctx, false);
            return $l . ($op === 'eq' ? ' = ' : ' <> ') . $rv;
        }

        $cmp = ['gt' => '>', 'ge' => '>=', 'lt' => '<', 'le' => '<='][$op] ?? null;
        if ($cmp !== null) {
            return $l . ' ' . $cmp . ' ' . self::sqlOperand($r, $ctx, false);
        }

        if ($op === 'like') {
            return $l . ' LIKE ' . self::sqlOperand($r, $ctx, false);
        }

        if ($op === 'in' || $op === 'not_in') {
            $items = array_map(static fn ($v) => self::sqlOperand($v, $ctx, false), (array) $r);
            return $l . ($op === 'in' ? ' IN (' : ' NOT IN (') . implode(', ', $items) . ')';
        }

        if ($op === 'between') {
            [$a, $b] = $r;
            return $l . ' BETWEEN ' . self::sqlOperand($a, $ctx, false)
                . ' AND ' . self::sqlOperand($b, $ctx, false);
        }

        throw new \InvalidArgumentException('无法编译的操作符：' . $op);
    }

    /**
     * 操作数 → SQL 片段
     *
     * `$asLeft=true` 时属性引用必须落在**列**上（subject/env 作左值无意义，也防止
     * `1 = 1` 这类恒真条件被写进策略）；字面量一律走 PDO quote。
     */
    private static function sqlOperand(mixed $operand, array $ctx, bool $asLeft): string
    {
        // 属性引用对象
        if (is_array($operand) && isset($operand['attr'])) {
            return self::sqlAttr((string) $operand['attr'], $ctx, $asLeft);
        }

        // 字符串左值也可能是属性名（normalize 已保证 l 是属性）
        if ($asLeft) {
            return self::sqlAttr((string) $operand, $ctx, true);
        }

        return self::quote($operand);
    }

    private static function sqlAttr(string $attr, array $ctx, bool $asLeft): string
    {
        if (str_starts_with($attr, 'resource.')) {
            $col = substr($attr, strlen('resource.'));
            // `resource.owner` 是行级"归属列"的别名：实际列名由调用方经 ctx.owner_col 指定
            // （rowCondition 只知道 cd_table.data_scope_field 的列名，不知道表名）
            if ($col === 'owner') {
                $col = (string) ($ctx['owner_col'] ?? '');
                if ($col === '') {
                    throw new \InvalidArgumentException('resource.owner 需要 ctx.owner_col 指定实际列名');
                }
            }
            $prefix = (string) ($ctx['prefix'] ?? '');
            // 列名白名单：ctx.cols 给定时必须命中；未给定时只做正则（行级拿不到表结构）
            if (isset($ctx['cols']) && is_array($ctx['cols']) && !in_array($col, $ctx['cols'], true)) {
                throw new \InvalidArgumentException('条件引用了不属于该表的列：' . $col);
            }
            if (preg_match('/^[a-z0-9_]{1,64}$/', $col) !== 1) {
                throw new \InvalidArgumentException('列名非法：' . $col);
            }
            return $prefix . '`' . $col . '`';
        }

        if ($asLeft) {
            throw new \InvalidArgumentException(
                '左值必须是资源列（resource.*）；' . $attr . ' 只能出现在右值'
            );
        }

        // subject / env：左值不支持，右值取当前请求上下文的值并内联转义
        $value = self::attrValue($attr, $ctx['subject'] ?? [], [], []);
        return self::quote($value);
    }

    // ── 求值（页面级 / 逐行） ─────────────────────────────────────────────

    /**
     * 逐行求值（三值逻辑：只有 true 才算命中）
     *
     * @param array $ast      已 normalize 的 AST
     * @param array $subject  主体属性
     * @param array $resource 资源属性（行级=行数据；页面级=node/app/controller/action）
     * @param array $env      环境属性
     * @return bool
     */
    public static function evaluate(array $ast, array $subject, array $resource = [], array $env = []): bool
    {
        if ($ast === []) {
            return true;
        }
        return self::evalNode($ast, $subject, $resource, $env) === true;
    }

    /** @return bool|null 三值：null = SQL 的"未知" */
    private static function evalNode(array $node, array $subject, array $resource, array $env): ?bool
    {
        $key = (string) array_key_first($node);
        $val = $node[$key];

        if ($key === 'all') {
            $hasNull = false;
            foreach ($val as $child) {
                $r = self::evalNode($child, $subject, $resource, $env);
                if ($r === false) {
                    return false;
                }
                if ($r === null) {
                    $hasNull = true;
                }
            }
            return $hasNull ? null : true;
        }

        if ($key === 'any') {
            $hasNull = false;
            foreach ($val as $child) {
                $r = self::evalNode($child, $subject, $resource, $env);
                if ($r === true) {
                    return true;
                }
                if ($r === null) {
                    $hasNull = true;
                }
            }
            return $hasNull ? null : false;
        }

        if ($key === 'not') {
            $r = self::evalNode($val, $subject, $resource, $env);
            return $r === null ? null : !$r;
        }

        return self::evalOp($key, $val, $subject, $resource, $env);
    }

    private static function evalOp(string $op, array $val, array $subject, array $resource, array $env): ?bool
    {
        $l = self::attrValue((string) $val['l'], $subject, $resource, $env);

        if ($op === 'is_null') {
            return $l === null;
        }
        if ($op === 'is_not_null') {
            return $l !== null;
        }

        $r = $val['r'];
        if (is_array($r) && array_is_list($r)) {
            // in / not_in / between：数组右值
            if ($op === 'between') {
                [$a, $b] = $r;
                if ($l === null || $a === null || $b === null) {
                    return null;
                }
                return $l >= $a && $l <= $b;
            }
            // in / not_in：左值为 NULL 时 SQL 语义是 NULL
            if ($l === null) {
                return null;
            }
            $hit = in_array($l, $r, false);
            return $op === 'in' ? $hit : !$hit;
        }

        // 属性引用右值
        $rv = is_array($r) && isset($r['attr'])
            ? self::attrValue((string) $r['attr'], $subject, $resource, $env)
            : $r;

        if ($op === 'eq' || $op === 'ne') {
            // NULL 参与 = / <> 时 SQL 返回 NULL
            if ($l === null || $rv === null) {
                return null;
            }
            return $op === 'eq' ? $l == $rv : $l != $rv;
        }

        if ($l === null || $rv === null) {
            return null;
        }

        return match ($op) {
            'gt'    => $l > $rv,
            'ge'    => $l >= $rv,
            'lt'    => $l < $rv,
            'le'    => $l <= $rv,
            'like'  => self::likeMatch((string) $l, (string) $rv),
            default => null,
        };
    }

    /** 属性取值（行级：resource 是行数据；页面级：resource 是派生节点信息） */
    private static function attrValue(string $attr, array $subject, array $resource, array $env): mixed
    {
        [$prefix, $name] = explode('.', $attr, 2);

        if ($prefix === 'subject') {
            return $subject[$name] ?? null;
        }
        if ($prefix === 'env') {
            return $env[$name] ?? null;
        }
        if ($prefix === 'resource') {
            // resource.owner 是行级归属列的别名，由调用方把列值放进 resource['owner']
            return $resource[$name] ?? null;
        }
        return null;
    }

    /** LIKE 匹配：`%` → 任意串、`_` → 单字符；大小写不敏感（贴近 MySQL 默认 collation） */
    private static function likeMatch(string $value, string $pattern): bool
    {
        $quoted = preg_quote($pattern, '/');
        $regex  = '/^' . str_replace(['%', '_'], ['.*', '.'], $quoted) . '$/is';
        return preg_match($regex, $value) === 1;
    }

    /** 值转义（与既有 data_scope_where 的内联口径一致：Raw 无 bind，业务无 getValue 消费） */
    private static function quote(mixed $v): string
    {
        if ($v === null) {
            return 'NULL';
        }
        if (is_bool($v)) {
            return $v ? '1' : '0';
        }
        if (is_int($v) || is_float($v)) {
            return (string) $v;
        }
        try {
            return (string) Db::getPdo()->quote((string) $v);
        } catch (\Throwable $e) {
            return "'" . addslashes((string) $v) . "'";
        }
    }
}
