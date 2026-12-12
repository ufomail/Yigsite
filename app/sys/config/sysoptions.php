<?php
/**
 * 业务可复用选项组配置（type20 options source=config 的数据载体，2026-09-08）
 *
 * 定位：与字段类型无关、可跨菜单/跨表单复用的"纯展示字典"（静态选项）。
 * 消费：type20「选项数据源」动作 config = {"source":"config","config_key":"<组键>"}，
 *       控制器生成后运行时经 configOptions('<组键>') + renderOptionsFromConfig() 归一为
 *       [{id,name},…] 供下拉 url 数据源消费（不查库）。
 *
 * 组值支持两种形态（renderOptionsFromConfig 均归一为 {id,name} 两列）：
 *   1. 关联数组：'显示名' => 提交值            —— 如 '启用' => 1
 *   2. 列表数组：['id'=>…, 'name'=>…] 行数组    —— 显式指定值/文本
 *
 * 注意：本文件为常量定义（同 sysfield/sysaction 哲学），UTF-8 无 BOM；
 * 新增/修改选项直接编辑本文件即可，无需重建任何表。
 */
return [
    // 示例：区域分组（如跨表"所属大区"下拉引用：{"source":"config","config_key":"options_region"}）
    'options_region' => [
        '华东' => 1,
        '华南' => 2,
        '华北' => 3,
        '西南' => 4,
        '其他' => 0,
    ],
];
