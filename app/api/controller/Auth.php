<?php
namespace app\api\controller;

use think\App;
use think\exception\HttpResponseException;

/**
 * api 应用鉴权基类（session 会话 + 节点权限，与 admin 应用同构；2026-09-14）
 *
 * 定位：**浏览器可访问的页面**（独立登录页、接口调试页、后续管理页）继承本基类；
 *   外部客户端调用的业务接口仍走 JWT（`Authorization` Bearer，见 JwtAuth 中间件与生成器 api_auth 开关）。
 *   即"页面走会话、接口走令牌"双轨，避免让 App/小程序/第三方改用 session。
 *
 * 会话约定（与 admin 蓝图 Admin.php 完全同构，克隆时 api 会替换为应用目录）：
 *   - 登录成功由 Login::checkLogin() 写入 `session('{app_dir}')`（用户数组）与
 *     `session('{app_dir}_sign')`（= `data_auth_sign(用户数组)`，全局函数见 app/common.php）；
 *   - 本基类构造时校验签名；签名不符即视为未登录：
 *       页面请求 → 302 跳本应用登录页；AJAX / JSON 请求 → `{status:errorCode, msg}`（不跳页面，便于前端处理）；
 *   - 节点权限：`node_url(app_dir, 控制器, 方法)` 必须 ∈ `session('{app_dir}.nodes')`，
 *     超管（`session('{app_dir}.is_super')` 或 `role_is_super(role_id)`）豁免——节点构造与权限树同源。
 *   - 放行：登录控制器（Login）与 `login` / `out` 方法（同 admin 蓝图约定，否则登录页自身被拦）。
 */
class Auth extends Common
{
    /**
     * 构造：先走 Common 的取参/响应码装配，再做登录态与节点权限校验
     */
    public function __construct(App $app)
    {
        parent::__construct($app);
        $this->initializeAuth();
    }

    /**
     * 登录态 + 节点权限校验（未通过即抛 HttpResponseException 终止）
     */
    protected function initializeAuth(): void
    {
        $appDir     = (string) app('http')->getName();
        $controller = (string) $this->request->controller();
        $action     = (string) $this->request->action();

        // 登录族放行：登录控制器与 login/out 方法不依赖登录态（同 admin 蓝图 Admin::initialize）
        if ($controller === 'Login' || in_array($action, ['login', 'out'], true)) {
            return;
        }

        // 会话签名校验（session 值被篡改时 data_auth_sign 不一致 → 视为未登录）
        $sessionUser = session($appDir);
        if (session($appDir . '_sign') !== data_auth_sign($sessionUser)) {
            $this->deny('未登录或登录已过期，请先登录', true);
        }

        // 节点权限：超管豁免；其余按登录时写入的节点并集判定（节点格式与权限树/后端校验同源 node_url）
        $isSuper = (bool) session($appDir . '.is_super') || role_is_super(session($appDir . '.role_id'));
        if ($isSuper) {
            return;
        }

        $node = node_url($appDir, $controller, $action);
        if (!in_array($node, session($appDir . '.nodes') ?? [], true)) {
            $this->deny('你没有该操作权限（节点：' . $node . '）');
        }
    }

    /**
     * 拒绝访问
     *
     * @param string $msg     提示文案
     * @param bool   $toLogin 未登录场景：页面请求跳登录页（AJAX/JSON 仍返回 JSON，避免前端拿到 HTML）
     */
    protected function deny(string $msg, bool $toLogin = false): void
    {
        $appDir = (string) app('http')->getName();

        if ($toLogin && !$this->request->isAjax() && !$this->request->isJson()) {
            // 用 HttpResponseException 抛响应交给框架响应管线（勿用 echo+exit：会绕过中间件与统一异常处理）
            throw new HttpResponseException(redirect((string) url($appDir . '/Login/index')));
        }

        throw new HttpResponseException(json(['status' => $this->errorCode, 'msg' => $msg]));
    }
}
