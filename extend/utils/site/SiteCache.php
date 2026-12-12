<?php
/**
 * 站点整页缓存：版本号 + 目录清理（2026-12-02）
 * ============================================================================
 * ## 为什么要有这个类
 *
 * 整页缓存（`app/siteweb/middleware/PageCache`）原来把"数据指纹"算在缓存键里，
 * 指纹取 `site_content / site_block / site_page` 的 `MAX(update_time)`。两个问题：
 *
 *   1. **每请求都查库**：即使缓存命中，也要发 2~3 条 SQL 才知道键是什么；
 *   2. **`cd_site_block` 根本没有 `update_time` 列**：那一格永远走异常分支返回 0，
 *      "改区块立即失效"从来没生效过，只靠 60 秒 TTL 兜底。
 *
 * 改为"版本号"：写操作（api 的 37 处写接口统一走 `purgeCache`）把版本号 +1，
 * 读侧只读一个几字节的 `.version` 文件。命中路径 SQL 从 2~3 条降到 0 条，
 * 且所有写入口（含直接改库后再调 purge）都能立即失效。
 *
 * ## 为什么版本号文件放缓存目录里
 *
 * 与 `*.html` 同目录，`php gtsys clear`（清 runtime）会一起消失；版本文件丢了
 * 等价于"版本回到 0 + 缓存文件也没了"，不会出现"读到旧版本标记、命中旧内容"。
 *
 * ## 并发
 *
 * 写用 `LOCK_EX` 原子覆盖，读用普通读。多进程同时 bump 时最后落盘的那个生效，
 * 最坏情况是某次变更没有换版本 —— 由 TTL 兜底（与改造前同口径，不会更差）。
 *
 * @author guangtui
 */

namespace utils\site;

class SiteCache
{
    /** 版本号文件名（与 *.html 同目录，gc 不删它） */
    public const VERSION_FILE = '.version';

    /**
     * 站点缓存目录（绝对路径，统一正斜杠）
     *
     * @param int $siteId 站点主键
     * @return string
     */
    public static function dir(int $siteId): string
    {
        return rtrim(str_replace('\\', '/', root_path()), '/')
            . '/runtime/cache/site/' . $siteId;
    }

    /**
     * 读当前版本号
     *
     * 不存在/不可读时返回 '0'：等价于"从未失效过"，此时缓存键与旧实现不同，
     * 只会造成一次全量 MISS（重建），不会读到旧内容。
     *
     * @param int $siteId 站点主键
     * @return string
     */
    public static function version(int $siteId): string
    {
        $file = self::dir($siteId) . '/' . self::VERSION_FILE;
        if (!is_file($file)) {
            return '0';
        }

        $raw = @file_get_contents($file);
        $ver = is_string($raw) ? trim($raw) : '';

        return $ver !== '' ? $ver : '0';
    }

    /**
     * 换一个新版本号（写操作后调用）
     *
     * 用微秒时间戳而不是自增整数：多进程/多机同时写不会撞号，
     * 也不依赖上一次的值（少一次读）。
     *
     * @param int $siteId 站点主键
     * @return string 新版本号
     */
    public static function bump(int $siteId): string
    {
        $dir = self::dir($siteId);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            // 目录建不出来时不能抛：写操作已经落库了，缓存失效失败只应降级为 TTL 兜底
            return self::version($siteId);
        }

        $ver = (string) microtime(true);
        @file_put_contents($dir . '/' . self::VERSION_FILE, $ver, LOCK_EX);

        return $ver;
    }

    /**
     * 清理全部站点缓存
     *
     * 用于 `admin` 后台的写操作：那里的表单/批量接口不一定带 `site_id`
     * （删除只传主键、批量操作传 id 串），拿不到站点就只能全清。
     * 宁可多清几个站（下一次请求重建），也不能漏掉正在改的那个站。
     *
     * 只遍历**已经存在**的站点缓存目录，没缓存的站点不会凭空建目录。
     *
     * @return int 实际删掉的缓存文件数
     */
    public static function purgeAll(bool $notifyEdge = true): int
    {
        $root = rtrim(str_replace('\\', '/', root_path()), '/') . '/runtime/cache/site';
        if (!is_dir($root)) {
            if ($notifyEdge) {
                self::notifyEdge(0);
            }
            return 0;
        }

        $count = 0;
        foreach (glob($root . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $siteId = (int) basename($dir);
            if ($siteId > 0) {
                // 循环里逐站通知会把请求拖成 N 次 curl；统一在末尾发一次全站刷新
                $count += self::purge($siteId, false);
            }
        }

        if ($notifyEdge) {
            self::notifyEdge(0);
        }

        return $count;
    }

    /**
     * 清理整站缓存：先换版本、再删文件
     *
     * 顺序不能反：先换版本，即使删文件失败（权限/占用），旧文件也永远不会再被
     * 命中（键已经变了），只是占磁盘、等 gc 回收；反过来先删后换，删除与换版本
     * 之间挤进来的请求会重新生成"旧版本"的缓存文件，反而多一堆垃圾。
     *
     * @param int $siteId 站点主键
     * @return int 实际删掉的缓存文件数
     */
    public static function purge(int $siteId, bool $notifyEdge = true): int
    {
        self::bump($siteId);

        $count = 0;
        $dir = self::dir($siteId);
        if (is_dir($dir)) {
            foreach (glob($dir . '/*.html') ?: [] as $file) {
                if (@unlink($file)) {
                    $count++;
                }
            }
        }

        // 本地没缓存不代表 CDN 没缓存：即使目录不存在也要通知一次
        if ($notifyEdge) {
            self::notifyEdge($siteId);
        }

        return $count;
    }

    /**
     * 通知边缘缓存（CDN）刷新
     *
     * 为什么不是 Nginx `fastcgi_cache`：那一层没有原生 purge，发布后旧页会继续命中，
     * 反而把"保存即生效"变成"等 TTL"。同域 CDN 有刷新接口，才配得上"立即失效"。
     *
     * 配置（`config/my.php`，留空即关闭，默认关闭）：
     *   · `site_edge_purge_url`   —— 刷新接口，占位符 `{site_id}` `{site_code}`
     *     （全站刷新时 `{site_id}`=`0`、`{site_code}`=`*`，接口需支持全站/目录刷新）；
     *   · `site_edge_purge_token` —— 令牌，作为 `token` 查询参数追加。
     *
     * **未配置时零开销**：先判配置再查库，单机部署不会多一次 SQL。
     * 1~2 秒超时 + 全异常吞掉：边缘刷新是"尽力而为"，不能让网络抖动把保存请求拖死。
     *
     * @param int $siteId 站点主键；0 = 全站
     * @return void
     */
    private static function notifyEdge(int $siteId): void
    {
        $url = trim((string) config('my.site_edge_purge_url', ''));
        if ($url === '' || !function_exists('curl_init')) {
            return;
        }

        try {
            $code = '*';
            if ($siteId > 0) {
                $site = \data\model\Site::find($siteId);
                $code = $site ? (string) $site->code : '*';
            }

            $url = str_replace(
                ['{site_id}', '{site_code}'],
                [(string) $siteId, $code],
                $url
            );

            $token = trim((string) config('my.site_edge_purge_token', ''));
            if ($token !== '') {
                $url .= (str_contains($url, '?') ? '&' : '?') . 'token=' . urlencode($token);
            }

            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 1,
                CURLOPT_TIMEOUT        => 2,
                CURLOPT_SSL_VERIFYPEER => false,
            ]);
            curl_exec($ch);
            curl_close($ch);
        } catch (\Throwable $e) {
            // 静默：边缘刷新是可选能力，失败只降级为 TTL 兜底
        }
    }
}
