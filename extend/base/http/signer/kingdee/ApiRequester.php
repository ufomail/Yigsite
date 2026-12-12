<?php

namespace base\http\signer\kingdee;

/**
 * 金蝶请求组装器（移植并修复自 pure_old `extend/tui/jdy/sdk/ApiRequester.class.php`）
 *
 * 签名与请求形态已由 **2026-09-20 真机实测**确认（`errcode=0`），以下怪癖**必须逐字保留**：
 *   1. 签名原文 = `METHOD\n{urlencode(path)}\n{双编码参数串}\nx-api-nonce:{n}\nx-api-timestamp:{ms}\n`（末尾带 `\n`）；
 *   2. 参数串**不排序**（pure_old 的 `sort()` 是注释掉的），每项 **双** `rawurlencode`；
 *   3. 路径**要** `urlencode`（含 `/` → `%2F`）；
 *   4. 签名 = `base64(hex(HMAC-SHA256))`（见 EncodeUtil）；
 *   5. **无论 GET/POST，签名参数一律拼到 URL 查询串**（单次 `http_build_query`），body 单独传。
 *      —— 两者编码次数不一致是金蝶既定行为，"修正"成一致反而签不过（实测：放进 JSON body 会得到
 *      `HTTP 519 / errcode=4008 Signature is invalid`）。
 *
 * 位置沿革（2026-10-10，S0「反依赖解耦」）：原住 `base\integration\kingdee`，因签名器
 * `base\http\signer\KingdeeSigner` 复用 `buildBaseHeaders()` 而旧栈即将整体退役，故搬到此处
 * （命名空间变更，签名算法逐字未动）。**同时移除两处已死的 curl 路径**：`call()` 与
 * `transport()`（唯一调用方是历史单测的假响应子类，2026-10-10 grep 确认生产零调用），
 * 以及随之不再需要的 `AdapterException` / `HttpRequester` 依赖 —— 这样新位置**不依赖旧集成栈任何文件**。
 */
class ApiRequester
{
    /** 金蝶 SDK 原始 UA（pure_old 原样保留，含其历史浏览器字样） */
    public const USER_AGENT = 'Kingdee/PHP WebApi SDK 1.0 (compatible; MSIE 6.0; Windows NT 5.1;SV1)';

    /** 业务网关路由头固定值 */
    public const GW_ROUTER_ADDR = 'https://tf.jdy.com';

    /** 传输层错误码（网络/超时）—— 适配器只对这类错误做有限重试 */
    public const ERR_TRANSPORT = -1;

    /** 响应解析错误码（非 JSON） */
    public const ERR_PARSE = -2;

    protected array $cfg;

    public function __construct(array $cfg)
    {
        $this->cfg = $cfg;
    }

    /** 毫秒时间戳（13 位；金蝶按毫秒比对，秒级会被判过期） */
    public static function msectime(): int
    {
        return (int) round(microtime(true) * 1000);
    }

    /** 随机串（7 位整数，对齐 pure_old `rand(1000000,9999999)`） */
    public static function nonce(): int
    {
        return random_int(1000000, 9999999);
    }

    /** 相对路径 → 完整 URL（已带 http 的原样返回） */
    public function absoluteUrl(string $path): string
    {
        if (StringUtil::startWith($path, 'http')) {
            return $path;
        }
        $base = rtrim((string) ($this->cfg['base_url'] ?? 'https://api.kingdee.com'), '/');
        return $base . (StringUtil::startWith($path, '/') ? $path : '/' . $path);
    }

    /** 签名路径：去 scheme，取第一个 `/` 起到结尾，再**单次** urlencode（查询串不参与路径，防御性剥离） */
    public static function signPath(string $url): string
    {
        $pos  = strpos($url, '://');
        $rest = $pos === false ? $url : substr($url, $pos + 3);
        $i    = strpos($rest, '/');
        if ($i === false) {
            return '/';
        }
        $path = substr($rest, $i);
        $q    = strpos($path, '?');
        if ($q !== false) {
            $path = substr($path, 0, $q);
        }
        return urlencode($path);
    }

    /** 参数串：按插入序（不排序）、每项双 rawurlencode、`&` 连接 */
    public static function signParams(array $params): string
    {
        $pairs = [];
        foreach ($params as $k => $v) {
            if (is_array($v)) {
                continue; // 数组值不进签名串（金蝶列表接口无此用法，防产出不确定原文）
            }
            $pairs[] = rawurlencode(rawurlencode((string) $k)) . '=' . rawurlencode(rawurlencode((string) $v));
        }
        return implode('&', $pairs);
    }

    /** 签名原文 */
    public static function buildSignString(string $method, string $url, array $params, int $timestamp, int $nonce): string
    {
        return strtoupper($method) . "\n" . self::signPath($url) . "\n" . self::signParams($params)
            . "\nx-api-nonce:" . $nonce . "\nx-api-timestamp:" . $timestamp . "\n";
    }

    /**
     * `X-Api-*` 基础请求头（含签名）
     *
     * @param int|null $timestamp 仅测试注入（生产传 null 取当前毫秒）
     * @param int|null $nonce     仅测试注入
     */
    public function baseHeaders(string $method, string $url, array $params, ?int $timestamp = null, ?int $nonce = null): array
    {
        return self::buildBaseHeaders(
            $method,
            $url,
            $params,
            (string) ($this->cfg['app_id'] ?? ''),
            (string) ($this->cfg['app_secret'] ?? ''),
            $timestamp,
            $nonce
        );
    }

    /**
     * 组装 `X-Api-*` 基础头（**静态版**：供 `base\http\signer\KingdeeSigner` 复用）
     *
     * 为什么抽成静态方法而不是各写一份：头列表（含 `X-Api-SignHeaders` 声明串）是
     * **2026-09-20 真机验证过**的既定形态，两处各写一份必然漂移；`baseHeaders()` 委托本方法后
     * 行为逐字节不变（既有 `KingdeeAdapterTest` 覆盖），签名器侧直接调用即**同源**。
     *
     * @param string $appId     金蝶 ClientID（`X-Api-ClientID`）
     * @param string $appSecret 签名密钥（业务/网关签名用的 Secret）
     */
    public static function buildBaseHeaders(
        string $method,
        string $url,
        array $params,
        string $appId,
        string $appSecret,
        ?int $timestamp = null,
        ?int $nonce = null
    ): array {
        $timestamp = $timestamp ?? self::msectime();
        $nonce     = $nonce ?? self::nonce();
        $signature = EncodeUtil::hmacSha256(
            self::buildSignString($method, $url, $params, $timestamp, $nonce),
            $appSecret
        );

        return [
            'Expect: ',
            'User-Agent: ' . self::USER_AGENT,
            'Connection: keep-alive',
            'Content-Type: application/json; charset=UTF-8',
            'X-Api-SignHeaders: X-Api-TimeStamp,X-Api-Nonce',
            'X-Api-Auth-Version: 2.0',
            'X-Api-ClientID: ' . $appId,
            'X-Api-TimeStamp: ' . $timestamp,
            'X-Api-Nonce: ' . $nonce,
            'X-Api-Signature: ' . $signature,
        ];
    }

    // ⚠ 2026-10-10（S0 反依赖解耦）：此处原有 `call()` 与 `transport()` 两个方法（自带 curl 的调用路径）。
    //   搬迁时已**删除**——唯一调用方是历史单测的假响应子类，生产零调用；
    //   出站统一走对接中心 `\base\interop\Interop::api($code)->call()`，本类只负责**签名与请求头组装**。
}
