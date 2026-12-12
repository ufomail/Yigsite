<?php
namespace app\admin\controller;

use app\BaseController;
use base\push\TicketIssuer;

/**
 * 后台长连接：握手票据签发（{应用} 应用，随骨架复制）
 *
 * 票据是给**已登录的后台用户**换一张"能连 WebSocket 的临时通行证"，所以它必须待在本应用里、
 * 跟着本应用的会话走（`session('admin')` + `session('admin_sign')`）。
 * `api` 应用是 JWT 轨（面向外部客户端），拿不到后台会话。
 *
 * ## 为什么不继承 `Admin`
 * `Admin::initialize()` 在未登录时会 `throw` 一段 `<script>top.location=...</script>` 的 HTML 响应。
 * 那对整页跳转是对的，但本接口是前端 `fetch` 调的：拿到 HTML 只能按"解析失败"处理，
 * 前端分不清"没登录"还是"服务挂了"。所以这里**手工校验会话 + 返回 JSON**。
 *
 * 代价：本控制器**不参与节点权限校验**（不走 `Admin` 的 `cd_access` 检查）。这是有意的——
 * 它不返回任何业务数据，只发一张 30 秒、单用户、无权限位的票。
 *
 * ## 契约
 * ```
 * GET/POST /{应用}/Push/ticket
 * ← {"status":"00","data":{"ticket":"...","exp":1755...,"url":"wss://域名/ws"}}
 * ← {"status":"01","msg":"未登录或会话已失效"}
 * ```
 *
 * @author guangtui
 */
class Push extends BaseController
{
    /**
     * 签发 WebSocket 握手票据
     *
     * 票据只含 uid + 过期时间戳 + HMAC，**不含权限位**——权限永远在服务端按请求判定，
     * 不能因为"连接建立了"就默认放行任何业务动作。
     */
    public function ticket()
    {
        // 与 Admin::initialize() 同源的会话判定：会话数组 + 整份数组的签名
        $session = session('admin');
        if (!is_array($session) || $session === [] || session('admin_sign') !== data_auth_sign($session)) {
            return json(['status' => '01', 'msg' => '未登录或会话已失效']);
        }

        // 登录会话里 `pk_id` 是 Login::login() 归一化写入的用户主键（兼容 ULID）
        $res = TicketIssuer::issueFor((string) ($session['pk_id'] ?? ''));

        return $res['ok']
            ? json(['status' => '00', 'msg' => 'ok', 'data' => $res['data']])
            : json(['status' => '01', 'code' => 'PUSH_DISABLED', 'msg' => $res['msg']]);
    }
}
