<?php
declare(strict_types=1);

namespace base;

use think\facade\Db;

/**
 * 行值翻译：字典类字段（外键 / 枚举 / 多选）的"值 → 名称"
 *
 * 2026-11-18 第 12/13 轮真机评审：打印件与导出文件此前直接输出**原值** ——
 * "墓位 15 / 逝者 9 / 收款方式 2"，客户看不懂，园里拿去做台账还要人工二次翻译。
 *
 * 为什么抽成独立类：打印（PrintService）与导出（ExportService）是同一需求、
 * 同一份 `cd_field` 元数据，逻辑必须单一事实源，避免两处翻译口径漂移。
 *
 * 字典来源两级（优先级从高到低）：
 *   ① `cd_field.sql`：执行后取第 1 列 → 第 2 列（动态字典，如墓位编号）；
 *   ② `cd_field.config`：静态枚举，"名称|值"逐行解析。
 * 翻不出来保持原值（宁可见 ID，也不静默丢信息）。
 */
class FieldTranslator
{
    /**
     * @param string $menuId 菜单 id
     * @param array  $rows   数据行（每行是关联数组）
     * @return array 翻译后的行（不修改入参）
     */
    public static function rows(string $menuId, array $rows): array
    {
        if (!$rows || $menuId === '') {
            return $rows;
        }

        $maps = self::maps($menuId);
        // 日期类字段（type=9 日期框）：数据库是 datetime，只填了日期时后端补 `00:00:00`，
        // 打印件与导出会出现 `2026-11-18 00:00:00`（2026-11-18 第 15 轮评审）。
        // 日期语义的列统一截到日；真带时分的数据（如精确到秒的收款时间）不在这里处理。
        $dateFields = self::dateFields($menuId);

        if ($maps === [] && $dateFields === []) {
            return $rows;
        }

        foreach ($rows as &$r) {
            if (!is_array($r)) {
                continue;
            }
            foreach ($dateFields as $field) {
                if (!array_key_exists($field, $r)) {
                    continue;
                }
                $v = (string) $r[$field];
                if (preg_match('/^(\d{4}-\d{2}-\d{2}) 00:00:00$/', $v, $m) === 1) {
                    $r[$field] = $m[1];
                }
            }
            foreach ($maps as $field => $map) {
                if (!array_key_exists($field, $r)) {
                    continue;
                }
                $v = (string) $r[$field];
                if ($v === '') {
                    continue;
                }
                // 字典字段的空外键在库里常存 0（或 NULL 被模型转成 0）：
                // 打印件/导出里显示成 `0` 像是真的编号（2026-11-18 第 4 轮复测 P1-4）。
                // 口径：字典字段、值 0、且字典里没有 0 这个键 → 输出 `—`。
                if ($v === '0' && !isset($map['0'])) {
                    $r[$field] = '—';
                    continue;
                }
                // 多选存逗号串：逐段翻译后用顿号连接（与列表 label formatter 同款展示口径）
                if (str_contains($v, ',')) {
                    $parts = array_map(static function ($one) use ($map) {
                        $one = trim($one);
                        return $map[$one] ?? $one;
                    }, explode(',', $v));
                    $r[$field] = implode('、', $parts);
                    continue;
                }
                if (isset($map[$v])) {
                    $r[$field] = $map[$v];
                }
            }
        }
        unset($r);
        return $rows;
    }

    /**
     * 建字段级字典表：field => [值 => 名称]
     *
     * @return array<string, array<string, string>>
     */
    public static function maps(string $menuId): array
    {
        try {
            $fields = Db::name('field')->where('menu_id', $menuId)->whereNull('delete_time')
                ->whereIn('type', [5, 6, 7, 8, 29, 30])
                ->field('field,type,sql,config')->select()->toArray();
        } catch (\Throwable $e) {
            return [];
        }

        $maps = [];
        foreach ((array) $fields as $f) {
            $field = (string) ($f['field'] ?? '');
            if ($field === '') {
                continue;
            }
            $map = self::mapFromSql((string) ($f['sql'] ?? ''));
            if ($map === []) {
                $map = self::mapFromConfig((string) ($f['config'] ?? ''));
            }
            if ($map !== []) {
                $maps[$field] = $map;
            }
        }
        return $maps;
    }

    /**
     * 日期类字段清单（type=9 日期框）
     *
     * @return string[]
     */
    public static function dateFields(string $menuId): array
    {
        try {
            $cols = Db::name('field')->where('menu_id', $menuId)->whereNull('delete_time')
                ->where('type', 9)->column('field');
        } catch (\Throwable $e) {
            return [];
        }
        return array_values(array_map('strval', (array) $cols));
    }

    /** 动态字典：执行字段 SQL，取前两列 */
    private static function mapFromSql(string $sql): array
    {
        $sql = trim($sql);
        if ($sql === '') {
            return [];
        }
        // 数据源 SQL 里可能有 {app_id} 占位（预置菜单的字段就是这种写法）
        $sql = str_replace('{app_id}', (string) current_app_id(), $sql);
        try {
            $rows = (array) Db::query($sql);
        } catch (\Throwable $e) {
            return [];
        }
        $map = [];
        foreach ($rows as $row) {
            $vals = array_values((array) $row);
            if (count($vals) >= 2) {
                $map[(string) $vals[0]] = (string) $vals[1];
            }
        }
        return $map;
    }

    /** 静态字典：`名称|值` 逐行 */
    private static function mapFromConfig(string $cfg): array
    {
        $cfg = trim($cfg);
        if ($cfg === '' || !function_exists('split_option_lines')) {
            return [];
        }
        $map = [];
        foreach (split_option_lines($cfg) as $pair) {
            $parts = explode('|', (string) $pair);
            if (count($parts) >= 2) {
                $map[trim($parts[1])] = trim($parts[0]);
            }
        }
        return $map;
    }
}
