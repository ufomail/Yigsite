<?php
namespace base;

use data\model\Action as ActionModel;
use data\model\Application as ApplicationModel;
use data\model\Field as FieldModel;
use data\model\Log as LogModel;
use data\model\Menu as MenuModel;
use think\Container;
use think\Request;

/**
 * API 调试台公共引擎（接口清单组装 / 调试 token 签发 / 服务端代理执行）
 *
 * 落点（2026-09-14 交付边界，勿移回 app/sys/）：
 *   app/sys 是 gtsys 开发工具台，**对部分客户不交付**，而本引擎要同时服务两处页面——
 *   ① sys 后台「API 调试台」（app/sys/controller/Apidebug.php，工具台自用）
 *   ② 各 api 应用骨架内置只读调试页（蓝图 app/sys/template/api/controller/Debug.php → 交付后 app/{应用}/controller/Debug.php）
 *   故必须落 extend/（PSR-0：data/… 与 base/… 均为交付物）。本类**禁止**引用 app\sys\* 或 app\{业务应用}\* 的任何类。
 *   详见 docs/_gtsys-易错点知识库.md §19、docs/architecture-design.md §13「交付边界」。
 *
 * 清单来源（本期决策 D3）：**仅元数据** cd_menu × cd_action（不解析控制器文件、不解析 @api 注释）。
 *   接口 URL 约定 = /{app_dir}/{controller_name}/{action_name}（多应用直解，api 应用无独立 route 文件）。
 *
 * 代理执行（决策 D2：服务端代理）双模式：
 *   - internal（默认）：进程内调度。新建独立 think\App 实例执行子请求（不污染当前请求上下文），
 *     适用于本机 `php think run`（PHP 内置服务器**单进程**，HTTP 回环调自己会自锁）。
 *   - http：curl 回环/远程请求，适用于目标为独立域名（cd_application.domain）或多进程部署（php-fpm/nginx）。
 *   mode=auto 时自动判定（见 resolveMode）。
 *
 * internal 模式限制（已在返回体 notes 中回传给前端）：
 *   请求体统一以 param（query + post）提交：api 骨架 `Common.php` 取参走 `$this->request->param()`，
 *   进程内调度以 withGet/withPost 注入，与真实表单请求等价（2026-09-14 修复后骨架不再按 isJson() 分流、
 *   也不直读 `php://input`；isJson() 判定的是 Accept 头，曾被前端 jQuery 误触发而丢参）。
 *   如需验证"原始 JSON 体穿透"请改用 http 模式。
 *   同理，**直读超全局的控制器**在 internal 下只会看到"外层请求"的值：`$_FILES` 已由 dispatchInternal
 *   临时覆盖解决（上传调试），`$_GET`/`$_POST`/`$_SERVER`/`$_REQUEST` **不覆盖**（2026-09-14 复查 L4 记录在案；
 *   api 骨架目前仅 `Base.php` 直读 `$_FILES`）——新增直读超全局的接口需自行评估，或改用 http 模式。
 */
class ApiDebugService
{
    /** 应用类型：api */
    public const APP_TYPE_API = 2;

    /**
     * 危险动作类型（cd_action.type）：移除(4) / 软删除(12) / 彻底删除(14)
     * 前端二次确认 + 后端强校验（按 action_id 反查类型，不信任前端传的 danger 标记）
     */
    public const DANGER_TYPES = [4, 12, 14];

    /** 请求体上限（字节）：防误操作把大文件塞进调试代理 */
    public const MAX_BODY_BYTES = 262144;

    /**
     * 单文件上限（字节，默认 2MB）：multipart 调试的文件以 base64 随请求体传输（体积约 ×1.33），
     * 取 2MB 是为了让整个 POST 体留足余量、不撞 PHP 默认 post_max_size（8M）。
     */
    public const MAX_FILE_BYTES = 2097152;

    /** 单次请求文件数上限 */
    public const MAX_FILE_COUNT = 5;

    /**
     * multipart 单次文件**合计**上限（原始字节，2026-09-14 复查 M3）
     *
     * 文件经 base64 随 JSON 字段传输，体积膨胀约 1.34 倍；PHP 默认 `post_max_size=8M`，
     * 超限时 PHP 会**整包丢弃** POST（前端只会看到"参数 JSON 解析失败 / 请先选择 api 应用"这类误导性错误）。
     * 故取 4MB 原文（≈5.4MB base64）留足表单余量；单文件上限仍由 MAX_FILE_BYTES 约束。
     */
    public const MAX_MULTIPART_TOTAL_BYTES = 4194304;

    /**
     * 响应体展示上限（字节，2026-09-14 复查 M2）：超出仅截断展示，`size` 仍保留原始大小
     */
    public const MAX_RESPONSE_BYTES = 2097152;

    /**
     * 请求头黑名单（2026-09-14 复查加固）：这些头会改变传输语义或请求目标，禁止调试端覆盖
     * （Host 会改变虚拟主机/HTTP_HOST 判断，Content-Length/Transfer-Encoding/Connection 与 curl 自身行为冲突）
     */
    private const HEADER_BLOCKLIST = ['host', 'content-length', 'transfer-encoding', 'connection'];

    /** 超时上限（秒） */
    public const MAX_TIMEOUT = 30;

    /** 允许的 HTTP 方法 */
    private const ALLOW_METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD'];

    // ============================================================
    // 开关
    // ============================================================

    /**
     * 调试开关判定（应用级显式配置 > 全局配置 > 跟随 app_debug）
     *
     * - 应用 config `api_debug_enable` 或全局 `my.api_debug_enable` 显式设置时以其为准（可显式关闭生产暴露）
     * - 均未设置时跟随 `app_debug`（开发环境默认可用，生产默认关闭）
     */
    public static function isEnabled($appId = null): bool
    {
        if ($appId) {
            $app = self::getApp($appId);
            return self::isEnabledByDir($app['app_dir']);
        }
        return self::isEnabledByDir(null);
    }

    /**
     * 按应用目录判定开关（无应用上下文时只看全局配置 + app_debug，不查库）
     * 应用清单需要逐项标注开关状态，走本方法可避免 N+1 查询。
     */
    public static function isEnabledByDir(?string $appDir): bool
    {
        $explicit = ($appDir !== null && $appDir !== '') ? app_cfg($appDir, 'api_debug_enable', null) : null;
        if ($explicit === null) {
            $explicit = config('my.api_debug_enable');
        }
        // 显式配置（含 0 / '0'）优先，未被空值吞掉
        if ($explicit !== null && $explicit !== '') {
            return (bool) $explicit;
        }

        return (bool) app()->isDebug();
    }

    /**
     * 开关强校验：关闭时抛异常（控制器统一转 code:1 响应）
     */
    public static function assertEnabled($appId = null): void
    {
        if (!self::isEnabled($appId)) {
            throw new \RuntimeException('API 调试台已关闭（app_debug=false 且未配置 api_debug_enable）');
        }
    }

    /**
     * 请求是否来自本机回环地址（内置页分级准入用）
     *
     * 注意反代盲点（2026-09-14 补强）：若站点经 Nginx → PHP-FPM 反代，`REMOTE_ADDR` 恒为代理地址
     * （通常 127.0.0.1），只看 IP 会把"所有人经代理的访问"误判为本机 → 绕过"远程必须显式开启"的限制。
     * 故出现任何转发类请求头即视为非本机（TP 默认不信任 XFF，但这里要的是"是否可能经过代理"）。
     */
    public static function isLocalRequest(): bool
    {
        $req = request();
        foreach (['x-forwarded-for', 'x-real-ip', 'forwarded'] as $header) {
            if ((string) $req->header($header, '') !== '') {
                return false;
            }
        }
        $ip = (string) $req->ip();
        return in_array($ip, ['127.0.0.1', '::1'], true);
    }

    /**
     * 是否**显式**开启了调试（应用级 api_debug_enable → 全局 my.api_debug_enable，均未配则 false）
     */
    public static function hasExplicitEnable($appId): bool
    {
        $app = self::getApp($appId);
        $explicit = app_cfg($app['app_dir'], 'api_debug_enable', null);
        if ($explicit === null) {
            $explicit = config('my.api_debug_enable');
        }
        return $explicit !== null && $explicit !== '' && (bool) $explicit;
    }

    /**
     * api 应用**内置调试页**的准入（比 sys 后台页更严；2026-09-14 独立审查 H2 加固）
     *
     * 背景：内置页挂在 **api 应用自身**（如 `/api/Debug/index`），它继承应用骨架的 Common（无任何认证），
     * 且应用中间件只挂 Cors/ApiLog（JwtAuth 仅别名、需控制器显式挂载）。若开关仅回落 `app_debug`，
     * 则"生产 APP_DEBUG=true（或开发机暴露到公网）"时，任何能访问该域名者可：① 直接调 send 执行删除类动作；
     * ② 调 token 签发任意 uid 的 JWT —— 实测无需任何凭据即可拿到 token。
     *
     * 故内置页额外要求：
     *   - **本机访问**（127.0.0.1 / ::1）：沿用 isEnabled（开发机开箱可用）
     *   - **远程访问**：必须**显式**配置 `api_debug_enable=1`（应用 config 或全局 my 配置），否则拒绝
     *
     * （sys 后台「API 调试台」不适用本限制：它已在 Admin 登录 + 节点权限之后。）
     */
    public static function assertEmbeddedEnabled($appId): void
    {
        self::assertEnabled($appId);
        if (!self::isLocalRequest() && !self::hasExplicitEnable($appId)) {
            throw new \RuntimeException(
                'API 调试页仅允许本机访问；如需远程调试，请在应用 config 显式设置 api_debug_enable=1（并自行确保访问可控）'
            );
        }
    }

    // ============================================================
    // 清单
    // ============================================================

    /**
     * api 应用清单（app_type=2，软删自动排除）
     * 每项附 enabled：该应用的调试开关状态（应用级 api_debug_enable > 全局 > app_debug）
     * @return array<int,array{app_id:string,name:string,app_dir:string,domain:string,status:int,enabled:bool}>
     */
    public static function listApps(): array
    {
        $rows = ApplicationModel::where('app_type', self::APP_TYPE_API)
            ->order('app_id asc')
            ->field('app_id,name,app_dir,domain,status')
            ->select()
            ->toArray();

        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'app_id'   => (string) $r['app_id'],
                'name'     => (string) $r['name'],
                'app_dir'  => (string) $r['app_dir'],
                'domain'   => (string) ($r['domain'] ?? ''),
                'status'   => (int) $r['status'],
                'enabled'  => self::isEnabledByDir((string) $r['app_dir']),
            ];
        }
        return $out;
    }

    /**
     * 按应用目录反查 api 应用上下文（2026-09-14，管理首页 / 调试页共用）
     *
     * 应用身份**只按当前应用目录**（`app('http')->getName()`）反查，**不接受前端指定**（防越权）。
     *
     * @param string $appDir 应用目录（cd_application.app_dir）
     * @return array{app_id:string,app_dir:string,name:string}
     * @throws \RuntimeException 未登记 / 非 api 类型
     */
    public static function appContextByDir(string $appDir): array
    {
        $app = ApplicationModel::where('app_dir', $appDir)->find();
        if (!$app) {
            throw new \RuntimeException('当前应用未在 cd_application 登记（app_dir=' . $appDir . '），无法确定应用上下文');
        }
        if ((int) $app['app_type'] !== self::APP_TYPE_API) {
            throw new \RuntimeException('当前应用不是 api 类型（app_type=' . (int) $app['app_type'] . '），不提供该页面');
        }
        return [
            'app_id'  => (string) $app['app_id'],
            'app_dir' => (string) $appDir,
            'name'    => (string) $app['name'],
        ];
    }

    /**
     * api 应用运行概览（管理首页：接口清单 + 调用量 + 最近错误）
     *
     * 数据来源（两处都与既有链路同源，不新增采集）：
     *   - 接口清单：`buildInterfaces()`（cd_menu × cd_action，与调试台/清单页完全一致）；
     *   - 调用量与错误：`cd_log`（`application_name` = 应用目录）——
     *     写操作由骨架 `middleware/ApiLog` 记录（type=2），异常日志由 `listen\ExceptionLog` 记录（errmsg 非空）；
     *     Log 为 SoftDelete 模型，自动排除软删行。
     *
     * @param $appId 应用 ID（须为 api 类型）
     * @param int $days  统计窗口天数（1~90）
     * @return array{app:array,days:int,interfaces:array,calls:int,errors:int,recent_calls:array,recent_errors:array}
     */
    public static function stats($appId, int $days = 7): array
    {
        $app    = self::getApp($appId);
        $appDir = (string) $app['app_dir'];
        $days   = max(1, min(90, $days));
        $since  = time() - $days * 86400;

        $ifaces = self::buildInterfaces($appId);

        $calls  = LogModel::where('application_name', $appDir)->where('create_time', '>=', $since)->count();
        $errors = LogModel::where('application_name', $appDir)
            ->where('create_time', '>=', $since)
            ->whereNotNull('errmsg')->where('errmsg', '<>', '')
            ->count();

        // 最近记录（错误/调用共用同一取数口径，仅过滤条件不同）
        $recent = static function (bool $onlyError) use ($appDir, $since): array {
            $query = LogModel::where('application_name', $appDir)
                ->where('create_time', '>=', $since)
                ->field('id,controller_name,action_name,url,username,ip,errmsg,create_time')
                ->order('id desc')
                ->limit(10);
            if ($onlyError) {
                $query->whereNotNull('errmsg')->where('errmsg', '<>', '');
            }
            $rows = $query->select()->toArray();
            return array_map(static fn(array $r): array => [
                'id'     => (string) $r['id'],
                'path'   => '/' . trim((string) $r['controller_name']) . '/' . trim((string) $r['action_name']),
                'url'    => (string) ($r['url'] ?? ''),
                'user'   => (string) ($r['username'] ?? ''),
                'ip'     => (string) ($r['ip'] ?? ''),
                'errmsg' => (string) ($r['errmsg'] ?? ''),
                'time'   => (int) $r['create_time'],
            ], $rows);
        };

        return [
            'app'        => [
                'app_id'  => (string) $app['app_id'],
                'name'    => (string) $app['name'],
                'app_dir' => $appDir,
                'domain'  => (string) ($app['domain'] ?? ''),
            ],
            'days'       => $days,
            'interfaces' => [
                'total'       => (int) ($ifaces['total'] ?? 0),
                'controllers' => count($ifaces['groups'] ?? []),
            ],
            'calls'         => (int) $calls,
            'errors'        => (int) $errors,
            'recent_calls'  => $recent(false),
            'recent_errors' => $recent(true),
        ];
    }

    /**
     * 组装指定 api 应用的接口清单（菜单分组 × 动作 → 接口项）
     *
     * 过滤规则：
     *   - 菜单：app_id 匹配、`menu_type=module`、`controller_name` 非空且非 `-`（纯容器菜单跳过）；
     *     命中排除清单的整菜单（`config('apidebug.exclude_menus')`）跳过
     *   - 动作：`action_name` 非空；命中排除清单的节点（`config('apidebug.exclude_nodes')`）跳过
     *   - 排除清单写在 `config/apidebug.php`（口径 = "为授权登记、但不是对外接口"的控制台页等；
     *     见该文件头注释：为什么用配置文件而不是给动作加元数据标记）
     *   - 参数建议：该菜单 cd_field.is_post=1 的字段 + list 动作附公共 page/limit
     *
     * @param $appId   应用 ID
     * @param string $keyword 关键字（菜单标题/动作名/路径，不区分大小写）
     */
    public static function buildInterfaces($appId, string $keyword = ''): array
    {
        $app = self::getApp($appId);

        // 排除清单（config/apidebug.php）：归一为小写节点串后比较，避免大小写/写法差异漏配
        $excludeNodes = self::normalizeNodeKeys((array) config('apidebug.exclude_nodes', []));
        $excludeMenus = self::normalizeNodeKeys((array) config('apidebug.exclude_menus', []));

        $menus = MenuModel::where('app_id', $appId)
            ->where('menu_type', 'module')
            ->order('sortid asc, menu_id asc')
            ->field('menu_id,title,controller_name,table_id,status,sortid')
            ->select()
            ->toArray();

        $menuIds = [];
        $menuMap = [];
        foreach ($menus as $m) {
            $ctrl = trim((string) ($m['controller_name'] ?? ''));
            // 纯容器菜单（controller_name='-'）与空控制器名不产出接口
            if ($ctrl === '' || $ctrl === '-') {
                continue;
            }
            // 整菜单排除（节点串去掉末段动作：`应用目录/控制器`）
            $menuNode = self::menuNodeOf($app['app_dir'], $ctrl);
            if ($menuNode !== '' && in_array($menuNode, $excludeMenus, true)) {
                continue;
            }
            $menuIds[] = (string) $m['menu_id'];
            $menuMap[(string) $m['menu_id']] = $m;
        }

        if (empty($menuIds)) {
            return ['app' => $app, 'groups' => [], 'total' => 0, 'note' => '该应用下没有可用菜单（menu_type=module 且控制器名有效）'];
        }

        $actions = ActionModel::whereIn('menu_id', $menuIds)
            ->order('sortid asc, id asc')
            ->field('id,menu_id,type,action_name,name,request_method,sortid,input_schema')
            ->select()
            ->toArray();

        $fields = FieldModel::whereIn('menu_id', $menuIds)
            ->where('is_post', 1)
            ->order('sortid asc, id asc')
            ->field('id,menu_id,field,name,type,not_empty,default_value,config,sql')
            ->select()
            ->toArray();

        // 字段按菜单归组（参数建议用）
        $fieldMap = [];
        foreach ($fields as $f) {
            $fieldMap[(string) $f['menu_id']][] = $f;
        }

        $kw = mb_strtolower(trim($keyword), 'UTF-8');
        $groups = [];
        $total = 0;

        foreach ($menuIds as $menuId) {
            $menu = $menuMap[$menuId];
            $ctrl = (string) $menu['controller_name'];
            $items = [];
            // 该控制器的 apidoc 说明（每控制器解析一次，键为小写方法名；无注释则空数组）
            $docs = self::parseControllerDocs((string) $app['app_dir'], $ctrl);

            foreach ($actions as $a) {
                // 两侧统一转字符串：menu_id 可为 ULID（2026-09-24），只转一侧会让 `!==` 恒真
                if ((string) $a['menu_id'] !== (string) $menuId) {
                    continue;
                }
                $actionName = trim((string) ($a['action_name'] ?? ''));
                if ($actionName === '') {
                    continue;
                }
                // 排除清单（config/apidebug.php）：命中的节点不进清单（2026-09-20 P-007 修）。
                // 现存排除项 = api 应用骨架自带的**会话轨控制台页**（管理首页 / 接口清单 / 接口调试）：
                // 它们为了"权限节点可授权"必须登记进 cd_menu × cd_action（docs/api-auth-design.md §4），
                // 但不是对外可调用接口。排除只作用于**本清单**（调试台/内置清单页/管理首页统计三处同源），
                // 权限节点派生与授权页不读本配置 ⇒ 授权不受影响。
                $node = node_url((string) $app['app_dir'], $ctrl, $actionName);
                if (in_array(strtolower($node), $excludeNodes, true)) {
                    continue;
                }
                // 接口路径用 URL 形态（多级控制器 Sys/Goods → Sys.Goods），与 TP 路由/侧栏一致
                $path = '/' . $app['app_dir'] . '/' . str_replace('/', '.', $ctrl) . '/' . $actionName;
                $name = trim((string) ($a['name'] ?? '')) ?: $actionName;

                // 关键字过滤：菜单标题 / 动作名 / 方法名 / 路径
                if ($kw !== '') {
                    $hay = mb_strtolower(($menu['title'] ?? '') . ' ' . $name . ' ' . $actionName . ' ' . $path, 'UTF-8');
                    if (mb_strpos($hay, $kw) === false) {
                        continue;
                    }
                }

                $type = (int) $a['type'];
                $items[] = [
                    'action_id'   => (string) $a['id'],
                    'type'        => $type,
                    'action_name' => $actionName,
                    'name'        => $name,
                    'method'      => self::actionMethod($a),
                    'path'        => $path,
                    // 权限节点：与上面排除比对同源（多级控制器点号归一后与后端校验同源）
                    'node'        => $node,
                    'danger'      => self::isDangerous($type) ? 1 : 0,
                    'params'      => self::buildParams($type, $fieldMap[$menuId] ?? []),
                    // 入参合约（cd_action.input_schema 轻量子集，D 批）：非空时前端参数区按合约渲染
                    'contract'    => self::parseContract($a['input_schema'] ?? null),
                    // 接口说明（控制器 @api 注释解析结果）：调试台「接口说明」Tab 展示，无注释为 null
                    'doc'         => $docs[strtolower($actionName)] ?? null,
                ];
                $total++;
            }

            if (empty($items)) {
                continue;
            }

            $groups[] = [
                'menu_id'    => $menuId,
                'title'      => (string) ($menu['title'] ?? ''),
                'controller' => $ctrl,
                'table_id'   => (string) ($menu['table_id'] ?? ''),
                'items'      => $items,
            ];
        }

        $out = ['app' => $app, 'groups' => $groups, 'total' => $total];
        if ($total === 0) {
            // 空清单也要说明白"为什么空"（前端在空态文案后追加本 note，见 gtsys-apidebug.js 空态分支）：
            // 否则用户看到"共 0 个接口"会误判成清单坏了（P-007 现场的观感就是这么来的）
            $out['note'] = '该应用未登记可对外调用的业务接口菜单/动作；'
                . '按 config/apidebug.php 的排除清单（api 应用自带控制台页等）不计入，'
                . '未登记的接口可用「自定义请求」直接调用。';
        }
        return $out;
    }

    /**
     * 归一排除清单：统一小写、去空白，空项丢弃（`config/apidebug.php` 的 exclude_nodes / exclude_menus）
     *
     * 写法与 `node_url()` 同源（`应用目录/控制器/动作`，多级控制器用 `.`），故比较前只需转小写；
     * 大小写不敏感是刻意的：控制器/应用目录在库里大小写都可能被人工改动，漏配等于静默失效。
     *
     * @param array $list 配置原文数组
     * @return string[] 归一小写后的节点串
     */
    private static function normalizeNodeKeys(array $list): array
    {
        $out = [];
        foreach ($list as $one) {
            $key = strtolower(trim((string) $one));
            if ($key !== '') {
                $out[] = $key;
            }
        }
        return $out;
    }

    /** 菜单级节点串（`应用目录/控制器`，用于 exclude_menus 比较）：与清单项 node 同源，去掉末段动作 */
    private static function menuNodeOf(string $appDir, string $ctrl): string
    {
        $node = node_url($appDir, $ctrl, 'x');   // 末段占位，仅借用 node_url 的控制器归一
        $pos  = strrpos($node, '/');
        return $pos === false ? '' : substr($node, 0, $pos);
    }

    /**
     * 动作的 HTTP 方法：cd_action.request_method 为空时回落 post；
     * view(5)/export(6) 恒为 get（与 sysaction 默认一致，防脏数据把只读动作配成写方法）
     */
    private static function actionMethod(array $action): string
    {
        $type = (int) ($action['type'] ?? 0);
        if (in_array($type, [5, 6], true)) {
            return 'GET';
        }
        $m = strtoupper(trim((string) ($action['request_method'] ?? '')));
        return in_array($m, self::ALLOW_METHODS, true) ? $m : 'POST';
    }

    /**
     * 危险动作判定（删除族）
     */
    private static function isDangerous(int $type): bool
    {
        return in_array($type, self::DANGER_TYPES, true);
    }

    /**
     * 解析 cd_action.input_schema 入参合约（轻量子集，契约见 docs/action-system-design.md §15.1）
     *
     * 返回 null 表示未配置/无可调试参数/非法 → 调用方回落到 cd_field 字段推导（零回归）。
     * 仅取调试端可构造的键；`source=config|session` 的参数是服务端配置项，标记出来由前端提示"调试端不可构造"。
     *
     * @param mixed $raw cd_action.input_schema 原文
     * @return array{source:string,route:string,params:array<int,array<string,mixed>>}|null
     */
    public static function parseContract($raw): ?array
    {
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }
        $schema = json_decode($raw, true);
        if (!is_array($schema) || $schema === [] || !isset($schema['params']) || !is_array($schema['params'])) {
            return null;
        }

        $params = [];
        foreach ($schema['params'] as $p) {
            if (!is_array($p)) {
                continue;
            }
            $field = trim((string) ($p['field'] ?? ''));
            if ($field === '') {
                continue;
            }
            $params[] = [
                'field'       => $field,
                'source'      => strtolower((string) ($p['source'] ?? 'body')),
                'type'        => strtolower((string) ($p['type'] ?? 'string')),
                'required'    => !empty($p['required']),
                'default'     => $p['default'] ?? null,
                'description' => (string) ($p['description'] ?? ''),
                'fallback'    => (string) ($p['fallback'] ?? ''),
            ];
        }
        if ($params === []) {
            return null;
        }

        return [
            'source' => strtolower((string) ($schema['source'] ?? '')),
            'route'  => (string) ($schema['route'] ?? ''),
            'params' => $params,
        ];
    }

    /**
     * 解析控制器源码里的 apidoc 注释（`@api` 块），供调试台「接口说明」Tab 展示
     *
     * 数据源与 Node 版 apidoc 工具**同源**（生成器注入 `@api/@apiDescription/@apiParam/@apiSuccess*`，
     * 见 docs/apidoc-generation.md），因此无需安装/构建文档站点即可就地查阅说明。
     * 安全：只读当前应用 controller 目录下的文件，应用目录与控制器名都做标识符白名单（防路径穿越）；
     * 文件不存在/无 `@api` 注释时返回空数组（调用方按"未生成接口说明"提示）。
     *
     * @param string $appDir     应用目录（cd_application.app_dir）
     * @param string $controller 控制器名（cd_menu.controller_name）
     * @return array<string,array> 键为**小写方法名**；无注释的方法不出现在结果里
     */
    private static function parseControllerDocs(string $appDir, string $controller): array
    {
        $dir  = trim($appDir, "/\\ \t");
        $ctrl = trim($controller);
        // 多级控制器（Sys/Goods，2026-09-15）：URL 段用点号、磁盘目录用斜杠，两种写法都归一为斜杠；
        // 段仍走严格白名单（逐段字母数字下划线），防路径穿越
        $ctrl = str_replace(['\\', '.'], '/', $ctrl);
        if ($dir === '' || $ctrl === ''
            || !preg_match('/^[A-Za-z0-9_]+$/', $dir)
            || !preg_match('#^[A-Za-z0-9_]+(/[A-Za-z0-9_]+)*$#', $ctrl)) {
            return [];
        }
        // 运行期容器实例就是 think\App（App::__construct 注册自身），故按 App 取基路径
        /** @var \think\App $app */
        $app  = Container::getInstance();
        $file = $app->getBasePath() . $dir
            . DIRECTORY_SEPARATOR . 'controller' . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $ctrl) . '.php';
        if (!is_file($file)) {
            return [];
        }
        $src = (string) file_get_contents($file);
        if ($src === '' || !str_contains($src, '@api ')) {
            return [];
        }

        // token 扫描：docblock 与 function 的位置（不依赖缩进/空行，避免正则误配到方法内的注释）
        $docs = [];
        $funcs = [];
        $tokens = token_get_all($src);
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $tok = $tokens[$i];
            if (!is_array($tok)) {
                continue;
            }
            if ($tok[0] === T_DOC_COMMENT) {
                $docs[] = ['text' => $tok[1], 'line' => (int) $tok[2]];
            } elseif ($tok[0] === T_FUNCTION) {
                // 取函数名：跳过空白与引用符，遇到 '(' 视为解析失败（匿名函数）
                // ⚠ 不能只认 T_STRING（2026-11-04 实测）：`public function list()` 里的 `list`
                //   是 PHP 语言结构（token 为 T_LIST），会被漏掉 ⇒ 名为 list 的接口永远读不到
                //   @api 说明（模板列表/访问列表/订单列表/预览记录四处同时中招）。
                //   改为按 token 文本是否合法标识符判定，关键字同形即可。
                for ($j = $i + 1; $j < $count; $j++) {
                    $next = $tokens[$j];
                    if ($next === '(') {
                        break;
                    }
                    if (is_array($next) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string) $next[1]) === 1) {
                        $funcs[] = ['name' => (string) $next[1], 'line' => (int) $next[2]];
                        break;
                    }
                }
            }
        }

        $out = [];
        $prevLine = 0;
        foreach ($funcs as $fn) {
            // 归属区间：上一个方法之后 ~ 本方法之前的所有 docblock（apidoc 块在前、实现说明块在后）
            foreach ($docs as $d) {
                if ($d['line'] <= $prevLine || $d['line'] >= $fn['line']) {
                    continue;
                }
                if (!str_contains($d['text'], '@api ')) {
                    continue;
                }
                $out[strtolower($fn['name'])] = self::parseApiDocBlock($d['text']);
                break; // 一个方法只取第一个 @api 块（生成器只在最前注入一个）
            }
            $prevLine = $fn['line'];
        }

        return $out;
    }

    /**
     * 解析单个 `@api` docblock 为结构化文档（apidoc 轻量子集）
     *
     * 覆盖：`@api`（方法/URL/标题）、`@apiGroup`、`@apiVersion`、`@apiDescription`（可多行）、
     * `@apiHeader`、`@apiParam`、`@apiSuccess`、`@apiSuccessExample` / `@apiErrorExample`（多行代码块）；
     * 其余 apidoc 标签（如 `@apiName`）忽略，`raw` 原样带回供"查看原文"。
     */
    private static function parseApiDocBlock(string $text): array
    {
        $doc = [
            'method'  => '', 'url' => '', 'title' => '', 'group' => '', 'version' => '',
            'description' => '', 'headers' => [], 'params' => [], 'success' => [],
            'success_example' => '', 'error_example' => '', 'raw' => $text,
        ];

        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $mode = ''; // 多行收集目标：description | success_example | error_example
        foreach ($lines as $raw) {
            // 去掉 docblock 的 /** */ 与每行前导 '*'
            $line = preg_replace('/^\s*\/\*\*/', '', $raw);
            $line = preg_replace('/\*\/\s*$/', '', (string) $line);
            $line = preg_replace('/^\s*\*\s?/', '', (string) $line);
            $line = rtrim((string) $line);

            if (str_starts_with(ltrim($line), '@')) {
                $mode = '';
                $tag = ltrim($line);
                // 注意：具体标签必须先判，且通用 `@api` 必须要求其后紧跟空白，
                // 否则 `@apiGroup` / `@apiSuccessExample` 等会被通用分支吞掉（实测踩过）
                if (preg_match('/^@apiGroup\s+(.+)$/u', $tag, $m)) {
                    $doc['group'] = trim($m[1]);
                } elseif (preg_match('/^@apiVersion\s+(.+)$/u', $tag, $m)) {
                    $doc['version'] = trim($m[1]);
                } elseif (preg_match('/^@apiDescription\s*(.*)$/u', $tag, $m)) {
                    $doc['description'] = trim($m[1]);
                    $mode = 'description';
                } elseif (str_starts_with($tag, '@apiHeader ') && !str_starts_with($tag, '@apiHeaderExample')) {
                    $f = self::parseApiDocField($tag, '@apiHeader');
                    if ($f !== null) {
                        $doc['headers'][] = $f;
                    }
                } elseif (str_starts_with($tag, '@apiParam ') && !str_starts_with($tag, '@apiParamExample')) {
                    $f = self::parseApiDocField($tag, '@apiParam');
                    if ($f !== null) {
                        $doc['params'][] = $f;
                    }
                } elseif (str_starts_with($tag, '@apiSuccess ') && !str_starts_with($tag, '@apiSuccessExample')) {
                    $f = self::parseApiDocField($tag, '@apiSuccess');
                    if ($f !== null) {
                        $doc['success'][] = $f;
                    }
                } elseif (str_starts_with($tag, '@apiSuccessExample')) {
                    $mode = 'success_example';
                } elseif (str_starts_with($tag, '@apiErrorExample')) {
                    $mode = 'error_example';
                } elseif (preg_match('/^@api\s+\{?\s*([A-Za-z]+)\s*\}?\s+(\S+)\s*(.*)$/u', $tag, $m)) {
                    $doc['method'] = strtoupper($m[1]);
                    $doc['url']    = $m[2];
                    $doc['title']  = trim($m[3]);
                }
                continue;
            }

            if ($mode !== '') {
                $doc[$mode] = ($doc[$mode] === '' ? '' : $doc[$mode] . "\n") . $line;
            }
        }

        foreach (['description', 'success_example', 'error_example'] as $k) {
            $doc[$k] = trim((string) $doc[$k]);
        }

        return $doc;
    }

    /**
     * 解析 apidoc 的字段行：`{Type} [name=default] 说明` / `{Type} name 说明`
     *
     * 方括号 = 可选（apidoc 约定）；示例行里的字段名做标识符白名单，非法时原样当说明处理。
     */
    private static function parseApiDocField(string $line, string $tag): ?array
    {
        $rest = trim(mb_substr($line, mb_strlen($tag)));
        if ($rest === '') {
            return null;
        }
        $type = 'String';
        if (preg_match('/^\{\s*([^}]*)\}/', $rest, $m)) {
            $type = trim($m[1]) !== '' ? trim($m[1]) : 'String';
            $rest = trim(substr($rest, strlen($m[0])));
        }
        // 名称：可带 [ ] 与 = 默认值；只接受标识符（含 `name[]` 数组写法，方括号不能进名称本身）
        $name = '';
        $default = '';
        $desc = $rest;
        if (preg_match('/^\[?\s*([A-Za-z_][A-Za-z0-9_\.]*)(\[\])?\s*(?:=\s*([^\]]*))?\]?/', $rest, $m)) {
            $name    = $m[1] . (isset($m[2]) ? $m[2] : '');
            $default = isset($m[3]) ? trim($m[3]) : '';
            $desc    = trim(substr($rest, strlen($m[0])));
        }

        return [
            'type'     => $type,
            'name'     => $name,
            'required' => !str_starts_with(ltrim($rest), '['),
            'default'  => $default,
            'desc'     => $desc,
        ];
    }

    /**
     * 参数建议：list 动作附公共 page/limit，其余按 cd_field.is_post=1 字段生成
     */
    private static function buildParams(int $actionType, array $fields): array
    {
        $out = [];
        if ($actionType === 1) {
            $out[] = ['field' => 'page', 'name' => '页码', 'type' => 2, 'required' => false, 'default' => '1', 'options' => []];
            $out[] = ['field' => 'limit', 'name' => '每页条数', 'type' => 2, 'required' => false, 'default' => '20', 'options' => []];
        }
        foreach ($fields as $f) {
            $out[] = [
                'field'    => (string) $f['field'],
                'name'     => (string) ($f['name'] ?? '') ?: (string) $f['field'],
                'type'     => (int) ($f['type'] ?? 1),
                'required' => !empty($f['not_empty']),
                'default'  => (string) ($f['default_value'] ?? ''),
                'options'  => self::fieldOptions($f['config'] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * 从 cd_field.config 提取下拉/单选选项（JSON 形态才解析，其余返回空数组交由前端提示）
     */
    private static function fieldOptions($config): array
    {
        if (!is_string($config) || trim($config) === '') {
            return [];
        }
        $decoded = json_decode($config, true);
        if (!is_array($decoded)) {
            return [];
        }
        $opts = $decoded['options'] ?? ($decoded['data'] ?? null);
        if (!is_array($opts)) {
            return [];
        }
        $out = [];
        foreach ($opts as $k => $v) {
            // 数组键只可能是 int|string，故 $k 不必再判标量
            $out[] = ['value' => (string) $k, 'label' => is_scalar($v) ? (string) $v : ''];
        }
        return $out;
    }

    // ============================================================
    // 调试 token 签发
    // ============================================================

    /**
     * 本地签发调试 token（HS256）
     *
     * 用应用 config 的 jwt_* 键（缺省回落全局 my.*），claim 名为应用 config jwt_uid_field（默认 uid）。
     * 独立于 api 应用控制器实现（不引用 app\api\controller\Jwt，维持交付边界），直接使用 firebase/php-jwt。
     *
     * @return array{token:string,payload:array,expire_at:string,claim:string}
     */
    public static function signToken($appId, string $uid): array
    {
        $app = self::getApp($appId);
        $dir = $app['app_dir'];

        $secret = (string) app_cfg($dir, 'jwt_secret', config('my.jwt_secrect'));
        if (trim($secret) === '') {
            throw new \RuntimeException('应用未配置 jwt_secret（应用 config 或 my.jwt_secrect），无法签发调试 token');
        }
        $iss    = (string) app_cfg($dir, 'jwt_iss', config('my.jwt_iss'));
        $aud    = (string) app_cfg($dir, 'jwt_aud', config('my.jwt_aud'));
        $expire = (int) app_cfg($dir, 'jwt_expire', config('my.jwt_expire_time'));
        $claim  = (string) app_cfg($dir, 'jwt_uid_field', 'uid');
        $claim  = $claim !== '' ? $claim : 'uid';

        $now = time();
        $payload = [
            'iss'   => $iss,
            'aud'   => $aud,
            'iat'   => $now,
            'exp'   => $now + ($expire > 0 ? $expire : 86400),
            $claim  => $uid,
        ];

        try {
            $token = \Firebase\JWT\JWT::encode($payload, $secret, 'HS256');
        } catch (\DomainException $e) {
            // firebase/php-jwt v7 对 HS256 有密钥长度硬校验（≥ 256 位 = 32 字节），
            // 全局 my.jwt_secrect 默认仅 16 字节 → 必须落到应用 config 的 jwt_secret 上，否则签发必失败
            throw new \RuntimeException(sprintf(
                'jwt_secret 长度不足：firebase/php-jwt v7 要求 HS256 密钥至少 32 字节（当前 %d 字节）。'
                . '请在应用 config 配置足够长度的 jwt_secret（或调整全局 my.jwt_secrect）。',
                strlen($secret)
            ));
        }

        return [
            'token'     => $token,
            'payload'   => $payload,
            'claim'     => $claim,
            'expire_at' => date('Y-m-d H:i:s', $payload['exp']),
        ];
    }

    // ============================================================
    // 代理执行
    // ============================================================

    /**
     * 服务端代理执行调试请求
     *
     * 入参（$req）：
     *   app_id(int) path(string) method(string) query(array) headers(array)
     *   body_type(form|json|raw) body(string) timeout(int) confirm(bool)
     *   action_id(int, 可选：危险动作强校验依据) mode(auto|internal|http)
     *
     * 出参：http_code / headers / body / size / elapsed_ms / mode / curl / parsed / error / notes
     */
    /**
     * 对外只读判定：该 path 是否命中危险动作（删除族）
     *
     * 供控制器层做「删除族仅超管」的准入（IT-20261122-01-D）；
     * 服务层 proxy() 内仍保留 confirm 闸门，两层叠加做防御纵深。
     */
    public static function isDangerousPath($appId, string $path): bool
    {
        $type = self::resolvePathType($appId, $path);
        return $type !== null && self::isDangerous($type);
    }

    public static function proxy(array $req): array
    {
        $appId = (string) ($req['app_id'] ?? '');
        self::assertEnabled($appId);
        $app = self::getApp($appId);

        // ---- 入参规范化 ----
        $path = self::normalizePath((string) ($req['path'] ?? ''), $app['app_dir']);
        $method = strtoupper(trim((string) ($req['method'] ?? 'POST')));
        if (!in_array($method, self::ALLOW_METHODS, true)) {
            throw new \RuntimeException('不支持的请求方法：' . self::safeEcho($method));
        }
        $query   = self::normalizeParams($req['query'] ?? []);
        $headers = self::normalizeHeaders($req['headers'] ?? []);
        $bodyType = (string) ($req['body_type'] ?? 'form');
        if (!in_array($bodyType, ['form', 'json', 'raw', 'multipart'], true)) {
            $bodyType = 'form';
        }
        $body = (string) ($req['body'] ?? '');
        if (strlen($body) > self::MAX_BODY_BYTES) {
            throw new \RuntimeException('请求体超过上限（' . self::MAX_BODY_BYTES . ' 字节）');
        }
        $timeout = (int) ($req['timeout'] ?? 10);
        $timeout = max(1, min($timeout, self::MAX_TIMEOUT));
        $confirm = !empty($req['confirm']);

        // ---- 破坏性操作门槛（**按 path 反查元数据**判定，不信任调用方传参）----
        // 复查修复①（2026-09-14）：原实现只在调用方传了 action_id 时才校验 → 不传即可绕过
        //   （实测：不传 action_id/confirm 调软删接口，记录被真软删）；现权威判定为 path 反查。
        // 复查修复②：反查不到（未登记控制器名 / 菜单或动作已软删 / 自定义请求路径）时**不再静默放行写操作**
        //   —— 危险性未知的写请求同样要求显式确认；只读请求（GET/HEAD）保持放行以不误伤日常调试。
        $actionId = (string) ($req['action_id'] ?? '');
        $actionIdType = null;
        if ($actionId > 0) {
            // 传入 action_id 即校验归属（脏参数直接拒绝，避免与 path 判定混淆）
            $actionIdType = self::assertActionBelongsToApp($actionId, $appId);
        }
        $pathType = self::resolvePathType($appId, $path);
        $isDanger = $pathType !== null && self::isDangerous($pathType);
        if ($pathType === null && $actionIdType !== null) {
            // 路径反查不到时回落到调用方声明的动作类型
            $isDanger = self::isDangerous($actionIdType);
        }
        $unknownWrite = $pathType === null && !$isDanger
            && in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true);
        if (($isDanger || $unknownWrite) && !$confirm) {
            throw new \RuntimeException($isDanger
                ? '该动作属于危险操作（删除族），需二次确认后执行'
                : '该接口未在元数据中登记（或菜单/动作已删除），属未知写操作，需勾选确认后执行');
        }

        // ---- body → 提交参数 ----
        $post = [];
        $rawInput = '';
        if ($bodyType === 'json') {
            if (trim($body) !== '') {
                $decoded = json_decode($body, true);
                if (!is_array($decoded)) {
                    throw new \RuntimeException('请求体不是合法 JSON：' . json_last_error_msg());
                }
                $post = $decoded;
            }
        } elseif ($bodyType === 'form' || $bodyType === 'multipart') {
            // multipart 的表单字段同样以 urlencoded 串放在 body 里（文件另经 files 传入）
            if (trim($body) !== '') {
                parse_str($body, $post);
            }
        } else { // raw：原样提交（internal 模式无法伪造 php://input，见类注释限制说明）
            $rawInput = $body;
        }

        // ---- 执行（try 从 prepareFiles 之前开始：任何异常路径都要清理临时文件）----
        $fileBundle = ['files' => [], 'tmps' => []];
        $notes = [];
        $curl = '';
        $mode = self::resolveMode($app, (string) ($req['mode'] ?? 'auto'));
        $res = ['http_code' => 0, 'headers' => [], 'body' => '', 'size' => 0, 'error' => ''];
        $start = microtime(true);
        try {
            $fileBundle = self::prepareFiles($req['files'] ?? [], $bodyType === 'multipart');

            if ($mode === 'internal' && $bodyType === 'json') {
                $notes[] = '进程内模式：JSON 体已按 param 提交，控制器收到的 $this->_data 与真实请求等价（$request->isJson() 为 false 属预期）';
            }
            if ($mode === 'internal' && $bodyType === 'raw') {
                $notes[] = '进程内模式：原始体（raw）无法伪造 php://input，仅通过 getInput() 提供，可能不被控制器读取';
            }
            if ($mode === 'internal') {
                // 诚实告知（2026-09-14 复查 M1）：进程内调度无法中断执行，timeout 仅在 http 模式生效
                $notes[] = '进程内模式不适用超时参数（timeout 仅 http 模式生效）；被调接口若长时间阻塞会占用当前进程';
            }
            if ($bodyType === 'multipart') {
                $notes[] = 'multipart：文件以 base64 随 JSON 字段传入，服务端落临时文件后构造上传数据（'
                    . count($fileBundle['files']) . ' 个文件，执行后立即清理）；'
                    . 'curl 复现命令中的文件路径为占位，请替换为本地实际文件';
            }

            $curl = self::buildCurlCommand($app, $path, $method, $query, $post, $bodyType, $body, $headers, $rawInput, $fileBundle['files']);

            if ($mode === 'http') {
                $res = self::requestByHttp($app, $path, $method, $query, $post, $headers, $bodyType, $body, $timeout, $fileBundle['files']);
            } else {
                $res = self::dispatchInternal($app, $path, $method, $query, $post, $headers, $bodyType, $body, $rawInput, $timeout, $fileBundle['files']);
            }
            $res['error'] = '';
        } catch (\Throwable $e) {
            // 代理层失败（连接失败 / 应用不存在等）：不抛给页面，转为可读回执
            $res = ['http_code' => 0, 'headers' => [], 'body' => '', 'size' => 0, 'error' => $e->getMessage()];
        } finally {
            // 上传调试产生的临时文件必须清理（internal / http / 异常三条路径都要覆盖）
            self::cleanupFiles($fileBundle['tmps']);
        }

        // ---- 响应体截断（2026-09-14 复查 M2）----
        // 大表 list / 导出类接口会把整个响应塞进 JSON 回执，前端再整段渲染 → 内存与浏览器卡死。
        // 仅截断**展示用** body，size 仍是原始字节数，另置 truncated 标记 + notes 提示。
        [$res['body'], $res['truncated']] = self::truncateBody((string) ($res['body'] ?? ''));
        if ($res['truncated']) {
            $notes[] = '响应体超过 ' . self::MAX_RESPONSE_BYTES . ' 字节，已截断展示（完整大小见 size）';
        }

        $res['elapsed_ms'] = round((microtime(true) - $start) * 1000, 2);
        $res['mode']    = $mode;
        $res['curl']    = $curl;
        $res['parsed']  = self::tryDecodeJson((string) $res['body']);
        $res['notes']   = $notes;
        return $res;
    }

    /**
     * multipart 文件准备：把 base64 文件内容落到临时文件，返回可注入的内部结构
     *
     * 前端用 FileReader.readAsDataURL 的结果可直接放入 content_base64（自动剥离 dataURL 前缀）。
     * 执行结束后由调用方 cleanupFiles() 清理（proxy 的 finally）。
     *
     * @param mixed $raw      入参 files（[{field,name,content_base64}]）
     * @param bool  $required multipart 模式下至少需要 1 个文件
     * @return array{files:array<int,array<string,mixed>>,tmps:string[]}
     */
    private static function prepareFiles($raw, bool $required): array
    {
        $out = ['files' => [], 'tmps' => []];
        if (!is_array($raw) || $raw === []) {
            if ($required) {
                throw new \RuntimeException('multipart 模式至少需要选择 1 个文件');
            }
            return $out;
        }
        if (count($raw) > self::MAX_FILE_COUNT) {
            throw new \RuntimeException('文件数量超过上限（最多 ' . self::MAX_FILE_COUNT . ' 个）');
        }

        $dir = self::tempDir();
        $totalSize = 0;
        try {
            foreach ($raw as $i => $f) {
                if (!is_array($f)) {
                    throw new \RuntimeException('文件项格式非法（第 ' . ($i + 1) . ' 项）');
                }
                $field = trim((string) ($f['field'] ?? ''));
                $name  = basename(trim((string) ($f['name'] ?? '')));   // basename 防路径穿越
                $b64   = (string) ($f['content_base64'] ?? '');

                if ($field === '' || !preg_match('/^[A-Za-z0-9_\-\[\]]+$/', $field)) {
                    throw new \RuntimeException('文件字段名非法（第 ' . ($i + 1) . ' 项）');
                }
                if ($name === '') {
                    $name = 'upload.bin';
                }
                if (trim($b64) === '') {
                    throw new \RuntimeException('文件内容为空：' . self::safeEcho($name));
                }
                // 兼容 dataURL 形式（data:image/png;base64,xxxx）
                $pos = strpos($b64, 'base64,');
                if ($pos !== false) {
                    $b64 = substr($b64, $pos + 7);
                }
                $content = base64_decode(str_replace(' ', '+', $b64), true);
                if ($content === false) {
                    throw new \RuntimeException('文件内容不是合法 base64：' . $name);
                }
                $size = strlen($content);
                if ($size > self::MAX_FILE_BYTES) {
                    throw new \RuntimeException('文件超过上限（' . self::safeEcho($name) . '：' . $size . ' 字节 > ' . self::MAX_FILE_BYTES . '）');
                }
                // 合计上限（2026-09-14 复查 M3）：base64 膨胀后不得撞 PHP post_max_size
                $totalSize += $size;
                if ($totalSize > self::MAX_MULTIPART_TOTAL_BYTES) {
                    throw new \RuntimeException(
                        '文件合计超过上限（' . $totalSize . ' 字节 > ' . self::MAX_MULTIPART_TOTAL_BYTES . '；'
                        . 'base64 传输会放大约 1.34 倍，须低于 PHP post_max_size）'
                    );
                }

                $tmp = $dir . DIRECTORY_SEPARATOR . 'apidbg_' . bin2hex(random_bytes(8)) . '.tmp';
                if (file_put_contents($tmp, $content) === false) {
                    throw new \RuntimeException('临时文件写入失败：' . $name);
                }
                $out['tmps'][]  = $tmp;
                $out['files'][] = [
                    'field' => $field,
                    'name'  => $name,
                    'mime'  => self::guessMime($name),
                    'tmp'   => $tmp,
                    'size'  => $size,
                ];
            }
        } catch (\Throwable $e) {
            // 中途校验失败时，已落盘的临时文件必须回滚清理（否则泄漏在 runtime/apidbg 下）
            self::cleanupFiles($out['tmps']);
            throw $e;
        }
        return $out;
    }

    /** 临时目录（工作区 runtime/apidbg 下，保证可写且随项目清理） */
    private static function tempDir(): string
    {
        /** @var \think\App $app */
        $app = Container::getInstance();
        $dir = $app->getRootPath() . 'runtime' . DIRECTORY_SEPARATOR . 'apidbg';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        return $dir;
    }

    /** 清理上传调试产生的临时文件（proxy 的 finally 必须调用） */
    private static function cleanupFiles(array $tmps): void
    {
        foreach ($tmps as $t) {
            if (is_string($t) && $t !== '' && is_file($t)) {
                @unlink($t);
            }
        }
    }

    /**
     * 响应体展示截断（纯函数，便于单测）
     * @return array{0:string,1:bool} [截断后的 body, 是否发生了截断]
     */
    private static function truncateBody(string $body): array
    {
        if (strlen($body) > self::MAX_RESPONSE_BYTES) {
            return [substr($body, 0, self::MAX_RESPONSE_BYTES), true];
        }
        return [$body, false];
    }

    /**
     * 错误消息回显用户输入前的转义（2026-09-14 复查加固）
     *
     * 调试台的错误消息会经前端 `layer.msg` 渲染，而 layer 按 HTML 插入 → 若直接回显未校验的方法名/文件名
     * （可含 `<img onerror=…>` 之类），会形成注入点。统一走本方法转义 + 截断（80 字符）。
     */
    private static function safeEcho(string $s): string
    {
        return htmlspecialchars(mb_substr($s, 0, 80), ENT_QUOTES, 'UTF-8');
    }

    /** 按扩展名粗判 MIME（够 api 骨架的 fileExt/fileSize 校验即可） */
    private static function guessMime(string $name): string
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        return match ($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png'  => 'image/png',
            'gif'  => 'image/gif',
            'webp' => 'image/webp',
            'bmp'  => 'image/bmp',
            'mp4'  => 'video/mp4',
            'pdf'  => 'application/pdf',
            'txt'  => 'text/plain',
            default => 'application/octet-stream',
        };
    }

    /**
     * 路径规范化与越权防护：仅允许站内相对路径，且首段必须是目标应用目录
     */
    private static function normalizePath(string $path, string $appDir): string
    {
        $path = trim($path);
        if ($path === '') {
            throw new \RuntimeException('接口路径不能为空');
        }
        // 拒绝协议头 / 用户信息 / 上跳 / 反斜杠（SSRF 与越权的基础防护）
        if (strpos($path, '://') !== false || strpos($path, '@') !== false
            || strpos($path, '..') !== false || strpos($path, '\\') !== false) {
            throw new \RuntimeException('接口路径只允许站内相对路径');
        }
        $path = '/' . ltrim($path, '/');
        // 允许 `.`：多级控制器的层级分隔符（如 /api/Sys.Goods/index，见知识库 §41）。
        // 路径穿越不靠字符类兜底——上面已显式拒绝 `..`；此处放行单点不会产生越权路径
        // （`/api/Sys.Goods/../index` 因含 `..` 仍被拒）。
        if (!preg_match('#^/[A-Za-z0-9_\-/.]+$#', $path)) {
            throw new \RuntimeException('接口路径含非法字符（仅允许字母数字、下划线、短横线、斜杠与多级控制器的点号）');
        }
        $segments = array_values(array_filter(explode('/', $path), static fn($v) => $v !== ''));
        if (empty($segments) || $segments[0] !== $appDir) {
            throw new \RuntimeException('接口路径必须以当前应用目录开头：/' . $appDir);
        }
        // 段数校验前置（2026-09-14 复查）：路径须形如 /{应用目录}/{控制器}/{方法}。
        // 放在校验层而不是留给 dispatchInternal 抛错——后者会被代理的 catch 收成 {code:0,data.error}，
        // 只看 code 的调用方会误判成功。
        if (count($segments) < 3) {
            throw new \RuntimeException('接口路径需形如 /{应用目录}/{控制器}/{方法}：' . self::safeEcho($path));
        }
        return $path;
    }

    /**
     * 参数规范化：仅接受标量/标量数组（防嵌套结构注入）
     */
    private static function normalizeParams($raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $k => $v) {
            if (is_array($v)) {
                $out[$k] = array_values(array_filter($v, static fn($x) => is_scalar($x) || $x === null));
            } elseif (is_scalar($v) || $v === null) {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    /**
     * 请求头规范化：值只允许标量；键名做基本约束
     */
    private static function normalizeHeaders($raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $k => $v) {
            if (!is_string($k) || !is_scalar($v)) {
                continue;
            }
            $k = trim($k);
            if ($k === '' || !preg_match('/^[A-Za-z0-9\-_]+$/', $k)) {
                continue;
            }
            // 传输语义类头一律忽略（Host 会改变目标虚拟主机/HTTP_HOST，Content-Length 等与 curl 冲突）
            if (in_array(strtolower($k), self::HEADER_BLOCKLIST, true)) {
                continue;
            }
            $out[$k] = (string) $v;
        }
        return $out;
    }

    /**
     * 按接口路径反查动作类型（危险校验的**权威来源**；未登记/软删/路径无法解析时返回 null）
     *
     * 为什么不用调用方传的 action_id：调用方可以不传（或不传对）该参数，从而让"危险动作二次确认"形同虚设。
     * 实测（2026-09-14 复查）：不传 action_id、直接 POST path=/api/VerifyGoods/delete 时记录被真软删。
     * 故按 path = `/{app_dir}/{controller}/{action_name}` 反查 cd_menu × cd_action.type 判定。
     *
     * **控制器/方法名归一（2026-09-14 复查加固）**：TP 路由的 `url_convert` 会把 `verify_goods`、
     * `Verify-Goods` 等写法经 `Str::studly` 归一成 `VerifyGoods`（实测 `/api/verify_goods/index` 能命中
     * 同一控制器）→ 若反查只做大小写归一，**分隔符变体即可绕过危险判定**（实测：`/api/verify_goods/delete`
     * 未带 confirm 也执行了删除）。故两侧统一按"去掉 `-`/`_` + 转小写"归一比较。
     *
     * 保守策略：同一应用下多菜单共用同一控制器名时，**任一**匹配动作属危险族即判危险（宁可多确认，不可漏拦）。
     */
    private static function resolvePathType($appId, string $path): ?int
    {
        [$controller, $actionName] = self::splitPath($path);
        if ($controller === '' || $actionName === '') {
            return null;
        }
        $needleCtrl = self::normalizeRouteName($controller);
        $needleAction = self::normalizeRouteName($actionName);

        // 菜单/动作在 PHP 侧归一比较（避免依赖数据库排序规则，也能正确处理分隔符变体）
        $menus = MenuModel::where('app_id', $appId)->field('menu_id,controller_name')->select()->toArray();
        $menuIds = [];
        foreach ($menus as $m) {
            if (self::normalizeRouteName((string) $m['controller_name']) === $needleCtrl) {
                $menuIds[] = (string) $m['menu_id'];
            }
        }
        if ($menuIds === []) {
            return null;
        }

        $actions = ActionModel::whereIn('menu_id', $menuIds)->field('action_name,type')->select()->toArray();
        $matchedTypes = [];
        foreach ($actions as $a) {
            if (self::normalizeRouteName((string) $a['action_name']) === $needleAction) {
                $matchedTypes[] = (int) $a['type'];
            }
        }
        if ($matchedTypes === []) {
            return null;
        }
        // 多菜单命中时：任一危险即返回该危险类型（保守）
        foreach ($matchedTypes as $t) {
            if (self::isDangerous($t)) {
                return $t;
            }
        }
        return $matchedTypes[0];
    }

    /**
     * 路由名归一：去 `-`/`_`/`.`/`/` + 转小写（与 TP `url_convert` + `Str::studly` 的可达写法对齐）
     *
     * 点号与斜杠都是**层级分隔符**（多级控制器 `Sys/Goods` 与 URL 形态 `Sys.Goods` 等价，
     * 见 vendor/topthink/framework/src/think/route/dispatch/Controller.php），
     * 不归一会让 `/api/Sys/Goods/delete` 与库中 `Sys/Goods` 反查失败 → 危险动作判定失效。
     */
    private static function normalizeRouteName(string $name): string
    {
        return strtolower(str_replace(['-', '_', '.', '/'], '', trim($name)));
    }

    /**
     * 拆分接口路径为 [控制器, 方法名]（2026-09-14 复查抽出为纯函数，便于单测）
     *
     * 路径约定 `/{app_dir}/{controller}/{action}`，其中 **controller 可以是多级**（如 `Cms/Article`，
     * `cd_menu.controller_name` 允许带斜杠）。故按"首段=应用目录、末段=方法名、中间全部=控制器"拆分——
     * 早期实现取 `segments[1]` 作控制器，多级控制器下会判错（危险判定随之失效）。
     *
     * @return array{0:string,1:string} 无法拆分（段数 <3）时返回 ['', '']
     */
    private static function splitPath(string $path): array
    {
        $segments = array_values(array_filter(explode('/', $path), static fn($v) => $v !== ''));
        if (count($segments) < 3) {
            return ['', ''];
        }
        $actionName = (string) array_pop($segments);   // 末段 = 方法名
        array_shift($segments);                        // 首段 = 应用目录
        return [implode('/', $segments), $actionName]; // 中间段 = 控制器（支持多级）
    }

    /**
     * 校验动作归属于指定应用，返回其类型（自定义请求路径的兜底判定用）
     */
    private static function assertActionBelongsToApp($actionId, $appId): int
    {
        $action = ActionModel::find($actionId);
        if (!$action) {
            throw new \RuntimeException('动作不存在或已删除（action_id=' . $actionId . '）');
        }
        $menu = MenuModel::find((string) $action['menu_id']);
        // 两侧统一转字符串：app_id 可为 ULID（2026-09-24）
        if (!$menu || (string) $menu['app_id'] !== (string) $appId) {
            throw new \RuntimeException('动作不属于当前应用，拒绝执行');
        }
        return (int) $action['type'];
    }

    /**
     * 执行模式判定：
     *   - 显式指定 internal/http 时照用
     *   - auto：应用配了 domain 且与当前站点 host 不同 → http（远程域名）；
     *     否则 internal（同站点；本机 php think run 单进程下 http 回环会自锁，必须内部调度）
     */
    private static function resolveMode(array $app, string $mode): string
    {
        $mode = strtolower(trim($mode));
        if (in_array($mode, ['internal', 'http'], true)) {
            return $mode;
        }
        $domain = trim((string) ($app['domain'] ?? ''));
        if ($domain !== '') {
            // 用 host:port 比较（2026-09-14 复查 L5）：只比 host 会把 127.0.0.1:8080 与 127.0.0.1 误判为同站点
            // → 该走 http 的远程/异端口目标被错误地用 internal 调度。
            if (self::hostKey($domain) !== self::hostKey((string) request()->domain())) {
                return 'http';
            }
        }
        return 'internal';
    }

    /**
     * 站点标识 host:port（缺省端口按 scheme 补全）——判断"目标是否与当前站点同源"
     */
    private static function hostKey(string $url): string
    {
        $url = strpos($url, '://') === false ? 'http://' . $url : $url;
        $host = (string) (parse_url($url, PHP_URL_HOST) ?? '');
        $port = parse_url($url, PHP_URL_PORT);
        if (!$port) {
            $port = parse_url($url, PHP_URL_SCHEME) === 'https' ? 443 : 80;
        }
        return strtolower($host) . ':' . $port;
    }

    /**
     * 进程内调度执行子请求
     *
     * 隔离手段：保存当前容器实例 → new think\App 执行子请求（Http::run 会触发 HttpRun 事件，
     * think-multi-app 通过该事件挂载 MultiApp 中间件，按 pathinfo 首段切换到目标应用）→ finally 恢复容器。
     * TP8 的 Facade 无静态实例缓存（每次经 Container::getInstance() 解析），故恢复容器即可完全隔离。
     */
    private static function dispatchInternal(
        array $app,
        string $path,
        string $method,
        array $query,
        array $post,
        array $headers,
        string $bodyType,
        string $body,
        string $rawInput,
        int $timeout,
        array $files = []
    ): array {
        /** @var \think\App $origin */
        $origin = Container::getInstance();
        $rootPath = $origin->getRootPath();

        // 记录全局错误处理状态：子 App 的 initialize() 会重新注册 error/exception handler，
        // 且 api 应用骨架 common.php 声明了 error_reporting(0)，不恢复会污染当前请求的后续行为
        // （实测：不恢复会让测试框架自身的 deprecation 被转成致命异常）
        $prevErrorHandler = set_error_handler(static fn() => false);
        restore_error_handler();
        $prevExceptionHandler = set_exception_handler(null);
        restore_exception_handler();
        $prevErrorReporting = error_reporting();

        // internal 模式统一以 param（表单语义）提交：控制器取参走 param()（骨架已不按 isJson() 分流、
        // 也不直读 php://input），与真实请求等价；若声明 application/json 反而可能读到外层请求的原始体。
        // multipart 时声明 multipart（上传接口读原生 $_FILES，见下方超全局覆盖逻辑）。
        $boundary = '----gtsysApiDebug' . substr(md5((string) microtime(true)), 0, 16);
        $contentType = $files !== []
            ? 'multipart/form-data; boundary=' . $boundary
            : 'application/x-www-form-urlencoded';
        $sendHeaders = $headers;
        $sendHeaders['Content-Type'] = $contentType;

        $request = new Request();
        $request->setMethod($method);
        // pathinfo 需**剥离应用目录首段**：下面显式 name() 目标应用后，MultiApp 走"绑定应用"分支
        // （见 MultiApp::parseMultiApp：$appName 非空即 setBind()，不再按 pathinfo 首段识别应用）。
        // 若不剥离，路由会把应用目录当成控制器名（实测报 controller not exists）。
        $prefix = '/' . $app['app_dir'];
        $subPathinfo = ltrim(substr($path, strlen($prefix)), '/');
        if ($subPathinfo === '') {
            throw new \RuntimeException('接口路径缺少控制器/方法：' . $path);
        }
        $request->setPathinfo($subPathinfo);
        if (in_array($method, ['GET', 'HEAD'], true)) {
            $request->withGet($query);
            $request->withPost([]);
        } else {
            $request->withGet($query);
            $request->withPost($post);
        }
        // 上传调试：api 骨架的上传接口读**原生 $_FILES**（如 Base::upload 的 `if(!$_FILES)`），
        // 进程内调度下必须**临时覆盖超全局**并同步 withFiles（TP 的 Request::file() 读 $this->file），
        // 否则控制器收不到文件；执行后在 finally 恢复原值。
        $prevFiles = $_FILES;
        // 覆盖动作与 new App 都放进 try（2026-09-14 复查 L1）：否则 new App / http->name 抛错时
        // $_FILES 会残留在"指向随后被清理的临时文件"的状态上，污染当前请求后续代码。
        $httpCode = 0;
        $respHeaders = [];
        $bodyStr = '';
        try {
            if ($files !== []) {
                $globalFiles = [];
                foreach ($files as $f) {
                    // 注意：这里必须传 **$_FILES 风格数组**，不能直接传 UploadedFile 对象——
                    // TP 的 Request::dealUploadFile() 会先执行 `is_array($file['name'])`（按数组下标访问），
                    // 对象会直接抛 "Cannot use object of type think\file\UploadedFile as array"（实测）。
                    $globalFiles[$f['field']] = [
                        'name'     => $f['name'],
                        'type'     => $f['mime'],
                        'tmp_name' => $f['tmp'],
                        'error'    => 0,
                        'size'     => $f['size'],
                    ];
                }
                $_FILES = $globalFiles;
                $request->withFiles($globalFiles);
            }

            $request->withHeader($sendHeaders);
            $request->withServer([
                'REQUEST_METHOD' => $method,
                'REQUEST_URI'    => $path,
                'CONTENT_TYPE'   => $contentType,
                'REMOTE_ADDR'    => '127.0.0.1',
                'HTTP_HOST'      => (string) parse_url((string) request()->domain(), PHP_URL_HOST),
            ]);
            if ($rawInput !== '') {
                $request->withInput($rawInput);
            }

            $appInstance = new \think\App($rootPath);
            // 显式指定目标应用（勿删）：CLI 环境下 MultiApp 会把入口脚本名当作应用名
            // （argv[0] → _probe_x/phpunit 等），显式 name() 可让两种环境都正确落到目标应用；
            // 同时这也是"越权防护"的一环——应用名只能来自 cd_application，不接受调用方指定。
            $appInstance->http->name($app['app_dir']);

            $response = $appInstance->http->run($request);
            $httpCode = (int) $response->getCode();
            $respHeaders = (array) $response->getHeader();
            $bodyStr = (string) $response->getContent();
        } finally {
            // 恢复当前请求的容器实例（子请求执行期间已被 new App 覆盖）
            Container::setInstance($origin);
            // 恢复被临时覆盖的 $_FILES（上传调试用）
            $_FILES = $prevFiles;
            // 恢复全局错误处理状态（见方法开头的保存说明）
            if ($prevErrorHandler !== null) {
                set_error_handler($prevErrorHandler);
            } else {
                restore_error_handler();
            }
            if ($prevExceptionHandler !== null) {
                set_exception_handler($prevExceptionHandler);
            } else {
                restore_exception_handler();
            }
            error_reporting($prevErrorReporting);
        }

        return [
            'http_code' => $httpCode,
            'headers'   => $respHeaders,
            'body'      => $bodyStr,
            'size'      => strlen($bodyStr),
        ];
    }

    /**
     * HTTP 回环/远程请求（curl 扩展）
     */
    private static function requestByHttp(
        array $app,
        string $path,
        string $method,
        array $query,
        array $post,
        array $headers,
        string $bodyType,
        string $body,
        int $timeout,
        array $files = []
    ): array {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('PHP 未安装 curl 扩展，无法使用 http 模式');
        }

        $url = self::appBaseUrl($app) . $path;
        if (!empty($query)) {
            $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($query);
        }

        // 请求体：json/raw 原样发送；form 用 http_build_query 组装；multipart 用 CURLFile 数组
        $payload = '';
        $contentType = $headers['Content-Type'] ?? '';
        if (in_array($method, ['GET', 'HEAD'], true)) {
            $payload = '';
        } elseif ($bodyType === 'multipart') {
            // curl 自己生成含 boundary 的 multipart 头，故此处不手写 Content-Type
            $payload = $post;
            foreach ($files as $f) {
                $payload[$f['field']] = new \CURLFile($f['tmp'], $f['mime'], $f['name']);
            }
            $contentType = '';
        } elseif ($bodyType === 'form') {
            $payload = !empty($post) ? http_build_query($post) : $body;
            if ($contentType === '') {
                $contentType = 'application/x-www-form-urlencoded';
            }
        } else {
            $payload = $body;
            if ($contentType === '') {
                $contentType = $bodyType === 'json' ? 'application/json' : 'text/plain';
            }
        }

        $headerLines = [];
        $hasAccept = false;
        foreach ($headers as $k => $v) {
            if (strcasecmp($k, 'Content-Type') === 0) {
                continue;
            }
            if (strcasecmp($k, 'Accept') === 0) {
                $hasAccept = true;
            }
            $headerLines[] = $k . ': ' . $v;
        }
        if ($contentType !== '') {
            $headerLines[] = 'Content-Type: ' . $contentType;
        }
        if (!$hasAccept) {
            $headerLines[] = 'Accept: application/json';
        }

        $ch = curl_init($url);
        $opt = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => min($timeout, 5),
            CURLOPT_HTTPHEADER     => $headerLines,
            // 校验开关可配（本地自签证书调试场景可关；生产应保持 true）
            CURLOPT_SSL_VERIFYPEER => (bool) config('my.api_debug_verify_ssl', true),
            CURLOPT_SSL_VERIFYHOST => (bool) config('my.api_debug_verify_ssl', true) ? 2 : 0,
        ];
        if ($payload !== '' && $payload !== []) {
            $opt[CURLOPT_POSTFIELDS] = $payload;
        }
        curl_setopt_array($ch, $opt);

        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);

        if ($raw === false || $errno !== 0) {
            throw new \RuntimeException('HTTP 请求失败：' . ($error !== '' ? $error : 'curl errno=' . $errno));
        }

        $rawHeader = substr((string) $raw, 0, $headerSize);
        $bodyStr = substr((string) $raw, $headerSize);
        $respHeaders = [];
        foreach (preg_split('/\r\n|\n/', $rawHeader) ?: [] as $line) {
            if (strpos($line, ':') === false) {
                continue;
            }
            [$k, $v] = explode(':', $line, 2);
            $respHeaders[trim($k)] = trim($v);
        }

        return [
            'http_code' => $httpCode,
            'headers'   => $respHeaders,
            'body'      => $bodyStr,
            'size'      => strlen($bodyStr),
        ];
    }

    /**
     * 目标基址：应用 domain 优先，否则当前站点域名
     */
    private static function appBaseUrl(array $app): string
    {
        $domain = trim((string) ($app['domain'] ?? ''));
        if ($domain !== '') {
            return rtrim(strpos($domain, '://') === false ? 'http://' . $domain : $domain, '/');
        }
        return rtrim((string) request()->domain(), '/');
    }

    /**
     * 生成等价 curl 命令（供页面复制到终端复现）
     */
    private static function buildCurlCommand(
        array $app,
        string $path,
        string $method,
        array $query,
        array $post,
        string $bodyType,
        string $body,
        array $headers,
        string $rawInput,
        array $files = []
    ): string {
        $url = self::appBaseUrl($app) . $path;
        if (!empty($query)) {
            $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($query);
        }

        $parts = ['curl -X ' . $method, self::shellQuote($url)];

        $hasContentType = false;
        foreach ($headers as $k => $v) {
            if (strcasecmp($k, 'Content-Type') === 0) {
                $hasContentType = true;
            }
            $parts[] = '-H ' . self::shellQuote($k . ': ' . $v);
        }

        if (!in_array($method, ['GET', 'HEAD'], true)) {
            if ($bodyType === 'multipart') {
                // multipart：字段用 -F 传，文件用占位路径（临时文件执行后已清理，无法直接复现）
                foreach ($post as $k => $v) {
                    if (is_scalar($v)) {
                        $parts[] = '-F ' . self::shellQuote($k . '=' . $v);
                    }
                }
                foreach ($files as $f) {
                    $parts[] = '-F ' . self::shellQuote($f['field'] . '=@<本地文件路径>/' . $f['name']);
                }
            } elseif ($bodyType === 'form' && !empty($post)) {
                $payload = http_build_query($post);
                if (!$hasContentType) {
                    $parts[] = '-H ' . self::shellQuote('Content-Type: application/x-www-form-urlencoded');
                }
                $parts[] = '--data ' . self::shellQuote($payload);
            } elseif ($bodyType === 'json') {
                $payload = $body !== '' ? $body : json_encode($post, JSON_UNESCAPED_UNICODE);
                if (!$hasContentType) {
                    $parts[] = '-H ' . self::shellQuote('Content-Type: application/json');
                }
                $parts[] = '--data ' . self::shellQuote((string) $payload);
            } elseif ($rawInput !== '') {
                $parts[] = '--data ' . self::shellQuote($rawInput);
            }
        }

        return implode(' ', $parts);
    }

    /**
     * 单引号包裹（curl 命令复制用；内含单引号转义为 '\''）
     */
    private static function shellQuote(string $s): string
    {
        return "'" . str_replace("'", "'\\''", $s) . "'";
    }

    /**
     * 尝试把响应体解析为 JSON（失败返回 null，页面按原文展示）
     */
    private static function tryDecodeJson(string $body)
    {
        $trim = trim($body);
        if ($trim === '' || ($trim[0] !== '{' && $trim[0] !== '[')) {
            return null;
        }
        $decoded = json_decode($trim, true);
        return json_last_error() === JSON_ERROR_NONE ? $decoded : null;
    }

    /**
     * 取应用（校验存在且为 api 应用）
     */
    private static function getApp($appId): array
    {
        // 主键判存在统一走 has_id()（2026-09-26）：ULID 下 `<= 0` 是字符串比较
        if (!has_id($appId)) {
            throw new \RuntimeException('请先选择 api 应用');
        }
        $app = ApplicationModel::find($appId);
        if (!$app) {
            throw new \RuntimeException('应用不存在或已删除（app_id=' . $appId . '）');
        }
        if ((int) $app['app_type'] !== self::APP_TYPE_API) {
            throw new \RuntimeException('仅支持调试 api 类型应用（当前应用 app_type=' . (int) $app['app_type'] . '）');
        }
        $dir = trim((string) $app['app_dir']);
        if ($dir === '') {
            throw new \RuntimeException('应用目录（app_dir）为空，无法定位接口路径');
        }
        return [
            'app_id'  => (string) $app['app_id'],
            'name'    => (string) $app['name'],
            'app_dir' => $dir,
            'domain'  => (string) ($app['domain'] ?? ''),
            'status'  => (int) $app['status'],
        ];
    }
}
