<?php
// +----------------------------------------------------------------------
// | 应用公共文件
// +----------------------------------------------------------------------
// | Copyright (c) 2006-2016 http://thinkphp.cn All rights reserved.
// +----------------------------------------------------------------------
// | Licensed ( http://www.apache.org/licenses/LICENSE-2.0 )
// +----------------------------------------------------------------------
// | Author:
// +----------------------------------------------------------------------


use think\facade\Db;
use think\facade\Log;
use think\facade\Config;

error_reporting(function_exists('env') && env('APP_DEBUG') ? E_ALL : 0);


/**
 * 随机字符
 * @param int $length 长度
 * @param string $type 类型
 * @param int $convert 转换大小写 1大写 0小写
 * @return string
 */
function random($length = 10, $type = 'letter', $convert = 0)
{
    $config = array(
        'number' => '1234567890',
        'letter' => 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ',
        'string' => 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789',
        'all' => 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ1234567890'
    );

    if (!isset($config[$type])) $type = 'letter';
    $string = $config[$type];

    $code = '';
    $strlen = strlen($string) - 1;
    for ($i = 0; $i < $length; $i++) {
        $code .= $string[mt_rand(0, $strlen)];
    }
    if (!empty($convert)) {
        $code = ($convert > 0) ? strtoupper($code) : strtolower($code);
    }
    return $code;
}

/*
 * 生成交易流水号
 * @param char(2) $type
 */
function doOrderSn($type)
{
    return date('YmdHis') . $type . substr(microtime(), 2, 3) . sprintf('%02d', rand(0, 99));
}


function deldir($dir)
{
    // 目录不存在或路径不是目录时直接返回，避免 opendir warning
    if (!is_dir($dir)) {
        return false;
    }
    $dh = opendir($dir);
    if (!$dh) {
        return false;
    }
    while (($file = readdir($dh)) !== false) {
        if ($file != "." && $file != "..") {
            $fullpath = $dir . "/" . $file;
            if (!is_dir($fullpath)) {
                unlink($fullpath);
            } else {
                deldir($fullpath);
            }
        }
    }
    closedir($dh);
    return rmdir($dir);
}


/**
 * 数据签名认证
 * @param  array  $data 被认证的数据
 * @return string       签名
 */
function data_auth_sign($data)
{
    //数据类型检测
    if (!is_array($data)) {
        $data = (array)$data;
    }
    ksort($data); //排序
    $code = http_build_query($data); //url编码并生成query字符串
    $sign = sha1($code); //生成签名
    return $sign;
}

/**
 * 拆分字段 config 的分项（**全链路唯一入口**，2026-09-30）
 *
 * 现行唯一分隔符：**换行**（`\r\n` / `\r` / `\n`），逐项 trim 并丢弃空行。
 * 历史「无换行的单行配置按逗号分项」的兼容分支已删除（2026-09-30，UI 早已改为多行 textarea）：
 * 逗号在**值里合法**（整段 JSON、成套 `a|b|c` 组合串），按逗号切会把长值切碎 → 选项错乱。
 * 故**禁止**任何消费点再自行 `explode(',', $config)`。
 *
 * 注意：本函数**只负责分项**，不解释 `|`。`|` 的定界口径按字段类型不同（见 docs/cd_field-design.md §8）：
 *   - type 25 combo-input / 成套候选：第 1 个 `|` 之前=名称、之后全部=值（值可含 `|`）；
 *   - type 26 combo-textarea：值 = 第 2 段；
 *   - label/badge（type 5/6/7/8）：第 3 段 = 颜色（可选）。
 *
 * @param string|null $config cd_field.config 原文
 * @return string[] 去空白后的非空项列表（保持原顺序）
 */
function split_option_lines(?string $config): array
{
    $config = trim((string) $config);
    if ($config === '') {
        return [];
    }
    $out = [];
    foreach (preg_split('/\r\n|\r|\n/', $config) ?: [] as $line) {
        $line = trim($line);
        if ($line !== '') {
            $out[] = $line;
        }
    }
    return $out;
}

//通过字段值获取字段配置的名称
function getFieldVal($val, $fieldConfig)
{
    if ($fieldConfig) {
        // 空值（null/空串，如未填写的单选框）直接返回：避免 explode 收到 null 触发 PHP 8.1+ deprecation
        if ($val === null || $val === '') {
            return '';
        }
        // 解析为「名称|值」映射对（兼容 badge/label 模板的三段「名称|值|颜色」），
        // 无「|」的脏段不参与映射，避免把动态源残留当成取值键
        // 分项走全链路唯一入口（换行；逗号分项已于 2026-09-30 删除）
        $pairs = [];
        foreach (split_option_lines($fieldConfig) as $v) {
            if (strpos($v, '|') === false) {
                continue;
            }
            $tempstr = explode('|', $v);
            $pairs[] = ['name' => $tempstr[0], 'value' => $tempstr[1] ?? ''];
        }
        // 按输入顺序翻译：命中→名称；未命中→回退原文（用例集 4-B 契约：未知值原样显示，
        // 与列表列 formatter.select/badge 回退语义一致，避免详情页空白 / 混合值丢项）
        $names = [];
        foreach (explode(',', $val) as $n) {
            $hit = null;
            foreach ($pairs as $p) {
                if ($p['value'] !== '' && $p['value'] == $n) {
                    $hit = $p['name'];
                    break;
                }
            }
            $names[] = ($hit === null) ? $n : $hit;
        }
        return implode(',', $names);
    }
    return '';
}



//通过字段名称获取字段配置的值
function getFieldName($val, $fieldConfig)
{
    $fieldval = '';
    if ($fieldConfig) {
        // 分项走全链路唯一入口（换行；逗号分项已于 2026-09-30 删除）
        foreach (split_option_lines($fieldConfig) as $v) {
            $tempstr = explode('|', $v);
            if ($tempstr[0] == $val && isset($tempstr[1])) {
                $fieldval = $tempstr[1];
            }
        }
    }
    return $fieldval;
}


//通过键值返回键名
function getKeyByVal($array, $value)
{
    $result = null;
    foreach ($array as $key => $val) {
        if ($val == $value) {
            $result = $key;
        }
    }
    return $result;
}


//导出时候当有三级联动字段的时候 需要将查询字段重载
function formartExportWhere($field)
{
    $dt = '';
    foreach ($field as $k => $v) {
        if (strpos($v, '|') > 0) {
            $dt = $field[$k];
            unset($field[$k]);
        }
    }
    $merged = $dt ? array_merge($field, explode('|', $dt)) : $field;
    return \base\CommonService::filterEmptyArray($merged);
}


/*格式化列表*/
function formartList($fieldConfig, $list)
{
    $cat = new \org\Category($fieldConfig);
    $ret = $cat->getTree($list);
    return $ret;
}

/*写入
* @param  string  $type 1 为生成控制器
*/

function filePutContents($content, $filepath, $type)
{
    $ext_content = '';
    $ext_content_use = '';
    if (in_array($type, [1, 3])) {
        // 原文件不存在时跳过提取自定义块，避免 file_get_contents warning
        $str = is_file($filepath) ? file_get_contents($filepath) : '';
        $parten = '/\s\/\*+start\*+\/(.*)\/\*+end\*+\//iUs';
        preg_match_all($parten, $str, $all);
        if ($all[0]) {
            foreach ($all[0] as $key => $val) {
                $ext_content .= $val . "\n\n";
            }
        }

        //用户自定义use
        $parten = '/\s\/\*+start_use\*+\/(.*)\/\*+end_use\*+\//iUs';
        preg_match_all($parten, $str, $alluse);
        if ($alluse[0]) {
            foreach ($alluse[0] as $key => $val) {
                $ext_content_use .= $val . "\n";
            }
        }
        $content = str_replace("\\\\###自定义use", $ext_content_use, $content);

        $content .= $ext_content . "\n\n";
        if ($type == 1) {
            $content .= "}\n\n";
        }
    }

    ob_start();
    echo $content;
    $_cache = ob_get_contents();
    ob_end_clean();

    if ($_cache) {
        $File = new \think\template\driver\File();
        $File->write($filepath, $_cache);
    }
}

/**
 * 读取指定应用的配置（cd_application.config 的 JSON，扁平键 + 关注点前缀）
 *
 * 设计约定见 docs/application-config-design.md：
 *   - NULL / '' / 非法 JSON 一律视作未配置，返回默认值，不阻断应用启动；
 *   - 键为顶层扁平键（如 login_table / jwt_secret / gen_template），无嵌套分组；
 *   - 同一次请求内按 app_dir 静态缓存，避免重复查询。
 * @param string|null $app 目标应用目录；默认取当前 HTTP 应用名
 * @param string|null $key 配置键；null 时返回整个配置数组
 * @param mixed       $default 键缺失 / 值为空时的回落值
 * @return mixed 配置值或配置数组
 */
function app_cfg($app = null, $key = null, $default = null)
{
    static $cache = [];
    if ($app === '__flush_cache__') {
        // 内部约定：清请求内缓存（对外用 app_cfg_flush()）。
        // 需要它是因为 $cache 是**函数静态变量**，外部无法直接清空 ——
        // 而后台改了 cd_application.config 后，同一请求内后续调用必须能读到新值；测试也需要注入不同配置。
        $cache = [];
        return null;
    }
    $app = $app ?: app('http')->getName();
    if (!array_key_exists($app, $cache)) {
        $arr = [];
        try {
            $config = \data\model\Application::where('app_dir', $app)->whereNull('delete_time')->value('config');
            $decoded = $config ? json_decode($config, true) : null;
            // 非法 JSON / 非对象（如历史脏数据）按空配置处理
            $arr = is_array($decoded) ? $decoded : [];
        } catch (\Throwable $e) {
            // 元数据表不可用（如未初始化环境）时回落默认值，不阻断应用启动
            $arr = [];
        }
        $cache[$app] = $arr;
    }
    if ($key === null) {
        return $cache[$app];
    }
    $cfg = $cache[$app];
    // null / '' 视为"未设置"，其余值（含 0 / '0'）原样返回，保证开关类键可显式关闭
    return (isset($cfg[$key]) && $cfg[$key] !== '') ? $cfg[$key] : $default;
}

/**
 * 清空 `app_cfg()` 的请求内缓存
 *
 * 两个场景要用：① 后台改了 `cd_application.config` 后，同一请求内后续调用要读到新值；
 * ② 测试里注入不同配置（静态缓存不清会一直读到第一个用例的值）。
 */
function app_cfg_flush(): void
{
    app_cfg('__flush_cache__');
}

/**
 * 获取指定应用的登录配置约定（供应用骨架登录/认证代码运行时读取）
 * 约定存于 cd_application.config 字段的 JSON（键：login_table / login_user_field /
 * login_pwd_field / login_pk），缺失时回落安全默认值。统一走 app_cfg() 读取。
 * @param string|null $app 目标应用目录；默认取当前 HTTP 应用名
 * @return array 登录配置数组
 */
function app_login_cfg($app = null)
{
    // 兜底默认**必须指向真实存在的表**（2026-09-27 修）：原默认 `admin`/`username`/`password`/`id`
    // 指向遗留的 `cd_admin`，而该表在本仓**已不存在**（用户表统一为 `cd_user`）⇒ 应用的 config
    // 缺这四键（含 `{}`）时登录**一提交就 500**（`SQLSTATE[42S02] Table '…cd_admin' doesn't exist`）。
    // 与 `ApplicationService::defaultConfigJson(1|3)` 同口径：缺键回落 `cd_user`。
    $default = [
        'login_table'      => 'user',
        'login_user_field' => 'user',
        'login_pwd_field'  => 'pwd',
        'login_pk'         => 'user_id',
    ];
    $cfg = app_cfg($app);
    if (is_array($cfg)) {
        foreach ($default as $key => $val) {
            // 沿用原有语义：null / '' 视为未配置，不覆盖默认
            if (isset($cfg[$key]) && $cfg[$key] !== '') {
                $default[$key] = $cfg[$key];
            }
        }
    }
    return $default;
}

/**
 * 统一权限节点字符串构造（全局唯一入口，禁止各处自行拼串）
 *
 * 节点格式：strtolower("{app}/{controller}/{action}")，例：admin/user/index、admin/user/edit。
 * 多级控制器（`Sys/Goods`）的控制器段用点号连接：`sys/sys.goods/index`（与请求侧
 * `$request->controller()` 的 `Sys.Goods` 同源，见函数内注释）。
 * 三处必须共用本函数，否则会出现"权限树勾了也不生效"——历史断点：后端校验侧构造成
 * "sys/field/index"，而权限树侧构造成 "admin/Field"（另一套前缀 + 点号分隔 + 无 action）。
 *
 * @param string $app        应用目录（app_dir，如 sys / admin）
 * @param string $controller 控制器名（任意形态：`Field` / `field-set` / `Sys/Goods` / `Sys.Goods`）
 * @param string $action     方法名；为空时取 index（菜单级节点）
 * @return string 小写节点串
 */
function node_url(string $app, string $controller, string $action = ''): string
{
    // 控制器名归一（唯一入口，菜单侧与请求侧必须同源）：
    //   1) **层级分隔符 ` / ` 与 `.` 统一按段切分、仍用 `.` 连接**——多级控制器
    //      （`Sys/Goods`）在 TP 请求侧 `$request->controller()` 恒为点号形态（`Sys.Goods`），
    //      而 `cd_menu.controller_name` 存的是斜杠形态；不归一就会出现菜单侧
    //      `sys/sys/goods/index`、请求侧 `sys/sys.goods/index` 的"权限树勾了不生效"
    //      （历史断点模式，2026-09-15 打通多级控制器时一并修掉）；
    //   2) 段内 `-` / `_` 视作词分隔 → Studly（menu / field-set / field_set → menu / fieldset）；
    //   3) 整体转小写（节点串恒小写比较）。
    $segments = preg_split('#[/.]+#', $controller, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    foreach ($segments as &$seg) {
        $seg = str_replace(['-', '_'], ' ', (string) $seg);
        $seg = str_replace(' ', '', ucwords($seg));
    }
    unset($seg);
    $controller = implode('.', $segments);

    if ($action === '') {
        $action = 'index';
    }
    return strtolower(trim($app, '/') . '/' . $controller . '/' . $action);
}

/**
 * 运行期节点权限判定（2026-10-05）：供**视图层**决定"要不要渲染某个动作按钮"
 *
 * 与控制器侧 `Admin::initialize()` 的校验**同源**（同一套 session 键与超管判定）：
 *   · 应用名 = `app('http')->getName()`（layadmin / admin / sys），session 键即应用名；
 *   · 超级管理员（`is_super` 或按角色实时判定）→ 一律放行（与控制器一致）；
 *   · 其余 → 节点串须存在于 `session('{app}.nodes')`。
 *
 * 为什么必须是全局函数：视图产物是 TP 模板，骨架只能输出
 * `{if condition="has_node('layadmin/demo.alltype/delete')"}` 这类**运行期表达式**
 * （生成期无从知道当前登录者的权限），故判定入口必须可被模板直接调用。
 *
 * ⚠ 本函数只解决"按钮该不该显示"（体验 + 不暴露动作清单），**权限的硬边界始终在控制器**：
 * 即便前端渲染了按钮，未授权请求仍会被 `Admin::initialize()` 拦成「你没操作权限」。
 *
 * @param string $node 节点串（`node_url()` 的产物，如 layadmin/demo.alltype/delete）
 * @return bool
 * @see \base\PolicyGate 实现已收口到该门面；本函数只保证旧签名可用。
 */
function has_node(string $node): bool
{
    $appName = (string) app('http')->getName();
    $cfgUid  = app_login_cfg($appName);
    // 上下文解析仍留在本文件（S0 边界：迁移会改变短路顺序），决策交给门面。
    // S1 起多传两项：会话 uid（供策略 users 段匹配）与应用名（供应用级策略过滤）。
    return \base\PolicyGate::allowFromSession(
        $node,
        (bool) session($appName . '.is_super'),
        session($appName . '.role_ids'),
        (array) session($appName . '.nodes'),
        session($appName . '.' . $cfgUid['login_pk']),
        $appName
    );
}

/**
 * 指定用户的权限节点判定（JWT / API 轨，2026-10-22）
 *
 * 与 `has_node()` 同源：超管按 `role_is_super()` 判定，其余用户按
 * `cd_user_role` → `cd_access.purviewval` 查节点。差别只在**身份来源**：
 * `has_node()` 读会话（admin/layadmin），本函数按传入 uid 读库（api 段无会话）。
 *
 * 为什么单独一个函数而不是改 `has_node()` 的签名：视图模板大量直接调用
 * `has_node('...')`，加必填参数会破坏所有生成产物；JWT 侧只有中间件/服务调用，
 * 单独入口更安全。节点串一律由 `node_url()` 构造（禁止手拼）。
 *
 * @param mixed       $uid  用户主键（int / ULID 字符串）
 * @param string      $node 节点串（node_url() 产物）
 * @param string|null $app  应用目录；默认当前 HTTP 应用
 * @return bool
 * @see \base\PolicyGate 实现已收口到该门面；本函数只保证旧签名可用。
 */
function has_node_for_user($uid, string $node, ?string $app = null): bool
{
    return \base\PolicyGate::allowForUser($uid, $node, $app);
}

/**
 * 解析用户 role_id 字段为角色 ID 数组（多角色支持）
 *
 * 存储约定：cd_user.role_id 存「,」分隔的角色 ID（如 "1,3"），单角色退化为 "3"，
 * 首尾不加分隔符（兼容历史单值数据，无需数据迁移）。
 * 解析入口全局唯一，禁止各处自行 explode（否则单/多角色语义会漂移）。
 *
 * @param mixed $value role_id 原始值（字符串/数组/null）
 * @return array 去重升序的角色 ID 列表（纯数字保留为 int，ULID 保留为字符串 —— 原生类型透传）
 */
function role_ids($value): array
{
    $items = is_array($value) ? $value : explode(',', (string) $value);
    $ids   = [];
    foreach ($items as $item) {
        // ⚠️ 不得无条件 intval：ULID 主键下角色 ID 是 26 位字符串，intval 会全变成 1/0
        // （2026-09-24：正是它让 role_is_super() 对任意角色恒为 true，配方写权限节点被整段跳过）
        $trimmed = trim((string) $item);
        if ($trimmed === '' || $trimmed === '0') {
            continue;
        }
        // 纯数字段按 int 归一（与 int 主键时代的返回值逐字节一致）；ULID 形态（26 位 Crockford）原样保留；
        // 其余段（历史脏值/拼写错误）一律忽略 —— 与改造前"非数字段忽略"的语义保持一致
        if (ctype_digit($trimmed)) {
            $id = (int) $trimmed;
        } elseif (\base\Ulid::isValid($trimmed)) {
            $id = $trimmed;
        } else {
            continue;
        }
        $ids[$id] = $id;
    }
    ksort($ids);
    return array_values($ids);
}

/**
 * 查询用户的角色 ID 列表（cd_user_role 中间表为真源）
 *
 * cd_user 迁移到中间表后，用户-角色多对多由 user_role 承载；
 * role_ids() 仍保留仅作字符串解析兼容（历史数据/导入场景）。
 * 解析入口全局唯一，禁止各处自行查询中间表，防语义漂移。
 *
 * @param mixed $userId 用户主键（int 自增 或 CHAR(26) ULID）
 * @return array 去重升序的角色 ID 列表（int 或 ULID 字符串）
 */
function user_role_ids($userId): array
{
    if (empty($userId)) {
        return [];
    }
    $ids = \data\model\UserRole::where('user_id', $userId)
        ->whereNull('delete_time')
        ->order('role_id asc')
        ->column('role_id');
    // ⚠️ 不得 intval：ULID 主键下角色 ID 是 26 位字符串，intval 会**全部变成 0**（2026-09-24）
    return array_values($ids);
}

/**
 * 判断角色值是否具备超级管理员身份（多角色下"含超管角色即超管"）
 *
 * ## 超管角色 ID 怎么来（三层，按可信度）
 *
 * ① 应用 config 的 `login_super_role`（**显式配置优先**，允许各应用指定自己的超管角色）；
 * ② 若 ① 未配置或配置值与任何角色都对不上 ⇒ **回落到"标准超管角色"**
 *    （`cd_role` 里 `is_sys=1` 的那一个，即平台自带的「超级管理员」）；
 * ③ 都取不到 ⇒ 按配置默认值 `1`（int 主键时代的历史口径），此时**基本判定不出超管** ——
 *    这是有意的：宁可不给超管权限，也不要误判任意角色为超管（见下"为什么禁止 (int)"）。
 *
 * ## ⚠ 为什么加 ② 这一层（2026-10-13 实测踩到）
 *
 * `login_super_role` 这个键**全库没有任何代码写入点** —— 只被读取，
 * 老应用的该值是**历史手工写进 `cd_application.config` 的**（实测 5 个存量应用都有，
 * 且都指向同一个超级管理员角色 ULID）。
 *
 * 于是**新建的应用一律没有这个键** ⇒ 回落默认值 `1` ⇒ **ULID 主键下永远匹配不上**
 * ⇒ 超管判定失效 ⇒ 登录后访问任何菜单都被 `Admin::initialize()` 拦成
 * `{"status":411,"msg":"你没操作权限"}`。实测：新建的 naive/shadcn 应用点击即 411。
 *
 * 这类"**配置键只读不写、默认值属于上一个主键时代**"的组合，
 * 会让每一个新建应用都静默地缺少超管 —— 靠"记得手工补配置"是治不住的，故在判定处做兜底。
 *
 * ## ⚠ 为什么禁止 `(int)`（历史事故，勿回退）
 *
 * 2026-09-24 实测：ULID 主键下 `(int)$roleId` 恒得 1，会让 `role_is_super()` 对
 * **任意角色恒为 true**（配方写权限节点被整段跳过）。故两侧一律按**字符串**比对。
 *
 * @param mixed       $roleValue role_id 原始值（字符串/数组）
 * @param string|null $app       目标应用目录，默认当前 HTTP 应用
 * @return bool
 */
function role_is_super($roleValue, ?string $app = null): bool
{
    // 主键原生类型透传：两侧一律按字符串比对（int 时代 "1" vs "1"、ULID 时代 26 位串）
    // —— 禁止 `(int)`：ULID 强转 int 恒得 1，会让任意角色被误判为超管（2026-09-24 实测）
    $super = (string) app_cfg($app, 'login_super_role', 1);

    $ids = array_map(static fn($v): string => (string) $v, role_ids($roleValue));
    if ($ids === []) {
        return false;
    }
    if (in_array($super, $ids, true)) {
        return true;
    }

    // ② 回落标准超管角色（`cd_role.is_sys = 1`）
    //
    // ⚠ 查不到就**原样返回 false**，不抛异常：本函数在登录链路里被调用，
    //   元数据表不可用时（如安装期）不该把登录整个打断。
    $canonical = super_role_id($app);
    if ($canonical !== '' && in_array($canonical, $ids, true)) {
        return true;
    }

    return false;
}

if (!function_exists('role_snapshot_fresh')) {
    /**
     * 会话里的「角色快照」是否仍然有效（2026-12-03）
     *
     * ## 为什么需要
     *
     * 后台会话把**登录那一刻**的角色 id 存进 session（`{app}.role_ids`），此后不再更新。
     * 角色被软删 / 停用后，会话本身仍能通过签名校验（用户确实"登录着"）。此时：
     *   · **页面级**节点校验是**实时查库**的（`has_node()` 查 `cd_access`，删角色会级联软删授权行）⇒ 会 403，挡住了主路径；
     *   · 但 `login_only` 动作（上传族 `Upload/uploadUeditor` 等）**不校验节点**，
     *     它们内部若走行级范围（如 `base\FileSite` 依赖 `data_scope_where('owner_id')`），
     *     会因"取不到角色"而回落**"不限"** ⇒ 能看到本不该看的数据（残留口子）。
     *
     * 故在会话闸门处统一 fail closed：快照失效即视为登录态失效。
     *
     * ## 口径
     *
     *   · 角色列表为空（无角色）→ `false`（无角色账号不应持有后台会话）；
     *   · 任一角色查不到（已软删）或 `status != 1`（停用）→ `false`；
     *   · 全部有效 → `true`。
     *
     * 成本：每请求 1 次主键 `count()`（后台页面本身是多查询场景，可接受；如需优化可在会话内短期缓存）。
     *
     * @param mixed $roleValue 会话里的角色值（数组 / 逗号串，经 {@see role_ids()} 归一）
     * @return bool
     */
    function role_snapshot_fresh($roleValue): bool
    {
        $ids = role_ids($roleValue);
        if ($ids === []) {
            return false;
        }

        $ok = \data\model\Role::whereIn('role_id', $ids)
            ->whereNull('delete_time')
            ->where('status', 1)
            ->count();

        return $ok === count($ids);
    }
}

/**
 * 标准超管角色 ID（平台自带的「超级管理员」，`cd_role.is_sys = 1`）
 *
 * 同一次请求内静态缓存（登录链路里会被反复调用）。
 *
 * ⚠ 只认 `status=1` 且未软删的行；**优先取本应用的 `is_sys` 角色**，
 *   本应用没有该角色时才回落全库 `sortid` 最小的一条。
 *
 * ## ⚠ 为什么必须按应用优先（2026-11-04 实测事故：登录后侧栏全空）
 *
 * 原实现只查全库 `is_sys=1 ORDER BY sortid ASC LIMIT 1`，不按应用过滤。
 * 开发库里残留的 3 个测试角色 `tmp_rra_sysrole`（`is_sys=1`、`sortid=0`、
 * `app_id` 指向 admin 应用）恒排在真正的「超级管理员」（`sortid=1`、sys 应用）之前
 * ⇒ `role_is_super()` 的第二层回落（config 的 `login_super_role` 对不上时启用）
 *   **恒返回落测试角色** ⇒ admin 等账号在 sys 应用里被判"非超管" ⇒
 *   登录时 `nodes=[]`（sys 的 `cd_access` 本就靠超管跳过，没有节点行）⇒
 *   `getSubMenu()` 把整棵菜单树过滤干净 ⇒ **登录成功但全站没菜单、全没权限**。
 *
 * 应用隔离后的语义与"每个应用一个超管角色"的元数据口径一致：
 * `cd_role` 自带 `app_id`，一个应用只应有一条 `is_sys=1` 的角色。
 *
 * @param string|null $app 目标应用目录；默认取当前 HTTP 应用名
 * @return string 角色 ID；取不到时空串
 */
function super_role_id(?string $app = null): string
{
    static $cache = [];

    // 缓存键：与 `app_cfg()` **同口径**解析当前应用（`app('http')->getName()`），
    // 保证"同一个应用在一次请求内只查一次"。
    // ⚠ 不在 CLI 环境下也没有 http 应用（如 `php gtsys` 命令）时会抛错 —— 故整体 try 包住。
    try {
        $key = (string) ($app ?: app('http')->getName());
    } catch (\Throwable $e) {
        $key = (string) $app;
    }

    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }

    try {
        // ① 本应用优先：按 app_dir 反查 app_id，只认本应用的 is_sys 角色。
        //    这样其它应用的残留测试角色（哪怕 is_sys=1、sortid 更小）都不会越界污染。
        $appId = '';
        try {
            $dir   = $key !== '' ? $key : (string) app('http')->getName();
            $appId = (string) (\data\model\Application::where('app_dir', $dir)
                ->whereNull('delete_time')
                ->value('app_id') ?? '');
        } catch (\Throwable $e) {
            $appId = ''; // 应用名解析不出来时跳过第一层，走全库回落
        }

        if ($appId !== '') {
            $row = \think\facade\Db::name('role')
                ->where('is_sys', 1)
                ->where('status', 1)
                ->where('app_id', $appId)
                ->whereNull('delete_time')
                ->order('sortid', 'asc')
                ->find();
            if ($row) {
                return $cache[$key] = (string) $row['role_id'];
            }
        }

        // ② 全库回落：本应用没有 is_sys 角色（未声明超管的存量应用 / CLI 无应用上下文）。
        //    排除第一层已覆盖的正常场景后，这里只在"确实没有本应用超管角色"时兜底。
        $row = \think\facade\Db::name('role')
            ->where('is_sys', 1)
            ->where('status', 1)
            ->whereNull('delete_time')
            ->order('sortid', 'asc')
            ->find();
        return $cache[$key] = $row ? (string) $row['role_id'] : '';
    } catch (\Throwable $e) {
        return $cache[$key] = '';
    }
}

/**
 * 当前 HTTP 应用主键（cd_application.app_id，按 app_dir 反查）
 *
 * 同一次请求内静态缓存（一个请求只服务一个应用）；应用缺失 / 元数据表不可用时返回 0，
 * 调用方按"未知应用"处理（应用隔离片段会因此拒绝跨应用数据，方向安全）。
 *
 * @return int|string 应用主键（int 自增 或 ULID 串）；未知返回 0
 */
function current_app_id(): int|string
{
    static $appId = null;
    if ($appId !== null) {
        return $appId;
    }
    $appId = 0;
    try {
        // 主键原生类型透传：不得 (int)（ULID 强转恒得 1）
        $appId = \data\model\Application::where('app_dir', app('http')->getName())
            ->whereNull('delete_time')
            ->value('app_id') ?? 0;
    } catch (\Throwable $e) {
        $appId = 0; // 元数据不可用时不阻断请求
    }
    return $appId;
}

/**
 * 平台级管理后台判定：该应用可**跨应用**管理角色 / 用户权限
 *
 * 口径（2026-09-14 用户明确）：`cd_application.is_default=1` 且 `app_dir != 'sys'`——
 *   - 默认应用 `admin`(278) 是交付给客户的管理后台，可管理**所有应用**的角色与用户权限；
 *   - 后续 `createApplication` 生成的后台应用 `is_default=0` → 天然只能管理本应用
 *     （角色按 `app_id` 隔离，见生成器注入的"应用隔离"片段）；
 *   - `sys`(1) 是 gtsys 自带开发工具台（不交付），另有自己的元数据管理入口，不参与本判定。
 *
 * 消费方：角色管理产物（读隔离 / 写归属，运行期判定）、权限分配页 Auth（是否允许操作
 * 非本应用角色与节点）。
 *
 * @param string|null $app 目标应用目录；默认当前 HTTP 应用
 * @return bool
 */
function is_platform_app(?string $app = null): bool
{
    static $cache = [];
    $app = $app ?: app('http')->getName();
    if (array_key_exists($app, $cache)) {
        return $cache[$app];
    }
    if ($app === 'sys') {
        return $cache[$app] = false;
    }
    try {
        $isDefault = (int) \data\model\Application::where('app_dir', $app)
            ->whereNull('delete_time')
            ->value('is_default');
    } catch (\Throwable $e) {
        $isDefault = 0; // 元数据不可用时按"非平台应用"处理（更严格）
    }
    return $cache[$app] = ($isDefault === 1);
}

/**
 * 应用主键 → 应用目录（app_dir）；未知 / 已软删返回 ''
 *
 * 权限分配页跨应用授权时用：角色归属 `app_id` → 该应用的节点前缀（app_dir）。
 *
 * @param int|string $appId 应用主键（int 自增 / ULID 字符串）
 * @return string 应用目录；未知返回 ''
 */
function app_dir_by_id($appId): string
{
    // ULID 主键下不得 (int) 强转（会截断成数字前缀），改用显式「无主键」判定
    if ($appId === null || $appId === '' || $appId === 0 || $appId === '0') {
        return '';
    }
    static $cache = [];
    if (array_key_exists($appId, $cache)) {
        return $cache[$appId];
    }
    try {
        $dir = (string) \data\model\Application::where('app_id', $appId)
            ->whereNull('delete_time')
            ->value('app_dir');
    } catch (\Throwable $e) {
        $dir = '';
    }
    return $cache[$appId] = $dir;
}

/**
 * 指定应用的（未软删）角色 ID 集合
 *
 * 权限分配与"用户管理按应用隔离"共用同一口径：角色归属应用由 cd_role.app_id 决定。
 *
 * @param int|string $appId 应用主键（int 自增 / ULID 字符串）
 * @return int[]|string[] 角色 ID 列表（升序去重）
 */
function app_role_ids($appId): array
{
    if ($appId === null || $appId === '' || $appId === 0 || $appId === '0') {
        return [];
    }
    $ids = \data\model\Role::where('app_id', $appId)
        ->whereNull('delete_time')
        ->order('role_id asc')
        ->column('role_id');
    // ⚠️ 不得 array_map('intval')：cd_role.role_id 可为 ULID，intval 会把 id 全变 0
    return array_values(array_unique($ids));
}

/**
 * 指定应用"归属用户"ID 集合（绑定了本应用任一角色的用户）
 *
 * `cd_user` 是全局账号表、没有 app_id 列，用户的应用归属经 `cd_user_role` → `cd_role.app_id`
 * 间接确定；非平台应用的用户管理据此只显示本应用的用户（见生成器"用户管理按应用隔离"口径）。
 *
 * @param int|string $appId 应用主键（int 自增 / ULID 字符串）
 * @return int[]|string[] 用户 ID 列表（升序去重）；本应用无角色时返回空数组
 */
function app_user_ids($appId): array
{
    $roleIds = app_role_ids($appId);
    if (!$roleIds) {
        return [];
    }
    $uids = \data\model\UserRole::whereIn('role_id', $roleIds)
        ->whereNull('delete_time')
        ->column('user_id');
    // ⚠️ 不得 array_map('intval')：cd_user.user_id 可为 ULID（同 app_role_ids）
    return array_values(array_unique($uids));
}

/**
 * 通用「URL 模板 → 权限节点」换算（菜单 url / 动作 jump 共用）
 *
 * URL 形态约定（与 Index::getSubMenu 的 url() 生成规则一致）：
 *   - 外链（含 ://）→ ''（不参与节点体系）；
 *   - ≥3 段（app/controller/action）→ 取前三段构造节点；
 *   - 2 段（controller/action）→ 补当前应用；
 *   - 1 段 → 视作控制器（仅在未显式给 controller 时）；
 *   - 空 URL → 回落 controller + action（action 默认 index）。
 *
 * @param string $url        URL 模板（可空）
 * @param string $app        应用目录
 * @param string $controller 回落的控制器名（可空）
 * @param string $action     回落的方法名（可空，默认 index）
 * @return string 节点串；无法推导时为 ''
 */
function url_node(string $url, string $app, string $controller = '', string $action = ''): string
{
    $url = trim($url);
    if ($url !== '' && !str_contains($url, '://')) {
        $parts = array_values(array_filter(explode('/', trim($url, '/')), 'strlen'));
        $count = count($parts);
        if ($count >= 3) {
            return node_url($parts[0], $parts[1], $parts[2]);
        }
        if ($count === 2) {
            return node_url($app, $parts[0], $parts[1]);
        }
        if ($count === 1 && $controller === '') {
            return node_url($app, $parts[0], 'index');
        }
    }
    if ($controller === '' || $controller === '-') {
        return '';
    }
    return node_url($app, $controller, $action);
}

/**
 * 由菜单记录推导其权限节点（侧栏过滤 / 权限树候选共用，保证与后端校验同源）
 *
 * 规则：外链菜单无节点；内链 URL 以 URL 为准（link 类型菜单常无 controller_name）；
 * 模块菜单用 controller_name + index（多级控制器名可含 '.'，两侧统一小写不会错配）。
 *
 * @param array  $menu 菜单记录（cd_menu 行，需含 url / controller_name）
 * @param string $app  应用目录（app_dir）
 * @return string 节点串；无法推导时为 ''
 */
function menu_node(array $menu, string $app): string
{
    return url_node(
        (string) ($menu['url'] ?? ''),
        $app,
        trim((string) ($menu['controller_name'] ?? '')),
        'index'
    );
}

/**
 * 图标类名归一：补 Font Awesome 基础类 `fa`，产出可直接写入 class 属性的完整类名
 *
 * 背景（2026-09-18 修复）：`cd_menu.menu_icon` 历史数据两种写法混用 ——
 * 「测试」组 29 条只存 `fa-calculator`（缺基础类），而侧边栏叶子节点直出
 * `<i class="{$pmenu.icon}">`（H+ 模板的父级分支反而硬编码了 `fa `），
 * 于是这批菜单图标全部空白（FA4 必须 `fa` + `fa-xxx` 同时存在才出字形）。
 * 归一放在后端数据件而非模板：存量脏元数据、客户库旧数据、未来新增脏值一次兜住，
 * 也不必为改模板而重生成存量视图。
 *
 * 口径：空值 → 默认图标；单个类名（无空格）→ 补 `fa `；已含多个类名 → 原样返回
 * （layui-icon / glyphicon 等其它图标体系写全两个类名时同样走原样分支）。
 *
 * @param string|null $icon    元数据里的图标类名（如 'fa fa-folder' 或 'fa-folder'）
 * @param string      $default 空值时的默认图标类名
 * @return string 完整类名；入参与默认值都为空时返回空串
 */
function menu_icon_class(?string $icon, string $default = 'fa fa-clone'): string
{
    $icon = trim((string) $icon);
    if ($icon === '') {
        $icon = trim($default);
    }
    if ($icon === '') {
        return '';
    }

    // 已含空格＝已写全（可能多类名），原样输出；单类名补基础类
    return str_contains($icon, ' ') ? $icon : 'fa ' . $icon;
}

/**
 * 动作图标类名归一：补基础类 `fa` + **退化值回落到动作类型默认图标**
 *
 * 背景（2026-09-18，续 `menu_icon_class()` 的菜单图标批次）：`cd_action.icon` 存量脏值两类 ——
 * ① 只剩图标体系基础类 `fa`（没有字形名，20 条）、② 缺基础类的单类名 `fa-cogs`（1 条）；
 * 而 admin 段工具栏按钮直出 `<i class="{$a['icon']}">`（骨架
 * `gen/admin/view/skeleton/partial/_button.php`），FA4 必须 `fa` + `fa-xxx` **同时存在**才出字形
 * → 这批动作的按钮图标整片空白（实测 `app/sys/view/demo_actions/index.html` 里的 `<i class="fa">`）。
 *
 * 与 `menu_icon_class()` 的差别：动作图标有**类型默认值**（`sysaction.php` 各 type 的 `icon`），
 * 退化/空值应回落到类型默认，而不是固定成某一个图标 —— 故由调用方把类型默认值传进来。
 *
 * 口径：空值 / 只剩基础类 → 用 $typeDefault；再退化 → 交 `menu_icon_class()` 出最终兜底
 * `fa fa-clone`；单类名补 `fa `；已含多类名原样。
 *
 * @param string|null $icon        元数据里的图标类名（如 'fa fa-eye' / 'fa-eye' / 'fa' / ''）
 * @param string      $typeDefault 动作类型默认图标（sysaction 的 icon；可空）
 * @return string 可直接写入 class 属性的完整类名
 */
function action_icon_class(?string $icon, string $typeDefault = ''): string
{
    // 各图标体系的**基础类**：单出现它们（无字形名）时 class 有效但渲染不出任何字形
    $bare = ['fa', 'fas', 'far', 'fab', 'glyphicon', 'layui-icon'];

    // 可用性判据：非空且不只是基础类
    $usable = static function (string $v) use ($bare): bool {
        $v = trim($v);
        return $v !== '' && !in_array(strtolower($v), $bare, true);
    };

    $icon = trim((string) $icon);
    if (!$usable($icon)) {
        $icon = trim($typeDefault); // 退化值 → 回落动作类型默认图标
    }
    if (!$usable($icon)) {
        $icon = '';                 // 类型默认也退化 → 交给 menu_icon_class() 出最终兜底
    }

    return menu_icon_class($icon === '' ? null : $icon, 'fa fa-clone');
}

/**
 * HTML 转义输出列表数据
 * @param array $list 数据列表
 * @param bool $err_status 无数据时是否抛出异常
 * @return array
 */
function htmlOutList($list, $err_status = false)
{
    $res = [];
    foreach ($list as $key => $row) {
        $res[$key] = checkData($row, $err_status);
    }
    return $res;
}

//err_status  没有数据是否抛出异常 true 是 false 否
function checkData($data, $err_status = true)
{
    if (empty($data) && $err_status) {
        abort(412, '没有数据');
    }

    if (is_object($data)) {
        $data = $data->toArray();
    }

    // 标量直接返回，避免 foreach 报错
    if (!is_array($data)) {
        return html_out($data);
    }

    foreach ($data as $k => $v) {
        if (is_array($v)) {
            // 数组（含空数组）递归处理；嵌套空数组不应触发顶层"无数据"abort，故传 false
            $data[$k] = checkData($v, false);
        } elseif ($v === null) {
            // 空值保持原样，避免 htmlspecialchars_decode(null) 触发 PHP 8 弃用警告
            $data[$k] = null;
        } else {
            $data[$k] = html_out($v);
        }
    }
    return $data;
}

//html代码输入
function html_in($str)
{
    if ($str === null) return '';
    $str = htmlspecialchars($str, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $str = addslashes($str);
    return $str;
}


//html代码输出
function html_out($str)
{
    if ($str === null) return '';
    $str = htmlspecialchars_decode($str);
    $str = stripslashes($str);
    return $str;
}

/**
 * 当前会话的 CSRF token（2026-10-24，P1 安全整改）
 *
 * 布局 `<meta name="csrf-token">` 与前端 `$.ajaxSetup` 注入 `X-CSRF-Token` 头；
 * 后端校验见 `app\middleware\CsrfGuard`（只对"已有 admin 会话"的写方法生效）。
 *
 * 不区分登录态一律生成：登录页/首页主框架渲染时机不同，未登录也下发无害
 * （中间件对无会话请求直接放行，token 只是页面上的一个随机串）。
 */
function csrf_token(): string
{
    $token = (string) session('_csrf_token', '');
    if ($token === '') {
        $token = bin2hex(random_bytes(16));
        session('_csrf_token', $token);
    }
    return $token;
}

//富文本 XSS 净化（type27 ueditor 入库前，2026-09-10）：HTML 还原后剥 <script>/<iframe>/事件属性等
//危险标签，保留常用标签与 href/src（HTMLPurifier 为 composer 间接依赖，间接 autoload 已注册；
//缓存目录用系统临时目录，不依赖 TP runtime 路径，契约测试/多进程均可写）
function purify_html($str)
{
    if ($str === null || $str === '') return '';
    static $purifier = null;
    if ($purifier === null) {
        $cacheDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gtsys_html_purifier';
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0755, true);
        }
        $config = HTMLPurifier_Config::createDefault();
        $config->set('Cache.SerializerPath', $cacheDir);
        $purifier = new HTMLPurifier($config);
    }
    return $purifier->purify($str);
}

//后台sql输入框语句过滤
function sql_replace($str)
{
    $farr = ["/insert[\s]+|update[\s]+|create[\s]+|alter[\s]+|delete[\s]+|drop[\s]+|load_file|outfile|dump/is"];
    $str = preg_replace($farr, '', $str);
    return $str;
}

//上传文件黑名单过滤
function upload_replace($str)
{
    // 匹配 php 系列后缀（含大小写、加点号边界），避免误删正常文件名
    $farr = ["/\bphp\s*$|\.(?:php|php3|php4|php5|phtml|pht|phar)\b/is"];
    $str = preg_replace($farr, '', $str);
    return $str;
}

/**
 * 解析上传类字段存储值（多图上传 type13 / 多文件上传 type15）
 *
 * 存储约定（2026-09-11 起支持图片描述，与前端 public/admin/js/upload.js 严格对应）：
 *   - 条目之间用 | 分隔（沿用原约定 → 存量数据 url1|url2 天然兼容，无 @@ 的条目视为「无描述」）；
 *   - 条目内 URL 与描述用 @@ 分隔：url@@描述；
 *   - 描述由前端 encodeURIComponent 百分号编码后写入（单引号另编码为 %27，因 encodeURIComponent
 *     不转义 ' ，而生成视图里 srcs 是单引号 JS 字面量）：描述里的 | 与 @@ 都会被编码，
 *     不会破坏分隔语义；且编码结果只含 % 与十六进制/未保留字符，不含引号、尖括号、&，
 *     可原样通过全局 html_in 过滤（app/Request.php 的 filter），落库不会被实体化。
 *
 * @param mixed $value 字段存储值
 * @return array 条目列表，每项 ['url'=>原始URL, 'desc'=>原始描述,
 *                             'url_attr'=>HTML属性转义URL, 'desc_attr'=>HTML属性转义描述]
 */
function upload_items($value): array
{
    $items = [];
    foreach (explode('|', (string) $value) as $segment) {
        // 跳过空段（尾部/连续 | 产生的空条目，与既有 explode + array_filter(trim) 行为一致）
        $segment = trim($segment);
        if ($segment === '') {
            continue;
        }
        // 只按第一个 @@ 切分：描述已百分号编码，条目内不会再出现第二个 @@
        $pos = strpos($segment, '@@');
        $url = $pos === false ? $segment : substr($segment, 0, $pos);
        // URL 落库前经过全局 html_in（htmlspecialchars + addslashes），此处用 html_out 还原原文：
        // 前端 JS 从隐藏域读到的也是浏览器解码后的原文，两侧必须一致；显式还原后 url_attr
        // 再按属性转义一次，避免「存储实体 + 输出再转义」造成 &amp;amp; 双重编码。
        // 描述不做 html_out：它是百分号编码串，本身不含实体字符，且解码后可能合法含 & 文本。
        $url = html_out($url);
        $desc = $pos === false ? '' : rawurldecode(substr($segment, $pos + 2));
        $items[] = [
            'url'       => $url,
            'desc'      => $desc,
            'url_attr'  => htmlspecialchars($url, ENT_QUOTES, 'UTF-8'),
            'desc_attr' => htmlspecialchars($desc, ENT_QUOTES, 'UTF-8'),
        ];
    }
    return $items;
}

/**
 * 取上传类字段的 URL 列表（丢弃描述）
 * 用于 row/value 场景的纯文本兜底（导出等消费方只认 URL，不应看到 @@百分号编码串）
 *
 * @param mixed $value 字段存储值
 * @return array URL 列表
 */
function upload_urls($value): array
{
    return array_column(upload_items($value), 'url');
}

/**
 * 渲染单个上传图片的 <img> 标签（描述输出为 alt/title，鼠标悬停可见）
 * 详情页、列表兜底渲染共用；URL 与描述均已按 HTML 属性转义（见 upload_items）
 *
 * @param array  $item  upload_items() 的单个条目
 * @param string $style 内联样式，空串不输出 style 属性
 * @return string
 */
function upload_img_tag(array $item, string $style = 'max-width:120px;margin-right:5px'): string
{
    return '<img src="' . $item['url_attr'] . '"'
        . ($item['desc'] !== '' ? ' alt="' . $item['desc_attr'] . '" title="' . $item['desc_attr'] . '"' : '')
        . ($style !== '' ? ' style="' . $style . '"' : '') . '>';
}

/**
 * 渲染单个上传文件的下载链接（描述输出为 title，鼠标悬停可见）
 * 详情页/只读场景多文件列表用；URL、描述与文件名均已转义
 *
 * @param array  $item  upload_items() 的单个条目
 * @param string $class 链接样式类，空串不输出 class 属性
 * @return string
 */
function upload_file_tag(array $item, string $class = 'btn btn-xs btn-default'): string
{
    // 文件名用 URL 的 basename（与模板原 `{$vo|basename}` 行为一致），转义后输出
    $name = htmlspecialchars(basename($item['url']), ENT_QUOTES, 'UTF-8');
    return '<a href="' . $item['url_attr'] . '"'
        . ($item['desc'] !== '' ? ' title="' . $item['desc_attr'] . '"' : '')
        . ($class !== '' ? ' class="' . $class . '"' : '')
        . '>' . $name . '</a>';
}

/**
 * 渲染单个上传媒体的播放器标签（视频 / 音频展示模板专用，2026-11-23）
 *
 * 为什么要有这个 helper：`video.php` / `audio.php` 两个**字段显示模板**（不是字段类型）
 * 与服务端兜底分支都要出 `<video>` / `<audio>`，属性转义（URL 含引号、描述含 `"`）、
 * 描述落 title、`controls/preload` 口径必须**一处实现**；分散到模板里手拼必然分叉，
 * 与 `upload_img_tag()` / `upload_file_tag()` 同属「上传条目 → HTML 片段」一族。
 *
 * 入参条目来自 `upload_items()`（url/desc/url_attr/desc_attr 已就绪）；传部分键时按
 * url/desc 现场转义兜底，保证任何调用方都拿不到裸属性。
 *
 * @param array  $item  upload_items() 的单个条目
 * @param string $kind  'video'（默认）或 'audio'
 * @param string|null $style 内联样式；**null = 按类型取默认尺寸**（视频 480×320、音频 420 宽），
 *                           空串 = 不输出 style 属性
 * @return string
 */
function upload_media_tag(array $item, string $kind = 'video', ?string $style = null): string
{
    $tag = strtolower($kind) === 'audio' ? 'audio' : 'video';
    if ($style === null) {
        // 默认尺寸只在调用方不关心样式时兜底；模板里通常显式传（详情大、列表小）
        $style = $tag === 'audio' ? 'max-width:420px;' : 'max-width:480px;max-height:320px;';
    }
    $desc = (string) ($item['desc'] ?? '');
    // url_attr / desc_attr 已由 upload_items() 按 ENT_QUOTES 转义；缺失时现场补，禁止裸值落属性
    $urlAttr  = (string) ($item['url_attr'] ?? htmlspecialchars((string) ($item['url'] ?? ''), ENT_QUOTES, 'UTF-8'));
    $descAttr = (string) ($item['desc_attr'] ?? htmlspecialchars($desc, ENT_QUOTES, 'UTF-8'));
    $title     = $desc !== '' ? ' title="' . $descAttr . '"' : '';
    $styleAttr = $style !== '' ? ' style="' . $style . '"' : '';

    return '<' . $tag . ' controls preload="metadata" src="' . $urlAttr . '"'
        . $title . $styleAttr . '></' . $tag . '>';
}

//查询方法过滤
function serach_in($str)
{
    $farr = ["/^select[\s]+|insert[\s]+|and[\s]+|or[\s]+|create[\s]+|update[\s]+|delete[\s]+|alter[\s]+|count[\s]+|\'|\/\*|\*|\.\.\/|\.\/|union|into|load_file|outfile/i"];
    $str = preg_replace($farr, '', html_in($str));
    return trim($str);
}


//返回字段定义的时间格式
function getTimeFormat($val)
{
    $defaultVal = $val['default_value'] ?? '';
    $default_time_format = explode('|', $defaultVal);
    $time_format = $default_time_format[0];
    if (!$time_format || $defaultVal == 'null') {
        $time_format = 'Y-m-d H:i:s';
    }
    return $time_format;
}

/**
 * 过滤掉空的数组
 * @access protected
 * @param  array        $data     数据
 * @return array
 */
function filterEmptyArray($data = [])
{
    foreach ($data as $k => $v) {
        if (!$v && $v !== 0)
            unset($data[$k]);
    }
    return $data;
}

/**
 * tp官方数组查询方法废弃，数组转化为现有支持的查询方法
 * @param array $data 原始查询条件
 * @return array
 */
function formatWhere($data)
{
    $where = [];
    foreach ($data as $k => $v) {
        if (is_array($v)) {
            // 数组条件必须至少含 操作符 和 值 两个元素
            if (!isset($v[0], $v[1])) {
                continue;
            }
            if (($v[1] !== null && !is_array($v[1])) || (is_array($v[1]) && isset($v[1][0]) && $v[1][0] !== null)) {
                $op = strtolower($v[0]);
                switch ($op) {
                    //模糊查询
                    case 'like':
                        // like 值必须是标量，数组直接跳过避免 Array to string conversion
                        if (is_array($v[1])) continue 2;
                        $v[1] = '%' . $v[1] . '%';
                        break;

                    //表达式查询
                    case 'exp':
                        $v[1] = Db::raw($v[1]);
                        break;
                }
                // 保留原始操作符传递给查询构建器
                $where[] = [$k, $v[0], $v[1]];
            }
        } else {
            if ($v !== null && $v !== '') {
                $where[] = [$k, '=', $v];
            }
        }
    }
    return $where;
}


/**
 * 获取文件上传服务器地址
 * @return string
 */
function getUploadServerUrl()
{
    $appname = app('http')->getName();
    if (config('my.oss_status') && config('my.oss_upload_type') == 'client') {
        switch (config('my.oss_default_type')) {
            case 'qiniuyun':
                $serverurl = 'http://up-z0.qiniup.com?&' . url($appname . '/Base/getOssToken') . '&' . config('my.qny_oss_domain');
                break;

            case 'ali':
                $serverurl = getendpoint(config('my.ali_oss_endpoint')) . '?&' . url($appname . '/Base/getOssToken');
                break;
        }
    } else {
        $serverurl = url($appname . "/Upload/uploadImages");
    }

    return $serverurl;
}

/**
 * 获取当前应用 Upload 控制器指定方法的地址（富文本/markdown 编辑器上传用，2026-09-09）
 * 与 getUploadServerUrl() 同构：编辑器上传接口与普通上传同居 Upload 控制器
 * （ueditor → uploadUeditor、markdown → markDownUpload），业务应用 Upload 控制器
 * 由 app/sys/template/admin/controller/Upload.php 蓝图部署，方法齐备。
 * @param string $method Upload 控制器方法名（默认 uploadImages，等价 getUploadServerUrl）
 * @return string
 */
function getEditorUploadUrl($method = 'uploadImages')
{
    return url(app('http')->getName() . "/Upload/{$method}");
}

/**
 * 获取阿里 OSS Endpoint 地址
 * @param string $str 原始 endpoint 地址
 * @return string
 */
function getendpoint($str)
{
    if (strpos(config('my.ali_oss_endpoint'), 'aliyuncs.com') !== false) {
        if (strpos($str, 'https') !== false) {
            $point = 'https://' . config('my.ali_oss_bucket') . '.' . substr($str, 8);
        } else {
            $point = 'http://' . config('my.ali_oss_bucket') . '.' . substr($str, 7);
        }
    } else {
        $point = config('my.ali_oss_endpoint');
    }
    return $point;
}

//导出excel表头设置
function getTag($key3, $no = 100)
{
    $data = [];
    $key = ord("A");
    $key2 = ord("@");
    for ($n = 1; $n <= $no; $n++) {
        if ($key > ord("Z")) {
            $key2 += 1;
            $key = ord("A");
            $data[$n] = chr($key2) . chr($key);
        } else {
            if ($key2 >= ord("A")) {
                $data[$n] = chr($key2) . chr($key);
            } else {
                $data[$n] = chr($key);
            }
        }
        $key += 1;
    }
    return $data[$key3];
}
/**
 * 实例化数据库类
 * @param string        $name 操作的数据表名称（不含前缀）
 * @param array|string  $config 数据库配置参数
 * @param bool          $force 是否强制重新连接
 * @return \think\db\Query
 */
if (!function_exists('db')) {
    function db($name = '', $connect = '')
    {
        if (empty($connect)) {
            $connect = config('database.default');
        }
        return Db::connect($connect, false)->name($name);
    }
}
/**
 * 获取指定应用的配置项（自动加载该应用的配置）
 * @param string $app     应用名，如 'admin'
 * @param string $key     配置键名，支持点语法，如 'database.hostname'
 * @param mixed  $default 默认值
 * @return mixed
 */
function config_app($app, $key = null, $default = null)
{
    static $loaded = []; // 缓存已加载的应用配置，避免重复加载

    // 如果该应用配置尚未加载，则加载
    if (!isset($loaded[$app])) {
        $appPath = app()->getBasePath() . $app . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR;
        if (is_dir($appPath)) {
            // 加载该应用下 config 目录中的所有配置文件（类似框架的自动加载）
            $files = glob($appPath . '*.php');
            foreach ($files as $file) {
                $configName = pathinfo($file, PATHINFO_FILENAME); // 例如 'app', 'database'
                $configData = include $file;
                // 使用作用域（scope）为 'app.' . $app . '.' . $configName 或直接用应用名作为作用域
                // 建议用应用名作为作用域，方便统一管理
                \think\facade\Config::set($configData, $app . '.' . $configName);
            }
            $loaded[$app] = true;
        } else {
            // 应用配置目录不存在，记录或忽略
            $loaded[$app] = false;
        }
    }

    // 如果未传 $key，则返回该应用的所有配置（可选）
    if ($key === null) {
        // 返回该应用所有配置（需自行实现，这里简略）
        return null;
    }

    // 从指定作用域读取配置
    return \think\facade\Config::get($key, $default, $app);
}

/**
 * 读取 app/sys/config 下的配置数组（**交付环境没有 app/sys 时返回默认值**）
 *
 * 背景：`app/sys` 按交付边界（易错点知识库 §19）不随产品交付，但业务应用运行期仍要读
 * sysfield / sysaction / systype 等"元配置源"（字段/动作/类型下拉的显示名）。
 * 这些读取点此前直接 `include`，在无 sys 的轻应用里会 Warning + 后续 fatal；
 * 统一经本函数收口：文件不存在返回 `$default`（调用方按"空表"降级），路径一律按项目根拼
 * （`app_path()` 在多应用下指向当前应用，拼 sys 会得到 app/{app}/sys 的错误路径）。
 *
 * @param string $file    文件名（如 sysfield.php）
 * @param array  $default 文件缺失时的返回值
 * @return array
 */
function sysConfigData(string $file, array $default = []): array
{
    static $cache = [];
    $path = app()->getRootPath() . 'app' . DIRECTORY_SEPARATOR . 'sys'
        . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . $file;
    if (!array_key_exists($path, $cache)) {
        $cache[$path] = is_file($path) ? (array) include $path : $default;
    }
    return $cache[$path];
}

/**
 * 根据字段类型和配置渲染展示值
 * @param mixed $value 存储值
 * @param int $type 字段类型ID（sysfield.php）
 * @param string $config 字段配置（config_options格式：名称|值,名称|值）
 * @return string
 */
function renderFieldShow($value, $type, $config = '')
{
    $sysfield = sysConfigData('sysfield.php');
    $typeConfig = $sysfield[$type] ?? null;

    if (!$typeConfig) {
        return html_out($value);
    }

    $outputProcess = $typeConfig['output_process'] ?? null;
    if ($outputProcess === 'getFieldVal') {
        $value = getFieldVal($value, $config);
    }

    return match ($typeConfig['show_tpl'] ?? 'text') {
        'muitext' => '<span>' . nl2br(html_out($value)) . '</span>',
        'label' => '<span class="label label-default">' . html_out($value) . '</span>',
        'badge' => '<span class="badge">' . html_out($value) . '</span>',
        'image' => $value ? '<img src="' . html_out($value) . '" style="max-width:120px">' : '',
        // 多图：条目内可能带描述（url@@描述，见 upload_items），描述输出为 alt/title
        'images' => implode('', array_map(fn($it) => upload_img_tag($it), upload_items($value))),
        'imageslist' => '<ul>' . implode('', array_map(fn($it) => '<li>' . upload_img_tag($it) . '</li>', upload_items($value))) . '</ul>',
        'file' => $value ? '<a href="' . html_out($value) . '">下载</a>' : '',
        // 多文件：条目内可能带描述（url@@描述，见 upload_items），描述输出为 title（悬停可见）
        'files' => implode('', array_map(
            fn($it) => '<a href="' . $it['url_attr'] . '"'
                . ($it['desc'] !== '' ? ' title="' . $it['desc_attr'] . '"' : '')
                . ' style="margin-right:5px">下载</a>',
            upload_items($value)
        )),
        'fileshow' => implode('', array_map(
            fn($it) => '<a href="' . $it['url_attr'] . '"'
                . ($it['desc'] !== '' ? ' title="' . $it['desc_attr'] . '"' : '')
                . ' style="margin-right:5px">下载</a>',
            upload_items($value)
        )),
        'date' => $value ? date('Y-m-d H:i:s', is_numeric($value) ? $value : strtotime($value)) : '',
        'pwdtext', 'password' => '******',
        default => '<span>' . html_out($value) . '</span>',
    };
}

/**
 * 根据字段配置渲染下拉选项HTML
 * @param string $config config_options（名称|值,名称|值）
 * @param string $sql 数据源SQL
 * @param string $selected 当前选中值
 * @return string
 */
function renderFieldOptions($config, $sql = '', $selected = '')
{
    $html = '';

    if ($sql) {
        $rows = \think\facade\Db::query($sql);
        foreach ($rows as $row) {
            $vals = array_values($row);
            $optValue = $vals[0] ?? '';
            $optLabel = $vals[1] ?? $optValue;
            $sel = ($selected !== '' && (string)$selected === (string)$optValue) ? ' selected' : '';
            $html .= '<option value="' . html_out($optValue) . '"' . $sel . '>' . html_out($optLabel) . '</option>';
        }
    } elseif ($config) {
        foreach (split_option_lines($config) as $pair) {
            $parts = explode('|', $pair);
            $optLabel = $parts[0];
            $optValue = $parts[1] ?? $optLabel;
            $sel = ($selected !== '' && (string)$selected === (string)$optValue) ? ' selected' : '';
            $html .= '<option value="' . html_out($optValue) . '"' . $sel . '>' . html_out($optLabel) . '</option>';
        }
    }

    return $html;
}

/**
 * 读取 app/sys/config/sysoptions.php 中的选项组（type20 options source=config 运行时消费；
 * 与 renderFieldShow 同源 include 法——sys 应用配置常量文件不经过 config scope 装载）
 * @param string $key 选项组键
 * @param array $default 组不存在时的默认值
 * @return array 选项组数组（形态见 sysoptions.php 头注释）
 */
function configOptions(string $key, array $default = []): array
{
    static $groups = null;
    if ($groups === null) {
        // 同 metaOptionsData：用根路径（app_path() 多应用/CLI 下会指向 app/sys 致双 sys 路径）
        $file = app()->getRootPath() . 'app' . DIRECTORY_SEPARATOR . 'sys'
            . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'sysoptions.php';
        $groups = is_file($file) ? (array) include $file : [];
    }
    return $groups[$key] ?? $default;
}

/**
 * 把任意选项数组归一为下拉标准两列 [{id,name}]（type20 options source=config 与 url 数据源消费）
 * 兼容两种源形态：
 *   1. 关联数组  ['华东' => 1, '华北' => 2]        → [{id:1,name:'华东'}, …]（名→值）
 *   2. 列表数组  [['id' => 1, 'name' => '华东'], …] → 原样规范化；缺 id/name 键时回退首/次列
 * 树形字典（可选，2026-09-11 url 源树形能力）：源行含 pid 键时原样保留为第三键，
 * 前端 gtsys.loadSelect 见行含 pid 即自动组树缩进（与 source=record 的 pid_col 同款消费）。
 * @param array $cfg 源选项数组
 * @return array [{id, name[, pid]}, …] 标准形
 */
function renderOptionsFromConfig(array $cfg): array
{
    $rows = [];
    foreach ($cfg as $k => $v) {
        if (is_array($v)) {
            // 列表数组形态：优先 id/name 键；缺省按列序取首/次元素
            $vals = array_values($v);
            $row  = [
                'id'   => isset($v['id']) ? $v['id'] : ($vals[0] ?? ''),
                'name' => (string) ($v['name'] ?? ($vals[1] ?? ($vals[0] ?? ''))),
            ];
            // 树形父级列：仅源行显式给出 pid 时保留（缺省不输出 → 平铺，前端不触发组树）
            if (array_key_exists('pid', $v)) {
                $row['pid'] = $v['pid'];
            }
            $rows[] = $row;
        } else {
            // 关联数组形态：键=显示名、值=提交值（两段制静态选项同语义）
            $rows[] = ['id' => $v, 'name' => (string) $k];
        }
    }
    return $rows;
}

/**
 * 读取"元配置源"选项映射 [值 => 显示名]（方案 A：sys 管理界面镜像类下拉的运行时数据源）
 *
 * 背景：cd_field 中"控件类型/动作类型/数据类型"等下拉的选项来自生成器配置文件
 * （sysfield/sysaction/systype），曾以静态镜像写死进各记录 config（新增类型须手工
 * 同步 config + gen view，见 registry 议题）。方案 A 改为字段 config 记 `@meta:<key>`，
 * 页面渲染时经本函数实时读取配置文件——新增类型只改配置文件一处，表单/搜索/列表
 * 翻译即时生效，无需同步与重生成。
 *
 * 支持键（新增类型源在此登记；未知键返回空数组）：
 *   field_type   控件类型（sysfield.php：类型 ID => name，含占位 50~53）
 *   action_type  动作类型（sysaction.php admin 段：type => name，排除 0 默认段）
 *   datatype     数据类型（systype.php：键集，名=值，与字段集 datatype 推断源一致）
 *
 * @param string $key 元配置源键
 * @return array 值 => 显示名（按配置文件定义顺序）
 */
function metaOptionsData(string $key): array
{
    static $cache = [];
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    // 用根路径拼 app/sys/config：app_path() 在多应用/CLI 下返回当前应用目录（app/sys），
    // 再拼 sys 会得到 app/sys/sys 错误路径（历史 renderFieldShow 同隐患、CLI 下静默失效）
    $dir = app()->getRootPath() . 'app' . DIRECTORY_SEPARATOR . 'sys' . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR;
    $out = [];
    switch ($key) {
        case 'field_type':
            // 事实源 = app/sys/config/sysfield.php；该文件**不随产品交付**（app/sys 不交付，见知识库 §19
            // 交付边界红线），却要被业务应用运行期消费 —— 故客户环境（无 sysfield.php）回落到交付物
            // 位置的副本 config/field_type.php；两者名称逐条一致性由
            // tests/Unit/Builder/FieldTypeCatalogTest.php 守卫（漂移直接失败并给出重生成命令）。
            if (is_file($dir . 'sysfield.php')) {
                foreach ((array) include $dir . 'sysfield.php' as $id => $cfg) {
                    $out[$id] = (string) ($cfg['name'] ?? $id);
                }
                break;
            }
            foreach ((array) config('field_type') as $id => $name) {
                $out[$id] = (string) $name;
            }
            break;
        case 'action_type':
            $sysaction = sysConfigData('sysaction.php');
            foreach ((array) ($sysaction[1] ?? []) as $id => $cfg) {
                if ((int) $id === 0) {
                    continue; // 默认值段无类型语义
                }
                $out[$id] = (string) ($cfg['name'] ?? $id);
            }
            break;
        case 'datatype':
            foreach (sysConfigData('systype.php') as $name => $cfg) {
                $out[$name] = (string) $name;
            }
            break;
        default:
            return $cache[$key] = [];
    }
    return $cache[$key] = $out;
}

/**
 * "不支持列表单元格点击（cell_click）"的字段类型集（供 renderMetaOptions 选项标记 +
 * gtsys-form 表单按类型门禁使用）
 *
 * 语义单源 = sysfield.php features：类型 features 含 cell_click 即支持，本函数按同一
 * 配置导出"否定集"（只读可展示列类型默认开放，上传/密码/富文本/占位等不追加，
 * 见 sysfield.php 头注释 cell_click 条目）。运行时读取，新增/调整类型配置即时生效。
 *
 * @return int[] 不支持 cell_click 的类型 ID 列表
 */
function metaFieldTypeCellClickDenied(): array
{
    static $denied = null;
    if ($denied !== null) {
        return $denied;
    }
    // 与 metaOptionsData 同源目录：用根路径拼 app/sys/config（避免多应用/CLI 下双 sys 路径）
    $dir = app()->getRootPath() . 'app' . DIRECTORY_SEPARATOR . 'sys' . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR;
    $denied = [];
    foreach (sysConfigData('sysfield.php') as $id => $cfg) {
        if (!in_array('cell_click', (array) ($cfg['features'] ?? []), true)) {
            $denied[] = (int) $id;
        }
    }
    sort($denied); // 确定性升序（配置定义顺序受文件分区影响，测试/前端消费不依赖插入序）
    return $denied;
}

/**
 * "需要「选择弹窗源」配置"的字段类型集（选择录入家族，供 renderMetaOptions 选项标记 +
 * gtsys-form 表单按类型门禁使用，2026-09-11）
 *
 * 语义单源 = sysfield.php 的 form_tpl：form_tpl='popup'（type16/17 选择录入，config 承载
 * 「选择页地址」JSON）即需要；其它类型 config 语义不同（静态选项/url 源/模板预设等），
 * 字段管理表单据此隐藏该快捷入口。运行时读取，新增/调整类型配置即时生效。
 *
 * @return int[] 需要「选择弹窗源」的类型 ID 列表
 */
function metaFieldTypePopupSourceIds(): array
{
    static $ids = null;
    if ($ids !== null) {
        return $ids;
    }
    $dir = app()->getRootPath() . 'app' . DIRECTORY_SEPARATOR . 'sys' . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR;
    $ids = [];
    foreach (sysConfigData('sysfield.php') as $id => $cfg) {
        if ((string) ($cfg['form_tpl'] ?? '') === 'popup') {
            $ids[] = (int) $id;
        }
    }
    sort($ids); // 确定性升序（与 metaFieldTypeCellClickDenied 同口径）
    return $ids;
}

/**
 * 渲染元配置源下拉选项 HTML（对应 {metaOptions} 标签 / select 模板 @meta 分支）
 * @param string $key 元配置源键（见 metaOptionsData）
 * @param string $selected 当前选中值（与选项值比较选中态）
 * @return string <option> 列表
 */
function renderMetaOptions(string $key, string $selected = ''): string
{
    // field_type 选项附加 data-cc="0"（不支持单元格点击的类型）供 gtsys-form 表单
    // 联动显隐 cell_click 三控件（只有该键需要；其它键零属性输出，字节不变）
    $denied = $key === 'field_type' ? array_flip(metaFieldTypeCellClickDenied()) : null;
    // 同一份 field_type 选项另标 data-pt="1"（选择录入家族，form_tpl=popup）：
    // 字段管理表单据此显隐「选择弹窗源」快捷入口（模式与 data-cc 同源，其它键零属性输出）
    $popup = $key === 'field_type' ? array_flip(metaFieldTypePopupSourceIds()) : null;
    $html = '';
    foreach (metaOptionsData($key) as $val => $name) {
        $sel = ($selected !== '' && (string) $selected === (string) $val) ? ' selected' : '';
        $cc  = ($denied !== null && isset($denied[$val])) ? ' data-cc="0"' : '';
        $pt  = ($popup !== null && isset($popup[$val])) ? ' data-pt="1"' : '';
        $html .= '<option value="' . html_out($val) . '"' . $sel . $cc . $pt . '>' . html_out($name) . '</option>';
    }
    return $html;
}

/**
 * 元配置源"值 → 显示名"翻译（对应 {metaLabel} 标签：详情/只读/列表等展示场景）
 * @param string $key 元配置源键
 * @param mixed $value 存储值
 * @return string 显示名（查无映射时原样返回存储值）
 */
function renderMetaValue(string $key, $value): string
{
    if ($value === null || $value === '') {
        return '';
    }
    $data = metaOptionsData($key);
    return (string) ($data[$value] ?? $value);
}

/**
 * 关联列批量回填（字段类型 37「关联列」，2026-09-11）
 *
 * 声明（$defs）来自业务层 Service 的 relationColumnDefs()（生成器按 cd_field.config 注入），每项：
 *   field=本菜单虚拟列名 / local=本表外键列 / connect=连接名（空=默认）
 *   table/key/col=关联表取值列（table 为不带前缀的表名）/ soft_delete=关联表带 delete_time 时过滤已删除
 *
 * 语义：对每个声明，收集当前行集合的 local 值（去重去空）→ 按 connect/table/key 批量 IN
 * 查回 col → 写回 $row[field]；返回集合（数组仍是数组、Collection 仍是 Collection，
 * 因此 allList 的 Collection 契约与导出 export.php 的 ->toArray() 均不受影响）。
 * **接收方必须使用返回值**（PHP 数组为值语义）——生成代码即 `$data['rows'] = fill_relation_columns(...)`；
 * Model 行另走 ArrayAccess（setAttr）就地生效。行元素支持 think\Model 与纯数组；
 * local 为空的行跳过（该键保持缺失）。单批 IN 上限 500（防超长 SQL）；
 * 同一 (connect,table,key) 的多个声明各自查询（从简，后续可合并）。
 *
 * @param iterable $rows 行数据集（数组或 think\Collection）
 * @param array    $defs 关联列声明列表
 * @return iterable 写回后的集合（数组入参须以返回值接收；Collection 同时就地生效）
 */
function fill_relation_columns(iterable $rows, array $defs): iterable
{
    if ($defs === []) {
        return $rows;
    }

    foreach ($defs as $def) {
        $field = (string) ($def['field'] ?? '');
        $local = (string) ($def['local'] ?? '');
        $table = (string) ($def['table'] ?? '');
        $key   = (string) ($def['key'] ?? '');
        $col   = (string) ($def['col'] ?? '');
        // 声明不完整则跳过（生成期已校验，此处仅防御坏声明）
        if ($field === '' || $local === '' || $table === '' || $key === '' || $col === '') {
            continue;
        }

        // ① 收集本批行的 local 值（去空去重，作为 IN 条件集合）
        $values = [];
        foreach ($rows as $row) {
            $val = $row[$local] ?? null;
            if ($val === null || $val === '') {
                continue;
            }
            $values[(string) $val] = true;
        }
        if ($values === []) {
            continue;
        }

        // ② 分批查询关联表 → [key => col] 映射（Db::name 自动补表前缀；空连接名走默认连接）
        $map = [];
        foreach (array_chunk(array_keys($values), 500) as $chunk) {
            $query = Db::connect((string) ($def['connect'] ?? ''))->name($table)->whereIn($key, $chunk);
            if (!empty($def['soft_delete'])) {
                $query->whereNull('delete_time'); // 关联表软删过滤（生成期按 cd_fieldset 是否有该列判定）
            }
            $map += $query->column($col, $key);
        }

        // ③ 写回：Model 行走 ArrayAccess（setAttr，对象句柄就地生效）；数组行替换元素后由返回值带出
        //    （PHP 数组为值语义，调用方必须以返回值接收——生成代码即 $data['rows'] = ...）；
        //    Collection 走 offsetSet（就地生效）。
        foreach ($rows as $k => $row) {
            $val = $row[$local] ?? null;
            if ($val === null || $val === '') {
                continue;
            }
            $display = $map[(string) $val] ?? null;
            if (is_object($row)) {
                $row[$field] = $display; // think\Model：setAttr 就地生效
            } else {
                $row[$field] = $display;
                $rows[$k]    = $row;     // 数组行：替换该键元素（Collection 的 offsetSet 同样就地生效）
            }
        }
    }

    return $rows;
}

/**
 * 取界面词条（cd_ui_lang），缺词条时回退默认值
 *
 * 为什么不用裸 lang()：TP 的 lang() 在词条缺失时**原样回显键名**，界面会出现
 * 「field_279_name」这类键名泄漏；且语言包加载时机依赖首次调用。本助手统一提供回退，
 * 生成产物一律用它（生成期把 cd_field.name / cd_menu.title 等原始中文作为默认值传入）。
 *
 * 数据来源为 base\UiLang::pack()（cd_ui_lang 整包，**进程内缓存 + 文件缓存两级**）；同一请求内按语言只读一次，
 * 避免逐词条重复读缓存。
 *
 * ⚠ 进程内缓存**归属 `base\UiLang`**（2026-09-16 修正）：本助手此前自带 `static $packed`，
 * 那是函数级 static、`UiLang::flush()` 碰不到 → **常驻进程（workerman）下改词条后界面永不更新**。
 * 现统一走 `UiLang::pack()`，其进程内缓存由 `UiLang::flush()` 负责清理。
 *
 * 用法示例：
 *   ui_lang('field_279_name', '商品名称')   // 当前语言，缺词条回退中文
 *   ui_lang('ui_submit', '提交', 'en-us')   // 指定语言
 *
 * @param string $item    词条键（约定 {域}_{对象id}_{属性}，如 menu_12_title / ui_submit）
 * @param string $default 缺词条时的回退值（通常为现有中文文案）
 * @param string $lang    指定语言标识；空=当前语言
 * @return string
 */
function ui_lang(string $item, string $default = '', string $lang = ''): string
{
    $item = strtolower(trim($item));
    if ($item === '') {
        return $default;
    }

    // 逐字段调用：命中 UiLang::pack() 的进程内缓存（O(1)），不触发重复查库/读文件
    $lang  = $lang !== '' ? strtolower(trim($lang)) : \base\UiLang::currentLang();
    $value = \base\UiLang::pack($lang)[$item] ?? '';

    return ($value === '' || $value === null) ? $default : (string) $value;
}

/**
 * 当前语言标识（供模板/视图输出，如顶栏语言切换高亮）
 *
 * 模板里**不要**直接写 `{:\base\UiLang::currentLang()}` —— TP 模板编译会吞掉
 * 命名空间反斜杠（实测编译成 `baseUiLang::currentLang()` → Class not found），
 * 故统一经本助手取值。
 *
 * @return string 小写语言标识（如 zh-cn）
 */
function ui_lang_current(): string
{
    return \base\UiLang::currentLang();
}

/**
 * 当前语言的界面词条包（JSON 文本，供布局注入 window.GTSYS_LANG）
 *
 * 前端 `gtsys.t(key, fallback)` 读取：列表列 title（生成器只输出 titleKey）、
 * 行内按钮名、JS 提示文案等无法在服务端渲染的位置靠它本地化。
 *
 * 转义策略：JSON_HEX_TAG/AMP/APOS/QUOT 把 `< > & ' "` 转成 \uXXXX，
 * 防止词条内容含 `</script>` 之类截断脚本块（词条由后台维护，仍按不可信内容处理）。
 *
 * @return string JSON 文本（对象：item => value）
 */
function ui_lang_pack_json(): string
{
    $pack = \base\UiLang::pack(\base\UiLang::currentLang());

    $json = json_encode(
        $pack,
        JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    );

    return $json === false ? '{}' : $json;
}

/**
 * 启用语言列表（JSON 文本，供布局注入 window.GTSYS_LANG_LIST）
 *
 * 数据源 cd_language（status=1，按 sortid），供顶栏语言切换下拉渲染。
 *
 * @return string JSON 文本（数组：[{ab,name,code}, ...]）
 */
function ui_lang_list_json(): string
{
    $list = [];
    foreach (\base\FieldLang::languages() as $lang) {
        $list[] = [
            'ab'   => $lang['language_ab'],
            'name' => $lang['language_name'],
            'code' => $lang['language_code'],
        ];
    }

    $json = json_encode($list, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

    return $json === false ? '[]' : $json;
}

/* =========================================================================
 * 登录安全族（2026-09-14 B 档）：口令哈希 / 失败锁定 / 空闲超时 / 强制改密
 *
 * 三端（admin 应用、sys 运行时、api 应用）与对应蓝图（template/admin、template/api）
 * **共用本族函数**，任何一处自行实现密码比对或失败计数都视为缺陷。
 *
 * 口令口径演进：
 *   历史 = md5(明文 + my.password_secrect)（见 config/my.php）
 *   现行 = bcrypt（password_hash）；历史哈希在**登录成功时透明升级**，存量数据无需迁移。
 * ========================================================================= */

/**
 * 生成口令哈希（现行口径：bcrypt）
 */
function pwd_make(string $plain): string
{
    return password_hash($plain, PASSWORD_BCRYPT);
}

/**
 * 校验口令（兼容现行 bcrypt 与历史 md5 口径）
 *
 * 注意：**不得**再用「把密文放进 where 条件」的方式查询账号 —— 两种哈希并存时
 * 无法用单条 SQL 命中，必须先按账号取行、再用本函数比对。
 *
 * @param string $plain 明文口令
 * @param string $hash  库中存储的哈希（bcrypt / 历史 md5）
 */
function pwd_verify(string $plain, string $hash): bool
{
    $hash = (string) $hash;
    if ($hash === '') {
        return false;
    }
    // bcrypt / argon2 形态：交 password_verify 判定
    if (preg_match('/^\$(2[aby]|argon2)/', $hash) === 1) {
        return password_verify($plain, $hash);
    }
    // 历史 md5(明文 + 密钥) 口径：hash_equals 防时序侧信道
    return hash_equals($hash, md5($plain . config('my.password_secrect')));
}

/**
 * 判断哈希是否需要升级为现行口径（历史 md5、或 bcrypt 参数变化）
 */
function pwd_needs_rehash(string $hash): bool
{
    $hash = (string) $hash;
    if ($hash === '') {
        return false; // 空值属数据异常，交由校验失败处理，不在此处反复重写
    }
    if (preg_match('/^\$(2[aby]|argon2)/', $hash) !== 1) {
        return true; // 历史 md5
    }
    return password_needs_rehash($hash, PASSWORD_BCRYPT);
}

/**
 * 当前应用目录名（登录安全族取锁键/会话前缀用；CLI 等无 HTTP 上下文时返回空串）
 */
function login_app_dir(): string
{
    try {
        return (string) app('http')->getName();
    } catch (\Throwable $e) {
        return '';
    }
}

/**
 * 登录失败锁定配置（应用 config 可覆盖，0 = 关闭该能力）
 *   login_fail_limit  连续失败次数阈值（默认 5）
 *   login_fail_window 计数窗口秒数（默认 900）
 *   login_fail_lock   锁定时长秒数（默认 900）
 */
function login_fail_config(?string $app = null): array
{
    // CLI / 单元测试无 HTTP 上下文时 login_app_dir() 返回空串，app_cfg('') 取不到配置 → 回落默认值，
    // 保证锁定能力在任意运行环境下都不会因取应用名而抛异常
    $app = $app !== null ? $app : login_app_dir();
    return [
        'limit'  => (int) app_cfg($app, 'login_fail_limit', 5),
        'window' => (int) app_cfg($app, 'login_fail_window', 900),
        'lock'   => (int) app_cfg($app, 'login_fail_lock', 900),
    ];
}

/**
 * 失败计数缓存键：按「应用 + 账号」隔离（不按 IP，避免同办公室互相误伤）
 */
function login_fail_key(string $account, ?string $app = null): string
{
    $app = $app !== null ? $app : login_app_dir();
    return 'loginfail_' . $app . '_' . md5(strtolower(trim($account)));
}

/**
 * 登录前检查：处于锁定窗口内直接拒绝（不查库，防撞库消耗）
 *
 * @throws \think\exception\ValidateException
 */
function login_fail_check(string $account, ?string $app = null): void
{
    $cfg = login_fail_config($app);
    if ($cfg['limit'] <= 0 || trim($account) === '') {
        return;
    }
    $state = \think\facade\Cache::get(login_fail_key($account, $app));
    $until = is_array($state) ? (int) ($state['lock_until'] ?? 0) : 0;
    if ($until > time()) {
        $minutes = max(1, (int) ceil(($until - time()) / 60));
        throw new \think\exception\ValidateException('连续登录失败次数过多，账号已锁定，请 ' . $minutes . ' 分钟后再试');
    }
}

/**
 * 记录一次登录失败；达到阈值即写入锁定截止时间
 */
function login_fail_hit(string $account, ?string $app = null): void
{
    $cfg = login_fail_config($app);
    if ($cfg['limit'] <= 0 || trim($account) === '') {
        return;
    }
    $key   = login_fail_key($account, $app);
    $state = \think\facade\Cache::get($key);
    $now   = time();
    // 超出计数窗口（或首次）重新起算
    if (!is_array($state) || ($now - (int) ($state['first'] ?? 0)) > $cfg['window']) {
        $state = ['count' => 0, 'first' => $now, 'lock_until' => 0];
    }
    $state['count'] = (int) ($state['count'] ?? 0) + 1;
    if ($state['count'] >= $cfg['limit']) {
        $state['lock_until'] = $now + $cfg['lock'];
    }
    \think\facade\Cache::set($key, $state, $cfg['window'] + $cfg['lock']);
}

/**
 * 登录成功后清零失败计数
 */
function login_fail_clear(string $account, ?string $app = null): void
{
    \think\facade\Cache::delete(login_fail_key($account, $app));
}

/**
 * 会话空闲超时守卫：本次请求已超时返回 true；否则刷新 last_active 并返回 false。
 * 未启用（应用 config login_idle_timeout <= 0，默认关闭）时**不写 session**，保证零回归。
 */
function session_idle_expired(?string $app = null): bool
{
    $app     = $app !== null ? $app : login_app_dir();
    $timeout = (int) app_cfg($app, 'login_idle_timeout', 0);
    if ($timeout <= 0) {
        return false;
    }
    $last = (int) session($app . '.last_active');
    $now  = time();
    if ($last > 0 && ($now - $last) > $timeout) {
        return true;
    }
    session($app . '.last_active', $now);
    return false;
}

/**
 * 是否需要"先改密"：管理员重置密码 / 新建账号后首登强制改密。
 * 由应用 config `login_force_pwd_reset`（默认 1 = 启用）总开关，登录时把 user 行的
 * pwd_reset 写进会话，改密成功后由 Base::password 清零（库 + 会话双清）。
 */
function pwd_reset_required(?string $app = null): bool
{
    $app = $app !== null ? $app : login_app_dir();
    if ((int) app_cfg($app, 'login_force_pwd_reset', 1) !== 1) {
        return false;
    }
    return (string) session($app . '.pwd_reset') === '1';
}

/* =========================================================================
 * 多租户模式（T1，2026-11-24 产品决策）
 *
 * 两个独立维度：
 *   · `tenant_mode()`    single（单租户，存量兼容）/ multi（一实例多租户，强制隔离）
 *   · `tenant_profile()` saas（平台/租户）/ group（集团/公司），**只影响文案**
 * 判据：多租户模式下租户表必须恒加 `tenant_id` 条件，未绑租户 fail closed；
 *       单租户模式下才允许用 `tenant_default_id()` 兜底，保持旧行为。
 * ========================================================================= */

/** 当前部署的租户模式：single / multi（非法值一律按 single 处理，保证向后兼容） */
function tenant_mode(): string
{
    $mode = strtolower(trim((string) config('tenant.mode', 'single')));
    return $mode === 'multi' ? 'multi' : 'single';
}

/** 是否已开启一实例多租户 */
function tenant_is_multi(): bool
{
    return tenant_mode() === 'multi';
}

/** 产品外壳：saas（平台/租户）/ group（集团/公司） */
function tenant_profile(): string
{
    $profile = strtolower(trim((string) config('tenant.profile', 'saas')));
    return $profile === 'group' ? 'group' : 'saas';
}

/**
 * 租户/平台术语（UI 与 CLI 共用单一来源）
 *
 * @param string      $key     platform / tenant
 * @param string|null $profile 指定外壳；缺省取当前部署
 */
function tenant_label(string $key = 'tenant', ?string $profile = null): string
{
    $profile   = $profile !== null ? $profile : tenant_profile();
    $labels    = (array) config('tenant.labels.' . $profile, []);
    $defaults  = ['platform' => '平台', 'tenant' => '租户'];
    $value     = trim((string) ($labels[$key] ?? ''));
    return $value !== '' ? $value : ($defaults[$key] ?? $key);
}

/**
 * 单租户模式的兜底租户 ID（**多租户模式不要用它做判定**）
 *
 * 取值：`tenant.default_tenant_id` 配置 → 库内第一条启用租户（create_time 最早）。
 * 都没有返回空串。多租户模式下 `current_tenant_id()` 不会回落到这里（必须 fail closed）。
 */
function tenant_default_id(): string
{
    static $resolved = null;

    $cfg = trim((string) config('tenant.default_tenant_id', ''));
    if ($cfg !== '') {
        return $cfg;
    }
    if ($resolved !== null) {
        return $resolved;
    }

    try {
        $resolved = (string) \think\facade\Db::name('tenant')
            ->whereNull('delete_time')
            ->where('status', 1)
            ->order('create_time asc')
            ->value('tenant_id');
    } catch (\Throwable $e) {
        // 未升级到租户域的库：保持空串，不阻断存量应用
        $resolved = '';
    }

    return $resolved;
}

/**
 * 用户默认租户：优先 owner，其次最早加入的启用租户
 *
 * 登录成功时由 Login 控制器写入会话（`{app}.tenant_id`），运行期由
 * `current_tenant_id()` 读取；多租户切换留到后续批次（先做单租户上下文）。
 *
 * 兼容未迁移环境：`cd_tenant_member` 不存在时返回空串，不阻断登录/列表。
 */
function default_tenant_id($userId): string
{
    if (empty($userId)) {
        return '';
    }

    try {
        $rows = \think\facade\Db::name('tenant_member')
            ->where('user_id', $userId)
            ->whereNull('delete_time')
            ->where('status', 1)
            ->order('create_time asc')
            ->field('tenant_id,member_role')
            ->select()
            ->toArray();
    } catch (\Throwable $e) {
        return '';
    }

    $first = '';
    foreach ($rows as $row) {
        $tid = (string) ($row['tenant_id'] ?? '');
        if ($tid === '') {
            continue;
        }
        if ($first === '') {
            $first = $tid;
        }
        if ((string) ($row['member_role'] ?? '') === 'owner') {
            return $tid;
        }
    }

    return $first;
}

/**
 * 当前登录租户 ID（T1）
 *
 * 读取顺序：会话 `{app}.tenant_id`（登录时写入）→ 用户-租户关系兜底。
 * 未登录 / 未绑定租户返回空串；行级权限（data_scope=3）在空租户时 **fail closed**。
 */
function current_tenant_id(?string $app = null): string
{
    $app = $app !== null ? $app : login_app_dir();

    // CLI / 单元测试没有 HTTP 应用上下文（login_app_dir() 为空）：退化为扫描会话里的
    // `{app}.tenant_id`（登录时写入的唯一键）。生产 HTTP 分支不受影响。
    if ($app === '') {
        // 会话是「应用段 → 字段」的两层结构（session('') 返回 ['sys' => ['tenant_id' => …]]）
        foreach ((array) session('') as $segment) {
            if (is_array($segment) && !empty($segment['tenant_id'])) {
                return (string) $segment['tenant_id'];
            }
        }
        // 单租户模式：CLI / 队列没有会话时回落默认租户，保持存量写入可用；
        // 多租户模式必须由调用方显式给租户（fail closed），绝不回落。
        return tenant_is_multi() ? '' : tenant_default_id();
    }

    $cfg = app_login_cfg($app);
    $uid = session($app . '.' . $cfg['login_pk']);
    if (empty($uid)) {
        return '';
    }

    $tid = (string) session($app . '.tenant_id');
    if ($tid !== '') {
        return $tid;
    }

    // 会话没有（老会话/CLI/测试）→ 按成员关系兜底；不缓存，避免切租户后读到旧值
    $tid = default_tenant_id($uid);
    if ($tid !== '') {
        return $tid;
    }

    // 单租户模式的最后兜底：已登录但没有成员关系的老环境用默认租户；
    // 多租户模式保持空串，交给 data_scope=3 / 写侧钩子 fail closed。
    return tenant_is_multi() ? '' : tenant_default_id();
}

/**
 * 当前租户在某旧库来源（连接名）里的 legacy_id（T1/P3）
 *
 * 旧库表用 int 型 `company_id`（qipeima）/ `member_id`（tou）归属，而新平台租户是 ULID；
 * 行级权限（data_scope=3）在旧库连接上必须先查 `cd_tenant_legacy` 把租户翻成 legacy_id。
 * 无映射 / 未登录返回空串，调用方按 fail closed 处理（1 = 0）。
 *
 * @param string      $source 旧库来源，等于数据源连接名（qipeima / tou）
 * @param string|null $app    应用目录（缺省按当前 HTTP 应用）
 */
function current_tenant_legacy_id(string $source, ?string $app = null): string
{
    $tenantId = current_tenant_id($app);
    if ($tenantId === '') {
        return '';
    }

    try {
        // cd_tenant_legacy 无 delete_time（物理删除），不要加软删条件
        $ids = \think\facade\Db::name('tenant_legacy')
            ->where('tenant_id', $tenantId)
            ->where('legacy_source', $source)
            ->order('create_time asc')
            ->column('legacy_id');
    } catch (\Throwable $e) {
        return '';
    }

    return (string) ($ids[0] ?? '');
}

/**
 * 当前登录用户可见的**平台**集合（2026-10-22 多平台 SaaS；2026-10-27 加用户级授权）
 *
 * 平台是「租户之上」的分组（汽配码 / 产品码 / 拍呀拍…），由 `cd_tenant.platform_id` 归属；
 * 行级权限 `data_scope=4`（本平台）用它展开成"平台下所有租户的数据"。
 *
 * 取值顺序：
 *   ① 租户用户：当前租户的平台（`current_tenant_id` → `cd_tenant.platform_id`）；
 *   ② 平台运营：用户级授权表 `cd_user_platform`（可选表；未建表/未授权一律空，fail closed）。
 * 未登录 / 无授权 → 空数组，调用方必须 fail closed（`1 = 0`），绝不回落成"不限"。
 *
 * @param string|null $app 应用目录（缺省按当前 HTTP 应用）
 * @return string[] 去重后的 platform_id 列表
 */
function current_platform_ids(?string $app = null): array
{
    $app = $app !== null ? $app : login_app_dir();

    // ① 租户用户：优先当前租户归属的平台
    $tenantId = current_tenant_id($app);
    if ($tenantId !== '') {
        try {
            $platformId = (string) \think\facade\Db::name('tenant')
                ->where('tenant_id', $tenantId)
                ->whereNull('delete_time')
                ->value('platform_id');
            if ($platformId !== '') {
                return [$platformId];
            }
        } catch (\Throwable $e) {
            // 未升级到带平台表的库：继续走用户级授权兜底
        }
    }

    // ② 平台运营：用户级平台授权（cd_user_platform 为可选表，缺表即视为未授权）
    if ($app === '') {
        return [];
    }
    $cfg = app_login_cfg($app);
    $uid = (string) session($app . '.' . ($cfg['login_pk'] ?? 'user_id'));
    if ($uid === '') {
        try {
            $uid = (string) (request()->uid ?? '');
        } catch (\Throwable $e) {
            // 无 HTTP 请求上下文（CLI/队列）：保持未登录语义
        }
    }
    // 客户端凭证不是自然人，无法判定平台归属 → fail closed
    if ($uid === '' || str_starts_with($uid, 'c:')) {
        return [];
    }

    try {
        $ids = \think\facade\Db::name('user_platform')
            ->where('user_id', $uid)
            ->where('status', 1)
            ->whereNull('delete_time')
            ->column('platform_id');
    } catch (\Throwable $e) {
        return [];
    }

    $out = [];
    foreach ((array) $ids as $pid) {
        $pid = trim((string) $pid);
        if ($pid !== '' && !in_array($pid, $out, true)) {
            $out[] = $pid;
        }
    }
    return $out;
}

/**
 * 当前登录用户所在**平台**（单值，兼容旧调用方）
 *
 * @param string|null $app 应用目录（缺省按当前 HTTP 应用）
 */
function current_platform_id(?string $app = null): string
{
    $ids = current_platform_ids($app);
    return (string) ($ids[0] ?? '');
}

/* =========================================================================
 * 行级数据权限（data_scope，2026-09-14）
 *
 * 归属列由 `cd_table.data_scope_field` 声明（空 = 该表不启用）；
 * 范围由角色 `cd_role.data_scope` 决定：0=全部 1=本角色 3=本租户 2=本人；
 * 生成器在 list/recycle/export 方法里调用本助手拼 where（见 ControllerGenerator）。
 * ========================================================================= */

/**
 * 解析当前登录用户在某表上的行级数据权限条件
 *
 * 约定与边界：
 *   - **多角色取最宽松**（语义优先级：0 全部 > 1 本角色 > 3 本租户 > 2 本人），
 *     与权限节点"并集"语义一致；
 *   - **超管不限**（role_is_super）；未登录（CLI/队列/无会话）不限 —— 页面级闸门已在前；
 *   - 无角色不限（页面级权限已拦截，行级不再叠加，避免误伤）；
 *   - **data_scope=3 且未绑定租户 ⇒ `1 = 0`（fail closed）**，绝不回落成"不限"；
 *   - 归属列名走**白名单**（字母数字下划线），防拼接。
 *
 * @param string      $field   归属列名（生成期来自 cd_table.data_scope_field）
 * @param string|null $app     应用目录（缺省取当前 HTTP 应用）
 * @param string|null $connect 目标表所在连接（生成期来自 cd_table.connect；缺省/null = 默认连接）。
 *                             传入**非默认**连接时，租户档按 `cd_tenant_legacy` 翻旧库 id，
 *                             角色中间表子查询会带上**库名限定** —— 否则该子查询会在目标库上执行
 *                             （跨库时 `cd_user_role` 不在那个库里）。
 * @return mixed null=不加条件；数组=[字段, 操作符, 值]；\think\db\Raw=子查询条件
 * @see \base\PolicyGate 实现已收口到该门面；本函数只保证旧签名可用。
 */
function data_scope_where(string $field, ?string $app = null, ?string $connect = null, $uid = null)
{
    return \base\PolicyGate::rowCondition($field, $app, $connect, $uid);
}
function has_id($v): bool
{
    return $v !== 0 && $v !== '0' && $v !== '' && $v !== null && $v !== false;
}

/**
 * 详情/只读场景的字段值徽标（2026-11-18 第 52 轮，V2 状态色统一）
 *
 * 背景：`{label}` 标签原本只输出**翻译后的文本**，详情页再包一层固定 class 的 span，
 * 于是同一个「已安葬」在列表是紫、详情头是蓝、详情正文是灰——三种读法。
 *
 * 口径：颜色取 `cd_field.config` 的第三段（`名称|值|颜色`，与列表 formatCss 同源），
 *      有颜色输出 `<span class="label 颜色">名称</span>`；没颜色给单层 `label-default` 胶囊。
 *
 * ⚠ **属性位置必须用 `$plain = true` 的纯文本形态**（2026-11-24 修）：
 *   本函数自 2026-11-18 起**恒返回 HTML**（带 `<span>`），而 t17「选择录入(键)」的表单模板
 *   把 `{label …}` 直接嵌进了 `<input value="…">` 里 —— 属性在标签内的第一个双引号处闭合，
 *   输入框里只剩 `<span class=`，后面的 `金蝶物料"` 等内容溢出成脏属性
 *   （实测 `/sys/Menu/update` 的「关联数据表」：输入框显示 `<span class=` + 一段裸文本）。
 *   `{label … plain="1" /}` 走本参数：只输出**已转义**的翻译文本，不含任何标签。
 *
 * @param mixed  $val         字段值
 * @param string $fieldConfig 字段 config 原文
 * @param bool   $plain       仅输出纯文本（HTML 属性/JS 字符串等位置必须置 true）
 * @return string HTML（已转义）
 */
function renderFieldLabel($val, $fieldConfig, bool $plain = false): string
{
    $text = (string) getFieldVal($val, $fieldConfig);
    // 属性位置：无论如何只回纯文本（翻译后再转义，杜绝引号截断属性）
    if ($plain) {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
    if ($text === '' || $fieldConfig === '') {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
    // 逐行解析 `名称|值|颜色`，只认与当前值完全相同的那一条（与 getFieldVal 同口径）
    $css = '';
    foreach (preg_split('/\r\n|\n|\r/', (string) $fieldConfig) as $line) {
        $parts = explode('|', (string) $line);
        if (count($parts) >= 2 && trim($parts[1]) === (string) $val) {
            $css = trim((string) ($parts[2] ?? ''));
            break;
        }
    }
    if ($css === '') {
        // 没配颜色的字典字段：仍给一个**单层**默认胶囊（2026-11-18 第 55 轮）。
        // 上一版这里返回纯文本，结果"所属墓区 福寿园 A 区"在详情里没壳、在列表里是蓝牌，
        // 形态又不一致；单层 label-default 与列表的"有壳"形态对齐，颜色保持中性。
        return '<span class="label label-default">' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</span>';
    }
    // config 第三段在本项目里是**十六进制色值**（如 `#8e6bb8`），不是 bootstrap class 名。
    // 列表侧 formatCss 就是拿它做内联背景色；详情侧必须同口径，否则 class="label #8e6bb8"
    // 是无效类名 → 显示默认灰（2026-11-18 第 52 轮首次实现就栽在这）。
    if (str_starts_with($css, '#')) {
        return '<span class="label" style="background:' . htmlspecialchars($css, ENT_QUOTES, 'UTF-8')
            . ';color:#fff">' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</span>';
    }
    return '<span class="label ' . htmlspecialchars($css, ENT_QUOTES, 'UTF-8') . '">'
        . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</span>';
}

if (!function_exists('captcha_master_check')) {
    /**
     * 万能验证码统一闸门（IT-20261122-01-A）
     *
     * 口径：
     *  - 万能码只从 config('base.captcha_master') 读取；**未配置（空串）时该闸门直接关闭**（fail-closed），
     *    绝不允许"配置为空 + 提交空码"短路通过——历史缺陷：`'' !== ''` 为 false，整段验证码校验被跳过；
     *  - 已配置时用 hash_equals 做常量时间比较，未命中再回落到标准图形验证码；
     *  - 生产建议留空，万能码仅 dev 使用（见 .env.example 的 CAPTCHA_MASTER）。
     */
    function captcha_master_check(string $verify): bool
    {
        $master = (string) config('base.captcha_master');
        if ($master !== '' && hash_equals($master, $verify)) {
            return true;
        }
        return captcha_check($verify);
    }
}

if (!function_exists('assert_ident')) {
    /**
     * 标识符白名单（IT-20261122-01-D）
     *
     * 用于 app_dir / 表名 / 列名 / action_name 这类**会进入文件路径与生成源码**的字符串：
     * 只允许小写字母开头、字母数字下划线、2~31 位。
     * 不合法直接抛异常，避免 `../` 目录穿越与 `;`/`#` 进入 namespace 形成代码注入。
     */
    function assert_ident(string $value, string $what = '标识符'): string
    {
        $value = trim($value);
        if (!preg_match('/^[a-z][a-z0-9_]{1,30}$/', $value)) {
            throw new \InvalidArgumentException(
                $what . '不合法：只允许小写字母开头、字母数字下划线，长度 2~31（收到：' . $value . '）'
            );
        }
        return $value;
    }
}

if (!function_exists('assert_db_ident')) {
    /**
     * 数据库标识符闸门（2026-11-22，表名/列名）
     *
     * 与 `assert_ident()` 的区别：**不限制 31 字符**。聚合视图表名形如
     * `menu_application_view_agg_6ed421`（实测 34 字符），用 31 字符上限会伤上游。
     * 这里只拦真正危险的字符（路径分隔符、分号、引号、空格、中文等），上限取数据库常识 64。
     */
    function assert_db_ident(string $value, string $what = '标识符'): string
    {
        $value = trim($value);
        if (!preg_match('/^[a-z0-9_]{1,64}$/', $value)) {
            throw new \InvalidArgumentException(
                $what . '不合法：只允许小写字母/数字/下划线，长度 1~64（收到：' . $value . '）'
            );
        }
        return $value;
    }
}