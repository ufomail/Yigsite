<?php

namespace base;

/**
 * 跳转地址白名单（**服务端侧**，2026-10-11）
 *
 * 与前端 `public/admin/js/gtsys-action.js` 的 `safeUrl()` / `denyUnsafeUrl()` **同一份判定口径**：
 * 放行一切 http(s)、协议相对（`//host`）、站内相对路径与外链 —— 用户口径明确为「**允许外链**」
 * （type10 的既有能力，如"跳转到金蝶云"）；**只显式拒绝伪协议**，因为一旦目标地址的数据源被污染，
 * 浏览器把它当 URL 用就是一条脚本执行面（纵深防御，不是"禁止跳外站"）。
 *
 * ⚠ **两侧字面量必须一致**：这里是 PHP，前端是 JS，无法共享代码 ⇒ 改动任一侧都要同步另一侧，
 * 守卫 `UrlGuardTest::testFrontendAndBackendShareSameDenylist` 会读前端源码文本比对黑名单集合。
 *
 * 为什么需要服务端这一份：`type10 redirect` 的控制器方法体是
 * `return redirect(input('get.url'));` —— **不对 url 做任何校验**，等于对外暴露一个
 * "跳转到任意地址"的端点（open redirect）。admin 段前端虽然从不请求它（`actionRedirect`
 * 直接 `window.open`/`openMenuTab`），但端点本身可达（手工打开、API 客户端、其它应用引用）。
 */
class UrlGuard
{
    /**
     * 伪协议黑名单（小写、不含冒号）
     *
     * 与前端正则 `/^(javascript|data|vbscript|file|blob):/i` 逐项对应。
     * 注意 `blob:` 也在内：它同样能承载脚本执行，且没有任何"跳转到 blob"的正当业务场景。
     */
    public const DENY_SCHEMES = ['javascript', 'data', 'vbscript', 'file', 'blob'];

    /**
     * 判定跳转地址是否可放行
     *
     * @param mixed $url 目标地址（通常来自查询参数或元数据）
     * @return string 合法 → 返回**去空白后的原值**（不做任何前缀拼接，交给调用方：`redirect()` 认绝对地址，
     *                站内相对路径由前端 `openMenuTab` 那侧补 `ctxPath`）；非法或空 → 返回**空串**
     */
    public static function allow($url): string
    {
        $u = trim((string) ($url ?? ''));
        // `'0'` 与空串同等对待：它是 `input('x', 0)` / 整数主键默认值的常见形态，**不是有效地址**
        // （曾实测：`allow(0)` 返回 `'0'`，调用方据此跳到一个叫 "0" 的相对路径）
        if ($u === '' || $u === '0') {
            return '';
        }
        if (preg_match('/^(' . implode('|', self::DENY_SCHEMES) . '):/i', $u) === 1) {
            return '';
        }
        return $u;
    }

    /**
     * 拒绝时的可读文案（供端点回显；不含 URL 自身，避免把危险串再回显进页面）
     */
    public static function rejectHint(): string
    {
        return (string) ui_lang(
            'ui_msg_redirect_bad_url',
            '缺少有效的跳转地址：url 参数为空，或使用了不被允许的协议（javascript/data/vbscript/file/blob）。'
        );
    }
}
