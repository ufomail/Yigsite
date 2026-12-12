<?php
namespace base;

/**
 * 接口密钥加解密（2026-10-01，API 接口管理「接口密钥」改造第 1 批）
 *
 * 用途：把原先散落在 `config/my.php` 的 token / 密钥搬到 `cd_http_secret` 在线管理时，
 * **落库前加密、读取时解密**；列表/详情只展示 {@see hint()} 产出的提示串（后 4 位），不出现明文。
 *
 * ## 算法与格式
 *
 * **AES-256-GCM**（带认证：密文被篡改会在解密时报错，而不是静默还原出一段垃圾）。
 * 落库串 = `base64( iv(12B) . tag(16B) . ciphertext )`，前缀 `gcm1:` 作为**版本标记** ——
 * 将来换算法时可以按前缀分流解密旧值，不必一次性刷库。
 *
 * ## 主密钥来源（按序取，都有则前者优先）
 *
 *   1. `config('my.secret_box_key')` —— 专用主密钥（推荐，可独立轮换）
 *   2. `config('my.password_secrect')` —— 复用既有的"密码加密秘钥"（零配置即可用）
 *
 * 两者都没有 → {@see isEnabled()} 为 false，写入侧 **fail-closed 抛异常**（不静默存明文）。
 *
 * ## 纪律（与 `SignerInterface` 同口径）
 *
 *   · 明文与派生密钥**不进日志**、不进异常消息；
 *   · 解密失败抛 `\RuntimeException`（消息只说"解密失败"，不回显任何密文片段）；
 *   · 本类在 `extend/base/`（交付物），**不引用 `app\sys\*` / 业务应用**（红线 R5）。
 */
class SecretBox
{
    /** 密文版本前缀（换算法时按它分流解密） */
    public const PREFIX = 'gcm1:';

    /** GCM 推荐的 IV 长度（字节）；tag 固定 16 字节 */
    private const IV_LEN  = 12;
    private const TAG_LEN = 16;

    /**
     * 主密钥（原始字符串，取自配置）
     *
     * @return string 空串 = 未配置
     */
    public static function masterKey(): string
    {
        $candidates = [
            (string) config('my.secret_box_key'),
            (string) config('my.password_secrect'),
        ];
        foreach ($candidates as $k) {
            $k = trim($k);
            if ($k !== '') {
                return $k;
            }
        }
        return '';
    }

    /** 是否可用（主密钥已配置且 openssl 支持 aes-256-gcm） */
    public static function isEnabled(): bool
    {
        if (self::masterKey() === '') {
            return false;
        }
        return in_array('aes-256-gcm', openssl_get_cipher_methods(), true);
    }

    /**
     * 加密
     *
     * @param string $plain 明文（密钥原文）
     * @return string 落库串（带版本前缀的 base64）
     * @throws \RuntimeException 主密钥未配置 / 加密失败
     */
    public static function encrypt(string $plain): string
    {
        if (!self::isEnabled()) {
            throw new \RuntimeException('密钥库未启用：请在 config/my.php 配置 secret_box_key（或已有的 password_secrect）');
        }
        $iv  = random_bytes(self::IV_LEN);
        $tag = '';
        $ct  = openssl_encrypt($plain, 'aes-256-gcm', self::derivedKey(), OPENSSL_RAW_DATA, $iv, $tag, '', self::TAG_LEN);
        if ($ct === false || strlen((string) $tag) !== self::TAG_LEN) {
            // 消息里不含明文与密钥
            throw new \RuntimeException('密钥加密失败（openssl aes-256-gcm）');
        }

        return self::PREFIX . base64_encode($iv . $tag . $ct);
    }

    /**
     * 解密
     *
     * @param string $payload 落库串
     * @return string 明文；payload 为空时返回空串（未设置）
     * @throws \RuntimeException 格式非法 / 主密钥缺失 / 认证失败（被篡改或密钥已换）
     */
    public static function decrypt(string $payload): string
    {
        $payload = trim($payload);
        if ($payload === '') {
            return '';
        }
        if (!str_starts_with($payload, self::PREFIX)) {
            throw new \RuntimeException('密钥密文格式非法（缺少版本前缀）');
        }
        if (!self::isEnabled()) {
            throw new \RuntimeException('密钥库未启用：无法解密（请配置 secret_box_key / password_secrect）');
        }
        $raw = base64_decode(substr($payload, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) <= self::IV_LEN + self::TAG_LEN) {
            throw new \RuntimeException('密钥密文格式非法（内容损坏）');
        }
        $iv  = substr($raw, 0, self::IV_LEN);
        $tag = substr($raw, self::IV_LEN, self::TAG_LEN);
        $ct  = substr($raw, self::IV_LEN + self::TAG_LEN);
        $plain = openssl_decrypt($ct, 'aes-256-gcm', self::derivedKey(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($plain === false) {
            // 不回显密文片段；常见原因：换了主密钥、或数据被改动
            throw new \RuntimeException('密钥解密失败（主密钥已变更或数据被篡改）');
        }

        return $plain;
    }

    /**
     * 展示用提示串（列表/详情唯一可见的形态）
     *
     * 规则：长度 ≥ 8 时显示 `****` + 后 4 位；更短的只显示 `****`（短密钥露出后 4 位等于泄露大半）。
     *
     * @param string $plain 明文
     * @return string 如 `****a1b2`
     */
    public static function hint(string $plain): string
    {
        $len = mb_strlen($plain);
        if ($len === 0) {
            return '';
        }
        if ($len < 8) {
            return '****';
        }
        return '****' . mb_substr($plain, -4);
    }

    /** 派生 32 字节密钥（SHA-256 定长化，避免主密钥长度不足 AES-256 要求） */
    private static function derivedKey(): string
    {
        return hash('sha256', self::masterKey(), true);
    }
}
