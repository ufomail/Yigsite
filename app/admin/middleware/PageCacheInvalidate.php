<?php
/**
 * admin 写操作后失效前台整页缓存（2026-12-02）
 * ============================================================================
 * ## 解决什么问题
 *
 * 前台整页缓存（`app/siteweb/middleware/PageCache`）按**版本号**失效：
 * api 的所有写接口都调 `SiteApiService::purgeCache()` 换版本，所以"保存即生效"。
 * 但 `admin` 后台直接走数据层模型写库，**不经过 purge** —— 运营在后台改一个区块，
 * 前台最长要等 60 秒（TTL 兜底）才变。
 *
 * 这里补上那一段：后台任何写请求成功后，清掉对应站点的缓存。
 *
 * ## 为什么用中间件而不是逐个控制器加
 *
 * 后台写入口太散：每个模块的 add/update/delete/updateField/batchUpdate/restore/
 * forceDelete，加上回收站与导入，逐处加既容易漏、又会被生成器覆盖（控制器是
 * `@gen:block` 生成代码）。中间件是唯一"穿过全部写请求"的位置。
 *
 * ## 站点怎么定
 *
 * 优先取提交的 `site_id`（表单有站点字段时最准）；取不到就 `purgeAll()`。
 * 后台写操作频率是人点按钮的量级，多清几个站（下次请求重建）远比漏清安全。
 *
 * ## 为什么失败请求也清
 *
 * 判断"成功"要解析各控制器的响应体，规则分散且会变；失败请求通常没改数据，
 * 最多白清一次缓存。**宁可多清，不可漏清。**
 *
 * @author guangtui
 */

namespace app\admin\middleware;

use Closure;
use think\Request;
use utils\site\SiteCache;

class PageCacheInvalidate
{
    /**
     * 不触发失效的写路径
     *
     * 登录/验证码/退出不碰站点内容；上传本身不改变页面结构（引用它的保存动作会清）。
     */
    private const SKIP = ['login/', 'logout', 'captcha', 'upload/'];

    /**
     * **读动作**：列表/详情/导出/预览等也用 POST 提交（后台的表格查询是 POST），
     * 不能一并当成写操作，否则每次翻列表页都会清缓存，命中率直接归零。
     *
     * 口径是"动作名匹配即跳过"：生成器产出的读动作固定是这些名字；
     * 认不出来的自定义动作一律按写处理（多清一次代价小，漏清要等 TTL）。
     *
     * 想再扩：在 `config/my.php` 的 `page_cache_read_actions` 里追加（逗号分隔），
     * 不必改代码；判定逻辑见 `isReadAction()`（有单测守着）。
     */
    private const READ_ACTIONS = [
        'index', 'view', 'read', 'list', 'export', 'preview', 'checkunique',
        'options', 'tree', 'detail', 'select', 'picker', 'search', 'count', 'stat',
    ];

    /**
     * 动作名是否属于"只读"
     *
     * 提成 public static 是为了单测能直接打（中间件 handle() 需要完整请求上下文）；
     * 配置追加项按逗号分隔、大小写不敏感。
     *
     * @param string $action 动作名（已去 .html 后缀）
     * @return bool
     */
    public static function isReadAction(string $action): bool
    {
        $action = strtolower(trim($action));
        if ($action === '') {
            return false;   // 认不出动作名，按写处理
        }

        $list = self::READ_ACTIONS;
        $extra = (string) config('my.page_cache_read_actions', '');
        if ($extra !== '') {
            foreach (explode(',', $extra) as $one) {
                $one = strtolower(trim($one));
                if ($one !== '') {
                    $list[] = $one;
                }
            }
        }

        return in_array($action, $list, true);
    }

    /**
     * @param Request $request 当前请求
     * @param Closure $next    后续处理
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);

        // 只关心写请求：GET 是列表/详情，不产生变更
        if ($request->isGet()) {
            return $response;
        }

        $path = strtolower(trim((string) $request->pathinfo(), '/'));
        foreach (self::SKIP as $skip) {
            if (str_contains($path, $skip)) {
                return $response;
            }
        }

        // 动作名判定：后台列表/详情/导出都是 POST，不能当写操作
        $action = strtolower((string) preg_replace('/\.[a-z0-9]+$/i', '', basename($path)));
        if (self::isReadAction($action)) {
            return $response;
        }

        // 站点 id：先看提交，再看 query（作用域条会把 site_id 带在 URL 上）
        $siteId = (int) $request->post('site_id', 0);
        if ($siteId <= 0) {
            $siteId = (int) $request->get('site_id', 0);
        }

        if ($siteId > 0) {
            SiteCache::purge($siteId);
        } else {
            // 删除/批量这类请求只传主键，拿不到站点 → 全清兜底
            SiteCache::purgeAll();
        }

        return $response;
    }
}
