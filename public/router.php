<?php
// +----------------------------------------------------------------------
// | ThinkPHP [ WE CAN DO IT JUST THINK ]
// +----------------------------------------------------------------------
// | Copyright (c) 2006~2019 http://thinkphp.cn All rights reserved.
// +----------------------------------------------------------------------
// | Licensed ( http://www.apache.org/licenses/LICENSE-2.0 )
// +----------------------------------------------------------------------
// | Author: liu21st <liu21st@gmail.com>
// +----------------------------------------------------------------------
// $Id$

/*
 * 本地开发兜底（仅 `php think run` 使用本文件；nginx/apache 部署不经过这里）
 * ---------------------------------------------------------------------------
 * 多应用模式下第一段路径会被当成应用名：/p/about 会被解析成「应用 p」而不是
 * siteweb 的 /p/:slug 路由，导致根路径首页正常、站内链接全 404。
 * 生产环境由 nginx 内转到 /index.php?s=/siteweb$uri，不存在这个问题；本地 9098
 * 没有域名，故这里做两种分流（新增应用时同步 APP_PREFIXES）：
 *
 *   ① 调试态（APP_DEBUG=true，默认）：把「非应用前缀」的请求 302 到 /siteweb 下，
 *      保留 ?site= 多站切换 —— 这是本地多站调试的既有入口，行为不变：
 *        http://127.0.0.1:9098/         → /siteweb/
 *        http://127.0.0.1:9098/p/about  → /siteweb/p/about
 *
 *   ② 正式版口径（APP_DEBUG=false，或 .env 里 SITE_STRIP_PREFIX=1）：**不再 302**，
 *      改为与 nginx/.htaccess 同源的**内部改写**（`s=/siteweb$uri`）。
 *      为什么不能沿用 302：正式版前台中间件会把 /siteweb/... 301 收口回根路径
 *      （app/siteweb/middleware/CanonicalPath.php），router 再 302 回来就是
 *      「/ → /siteweb/ → / → …」的重定向死循环。内部改写一次到位，地址栏始终干净。
 *      这样本地也能预演线上形态：http://127.0.0.1:9098/p/about 直接就通。
 */

// 静态文件（public 下真实存在的文件）直接交给内置服务器，其余进框架
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$file = __DIR__ . $path;
if ($path !== '/' && $path !== '/index.php' && is_file($file) && realpath($file) !== __FILE__) {
    return false;
}

const APP_PREFIXES = ['admin', 'api', 'sys', 'siteweb', 'cli', 'lang', 'middleware', 'static', 'uploads', 'widget'];

$head  = explode('/', ltrim($path, '/'))[0];
$isApp = $head !== '' && in_array($head, APP_PREFIXES, true);

/**
 * 从 .env 读一个键（仅本文件使用）
 *
 * router.php 在框架引导**之前**执行，此时 Dotenv 还没加载 .env，
 * 拿不到 APP_DEBUG / SITE_STRIP_PREFIX，故这里做一次极简解析（只认 KEY=VALUE）。
 *
 * 取值优先级与 ThinkPHP 的 Env 保持一致（否则本地预演线上形态时判定会和运行时打架）：
 *   ① 真实环境变量 `PHP_<KEY>`（框架约定的前缀，如 `PHP_ENV_NAME`）
 *   ② 真实环境变量 `<KEY>`
 *   ③ 环境文件：设了 `PHP_ENV_NAME=xx` 时读 `.env.xx`，否则读 `.env`
 *
 * @param string $key 键名（大小写不敏感）
 * @return string 值（不存在返回空串）
 */
function dev_env_value(string $key): string
{
    static $env = null;

    // ① / ② 真实环境变量优先
    foreach (['PHP_' . $key, $key] as $name) {
        $real = getenv($name);
        if ($real !== false && $real !== '') {
            return (string) $real;
        }
    }

    if ($env === null) {
        $env  = [];
        $name = (string) (getenv('PHP_ENV_NAME') ?: '');
        $file = dirname(__DIR__) . '/.env' . ($name !== '' ? '.' . $name : '');
        if (is_file($file)) {
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $line = trim((string) $line);
                if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                    continue;
                }
                [$k, $v] = explode('=', $line, 2);
                $env[strtoupper(trim($k))] = trim(trim((string) $v), "\"'");
            }
        }
    }

    return (string) ($env[strtoupper($key)] ?? '');
}

/** 兼容 1/true/on/yes 的布尔开关 */
$bool = static fn (string $v): bool => in_array(strtolower(trim($v)), ['1', 'true', 'on', 'yes'], true);

// 与 CanonicalPath 同口径：显式开关优先，否则按 APP_DEBUG 自动判断
$stripFlag = dev_env_value('SITE_STRIP_PREFIX');
$strip     = $stripFlag !== '' ? $bool($stripFlag) : !$bool(dev_env_value('APP_DEBUG'));

if (!$isApp && !str_starts_with($path, '/favicon.ico') && !str_starts_with($path, '/index.php')) {
    if ($strip) {
        // 正式版口径：内部改写成 siteweb（与 nginx 的 `index.php?s=/siteweb$uri` 完全同源），
        // 不产生任何重定向 —— 否则会与前台 CanonicalPath 的 301 形成死循环。
        $_GET['s'] = '/siteweb' . $path;
        require __DIR__ . '/index.php';
        return;
    }

    $query  = (string) ($_SERVER['QUERY_STRING'] ?? '');
    $target = '/siteweb' . ($path === '/' ? '/' : $path) . ($query !== '' ? '?' . $query : '');
    header('Location: ' . $target, true, 302);
    exit;
}

require __DIR__ . "/index.php";
