<?php

namespace base\http\signer;

use base\http\SignerInterface;

/**
 * ThinkAPI（顶想云 API）签名器，2026-10-01
 *
 * ============ 端点侧怎么配 ============
 * ```
 * url_template = https://api.topthink.com/ip/index        （域/动作小写，如 ip/index、express/query）
 * method       = GET | POST                               （见下表：只有 ip/index 是 GET）
 * signer       = thinkapi
 * ```
 * 令牌来源：`config('my.topapi_appCode')`（2026-10-01 从 qipeima 旧项目 my.php **只取这一个 token**）。
 *
 * ============ 它到底改了什么 ============
 * 与官方 SDK `topthink/think-api` 的行为对齐（见其 `concerns/InteractsWithHttp.php` 与 `Request.php`）：
 *   ① **鉴权是请求头**而非 URL 参数：`Authorization: AppCode {appCode}`；
 *   ② **POST 走表单**（SDK 用 Guzzle 的 `form_params`），而内核的 POST 默认发
 *      `json_encode` + `Content-Type: application/json` —— 故这里用 `body` 覆盖项给出表单串，
 *      与 `YoudaoSigner` / `AliyunSmsSigner` 同一手法；
 *   ③ GET 类接口（如 `ip/index`）参数走 query，只需补头、不动 body。
 *
 * ============ 接口清单 ============
 * SDK 把 390+ 个接口写成 `src/request/default.php` 里的一批类：
 * URI 默认由类名推导（`Str::snake(class_basename, '/')`，如 `IpIndex` → `ip/index`），
 * 可用参数写在类上方的 `@method $this withXxx($value)` 注释里。
 * `temp/http-endpoints/thinkapi-list.php` 可提取指定接口的「方法 / URI / 参数」。
 *
 * ============ 纪律 ============
 * 失败抛 `\RuntimeException`；**令牌不进日志**；不引用 `app\*`（红线 R5）。
 */
class ThinkApiSigner implements SignerInterface
{
    /** 基础域名（端点 url_template 里也应写全，这里仅用于兜底拼装） */
    protected const ENDPOINT = 'https://api.topthink.com/';

    /**
     * 补鉴权头；POST 请求改成 ThinkAPI 要求的表单体
     *
     * @param array $ctx 请求上下文（见 SignerInterface 类注释）
     * @return array 覆盖项：headers（+ POST 时的 body）
     */
    public function sign(array $ctx): array
    {
        if ((string) ($ctx['stage'] ?? 'call') !== 'call') {
            return [];
        }

        $appCode = trim((string) config('my.topapi_appCode'));
        if ($appCode === '') {
            throw new \RuntimeException('未配置 ThinkAPI 令牌：请在 config/my.php 填写 topapi_appCode');
        }

        $headers = ['Authorization: AppCode ' . $appCode];

        // GET 类接口（如 ip/index）：参数走 query，内核已拼好，这里只补鉴权头
        if (strtoupper((string) ($ctx['method'] ?? 'POST')) === 'GET') {
            return ['headers' => $headers];
        }

        // POST 类接口：SDK 用表单（form_params），内核默认发 JSON → 这里原样给出表单串
        $params   = is_array($ctx['params'] ?? null) ? $ctx['params'] : [];
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';

        return [
            'body'    => http_build_query($params),
            'headers' => $headers,
        ];
    }

    /** 基础域名（供端点配置参考；本类不改 URL，端点自行写全） */
    public static function endpoint(): string
    {
        return self::ENDPOINT;
    }
}
