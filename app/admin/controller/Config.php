<?php
declare(strict_types=1);

namespace app\admin\controller;
// 二开保护：本文件为**整文件人工接管**——应用级「系统配置」页由本蓝图克隆到各业务后台，
// 不是生成器产物（生成器同名产物是个引用不存在服务的空壳）。任何生成流程（含 `--force`）不得覆盖或修改；
// 标记随蓝图克隆进新应用，故新应用的 Config.php 同样受保护。
//@gen:protected

use data\model\Application;
use data\model\Role;
use think\response\Json;
use think\response\View;

/**
 * 业务应用「系统配置」控制器（应用级个性化配置）
 *
 * 存储选型：`cd_application.config`（JSON）—— 按 docs/application-config-design.md §1，
 * 它是**应用级配置的唯一扩展点**，扁平 + 前缀键、空值即"未设置"并回落代码默认值。
 * 本页读写均经 `data\model\Application`（不直查表）。
 *
 * 与 sys 应用的「系统配置」区别：sys 那页写全局 `config/base.php`（ConfigFileService），
 * 供开发工具台自身使用；本页写**目标业务应用**的 config，互不影响。
 *
 * 本文件是应用蓝图（template/admin）副本：新建 admin 应用时随骨架克隆，
 * 因此每个业务后台都自带「系统配置」页，无需逐个二开。
 *
 * 2026-09-14 增强：配置项按**分组**渲染（外观设置 / 登录设置），并把 LOGO 由纯文本 URL
 * 升级为**上传控件**（webuploader，初始化协议与 sys 的 base/config 页一致）。
 *
 * 2026-09-21 跨应用：**平台级后台**（默认应用 admin）可切换并编辑**任意应用**的 config；
 * 业务后台只能编辑本应用。目标应用由 `app_id` 参数指定并校验存在性。
 *
 * 2026-11-24 按应用类型分支（本批核心）：
 *   **不同 app_type 的应用，config 的键根本不是一套**（键位总表见 docs/application-config-design.md §2）：
 *     · 1 后台管理 / 3 layadmin —— `ui_*` 外观 + `login_*` 登录/账号
 *     · 2 接口应用           —— `login_*` 基础四键 + `jwt_*` 令牌 + `api_*` 接口行为
 *     · 4 命令行应用         —— 无应用级配置（文档 §3 的最小模板就是 `{}`）
 *     · 5 Schema 驱动后台    —— `frontend_key` + `login_*` 开关
 *   此前页面**对任何类型都固定给 6 项（外观四键 + 验证码 + 落地页）**：打开一个接口应用时，
 *   真正要配的 jwt_secret / 限流 / 字段裁剪全都无处可改，反而逼着人去手改 JSON（改错不报错）。
 *
 *   改为：`FIELD_META`（键元数据）＋ `KEY_GROUPS`（按关注点分堆）＋ `TYPE_GROUPS`（app_type → 启用哪几堆），
 *   保存侧**白名单按类型收窄**——给 admin 应用构造 POST 塞 `jwt_secret` 也写不进去。
 *
 *   ⚠ 未纳入本页的键：`wx_*` / `oauth_*`（微信与开放授权，§2.8）、`card_*`（电子名片，§2.10）、
 *   `package_*`（扩展包，§2.6）、`approval_sign_key`（§2.7）—— 它们属**专项集成**，键多且与业务/凭据耦合，
 *   页面上只给一句指向说明，避免把这页变成一个 30+ 字段的大表单。
 */
class Config extends Admin
{
    // ── 控件类型（**sysfield 编号**，勿写自有词表）：1 文本 / 2 整数 / 4 文本域 / 5 下拉 / 8 开关 / 10 单图 / 11 密码
    private const T_TEXT     = 1;
    private const T_INT      = 2;
    private const T_TEXTAREA = 4;
    private const T_SELECT   = 5;
    private const T_SWITCH   = 8;
    private const T_IMAGE    = 10;
    private const T_PASSWORD = 11;

    /**
     * 每个可编辑键的元数据：[标签, 控件类型, 默认值, 分区名, 字段说明, 输入示例, 是否危险项]
     *
     * 说明与示例由控制器下发、视图渲染 —— 「留空回落默认」只在页头说一次，逐字段只说自己的事。
     * 「危险项」＝改错会直接砸掉登录/认证/日志安全，视图里用红色说明强调。
     */
    private const FIELD_META = [
        // ── 登录与账号（1/2/3/5 共用基础四键；状态列/超管/验证码/落地页属后台类）──
        'login_table'        => ['登录账号表', self::T_TEXT, 'user', '登录与账号', '物理表名（不加表前缀），user 即 cd_user。改错直接登录失败。', '如：user', true],
        'login_user_field'   => ['账号字段', self::T_TEXT, 'user', '登录与账号', '账号列名。与表结构不一致时登录页会报"用户不存在"。', '如：user', true],
        'login_pwd_field'    => ['密码字段', self::T_TEXT, 'pwd', '登录与账号', '密码列名；同时兼容 bcrypt 与历史 md5。', '如：pwd', true],
        'login_pk'           => ['账号主键', self::T_TEXT, 'user_id', '登录与账号', '账号表主键列名，登录成功后写入会话。', '如：user_id', true],
        'login_status_field' => ['启用状态字段', self::T_TEXT, 'status', '登录与账号', '该列值非 1 时拒绝登录；留空则不检查（适合无状态列的老表）。', '如：status（留空 = 不检查）', false],
        'login_super_role'   => ['超级管理员角色', self::T_SELECT, '', '登录与账号', '该角色跳过菜单节点校验。业务应用通常共用 sys 的「超级管理员」。', '', true],
        'login_captcha'      => ['登录验证码', self::T_SWITCH, '1', '登录与账号', '关闭后登录不再校验图形验证码：少一次输入，但会降低撞库成本，公网环境不建议关闭。', '', false],
        'login_home'         => ['登录后跳转地址', self::T_TEXT, '', '登录与账号', '留空进入默认首页；只填站内路径。', '如：/admin/Index/index', false],

        // ── 外观（1/3）──
        'ui_site_title'      => ['站点标题', self::T_TEXT, '', '外观设置', '显示在浏览器标签页与后台左上角，是客户第一眼看到的系统名。', '如：GTSYS管理后台', false],
        'ui_site_logo'       => ['站点 LOGO', self::T_IMAGE, '', '外观设置', '建议 2:1 横版（PNG / SVG），显示高度约 40px；上传后即时预览。', '', false],
        // 2026-12-02 新增：登录页背景图（此前背景写死在 login.css，客户无从更换）
        'ui_login_bg'        => ['登录背景图', self::T_IMAGE, '', '外观设置', '登录页整屏背景，建议 1920×1080 以上、深色或低对比度，避免压过登录表单；留空沿用平台默认背景。', '上传图片或填图片地址', false],
        'ui_login_title'     => ['登录页标题', self::T_TEXT, '', '外观设置', '登录页正中的大标题，同时作为登录页的浏览器标题。', '如：GTSYS管理后台', false],
        'ui_footer'          => ['页脚文案', self::T_TEXT, '', '外观设置', '后台每页底部的版权或公司名。', '如：GTSYS广推网络', false],

        // ── 令牌（2）──
        'jwt_secret'         => ['JWT 密钥', self::T_PASSWORD, '', '令牌与安全', 'HS256 密钥，至少 32 字节（更短会让签发直接抛异常）；更换后已签发的 token 全部失效。', '', true],
        'jwt_expire'         => ['Token 有效期', self::T_INT, '7200', '令牌与安全', '单位秒。7200 = 2 小时。', '如：7200', false],
        'jwt_iss'            => ['签发者（iss）', self::T_TEXT, '', '令牌与安全', '写入 token 的 iss 声明；留空沿用全局默认。', '', false],
        'jwt_aud'            => ['受众（aud）', self::T_TEXT, '', '令牌与安全', '写入 token 的 aud 声明；留空沿用全局默认。', '', false],
        'jwt_uid_field'      => ['用户主键 claim 名', self::T_TEXT, 'uid', '令牌与安全', 'token 载荷里承载用户主键的字段名，鉴权时按它取用户。', '如：uid', false],

        // ── 接口行为（2）──
        'api_auth'             => ['新接口默认鉴权', self::T_SWITCH, '1', '接口行为', '开启后，新生成的接口默认挂 JwtAuth（登录族三方法自动放行）。改这个开关后，存量接口需 php gtsys gen controller 重生成才生效。', '', true],
        'input_log'            => ['记录请求入参', self::T_SWITCH, '0', '接口行为', '开启后会把整个请求入参写进日志（含 client_secret / token 等敏感值）。对外端点务必保持关闭。', '', true],
        'cors_origins'         => ['跨域白名单', self::T_TEXT, '*', '接口行为', '逗号分隔；`*` = 回显任意来源（不推荐用于对外服务）。', '如：https://a.com,https://b.com', false],
        'api_node_guard'       => ['按菜单节点鉴权', self::T_SWITCH, '0', '接口行为', '开启后 JWT 请求还要通过 cd_action 节点授权；未给角色配节点时，非超管全部 403。', '', false],
        'api_node_guard_except'=> ['节点免检清单', self::T_TEXT, '', '接口行为', '`controller/action` 逗号串（小写）；用于"要 JWT 但故意不做菜单节点"的自定义端点。', '如：user/loginByPassword', false],
        'api_hidden_fields'    => ['隐藏响应字段', self::T_TEXTAREA, '', '接口行为', '逗号串，包含匹配（pwd 会命中 f_password 这类前缀变体）。敏感列默认已有一份内置清单，这里只追加。', '如：pwd,token,secret', false],
        'api_projection_except'=> ['字段裁剪豁免前缀', self::T_TEXT, 'oauth,wx/accesstoken', '接口行为', 'pathinfo 前缀逗号串；token/refresh 这类端点本身就是敏感值，不能被裁。', '如：oauth,wx/accesstoken', false],
        'api_list_show'        => ['列表按字段收列', self::T_SWITCH, '0', '接口行为', '开启后列表/回收站按 cd_field.list_show 收列（主键始终保留）。默认关闭，避免存量客户端突然少列。', '', false],
        'api_rate_limit'       => ['限流桶（JSON）', self::T_TEXTAREA, '', '接口行为', '按桶配置 {limit, window(秒)}：default / login / phone / upload / search；填 0 可整体关闭。留空沿用内置 300/20/5/60/120。', '如：{"default":{"limit":300,"window":60}}', false],

        // ── 前端渲染器（5）──
        'frontend_key'         => ['前端渲染器', self::T_SELECT, '', '前端渲染器', '决定 web/{key} 前端工程与 public/{key} 产物目录。改动后需 `php gtsys gen frontend <key>` 重建产物。', '', false],
    ];

    /**
     * 键分组：按**关注点**分堆（一堆 = 若干键），app_type 再组合这些堆。
     * 这样"api 少两键""Schema 多一个渲染器"只需改下面那张表，不必逐类型重复列键。
     */
    private const KEY_GROUPS = [
        'login_base'   => ['login_table', 'login_user_field', 'login_pwd_field', 'login_pk'],
        'login_more'   => ['login_status_field', 'login_super_role', 'login_captcha', 'login_home'],
        'login_switch' => ['login_super_role', 'login_captcha'],
        'ui'           => ['ui_site_title', 'ui_site_logo', 'ui_login_bg', 'ui_login_title', 'ui_footer'],
        'jwt'          => ['jwt_secret', 'jwt_expire', 'jwt_iss', 'jwt_aud', 'jwt_uid_field'],
        'api'          => ['api_auth', 'input_log', 'cors_origins', 'api_node_guard', 'api_node_guard_except', 'api_hidden_fields', 'api_projection_except', 'api_list_show', 'api_rate_limit'],
        'schema'       => ['frontend_key'],
    ];

    /**
     * app_type → 启用的键分组（顺序 = 页面分区顺序）
     *
     * 依据 `docs/application-config-design.md` §3「各类型最小 config 模板」+ 本机 21 个应用的
     * config 实测键分布（2026-11-24）。枚举语义见 `php gtsys schema app_type --json`。
     */
    private const TYPE_GROUPS = [
        1 => ['ui', 'login_base', 'login_more'],      // 后台管理
        2 => ['login_base', 'jwt', 'api'],            // 接口应用
        3 => ['ui', 'login_base', 'login_more'],      // 后台管理（layui）
        4 => [],                                      // 命令行应用：无应用级配置
        5 => ['schema', 'login_base', 'login_switch'], // Schema 驱动后台
        7 => [],                                      // 站群前台：骨架型，无应用级配置
    ];

    /**
     * 值形态为 **JSON 对象**的键（读时 json_encode 进控件，写时 json_decode 回数组）
     *
     * 为什么必须单独标：`api_rate_limit` 在库里的值是对象（`{"default":{"limit":300,…}}`），
     * 若按普通文本处理，`(string) $array` 会变成字符串 `Array` —— 既显示错，保存后还会把
     * 整份限流配置覆盖成 "Array"（运行期直接失效，且不报错）。
     */
    private const JSON_KEYS = ['api_rate_limit'];

    /**
     * 分区说明（分区名 → 一句话）
     */
    private const GROUP_NOTES = [
        '外观设置'   => '客户看到的品牌信息。保存后刷新页面即生效。',
        '登录与账号' => '决定登录页查哪张表、认哪个角色。改错会直接导致登不进去，改前先确认表与列真实存在。',
        '令牌与安全' => 'JWT 签发参数。更换密钥或缩短有效期后，已签发的 token 全部失效，客户端需重新登录。',
        '接口行为'   => '鉴权、限流、字段裁剪与跨域策略，对下一个请求生效，无需重启。',
        '前端渲染器' => '决定该应用的前端工程与产物目录，改动后需重建前端产物。',
    ];

    /**
     * 配置表单页（GET）：按 app_type 组装分区与表单行，并输出需要初始化上传控件的键清单
     */
    public function index(): View
    {
        $apps    = $this->selectableApps();
        $appId   = $this->resolveAppId($apps);
        $app     = $this->appModel($appId);
        $cfg     = $this->decodeConfig($app);
        $appType = $this->appTypeOf($app);

        $groups  = []; // [['title' => 分区名, 'note' => 分区说明, 'rows' => [表单行…]], …]
        $uploads = []; // 需初始化 uploader() 的键（单图上传类型）
        foreach (self::TYPE_GROUPS[$appType] ?? [] as $groupKey) {
            foreach (self::KEY_GROUPS[$groupKey] ?? [] as $key) {
                $meta = self::FIELD_META[$key] ?? null;
                if ($meta === null) {
                    continue; // 分组里写了未登记的键：跳过而不是 500（配置表手改过的兜底）
                }
                $title = (string) $meta[3];
                if (!isset($groups[$title])) {
                    $groups[$title] = [
                        'title' => $title,
                        'note'  => (string) (self::GROUP_NOTES[$title] ?? ''),
                        'rows'  => [],
                    ];
                }

                $type  = (int) $meta[1];
                // 值一律转成"控件里能显示的字符串"：数组（如 api_rate_limit 的限流桶）必须 json_encode，
                // 否则 (string)$array 得到 "Array"
                $raw     = array_key_exists($key, $cfg) ? $cfg[$key] : $meta[2];
                $value   = is_array($raw)
                    ? (string) json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                    : (string) $raw;
                $options = $type === self::T_SELECT ? $this->optionsFor($key, $appId, $value) : [];

                $groups[$title]['rows'][] = [
                    'key'         => $key,
                    'label'       => $meta[0],
                    'type'        => $type,
                    'value'       => $value,
                    'default'     => (string) $meta[2],
                    'note'        => (string) ($meta[4] ?? ''),
                    'placeholder' => (string) ($meta[5] ?? ''),
                    'danger'      => (bool) ($meta[6] ?? false),
                    'options'     => $options,
                ];
                if ($type === self::T_IMAGE) {
                    $uploads[] = $key;
                }
            }
        }

        $this->view->assign([
            'groups'       => array_values($groups),
            'uploads'      => $uploads,
            'apps'         => $apps,
            'appId'        => $appId,
            'appName'      => $app ? (string) $app->name : '',
            // 页头用它显示"当前编辑哪个应用"（名称 + 目录名），避免同名应用切换后认不出
            'appDir'       => $app ? (string) ($app->app_dir ?? '') : '',
            // 应用类型决定字段集：页头要把类型显式说出来，否则用户以为"这页就该只有这些"
            'appType'      => $appType,
            'appTypeLabel' => $this->appTypeLabel($appType),
            // 无字段的类型（cli）走空状态，而不是渲染一张空卡片
            'hasFields'    => !empty($groups),
            // 仅平台级后台且存在多个应用时展示「管理应用」切换器
            'crossApp'     => count($apps) > 1,
        ]);
        return view('index');
    }

    /**
     * 保存配置（POST）：只处理**当前应用类型启用**的键，白名单外的键即使提交也写不进去
     */
    public function save(): Json
    {
        $apps    = $this->selectableApps();
        $appId   = $this->resolveAppId($apps);
        $app     = $this->appModel($appId);
        if (!$app) {
            return json(['status' => '01', 'msg' => '应用记录未找到']);
        }

        $appType = $this->appTypeOf($app);
        $cfg     = $this->decodeConfig($app);
        $secretChanged = false;

        foreach ($this->allowedKeys($appType) as $key) {
            $val = $this->request->post($key, null);
            if ($val === null) {
                continue; // 页面未提交该键 → 保持原值
            }
            $val = trim((string) $val);
            // 全局输入过滤 html_in()（app/Request.php）会把 " & < > 转成 HTML 实体：
            // 不还原的话，JSON 类值（api_rate_limit）的引号全变 &quot; → json_decode 恒失败，
            // 密钥/表名这类值也会带着实体落库。口径与 Action 控制器对 tree_config/config 的处理一致。
            $val = html_out($val);

            // 校验先于落库：这些键写错不会报错、只会在运行期静默失效（比报错难查得多）
            if (($err = $this->validateField($key, $val)) !== null) {
                return json(['status' => '01', 'msg' => $err]);
            }

            if ((int) (self::FIELD_META[$key][1] ?? 0) === self::T_SWITCH) {
                $val = $val === '1' ? '1' : '0';
            }
            if ($val === '') {
                unset($cfg[$key]); // 空值 = 未设置，回落代码默认（见 application-config-design §1）
                continue;
            }
            if ($key === 'jwt_secret' && (string) ($cfg[$key] ?? '') !== $val) {
                $secretChanged = true;
            }
            // JSON 形态的键要**回落成对象**再存：存成字符串后运行期读到的是字符串，
            // 限流中间件按数组取值会直接失效（不报错的静默故障）
            if (in_array($key, self::JSON_KEYS, true)) {
                $decoded = json_decode($val, true);
                if (!is_array($decoded)) {
                    return json(['status' => '01', 'msg' => self::FIELD_META[$key][0] . ' 必须是合法 JSON 对象']);
                }
                $cfg[$key] = $decoded;
                continue;
            }
            $cfg[$key] = $val;
        }

        $app->save(['config' => json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);

        $msg = '保存成功';
        if ($secretChanged) {
            $msg .= '；JWT 密钥已更换，已签发的 token 全部失效';
        }
        return json(['status' => '00', 'msg' => $msg]);
    }

    /**
     * 某应用类型允许读写的键（顺序 = 页面顺序）
     *
     * @return string[]
     */
    private function allowedKeys(int $appType): array
    {
        $keys = [];
        foreach (self::TYPE_GROUPS[$appType] ?? [] as $groupKey) {
            foreach (self::KEY_GROUPS[$groupKey] ?? [] as $key) {
                if (isset(self::FIELD_META[$key]) && !in_array($key, $keys, true)) {
                    $keys[] = $key;
                }
            }
        }
        return $keys;
    }

    /**
     * 单键校验：返回错误文案；合法返回 null
     *
     * 只校验"写错会静默失效"的键；其余交给运行期默认值兜底。
     */
    private function validateField(string $key, string $val): ?string
    {
        if ($val === '') {
            return null; // 清空 = 回落默认，永远合法
        }

        switch ($key) {
            case 'jwt_secret':
                // 与 ApplicationService::validateConfig() 同口径：firebase/php-jwt v7 对 HS256 有密钥长度硬校验
                if (strlen($val) < 32) {
                    return 'JWT 密钥至少 32 字节（当前 ' . strlen($val) . ' 字节），更短会让 token 签发直接失败';
                }
                break;

            case 'jwt_expire':
                if (!ctype_digit($val) || (int) $val < 1) {
                    return 'Token 有效期必须是正整数（单位秒）';
                }
                break;

            case 'api_rate_limit':
                $decoded = json_decode($val, true);
                if (!is_array($decoded)) {
                    return '限流配置必须是合法 JSON 对象，例如 {"default":{"limit":300,"window":60}}';
                }
                break;

            case 'frontend_key':
                $renderers = $this->frontendRenderers();
                if (!array_key_exists($val, $renderers)) {
                    return '前端渲染器不存在：' . $val . '（可选：' . implode(' / ', array_keys($renderers)) . '）';
                }
                break;

            case 'login_super_role':
                if (!Role::where('role_id', $val)->whereNull('delete_time')->find()) {
                    return '超级管理员角色不存在：' . $val;
                }
                break;
        }

        return null;
    }

    /**
     * 下拉类字段的选项（分组结构，便于视图渲染 `<optgroup>`）
     *
     * 返回：[['group' => 分组名(可空), 'items' => [['value'=>…, 'label'=>…], …]], …]
     * 当前值若不在候选里会追加一项「（当前值：…）」，否则浏览器会默认选中第一项、
     * 一提交就把配置悄悄改掉（这是 select 回显最典型的坑）。
     */
    private function optionsFor(string $key, int|string $appId, string $current): array
    {
        if ($key === 'frontend_key') {
            $items = [];
            foreach ($this->frontendRenderers() as $code => $meta) {
                $label = (string) ($meta['label'] ?? $code);
                if (($meta['status'] ?? '') === 'experimental') {
                    $label .= '（实验）';
                }
                $items[] = ['value' => (string) $code, 'label' => $label];
            }
            $out = [['group' => '', 'items' => $items]];
            return $this->appendMissingOption($out, $current, '（未设置，按应用类型派生）');
        }

        if ($key === 'login_super_role') {
            $apps = [];
            foreach ($this->selectableApps() as $one) {
                $apps[(string) $one['app_id']] = (string) $one['name'];
            }
            $rows = Role::whereNull('delete_time')
                ->field('role_id,name,app_id')
                ->order('app_id asc, name asc')
                ->select()
                ->toArray();

            $buckets = [];
            foreach ($rows as $row) {
                $appKey  = (string) ($row['app_id'] ?? '');
                $group   = $apps[$appKey] ?? ($appKey !== '' ? '应用 ' . $appKey : '未归属应用');
                $buckets[$group][] = ['value' => (string) $row['role_id'], 'label' => (string) $row['name']];
            }
            $out = [];
            foreach ($buckets as $group => $items) {
                $out[] = ['group' => (string) $group, 'items' => $items];
            }
            return $this->appendMissingOption($out, $current, '（未设置，回落全局超管）');
        }

        return [];
    }

    /**
     * 当前值不在候选里时补一项（见 optionsFor 注释）
     */
    private function appendMissingOption(array $out, string $current, string $emptyLabel): array
    {
        $values = [];
        foreach ($out as $bucket) {
            foreach ($bucket['items'] as $item) {
                $values[] = $item['value'];
            }
        }
        if ($current === '') {
            if (!$out) {
                return [['group' => '', 'items' => [['value' => '', 'label' => $emptyLabel]]]];
            }
            array_unshift($out[0]['items'], ['value' => '', 'label' => $emptyLabel]);
            return $out;
        }
        if (!in_array($current, $values, true)) {
            $out[] = ['group' => '当前值', 'items' => [['value' => $current, 'label' => '（已失效）' . $current]]];
        }
        return $out;
    }

    /**
     * 目标应用的 app_type（缺记录按后台管理处理，与建应用默认一致）
     */
    private function appTypeOf(?Application $app): int
    {
        return $app ? (int) ($app->app_type ?? 1) : 1;
    }

    /**
     * app_type → 人类可读名称
     *
     * `SchemaService` 在平台工具台（`app/sys`）里；交付到不含 `app/sys` 的独立后台时它不存在，
     * 直接静态调用会 `Class not found` → 500（ADM-016）。故做存在性兜底：
     * 有 sys 环境走它（与 CLI 同口径），无 sys 环境用内置映射（与 `sysapp.php` 的 label 同文案）。
     *
     * ⚠ **不要**改回 `config('sys.sysapp')`：应用配置在控制器上下文里不一定已加载，
     * 实测拿到 null 会静默回落成「应用类型 1」（页面上就看不出类型了）。
     */
    private function appTypeLabel(int $appType): string
    {
        // 软依赖：类名用字符串在运行时解析（R5 交付边界只认硬编码 namespace 引用；
        // 这里 class_exists 兜底，app/sys 不在交付环境时走下面的内置映射，不会 500）
        $schemaService = 'app\\sys\\service\\SchemaService';
        if (class_exists($schemaService)) {
            return $schemaService::appTypeLabel($appType);
        }
        $map = [
            1 => '后台管理',
            2 => '接口应用',
            3 => '后台管理（layui）',
            4 => '命令行应用',
            5 => '后台管理（Schema 驱动）',
            7 => '站群前台',
        ];
        return $map[$appType] ?? ('未知(' . $appType . ')');
    }

    /**
     * 前端渲染器登记表
     *
     * 同上：`SchemaService` 不在交付环境时返回空表——页面降级为"无可选渲染器"，
     * 而不是整页 500（ADM-016）。
     */
    private function frontendRenderers(): array
    {
        // 同上：软依赖用运行时类名，避免 R5 把「可选能力」判成硬引用
        $schemaService = 'app\\sys\\service\\SchemaService';
        if (!class_exists($schemaService)) {
            return [];
        }
        return $schemaService::frontendRenderers();
    }

    /**
     * 可选应用清单
     *
     * 平台级后台（默认应用 admin，`is_platform_app()`）可选全部未删除应用；
     * 业务后台只可选本应用——由此 `resolveAppId()` 天然无法越权指向其它应用。
     *
     * @return array<int, array{app_id:int, name:string}> 按 app_id 升序
     */
    private function selectableApps(): array
    {
        $query = Application::whereNull('delete_time')->order('app_id asc');
        if (!is_platform_app()) {
            $query->where('app_id', current_app_id());
        }
        $rows = $query->field('app_id,name')->select()->toArray();
        return array_map(static fn($r) => ['app_id' => $r['app_id'], 'name' => (string) $r['name']], $rows);
    }

    /**
     * 解析本次操作的目标应用 id
     *
     * 规则：显式传入且**在可选清单内**才采纳；否则回落当前应用；再兜底清单首项。
     * 平台应用可在清单内任意选；业务后台清单只有本应用 → 传别的 id 也不生效（方向安全）。
     */
    private function resolveAppId(array $apps): int|string
    {
        $req = $this->request->param('app_id', 0);
        $ids = array_column($apps, 'app_id');
        if (!empty($req) && in_array((string) $req, array_map('strval', $ids), true)) {
            return $req;
        }
        $cur = current_app_id();
        if (in_array((string) $cur, array_map('strval', $ids), true)) {
            return $cur;
        }
        return ($ids[0] ?? '');
    }

    /**
     * 目标应用记录（按 app_id 反查，含存在性校验）
     */
    private function appModel($appId): ?Application
    {
        if (empty($appId)) {
            return null;
        }
        return Application::where('app_id', $appId)->whereNull('delete_time')->find();
    }

    /**
     * 解析应用 config（非法 JSON / 非对象按空配置处理，与 app_cfg() 容错口径一致）
     */
    private function decodeConfig(?Application $app): array
    {
        $raw = $app ? (string) ($app->config ?? '') : '';
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }
}
