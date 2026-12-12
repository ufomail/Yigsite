<?php
namespace protocol;

use think\db\Raw;

/**
 * 独立协议层 · 列表请求契约（分页 / 排序 / 搜索 / 过滤，前后端分离，2026-10-12）
 *
 * ============================================================================
 * ## 请求契约（参数名与 admin 段**同名**，前端迁移不必改参数）
 *
 * ```
 * page=2&limit=20                          分页（钳制：page≥1；limit 缺省/非法回落声明值，上限 max_limit）
 * sort=created_at&order=desc               排序（sort 必须在 spec.sortable 内，order 只认 asc/desc）
 * q=关键字                                  搜索（只作用于 spec.searchable 声明的字段，服务端定范围）
 * filters[0][field]=status&filters[0][op]=eq&filters[0][value]=1     结构化过滤
 * status=1&owner=u1                        过滤简写（等值）
 * amount_start=100&amount_end=300          过滤简写（区间，仅 range=true 的字段）
 * tag=v1                                   过滤简写（multi=true 的字段 → FIND_IN_SET 语义）
 * ```
 *
 * ## 响应契约（`respond()`）
 *
 * ```json
 * { "rows": [...], "page": 2, "limit": 20, "total": 137, "pages": 7 }
 * ```
 * 五键**恒在**（空结果也一样），客户端不必为"0 条"写分支。
 *
 * ## 三条设计红线
 *
 * 1. **白名单 fail-closed**：未在 `spec` 声明的字段、未在白名单的操作符，
 *    一律**忽略并记 errors** —— 既不抛 500（那是把配置错误暴露成故障），
 *    也绝不拼进 SQL（那是注入面）。
 * 2. **`where` 形态单一**：`toWhere()` 只输出**索引三元组**。
 *    上一轮实测的坑：数据层先 `$where[] = [...]`（数字键）再把整包交给 `Model::where()`，
 *    混进关联数组形态会抛 `where express error` → HTTP 500。
 * 3. **值一律转义或参数化**：`find_in_set` / `is null` 走 `Raw` 且值经 `addslashes`；
 *    其余走三元组由 ORM 参数绑定。
 *
 * ## 与现有四段的关系
 *
 * **零关系**：本类不读写全局状态、不查库、不依赖会话。spec 由调用方声明，上下文由调用方注入。
 * admin/layadmin/api/cli 四段产物不引用本类 —— 四段行为逐字节不变。
 *
 * @see \protocol\Envelope 响应信封
 * @see \protocol\FieldPolicy 字段级权限（决定 rows 里哪些键可以下发）
 * @author guangtui
 */
final class ListQuery implements \ArrayAccess
{
    /** 结构化过滤允许的操作符 → SQL 操作符 */
    private const OPS = [
        'eq'      => '=',
        'ne'      => '<>',
        'like'    => 'like',
        'in'      => 'in',
        'gt'      => '>',
        'gte'     => '>=',
        'lt'      => '<',
        'lte'     => '<=',
        'between' => 'between',
        'isnull'  => 'is null',
        'notnull' => 'is not null',
    ];

    /** 多选字段的伪操作符（`toWhere()` 会把它转成 Raw 表达式） */
    public const OP_MULTI = 'find_in_set';

    private const DEFAULT_LIMIT = 20;
    private const DEFAULT_MAX   = 200;

    /** @var array<string,mixed> 只读契约数据 */
    private array $data;

    /**
     * @param array<string,mixed> $data
     */
    private function __construct(array $data)
    {
        $this->data = $data;
    }

    /**
     * 解析请求参数为契约对象
     *
     * @param array $input 请求参数（GET/POST 合并后的数组；调用方自行取，本层不读全局）
     * @param array $spec  声明：default_limit / max_limit / default_order / sortable / searchable / filters
     * @return self
     */
    public static function parse(array $input, array $spec): self
    {
        $errors = [];

        // ── 分页 ──────────────────────────────────────────────────────────
        $defaultLimit = (int) ($spec['default_limit'] ?? self::DEFAULT_LIMIT);
        if ($defaultLimit < 1) {
            $defaultLimit = self::DEFAULT_LIMIT;
        }
        $maxLimit = (int) ($spec['max_limit'] ?? self::DEFAULT_MAX);
        if ($maxLimit < 1) {
            $maxLimit = self::DEFAULT_MAX;
        }

        $page = (int) ($input['page'] ?? 1);
        if ($page < 1) {
            $page = 1;
        }
        // limit 缺失/非法/非正一律回落声明值；正常值压到 [1, maxLimit]
        $rawLimit = $input['limit'] ?? null;
        $limit    = is_numeric($rawLimit) ? (int) $rawLimit : 0;
        if ($limit < 1) {
            $limit = $defaultLimit;
        }
        if ($limit > $maxLimit) {
            $limit = $maxLimit;
        }

        // ── 排序（白名单 + 方向白名单，任一不合法即整体回落默认）────────────
        $sortable = array_values(array_filter((array) ($spec['sortable'] ?? []), 'is_string'));
        $sort     = trim((string) ($input['sort'] ?? ''));
        $order    = strtolower(trim((string) ($input['order'] ?? '')));
        $resolved = (string) ($spec['default_order'] ?? '');
        if ($sort !== '' && in_array($sort, $sortable, true) && in_array($order, ['asc', 'desc'], true)) {
            $resolved = $sort . ' ' . $order;
        }

        // ── 搜索：只作用于声明为 searchable 的字段 ──────────────────────────
        $q   = trim((string) ($input['q'] ?? ''));
        $conditions = [];
        if ($q !== '') {
            $searchable = (array) ($spec['searchable'] ?? []);
            if ($searchable === []) {
                $errors[] = 'searchable 未声明，关键字 q 被忽略';
            } else {
                foreach ($searchable as $field) {
                    if (is_string($field) && $field !== '') {
                        $conditions[] = [$field, 'like', '%' . $q . '%'];
                    }
                }
            }
        }

        $filters = (array) ($spec['filters'] ?? []);

        // ── 结构化过滤：filters[i][field|op|value] ─────────────────────────
        foreach ((array) ($input['filters'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $field = (string) ($item['field'] ?? '');
            $op    = strtolower((string) ($item['op'] ?? 'eq'));
            $value = $item['value'] ?? null;

            if (!isset($filters[$field])) {
                $errors[] = '字段「' . $field . '」未在 filters 声明中，该过滤条件被忽略';
                continue;
            }
            if (!isset(self::OPS[$op])) {
                $errors[] = '字段「' . $field . '」使用了未支持的操作符「' . $op . '」，该过滤条件被忽略';
                continue;
            }
            $cond = self::normalize($field, self::OPS[$op], $value, $filters[$field]);
            if ($cond === null) {
                $errors[] = '字段「' . $field . '」收到非数值，该过滤条件被忽略（避免退化成"查全部"）';
                continue;
            }
            $conditions[] = $cond;
        }

        // ── 过滤简写：与 admin 段同名参数 ──────────────────────────────────
        foreach ($filters as $field => $conf) {
            if (!is_string($field) || $field === '') {
                continue;
            }
            $conf = is_array($conf) ? $conf : [];

            // 区间：两端口径独立，非法/空的一端等价"未填该端"
            if (!empty($conf['range'])) {
                $begin = $input[$field . '_start'] ?? null;
                $end   = $input[$field . '_end'] ?? null;
                if (self::filled($begin)) {
                    $cond = self::normalize($field, '>=', $begin, $conf);
                    if ($cond !== null) {
                        $conditions[] = $cond;
                    }
                }
                if (self::filled($end)) {
                    $cond = self::normalize($field, '<=', $end, $conf);
                    if ($cond !== null) {
                        $conditions[] = $cond;
                    }
                }
                continue;
            }

            $value = $input[$field] ?? null;
            if (!self::filled($value)) {
                continue;
            }
            // 多选字段：逗号串存储，等值/模糊都命不中单个选项，必须 FIND_IN_SET 语义
            $cond = self::normalize($field, !empty($conf['multi']) ? self::OP_MULTI : '=', $value, $conf);
            if ($cond !== null) {
                $conditions[] = $cond;
            }
        }

        return new self([
            'page'       => $page,
            'limit'      => $limit,
            'order'      => $resolved,
            'q'          => $q,
            'conditions' => $conditions,
            'errors'     => $errors,
        ]);
    }

    /**
     * 把本契约的条件转成 `Model::where()` 认的形态：**纯索引数组，每个元素是三元组**
     *
     * 形态单一是有意的 —— 见类注释红线 2。
     *
     * @return array<int,mixed>
     */
    public function toWhere(): array
    {
        return self::buildWhere((array) $this->data['conditions']);
    }

    /**
     * 静态版本：已有 conditions 数组时直接用（调用方自行拼装场景）
     *
     * @param array $conditions `parse()` 产出的 conditions
     * @return array<int,mixed>
     */
    public static function buildWhere(array $conditions): array
    {
        $where = [];
        foreach ($conditions as $cond) {
            if (!is_array($cond) || count($cond) !== 3) {
                continue;
            }
            [$field, $op, $value] = $cond;

            if ($op === self::OP_MULTI) {
                // 多选：值存逗号分隔串，用裸 SQL 表达式判定包含。
                // 不能走 ['field','exp',raw()] 三元组 —— TP 的 parseExp 会给表达式加字段前缀破坏 SQL。
                $safe    = addslashes((string) $value);
                $where[] = new Raw("FIND_IN_SET('{$safe}', {$field}) > 0");
                continue;
            }
            if ($op === 'is null' || $op === 'is not null') {
                $where[] = new Raw("{$field} {$op}");
                continue;
            }
            $where[] = [$field, $op, $value];
        }
        return $where;
    }

    /**
     * 响应契约：五键恒在（空结果也一样）
     *
     * @param array $result 数据层返回：`['rows' => [...], 'total' => int]`
     * @param int   $page   当前页（回显请求值，便于客户端对账）
     * @param int   $limit  每页条数（同上）
     * @return array{rows:array,page:int,limit:int,total:int,pages:int}
     */
    public static function respond(array $result, int $page, int $limit): array
    {
        $total = (int) ($result['total'] ?? 0);
        return [
            'rows'  => $result['rows'] ?? [],
            'page'  => $page,
            'limit' => $limit,
            'total' => $total,
            'pages' => $limit > 0 ? (int) ceil($total / $limit) : 0,
        ];
    }

    // ── ArrayAccess：只读契约对象 ──────────────────────────────────────────

    public function offsetExists(mixed $offset): bool
    {
        return array_key_exists($offset, $this->data);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->data[$offset] ?? null;
    }

    /**
     * @throws \LogicException 契约对象只读 —— 防止调用方在链路中途改动已解析的契约
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new \LogicException('ListQuery 是只读契约对象，解析后不得修改');
    }

    /**
     * @throws \LogicException 同上
     */
    public function offsetUnset(mixed $offset): void
    {
        throw new \LogicException('ListQuery 是只读契约对象，解析后不得修改');
    }

    /**
     * 便捷取用（与数组访问等价，供不习惯 ArrayAccess 的调用方使用）
     *
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        return $this->data;
    }

    // ── 内部工具 ──────────────────────────────────────────────────────────

    /** 值是否"填了"：空串与 null 都算没填（避免 `= ''` 把空行也筛掉） */
    private static function filled(mixed $value): bool
    {
        return $value !== null && $value !== '';
    }

    /**
     * 按声明的类型归一值（number → int/float；string → 原样）
     *
     * **返回 null = 该条件必须被跳过**（数值字段收到非数字时）——
     * 这一条是有意加严的：直接 `(int)'abc'` 得 0，会让"按金额区间查"退化成
     * "查金额 ≥ 0"（= 查全部），失败无声无息。admin 段生成物对区间也有同口径的
     * `is_numeric` 守卫（见 `ControllerSearchTrait::generateSearchParams()`），此处收敛到协议层。
     *
     * @param array $conf 字段声明
     * @return array{0:string,1:string,2:mixed}|null null = 跳过该条件
     */
    private static function normalize(string $field, string $op, mixed $value, array $conf): ?array
    {
        $type = (string) ($conf['type'] ?? 'string');

        if ($op === 'is null' || $op === 'is not null') {
            return [$field, $op, null];
        }
        if ($op === 'in' || $op === 'between') {
            $list = is_array($value) ? array_values($value) : [$value];
            foreach ($list as $v) {
                if ($type === 'number' && !is_numeric($v)) {
                    return null;
                }
            }
            return [$field, $op, array_map(static fn ($v) => self::cast($v, $type), $list)];
        }
        if ($type === 'number' && !is_numeric($value)) {
            return null;
        }
        return [$field, $op, self::cast($value, $type)];
    }

    /** 标量类型归一：number 走数值，其余原样字符串 */
    private static function cast(mixed $value, string $type): mixed
    {
        if ($type !== 'number') {
            return is_scalar($value) ? (string) $value : $value;
        }
        if (!is_numeric($value)) {
            return 0;
        }
        $float = (float) $value;
        return ($float === floor($float) && abs($float) < PHP_INT_MAX) ? (int) $float : $float;
    }
}
