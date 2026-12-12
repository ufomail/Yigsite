<?php
/**
 * 前台自定义 CSS 输出
 * ============================================================================
 * 职责：把站点在后台「CSS 管理」里维护的片段按 sortid 拼接，以 text/css 输出。
 * 为什么单独走一个 URL 而不是内联 <style>：
 *   ① 避免 CSS 里的 `</style>` 截断 HTML；
 *   ② 浏览器按样式表缓存/复用，不污染页面 HTML；
 *   ③ 保存后 `no-cache` 立即生效，不需要清模板缓存。
 * 站点上下文由 SiteResolver 中间件注入（Host 或调试 ?site=code）。
 *
 * @author guangtui
 */

namespace app\siteweb\controller;

use data\model\SiteCss;
use think\Response;

class Css extends Base
{
    /**
     * 输出当前站点的自定义 CSS
     *
     * @return Response
     */
    public function site(): Response
    {
        // 页面级作用域：page_slug 为空的行=全站；带 page 参数时再叠加当前页片段
        $pageSlug = trim((string) input('get.page', ''));

        $rows = SiteCss::where('site_id', $this->site->id)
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
            $css   = trim((string) $row->content);

            if ($css === '') {
                continue;
            }

            $blockKey = trim((string) ($row->block_key ?? ''));
            if ($blockKey !== '' && $pageSlug !== '') {
                // 区块级：用 @scope 限定到该区块锚点（现代浏览器支持）
                $selector = '@scope ([data-block-key="'
                    . str_replace(['\\', '"'], ['\\\\', '\\"'], $blockKey)
                    . '"])';
                $blocks[] = '/* ' . $title . " [block:" . $blockKey . "] */\n"
                    . $selector . " {\n" . $css . "\n}";
                continue;
            }

            $blocks[] = '/* ' . $title . " */\n" . $css;
        }

        return response(implode("\n\n", $blocks), 200, [
            'Content-Type'           => 'text/css; charset=utf-8',
            'Cache-Control'          => 'no-cache, no-store, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
