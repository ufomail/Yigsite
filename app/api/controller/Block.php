<?php
/**
 * api 区块接口
 * ============================================================================
 * 区块 = 一段可复用的页面组件（hero / 图文 / 卡片 / 轮播…），
 * 放置关系 = "这个区块出现在哪个页面的哪个区域、第几位"。
 *
 * 关键约定（与后台「区块编排」一致）：
 *   · `cd_site_block` 只管"长什么样"，`cd_site_block_placement` 管"放在哪"；
 *   · 同一区块可以被多个页面复用（一对多）；
 *   · 区域：header / banner / main / aside-left / aside-right / footer
 *     （`banner` 是主区之上的通栏横幅，频道/列表页用它替代自动标题条，2026-12-03 新增）；
 *   · 布局容器（node_type=layout）可以有子区块，父子的 region 必须相同。
 *
 * 路由总览（前缀 /api）：
 *   GET    /sites/{site}/blocks        区块列表（带使用页数）
 *   POST   /sites/{site}/blocks        新建区块（可同时放到某页）
 *   GET    /blocks/{id}                区块详情 + 放置位置
 *   PUT    /blocks/{id}                修改区块
 *   DELETE /blocks/{id}                软删除（布局容器有子节点时拒绝）
 *   POST   /blocks/{id}/placement      把已有区块放到某页
 *   DELETE /blocks/{id}/placement      从某页移除（区块本体保留）
 *   POST   /blocks/validate            只校验 config，不写库
 *   GET    /system/block-types         全部区块参数契约
 *
 * @author guangtui
 */

namespace app\api\controller;

use app\admin\service\SiteBlockService as AdminBlockService;
use app\api\service\SiteApiService;
use data\model\SiteBlock;
use data\model\SiteBlockPlacement;
use data\model\SitePage;
use think\exception\ValidateException;

class Block extends Api
{
    /**
     * 区块列表
     *
     * GET /api/sites/{site}/blocks?block_type=hero&region=main&keyword=首屏
     *
     * @return \think\response\Json
     */
    public function index()
    {
        return $this->run(function () {
            $site = $this->siteOrFail($this->str('site'));
            $rows = SiteApiService::blockList((int) $site->id, [
                'block_type' => $this->str('block_type'),
                'region'     => $this->str('region'),
                'keyword'    => $this->str('keyword'),
            ]);

            return $this->ok(['rows' => $rows, 'total' => count($rows)]);
        });
    }

    /**
     * 新建区块
     *
     * POST /api/sites/{site}/blocks
     * Body: {
     *   "block_type":"hero", "block_key":"hero-home", "title":"首屏",
     *   "region":"main", "page_id":0, "parent_id":0, "sortid":10,
     *   "config":{"title":"让增长更简单"}, "status":1
     * }
     *
     * `page_id>0` 时同时写一条放置关系（一步到位）；不传则只建区块，后续用 placement 放到页面。
     *
     * @return \think\response\Json
     */
    public function create()
    {
        return $this->run(function () {
            $site   = $this->siteOrFail($this->str('site'));
            $siteId = (int) $site->id;

            $type = $this->str('block_type');
            if ($type === '') {
                throw new ValidateException('block_type 不能为空（可用类型见 GET /system/block-types）');
            }

            $config = $this->arr('config');
            [$config, $warnings] = SiteApiService::validateBlockConfig($type, $config);

            $blockKey = $this->str('block_key');
            if ($blockKey === '') {
                $blockKey = $type . '-' . substr(md5(uniqid('', true)), 0, 6);
            }
            $this->assertBlockKeyFree($siteId, $blockKey);

            $region = $this->str('region', 'main') ?: 'main';
            if (!in_array($region, SiteApiService::REGIONS, true)) {
                throw new ValidateException('region 只能是：' . implode(' / ', SiteApiService::REGIONS));
            }

            $pageId = $this->int('page_id', 0);
            if ($pageId > 0) {
                $this->assertPageInSite($pageId, $siteId);
            }

            $parentId = (int) $this->str('parent_id', '0');
            if ($parentId > 0) {
                $this->assertParentBlock($parentId, $siteId, $pageId, $region);
            }

            $sortid = $this->int('sortid', 0);
            if ($sortid <= 0) {
                $sortid = $pageId > 0
                    ? ((int) SiteBlockPlacement::where('page_id', $pageId)
                        ->where('region', $region)
                        ->where('parent_id', $parentId)
                        ->whereNull('delete_time')
                        ->max('sortid')) + 10
                    : ((int) SiteBlock::where('site_id', $siteId)->whereNull('delete_time')->max('sortid')) + 10;
            }

            $data = [
                'site_id'    => $siteId,
                'page_id'    => $pageId,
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
            SiteApiService::purgeCache($siteId);

            return $this->ok([
                'block'    => SiteApiService::blockDetail($block),
                'warnings' => $warnings,
            ], '区块已创建');
        });
    }

    /**
     * 区块详情
     *
     * GET /api/blocks/{id}
     *
     * @return \think\response\Json
     */
    public function read()
    {
        return $this->run(function () {
            $block = $this->blockOrFail($this->int('id'));

            return $this->ok(SiteApiService::blockDetail($block));
        });
    }

    /**
     * 修改区块
     *
     * PUT /api/blocks/{id}
     * Body 可传：block_type / block_key / title / region / parent_id / config / sortid / status / page_id
     *
     * @return \think\response\Json
     */
    public function update()
    {
        return $this->run(function () {
            $block = $this->blockOrFail($this->int('id'));
            $siteId = (int) $block->site_id;
            $in     = $this->input();

            $patch = [];
            foreach (['title', 'block_key', 'region', 'block_type'] as $field) {
                if (array_key_exists($field, $in)) {
                    $patch[$field] = trim((string) $in[$field]);
                }
            }
            foreach (['parent_id', 'sortid', 'status', 'page_id'] as $field) {
                if (array_key_exists($field, $in)) {
                    $patch[$field] = (int) $in[$field];
                }
            }
            // 只改区块参数（config）是最常见的操作，不能因为顶层白名单为空就拒绝。
            // 2026-12-14：之前只传 config 会报「没有可更新的字段」，逼调用方塞一个假 title。
            $hasConfig = array_key_exists('config', $in);
            if ($patch === [] && !$hasConfig) {
                throw new ValidateException('没有可更新的字段');
            }

            $type = isset($patch['block_type']) ? (string) $patch['block_type'] : (string) $block->block_type;
            if (isset($patch['block_type']) || array_key_exists('config', $in)) {
                $config = array_key_exists('config', $in)
                    ? $this->arr('config')
                    : SiteApiService::decodeConfig($block->config);
                [$config, $warnings] = SiteApiService::validateBlockConfig($type, $config);
                $patch['config'] = SiteApiService::encodeConfig($config);
            } else {
                $warnings = [];
            }

            if (isset($patch['region']) && !in_array($patch['region'], SiteApiService::REGIONS, true)) {
                throw new ValidateException('region 只能是：' . implode(' / ', SiteApiService::REGIONS));
            }
            if (isset($patch['block_key'])) {
                if ($patch['block_key'] === '') {
                    throw new ValidateException('block_key 不能为空');
                }
                $dup = SiteBlock::where('site_id', $siteId)
                    ->where('block_key', $patch['block_key'])
                    ->where('id', '<>', (int) $block->id)
                    ->whereNull('delete_time')
                    ->find();
                if ($dup) {
                    throw new ValidateException('区块标识已被占用：' . $patch['block_key']);
                }
            }

            $pageId = isset($patch['page_id']) ? (int) $patch['page_id'] : (int) $block->page_id;
            if ($pageId > 0) {
                $this->assertPageInSite($pageId, $siteId);
            }
            if (isset($patch['parent_id']) && (int) $patch['parent_id'] > 0) {
                $this->assertParentBlock((int) $patch['parent_id'], $siteId, $pageId, (string) ($patch['region'] ?? $block->region));
            }

            $patch['id'] = (int) $block->id;

            // 不再走后台旧表单同步（`syncPlacementFromLegacyForm` 在 page_id 变化时会
            // 软删该区块在**其它页面**的放置，破坏一对多复用）。这里只更新区块定义，
            // 放置关系按"本页一条"单独 upsert；其它页的复用保持不动。
            \data\service\SiteBlockService::update($patch);

            $placementPageId = isset($patch['page_id']) ? (int) $patch['page_id'] : 0;
            if ($placementPageId > 0) {
                $placementRegion = (string) ($patch['region'] ?? $block->region);
                $placementParent = isset($patch['parent_id']) ? (int) $patch['parent_id'] : (int) $block->parent_id;
                $placementSort   = isset($patch['sortid']) ? (int) $patch['sortid'] : null;

                $placement = SiteBlockPlacement::where('block_id', (int) $block->id)
                    ->where('page_id', $placementPageId)
                    ->whereNull('delete_time')
                    ->find();
                if ($placement) {
                    $placementData = ['region' => $placementRegion, 'parent_id' => $placementParent];
                    if ($placementSort !== null) {
                        $placementData['sortid'] = $placementSort;
                    }
                    $placement->save($placementData);
                } else {
                    SiteBlockPlacement::create([
                        'block_id'  => (int) $block->id,
                        'page_id'   => $placementPageId,
                        'region'    => $placementRegion,
                        'parent_id' => $placementParent,
                        'sortid'    => $placementSort ?? 10,
                        'status'    => 1,
                    ]);
                }
            }

            SiteApiService::purgeCache($siteId);

            $block = SiteBlock::find((int) $block->id);

            return $this->ok([
                'block'    => SiteApiService::blockDetail($block),
                'warnings' => $warnings,
            ], '区块已更新');
        });
    }

    /**
     * 软删除区块
     *
     * DELETE /api/blocks/{id}
     *
     * 布局容器若还有子区块，拒绝删除（先移出/删除子节点，避免留下无父节点）。
     *
     * @return \think\response\Json
     */
    public function delete()
    {
        return $this->run(function () {
            $block  = $this->blockOrFail($this->int('id'));
            $siteId = (int) $block->site_id;

            if ((string) $block->node_type === 'layout') {
                $children = SiteBlock::where('parent_id', (int) $block->id)->whereNull('delete_time')->count();
                if ($children > 0) {
                    throw new ValidateException('布局容器下还有 ' . $children . ' 个子区块，请先移出或删除子区块');
                }
            }

            $block->delete();
            SiteBlockPlacement::where('block_id', (int) $block->id)->update(['delete_time' => time()]);
            SiteApiService::purgeCache($siteId);

            return $this->ok(null, '区块已移入回收站');
        });
    }

    /**
     * 把已有区块放到页面
     *
     * POST /api/blocks/{id}/placement
     * Body: {"page_id":3,"region":"main","parent_id":0,"sortid":10}
     *
     * 幂等：同一 (block,page) 已有放置则更新，不重复插入。
     *
     * @return \think\response\Json
     */
    public function placement()
    {
        return $this->run(function () {
            $block  = $this->blockOrFail($this->int('id'));
            $siteId = (int) $block->site_id;

            $pageId = $this->int('page_id');
            if ($pageId <= 0) {
                throw new ValidateException('page_id 不能为空');
            }
            $this->assertPageInSite($pageId, $siteId);

            $region = $this->str('region', 'main') ?: 'main';
            if (!in_array($region, SiteApiService::REGIONS, true)) {
                throw new ValidateException('region 只能是：' . implode(' / ', SiteApiService::REGIONS));
            }
            $parentId = (int) $this->str('parent_id', '0');
            if ($parentId > 0) {
                $this->assertParentBlock($parentId, $siteId, $pageId, $region);
            }

            $existing = SiteBlockPlacement::where('block_id', (int) $block->id)
                ->where('page_id', $pageId)
                ->whereNull('delete_time')
                ->find();

            if ($existing) {
                $existing->save([
                    'region'    => $region,
                    'parent_id' => $parentId,
                    'sortid'    => $this->int('sortid', (int) $existing->sortid),
                    'status'    => 1,
                ]);
                $placementId = (int) $existing->id;
            } else {
                $row = SiteBlockPlacement::create([
                    'block_id'  => (int) $block->id,
                    'page_id'   => $pageId,
                    'region'    => $region,
                    'parent_id' => $parentId,
                    'sortid'    => $this->int('sortid', 10),
                    'status'    => 1,
                ]);
                $placementId = (int) $row->id;
            }

            // 旧列双写：后台「区块管理」仍按 page_id/region 显示归属，保持两套读法一致
            $block->save(['page_id' => $pageId, 'region' => $region, 'parent_id' => $parentId]);

            SiteApiService::purgeCache($siteId);

            return $this->ok([
                'placement_id' => $placementId,
                'page_id'      => $pageId,
                'region'       => $region,
            ], '区块已放到页面');
        });
    }

    /**
     * 从页面移除区块（区块本体保留，回到区块池）
     *
     * DELETE /api/blocks/{id}/placement?page_id=3
     *
     * @return \think\response\Json
     */
    public function unplacement()
    {
        return $this->run(function () {
            $block  = $this->blockOrFail($this->int('id'));
            $pageId = $this->int('page_id');
            if ($pageId <= 0) {
                throw new ValidateException('page_id 不能为空');
            }

            $row = SiteBlockPlacement::where('block_id', (int) $block->id)
                ->where('page_id', $pageId)
                ->whereNull('delete_time')
                ->find();
            if (!$row) {
                throw new \RuntimeException('该区块不在这个页面上');
            }
            $row->delete();
            SiteApiService::purgeCache((int) $block->site_id);

            return $this->ok(null, '已从页面移除（区块保留）');
        });
    }

    /**
     * 只校验 config（不写库）
     *
     * POST /api/blocks/validate
     * Body: {"block_type":"hero","config":{...}} 或 {"id":12,"config":{...}}
     *
     * @return \think\response\Json
     */
    public function validate()
    {
        return $this->run(function () {
            $id   = $this->int('id');
            $type = $this->str('block_type');
            $config = $this->arr('config');

            if ($id > 0) {
                $block = $this->blockOrFail($id);
                $type  = (string) $block->block_type;
                if (!array_key_exists('config', $this->input())) {
                    $config = SiteApiService::decodeConfig($block->config);
                }
            }
            if ($type === '') {
                throw new ValidateException('block_type 或 id 至少传一个');
            }

            [$normalized, $warnings] = SiteApiService::validateBlockConfig($type, $config);

            return $this->ok([
                'ok'       => true,
                'type'     => $type,
                'config'   => $normalized,
                'warnings' => $warnings,
            ], '参数校验通过');
        });
    }

    /**
     * 区块参数契约总表
     *
     * GET /api/system/block-types
     *
     * @return \think\response\Json
     */
    public function types()
    {
        return $this->run(function () {
            $contracts = SiteApiService::blockContracts();
            $rows = [];
            foreach ($contracts as $key => $def) {
                $rows[] = [
                    'block_type' => (string) $key,
                    'label'      => (string) ($def['label'] ?? $key),
                    'fields'     => array_values((array) ($def['fields'] ?? [])),
                    'items'      => $def['items'] ?? null,
                    'items_key'  => (string) ($def['items_key'] ?? 'items'),
                ];
            }

            return $this->ok(['rows' => $rows, 'total' => count($rows)]);
        });
    }

    /**
     * @param int $id
     * @return SiteBlock
     * @throws \RuntimeException
     */
    private function blockOrFail(int $id): SiteBlock
    {
        if ($id <= 0) {
            throw new ValidateException('区块 id 不能为空');
        }
        $block = SiteBlock::where('id', $id)->whereNull('delete_time')->find();
        if (!$block) {
            throw new \RuntimeException('区块不存在或已删除：' . $id);
        }
        // 站点级授权：区块没有 site 参数，按行内 site_id 校验
        $this->guardSite((int) $block->site_id);

        return $block;
    }

    /**
     * @param int $pageId
     * @param int $siteId
     * @return void
     * @throws ValidateException
     */
    private function assertPageInSite(int $pageId, int $siteId): void
    {
        $page = SitePage::where('id', $pageId)->where('site_id', $siteId)->whereNull('delete_time')->find();
        if (!$page) {
            throw new ValidateException('页面不存在或不属于当前站点：' . $pageId);
        }
    }

    /**
     * 父节点必须是同站点、同页面（或未放置）、同区域的布局容器或区块
     *
     * @param int    $parentId
     * @param int    $siteId
     * @param int    $pageId
     * @param string $region
     * @return void
     * @throws ValidateException
     */
    private function assertParentBlock(int $parentId, int $siteId, int $pageId, string $region): void
    {
        $parent = SiteBlock::where('id', $parentId)->where('site_id', $siteId)->whereNull('delete_time')->find();
        if (!$parent) {
            throw new ValidateException('父级区块不存在或不属于当前站点');
        }
        if ((string) $parent->region !== $region) {
            throw new ValidateException('父子区块必须位于同一区域（父级：' . $parent->region . '，当前：' . $region . '）');
        }
        if ($pageId > 0 && (int) $parent->page_id > 0 && (int) $parent->page_id !== $pageId) {
            throw new ValidateException('父级区块属于另一个页面；请先把父级放到本页');
        }
    }

    /**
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
            throw new ValidateException('区块标识已被占用：' . $blockKey);
        }
    }
}
