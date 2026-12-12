<?php
namespace base\interop\Auth;

use base\interop\Exception\InteropException;

/**
 * 认证策略工厂（2026-10-08，Interop P1）—— 8 种 `kind` 的统一入口
 *
 * | kind | 实现 | 形态 |
 * |------|------|------|
 * | `none` | {@see InjectAuth} | 匿名（不注入） |
 * | `static_header` / `api_key` | {@see InjectAuth} | 把凭据键按声明注入 header（缺省同名注入） |
 * | `bearer` | {@see InjectAuth} | `Authorization: Bearer <token>` |
 * | `basic` | {@see InjectAuth} | `Authorization: Basic base64(user:pass)` |
 * | `oauth2` | {@see OAuth2Auth} | 令牌三级链（缓存 → state → 换取） |
 * | `form_login` | {@see FormLoginAuth} | 表单登录换令牌（三源提取链） |
 * | `session` | {@see SessionAuth} | 会话 Cookie 保活 + 失效重登 |
 *
 * **fail-closed**：未知 `kind` 一律抛（绝不静默当匿名处理 —— 那会得到含糊的 401，
 * 而"认证明明配了却不生效"是最难查的一类问题）。
 */
final class AuthFactory
{
    /** 由 {@see InjectAuth} 承担的无状态类型 */
    public const STATELESS = ['none', 'static_header', 'api_key', 'bearer', 'basic'];

    /** 全部受支持的 kind（供体检/文档核对） */
    public const KINDS = ['none', 'static_header', 'api_key', 'bearer', 'basic', 'oauth2', 'form_login', 'session'];

    /**
     * @param array $auth       认证行（cd_interop_auth）
     * @param array $connection 连接行
     * @throws InteropException 未知 kind
     */
    public static function make(array $auth, array $connection): AuthStrategyInterface
    {
        $kind = strtolower(trim((string) ($auth['kind'] ?? '')));
        if ($kind === '') {
            throw InteropException::config('认证方式未配置 kind（' . (string) ($auth['name'] ?? '') . '）');
        }

        return match ($kind) {
            'oauth2'     => OAuth2Auth::make($auth, $connection),
            'form_login' => FormLoginAuth::make($auth, $connection),
            'session'    => SessionAuth::make($auth, $connection),
            'none', 'static_header', 'api_key', 'bearer', 'basic' => InjectAuth::make($auth, $connection),
            default      => throw InteropException::config(
                "认证类型「{$kind}」不受支持（可用：" . implode(' / ', self::KINDS) . '）'
            ),
        };
    }
}
