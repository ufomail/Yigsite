<?php
namespace base\interop\Support;

use base\interop\Api\ApiDefinition;
use think\facade\Cache;

/**
 * 接口结果缓存（2026-10-29 新增）
 *
 * ## 为什么有这个类
 *
 * 对接的很多外部接口是**读多写少**的字典/查询类（车型、配件、单位、客户列表…），同一份入参
 * 在几秒内被反复请求：一次列表页 50 行、一次批处理 200 次、一次页面上来回点。
 * 每次真打对方接口的结果是：**配额被吃掉、对方限速被触发、页面变慢**。
 *
 * `qipeima`（汽配猫）里这类调用是逐个函数手写的：
 *
 * ```php
 * $cache_name = md5('company_info' . $company_name);
 * $res = Cache::get($cache_name);
 * if ($res) { return json_decode($res, true); }   // 命中直接回，不再打接口
 * ...真实请求...
 * if ($jsonarr['status'] == true) { Cache::set($cache_name, $result); }  // 仅成功才存
 * ```
 *
 * 本类把那套做法**收口成"内核级、按接口配置开"的一层**，不再散落在业务函数里：
 *   · 开关/时长/键参数据来自 `cd_interop_api`（`cache_enabled` / `cache_ttl` / `cache_vary`）；
 *   · 键 = 接口 code + 方法 + 路径 + **规范化后的入参**（参数顺序无关）；
 *   · 只缓存**成功解码**的结果（异常一律不缓存，否则一次网络抖动会被永久记住）；
 *   · 写接口（POST/PUT/PATCH/DELETE）在 {@see ApiDefinition::cacheEnabled()} 里就被挡掉。
 *
 * ## 与"缓存令牌"的区别
 *
 * OAuth2 那条链缓存的是**令牌**（`Auth/OAuth2Auth.php`），本类缓存的是**业务响应体**，两者互不影响。
 *
 * @author guangtui
 */
final class ResponseCache
{
    /** 缓存键前缀（`v1` 用于将来换键算法时整体作废旧数据） */
    private const PREFIX = 'interop_api:v1:';

    /**
     * 可注入的缓存驱动（单测用内存桩；生产环境为 null ⇒ 走 `Cache` 门面默认 store）
     *
     * @var object|null
     */
    private static $store = null;

    /**
     * 注入 / 复位缓存驱动（传 null 复位）
     *
     * 桩对象只需实现 `get($key, $default)` / `set($key, $value, $ttl)` / `delete($key)` 三个方法。
     */
    public static function useStore(?object $store): void
    {
        self::$store = $store;
    }

    /**
     * 计算一条请求的缓存键
     *
     * 规范化三件事：
     *   1. **参数顺序无关** —— 递归 `ksort`，`?a=1&b=2` 与 `?b=2&a=1` 命中同一条；
     *   2. **只取 `cache_vary` 声明的参数**（为空 = 全部入参），用于排除 `_t=时间戳` 这类噪声；
     *   3. **带上方法 + 路径** —— 同一 code 改了 path 也不会串味。
     *
     * @param array       $params  入参
     * @param string|null $rawBody 原始请求体（一般 GET 为 null；非 null 时一并入键，防"同参不同体"串味）
     */
    public static function key(ApiDefinition $def, array $params = [], ?string $rawBody = null): string
    {
        $vary = $def->cacheVary();
        if ($vary !== []) {
            $picked = [];
            foreach ($vary as $name) {
                if (array_key_exists($name, $params)) {
                    $picked[$name] = $params[$name];
                }
            }
            $params = $picked;
        }
        self::ksortRecursive($params);

        $material = implode('|', [
            'code=' . $def->code(),
            'method=' . $def->method(),
            'path=' . (string) ($def->api['path'] ?? ''),
            'params=' . (string) json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'body=' . ($rawBody === null ? '' : hash('sha256', $rawBody)),
        ]);

        return self::PREFIX . md5($material);
    }

    /**
     * 取缓存（未命中返回 null —— 与"缓存里就是 null"无关，业务结果恒为数组）
     *
     * @return array<string,mixed>|null
     */
    public static function get(string $key): ?array
    {
        $hit = self::driver()->get($key, null);
        return is_array($hit) ? $hit : null;
    }

    /**
     * 写缓存（仅成功结果调用）
     *
     * @param array<string,mixed> $data
     * @param int                 $ttl  秒；0 = 永久
     */
    public static function put(string $key, array $data, int $ttl = 0): void
    {
        self::driver()->set($key, $data, max(0, $ttl));
    }

    /** 删缓存（运维/调试用：让下一次请求重新打真实接口） */
    public static function forget(string $key): bool
    {
        return (bool) self::driver()->delete($key);
    }

    /** 当前驱动：注入的桩优先，否则 Cache 门面默认 store */
    private static function driver(): object
    {
        return self::$store ?? Cache::store();
    }

    /** 递归按键名排序（保证同一份参数的不同书写顺序得到同一个键） */
    private static function ksortRecursive(array &$arr): void
    {
        ksort($arr);
        foreach ($arr as &$v) {
            if (is_array($v)) {
                self::ksortRecursive($v);
            }
        }
        unset($v);
    }
}
