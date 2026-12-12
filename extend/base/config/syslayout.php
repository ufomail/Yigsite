<?php
/**
 * 骨架（layout）能力表（2026-12-01）
 * ============================================================================
 * 回答一个问题：**这个骨架会渲染哪几个区域**。
 *
 * 为什么需要显式声明：区域由 `view/layout/{key}.html` 里的 `$region_*` 占位符决定，
 * 后台没法在运行期解析模板得出（模板是编译/缓存对象，且不该被业务层读）。
 * 于是这里维护一份静态表，供「区块排序」面板判断"哪些区域该显示"。
 *
 * ⚠ 改骨架模板时必须同步改这里（守卫 `SiteLayoutRegionTest` 校验两边一致）。
 *
 * 键 = `layout_key`（`view/layout/{key}.html` 的文件名），值：
 *   regions  该骨架渲染的区域能力（`aside` 表示"侧栏能力"，对应前台的 aside-left + aside-right）
 *   label    面板上的可读名
 *   note     面板上的补充说明（可选）
 *
 * @author guangtui
 */

return [
    'default' => [
        'regions' => ['header', 'main', 'aside', 'footer'],
        'label'   => '默认（页头 + 主区 + 侧栏 + 页脚）',
    ],
    'fullpage' => [
        'regions' => ['header', 'main', 'aside', 'footer'],
        'label'   => '大屏滚动（页头 + 主区 + 侧栏 + 页脚）',
    ],
    'full-width' => [
        'regions' => ['header', 'main', 'footer'],
        'label'   => '通栏（页头 + 主区 + 页脚）',
        'note'    => '该骨架**不渲染侧栏**：左栏/右栏的区块会保留但不显示。',
    ],
    'landing' => [
        'regions' => ['main'],
        'label'   => '落地页（只有主区）',
        'note'    => '该骨架**只渲染主区**：页头/页脚/侧栏的区块会保留但不显示。',
    ],
    'magazine' => [
        'regions' => ['header', 'main', 'aside', 'footer'],
        'label'   => '杂志（页头 + 主区 + 侧栏 + 页脚）',
    ],
    'showcase' => [
        'regions' => ['header', 'main', 'aside', 'footer'],
        'label'   => '橱窗（页头 + 主区 + 侧栏 + 页脚）',
    ],
    'split' => [
        'regions' => ['header', 'main', 'aside', 'footer'],
        'label'   => '分栏（左侧导航 + 主区 + 页脚）',
    ],
];
