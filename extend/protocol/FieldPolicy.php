<?php
namespace protocol;

/**
 * 独立协议层 · 字段级权限（运行期可判定，前后端分离，2026-10-12）
 *
 * ============================================================================
 * ## 为什么需要它
 *
 * 现状里"字段能不能看/能不能写"**只在生成期决定**（实测见 `docs/api-segment-contract-gaps.md` §5）：
 * `cd_field.is_post` 落码成控制器里的常量白名单、`list_show` 落进视图 HTML，
 * **运行期一次都不读** —— 于是"同一张表、不同角色看到不同列"这件事根本表达不出来，
 * 而且改元数据必须重新生成才生效。
 *
 * 本类把它变成**运行期函数**：`决定(字段, 上下文) → {可见, 可写, 是否脱敏}`。
 *
 * ## 声明结构（只认 `.php` 返回数组，与项目"配置只认 .php 返回数组"的约定一致）
 *
 * ```php
 * return [
 *     'scope'  => 'order',      // 可选：作用域名（菜单 id / 控制器名 / 业务键），仅作标识
 *     'strict' => false,        // 可选：true = 未声明字段一律不可见（默认 false）
 *     'fields' => [
 *         'title'  => [],                                                  // 声明了但无规则 = 默认可见可写
 *         'phone'  => [                                                    // 角色白名单 + 只读
 *             'visible'  => ['roles' => ['SALES','MGR'], 'default' => false],
 *             'writable' => false,
 *         ],
 *         'cost'   => ['visible' => ['default' => false, 'super' => true]], // 仅超管
 *         'email'  => ['mask'   => ['style' => 'email', 'roles' => ['MGR']]], // 对 MGR 脱敏
 *     ],
 * ];
 * ```
 *
 * 规则键速查：
 *   · `visible`  / `writable`：`true|false` 或 `['roles'=>[…], 'default'=>bool, 'super'=>bool]`
 *   · `mask`：`['style'=>'phone|email|idcard|name|full', 'roles'=>[…], 'super'=>bool]`
 *   · 上下文 `$ctx`：`['uid'=>…, 'roles'=>[…], 'is_super'=>bool]` —— **完全由调用方注入**
 *
 * ## 三条不可退让的语义（由 `tests/Unit/Protocol/FieldPolicyContractTest.php` 锁定）
 *
 * 1. **判定在服务端**：`filterRow()` 之后不可见字段的**键直接不存在**（不是 null、不是空串）——
 *    前端拿不到原值，"只是不渲染"才有意义。
 * 2. **写也要服务端挡**：`writeFilter()` 从提交数据里剔除未声明/不可写的字段。
 *    读出宽（未声明照旧可见）、写入严（未声明一律不收）—— 与 `is_post` 白名单的既有语义一致。
 * 3. **纯函数**：不读 session、不查库、不依赖框架。上下文由调用方注入，
 *    故 CLI / 队列 / 单元测试都能用，也不会因为"没登录"而静默放行。
 *
 * ## 与现有四段的关系
 *
 * **零关系**：四段产物不引用本类，行为逐字节不变。本类只服务**新写的**前后端分离端。
 * ============================================================================
 *
 * @see \protocol\Envelope 把 `schema()` 的结果包成响应
 * @see \protocol\ListQuery 列表请求契约
 * @author guangtui
 */
final class FieldPolicy
{
    /** 内置脱敏样式 */
    private const MASKS = ['phone', 'email', 'idcard', 'name', 'full'];

    /** @var array<string,array> 规范化后的字段规则 */
    private array $rules;

    /** 未声明字段是否一律不可见（默认 false = 声明即收敛、不写不碰） */
    private bool $strict;

    /** 作用域名（仅作标识，判定不依赖它） */
    private string $scope;

    /**
     * @param array<string,array> $rules
     */
    private function __construct(array $rules, bool $strict, string $scope)
    {
        $this->rules  = $rules;
        $this->strict = $strict;
        $this->scope  = $scope;
    }

    /**
     * 从声明数组构造（结构非法即抛 —— 错声明比没声明更危险）
     *
     * @throws \InvalidArgumentException
     */
    public static function fromArray(array $decl): self
    {
        self::validate($decl);
        return new self(
            $decl['fields'],
            (bool) ($decl['strict'] ?? false),
            (string) ($decl['scope'] ?? '')
        );
    }

    /**
     * 从 `.php` 声明文件构造（文件返回数组）
     *
     * @throws \InvalidArgumentException 文件不存在或返回的不是数组
     */
    public static function fromFile(string $path): self
    {
        if (!is_file($path)) {
            // 静默回落成"全部可见"是本类最危险的失败方式 —— 宁可抛错
            throw new \InvalidArgumentException('字段权限声明文件不存在：' . $path);
        }
        $decl = require $path;
        if (!is_array($decl)) {
            throw new \InvalidArgumentException('字段权限声明文件必须返回数组：' . $path);
        }
        return self::fromArray($decl);
    }

    // ── 判定 ──────────────────────────────────────────────────────────────

    /**
     * 判定单个字段在当前上下文下可见 / 可写 / 是否脱敏
     *
     * @param array $ctx `['uid'=>…, 'roles'=>[…], 'is_super'=>bool]`
     * @return array{visible:bool,writable:bool,masked:bool,mask:?string}
     */
    public function decide(string $field, array $ctx): array
    {
        $roles   = self::rolesOf($ctx);
        $isSuper = !empty($ctx['is_super']);
        $rule    = $this->rules[$field] ?? null;

        // 未声明字段：非严格模式照旧可见可写（"声明即收敛、不写不碰"）
        if ($rule === null) {
            $open = !$this->strict;
            return ['visible' => $open, 'writable' => $open, 'masked' => false, 'mask' => null];
        }

        $visible = self::allow($rule['visible'] ?? null, $roles, $isSuper, true);

        // 可写性**未声明**时跟随可见性：看不见的东西也写不了（除非显式声明 writable=true）
        $writable = array_key_exists('writable', $rule)
            ? self::allow($rule['writable'], $roles, $isSuper, true)
            : $visible;

        [$masked, $mask] = self::maskOf($rule['mask'] ?? null, $roles, $isSuper);

        return [
            'visible'  => $visible,
            'writable' => $writable,
            'masked'   => $visible && $masked,
            'mask'     => $mask,
        ];
    }

    /**
     * 逐字段判定（给前端：前端据此**不渲染**，而不是据此隐藏已下发的数据）
     *
     * @param string[] $fields 字段名清单（顺序原样保留）
     * @return array<string,array{visible:bool,writable:bool,masked:bool}>
     */
    public function schema(array $fields, array $ctx): array
    {
        $out = [];
        foreach ($fields as $field) {
            $field = (string) $field;
            $d     = $this->decide($field, $ctx);
            $out[$field] = [
                'visible'  => $d['visible'],
                'writable' => $d['writable'],
                'masked'   => $d['masked'],
            ];
        }
        return $out;
    }

    /**
     * 可渲染字段清单（顺序与输入一致）
     *
     * @param string[] $fields
     * @return string[]
     */
    public function visibleFields(array $fields, array $ctx): array
    {
        return array_values(array_filter(
            array_map('strval', $fields),
            fn (string $f): bool => $this->decide($f, $ctx)['visible']
        ));
    }

    // ── 服务端裁剪 ────────────────────────────────────────────────────────

    /**
     * 裁剪单行：不可见字段**连键都不出现**，命中脱敏的字段换值不换键
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed> 键顺序与输入一致
     */
    public function filterRow(array $row, array $ctx): array
    {
        $out = [];
        foreach ($row as $field => $value) {
            $d = $this->decide((string) $field, $ctx);
            if (!$d['visible']) {
                continue;   // 原值不进响应
            }
            $out[$field] = $d['masked'] ? self::mask((string) $value, (string) $d['mask']) : $value;
        }
        return $out;
    }

    /**
     * 裁剪多行（列表页用；逐行同口径）
     *
     * @param array<int,array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    public function filterRows(array $rows, array $ctx): array
    {
        return array_map(fn (array $row): array => $this->filterRow($row, $ctx), $rows);
    }

    /**
     * 写白名单：只保留**已声明且可写**的字段（读出宽、写入严）
     *
     * 为什么未声明字段一律不收：写入是不可逆的 —— 客户端塞一个没声明的键就落库，
     * 等于绕过了所有字段级约束。这与生成的 `$postFields` 白名单语义一致。
     *
     * @param array<string,mixed> $data 提交数据
     * @return array<string,mixed>
     */
    public function writeFilter(array $data, array $ctx): array
    {
        $out = [];
        foreach ($data as $field => $value) {
            $field = (string) $field;
            if (!isset($this->rules[$field])) {
                continue;
            }
            if (!$this->decide($field, $ctx)['writable']) {
                continue;
            }
            $out[$field] = $value;
        }
        return $out;
    }

    // ── 内部工具 ──────────────────────────────────────────────────────────

    /**
     * 解析一条"允许规则"
     *
     * ⚠ **超管默认豁免**（`super` 缺省 `true`）—— 与行级数据权限 `data_scope_where()`
     * 的"超管不限"同口径。理由：超管若不豁免，运维排查"某角色看不到某列"时连自己都看不到那列；
     * 确需对超管也设限时显式写 `'super' => false`。
     *
     * @param mixed    $rule     null=未声明；bool=直接给；array=角色白名单形态
     * @param string[] $roles    当前上下文的角色
     * @param bool     $isSuper  是否超管
     * @param bool     $fallback 未声明时的回落值
     */
    private static function allow(mixed $rule, array $roles, bool $isSuper, bool $fallback): bool
    {
        if ($rule === null) {
            return $fallback;
        }
        if (is_bool($rule)) {
            return $rule;
        }
        if (!is_array($rule)) {
            return $fallback;   // 结构错误已在 validate() 挡掉，此处只兜底
        }
        if ($isSuper && ($rule['super'] ?? true)) {
            return true;
        }
        $list = array_map('strval', (array) ($rule['roles'] ?? []));
        if ($list !== []) {
            foreach ($list as $role) {
                if (in_array($role, $roles, true)) {
                    return true;
                }
            }
        }
        return (bool) ($rule['default'] ?? false);
    }

    /**
     * 脱敏规则判定
     *
     * 超管口径同 `allow()`：默认看明文，显式 `'super' => true` 时**也**脱敏（一般不需要）。
     *
     * @param mixed $mask `['style'=>…, 'roles'=>[…], 'super'=>bool]` 或 null
     * @return array{0:bool,1:?string} [是否脱敏, 样式]
     */
    private static function maskOf(mixed $mask, array $roles, bool $isSuper): array
    {
        if (!is_array($mask) || !isset($mask['style'])) {
            return [false, null];
        }
        if ($isSuper && ($mask['super'] ?? true)) {
            return [false, null];   // 超管豁免脱敏（缺省行为）；显式 'super' => false 时不豁免
        }
        $style = (string) $mask['style'];
        $list  = array_map('strval', (array) ($mask['roles'] ?? []));

        // roles 缺省 = 对所有可见者脱敏；给了名单则只对名单内身份脱敏
        if ($list === []) {
            return [true, $style];
        }
        foreach ($list as $role) {
            if (in_array($role, $roles, true)) {
                return [true, $style];
            }
        }
        return [false, null];
    }

    /**
     * 内置脱敏器（长度不足时一律回落 `***`，绝不因为"太短"而漏出原文）
     */
    private static function mask(string $value, string $style): string
    {
        if ($value === '') {
            return '';
        }
        $len = mb_strlen($value);

        switch ($style) {
            case 'phone':
                return $len >= 7 ? mb_substr($value, 0, 3) . '****' . mb_substr($value, -4) : '***';
            case 'email':
                $at = strpos($value, '@');
                return ($at === false || $at < 1) ? '***' : mb_substr($value, 0, 1) . '***' . substr($value, $at);
            case 'idcard':
                return $len >= 8
                    ? mb_substr($value, 0, 3) . str_repeat('*', 8) . mb_substr($value, -4)
                    : '***';
            case 'name':
                return $len <= 1 ? '**' : mb_substr($value, 0, 1) . str_repeat('*', $len - 1);
            case 'full':
            default:
                return '***';
        }
    }

    /** 上下文里的角色集合（去重 + 转字符串） */
    private static function rolesOf(array $ctx): array
    {
        return array_values(array_unique(array_map('strval', (array) ($ctx['roles'] ?? []))));
    }

    /**
     * 声明结构校验（fail-closed：宁可拒绝启动，也不带着错声明运行）
     *
     * @throws \InvalidArgumentException
     */
    private static function validate(array $decl): void
    {
        if (!isset($decl['fields']) || !is_array($decl['fields'])) {
            throw new \InvalidArgumentException('字段权限声明必须含 fields 数组');
        }
        foreach ($decl['fields'] as $field => $rule) {
            if (!is_array($rule)) {
                throw new \InvalidArgumentException('字段「' . $field . '」的规则必须是数组');
            }
            if (isset($rule['visible']) && !is_array($rule['visible'])) {
                throw new \InvalidArgumentException('字段「' . $field . '」的 visible 必须是数组形态（roles/default/super）');
            }
            if (isset($rule['writable']) && !is_bool($rule['writable']) && !is_array($rule['writable'])) {
                throw new \InvalidArgumentException('字段「' . $field . '」的 writable 必须是 bool 或数组形态');
            }
            if (isset($rule['mask'])) {
                if (!is_array($rule['mask']) || !isset($rule['mask']['style'])) {
                    throw new \InvalidArgumentException('字段「' . $field . '」的 mask 必须声明 style');
                }
                if (!in_array((string) $rule['mask']['style'], self::MASKS, true)) {
                    throw new \InvalidArgumentException(
                        '字段「' . $field . '」的脱敏样式「' . $rule['mask']['style'] . '」未支持；可用：'
                        . implode(', ', self::MASKS)
                    );
                }
            }
        }
    }
}
