<?php
/**
 * 页面组合：区块与布局注册表（单一事实源，2026-10-23）
 *
 * 三条硬约定：
 *   1. 这里只声明**端中立语义**（不出现任何前端组件名/样式）；
 *   2. 未登记的类型在保存期与生成期一律 fail-closed；
 *   3. 新增类型必须同步：本文件 → Schema 导出 → 两端 BlockMap/LayoutMap → 守卫测试。
 *
 * @author guangtui
 */
return [
    'block_types' => [
        'action-view' => [
            'label'    => '动作视图',
            'required' => ['ref.action_name'],
            'supported' => true,
            'note'     => '引用同应用某动作的 Schema；Phase 1 仅列表族（表单族显式报错）',
        ],
        'metric' => [
            'label'    => '统计指标',
            'required' => ['sql_id', 'aggregate'],
            'supported' => true,
            'note'     => '全量聚合（count/sum/avg/max/min），运行期不支持筛选参数',
        ],
        'chart' => [
            'label'    => '图表',
            'required' => ['ref.action_name'],
            'supported' => true,
            'note'     => '引用 type=26 图表数据动作；前端直接请求该动作数据地址',
        ],
        'text' => [
            'label'    => '说明文本',
            'required' => ['content'],
            'supported' => true,
            'note'     => '纯文本渲染（不解析 HTML）',
        ],
        'iframe' => [
            'label'    => '内嵌页',
            'required' => ['src'],
            'supported' => true,
            'note'     => '仅站内相对路径（以 / 开头，禁 javascript:/data:）',
        ],
    ],
    'layout_types' => [
        'stack'    => ['label' => '顺序', 'supported' => true],
        'grid'     => ['label' => '栅格', 'supported' => true, 'props' => ['cols' => [1, 2, 3, 4]]],
        'tabs'     => ['label' => '页签', 'supported' => true, 'children_title_required' => true],
        'collapse' => ['label' => '折叠', 'supported' => true, 'children_title_required' => true],
    ],
];
