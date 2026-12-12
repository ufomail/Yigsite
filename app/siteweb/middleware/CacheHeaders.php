<?php
/**
 * 响应缓存头（2026-12-01）
 * ============================================================================
 * 给**动态响应**（HTML / XML / CSS）加 ETag 与 Cache-Control：
 *   · `Cache-Control: no-cache, must-revalidate` —— 允许缓存但每次回源校验，
 *     改内容即时生效（不用等 TTL 过期，也不会出现"后台改了前台不动"）；
 *   · `ETag`（内容 md5）—— 命中 `If-None-Match` 时直接 304，省掉整段传输。
 *
 * ## 为什么不用 max-age
 *
 * 站点内容是运营随时改的，`max-age>0` 会让访客看到旧页面（还要解释"清缓存"）。
 * 304 已经能省掉 99% 的带宽，代价只有一次很小的回源请求。
 *
 * ## 静态资源不归这里管
 *
 * `/static/**` 由 Web 服务器直接返回，不经过应用。生产需要：
 *   location /static/ { expires 1y; add_header Cache-Control "public, immutable"; }
 * 并在引用处加版本号（模板里的 `site_asset()`），二者缺一不可。
 *
 * @author guangtui
 */

namespace app\siteweb\middleware;

use Closure;
use think\Request;

class CacheHeaders
{
    /**
     * @param Request $request 当前请求
     * @param Closure $next    后续处理
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);

        // 只给可缓存的方法与成功响应加头；POST 提交、重定向、错误页不动
        if (!$request->isGet()) {
            return $response;
        }
        $code = method_exists($response, 'getCode') ? (int) $response->getCode() : 200;
        if ($code !== 200) {
            return $response;
        }

        $content = method_exists($response, 'getContent') ? $response->getContent() : '';
        if (!is_string($content) || $content === '') {
            return $response;
        }

        $etag = '"' . md5($content) . '"';
        $response->header([
            'ETag'          => $etag,
            'Cache-Control' => 'no-cache, must-revalidate',
        ]);

        // 条件请求命中：返回 304（不带 body，浏览器用本地缓存）
        $ifNoneMatch = trim((string) $request->header('if-none-match', ''));
        if ($ifNoneMatch !== '' && $ifNoneMatch === $etag) {
            $response->code(304);
            $response->content('');
        }

        return $response;
    }
}
