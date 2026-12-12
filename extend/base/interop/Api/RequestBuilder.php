<?php
namespace base\interop\Api;

use base\interop\Exception\InteropException;
use GuzzleHttp\Psr7\Request;
use Psr\Http\Message\RequestInterface;

/**
 * 请求装配器（2026-10-08，Interop P0）
 *
 * 按 `cd_interop_api.request_schema` 把"调用方给的参数"装配成一个 PSR-7 请求。
 * 它是**唯一的请求构造点** —— 认证、签名、映射三个中间件都在它产出的 Request 上做增量修改。
 *
 * ## 入参来源（request_schema 的 source 取值）
 *
 * | source | 含义 | P0 支持 |
 * |--------|------|---------|
 * | （缺省） | 取调用方传入的同名参数 | ✅ |
 * | `pk`   | 取 `$params['id']`，用于 `{pk}` 占位 | ✅ |
 * | `const`| `value` 指定的固定值（如打码的 `typeid`） | ✅ |
 * | `prev` | 取上一跳响应里的字段（采集翻页/详情链） | P2（本期忽略并留痕） |
 *
 * ## 参数去向（P0 口径）
 *
 *   · `GET` / `HEAD`：**全部进 query**（无请求体）；
 *   · 其它方法：按 `body_type` 进请求体（`json` / `form` / `raw` / `none`）；
 *     `multipart` 属 P2（采集与上传）—— 此处抛明确错误，不静默发空体。
 *
 * ⚠ `id` 是 `{pk}` 的取值来源，**不进 query 也不进 body**（与旧体系同口径：避免把主键重复发出去）。
 */
final class RequestBuilder
{
    /**
     * 装配请求
     *
     * @param ApiDefinition $def  接口定义（已完成存在性/停用校验）
     * @param array         $params 调用方参数（含 `id` 时用于 {pk}）
     * @param string|null   $rawBody `body_type=raw` 时的原始请求体
     * @param string[]      $extraHeaders 额外请求头（在连接/端点级头之后追加）
     * @throws InteropException 声明非法 / 不支持的体形态
     */
    public static function build(
        ApiDefinition $def,
        array $params,
        ?string $rawBody = null,
        array $extraHeaders = []
    ): RequestInterface {
        $method = $def->method();
        $schema = $def->requestSchema();

        // ① 按声明归拢参数（未在声明里出现的键：P0 一律透传，保持"不声明也能用"的低门槛）
        $declared = self::declaredParams($schema, $params);

        // ② 目标 URL（{pk} 已在 ApiDefinition::url 内替换）
        $url = $def->url($params);

        // ③ `id` 是否已被 `{pk}` 消费掉
        //    ⚠ 只有 path 里**真的用了 {pk}** 时才算消费；否则 `id` 是普通业务参数，
        //    必须照常发送 —— 2026-10-08 实测踩过：图鉴报错接口就要求一个叫 `id` 的参数，
        //    无条件剔除导致服务端收到空 id（`code=-1：id不能为空`），退费链路静默失效。
        $pkConsumed = str_contains((string) $def->api['path'], '{pk}');

        // ④ 参数去向
        $headers = $extraHeaders;
        $body    = null;

        if (in_array($method, ['GET', 'HEAD'], true)) {
            if ($pkConsumed) {
                unset($declared['id']);
            }
            if ($declared !== []) {
                $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($declared);
            }
        } else {
            if ($pkConsumed) {
                unset($declared['id']);
            }
            switch ($def->bodyType()) {
                case 'none':
                    break;
                case 'raw':
                    $body = (string) ($rawBody ?? '');
                    break;
                case 'form':
                    if ($declared !== []) {
                        $body = http_build_query($declared);
                    }
                    if (!self::hasHeader($headers, 'content-type')) {
                        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
                    }
                    break;
                case 'multipart':
                    throw InteropException::config('multipart 请求体将在 P2（采集模块）实现：接口「' . $def->code() . '」');
                case 'json':
                default:
                    // `$rawBody` **优先**：`ApiClient::call($params, $body)` 的第三参是"整包业务体"
                    // （docblock 明写"非 null 时以 JSON 作为请求体"，与旧体系 call() 第三参同口径）。
                    //
                    // ⚠ **2026-10-09 修缺陷**：该分支此前**只看 `$declared`**，把 `$rawBody` 整个忽略 ——
                    //   后果是传了第三参的调用方（抠图 `HttpEngine::matting()` 把图片 base64 放在那里）
                    //   **请求体被静默丢弃成 `{}`**，服务端回"入参不是可解析的图片"。
                    //   为什么长期没暴露：旧体系 `HttpCaller::call()` 自己拼请求体，不走本类；
                    //   而本类此前的调用方（对接中心自己的接口）都只传 params。
                    //   迁移夹具时用真桩一测即现（`/echo` 收到 `raw_len:2`）。
                    $body = $rawBody !== null
                        ? $rawBody
                        : json_encode($declared === [] ? new \stdClass() : $declared, JSON_UNESCAPED_UNICODE);
                    if (!self::hasHeader($headers, 'content-type')) {
                        $headers[] = 'Content-Type: application/json';
                    }
                    break;
            }
        }

        return new Request($method, $url, self::normalizeHeaders($headers), $body);
    }

    /**
     * 头数组归一化（2026-10-08，阶段 1b 实测缺陷修复）
     *
     * 本类的头数组是**字符串数组**形态（`['Content-Type: application/json']` —— 见上面各分支的
     * `$headers[] = …` 与 `$extraHeaders` 的入参口径），而 PSR-7 的 `Request` 构造函数要的是
     * 「名 => 值」**关联数组**；直接传数字索引数组会让 Guzzle 把头名当成 `0`
     * （实测：`Content-Type` 变成名为 `0` 的头，服务端收不到它）。
     *
     * 此前长期未暴露：多数服务端会自行嗅探 JSON 体，缺 Content-Type 也能收；
     * 图克力抠图**严格校验 multipart 的 Content-Type（含 boundary）**，一测即现。
     */
    private static function normalizeHeaders(array $headers): array
    {
        $out = [];
        foreach ($headers as $k => $v) {
            if (is_int($k)) {
                $kv = explode(':', (string) $v, 2);
                if (count($kv) === 2) {
                    $out[trim($kv[0])] = trim($kv[1]);
                }
                continue;
            }
            $out[(string) $k] = $v;
        }
        return $out;
    }

    /**
     * 按声明归拢参数
     *
     * @param array $schema request_schema 解析后的数组
     * @param array $params 调用方原始参数
     * @return array<string,mixed>
     */
    private static function declaredParams(array $schema, array $params): array
    {
        // 无声明：原样透传（低门槛用法：调用方自己控制键名）
        if ($schema === []) {
            return $params;
        }

        $out = [];
        foreach ($schema as $item) {
            if (!is_array($item)) {
                throw InteropException::config('request_schema 的每一项都必须是对象');
            }
            $key = trim((string) ($item['key'] ?? ''));
            if ($key === '') {
                throw InteropException::config('request_schema 里存在缺少 key 的项');
            }
            $source = strtolower(trim((string) ($item['source'] ?? '')));

            if ($source === 'const') {
                if (array_key_exists('value', $item)) {
                    $out[$key] = $item['value'];
                }
                continue;
            }
            if ($source === 'prev') {
                // P2：采集链路的"上一跳响应取值"。P0 明确忽略（不静默塞空值）
                continue;
            }
            if ($source === 'pk') {
                if (array_key_exists('id', $params)) {
                    $out[$key] = $params['id'];
                }
                continue;
            }

            // 缺省：取调用方同名参数；未传则用 default（无 default 则不出现该键）
            if (array_key_exists($key, $params)) {
                $out[$key] = $params[$key];
            } elseif (array_key_exists('default', $item)) {
                $out[$key] = $item['default'];
            }
        }

        // 声明之外的键：一律透传（避免"声明漏了一项就静默丢参"这类难查问题）
        foreach ($params as $k => $v) {
            if (!array_key_exists($k, $out)) {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    /** 请求头里是否已有某个头（大小写无关） */
    private static function hasHeader(array $headers, string $name): bool
    {
        $name = strtolower($name);
        foreach ($headers as $h) {
            if (str_starts_with(strtolower(trim((string) $h)), $name . ':')) {
                return true;
            }
        }
        return false;
    }
}
