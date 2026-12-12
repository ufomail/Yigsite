<?php
namespace base\image;

/**
 * Multipart 抠图引擎（**multipart 进 / 二进制出**）
 *
 * ## 为什么单独一个驱动，而不是扩 `HttpEngine`
 * 服务商形态是两类，不是一类：
 *   · `http`      —— JSON(base64) 进、JSON 出（走对接中心 `Interop::api()->call()` 的接口治理全链）；
 *   · `multipart` —— `multipart/form-data` 进、**二进制 PNG 流**出（本类）。
 * qipeima 用的那家（`picupapi.tukeli.net`，见其 `ImageService.php:1832-1875`）属于后者：
 * `multipart` 字段 `file`（+ 可选 `crop`），鉴权头 `APIKEY`，响应体直接就是 PNG 字节。
 * 两者共用一个类只会让分支互相污染，故拆开；**公共部分**（入参校验 / 本地预缩放 / 产物魔数校验 /
 * 失败文案）口径保持一致。
 *
 * ## 相对 qipeima 的四处修正（每一处都有据可查）
 *   ① 源图**直接发字节**，不再"把 OSS 外链交给服务商自己下载"（它是 `fopen($url.'?x-oss-process=…','r')`，
 *      既要求源图公网可读、又绑死阿里云 OSS、还依赖 `allow_url_fopen`）；
 *   ② 前置缩放走**本地** `Gd::fit()`（保透明通道），不再用 OSS 的 `format,jpg`（有损 + 丢 alpha）；
 *   ③ 产物**魔数校验**：服务商在 HTTP 200 里塞一段 JSON 错误体是常态，
 *      qipeima 的 `if ($picstr === 0)`（拿到的是 Guzzle Stream 对象，恒不为真）会把错误体当图片存库；
 *   ④ 密钥走**凭据库**（`cd_interop_credential` 的 APIKEY，认证方式注入），不进源码 ——
 *      qipeima 是把 APIKEY 明文写在配置数组里。
 *
 * ## 传输可注入
 * 单测既可注入替身（不打网），也可配合 `docs/test/image/stub-matting-service.php`
 * 的 multipart 路由走**真 HTTP**（后者验证的是含对接中心内核在内的整条链）。
 */
final class MultipartEngine implements Engine, CallLogAware
{
    /** @var callable 传输层：`fn(int|string $apiCode, ?string $rawBody, array $extraHeaders): string` */
    private $transport;

    private array $cfg;

    /**
     * @param array         $cfg       引擎配置（见 `config/image.php` 的 `engines.*`）
     * @param callable|null $transport 传输替身（单测注入；缺省走 {@see \base\interop\Interop::api()->raw()}）
     */
    public function __construct(array $cfg, ?callable $transport = null)
    {
        $this->cfg = $cfg;
        // 2026-10-09（旧「API接口管理」下线）：旧引擎 `callRaw()` 回落分支已删除，
        // 一律走对接中心内核的 `ApiClient::raw()`。
        $this->transport = $transport ?? static function (int|string $id, ?string $body, array $headers) use ($cfg): string {
            return self::sendRaw((string) $id, (string) $body, $headers);
        };
    }

    /**
     * 发原始字节体（阶段 1b，2026-10-08，HTTP 端口下线：由旧引擎 `callRaw()` 换到对接中心内核）
     *
     * 按**接口标识**取定义 → 用 `HttpDriver` 发自定义 PSR-7 请求（原始 body + 自定义头）。
     * 与旧 `callRaw` **同口径：不做签名与映射**（那是 `call()` 的事）。
     * 走 Driver 而非自己 curl：限速 / 并发闸门 / 代理 / TLS 校验 / 超时仍由那一层统一治理。
     */
    private static function sendRaw(string $apiCode, string $body, array $headers): string
    {
        // 走内核 `ApiClient::raw()` —— **不能绕过它**：认证注入、请求映射、签名、限速、并发闸门、
        // 重试与流水全都在那一层。2026-10-08 实测踩过：直连 HttpDriver 时**认证没被注入**，
        // 真机报 `{"code":5002,"msg":"非法的api key"}`（同一把 key 走旧引擎却成功，对比确认）。
        //
        // 前提：该接口的 `body_type` 须为 `raw` —— 内核在 raw 分支**不覆盖 Content-Type**，
        // 由这里传的 `Content-Type: multipart/form-data; boundary=…` 原样生效。
        // `$headers` 本就是字符串数组形态（如 `['Content-Type: multipart/…']`），与内核口径一致。
        return \base\interop\Interop::api($apiCode)->raw([], $body, $headers);
    }

    public function fingerprint(): string
    {
        $cfg = $this->cfg;
        ksort($cfg);
        return 'multipart:' . (string) ($this->cfg['api_code'] ?? '') . ':' . md5(json_encode($cfg, JSON_UNESCAPED_UNICODE));
    }

    /**
     * 最近一次出站调用流水 id（供上层把产物与花掉的那次调用对账）
     *
     * 阶段 1b：由旧引擎的 `lastCallLogId()` 换成**对接中心流水**（`cd_interop_log`）——
     * 取最新一条 `stage=api` 的记录 id。取不到返回空串（调用方按"无流水"处理）。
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

        // ① 入参校验（不是真图片立刻拒绝，别把垃圾送给付费接口）
        $maxPixels = max(0, (int) ($opt['max_pixels'] ?? $this->cfg['max_pixels'] ?? 0));
        $maxEdge   = max(0, (int) ($opt['max_edge'] ?? $this->cfg['max_edge'] ?? 0));
        $maxBytes  = max(0, (int) ($opt['max_bytes'] ?? $this->cfg['max_bytes'] ?? 0));
        Gd::info($bytes, $maxPixels);

        // ② 本地预处理：等比缩到最长边以内（**保透明通道**），必要时再压到字节上限内
        $payload = Gd::fit($bytes, $maxEdge, $maxPixels);
        if ($maxBytes > 0 && strlen($payload) > $maxBytes) {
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

        // ③ 组 multipart 请求体（Content-Type 自带 boundary，由本类负责）
        $fileField = trim((string) ($this->cfg['file_field'] ?? 'file')) ?: 'file';
        $fields = [
            $fileField => [
                'value'    => $payload,
                'filename' => self::safeFilename((string) ($this->cfg['file_name'] ?? 'image.png')),
                'type'     => 'image/png',
            ],
        ];
        foreach ((array) ($this->cfg['extra_fields'] ?? []) as $k => $v) {
            if (is_string($k) && $k !== '' && !is_array($v)) {
                $fields[$k] = ['value' => is_bool($v) ? ($v ? '1' : '0') : (string) $v, 'filename' => null, 'type' => null];
            }
        }
        $boundary = '----gtsysImage' . bin2hex(random_bytes(8));
        $body     = self::buildMultipart($fields, $boundary);

        // ④ 传输（接口/headers/超时/流水由对接中心内核的 `ApiClient::raw()` 负责；**不做签名与映射**）
        $raw = ($this->transport)($endpoint, $body, ['Content-Type: multipart/form-data; boundary=' . $boundary]);
        if (!is_string($raw)) {
            throw new \RuntimeException('抠图引擎返回结构非法（期望原始字符串，得到 ' . get_debug_type($raw) . '）');
        }

        // ⑤ 取产物：三形态
        //    binary（默认，qipeima 那家）—— 响应体**本身就是图片字节**
        //    base64 / url            —— 响应体是 JSON（部分服务商即使收 multipart 也回 JSON）
        $mode = strtolower(trim((string) ($this->cfg['response_mode'] ?? 'binary')));
        if ($mode === 'binary' || $mode === '') {
            $out = $raw;
        } else {
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                throw new \RuntimeException('抠图引擎响应不是合法 JSON（response_mode=' . $mode . '）：'
                    . self::snippet($raw));
            }
            $key = trim((string) ($this->cfg['response_key'] ?? 'data.image'));
            $val = HttpEngine::pick($decoded, $key);
            if (!is_string($val) || trim($val) === '') {
                throw new \RuntimeException("抠图引擎响应里取不到图片（response_key={$key}）："
                    . self::snippet($raw));
            }
            if ($mode === 'url') {
                $out = HttpEngine::fetch(trim($val));
            } else {
                $b64 = str_contains($val, ',') && str_starts_with($val, 'data:')
                    ? substr($val, strpos($val, ',') + 1)
                    : $val;
                $out = base64_decode(preg_replace('/\s+/', '', $b64) ?? '', true) ?: '';
                if ($out === '') {
                    throw new \RuntimeException('抠图引擎返回的 base64 解码失败（内容不是合法 base64）');
                }
            }
        }

        // ⑥ 产物必须真是图片 —— HTTP 200 + JSON 错误体是这类服务的常态，
        //    这一步就是拦它的（qipeima 在这里把错误体当图片存库**并照扣费**）
        try {
            Gd::info($out, $maxPixels);
        } catch (\Throwable $e) {
            throw new \RuntimeException(
                '抠图引擎产物不是合法图片：' . $e->getMessage() . '；响应开头：' . self::snippet($out),
                0,
                $e
            );
        }
        return $out;
    }

    /**
     * 拼 `multipart/form-data` 请求体
     *
     * 为什么不交给 curl 的数组形式：本引擎走内核 `ApiClient::raw()`（原始字节体），
     * 由调用方自备 `Content-Type`（含 boundary）—— 这是"复用接口治理但不碰 `call()`"的代价，
     * 换来的是凭据库、超时、SSL 开关、调用流水全部继承。
     *
     * @param array<string,array{value:string,filename:?string,type:?string}> $fields
     */
    public static function buildMultipart(array $fields, string $boundary): string
    {
        $eol  = "\r\n";
        $body = '';
        foreach ($fields as $name => $f) {
            $body .= '--' . $boundary . $eol;
            if (($f['filename'] ?? null) !== null) {
                $body .= 'Content-Disposition: form-data; name="' . $name
                    . '"; filename="' . $f['filename'] . '"' . $eol;
                $body .= 'Content-Type: ' . (($f['type'] ?? '') !== '' ? $f['type'] : 'application/octet-stream') . $eol . $eol;
                $body .= $f['value'] . $eol;
            } else {
                $body .= 'Content-Disposition: form-data; name="' . $name . '"' . $eol . $eol;
                $body .= $f['value'] . $eol;
            }
        }
        return $body . '--' . $boundary . '--' . $eol;
    }

    /** 文件名白名单：`"` 与换行会破坏 multipart 头（注入面），一律削平 */
    public static function safeFilename(string $name): string
    {
        $name = preg_replace('/[^0-9A-Za-z._-]+/', '_', trim($name)) ?: 'image.png';
        return $name;
    }

    /** 响应开头片段（诊断用；错误体往往是 JSON 文案，直接进异常信息比只报"不是图片"有用得多） */
    private static function snippet(string $raw): string
    {
        $s = trim(preg_replace('/\s+/', ' ', mb_substr($raw, 0, 200)) ?? '');
        return $s === '' ? '(空)' : $s;
    }
}
