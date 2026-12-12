<?php
/**
 * api 内容接口
 * ============================================================================
 * "内容"= 案例 / 新闻 / 单页 / 产品 / 服务 / 活动 / 资料 / 招聘 / 团队 / 公告…
 * 类型清单与频道页由 `app/sys/config/sitecontent.php` 单一事实源决定，
 * 本控制器不硬编码类型编号。
 *
 * 内容的三条上线规则（与前台渲染一致）：
 *   1. `status=1` 才可见；
 *   2. `publish_at` 为空或 <= 当前时间才可见（到点自动出现，不需要定时任务）；
 *   3. `slug` 必须符合 `[a-z0-9][a-z0-9_-]*`，因为前台路由是 `/c/{slug}`。
 *
 * 路由总览（前缀 /api）：
 *   GET    /sites/{site}/contents          内容列表（分页）
 *   POST   /sites/{site}/contents          新建内容
 *   GET    /contents/{id}                  内容详情
 *   PUT    /contents/{id}                  修改内容
 *   DELETE /contents/{id}                  软删除
 *   POST   /contents/{id}/publish          发布
 *   POST   /contents/{id}/unpublish        下线
 *   POST   /sites/{site}/contents/batch    批量（create/update/publish/unpublish/delete）
 *   POST   /sites/{site}/contents/import   批量导入（材料分拆后的落库入口，支持 dry_run）
 *   GET    /sites/{site}/contents/export   导出（供备份/迁移/AI 再加工）
 *   GET    /sites/{site}/categories        分类树
 *   POST   /sites/{site}/categories        新建分类
 *   PUT    /categories/{id}                修改分类
 *   DELETE /categories/{id}                删除分类（子分类存在时拒绝）
 *
 * @author guangtui
 */

namespace app\api\controller;

use app\api\service\SiteApiService;
use data\model\Site;
use data\model\SiteContent;
use data\model\SiteContentCategory;
use data\service\SiteContentCategoryService;
use data\service\SiteContentService;
use think\exception\ValidateException;

class Content extends Api
{
    /**
     * 内容列表
     *
     * GET /api/sites/{site}/contents?type=1&category_id=2&status=1&keyword=案例&page=1&limit=20
     *
     * @return \think\response\Json
     */
    public function index()
    {
        return $this->run(function () {
            $site = $this->siteOrFail($this->str('site'));
            [$page, $limit] = $this->pageParams();

            $data = SiteApiService::contentList((int) $site->id, [
                'type'        => $this->str('type'),
                'category_id' => $this->str('category_id'),
                'status'      => $this->str('status'),
                'keyword'     => $this->str('keyword'),
                'due'         => $this->str('due'),
            ], $page, $limit);

            foreach ($data['rows'] as &$row) {
                $row = $this->decorate($row);
            }
            unset($row);

            return $this->paginate($data['rows'], $data['total'], $page, $limit);
        });
    }

    /**
     * 新建内容
     *
     * POST /api/sites/{site}/contents
     * Body: {
     *   "type":1, "title":"…", "slug":"case-001", "summary":"…", "body":"<p>…</p>",
     *   "cover":"/uploads/...", "category_id":2, "status":1, "publish_at":"2026-12-20 10:00:00",
     *   "rating":5, "client":"…", "result":"…", "source":"…", "author":"…", "sortid":10
     * }
     *
     * @return \think\response\Json
     */
    public function create()
    {
        return $this->run(function () {
            $site = $this->siteOrFail($this->str('site'));
            $row  = $this->persistCreate($site, $this->input());

            return $this->ok(['content' => $row], '内容已创建');
        });
    }

    /**
     * 内容详情
     *
     * GET /api/contents/{id}
     *
     * @return \think\response\Json
     */
    public function read()
    {
        return $this->run(function () {
            $content = $this->contentOrFail($this->int('id'));

            return $this->ok(['content' => $this->decorate($content->toArray())]);
        });
    }

    /**
     * 修改内容
     *
     * PUT /api/contents/{id}
     *
     * @return \think\response\Json
     */
    public function update()
    {
        return $this->run(function () {
            $content = $this->contentOrFail($this->int('id'));
            $row     = $this->persistUpdate($content, $this->input());

            return $this->ok(['content' => $row], '内容已更新');
        });
    }

    /**
     * 软删除内容
     *
     * DELETE /api/contents/{id}
     *
     * @return \think\response\Json
     */
    public function delete()
    {
        return $this->run(function () {
            $content = $this->contentOrFail($this->int('id'));
            SiteContentService::delete((string) $content->id);
            SiteApiService::purgeCache((int) $content->site_id);

            return $this->ok(null, '内容已移入回收站');
        });
    }

    /**
     * 发布内容
     *
     * POST /api/contents/{id}/publish
     * Body 可传 publish_at（到点发布）。
     *
     * @return \think\response\Json
     */
    public function publish()
    {
        return $this->run(function () {
            $content = $this->contentOrFail($this->int('id'));
            $data = ['status' => 1, 'update_time' => time()];
            if (array_key_exists('publish_at', $this->input())) {
                $data['publish_at'] = $this->normalizePublishAt($this->input()['publish_at']);
            }
            $content->save($data);
            SiteApiService::purgeCache((int) $content->site_id);

            return $this->ok(['content' => $this->decorate($content->toArray())], '内容已发布');
        });
    }

    /**
     * 下线内容
     *
     * POST /api/contents/{id}/unpublish
     *
     * @return \think\response\Json
     */
    public function unpublish()
    {
        return $this->run(function () {
            $content = $this->contentOrFail($this->int('id'));
            $content->save(['status' => 0, 'update_time' => time()]);
            SiteApiService::purgeCache((int) $content->site_id);

            return $this->ok(['content' => $this->decorate($content->toArray())], '内容已下线');
        });
    }

    /**
     * 批量操作
     *
     * POST /api/sites/{site}/contents/batch
     * Body: {"action":"create|update|publish|unpublish|delete","items":[{...},{...}]}
     *
     * 逐条执行，返回每条结果；单条失败不影响其它条（适合 Agent 分批写入时定位问题）。
     *
     * @return \think\response\Json
     */
    public function batch()
    {
        return $this->run(function () {
            $site   = $this->siteOrFail($this->str('site'));
            $action = $this->str('action', 'create');
            $items  = $this->arr('items');

            if ($items === []) {
                throw new ValidateException('items 不能为空');
            }
            if (!in_array($action, ['create', 'update', 'publish', 'unpublish', 'delete'], true)) {
                throw new ValidateException('action 只能是 create/update/publish/unpublish/delete');
            }

            $results = [];
            $okCount = 0;
            foreach ($items as $index => $item) {
                if (!is_array($item)) {
                    $results[] = ['index' => $index, 'ok' => false, 'msg' => '条目必须是对象'];
                    continue;
                }
                try {
                    if ($action === 'create') {
                        $row = $this->persistCreate($site, $item);
                        $results[] = ['index' => $index, 'ok' => true, 'id' => (int) $row['id'], 'slug' => $row['slug']];
                    } else {
                        $id = (int) ($item['id'] ?? 0);
                        $content = $this->contentOrFail($id);
                        if ((int) $content->site_id !== (int) $site->id) {
                            throw new ValidateException('内容不属于当前站点');
                        }
                        if ($action === 'update') {
                            $row = $this->persistUpdate($content, $item);
                            $results[] = ['index' => $index, 'ok' => true, 'id' => (int) $row['id']];
                        } elseif ($action === 'delete') {
                            SiteContentService::delete((string) $content->id);
                            $results[] = ['index' => $index, 'ok' => true, 'id' => (int) $content->id];
                        } else {
                            $statusData = ['status' => $action === 'publish' ? 1 : 0, 'update_time' => time()];
                            if ($action === 'publish' && array_key_exists('publish_at', $item)) {
                                $statusData['publish_at'] = $this->normalizePublishAt($item['publish_at']);
                            }
                            $content->save($statusData);
                            $results[] = ['index' => $index, 'ok' => true, 'id' => (int) $content->id, 'status' => $action === 'publish' ? 1 : 0];
                        }
                    }
                    $okCount++;
                } catch (\Throwable $e) {
                    $results[] = ['index' => $index, 'ok' => false, 'msg' => $e->getMessage()];
                }
            }

            SiteApiService::purgeCache((int) $site->id);

            return $this->ok([
                'action'  => $action,
                'total'   => count($items),
                'ok'      => $okCount,
                'failed'  => count($items) - $okCount,
                'results' => $results,
            ], '批量操作完成');
        });
    }

    /**
     * 批量导入（材料分拆 → 内容落库）
     *
     * POST /api/sites/{site}/contents/import
     * Body: {
     *   "dry_run": 1,
     *   "mode": "upsert",                  // upsert=同 slug 更新；create=只新建
     *   "categories": [{"name":"制造业","slug":"manufacturing","content_type":1}],
     *   "items": [{"type":1,"title":"…","slug":"…","category_slug":"manufacturing", ...}]
     * }
     *
     * 返回每条结果（created/updated/skipped/failed）与汇总，**不因单条失败中断**。
     *
     * @return \think\response\Json
     */
    public function import()
    {
        return $this->run(function () {
            $site    = $this->siteOrFail($this->str('site'));
            $siteId  = (int) $site->id;
            $dryRun  = $this->bool('dry_run', false);
            $mode    = $this->str('mode', 'upsert');
            $items   = $this->arr('items');
            $cats    = $this->arr('categories');

            if ($items === [] && $cats === []) {
                throw new ValidateException('items 与 categories 至少传一个');
            }

            $summary = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0];
            $results = [];

            // 1) 分类先落库（内容要用 category_slug 引用）
            $catMap = [];
            foreach (SiteContentCategory::where('site_id', $siteId)->whereNull('delete_time')->select()->toArray() as $cat) {
                $catMap[(string) $cat['slug']] = $cat;
            }
            // 展平嵌套分类：父在前、子在后；子分类用 parent_slug 引用父级
            $flatCats = [];
            $walkCats = static function (array $items, string $parentSlug = '') use (&$walkCats, &$flatCats): void {
                foreach ($items as $item) {
                    if (!is_array($item)) {
                        $flatCats[] = ['data' => $item, 'parent_slug' => $parentSlug];
                        continue;
                    }
                    $slug = trim((string) ($item['slug'] ?? ''));
                    $flatCats[] = ['data' => $item, 'parent_slug' => $parentSlug];
                    if (!empty($item['children']) && is_array($item['children'])) {
                        $walkCats($item['children'], $slug);
                    }
                }
            };
            $walkCats($cats);

            foreach ($flatCats as $index => $flat) {
                $cat = $flat['data'];
                if (!is_array($cat)) {
                    $results[] = ['kind' => 'category', 'index' => $index, 'ok' => false, 'msg' => '分类必须是对象'];
                    $summary['failed']++;
                    continue;
                }
                try {
                    $slug = SiteApiService::normalizeSlug((string) ($cat['slug'] ?? ''));
                    $name = trim((string) ($cat['name'] ?? ''));
                    if ($name === '') {
                        throw new ValidateException('分类名称不能为空');
                    }

                    // 父级：优先 parent_slug（嵌套写法），其次显式 parent_id
                    $parentId = 0;
                    if ($flat['parent_slug'] !== '') {
                        $parentSlug = SiteApiService::normalizeSlug($flat['parent_slug']);
                        if (!isset($catMap[$parentSlug])) {
                            throw new ValidateException('父分类不存在：' . $parentSlug . '（父分类必须排在子分类之前）');
                        }
                        $parentId = (int) $catMap[$parentSlug]['id'];
                    } elseif (isset($cat['parent_id'])) {
                        $parentId = (int) $cat['parent_id'];
                    }

                    if (isset($catMap[$slug])) {
                        $results[] = ['kind' => 'category', 'index' => $index, 'ok' => true, 'id' => (int) $catMap[$slug]['id'], 'status' => 'exists'];
                        $summary['skipped']++;
                        continue;
                    }
                    if ($dryRun) {
                        // 干跑不落库，但要把"将要创建的分类"登记进映射，
                        // 否则同批内容按 category_slug 引用时会误报"分类不存在"
                        $catMap[$slug] = ['id' => 0, 'slug' => $slug, 'name' => $name];
                        $results[] = ['kind' => 'category', 'index' => $index, 'ok' => true, 'status' => 'would_create', 'slug' => $slug];
                        $summary['created']++;
                        continue;
                    }
                    $id = SiteContentCategoryService::add([
                        'site_id'      => $siteId,
                        'parent_id'    => $parentId,
                        'name'         => $name,
                        'slug'         => $slug,
                        'sortid'       => (int) ($cat['sortid'] ?? 0),
                        'status'       => isset($cat['status']) ? ((int) $cat['status'] ? 1 : 0) : 1,
                        'content_type' => (int) ($cat['content_type'] ?? 0),
                        'seo_title'    => trim((string) ($cat['seo_title'] ?? '')),
                        'seo_description' => trim((string) ($cat['seo_description'] ?? '')),
                    ]);
                    $catMap[$slug] = SiteContentCategory::find($id)->toArray();
                    $results[] = ['kind' => 'category', 'index' => $index, 'ok' => true, 'id' => (int) $id, 'status' => 'created'];
                    $summary['created']++;
                } catch (\Throwable $e) {
                    $results[] = ['kind' => 'category', 'index' => $index, 'ok' => false, 'msg' => $e->getMessage()];
                    $summary['failed']++;
                }
            }

            // 2) 内容逐条落库
            foreach ($items as $index => $item) {
                if (!is_array($item)) {
                    $results[] = ['kind' => 'content', 'index' => $index, 'ok' => false, 'msg' => '条目必须是对象'];
                    $summary['failed']++;
                    continue;
                }
                try {
                    // 干跑也要做必填校验：否则"0 failed"会给出假通过
                    $type  = (int) ($item['type'] ?? 1);
                    $types = SiteApiService::contentTypes();
                    if (!isset($types[$type])) {
                        throw new ValidateException('内容类型不存在：' . $type);
                    }
                    if (trim((string) ($item['title'] ?? '')) === '') {
                        throw new ValidateException('内容标题不能为空');
                    }

                    // category_slug → category_id
                    if (!empty($item['category_slug'])) {
                        $catSlug = SiteApiService::normalizeSlug((string) $item['category_slug']);
                        if (!isset($catMap[$catSlug])) {
                            throw new ValidateException('分类不存在：' . $catSlug . '（请先在 categories 里声明）');
                        }
                        $item['category_id'] = (int) $catMap[$catSlug]['id'];
                    }

                    $existing = null;
                    if (!empty($item['slug'])) {
                        $slug = SiteApiService::normalizeSlug((string) $item['slug']);
                        $existing = SiteContent::where('site_id', $siteId)->where('slug', $slug)->whereNull('delete_time')->find();
                    }

                    if ($existing && $mode === 'create') {
                        $results[] = ['kind' => 'content', 'index' => $index, 'ok' => true, 'status' => 'skipped', 'id' => (int) $existing->id];
                        $summary['skipped']++;
                        continue;
                    }

                    if ($dryRun) {
                        $results[] = [
                            'kind'   => 'content',
                            'index'  => $index,
                            'ok'     => true,
                            'status' => $existing ? 'would_update' : 'would_create',
                            'slug'   => $item['slug'] ?? '',
                        ];
                        $existing ? $summary['updated']++ : $summary['created']++;
                        continue;
                    }

                    if ($existing) {
                        $row = $this->persistUpdate($existing, $item, true);
                        $results[] = ['kind' => 'content', 'index' => $index, 'ok' => true, 'status' => 'updated', 'id' => (int) $row['id']];
                        $summary['updated']++;
                    } else {
                        $row = $this->persistCreate($site, $item, true);
                        $results[] = ['kind' => 'content', 'index' => $index, 'ok' => true, 'status' => 'created', 'id' => (int) $row['id']];
                        $summary['created']++;
                    }
                } catch (\Throwable $e) {
                    $results[] = ['kind' => 'content', 'index' => $index, 'ok' => false, 'msg' => $e->getMessage()];
                    $summary['failed']++;
                }
            }

            if (!$dryRun) {
                SiteApiService::purgeCache($siteId);
            }

            return $this->ok([
                'dry_run' => $dryRun,
                'mode'    => $mode,
                'summary' => $summary,
                'results' => $results,
            ], $dryRun ? '导入校验完成（未写库）' : '导入完成');
        });
    }

    /**
     * 导出内容（备份 / 迁移 / AI 再加工）
     *
     * GET /api/sites/{site}/contents/export?type=1&status=1
     *
     * @return \think\response\Json
     */
    public function export()
    {
        return $this->run(function () {
            $site = $this->siteOrFail($this->str('site'));

            $query = SiteContent::where('site_id', (int) $site->id)->whereNull('delete_time');
            if ($this->str('type') !== '') {
                $query->where('type', $this->int('type'));
            }
            if ($this->str('status') !== '') {
                $query->where('status', $this->int('status'));
            }

            $rows = $query->order('type asc, sortid asc, id asc')->limit(1000)->select()->toArray();
            foreach ($rows as &$row) {
                $row = $this->decorate($row);
            }
            unset($row);

            return $this->ok([
                'site'       => ['id' => (int) $site->id, 'code' => (string) $site->code, 'name' => (string) $site->name],
                'categories' => SiteApiService::categoryTree((int) $site->id),
                'contents'   => $rows,
                'total'      => count($rows),
                'truncated'  => count($rows) >= 1000,
            ]);
        });
    }

    /**
     * 分类树
     *
     * GET /api/sites/{site}/categories
     *
     * @return \think\response\Json
     */
    public function categories()
    {
        return $this->run(function () {
            $site = $this->siteOrFail($this->str('site'));

            return $this->ok(['rows' => SiteApiService::categoryTree((int) $site->id)]);
        });
    }

    /**
     * 新建分类
     *
     * POST /api/sites/{site}/categories
     * Body: {"name":"制造业","slug":"manufacturing","parent_id":0,"content_type":1,"sortid":10}
     *
     * @return \think\response\Json
     */
    public function createCategory()
    {
        return $this->run(function () {
            $site = $this->siteOrFail($this->str('site'));
            $data = $this->buildCategoryData((int) $site->id, $this->input(), null);
            $id   = SiteContentCategoryService::add($data);
            SiteApiService::purgeCache((int) $site->id);

            return $this->ok(['category' => SiteContentCategory::find($id)->toArray()], '分类已创建');
        });
    }

    /**
     * 修改分类
     *
     * PUT /api/categories/{id}
     *
     * @return \think\response\Json
     */
    public function updateCategory()
    {
        return $this->run(function () {
            $id  = $this->int('id');
            $cat = SiteContentCategory::where('id', $id)->whereNull('delete_time')->find();
            if (!$cat) {
                throw new \RuntimeException('分类不存在或已删除');
            }
            // 站点级授权：分类没有 site 参数，按行内 site_id 校验
            $this->guardSite((int) $cat->site_id);
            $data = $this->buildCategoryData((int) $cat->site_id, $this->input(), $cat);
            $data['id'] = (int) $cat->id;
            SiteContentCategoryService::update($data);
            SiteApiService::purgeCache((int) $cat->site_id);

            return $this->ok(['category' => SiteContentCategory::find((int) $cat->id)->toArray()], '分类已更新');
        });
    }

    /**
     * 删除分类（有子分类时拒绝；内容引用置 0）
     *
     * DELETE /api/categories/{id}
     *
     * @return \think\response\Json
     */
    public function deleteCategory()
    {
        return $this->run(function () {
            $id  = $this->int('id');
            $cat = SiteContentCategory::where('id', $id)->whereNull('delete_time')->find();
            if (!$cat) {
                throw new \RuntimeException('分类不存在或已删除');
            }
            // 站点级授权：分类没有 site 参数，按行内 site_id 校验
            $this->guardSite((int) $cat->site_id);
            $children = SiteContentCategory::where('parent_id', $id)->whereNull('delete_time')->count();
            if ($children > 0) {
                throw new ValidateException('该分类下还有 ' . $children . ' 个子分类，请先删除或移出子分类');
            }

            SiteContentCategoryService::delete((string) $cat->id);
            // 内容引用置 0：不删内容，避免"删分类连带丢内容"
            SiteContent::where('site_id', (int) $cat->site_id)->where('category_id', $id)->update(['category_id' => 0]);
            SiteApiService::purgeCache((int) $cat->site_id);

            return $this->ok(null, '分类已删除（内容保留，分类引用已清空）');
        });
    }

    // =====================================================================
    // 内部：写入
    // =====================================================================

    /**
     * 新建内容（公共实现）
     *
     * @param Site  $site
     * @param array $in
     * @param bool  $fromImport 导入场景：slug 缺失时自动生成
     * @return array
     */
    private function persistCreate(Site $site, array $in, bool $fromImport = false): array
    {
        $data = $this->buildContentData((int) $site->id, $in, null, $fromImport);
        $id   = SiteContentService::add($data);

        SiteApiService::purgeCache((int) $site->id);

        return $this->decorate(SiteContent::find($id)->toArray());
    }

    /**
     * 修改内容（公共实现）
     *
     * @param SiteContent $content
     * @param array       $in
     * @param bool        $fromImport
     * @return array
     */
    private function persistUpdate(SiteContent $content, array $in, bool $fromImport = false): array
    {
        $data = $this->buildContentData((int) $content->site_id, $in, $content, $fromImport);
        $data['id'] = (int) $content->id;

        SiteContentService::update($data);

        SiteApiService::purgeCache((int) $content->site_id);

        return $this->decorate(SiteContent::find((int) $content->id)->toArray());
    }

    /**
     * 组装内容字段（新增/修改共用）
     *
     * @param int              $siteId
     * @param array            $in
     * @param SiteContent|null $existing
     * @param bool             $fromImport
     * @return array
     */
    private function buildContentData(int $siteId, array $in, ?SiteContent $existing = null, bool $fromImport = false): array
    {
        $types = SiteApiService::contentTypes();

        $type = array_key_exists('type', $in) ? (int) $in['type'] : ($existing ? (int) $existing->type : 1);
        if (!isset($types[$type])) {
            throw new ValidateException('内容类型不存在：' . $type . '（可用：' . implode(' / ', array_keys($types)) . '）');
        }

        $title = array_key_exists('title', $in) ? trim((string) $in['title']) : ($existing ? (string) $existing->title : '');
        if ($title === '') {
            throw new ValidateException('内容标题不能为空');
        }
        if (mb_strlen($title) > 150) {
            throw new ValidateException('内容标题最长 150 个字符');
        }

        $slug = array_key_exists('slug', $in)
            ? (string) $in['slug']
            : ($existing ? (string) $existing->slug : '');
        if (trim($slug) === '') {
            if (!$fromImport) {
                throw new ValidateException('内容 slug 不能为空（前台详情页地址是 /c/{slug}）');
            }
            $slug = 'content-' . $type . '-' . substr(md5(uniqid('', true)), 0, 6);
        }
        $slug = SiteApiService::normalizeSlug($slug);
        if (mb_strlen($slug) > 100) {
            throw new ValidateException('内容 slug 最长 100 个字符');
        }

        $summary = array_key_exists('summary', $in) ? trim((string) $in['summary']) : ($existing ? (string) $existing->summary : '');
        if (mb_strlen($summary) > 255) {
            throw new ValidateException('内容摘要最长 255 个字符');
        }

        $data = [
            'site_id'     => $siteId,
            'type'        => $type,
            'title'       => $title,
            'slug'        => $slug,
            'category'    => array_key_exists('category', $in) ? trim((string) $in['category']) : ($existing ? (string) $existing->category : ''),
            'cover'       => array_key_exists('cover', $in) ? trim((string) $in['cover']) : ($existing ? (string) $existing->cover : ''),
            'summary'     => $summary,
            'status'      => array_key_exists('status', $in) ? ((int) $in['status'] ? 1 : 0) : ($existing ? (int) $existing->status : 1),
            'sortid'      => array_key_exists('sortid', $in) ? (int) $in['sortid'] : ($existing ? (int) $existing->sortid : 0),
            'rating'      => array_key_exists('rating', $in) ? max(1, min(5, (int) $in['rating'])) : ($existing ? (int) $existing->rating : 5),
            'client'      => array_key_exists('client', $in) ? trim((string) $in['client']) : ($existing ? (string) $existing->client : ''),
            'result'      => array_key_exists('result', $in) ? trim((string) $in['result']) : ($existing ? (string) $existing->result : ''),
            'source'      => array_key_exists('source', $in) ? trim((string) $in['source']) : ($existing ? (string) $existing->source : ''),
            'author'      => array_key_exists('author', $in) ? trim((string) $in['author']) : ($existing ? (string) $existing->author : ''),
            'category_id' => array_key_exists('category_id', $in) ? (int) $in['category_id'] : ($existing ? (int) $existing->category_id : 0),
        ];

        // 正文：先还原实体（入参已统一还原），再做 XSS 净化
        if (array_key_exists('body', $in)) {
            $data['body'] = purify_html((string) $in['body']);
        } elseif ($existing === null) {
            $data['body'] = '';
        }

        // 发布时间
        if (array_key_exists('publish_at', $in)) {
            $data['publish_at'] = $this->normalizePublishAt($in['publish_at']);
        } elseif ($existing === null) {
            $data['publish_at'] = null;
        }

        // 分类归属校验
        if ((int) $data['category_id'] > 0) {
            $cat = SiteContentCategory::where('id', (int) $data['category_id'])
                ->where('site_id', $siteId)
                ->whereNull('delete_time')
                ->find();
            if (!$cat) {
                throw new ValidateException('分类不存在或不属于当前站点：' . $data['category_id']);
            }
            if ((int) $cat->content_type !== 0 && (int) $cat->content_type !== $type) {
                throw new ValidateException('分类「' . $cat->name . '」只适用于类型 ' . $cat->content_type . '，与当前内容类型 ' . $type . ' 不匹配');
            }
        }

        return $data;
    }

    /**
     * 组装分类字段（新增/修改共用）
     *
     * @param int                      $siteId
     * @param array                    $in
     * @param SiteContentCategory|null $existing
     * @return array
     */
    private function buildCategoryData(int $siteId, array $in, ?SiteContentCategory $existing = null): array
    {
        $name = array_key_exists('name', $in) ? trim((string) $in['name']) : ($existing ? (string) $existing->name : '');
        if ($name === '') {
            throw new ValidateException('分类名称不能为空');
        }
        $slug = array_key_exists('slug', $in) ? (string) $in['slug'] : ($existing ? (string) $existing->slug : '');
        $slug = SiteApiService::normalizeSlug($slug);

        $parentId = array_key_exists('parent_id', $in) ? (int) $in['parent_id'] : ($existing ? (int) $existing->parent_id : 0);
        if ($parentId > 0) {
            if ($existing && $parentId === (int) $existing->id) {
                throw new ValidateException('分类不能把自己设为父级');
            }
            $parent = SiteContentCategory::where('id', $parentId)->where('site_id', $siteId)->whereNull('delete_time')->find();
            if (!$parent) {
                throw new ValidateException('父分类不存在或不属于当前站点');
            }
        }

        return [
            'site_id'      => $siteId,
            'parent_id'    => $parentId,
            'name'         => $name,
            'slug'         => $slug,
            'sortid'       => array_key_exists('sortid', $in) ? (int) $in['sortid'] : ($existing ? (int) $existing->sortid : 0),
            'status'       => array_key_exists('status', $in) ? (int) $in['status'] : ($existing ? (int) $existing->status : 1),
            'content_type' => array_key_exists('content_type', $in) ? (int) $in['content_type'] : ($existing ? (int) $existing->content_type : 0),
            'seo_title'    => array_key_exists('seo_title', $in) ? trim((string) $in['seo_title']) : ($existing ? (string) $existing->seo_title : ''),
            'seo_description' => array_key_exists('seo_description', $in) ? trim((string) $in['seo_description']) : ($existing ? (string) $existing->seo_description : ''),
        ];
    }

    // =====================================================================
    // 内部：读取/格式化
    // =====================================================================

    /**
     * 内容行补充可读字段（类型名、频道、分类名、URL、发布状态）
     *
     * @param array $row
     * @return array
     */
    private function decorate(array $row): array
    {
        $types = SiteApiService::contentTypes();
        $type  = (int) ($row['type'] ?? 0);
        $def   = $types[$type] ?? null;

        $row['type_label'] = $def['label'] ?? ('类型 ' . $type);
        $row['channel']    = $def['channel']['path'] ?? null;
        $row['url']        = '/c/' . ($row['slug'] ?? '');

        $catId = (int) ($row['category_id'] ?? 0);
        if ($catId > 0) {
            $cat = SiteContentCategory::find($catId);
            $row['category_name'] = $cat ? (string) $cat->name : '';
        } else {
            $row['category_name'] = '';
        }

        $publishAt = (string) ($row['publish_at'] ?? '');
        $row['publish_state'] = (int) ($row['status'] ?? 0) !== 1
            ? 'draft'
            : (($publishAt === '' || strtotime($publishAt) <= time()) ? 'published' : 'scheduled');

        return $row;
    }

    /**
     * @param int $id
     * @return SiteContent
     * @throws \RuntimeException
     */
    private function contentOrFail(int $id): SiteContent
    {
        if ($id <= 0) {
            throw new ValidateException('内容 id 不能为空');
        }
        $content = SiteContent::where('id', $id)->whereNull('delete_time')->find();
        if (!$content) {
            throw new \RuntimeException('内容不存在或已删除：' . $id);
        }
        // 站点级授权：内容没有 site 参数，按行内 site_id 校验
        $this->guardSite((int) $content->site_id);

        return $content;
    }

    /**
     * 发布时间归一化
     *
     * 接受：null / ''（不定时）、`Y-m-d`、`Y-m-d H:i:s`、时间戳。
     *
     * @param mixed $value
     * @return string|null
     */
    private function normalizePublishAt($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_numeric($value)) {
            return date('Y-m-d H:i:s', (int) $value);
        }
        $time = strtotime((string) $value);
        if ($time === false) {
            throw new ValidateException('publish_at 格式不正确：用 Y-m-d H:i:s 或 Y-m-d');
        }

        return date('Y-m-d H:i:s', $time);
    }
}
