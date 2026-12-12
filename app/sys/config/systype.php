<?php
/**
 * 数据类型 → cd_field 字段记录转换配置
 *
 * 用于从 cd_fieldset 自动创建 cd_field 记录时（MenuService::quickCreate / supplement），
 * 根据物理列的数据类型推断业务字段的控件类型、验证规则、默认长度等。
 *
 * 键：SQL 数据类型名（与 cd_fieldset.datatype 一致）
 * 值：
 *   type        cd_field.type 控件类型 ID（引用 sysfield.php）
 *   length      默认长度（建议值，空=由物理列决定）
 *   not_empty   是否默认必填（true/false）
 */
return [
    // ── 整数类型 → 整数控件 ──
    'int' => [
        'type'      => 2,
        'length'    => 11,
        'not_empty' => true,
    ],
    'tinyint' => [
        'type'      => 2,
        'length'    => 4,
        'not_empty' => false,
    ],
    'smallint' => [
        'type'      => 2,
        'length'    => 6,
        'not_empty' => false,
    ],
    'mediumint' => [
        'type'      => 2,
        'length'    => 9,
        'not_empty' => false,
    ],
    'bigint' => [
        'type'      => 2,
        'length'    => 20,
        'not_empty' => false,
    ],

    // ── 字符串类型 → 文本框 ──
    'varchar' => [
        'type'      => 1,
        'length'    => 255,
        'not_empty' => false,
    ],
    'char' => [
        'type'      => 1,
        'length'    => 32,
        'not_empty' => false,
    ],

    // ── 文本类型 → 文本域 ──
    'text' => [
        'type'      => 4,
        'length'    => '',
        'not_empty' => false,
    ],
    'mediumtext' => [
        'type'      => 4,
        'length'    => '',
        'not_empty' => false,
    ],
    'longtext' => [
        'type'      => 4,
        'length'    => '',
        'not_empty' => false,
    ],

    // ── 小数/浮点 → 小数控件 ──
    'decimal' => [
        'type'      => 3,
        'length'    => '10,2',
        'not_empty' => false,
    ],
    'float' => [
        'type'      => 3,
        'length'    => '',
        'not_empty' => false,
    ],
    'double' => [
        'type'      => 3,
        'length'    => '',
        'not_empty' => false,
    ],

    // ── 日期/时间 → 日期框 ──
    'datetime' => [
        'type'      => 9,
        'length'    => '',
        'not_empty' => false,
        'params'    => ['type' => 'datetime'],
    ],
    'date' => [
        'type'      => 9,
        'length'    => '',
        'not_empty' => false,
        'params'    => ['type' => 'date'],
    ],
    'time' => [
        'type'      => 9,
        'length'    => '',
        'not_empty' => false,
        'params'    => ['type' => 'time'],
    ],
    'year' => [
        'type'      => 1,
        'length'    => 4,
        'not_empty' => false,
    ],
];
