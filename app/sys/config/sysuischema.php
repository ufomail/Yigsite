<?php
/**
 * headless 段（app_type=5）· 字段类型 → 界面组件映射表（单一事实源）
 *
 * ============================================================================
 * ## 为什么单独一份配置
 *
 * 现有四段的"字段长什么样"是**散在模板里**的：admin 靠 `template/gen/admin/view/field/*.php`
 * 渲染 HTML，layadmin 靠自己那套 field 模板 —— 都是"生成什么 HTML"。
 * headless 段不生成 HTML，只生成**组件声明**（`component` + `value_type` + `props`），
 * 所以它需要一份**与渲染无关**的映射：本文件。
 *
 * ## 与 sysfield.php 的分工
 *
 * | 配置 | 回答什么问题 |
 * |---|---|
 * | `sysfield.php` | 这个类型**在后台界面里长什么样**（form_tpl / search_tpl / list_tpl 模板名、datatype） |
 * | **本文件** | 这个类型**对应哪个前端组件**（component 名 / 值类型 / 固定 props） |
 *
 * 两者**不重复**：sysfield 管"服务端怎么渲染"，本文件管"客户端用什么组件"。
 *
 * ## fail-closed（硬约束）
 *
 * `UiSchema` 生成期查本表，**未命中即抛 RuntimeException**，绝不降级成 `input`。
 * 静默降级会让"富文本变成单行输入框"这类问题一直跑到用户面前才被发现。
 * 判据：`tests/Unit/Builder/HeadlessFieldTypeCoverageTest.php`
 * —— 它拿 `php gtsys schema field_type --json` 的 **47 个 id** 逐个比对本表。
 * （2026-10-21 补 56 扫码输入 / 57 跨表号码搜索：此前只覆盖 45，两个新类型会让
 *  5/6 的 Schema 生成直接 fail-closed；57 是 `is_field=false` 的搜索虚拟列 → `__virtual__`。）
 *
 * ## `component` 取值约定
 *
 * · 普通取值组件：`input` / `input-number` / `textarea` / `select` / `radio-group` / …
 * · **`__virtual__`**：该类型**不进表单**（虚拟列 / 纯展示列 / 自动列），前端**跳过渲染**。
 *   它与"未映射（fail-closed 抛错）"是两回事：前者是设计意图，后者是配置缺口。
 * · `value_type`：`string|int|float|bool|array|json|file|datetime|null`
 *   —— 前端据此做类型转换（如 `array` 需把逗号串 ↔ 数组互转，`json` 需 stringify）。
 *
 * @see docs/headless-ui-schema-contract.md §5
 * @author guangtui
 */
return [

    // ── 基础录入族（1~17）────────────────────────────────────────────────
    1  => ['component' => 'input',          'value_type' => 'string', 'label' => '文本框'],
    2  => ['component' => 'input-number',   'value_type' => 'int',    'label' => '整数',   'extra' => ['precision' => 0]],
    3  => ['component' => 'input-number',   'value_type' => 'float',  'label' => '小数',   'extra' => ['precision' => 2]],
    4  => ['component' => 'textarea',       'value_type' => 'string', 'label' => '文本域', 'extra' => ['rows' => 3]],
    5  => ['component' => 'select',         'value_type' => 'string', 'label' => '下拉框'],
    6  => ['component' => 'radio-group',    'value_type' => 'int',    'label' => '单选框'],
    7  => ['component' => 'checkbox-group', 'value_type' => 'array',  'label' => '多选框', 'extra' => ['separator' => ',']],
    8  => ['component' => 'switch',         'value_type' => 'bool',   'label' => '开关按钮', 'extra' => ['activeValue' => 1, 'inactiveValue' => 0]],
    9  => ['component' => 'date-picker',    'value_type' => 'datetime', 'label' => '日期框'],
    10 => ['component' => 'upload-image',   'value_type' => 'file',   'label' => '单图上传', 'extra' => ['accept' => 'image/*', 'multiple' => false]],
    11 => ['component' => 'input-password', 'value_type' => 'string', 'label' => '密码框', 'extra' => ['autocomplete' => 'new-password']],
    12 => ['component' => 'color-picker',   'value_type' => 'string', 'label' => '颜色选择器'],
    13 => ['component' => 'upload-image',   'value_type' => 'array',  'label' => '多图上传', 'extra' => ['accept' => 'image/*', 'multiple' => true]],
    14 => ['component' => 'upload-file',    'value_type' => 'file',   'label' => '单文件上传', 'extra' => ['multiple' => false]],
    15 => ['component' => 'upload-file',    'value_type' => 'array',  'label' => '多文件上传', 'extra' => ['multiple' => true]],
    16 => ['component' => 'popup-picker',   'value_type' => 'string', 'label' => '选择录入(值)', 'extra' => ['returnKey' => 'value']],
    17 => ['component' => 'popup-picker',   'value_type' => 'string', 'label' => '选择录入(键)', 'extra' => ['returnKey' => 'key']],

    // ── 展示/结构族（50~53）──────────────────────────────────────────────
    50 => ['component' => 'iframe',         'value_type' => 'string', 'label' => 'iframe嵌入', 'extra' => ['height' => 400]],
    51 => ['component' => 'hidden',         'value_type' => 'string', 'label' => '隐藏域(视图)'],
    52 => ['component' => 'divider',        'value_type' => null,     'label' => '分割线'],
    53 => ['component' => 'static-text',    'value_type' => null,     'label' => '纯文本'],

    // ── 自动值族（18~24）—— 只读展示 ─────────────────────────────────────
    18 => ['component' => 'datetime-display', 'value_type' => 'datetime', 'label' => '创建时间(自动)'],
    19 => ['component' => 'datetime-display', 'value_type' => 'datetime', 'label' => '修改时间(自动)'],
    20 => ['component' => 'datetime-display', 'value_type' => 'datetime', 'label' => '删除时间(软删除)'],
    21 => ['component' => 'input-number',     'value_type' => 'int',      'label' => '排序', 'extra' => ['precision' => 0, 'sortable' => true]],
    22 => ['component' => 'input',            'value_type' => 'string',   'label' => 'ulid', 'extra' => ['length' => 26]],
    23 => ['component' => 'input',            'value_type' => 'string',   'label' => 'IP(自动)'],
    24 => ['component' => 'input-number',     'value_type' => 'int',      'label' => '用户ID(自动)'],

    // ── 复合录入族（25~35）──────────────────────────────────────────────
    25 => ['component' => 'combo-input',    'value_type' => 'string', 'label' => '下拉快输', 'extra' => ['allowCustom' => true]],
    26 => ['component' => 'combo-textarea', 'value_type' => 'string', 'label' => '下拉快输（文本域）', 'extra' => ['allowCustom' => true, 'rows' => 3]],
    27 => ['component' => 'rich-text',      'value_type' => 'string', 'label' => '富文本编辑器', 'extra' => ['toolbar' => 'full']],
    28 => ['component' => 'markdown',       'value_type' => 'string', 'label' => 'Markdown编辑器', 'extra' => ['preview' => true]],
    29 => ['component' => 'select-search',  'value_type' => 'string', 'label' => '下拉(带搜索)', 'extra' => ['filterable' => true]],
    30 => ['component' => 'select-search',  'value_type' => 'array',  'label' => '下拉(多选·带搜索)', 'extra' => ['filterable' => true, 'multiple' => true, 'separator' => ',']],
    31 => ['component' => 'tag-input',      'value_type' => 'array',  'label' => '标签输入', 'extra' => ['separator' => ',']],
    32 => ['component' => 'input',          'value_type' => 'string', 'label' => '订单号(自动)'],
    33 => ['component' => 'input',          'value_type' => 'string', 'label' => '随机数(自动)'],
    34 => ['component' => 'input',          'value_type' => 'string', 'label' => 'session值(自动)'],
    35 => ['component' => 'json-editor',    'value_type' => 'json',   'label' => 'JSON编辑器', 'extra' => ['rows' => 6, 'validate' => true]],

    // ── 虚拟列族（36/37/55）—— **不进表单**，但**也不是未映射** ───────────
    // 36/37：只出现在列表（列由 buildColumnsJson 产出）与搜索区；55：form_tpl 恒 hidden
    36 => ['component' => '__virtual__', 'value_type' => null, 'label' => '关键字',   'note' => '虚拟列：仅搜索区出现，列表列由列契约产出'],
    37 => ['component' => '__virtual__', 'value_type' => null, 'label' => '关联列',   'note' => '虚拟列：列表列由列契约产出，表单不出'],
    55 => ['component' => '__virtual__', 'value_type' => null, 'label' => 'pkid(自增)', 'note' => '虚拟列：form_tpl=hidden，不进表单'],

    // ── 特殊结构族（38/39/54/56/57）─────────────────────────────────────
    38 => ['component' => 'subgrid',     'value_type' => 'array', 'label' => '子表网格', 'extra' => ['relation' => 'master-detail']],
    39 => ['component' => 'api-value',   'value_type' => 'string', 'label' => '接口取值', 'extra' => ['readonly' => true]],
    54 => ['component' => 'chart-board', 'value_type' => null,    'label' => '图表看板'],
    // 56 扫码输入（2026-10-19 新增）：前台是文本框 + 扫码枪回车录入，无独立组件库；
    // `scan=true` 让前端可显示"扫码"提示，但不改变取值契约（string）。
    56 => ['component' => 'input',       'value_type' => 'string', 'label' => '扫码输入', 'extra' => ['scan' => true]],
    // 57 跨表号码搜索（2026-10-20 新增）：`is_field=false` 的**搜索虚拟列**，不进表单；
    // 与 36/37/55 同族用 `__virtual__`（不能用空/未映射，否则整个 Schema fail-closed）。
    57 => ['component' => '__virtual__', 'value_type' => null,    'label' => '跨表号码搜索', 'note' => '虚拟列：仅搜索区出现（EXISTS 半连接）'],

    // ── 反例说明（2026-10-12）─────────────────────────────────────────────
    // 本反例**不走"新增字段类型"链路**：`php gtsys field add --type=56` 会被元数据层直接挡住
    // （实测报「控件类型 56 不在 sysfield 注册集内（字段会因取不到类型配置而静默不渲染）」）——
    // 那说明"未注册类型"在**配元数据**这一步就有闸门，根本到不了前端。
    // 真正能到前端的情形是：类型已注册、映射表也有，但**渲染器没实现那个组件** ——
    // 故本反例用「把类型 12 临时映射到未实现的 `rating`」来表达（改动见本文件 12 号条目）。
];
