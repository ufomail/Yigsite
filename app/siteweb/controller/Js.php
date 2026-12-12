<?php
/**
 * 前台自定义 JS 输出（2026-12-02）
 * ============================================================================
 * 职责：把站点在后台「JS 管理」里维护的片段按 sortid 拼接，以 application/javascript 输出。
 *
 * 为什么单独走 URL 而不是内联 <script>：
 *   ① 避免脚本里的 `</script>` 截断 HTML；
 *   ② 浏览器按脚本缓存/复用，不污染页面 HTML；
 *   ③ 保存后 `no-cache` 立即生效，不需要清模板缓存。
 *
 * 作用域：`page_slug` 为空=全站；带 `page` 参数时输出「全站 + 当前页」片段。
 * `block_key` 只写进片段注释做定位（JS 没有 CSS `@scope` 那种作用域机制）。
 * 站点上下文由 SiteResolver 中间件注入（Host 或调试 ?site=code）。
 *
 * @author guangtui
 */

namespace app\siteweb\controller;

use data\model\SiteJs;
use think\Response;

class Js extends Base
{
    /**
     * 输出当前站点的自定义 JS
     *
     * @return Response
     */
    public function site(): Response
    {
        // 页面级作用域：page_slug 为空的行=全站；带 page 参数时再叠加当前页片段
        $pageSlug = trim((string) input('get.page', ''));

        $rows = SiteJs::where('site_id', $this->site->id)
            ->where('status', 1)
            ->whereNull('delete_time')
            ->where(function ($query) use ($pageSlug) {
                $query->whereNull('page_slug')->whereOr('page_slug', '');
                if ($pageSlug !== '') {
                    $query->whereOr('page_slug', $pageSlug);
                }
            })
            ->order('sortid asc, id asc')
            ->select();

        $blocks = [];

        foreach ($rows as $row) {
            // 片段标题只用于源码定位；去掉会提前结束注释的字符
            $title = str_replace(['*/', "\r", "\n"], ['* /', ' ', ' '], (string) $row->title);
            $js    = trim((string) $row->content);

            if ($js === '') {
                continue;
            }

            $blockKey = trim((string) ($row->block_key ?? ''));
            $where    = $blockKey !== '' ? ' [block:' . $blockKey . ']' : '';

            $blocks[] = '/* ' . $title . $where . " */\n" . $js;
        }

        return response(implode("\n\n", $blocks), 200, [
            'Content-Type'           => 'application/javascript; charset=utf-8',
            'Cache-Control'          => 'no-cache, no-store, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
