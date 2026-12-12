<?php
namespace base\collect;

use base\interop\Auth\AuthFactory;
use base\interop\Auth\AuthStrategyInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * 会话管理（2026-10-08，Interop P2）
 *
 * ## 为什么不自己实现一套会话
 *
 * "登录 → 拿 Cookie/令牌 → 带着走 → 失效重登"这套逻辑**内核已经做了**
 * （`AuthFactory` 分派的 `session` / `form_login` / `oauth2` 策略）。
 * 采集模块再写一遍，就会重演旧体系"两套 HTTP 实现、治理各自演化"的病。
 *
 * 故本类只是**薄封装**：
 *   · `apply()`             —— 给采集请求带上认证（Cookie / 令牌 / 头）；
 *   · `reloginIfExpired()`  —— 把响应交给内核策略判定失效，失效则返回重试请求（**至多重试一次**，
 *                              与 `ApiClient` 同口径）。
 *
 * 会话数据存在内核 `cd_interop_state`（`kind=cookie` / `kind=token`，**密文**），天然可跨进程复用。
 */
final class SessionManager
{
    private ?AuthStrategyInterface $strategy = null;
    private SiteDefinition $site;

    private function __construct(SiteDefinition $site, ?AuthStrategyInterface $strategy)
    {
        $this->site     = $site;
        $this->strategy = $strategy;
    }

    /** 按站点的认证配置建会话管理器（站点无需登录时 strategy 为 null） */
    public static function forSite(SiteDefinition $site): self
    {
        if (!$site->needsAuth()) {
            return new self($site, null);
        }
        return new self($site, AuthFactory::make($site->auth, $site->connection));
    }

    /** 是否需要登录 */
    public function required(): bool
    {
        return $this->strategy !== null;
    }

    /** 认证类型（日志/流水用；无认证回 `none`） */
    public function kind(): string
    {
        return $this->strategy?->kind() ?? 'none';
    }

    /**
     * 给请求带上认证
     *
     * 状态型策略在**首次调用**时会触发登录（Cookie/令牌落内核 state 表），此后走缓存/台账快路径。
     */
    public function apply(RequestInterface $request): RequestInterface
    {
        return $this->strategy === null ? $request : $this->strategy->apply($request);
    }

    /**
     * 失效判定（内核策略负责）：失效则返回重试用的请求，否则 null
     *
     * ⚠ 调用方必须保证**至多重试一次** —— 重登后仍失效说明不是会话问题（多为凭据错或权限不足）。
     */
    public function reloginIfExpired(RequestInterface $request, ResponseInterface $response): ?RequestInterface
    {
        return $this->strategy?->afterResponse($request, $response);
    }

    /** 主动重登（强制刷新会话；CLI/后台按钮用） */
    public function relogin(): void
    {
        if ($this->strategy instanceof \base\interop\Auth\SessionAuth) {
            $this->strategy->relogin();
        } elseif ($this->strategy instanceof \base\interop\Auth\FormLoginAuth) {
            $this->strategy->token(true);
        } elseif ($this->strategy instanceof \base\interop\Auth\OAuth2Auth) {
            $this->strategy->refresh();
        }
    }
}
