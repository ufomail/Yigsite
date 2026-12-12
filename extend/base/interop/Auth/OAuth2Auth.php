<?php
namespace base\interop\Auth;

use base\interop\Driver\HttpDriver;
use base\interop\Exception\InteropException;
use base\interop\Mapping\DataMapper;
use base\interop\State\StateStore;
use base\interop\Signer\SignerFactory;
use base\interop\Vault\Vault;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * OAuth2 / 令牌交换认证（2026-10-08，Interop P1）
 *
 * ## 令牌三级链（`token()`）
 *
 * ```
 * ① 缓存（框架 cache，键含 authId|scope|tokenUrl 指纹）→ 命中即用
 * ② state 表（cd_interop_state，**密文**）→ 命中即回填缓存
 * ③ 换取（打 token_url）→ 取令牌 → 落 state + 写缓存
 * ```
 *
 * · **提前刷新**：剩余寿命不足 `refresh_ahead`（默认 60 秒）即视为不可用 —— 宁可提前换一次，
 *   也不让并发请求踩在过期瞬间；
 * · **缓存键含 `token_url` 指纹**：换了凭据体系（改地址）后旧缓存自动失效，不需人工清缓存；
 * · **有效期三形态自动嗅探**（`resolveExpiresAt`）：毫秒时间戳 / 秒时间戳 / 相对秒数；
 *   都取不到则用 `token_ttl`（默认 3600，钳制 1 秒 ~ 30 天）。
 *
 * ## `auth.config` 形态
 *
 * ```jsonc
 * {
 *   "token_url": "https://api.example.com/oauth2/token",
 *   "token_method": "POST",
 *   "token_params": {"grant_type": "client_credentials",
 *                    "client_id": "cred:example_app.client_id",
 *                    "client_secret": "cred:example_app.client_secret"},
 *   "token_pick": "access_token",           // 点号路径，支持数组下标 data.0.token
 *   "token_expires_pick": "expires_in",
 *   "token_ttl": 3600,
 *   "refresh_ahead": 60,
 *   "scope": "",                             // 多账号/多账套时填，作为 state 的分桶键
 *   "inject": {"in": "header", "name": "Authorization", "prefix": "Bearer "}
 * }
 * ```
 *
 * `token_params` 的值支持 `cred:<凭据code>.<键名>` 引用（由 `Vault` 统一解析）——
 * **明文不出现在配置里**，这是与旧体系最大的差异（旧体系 `secret:` 只有签名器会解析，实测漏过）。
 *
 * ## 纪律
 *
 * 令牌明文只在内存与本表密文里；异常消息只带接口/阶段与状态码，**绝不带上响应体或令牌**。
 */
final class OAuth2Auth implements AuthStrategyInterface
{
    /** 提前刷新默认秒数 */
    public const REFRESH_AHEAD_DEFAULT = 60;
    /** 兜底有效期（秒） */
    public const DEFAULT_TTL = 3600;
    private const TTL_MIN = 1;
    private const TTL_MAX = 2592000;   // 30 天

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

    /** 工厂：默认用 HttpDriver 发换取请求（单测可自行 new 注入替身） */
    public static function make(array $auth, array $connection): AuthStrategyInterface
    {
        return new self($auth, $connection, self::parseConfig($auth), new HttpDriver($connection));
    }

    /**
     * 响应后钩子：401/403 视为**令牌失效**（被踢下线、密钥轮换、服务端重启）
     *
     * 处置：清掉旧令牌 → 重新换取 → 返回带新令牌的请求供调用方重试一次。
     * 调用方保证**只重试一次**：重取后仍 401 说明不是令牌问题（多为凭据错或权限不足），
     * 继续重试只会把错误掩盖成"时好时坏"。
     */
    public function afterResponse(RequestInterface $request, ResponseInterface $response): ?RequestInterface
    {
        $code = $response->getStatusCode();
        if ($code !== 401 && $code !== 403) {
            return null;
        }
        $this->clear();
        return $this->apply($request);
    }

    public function kind(): string
    {
        return 'oauth2';
    }

    /** 业务请求前注入令牌 */
    public function apply(RequestInterface $request): RequestInterface
    {
        return self::injectToken($request, $this->config, $this->token());
    }

    /**
     * 取令牌（三级链）
     *
     * @param bool $force true = 跳过缓存与 state，强制换取
     * @throws InteropException auth（换取失败）/ config（配置缺失）
     */
    public function token(bool $force = false): string
    {
        $authId   = (string) ($this->auth['id'] ?? '');
        $scope    = trim((string) ($this->config['scope'] ?? ''));
        $tokenUrl = trim((string) ($this->config['token_url'] ?? ''));
        if ($authId === '') {
            throw InteropException::config('OAuth2 认证缺少 auth id');
        }
        if ($tokenUrl === '') {
            throw InteropException::config('OAuth2 认证未配置 token_url（换取地址）');
        }

        $ahead    = max(0, (int) ($this->config['refresh_ahead'] ?? ($this->auth['refresh_ahead'] ?? self::REFRESH_AHEAD_DEFAULT)));
        $cacheKey = self::cacheKey($authId, $scope, $tokenUrl);

        if (!$force) {
            // ① 缓存
            $cached = function_exists('cache') ? cache($cacheKey) : null;
            if (is_array($cached)
                && trim((string) ($cached['token'] ?? '')) !== ''
                && (int) ($cached['expires_at'] ?? 0) > time() + $ahead) {
                return (string) $cached['token'];
            }

            // ② state（命中即回填缓存，后续请求走快路径）
            $row = StateStore::get($authId, $scope, StateStore::KIND_TOKEN);
            if ($row !== null && $row['value'] !== '' && $row['expires_at'] > time() + $ahead) {
                self::cachePut($cacheKey, $row['value'], $row['expires_at'], $ahead);
                StateStore::touch($authId, $scope, StateStore::KIND_TOKEN);
                return $row['value'];
            }
        }

        // ③ 换取
        return $this->exchange($authId, $scope, $tokenUrl, $cacheKey, $ahead);
    }

    /** 强制换取（后台"刷新令牌"按钮 / CLI 用） */
    public function refresh(): string
    {
        return $this->token(true);
    }

    /** 清除令牌（state + 缓存；不删认证行） */
    public function clear(): int
    {
        $authId   = (string) ($this->auth['id'] ?? '');
        $scope    = trim((string) ($this->config['scope'] ?? ''));
        $tokenUrl = trim((string) ($this->config['token_url'] ?? ''));
        if (function_exists('cache')) {
            cache(self::cacheKey($authId, $scope, $tokenUrl), null);
        }
        return StateStore::clear($authId, $scope, StateStore::KIND_TOKEN);
    }

    // ────────────────────────── 内部实现 ──────────────────────────

    /**
     * 换令牌阶段的签名介入（2026-10-09，HTTP 端口下线 1d 补的内核能力）
     *
     * **为什么需要**：有些服务商是"**两跳**"换令牌 —— 真正取令牌那一跳自身要求签名。
     * 金蝶云星辰即是：`GET …/kingdee_auth_token?app_key=…&app_signature=…`。
     * 旧引擎的取令牌流程会调签名器（其注释明确写"token 阶段同样可能要求签名"），
     * 而新内核此前在换令牌流程里**完全不引签名器** → 金蝶真机报 `接口缺少参数app_key`。
     *
     * **口径与 `ApiClient::applySigner()` 一致**（同一 `SignerInterface::sign($ctx)` 契约与 ctx 字段），
     * 差别仅在于此处没有 ApiDefinition：`api`/`api_code` 传空，并以 **`stage='token'`** 标明阶段，
     * 签名器据此可区分"换令牌"与"业务调用"。
     *
     * **未配 `signer_id` → 原样返回（零 churn）**：存量认证行为逐字节不变。
     */
    private function applyTokenSigner(RequestInterface $request, array $params, ?string $rawBody): RequestInterface
    {
        $signerId = trim((string) ($this->auth['signer_id'] ?? ''));
        if ($signerId === '') {
            return $request;
        }

        $signer   = SignerFactory::makeByCode($signerId);
        $override = $signer->sign([
            'api'        => [],
            'auth'       => self::flattenConfig($this->auth, $this->config),
            'connection' => $this->connection,
            'api_code'   => '',
            'stage'      => 'token',
            'url'        => (string) $request->getUri(),
            'method'     => $request->getMethod(),
            'params'     => $params,
            'headers'    => self::headerLines($request),
            'body'       => $rawBody,
            'token'      => '',   // 与 ApiClient 同口径：令牌明文不传给签名器
            'timeout'    => 15,
            'http'       => $this->http,
            // 旧契约兼容：从旧体系迁来的签名器用 `transport`（curl 风格闭包）发多跳请求
            // （金蝶靠它走第一跳换 appKey/appSecret）—— 见 `ApiClient::legacyTransport()`
            'transport'  => \base\interop\Api\ApiClient::legacyTransport($this->http),
        ]);
        if (!is_array($override) || $override === []) {
            return $request;
        }

        // ① params 整体替换（换令牌多为 GET → 重拼查询串）
        if (isset($override['params']) && is_array($override['params'])) {
            $params = $override['params'];
            $url    = (string) $request->getUri();
            $base   = str_contains($url, '?') ? substr($url, 0, (int) strpos($url, '?')) : $url;
            $request = $request->withUri(
                new \GuzzleHttp\Psr7\Uri($params === [] ? $base : $base . '?' . http_build_query($params))
            );
        }
        // ② URL / 方法 / 原始体覆盖
        if (isset($override['url']) && trim((string) $override['url']) !== '') {
            $request = $request->withUri(new \GuzzleHttp\Psr7\Uri((string) $override['url']));
        }
        if (isset($override['method']) && trim((string) $override['method']) !== '') {
            $request = $request->withMethod(strtoupper(trim((string) $override['method'])));
        }
        if (isset($override['body'])) {
            $request = $request->withBody(\GuzzleHttp\Psr7\Utils::streamFor((string) $override['body']));
        }
        // ③ headers **追加**（同名以签名器为准，与 ApiClient 同款）
        foreach ((array) ($override['headers'] ?? []) as $line) {
            $pos = strpos((string) $line, ':');
            if ($pos !== false && $pos > 0) {
                $request = $request->withHeader(trim(substr((string) $line, 0, $pos)), trim(substr((string) $line, $pos + 1)));
            }
        }

        return $request;
    }

    /**
     * 把 `config` 平铺到认证行上，**数组值序列化成 JSON 字符串**（2026-10-09）
     *
     * 为什么必须序列化：**从旧体系迁来的签名器按旧列形态读取** —— 旧 `cd_http_auth_interface`
     * 的 `token_url` / `token_params` / `token_pick` 是**独立列**，其中 `token_params` 是 **JSON 文本**，
     * 签名器会 `json_decode()` 它。若直接传数组，`json_decode(array)` 会触发
     * `Array to string conversion`（实测踩到）。故这里把数组值编成 JSON 文本再平铺。
     */
    private static function flattenConfig(array $auth, array $config): array
    {
        foreach ($config as $k => $v) {
            $auth[$k] = is_array($v) ? (string) json_encode($v, JSON_UNESCAPED_UNICODE) : $v;
        }
        return $auth;
    }

    /** 请求头转「名: 值」行（与 `ApiClient::headerLines()` 同口径） */
    private static function headerLines(RequestInterface $request): array
    {
        $out = [];
        foreach ($request->getHeaders() as $k => $values) {
            foreach ($values as $v) {
                $out[] = $k . ': ' . $v;
            }
        }
        return $out;
    }

    /** 换取令牌 */
    private function exchange(string $authId, string $scope, string $tokenUrl, string $cacheKey, int $ahead): string
    {
        $method  = strtoupper(trim((string) ($this->config['token_method'] ?? 'POST')));
        $params  = self::resolveParams((array) ($this->config['token_params'] ?? []));
        $headers = [];
        $body    = null;

        if ($method === 'GET') {
            if ($params !== []) {
                $tokenUrl .= (str_contains($tokenUrl, '?') ? '&' : '?') . http_build_query($params);
            }
        } else {
            $body = (string) json_encode($params === [] ? new \stdClass() : $params, JSON_UNESCAPED_UNICODE);
            // ⚠ 必须是**关联数组**：PSR-7 的 `new Request($m, $u, $headers, $body)` 以**数组键**作头名，
            //   传 `['Content-Type: application/json']`（数字键）会被当成名为 `0` 的头 —— 真正的
            //   Content-Type 根本没有发出去。实测后果：明觉 `/oauth/logon`（要求 JSON 体）回 **HTTP 415**，
            //   表现成"凭据明明是对的却换不到令牌"。与 `RequestBuilder::normalizeHeaders()` 的坑同源。
            $headers['Content-Type'] = 'application/json';
        }

        try {
            // 2026-10-09（HTTP 端口下线 1d 补的内核能力）：**换令牌阶段也可要求签名** ——
            // 金蝶云星辰是"两跳"换令牌，第二跳 ?app_key=…&app_signature=… 的签名必须在这时就加上。
            // 发送前先过签名器（认证未配 signer_id 则原样返回，零 churn）。
            $request = $this->applyTokenSigner(new Request($method, $tokenUrl, $headers, $body), $params, $body);
            $resp    = $this->http->sendRequest($request);
        } catch (InteropException $e) {
            throw InteropException::auth('换取令牌失败（传输层）：' . $e->getMessage(), $e);
        }

        $code = $resp->getStatusCode();
        if ($code < 200 || $code >= 300) {
            // 不回显响应体（里面可能是错误细节，也可能是别人的令牌）
            throw InteropException::auth("换取令牌失败：HTTP {$code}");
        }

        $data = json_decode((string) $resp->getBody(), true);
        if (!is_array($data)) {
            throw InteropException::auth('换取令牌失败：响应不是合法 JSON');
        }

        $pick   = trim((string) ($this->config['token_pick'] ?? 'access_token')) ?: 'access_token';
        $picked = DataMapper::pick($data, $pick);
        $token  = is_scalar($picked) ? trim((string) $picked) : '';
        if ($token === '') {
            throw InteropException::auth("换取令牌失败：响应中没有「{$pick}」");
        }

        $expRaw = null;
        $expPick = trim((string) ($this->config['token_expires_pick'] ?? ''));
        if ($expPick !== '') {
            $expRaw = DataMapper::pick($data, $expPick);
        }
        $expiresAt = self::resolveExpiresAt($expRaw, (int) ($this->config['token_ttl'] ?? 0));

        StateStore::put($authId, $scope, StateStore::KIND_TOKEN, $token, $expiresAt);
        self::cachePut($cacheKey, $token, $expiresAt, $ahead);

        return $token;
    }

    /** 令牌缓存键（三维缺一不可：同一认证可挂多账号、改地址后旧缓存须自动失效） */
    public static function cacheKey(string $authId, string $scope, string $tokenUrl): string
    {
        return 'interop_token_' . md5($authId . '|' . $scope . '|' . trim($tokenUrl));
    }

    private static function cachePut(string $key, string $token, int $expiresAt, int $ahead): void
    {
        if (!function_exists('cache')) {
            return;
        }
        cache($key, ['token' => $token, 'expires_at' => $expiresAt], max(1, $expiresAt - time() - $ahead));
    }

    /**
     * 有效期解析（三形态自动嗅探 + 兜底 TTL）
     *
     * 现实中的"有效期"至少三种写法，靠一个开关配置不现实，故按数量级嗅探。
     */
    public static function resolveExpiresAt(mixed $raw, int $ttl): int
    {
        if (is_numeric($raw)) {
            $n = (float) $raw;
            if ($n > 1e11) {
                return (int) ($n / 1000);     // 毫秒时间戳
            }
            if ($n > 1e9) {
                return (int) $n;              // 秒时间戳
            }
            if ($n > 0) {
                return time() + (int) $n;     // 相对秒数（OAuth2 expires_in）
            }
        }
        $ttl = $ttl > 0 ? $ttl : self::DEFAULT_TTL;
        return time() + max(self::TTL_MIN, min(self::TTL_MAX, $ttl));
    }

    /** 交换参数里的凭据引用（`cred:<凭据code>.<键名>`） */
    public static function resolveParams(array $params): array
    {
        foreach ($params as $k => $v) {
            if (is_string($v) && str_starts_with(trim($v), 'cred:')) {
                $ref = trim($v);
                $rest = substr($ref, 5);
                $pos  = strrpos($rest, '.');
                if ($pos === false || $pos === 0 || $pos === strlen($rest) - 1) {
                    throw InteropException::config("凭据引用格式应为 cred:<凭据code>.<键名>：{$ref}");
                }
                $params[$k] = Vault::get(substr($rest, 0, $pos), substr($rest, $pos + 1));
            }
        }
        return $params;
    }

    /**
     * 把令牌注入请求（按 `config.inject` 声明）
     *
     * 缺省形态为 `Authorization: Bearer <token>`（未显式配 name/prefix 时）。
     */
    public static function injectToken(RequestInterface $request, array $config, string $token): RequestInterface
    {
        $inject = (array) ($config['inject'] ?? []);
        $in     = strtolower(trim((string) ($inject['in'] ?? 'header')));
        $name   = trim((string) ($inject['name'] ?? 'Authorization'));
        $prefix = (string) ($inject['prefix'] ?? '');

        if ($in === 'header') {
            if ($name === 'Authorization' && $prefix === '') {
                $prefix = 'Bearer ';
            }
            return $request->withHeader($name, $prefix . $token);
        }
        if ($in === 'query') {
            $uri   = $request->getUri();
            $query = [];
            parse_str($uri->getQuery(), $query);
            $query[$name === '' ? 'access_token' : $name] = $prefix . $token;
            return $request->withUri($uri->withQuery(http_build_query($query)));
        }
        if ($in === 'body') {
            $raw = (string) $request->getBody();
            $obj = $raw === '' ? [] : json_decode($raw, true);
            if (!is_array($obj)) {
                throw InteropException::config('令牌要求注入请求体，但当前请求体不是 JSON 对象');
            }
            $obj[$name === '' ? 'access_token' : $name] = $prefix . $token;
            $req = $request->withBody(Utils::streamFor((string) json_encode($obj, JSON_UNESCAPED_UNICODE)));
            if (!$req->hasHeader('Content-Type')) {
                $req = $req->withHeader('Content-Type', 'application/json');
            }
            return $req;
        }

        throw InteropException::config('令牌注入位置不支持：' . $in);
    }

    /** 解析 auth.config */
    public static function parseConfig(array $auth): array
    {
        $raw = trim((string) ($auth['config'] ?? ''));
        if ($raw === '') {
            return [];
        }
        $cfg = json_decode($raw, true);
        if (!is_array($cfg)) {
            throw InteropException::config('认证方式「' . (string) ($auth['name'] ?? '') . '」的 config 不是合法 JSON');
        }
        return $cfg;
    }
}
