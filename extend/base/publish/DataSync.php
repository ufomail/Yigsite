<?php

namespace base\publish;

/**
 * 配置类数据同步（`php gtsys publish data` 的核心）
 *
 * ## 默认白名单
 *
 * `cd_config` / `cd_application` / `cd_data_source` / `cd_role` / `cd_language` / `cd_ui_lang`。
 * 业务数据（`cd_crm_*`、`cd_trade_*`、`cd_gcard_*` 等）**默认不动**；命令层也只接受白名单内的表名。
 *
 * ## 与 MetaDiffer 的差别：允许按业务键“换主键”
 *
 * 配置数据常在不同环境各自生成 ULID（例如 `cd_language` / `cd_ui_lang`），
 * 若只按主键匹配会把同一条配置重复插入。故本类优先按**业务唯一键**匹配；
 * 匹配到目标行后，用**目标主键**更新/回滚，而不是把本地 id 强塞进线上。
 *
 * ## 安全边界
 *
 * · 默认 `--apply` 只补缺失；两边都有但不同 → 只报告，`--update` 才更新；
 * · **永不删除**目标记录；
 * · 目标 `is_sys=1` 的配置行不改（与 `assertSysLockFields` 同口径）；
 * · `cd_data_source.password` **默认排除**：数据源口令属于环境凭据，不应随配置发布覆盖线上；
 *   新增缺失数据源时省略该列，目标按“留空 = 继承默认连接”处理。
 *
 * @author guangtui
 */
class DataSync
{
    /** 默认发布白名单（命令层据此拒绝业务表） */
    public const TABLES = [
        'cd_config',
        'cd_application',
        'cd_data_source',
        'cd_role',
        'cd_language',
        'cd_ui_lang',
    ];

    /** 表规格：主键 / 业务唯一键 / 排除列 / 顺序 */
    public const SPECS = [
        'cd_config' => [
            'label'   => '系统配置',
            'pk'      => 'id',
            'natural' => ['name'],
            'exclude' => [],
            'order'   => 10,
        ],
        'cd_application' => [
            'label'   => '应用',
            'pk'      => 'app_id',
            'natural' => ['app_dir'],
            'exclude' => [],
            'order'   => 20,
        ],
        'cd_data_source' => [
            'label'   => '数据源',
            'pk'      => 'id',
            'natural' => ['code'],
            // 安全红线 1：口令只从 env 读；数据源注册表里的口令不随发布覆盖线上
            'exclude' => ['password'],
            'order'   => 30,
        ],
        'cd_role' => [
            'label'               => '角色',
            'pk'                  => 'role_id',
            'natural'             => ['app_id', 'name'],
            'natural_allow_empty' => ['app_id'],
            'exclude'             => [],
            'order'               => 40,
        ],
        'cd_language' => [
            'label'   => '语言字典',
            'pk'      => 'language_id',
            'natural' => ['language_ab'],
            'exclude' => [],
            'order'   => 50,
        ],
        'cd_ui_lang' => [
            'label'   => '界面词条',
            'pk'      => 'ui_lang_id',
            'natural' => ['lang', 'item'],
            'exclude' => [],
            'order'   => 60,
        ],
    ];

    /**
     * 计算配置数据差异
     *
     * @param array $source  逻辑表 => ['physical'=>..., 'columns'=>[...], 'rows'=>[...]]
     * @param array $target  同上
     * @param array $options `tables` string[]、`update` bool、`now` int
     * @return array 计划（counts / tables / statements / rollback / conflicts / ...）
     */
    public static function diff(array $source, array $target, array $options = []): array
    {
        $update = !empty($options['update']);
        $now    = (int) ($options['now'] ?? time());
        $tables = array_values(array_unique(array_map('strval', (array) ($options['tables'] ?? self::TABLES))));

        $result  = self::emptyResult();
        $inserts = [];
        $updates = [];

        foreach (self::SPECS as $logical => $spec) {
            if (!in_array($logical, $tables, true)) {
                continue;
            }

            $src = $source[$logical] ?? null;
            $tgt = $target[$logical] ?? null;

            if (!is_array($src) || (array) ($src['columns'] ?? []) === []) {
                if (is_array($tgt) && (array) ($tgt['columns'] ?? []) !== []) {
                    $result['warnings'][] = sprintf('%s：源库没有该表，跳过', $logical);
                }
                continue;
            }

            $srcCols = array_values(array_map('strval', (array) ($src['columns'] ?? [])));
            $tgtCols = array_values(array_map('strval', (array) ($tgt['columns'] ?? [])));
            $physical = (string) ($tgt['physical'] ?? $src['physical'] ?? $logical);

            if ($tgtCols === []) {
                // 干跑只报告；apply 由命令层看 table_missing 阻断，避免干跑被 <error> 误判成失败
                $result['table_missing'][] = ['table' => $logical, 'reason' => '目标库缺少该表（源库有）'];
                $result['counts']['table_missing']++;
                continue;
            }

            $common  = array_values(array_intersect($srcCols, $tgtCols));
            $exclude = array_values(array_intersect((array) ($spec['exclude'] ?? []), $common));
            $sync    = array_values(array_diff($common, $exclude));
            $pk      = self::detectPk($srcCols, $tgtCols, (string) ($spec['pk'] ?? ''));

            if ($pk === '' || !in_array($pk, $common, true)) {
                $result['table_missing'][] = ['table' => $logical, 'reason' => '两边没有可用的主键列'];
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
            if ($exclude !== []) {
                $result['excluded_columns'][$logical] = $exclude;
            }

            $srcRows = self::normalizeRows((array) ($src['rows'] ?? []), $pk);
            $tgtRows = self::normalizeRows((array) ($tgt['rows'] ?? []), $pk);
            $natural = self::naturalMap($tgtRows, $spec);

            $entry = [
                'table'       => $logical,
                'label'       => (string) ($spec['label'] ?? $logical),
                'physical'    => $physical,
                'pk'          => $pk,
                'inserts'     => 0,
                'updates'     => 0,
                'changed'     => 0,
                'skipped_sys' => 0,
                'target_only' => 0,
                'conflicts'   => 0,
                'changed_rows'=> [],
                'target_only_pk' => [],
            ];
            $matched = [];

            foreach ($srcRows as $srcPk => $row) {
                $srcPk = (string) $srcPk;

                $matchPk = self::matchTarget($row, $srcPk, $spec, $natural, $tgtRows, $result, $logical, $entry);
                $tgtRow  = $matchPk !== null ? ($tgtRows[$matchPk] ?? null) : null;
                if ($matchPk !== null) {
                    // 按业务键匹配到“另一个主键”的行也算已匹配，不能计入 target_only
                    $matched[$matchPk] = true;
                }

                $deletedAt = $tgtRow['delete_time'] ?? null;
                if ($tgtRow !== null && $deletedAt !== null && $deletedAt !== '' && (int) $deletedAt !== 0) {
                    $result['warnings'][] = sprintf('%s：目标记录 %s 已软删，跳过（不自动复活）', $logical, $matchPk);
                    continue;
                }

                // 目标没有（且没有业务键可匹配）→ 新增
                if ($tgtRow === null) {
                    $change = [
                        'kind'     => 'insert',
                        'table'    => $logical,
                        'physical' => $physical,
                        'pk'       => $srcPk,
                        'pk_col'   => $pk,
                        'columns'  => $sync,
                        'row'      => $row,
                        'sql'      => self::insertSql($physical, $sync, $row),
                        'rollback' => self::deleteSql($physical, $pk, $row[$pk] ?? $srcPk),
                    ];
                    $inserts[$logical][] = $change;
                    $entry['inserts']++;
                    $result['counts']['insert']++;
                    continue;
                }

                $fields = self::rowDiff($row, $tgtRow, $sync, $pk, $exclude);
                if ($fields === []) {
                    continue;
                }

                $entry['changed']++;
                $result['counts']['changed']++;
                $entry['changed_rows'][] = ['pk' => $matchPk, 'fields' => array_keys($fields)];

                if ((int) ($tgtRow['is_sys'] ?? 0) === 1) {
                    $entry['skipped_sys']++;
                    $result['counts']['skipped_sys']++;
                    $result['skipped_sys'][] = ['table' => $logical, 'pk' => $matchPk, 'fields' => array_keys($fields)];
                    continue;
                }

                if (!$update) {
                    continue;
                }

                // update_time 若存在则刷新；它不参与“是否有差异”的判定，避免每次都被时间戳推着更新
                if (in_array('update_time', $sync, true) && !array_key_exists('update_time', $fields)) {
                    $fields['update_time'] = ['old' => $tgtRow['update_time'] ?? null, 'new' => $now];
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
                    'pk'       => $matchPk,
                    'pk_col'   => $pk,
                    'fields'   => $fields,
                    'sql'      => 'UPDATE ' . SqlWriter::ident($physical)
                        . ' SET ' . implode(', ', $sets)
                        . ' WHERE ' . SqlWriter::ident($pk) . '=' . SqlWriter::value($tgtRow[$pk] ?? $matchPk)
                        . ' LIMIT 1',
                    'rollback' => 'UPDATE ' . SqlWriter::ident($physical)
                        . ' SET ' . implode(', ', $rollback)
                        . ' WHERE ' . SqlWriter::ident($pk) . '=' . SqlWriter::value($tgtRow[$pk] ?? $matchPk)
                        . ' LIMIT 1',
                ];
                $updates[$logical][] = $change;
                $entry['updates']++;
                $result['counts']['update']++;
            }

            foreach (array_keys($tgtRows) as $tgtPk) {
                if (!isset($srcRows[(string) $tgtPk]) && !isset($matched[(string) $tgtPk])) {
                    $entry['target_only']++;
                    $result['counts']['target_only']++;
                    if (count($entry['target_only_pk']) < 20) {
                        $entry['target_only_pk'][] = (string) $tgtPk;
                    }
                }
            }

            $result['tables'][] = $entry;
        }

        // 汇总：新增在前、变更在后；回滚逆序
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

        if ($result['conflicts'] !== []) {
            $result['blockers'][] = sprintf('配置数据匹配冲突：%d 处（同一业务键对应目标多条记录）', count($result['conflicts']));
        }

        return $result;
    }

    /**
     * 为目标行找匹配：优先业务唯一键，其次主键
     *
     * @return string|null 目标主键
     */
    private static function matchTarget(
        array $row,
        string $srcPk,
        array $spec,
        array $natural,
        array $tgtRows,
        array &$result,
        string $logical,
        array &$entry
    ): ?string {
        $key = self::naturalKey($row, $spec);
        $match = null;

        if ($key !== null && isset($natural[$key])) {
            if (count($natural[$key]) > 1) {
                $result['warnings'][] = sprintf(
                    '%s：业务键 %s 在目标库对应多条记录（%s），无法安全判定',
                    $logical,
                    $key,
                    implode(',', $natural[$key])
                );
                // 源主键也不存在 → 没有安全落点；强行 INSERT 会制造第三条同键配置
                if (!isset($tgtRows[$srcPk])) {
                    $result['conflicts'][] = [
                        'table'  => $logical,
                        'pk'     => $srcPk,
                        'target' => implode(',', $natural[$key]),
                        'reason' => '业务唯一键在目标库对应多条记录，且源主键不在其中；无法安全判定插入或更新',
                    ];
                    $result['counts']['conflicts']++;
                    $entry['conflicts']++;
                }
            } else {
                $match = (string) $natural[$key][0];
            }
        }

        $samePkExists = isset($tgtRows[$srcPk]);
        if ($match === null && $samePkExists) {
            $match = $srcPk;
        }

        // 业务键匹配到 A，但主键又匹配到 B：目标有两条同键记录，必须中止
        if ($match !== null && $match !== $srcPk && $samePkExists) {
            $result['conflicts'][] = [
                'table'  => $logical,
                'pk'     => $srcPk,
                'target' => $match,
                'reason' => '业务唯一键匹配到目标 A，但源主键在目标也有一条 B；继续会制造重复配置',
            ];
            $result['counts']['conflicts']++;
            $entry['conflicts']++;
        }

        return $match;
    }

    /** 从列清单推断主键（spec 声明优先；否则 id / *_id / 第一列） */
    private static function detectPk(array $srcCols, array $tgtCols, string $declared): string
    {
        if ($declared !== '' && in_array($declared, $srcCols, true) && in_array($declared, $tgtCols, true)) {
            return $declared;
        }
        foreach (['id', 'config_id'] as $candidate) {
            if (in_array($candidate, $srcCols, true) && in_array($candidate, $tgtCols, true)) {
                return $candidate;
            }
        }
        foreach ($srcCols as $col) {
            if (str_ends_with($col, '_id') && in_array($col, $tgtCols, true)) {
                return $col;
            }
        }

        return (string) ($srcCols[0] ?? '');
    }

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

    private static function naturalMap(array $rows, array $spec): array
    {
        $out = [];
        foreach ($rows as $pk => $row) {
            $key = self::naturalKey((array) $row, $spec);
            if ($key !== null) {
                $out[$key][] = (string) $pk;
            }
        }

        return $out;
    }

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
     * 行差异（排除主键 / 软删时间 / 创建时间 / is_sys / 排除列）
     *
     * `update_time` 不在比较范围：否则每次发布都因时间戳不同而“永远有差异”。
     *
     * @return array<string,array{old:mixed,new:mixed}>
     */
    private static function rowDiff(array $src, array $tgt, array $columns, string $pk, array $exclude): array
    {
        $ignore = array_fill_keys(array_merge(
            [$pk, 'delete_time', 'create_time', 'update_time', 'is_sys'],
            $exclude
        ), true);

        $out = [];
        foreach ($columns as $col) {
            if (isset($ignore[$col])) {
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

    private static function insertSql(string $table, array $columns, array $row): string
    {
        $cols = implode(',', array_map(static fn($c): string => SqlWriter::ident((string) $c), $columns));
        $vals = implode(',', array_map(static fn($c) => SqlWriter::value($row[$c] ?? null), $columns));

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

    public static function emptyResult(): array
    {
        return [
            'counts'           => [
                'insert'        => 0,
                'update'        => 0,
                'changed'       => 0,
                'skipped_sys'   => 0,
                'target_only'   => 0,
                'conflicts'     => 0,
                'table_missing' => 0,
                'statements'    => 0,
                'total'         => 0,
            ],
            'tables'           => [],
            'statements'       => [],
            'rollback'         => [],
            'conflicts'        => [],
            'skipped_sys'      => [],
            'target_only'      => [],
            'table_missing'    => [],
            'skipped_columns'  => [],
            'excluded_columns' => [],
            'warnings'         => [],
            'blockers'         => [],
        ];
    }
}
