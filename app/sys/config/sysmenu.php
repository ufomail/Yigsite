<?php
// 系统菜单模块配置

return [
    'default_actions' => [
        // admin 应用 — type 编号与 sysaction.admin.* 保持一致
        // 本段是"新建菜单(fastfrom)/菜单补缺(fast --actions)"默认动作的唯一来源，
        // 增删项即增减默认动作集（2026-09-08 精简为 8 项：移除 view/export/import/batchUpdate）。
        // 生命周期：index → add/update/delete(软删)/updateField → recycle → restore/forceDelete
        // delete=type12(软删除), forceDelete=type14(彻底删除), 与数据层 Service 方法名一致
        1 => [
            // 默认展示配置（row_check/pagesize/view_template）与 menu_id=1/2 显式化结果一致：
            // index 支持多选+分页20+index 视图；add 无需选行；update/updateField 单选；
            // delete/recycle/restore/forceDelete 多选(2)
            // 回收站是**全局视图**（列出全部软删行），按 §2.9「全局/批量操作放工具栏」⇒ 只声明 type=13，
            // 按钮位交给 t13 蓝图（toolbar_button=1）；**勿再写 toolbar_button=0**——
            // 历史写法只关了工具栏、却没声明 row_button=1，导致 51 个菜单的回收站入口两处都不显示（2026-10-09 修正）
            ['name' => '列表',      'action_name' => 'index',       'type' => 1,  'parent_action' => null,    'is_view' => 1, 'sortid' => 10, 'icon' => 'fa fa-list',      'row_check' => 2, 'pagesize' => 20, 'view_template' => 'index'],
            ['name' => '添加',      'action_name' => 'add',         'type' => 2,  'parent_action' => 'index', 'sortid' => 20, 'icon' => 'fa fa-plus',      'row_check' => 0],
            ['name' => '修改',      'action_name' => 'update',      'type' => 3,  'parent_action' => 'index', 'sortid' => 30, 'icon' => 'fa fa-pencil',    'row_check' => 1],
            ['name' => '删除',      'action_name' => 'delete',      'type' => 12, 'parent_action' => 'index', 'sortid' => 50, 'icon' => 'fa fa-trash-o', 'row_check' => 2],
            ['name' => '字段操作',   'action_name' => 'updateField', 'type' => 11, 'parent_action' => 'index', 'sortid' => 60, 'icon' => 'fa fa-toggle',  'row_check' => 1],
            ['name' => '回收站',    'action_name' => 'recycle',     'type' => 13, 'parent_action' => 'index', 'sortid' => 70, 'icon' => 'fa fa-recycle', 'row_check' => 2],
            ['name' => '还原',      'action_name' => 'restore',     'type' => 15, 'parent_action' => 'recycle', 'sortid' => 80, 'icon' => 'fa fa-undo',    'row_check' => 2],
            ['name' => '彻底删除',   'action_name' => 'forceDelete', 'type' => 14, 'parent_action' => 'recycle', 'sortid' => 90, 'icon' => 'fa fa-trash',  'row_check' => 2],
        ],
        // api 应用 — 无视图，JSON 响应
        2 => [
            ['name' => '列表',   'action_name' => 'index',       'type' => 1,  'parent_action' => null,      'api_auth' => 1, 'sortid' => 10],
            ['name' => '添加',   'action_name' => 'add',         'type' => 2,  'parent_action' => 'index',   'api_auth' => 1, 'sortid' => 20],
            ['name' => '修改',   'action_name' => 'update',      'type' => 3,  'parent_action' => 'index',   'api_auth' => 1, 'sortid' => 30],
            ['name' => '详情',   'action_name' => 'view',        'type' => 5,  'parent_action' => 'index',   'api_auth' => 1, 'sortid' => 40],
            ['name' => '删除',   'action_name' => 'delete',      'type' => 12, 'parent_action' => 'index',   'api_auth' => 1, 'sortid' => 50],
            ['name' => '还原',   'action_name' => 'restore',     'type' => 15, 'parent_action' => 'index',   'api_auth' => 1, 'sortid' => 60],
            ['name' => '彻底删除', 'action_name' => 'forceDelete', 'type' => 14, 'parent_action' => 'index', 'api_auth' => 1, 'sortid' => 70],
        ],
        // cli 应用 — 对应 CLI 命令模板的 switch 分支
        4 => [
            ['name' => '列表',   'action_name' => 'list',        'type' => 1,  'parent_action' => null, 'sortid' => 10],
            ['name' => '查看',   'action_name' => 'show',        'type' => 5,  'parent_action' => 'list', 'sortid' => 20],
            ['name' => '添加',   'action_name' => 'add',         'type' => 2,  'parent_action' => 'list', 'sortid' => 30],
            ['name' => '修改',   'action_name' => 'edit',        'type' => 3,  'parent_action' => 'list', 'sortid' => 40],
            ['name' => '删除',   'action_name' => 'delete',      'type' => 12, 'parent_action' => 'list', 'sortid' => 50],
            ['name' => '回收站', 'action_name' => 'recycle',     'type' => 13, 'parent_action' => 'list', 'sortid' => 60],
            ['name' => '还原',   'action_name' => 'restore',     'type' => 15, 'parent_action' => 'list', 'sortid' => 70],
            ['name' => '移除',   'action_name' => 'remove',      'type' => 4,  'parent_action' => 'list', 'sortid' => 80],
            ['name' => '清理',   'action_name' => 'purge',       'type' => 14, 'parent_action' => 'list', 'sortid' => 90],
        ],
        // 站点前台（骨架型）：**无默认动作集**。
        // 必须显式给空数组 —— 缺键会命中 `$allTemplates[$appType] ?? $allTemplates[1]`，
        // 静默按 admin 建 26 条默认动作。
        7 => [],
    ],
];