<?php
/**
 * 站点内容预览签名（2026-12-02）
 * ============================================================================
 * 草稿（status=0）与"未到发布时间"的内容默认前台不可见，但运营需要发布前看效果。
 *
 * 用「站点 id + 内容 id + 过期时间 + HMAC」生成无状态链接：
 *   · 不需要登录态、不引入新表；
 *   · 链接泄露的最坏结果是"别人看到了这篇草稿"，不涉及账号。
 *
 * 为什么抽成独立类：签名要在**两处**产生/校验 ——
 *   · 前台 `app/siteweb/controller/Base`（校验）；
 *   · 后台 `app/admin/controller/SiteContent`（生成，给"预览"按钮跳转）。
 * 写在任一控制器里，另一处就得复制一遍 HMAC 拼参，迟早漂移。
 *
 * @author guangtui
 */

namespace utils\site;

class SitePreview
{
    /** 默认有效期（秒）：24 小时 */
    public const DEFAULT_TTL = 86400;

    /**
     * 生成预览 token
     *
     * @param int $siteId    站点主键
     * @param int $contentId 内容主键
     * @param int $ttl       有效期（秒）
     * @return string 形如 `1796200000.ab12cd...`
     */
    public static function token(int $siteId, int $contentId, int $ttl = self::DEFAULT_TTL): string
    {
        $exp = time() + max(60, $ttl);
        $sig = hash_hmac('sha256', self::payload($siteId, $contentId, $exp), self::secret());

        return $exp . '.' . substr($sig, 0, 40);
    }

    /**
     * 校验 token
     *
     * @param int    $siteId    站点主键
     * @param int    $contentId 内容主键
     * @param string $token     链接里的 preview 参数
     * @return bool
     */
    public static function verify(int $siteId, int $contentId, string $token): bool
    {
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2) {
            return false;
        }

        [$exp, $sig] = $parts;
        if ((int) $exp < time()) {
            return false;
        }

        $expect = substr(
            hash_hmac('sha256', self::payload($siteId, $contentId, (int) $exp), self::secret()),
            0,
            40
        );

        return hash_equals($expect, $sig);
    }

    /**
     * 预览路径（不含域名，调用方自己拼）
     *
     * @param string $slug  内容 slug
     * @param string $token 预览 token
     * @return string
     */
    public static function path(string $slug, string $token): string
    {
        return '/c/' . rawurlencode($slug) . '?preview=' . rawurlencode($token);
    }

    /**
     * 签名载荷
     *
     * @param int $siteId
     * @param int $contentId
     * @param int $exp
     * @return string
     */
    private static function payload(int $siteId, int $contentId, int $exp): string
    {
        return 'site-preview|' . $siteId . '|' . $contentId . '|' . $exp;
    }

    /**
     * 签名密钥：优先口令密钥，回落 JWT 密钥
     *
     * 两者都为空时用固定串兜底 —— 预览链接本来就不是安全边界，
     * 但**绝不能**因为密钥没配就让 hash_hmac 报错。
     *
     * @return string
     */
    private static function secret(): string
    {
        $secret = (string) config('my.password_secrect');
        if ($secret === '') {
            $secret = (string) config('my.jwt_secrect');
        }

        return $secret !== '' ? $secret : 'gtsys-site-preview';
    }
}
