<?php

namespace base;

use think\facade\Cache;

/**
 * JWT 注销黑名单（2026-10-22 小程序/API 收口）
 *
 * 用户 JWT 是无状态令牌，"退出登录"不能只删客户端 storage；服务端必须留一个
 * 短时黑名单，否则 token 在过期前仍可用。这里只存 **sha256(token) → 1**，
 * TTL = 令牌剩余有效期（最多 jwt_expire），不落明文 token。
 *
 * 边界：
 *   · 依赖缓存（本仓默认 Redis）；缓存清空会丢黑名单，但 token 仍受 exp 约束；
 *   · 不做 refresh token（小程序静默 wx.login 重登即可）；
 *   · 管理员禁用用户由 JwtAuth 的用户状态校验兜底，不依赖本表。
 */
class JwtBlacklist
{
    private const PREFIX = 'jwt_black:';

    /** 注销令牌（ttl 秒，<=0 时按 1 秒处理，避免永不过期） */
    public static function revoke(string $token, int $ttl): void
    {
        $token = trim($token);
        if ($token === '') {
            return;
        }
        Cache::set(self::PREFIX . hash('sha256', $token), 1, max(1, $ttl));
    }

    /** 令牌是否已注销 */
    public static function isRevoked(string $token): bool
    {
        $token = trim($token);
        if ($token === '') {
            return false;
        }
        return (bool) Cache::get(self::PREFIX . hash('sha256', $token), false);
    }
}
