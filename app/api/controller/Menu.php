<?php
/**
 * api 导航菜单接口
 * ============================================================================
 * 数据源：`cd_site_menu`（不是页面树）。前台 `Base::navigation()` 按
 * `position` + `sortid` + `parent_id` 渲染页头/页脚；表为空时前台会回退
 * 到"已发布页面 + 案例"的旧逻辑，所以**菜单为空不等于没有导航**。
 *
 * 支持两种维护方式：
 *   1. 整组替换（推荐给 AI）：`PUT /sites/{site}/menus` 传完整树；
 *   2. 单条增改删：适合人工微调。
 *
 * 路由总览（前缀 /api）：
 *   GET    /sites/{site}/menus     菜单树（header/footer）
 *   PUT    /sites/{site}/menus     整组替换（body 可传 header/footer 或 position+items）
 *   POST   /sites/{site}/menus/item 新增单条
 *   PUT    /menus/{id}             修改单条
 *   DELETE /menus/{id}             删除（级联删除子项）
 *
 * @author guangtui
 */

namespace app\api\controller;

use app\api\service\SiteApiService;
use data\model\SiteMenu;
use data\service\SiteMenuService;
use think\exception\ValidateException;
use think\facade\Db;

class Menu extends Api
{
    /**
     * 菜单树
     *
     * GET /api/sites/{site}/menus
     *
     * @return \think\response\Json
     */
    public function index()
    {
        return $this->run(function () {
            $site = $this->siteOrFail($this->str('site'));
            $tree = SiteApiService::menuTree((int) $site->id);

            return $this->ok([
                'menus'  => $tree,
                'header' => $tree['header'],
                'footer' => $tree['footer'],
            ]);
        });
    }

    /**
     * 整组替换菜单
     *
     * PUT /api/sites/{site}/menus
     * Body A: {"header":[{title,url,children:[...]}],"footer":[...]}
     * Body B: {"position":"header","items":[{title,url,children:[...]}]}
     *
     * 语义：**传了哪个位置就整体替换哪个位置**（旧行软删），没传的位置保持不动。
     * 目标顺序即数组顺序，服务端写 sortid = 10,20,30…。
     *
     * @return \think\response\Json
     */
    public function save()
    {
        return $this->run(function () {
            $site   = $this->siteOrFail($this->str('site'));
            $siteId = (int) $site->id;
            $in     = $this->input();

            $positions = [];
            if (array_key_exists('header', $in) || array_key_exists('footer', $in)) {
                if (array_key_exists('header', $in)) {
                    $positions['header'] = $this->normalizeMenuItems((array) $in['header']);
                }
                if (array_key_exists('footer', $in)) {
                    $positions['footer'] = $this->normalizeMenuItems((array) $in['footer']);
                }
            } else {
                $position = $this->str('position', 'header');
                if (!in_array($position, ['header', 'footer'], true)) {
                    throw new ValidateException('position 只能是 header / footer');
                }
                $items = $this->arr('items');
                $positions[$position] = $this->normalizeMenuItems($items);
            }

            if ($positions === []) {
                throw new ValidateException('没有可保存的菜单位置');
            }

            Db::transaction(function () use ($siteId, $positions) {
                foreach ($positions as $position => $items) {
                    // 整体替换：旧行软删（保留痕迹，误操作可人工还原）
                    SiteMenu::where('site_id', $siteId)
                        ->where('position', $position)
                        ->whereNull('delete_time')
                        ->update(['delete_time' => time()]);

                    $this->insertMenuTree($siteId, $position, $items, 0);
                }
            });

            SiteApiService::purgeCache($siteId);

            $tree = SiteApiService::menuTree($siteId);

            return $this->ok([
                'saved' => array_keys($positions),
                'menus' => $tree,
            ], '菜单已保存');
        });
    }

    /**
     * 新增单条菜单
     *
     * POST /api/sites/{site}/menus/item
     * Body: {"position":"header","parent_id":0,"title":"产品","url":"/products",
     *        "target":"_self","sortid":10,"status":1}
     *
     * @return \think\response\Json
     */
    public function create()
    {
        return $this->run(function () {
            $site   = $this->siteOrFail($this->str('site'));
            $siteId = (int) $site->id;

            $data = [
                'site_id'   => $siteId,
                'parent_id' => $this->int('parent_id', 0),
                'title'     => $this->str('title'),
                'url'       => $this->str('url'),
                'target'    => $this->str('target', '_self') ?: '_self',
                'position'  => $this->str('position', 'header') ?: 'header',
                'sortid'    => $this->int('sortid', 10),
                'status'    => $this->int('status', 1) ? 1 : 0,
            ];
            $this->validateMenuRow($data, $siteId);

            if ((int) $data['parent_id'] > 0) {
                $parent = SiteMenu::where('id', (int) $data['parent_id'])
                    ->where('site_id', $siteId)
                    ->whereNull('delete_time')
                    ->find();
                if (!$parent) {
                    throw new ValidateException('父级菜单不存在或不属于当前站点');
                }
                if ((string) $parent->position !== (string) $data['position']) {
                    throw new ValidateException('父级菜单与当前菜单必须位于同一位置（header/footer）');
                }
            }

            $id = SiteMenuService::add($data);
            SiteApiService::purgeCache($siteId);

            return $this->ok(['menu' => SiteMenu::find($id)->toArray()], '菜单已新增');
        });
    }

    /**
     * 修改单条菜单
     *
     * PUT /api/menus/{id}
     *
     * @return \think\response\Json
     */
    public function update()
    {
        return $this->run(function () {
            $menu = SiteMenu::where('id', $this->int('id'))->whereNull('delete_time')->find();
            if (!$menu) {
                throw new \RuntimeException('菜单不存在或已删除');
            }
            // 站点级授权：菜单没有 site 参数，按行内 site_id 校验
            $this->guardSite((int) $menu->site_id);
            $siteId = (int) $menu->site_id;
            $in     = $this->input();

            $allowed = ['parent_id', 'title', 'url', 'target', 'position', 'sortid', 'status'];
            $patch = [];
            foreach ($allowed as $field) {
                if (array_key_exists($field, $in)) {
                    $patch[$field] = is_string($in[$field]) ? trim($in[$field]) : $in[$field];
                }
            }
            if ($patch === []) {
                throw new ValidateException('没有可更新的字段');
            }

            $merged = array_merge($menu->toArray(), $patch);
            $this->validateMenuRow($merged, $siteId);

            if ((int) $merged['parent_id'] === (int) $menu->id) {
                throw new ValidateException('菜单不能把自己设为父级');
            }
            if ((int) $merged['parent_id'] > 0) {
                $parent = SiteMenu::where('id', (int) $merged['parent_id'])
                    ->where('site_id', $siteId)
                    ->whereNull('delete_time')
                    ->find();
                if (!$parent) {
                    throw new ValidateException('父级菜单不存在或不属于当前站点');
                }
                if ((string) $parent->position !== (string) $merged['position']) {
                    throw new ValidateException('父级菜单与当前菜单必须位于同一位置');
                }
                // 防环：父级不能是本节点的后代
                $cursor = $parent;
                $hops = 0;
                while ($cursor && $hops < 20) {
                    if ((int) $cursor->id === (int) $menu->id) {
                        throw new ValidateException('菜单层级不能成环');
                    }
                    $cursor = (int) $cursor->parent_id > 0
                        ? SiteMenu::where('id', (int) $cursor->parent_id)->whereNull('delete_time')->find()
                        : null;
                    $hops++;
                }
            }

            $patch['id'] = (int) $menu->id;
            SiteMenuService::update($patch);
            SiteApiService::purgeCache($siteId);

            return $this->ok(['menu' => SiteMenu::find((int) $menu->id)->toArray()], '菜单已更新');
        });
    }

    /**
     * 删除菜单（级联删除子项）
     *
     * DELETE /api/menus/{id}
     *
     * @return \think\response\Json
     */
    public function delete()
    {
        return $this->run(function () {
            $menu = SiteMenu::where('id', $this->int('id'))->whereNull('delete_time')->find();
            if (!$menu) {
                throw new \RuntimeException('菜单不存在或已删除');
            }
            // 站点级授权：菜单没有 site 参数，按行内 site_id 校验
            $this->guardSite((int) $menu->site_id);

            $ids = $this->descendantIds((int) $menu->id, (int) $menu->site_id);
            $ids[] = (int) $menu->id;

            SiteMenuService::delete(implode(',', $ids));
            SiteApiService::purgeCache((int) $menu->site_id);

            return $this->ok(['deleted' => count($ids)], '菜单已删除');
        });
    }

    // =====================================================================
    // 内部
    // =====================================================================

    /**
     * 递归插入菜单树
     *
     * @param int    $siteId
     * @param string $position
     * @param array  $items
     * @param int    $parentId
     * @return void
     */
    private function insertMenuTree(int $siteId, string $position, array $items, int $parentId): void
    {
        $sort = 10;
        foreach ($items as $item) {
            $row = [
                'site_id'   => $siteId,
                'parent_id' => $parentId,
                'title'     => trim((string) ($item['title'] ?? '')),
                'url'       => trim((string) ($item['url'] ?? '')),
                'target'    => trim((string) ($item['target'] ?? '_self')) ?: '_self',
                'position'  => $position,
                'sortid'    => !empty($item['sortid']) ? (int) $item['sortid'] : $sort,
                'status'    => isset($item['status']) ? ((int) $item['status'] ? 1 : 0) : 1,
            ];
            $this->validateMenuRow($row, $siteId);

            $id = SiteMenuService::add($row);
            if (!empty($item['children']) && is_array($item['children'])) {
                $this->insertMenuTree($siteId, $position, $item['children'], (int) $id);
            }
            $sort += 10;
        }
    }

    /**
     * 归一化整组菜单（只保留认识的键）
     *
     * @param array $items
     * @return array
     */
    private function normalizeMenuItems(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new ValidateException('菜单项必须是对象');
            }
            $row = [
                'title'    => trim((string) ($item['title'] ?? '')),
                'url'      => trim((string) ($item['url'] ?? '')),
                'target'   => trim((string) ($item['target'] ?? '_self')) ?: '_self',
                'sortid'   => isset($item['sortid']) ? (int) $item['sortid'] : 0,
                'status'   => isset($item['status']) ? ((int) $item['status'] ? 1 : 0) : 1,
                'children' => [],
            ];
            if (!empty($item['children']) && is_array($item['children'])) {
                $row['children'] = $this->normalizeMenuItems($item['children']);
            }
            $out[] = $row;
        }

        return $out;
    }

    /**
     * 菜单行校验
     *
     * @param array $row
     * @param int   $siteId
     * @return void
     */
    private function validateMenuRow(array $row, int $siteId): void
    {
        $title = trim((string) ($row['title'] ?? ''));
        if ($title === '') {
            throw new ValidateException('菜单名称不能为空');
        }
        $url = trim((string) ($row['url'] ?? ''));
        if ($url === '') {
            throw new ValidateException('菜单链接不能为空');
        }
        if (preg_match('/^\s*(javascript|data|vbscript):/i', $url)) {
            throw new ValidateException('菜单链接不能使用 javascript:/data:/vbscript: 协议');
        }
        if (!in_array((string) ($row['target'] ?? '_self'), ['_self', '_blank'], true)) {
            throw new ValidateException('target 只能是 _self / _blank');
        }
        if (!in_array((string) ($row['position'] ?? 'header'), ['header', 'footer'], true)) {
            throw new ValidateException('position 只能是 header / footer');
        }
    }

    /**
     * 取某菜单的全部后代 id
     *
     * @param int $id
     * @param int $siteId
     * @return array
     */
    private function descendantIds(int $id, int $siteId): array
    {
        $children = SiteMenu::where('site_id', $siteId)
            ->where('parent_id', $id)
            ->whereNull('delete_time')
            ->column('id');

        $out = [];
        foreach ($children as $childId) {
            $out[] = (int) $childId;
            foreach ($this->descendantIds((int) $childId, $siteId) as $sub) {
                $out[] = $sub;
            }
        }

        return $out;
    }
}
