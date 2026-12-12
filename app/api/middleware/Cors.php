<?php
namespace app\api\middleware;

/**
 * 跨域（CORS）白名单中间件（应用级）
 *
 * 由 cd_application.config 的 cors_origins 驱动（见 docs/application-config-design.md §2.2）：
 *   - 未配置 / 为 '*' → 放行任意来源：带 Origin 的请求回显该 Origin
 *     （等价原 think\middleware\AllowCrossDomain 行为，含允许携带凭证与常用请求头）；
 *   - 配置逗号分隔白名单（如 "https://a.example.com,https://b.example.com"）→ 仅命中
 *     （忽略大小写、尾斜杠与空白）的来源回显 Origin 并允许携带凭证；未命中来源的响应
 *     不携带 CORS 头（浏览器端拦截，服务端逻辑不受影响）。
 * OPTIONS 预检：判定放行时提前返回 200 空响应（携带 Access-Control-Allow-* 头），
 * 避免预检落入业务路由 404 阻断跨域调用。
 */
class Cors
{
    /** 允许的请求方法（与 JWT Authorization 头配套） */
    private const ALLOW_METHODS = 'GET, POST, PATCH, PUT, DELETE, OPTIONS';
    /** 允许的请求头（对齐原 think\middleware\AllowCrossDomain，Authorization 供 JWT 请求头携带） */
    private const ALLOW_HEADERS = 'Authorization, Content-Type, If-Match, If-Modified-Since, If-None-Match, If-Unmodified-Since, X-CSRF-TOKEN, X-Requested-With';

    public function handle($request, \Closure $next)
    {
        $origin  = (string) $request->header('origin', '');
        $cfg     = app_cfg(null, 'cors_origins', '*');
        $cfg     = is_scalar($cfg) ? trim((string) $cfg) : '';

        // 通配/空配置放行全部；否则按逗号分隔白名单精确匹配来源
        $pass = ($cfg === '' || $cfg === '*');
        if (!$pass && $origin !== '') {
            $normalize = function (string $s): string {
                return strtolower(rtrim(trim($s), '/'));
            };
            $allowList = array_filter(array_map($normalize, explode(',', $cfg)), function ($v) { return $v !== ''; });
            $pass = in_array($normalize($origin), $allowList, true);
        }

        if (!$pass) {
            // 未命中白名单：响应不携带 CORS 头，浏览器自动拦截跨域调用
            return $next($request);
        }

        $headers = [
            'Access-Control-Allow-Origin'      => ($origin !== '') ? $origin : '*',
            'Access-Control-Allow-Credentials' => 'true',
            'Access-Control-Allow-Methods'     => self::ALLOW_METHODS,
            'Access-Control-Allow-Headers'     => self::ALLOW_HEADERS,
            'Access-Control-Max-Age'           => '1800',
        ];

        // OPTIONS 预检：放行来源直接返回 200 空响应，避免无路由 404 阻断预检
        if (strtoupper((string) $request->method()) === 'OPTIONS') {
            return response('', 200)->header($headers);
        }
        return $next($request)->header($headers);
    }
}
