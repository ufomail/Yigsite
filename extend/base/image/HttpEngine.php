<?php
namespace base\image;

/**
 * HTTP 抠图引擎（**JSON(base64) 进出**，复用对接中心的接口治理）
 *
 * ## 为什么是"JSON(base64)"而不是 qipeima 那种"multipart 文件 + 二进制 PNG"
 *
 * 抠图走对接中心内核（`Interop::api($code)->call()`）：连接/凭据/认证/签名/限速/闸门/流水
 * 全都在那一层，引擎只管"图片怎么进、产物怎么出"。
 * qipeima 那家（`picupapi.tukeli.net`）要 multipart 上传、返二进制 PNG
 * （`ImageService.php:1843/1875`）—— 照搬就得改这个 81KB 测试覆盖的核心服务。
 * 换成 JSON(base64) 进出的服务，**核心服务零改动**即可白拿：
 * 认证与令牌（`cd_interop_auth` / `cd_interop_state`）、重试退避、调用流水（`cd_interop_log`）、
 * 响应映射（`cd_interop_mapping`）、对接中心看板联调。
 *
 * ## 每个失败点都 fail-closed（逐条对应 qipeima 的事故）
 *
 *   · 接口未配置 → 抛（不静默降级为原图）
 *   · 响应取不到 base64/URL → 抛（qipeima 把错误体当图片存库并扣费，`:1806` 的 `===0` 永不为真）
 *   · 产物魔数校验不过 → 抛（同上）
 *   · 输入超限 → 先本地等比缩放（**不是**交给 OSS 的 `x-oss-process`，那条路丢透明通道）
 */
final class HttpEngine implements Engine, CallLogAware
{
    /** @var callable 传输层：签名 `fn(int|string $apiCode, array $params, ?array $body): array` */
    private $transport;

    /** @var callable URL 拉取层（`response_mode=url` 时用）：`fn(string $url): string` */
    private $fetcher;

    private array $cfg;

    /**
     * @param array         $cfg       引擎配置（见 `config/image.php` 的 `engines.*`）
     * @param callable|null $transport 传输替身（单测注入；缺省走对接中心 {@see \base\interop\Interop::api()}）
     * @param callable|null $fetcher   URL 拉取替身（单测注入）
     */
    public function __construct(array $cfg, ?callable $transport = null, ?callable $fetcher = null)
    {
        $this->cfg = $cfg;
        // 2026-10-09（旧「API接口管理」下线）：旧引擎回落分支已删除，
        // 一律走对接中心内核（接口查找、认证注入、签名、重试、限速、闸门、流水都在那层）。
        $this->transport = $transport ?? static function (int|string $id, array $params, ?array $body): array {
            return \base\interop\Interop::api((string) $id)->call($params, $body);
        };
        $this->fetcher = $fetcher ?? static fn(string $url): string => self::fetchUrl($url);
    }

    public function fingerprint(): string
    {
        $cfg = $this->cfg;
        ksort($cfg);
        return 'http:' . (string) ($this->cfg['api_code'] ?? '') . ':' . md5(json_encode($cfg, JSON_UNESCAPED_UNICODE));
    }

    /**
     * 最近一次出站调用流水 id（供上层把产物与花掉的那次调用对账）
     *
     * 阶段 3-A1：由旧引擎的 `lastCallLogId()` 换成**对接中心流水**（`cd_interop_log`）。
     * 取不到返回空串（调用方按"无流水"处理）。
     */
    public function lastCallLogId(): string
    {
        try {
            $row = \data\model\InteropLog::where('stage', 'api')->order('id', 'desc')->find();
            return $row ? (string) $row['id'] : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    public function matting(string $bytes, array $opt = []): string
    {
        // 2026-10-09：旧 `endpoint`（cd_http_credential.id）回落已随旧体系删除，只认 api_code
        $endpoint = trim((string) ($this->cfg['api_code'] ?? ''));
        if ($endpoint === '') {
            throw new \RuntimeException('抠图引擎未配置接口：请在 config/image.php 的 engines.*.api_code 填入 cd_interop_api.code');
        }

        // ① 入参校验（不是真图片立刻拒绝，别把垃圾送给付费引擎）
        $maxPixels = max(0, (int) ($opt['max_pixels'] ?? $this->cfg['max_pixels'] ?? 0));
        $maxEdge   = max(0, (int) ($opt['max_edge'] ?? $this->cfg['max_edge'] ?? 0));
        $maxBytes  = max(0, (int) ($opt['max_bytes'] ?? $this->cfg['max_bytes'] ?? 0));
        Gd::info($bytes, $maxPixels);

        // ② 本地预处理：等比缩到最长边以内（保透明通道），必要时再压到字节上限内
        $payload = Gd::fit($bytes, $maxEdge, $maxPixels);
        if ($maxBytes > 0 && strlen($payload) > $maxBytes) {
            // 还不够小 → 逐步收紧最长边重试（只缩两档，避免死循环）
            foreach ([1280, 800] as $edge) {
                if ($maxEdge > 0 && $edge >= $maxEdge) {
                    continue;
                }
                $payload = Gd::fit($bytes, $edge, $maxPixels);
                if (strlen($payload) <= $maxBytes) {
                    break;
                }
            }
        }
        if ($maxBytes > 0 && strlen($payload) > $maxBytes) {
            throw new \RuntimeException(sprintf(
                '图片压缩后仍超出发送上限：%d > %d 字节（请调大 config/image.php 的 max_bytes 或换更小的源图）',
                strlen($payload), $maxBytes
            ));
        }

        // ③ 组请求体：base64 放进配置声明的键
        $reqKey = trim((string) ($this->cfg['request_key'] ?? 'image_base64'));
        if ($reqKey === '') {
            throw new \RuntimeException('引擎配置缺失：request_key（图片 base64 放在请求体的哪个键）');
        }
        $body = [$reqKey => base64_encode($payload)];

        // ④ 传输（接口/令牌/重试/超时由对接中心内核负责）
        $extra  = (array) ($this->cfg['request_extra'] ?? []);
        $result = ($this->transport)($endpoint, $extra, $body);
        if (!is_array($result)) {
            throw new \RuntimeException('抠图引擎返回结构非法（期望数组，得到 ' . get_debug_type($result) . '）');
        }

        // ⑤ 取产物：base64 直接解码；url 再拉一次
        $mode = strtolower(trim((string) ($this->cfg['response_mode'] ?? 'base64')));
        $key  = trim((string) ($this->cfg['response_key'] ?? 'data.image'));
        $raw  = self::pick($result, $key);
        if (!is_string($raw) || trim($raw) === '') {
            throw new \RuntimeException(
                "抠图引擎响应里取不到图片（response_key={$key}，response_mode={$mode}）："
                . mb_substr(json_encode($result, JSON_UNESCAPED_UNICODE) ?: '', 0, 300)
            );
        }

        if ($mode === 'url') {
            $out = ($this->fetcher)(trim($raw));
        } else {
            // 容错：部分厂商返回 data URI（data:image/png;base64,xxxx）
            $b64 = str_contains($raw, ',') && str_starts_with($raw, 'data:')
                ? substr($raw, strpos($raw, ',') + 1)
                : $raw;
            $out = base64_decode(preg_replace('/\s+/', '', $b64) ?? '', true) ?: '';
            if ($out === '') {
                throw new \RuntimeException('抠图引擎返回的 base64 解码失败（内容不是合法 base64）');
            }
        }

        // ⑥ 产物必须真是图片（qipeima 在这里把错误体当图片存库并扣费）
        try {
            Gd::info($out, $maxPixels);
        } catch (\Throwable $e) {
            throw new \RuntimeException('抠图引擎产物不是合法图片：' . $e->getMessage(), 0, $e);
        }
        return $out;
    }

    /**
     * 按点号路径从响应数组里取值（`data.image` / `result.0.url`）
     *
     * 取不到返回 null，由调用方决定报错文案 —— 本方法不抛，便于把"缺哪个键"写进错误信息。
     */
    public static function pick(array $data, string $path)
    {
        if ($path === '') {
            return null;
        }
        $cur = $data;
        foreach (explode('.', $path) as $seg) {
            if (is_array($cur) && array_key_exists($seg, $cur)) {
                $cur = $cur[$seg];
            } elseif (is_array($cur) && ctype_digit($seg) && array_key_exists((int) $seg, $cur)) {
                $cur = $cur[(int) $seg];
            } else {
                return null;
            }
        }
        return $cur;
    }

    /**
     * 拉取远端图片（`response_mode=url` 与合成器的 `src=http(s)://…` 共用）
     *
     * 与"调用业务端点"分开：这里只做一次 GET，但仍守住三条底线 ——
     * 协议白名单、**TLS 校验默认开**（`my.http_curl_verify_ssl`，qipeima 是写死 `verify=>false`）、
     * 大小上限（防被塞一个几百 MB 的响应）。
     *
     * @throws \RuntimeException 协议非法 / 网络失败 / HTTP 非 200 / 超限
     */
    public static function fetch(string $url): string
    {
        return self::fetchUrl($url);
    }

    private static function fetchUrl(string $url): string
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new \RuntimeException('图片 URL 协议不被允许（只接受 http/https）：' . $url);
        }
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('缺少 curl 扩展，无法拉取远端图片');
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_FOLLOWLOCATION => false,   // 不跟随跳转：避免落到另一个域名
            CURLOPT_USERAGENT      => 'gtsys-image/1.0',
        ]);
        if (!(bool) (config('my.http_curl_verify_ssl') ?? true)) {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
        }
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        if ($body === false || $err !== '') {
            throw new \RuntimeException('拉取图片失败：' . $err);
        }
        if ($code !== 200) {
            throw new \RuntimeException('拉取图片失败：HTTP ' . $code);
        }
        if (strlen((string) $body) > 20 * 1024 * 1024) {
            throw new \RuntimeException('拉取到的图片超过 20MB，已拒绝');
        }
        return (string) $body;
    }
}
