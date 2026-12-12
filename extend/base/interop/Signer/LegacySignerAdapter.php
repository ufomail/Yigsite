<?php
namespace base\interop\Signer;

use base\http\SignerInterface as LegacySignerInterface;
use base\interop\Api\ApiClient;
use base\interop\Contract\SignerInterface;
use GuzzleHttp\Psr7\Request;

/**
 * 旧签名器适配器（2026-10-08，旧数据迁移批次 3）
 *
 * ## 为什么需要它
 *
 * 旧体系的 4 个手写签名器（金蝶云星辰 / 有道智云 / 阿里云短信 / ThinkAPI）实现的是
 * `base\http\SignerInterface`，而新体系要求 `base\interop\Contract\SignerInterface`。
 * 直接迁过来会被 {@see SignerFactory} **fail-closed 拒掉**（"未实现 SignerInterface"）。
 *
 * 本适配器把两者接起来，让**旧签名器在新体系里真能用**（而不是"数据迁了但跑不起来"）：
 * 迁移时 `cd_interop_signer.class` **原样保留旧类名**，工厂发现它只实现旧接口就自动包一层本类。
 *
 * ## ctx 字段翻译（新 → 旧）
 *
 * | 新体系 ctx | 旧体系 ctx | 说明 |
 * |---|---|---|
 * | `api` | `endpoint` | 旧签名器读该行取配置（如 `signer` 标识） |
 * | `api_code` | `endpoint_id` | 旧契约明确"不要 (int) 强转" |
 * | `http`（PSR-18） | `transport`（闭包） | 旧签名器多跳时用它发前置请求；内核已注入时**直接沿用**（见下） |
 * | `connection` | — | 旧体系没有"连接"层，忽略 |
 *
 * 返回值覆盖键（`url` / `method` / `params` / `headers` / `body`）**两侧同义**，原样透传。
 *
 * ## transport 桥接的边界（如实声明）
 *
 * 旧 transport 契约是 `fn(url, curlOpts) → [httpCode, rawBody]`，而新体系是 PSR-18。
 * 桥接只翻译 **方法 / 头 / body** 三样（够覆盖 4 个旧签名器的前置请求）；
 * `curlOpts` 里的其它选项（超时、代理、证书）**不透传** —— 那些在新体系由连接层统一治理，
 * 签名器不该绕过它（这也正是"传输唯一"架构守卫的用意）。
 *
 * **2026-10-09 修复（金蝶真机 519 根因）**：原实现**无条件自建** transport，且自建那份有两处缺陷 ——
 *   ① 方法只认 `CURLOPT_CUSTOMREQUEST`（缺省 GET），把金蝶第一跳（只设 `CURLOPT_POST`、无请求体）
 *      译成 GET → 金蝶网关回 `HTTP 519 / errcode=5002「Method not allowed[GW]」`；
 *   ② 头行列表 `['Name: value']` 直接交给 `new Request()`，而 PSR-7 **以数组键作头名** →
 *      只得到一个名为 `"0"` 的头，**签名头实际发不出去**。
 * 两者症状都酷似"凭据无效"，此前据此误判为金蝶侧授权未就绪。现改为：**内核注入的 `transport` 优先沿用**
 * （`ApiClient::legacyTransport()` 与 `OAuth2Auth` 都已搭好这座桥：方法判定走唯一口径、头按名拆好），
 * 仅在调用方未提供时才自建，自建那份同样照此口径翻译。
 */
final class LegacySignerAdapter implements SignerInterface
{
    private LegacySignerInterface $inner;

    public function __construct(LegacySignerInterface $inner)
    {
        $this->inner = $inner;
    }

    public function sign(array $ctx): array
    {
        // ① 内核注入的 transport **优先沿用**：`ApiClient` / `OAuth2Auth` 已按同一契约搭好桥，
        //    自建一份只会让"方法/头/体"的翻译出现第二处口径（金蝶 519 事故正是这么来的）
        $transport = $ctx['transport'] ?? null;
        if (!is_callable($transport)) {
            // ② 调用方没给（如直接 new 本适配器的场景）才自建，方法判定走唯一口径
            $transport = null;
            $http      = $ctx['http'] ?? null;
            if ($http instanceof \Psr\Http\Client\ClientInterface) {
                $transport = static function (string $url, array $curlOpts = []) use ($http): array {
                    $method  = ApiClient::methodFromCurlOpts($curlOpts);

                    // 旧契约给的是 `['Name: value']` 行列表，而 PSR-7 的 `new Request()` **以数组键作头名**：
                    // 直接传行列表会得到一个名为 "0" 的头（签名头实际发不出去，2026-10-09 实测确认）
                    $headers = [];
                    foreach ((array) ($curlOpts[CURLOPT_HTTPHEADER] ?? []) as $line) {
                        $pos = strpos((string) $line, ':');
                        if ($pos !== false && $pos > 0) {
                            $headers[trim(substr((string) $line, 0, $pos))] = trim(substr((string) $line, $pos + 1));
                        }
                    }

                    $body = $curlOpts[CURLOPT_POSTFIELDS] ?? null;
                    try {
                        $resp = $http->sendRequest(new Request($method, $url, $headers, is_string($body) ? $body : null));
                        return [$resp->getStatusCode(), (string) $resp->getBody()];
                    } catch (\Throwable $e) {
                        return [0, ''];   // 旧契约用 httpCode=0 表示传输失败
                    }
                };
            }
        }

        return $this->inner->sign([
            'endpoint'    => (array) ($ctx['api'] ?? []),
            'auth'        => self::flattenAuth((array) ($ctx['auth'] ?? [])),
            'endpoint_id' => (string) ($ctx['api_code'] ?? ''),
            'stage'       => (string) ($ctx['stage'] ?? 'call'),
            'url'         => (string) ($ctx['url'] ?? ''),
            'method'      => (string) ($ctx['method'] ?? 'GET'),
            'params'      => (array) ($ctx['params'] ?? []),
            'body'        => $ctx['body'] ?? null,
            'headers'     => (array) ($ctx['headers'] ?? []),
            'token'       => (string) ($ctx['token'] ?? ''),
            'timeout'     => (int) ($ctx['timeout'] ?? 15),
            'transport'   => $transport,
        ]);
    }

    /**
     * 把认证行的 `config`（JSON 文本）**平铺到行顶层**再交给旧签名器
     *
     * 旧体系 `cd_http_auth_interface` 的 `token_url` / `token_params` / `token_pick` 是**独立列**
     * （其中 `token_params` 是 JSON 文本，旧签名器会自己 `json_decode`）；新体系把它们收进 `config` 列。
     * 旧签名器**两个阶段都要**按旧列形态读它 —— 换令牌阶段由 `OAuth2Auth::flattenConfig()` 平铺，
     * 业务阶段原本没人平铺，于是金蝶签名器报「授权接口 token_params 必须是 JSON 对象」
     * （2026-10-09 真机实测；同一缺口此前被更早的失败挡住，未暴露）。
     *
     * 口径与 `OAuth2Auth::flattenConfig()` 保持一致：数组值编成 JSON 文本，标量原样；
     * `config` 键本身**保留**（`OAuth2Auth::parseConfig()` 等仍按原形态读它）。重复平铺是幂等的。
     */
    private static function flattenAuth(array $auth): array
    {
        $raw = trim((string) ($auth['config'] ?? ''));
        if ($raw === '') {
            return $auth;
        }
        $cfg = json_decode($raw, true);
        if (!is_array($cfg)) {
            // 非法 JSON 不在本层抛：认领该配置的认证策略（如 OAuth2）自己会 fail-closed，
            // 这里静默跳过以免把"别的策略的配置错误"伪装成签名器故障
            return $auth;
        }
        foreach ($cfg as $k => $v) {
            $auth[$k] = is_array($v) ? (string) json_encode($v, JSON_UNESCAPED_UNICODE) : $v;
        }
        return $auth;
    }
}
