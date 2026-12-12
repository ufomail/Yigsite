<?php

namespace base\publish;

/**
 * 结构差异计算与 DDL 生成（`php gtsys publish schema` 的核心）
 *
 * ## 输入是“快照”，不是数据库连接
 *
 * 命令层负责把两边库读成同构数组，本类只做纯函数计算——于是“加法列 / 改注释 / 加索引 /
 * 不自动 DROP”这些规则都能在没有数据库的单测里锁住（见 `tests/Unit/Publish/SchemaDifferTest.php`）。
 *
 * 快照形状：
 * ```
 * [
 *   'tables'  => ['cd_article' => [
 *       'columns' => ['id' => ['type'=>'char(26)','nullable'=>false,'default'=>null,
 *                              'extra'=>'','comment'=>'','charset'=>null,'collation'=>null], ...],
 *       'indexes' => ['PRIMARY' => ['name'=>'PRIMARY','unique'=>true,'type'=>'BTREE',
 *                                   'columns'=>['id'],'sub_parts'=>[],'comment'=>''], ...],
 *       'primary' => ['id'],
 *       'engine' => 'InnoDB', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
 *       'comment' => '',
 *   ]],
 *   'managed' => ['cd_article', ...], // 本连接（默认连接）下受管的物理表
 * ]
 * ```
 *
 * ## 安全规则（硬性）
 *
 * · 默认只生成 `CREATE TABLE` / `ADD COLUMN` / `MODIFY COLUMN` / `ADD INDEX` /
 *   主键缺失补齐 / 引擎字符集注释；
 * · `DROP TABLE`、`DROP COLUMN`、`DROP INDEX`、改索引定义、改主键 **必须显式
 *   `--allow-drop`**，否则只进 `skipped_risky` 并逐条给风险提示；
 * · 每条变更都带 `forward` 与 `rollback` 两组语句，命令层据此生成可执行回滚文件；
 * · 源库受管表为空而目标有表时直接给 `blockers`——防“连错库把线上表全 DROP”。
 *
 * @author guangtui
 */
class SchemaDiffer
{
    /**
     * 计算结构差异
     *
     * @param array $source 源快照 `['tables'=>..., 'managed'=>...]`
     * @param array $target 目标快照（同上）
     * @param array $options `allow_drop` bool
     * @return array 计划（counts / tables / statements / rollback / risks / skipped_risky / warnings / blockers）
     */
    public static function diff(array $source, array $target, array $options = []): array
    {
        $allowDrop     = !empty($options['allow_drop']);
        $sourceTables  = (array) ($source['tables'] ?? []);
        $targetTables  = (array) ($target['tables'] ?? []);
        $sourceManaged = array_values(array_unique(array_map('strval', (array) ($source['managed'] ?? array_keys($sourceTables)))));
        $targetManaged = array_values(array_unique(array_map('strval', (array) ($target['managed'] ?? array_keys($targetTables)))));

        $result = self::emptyResult();

        // 防“源库连错/元数据为空 → 目标所有表都成了待 DROP”
        if ($sourceManaged === [] && $targetManaged !== []) {
            $result['blockers'][] = '源库没有任何受管物理表，拒绝生成 DROP（疑似连错库或 cd_table 元数据缺失）';
            return $result;
        }

        $sourceSet = array_fill_keys($sourceManaged, true);
        $targetSet = array_fill_keys($targetManaged, true);

        // 源受管表：建表 / 改表
        foreach ($sourceManaged as $table) {
            if (!isset($sourceTables[$table])) {
                $result['warnings'][] = sprintf('表 %s 在源库元数据里有登记，但物理表不存在，已跳过', $table);
                continue;
            }

            $src = (array) $sourceTables[$table];
            if (!isset($targetTables[$table])) {
                $generated = self::generatedColumns($src);
                if ($generated !== []) {
                    $result['blockers'][] = sprintf(
                        '源表 %s 含生成列（%s），无法生成可靠的建表 DDL',
                        $table,
                        implode('、', $generated)
                    );
                    continue;
                }
                $change = self::createTableChange($table, $src);
                self::appendChange($result, $table, 'add', $change);
                continue;
            }

            $tgt     = (array) $targetTables[$table];
            $changes = self::diffTable($table, $src, $tgt, $allowDrop, $result);
            self::appendChanges($result, $table, $changes);
        }

        // 目标受管表：源没有的才考虑 DROP；源没有登记但物理存在的一律不碰
        foreach ($targetManaged as $table) {
            if (isset($sourceSet[$table])) {
                continue;
            }
            if (!isset($targetTables[$table])) {
                continue;
            }

            $detail = sprintf('目标表 %s 在源库不存在', $table);
            $generated = self::generatedColumns((array) $targetTables[$table]);
            if ($generated !== []) {
                $result['blockers'][] = sprintf(
                    '目标表 %s 含生成列（%s），无法生成可靠的回滚建表 DDL，拒绝 DROP',
                    $table,
                    implode('、', $generated)
                );
                continue;
            }
            if (!$allowDrop) {
                $result['counts']['risky_skipped']++;
                $result['counts']['total']++;
                $result['skipped_risky'][] = [
                    'table'  => $table,
                    'kind'   => 'drop_table',
                    'detail' => $detail,
                    'reason' => 'DROP TABLE 需显式 --allow-drop',
                    'risk'   => '删除后表内数据不可恢复；回滚文件会保存原表 DDL，但数据不在回滚范围内',
                ];
                $result['risks'][] = sprintf('[需 --allow-drop] DROP TABLE %s：%s', $table, $detail);
                continue;
            }

            $change = [
                'kind'     => 'drop_table',
                'risk'     => true,
                'detail'   => $detail,
                'forward'  => ['DROP TABLE IF EXISTS ' . SqlWriter::ident($table)],
                // 回滚只恢复结构，不恢复数据：在风险提示里说清楚
                'rollback' => [self::createTableSql($table, (array) $targetTables[$table])],
            ];
            self::appendChange($result, $table, 'drop', $change);
            $result['risks'][] = sprintf('[风险] DROP TABLE %s：%s（回滚仅恢复结构，不恢复数据）', $table, $detail);
        }

        // 汇总正向 / 回滚（回滚按变更逆序）
        foreach ($result['tables'] as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                foreach ((array) ($change['forward'] ?? []) as $sql) {
                    $result['statements'][] = $sql;
                }
            }
        }
        foreach (array_reverse($result['tables']) as $entry) {
            foreach (array_reverse((array) ($entry['changes'] ?? [])) as $change) {
                foreach ((array) ($change['rollback'] ?? []) as $sql) {
                    $result['rollback'][] = $sql;
                }
            }
        }

        return $result;
    }

    // ────────────────────────────── 表级 ──────────────────────────────

    /** 表不存在 → CREATE TABLE（含列 / 主键 / 索引 / 引擎字符集注释） */
    private static function createTableChange(string $table, array $src): array
    {
        return [
            'kind'     => 'create_table',
            'risk'     => false,
            'detail'   => sprintf('目标表不存在，按源库结构创建（%d 列 / %d 索引）', count((array) ($src['columns'] ?? [])), count((array) ($src['indexes'] ?? []))),
            'forward'  => [self::createTableSql($table, $src)],
            'rollback' => ['DROP TABLE IF EXISTS ' . SqlWriter::ident($table)],
        ];
    }

    /**
     * 已存在表的结构差异
     *
     * 顺序刻意安排为：加列 → 改列 → 索引 → 主键 → 删列 → 表选项。
     * 先删索引/主键再删列，避免“列被索引引用”导致 DROP COLUMN 失败。
     *
     * @return array<int,array> 变更列表（每项含 kind / risk / detail / forward / rollback）
     */
    private static function diffTable(string $table, array $src, array $tgt, bool $allowDrop, array &$result): array
    {
        $changes = [];
        $srcCols = (array) ($src['columns'] ?? []);
        $tgtCols = (array) ($tgt['columns'] ?? []);

        $generated = self::generatedColumns($src);
        if ($generated !== []) {
            $result['blockers'][] = sprintf(
                '表 %s 含生成列（%s），本命令不生成该表的 DDL（生成表达式无法从 information_schema 完整还原）',
                $table,
                implode('、', $generated)
            );
            return [];
        }

        $tblCharset   = (string) ($src['charset'] ?? '');
        $tblCollation = (string) ($src['collation'] ?? '');

        // 1) 源有、目标无 → ADD COLUMN
        $added = [];
        foreach ($srcCols as $name => $col) {
            if (isset($tgtCols[$name])) {
                continue;
            }
            $sql = 'ALTER TABLE ' . SqlWriter::ident($table) . ' ADD COLUMN '
                . self::columnDefinition(self::named((array) $col, (string) $name), $tblCharset, $tblCollation)
                . self::positionSql($table, (string) $name, $srcCols, $tgtCols, $added);
            $added[(string) $name] = true;

            $changes[] = [
                'kind'     => 'add_column',
                'risk'     => false,
                'detail'   => sprintf('新增列 %s（%s）', $name, (string) ($col['type'] ?? '')),
                'forward'  => [$sql],
                'rollback' => ['ALTER TABLE ' . SqlWriter::ident($table) . ' DROP COLUMN ' . SqlWriter::ident((string) $name)],
            ];
        }

        // 2) 两边都有 → 定义不同则 MODIFY COLUMN
        foreach ($srcCols as $name => $col) {
            if (!isset($tgtCols[$name])) {
                continue;
            }
            $old = (array) $tgtCols[$name];
            if (!self::columnChanged((array) $col, $old)) {
                continue;
            }

            $changes[] = [
                'kind'     => 'modify_column',
                'risk'     => false,
                'detail'   => sprintf(
                    '修改列 %s（%s）',
                    $name,
                    implode('、', self::columnChangeFields((array) $col, $old))
                ),
                'forward'  => [
                    'ALTER TABLE ' . SqlWriter::ident($table) . ' MODIFY COLUMN '
                    . self::columnDefinition(self::named((array) $col, (string) $name), $tblCharset, $tblCollation),
                ],
                'rollback' => [
                    'ALTER TABLE ' . SqlWriter::ident($table) . ' MODIFY COLUMN '
                    . self::columnDefinition(self::named($old, (string) $name), (string) ($tgt['charset'] ?? ''), (string) ($tgt['collation'] ?? '')),
                ],
            ];
        }

        // 3) 索引：先处理目标独有 / 定义变化（含 DROP，需 allow-drop），再补源独有
        $srcIdx = (array) ($src['indexes'] ?? []);
        $tgtIdx = (array) ($tgt['indexes'] ?? []);
        $srcPk  = array_values((array) ($src['primary'] ?? self::indexColumns($srcIdx['PRIMARY'] ?? [])));
        $tgtPk  = array_values((array) ($tgt['primary'] ?? self::indexColumns($tgtIdx['PRIMARY'] ?? [])));
        unset($srcIdx['PRIMARY'], $tgtIdx['PRIMARY']);

        foreach ($tgtIdx as $name => $idx) {
            if (!isset($srcIdx[$name])) {
                $changes = array_merge($changes, self::dropIndexChanges($table, (string) $name, (array) $idx, $allowDrop, $result));
                continue;
            }
            if (self::indexSignature((array) $idx) === self::indexSignature((array) $srcIdx[$name])) {
                continue;
            }

            $detail = sprintf('索引 %s 定义不同（目标 %s → 源 %s）', $name, self::indexSignature((array) $idx), self::indexSignature((array) $srcIdx[$name]));
            if (!$allowDrop) {
                $result['counts']['risky_skipped']++;
                $result['counts']['total']++;
                $result['skipped_risky'][] = [
                    'table'  => $table,
                    'kind'   => 'modify_index',
                    'detail' => $detail,
                    'reason' => '改索引定义需显式 --allow-drop（内部是 DROP + ADD）',
                    'risk'   => '删除索引后重建期间查询可能变慢；若新索引与数据不兼容会失败',
                ];
                $result['risks'][] = sprintf('[需 --allow-drop] %s：%s', $table, $detail);
                continue;
            }

            $changes[] = [
                'kind'     => 'modify_index',
                'risk'     => true,
                'detail'   => $detail,
                'forward'  => [
                    'ALTER TABLE ' . SqlWriter::ident($table) . ' DROP INDEX ' . SqlWriter::ident((string) $name),
                    'ALTER TABLE ' . SqlWriter::ident($table) . ' ADD ' . self::indexDefinition((array) $srcIdx[$name]),
                ],
                'rollback' => [
                    'ALTER TABLE ' . SqlWriter::ident($table) . ' DROP INDEX ' . SqlWriter::ident((string) $name),
                    'ALTER TABLE ' . SqlWriter::ident($table) . ' ADD ' . self::indexDefinition((array) $idx),
                ],
            ];
            $result['risks'][] = sprintf('[风险] %s：%s', $table, $detail);
        }

        foreach ($srcIdx as $name => $idx) {
            if (isset($tgtIdx[$name])) {
                continue;
            }
            $changes[] = [
                'kind'     => 'add_index',
                'risk'     => false,
                'detail'   => sprintf('新增索引 %s（%s）', $name, self::indexSignature((array) $idx)),
                'forward'  => ['ALTER TABLE ' . SqlWriter::ident($table) . ' ADD ' . self::indexDefinition((array) $idx)],
                'rollback' => ['ALTER TABLE ' . SqlWriter::ident($table) . ' DROP INDEX ' . SqlWriter::ident((string) $name)],
            ];
        }

        // 4) 主键（改主键属高危，需 allow-drop）
        if ($srcPk !== $tgtPk) {
            $detail = sprintf('主键不同（目标 [%s] → 源 [%s]）', implode(',', $tgtPk), implode(',', $srcPk));
            if (!$allowDrop) {
                $result['counts']['risky_skipped']++;
                $result['counts']['total']++;
                $result['skipped_risky'][] = [
                    'table'  => $table,
                    'kind'   => 'primary_key',
                    'detail' => $detail,
                    'reason' => '改主键需显式 --allow-drop',
                    'risk'   => '主键变更会重排聚簇索引，大表可能长时间锁表，且可能触发唯一冲突',
                ];
                $result['risks'][] = sprintf('[需 --allow-drop] %s：%s', $table, $detail);
            } else {
                $forward = [];
                if ($tgtPk !== []) {
                    $forward[] = 'ALTER TABLE ' . SqlWriter::ident($table) . ' DROP PRIMARY KEY';
                }
                if ($srcPk !== []) {
                    $forward[] = 'ALTER TABLE ' . SqlWriter::ident($table) . ' ADD PRIMARY KEY (' . self::columnList($srcPk) . ')';
                }

                $rollback = [];
                if ($srcPk !== []) {
                    $rollback[] = 'ALTER TABLE ' . SqlWriter::ident($table) . ' DROP PRIMARY KEY';
                }
                if ($tgtPk !== []) {
                    $rollback[] = 'ALTER TABLE ' . SqlWriter::ident($table) . ' ADD PRIMARY KEY (' . self::columnList($tgtPk) . ')';
                }

                $changes[] = [
                    'kind'     => 'primary_key',
                    'risk'     => true,
                    'detail'   => $detail,
                    'forward'  => $forward,
                    'rollback' => $rollback,
                ];
                $result['risks'][] = sprintf('[风险] %s：%s', $table, $detail);
            }
        }

        // 5) 目标独有列 → DROP COLUMN（需 allow-drop；放在索引/主键之后）
        foreach ($tgtCols as $name => $col) {
            if (isset($srcCols[$name])) {
                continue;
            }
            $detail = sprintf('目标多出列 %s（%s）', $name, (string) ($col['type'] ?? ''));
            if (self::isGenerated((array) $col)) {
                $result['blockers'][] = sprintf(
                    '目标列 %s.%s 是生成列，无法生成可靠的回滚加列 DDL，拒绝 DROP',
                    $table,
                    $name
                );
                continue;
            }
            if (!$allowDrop) {
                $result['counts']['risky_skipped']++;
                $result['counts']['total']++;
                $result['skipped_risky'][] = [
                    'table'  => $table,
                    'kind'   => 'drop_column',
                    'detail' => $detail,
                    'reason' => 'DROP COLUMN 需显式 --allow-drop',
                    'risk'   => '列内数据会丢失；回滚只恢复列结构，不恢复数据',
                ];
                $result['risks'][] = sprintf('[需 --allow-drop] %s：%s', $table, $detail);
                continue;
            }

            $changes[] = [
                'kind'     => 'drop_column',
                'risk'     => true,
                'detail'   => $detail,
                'forward'  => ['ALTER TABLE ' . SqlWriter::ident($table) . ' DROP COLUMN ' . SqlWriter::ident((string) $name)],
                'rollback' => [
                    'ALTER TABLE ' . SqlWriter::ident($table) . ' ADD COLUMN '
                    . self::columnDefinition(self::named((array) $col, (string) $name), (string) ($tgt['charset'] ?? ''), (string) ($tgt['collation'] ?? ''))
                    . self::positionSql($table, (string) $name, $tgtCols, $tgtCols, []),
                ],
            ];
            $result['risks'][] = sprintf('[风险] %s：%s（回滚仅恢复结构，不恢复数据）', $table, $detail);
        }

        // 6) 引擎 / 字符集 / 表注释（不删数据，但可能重建表）
        foreach (self::tableOptionChanges($table, $src, $tgt) as $change) {
            $changes[] = $change;
            if ($change['risk']) {
                $result['risks'][] = sprintf('[风险] %s：%s', $table, $change['detail']);
            }
        }

        return $changes;
    }

    /** 目标独有索引：默认只报告；--allow-drop 才生成 DROP + 回滚 ADD */
    private static function dropIndexChanges(string $table, string $name, array $idx, bool $allowDrop, array &$result): array
    {
        $detail = sprintf('目标多出索引 %s（%s）', $name, self::indexSignature($idx));
        if (!$allowDrop) {
            $result['counts']['risky_skipped']++;
            $result['counts']['total']++;
            $result['skipped_risky'][] = [
                'table'  => $table,
                'kind'   => 'drop_index',
                'detail' => $detail,
                'reason' => 'DROP INDEX 需显式 --allow-drop',
                'risk'   => '删除索引会让相关查询变慢；回滚会按原定义重建',
            ];
            $result['risks'][] = sprintf('[需 --allow-drop] %s：%s', $table, $detail);

            return [];
        }

        $result['risks'][] = sprintf('[风险] %s：%s', $table, $detail);

        return [[
            'kind'     => 'drop_index',
            'risk'     => true,
            'detail'   => $detail,
            'forward'  => ['ALTER TABLE ' . SqlWriter::ident($table) . ' DROP INDEX ' . SqlWriter::ident($name)],
            'rollback' => ['ALTER TABLE ' . SqlWriter::ident($table) . ' ADD ' . self::indexDefinition($idx)],
        ]];
    }

    /** 表选项差异（引擎 / 默认字符集 / 表注释） */
    private static function tableOptionChanges(string $table, array $src, array $tgt): array
    {
        $changes = [];

        $srcEngine = (string) ($src['engine'] ?? '');
        $tgtEngine = (string) ($tgt['engine'] ?? '');
        if ($srcEngine !== '' && $tgtEngine !== '' && strcasecmp($srcEngine, $tgtEngine) !== 0) {
            $changes[] = [
                'kind'     => 'table_engine',
                'risk'     => true,
                'detail'   => sprintf('引擎 %s → %s（可能触发表重建/长时间锁表）', $tgtEngine, $srcEngine),
                'forward'  => ['ALTER TABLE ' . SqlWriter::ident($table) . ' ENGINE=' . $srcEngine],
                'rollback' => ['ALTER TABLE ' . SqlWriter::ident($table) . ' ENGINE=' . $tgtEngine],
            ];
        }

        $srcCharset   = (string) ($src['charset'] ?? '');
        $srcCollation = (string) ($src['collation'] ?? '');
        $tgtCharset   = (string) ($tgt['charset'] ?? '');
        $tgtCollation = (string) ($tgt['collation'] ?? '');
        if (($srcCharset !== '' || $srcCollation !== '') && ($srcCharset !== $tgtCharset || $srcCollation !== $tgtCollation)) {
            $charset = $srcCharset !== '' ? $srcCharset : self::charsetOf($srcCollation);
            $forward = 'ALTER TABLE ' . SqlWriter::ident($table) . ' DEFAULT CHARACTER SET ' . $charset;
            $rollback = 'ALTER TABLE ' . SqlWriter::ident($table) . ' DEFAULT CHARACTER SET '
                . ($tgtCharset !== '' ? $tgtCharset : self::charsetOf($tgtCollation));
            if ($srcCollation !== '') {
                $forward .= ' COLLATE ' . $srcCollation;
            }
            if ($tgtCollation !== '') {
                $rollback .= ' COLLATE ' . $tgtCollation;
            }
            $changes[] = [
                'kind'     => 'table_charset',
                'risk'     => false,
                'detail'   => sprintf('默认字符集 %s/%s → %s/%s', $tgtCharset, $tgtCollation, $srcCharset, $srcCollation),
                // 用 DEFAULT CHARACTER SET 只改“新列默认值”，不静默 CONVERT 存量列；
                // 存量列字符集由上面的 MODIFY COLUMN 逐列对齐，避免一次全表转换。
                'forward'  => [$forward],
                'rollback' => [$rollback],
            ];
        }

        $srcComment = (string) ($src['comment'] ?? '');
        $tgtComment = (string) ($tgt['comment'] ?? '');
        if ($srcComment !== $tgtComment) {
            $changes[] = [
                'kind'     => 'table_comment',
                'risk'     => false,
                'detail'   => sprintf('表注释变更（%s → %s）', $tgtComment, $srcComment),
                'forward'  => ['ALTER TABLE ' . SqlWriter::ident($table) . ' COMMENT=' . SqlWriter::value($srcComment)],
                'rollback' => ['ALTER TABLE ' . SqlWriter::ident($table) . ' COMMENT=' . SqlWriter::value($tgtComment)],
            ];
        }

        return $changes;
    }

    // ────────────────────────────── DDL 片段 ──────────────────────────────

    /** 生成完整 CREATE TABLE（回滚 DROP TABLE 时也用它恢复结构） */
    public static function createTableSql(string $table, array $snapshot): string
    {
        $charset   = (string) ($snapshot['charset'] ?? '');
        $collation = (string) ($snapshot['collation'] ?? '');
        $columns   = (array) ($snapshot['columns'] ?? []);
        $indexes   = (array) ($snapshot['indexes'] ?? []);
        $primary   = array_values((array) ($snapshot['primary'] ?? []));

        $lines = [];
        foreach ($columns as $name => $col) {
            $lines[] = '  ' . self::columnDefinition(self::named((array) $col, (string) $name), $charset, $collation);
        }
        if ($primary !== []) {
            $lines[] = '  PRIMARY KEY (' . self::columnList($primary) . ')';
        }
        foreach ($indexes as $name => $idx) {
            if ((string) $name === 'PRIMARY') {
                continue;
            }
            $lines[] = '  ' . self::indexDefinition((array) $idx);
        }

        $sql = 'CREATE TABLE ' . SqlWriter::ident($table) . " (\n" . implode(",\n", $lines) . "\n)";

        $engine = (string) ($snapshot['engine'] ?? '');
        $sql   .= ' ENGINE=' . ($engine !== '' ? $engine : 'InnoDB');
        if ($charset !== '') {
            $sql .= ' DEFAULT CHARSET=' . $charset;
        }
        if ($collation !== '') {
            $sql .= ' COLLATE=' . $collation;
        }
        $comment = (string) ($snapshot['comment'] ?? '');
        if ($comment !== '') {
            $sql .= ' COMMENT=' . SqlWriter::value($comment);
        }

        return $sql;
    }

    /** 单列定义（CREATE / ADD / MODIFY 共用） */
    public static function columnDefinition(array $col, string $tableCharset = '', string $tableCollation = ''): string
    {
        $type      = trim((string) ($col['type'] ?? ''));
        $charset   = (string) ($col['charset'] ?? '');
        $collation = (string) ($col['collation'] ?? '');
        $nullable  = (bool) ($col['nullable'] ?? false);
        $default   = $col['default'] ?? null;
        $rawExtra  = strtolower((string) ($col['extra'] ?? ''));
        $extra     = $rawExtra;
        $comment   = (string) ($col['comment'] ?? '');

        // MySQL 8 表达式默认值：COLUMN_DEFAULT 形如 `(uuid())`，EXTRA 带 DEFAULT_GENERATED。
        // CURRENT_TIMESTAMP / NULL 也带 DEFAULT_GENERATED，但它们已有专门分支，不能当表达式裸写。
        $expressionDefault = $default !== null
            && str_contains($rawExtra, 'default_generated')
            && preg_match('/^(CURRENT_TIMESTAMP(?:\(\d+\))?|NULL)$/i', (string) $default) !== 1;

        $out = SqlWriter::ident((string) ($col['name'] ?? '')) . ' ' . $type;

        // 列字符集只在“与表默认不同”时显式写，避免每条 DDL 都拖一长串
        if ($charset !== '' && (strcasecmp($charset, $tableCharset) !== 0 || strcasecmp($collation, $tableCollation) !== 0)) {
            $out .= ' CHARACTER SET ' . $charset;
            if ($collation !== '') {
                $out .= ' COLLATE ' . $collation;
            }
        }

        $out .= $nullable ? ' NULL' : ' NOT NULL';

        if ($default !== null) {
            $out .= ' DEFAULT ' . self::defaultLiteral($default, $expressionDefault);
        } elseif ($nullable) {
            $out .= ' DEFAULT NULL';
        }

        $extra = trim(str_replace('default_generated', '', $extra));
        if (str_contains($extra, 'auto_increment')) {
            $out .= ' AUTO_INCREMENT';
        }
        if (preg_match('/on update (current_timestamp(?:\(\d+\))?)/i', $extra, $m) === 1) {
            $out .= ' ON UPDATE ' . strtoupper($m[1]);
        }
        if (str_contains($extra, 'invisible')) {
            $out .= ' INVISIBLE';
        }

        // 注释一律显式写（空串也写），这样 MODIFY 时能把旧注释清掉
        $out .= ' COMMENT ' . SqlWriter::value($comment);

        return $out;
    }

    /** 索引定义（不含 ADD / 逗号；PRIMARY 由主键单列处理） */
    public static function indexDefinition(array $idx): string
    {
        $name    = (string) ($idx['name'] ?? '');
        $unique  = !empty($idx['unique']);
        $type    = strtoupper((string) ($idx['type'] ?? ''));
        $columns = array_values((array) ($idx['columns'] ?? []));
        $subs    = (array) ($idx['sub_parts'] ?? []);
        $comment = (string) ($idx['comment'] ?? '');

        // 统一用 INDEX 形态：`ALTER TABLE ... ADD INDEX` 与 `CREATE TABLE (... INDEX ...)` 都合法，
        // 且与安全红线的“只允许 ADD INDEX”措辞一致（KEY 是 MySQL 同义词，但输出不混用）
        if ($type === 'FULLTEXT') {
            $head = 'FULLTEXT INDEX';
        } elseif ($type === 'SPATIAL') {
            $head = 'SPATIAL INDEX';
        } elseif ($unique) {
            $head = 'UNIQUE INDEX';
        } else {
            $head = 'INDEX';
        }

        $cols = [];
        foreach ($columns as $pos => $col) {
            $colName = (string) $col;
            $part    = $subs[$colName] ?? $subs[$pos] ?? null;
            $cols[]  = SqlWriter::ident($colName) . ($part !== null && (int) $part > 0 ? '(' . (int) $part . ')' : '');
        }

        $sql = $head . ' ' . SqlWriter::ident($name) . ' (' . implode(',', $cols) . ')';
        if (in_array($type, ['BTREE', 'HASH'], true) && $type !== 'BTREE') {
            $sql .= ' USING ' . $type;
        }
        if ($comment !== '') {
            $sql .= ' COMMENT ' . SqlWriter::value($comment);
        }

        return $sql;
    }

    /** `ADD COLUMN ... AFTER x` / `FIRST`（尽量保持源列顺序） */
    private static function positionSql(string $table, string $column, array $sourceCols, array $targetCols, array $added): string
    {
        $order = array_keys($sourceCols);
        $pos   = array_search($column, $order, true);
        if ($pos === false || $pos === 0) {
            return ' FIRST';
        }

        for ($i = $pos - 1; $i >= 0; $i--) {
            $prev = (string) $order[$i];
            if (isset($targetCols[$prev]) || isset($added[$prev])) {
                return ' AFTER ' . SqlWriter::ident($prev);
            }
        }

        return ' FIRST';
    }

    /** 列定义是否变化（只比较会影响 DDL 的属性） */
    private static function columnChanged(array $src, array $tgt): bool
    {
        return self::columnChangeFields($src, $tgt) !== [];
    }

    /** @return string[] 变化的属性名（中文，供人读） */
    private static function columnChangeFields(array $src, array $tgt): array
    {
        $map = [
            'type'      => '类型',
            'nullable'  => '可空',
            'default'   => '默认值',
            'extra'     => '额外属性',
            'comment'   => '注释',
            'charset'   => '字符集',
            'collation' => '排序规则',
        ];
        $changed = [];
        foreach ($map as $key => $label) {
            $a = $src[$key] ?? null;
            $b = $tgt[$key] ?? null;
            if ($key === 'extra') {
                $a = trim(str_replace('default_generated', '', strtolower((string) $a)));
                $b = trim(str_replace('default_generated', '', strtolower((string) $b)));
            }
            if ($key === 'charset' || $key === 'collation') {
                // null 与空串都表示“未设置”，不能当成差异
                $a = (string) ($a ?? '');
                $b = (string) ($b ?? '');
            }
            if (self::norm($a) !== self::norm($b)) {
                $changed[] = $label;
            }
        }

        return $changed;
    }

    /** 索引签名（用于判断“同定义”而不是逐字段比数组顺序） */
    private static function indexSignature(array $idx): string
    {
        $cols = [];
        foreach (array_values((array) ($idx['columns'] ?? [])) as $pos => $col) {
            $sub    = (array) ($idx['sub_parts'] ?? []);
            $part   = $sub[(string) $col] ?? $sub[$pos] ?? null;
            $cols[] = (string) $col . ($part !== null && (int) $part > 0 ? '(' . (int) $part . ')' : '');
        }

        return sprintf(
            '%s|%s|%s|%s',
            !empty($idx['unique']) ? 'U' : 'N',
            strtoupper((string) ($idx['type'] ?? '')),
            implode(',', $cols),
            (string) ($idx['comment'] ?? '')
        );
    }

    private static function indexColumns($idx): array
    {
        return is_array($idx) ? array_values((array) ($idx['columns'] ?? [])) : [];
    }

    /** 生成列识别：这些列无法从 information_schema 还原表达式，直接阻断该表 DDL */
    private static function generatedColumns(array $snapshot): array
    {
        $out = [];
        foreach ((array) ($snapshot['columns'] ?? []) as $name => $col) {
            if (self::isGenerated((array) $col)) {
                $out[] = (string) $name;
            }
        }

        return $out;
    }

    /** 单列是否生成列（VIRTUAL/STORED GENERATED） */
    private static function isGenerated(array $col): bool
    {
        $extra = strtolower((string) ($col['extra'] ?? ''));

        return str_contains($extra, 'virtual generated') || str_contains($extra, 'stored generated');
    }

    // ────────────────────────────── 汇总 / 工具 ──────────────────────────────

    /** 把单条变更挂到分项结果上并累加计数 */
    private static function appendChange(array &$result, string $table, string $status, array $change): void
    {
        self::appendChanges($result, $table, [$change], $status);
    }

    /** 把一组变更挂到分项结果上并累加计数 */
    private static function appendChanges(array &$result, string $table, array $changes, string $status = 'alter'): void
    {
        if ($changes === []) {
            return;
        }

        if (!isset($result['_by_table'][$table])) {
            $result['_by_table'][$table] = [
                'table'    => $table,
                'status'   => $status,
                'changes'  => [],
                'risks'    => [],
                'warnings' => [],
            ];
        }

        foreach ($changes as $change) {
            $result['_by_table'][$table]['changes'][] = $change;
            $kind = (string) ($change['kind'] ?? '');
            switch ($kind) {
                case 'create_table':
                    $result['counts']['tables_add']++;
                    break;
                case 'drop_table':
                    $result['counts']['tables_drop']++;
                    break;
                case 'add_column':
                    $result['counts']['columns_add']++;
                    break;
                case 'modify_column':
                    $result['counts']['columns_modify']++;
                    break;
                case 'drop_column':
                    $result['counts']['columns_drop']++;
                    break;
                case 'add_index':
                    $result['counts']['indexes_add']++;
                    break;
                case 'drop_index':
                    $result['counts']['indexes_drop']++;
                    break;
                case 'modify_index':
                    $result['counts']['indexes_modify']++;
                    break;
                case 'primary_key':
                    $result['counts']['primary_changes']++;
                    break;
                default:
                    $result['counts']['options']++;
                    break;
            }
            $result['counts']['total']++;
            if (!empty($change['forward'])) {
                $result['counts']['applicable']++;
            }
        }

        $result['tables'] = array_values($result['_by_table']);
    }

    /** 空计划骨架 */
    public static function emptyResult(): array
    {
        return [
            'counts'        => [
                'tables_add'      => 0,
                'tables_drop'     => 0,
                'columns_add'     => 0,
                'columns_modify'  => 0,
                'columns_drop'    => 0,
                'indexes_add'     => 0,
                'indexes_drop'    => 0,
                'indexes_modify'  => 0,
                'primary_changes' => 0,
                'options'         => 0,
                'risky_skipped'   => 0,
                'total'           => 0,
                'applicable'      => 0,
            ],
            'tables'        => [],
            'statements'    => [],
            'rollback'      => [],
            'risks'         => [],
            'skipped_risky' => [],
            'warnings'      => [],
            'blockers'      => [],
            '_by_table'     => [],
        ];
    }

    /** 生成 CREATE TABLE / 回滚用不到临时字段，清掉内部索引 */
    public static function publicResult(array $result): array
    {
        unset($result['_by_table']);

        return $result;
    }

    private static function columnList(array $columns): string
    {
        return implode(',', array_map(static fn($c): string => SqlWriter::ident((string) $c), $columns));
    }

    private static function defaultLiteral($default, bool $expression = false): string
    {
        if ($default === null) {
            return 'NULL';
        }
        if (is_int($default) || is_float($default)) {
            return (string) $default;
        }

        $s = (string) $default;
        if (preg_match('/^(CURRENT_TIMESTAMP(?:\(\d+\))?|NULL|TRUE|FALSE)$/i', $s) === 1) {
            return strtoupper($s);
        }
        if ($expression) {
            // 已是 MySQL 可执行的表达式形态（通常外层带括号），不能再加引号
            return $s;
        }
        if (preg_match("/^b'[01]+'$/i", $s) === 1) {
            return $s;
        }
        if (is_numeric($s)) {
            return $s;
        }

        return SqlWriter::value($s);
    }

    private static function charsetOf(string $collation): string
    {
        if ($collation === '') {
            return '';
        }
        $parts = explode('_', $collation);

        return (string) ($parts[0] ?? '');
    }

    private static function norm($v): ?string
    {
        if ($v === null) {
            return null;
        }
        if (is_bool($v)) {
            return $v ? '1' : '0';
        }

        return (string) $v;
    }

    /** 把“列名 => 列定义”的键补进定义里（DDL 片段统一从 `name` 取值） */
    private static function named(array $col, string $name): array
    {
        $col['name'] = $name;

        return $col;
    }
}
