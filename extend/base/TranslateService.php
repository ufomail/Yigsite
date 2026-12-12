<?php
namespace base;

use think\facade\Cache;
use think\facade\Config;

/**
 * 自动翻译引擎（有道智云 v2 批量接口；2026-09-14 移植自 qipeima 的 HtmlBatchTranslator）
 *
 * 用途：为 gtsys 的**多语言维护**提供"自动翻译"能力 —— 界面词条（cd_ui_lang）、
 * 字段值翻译（cd_language_value）以及 CLI 批处理都经本引擎取译文。
 *
 * 交付边界（知识库 §19）：本类位于 extend/base/（交付物），**禁止**引用 app\sys\* 或 app\{业务应用}\*。
 *
 * 与 qipeima 原实现的差异（均为**修正**，不是行为倒退）：
 *   1. **超时单位**：原实现 `CURLOPT_TIMEOUT = 2000` 实际是 2000 **秒**（≈33 分钟），此处按秒配置（默认 15s）；
 *   2. **失败不再静默**：原实现失败 `return 101` 且调用方普遍不判断（把 '101' 当译文返回），
 *      此处统一抛 `\RuntimeException`（错误码翻译成中文说明），由调用方决定回执/回退；
 *   3. **缓存有 TTL 且只缓存成功**：原实现用永久缓存（Redis expire=0），错误/过期译文永久留存；
 *      此处默认 30 天 TTL、`$refresh` 可强制重译、失败绝不入缓存；
 *   4. **语言映射显式化**：原实现只有两处硬编码 if；此处内置 gtsys `language_ab`（zh-cn/en-us/ja-jp…）
 *      → 有道语言码（zh-CHS/en/ja…）的映射表；
 *   5. **SSL 校验默认开启**（可按配置关闭，便于内网自签桩服务）；
 *   6. **按 query 回填**：原实现按返回数组下标回填（假设顺序一致），此处按 `query` 文本匹配，
 *      并对未知 query 明确报错；
 *   7. 去重与分块：同一原文只翻一次；按字符数（默认 5000）分块，保留原键。
 *
 * 配置（config/my.php）：
 *   'youdao_appid'      => '...',   // 有道智云应用 ID（必填，空则 isEnabled() 为 false）
 *   'youdao_appkey'     => '...',   // 有道智云应用密钥（必填）
 *   'youdao_vocab_id'   => '',      // 可选：自定义词表（术语表）ID，留空则不传（账号私有资产，勿照抄他人值）
 *
 * 传输与超时（2026-10-10 P4「旁路收敛」后**不再由本类的配置控制**）：
 *   请求统一走**对接中心**端点 `youdao_translate_v2`（见 `self::API_CODE`）——
 *   基址 / 连接超时 / 读超时 / TLS 校验都在「外部连接 youdao_translate」上，每次调用自动落
 *   `cd_interop_log`（URL 已脱敏）。原先的 `youdao_api_url`（打桩用）、`youdao_timeout`、
 *   `youdao_ssl_verify` 三个键**随之作废**：打桩改连接 base_url 即可。
 *   ⚠️ 签名与密钥**仍在**本服务内完成（有道的批量口径 `q` 重复 + `implode` 后 truncate，与既有
 *      单条签名器 `YoudaoSigner` 不同）；「签名器支持批量 + 密钥入对接凭据」列为下一批。
 */
class TranslateService
{
    /** 单次请求字符上限（有道 v2 批量建议 ≤ 5000） */
    public const CHUNK_CHARS = 5000;

    /** 成功译文的缓存 TTL（秒）：30 天 */
    public const CACHE_TTL = 2592000;

    /** 缓存键前缀 */
    private const CACHE_PREFIX = 'gtsys_translate_';

    /** 对接中心端点 code（2026-10-10 P4「旁路收敛」：接口地址不再写死在本类，改由「外部连接」配置） */
    public const API_CODE = 'youdao_translate_v2';

    /** gtsys 语言标识（cd_language.language_ab）→ 有道语言码
     *
     * 依据：有道支持语言码见官方文档（zh-CHS/zh-CHT/en/ja/ko/fr/de/es/ru/pt/it/ar/th/vi/id/nl/ms/tr/pl/hi…）。
     * 未列入的语言：`providerLang()` 会用 `language_code`（如 ja-JP → ja）兜底；
     * 仍无法解析时返回 null（调用方跳过该语言并给出可见提示）。
     */
    private const YOUDAO_LANGS = [
        'zh-cn' => 'zh-CHS',
        'zh-tw' => 'zh-CHT',
        'en-us' => 'en',
        'en-gb' => 'en',
        'ja-jp' => 'ja',
        'ko-kr' => 'ko',
        'fr-fr' => 'fr',
        'de-de' => 'de',
        'es-es' => 'es',
        'ru-ru' => 'ru',
        'pt-pt' => 'pt',
        'it-it' => 'it',
        'ar-sa' => 'ar',
        'th-th' => 'th',
        'vi-vn' => 'vi',
        'id-id' => 'id',
        'nl-nl' => 'nl',
        'ms-my' => 'ms',
        'tr-tr' => 'tr',
        'pl-pl' => 'pl',
        'hi-in' => 'hi',
    ];

    // ============================================================
    // 配置与可用性
    // ============================================================

    /**
     * 读翻译配置（config/my.php 顶部键；缺省回落到默认值）
     *
     * 2026-10-12 起这里只剩**非密钥**配置（如 `youdao_vocab_id` 术语表）：签名密钥已迁入对接凭据
     * （`cd_interop_credential`），见 `isEnabled()` 与签名器 `base\http\signer\YoudaoSigner`。
     *
     * @param string $key     配置键名（如 youdao_vocab_id）
     * @param mixed  $default 缺省值
     * @return mixed
     */
    public static function config(string $key, $default = null)
    {
        $v = Config::get('my.' . $key, null);
        return ($v === null || $v === '') ? $default : $v;
    }

    /** 有道凭据 code（对接中心 → 对接凭据） */
    private const CRED_CODE = 'youdao_key';

    /**
     * 引擎是否可用（**对接凭据** `youdao_key` 已配且可解密）
     *
     * 2026-10-12 改口径：此前看 `config/my.php` 的 `youdao_appid`/`youdao_appkey`，现在密钥在
     * 「对接中心 → 对接凭据」里（AES-256-GCM 加密），判定当然也要跟着看凭据 ——
     * 否则会出现"凭据配好了、config 删了，后台却显示未配置"的假故障。
     */
    public static function isEnabled(): bool
    {
        return self::credKeys() !== null;
    }

    /** 不可用原因（供后台按钮提示与 CLI 输出） */
    public static function disabledReason(): string
    {
        if (self::isEnabled()) {
            return '';
        }

        return '未配置有道智云凭据：请在「对接中心 → 对接凭据」配置 ' . self::CRED_CODE
            . '（app_id / app_key），并让端点 ' . self::API_CODE . ' 绑定认证 youdao_cred_holder';
    }

    /**
     * 读凭据里的签名密钥（不可用返回 null；**不抛**，供可用性判定使用）
     *
     * @return array{0:string,1:string}|null [app_id, app_key]
     */
    private static function credKeys(): ?array
    {
        try {
            $v = \base\interop\Vault\Vault::resolve(self::CRED_CODE);
        } catch (\Throwable $e) {
            return null;   // 凭据不存在/停用/解不开 → 视为未配置（不把异常抛给"可用性判定"）
        }
        $id  = trim((string) ($v['app_id'] ?? ''));
        $key = trim((string) ($v['app_key'] ?? ''));

        return ($id !== '' && $key !== '') ? [$id, $key] : null;
    }

    // ============================================================
    // 语言映射
    // ============================================================

    /**
     * gtsys 语言标识 → 有道语言码
     *
     * @param string      $ab          语言标识（如 ja-jp）
     * @param string|null $languageCode 可选：cd_language.language_code（如 ja-JP），映射表未覆盖时兜底
     * @return string|null 有道语言码；无法解析返回 null
     */
    public static function providerLang(string $ab, ?string $languageCode = null): ?string
    {
        $ab = strtolower(trim($ab));
        if ($ab === '') {
            return null;
        }
        if (isset(self::YOUDAO_LANGS[$ab])) {
            return self::YOUDAO_LANGS[$ab];
        }

        // 兜底一：中文变体（zh / zh-Hans → zh-CHS；zh-Hant → zh-CHT）
        $norm = str_replace('_', '-', $ab);
        if ($norm === 'zh' || str_starts_with($norm, 'zh-hans')) {
            return 'zh-CHS';
        }
        if (str_starts_with($norm, 'zh-hant')) {
            return 'zh-CHT';
        }

        // 兜底二：取两字母主语言码（language_code 优先，如 ja-JP → ja）
        foreach ([$languageCode, $norm] as $candidate) {
            $candidate = strtolower(trim((string) $candidate));
            if ($candidate !== '' && preg_match('/^([a-z]{2})(?:-|$)/', $candidate, $m)) {
                return $m[1];
            }
        }

        return null;
    }

    /** 内置映射表覆盖的语言标识（供 UI 提示"哪些语言可自动翻译"） */
    public static function supportedLangs(): array
    {
        return array_keys(self::YOUDAO_LANGS);
    }

    // ============================================================
    // 翻译主入口
    // ============================================================

    /**
     * 批量翻译（去重 + 分块 + 缓存 + 失败抛错）
     *
     * @param string[]    $texts   原文数组（键任意；空串/纯空白跳过并原样返回）
     * @param string      $from    gtsys 源语言标识（通常为基准语言 zh-cn）
     * @param string      $to      gtsys 目标语言标识
     * @param bool        $refresh true=忽略缓存强制重译（仍会写缓存）
     * @param string|null $toCode  可选：目标语言 language_code（映射兜底用）
     * @param array|null  $unmatched 出参：**未取得译文**的原文清单（接口未回传该条时不再静默，
     *                              调用方据此提示"共 N 条未翻译"，便于人工补译）
     * @return array<string,string> 原文 => 译文（含跳过的空串；未译的保持原文）
     * @throws \RuntimeException 未配置 / 语言不支持 / 接口报错 / 网络失败
     */
    public static function translate(array $texts, string $from, string $to, bool $refresh = false, ?string $toCode = null, ?array &$unmatched = null): array
    {
        $unmatched = [];
        $reason = self::disabledReason();
        if ($reason !== '') {
            throw new \RuntimeException($reason);
        }

        // 归一：去空白、去重、过滤空串
        $out  = [];
        $need = [];
        foreach ($texts as $t) {
            $text = (string) $t;
            if (trim($text) === '') {
                $out[$text] = $text;   // 空串原样返回（不送接口）
                continue;
            }
            if (isset($out[$text])) {
                continue;
            }
            $out[$text] = $text;       // 先占位（未翻译时保持原文）
            $need[$text] = $text;
        }
        if (!$need) {
            return $out;
        }

        $fromCode = self::providerLang($from);
        $toCode   = self::providerLang($to, $toCode);
        if ($fromCode === null) {
            throw new \RuntimeException("源语言不支持自动翻译：{$from}（有道语言码映射缺失）");
        }
        if ($toCode === null) {
            throw new \RuntimeException("目标语言不支持自动翻译：{$to}（有道语言码映射缺失）");
        }
        if ($fromCode === $toCode) {
            return $out;   // 同语言：原文即译文
        }

        // 缓存命中（只缓存成功译文）
        $miss = [];
        $done = [];   // 已取得译文的原文（缓存命中或接口回传）
        foreach ($need as $text) {
            if (!$refresh) {
                $hit = self::cacheGet($from, $to, $text);
                if ($hit !== null) {
                    $out[$text] = $hit;
                    $done[$text] = true;
                    continue;
                }
            }
            $miss[$text] = $text;
        }

        // 分块请求
        foreach (self::chunks($miss) as $chunk) {
            $result = self::requestChunk($chunk, $fromCode, $toCode);
            foreach ($result as $query => $translation) {
                $out[$query] = $translation;
                $done[$query] = true;
                self::cacheSet($from, $to, $query, $translation);
            }
        }

        // 未取得译文的原文（接口可能因超长/不支持而漏回）—— 不静默，交给调用方提示
        $unmatched = array_values(array_diff(array_keys($need), array_keys($done)));

        return $out;
    }

    /**
     * 单条翻译（便捷方法；空串返回原值）
     *
     * @return string 译文（失败抛异常）
     */
    public static function one(string $text, string $from, string $to, bool $refresh = false): string
    {
        $r = self::translate([$text], $from, $to, $refresh);
        return (string) ($r[$text] ?? $text);
    }

    /**
     * 清翻译缓存
     *
     * 说明：gtsys 默认 file 缓存驱动**不支持按标签批量删除**，故按"已知原文"逐个清。
     * 传 $texts 时精确清理；不传则只清语言对缓存目录标记（由 `forgetAll` 说明）。
     *
     * @param string   $from  源语言
     * @param string   $to    目标语言
     * @param string[] $texts 需要清缓存的原文（通常为"要重译的那些"）
     * @return int 清理条数
     */
    public static function forget(string $from, string $to, array $texts = []): int
    {
        $n = 0;
        foreach ($texts as $t) {
            $text = (string) $t;
            if (trim($text) === '') {
                continue;
            }
            try {
                if (Cache::delete(self::cacheKey($from, $to, $text))) {
                    $n++;
                }
            } catch (\Throwable $e) {
                // 缓存不可用：忽略（最迟 TTL 到期）
            }
        }
        return $n;
    }

    // ============================================================
    // 内部实现
    // ============================================================

    /**
     * 单块请求（返回 query => translation）
     *
     * 2026-10-12 完整配置化：本方法不再持有密钥、不再拼请求体、不再自算签名 —— 三件事都交给对接中心
     * （连接 `youdao_translate` + 端点 `youdao_translate_v2`，绑 `youdao` 签名器与 `youdao_cred_holder`
     * 凭据）。这里只负责"给 q 数组 + 语言对"和"解析译文"。
     *
     * @param array<string,string> $chunk 原文集合（键=值=原文）
     * @throws \RuntimeException 接口报错 / 网络失败 / 返回体不完整
     */
    protected static function requestChunk(array $chunk, string $fromCode, string $toCode): array
    {
        $params = [
            'q'    => array_values($chunk),
            'from' => $fromCode,
            'to'   => $toCode,
        ];
        $vocabId = trim((string) self::config('youdao_vocab_id', ''));
        if ($vocabId !== '') {
            $params['vocabId'] = $vocabId;
        }

        $json = self::callEndpoint($params);

        if (!isset($json['errorCode']) || (string) $json['errorCode'] !== '0') {
            $code = (string) ($json['errorCode'] ?? 'unknown');
            throw new \RuntimeException('翻译接口报错：' . self::errorText($code));
        }

        $out = [];
        foreach (($json['translateResults'] ?? []) as $item) {
            $q = (string) ($item['query'] ?? '');
            $t = (string) ($item['translation'] ?? '');
            if ($q === '') {
                continue;
            }
            // 空译文不覆盖原文（避免把词条清空）
            if ($t === '') {
                continue;
            }
            $out[$q] = $t;
        }
        if (!$out) {
            throw new \RuntimeException('翻译接口未返回任何译文（可能源文本为纯符号或语言对不匹配）');
        }
        return $out;
    }

    /**
     * 调对接中心端点，失败重试 1 次（保留旧 curl 实现的"失败重试一次"口径）
     *
     * 为什么重试放在这里而不是端点列：`cd_interop_api.retry` **只对 GET/HEAD 等幂等方法生效**，
     * 而翻译是 POST ⇒ 重试必须由调用方做，否则行为不对等。
     *
     * @param array<string,mixed> $params 业务参数（q 数组 / from / to / vocabId）
     * @return array 解码后的响应体
     * @throws \RuntimeException 两次都失败（含非 2xx、响应非 JSON、端点/凭据配置缺失）
     */
    private static function callEndpoint(array $params): array
    {
        $lastErr = '';
        for ($i = 0; $i < 2; $i++) {
            try {
                $data = \base\interop\Interop::api(self::API_CODE)->call($params);
                if (is_array($data)) {
                    return $data;
                }
                $lastErr = '响应不是数组';
            } catch (\Throwable $e) {
                $lastErr = $e->getMessage();
            }
            if ($i === 0) {
                usleep(300000);   // 重试前短暂等待（0.3s）
            }
        }

        throw new \RuntimeException('翻译接口请求失败：' . $lastErr);
    }

    /**
     * 按字符数分块（保留原键；单条超上限时**报错**而非静默截断）
     *
     * @param array<string,string> $texts
     * @return array<int,array<string,string>>
     * @throws \RuntimeException 单条超长
     */
    protected static function chunks(array $texts): array
    {
        $limit  = (int) self::config('youdao_chunk_chars', self::CHUNK_CHARS);
        $limit  = $limit > 0 ? $limit : self::CHUNK_CHARS;
        $chunks = [];
        $cur    = [];
        $chars  = 0;

        foreach ($texts as $key => $text) {
            $n = mb_strlen($text, 'UTF-8');
            if ($n > $limit) {
                throw new \RuntimeException(
                    '待翻译文本超过单条上限（' . $n . ' > ' . $limit . ' 字符）：'
                    . mb_substr($text, 0, 30) . '…'
                );
            }
            if ($chars + $n > $limit && $cur) {
                $chunks[] = $cur;
                $cur   = [];
                $chars = 0;
            }
            $cur[$key] = $text;
            $chars += $n;
        }
        if ($cur) {
            $chunks[] = $cur;
        }
        return $chunks;
    }

    // 2026-10-12：原先的 `httpPost(string $body)`（raw 直发请求体）已由上方 `callEndpoint()` 取代 ——
    // 请求体与 v3 签名现在都由对接中心的 `youdao` 签名器生成，本服务不再触碰任何 HTTP 细节；
    // 同理 `sign()` / `buildForm()` / `truncate()`（自签三件套）已删除，签名口径的唯一实现在
    // `base\http\signer\YoudaoSigner`（由 `YoudaoSignerTest` 覆盖）。

    /** 错误码 → 中文说明（含常见排查建议） */
    protected static function errorText(string $code): string
    {
        $map = [
            '101' => '缺少必填参数',
            '102' => '不支持的语言类型（检查语言码映射）',
            '103' => '翻译文本过长',
            '108' => 'appKey 无效',
            '110' => '无相关服务的有效实例（应用未开通文本翻译服务）',
            '111' => '开发者账号无效',
            '112' => '请求服务无效',
            '113' => 'q 不能为空',
            '202' => '签名检验失败（检查 appKey/appkey 是否匹配）',
            '203' => '访问 IP 不在可访问白名单',
            '401' => '账号已欠费/停用（请到有道智云控制台充值或更换密钥）',
            '411' => '访问频率受限',
        ];
        return ($map[$code] ?? ('未知错误')) . "（errorCode={$code}）";
    }

    /** 缓存键：语言对 + 原文（md5） */
    protected static function cacheKey(string $from, string $to, string $text): string
    {
        return self::CACHE_PREFIX . strtolower($from) . '_' . strtolower($to) . '_' . md5($text);
    }

    /** 读缓存（异常/未命中返回 null） */
    protected static function cacheGet(string $from, string $to, string $text): ?string
    {
        try {
            $v = Cache::get(self::cacheKey($from, $to, $text));
            return is_string($v) && $v !== '' ? $v : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** 写缓存（失败静默：翻译结果已拿到，不该因缓存失败而报错） */
    protected static function cacheSet(string $from, string $to, string $text, string $translation): void
    {
        try {
            $ttl = (int) self::config('youdao_cache_ttl', self::CACHE_TTL);
            Cache::set(self::cacheKey($from, $to, $text), $translation, $ttl > 0 ? $ttl : self::CACHE_TTL);
        } catch (\Throwable $e) {
            // 忽略
        }
    }

    // 2026-10-12：原先的 `salt()`（微秒 + 随机数，供自签使用）随"自签三件套"一并删除 ——
    // salt 现在由签名器 `base\http\signer\YoudaoSigner` 用 `random_int(10000, 99999)` 现取（与有道示例一致）。
}
