<?php
namespace base\interop\Auth;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * 认证策略契约（2026-10-08，Interop P0 立项 / P1 扩展）
 *
 * 策略做两件事：**请求发出前注入认证信息**（`apply`）与**响应回来后判断是否失效**
 * （`afterResponse`，仅状态型策略需要）。
 *
 * 两阶段设计的原因：会话/令牌失效**只有服务端才知道**（表现为 302 跳登录页、401、
 * 业务码"未登录"），必须拿到响应才能判定；而"重试"这个动作必须由调用方（`ApiClient`）
 * 统一编排，策略只管"告诉我该重发什么请求"。
 *
 * @see \base\interop\Auth\InjectAuth    无状态注入（none/static_header/api_key/bearer/basic）
 * @see \base\interop\Auth\OAuth2Auth    令牌三级链（oauth2）
 * @see \base\interop\Auth\FormLoginAuth 表单登录换令牌（form_login）
 * @see \base\interop\Auth\SessionAuth   会话保活 + 失效重登（session）
 */
interface AuthStrategyInterface
{
    /**
     * @param array $auth       认证行（cd_interop_auth）
     * @param array $connection 连接行（部分策略需要 base_url）
     */
    public static function make(array $auth, array $connection): self;

    /** 注入认证信息（返回新的 Request；不得就地修改传入对象） */
    public function apply(RequestInterface $request): RequestInterface;

    /**
     * 响应后钩子：**需要重试时**返回重试用的新请求，否则返回 `null`
     *
     * 调用方（`ApiClient`）在收到响应后调用一次，且**最多重试一次**（防死循环）——
     * "重登后仍失败"应当如实报错，而不是无限重试。
     *
     * 无状态策略一律返回 `null`（默认实现即如此）。
     */
    public function afterResponse(RequestInterface $request, ResponseInterface $response): ?RequestInterface;

    /** 认证方式标识（落流水/日志用） */
    public function kind(): string;
}
