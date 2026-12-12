<?php
/**
 * 视图模板配置 — 定义各应用类型支持的视图模板列表
 *
 * 结构:
 *   app_type => [view_template1, view_template2, ...]
 *
 * 值对应 sysaction.php 中各动作的 view_template，也对应
 * app/sys/template/gen/{app_type}/view/skeleton/ 下的骨架模板文件名。
 *
 * ⚠ 段键即 app_type；`sysapp.php` 的 `view_segment` 指向本文件的段键（null = 不声明）。
 * 2026-09-16 补 `3 =>` 段（layadmin）：原先 app_type=3 未声明（sysapp 写 null），
 * 而 layadmin 当时已有 8 个骨架（index/form/view/singleform/tabform/tablist/select/select-aside），
 * 属"配置与事实不符"；补上后 `SchemaService::buildViewTemplate()` 导出的枚举才完整
 * （2026-09-21 实测两段各 12 个 `.php`：上述 8 个之外另含 masterform/masterview/board/card；
 * `select-aside` 是 `select` 的**布局变体**（动作 config.layout 驱动），不是独立 view_template，故不入本表）
 * （骨架的**运行时选择**走 `template/gen/{key}/view/skeleton/`，与本文件无消费关系，见 sysapp.php 注释）。
 */
return [
    // 后台管理（admin=1 / layadmin=3 骨架集合相同：两套外壳的骨架文件名一一对应）
    // singleform：单表单行骨架（skeleton/singleform.php），字段控件平铺无 label 行，
    // 供批量修改/单字段快速编辑等紧凑表单使用（动作配置 view_template=singleform 时生效）
    // tabform：分 Tab 表单骨架（skeleton/tabform.php），按 cd_field.tab_menu_name 分
    // layui-tab 面板，未分组字段归入「基本信息」默认面板（动作配置 view_template=tabform 时生效）
    // tablist：分 Tab 列表骨架（skeleton/tablist.php），顶部按某字段值分页签过滤列表，
    // 规则存动作 cd_action.config（tab_field/tab_options，见 action-system-design.md §12.6，
    // 动作配置 view_template=tablist 时生效）
    // masterform：主子表单骨架（skeleton/masterform.php），主表字段控件 + 子表网格区
    // 共处一表单，保存走单事务对账落库（见 master-detail-form-design.md；add/edit 动作
    // 配置 view_template=masterform 时生效）。masterview = masterform 的只读查看场景。
    // board：图表看板页骨架（skeleton/board.php，2026-09-20 新增），菜单首页动作配置
    // view_template=board 时生效：筛选栏 + 卡片区（数据来自本菜单 type26 图表数据动作），
    // 布局由 type54「图表看板」字段的 config 声明（见 docs/field-type-usage-examples.md §4-F）。
    // card：卡片视图骨架（skeleton/card.php，卡片视图批次新增），列表动作（type=1/13）配置
    // view_template=card 时生效：搜索栏 + 工具栏 + 卡片栅格（产品展示/图片展示场景）；
    // 卡片槽位（封面/标题/角标/摘要/正文键值行）由**字段类型 + 列表列顺序**在生成期推导，
    // 见 docs/action-system-design.md §12.8 与 ViewCardTrait。
    // select：选择页骨架（skeleton/select.php，另有布局变体 select-aside.php 由动作 config.layout 驱动），
    // 供「选择器」动作（type=1 且 view_template=select）作为跨菜单选值的页面复用。
    // ⚠ 2026-11-17 补：该骨架在 admin / layadmin 两段**一直存在**（`view/skeleton/select.php`），
    // 但两段都漏声明 ⇒ `verify-module` L4 判「view_template 既未在 sysview 声明、也无同名骨架」，
    // 而动作配置页的下拉也选不到它。属"配置与事实不符"，不是放宽校验：
    // 骨架存在、生成可用（书店管理 `Store.Location` 的「选择器」动作实测可用）。
    1 => ['index', 'add', 'edit', 'view', 'select', 'import', 'batch_edit', 'recycle', 'singleform', 'tabform', 'tablist', 'masterform', 'masterview', 'board', 'card', 'confirm', 'print'],
    3 => ['index', 'add', 'edit', 'view', 'select', 'import', 'batch_edit', 'recycle', 'singleform', 'tabform', 'tablist', 'masterform', 'masterview', 'board', 'card', 'confirm', 'print'],

    /**
     * ============================================================================
     * app_type 5 / 6：Schema 驱动的 SPA 后台（2026-10-13 新增）
     * ============================================================================
     *
     * ⚠ **本段目前只声明"前端有能力渲染的视图形态"，而不是"生成器会产出的骨架"**
     *
     * 为什么要说清这一点：`view_template` 这个字段在本项目里承担**两个不同角色** ——
     *   ① **生成期**：`ViewGenerator` 按 `template/gen/{key}/view/skeleton/{view_template}.php`
     *      找 HTML 骨架文件（**与文件无关地读本配置**，见下）。
     *   ② **运行期**：前端按 `view_template` 决定用哪种布局渲染。
     * 5/6 的前端是 SPA，**① 的 HTML 骨架不存在也不需要**（视图产出的是 Schema JSON），
     * 但 ② 仍然成立 —— 前端确实要按 view_template 切换"列表 / 表单 / 卡片 / 看板"等形态。
     *
     * ⇒ 故本段列入的是 **SPA 渲染器当前支持渲染的形态**，**不是** admin 那 15 个 HTML 骨架的等价物：
     *   · `index` / `recycle`        列表页（表格；回收站列契约同源）
     *   · `select`                   选择页（table-picker）
     *   · `card`                     卡片栅格
     *   · `board`                    图表看板
     *   · `tablist`                  页签过滤列表
     *   · `add`/`edit`/`form`        表单页（实际库内多为 `form`，三个键都认）
     *   · `view`                     只读详情
     *   · `singleform`               单行紧凑表单
     *   · `tabform`                  页签表单
     *   · `masterform`/`masterview`  主子表表单 / 主子表只读
     *
     * **不列入** `confirm` / `import` / `batch_edit`：它们是**动作语义**（确认弹窗/向导/批量弹窗），
     * 不产独立页面（见 `sysshape.php` 的 `page=false`）；
     * **不列入** `select-aside`：它是 `select` + `config.layout=aside` 的布局变体，不是独立 view_template。
     *
     * ⚠ 本段声明必须与 `app/sys/config/sysshape.php` 的映射、`web/{naive,shadcn}` 的
     *   `shape → 布局组件`注册表三方一致；声明了渲染不出的形态，比少声明危害大得多。
     */
    5 => ['index', 'recycle', 'form', 'add', 'edit', 'view', 'singleform', 'tabform', 'masterform', 'masterview', 'board', 'card', 'select', 'tablist'],
    // ⚠ 段 6 已于 2026-11-02 删除：shadcn（原 app_type=6）并入 5，前端栈改由
    //   cd_application.config.frontend_key 决定；编号 6 永久空缺、不得复用（sysapp.php 同口径）
];