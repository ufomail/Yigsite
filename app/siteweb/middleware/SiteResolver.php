<?php
/**
 * 站点解析中间件（前台入口第一道）
 * ============================================================================
 * 职责：把「请求域名」解析成 `site` 记录，写入容器供控制器/视图使用。
 *
 * 解析顺序：
 *   ① 按 Host 查 site_domain（domain 唯一索引，status=1，未软删）；
 *   ② 查不到时回落「默认站」——仅用于本地开发/未绑定域名的场景；
 *      生产环境建议改为直接 404，避免新域名解析错误也能打开（排查困难）。
 *
 * 安全约定：
 *   · Host 只用于**查表**，不参与 SQL 拼接、不参与路径拼接；
 *   · 不信任 X-Forwarded-Host，除非入口已配置可信代理（见 docs 站点域说明）。
 *
 * @author guangtui
 */

namespace app\siteweb\middleware;

use Closure;
use data\model\Site;
use data\model\SiteDomain;
use think\Request;

class SiteResolver
{
    /**
     * @param Request $request 当前请求
     * @param Closure $next    后续处理
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        // host(true) = 去掉端口的纯域名（TP 的 strict 语义是"仅取 HOST"）
        $host = strtolower($request->host(true));

        $site = null;

        // ① 域名绑定表：只认启用且未软删的记录
        if ($host !== '') {
            $domain = SiteDomain::where('domain', $host)
                ->where('status', 1)
                ->whereNull('delete_time')
                ->find();

            // 精确域名未命中时，回退泛解析（如 *.example.com）
            if (!$domain && str_contains($host, '.')) {
                $labels = explode('.', $host);
                for ($i = 1; $i < count($labels); $i++) {
                    $wildcard = '*.' . implode('.', array_slice($labels, $i));
                    $domain = SiteDomain::where('domain', $wildcard)
                        ->where('status', 1)
                        ->whereNull('delete_time')
                        ->find();
                    if ($domain) {
                        break;
                    }
                }
            }

            if ($domain) {
                $site = Site::where('id', $domain->site_id)
                    ->where('status', 1)
                    ->whereNull('delete_time')
                    ->find();
            }
        }

        // ② 调试模式：?site=code 直接指定站点
        //    仅在 APP_DEBUG=true 时生效；生产环境（debug=false）忽略该参数，
        //    避免访客用 URL 切换站点（站点上下文只认域名）。
        $debugCode = app()->isDebug() ? trim((string) input('get.site')) : '';

        if ($debugCode !== '') {
            $site = Site::where('code', $debugCode)
                ->where('status', 1)
                ->whereNull('delete_time')
                ->find();

            if (!$site) {
                abort(404, '站点不存在：' . $debugCode);
            }
        }

        // ③ 默认站兜底（本地开发 / 未绑定域名）
        if (!$site) {
            $site = Site::where('status', 1)
                ->whereNull('delete_time')
                ->order('sortid asc, id asc')
                ->find();
        }

        if (!$site) {
            abort(404, '站点未配置，请先在「网站后台 → 站点管理」创建站点');
        }

        // 写入容器：控制器/视图统一用 app('site') 取当前站点
        app()->instance('site', $site);

        return $next($request);
    }
}
