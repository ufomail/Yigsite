<?php

namespace data\structure;
// 二开保护：本文件为整文件人工接管，任何生成流程（含 --force）不得覆盖或修改
//@gen:protected
// 落点说明（2026-09-14 交付边界）：原 app\sys\service\SqliteStructureService，因 app/sys 对部分客户不交付，
// 而 extend/data/model/{Table,Fieldset}.php（交付物）需调用本服务做 DDL 同步 → 迁至 extend/data/structure/
// （PSR-0：data\structure\，本目录为人工维护目录，非 `php gtsys gen data` 产物）。
// 详见 docs/_gtsys-易错点知识库.md §19 与 docs/architecture-design.md §13「交付边界」。
use base\DataSource;
use think\facade\Db;

/**
 * SQLite 物理表结构操作服务
 * 处理 SQLite 数据库的 DDL 操作（建表/加列/改列/删列/重建表等）
 * SQLite 不支持 ALTER TABLE CHANGE/DROP COLUMN（旧版本），
 * 因此删列/改列需用"新建临时表→迁移数据→重命名"方式实现
 */
class SqliteStructureService
{
    /** SQLite 版本号阈值：3.35.0 以上才原生支持 DROP COLUMN */
    const SQLITE_VERSION_DROP_COLUMN = 3035000;

    /**
     * 判断当前连接是否为 SQLite
     * @param string $connect 数据库连接名
     */
    public static function isSqlite(string $connect): bool
    {
        // 收口（2026-09-21）：走 base\DataSource::driver()，连接名非法时抛异常而不是
        // 让 `config('…type')` 返回 null → 驱动判不出来 → 静默走错 DDL 分支。
        return strtolower(DataSource::driver($connect)) === 'sqlite';
    }

    /**
     * 获取有效的连接名（空值使用默认连接）
     */
    public static function getConnectName(string $connect): string
    {
        // 收口（2026-09-21）：resolveName 对未声明的连接名抛异常（消息含可用连接清单），
        // 替代原先"原样返回一个不存在的名字、等 Db::connect() 事后炸"的写法。
        return DataSource::resolveName($connect);
    }

    /**
     * 取原生 SQL 连接对象（本类所有 DDL 的入口）
     *
     * 为什么要有这一层：`Db::connect()` 对外声明的返回类型是 `ConnectionInterface`，
     * 该接口上并没有 `query()/execute()/getSchemaInfo()`；真正实现这些方法的是其子类
     * `think\db\PDOConnection`（Sqlite/Mysql/Pgsql 等驱动都继承它）。直接写
     * `Db::connect(...)->query(...)` 会被 phpstan 逐处误报 `method.notFound`（本类 26 处）。
     * 这里用局部 `@var` 把类型说清楚，**运行期仍是同一次 `Db::connect()`**，无行为变化。
     *
     * @param string $connectName 已解析的数据库连接名
     * @return \think\db\PDOConnection
     */
    private static function conn(string $connectName)
    {
        /** @var \think\db\PDOConnection $connection */
        $connection = Db::connect($connectName);
        return $connection;
    }

    /**
     * SQLite 标识符加双引号引用
     */
    public static function quote(string $name): string
    {
        return '"' . $name . '"';
    }

    /**
     * 检查物理表是否存在
     * @param string $table 表名（含前缀）
     */
    public static function tableExists(string $table, string $connect): bool
    {
        $connectName = self::getConnectName($connect);
        $rows = self::conn($connectName)->query(
            "SELECT count(*) AS c FROM sqlite_master WHERE type='table' AND name=?",
            [$table]
        );
        return !empty($rows) && $rows[0]['c'] > 0;
    }

    /**
     * 获取物理表的列信息（PRAGMA table_info）
     * 返回字段：cid, name, type, notnull, dflt_value, pk
     */
    public static function getTableColumns(string $table, string $connect): array
    {
        $connectName = self::getConnectName($connect);
        return self::conn($connectName)->query("PRAGMA table_info(" . self::quote($table) . ")");
    }

    /**
     * 检查列是否存在
     */
    public static function columnExists(string $table, string $column, string $connect): bool
    {
        $cols = self::getTableColumns($table, $connect);
        foreach ($cols as $col) {
            if ($col['name'] === $column) return true;
        }
        return false;
    }

    /**
     * 检查列是否已建索引
     */
    public static function tableHasIndex(string $table, string $column, string $connect): bool
    {
        $connectName = self::getConnectName($connect);
        $indexes = self::conn($connectName)->query("PRAGMA index_list(" . self::quote($table) . ")");
        foreach ($indexes as $idx) {
            $info = self::conn($connectName)->query("PRAGMA index_info(" . self::quote($idx['name']) . ")");
            foreach ($info as $col) {
                if ($col['name'] === $column) return true;
            }
        }
        return false;
    }

    /**
     * 获取建表 SQL（sqlite_master.sql）
     */
    public static function getTableSql(string $table, string $connect): ?string
    {
        $connectName = self::getConnectName($connect);
        $rows = self::conn($connectName)->query(
            "SELECT sql FROM sqlite_master WHERE type='table' AND name=?",
            [$table]
        );
        return $rows[0]['sql'] ?? null;
    }

    /**
     * 获取表的索引建语句列表
     */
    public static function getIndexSqlList(string $table, string $connect): array
    {
        $connectName = self::getConnectName($connect);
        $rows = self::conn($connectName)->query(
            "SELECT sql FROM sqlite_master WHERE type='index' AND tbl_name=? AND sql IS NOT NULL",
            [$table]
        );
        return array_column($rows, 'sql');
    }

    /**
     * 构建列定义（类型/长度/默认值）
     * 根据 cd_fieldset 的 datatype/length 直接生成 SQLite DDL 片段
     */
    public static function buildColumnDef(array $field): array
    {
        $datatype = !empty($field['datatype']) ? $field['datatype'] : 'varchar';
        $lenStr = !empty($field['length']) ? $field['length'] : '';
        $decimal = '';
        $dt = strtolower($datatype);

        // 大文本/时间族不支持长度参数（与 MySQL 版 `FieldStructureService::buildColumnDef()` 同口径；
        // 2026-10-20 补齐：原先漏了 tinytext/date/datetime/time/timestamp，会生成 datetime(255) 这类非法声明）
        if (in_array($dt, ['text', 'tinytext', 'mediumtext', 'longtext', 'date', 'datetime', 'time', 'timestamp'])) {
            $typeStr = $datatype;
        } else {
            if ($lenStr === '') {
                $defaults = [
                    'varchar'  => '255', 'char' => '255', 'string' => '255',
                    'int'      => '11', 'integer' => '11', 'bigint' => '20',
                    'smallint' => '6', 'tinyint' => '4',
                    'decimal'  => '10', 'float' => '10', 'double' => '10', 'real' => '10',
                ];
                $lenStr = $defaults[$dt] ?? '255';
            }
            if (in_array($dt, ['decimal', 'float', 'double', 'real'])) {
                // length 已自行携带精度（如 "10,2"）时不再追加默认小数位，避免生成 decimal(10,2,2) 非法 DDL
                // （2026-10-20 修：本文件原缺此判断，SQLite 下建含 decimal 的表必报 near "," syntax error，
                //   MySQL 版 FieldStructureService 早已有同样判断，属两实现漂移）
                if (strpos($lenStr, ',') === false) {
                    $decimal = ',2';
                }
            }
            $typeStr = "{$datatype}({$lenStr}{$decimal})";
        }

        // 处理默认值
        $defaultValue = '';
        if (!empty($field['default_value']) || is_numeric($field['default_value'] ?? '')) {
            $defaultValue = "DEFAULT '" . $field['default_value'] . "'";
        } else {
            $defaultValue = 'DEFAULT NULL';
        }

        return [
            'success' => true,
            'typeStr' => $typeStr,
            'defaultValue' => $defaultValue,
            'datatype' => $datatype,
            'maxlen' => $lenStr,
            'decimal' => $decimal,
        ];
    }

    /**
     * 创建物理表（仅主键 + 字段映射中的列）
     * SQLite 自增主键必须用 INTEGER PRIMARY KEY AUTOINCREMENT
     */
    public static function createTable(string $table, string $connect, string $pkId, array $fieldByCol): void
    {
        DataSource::assertWritable($connect, '建表');
        $connectName = self::getConnectName($connect);

        $cols = [];
        $cols[] = self::quote($pkId) . ' INTEGER PRIMARY KEY AUTOINCREMENT';

        foreach ($fieldByCol as $col => $field) {
            if ($col === $pkId) continue;
            $def = self::buildColumnDef($field);
            if ($def['success']) {
                $cols[] = self::quote($col) . ' ' . $def['typeStr'] . ' ' . $def['defaultValue'];
            }
        }

        $sql = "CREATE TABLE IF NOT EXISTS " . self::quote($table) . " (\n  " . implode(",\n  ", $cols) . "\n)";
        self::conn($connectName)->execute($sql);
    }

    /**
     * 新增列（ALTER TABLE ADD COLUMN）
     * SQLite 只允许一次加一列，不支持 NOT NULL 约束
     */
    public static function addColumn(array $field, string $table, string $connect): void
    {
        DataSource::assertWritable($connect, '加列');
        $connectName = self::getConnectName($connect);
        $def = self::buildColumnDef($field);
        if (!$def['success']) return;

        $columns = explode('|', $field['field']);
        foreach ($columns as $column) {
            if (self::columnExists($table, $column, $connect)) continue;
            $sql = "ALTER TABLE " . self::quote($table) . " ADD COLUMN " . self::quote($column) . ' ' . $def['typeStr'] . ' ' . $def['defaultValue'];
            self::conn($connectName)->execute($sql);
        }
    }

    /**
     * 重命名列（ALTER TABLE RENAME COLUMN）
     * 需要 SQLite 3.25+ 支持
     */
    public static function renameColumn(string $table, string $oldName, string $newName, string $connect): void
    {
        DataSource::assertWritable($connect, '改列名');
        $connectName = self::getConnectName($connect);
        self::conn($connectName)->execute(
            "ALTER TABLE " . self::quote($table) . " RENAME COLUMN " . self::quote($oldName) . " TO " . self::quote($newName)
        );
    }

    /**
     * 删除列
     * 优先使用 ALTER TABLE DROP COLUMN（SQLite 3.35+），
     * 若不支持则回退到重建表方式
     */
    public static function dropColumn(string $table, string $column, string $connect): void
    {
        DataSource::assertWritable($connect, '删列');
        $connectName = self::getConnectName($connect);
        if (!self::columnExists($table, $column, $connect)) return;

        try {
            self::conn($connectName)->execute(
                "ALTER TABLE " . self::quote($table) . " DROP COLUMN " . self::quote($column)
            );
        } catch (\Throwable $e) {
            // 低版本 SQLite 不支持 DROP COLUMN → 重建表
            $fields = self::getTableColumns($table, $connect);
            $desired = [];
            foreach ($fields as $f) {
                if ($f['name'] !== $column) {
                    $parsed = self::parsePragmaType($f['type']);
                    $desired[] = [
                        'field' => $f['name'], 'name' => $f['name'],
                        'type' => 1,
                        'datatype' => $parsed['datatype'],
                        'length' => $parsed['length'],
                        'default_value' => $f['dflt_value'] ?? '',
                    ];
                }
            }
            $pkId = '';
            foreach ($fields as $f) {
                if ($f['pk']) {
                    $pkId = $f['name'];
                    break;
                }
            }
            self::rebuildTableInternal($table, $desired, $pkId, 'id', $connect);
        }
    }

    /**
     * 重命名表（ALTER TABLE RENAME TO）
     */
    public static function renameTable(string $oldTable, string $newTable, string $connect): void
    {
        DataSource::assertWritable($connect, '重命名表');
        $connectName = self::getConnectName($connect);
        self::conn($connectName)->execute(
            "ALTER TABLE " . self::quote($oldTable) . " RENAME TO " . self::quote($newTable)
        );
    }

    /**
     * 安全删除表：重命名为 del_YYYYMMDD_{表名}（非 DROP）
     * 有重名时自动加后缀 _1/_2...
     */
    public static function dropTableSafe(string $fullTable, string $connect): void
    {
        DataSource::assertWritable($connect, '删表');
        $connectName = self::getConnectName($connect);
        if (!self::tableExists($fullTable, $connect)) return;

        $date = date('Ymd');
        $backupName = "del_{$date}_{$fullTable}";
        $suffix = '';
        $attempt = 0;
        while (true) {
            $name = $backupName . $suffix;
            if (!self::tableExists($name, $connect)) break;
            $attempt++;
            $suffix = "_{$attempt}";
        }

        self::conn($connectName)->execute(
            "ALTER TABLE " . self::quote($fullTable) . " RENAME TO " . self::quote($name)
        );
    }

    /**
     * 还原安全删除的表：从 del_YYYYMMDD_{表名} 重命名回来
     * 取最新一个备份（按名称排序取最后一个）
     */
    public static function restoreTable(string $fullTable, string $connect): void
    {
        DataSource::assertWritable($connect, '还原表');
        $connectName = self::getConnectName($connect);
        $escapedTable = str_replace('_', '\\_', $fullTable);
        $rows = self::conn($connectName)->query(
            "SELECT name FROM sqlite_master WHERE type='table' AND name LIKE ? ESCAPE '\\'",
            ['del\\_%' . $escapedTable]
        );
        $candidates = [];
        foreach ($rows as $row) {
            $name = $row['name'];
            if (preg_match('/^del_\d{8}_' . preg_quote($fullTable, '/') . '(_\d+)?$/', $name)) {
                $candidates[] = $name;
            }
        }
        if (empty($candidates)) return;
        sort($candidates);
        $source = array_pop($candidates);
        self::conn($connectName)->execute(
            "ALTER TABLE " . self::quote($source) . " RENAME TO " . self::quote($fullTable)
        );
    }

    /**
     * 将 SQLite PRAGMA 返回的列类型字符串解析为 datatype + length
     * 例: "INTEGER" → ['datatype'=>'int', 'length'=>'']
     *     "VARCHAR(255)" → ['datatype'=>'varchar', 'length'=>'255']
     *     "DECIMAL(10,2)" → ['datatype'=>'decimal', 'length'=>'10,2']
     */
    protected static function parsePragmaType(string $typeStr): array
    {
        $upper = strtoupper(trim($typeStr));
        if ($upper === '') return ['datatype' => 'varchar', 'length' => ''];
        $len = '';
        if (preg_match('/^(\w+)\((.+)\)$/', $upper, $m)) {
            $upper = $m[1];
            $len = $m[2];
        }
        $map = [
            'INTEGER' => 'int', 'INT' => 'int',
            'BIGINT' => 'bigint', 'SMALLINT' => 'smallint', 'TINYINT' => 'tinyint',
            'VARCHAR' => 'varchar', 'CHAR' => 'char',
            'TEXT' => 'text', 'CLOB' => 'text',
            'BLOB' => 'blob',
            'REAL' => 'decimal', 'FLOAT' => 'float', 'DOUBLE' => 'double',
            'NUMERIC' => 'decimal', 'DECIMAL' => 'decimal',
            'DATE' => 'date', 'DATETIME' => 'datetime', 'TIMESTAMP' => 'timestamp',
        ];
        $datatype = $map[$upper] ?? 'varchar';
        return ['datatype' => $datatype, 'length' => $len];
    }

    /**
     * 重建表（公开入口）
     * 用于在字段结构变更时重建整表
     */
    public static function rebuildTable(string $table, string $connect, string $pkId, array $desiredFields): void
    {
        DataSource::assertWritable($connect, '重建表');
        self::rebuildTableInternal($table, $desiredFields, $pkId, $pkId, $connect);
    }

    /**
     * 重建表（内部实现）
     * 创建临时表 → 迁移数据 → 删原表 → 重命名 → 重建索引
     * 这是 SQLite 实现 ALTER TABLE 复杂变更的标准方案
     */
    protected static function rebuildTableInternal(string $table, array $desiredFields, string $desiredPkId, string $oldPkId, string $connect): void
    {
        $connectName = self::getConnectName($connect);

        $existingCols = self::getTableColumns($table, $connect);
        $existingNames = array_column($existingCols, 'name');
        $indexSqlList = self::getIndexSqlList($table, $connect);

        $newTable = $table . '_gtsys_new';

        $cols = [];
        $cols[] = self::quote($desiredPkId) . ' INTEGER PRIMARY KEY AUTOINCREMENT';

        $selectCols = [];
        $selectCols[] = self::quote($desiredPkId);

        foreach ($desiredFields as $f) {
            $colName = $f['field'];
            if ($colName === $desiredPkId) continue;
            $def = self::buildColumnDef($f);
            if ($def['success']) {
                $cols[] = self::quote($colName) . ' ' . $def['typeStr'] . ' ' . $def['defaultValue'];
                if (in_array($colName, $existingNames)) {
                    $selectCols[] = self::quote($colName);
                }
            }
        }

        Db::startTrans();
        try {
            self::conn($connectName)->execute("DROP TABLE IF EXISTS " . self::quote($newTable));
            // 创建新表
            $sql = "CREATE TABLE " . self::quote($newTable) . " (\n  " . implode(",\n  ", $cols) . "\n)";
            self::conn($connectName)->execute($sql);
            // 迁移数据
            $insertCols = implode(', ', $selectCols);
            self::conn($connectName)->execute(
                "INSERT INTO " . self::quote($newTable) . " ({$insertCols}) SELECT {$insertCols} FROM " . self::quote($table)
            );
            // 替换原表
            self::conn($connectName)->execute("DROP TABLE " . self::quote($table));
            self::conn($connectName)->execute(
                "ALTER TABLE " . self::quote($newTable) . " RENAME TO " . self::quote($table)
            );
            // 重建索引
            foreach ($indexSqlList as $idxSql) {
                try {
                    self::conn($connectName)->execute($idxSql);
                } catch (\Throwable $e) {
                }
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }
    }

    /**
     * 修改列定义（类型/长度/默认值等）
     * 字段名不同时先尝试 RENAME COLUMN，失败则重建表
     */
    public static function changeColumn(array $field, string $oldField, string $table, string $connect): void
    {
        DataSource::assertWritable($connect, '改列');
        $connectName = self::getConnectName($connect);

        $newColumns = explode('|', $field['field']);
        $oldColumns = explode('|', $oldField);

        foreach ($newColumns as $key => $column) {
            $oldCol = $oldColumns[$key] ?? $column;

            if ($column !== $oldCol) {
                try {
                    self::renameColumn($table, $oldCol, $column, $connect);
                } catch (\Throwable $e) {
                    // RENAME COLUMN 失败（如旧版 SQLite）→ 重建表
                    self::rebuildForFieldChange($table, $field, $oldCol, $column, $connect);
                }
            }
        }
    }

    /**
     * 通过重建表方式处理字段变更（列名/类型同时改）
     * SQLite 不支持原生 CHANGE COLUMN，必须重建整表
     */
    protected static function rebuildForFieldChange(string $table, array $field, string $oldCol, string $newCol, string $connect): void
    {
        $connectName = self::getConnectName($connect);
        $existingCols = self::getTableColumns($table, $connect);
        $indexSqlList = self::getIndexSqlList($table, $connect);

        $desiredCols = [];
        $pkId = '';
        foreach ($existingCols as $col) {
            $name = ($col['name'] === $oldCol) ? $newCol : $col['name'];
            if ($col['pk']) {
                $pkId = $name;
            }
            if ($col['name'] === $oldCol) {
                // 要变更的列，使用新定义
                $desiredCols[] = [
                    'field' => $newCol,
                    'name' => $field['name'] ?? $newCol,
                    'type' => $field['type'] ?? 1,
                    'datatype' => $field['datatype'] ?? '',
                    'length' => $field['length'] ?? '',
                    'default_value' => $field['default_value'] ?? '',
                ];
            } else {
                // 其他列从 PRAGMA 类型解析回 datatype 和 length，避免全变 varchar
                $parsed = self::parsePragmaType($col['type']);
                $desiredCols[] = [
                    'field' => $col['name'], 'name' => $col['name'],
                    'type' => 1,
                    'datatype' => $parsed['datatype'],
                    'length' => $parsed['length'],
                ];
            }
        }

        $newTable = $table . '_gtsys_new';

        $cols = [];
        $cols[] = self::quote($pkId ?: 'id') . ' INTEGER PRIMARY KEY AUTOINCREMENT';

        $selectCols = [];
        $oldSelectCols = [];

        foreach ($desiredCols as $dc) {
            $cn = $dc['field'];
            // PK 列已在 $cols 首项加入，跳过避免重复
            if ($cn === ($pkId ?: 'id') || $cn === 'id') continue;
            if (in_array($cn, array_column($existingCols, 'name')) || $cn === $newCol) {
                $def = self::buildColumnDef($dc);
                if ($def['success']) {
                    $cols[] = self::quote($cn) . ' ' . $def['typeStr'] . ' ' . $def['defaultValue'];
                    $selectCols[] = self::quote($cn);
                    $oldSelectCols[] = self::quote($dc['field'] === $newCol ? $oldCol : $dc['field']);
                }
            }
        }

        Db::startTrans();
        try {
            self::conn($connectName)->execute("DROP TABLE IF EXISTS " . self::quote($newTable));
            self::conn($connectName)->execute("CREATE TABLE " . self::quote($newTable) . " (\n  " . implode(",\n  ", $cols) . "\n)");
            // 数据迁移：旧列名→新列名映射
            self::conn($connectName)->execute(
                "INSERT INTO " . self::quote($newTable) . " (" . implode(', ', $selectCols) . ") "
                . "SELECT " . implode(', ', $oldSelectCols) . " FROM " . self::quote($table)
            );
            self::conn($connectName)->execute("DROP TABLE " . self::quote($table));
            self::conn($connectName)->execute("ALTER TABLE " . self::quote($newTable) . " RENAME TO " . self::quote($table));
            foreach ($indexSqlList as $idxSql) {
                try { self::conn($connectName)->execute($idxSql); } catch (\Throwable $e) {}
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }
    }

    /**
     * 获取数据表对应的物理表信息
     */
    public static function getTableInfo(int $tableId): array
    {
        $tableInfo = Db::name('table')->find($tableId);
        if (!$tableInfo) return [];

        $connect = $tableInfo['connect'] ?: config('database.default');
        $prefix = DataSource::prefix($connect);
        $table = $prefix . $tableInfo['table_name'];
        return ['table' => $table, 'connect' => $connect, 'tableInfo' => $tableInfo];
    }
}
