<?php
namespace base\interop\Support;

use base\interop\Exception\InteropException;

/**
 * URL 安全守卫（协议白名单 + 内网/保留地址拦截）
 *
 * ## 为什么抽成公共类
 *
 * "只允许 http/https、不许打内网"这条判据原本只长在 `Driver/HttpDriver::assertUrlAllowed()` 里，
 * 而**同样要拉外部资源**的 `base\PackageService`（包仓库索引与安装包下载）另写了一套**只有协议检查**的
 * 版本 —— 那里因此成了 SSRF 缺口：
 *   · 索引条目里的 `file` 可以是**任意绝对 URL**（索引来自远端，属不可信输入）；
 *   · 下载用 `follow_location=1` 自动跟随 3 跳 ⇒ **公网首跳 + 302 到内网**即可绕过入口校验。
 * 抽到这里后两处共用同一判据，将来新增"拉外部资源"的代码也能直接复用。
 *
 * ## 判据
 *
 *   ① 协议必须在白名单内（默认 http/https，可由 `my.interop_allowed_schemes` 覆盖）；
 *   ② 域名**必须先解析成 IP** 再判私有/保留段 —— 否则 `internal.example.com → 10.0.0.1`
 *      这种"看着像公网域名"的写法就绕过去了；
 *   ③ 解析不出 IP 时**不臆断**（交给下层失败），与 `HttpDriver` 原行为保持一致。
 *
 * 异常用 `InteropException::config()`（它 `extends \RuntimeException`），调用方按 `\RuntimeException`
 * 捕获即可，不必依赖 interop 的异常类型。
 */
final class UrlGuard
{
    /** 默认允许的协议 */
    public const DEFAULT_SCHEMES = ['http', 'https'];

    /** 允许的协议列表（配置 `my.interop_allowed_schemes` 可覆盖；空配置回落默认） */
    public static function schemes(): array
    {
        $allowed = (array) (config('my.interop_allowed_schemes') ?: self::DEFAULT_SCHEMES);
        $allowed = array_values(array_filter(array_map(
            static fn ($s) => strtolower(trim((string) $s)),
            $allowed
        )));

        return $allowed !== [] ? $allowed : self::DEFAULT_SCHEMES;
    }

    /**
     * ① 协议白名单校验（不看 host）
     *
     * @return string 规范化后的协议（小写）
     */
    public static function assertScheme(string $url): string
    {
        $scheme  = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $allowed = self::schemes();
        if ($scheme === '' || !in_array($scheme, $allowed, true)) {
            throw InteropException::config(
                '不允许的 URL 协议：' . ($scheme === '' ? '(空)' : $scheme)
                . '（仅允许 ' . implode('/', $allowed) . '）'
            );
        }

        return $scheme;
    }

    /**
     * ② 内网/保留地址拦截（域名先解析成 IP 再判）
     *
     * 解析不出 IP 时直接返回（不臆断）：让下层去失败，免得把"临时 DNS 故障"误报成"地址不允许"。
     */
    public static function assertNotPrivate(string $url): void
    {
        $host = trim((string) parse_url($url, PHP_URL_HOST));
        if ($host === '') {
            return;
        }
        // 域名必须先解析成 IP 再判定：否则 `internal.example.com → 10.0.0.1` 这种就绕过去了
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (array) (@gethostbynamel($host) ?: []);
        if ($ips === []) {
            return;
        }
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw InteropException::config("URL 指向内网/保留地址，已拒绝：{$host}（{$ip}）");
            }
        }
    }

    /**
     * 组合校验（协议 + 可选的内网拦截）
     *
     * @param bool $allowPrivate 是否**允许**内网地址。只有"管理员显式指定"的入口才可以给 `true`
     *                           （如包仓库地址由 `--repo=` 传入）；**来自远端数据的 URL 一律 `false`**
     *                           —— 索引里的 `file` 字段、跳转目标都属于此类。
     */
    public static function assertAllowed(string $url, bool $allowPrivate = false): void
    {
        self::assertScheme($url);
        if (!$allowPrivate) {
            self::assertNotPrivate($url);
        }
    }
}
