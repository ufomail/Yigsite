<?php
/**
 * 页面形态契约（`view_template` → `page.shape`）—— 单一事实源（2026-10-21）
 *
 * ============================================================================
 * ## 为什么要有这份配置
 *
 * `cd_action.view_template` 在历史实现里承担**两种语义**：
 *   ① 生成期：admin/layadmin 按它选 HTML 骨架文件；
 *   ② 运行期：5/6（naive/shadcn）前端按它决定页面布局。
 *
 * 5/6 之前只把 view_template 二分类成 `list` / `form`（`UiSchemaBuilder::kindOf()`），
 * 于是 `tabform`（页签丢失）、`masterform`（子表整块不显示）、`board`（看板渲染成表单）
 * 全部**静默降级**。本文件把「view_template → 页面形态」收口成声明式映射：
 *
 *   view_template（动作配置）  →  page.shape（端中立语义）  →  各端布局组件
 *
 * ## 三条硬约定
 *
 * 1. **`page.shape` 是派生值**，不落库、不给用户手填；只由本文件 + `view_template` 推导。
 * 2. **未知 view_template 必须 fail-closed**：`SchemaService::pageShape()` 抛错并列出允许清单，
 *    **绝不**回落成 `form`（那正是本轮要消灭的静默降级）。
 * 3. `kind` 只保留给旧消费方做兼容：它由 shape 推导，`list`/`form` 二族之外新增 `none`
 *    （动作语义类、不产页面）。
 *
 * ## 映射口径（2026-10-21 按全库真实分布逐项核对）
 *
 * | view_template | page.shape | kind | 是否产页面 | 说明 |
 * |---|---|---|---|---|
 * | `index` / `recycle` | `table` | list | ✅ | 标准列表 / 回收站（列契约同源） |
 * | `select` / `select-aside` | `table-picker` | list | ✅ | 选择页（`select-aside` 是 layout 变体） |
 * | `card` | `card` | list | ✅ | 卡片栅格 |
 * | `board` | `board` | list | ✅ | 图表看板（**曾落 form 族，本轮修**） |
 * | `tablist` | `tabs-list` | list | ✅ | 页签过滤列表 |
 * | `print` | `table` | list | ✅ | 打印视图（行表；表格 HTML 运行期注入，2026-11-13） |
 * | `add` / `edit` / `form` | `form` | form | ✅ | 标准表单（真实库内 add/edit 动作多为 `form`） |
 * | `view` | `readonly` | form | ✅ | 只读详情 |
 * | `singleform` | `single` | form | ✅ | 单行紧凑表单 |
 * | `tabform` | `tabs-form` | form | ✅ | 页签表单 |
 * | `masterform` | `master-form` | form | ✅ | 主子表同表单 |
 * | `masterview` | `master-view` | form | ✅ | 主子表只读 |
 * | `confirm` | `confirm` | none | ❌ | 动作语义（确认弹窗），不是页面形态 |
 * | `import` / `batch_edit` | — | none | ❌ | 动作语义（向导/批量弹窗），不是页面形态 |
 *
 * ## 改这里要同步什么
 *
 *   ① 本文件（唯一事实源）；
 *   ② `app/sys/config/sysview.php` 5/6 段的声明（声明支持哪些形态）；
 *   ③ `tests/Unit/Builder/SchemaPageShapeTest.php`（表驱动守卫）；
 *   ④ `docs/schema-page-shape-plan.md` / `docs/multi-frontend-renderer-design.md` §0；
 *   ⑤ `web/{naive,shadcn}` 的 `shape → 布局组件` 注册表。
 *
 * @author guangtui
 */
return [
    /**
     * view_template → 页面形态
     *
     * 键一律小写；`page=false` 表示"动作语义类，不产独立页面"（生成期跳过 Schema）。
     * `kind` 为兼容旧消费方保留（`none` 不会被旧前端消费）。
     */
    'mapping' => [
        // ── 列表族（需要列契约）────────────────────────────────────────────
        'index'        => ['shape' => 'table',        'kind' => 'list', 'page' => true],
        'recycle'      => ['shape' => 'table',        'kind' => 'list', 'page' => true],
        'select'       => ['shape' => 'table-picker', 'kind' => 'list', 'page' => true],
        // select-aside 是 select 的布局变体（动作 config.layout），保留别名以兼容显式配置
        'select-aside' => ['shape' => 'table-picker', 'kind' => 'list', 'page' => true],
        'card'         => ['shape' => 'card',         'kind' => 'list', 'page' => true],
        'board'        => ['shape' => 'board',        'kind' => 'list', 'page' => true],
        'tablist'      => ['shape' => 'tabs-list',    'kind' => 'list', 'page' => true],
        // print：打印视图（IDE-20261113-11 S1，2026-11-13）——行表形态，页面由 PrintService 注入表格 HTML；
        // 归 list 族以复用列契约与分页语义（打印不翻页，由调用方传 ids）。
        'print'        => ['shape' => 'table',        'kind' => 'list', 'page' => true],

        // ── 表单族（需要字段契约）──────────────────────────────────────────
        // 真实库内 add/edit 动作多数写的是 `form`（sysaction 默认值），三个键都要认
        'add'          => ['shape' => 'form',         'kind' => 'form', 'page' => true],
        'edit'         => ['shape' => 'form',         'kind' => 'form', 'page' => true],
        'form'         => ['shape' => 'form',         'kind' => 'form', 'page' => true],
        'view'         => ['shape' => 'readonly',     'kind' => 'form', 'page' => true],
        'singleform'   => ['shape' => 'single',       'kind' => 'form', 'page' => true],
        'tabform'      => ['shape' => 'tabs-form',    'kind' => 'form', 'page' => true],
        'masterform'   => ['shape' => 'master-form',  'kind' => 'form', 'page' => true],
        'masterview'   => ['shape' => 'master-view',  'kind' => 'form', 'page' => true],

        // ── 动作语义类（不产独立页面；允许配置，生成期跳过 Schema）──────────
        'confirm'      => ['shape' => 'confirm',      'kind' => 'none', 'page' => false],
        'import'       => ['shape' => 'import',       'kind' => 'none', 'page' => false],
        'batch_edit'   => ['shape' => 'batch-edit',   'kind' => 'none', 'page' => false],
    ],

    /**
     * 页面形态登记表（端侧能力 + 人类名称）
     *
     * `supported` 是**端侧实现进度**的声明，供 Schema 导出与文档守卫核对；
     * 5/6 前端未实现的形态不能在这里写 true（否则又回到"声明支持、渲染不出"）。
     */
    'shapes' => [
        'table'        => ['kind' => 'list', 'label' => '表格',       'supported' => true],
        'table-picker' => ['kind' => 'list', 'label' => '选择表格',   'supported' => true],
        'card'         => ['kind' => 'list', 'label' => '卡片栅格',   'supported' => true],
        'board'        => ['kind' => 'list', 'label' => '图表看板',   'supported' => true],
        'tabs-list'    => ['kind' => 'list', 'label' => '页签列表',   'supported' => true],
        'form'         => ['kind' => 'form', 'label' => '标准表单',   'supported' => true],
        'readonly'     => ['kind' => 'form', 'label' => '只读详情',   'supported' => true],
        'single'       => ['kind' => 'form', 'label' => '单行表单',   'supported' => true],
        'tabs-form'    => ['kind' => 'form', 'label' => '页签表单',   'supported' => true],
        'master-form'  => ['kind' => 'form', 'label' => '主子表单',   'supported' => true],
        'master-view'  => ['kind' => 'form', 'label' => '主子只读',   'supported' => true],
        'confirm'      => ['kind' => 'none', 'label' => '确认（动作语义）', 'supported' => false],
        'import'       => ['kind' => 'none', 'label' => '导入向导（动作语义）', 'supported' => false],
        'batch-edit'   => ['kind' => 'none', 'label' => '批量修改（动作语义）', 'supported' => false],
    ],
];
