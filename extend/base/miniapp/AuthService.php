<?php

namespace base\miniapp;

use base\Wx as WxSdk;

/**
 * 小程序认证协议能力（2026-10-23）
 *
 * 只负责“微信协议 → 原始结果/令牌生命周期”，不查用户表、不建号、不返回 JSON：
 *   · code2Session：wx.login code 换 openid/unionid；
 *   · phoneNumber：手机号授权 code 换手机号；
 *   · issueToken / logout：委托 TokenService。
 *
 * 用户定位、自动注册、手机号落库属于 app 业务，放在 app/{app}/service/WxAuthService。
 *
 * @author guangtui
 */
class AuthService
{
    /** 小程序 code 换 session（openid/unionid/session_key） */
    public function code2Session(string $code): array
    {
        $code = trim($code);
        if ($code === '') {
            throw new \RuntimeException('code不能为空');
        }
        return WxSdk::code2Session($code);
    }

    /** 手机号授权 code 换手机号 */
    public function phoneNumber(string $code): array
    {
        $code = trim($code);
        if ($code === '') {
            throw new \RuntimeException('手机号授权 code 不能为空');
        }
        return WxSdk::getPhoneNumber($code);
    }

    /** 签发用户 token */
    public function issueToken(string $uid): string
    {
        return TokenService::issue($uid);
    }

    /** 注销 token（幂等：非法 token 由上层转结构化错误） */
    public function logout(string $token): void
    {
        TokenService::revoke($token);
    }
}
