<?php

namespace base\approval;

/**
 * 审批快照「免登录临时链接」签发与校验
 *
 * 背景（为什么必须自建，而不是跳外部 OA 的详情链接）：
 *   钉钉与企微官方**都没有**"不登录即可查看审批内容"的链接 —— 钉钉实例详情里的
 *   `tasks[].pcUrl/mobileUrl` 官方无格式样例（社区反馈"不能直接使用"），企微官方技术支持
 *   多次明确答复"没有相关接口获取审批详情链接"、且明确禁止 iframe 内嵌。
 *   因此"临时会话链接"只能由本系统自建：把审批内容同步到本地快照表，再签发一条
 *   带**时效**与**签名**的只读链接，任何人拿到链接即可查看，不依赖钉钉/企微登录态。
 *
 * 安全设计（三条）：
 *   1. 签名用 HMAC-SHA256，密钥来自连接的 `sign_key`（每连接独立，可轮换）；
 *   2. 链接自带绝对过期时间（`exp`，Unix 秒），过期即废，与快照行的 `link_expire` 双保险；
 *   3. 定长比较用 `hash_equals`，避免签名比较的时序侧信道。
 *
 * 令牌形态：`{base64url(id|exp|sig)}` —— 单段 URL 安全字符，可直接拼进 query。
 *
 * 交付红线：本类在 extend/base/（交付物），**不得**引用 app\sys\* / app\* 业务应用（R5）。
 */
class SnapshotSigner
{
    /** 链接默认有效期（秒）：7 天。调用方可用 $ttl 覆盖 */
    public const DEFAULT_TTL = 604800;

    /** 签名算法标识（写进令牌前缀，便于将来平滑升级算法） */
    public const ALGO = 'sha256';

    /**
     * 生成一条快照令牌
     *
     * @param int    $snapshotId 快照主键（cd_approval_snapshot.id，ULID 字符串按 int 处理不了，故签名用字符串）
     * @param string $signKey    连接级签名密钥（空则用兜底密钥，仅开发/测试可用）
     * @param int    $ttl        有效期秒数（<=0 时取 DEFAULT_TTL）
     * @return array{token:string,expire_at:int} 令牌 + 过期时间戳（调用方需把 expire_at 落库）
     */
    public static function issue(string $snapshotId, string $signKey, int $ttl = 0): array
    {
        if ($ttl <= 0) {
            $ttl = self::DEFAULT_TTL;
        }
        $expireAt = time() + $ttl;
        $sig      = self::sign($snapshotId, $expireAt, $signKey);

        return [
            'token'     => self::b64urlEncode($snapshotId . '|' . $expireAt . '|' . $sig),
            'expire_at' => $expireAt,
        ];
    }

    /**
     * 校验令牌并返回快照主键
     *
     * fail-closed：格式错、签名不符、已过期 —— 一律返回 null（调用方统一回 404，不泄露原因）。
     *
     * @param string $token   待校验令牌
     * @param string $signKey 与签发时一致的密钥
     * @return string|null 合法则返回快照主键，否则 null
     */
    public static function verify(string $token, string $signKey): ?string
    {
        $raw = self::b64urlDecode($token);
        if ($raw === '') {
            return null;
        }
        $parts = explode('|', $raw);
        if (count($parts) !== 3) {
            return null;
        }
        [$snapshotId, $expStr, $sig] = $parts;

        // 过期判定：先判时效再判签名（省一次 HMAC；两者都失败时结论一致）
        if (!ctype_digit($expStr) || (int) $expStr < time()) {
            return null;
        }

        // 定长比较，防时序侧信道
        if (!hash_equals(self::sign($snapshotId, (int) $expStr, $signKey), $sig)) {
            return null;
        }

        return $snapshotId;
    }

    /**
     * 从令牌里读出过期时间（不校验合法性，仅供提示文案用）
     */
    public static function peekExpireAt(string $token): int
    {
        $parts = explode('|', self::b64urlDecode($token));
        return (count($parts) === 3 && ctype_digit($parts[1])) ? (int) $parts[1] : 0;
    }

    /**
     * 生成一把新的连接级签名密钥（32 位十六进制 = 16 字节随机量）
     */
    public static function randomKey(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * 计算签名：HMAC-SHA256(snapshotId|expireAt)，密钥为连接签名密钥
     */
    protected static function sign(string $snapshotId, int $expireAt, string $signKey): string
    {
        $key = $signKey !== '' ? $signKey : self::fallbackKey();
        return hash_hmac(self::ALGO, $snapshotId . '|' . $expireAt, $key);
    }

    /**
     * 兜底密钥：连接未配 sign_key 时使用（由 config('my.approval_sign_key') 或固定串派生）
     *
     * 设计取舍：**不静默用空串当密钥**（那等于没签名）；这里仍给一个确定值以保证链接可签发，
     * 同时在连接管理界面上把 sign_key 标为必填 —— 生产环境必须显式配置。
     */
    protected static function fallbackKey(): string
    {
        $cfg = function_exists('config') ? (string) config('my.approval_sign_key') : '';
        return $cfg !== '' ? $cfg : 'gtsys-approval-sign-fallback';
    }

    /** URL 安全 base64 编码（去掉 padding，+ / 换成 - _） */
    protected static function b64urlEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /** URL 安全 base64 解码；非法输入返回空串 */
    protected static function b64urlDecode(string $token): string
    {
        $token = strtr(trim($token), '-_', '+/');
        if ($token === '') {
            return '';
        }
        $pad  = strlen($token) % 4;
        $raw  = base64_decode($pad ? $token . str_repeat('=', 4 - $pad) : $token, true);
        return $raw === false ? '' : $raw;
    }
}
