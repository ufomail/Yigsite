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
 * 表单登录换令牌（2026-10-08，Interop P1）
 *
 * 用于"登录网站后台拿一个 token，再拿它调该站点的接口"这类场景。三级链与
 * {@see OAuth2Auth} 完全同构（缓存 → state → 换取），区别只在**换取动作是"提交登录表单"**
 * 而非"打 token_url"：
 *
 * ```
 * ① 缓存 → ② state(cd_interop_state, kind=token, **密文**) → ③ LoginFlow::login() 登录 → 提取令牌
 * ```
 *
 * 令牌提取走三源链（JSON 路径 → Set-Cookie → 正则），见 {@see LoginFlow::extractToken()}。
 *
 * ## 与 `session` 策略的分工
 *
 *   · **form_login**：登录后**提取一个令牌**，后续请求以令牌（头/query/body）认证 —— 适合
 *     "登录接口返回 token"的前后端分离站点；
 *   · **session**：登录后**维持 Cookie**，后续请求带 Cookie —— 适合传统会话式后台。
 *
 * ## 支持边界（硬边界）
 *
 * 仅限**无验证码、无 JS 挑战**的站点（判定标准：curl 能手工登进去）。有验证码的走采集模块 + 打码（P3）。
 */
final class FormLoginAuth implements AuthStrategyInterface
{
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
        return 'form_login';
    }

    public function apply(RequestInterface $request): RequestInterface
    {
        return OAuth2Auth::injectToken($request, $this->config, $this->token());
    }

    /** 401/403 视为令牌失效：清掉重登一次（调用方保证只重试一次） */
    public function afterResponse(RequestInterface $request, ResponseInterface $response): ?RequestInterface
    {
        $code = $response->getStatusCode();
        if ($code !== 401 && $code !== 403) {
            return null;
        }
        $this->clear();
        return $this->apply($request);
    }

    /**
     * 取令牌（三级链）
     *
     * @throws InteropException config（配置缺失）/ auth（登录失败、取不到令牌）
     */
    public function token(bool $force = false): string
    {
        $authId   = (string) ($this->auth['id'] ?? '');
        $scope    = trim((string) ($this->config['scope'] ?? ''));
        $loginUrl = trim((string) ($this->config['login_url'] ?? ''));
        if ($authId === '' || $loginUrl === '') {
            throw InteropException::config('表单登录未配置 login_url（或认证行缺少 id）');
        }

        $ahead    = max(0, (int) ($this->config['refresh_ahead'] ?? ($this->auth['refresh_ahead'] ?? OAuth2Auth::REFRESH_AHEAD_DEFAULT)));
        $cacheKey = OAuth2Auth::cacheKey($authId, $scope, $loginUrl);   // 键含登录地址指纹

        if (!$force) {
            $cached = function_exists('cache') ? cache($cacheKey) : null;
            if (is_array($cached)
                && trim((string) ($cached['token'] ?? '')) !== ''
                && (int) ($cached['expires_at'] ?? 0) > time() + $ahead) {
                return (string) $cached['token'];
            }
            $row = StateStore::get($authId, $scope, StateStore::KIND_TOKEN);
            if ($row !== null && $row['value'] !== '' && $row['expires_at'] > time() + $ahead) {
                if (function_exists('cache')) {
                    cache($cacheKey, ['token' => $row['value'], 'expires_at' => $row['expires_at']],
                        max(1, $row['expires_at'] - time() - $ahead));
                }
                return $row['value'];
            }
        }

        // ③ 登录换取（配了 captcha 段时，登录工序里会先抓图打码再提交）
        $resp  = LoginFlow::login(
            $this->http,
            $this->config,
            $loginUrl,
            (string) ($this->config['method'] ?? 'POST'),
            $this->captchaProvider()
        );
        $token = LoginFlow::extractToken($this->config, $resp);

        $expiresAt = OAuth2Auth::resolveExpiresAt(
            $this->config['token_expires'] ?? null,
            (int) ($this->config['token_ttl'] ?? 0)
        );
        StateStore::put($authId, $scope, StateStore::KIND_TOKEN, $token, $expiresAt);
        if (function_exists('cache')) {
            cache($cacheKey, ['token' => $token, 'expires_at' => $expiresAt], max(1, $expiresAt - time() - $ahead));
        }

        return $token;
    }

    /**
     * 打码服务（P3）：`auth.captcha_api_id` 非空时装配
     *
     * 配了 `config.captcha` 却没配识别接口时，由 `TtshituProvider::fromAuth()` 抛（fail-closed）——
     * 绝不让登录请求带着**空的验证码字段**发出去（那只会得到"验证码错误"，掩盖真正原因）。
     */
    private function captchaProvider(): ?CaptchaProviderInterface
    {
        if (trim((string) ($this->auth['captcha_api_id'] ?? '')) === '') {
            return null;
        }
        return TtshituProvider::fromAuth($this->auth);
    }

    /** 清令牌（state + 缓存） */
    public function clear(): int
    {
        $authId   = (string) ($this->auth['id'] ?? '');
        $scope    = trim((string) ($this->config['scope'] ?? ''));
        $loginUrl = trim((string) ($this->config['login_url'] ?? ''));
        if (function_exists('cache')) {
            cache(OAuth2Auth::cacheKey($authId, $scope, $loginUrl), null);
        }
        return StateStore::clear($authId, $scope, StateStore::KIND_TOKEN);
    }
}
