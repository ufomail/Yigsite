<?php
declare(strict_types=1);

namespace base;

use think\facade\Db;

/**
 * 主键补齐 / 插入（**双主键时代兼容**，2026-09-24）
 * ------------------------------------------------------------------
 * 背景：模型写入有 `onBeforeInsert` 钩子生成 ULID 主键（见 `template/data/model/hooks/public_id.php`），
 * 但**查询构造器（`Db::name()`）不触发模型事件**——ULID 主键表没有 AUTO_INCREMENT，
 * 这些路径插入时会缺主键 → MySQL 报 `Field 'id' doesn't have a default value`（日志/词条/字段集全断）。
 *
 * 因此凡"查询构造器直插元数据表"处，统一经本类补主键：
 *   · `cd_table.pk_type = 'ulid'` → 缺主键时用 `Ulid::generate()` 补，**并回填到数组**；
 *   · 其余（int 自增）→ 原样不动，行为与历史逐字节一致（双时代兼容、零 churn）。
 *
 * 用法：
 *   Db::name('syslog')->insert(PkGen::fill('syslog', $data));          // 单行
 *   Db::name('ui_lang')->insertAll(PkGen::fillAll('ui_lang', $rows));  // 批量
 *   $id = PkGen::insert('table', $row);                                // 插入并取回主键（测试夹具常用）
 *
 * 作者：guangtui
 */
final class PkGen
{
    /** 裸表名（`cd_table.table_name`）→ ['pk' => 主键列, 'ulid' => 是否 ULID 主键]（请求级缓存） */
    private static array $cache = [];

    /**
     * 取表的主键元信息（查不到 `cd_table` 行时按「int 自增 + 主键 id」兜底）
     *
     * @param string $bare 裸表名（不含 `cd_` 前缀，与 `cd_table.table_name` 同口径）
     * @return array{pk:string,ulid:bool}
     */
    public static function meta(string $bare): array
    {
        if (!isset(self::$cache[$bare])) {
            $row = null;
            try {
                $row = Db::name('table')->where('table_name', $bare)
                    ->whereNull('delete_time')->find();
            } catch (\Throwable $e) {
                $row = null;   // 元数据表不可用 → 兜底 int 自增，不阻断写入
            }
            self::$cache[$bare] = [
                'pk'   => (string) (($row['pk_id'] ?? '') ?: 'id'),
                'ulid' => strtolower(trim((string) ($row['pk_type'] ?? ''))) === 'ulid',
            ];
        }
        return self::$cache[$bare];
    }

    /** 主键是否缺失（ULID 无 `0` 哨兵语义，故显式枚举四种"空"） */
    public static function missing($v): bool
    {
        return $v === null || $v === '' || $v === 0 || $v === '0';
    }

    /** 补齐单行主键（仅 ULID 表且缺主键时生成），返回补齐后的行 */
    public static function fill(string $bare, array $row): array
    {
        $m = self::meta($bare);
        if ($m['ulid'] && (!array_key_exists($m['pk'], $row) || self::missing($row[$m['pk']]))) {
            $row[$m['pk']] = Ulid::generate();
        }
        return $row;
    }

    /** 批量补齐（`insertAll` 用） */
    public static function fillAll(string $bare, array $rows): array
    {
        $out = [];
        foreach ($rows as $k => $r) {
            $out[$k] = is_array($r) ? self::fill($bare, $r) : $r;
        }
        return $out;
    }

    /**
     * 插入一行并返回主键值（测试夹具与"插完要拿 id"处用）
     *
     * int 自增表走 `insertGetId()`（与历史一致）；ULID 表显式补主键后 `insert()` 并回填值。
     */
    public static function insert(string $bare, array $row): int|string
    {
        $m = self::meta($bare);
        if ($m['ulid']) {
            $row = self::fill($bare, $row);
            Db::name($bare)->insert($row);
            return $row[$m['pk']];
        }
        return (int) Db::name($bare)->insertGetId($row);
    }

    /** 清空元信息缓存（长驻进程/测试切换库时用） */
    public static function flush(): void
    {
        self::$cache = [];
    }
}
