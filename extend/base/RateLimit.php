<?php

namespace base;

use think\facade\Cache;

/**
 * 固定窗口限流（2026-10-22 小程序/API 收口）
 *
 * 为什么不用 Redis 专用数据结构：gtsys 的缓存驱动可能是 file/redis，交付环境不强制 Redis；
 * 固定窗口只需 get/set，跨驱动可用。代价是窗口边界允许约 2 倍突发，对本项目的
 * 登录/手机号/上传/搜索这类"防刷"场景足够；真需要精确平滑时再换滑动窗口/令牌桶。
 *
 * 计数键 = rate:{bucket}:{sha1(key)}:{floor(now/window)}，TTL=window+5：
 *   · bucket 区分 login/phone/default，互不挤占；
 *   · key 由调用方决定（IP、token 哈希、uid），**不落明文**；
 *   · 时间片入键，窗口切换自动从 0 开始，无需清理旧键（TTL 到期自然消失）。
 */
class RateLimit
{
    /**
     * 记一次访问并判断是否超限
     *
     * @param string $bucket 桶名（login / phone / default / upload …）
     * @param string $key    限流主体（IP、token 哈希、uid）
     * @param int    $limit  窗口内最大次数（<=0 表示不限）
     * @param int    $window 窗口秒数（<=0 回退 60）
     * @return array{allowed:bool,count:int,limit:int,retry_after:int}
     */
    public static function hit(string $bucket, string $key, int $limit, int $window): array
    {
        $window = $window > 0 ? $window : 60;
        if ($limit <= 0) {
            return ['allowed' => true, 'count' => 0, 'limit' => 0, 'retry_after' => 0];
        }
        $bucket = preg_replace('/[^A-Za-z0-9_.-]/', '', $bucket) ?: 'default';
        $slot   = (int) floor(time() / $window);
        $cacheKey = 'rate:' . $bucket . ':' . sha1($key) . ':' . $slot;
        $count = (int) Cache::get($cacheKey, 0) + 1;
        Cache::set($cacheKey, $count, $window + 5);
        $retry = max(1, ($slot + 1) * $window - time());
        return [
            'allowed'     => $count <= $limit,
            'count'       => $count,
            'limit'       => $limit,
            'retry_after' => $retry,
        ];
    }

    /**
     * 解析应用 config 的 `api_rate_limit`（JSON 对象或数组）
     *
     * 形态：
     * {
     *   "default": {"limit": 300, "window": 60},
     *   "login":   {"limit": 20,  "window": 60},
     *   "phone":   {"limit": 5,   "window": 60}
     * }
     * 缺省/非法一律回落内置默认；`api_rate_limit=0` 表示整体关闭（返回空数组）。
     *
     * @return array<string, array{limit:int,window:int}>
     */
    public static function config($raw): array
    {
        if ($raw === 0 || $raw === '0') {
            return [];
        }
        if (is_string($raw) && $raw !== '') {
            $raw = json_decode($raw, true);
        }
        if (!is_array($raw)) {
            $raw = [];
        }
        $defaults = [
            'default' => ['limit' => 300, 'window' => 60],
            'login'   => ['limit' => 20,  'window' => 60],
            'phone'   => ['limit' => 5,   'window' => 60],
            'upload'  => ['limit' => 60,  'window' => 60],
            'search'  => ['limit' => 120, 'window' => 60],
        ];
        $out = [];
        foreach ($defaults as $bucket => $def) {
            $item = $raw[$bucket] ?? [];
            $limit = isset($item['limit']) ? (int) $item['limit'] : $def['limit'];
            $window = isset($item['window']) ? (int) $item['window'] : $def['window'];
            // limit=0 表示显式关闭该桶；负数按关闭处理
            if ($limit > 0) {
                $out[$bucket] = ['limit' => $limit, 'window' => $window > 0 ? $window : 60];
            }
        }
        return $out;
    }
}
