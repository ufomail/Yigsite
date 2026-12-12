<?php
/**
 * api 页面与布局接口
 * ============================================================================
 * 页面是"壳"（标题/slug/骨架/SEO），布局是"区块放在哪"（放置关系）。
 * 两者分开维护，但都通过本控制器落地，避免调用方在"页面"和"区块"之间来回跳。
 *
 * 路由总览（前缀 /api）：
 *   GET    /sites/{site}/pages            页面列表
 *   POST   /sites/{site}/pages            新建页面
 *   GET    /pages/{id}                    页面详情（含放置树）
 *   PUT    /pages/{id}                    修改页面
 *   DELETE /pages/{id}                    软删除（首页需 force=1）
 *   POST   /pages/{id}/publish            发布
 *   POST   /pages/{id}/unpublish          下线
 *   GET    /pages/{id}/layout             布局（区域树 + 区块池）
 *   PUT    /pages/{id}/layout             保存布局（整页前序数组）
 *   POST   /pages/{id}/blocks             新建区块并放到本页（一步到位）
 *   POST   /pages/{id}/duplicate          复制页面（共享区块，仅复制放置）
 *
 * @author guangtui
 */

namespace app\api\controller;

use app\admin\service\SiteBlockService as AdminBlockService;
use app\api\service\SiteApiService;
use data\model\SiteBlock;
use data\model\SiteBlockPlacement;
use data\model\SitePage;
use data\service\SitePageService;
use think\exception\ValidateException;

class Page extends Api
{
    /**
     * 页面列表
     *
     * GET /api/sites/{site}/pages?status=1&is_home=1&keyword=about
     *
     * @return \think\response\Json
     */
    public function index()
    {
        return $this->run(function () {
            $site = $this->siteOrFail($this->str('site'));
            $rows = SiteApiService::pageList((int) $site->id, [
                'status'  => $this->str('status'),
                'is_home' => $this->str('is_home'),
                'keyword' => $this->str('keyword'),
            ]);

            foreach ($rows as &$row) {
                $row['url'] = '/p/' . $row['slug'];
            }
            unset($row);

            return $this->ok(['rows' => $rows, 'total' => count($rows)]);
        });
    }

    /**
     * 新建页面
     *
     * POST /api/sites/{site}/pages
     * Body: {"title":"关于我们","slug":"about","layout_key":"default","is_home":0,
     *        "status":1,"seo_title":"","seo_description":""}
     *
     * @return \think\response\Json
     */
    public function create()
    {
        return $this->run(function () {
            $site = $this->siteOrFail($this->str('site'));
            $data = $this->input();

            $title = trim((string) ($data['title'] ?? ''));
            if ($title === '') {
                throw new ValidateException('页面标题不能为空');
            }
            if (mb_strlen($title) > 100) {
                throw new ValidateException('页面标题最长 100 个字符');
            }
            $slug = SiteApiService::normalizeSlug((string) ($data['slug'] ?? ''));
            $layout = trim((string) ($data['layout_key'] ?? 'default')) ?: 'default';
            if (!isset(SiteApiService::layouts()[$layout])) {
                throw new ValidateException('骨架不存在：' . $layout);
            }

            $isHome = (int) ($data['is_home'] ?? 0) === 1;

            // 默认用途（2026-12-03，三层继承）：留空=普通页面；每站每种用途只保留一页
            $defaultScope = trim((string) ($data['default_scope'] ?? ''));
            if ($defaultScope !== '' && !isset(SiteApiService::DEFAULT_SCOPES[$defaultScope])) {
                throw new ValidateException('default_scope 只能是：site / channel / detail / page（留空=普通页面）');
            }

            $row = [
                'site_id'         => (int) $site->id,
                'title'           => $title,
                'slug'            => $slug,
                'layout_key'      => $layout,
                'is_home'         => $isHome ? 1 : 0,
                'default_scope'   => $defaultScope,
                'status'          => isset($data['status']) ? (int) $data['status'] : 1,
                'sortid'          => (int) ($data['sortid'] ?? 0),
                'seo_title'       => trim((string) ($data['seo_title'] ?? '')),
                'seo_keywords'    => trim((string) ($data['seo_keywords'] ?? '')),
                'seo_description' => trim((string) ($data['seo_description'] ?? '')),
            ];

            $pageId = SitePageService::add($row);
            if ($isHome) {
                SitePage::where('site_id', (int) $site->id)->where('id', '<>', $pageId)->update(['is_home' => 0]);
            }
            // 同用途旧页的清理由数据模型 `SitePage::onAfterWrite()` 统一处理（2026-12-03），
            // 后台表单 / API / 蓝图三条写入链路共用一处，不在这里重复。

            $page = SitePage::find($pageId);
            SiteApiService::publish($site, $this->userId());

            return $this->ok(['page' => SiteApiService::pageDetail($page)], '页面已创建');
        });
    }

    /**
     * 页面详情
     *
     * GET /api/pages/{id}
     *
     * @return \think\response\Json
     */
    public function read()
    {
        return $this->run(function () {
            $page = $this->pageOrFail($this->int('id'));

            return $this->ok(SiteApiService::pageDetail($page));
        });
    }

    /**
     * 修改页面
     *
     * PUT /api/pages/{id}
     *
     * @return \think\response\Json
     */
    public function update()
    {
        return $this->run(function () {
            $page = $this->pageOrFail($this->int('id'));
            $in   = $this->input();

            $allowed = [
                'title', 'slug', 'layout_key', 'is_home', 'default_scope', 'status', 'sortid',
                'seo_title', 'seo_keywords', 'seo_description',
            ];
            $patch = [];
            foreach ($allowed as $field) {
                if (array_key_exists($field, $in)) {
                    $patch[$field] = is_string($in[$field]) ? trim($in[$field]) : $in[$field];
                }
            }
            if ($patch === []) {
                throw new ValidateException('没有可更新的字段');
            }
            if (array_key_exists('slug', $patch)) {
                $patch['slug'] = SiteApiService::normalizeSlug((string) $patch['slug']);
            }
            if (array_key_exists('layout_key', $patch)
                && !isset(SiteApiService::layouts()[(string) $patch['layout_key']])) {
                throw new ValidateException('骨架不存在：' . $patch['layout_key']);
            }
            // 默认用途（2026-12-03，三层继承）：留空=普通页面
            if (array_key_exists('default_scope', $patch)) {
                $scope = trim((string) $patch['default_scope']);
                if ($scope !== '' && !isset(SiteApiService::DEFAULT_SCOPES[$scope])) {
                    throw new ValidateException('default_scope 只能是：site / channel / detail / page（留空=普通页面）');
                }
                $patch['default_scope'] = $scope;
            }

            $patch['id']      = (int) $page->id;
            // 数据层 update 的唯一性校验需要 site_id + slug 上下文；不带 site_id 会退化成
            // “site_id = NULL” 的空查询，唯一约束形同虚设。
            $patch['site_id'] = (int) $page->site_id;
            SitePageService::update($patch);

            if (array_key_exists('is_home', $patch) && (int) $patch['is_home'] === 1) {
                SitePage::where('site_id', (int) $page->site_id)
                    ->where('id', '<>', (int) $page->id)
                    ->update(['is_home' => 0]);
            }
            // 同用途旧页的清理由数据模型 `SitePage::onAfterWrite()` 统一处理（2026-12-03）

            $page = SitePage::find((int) $page->id);
            SiteApiService::publish(\data\model\Site::find((int) $page->site_id), $this->userId());

            return $this->ok(['page' => SiteApiService::pageDetail($page)], '页面已更新');
        });
    }

    /**
     * 软删除页面
     *
     * DELETE /api/pages/{id}?force=1
     *
     * 首页（is_home=1）默认拒绝删除；确需删除时传 `force=1`（删完记得给站点指定新首页）。
     *
     * @return \think\response\Json
     */
    public function delete()
    {
        return $this->run(function () {
            $page = $this->pageOrFail($this->int('id'));

            if ((int) $page->is_home === 1 && !$this->bool('force', false)) {
                throw new ValidateException('这是首页，删除会导致站点无首页；如确需删除请传 force=1，并另设首页');
            }

            // 关键：`cascade=false`。页面删除只应解除"本页的放置"，
            // 不能按 `site_block.page_id` 级联删区块 —— 区块可能被其它页面复用，
            // 级联会把别页正在用的区块一起软删（一对多模型下这是最隐蔽的连带故障）。
            SitePageService::delete((string) $page->id, false);
            // 放置关系不在页面删除的级联里，一并软删，避免留下孤儿放置
            SiteBlockPlacement::where('page_id', (int) $page->id)->update(['delete_time' => time()]);
            SiteApiService::purgeCache((int) $page->site_id);

            return $this->ok(null, '页面已移入回收站');
        });
    }

    /**
     * 发布页面
     *
     * POST /api/pages/{id}/publish
     *
     * @return \think\response\Json
     */
    public function publish()
    {
        return $this->run(function () {
            $page = $this->pageOrFail($this->int('id'));
            $page->save(['status' => 1, 'update_time' => time()]);
            SiteApiService::purgeCache((int) $page->site_id);

            return $this->ok(['page' => SiteApiService::pageDetail($page)], '页面已发布');
        });
    }

    /**
     * 下线页面
     *
     * POST /api/pages/{id}/unpublish
     *
     * @return \think\response\Json
     */
    public function unpublish()
    {
        return $this->run(function () {
            $page = $this->pageOrFail($this->int('id'));
            if ((int) $page->is_home === 1) {
                throw new ValidateException('首页不能下线；如需停站请停用整个站点');
            }
            $page->save(['status' => 0, 'update_time' => time()]);
            SiteApiService::purgeCache((int) $page->site_id);

            return $this->ok(['page' => SiteApiService::pageDetail($page)], '页面已下线');
        });
    }

    /**
     * 读取页面布局（区域树 + 区块池）
     *
     * GET /api/pages/{id}/layout
     *
     * @return \think\response\Json
     */
    public function layout()
    {
        return $this->run(function () {
            $page = $this->pageOrFail($this->int('id'));

            return $this->ok(SiteApiService::pageLayout((int) $page->id, (int) $page->site_id));
        });
    }

    /**
     * 保存页面布局
     *
     * PUT /api/pages/{id}/layout
     * Body: {
     *   "items": [
     *     {"block_id":12,"region":"main","parent_id":0},
     *     {"block_id":0,"temp_id":"new1","node_type":"layout","layout_type":"grid",
     *      "cols":2,"region":"main","parent_id":0,"title":"两栏"},
     *     {"block_id":13,"region":"main","parent_id":"new:new1"}
     *   ],
     *   "removed": [9]
     * }
     *
     * 语义与后台「区块编排」完全一致：未出现在 items/removed 的放置**原样保留**
     * （骨架不显示的区域不会因为一次保存被清空）。
     *
     * @return \think\response\Json
     */
    public function saveLayout()
    {
        return $this->run(function () {
            $page = $this->pageOrFail($this->int('id'));
            $in   = $this->input();

            if (!array_key_exists('items', $in) || !is_array($in['items'])) {
                throw new ValidateException('items 必须是数组（页面上的区块前序列表）');
            }
            $items   = $this->normalizeItems($in['items']);
            $removed = isset($in['removed']) && is_array($in['removed']) ? $in['removed'] : [];

            $result = SiteApiService::saveLayout((int) $page->id, (int) $page->site_id, $items, $removed);
            SiteApiService::purgeCache((int) $page->site_id);

            $layout = SiteApiService::pageLayout((int) $page->id, (int) $page->site_id);

            return $this->ok([
                'saved'  => $result,
                'layout' => $layout,
            ], '布局已保存');
        });
    }

    /**
     * 新建区块并放到本页（一步到位）
     *
     * POST /api/pages/{id}/blocks
     * Body: {
     *   "block_type":"hero",
     *   "block_key":"hero-home",           // 可空，自动生成
     *   "title":"首屏",
     *   "region":"main",
     *   "parent_id":0,
     *   "sortid":10,
     *   "config":{"eyebrow":"…","title":"…","subtitle":"…"},
     *   "status":1
     * }
     *
     * @return \think\response\Json
     */
    public function addBlock()
    {
        return $this->run(function () {
            $page = $this->pageOrFail($this->int('id'));
            $site = \data\model\Site::find((int) $page->site_id);

            $type   = $this->str('block_type');
            $region = $this->str('region', 'main') ?: 'main';
            if ($type === '') {
                throw new ValidateException('block_type 不能为空');
            }
            if (!in_array($region, SiteApiService::REGIONS, true)) {
                throw new ValidateException('region 只能是：' . implode(' / ', SiteApiService::REGIONS));
            }

            $config = $this->arr('config');
            [$config, $warnings] = SiteApiService::validateBlockConfig($type, $config);

            $blockKey = $this->str('block_key');
            if ($blockKey === '') {
                $blockKey = $type . '-' . substr(md5(uniqid('', true)), 0, 6);
            }
            $this->assertBlockKeyFree((int) $page->site_id, $blockKey);

            $parentId = (int) $this->str('parent_id', '0');
            if ($parentId > 0) {
                $parent = SiteBlock::where('id', $parentId)->where('site_id', (int) $page->site_id)->find();
                if (!$parent) {
                    throw new ValidateException('父级区块不存在或不属于当前站点');
                }
            }

            // 未显式给 sortid 时追加到本区域末尾（默认 10 会与已有区块并列，顺序靠 id 兜底，
            // 对 Agent 来说不可预测；按"当前最大 +10"最稳）
            $sortid = $this->int('sortid', 0);
            if ($sortid <= 0) {
                $max = (int) SiteBlockPlacement::where('page_id', (int) $page->id)
                    ->where('region', $region)
                    ->where('parent_id', $parentId)
                    ->whereNull('delete_time')
                    ->max('sortid');
                $sortid = $max + 10;
            }

            $data = [
                'site_id'    => (int) $page->site_id,
                'page_id'    => (int) $page->id,
                'parent_id'  => $parentId,
                'region'     => $region,
                'node_type'  => 'block',
                'block_type' => $type,
                'block_key'  => $blockKey,
                'title'      => $this->str('title'),
                'config'     => SiteApiService::encodeConfig($config),
                'sortid'     => $sortid,
                'status'     => $this->int('status', 1) ? 1 : 0,
            ];

            $blockId = AdminBlockService::add($data);
            $block   = SiteBlock::find($blockId);
            SiteApiService::publish($site, $this->userId());

            return $this->ok([
                'block'    => SiteApiService::blockDetail($block),
                'warnings' => $warnings,
            ], '区块已创建并放到本页');
        });
    }

    /**
     * 复制页面（只复制放置关系，区块本体共享）
     *
     * POST /api/pages/{id}/duplicate
     * Body: {"slug":"about-copy","title":"关于我们（副本）"}
     *
     * @return \think\response\Json
     */
    public function duplicate()
    {
        return $this->run(function () {
            $page = $this->pageOrFail($this->int('id'));
            $in   = $this->input();

            $slug  = SiteApiService::normalizeSlug((string) ($in['slug'] ?? ($page->slug . '-copy')));
            $title = trim((string) ($in['title'] ?? ($page->title . '（副本）')));

            $newId = SitePageService::add([
                'site_id'         => (int) $page->site_id,
                'title'           => $title,
                'slug'            => $slug,
                'layout_key'      => (string) $page->layout_key,
                'is_home'         => 0,
                'status'          => 0,   // 副本先草稿，确认后再发布
                'sortid'          => (int) $page->sortid,
                'seo_title'       => (string) $page->seo_title,
                'seo_keywords'    => (string) $page->seo_keywords,
                'seo_description' => (string) $page->seo_description,
            ]);

            $placements = SiteBlockPlacement::where('page_id', (int) $page->id)
                ->whereNull('delete_time')
                ->order('sortid asc, id asc')
                ->select()
                ->toArray();

            foreach ($placements as $placement) {
                SiteBlockPlacement::create([
                    'block_id'  => (int) $placement['block_id'],
                    'page_id'   => (int) $newId,
                    'region'    => (string) $placement['region'],
                    'parent_id' => (int) $placement['parent_id'],
                    'sortid'    => (int) $placement['sortid'],
                    'status'    => (int) $placement['status'],
                ]);
            }

            SiteApiService::purgeCache((int) $page->site_id);

            return $this->ok([
                'page'         => SiteApiService::pageDetail(SitePage::find($newId)),
                'placements'   => count($placements),
                'note'         => '副本共享原页面的区块；需要独立内容时请用蓝图导出后修改 block_key 再导入',
            ], '页面已复制（草稿）');
        });
    }

    /**
     * 页面存在性
     *
     * @param int $id
     * @return SitePage
     * @throws \RuntimeException
     */
    private function pageOrFail(int $id): SitePage
    {
        if ($id <= 0) {
            throw new ValidateException('页面 id 不能为空');
        }
        $page = SitePage::where('id', $id)->whereNull('delete_time')->find();
        if (!$page) {
            throw new \RuntimeException('页面不存在或已删除：' . $id);
        }
        // 站点级授权：页面没有 site 参数，必须按行内 site_id 校验（读/写等级按当前动作自动判定）
        $this->guardSite((int) $page->site_id);

        return $page;
    }

    /**
     * 归一化布局 items：只保留后台编排接口认识的键，避免脏字段透传
     *
     * @param array $items
     * @return array
     */
    private function normalizeItems(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new ValidateException('items 的每一项必须是对象');
            }
            $row = [
                'block_id'    => (int) ($item['block_id'] ?? 0),
                'temp_id'     => trim((string) ($item['temp_id'] ?? '')),
                'region'      => trim((string) ($item['region'] ?? 'main')),
                'parent_id'   => $item['parent_id'] ?? 0,
                'node_type'   => trim((string) ($item['node_type'] ?? '')),
                'layout_type' => trim((string) ($item['layout_type'] ?? '')),
                'cols'        => (int) ($item['cols'] ?? 0),
                'title'       => trim((string) ($item['title'] ?? '')),
            ];
            $out[] = $row;
        }

        return $out;
    }

    /**
     * 区块标识查重（同一站点内唯一，CSS 的 block_key 作用域依赖它）
     *
     * @param int    $siteId
     * @param string $blockKey
     * @return void
     * @throws ValidateException
     */
    private function assertBlockKeyFree(int $siteId, string $blockKey): void
    {
        if (mb_strlen($blockKey) > 64) {
            throw new ValidateException('区块标识最长 64 个字符');
        }
        $exists = SiteBlock::where('site_id', $siteId)->where('block_key', $blockKey)->whereNull('delete_time')->find();
        if ($exists) {
            throw new ValidateException('区块标识已被占用：' . $blockKey . '（同一站点内需唯一）');
        }
    }
}
