<?php
/**
 * 应用类型配置（app_type 单一事实源，2026-09-15 新增）
 *
 * 背景：app_type 的取值与"落到哪个模板目录/哪一段配置"的映射，历史上散落在
 * Application.php 的三元表达式、ControllerGenerator/ViewGenerator 的私有 $appTypeMap、
 * 以及 sysaction/sysmenu/sysview 三个配置的段键里，agent 与人都只能靠猜。
 * 本文件把这些事实收口成一处，供 `php gtsys schema` 导出（并由
 * tests/Unit/Service/SchemaServiceTest.php 反向校验与真实配置文件一致）。
 *
 * 字段说明：
 *   key             生成模板目录名（= app/sys/template/gen/{key}/）
 *   label           人类可读名称
 *   action_segment  sysaction.php 的段键（动作类型语义，各段独立）
 *   menu_segment    sysmenu.default_actions 的段键（新建菜单默认动作集）
 *                   ⚠ app_type=3 自身没有该段，取 1——与
 *                   MenuService::createDefaultActions() 的 `?? $allTemplates[1]` 兜底同源
 *   view_segment    sysview.php 的段键；null = 该文件未声明此应用类型
 *                   ⚠ 视图骨架的实际选择走 key（template/gen/{key}/view/skeleton/），
 *                   与 sysview.php 无关（该配置当前无消费方，见 schema 输出 note）
 *   column_runtime_keys
 *                   列表列契约（ViewGenerator::buildColumnsJson 产出的 `data-columns` JSON）
 *                   是否保留**运行期适配键**：`valueMap`（运行时值翻译数据源）、`inlineEdit`
 *                   （行内编辑三条件齐备）、`titleKey`（列标题界面词条键）。
 *                   true  = 该应用类型的列表由"运行期列契约适配器"消费（如 layui 适配器
 *                           public/layadmin/gtsys-layui-columns.js 读这三个键翻译 cols）；
 *                   false = Bootstrap Table 直接吃契约（键在生成期被剔除，产物逐字节不变）。
 *                   ⚠ 2026-09-18 路线 B 第二批：本字段替掉了 ViewGenerator 里的
 *                   `$appTypeDir === 'layadmin'` 字面判断——新增"运行期适配器型"应用类型
 *                   只需在此声明 true，生成器零改动。
 *   ui_lang         该应用类型是否**消费界面词条**（`cd_ui_lang`，键形如 `menu_{id}_title` /
 *                   `field_{id}_name` / `action_{id}_name`）。
 *                   true  = 生成期输出 `ui_lang(键, 原文)` 词条表达式，标题/字段标签/按钮名随
 *                           当前语言切换（2026-09-19 口径：仅 layadmin 段）；
 *                   false = 界面**恒中文**：标题/标签/按钮名直出纯文本（生成期先过
 *                           `ViewGenerator::templateSafeText()` 实体化），侧边栏直读 `cd_menu.title`；
 *                           同时 `MetaUiLangSync` 写路径与 `lang patch` **不再为该类型的元数据同步词条**
 *                           （判据 `MetaUiLangSync::uiLangConsumerMenuIds()`，2026-09-19 C1 批次）。
 *                   ⚠ 与 `cd_fieldset.is_lang`（业务**记录字段值**翻译，另一条链路）**无关**；
 *                     语言字典 `cd_language` 由两条链路共用。
 *                   ⚠ 2026-09-19 第二批：本字段替掉了 `ViewGenerator::uiLangEnabled()` 里
 *                   `$appTypeId === 3` 的硬编码——新增应用类型只需在此声明。
 *   skeleton_only   该应用类型是否**只产应用骨架、不参与业务代码生成**（2026-12-01 新增，当前仅 7=站群前台）。
 *                   true  = `application build` 复制 `template/{key}/` 骨架即全部产物；
 *                           `gen business` / `gen controller|service|validate` 对该类型显式拒绝并说明原因
 *                           （站点前台是「骨架 + site_* 数据驱动」，没有 per-menu 的 CRUD）。
 *                   false = 常规类型（按菜单生成业务代码）。
 *
 * 新增一个 app_type 时必须同步（漏一项就有一处静默失效，见易错点知识库 §30.1）：
 *   ① 本文件　② sysaction.php 段　③ sysmenu.default_actions 段（或明确走 1 兜底）
 *   ④ template/gen/{key}/ 目录　⑤ ControllerGenerator/ViewGenerator 的 $appTypeMap
 *   ⑥ BusinessContext::isAdmin/isApi/isCli 分支　⑦ sysview.php（如需要）
 *   ⑧ 本文件 column_runtime_keys（该类型是否有运行期列契约适配器）
 *   ⑨ 本文件 ui_lang（该类型是否消费界面词条 cd_ui_lang）
 */
return [
    1 => [
        'key'                 => 'admin',
        'label'               => '后台管理',
        'action_segment'      => 1,
        'menu_segment'        => 1,
        'view_segment'        => 1,
        'column_runtime_keys' => false,
        'ui_lang'             => false,
        'note'                => 'H+ 4.1 (Bootstrap 3) + LayUI 后台骨架；sys(1)/admin(278) 均属此类型',
    ],
    2 => [
        'key'                 => 'api',
        'label'               => '接口应用',
        'action_segment'      => 2,
        'menu_segment'        => 2,
        'view_segment'        => null,
        'column_runtime_keys' => false,
        'ui_lang'             => false,
        'note'                => 'JSON 响应，无视图；控制器模板在 template/gen/api/controller/',
    ],
    3 => [
        'key'                 => 'layadmin',
        'label'               => '后台管理（layui）',
        'action_segment'      => 3,
        'menu_segment'        => 1,
        'view_segment'        => 3,
        // layui 版列表由 public/layadmin/gtsys-layui-columns.js 在运行期翻译 data-columns → cols
        'column_runtime_keys' => true,
        // 仅本段消费界面词条（cd_ui_lang）：它也是唯一带语言切换入口的应用段（2026-09-19 口径）
        'ui_lang'             => true,
        'note'                => 'layui/layuimini 版后台（2026-09-15 新增）；控制器/服务/模型/校验与 admin 同源，差异仅在视图与静态资源。'
            . ' view_segment 于 2026-09-16 由 null 改为 3（sysview.php 补了 3 段：骨架集合与 admin 一致，此前"未声明"与事实不符）',
    ],
    4 => [
        'key'                 => 'cli',
        'label'               => '命令行应用',
        'action_segment'      => 4,
        'menu_segment'        => 4,
        'view_segment'        => null,
        'column_runtime_keys' => false,
        'ui_lang'             => false,
        'note'                => '命令行为产物；控制器/视图不生成，改产 command（见 template/gen/cli/command/）',
    ],
    /**
     * ============================================================================
     * app_type 5 / 6：Schema 驱动的 SPA 后台（2026-10-13 新增）
     * ============================================================================
     *
     * ## 是什么
     *
     * 与 1~4 段的**根本差异**：视图不再由生成器产出 HTML，而是产出 **Schema JSON**，
     * 由前端（Vue 3 + Naive UI / React + shadcn/ui）在运行时按 Schema 渲染。
     *
     * | 层 | 本类型怎么做 |
     * |---|---|
     * | PHP 控制器 / 服务 / 模型 / 校验 | **正常生成**（与 admin 同源模板，见下） |
     * | 视图 | **产出 Schema JSON**，不产 HTML 骨架 |
     * | 前端源码 | `web/naive/`（Vue 3 + Naive UI）、`web/shadcn/`（React + shadcn/ui） |
     * | 产物 | `public/naive/`、`public/shadcn/`（Vite 构建，产物目录 gitignored） |
     *
     * ## 为什么 action_segment / menu_segment 都复用 1 段
     *
     * 本类型的**动作语义与 admin 完全相同**（列表/新增/编辑/详情/删除/回收站…），
     * 差异只在**产物形态**（Schema JSON vs HTML），不在动作集合。
     * 另起一段只会得到一份逐字重复的 26 条动作表，且新增动作类型时要维护两处。
     * 这与 app_type=3（layadmin）的选择一致 —— 但注意二者理由不同：
     * layadmin 是"**视图换了框架、动作语义相同**"；本类型是"**产物换了形态、动作语义相同**"。
     * ⚠ 与 3 段同理：`menu_segment=1` 是**显式声明**（`MenuService::createDefaultActions()`
     *   内部有 `?? $allTemplates[1]` 兜底），不是为了依赖那个隐式兜底。
     *
     * ## 控制器模板为什么能逐字复用 admin 的
     *
     * 实测 `template/gen/admin/controller/` 与 `template/gen/layadmin/controller/`：
     * 32 个文件名完全相同、17 个有差异、**合计仅 96 行**，且差异**几乎只有 `ui_lang()` 包装**
     * （layadmin 是 `ui_lang=true` 段，把 `'该字段值已存在'` 包成 `ui_lang('ui_msg_…', '该字段值已存在')`）。
     * 本类型声明 `ui_lang=false` ⇒ **admin 版就是正确版**，故 5/6 的控制器模板是逐字复制。
     * ⚠ 这也意味着：**改 admin 的控制器模板时，5/6 的必须同步**（三份一致）。
     *
     * ## column_runtime_keys / ui_lang 为什么都是 false
     *
     * · `column_runtime_keys=false`：那两个键（`valueMap`/`inlineEdit`/`titleKey`）是给
     *   **运行期列契约适配器**（如 layui 的 `gtsys-layui-columns.js`）用的；本类型的前端
     *   直接消费 Schema，不需要 Bootstrap Table / layui 那层翻译，故生成期剔除这些键（产物更干净）。
     * · `ui_lang=false`：与 admin 同口径（界面恒中文）。**将来要做多语言时改这一处即可**
     *   —— 但那时控制器模板要同步换成 `ui_lang()` 版（即 layadmin 那套），有现成参照。
     *
     * ## ⚠ 新增本类型时踩过的坑（留给后人）
     *
     * ① `BusinessContext::isAdmin()` 是 `in_array(app_type, [1, 3])` 的**硬编码白名单**，
     *    5/6 不在其中会返回 false ⇒ `GenService` 的"生成视图""生成验证器"两个分支**都不进**
     *    ⇒ **静默失效**（页面起不来、且不报错）。已改为按"是否 admin 家族"判定并纳入 5/6。
     * ② `ConfigConsistencyTest::testSysappKeysHaveTemplateDirs` 要求本文件每个 key 的
     *    `app/sys/template/gen/{key}/` 目录**必须存在** ⇒ **加段与建目录不可分**
     *    （先加段不建目录，守卫直接失败）。
     * ③ `SchemaServiceTest::testAppTypeExposesLayadminSegmentTrap` 写死了 `[1,2,3,4]`
     *    与四个 key —— 新增类型必须同步该守卫（否则它会以"失败"的形式提醒你）。
     */
    5 => [
        'key'                 => 'naive',
        'label'               => '后台管理（Schema 驱动）',
        // 动作语义与 admin 相同（列表/新增/编辑/详情/删除/回收站…），差异只在产物形态（Schema vs HTML）
        'action_segment'      => 1,
        // 显式声明走 1 段（同 app_type=3 的理由：不依赖 MenuService 的 ?? 1 隐式兜底）
        'menu_segment'        => 1,
        'view_segment'        => 5,
        /**
         * 视图产物形态：**除薄壳 HTML 外，还要逐动作产一份界面 Schema JSON**
         *
         * · `true`  ⇒ `GenService` 在视图之后追跑 `UiSchemaBuilder::write()`
         *             （`app/{应用}/schema/{控制器}/{动作名}.json`）
         * · `false` ⇒ 只产 HTML（admin/layadmin/api/cli 四段的形态）
         *
         * ⚠ 与 `column_runtime_keys` / `ui_lang` 同型：**声明式能力位**，
         *   新增"要 Schema 的应用类型"只需在此声明 true，生成器零改动。
         *   （历史形态 `view_kind = 'schema'` 字符串已随旧实现删除；改用布尔位比字符串更直白，
         *    也与既有两个能力位的写法一致。）
         */
        'schema_views'        => true,
        // Schema 直出，不经 Bootstrap Table / layui 的运行期列契约翻译 ⇒ 生成期剔除运行期键
        'column_runtime_keys' => false,
        /*
         * 界面词条（cd_ui_lang）消费开关 —— **2026-10-16 改为 true**（多语言批次 1）
         *
         * 打开后行为变化只有一处是"生成期"的：控制器方法模板换成 `ui_lang()` 版
         * （回执文案走词条，缺词条回退括号内中文原文 ⇒ 与原先的字面量**等价**）。
         *
         * ⚠ 但**标题/字段标签/按钮名不走 PHP 词条** —— 本类型出的是 **Schema JSON**（不是 HTML），
         *   前端拿不到 `<?= ui_lang(…) ?>` 表达式。故这些文案的多语言由**前端**按
         *   `props.i18n` 标记 + 词条包（`public/{app}/schema/_lang.json`）覆盖，
         *   详见 `web/naive/src/api/i18n.ts` 与 `web/shadcn/src/api/i18n.ts`。
         */
        'ui_lang'             => true,
        'note'                => '**Schema 驱动的 SPA 后台（前端渲染器自选）**；控制器/服务/模型/校验与 admin 同源模板'
            . '（回执文案走 ui_lang() 词条，缺词条回退中文原文）；视图产出薄壳 HTML + 界面 Schema JSON；'
            . '**前端工程与产物目录由应用 config.frontend_key 决定**（缺省回落本段 key=naive）—— '
            . '`naive`（Vue 3 + Naive UI）与 `shadcn`（React 19 + shadcn/ui）都是可选实现，见 SchemaService::frontendKey()',
    ],
    /*
     * ⚠⚠ **`app_type=6` 已于 2026-11-02 并入 5（硬合并），编号 6 永久空缺、不得复用**
     *
     * 原因：5（naive）与 6（shadcn）的**模板逐字节相同**（只差注释里的框架名），差异只在前端工程。
     * 把前端栈编码进 app_type 意味着"每加一个前端框架就要占一个不可回退的枚举号"。
     * 合并后：
     *   · app_type 只表达**产物形态**（Schema 驱动 / HTML / JSON / CLI）；
     *   · **前端栈**改由 `cd_application.config.frontend_key` 决定（`SchemaService::frontendKey()`，
     *     缺省回落本段 key=naive）。
     *
     * 存量迁移（已执行）：`shadcntest` 由 6 → 5 + `frontend_key=shadcn`；`naivetest` 补
     * `frontend_key=naive`。按编号不复用红线，**6 不要再分配给任何新类型**（历史文档/旧数据/配方里
     * 的 `6` 一律指 shadcn）。
     */
    /**
     * ============================================================================
     * app_type=7：站群前台（2026-12-01 新增，编号跳过 6）
     * ============================================================================
     *
     * ## 是什么
     *
     * 面向**公开访问的站群前台**：一个应用承载 N 个站点（`site` 记录，按 `site_domain` 解析域名），
     * 渲染页面/栏目/内容/RSS/sitemap。**无登录、无菜单、无动作、无角色权限树**。
     *
     * ## 与 1~5 的根本差异：骨架型，不参与业务生成
     *
     * 其余五类都是「按菜单生成业务代码」（列表/表单/接口/命令）。站群前台的页面由
     * `site_page` / `site_block` 数据驱动，没有 per-menu 的 CRUD ⇒ 本类型声明 `skeleton_only=true`：
     *   · `application build` 复制 `template/sites/` 骨架（控制器/路由/中间件/视图）即全部产物；
     *   · `gen business` / `gen controller|service|validate` 对该类型**显式拒绝**并提示原因。
     *
     * ## 为什么菜单/动作段是空段而不是 null
     *
     * `MenuService::createDefaultActions()` 的兜底是 `$allTemplates[$appType] ?? $allTemplates[1]`
     * ⇒ 若本类型不声明段，会**静默**按 admin 建 26 条默认动作。故 `sysmenu.default_actions[7] = []`
     * 显式给空数组（键存在 ⇒ 不触发兜底）。`sysaction[7] = []` 同理，表达「本类型没有动作类型」。
     *
     * ## 依赖表（requires_tables，2026-12-01 新增）
     *
     * 骨架的控制器直接 `use data\model\Site*` —— 表与数据层模型**不会随建应用自动生成**
     * （`application build` 只复制模板）。故在此声明依赖，由
     * `ApplicationService::assertSkeletonDependencies()` 在**复制骨架前**检查：
     * 缺 `cd_table` 记录或数据层模型时直接拒绝，并给出修复命令（`recipe apply docs/meta/site-db.php`）。
     * 表定义的**唯一源头**是 `docs/meta/site-db.php`（`site-admin.php` 也 require 它）。
     */
    7 => [
        'key'                 => 'sites',
        'label'               => '站群前台',
        'action_segment'      => 7,
        'menu_segment'        => 7,
        'view_segment'        => null,
        'column_runtime_keys' => false,
        'ui_lang'             => false,
        'schema_views'        => false,
        'skeleton_only'       => true,
        'requires_tables'     => [
            'site', 'site_domain', 'site_page', 'site_block', 'site_block_placement', 'site_content',
            'site_content_category', 'site_menu', 'site_form_entry', 'site_css', 'site_js',
        ],
        'note'                => '站群前台：一个应用承载 N 个站点（site 记录，按 site_domain 解析）；'
            . '公开渲染页面/栏目/内容/RSS/sitemap，无登录、无菜单、无动作，不参与 gen business（骨架型）。'
            . '依赖 11 张 site_* 表（唯一表源 docs/meta/site-db.php），建应用时会检查，缺失即拒绝。'
            . '编号 6 永久空缺，不复用。',
    ],
];
