<?php
/**
 * 前台路径规范化（2026-12-08）
 * ============================================================================
 * ## 解决什么问题
 *
 * 本地调试时前台靠 `/siteweb/?site=code` 单入口跑多站，所以库里内容、旧链接、
 * 历史外链都可能带着 `/siteweb/` 前缀与 `?site=` 参数。正式版走域名根路径后，
 * 这些 URL 还能 200 打开 —— 同一页面两个地址：
 *
 *   · SEO：重复内容，权重被拆散（`/` 与 `/siteweb/` 各算一份）；
 *   · 运营：后台复制出去的旧链接、表单 action 仍带调试前缀；
 *   · 安全观感：把"内部应用名"暴露给访客。
 *
 * 本中间件在**应用层**兜底（nginx 侧也配了同样的 301，见 docker/nginx-*.conf）：
 *
 *   /siteweb/p/about?site=guangtui  → 301 → /p/about
 *   /siteweb/                       → 301 → /
 *   /p/about?site=guangtui          → 301 → /p/about
 *
 * ## 为什么按"生产/调试"分流，而不是一律去掉
 *
 * 本地 `php think run` 的单入口就是 `/siteweb/?site=code`（多站靠 query 切换），
 * 一律去掉会直接把本地调试打死。故：
 *
 *   · APP_DEBUG=true（本地/开发）→ **不动**，保留 `/siteweb` 与 `?site=`；
 *   · APP_DEBUG=false（正式版）  → 规范化；
 *   · 需要强制/关闭时，在 .env 里写 `SITE_STRIP_PREFIX=1` / `=0` 覆盖自动判断
 *     （预发环境 debug=true 但已走域名根路径时用得上）。
 *
 * ## 状态码
 *
 * GET/HEAD 用 301（永久，让搜索引擎尽快换索引、浏览器缓存旧地址）；
 * 其它方法（旧表单 POST 到 `/siteweb/contact/submit`）用 308，**保留方法与请求体**，
 * 否则 301 会被浏览器改写成 GET，表单提交直接丢。
 *
 * @author guangtui
 */

namespace app\siteweb\middleware;

use Closure;
use think\Request;

class CanonicalPath
{
    /**
     * 测试/运维强制开关（null = 按 APP_DEBUG 自动判断）
     *
     * 单测不想改 .env，直接置 true/false 打 handle()；生产请用 `SITE_STRIP_PREFIX`。
     *
     * @var bool|null
     */
    public static ?bool $forceStrip = null;

    /**
     * @param Request $request 当前请求
     * @param Closure $next    后续处理
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        // 调试环境保留 `/siteweb` 单入口；正式环境才做根路径规范化
        if (!self::shouldStrip()) {
            return $next($request);
        }

        // REQUEST_URI 是**浏览器地址栏原始值**，不受 ThinkPHP 多应用解析影响；
        // 用 url() 会在反向代理/重写下丢失真实路径。
        $uri = (string) $request->server('REQUEST_URI', '');
        if ($uri === '') {
            $uri = (string) $request->url();
        }

        $target = self::target($uri);
        if ($target === null) {
            return $next($request);
        }

        $method = strtoupper((string) $request->method());
        $code   = in_array($method, ['GET', 'HEAD'], true) ? 301 : 308;

        return redirect($target, $code);
    }

    /**
     * 是否启用规范化（可被 .env 覆盖）
     *
     * @return bool
     */
    private static function shouldStrip(): bool
    {
        if (self::$forceStrip !== null) {
            return self::$forceStrip;
        }

        $flag = strtolower(trim((string) env('SITE_STRIP_PREFIX', '')));
        if ($flag === '') {
            return !app()->isDebug();
        }

        return in_array($flag, ['1', 'true', 'on', 'yes'], true);
    }

    /**
     * 计算出规范化后的地址；无需改动时返回 null
     *
     * 纯函数（不碰请求/容器），单测直接打这里。
     *
     * @param string $uri 原始 REQUEST_URI（含 query）
     * @return string|null
     */
    public static function target(string $uri): ?string
    {
        if ($uri === '') {
            return null;
        }

        // 只拆一次：query 里允许再出现 `?`（如跳转地址参数）
        $pos   = strpos($uri, '?');
        $path  = $pos === false ? $uri : substr($uri, 0, $pos);
        $query = $pos === false ? '' : substr($uri, $pos + 1);
        $changed = false;

        // ① 去掉应用前缀：/siteweb、/siteweb/、/siteweb/xxx
        if ($path === '/siteweb' || str_starts_with($path, '/siteweb/')) {
            $path = substr($path, strlen('/siteweb'));
            if ($path === '') {
                $path = '/';
            }
            $changed = true;
        }

        // ② 去掉调试参数 `site`（正式环境不认它，留着只会制造重复 URL）
        if ($query !== '') {
            parse_str($query, $params);
            if (array_key_exists('site', $params)) {
                unset($params['site']);
                $query   = http_build_query($params);
                $changed = true;
            }
        }

        if (!$changed) {
            return null;
        }

        return $path . ($query !== '' ? '?' . $query : '');
    }
}
