<?php
/**
 * 数据类型映射配置 — MySQL ↔ SQLite 数据类型转换
 *
 * 键：MySQL 数据类型名称（不含长度修饰）
 * 值：对应的 SQLite 数据类型（SQLite 使用类型亲和性：TEXT / INTEGER / REAL / BLOB / NUMERIC）
 *
 * 生成器 / DDL 同步服务通过此配置将 MySQL DDL 翻译为 SQLite DDL
 */
return [
    // ── 字符串类型 → TEXT ──
    'varchar'    => 'TEXT',
    'char'       => 'TEXT',
    'text'       => 'TEXT',
    'tinytext'   => 'TEXT',
    'mediumtext' => 'TEXT',
    'longtext'   => 'TEXT',

    // ── 整数类型 → INTEGER ──
    'int'        => 'INTEGER',
    'tinyint'    => 'INTEGER',
    'smallint'   => 'INTEGER',
    'mediumint'  => 'INTEGER',
    'bigint'     => 'INTEGER',

    // ── 小数/浮点类型 → REAL ──
    'decimal'    => 'REAL',
    'float'      => 'REAL',
    'double'     => 'REAL',
    'real'       => 'REAL',

    // ── 二进制 → BLOB ──
    'blob'       => 'BLOB',
    'tinyblob'   => 'BLOB',
    'mediumblob' => 'BLOB',
    'longblob'   => 'BLOB',

    // ── 日期/时间 → TEXT（SQLite 无原生日期类型，统一存文本） ──
    'date'       => 'TEXT',
    'datetime'   => 'TEXT',
    'timestamp'  => 'TEXT',
    'time'       => 'TEXT',
    'year'       => 'TEXT',
];