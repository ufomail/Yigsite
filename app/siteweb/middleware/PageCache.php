<?php
/**
 * 整页缓存（2026-12-02 改为版本号）
 * ============================================================================
 * 只缓存 **GET 的 HTML 200**，命中直接返回文件内容，不渲染、不查区块树、**不查库**。
 *
 * ## 为什么从"数据指纹"改成"版本号"
 *
 * 上一轮（2026-12-01）把指纹算进缓存键：`md5(站点 + URL + MAX(update_time))`。
 * 实测两个问题：
 *   ① **命中路径仍有 2~3 条 SQL** —— 缓存本来是为了省掉渲染，结果每请求还要算一次指纹；
 *   ② **`cd_site_block` 没有 `update_time` 列**（`information_schema` 实测），
 *      指纹里那一格永远走异常分支返回 0 —— "改区块立即生效"从未成立，只靠 TTL 兜底。
 *
 * 现在改为**版本号**（`utils\site\SiteCache`）：
 *   · 写入口（api 的写接口统一调 `SiteApiService::purgeCache`）→ 版本号换新；
 *   · 读侧只读几字节的 `.version` 文件，命中路径 **0 条 SQL**；
 *   · `admin` 后台的写请求由 `app/admin/middleware/PageCacheInvalidate`
 *     统一失效（2026-12-02 补上），所以后台改完也是立即生效；
 *   · **TTL 60 秒**只兜底"绕过应用直接改库"（纯 SQL / CLI 脚本 / 导入）的场景。
 *
 * ## 为什么不放 public/
 *
 * public 下的文件可被直接 URL 访问（`/cache/...html`），等于把"未过中间件的页面"
 * 暴露出去。放 `runtime/cache/site/{id}/` 更安全；代价是 `php gtsys clear` 会清空
 * 缓存（可接受：清完自动重建）。
 *
 * ## 缓存键含完整 URL（含 query）
 *
 * 分页 `?page=2`、筛选 `?category=x`、调试 `?site=demo` 都会得到不同键，
 * 不会出现"第 2 页显示第 1 页内容"。
 *
 * @author guangtui
 */

namespace app\siteweb\middleware;

use Closure;
use think\Request;
use utils\site\SiteCache;

class PageCache
{
    /** 缓存有效期（秒）：版本号之外的兜底，覆盖"绕过应用直接改库"的场景 */
    private const TTL = 60;

    /** 单站点缓存文件上限（超过则清理最旧的一批） */
    private const MAX_FILES = 800;

    /** 旧版本缓存文件的保留秒数（换版本后旧 key 永不再命中，1 小时后回收） */
    private const STALE_TTL = 3600;

    /** GC 节流间隔（秒）：避免每次 MISS 都 glob 整个目录 */
    private const GC_INTERVAL = 300;

    /**
     * @param Request $request 当前请求
     * @param Closure $next    后续处理
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        if (!$request->isGet()) {
            return $next($request);
        }

        $site = app('site');
        if (!$site || empty($site->id)) {
            return $next($request);
        }

        // 非 HTML 响应不进整页缓存：CSS/Feed/站点地图/robots 等一旦被按
        // text/html 缓存，命中后浏览器会拒绝解析（本站 CSS 曾整段失效）。
        $path = strtolower(trim((string) $request->pathinfo(), '/'));
        foreach (['css/', 'js/', 'sitemap', 'rss', 'robots', 'llms', 'favicon'] as $prefix) {
            // pathinfo 可能带应用名（siteweb/Css/site），故用 contains 而不是 starts_with
            if (str_contains($path, $prefix)) {
                return $next($request);
            }
        }

        $siteId = (int) $site->id;
        $dir    = SiteCache::dir($siteId);
        $ver    = SiteCache::version($siteId);   // 只读一个文件，不查库
        $key    = md5($siteId . '|' . $request->url() . '|' . $ver);
        $file   = $dir . '/' . $key . '.html';

        // 命中：直接返回（不走控制器，也不查区块/内容）
        if (is_file($file) && (time() - (int) filemtime($file)) < self::TTL) {
            return response((string) file_get_contents($file), 200, [
                'Content-Type' => 'text/html; charset=utf-8',
                'X-Site-Cache' => 'HIT',
                // X-Cache-Fp 是旧头名（指纹值），保留同值兼容已有巡检脚本
                'X-Cache-Fp'   => $ver,
                'X-Cache-Ver'  => $ver,
            ]);
        }

        $response = $next($request);

        $code = method_exists($response, 'getCode') ? (int) $response->getCode() : 200;
        $type = method_exists($response, 'getHeader') ? (string) $response->getHeader('content-type') : '';
        $body = method_exists($response, 'getContent') ? (string) $response->getContent() : '';
        // 只缓存真正的 HTML：优先看 Content-Type；内部响应可能没写头，再看正文开头。
        $isHtml = str_contains(strtolower($type), 'text/html')
            || ($type === '' && str_starts_with(ltrim($body), '<!DOCTYPE'));
        if ($code === 200 && $isHtml) {
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            @file_put_contents($file, $body, LOCK_EX);
            if (method_exists($response, 'header')) {
                $response->header([
                    'X-Site-Cache' => 'MISS',
                    'X-Cache-Fp'   => $ver,
                    'X-Cache-Ver'  => $ver,
                ]);
            }
            $this->gc($dir);
        }

        return $response;
    }

    /**
     * 简单 GC：删过期旧版本 + 文件数超上限时按 mtime 淘汰
     *
     * 两件事（2026-12-02 加强）：
     *   ① **过期旧版本**：版本号换新后，旧 key 的文件永远不可能再被命中，
     *      留着只是占磁盘 —— 超过 1 小时就删；
     *   ② **数量上限**：超过 MAX_FILES 再淘汰最旧的 25%，兜底极端情况。
     *
     * 为什么要节流：`glob` 在文件多时是 O(n)，每次 MISS 都扫目录会变成新的开销。
     * 用 `.gc` 标记文件把频率压到 5 分钟一次；`.version`/`.gc` 都不匹配 `*.html`，不会被误删。
     *
     * @param string $dir 缓存目录
     * @return void
     */
    private function gc(string $dir): void
    {
        $mark = $dir . '/.gc';
        if (is_file($mark) && (time() - (int) filemtime($mark)) < self::GC_INTERVAL) {
            return;
        }
        @touch($mark);

        $files = glob($dir . '/*.html') ?: [];
        if ($files === []) {
            return;
        }

        $now = time();

        // ① 过期旧版本（与 TTL 无关：这些是"上一版 key"的产物）
        foreach ($files as $i => $file) {
            if (($now - (int) filemtime($file)) > self::STALE_TTL) {
                if (@unlink($file)) {
                    unset($files[$i]);
                }
            }
        }

        // ② 数量上限兜底
        $files = array_values($files);
        if (count($files) <= self::MAX_FILES) {
            return;
        }

        usort($files, static fn ($a, $b) => filemtime($a) <=> filemtime($b));
        $remove = (int) floor(count($files) * 0.25);
        foreach (array_slice($files, 0, $remove) as $old) {
            @unlink($old);
        }
    }
}
