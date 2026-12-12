<?php
namespace base\interop\Auth;

use base\interop\Captcha\CaptchaProviderInterface;
use base\interop\Exception\InteropException;
use base\interop\Mapping\DataMapper;
use base\interop\Vault\Vault;
use GuzzleHttp\Psr7\Request;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * 网页登录流程（2026-10-08，Interop P1 建立 / P3 加验证码环节）
 *
 * ## 支持范围（**硬边界**）
 *
 * 仅限 **无 JS 挑战、无设备指纹** 的站点后台登录；**验证码**由打码服务处理（P3，
 * 见 {@see CaptchaProviderInterface}）——前提是"文本型"验证码（点选/滑块/轨迹不做）。
 * 判定标准很朴素：**用 curl 能手工登进去的，才算**。
 *
 * ## 登录动作分四段
 *
 * ```
 * ① 预热（可选）  GET 登录页 → 正则抓 CSRF/hidden 字段 → 注入登录参数（同名覆盖）
 *                （登录页 HTML 会**留给验证码环节**用：验证码图片地址常在里面）
 * ② 验证码（可选）配了 captcha 且注入了 provider 时：
 *                取图片地址（image_url 直给 / image_regex 从登录页抽）
 *                → GET 图片 → provider.recognize() → 填入 captcha.field
 *                → 失败则**换一张图重试**（≤ max_retry，验证码是一次性的，重试必须换图）
 * ③ 登录提交      POST（表单编码）→ 拿响应
 * ④ 提取          按序尝试三种来源，命中即返回：
 *                  · JSON 路径（前后端分离的"网站后台"其实是 JSON 登录接口）
 *                  · Set-Cookie（经典表单登录的令牌就是会话 cookie，此时 token_pick 填 cookie 名）
 *                  · 自定义正则（万能退路；第 1 个捕获组为值，无捕获组则整个匹配即值）
 * ```
 *
 * 三者都不命中 → **抛异常**（绝不返回空令牌：那只会让业务请求带着空凭据打到下游，报含糊的 401）。
 *
 * ## 内核不依赖采集模块（依赖红线）
 *
 * 验证码图片地址的抽取用**正则**（`image_regex`），而不是 xpath/css ——
 * `base\interop\*` 不得引用 `base\collect\*`（架构守卫拦反向引用）。
 * 需要复杂抽取的站点走站点钩子（采集模块的 `SiteHookInterface`）。
 */
final class LoginFlow
{
    /** 验证码识别默认重试次数 */
    public const DEFAULT_CAPTCHA_RETRY = 3;

    /**
     * 执行登录（预热 → [验证码] → 提交）
     *
     * @param array  $config    认证配置（fields / warmup / captcha / method）
     * @param string $loginUrl  登录地址
     * @param string $method    POST（默认）/ GET
     * @param CaptchaProviderInterface|null $captcha 打码服务（配了 captcha 段才需要）
     * @return ResponseInterface 登录响应（供调用方提取令牌或 Cookie）
     * @throws InteropException 配置缺失 / 传输失败 / HTTP 非 2xx（3xx 视为成功，不少站点靠跳转表示登录成功）
     */
    public static function login(
        ClientInterface $http,
        array $config,
        string $loginUrl,
        string $method = 'POST',
        ?CaptchaProviderInterface $captcha = null
    ): ResponseInterface {
        if (trim($loginUrl) === '') {
            throw InteropException::config('表单登录未配置 login_url');
        }

        $fields = self::resolveFields((array) ($config['fields'] ?? []));
        if ($fields === []) {
            throw InteropException::config('表单登录未配置 fields（登录表单字段映射）');
        }

        // ① 预热：取动态字段（CSRF / hidden）+ 留住登录页 HTML（验证码图片地址在里面）
        $pageHtml = '';
        $warmup   = (array) ($config['warmup'] ?? []);
        if ($warmup !== []) {
            [$pageHtml, $extra] = self::prepare($http, $warmup);
            foreach ($extra as $k => $v) {
                $fields[$k] = $v;
            }
        }

        // ② 验证码（可选：配了 captcha 段且调用方给了 provider）
        $capCfg = (array) ($config['captcha'] ?? []);
        if ($capCfg !== [] && $captcha !== null) {
            $fields = self::solveCaptcha($http, $capCfg, $pageHtml, $loginUrl, $fields, $captcha);
        }

        // ③ 提交
        $method = strtoupper(trim($method)) ?: 'POST';
        if ($method === 'GET') {
            $url = $loginUrl . (str_contains($loginUrl, '?') ? '&' : '?') . http_build_query($fields);
            $req = new Request('GET', $url);
        } else {
            $req = new Request('POST', $loginUrl, ['Content-Type' => 'application/x-www-form-urlencoded'], http_build_query($fields));
        }

        try {
            $resp = $http->sendRequest($req);
        } catch (InteropException $e) {
            throw InteropException::auth('表单登录请求失败（传输层）：' . $e->getMessage(), $e);
        }
        $code = $resp->getStatusCode();
        if ($code < 200 || $code >= 400) {
            // 登录接口用 302 跳转表示"登录成功"是常见形态，故 3xx 不视为失败
            throw InteropException::auth("表单登录失败：HTTP {$code}");
        }

        return $resp;
    }

    /**
     * 预热请求：GET 页面 → 正则取动态字段
     *
     * `warmup` 形如 `{"url": "...", "regex": "/name=\"_csrf\"\\s+value=\"([^\"]+)\"/", "name": "_csrf"}`
     *
     * @return array<string,string> 抓到的动态字段（名字 => 值）
     */
    public static function warmup(ClientInterface $http, array $warmup, array $headers = []): array
    {
        [, $fields] = self::prepare($http, $warmup, $headers);
        return $fields;
    }

    /**
     * 预热（同时返回页面 HTML —— 验证码图片地址通常在里面）
     *
     * @return array{0:string,1:array<string,string>} [页面 HTML, 动态字段]
     */
    public static function prepare(ClientInterface $http, array $warmup, array $headers = []): array
    {
        $url   = trim((string) ($warmup['url'] ?? ''));
        $regex = (string) ($warmup['regex'] ?? '');
        $name  = trim((string) ($warmup['name'] ?? ''));
        if ($url === '' || $regex === '' || $name === '') {
            throw InteropException::config('warmup 需要 url / regex / name 三项');
        }

        try {
            $resp = $http->sendRequest(new Request('GET', $url, $headers));
        } catch (InteropException $e) {
            throw InteropException::auth('预热请求失败（传输层）：' . $e->getMessage(), $e);
        }
        $body = (string) $resp->getBody();
        if (@preg_match($regex, $body, $m) !== 1) {
            throw InteropException::auth('预热请求未匹配到动态字段（regex 未命中）');
        }
        $val = trim((string) ($m[1] ?? ($m[0] ?? '')));
        if ($val === '') {
            throw InteropException::auth('预热请求匹配到的动态字段为空');
        }

        return [$body, [$name => $val]];
    }

    /**
     * 解析字段映射：值支持 `cred:<凭据code>.<键名>` 引用与字面量
     *
     * @param array $fields 形如 `{"username": "cred:site.user", "password": "cred:site.pwd"}`
     * @return array<string,string>
     */
    public static function resolveFields(array $fields): array
    {
        $out = [];
        foreach ($fields as $k => $v) {
            $k = trim((string) $k);
            if ($k === '') {
                continue;
            }
            $v = is_scalar($v) ? trim((string) $v) : '';
            if (str_starts_with($v, 'cred:')) {
                $rest = substr($v, 5);
                $pos  = strrpos($rest, '.');
                if ($pos === false || $pos === 0 || $pos === strlen($rest) - 1) {
                    throw InteropException::config("凭据引用格式应为 cred:<凭据code>.<键名>：{$v}");
                }
                $v = Vault::get(substr($rest, 0, $pos), substr($rest, $pos + 1));
            }
            $out[$k] = $v;
        }
        return $out;
    }

    /**
     * 提取令牌（三源链：JSON 路径 → Set-Cookie → 正则）
     *
     * @throws InteropException 三源都不命中
     */
    public static function extractToken(array $config, ResponseInterface $resp): string
    {
        $body = (string) $resp->getBody();
        $pick = trim((string) ($config['token_pick'] ?? ''));

        // ① JSON 路径
        if ($pick !== '') {
            $decoded = json_decode($body, true);
            if (is_array($decoded)) {
                $picked = DataMapper::pick($decoded, $pick);
                if (is_scalar($picked) && trim((string) $picked) !== '') {
                    return trim((string) $picked);
                }
            }
            // ② 当作 cookie 名去 Set-Cookie 里找
            $cookie = self::cookiesOf($resp)[$pick] ?? '';
            if ($cookie !== '') {
                return $cookie;
            }
        }

        // ③ 自定义正则（万能退路）
        $regex = trim((string) ($config['token_regex'] ?? ''));
        if ($regex !== '') {
            if (@preg_match($regex, $body, $m) !== 1) {
                throw InteropException::auth('登录响应未匹配到令牌（token_regex 未命中）');
            }
            $val = trim((string) ($m[1] ?? ($m[0] ?? '')));
            if ($val !== '') {
                return $val;
            }
        }

        throw InteropException::auth('登录响应未取到令牌（已尝试 JSON 路径 / Set-Cookie / 正则）');
    }

    /**
     * 取响应里的全部 Set-Cookie（名字 => 值；同名后者覆盖前者）
     *
     * @return array<string,string>
     */
    public static function cookiesOf(ResponseInterface $resp): array
    {
        $out = [];
        foreach ($resp->getHeader('Set-Cookie') as $line) {
            $pair = trim(explode(';', (string) $line)[0]);
            $pos  = strpos($pair, '=');
            if ($pos !== false && $pos > 0) {
                $out[trim(substr($pair, 0, $pos))] = trim(substr($pair, $pos + 1));
            }
        }
        return $out;
    }

    /** Cookie 数组 → `Cookie:` 头的值 */
    public static function cookieHeader(array $cookies): string
    {
        $pairs = [];
        foreach ($cookies as $k => $v) {
            $pairs[] = $k . '=' . $v;
        }
        return implode('; ', $pairs);
    }

    // ────────────────────────── 验证码环节（P3） ──────────────────────────

    /**
     * 解决验证码：抓图 → 识别 → 填入表单字段
     *
     * `auth.config.captcha` 形态：
     * ```jsonc
     * {"image_url":   "https://site/captcha.php",        // 方式 A：地址固定
     *  "image_regex": "/<img[^>]+id=\"captcha\"[^>]+src=\"([^\"]+)\"/",  // 方式 B：从登录页 HTML 抽
     *  "field":       "captchaCode",                     // 填入哪个表单字段（必填）
     *  "max_retry":   3}                                 // 识别不准时换图重试
     * ```
     *
     * ⚠ 重试必须**重新抓图**：验证码图片通常一次性（同一张图重识别不会得到不同结果）。
     *
     * @param array<string,string> $fields 已有登录参数（返回时会并入验证码字段）
     * @return array<string,string>
     * @throws InteropException 配置错 / 重试耗尽
     */
    public static function solveCaptcha(
        ClientInterface $http,
        array $capCfg,
        string $pageHtml,
        string $loginUrl,
        array $fields,
        CaptchaProviderInterface $captcha
    ): array {
        $field = trim((string) ($capCfg['field'] ?? ''));
        if ($field === '') {
            throw InteropException::config('验证码配置缺少 field（指明识别结果填入哪个表单字段）');
        }
        $maxRetry = max(1, (int) ($capCfg['max_retry'] ?? self::DEFAULT_CAPTCHA_RETRY));

        $lastErr = null;
        for ($i = 0; $i < $maxRetry; $i++) {
            try {
                $imgUrl = self::captchaImageUrl($capCfg, $pageHtml, $loginUrl);
                $bytes  = self::fetchBytes($http, $imgUrl);
                $result = $captcha->recognize($bytes);
                $fields[$field] = $result['text'];
                return $fields;
            } catch (\Throwable $e) {
                $lastErr = $e;   // 换一张图再来（下一次循环会重新取地址与图片）
            }
        }

        throw InteropException::auth(
            '验证码识别失败（已重试 ' . $maxRetry . ' 次）：' . ($lastErr?->getMessage() ?? '未知原因')
        );
    }

    /** 验证码图片地址：`image_url` 直给，或用 `image_regex` 从登录页抽（相对路径按登录页 origin 补全） */
    public static function captchaImageUrl(array $capCfg, string $pageHtml, string $loginUrl): string
    {
        $url = trim((string) ($capCfg['image_url'] ?? ''));
        if ($url === '') {
            $regex = trim((string) ($capCfg['image_regex'] ?? ''));
            if ($regex === '') {
                throw InteropException::config('验证码配置需要 image_url（固定地址）或 image_regex（从登录页抽取）');
            }
            if (@preg_match($regex, $pageHtml, $m) !== 1) {
                throw InteropException::auth('未从登录页匹配到验证码图片地址（image_regex 未命中）');
            }
            $url = trim((string) ($m[1] ?? ($m[0] ?? '')));
            if ($url === '') {
                throw InteropException::auth('匹配到的验证码图片地址为空');
            }
        }

        return self::absolute($url, $loginUrl);
    }

    /** 相对地址补全（按登录页的 scheme+host+port） */
    public static function absolute(string $url, string $base): string
    {
        if ($url === '' || preg_match('#^https?://#i', $url)) {
            return $url;
        }
        $p = parse_url($base);
        if (!isset($p['scheme'], $p['host'])) {
            return $url;
        }
        $origin = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');

        return str_starts_with($url, '/') ? $origin . $url : $origin . '/' . ltrim($url, '/');
    }

    /** 取二进制内容（验证码图；不复用 ApiClient —— 它面向 JSON 接口，这里是裸字节） */
    public static function fetchBytes(ClientInterface $http, string $url): string
    {
        try {
            $resp = $http->sendRequest(new Request('GET', $url));
        } catch (InteropException $e) {
            throw InteropException::auth('拉取验证码图片失败（传输层）：' . $e->getMessage(), $e);
        }
        $code = $resp->getStatusCode();
        if ($code < 200 || $code >= 300) {
            throw InteropException::auth("拉取验证码图片失败：HTTP {$code}");
        }
        $bytes = (string) $resp->getBody();
        if ($bytes === '') {
            throw InteropException::auth('拉取到的验证码图片为空');
        }

        return $bytes;
    }
}
