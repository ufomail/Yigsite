<?php
namespace base\interop\Auth;

use base\interop\Exception\InteropException;
use base\interop\Vault\Vault;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * 通用注入式认证（P0 实现）
 *
 * 覆盖 `none` / `static_header` / `api_key` / `bearer` / `basic` 五种，
 * 全部靠 `cd_interop_auth.config.inject` 声明**注入位置与键映射**：
 *
 * ```jsonc
 * // ① 静态头：把凭据的两个键分别注入两个头
 * {"inject": {"in": "header", "map": {"X-Api-Key": "api_key", "X-Api-Secret": "api_secret"}}}
 *
 * // ② Bearer：Authorization: Bearer <token>
 * {"inject": {"in": "header", "prefix": "Bearer "}}
 *
 * // ③ 打码平台（图鉴）：账号密码放**请求体**
 * {"inject": {"in": "body", "map": {"username": "username", "password": "password"}}}
 *
 * // ④ query 注入
 * {"inject": {"in": "query", "map": {"appkey": "app_key"}}}
 * ```
 *
 * ## 缺省行为（不写 inject 时）
 *
 *   · `bearer` → `Authorization: Bearer <token>`（凭据键取 `token`，缺失时取**第一个**声明的键）；
 *   · `basic`  → `Authorization: Basic base64(user:pass)`（键名取 `username`/`password`，缺失取前两个）；
 *   · `api_key`/`static_header` → 把凭据**每个键**按同名注入 header。
 *
 * ## fail-closed
 *
 * 凭据缺失、键名未声明、`in` 取值越界、`config` 不是合法 JSON —— 一律抛 `InteropException::config()`，
 * **绝不静默发出未认证请求**（那只会得到含糊的 401，把问题推给下游）。
 */
final class InjectAuth implements AuthStrategyInterface
{
    /** 注入位置白名单 */
    public const LOCATIONS = ['header', 'query', 'body'];

    private array $auth;
    private array $connection;
    private array $config;
    private array $values = [];

    private function __construct(array $auth, array $connection, array $config)
    {
        $this->auth       = $auth;
        $this->connection = $connection;
        $this->config     = $config;
    }

    public static function make(array $auth, array $connection): AuthStrategyInterface
    {
        $kind = strtolower(trim((string) ($auth['kind'] ?? '')));

        // 状态型策略由专门实现承担（P1 已提供：OAuth2Auth / FormLoginAuth / SessionAuth）。
        // 走到这里说明**分派漏了**（正常路径由 AuthFactory 分派）—— 明确报错，
        // 绝不把它当无状态处理（那会得到含糊的 401，"认证配了却不生效"最难查）。
        if (in_array($kind, ['oauth2', 'form_login', 'session'], true)) {
            throw InteropException::config(
                "认证类型「{$kind}」应由专门策略处理（AuthFactory 分派），不能走无状态注入"
            );
        }

        $raw    = trim((string) ($auth['config'] ?? ''));
        $config = [];
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                throw InteropException::config('认证方式「' . (string) ($auth['name'] ?? '') . '」的 config 不是合法 JSON');
            }
            $config = $decoded;
        }

        return new self($auth, $connection, $config);
    }

    /** 无状态策略：认证信息已在请求里，响应回来无需额外处理 */
    public function afterResponse(RequestInterface $request, ResponseInterface $response): ?RequestInterface
    {
        return null;
    }

    public function kind(): string
    {
        return strtolower(trim((string) ($this->auth['kind'] ?? 'none')));
    }

    public function apply(RequestInterface $request): RequestInterface
    {
        $kind = $this->kind();
        if ($kind === 'none') {
            return $request;
        }

        $credId = trim((string) ($this->auth['credential_id'] ?? ''));
        if ($credId === '') {
            throw InteropException::config('认证方式「' . (string) ($this->auth['name'] ?? '') . '」未引用凭据');
        }
        $this->values = Vault::resolve($credId);

        [$in, $map, $prefix] = $this->resolvePlan();
        if ($map === []) {
            return $request;   // 声明为空 = 无可注入项（合法：如仅用于占位）
        }

        return match ($in) {
            'header' => $this->injectHeader($request, $map, $prefix),
            'query'  => $this->injectQuery($request, $map),
            'body'   => $this->injectBody($request, $map),
            default  => throw InteropException::config("认证注入位置不支持：{$in}"),
        };
    }

    /**
     * 解析注入计划
     *
     * @return array{0:string,1:array<string,string>,2:string} [位置, 目标名=>凭据键, 值前缀]
     */
    private function resolvePlan(): array
    {
        $inject = $this->config['inject'] ?? [];
        if (!is_array($inject)) {
            throw InteropException::config('认证 config.inject 必须是对象');
        }
        $in     = strtolower(trim((string) ($inject['in'] ?? 'header')));
        if (!in_array($in, self::LOCATIONS, true)) {
            throw InteropException::config('认证 config.inject.in 取值非法：' . $in);
        }
        $prefix = (string) ($inject['prefix'] ?? '');
        // bearer 的**缺省**形态就是 `Authorization: Bearer <token>`：未显式配 prefix 时必须补上，
        // 否则发出去的是裸 token（2026-10-08 单测抓到：`Authorization: TOK-xxx`）
        if ($prefix === '' && $this->kind() === 'bearer') {
            $prefix = 'Bearer ';
        }

        $map = [];
        if (isset($inject['map'])) {
            if (!is_array($inject['map'])) {
                throw InteropException::config('认证 config.inject.map 必须是「目标名 => 凭据键」对象');
            }
            foreach ($inject['map'] as $target => $srcKey) {
                $target = trim((string) $target);
                $srcKey = trim((string) $srcKey);
                if ($target === '' || $srcKey === '') {
                    continue;
                }
                $map[$target] = $srcKey;
            }
        } else {
            // 缺省映射：按 kind 推断（见类注释）
            $map = $this->defaultMap($in);
        }

        return [$in, $map, $prefix];
    }

    /** 缺省注入映射（不写 inject.map 时的行为） */
    private function defaultMap(string $in): array
    {
        $kind = $this->kind();

        if ($kind === 'bearer') {
            $key = array_key_exists('token', $this->values)
                ? 'token'
                : (array_key_exists('access_token', $this->values) ? 'access_token' : (string) array_key_first($this->values));
            return ['Authorization' => $key];
        }
        if ($kind === 'basic') {
            $user = array_key_exists('username', $this->values) ? 'username' : (string) array_key_first($this->values);
            $pass = array_key_exists('password', $this->values) ? 'password' : 'password';
            return ['Authorization' => $user . ':' . $pass];   // 特殊形态：冒号分隔由 applyBasic 处理
        }

        // static_header / api_key：每个键按同名注入
        $map = [];
        foreach (array_keys($this->values) as $k) {
            $map[$k] = $k;
        }
        return $map;
    }

    private function injectHeader(RequestInterface $request, array $map, string $prefix): RequestInterface
    {
        // basic 的缺省映射是个 `user:pass` 复合值，单独走 Basic 头
        if ($this->kind() === 'basic' && count($map) === 1 && isset($map['Authorization'])) {
            [$u, $p] = array_pad(explode(':', (string) $map['Authorization'], 2), 2, '');
            $token = 'Basic ' . base64_encode($this->value($u) . ':' . $this->value($p));
            return $request->withHeader('Authorization', $token);
        }

        foreach ($map as $target => $srcKey) {
            $value = $this->value($srcKey);
            if ($value === '') {
                throw InteropException::config("认证头「{$target}」引用的凭据项「{$srcKey}」为空");
            }
            $request = $request->withHeader($target, $prefix . $value);
        }
        return $request;
    }

    private function injectQuery(RequestInterface $request, array $map): RequestInterface
    {
        $uri   = $request->getUri();
        $query = [];
        parse_str($uri->getQuery(), $query);
        foreach ($map as $target => $srcKey) {
            $query[$target] = $this->value($srcKey);
        }
        return $request->withUri($uri->withQuery(http_build_query($query)));
    }

    /**
     * 注入请求体（打码平台那种"账号密码进 body"的服务）
     *
     * 只在 JSON 体形态下生效：把键合并进现有 JSON 对象，不覆盖既有同名业务参数以外的内容。
     * 非 JSON 体一律抛错 —— 静默不改会让"认证明明配了却不生效"变成悬案。
     */
    private function injectBody(RequestInterface $request, array $map): RequestInterface
    {
        $raw = (string) $request->getBody();
        $obj = $raw === '' ? [] : json_decode($raw, true);
        if (!is_array($obj)) {
            throw InteropException::config('认证要求注入请求体，但当前请求体不是 JSON 对象');
        }
        foreach ($map as $target => $srcKey) {
            $obj[$target] = $this->value($srcKey);
        }
        $body = json_encode($obj, JSON_UNESCAPED_UNICODE);
        $req  = $request->withBody(Utils::streamFor((string) $body));
        if (!$req->hasHeader('Content-Type')) {
            $req = $req->withHeader('Content-Type', 'application/json');
        }
        return $req;
    }

    /** 取凭据值（缺失即抛：静默回空串会把错误推到下游，变成含糊的 401） */
    private function value(string $key): string
    {
        if (!array_key_exists($key, $this->values)) {
            throw InteropException::config("认证引用的凭据项「{$key}」不存在（凭据声明里没有这个键）");
        }
        return (string) $this->values[$key];
    }
}
