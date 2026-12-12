<?php
namespace base\interop\Auth;

use base\interop\Captcha\CaptchaProviderInterface;
use base\interop\Captcha\TtshituProvider;
use base\interop\Driver\HttpDriver;
use base\interop\Exception\InteropException;
use base\interop\State\StateStore;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * 会话保活认证（2026-10-08，Interop P1）
 *
 * 传统后台的认证就是**一堆 Cookie**：登录一次拿到会话 Cookie，之后每个请求带上它。
 * 本策略负责"登录一次 + 带 Cookie + 失效自动重登"这三件事。
 *
 * ## Cookie 存哪
 *
 * 存 `cd_interop_state` 的 `kind=cookie` 行，值是 **JSON 化的 cookie 数组后再加密**
 * （与令牌同一套加密与唯一的口径：`(auth_id, scope, kind)`）。
 * 不塞进框架缓存：缓存会被清、会换驱动，而"会话失效"必须能被明确判定与重建。
 *
 * ## 失效判定（`afterResponse`）
 *
 * 按 `config.relogin_when` 声明（任一命中即判定失效）：
 *   · `status:401` / `status:403` —— 状态码；
 *   · `url_contains:<子串>` —— 3xx 跳转的 `Location` 命中该子串（传统后台踢人靠 302 跳登录页）；
 *   · `body_contains:<子串>` —— 响应体命中（部分站点 200 返回登录页 HTML）。
 * 命中 → 清 Cookie → 重新登录 → 返回带新 Cookie 的请求供调用方**重试一次**。
 *
 * ## 支持边界
 *
 * 仅限无验证码、无 JS 挑战的站点（curl 能手工登进去）。有验证码的走采集模块 + 打码（P3）。
 */
final class SessionAuth implements AuthStrategyInterface
{
    /** 缺省失效判定：401/403 + 跳登录页 */
    public const DEFAULT_RELOGIN_WHEN = ['status:401', 'status:403', 'url_contains:/login'];

    private array $auth;
    private array $connection;
    private array $config;
    private ClientInterface $http;

    public function __construct(array $auth, array $connection, array $config, ClientInterface $http)
    {
        $this->auth       = $auth;
        $this->connection = $connection;
        $this->config     = $config;
        $this->http       = $http;
    }

    public static function make(array $auth, array $connection): AuthStrategyInterface
    {
        return new self($auth, $connection, OAuth2Auth::parseConfig($auth), new HttpDriver($connection));
    }

    public function kind(): string
    {
        return 'session';
    }

    /** 注入 Cookie 头（无会话时先登录） */
    public function apply(RequestInterface $request): RequestInterface
    {
        $cookies = $this->cookies();
        return $request->withHeader('Cookie', LoginFlow::cookieHeader($cookies));
    }

    /** 失效判定 → 重登 → 返回重试请求 */
    public function afterResponse(RequestInterface $request, ResponseInterface $response): ?RequestInterface
    {
        if (!$this->expired($response)) {
            return null;
        }
        $this->clear();
        return $this->apply($request);   // cookies() 内部会重新登录
    }

    /**
     * 取会话 Cookie（无则登录）
     *
     * @return array<string,string>
     * @throws InteropException auth（登录失败）/ config（配置缺失）
     */
    public function cookies(bool $force = false): array
    {
        $authId = (string) ($this->auth['id'] ?? '');
        $scope  = trim((string) ($this->config['scope'] ?? ''));
        if ($authId === '') {
            throw InteropException::config('会话认证缺少 auth id');
        }

        if (!$force) {
            $row = StateStore::get($authId, $scope, StateStore::KIND_COOKIE);
            if ($row !== null && $row['value'] !== '') {
                // expires_at = 0 表示"由站点侧决定寿命"（靠 afterResponse 判定失效）
                if ($row['expires_at'] === 0 || $row['expires_at'] > time()) {
                    $jar = json_decode($row['value'], true);
                    if (is_array($jar) && $jar !== []) {
                        StateStore::touch($authId, $scope, StateStore::KIND_COOKIE);
                        return $jar;
                    }
                }
            }
        }

        return $this->login($authId, $scope);
    }

    /** 强制重登（后台"重连"按钮用） */
    public function relogin(): array
    {
        return $this->cookies(true);
    }

    /** 清除会话（下次调用自动重登） */
    public function clear(): int
    {
        $authId = (string) ($this->auth['id'] ?? '');
        $scope  = trim((string) ($this->config['scope'] ?? ''));
        return StateStore::clear($authId, $scope, StateStore::KIND_COOKIE);
    }

    // ────────────────────────── 内部 ──────────────────────────

    /** 登录并落库 */
    private function login(string $authId, string $scope): array
    {
        $loginUrl = trim((string) ($this->config['login_url'] ?? ''));
        $resp     = LoginFlow::login(
            $this->http,
            $this->config,
            $loginUrl,
            (string) ($this->config['method'] ?? 'POST'),
            $this->captchaProvider()
        );
        $cookies  = LoginFlow::cookiesOf($resp);
        if ($cookies === []) {
            throw InteropException::auth('会话登录未取到任何 Cookie（站点可能未下发会话，或登录未成功）');
        }

        // 会话寿命由站点决定：ttl 仅用于"主动重登"的上限（默认 0 = 不主动过期，靠失效判定）
        $ttl       = max(0, (int) ($this->config['session_ttl'] ?? 0));
        $expiresAt = $ttl > 0 ? time() + $ttl : 0;

        StateStore::put($authId, $scope, StateStore::KIND_COOKIE, (string) json_encode($cookies, JSON_UNESCAPED_UNICODE), $expiresAt);
        return $cookies;
    }

    /**
     * 打码服务（P3）：`auth.captcha_api_id` 非空时装配
     *
     * 会话式后台的登录页常带验证码 —— 这是"能采集带验证码站点"的关键一环。
     */
    private function captchaProvider(): ?CaptchaProviderInterface
    {
        if (trim((string) ($this->auth['captcha_api_id'] ?? '')) === '') {
            return null;
        }
        return TtshituProvider::fromAuth($this->auth);
    }

    /** 会话是否已失效（按 relogin_when 判定） */
    private function expired(ResponseInterface $response): bool
    {
        $rules = (array) ($this->config['relogin_when'] ?? self::DEFAULT_RELOGIN_WHEN);
        $code  = $response->getStatusCode();
        $loc   = $response->getHeaderLine('Location');

        foreach ($rules as $rule) {
            $rule = trim((string) $rule);
            if ($rule === '') {
                continue;
            }
            if (str_starts_with($rule, 'status:')) {
                if ($code === (int) substr($rule, 7)) {
                    return true;
                }
                continue;
            }
            if (str_starts_with($rule, 'url_contains:')) {
                $needle = substr($rule, 13);
                if ($needle !== '' && $loc !== '' && str_contains($loc, $needle)) {
                    return true;
                }
                continue;
            }
            if (str_starts_with($rule, 'body_contains:')) {
                $needle = substr($rule, 14);
                if ($needle !== '' && str_contains((string) $response->getBody(), $needle)) {
                    return true;
                }
            }
        }

        return false;
    }
}
