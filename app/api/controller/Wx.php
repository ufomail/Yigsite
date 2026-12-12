<?php
namespace app\api\controller;

use app\api\service\WxAuthService;
use base\Wx as WxSdk;
use think\response\Json;

/**
 * 微信协议端点（小程序登录 / 网页授权 / access_token 代理；2026-10-11）
 *
 * 鉴权口径：登录与授权三端点匿名（JwtAuth except），`accessToken` 需 JWT
 * （用户 JWT / 客户端 JWT 均可，双凭证分流在 JwtAuth 中间件内完成）。
 *
 * 微信出站 HTTP 一律走 {@see \base\Wx}（唯一入口，控制器禁止裸调 api.weixin.qq.com）。
 * 配置（应用 config，见 docs/application-config-design.md）：
 *   - wx_appid / wx_secret：缺省即「微信未启用」（base\Wx 抛 RuntimeException，本控制器收口成结构化错误）；
 *   - wx_auto_register：登录未命中是否自动建号（默认 1）。
 *
 * 绑定关系约定（2026-10-20 起）：微信身份统一落 cd_user_bind（channel=wechat，identity=openid），
 * 经 data\service\UserBindService 读写；用户表（login_table）无需 wx_openid/wx_unionid 列。
 *
 * @author guangtui
 */
class Wx extends Common
{
    /** 微信认证业务服务（协议能力委托 base\miniapp\AuthService） */
    private ?WxAuthService $wxAuth = null;

    private function wxAuth(): WxAuthService
    {
        return $this->wxAuth ??= new WxAuthService();
    }

    /**
     * JWT 放行清单：loginByCode/authorizeUrl/authorizeCallback 匿名，accessToken 需 JWT
     */
    protected $middleware = ['JwtAuth' => ['except' => ['loginByCode', 'authorizeUrl', 'authorizeCallback']]];

    /**
     * 小程序登录（POST，匿名）：code 换 openid → 定位或自动注册用户 → 签发 JWT
     *
     * @param string code 小程序 wx.login() 临时凭证
     * @return Json {status, msg, data:{uid, openid}, token}
     */
    public function loginByCode(): Json
    {
        $code = trim((string) ($this->_data['code'] ?? ''));
        if ($code === '') {
            return $this->ajaxReturn($this->errorCode, 'code不能为空');
        }
        try {
            return $this->loginResult($this->wxAuth()->loginByCode($code));
        } catch (\Throwable $e) {
            // 微信未启用 / errcode / 网络异常统一收口成结构化错误（不 500；消息不含 secret）
            return $this->ajaxReturn($this->errorCode, $e->getMessage());
        }
    }

    /**
     * 微信一键手机号绑定（POST，需 JWT；2026-10-22）
     *
     * 入参 `code` = 小程序 `<button open-type="getPhoneNumber">` 回调的 code；
     * 服务端换手机号后写入登录表 `login_mobile_field`（默认 mobile），并写
     * `cd_user_bind`（channel=phone, identity=手机号）—— 手机号与微信 openid 同表，
     * 后续可按手机号合并账号/做通知。
     *
     * 失败口径：code 缺失/微信未启用/手机号已绑定其他账号/登录表无手机号列，
     * 一律返回结构化 `{status:'201',msg}`，不 500、不回显 code。
     *
     * @return Json {status,msg,data:{phone(掩码),uid}}
     */
    public function phone(): Json
    {
        $code = trim((string) ($this->_data['code'] ?? ''));
        if ($code === '') {
            return $this->fail('手机号授权 code 不能为空');
        }
        $uid = $this->uid();
        if ($uid === '' || str_starts_with($uid, 'c:')) {
            return $this->fail('请先登录');
        }
        $r = $this->wxAuth()->bindPhone($uid, $code);
        if (!$r['ok']) {
            return $this->fail((string) $r['msg']);
        }
        return $this->ok(['uid' => $r['uid'], 'phone' => $r['masked']], '绑定成功');
    }

    /**
     * 退出登录（POST，需 JWT；2026-10-22）
     *
     * 用户 JWT 无状态，客户端删 storage 不等于服务端失效；本方法把当前 token 的
     * sha256 写入黑名单（TTL=剩余有效期），JwtAuth 每次校验都会拒绝已注销 token。
     * 不返回/不记录 token 明文。
     */
    public function logout(): Json
    {
        $token = trim((string) $this->request->header('Authorization', ''));
        if ($token === '') {
            return $this->fail('token不能为空');
        }
        try {
            $this->wxAuth()->logout($token);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
        return $this->ok('', '已退出登录');
    }

    /**
     * 网页授权地址（GET，匿名）：返回可 302 的微信授权 URL
     *
     * 入参 redirect（默认 `/`，相对路径）、state（可空，空则生成随机串）。
     * state 无论来源（自动生成或调用方自带）都暂存缓存 `wx_oauth_state:{state}`（TTL 600，值=redirect）
     * —— authorizeCallback 以此做 CSRF 校验并把回跳目标带回（api 应用不渲染 HTML，回跳由调用方处理）。
     *
     * @param string redirect 授权后回跳的本站相对地址  @param string state 防 CSRF 串
     * @return Json {status, msg, data:{url, state}}
     */
    public function authorizeUrl(): Json
    {
        $redirect = trim((string) ($this->_data['redirect'] ?? ''));
        if ($redirect === '') {
            $redirect = '/';
        }
        $state = trim((string) ($this->_data['state'] ?? ''));
        if ($state === '') {
            $state = bin2hex(random_bytes(8));
        }
        \think\facade\Cache::set('wx_oauth_state:' . $state, $redirect, 600);
        try {
            $url = WxSdk::getAuthorizeUrl($this->request->domain() . $redirect, $state);
        } catch (\Throwable $e) {
            return $this->ajaxReturn($this->errorCode, $e->getMessage());
        }
        return $this->ajaxReturn($this->successCode, 'ok', ['url' => $url, 'state' => $state]);
    }

    /**
     * 网页授权回调（GET，匿名）：state 防 CSRF 校验 → code 换 token → 定位或自动注册
     *
     * api 应用不渲染 HTML：成功返回 JSON（含 token 与 redirect，回跳由调用方处理）。
     *
     * @param string code 微信授权临时凭证  @param string state authorizeUrl 暂存的防 CSRF 串
     * @return Json {status, msg, data:{uid, openid, redirect}, token}
     */
    public function authorizeCallback(): Json
    {
        $state = trim((string) ($this->_data['state'] ?? ''));
        // state 缓存是防 CSRF 的关键：不在缓存里（过期/伪造）一律拒；验后即删（一次性）
        $redirect = $state === '' ? null : \think\facade\Cache::get('wx_oauth_state:' . $state);
        if ($redirect === null) {
            return $this->ajaxReturn($this->errorCode, 'state校验失败（请从 authorizeUrl 获取授权地址）');
        }
        \think\facade\Cache::delete('wx_oauth_state:' . $state);

        $code = trim((string) ($this->_data['code'] ?? ''));
        if ($code === '') {
            return $this->ajaxReturn($this->errorCode, 'code不能为空');
        }
        try {
            $tok = WxSdk::oauthAccessToken($code);
        } catch (\Throwable $e) {
            return $this->ajaxReturn($this->errorCode, $e->getMessage());
        }
        $r = $this->wxAuth()->loginByOpenid(
            (string) ($tok['openid'] ?? ''),
            isset($tok['unionid']) ? (string) $tok['unionid'] : null
        );
        if (!$r['ok']) {
            return $this->ajaxReturn($this->errorCode, $r['msg']);
        }
        return $this->ajaxReturn($this->successCode, '登录成功', [
            'uid'      => $r['uid'],
            'openid'   => $r['openid'],
            'redirect' => (string) $redirect,
        ], $r['token']);
    }

    /**
     * 微信 access_token / jsapi_ticket 代理（GET，需 JWT）
     *
     * 供前端 JSSDK 签名等场景取用；属敏感凭据，仅经 JWT 保护端点透出，禁止落日志。
     *
     * @return Json {status, msg, data:{access_token, jsapi_ticket}}
     */
    public function accessToken(): Json
    {
        try {
            return $this->ajaxReturn($this->successCode, 'ok', [
                'access_token' => WxSdk::getAccessToken(),
                'jsapi_ticket' => WxSdk::getJsapiTicket(),
            ]);
        } catch (\Throwable $e) {
            return $this->ajaxReturn($this->errorCode, $e->getMessage());
        }
    }

    /**
     * 收口登录成功/失败响应（loginByCode 与 authorizeCallback 共用出口）
     *
     * @param array{ok:bool,msg:string,uid:mixed,openid:string,token:string} $r
     */
    private function loginResult(array $r): Json
    {
        if (empty($r['ok'])) {
            return $this->ajaxReturn($this->errorCode, (string) ($r['msg'] ?? '登录失败'));
        }
        return $this->ajaxReturn($this->successCode, '登录成功', [
            'uid'    => $r['uid'],
            'openid' => $r['openid'],
        ], (string) $r['token']);
    }
}
