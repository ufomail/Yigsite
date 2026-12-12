<?php
namespace base\interop\Mapping;

/**
 * 声明式数据映射（2026-10-08，Interop P0 立 / **P6 补全**：数组遍历 · 类型转换 · 枚举翻译）
 *
 * ## 规则体（`cd_interop_mapping.request_rules` / `response_rules`，JSON）
 *
 * ```jsonc
 * {
 *   "keep_unmapped": false,        // false(默认)=白名单，只输出规则声明的字段；true=在源数据上增量改
 *   "fields": [
 *     {"from": "userName", "to": "username"},                          // 重命名
 *     {"to": "channel", "const": "OPEN_API"},                          // 常量
 *     {"from": "mobile", "to": "phone", "default": ""},                // 兜底
 *     {"from": "amount", "to": "amount_yuan", "type": "float"},        // 类型转换
 *     {"from": "status", "to": "status_text", "map": {"0":"正常","1":"停用"}},  // 枚举翻译
 *     {"from": "items[].sku", "to": "details[].code"},                 // 数组遍历（下标对齐）
 *     {"from": "items[].qty", "to": "qty_list", "type": "int"},        // 只 from 展开：整列作为数组
 *     {"from": "tags", "to": "tag_text", "type": "join", "sep": ","}   // 数组拼串
 *   ]
 * }
 * ```
 *
 * ## 语义（照此实现，别改口径）
 *
 * **取值** `from`：点号路径，支持数字下标（`data.0.app-token`）。取不到 → `null`。
 *
 * **赋值** `to`：点号路径，**支持嵌套**（`a.b.c` 会逐级创建）；目标字段不存在时按需建。
 *
 * **数组遍历**（`[]`）：
 *   · `from` 含 `[]`（如 `items[].sku`）→ 把数组逐项取出，得**值列表**（`[sku1, sku2]`）；
 *   · `to` 含 `[]`（如 `details[].code`）→ 把值列表按**下标对齐**写成对象数组
 *     （`[{"code":sku1}, {"code":sku2}]`）—— 这是"源数组 → 目标数组"最自然的语义；
 *   · 只有一侧含 `[]` 时：`from` 展开 + `to` 不展开 = 整列作为数组赋值；
 *   · `to` 的 `[]` **前面必须有段名**（`xxx[].yyy`），根级 `[].yyy` 不支持（该条跳过）。
 *
 * **类型转换** `type`：`int` / `float` / `string` / `bool` / `array` / `join` / `json`。
 *   ⚠ 转换都是**尽力而为**：数字型遇到非数字**保留原值**，不静默变 0（那会把"脏数据"洗成"合法值"，
 *   是最难查的一类问题）。`join` 用 `sep`（默认 `,`）；`json` 把数组编码成串、标量原样。
 *
 * **枚举翻译** `map`：`{"源值":"目标值"}`，**先翻译后转型**（map 的键说的是源值）。
 *   未命中 → **保留原值**（不置空、不报错）。
 *
 * ## 失败口径（与签名器**故意不同**，沿用旧体系的设计判断）
 *
 *   · 映射表本身缺失/停用/规则非法 → 由调用方（ApiClient）抛错（配置错必须让人看见）；
 *   · **单条规则写错 → 跳过该条**（映射是"尽力而为"的一层，不该因一条写错让整个调用失败）；
 *   · 未知的 `type` → 跳过转换（保留原值），不抛。
 */
final class DataMapper
{
    /** 支持的类型转换（未知类型跳过转换，不抛） */
    public const TYPES = ['int', 'float', 'string', 'bool', 'array', 'join', 'json'];

    /**
     * 应用映射规则
     *
     * @param array $rules 规则体（含 fields / keep_unmapped）
     * @param array $data  源数据
     * @return array 目标数据
     */
    public static function apply(array $rules, array $data): array
    {
        $fields = $rules['fields'] ?? null;
        if (!is_array($fields) || $fields === []) {
            return $data;   // 没配 fields = 不转换（原样透传）
        }

        $keep = (bool) ($rules['keep_unmapped'] ?? false);
        $out  = $keep ? $data : [];

        foreach ($fields as $rule) {
            if (!is_array($rule)) {
                continue;   // 单条写错就跳过
            }
            $to = trim((string) ($rule['to'] ?? ''));
            if ($to === '') {
                continue;
            }

            // ① 常量优先（不必有 from）
            if (array_key_exists('const', $rule)) {
                if (!str_contains($to, '[]')) {
                    self::write($out, $to, self::transform($rule['const'], $rule));
                }
                continue;
            }

            $from = trim((string) ($rule['from'] ?? ''));

            // ② 数组遍历（任一侧含 []）
            if ($from !== '' && (str_contains($from, '[]') || str_contains($to, '[]'))) {
                $list = self::pickList($data, $from);
                if ($list === []) {
                    if (array_key_exists('default', $rule) && !str_contains($to, '[]')) {
                        self::write($out, $to, self::transform($rule['default'], $rule));
                    }
                    continue;   // 空列表：不凭空造空数组（与"取不到跳过"同口径）
                }
                self::writeList($out, $to, $list, $rule);
                continue;
            }

            // ③ 普通取值
            $val = $from === '' ? null : self::pick($data, $from);
            if ($val === null) {
                if (array_key_exists('default', $rule)) {
                    self::write($out, $to, self::transform($rule['default'], $rule));
                }
                continue;   // 取不到且无兜底：跳过（不凭空写空值）
            }
            self::write($out, $to, self::transform($val, $rule));
        }

        return $out;
    }

    /**
     * 点号路径取值（支持数组下标，如 `data.0.app-token`）
     *
     * @return mixed 取不到返回 null
     */
    public static function pick(array $data, string $path): mixed
    {
        $path = trim($path);
        if ($path === '') {
            return null;
        }
        $cur = $data;
        foreach (explode('.', $path) as $seg) {
            if (is_array($cur) && array_key_exists($seg, $cur)) {
                $cur = $cur[$seg];
                continue;
            }
            if (is_array($cur) && ctype_digit($seg) && array_key_exists((int) $seg, $cur)) {
                $cur = $cur[(int) $seg];
                continue;
            }
            return null;
        }
        return $cur;
    }

    /**
     * 数组遍历取值：`items[].sku` → `[sku1, sku2, …]`
     *
     * 无 `[]` 时退化为"取该路径的值，是数组就原样、标量就包成单元素数组"。
     *
     * @return array<int,mixed>
     */
    public static function pickList(array $data, string $path): array
    {
        $path = trim($path);
        if ($path === '') {
            return [];
        }
        if (!str_contains($path, '[]')) {
            $v = self::pick($data, $path);
            if (is_array($v)) {
                return array_values($v);
            }
            return $v === null ? [] : [$v];
        }

        [$head, $tail] = explode('[]', $path, 2);
        $head = trim($head, '.');
        $tail = trim($tail, '.');
        $base = $head === '' ? $data : self::pick($data, $head);
        if (!is_array($base)) {
            return [];
        }

        $out = [];
        foreach ($base as $item) {
            if ($tail === '') {
                $out[] = $item;
                continue;
            }
            if (!is_array($item)) {
                continue;   // 标量项无法再取子路径：跳过（不硬塞）
            }
            $v = self::pick($item, $tail);
            if ($v !== null) {
                $out[] = $v;
            }
        }
        return $out;
    }

    // ────────────────────────── 内部 ──────────────────────────

    /** 点号路径赋值（逐级创建中间层；支持数字下标段） */
    private static function write(array &$out, string $path, mixed $val): void
    {
        $segs = explode('.', trim($path));
        $last = array_pop($segs);
        $cur  = &$out;
        foreach ($segs as $seg) {
            if ($seg === '') {
                continue;
            }
            if (!isset($cur[$seg]) || !is_array($cur[$seg])) {
                $cur[$seg] = [];
            }
            $cur = &$cur[$seg];
        }
        if ($last !== null && $last !== '') {
            $cur[$last] = $val;
        }
        unset($cur);
    }

    /**
     * 数组结果写入
     *
     *   · `to` 含 `[]`（`details[].code`）→ 按**下标对齐**写成对象数组；
     *   · `to` 不含 `[]`（`qty_list`）→ 整列作为数组赋值。
     */
    private static function writeList(array &$out, string $to, array $list, array $rule): void
    {
        if (!str_contains($to, '[]')) {
            self::write($out, $to, array_map(static fn ($v): mixed => self::transform($v, $rule), $list));
            return;
        }

        [$head, $tail] = explode('[]', $to, 2);
        $head = trim($head, '.');
        $tail = trim($tail, '.');
        if ($head === '') {
            return;   // 根级 [].yyy 不支持（该条跳过）
        }

        $rows = [];
        foreach ($list as $item) {
            if ($tail === '') {
                $rows[] = self::transform($item, $rule);
                continue;
            }
            $row = [];
            self::write($row, $tail, self::transform($item, $rule));
            $rows[] = $row;
        }

        // ⚠ 同一下标数组常由**多条规则共建**（`items[].sku → details[].code` 与
        //   `items[].qty → details[].num` 是同一批数据的两个字段）：这里必须**逐行合并**，
        //   不能整体覆盖 —— 否则后一条规则会把前一条写进去的字段冲掉
        //   （2026-10-08 单测抓到：`details` 只剩 num，code 消失）。
        $existing = self::pick($out, $head);
        if (is_array($existing) && count($existing) === count($rows)) {
            foreach ($rows as $i => $row) {
                if (is_array($row) && is_array($existing[$i] ?? null)) {
                    $rows[$i] = array_merge($existing[$i], $row);   // 已有字段 + 本次字段
                }
            }
        }

        self::write($out, $head, $rows);
    }

    /**
     * 枚举翻译 + 类型转换（顺序：**先 map 后 type** —— map 的键说的是源值）
     *
     * 未知 `type` / 转换失败 → **保留原值**（不静默变成 0 或空串）。
     */
    private static function transform(mixed $val, array $rule): mixed
    {
        // ① 枚举翻译
        $map = $rule['map'] ?? null;
        if (is_array($map) && $map !== []) {
            $key = is_scalar($val) ? (string) $val : '';
            if ($key !== '' && array_key_exists($key, $map)) {
                $val = $map[$key];
            }
        }

        // ② 类型转换
        $type = strtolower(trim((string) ($rule['type'] ?? '')));
        if ($type === '' || !in_array($type, self::TYPES, true)) {
            return $val;
        }

        return match ($type) {
            'int'    => self::toNumber($val, true),
            'float'  => self::toNumber($val, false),
            'string' => is_array($val) ? (string) json_encode($val, JSON_UNESCAPED_UNICODE) : (string) $val,
            'bool'   => in_array(strtolower((string) $val), ['1', 'true', 'yes', 'on', '是'], true),
            'array'  => self::toArray($val),
            'join'   => is_array($val) ? implode((string) ($rule['sep'] ?? ','), array_map('strval', $val)) : (string) $val,
            'json'   => is_array($val) ? (string) json_encode($val, JSON_UNESCAPED_UNICODE) : (string) $val,
            default  => $val,
        };
    }

    /** 数字转换：**非数字保留原值**（不洗成 0） */
    private static function toNumber(mixed $val, bool $int): mixed
    {
        if (is_bool($val)) {
            return $int ? (int) $val : (float) $val;
        }
        if (is_int($val) || is_float($val)) {
            return $int ? (int) $val : (float) $val;
        }
        if (is_string($val)) {
            $s = trim(str_replace(',', '', $val));   // 容忍千分位
            if (is_numeric($s)) {
                return $int ? (int) $s : (float) $s;
            }
        }
        return $val;
    }

    /** 数组化：数组原样；JSON 串解析；其它包成单元素数组 */
    private static function toArray(mixed $val): array
    {
        if (is_array($val)) {
            return $val;
        }
        if (is_string($val)) {
            $decoded = json_decode(trim($val), true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return $val === null ? [] : [$val];
    }
}
