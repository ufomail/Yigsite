<?php

namespace app\api\middleware;

use base\RateLimit as Limiter;

/**
 * API 限流中间件（2026-10-22 小程序/API 收口）
 *
 * 位置：全局中间件，排在 Cors 之后、ApiLog 之前 —— 这样被刷的请求在写日志/进控制器前就被挡掉。
 * 主体：
 *   · 登录类（Wx/loginByCode、Common/loginByPassword、sendSmsCode、loginBySms）按 **IP** 计数；
 *   · 手机号/上传/搜索等已登录端点按 **IP + token 哈希** 计数（中间件早于 JwtAuth，拿不到 uid，
 *     但 token 哈希已能区分同一出口 IP 下的不同用户）；
 *   · 其余默认按 IP + token 哈希。
 * 配置：应用 config 的 `api_rate_limit`（JSON），`0` 关闭；缺省内置 default/login/phone/upload/search 五桶。
 * 微信支付回调（Pay/notify）**不参与限流**：微信重推有固定节奏，限流会造成"回调被挡→订单状态不更新"。
 */
class RateLimit
{
    public function handle($request, \Closure $next)
    {
        $buckets = Limiter::config(app_cfg(null, 'api_rate_limit', null));
        if ($buckets === []) {
            return $next($request);
        }

        $controller = strtolower((string) $request->controller());
        $action     = strtolower((string) $request->action());
        // 全局中间件阶段 controller()/action() 在部分路由形态下为空（实测：登录连发 22 次仍全 200），
        // 故分桶以 pathinfo 为准；保留 controller/action 仅用于支付回调豁免。
        $path = strtolower(trim((string) $request->pathinfo(), '/'));
        $path = (string) preg_replace('/\.(html|json)$/', '', $path);

        // 微信服务器回调：不挡（重推语义由 Pay/notify 自己保证幂等）
        if ($path === 'pay/notify' || ($controller === 'pay' && $action === 'notify')) {
            return $next($request);
        }

        $bucket = 'default';
        if (in_array($path, [
            'wx/loginbycode', 'common/loginbypassword', 'common/sendsmscode', 'common/loginbysms',
        ], true)) {
            $bucket = 'login';
        } elseif (str_starts_with($path, 'wx/') && in_array(substr($path, 3), ['phone', 'qrcode', 'subscribe', 'checktext'], true)) {
            $bucket = 'phone';
        } elseif (str_starts_with($path, 'upload/')) {
            $bucket = 'upload';
        }

        $cfg = $buckets[$bucket] ?? ($buckets['default'] ?? null);
        if ($cfg === null) {
            return $next($request);
        }
        $token = (string) $request->header('Authorization', '');
        $key = $bucket === 'login'
            ? (string) $request->ip()
            : (string) $request->ip() . '|' . sha1($token);

        $r = Limiter::hit($bucket, $key, (int) $cfg['limit'], (int) $cfg['window']);
        if (!$r['allowed']) {
            return json([
                'status' => '429',
                'msg'    => '请求过于频繁，请稍后再试',
            ], 429, ['Retry-After' => (string) $r['retry_after']]);
        }

        return $next($request);
    }
}
