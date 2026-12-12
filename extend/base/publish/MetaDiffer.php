<?php

namespace base\publish;

/**
 * 元数据差异计算（`php gtsys publish meta` 的核心）
 *
 * ## 范围（与安全红线一致）
 *
 * 只处理 8 张元数据表：`cd_application` / `cd_table` / `cd_table_relation` /
 * `cd_fieldset` / `cd_field` / `cd_menu` / `cd_action` / `cd_data_source`。
 * 规则：
 * · **只补缺失**：源有、目标无 → `INSERT IGNORE`；
 * · 两边都有但内容不同 → **默认只报告**，命令层加 `--update` 才生成 `UPDATE`；
 * · **永不删除**目标记录（目标独有只计数，不生成 DELETE）；
 * · 目标记录 `is_sys=1` → 即使有差异也跳过（沿用 `assertSysLockFields` 的保护口径）；
 * · 天然键（唯一索引）在目标被其他主键占用 → 记为冲突并中止，避免“同一业务键两行”；
 * · 依赖闭包：菜单的 `pid/app_id/table_id`、动作的 `menu_id/parent_id`、字段的
 *   `menu_id/fieldset_id`、字段集的 `table_id`、表关系的 `table_id` 必须能在目标库
 *   已有或本批新增的记录里找到，否则 `dependency_errors`（命令层中止）。
 *
 * ## 为什么按主键匹配
 *
 * 元数据之间有**主键引用**（menu.app_id、field.menu_id…），若按业务键把线上 id 换成
 * 本地 id，所有引用都要重映射——那是一个更危险且不可逆的动作。故本类按**主键**匹配；
 * 业务唯一键只用于“发现冲突”，不用于换 id。
 *
 * @author guangtui
 */
class MetaDiffer
{
    /**
     * 表规格
     *
     * `natural`：用于冲突检测的业务唯一键；`natural_allow_empty`：该键允许空串
     * （如 `cd_table.connect` 的“默认连接”就是空串）；`refs`：列 => 目标逻辑表。
     */
    public const SPECS = [
        'cd_application' => [
            'label'   => '应用',
            'pk'      => 'app_id',
            'natural' => ['app_dir'],
            'refs'    => [],
            'order'   => 10,
        ],
        'cd_data_source' => [
            'label'   => '数据源',
            'pk'      => 'id',
            'natural' => ['code'],
            'refs'    => [],
            // 数据源口令属于环境凭据：与 data 通道同口径，不随元数据发布覆盖目标
            'exclude_columns' => ['password'],
            'order'   => 15,
        ],
        'cd_table' => [
            'label'               => '数据表',
            'pk'                  => 'id',
            'natural'             => ['table_name', 'connect'],
            'natural_allow_empty' => ['connect'],
            'refs'                => ['pid' => 'cd_table'],
            'order'               => 20,
        ],
        'cd_fieldset' => [
            'label'   => '物理列',
            'pk'      => 'id',
            'natural' => ['table_id', 'field'],
            'refs'    => [
                'table_id'        => 'cd_table',
                'source_table_id' => 'cd_table',
                'source_field_id' => 'cd_fieldset',
            ],
            'order'   => 30,
        ],
        'cd_menu' => [
            'label'   => '菜单',
            'pk'      => 'menu_id',
            'natural' => ['app_id', 'controller_name'],
            'refs'    => [
                'app_id'   => 'cd_application',
                'pid'      => 'cd_menu',
                'table_id' => 'cd_table',
            ],
            'order'   => 40,
        ],
        'cd_action' => [
            'label'   => '动作',
            'pk'      => 'id',
            'natural' => ['menu_id', 'action_name'],
            'refs'    => [
                'menu_id'   => 'cd_menu',
                'parent_id' => 'cd_action',
            ],
            'order'   => 50,
        ],
        // 表关联放在字段之前：`cd_field.sub_relation_id` 引用它，按依赖顺序插入
        'cd_table_relation' => [
            'label'   => '表关联',
            'pk'      => 'id',
            'natural' => ['table_id', 'main_table', 'sub_table', 'type'],
            'refs'    => ['table_id' => 'cd_table'],
            'order'   => 55,
        ],
        'cd_field' => [
            'label'   => '业务字段',
            'pk'      => 'id',
            'natural' => ['menu_id', 'field'],
            'refs'    => [
                'menu_id'         => 'cd_menu',
                'fieldset_id'     => 'cd_fieldset',
                'sub_relation_id' => 'cd_table_relation',
            ],
            'order'   => 60,
        ],
    ];

    /**
     * 计算元数据差异
     *
     * @param array $source  逻辑表 => ['physical'=>..., 'columns'=>[...], 'rows'=>[...]]
     * @param array $target  同上
     * @param array $options `update` bool、`now` int、`check_dependencies` bool
     * @return array 计划（counts / tables / statements / rollback / conflicts / dependency_errors / ...）
     */
    public static function diff(array $source, array $target, array $options = []): array
    {
        $update     = !empty($options['update']);
        $checkDeps  = ($options['check_dependencies'] ?? true) !== false;
        $result     = self::emptyResult();
        $known      = [];
        $inserts    = []; // 逻辑表 => 变更列表
        $updates    = []; // 逻辑表 => 变更列表
        $tableInfo  = [];

        foreach (self::SPECS as $logical => $spec) {
            $known[$logical] = [];
        }

        // ── 第一遍：逐表算新增 / 变更 / 冲突 ──
        foreach (self::SPECS as $logical => $spec) {
            $src = $source[$logical] ?? null;
            if (!is_array($src)) {
                continue;
            }

            $tgt       = is_array($target[$logical] ?? null) ? $target[$logical] : [];
            $srcCols   = array_values(array_map('strval', (array) ($src['columns'] ?? [])));
            $tgtCols   = array_values(array_map('strval', (array) ($tgt['columns'] ?? [])));
            $pk        = (string) $spec['pk'];
            $physical  = (string) ($tgt['physical'] ?? $src['physical'] ?? $logical);
            $tableInfo[$logical] = ['physical' => $physical, 'columns' => $srcCols];

            if ($tgtCols === [] || !in_array($pk, $tgtCols, true)) {
                $result['table_missing'][] = [
                    'table'  => $logical,
                    'reason' => '目标库缺少该元数据表或缺少主键列（请先执行 publish schema --apply）',
                ];
                $result['counts']['table_missing']++;
                continue;
            }

            $common = array_values(array_intersect($srcCols, $tgtCols));
            if (!in_array($pk, $common, true)) {
                $result['table_missing'][] = [
                    'table'  => $logical,
                    'reason' => '目标表缺少主键列，无法匹配记录',
                ];
                $result['counts']['table_missing']++;
                continue;
            }
            if (count($common) < count($srcCols)) {
                $result['skipped_columns'][$logical] = array_values(array_diff($srcCols, $common));
                $result['warnings'][] = sprintf(
                    '%s：目标表缺少列 %s，本批只同步两边都存在的列',
                    $logical,
                    implode(',', array_values(array_diff($srcCols, $common)))
                );
            }

            // 凭据类列（cd_data_source.password）永不进入 SQL；与 data 通道同口径
            $excluded = array_values(array_intersect((array) ($spec['exclude_columns'] ?? []), $common));
            $sync     = array_values(array_diff($common, $excluded));
            if ($excluded !== []) {
                $result['excluded_columns'][$logical] = $excluded;
            }

            $srcRows = self::normalizeRows((array) ($src['rows'] ?? []), $pk);
            $tgtRows = self::normalizeRows((array) ($tgt['rows'] ?? []), $pk);

            foreach ($tgtRows as $id => $tgtRow) {
                // 软删记录不算“依赖可用”：父记录已删时，子记录不应被发布成悬空引用
                $deletedAt = $tgtRow['delete_time'] ?? null;
                if ($deletedAt !== null && $deletedAt !== '' && (int) $deletedAt !== 0) {
                    continue;
                }
                $known[$logical][(string) $id] = true;
            }

            $naturalMap = self::naturalMap($tgtRows, $spec);

            $entry = [
                'table'          => $logical,
                'label'          => (string) ($spec['label'] ?? $logical),
                'physical'       => $physical,
                'inserts'        => 0,
                'updates'        => 0,
                'changed'        => 0,
                'skipped_sys'    => 0,
                'target_only'    => 0,
                'conflicts'      => 0,
                'pk'             => $pk,
                'changed_rows'   => [],
                'target_only_pk' => [],
            ];

            foreach ($srcRows as $srcPk => $row) {
                $srcPk = (string) $srcPk;
                $tgtRow = $tgtRows[$srcPk] ?? null;

                // 业务唯一键冲突：目标已有同键但不同主键 → 中止，绝不制造“同键两行”
                $natural = self::naturalKey($row, $spec);
                if ($natural !== null && isset($naturalMap[$natural])) {
                    $samePk = in_array($srcPk, $naturalMap[$natural], true);
                    if (count($naturalMap[$natural]) > 1) {
                        $result['warnings'][] = sprintf(
                            '%s：目标库天然键 %s 对应多条记录（%s），无法安全判定',
                            $logical,
                            $natural,
                            implode(',', $naturalMap[$natural])
                        );
                        // 源主键不在这些重复行里 → 无法确定该更新哪一条；强行 INSERT 会制造第三行
                        if (!$samePk) {
                            $result['conflicts'][] = [
                                'table'   => $logical,
                                'pk'      => $srcPk,
                                'natural' => $natural,
                                'target'  => implode(',', $naturalMap[$natural]),
                                'reason'  => '同一业务唯一键在目标库对应多条记录，且源主键不在其中；无法安全判定插入或更新',
                            ];
                            $result['counts']['conflicts']++;
                            $entry['conflicts']++;
                        }
                    } elseif (!$samePk) {
                        $result['conflicts'][] = [
                            'table'  => $logical,
                            'pk'     => $srcPk,
                            'natural'=> $natural,
                            'target' => $naturalMap[$natural][0],
                            'reason' => '同一业务唯一键在目标库已被其他主键占用；若强行插入会产生重复业务记录',
                        ];
                        $result['counts']['conflicts']++;
                        $entry['conflicts']++;
                    }
                }

                // 目标记录已软删：不复活、不覆盖（delete_time 为 null/''/0 都按“未删”处理）
                $deletedAt = $tgtRow['delete_time'] ?? null;
                if ($tgtRow !== null && $deletedAt !== null && $deletedAt !== '' && (int) $deletedAt !== 0) {
                    $result['warnings'][] = sprintf('%s：目标记录 %s 已软删，跳过（不自动复活）', $logical, $srcPk);
                    continue;
                }

                if ($tgtRow === null) {
                    $change = [
                        'kind'     => 'insert',
                        'table'    => $logical,
                        'physical' => $physical,
                        'pk'       => $srcPk,
                        'pk_col'   => $pk,
                        'row'      => $row,
                        'columns'  => $sync,
                        'sql'      => self::insertSql($physical, $sync, $row),
                        'rollback' => self::deleteSql($physical, $pk, $row[$pk] ?? $srcPk),
                    ];
                    $inserts[$logical][] = $change;
                    $known[$logical][$srcPk] = true;
                    $entry['inserts']++;
                    $result['counts']['insert']++;
                    continue;
                }

                $fields = self::rowDiff($row, $tgtRow, $sync, $pk);
                if ($fields === []) {
                    continue;
                }

                $entry['changed']++;
                $result['counts']['changed']++;
                $entry['changed_rows'][] = ['pk' => $srcPk, 'fields' => array_keys($fields)];

                // 系统记录保护：目标 is_sys=1 一律不改（与 assertSysLockFields 同口径）
                if ((int) ($tgtRow['is_sys'] ?? 0) === 1) {
                    $entry['skipped_sys']++;
                    $result['counts']['skipped_sys']++;
                    $result['skipped_sys'][] = ['table' => $logical, 'pk' => $srcPk, 'fields' => array_keys($fields)];
                    continue;
                }

                if (!$update) {
                    continue;
                }

                $sets     = [];
                $rollback = [];
                foreach ($fields as $col => $pair) {
                    $sets[]     = SqlWriter::ident((string) $col) . '=' . SqlWriter::value($pair['new']);
                    $rollback[] = SqlWriter::ident((string) $col) . '=' . SqlWriter::value($pair['old']);
                }

                $change = [
                    'kind'     => 'update',
                    'table'    => $logical,
                    'physical' => $physical,
                    'pk'       => $srcPk,
                    'pk_col'   => $pk,
                    'fields'   => $fields,
                    'sql'      => 'UPDATE ' . SqlWriter::ident($physical)
                        . ' SET ' . implode(', ', $sets)
                        . ' WHERE ' . SqlWriter::ident($pk) . '=' . SqlWriter::value($tgtRow[$pk] ?? $srcPk)
                        . ' LIMIT 1',
                    'rollback' => 'UPDATE ' . SqlWriter::ident($physical)
                        . ' SET ' . implode(', ', $rollback)
                        . ' WHERE ' . SqlWriter::ident($pk) . '=' . SqlWriter::value($tgtRow[$pk] ?? $srcPk)
                        . ' LIMIT 1',
                ];
                $updates[$logical][] = $change;
                $entry['updates']++;
                $result['counts']['update']++;
            }

            // 目标独有：只计数、只给样本；永不 DELETE
            foreach (array_keys($tgtRows) as $tgtPk) {
                if (!isset($srcRows[(string) $tgtPk])) {
                    $entry['target_only']++;
                    $result['counts']['target_only']++;
                    if (count($entry['target_only_pk']) < 20) {
                        $entry['target_only_pk'][] = (string) $tgtPk;
                    }
                }
            }

            $result['tables'][] = $entry;
        }

        // ── 第二遍：依赖闭包（本批新增 + 目标已有）──
        if ($checkDeps) {
            foreach (self::SPECS as $logical => $spec) {
                $physical = $tableInfo[$logical]['physical'] ?? $logical;
                foreach ((array) ($inserts[$logical] ?? []) as $change) {
                    self::checkRowRefs($logical, (string) $spec['pk'], $change['row'], $known, $result, $physical);
                }
                foreach ((array) ($updates[$logical] ?? []) as $change) {
                    // 只检查本次真正会改的引用列
                    $subset = [];
                    foreach ((array) ($spec['refs'] ?? []) as $col => $_) {
                        if (array_key_exists($col, (array) ($change['fields'] ?? []))) {
                            $subset[$col] = $change['fields'][$col]['new'];
                        }
                    }
                    if ($subset !== []) {
                        self::checkRowRefs($logical, (string) $spec['pk'], $subset, $known, $result, $physical, (string) $change['pk']);
                    }
                }
            }
        }

        // ── 汇总语句：新增在前、变更在后；回滚逆序 ──
        foreach (self::SPECS as $logical => $_) {
            foreach ((array) ($inserts[$logical] ?? []) as $change) {
                $result['statements'][] = $change['sql'];
            }
            foreach ((array) ($updates[$logical] ?? []) as $change) {
                $result['statements'][] = $change['sql'];
            }
        }
        foreach (array_reverse(array_keys(self::SPECS)) as $logical) {
            foreach (array_reverse((array) ($updates[$logical] ?? [])) as $change) {
                $result['rollback'][] = $change['rollback'];
            }
            foreach (array_reverse((array) ($inserts[$logical] ?? [])) as $change) {
                $result['rollback'][] = $change['rollback'];
            }
        }

        $result['counts']['statements'] = count($result['statements']);
        $result['counts']['total']      = $result['counts']['insert'] + $result['counts']['changed'];

        // 依赖问题属于“必须中止”的校验失败；冲突同理
        if ($result['dependency_errors'] !== []) {
            $result['blockers'][] = sprintf('依赖闭包校验失败：%d 处引用在目标库/本批中找不到', count($result['dependency_errors']));
        }
        if ($result['conflicts'] !== []) {
            $result['blockers'][] = sprintf('业务唯一键冲突：%d 处（目标库已有同键但不同主键的记录）', count($result['conflicts']));
        }

        return $result;
    }

    // ────────────────────────────── 行 / 键 ──────────────────────────────

    /** 把行列表归一为 `主键 => 行` */
    private static function normalizeRows(array $rows, string $pk): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !array_key_exists($pk, $row)) {
                continue;
            }
            $id = (string) $row[$pk];
            if ($id === '') {
                continue;
            }
            $out[$id] = $row;
        }

        return $out;
    }

    /**
     * 业务唯一键映射：`键 => [主键...]`
     *
     * 只用于“发现冲突”。同一键出现多条时不删不并，只把检测降级为主键匹配并给警告。
     */
    private static function naturalMap(array $rows, array $spec): array
    {
        $out = [];
        foreach ($rows as $pk => $row) {
            $key = self::naturalKey((array) $row, $spec);
            if ($key === null) {
                continue;
            }
            $out[$key][] = (string) $pk;
        }

        return $out;
    }

    /** 业务唯一键；任一组成列为空（且不在 allow_empty 内）时返回 null（不参与冲突检测） */
    private static function naturalKey(array $row, array $spec): ?string
    {
        $cols = (array) ($spec['natural'] ?? []);
        if ($cols === []) {
            return null;
        }
        $allowEmpty = array_fill_keys((array) ($spec['natural_allow_empty'] ?? []), true);

        $parts = [];
        foreach ($cols as $col) {
            if (!array_key_exists($col, $row)) {
                return null;
            }
            $value = $row[$col];
            if (($value === null || (string) $value === '') && !isset($allowEmpty[$col])) {
                return null;
            }
            $parts[] = (string) $value;
        }

        return implode("\x1F", $parts);
    }

    /**
     * 行差异（排除主键、软删/时间戳与 is_sys）
     *
     * `is_sys` 不参与 UPDATE：发布过程不应把线上普通记录“升级”成系统记录。
     *
     * @return array<string,array{old:mixed,new:mixed}>
     */
    private static function rowDiff(array $src, array $tgt, array $columns, string $pk): array
    {
        $ignore = [$pk, 'delete_time', 'create_time', 'update_time', 'is_sys'];
        $out    = [];

        foreach ($columns as $col) {
            if (in_array($col, $ignore, true)) {
                continue;
            }
            $old = $tgt[$col] ?? null;
            $new = $src[$col] ?? null;
            if (self::norm($old) === self::norm($new)) {
                continue;
            }
            $out[$col] = ['old' => $old, 'new' => $new];
        }

        return $out;
    }

    /** 依赖闭包：检查一行里的引用列 */
    private static function checkRowRefs(
        string $logical,
        string $pkCol,
        array $row,
        array $known,
        array &$result,
        string $physical,
        ?string $pkValue = null
    ): void {
        $spec = self::SPECS[$logical] ?? [];
        $pk   = $pkValue ?? (string) ($row[$pkCol] ?? '');

        foreach ((array) ($spec['refs'] ?? []) as $col => $refTable) {
            if (!array_key_exists($col, $row)) {
                continue;
            }
            $value = $row[$col];
            if ($value === null || $value === '' || (string) $value === '0') {
                continue;
            }
            if (!isset($known[$refTable][(string) $value])) {
                $result['dependency_errors'][] = [
                    'table'  => $logical,
                    'pk'     => $pk,
                    'column' => $col,
                    'value'  => (string) $value,
                    'ref'    => $refTable,
                    'reason' => sprintf(
                        '%s.%s=%s 在目标库与本次新增记录中都找不到（%s）',
                        $physical,
                        $col,
                        (string) $value,
                        $refTable
                    ),
                ];
                $result['counts']['dependency_errors']++;
            }
        }
    }

    private static function insertSql(string $table, array $columns, array $row): string
    {
        $cols = implode(',', array_map(static fn($c): string => SqlWriter::ident((string) $c), $columns));
        $vals = implode(',', array_map(static fn($c) => SqlWriter::value($row[$c] ?? null), $columns));

        // 安全红线 3：只补缺失，用 INSERT IGNORE；冲突在计划阶段已阻断，正常不会静默忽略
        return 'INSERT IGNORE INTO ' . SqlWriter::ident($table) . ' (' . $cols . ') VALUES (' . $vals . ')';
    }

    private static function deleteSql(string $table, string $pkCol, $pkValue): string
    {
        return 'DELETE FROM ' . SqlWriter::ident($table)
            . ' WHERE ' . SqlWriter::ident($pkCol) . '=' . SqlWriter::value($pkValue)
            . ' LIMIT 1';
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

    /** 空计划骨架 */
    public static function emptyResult(): array
    {
        return [
            'counts'            => [
                'insert'            => 0,
                'update'            => 0,
                'changed'           => 0,
                'skipped_sys'       => 0,
                'target_only'       => 0,
                'conflicts'         => 0,
                'dependency_errors' => 0,
                'table_missing'     => 0,
                'statements'        => 0,
                'total'             => 0,
            ],
            'tables'            => [],
            'statements'        => [],
            'rollback'          => [],
            'conflicts'         => [],
            'dependency_errors' => [],
            'skipped_sys'       => [],
            'target_only'       => [],
            'table_missing'     => [],
            'skipped_columns'   => [],
            'excluded_columns'  => [],
            'warnings'          => [],
            'blockers'          => [],
        ];
    }
}
