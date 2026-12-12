<?php

namespace base\sync;

use data\model\SyncMapRule;

/**
 * 字段映射引擎：**外部字段 ↔ 本地列** 的双向翻译（含子表/明细行）
 *
 * ## 一条映射行的语义
 *
 * | 列 | 作用 |
 * |----|------|
 * | `local_field` / `ext_field` | 本地列名 ↔ 外部字段名（**支持点号路径**，如 `units.0.number`，`0` 表示数组下标） |
 * | `source` | 1=字段对字段；2=常量（仅推送方向有意义）；3=查找（`lookup_spec` 指向 `cd_sync_map_rule.scope`）；4=引用翻译（同 3，语义更明确） |
 * | `direction` | 1=仅拉取（推送不下发）／2=仅推送（拉取不覆盖）／3=双向（默认） |
 * | `const_value` | source=2 时的值 |
 * | `lookup_spec` | source=3/4 时的作用域名（缺省用 `local_field`） |
 * | `value_map` | 内联"值字典"（JSON 对象；拉取取键→值，推送取反向） |
 * | `clear_on_empty` | 外部值为空时：1=写入空值，0=**保持本地原值不动** |
 * | `required` | 拉取时该外部字段缺失即算这条记录的"行级错误" |
 * | `default_value` | 推送时本地为空则用该默认值 |
 *
 * ## 子表（明细行）——三行声明法
 *
 * 1. **组行**：`is_subtable=1` + `local_field`=子表**逻辑表名** + `ext_field`=外部**数组路径**（如 `detail_list`）
 *    + `sub_fk`=子表里**指回父行**的外键列（如 `master_id`）+ `line_key`=子表**行键列**（如 `item_name`）
 *    + `subtable_mode`=1 逐行 upsert／2 整表替换；
 * 2. **子字段行**：`parent_field`=组行的 `local_field`，其余列与普通映射行同义（`ext_field` 写**数组元素内**的路径）；
 * 3. 组行与子字段行都**不参与**父行的标量映射（`extract()`/`compose()` 会跳过它们）。
 *
 * 语义对齐业界（§11.8 修正 3）：金蝶云星空的 `IsDeleteEntry` 三分支、NetSuite 的 keyed/non-keyed 子表 ——
 * 有稳定行键 ⇒ 逐行增改；没有行键 ⇒ 只能整表替换（`subtable_mode=2`）。**禁止**默认整表删重插
 * （会丢自定义字段、触发无谓的写入事件）。
 *
 * **值映射一律外置**（对齐 OIC Lookups / SAP Value Mapping，§11.8 修正 4）：
 * 内联 `value_map` 适合少量固定对；成规模、需导入导出的映射走 `cd_sync_map_rule`。
 *
 * @author guangtui
 */
final class FieldMap
{
    /** 取数方式 */
    public const SRC_FIELD  = 1;
    public const SRC_CONST  = 2;
    public const SRC_LOOKUP = 3;
    public const SRC_REF    = 4;

    /** 字段方向（2026-10-10 加：外部保存接口常只收部分字段，读字段回传会被拒或改写） */
    public const DIR_PULL = 1;   // 只从外部取（拉取写本地，推送不下发）
    public const DIR_PUSH = 2;   // 只往外部送（本地算出，拉取不覆盖）
    public const DIR_BOTH = 3;   // 双向（默认）

    /** 子表模式 */
    public const SUB_ROW     = 1;   // 逐行 upsert（按 line_key 定位子行）
    public const SUB_REPLACE = 2;   // 整表替换（先清该父行下全部子行再插入）

    private array $fields;
    private array $groups           = [];   // 子表组行
    private array $childrenByGroup  = [];   // 组名 => 子字段行[]

    public function __construct(array $fields)
    {
        $this->fields = array_values($fields);

        foreach ($this->fields as $f) {
            if ((int) ($f['is_subtable'] ?? 0) !== 1) {
                continue;
            }
            $group = trim((string) ($f['local_field'] ?? ''));
            $path  = trim((string) ($f['ext_field'] ?? ''));
            $fk    = trim((string) ($f['sub_fk'] ?? ''));
            if ($group === '' || $path === '' || $fk === '') {
                throw SyncException::config(
                    '子表组声明不完整：需要 local_field(子表逻辑表名) + ext_field(外部数组路径) + sub_fk(子表回指父行的外键列)'
                );
            }
            $this->groups[] = $f;
        }

        foreach ($this->fields as $f) {
            $parent = trim((string) ($f['parent_field'] ?? ''));
            if ($parent !== '') {
                $this->childrenByGroup[$parent][] = $f;
            }
        }

        // fail-closed：声明了子表组却没有子字段映射 ⇒ 报错，而不是"主表写对、明细全空"
        foreach ($this->groups as $g) {
            $name = trim((string) $g['local_field']);
            if (empty($this->childrenByGroup[$name])) {
                throw SyncException::config(
                    "子表组「{$name}」没有任何子字段映射（子字段行的 parent_field 要指向它），拒绝静默丢明细"
                );
            }
        }
    }

    // ── 拉取：外部行 → 本地 payload ───────────────────────────────────────────

    /**
     * @return array{data:array,missing:array,errors:array} data=本地列→值；missing=缺失的必填外部字段；errors=行级问题
     */
    public function extract(array $extRow): array
    {
        return $this->mapFields($this->scalarFields(), $extRow, true);
    }

    /** 单个明细元素 → 子表行 payload（不含 `sub_fk`，由 Executor 填父主键） */
    public function extractChild(array $elem, string $groupLocalField): array
    {
        return $this->mapFields($this->childrenOf($groupLocalField), $elem, true);
    }

    // ── 推送：本地行 → 外部 payload ───────────────────────────────────────────

    /**
     * @return array{data:array,errors:array} data=外部字段→值（点号路径已展开）
     */
    public function compose(array $localRow): array
    {
        return $this->mapFields($this->scalarFields(), $localRow, false);
    }

    /** 单个子表行 → 明细元素 payload */
    public function composeChild(array $childRow, string $groupLocalField): array
    {
        return $this->mapFields($this->childrenOf($groupLocalField), $childRow, false);
    }

    // ── 子表结构查询 ──────────────────────────────────────────────────────────

    /** 子表组行[] */
    public function groups(): array
    {
        return $this->groups;
    }

    /** 某组的子字段行[] */
    public function childrenOf(string $groupLocalField): array
    {
        return $this->childrenByGroup[trim($groupLocalField)] ?? [];
    }

    /** 组行的外键列名（子表回指父行的列） */
    public static function groupFk(array $group): string
    {
        return trim((string) ($group['sub_fk'] ?? ''));
    }

    /** 组行的行键列名（空串=没有稳定行键，只能整表替换） */
    public static function groupLineKey(array $group): string
    {
        return trim((string) ($group['line_key'] ?? ''));
    }

    /** 组行的子表逻辑表名 */
    public static function groupTable(array $group): string
    {
        return trim((string) ($group['local_field'] ?? ''));
    }

    /** 组行是否为"整表替换"模式 */
    public static function isReplaceMode(array $group): bool
    {
        return (int) ($group['subtable_mode'] ?? self::SUB_ROW) === self::SUB_REPLACE;
    }

    // ── 翻译内核（父行与子表行共用一套）────────────────────────────────────────

    /** 只参与父行标量映射的字段行（排除子表组行与子字段行） */
    private function scalarFields(): array
    {
        return array_values(array_filter($this->fields, static function (array $f): bool {
            if ((int) ($f['is_subtable'] ?? 0) === 1) {
                return false;
            }

            return trim((string) ($f['parent_field'] ?? '')) === '';
        }));
    }

    /**
     * 共用映射内核
     *
     * @param array $fields  参与本次映射的字段行
     * @param array $row     源行
     * @param bool  $toLocal true=外部→本地；false=本地→外部
     */
    private function mapFields(array $fields, array $row, bool $toLocal): array
    {
        $data    = [];
        $missing = [];
        $errors  = [];

        foreach ($fields as $f) {
            $local = trim((string) ($f['local_field'] ?? ''));
            $ext   = trim((string) ($f['ext_field'] ?? ''));
            $src   = (int) ($f['source'] ?? self::SRC_FIELD);
            $dir   = (int) ($f['direction'] ?? self::DIR_BOTH);

            // 方向过滤：只拉取的不下发；只推送的不覆盖本地
            if ($toLocal && $dir === self::DIR_PUSH) {
                continue;
            }
            if (!$toLocal && $dir === self::DIR_PULL) {
                continue;
            }

            if ($toLocal) {
                if ($src === self::SRC_CONST) {
                    continue;   // 常量映射在拉取方向无意义（外部没有这个字段）
                }
                if ($local === '' || $ext === '') {
                    continue;
                }

                $has   = self::has($row, $ext);
                $value = $has ? self::pick($row, $ext) : null;
                if (!$has || $value === null || $value === '') {
                    if ((int) ($f['required'] ?? 0) === 1) {
                        $missing[] = $ext;
                    }
                    if ((int) ($f['clear_on_empty'] ?? 0) === 1) {
                        $data[$local] = null;
                    }
                    continue;   // 默认保持本地原值（不写这一列）
                }
                if (is_array($value)) {
                    $errors[] = "字段「{$local}」取到的外部值是数组/对象（路径 {$ext}），需声明子表或改用具体子路径";
                    continue;
                }
                $data[$local] = $this->translateToLocal($f, (string) $value);
                continue;
            }

            // 推送方向
            if ($ext === '') {
                continue;   // 只落本地、不推外部
            }
            if ($src === self::SRC_CONST) {
                self::put($data, $ext, trim((string) ($f['const_value'] ?? '')));
                continue;
            }

            $value = $local === '' ? null : self::pick($row, $local);
            if ($value === null || $value === '') {
                $def = (string) ($f['default_value'] ?? '');
                if ($def !== '') {
                    $value = $def;
                } elseif ((int) ($f['clear_on_empty'] ?? 0) !== 1) {
                    continue;   // 本地为空且不要求清空 → 不下发（让外部保留原值）
                }
            }
            if (is_array($value)) {
                $errors[] = "字段「{$local}」的值是数组，无法作为单个外部字段下发（主子孙结构请走子表声明）";
                continue;
            }
            self::put($data, $ext, $this->translateToExt($f, $value === null ? null : (string) $value));
        }

        return ['data' => $data, 'missing' => $missing, 'errors' => $errors];
    }

    // ── 值翻译 ────────────────────────────────────────────────────────────────

    /** 外部值 → 本地值（内联 value_map 优先；其次 ref/lookup 走 cd_sync_map_rule） */
    private function translateToLocal(array $f, string $value): ?string
    {
        $map = self::inlineMap($f);
        if ($map !== [] && array_key_exists($value, $map)) {
            return (string) $map[$value];
        }

        $src = (int) ($f['source'] ?? self::SRC_FIELD);
        if (in_array($src, [self::SRC_LOOKUP, self::SRC_REF], true)) {
            return self::lookupRule($f, $value, true);
        }

        return $value;
    }

    /** 本地值 → 外部值（内联 value_map 反查；其次 ref/lookup 走 cd_sync_map_rule） */
    private function translateToExt(array $f, ?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $map = self::inlineMap($f);
        if ($map !== []) {
            $rev = array_flip($map);
            if (array_key_exists($value, $rev)) {
                return (string) $rev[$value];
            }
        }

        $src = (int) ($f['source'] ?? self::SRC_FIELD);
        if (in_array($src, [self::SRC_LOOKUP, self::SRC_REF], true)) {
            return self::lookupRule($f, $value, false);
        }

        return $value;
    }

    /** 内联字典：`{"外部值":"本地值"}`（也容忍 `[{"ext":..,"local":..}]` 形态） */
    private static function inlineMap(array $f): array
    {
        $raw = trim((string) ($f['value_map'] ?? ''));
        if ($raw === '') {
            return [];
        }
        $json = json_decode($raw, true);
        if (!is_array($json)) {
            return [];
        }

        $out = [];
        foreach ($json as $k => $v) {
            if (is_array($v)) {
                $ext = (string) ($v['ext'] ?? $v['ext_value'] ?? '');
                $loc = (string) ($v['local'] ?? $v['local_value'] ?? '');
                if ($ext !== '') {
                    $out[$ext] = $loc;
                }
                continue;
            }
            $out[(string) $k] = (string) $v;
        }

        return $out;
    }

    /**
     * 外置值映射表查询（`cd_sync_map_rule`）
     *
     * direction：1=外部转本地 2=本地转外部 3=双向；查不到时**原样返回**（宽松），
     * 需要"查不到就报错"的场景由 `required` 或 doctor 提示兜。
     */
    private static function lookupRule(array $f, string $value, bool $toLocal): ?string
    {
        $scope = trim((string) ($f['lookup_spec'] ?? ''));
        if ($scope === '') {
            $scope = trim((string) ($f['local_field'] ?? ''));
        }
        if ($scope === '') {
            return $value;
        }

        $objectId = (string) ($f['object_id'] ?? '');
        $need     = $toLocal ? 1 : 2;
        $col      = $toLocal ? 'ext_value' : 'local_value';
        $want     = $toLocal ? 'local_value' : 'ext_value';

        $row = SyncMapRule::where('object_id', $objectId)
            ->where('scope', $scope)
            ->where($col, $value)
            ->whereIn('direction', [$need, 3])
            ->where('status', 1)
            ->find();

        return $row === null ? $value : (string) $row[$want];
    }

    // ── 点号路径读写 ──────────────────────────────────────────────────────────

    /** 是否存在该路径（区别"值就是 null"与"根本没有这个键"） */
    public static function has(array $row, string $path): bool
    {
        $cur = $row;
        foreach (explode('.', $path) as $seg) {
            if (is_array($cur) && array_key_exists($seg, $cur)) {
                $cur = $cur[$seg];
                continue;
            }

            return false;
        }

        return true;
    }

    /** 按点号路径取值（`a.b.0.c`；不存在返回 null） */
    public static function pick(array $row, string $path)
    {
        $cur = $row;
        foreach (explode('.', $path) as $seg) {
            if (is_array($cur) && array_key_exists($seg, $cur)) {
                $cur = $cur[$seg];
                continue;
            }

            return null;
        }

        return $cur;
    }

    /** 按点号路径写值（自动建中间层；数字段建数组，其余建对象） */
    public static function put(array &$row, string $path, $value): void
    {
        $segs = explode('.', $path);
        $last = array_pop($segs);
        $cur  = &$row;
        foreach ($segs as $seg) {
            if (!isset($cur[$seg]) || !is_array($cur[$seg])) {
                $cur[$seg] = [];
            }
            $cur = &$cur[$seg];
        }
        $cur[$last] = $value;
    }
}
