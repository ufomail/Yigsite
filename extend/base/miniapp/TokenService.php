<?php

namespace base\miniapp;

use base\JwtBlacklist;
use base\JwtToken as Jwt;

/**
 * 小程序/API 的 JWT 生命周期能力（2026-10-23）
 *
 * 只做三件事：签发、解析剩余有效期、注销（黑名单）。不碰 HTTP、不读 request，
 * 控制器/业务服务调用它，避免每个应用重复抄一遍 `Jwt::getInstance()->setIss(...)`。
 *
 * 配置沿用应用 config：jwt_iss / jwt_aud / jwt_secret / jwt_expire。
 *
 * @author guangtui
 */
class TokenService
{
    /** 签发用户 JWT（uid 为登录表主键，ULID/自增均按字符串原样写入 claim） */
    public static function issue(string $uid): string
    {
        $uid = trim($uid);
        if ($uid === '') {
            throw new \RuntimeException('签发 token 时 uid 不能为空');
        }
        $jwt = self::jwt();
        return $jwt->setUid($uid)->encode()->getToken();
    }

    /** 注销 token：TTL 取令牌剩余有效期；解析失败抛 RuntimeException（调用方转结构化错误） */
    public static function revoke(string $token, ?int $ttl = null): void
    {
        $token = trim($token);
        if ($token === '') {
            throw new \RuntimeException('token不能为空');
        }
        $ttl = $ttl ?? self::remainingTtl($token);
        JwtBlacklist::revoke($token, $ttl > 0 ? $ttl : 1);
    }

    /** 令牌剩余有效期（秒）；已过期/非法返回 0（注销时按 1 秒兜底写入） */
    public static function remainingTtl(string $token): int
    {
        $token = trim($token);
        if ($token === '') {
            return 0;
        }
        try {
            $payload = self::jwt($token)->decode();
        } catch (\Throwable $e) {
            return 0;
        }
        $exp = (int) ($payload->exp ?? 0);
        return $exp > time() ? $exp - time() : 0;
    }

    /** 构造带当前应用配置的 Jwt 实例（可带 token 供 decode） */
    private static function jwt(string $token = ''): Jwt
    {
        $jwt = Jwt::getInstance();
        $jwt->setIss(app_cfg(null, 'jwt_iss', config('my.jwt_iss')))
            ->setAud(app_cfg(null, 'jwt_aud', config('my.jwt_aud')))
            ->setSecrect(app_cfg(null, 'jwt_secret', config('my.jwt_secrect')))
            ->setExpTime((int) app_cfg(null, 'jwt_expire', config('my.jwt_expire_time')));
        if ($token !== '') {
            $jwt->setToken($token);
        }
        return $jwt;
    }
}
