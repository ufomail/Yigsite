<?php
/**
 * 后台类应用（app_type=1 admin / 3 layadmin）「应用级基础菜单」预置声明
 *
 * 用途：`ApplicationService::createApplication()` 造壳后由 `ApplicationPreset::installBasic()` 读取本文件，
 *       经 `RecipeService::applyMenus()` **幂等**套用——与 `php gtsys recipe apply` / `php gtsys menu import`
 *       走同一个菜单内核（定位 → 新建 → 收敛 → 字段/动作覆盖），新应用"开箱可用"：
 *       能登录、侧栏有入口、角色可在界面授权，不再出现"能登录但侧栏空空、角色无法授权"。
 *
 * 格式：与 `menu import` 同构（顶层仅允许 version / app_id / app_dir / menus，未知键会报错，
 *       见 `RecipeService::normalizeMenus`）。菜单项内用 `table_name` 按**表名**引用 cd_table
 *       （不写自增 ID，跨环境可移植）；无表菜单直接声明 controller_name / menu_type / url。
 *
 * 占位符（执行前由 ApplicationPreset 统一替换）：
 *   - `{app_id}` → 目标应用自增 ID（用于字段默认值与角色下拉 SQL 的应用过滤）
 *
 * 内核不收敛、由 ApplicationPreset 收尾套用的内容（详见该类 applyPreset 注释）：
 *   - 菜单 `sortid` / `note`：`RecipeService::MENU_CONVERGE` 刻意不含（否则"导出 → 原样重放 = 全 skip"
 *     的幂等承诺会被 sortid 往返破坏），故在此声明、由收尾套用；
 *   - **行内按钮的动作父级**：声明 `row_button=1` 的非 index 动作，收尾时挂到同菜单 index 动作下
 *     （cd_action 自增 ID 无法写死，语义＝"行内按钮必须挂在列表动作下才有行上下文"）；
 *   - **代码生成**：含 `table_name` 的菜单逐个执行 `gen business` + `gen view`。刻意**不用** `build=1`：
 *     那会连带 `gen data` 重生成 `extend/data/**` 数据层模型，超出"预置基础菜单"的产物范围。
 *
 * 维护提示：本文件属**骨架蓝图**（`app/sys/template/{admin,layadmin}/`），随 createApplication 复制到
 * `app/{app_dir}/preset.php`；读取时**应用目录优先、蓝图回落**，故交付方可按应用定制自己的预置清单。
 *
 * 作者 guangtui
 */
return [
    'version' => 1,
    'menus'   => [
        // ── ⓪ 容器：系统管理（预置菜单的挂载点）────────────────────────────────────────
        // 为什么需要（H2/A117，2026-09-26 修）：`ApplicationPreset::applyPreset()` 的收尾只处理
        // sortid/note 与动作父级，**不套用菜单父子关系** —— 声明里不写 parent 时，新建应用的预置
        // 菜单会全部落根级（pid=0/NULL），侧栏失去分组，与默认应用 admin 的既成结构
        // （用户/角色/扩展管理挂在「系统管理」下）不一致（实证：layadmin 应用 1459 的预置菜单全 pid=0）。
        // 内核 `RecipeService::resolveParentMenu()` 对 parent 是**自愈**的（容器存在即复用、不存在则新建），
        // 此处显式声明是为了拿到 **group 型**容器 —— 自愈新建的是 module 型，会作为可点菜单出现在侧栏。
        [
            'title'           => '系统管理',
            'menu_type'       => 'group',
            'controller_name' => '-',
            'menu_icon'       => 'fa fa-cogs',
            'is_create'       => 0,
            'status'          => 1,
            'sortid'          => 5,
            'note'            => '应用级容器菜单（预置菜单挂载点）',
        ],

        // ── ① 用户管理（**受限版**：只出本应用用户＝绑定了本应用角色的账号）────────────────
        // 账号表 cd_user 全局唯一：跨应用账号管理仍归默认应用 admin（见 docs/admin-app-plan.md §4 #3）
        [
            'title'           => '用户管理',
            'parent'          => '系统管理',
            'table_name'      => 'user',
            'controller_name' => 'User',
            'menu_icon'       => 'fa fa-users',
            'sortid'          => 10,
            'note'            => '应用级基础菜单（骨架自带页，随 createApplication 预置）',
            'fields'          => [
                // 口令可录入但**不出列表与搜索**；系统时间戳列全部隐藏
                ['field' => 'user_id',     'list_show' => 0, 'search_show' => 0, 'is_post' => 0, 'editable' => 0],
                // 口令可录入但**不出列表/搜索/导出**（2026-11-18 补 export_show=0）：
                // rubric 的红线 BF-06 判据是"密码列进了列表**或导出**"，原声明只关了前两处，
                // 导出仍在（实测 cd_user.pwd 的 export_show 默认 1）—— 导出 Excel 即等于泄一批口令。
                ['field' => 'pwd',         'list_show' => 0, 'search_show' => 0, 'export_show' => 0, 'is_post' => 1, 'editable' => 0],
                // 「待改密」是内部状态标记（登录后强制改密的待办位），不是给管理员看的信息：
                // 三处全关；不声明时会被 `menu fast` 自动补成 list_show=1（实测预置应用如此）。
                ['field' => 'pwd_reset',   'list_show' => 0, 'search_show' => 0, 'export_show' => 0, 'is_post' => 0, 'editable' => 0],
                // 角色分配（role_id）：**2026-10-01 补齐整链**。用户-角色真源在中间表 `cd_user_role`
                // （`cd_user` 无该物理列），故声明为 **is_field=0 虚拟字段**，四个要点缺一不可：
                //   · is_field=0 → 不产物理列（否则 INSERT 带上不存在的列 → 1054）；
                //   · is_post=1  → 出现在表单；type=30 渲染为「多选·带搜索」；
                //   · 读取靠数据层访问器 `user_role_ids()`，写入靠业务层 `UserService` 同步中间表
                //     （公共实现已下沉 `extend/data/service/UserService.php` 的 @gen:keep userform 块）；
                //   · SQL 用 `{app_id}` **只列本应用角色** —— 新建应用 is_default 恒为 0（非平台），
                //     其 `app_scope=role` 写校验（与 `app_role_ids()` 求交）也只接受本应用角色，
                //     列全量会让用户选到必然被拒的选项；ULID 必须加单引号（《易错点知识库》§316，
                //     裸写会被 MySQL 当列名报 42S22）。
                // 历史注释（2026-09-16 起）曾说明"刻意不声明 role_id"：当时 is_field=0 会"能填但被白名单
                // 拦掉"、is_field=1 又会被当物理列查 —— 二者都需要本次补齐的整链（虚拟字段 + 访问器 +
                // 写中间表 + 校验取数回落原始 POST，见 ControllerScopeTrait::buildAppScopeAssign）。
                ['field' => 'role_id',     'list_show' => 1, 'search_show' => 0, 'is_post' => 1, 'is_field' => 0,
                 'type' => 30,
                 'sql'  => "select role_id AS id, name AS name from cd_role where delete_time is null and app_id = '{app_id}' order by sortid, name"],
                ['field' => 'note',        'list_show' => 0, 'search_show' => 0, 'is_post' => 1, 'editable' => 0],
                ['field' => 'status',      'list_show' => 1, 'search_show' => 1, 'is_post' => 1, 'editable' => 1],
                ['field' => 'create_time', 'list_show' => 0, 'search_show' => 0, 'is_post' => 0, 'editable' => 0],
                ['field' => 'delete_time', 'list_show' => 0, 'search_show' => 0, 'is_post' => 0, 'editable' => 0],
                // 说明：`update_time` 仍**刻意不声明** —— cd_user 物理表没有该列
                // （旧实现声明过它，但 `Field::update()` 对不存在的字段静默 0 行，等于没做）。
            ],
            'actions'         => [
                // 列表动作声明"应用归属经角色间接确定" → 生成器据此注入读/写/删三处隔离
                // （见 ControllerGenerator 的 app_scope 分支）
                ['action_name' => 'index', 'type' => 1, 'config' => '{"app_scope":"role"}'],
            ],
        ],

        // ── ② 角色管理（角色 CRUD + 行内「权限分配」入口）──────────────────────────────
        [
            'title'           => '角色管理',
            'parent'          => '系统管理',
            'table_name'      => 'role',
            'controller_name' => 'Role',
            'menu_icon'       => 'fa fa-shield',
            'sortid'          => 20,
            'note'            => '应用级基础菜单（骨架自带页，随 createApplication 预置）',
            'fields'          => [
                ['field' => 'pid',         'list_show' => 0, 'search_show' => 0, 'is_post' => 0, 'editable' => 0],
                // 归属应用不在页面暴露（2026-10-01）：本表按 app_id 归属应用，生成器已注入
                // 「应用归属强制」（触发源是下方 index 动作的 url_filter_fields 声明，**与字段可见性无关**）
                // —— 非平台应用的新建/修改一律写成 current_app_id()，前端填什么都会被覆盖，
                // 所以列表/搜索/表单三处都不再渲染它（list_show/search_show/is_post 全 0），也不参与提交。
                // 为什么不用隐藏域：隐藏域的值只能来自 default_value，那是**生成期**烧死的 app_id，
                // 应用迁移/重建后会提交旧值；current_app_id() 是运行期取值，恒等于本应用。
                // ⚠️ 新建应用 is_default 恒为 0（非平台）才被锁死；若某应用日后被设为平台后台
                // （is_default=1），需把 is_post 改回 1 才能恢复「指定归属应用」的能力，
                // default_value 即为那时用的默认归属（生成期替换为本应用 id）。
                ['field' => 'app_id',      'list_show' => 0, 'search_show' => 0, 'is_post' => 0, 'editable' => 0,
                 'default_value' => '{app_id}'],
                ['field' => 'is_sys',      'list_show' => 0, 'search_show' => 0, 'is_post' => 0, 'editable' => 0],
                ['field' => 'sortid',      'list_show' => 0, 'search_show' => 0, 'is_post' => 1, 'editable' => 1],
                // 角色描述是长文本：可录入，但**不进列表/搜索/导出**（2026-11-18）——
                // rubric BF-03「长文本列 list_show=1」是 must-not；原实现未声明 → 自动补成 1，
                // 列表被一段几十字的说明撑高行高，导出也带一列长文。
                ['field' => 'description', 'list_show' => 0, 'search_show' => 0, 'export_show' => 0, 'is_post' => 1, 'editable' => 0],
                ['field' => 'create_time', 'list_show' => 0, 'search_show' => 0, 'is_post' => 0, 'editable' => 0],
                ['field' => 'update_time', 'list_show' => 0, 'search_show' => 0, 'is_post' => 0, 'editable' => 0],
                // 行级数据权限范围（两段制：**每行一对**「名称|值」，见 view/field/select.php 文件头）
                ['field' => 'data_scope', 'type' => 5, 'list_show' => 1, 'search_show' => 1, 'is_post' => 1, 'editable' => 1,
                 'config' => "全部|0\n本平台|4\n本租户|3\n本角色|1\n本人|2"],
            ],
            'actions'         => [
                // url_filter_fields 同时是生成器「应用隔离」的触发源：新应用 is_default=0 →
                // 列表强制 app_id = 本应用、新增/修改归属锁死本应用
                ['action_name' => 'index', 'type' => 1, 'config' => '{"url_filter_fields":"app_id"}'],
                // 权限分配：type10 跳转，行内按钮（父级由收尾挂到上面的 index 动作）
                ['action_name' => 'auth', 'type' => 10, 'name' => '权限分配',
                 'jump'           => 'Auth/index?role_id={pk}',
                 'row_button'     => 1,
                 'toolbar_button' => 0,
                 'row_check'      => 1,
                 'icon'           => 'fa fa-key',
                 'css_class'      => 'btn-default',
                 'sortid'         => 1,
                 'tooltip'        => '为本角色勾选可访问的菜单与按钮节点'],
            ],
        ],

        // ── ③ 系统配置：蓝图自带手写页（控制器/视图随骨架复制，不参与生成）──────────────
        [
            'title'           => '系统配置',
            'controller_name' => 'Config',
            'menu_icon'       => 'fa fa-cogs',
            'is_create'       => 0,   // 手写页：禁止界面「生成代码」覆盖
            'status'          => 1,
            'sortid'          => 80,
            'note'            => '应用级基础菜单（骨架自带页，随 createApplication 预置）',
        ],

        // ── ④ 扩展管理：**2026-11-20 起全线暂停**（入口下线，引擎冻结）─────────────────
        // 实测两个月仅 1 次 build、0 次 install，场景不成立；菜单/页面/蓝图件已移除，
        // 引擎 `extend/base/PackageService` 与 `php gtsys pack` 保留待用。
        // 决策与判据见 docs/package-install-design.md 顶部「暂停维护」状态块。
        // 不在此声明 ⇒ 新建应用不再自带该入口；若恢复，须同时恢复控制器/视图/本声明三件套。

        // ── ⑤ 修改密码：纯链接菜单（指向骨架的个人入口页）──────────────────────────────
        [
            'title'           => '修改密码',
            'menu_type'       => 'link',
            'url'             => 'Base/password',
            'controller_name' => '-',   // 纯 link：无控制器落点（避开"同应用控制器重名"校验）
            'menu_icon'       => 'fa fa-key',
            'is_create'       => 0,
            'status'          => 1,
            'sortid'          => 90,
            'note'            => '个人入口（骨架 Base::password）',
        ],
    ],
];
