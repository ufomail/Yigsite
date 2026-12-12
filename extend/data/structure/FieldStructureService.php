<?php

namespace data\structure;
// 二开保护：本文件为整文件人工接管，任何生成流程（含 --force）不得覆盖或修改
//@gen:protected
// 落点说明（2026-09-14 交付边界）：原 app\sys\service\FieldStructureService，因 app/sys 对部分客户不交付，
// 而 extend/data/model/{Table,Fieldset}.php（交付物）需调用本服务做 DDL 同步 → 迁至 extend/data/structure/
// （PSR-0：data\structure\，本目录为人工维护目录，非 `php gtsys gen data` 产物）。
// 详见 docs/_gtsys-易错点知识库.md §19 与 docs/architecture-design.md §13「交付边界」。
use base\DataSource;
use think\facade\Db;

/**
 * MySQL 物理表结构操作服务
 * 处理 MySQL 数据库的 DDL 操作（建表/加列/改列/删列/安全删除/还原）
 * MySQL 原生支持 ALTER TABLE（ADD/CHANGE/DROP/RENAME），实现较 SQLite 版本简洁
 */
class FieldStructureService
{
    /**
     * 标识符白名单校验（SQL 拼接防注入的纵深防御，2026-09-09）：
     * 物理表/字段名仅允许字母数字下划线（长度 1..128）。所有进入 SHOW/ALTER/RENAME
     * 拼接的表名/列名先经此校验——即使 cd_table/cd_fieldset 元数据被污染，
     * 也无法借拼接逃逸成任意 SQL。del_ 备份名（del_YYYYMMDD_表名）同字符集可过。
     */
    public static function assertIdent(string $name, string $label = '物理表名'): void
    {
        if (!preg_match('/^[A-Za-z0-9_]{1,128}$/', $name)) {
            throw new \RuntimeException("非法{$label}: {$name}");
        }
    }

    /**
     * 取原生 SQL 连接对象（本类所有 DDL 的入口）
     *
     * 为什么要有这一层：`Db::connect()` 对外声明的返回类型是 `ConnectionInterface`，
     * 该接口上并没有 `query()/execute()/getSchemaInfo()`；真正实现这些方法的是其子类
     * `think\db\PDOConnection`（Sqlite/Mysql/Pgsql 等驱动都继承它）。直接写
     * `Db::connect(...)->query(...)` 会被 phpstan 逐处误报 `method.notFound`（本类 25 处）。
     * 这里用局部 `@var` 把类型说清楚，**运行期仍是同一次 `Db::connect()`**，无行为变化。
     *
     * @param string $connect 已解析的数据库连接名
     * @return \think\db\PDOConnection
     */
    private static function conn(string $connect)
    {
        /** @var \think\db\PDOConnection $connection */
        $connection = Db::connect($connect);
        return $connection;
    }

    /**
     * 获取数据表对应的物理表信息
     */
    public static function getTableInfo(int $tableId): array
    {
        $tableInfo = Db::name('table')->find($tableId);
        if (!$tableInfo) {
            return [];
        }
        // 元数据表名进入物理拼接前白名单校验（防元数据污染经拼接放大）
        self::assertIdent($tableInfo['table_name'], '物理表名');
        $connect = $tableInfo['connect'] ?: config('database.default');
        // 安全取前缀（2026-09-21 收口）：连接名非法时抛异常。此前 `config('…prefix')` 返回 null，
        // 拼出的物理表名会**丢掉前缀**（`null . 'user'` = `user`），DDL 便静默打到错误的表上。
        $prefix = DataSource::prefix($connect);
        $table = $prefix . $tableInfo['table_name'];
        return ['table' => $table, 'connect' => $connect, 'tableInfo' => $tableInfo];
    }

    /**
     * 检查物理表是否存在（SHOW TABLES LIKE）
     */
    public static function tableExists(string $table, string $connect): bool
    {
        self::assertIdent($table);
        $result = self::conn($connect)->query("SHOW TABLES LIKE '{$table}'");
        return !empty($result);
    }

    /**
     * 创建物理表
     * 先建主键表，再逐列 ADD（因为不同列可能有不同的字段定义）
     *
     * @param string $pkType 主键类型：`'ulid'` = CHAR(26) 非自增 ULID 主键；
     *                       其余/空 = **传统 int(11) 自增**（默认，保证存量零变化）
     */
    public static function createTable(string $table, string $connect, string $pkId, array $fieldByCol, string $pkType = ''): void
    {
        DataSource::assertWritable($connect, '建表');
        $pkType = self::normalizePkType($pkType, $table, $connect);
        $sql = "CREATE TABLE IF NOT EXISTS `{$table}` (
            `{$pkId}` " . self::pkColumnDef($pkType) . ",
            PRIMARY KEY (`{$pkId}`)
        ) " . self::pkTableOptions($pkType);
        self::conn($connect)->execute($sql);

        // ADD 其它 is_field 列
        // 逐列先探测再 ADD（**幂等**）：MySQL 的 DDL 不吃事务回滚，建表过程若中途失败会留下
        // "半建"物理表（有表无 cd_table 登记）→ 下一次 apply 重跑时必须能把它补全，而不是撞
        // `1060 Duplicate column`（2026-09-18 实测：演示配方"从零重建"第二趟即被这个卡死）
        foreach ($fieldByCol as $col => $field) {
            if ($col === $pkId) {
                continue;
            }
            if (self::columnReallyExists($table, $col, $connect)) {
                continue;
            }
            $def = self::buildColumnDef($field);
            if ($def['success']) {
                $addSql = "ALTER TABLE `{$table}` ADD `{$col}` {$def['typeStr']}{$def['comment']} {$def['defaultValue']}";
                self::conn($connect)->execute($addSql);
            }
        }
    }

    /**
     * 检查列是否存在（SHOW COLUMNS）
     * 注意：MySQL 的 `field` 是关键字，查询时须加反引号
     */
    public static function columnExists(string $table, string $field, string $connect): bool
    {
        self::assertIdent($table);
        self::assertIdent($field, '列名');
        $result = self::conn($connect)->query("show columns from `{$table}` where `field` = '{$field}'");
        return !empty($result);
    }

    /**
     * 列是否**真实可用**（用真实查询探测，比 `columnExists()` 权威）
     *
     * 背景（2026-09-14 实测）：`SHOW COLUMNS` 读的是 MySQL 的 information_schema 元数据，
     * **DDL 之后可能短暂返回陈旧结果** —— 已 DROP 的列仍报"存在"（随后 DROP 报 `1091`），
     * 反向也可能出现。结构判定一旦被陈旧信息骗过，就会"以为有列而漏建 / 以为无列而漏删"。
     *
     * 本方法用 `SELECT col FROM tbl LIMIT 0` 走**真实表定义**（优化器解析立即感知 DDL），
     * 故 `addColumn` / `dropColumn` 的实际动作判定改用它；`columnExists()` 保留为兼容入口。
     *
     * @param string $table   物理表名（含前缀）
     * @param string $field   列名
     * @param string $connect 连接名（空=默认连接）
     * @return bool
     */
    public static function columnReallyExists(string $table, string $field, string $connect): bool
    {
        self::assertIdent($table);
        self::assertIdent($field, '列名');

        try {
            self::conn($connect)->query("SELECT `{$field}` FROM `{$table}` LIMIT 0");
            return true;
        } catch (\Throwable $e) {
            return false; // 1054 Unknown column 等 → 列不存在
        }
    }

    /**
     * 检查列是否已建索引（SHOW INDEX）
     */
    public static function tableHasIndex(string $table, string $column, string $connect): bool
    {
        $list = self::conn($connect)->query('show index from ' . $table);
        foreach ($list as $v) {
            if ($v['Column_name'] == $column) {
                return true;
            }
        }
        return false;
    }

    /**
     * 确保某列有普通索引（幂等；已存在即跳过，返回是否真的做了变更）
     *
     * ## 为什么需要它
     * `indexdata` 只在**建列**时生效 —— {@see addColumn()} 对已存在的列直接 `continue`，
     * 所以给**存量列**补索引既没有 CLI 子命令、也没法靠 `fieldset edit` 触发。
     * 本方法走 R1 认可的合规 DDL 通道（`extend/data/structure/**`），
     * 供维护脚本与将来的 CLI 复用；**不要在控制器里自己拼 ALTER**。
     *
     * ## 安全边界
     * - 表名/列名过 `assertIdent` 白名单（防拼接注入）；
     * - 只加**普通索引**，不碰唯一约束与主键（唯一索引请走 `php gtsys table unique`）；
     * - 幂等：已有索引直接返回 false，重复调用不产生第二次 DDL。
     */
    public static function ensureIndex(string $table, string $column, string $connect): bool
    {
        self::assertIdent($table, '物理表名');
        self::assertIdent($column, '列名');
        DataSource::assertWritable($connect, '加索引');

        if (self::tableHasIndex($table, $column, $connect)) {
            return false;
        }

        self::conn($connect)->execute("ALTER TABLE `{$table}` ADD INDEX (`{$column}`)");
        self::refreshSchemaCache($table, $connect);
        return true;
    }

    /**
     * 主键类型归一（`cd_table.pk_type` 声明 → 内部取值）
     *
     * **只认 `ulid`**，其余一律回落传统 int 自增 —— 这是**存量零变化**的保障：
     * 2026-09-24 新增该列时实测存量 **105 行全为空**，故未声明的表行为逐字节不变。
     *
     * 入参为空时**尝试查 cd_table**（`table_name` + `connect` 定位）作为兜底，
     * 因为部分路径（如 `PackageService::ensurePhysicalTable()`）只拿得到表名。
     * ⚠️ **不可依赖这个兜底**：`TableService` 的建表路径是
     * **先 createTable（:1313）后插 cd_table 行（:1327）**，此刻查库必然为空 ——
     * 这类路径**必须显式传 $pkType**，否则 ULID 表会被静默建成 int 自增主键。
     * 查库失败一律回退传统（宁可变存量行为，也不产生意外 DDL）。
     */
    private static function normalizePkType(string $pkType, string $table, string $connect): string
    {
        if (trim($pkType) === '') {
            try {
                $pkType = (string) (Db::name('table')
                    ->where('table_name', self::stripPrefix($table, $connect))
                    ->where('connect', $connect)
                    ->whereNull('delete_time')
                    ->value('pk_type') ?? '');
            } catch (\Throwable $e) {
                $pkType = '';
            }
        }
        return strtolower(trim($pkType)) === 'ulid' ? 'ulid' : '';
    }

    /** 去掉连接前缀，得到 cd_table.table_name 口径的裸表名 */
    private static function stripPrefix(string $table, string $connect): string
    {
        try {
            $prefix = DataSource::prefix($connect);
        } catch (\Throwable $e) {
            $prefix = '';
        }
        if ($prefix !== '' && str_starts_with($table, $prefix)) {
            return substr($table, strlen($prefix));
        }
        return $table;
    }

    /** 主键列定义：ULID = CHAR(26) 无自增；传统 = int(11) 自增 */
    private static function pkColumnDef(string $pkType): string
    {
        return $pkType === 'ulid' ? 'char(26) NOT NULL' : 'int(11) NOT NULL AUTO_INCREMENT';
    }

    /** 建表选项：仅传统自增才带 AUTO_INCREMENT=0（ULID 主键无自增语义） */
    private static function pkTableOptions(string $pkType): string
    {
        return $pkType === 'ulid'
            ? 'ENGINE=InnoDB DEFAULT CHARSET=utf8'
            : 'ENGINE=InnoDB AUTO_INCREMENT=0 DEFAULT CHARSET=utf8';
    }

    /**
     * 构建列定义（类型/长度/默认值/注释）
     * 根据 cd_fieldset 的 datatype/length 直接生成 MySQL DDL 片段
     */
    public static function buildColumnDef(array $field): array
    {
        $datatype = !empty($field['datatype']) ? $field['datatype'] : 'varchar';
        $lenStr = !empty($field['length']) ? $field['length'] : '';
        $decimal = '';
        $dt = strtolower($datatype);

        // text / 时间等类型不支持长度参数（需去掉 (length) 括号，否则生成 datetime(255) 等非法 DDL）。
        // ⚠️ **tinytext 也必须在此清单内**（2026-10-05 修）：TINYTEXT 与 TEXT 同属大文本族，
        // 同样不允许长度参数 —— 漏了它会生成 `tinytext(255)` → MySQL 报 1064，**整张表建不出来**
        // （实测：picpim 的 cd_test / cd_user 因元数据里 7 个字段是 tinytext 而建表失败）。
        // 该族口径与 `app\sys\builder\DatatypeFamily::LARGE_TEXT` 保持一致（extend 层不依赖 app 层，
        // 故此处按同族清单复写，改一处须同步另一处）。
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

        $comment = !empty($field['name']) ? " COMMENT '" . $field['name'] . "'" : '';
        $afterField = !empty($field['after_field']) ? " AFTER `" . $field['after_field'] . "`" : '';

        return [
            'success' => true,
            'typeStr' => $typeStr,
            'defaultValue' => $defaultValue,
            'comment' => $comment,
            'afterField' => $afterField,
            'datatype' => $datatype,
            'maxlen'  => $lenStr,
            'decimal' => $decimal,
        ];
    }

    /**
     * 读取**已存在列**的物理属性（可空性 / 默认值 / EXTRA），供 CHANGE COLUMN 逐项保留
     *
     * 为什么必须读原列、而不是只看 `cd_fieldset`：`ALTER TABLE … CHANGE COLUMN` 是**完整重定义** ——
     * DDL 里不写 `NOT NULL` 就等于把列改成可空，不写 `DEFAULT` 就丢掉原默认值。而
     * `buildColumnDef()` 只产出"类型 + 注释 + DEFAULT NULL"，于是 2026-09-29 之前**每次改类型/长度
     * 都会静默丢掉 NOT NULL 与默认值**；复合主键表更直接报
     * `1171 All parts of a PRIMARY KEY must be NOT NULL`（`cd_field.type` 的注释同步就卡在这里）。
     *
     * 用 `SHOW FULL COLUMNS`（含 Null/Default/Extra 三列）；取不到时由调用方回退旧行为，
     * **绝不凭猜写 DDL**。
     *
     * @param string $table   物理表名（含前缀）
     * @param string $column  列名（过 assertIdent，拼进 LIKE 安全）
     * @param string $connect 连接名（空=默认连接）
     * @return array{found:bool,nullable:bool,default:?string,extra:string}
     */
    private static function existingColumnTraits(string $table, string $column, string $connect): array
    {
        self::assertIdent($table);
        self::assertIdent($column, '列名');
        $empty = ['found' => false, 'nullable' => true, 'default' => null, 'extra' => ''];

        try {
            $rows = self::conn($connect)->query("SHOW FULL COLUMNS FROM `{$table}` LIKE '{$column}'");
        } catch (\Throwable $e) {
            return $empty;
        }
        if (empty($rows)) {
            return $empty;
        }
        $row = $rows[0];

        return [
            'found'    => true,
            'nullable' => strtoupper((string) ($row['Null'] ?? 'YES')) === 'YES',
            'default'  => $row['Default'] ?? null,
            'extra'    => (string) ($row['Extra'] ?? ''),
        ];
    }

    /**
     * 依据原列属性拼 CHANGE COLUMN 的「可空性 / 默认值 / EXTRA」三段（2026-09-29 缺陷修复）
     *
     * 取值优先级：
     *   · **可空性以原列为准**（原 `NOT NULL` 就写 `NOT NULL`）—— 本次修复的核心；
     *     取不到原列属性时**不写该子句**（完全回退旧行为，宁可维持现状也不误改结构）。
     *   · 默认值：元数据显式给了 `default_value` → 用元数据（既有语义）；否则**保留原默认**；
     *     表达式默认（`CURRENT_TIMESTAMP` / MySQL 8 括号表达式）不加引号，其余加引号。
     *   · EXTRA：`AUTO_INCREMENT` 与 `ON UPDATE CURRENT_TIMESTAMP` 原样保留
     *     （防同类事故：改一个属性把另一个也丢了）。
     *
     * @param array $traits existingColumnTraits() 的返回
     * @param array $field  cd_fieldset 行（读 default_value）
     * @return array{0:string,1:string,2:string} [可空性子句, 默认值子句, EXTRA 子句]
     */
    private static function preserveColumnTraits(array $traits, array $field): array
    {
        $nullPart = '';
        if (!empty($traits['found'])) {
            $nullPart = !empty($traits['nullable']) ? ' NULL' : ' NOT NULL';
        }

        $meta = $field['default_value'] ?? null;
        if (!empty($meta) || is_numeric($meta ?? '')) {
            $defaultPart = " DEFAULT '" . $meta . "'";
        } elseif (($traits['default'] ?? null) !== null) {
            $raw         = (string) $traits['default'];
            $isExpr      = preg_match('/^(current_timestamp(\(\d+\))?|\(.*\))$/i', $raw) === 1;
            $defaultPart = ' DEFAULT ' . ($isExpr ? $raw : "'" . $raw . "'");
        } else {
            $defaultPart = '';
        }

        $extra     = strtolower((string) ($traits['extra'] ?? ''));
        $extraPart = '';
        if (str_contains($extra, 'auto_increment')) {
            $extraPart .= ' AUTO_INCREMENT';
        }
        if (preg_match('/on update (current_timestamp(?:\(\d+\))?)/i', $extra, $m) === 1) {
            $extraPart .= ' ON UPDATE ' . strtoupper($m[1]);
        }

        return [$nullPart, $defaultPart, $extraPart];
    }

    /**
     * 刷新 ThinkPHP 的表结构缓存（**ALTER 之后必须调用**，2026-09-14 实测缺陷修复）
     *
     * 根因：TP 把表结构信息缓存在**连接对象**上（`PDOConnection::$info[$database.$table]`），
     * 该缓存**不受 config `fields_cache` 控制**（`getSchemaInfo()` 只在 `$force=true` 时重读）；
     * 而 `think\db\Builder::parseData()` 正是以这份结构作为**字段白名单** ——
     * 不在白名单里的字段，在 `strict=false`（默认）下被**静默丢弃**：
     *
     * ```
     * INSERT INTO `cd_language_value` SET `fieldset_id` = 274 , `pk_value` = '897001'
     *                                                       ↑ 新语言列整段消失 → 落库为 NULL
     * ```
     *
     * 症状：同一进程内**先查表（建立缓存）→ 再 ALTER 加列 → 再写值**时，新列的值写不进去，
     * 且**不报错**（2026-09-14 语言列联动测试实测：新增语言后同请求内保存翻译丢值）。
     *
     * 覆盖范围：所有经本服务的 DDL（加列/改列/删列）都会在收尾调用本方法，
     * 因而业务表与 `cd_language_value` 的运行期加列一并免疫。
     *
     * @param string $table   物理表名（含前缀）
     * @param string $connect 数据库连接名（空=默认连接）
     * @return void
     */
    public static function refreshSchemaCache(string $table, string $connect = ''): void
    {
        try {
            self::conn($connect)->getSchemaInfo($table, true);
        } catch (\Throwable $e) {
            // 仅缓存刷新失败（连接异常等）不阻断结构变更本身：下次重新连接即自然失效
        }
    }

    /**
     * 新增列（ALTER TABLE ADD COLUMN）
     * 支持管道符 | 分隔的多字段（同一定义创建多个列）
     * 自动添加索引（如果 indexdata 有值）
     */
    public static function addColumn(array $field, string $table, string $connect): void
    {
        DataSource::assertWritable($connect, '加列');
        $def = self::buildColumnDef($field);
        if (!$def['success']) {
            return;
        }

        $columns = explode('|', $field['field']);
        foreach ($columns as $column) {
            // 用"真实探测"而非 SHOW COLUMNS：后者 DDL 后可能陈旧 → 会误判"列已存在"而漏建
            if (self::columnReallyExists($table, $column, $connect)) continue;
            $sql = "ALTER TABLE `{$table}` ADD `{$column}` {$def['typeStr']}{$def['comment']} {$def['defaultValue']}{$def['afterField']}";
            self::conn($connect)->execute($sql);
            if (!empty($field['indexdata'])) {
                self::conn($connect)->execute("ALTER TABLE `{$table}` ADD " . $field['indexdata'] . " (  `" . $column . "` )");
            }
        }

        // 结构已变 → 刷新 TP 连接级表结构缓存（否则本进程内新列写值被 parseData 静默丢弃）
        self::refreshSchemaCache($table, $connect);
    }

    /**
     * 修改列定义（ALTER TABLE CHANGE COLUMN）
     * 特殊处理主键列（name='编号'）：处理 AUTO_INCREMENT 和主键约束
     * 支持管道符 | 分隔的多字段批量变更
     */
    public static function changeColumn(array $field, string $oldField, string $table, string $connect): void
    {
        DataSource::assertWritable($connect, '改列');
        $def = self::buildColumnDef($field);
        if (!$def['success']) {
            return;
        }

        $newColumns = explode('|', $field['field']);
        $oldColumns = explode('|', $oldField);
        $isPk = ($field['name'] ?? '') == '编号';

        foreach ($newColumns as $key => $column) {
            $oldCol = $oldColumns[$key] ?? $column;

            if ($isPk) {
                // 主键列特殊处理：需要保留 AUTO_INCREMENT 和 PRIMARY KEY
                // （2026-09-24：ULID 主键表无自增语义 —— 按 cd_table.pk_type 声明决定是否带 AUTO_INCREMENT。
                //   本路径 cd_table 行必然已存在，故此处查库兜底是安全的。）
                $colType = "{$def['datatype']}({$def['maxlen']}{$def['decimal']})";
                $autoInc = self::normalizePkType('', $table, $connect) === 'ulid' ? '' : ' AUTO_INCREMENT';
                if (self::columnReallyExists($table, $oldCol, $connect)) {
                    if ($oldCol != $column) {
                        // 列名也变了：CHANGE + 重建主键
                        self::conn($connect)->execute("ALTER TABLE `{$table}` CHANGE `{$oldCol}` `{$column}` {$colType} COMMENT '{$field['name']}' NOT NULL{$autoInc}");
                        self::conn($connect)->execute("ALTER TABLE `{$table}` DROP PRIMARY KEY, ADD PRIMARY KEY (`{$column}`)");
                    } else {
                        // 仅改类型：MODIFY + 确保主键
                        self::conn($connect)->execute("ALTER TABLE `{$table}` MODIFY `{$column}` {$colType} COMMENT '{$field['name']}' NOT NULL{$autoInc}");
                        try {
                            self::conn($connect)->execute("ALTER TABLE `{$table}` ADD PRIMARY KEY (`{$column}`)");
                        } catch (\Throwable $e) {
                            // PRIMARY KEY 已存在，忽略
                        }
                    }
                } else {
                    // 新增主键列
                    self::conn($connect)->execute("ALTER TABLE `{$table}` ADD `{$column}` {$colType} COMMENT '{$field['name']}' NOT NULL{$autoInc} PRIMARY KEY");
                }
            } else {
                // 普通列：旧列判定必须用**真实探测**——SHOW COLUMNS 在 DDL 后可能陈旧，
                // 曾导致"改列名"被误判成"新增列"（旧列与数据被留下，改名静默变新增，2026-09-14 实测）
                if (self::columnReallyExists($table, $oldCol, $connect)) {
                    // 保留原列的可空性/默认值/EXTRA（2026-09-29 修复）：CHANGE COLUMN 是**完整重定义**，
                    // 旧实现只写"类型 + 注释 + DEFAULT NULL" ⇒ 每次改类型/长度都把 `NOT NULL` 改成可空、
                    // 把原默认值抹成 NULL；复合主键表（cd_field 的 PRIMARY KEY(id,type)）更直接报 1171。
                    [$nullPart, $defaultPart, $extraPart] = self::preserveColumnTraits(
                        self::existingColumnTraits($table, $oldCol, $connect),
                        $field
                    );
                    $sql = "ALTER TABLE `{$table}` CHANGE `{$oldCol}` `{$column}` "
                        . "{$def['typeStr']}{$nullPart}{$defaultPart}{$extraPart}{$def['comment']}";
                    self::conn($connect)->execute($sql);
                } else {
                    $sql = "ALTER TABLE `{$table}` ADD `{$column}` {$def['typeStr']}{$def['comment']} {$def['defaultValue']}{$def['afterField']}";
                    self::conn($connect)->execute($sql);
                }

                if (!empty($field['indexdata']) && !self::tableHasIndex($table, $column, $connect)) {
                    self::conn($connect)->execute("ALTER TABLE `{$table}` ADD " . $field['indexdata'] . " (  `" . $column . "` )");
                }
            }
        }

        // 结构已变（含"只改了注释/类型"）→ 刷新 TP 连接级表结构缓存
        self::refreshSchemaCache($table, $connect);
    }

    /**
     * 删除列（ALTER TABLE DROP COLUMN）
     *
     * 容错（2026-09-14）：`columnExists()` 走 `SHOW COLUMNS`，读的是 MySQL 的
     * **information_schema 元数据缓存** —— 同一进程内"刚 DROP 又判存在"时，SHOW 可能短暂返回
     * 陈旧结果，随后 DROP 报 `1091 Can't DROP ...; check that column/key exists`。
     * 语义上"要删的列已不存在"＝目标已达成，故 1091 视为成功（其余错误照抛）。
     */
    public static function dropColumn(string $table, string $column, string $connect): void
    {
        DataSource::assertWritable($connect, '删列');
        // 以"真实探测"为准（SHOW COLUMNS 在 DDL 后可能陈旧，会误判存在/不存在）
        if (self::columnReallyExists($table, $column, $connect)) {
            try {
                self::conn($connect)->execute("ALTER TABLE `{$table}` DROP `{$column}`");
            } catch (\Throwable $e) {
                // 并发下另一路径已删该列：1091「列不存在」＝目标已达成，忽略；其余照抛
                if (strpos($e->getMessage(), '1091') === false) {
                    throw $e;
                }
            }
        }

        // 结构已变 → 刷新 TP 连接级表结构缓存（否则本进程内旧字段仍在白名单里）
        self::refreshSchemaCache($table, $connect);
    }

    /**
     * 安全删除表：重命名为 del_YYYYMMDD_{表名}（非 DROP）
     * 有重名时自动加后缀 _1/_2...
     */
    public static function dropTableSafe(string $fullTable, string $connect): void
    {
        DataSource::assertWritable($connect, '删表');
        self::assertIdent($fullTable);
        $date = date('Ymd');
        $backupName = "del_{$date}_{$fullTable}";
        $suffix = '';
        $attempt = 0;
        while (true) {
            $name = $backupName . $suffix;
            $result = self::conn($connect)->query("SHOW TABLES LIKE '{$name}'");
            if (empty($result)) {
                break;
            }
            $attempt++;
            $suffix = "_{$attempt}";
        }
        self::conn($connect)->execute("RENAME TABLE `{$fullTable}` TO `{$name}`");
    }

    /**
     * 还原安全删除的表：从 del_YYYYMMDD_{表名} 重命名回来
     * 取最新一个备份（按名称排序取最后一个）
     */
    public static function restoreTable(string $fullTable, string $connect): void
    {
        DataSource::assertWritable($connect, '还原表');
        self::assertIdent($fullTable);
        $allTables = self::conn($connect)->query("SHOW TABLES LIKE 'del\\_%{$fullTable}'");
        $candidates = [];
        foreach ($allTables as $row) {
            $name = current($row);
            if (preg_match('/^del_\d{8}_' . preg_quote($fullTable, '/') . '(_\d+)?$/', $name)) {
                $candidates[] = $name;
            }
        }
        if (empty($candidates)) {
            return;
        }
        sort($candidates);
        $source = array_pop($candidates);
        self::conn($connect)->execute("RENAME TABLE `{$source}` TO `{$fullTable}`");
    }

    /**
     * 同步字段到物理表：遍历字段列表，缺失的列自动 ADD
     */
    public static function syncFields(int $tableId, array $fields): void
    {
        $tableInfo = self::getTableInfo($tableId);
        if (empty($tableInfo)) {
            return;
        }
        foreach ($fields as $field) {
            if (empty($field['is_field']) || $field['is_field'] != 1) {
                continue;
            }
            $columns = explode('|', $field['field']);
            foreach ($columns as $column) {
                if (!self::columnExists($tableInfo['table'], $column, $tableInfo['connect'])) {
                    $singleField = $field;
                    $singleField['field'] = $column;
                    self::addColumn($singleField, $tableInfo['table'], $tableInfo['connect']);
                }
            }
        }
    }
}
