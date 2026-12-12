<?php
/**
 * api JS 管理接口（2026-12-02）
 * ============================================================================
 * 用途：给 AI Agent / 外部程序维护站点自定义 JS 片段，用于复刻交互
 * （tab、手风琴、轮播补丁、滚动显隐、埋点等）。
 *
 * 与 CSS 管理同构，但不做 `@scope`：
 *   · `page_slug` 空 = 全站；非空 = 当前页；
 *   · `block_key` 只写进编译注释做定位（JS 没有 CSS 那种作用域机制）；
 *   · 前台 `GET /Js/site?page=` 按 sortid 拼接输出；
 *   · 保存后清整页缓存，并靠 `jsUrl()` 的版本号让浏览器取新脚本。
 *
 * 路由总览（前缀 /api）：
 *   GET    /sites/{site}/js             片段列表
 *   POST   /sites/{site}/js             新建片段
 *   GET    /sites/{site}/js/compiled    编译结果（?page=about|category|detail|search）
 *   GET    /js/{id}                     片段详情
 *   PUT    /js/{id}                     修改片段
 *   DELETE /js/{id}                     软删除片段
 *   POST   /js/validate                 只校验 JS 结构（不执行）
 *
 * @author guangtui
 */

namespace app\api\controller;

use app\api\service\SiteApiService;
use data\model\SiteBlock;
use data\model\SiteBlockPlacement;
use data\model\SiteJs;
use data\model\SitePage;
use data\service\SiteJsService;
use think\exception\ValidateException;

class Js extends Api
{
    /** 没有 site_page 记录、但前台会输出 js_url 的伪页面 */
    private const PSEUDO_PAGES = ['category', 'detail', 'search'];

    /**
     * JS 片段列表
     *
     * GET /api/sites/{site}/js?page_slug=about&status=1
     *
     * @return \think\response\Json
     */
    public function index()
    {
        return $this->run(function () {
            $site  = $this->siteOrFail($this->str('site'));
            $query = SiteJs::where('site_id', (int) $site->id)->whereNull('delete_time');

            if ($this->str('page_slug') !== '') {
                $query->where('page_slug', $this->str('page_slug'));
            }
            if ($this->str('status') !== '') {
                $query->where('status', $this->int('status'));
            }

            $rows = $query->order('sortid asc, id asc')->select()->toArray();

            return $this->ok(['rows' => $rows, 'total' => count($rows)]);
        });
    }

    /**
     * 新建 JS 片段
     *
     * POST /api/sites/{site}/js
     * Body: {"title":"首页轮播补丁","page_slug":"home","block_key":"hero-carousel",
     *        "status":1,"sortid":10,"content":"document.addEventListener(...)"}
     *
     * @return \think\response\Json
     */
    public function create()
    {
        return $this->run(function () {
            $site = $this->siteOrFail($this->str('site'));
            [$data, $warnings] = $this->buildJsData((int) $site->id, $this->input(), null);

            $id = SiteJsService::add($data);
            SiteApiService::purgeCache((int) $site->id);

            return $this->ok([
                'js'       => SiteJs::find($id)->toArray(),
                'warnings' => $warnings,
            ], 'JS 片段已创建');
        });
    }

    /**
     * JS 片段详情
     *
     * GET /api/js/{id}
     *
     * @return \think\response\Json
     */
    public function read()
    {
        return $this->run(function () {
            $row = SiteJs::where('id', $this->int('id'))->whereNull('delete_time')->find();
            if (!$row) {
                throw new \RuntimeException('JS 片段不存在或已删除');
            }
            // 站点级授权：JS 片段没有 site 参数，按行内 site_id 校验
            $this->guardSite((int) $row->site_id);

            return $this->ok(['js' => $row->toArray()]);
        });
    }

    /**
     * 修改 JS 片段
     *
     * PUT /api/js/{id}
     *
     * @return \think\response\Json
     */
    public function update()
    {
        return $this->run(function () {
            $row = SiteJs::where('id', $this->int('id'))->whereNull('delete_time')->find();
            if (!$row) {
                throw new \RuntimeException('JS 片段不存在或已删除');
            }
            // 站点级授权：JS 片段没有 site 参数，按行内 site_id 校验
            $this->guardSite((int) $row->site_id);

            [$data, $warnings] = $this->buildJsData((int) $row->site_id, $this->input(), $row);
            $data['id'] = (int) $row->id;
            SiteJsService::update($data);
            SiteApiService::purgeCache((int) $row->site_id);

            return $this->ok([
                'js'       => SiteJs::find((int) $row->id)->toArray(),
                'warnings' => $warnings,
            ], 'JS 片段已更新');
        });
    }

    /**
     * 软删除 JS 片段
     *
     * DELETE /api/js/{id}
     *
     * @return \think\response\Json
     */
    public function delete()
    {
        return $this->run(function () {
            $row = SiteJs::where('id', $this->int('id'))->whereNull('delete_time')->find();
            if (!$row) {
                throw new \RuntimeException('JS 片段不存在或已删除');
            }
            // 站点级授权：JS 片段没有 site 参数，按行内 site_id 校验
            $this->guardSite((int) $row->site_id);
            $row->delete();
            SiteApiService::purgeCache((int) $row->site_id);

            return $this->ok(null, 'JS 片段已删除');
        });
    }

    /**
     * 编译站点 JS（预览）
     *
     * GET /api/sites/{site}/js/compiled?page=about
     *
     * page 允许真实页面 slug，也允许 category/detail/search 这类伪页面。
     *
     * @return \think\response\Json
     */
    public function compiled()
    {
        return $this->run(function () {
            $site = $this->siteOrFail($this->str('site'));
            $page = trim($this->str('page'));

            if ($page !== '' && !$this->pageScopeExists((int) $site->id, $page)) {
                throw new ValidateException('页面不存在：' . $page);
            }

            $result = SiteApiService::compileJs((int) $site->id, $page);
            $jsUrl  = (string) (SiteApiService::siteUrls($site)['js'] ?? '/Js/site');
            $sep    = str_contains($jsUrl, '?') ? '&' : '?';
            $result['url'] = $jsUrl . ($page !== '' ? $sep . 'page=' . rawurlencode($page) : '');

            return $this->ok($result);
        });
    }

    /**
     * 只校验 JS 结构（不执行代码）
     *
     * POST /api/js/validate
     * Body: {"content":"..."}
     *
     * @return \think\response\Json
     */
    public function validate()
    {
        return $this->run(function () {
            $js = (string) ($this->input()['content'] ?? '');
            $result = SiteApiService::validateJs($js);

            return $this->ok($result, $result['ok'] ? '结构检查通过' : '结构检查未通过');
        });
    }

    // =====================================================================
    // 内部
    // =====================================================================

    /**
     * 组装 JS 片段字段
     *
     * @param int         $siteId
     * @param array       $in
     * @param SiteJs|null $existing
     * @return array{0:array,1:string[]} [data, warnings]
     */
    private function buildJsData(int $siteId, array $in, ?SiteJs $existing = null): array
    {
        $title = array_key_exists('title', $in) ? trim((string) $in['title']) : ($existing ? (string) $existing->title : '');
        if ($title === '') {
            throw new ValidateException('脚本名称不能为空');
        }
        if (mb_strlen($title) > 100) {
            throw new ValidateException('脚本名称最长 100 个字符');
        }

        $content = array_key_exists('content', $in) ? (string) $in['content'] : ($existing ? (string) $existing->content : '');
        if (trim($content) === '') {
            throw new ValidateException('脚本代码不能为空');
        }
        $check = SiteApiService::validateJs($content);
        if (!$check['ok']) {
            throw new ValidateException('JS 结构检查未通过：' . implode('；', $check['errors']));
        }

        $pageSlug = array_key_exists('page_slug', $in)
            ? trim((string) $in['page_slug'])
            : ($existing ? (string) $existing->page_slug : '');
        if ($pageSlug !== '') {
            $pageSlug = SiteApiService::normalizeSlug($pageSlug);
            if (!$this->pageScopeExists($siteId, $pageSlug)) {
                throw new ValidateException('页面标识不存在：' . $pageSlug . '（留空=全站；也可用 category/detail/search）');
            }
        }

        $blockKey = array_key_exists('block_key', $in)
            ? trim((string) $in['block_key'])
            : ($existing ? (string) $existing->block_key : '');
        if ($blockKey !== '') {
            if ($pageSlug === '') {
                throw new ValidateException('填写区块标识前请先填写页面标识');
            }
            if (!in_array($pageSlug, self::PSEUDO_PAGES, true)) {
                $page = SitePage::where('site_id', $siteId)->where('slug', $pageSlug)->whereNull('delete_time')->find();
                // 区块可能通过放置关系复用在本页（旧 page_id 未必等于本页），两种都认
                $block = SiteBlock::where('site_id', $siteId)->where('block_key', $blockKey)->whereNull('delete_time')->find();
                $placed = ($block && $page)
                    ? SiteBlockPlacement::where('block_id', (int) $block->id)
                        ->where('page_id', (int) $page->id)
                        ->whereNull('delete_time')
                        ->find()
                    : null;
                if (!$block || !$page || ((int) $block->page_id !== (int) $page->id && !$placed)) {
                    throw new ValidateException('区块标识不存在于该页面：' . $blockKey);
                }
            }
        }

        return [[
            'site_id'   => $siteId,
            'title'     => $title,
            'content'   => $content,
            'page_slug' => $pageSlug,
            'block_key' => $blockKey,
            'status'    => array_key_exists('status', $in) ? ((int) $in['status'] ? 1 : 0) : ($existing ? (int) $existing->status : 1),
            'sortid'    => array_key_exists('sortid', $in) ? (int) $in['sortid'] : ($existing ? (int) $existing->sortid : 0),
        ], $check['warnings']];
    }

    /**
     * 页面作用域是否存在（真实页面或伪页面）
     *
     * @param int    $siteId
     * @param string $slug
     * @return bool
     */
    private function pageScopeExists(int $siteId, string $slug): bool
    {
        if (in_array($slug, self::PSEUDO_PAGES, true)) {
            return true;
        }

        return (bool) SitePage::where('site_id', $siteId)->where('slug', $slug)->whereNull('delete_time')->find();
    }
}
