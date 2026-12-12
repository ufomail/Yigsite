<?php

namespace app\middleware;

use Closure;
use think\facade\Session;
use think\Request;
use think\Response;

/**
 * CSRF 守卫（2026-10-24，P1 安全整改）
 * ============================================================================
 * 背景：后台此前**没有任何 CSRF token 机制**（全仓仅微信回调有 state），
 * 会话 Cookie 一旦带上，跨站表单 POST 可冒充登录用户执行写操作。
 *
 * 设计取舍：
 *   · 只校验「写方法」（POST/PUT/PATCH/DELETE）且**已有后台会话**的请求 —— 登录页无会话，天然豁免；
 *   · 开关 `my.csrf_enable`（默认 **false**：上线前需先做一遍真机回归——上传/弹窗/批量/导出，
 *     全部走 AJAX；开启时 .env 设 `CSRF_ENABLE = 1`）；
 *   · 白名单：api / minidemo 等「JWT 无 Cookie 会话」的应用，以及 Upload 控制器（上传走独立
 *     XHR，不经过 jQuery.ajaxSetup；其自身有登录校验 + 类型/大小白名单）；
 *   · token 来源：请求头 `X-CSRF-Token` 优先，其次表单字段 `_token`（原生表单兜底）；
 *   · 失败回执与项目统一响应一致：`{status:'01', msg}`（AJAX），并给 403 状态码。
 *
 * @author guangtui
 */
class CsrfGuard
{
    /** 不参与 CSRF 的应用（JWT / 无 Cookie 会话） */
    private const SKIP_APPS = ['api', 'minidemo', 'cli'];

    public function handle(Request $request, Closure $next): Response
    {
        if (!filter_var(config('my.csrf_enable', false), FILTER_VALIDATE_BOOLEAN)) {
            return $next($request);
        }
        if (!in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $next($request);
        }

        // 登录动作豁免（2026-11-07）：浏览器里若还留着本应用的有效会话，用户在登录页
        // 重新登录/切换账号时，旧实现会把它当"已登录写请求"要求 X-CSRF-Token，
        // 而登录页根本不注入 token → 登录必 403「页面已过期」。
        // 实测：线上带旧 PHPSESSID POST /admin/Login/index 必 403，去掉 Cookie 后正常。
        //
        // ⚠ 全局中间件在**路由匹配之前**执行：此处 $request->controller()/action() 都是空串
        //   （实测 ctrl= action=，只有 pathinfo 可用），故按 pathinfo 段判断。
        $path = strtolower(trim((string) $request->pathinfo(), '/'));
        $path = (string) preg_replace('/\.[a-z0-9]+$/i', '', $path);   // 去掉 .html 后缀
        $segs = explode('/', $path);
        foreach ($segs as $i => $seg) {
            if ($seg === 'login' && ($segs[$i + 1] ?? '') === 'index') {
                return $next($request);
            }
        }

        $appName = $this->appName($request);
        if (in_array($appName, self::SKIP_APPS, true)) {
            return $next($request);
        }
        // 未登录（登录页/验证码）：无会话可劫持。
        // ⚠ 必须用 `$request->session()`（SessionInit 注入的实例）而不是 `Session` 门面：
        //   中间件阶段 facade 可能解析到**未 init 的另一个 Store 实例**，读出来恒为空
        //   （实测：同请求里控制器 session('admin') 有值、中间件 has('admin') 恒 false）。
        $sess = $request->session();
        // 会话键按应用目录分槽（`session($appName)` + `$appName . '_sign'`，实测 sys 应用下是
        // `sys` / `sys_sign`，admin 应用下是 `admin` / `admin_sign`）。
        //
        // ⚠ 2026-10-31 修：原实现"扫到任意 `*_sign` 就当已登录"，同域多应用共用一个 PHPSESSID 时
        //   会误判 —— 浏览器已登录 admin 后再点 /sys 登录页，sys 的**登录 POST** 被当成"已登录写请求"
        //   拦成 403（实测：登录页无任何提示，控制台 `TypeError: me.error is not a function`），
        //   等于"先登 A 就再也登不进 B"。正确口径是**只认当前应用自己的会话**：
        //   当前应用还没登录 ⇒ 这次 POST 正是登录请求 ⇒ 无会话可劫持，必须放行。
        $login = is_array($sess) ? ($sess[$appName] ?? null) : null;
        $sign  = is_array($sess) ? (string) ($sess[$appName . '_sign'] ?? '') : '';
        $logged = is_array($login) && $login !== [] && $sign !== ''
            && hash_equals($sign, (string) data_auth_sign($login));
        if (!$logged) {
            return $next($request);
        }

        $expected = (string) ($sess['_csrf_token'] ?? '');
        $given    = (string) ($request->header('X-CSRF-Token') ?: $request->post('_token', ''));
        if ($expected !== '' && $given !== '' && hash_equals($expected, $given)) {
            return $next($request);
        }

        $msg = '页面已过期，请刷新后重试（CSRF 校验失败）';
        if ($request->isAjax() || $request->isJson()) {
            return json(['status' => '01', 'msg' => $msg], 403);
        }
        return response($msg, 403);
    }

    /**
     * 当前请求所属应用目录（多应用模式）
     *
     * ⚠ 2026-10-31：中间件阶段 `app('http')->getName()` 在部分路由形态下会回落默认应用（admin），
     * 导致「已登录 admin、再登 sys」被误判成 admin 的写请求。故优先用 pathinfo 第一段
     * （多应用 URL 形如 `/sys/...`、`/admin/...`）；该段确实是已存在的应用目录（或 app_map 映射）才采用，
     * 否则回退框架给出的应用名。
     */
    private function appName(Request $request): string
    {
        $name = '';
        try {
            $name = (string) app('http')->getName();
        } catch (\Throwable $e) {
            $name = '';
        }
        $path = trim((string) $request->pathinfo(), '/');
        $seg  = strtolower(explode('/', $path)[0]);
        if ($seg !== '' && preg_match('/^[a-z0-9_]+$/', $seg) === 1) {
            $map = (array) config('app.app_map', []);
            if (isset($map[$seg])) {
                return (string) $map[$seg];
            }
            if (is_dir(app()->getRootPath() . 'app' . DIRECTORY_SEPARATOR . $seg)) {
                return $seg;
            }
        }
        return $name !== '' ? $name : 'admin';
    }
}
