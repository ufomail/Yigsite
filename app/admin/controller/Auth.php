<?php
declare(strict_types=1);

namespace app\admin\controller;

use data\model\Access;
use data\model\Action;
use data\model\Application;
use data\model\Menu;
use data\model\Role;
use think\facade\Db;
use think\response\Json;
use think\response\View;

/**
 * 权限分配控制器（业务管理后台 · 应用级二开，非生成产物）
 *
 * 角色-节点授权：节点串统一由全局 menu_node()/url_node() 构造，格式
 * `strtolower("{app}/{controller}/{action}")`，与 Admin 基类的后端校验**同源**
 * （见 docs/admin-app-design.md §2.3）；授权结果按「一行一节点」写入 cd_access
 * （role_id + purviewval），这是 cd_access 的既有结构。
 *
 * 入口：角色管理列表行按钮「权限分配」（cd_action type=10 跳转，
 * jump=`admin/Auth/index?role_id={pk}`，由 gtsys.actionRedirect 在顶部选项卡打开）。
 *
 * 安全约定：
 *  - 非平台应用只允许操作**本应用**（app_dir 反查 app_id）的角色；平台级后台（默认应用
 *    admin，`cd_application.is_default=1`，见 is_platform_app()）可**跨应用**操作任意应用
 *    的角色，并按角色所属应用渲染节点树、回写该应用的授权；
 *  - 只接受**角色所属应用** `{app}/` 前缀的节点串，防越权写入其它应用节点；
 *  - 超级管理员角色（role_id 含超管角色）不受节点限制，页面与保存接口均拒绝分配。
 */
class Auth extends Admin
{
    /**
     * 权限树页面（GET）：渲染指定角色的授权树
     */
    public function index(): View
    {
        $app        = app('http')->getName();
        $appId      = current_app_id();                 // 当前应用 id（helper：同请求静态缓存）
        $isPlatform = is_platform_app($app);            // 平台级后台可跨应用授权
        // role_id 优先；兼容动作跳转按主键名传参（gtsys.actionCustom 默认 param=id，
        // 避免为传 config={"param":"role_id"} 而依赖命令行 JSON 传参）
        $roleId = $this->request->get('role_id', 0) ?: $this->request->get('id', 0);

        $role = $roleId ? Role::find($roleId) : null;

        // jsTree 节点 id 全局唯一性登记表（跨递归引用共享）：重复 id 会让 jsTree 内部
        // 模型递归爆栈，整棵树永远停在 "Loading ..."（2026-09-14 修复，详见 tree()）
        $used = [];

        // 授权作用域：非平台应用恒为本应用；平台应用按角色所属应用渲染节点树（跨应用）
        [$scopeApp, $scopeAppId] = $this->resolveScope($role, $isPlatform, $app, $appId);

        // 超级管理员角色（全局角色，app_id 未必属于本应用）：**只读展示其所属应用的节点**，
        // 明确提示"无需分配"，而不是误报"角色不存在或不属于当前应用"（2026-09-14 优化）
        if ($roleId > 0 && role_is_super($roleId, $app)) {
            $this->view->assign([
                'role'     => $role ?: ['name' => '超级管理员'],
                'roleId'   => $roleId,
                'isSuper'  => true,
                'readonly' => true,
                'foreign'  => false,
                'scopeApp' => $scopeApp,
                'crossApp' => $scopeApp !== $app,
                // 超管不落库授权：传空 granted → 前端全选做只读展示
                'treeJson' => json_encode($this->tree($scopeApp, $scopeAppId, 0, [], $used), JSON_UNESCAPED_UNICODE),
            ]);
            return view('index');
        }

        // 越权防护：非平台应用只允许本应用角色（平台应用不限，但角色必须存在）
        if (!$role || (!$isPlatform && (string) $role->app_id !== (string) $appId)) {
            // 角色缺失 / 属于其它应用：渲染提示态，不抛致命错误（列表跳转参数异常时仍可用）；
            // foreign 区分"角色存在但不属于本应用"与"角色不存在"两种文案
            $this->view->assign([
                'role'     => null,
                'roleId'   => $roleId,
                'isSuper'  => false,
                'readonly' => false,
                'foreign'  => $role !== null,
                'scopeApp' => $scopeApp,
                'crossApp' => false,
                'treeJson' => '[]',
            ]);
            return view('index');
        }

        $granted = array_values(array_unique(Access::where('role_id', $roleId)->column('purviewval')));

        $this->view->assign([
            'role'     => $role,
            'roleId'   => $roleId,
            'isSuper'  => false,
            'readonly' => false,
            'foreign'  => false,
            'scopeApp' => $scopeApp,
            'crossApp' => $scopeApp !== $app,
            'treeJson' => json_encode($this->tree($scopeApp, $scopeAppId, 0, $granted, $used), JSON_UNESCAPED_UNICODE),
        ]);
        return view('index');
    }

    /**
     * 保存授权（AJAX POST）：全量覆盖该角色的节点集合
     */
    public function save(): Json
    {
        $app        = app('http')->getName();
        $appId      = current_app_id();
        $isPlatform = is_platform_app($app);
        $roleId     = $this->request->post('role_id', 0);

        $role = $roleId ? Role::find($roleId) : null;
        // 越权防护：非平台应用只允许本应用角色；平台应用可操作任意应用角色（角色须存在）
        if (!$role || (!$isPlatform && (string) $role->app_id !== (string) $appId)) {
            return json(['status' => '01', 'msg' => '角色不存在或不属于本应用']);
        }
        if (role_is_super($roleId, $app)) {
            return json(['status' => '01', 'msg' => '超级管理员角色拥有全部权限，无需分配']);
        }

        // 授权作用域：平台应用按角色所属应用（节点前缀与 cd_access.app_id 均用它）
        [$scopeApp, $scopeAppId] = $this->resolveScope($role, $isPlatform, $app, $appId);

        // 节点白名单：仅接受**角色所属应用**前缀，去重去空（防跨应用节点污染）
        $nodes = (array) $this->request->post('nodes/a', []);
        $clean = [];
        foreach ($nodes as $node) {
            $node = trim((string) $node);
            if ($node !== '' && str_starts_with($node, $scopeApp . '/')) {
                $clean[$node] = $node;
            }
        }

        // 全量覆盖：先物理清空该角色的旧授权（授权属配置数据，无需进回收站；
        // 注意查询构造器的 delete() 在此不会真正清空记录，必须走模型实例 force()->delete()）
        Db::transaction(function () use ($roleId, $clean, $scopeAppId) {
            // 物理清空旧授权
            foreach (Access::where('role_id', $roleId)->select() as $row) {
                $row->force()->delete();
            }
            // 逐条写入新授权（一行一节点，与 cd_access 结构一致；app_id = 角色所属应用）
            foreach ($clean as $node) {
                Access::create(['role_id' => $roleId, 'purviewval' => $node, 'app_id' => $scopeAppId, 'create_time' => time()]);
            }
        });

        return json(['status' => '00', 'msg' => '保存成功，共 ' . count($clean) . ' 个节点']);
    }

    /**
     * 解析本次授权的"作用域应用"（节点树来源 + cd_access.app_id 归属）
     *
     * 非平台应用恒为当前应用（只能给本应用角色授权）；平台级后台按**角色所属应用**跨应用
     * 授权：角色 app_id → app_dir 反查失败（应用已软删/脏数据）时回退当前应用，
     * 宁可少授权也不把节点写进未知应用（方向安全）。
     *
     * @param mixed  $role       角色模型（可空）
     * @param bool   $isPlatform 当前应用是否平台级后台（is_platform_app）
     * @param string $app        当前应用目录
     * @param $appId      当前应用主键
     * @return array [应用目录 app_dir, 应用主键 app_id]
     */
    private function resolveScope($role, bool $isPlatform, string $app, $appId): array
    {
        if (!$isPlatform || !$role) {
            return [$app, $appId];
        }
        $roleAppId  = $role->app_id;
        $roleAppDir = app_dir_by_id($roleAppId);
        if ($roleAppId > 0 && $roleAppDir !== '') {
            return [$roleAppDir, $roleAppId];
        }
        return [$app, $appId];
    }

    /**
     * 递归构建权限树：菜单节点 + 菜单下的动作节点
     *
     * @param string $app     应用目录（节点前缀）
     * @param $appId   应用 ID（菜单过滤）
     * @param $pid     父级菜单 ID
     * @param array  $granted 已授权节点串
     * @param array  $used    已占用的节点 id（引用传递，跨递归去重，保证 jsTree 节点 id 唯一）
     * @return array jsTree 数据
     */
    private function tree(string $app, $appId, $pid, array $granted, array &$used): array
    {
        $query = Menu::where('app_id', $appId)
            ->where('status', 1)->whereNull('delete_time');
        // 根级兼容两种主键时代（2026-09-24）：int 库根级 pid=0，ULID 库根级 pid IS NULL
        if ($pid === 0 || $pid === null || $pid === '' || $pid === '0') {
            $query->where(function ($q) {
                $q->whereNull('pid')->whereOr('pid', 0)->whereOr('pid', '');
            });
        } else {
            $query->where('pid', $pid);
        }
        $menus = $query->order('sortid asc, menu_id asc')
            ->select()->toArray();
        if (!$menus) {
            return [];
        }

        // 动作类型语义（typename 为跨应用统一标识，见 app/sys/config/sysaction.php）：
        // 该配置文件归属 **sys 应用**，admin 应用下 config('sysaction.1') 恒为空；
        // 经 base\PlatformConfig 读取（优先 app/sys/config，交付产物回退 extend/base/config），
        // 否则识别不出 typename=list，「数据列表」动作会与菜单节点同名而触发下面的去重兜底
        $sysact = $this->actionTypenames();
        $tree   = [];

        foreach ($menus as $menu) {
            $node = menu_node($menu, $app);
            $id   = $node !== '' ? $node : ('menu-' . $menu['menu_id']);
            // jsTree 要求节点 id 全局唯一：重复时（多个菜单指向同一控制器方法）跳过，
            // 否则其内部 _model 会因重复 id 递归爆栈，浏览器报
            // Maximum call stack size exceeded，整棵树永远停在 "Loading ..."
            if (isset($used[$id])) {
                continue;
            }
            $used[$id] = true;

            $item = [
                'id'    => $id,
                // 文案只放名称，节点串移入 tooltip / data-node（树更清爽，且仍可按节点串搜索）
                'text'  => (string) $menu['title'],
                'icon'  => $this->iconClass((string) ($menu['menu_icon'] ?? ''), 'fa-folder'),
                'state' => ['opened' => true, 'selected' => $node !== '' && in_array($node, $granted, true)],
            ];
            if ($node !== '') {
                $item['a_attr'] = ['title' => $node, 'data-node' => $node];
            }

            // 子菜单（递归；共享 $used 保证整棵树 id 唯一）
            $children = $this->tree($app, $appId, $menu['menu_id'], $granted, $used);

            // 动作节点：type=1（数据列表）与菜单级节点同名，跳过避免重复
            $actions = Action::where('menu_id', $menu['menu_id'])->whereNull('delete_time')
                ->order('sortid asc, id asc')
                ->select()->toArray();
            foreach ($actions as $action) {
                $typename = (string) ($sysact[(int) $action['type']] ?? '');
                if ($typename === 'list') {
                    continue;
                }
                $actionNode = url_node((string) ($action['jump'] ?? ''), $app, (string) $menu['controller_name'], (string) $action['action_name']);
                // 兜底去重：节点串为空或已被占用（含被其它菜单占用的同名节点）一律跳过
                if ($actionNode === '' || isset($used[$actionNode])) {
                    continue;
                }
                $used[$actionNode] = true;
                $children[] = [
                    'id'     => $actionNode,
                    'text'   => (string) $action['name'],
                    // 动作节点图标（2026-09-18 归一）：与工具栏按钮同源走 action_icon_class()——
                    // 只剩基础类 `fa` / 单类名缺 `fa` 的脏值会渲染空白，此处回落默认图标
                    'icon'   => action_icon_class((string) ($action['icon'] ?? ''), 'fa-dot-circle-o'),
                    'state'  => ['selected' => in_array($actionNode, $granted, true)],
                    'a_attr' => ['title' => $actionNode, 'data-node' => $actionNode],
                ];
            }

            if ($children) {
                $item['children'] = $children;
            }
            $tree[] = $item;
        }

        return $tree;
    }

    /**
     * admin 段动作类型 => typename 映射（type => typename；未注册的 type 返回 ''）
     *
     * sysaction.php 归属 sys 应用（app/sys/config/），admin 应用下 config('sysaction.1')
     * 取不到；这里按根路径显式 include（与 metaOptionsData() 同一口径），并用 static
     * 缓存避免同一请求内重复读文件。
     *
     * @return array<int, string>
     */
    private function actionTypenames(): array
    {
        static $map = null;
        if ($map !== null) {
            return $map;
        }

        $map  = [];
        // 配置已下沉到 extend/base/config：交付产物没有 app/sys 时由 PlatformConfig 回退读取，
        // 否则「数据列表」动作识别不出来，权限树节点会被去重兜底吞掉。
        $sysaction = \base\PlatformConfig::get('sysaction');
        foreach ((array) ($sysaction[1] ?? []) as $typeId => $cfg) {
            $map[(int) $typeId] = (string) ($cfg['typename'] ?? '');
        }

        return $map;
    }

    /**
     * 图标类名归一：jsTree 需要完整类名（如 "fa fa-folder"），
     * 元数据里可能只存 "fa-folder" 或空
     */
    private function iconClass(string $icon, string $default): string
    {
        // 2026-09-18 收敛：与侧边栏共用 menu_icon_class()（原为同一口径的第二份副本，
        // 两处漂移会出现"权限树图标正常、侧边栏空白"这类不一致）
        return menu_icon_class($icon, $default);
    }
}
