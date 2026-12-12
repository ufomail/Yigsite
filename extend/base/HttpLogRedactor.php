<?php
namespace base;

/**
 * HTTP 日志脱敏（2026-10-21）
 *
 * 扫码票据/授权码不得写入 cd_log 等审计表；只做按键剔除，不改变其它内容。
 *
 * @author guangtui
 */
final class HttpLogRedactor
{
    /** 默认脱敏键（微信票据/授权码/凭据） */
    private const DEFAULT_KEYS = ['ticket', 'state', 'code', 'secret', 'wx_secret', 'wx_credential_code'];

    /**
     * `cd_log.url` 的列宽（varchar(250)）。
     *
     * 为什么要在写日志前截断（2026-12-04 事故）：请求日志会把整个 URL 落库，
     * 而有些前端请求会把**整张表单**塞进 query（例如唯一性校验曾经走 GET）。
     * URL 一旦超过 250，`cd_log` 插入就抛 MySQL 1406（Data too long），
     * 被全局异常处理翻译成"内容超出长度限制"返回给前端 —— 业务请求本身没错，却整个失败。
     * 日志是旁路，绝不该有能力把主请求打挂，故统一在此按列宽截断。
     */
    public const URL_MAX_LEN = 250;

    /**
     * 从参数数组剔除敏感键
     */
    public static function params(array $params, array $keys = self::DEFAULT_KEYS): array
    {
        $keys = array_map(static fn($k) => strtolower((string) $k), $keys);
        foreach (array_keys($params) as $k) {
            if (in_array(strtolower((string) $k), $keys, true)) {
                unset($params[$k]);
            }
        }
        return $params;
    }

    /**
     * 从 URL 的 query 中剔除敏感键（保留路径与其它参数），并按列宽截断
     */
    public static function url(string $url, array $keys = self::DEFAULT_KEYS): string
    {
        $pos = strpos($url, '?');
        if ($pos === false) {
            return self::clampUrl($url);
        }
        $base  = substr($url, 0, $pos);
        $query = substr($url, $pos + 1);
        parse_str($query, $params);
        $params = self::params($params, $keys);
        return self::clampUrl($params ? $base . '?' . http_build_query($params) : $base);
    }

    /**
     * 按 `cd_log.url` 列宽截断（多字节安全）
     *
     * 直接写 `url` 的旁路（异常日志、API 日志）也必须过这里，
     * 不要各自 `substr` —— 单个中文字符被切开会变成半截字节流。
     *
     * @param string $url 原始 URL
     * @param int    $max 最大长度（字符数），<=0 表示不截断
     */
    public static function clampUrl(string $url, int $max = self::URL_MAX_LEN): string
    {
        if ($max <= 0) {
            return $url;
        }
        // 纯 ASCII 时 mb_* 与 strlen 等价，但 URL 可能带未编码的中文
        return mb_strlen($url, 'UTF-8') > $max ? mb_substr($url, 0, $max, 'UTF-8') : $url;
    }
}
