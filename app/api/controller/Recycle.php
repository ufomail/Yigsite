<?php
/**
 * api 回收站接口
 * ============================================================================
 * 为什么单独一个控制器：删除是分散在 8 个资源上的，但"还原"是同一套动作。
 * 用 `type + id` 统一入口，避免为每个资源再加一条 restore 路由，也方便 Agent
 * 在运维场景里用同一段代码处理不同对象的误删。
 *
 * 路由：
 *   GET  /recycle/list?type=page&site=expo&page=1&limit=20
 *   POST /recycle/restore  {"type":"page","id":33}
 *
 * 支持 type：site / page / block / content / category / menu / css / js / domain
 *
 * 注意：
 *   · 页面/区块还原**不会**自动还原它们当初的放置关系（删除时已一并软删）；
 *     还原后在 `PUT /pages/{id}/layout` 重新编排即可；
 *   · 站点还原由数据层级联还原页面/区块/内容/域名；菜单与 CSS 需按 type 单独还原。
 *
 * @author guangtui
 */

namespace app\api\controller;

use app\api\service\SiteGrantService;
use data\model\Site;
use data\model\SiteBlock;
use data\model\SiteContent;
use data\model\SiteContentCategory;
use data\model\SiteCss;
use data\model\SiteDomain;
use data\model\SiteJs;
use data\model\SiteMenu;
use data\model\SitePage;
use data\service\SiteBlockService;
use data\service\SiteContentCategoryService;
use data\service\SiteContentService;
use data\service\SiteCssService;
use data\service\SiteDomainService;
use data\service\SiteJsService;
use data\service\SiteMenuService;
use data\service\SitePageService;
use data\service\SiteService;

class Recycle extends Api
{
    /**
     * 类型 → [模型类, 数据层服务类]
     *
     * @return array<string, array{0:class-string,1:class-string}>
     */
    private function typeMap(): array
    {
        return [
            'site'     => [Site::class, SiteService::class],
            'page'     => [SitePage::class, SitePageService::class],
            'block'    => [SiteBlock::class, SiteBlockService::class],
            'content'  => [SiteContent::class, SiteContentService::class],
            'category' => [SiteContentCategory::class, SiteContentCategoryService::class],
            'menu'     => [SiteMenu::class, SiteMenuService::class],
            'css'      => [SiteCss::class, SiteCssService::class],
            'js'       => [SiteJs::class, SiteJsService::class],
            'domain'   => [SiteDomain::class, SiteDomainService::class],
        ];
    }

    /**
     * 回收站列表
     *
     * GET /api/recycle/list?type=page&site=expo&page=1&limit=20
     *
     * @return \think\response\Json
     */
    public function index()
    {
        return $this->run(function () {
            $type = $this->str('type', 'page');
            $map  = $this->typeMap();
            if (!isset($map[$type])) {
                throw new \RuntimeException('不支持的 type：' . $type . '（可选：' . implode(' / ', array_keys($map)) . '）');
            }

            [$page, $limit] = $this->pageParams();
            /** @var \think\Model $model */
            [$model] = $map[$type];
            $query = $model::onlyTrashed();

            // 站点级资源按 site_id 过滤；site 本身没有 site_id
            // 站点授权（2026-12-03）：没显式指定站点时，非超管只能看被授权站点的回收站
            // （否则一次 GET 就能把别人软删的内容翻出来）
            $grantedIds = SiteGrantService::grantedSiteIds($this->userId());
            if ($type !== 'site') {
                $siteKey = $this->str('site');
                if ($siteKey !== '') {
                    $site = $this->siteOrFail($siteKey);
                    $query->where('site_id', (int) $site->id);
                } elseif ($grantedIds !== null) {
                    $query->whereIn('site_id', $grantedIds === [] ? [0] : $grantedIds);
                }
            } elseif ($grantedIds !== null) {
                // type=site：站点自身的回收站，按授权站点主键收窄
                $query->whereIn('id', $grantedIds === [] ? [0] : $grantedIds);
            }

            $total = (clone $query)->count();
            $rows  = $query->order('delete_time desc')->page($page, $limit)->select()->toArray();

            foreach ($rows as &$row) {
                $row['deleted_at'] = \app\api\service\SiteApiService::asDateTime($row['delete_time'] ?? null);
            }
            unset($row);

            return $this->paginate($rows, $total, $page, $limit);
        });
    }

    /**
     * 还原一条记录
     *
     * POST /api/recycle/restore
     * Body: {"type":"page","id":33}
     *
     * @return \think\response\Json
     */
    public function restore()
    {
        return $this->run(function () {
            $type = $this->str('type');
            $id   = $this->int('id');
            $map  = $this->typeMap();
            if (!isset($map[$type])) {
                throw new \RuntimeException('不支持的 type：' . $type . '（可选：' . implode(' / ', array_keys($map)) . '）');
            }
            if ($id <= 0) {
                throw new \RuntimeException('id 不能为空');
            }

            /** @var \think\Model $model */
            [$model, $service] = $map[$type];
            $row = $model::onlyTrashed()->find($id);
            if (!$row) {
                throw new \RuntimeException('回收站里没有这条记录：' . $type . '#' . $id);
            }

            // 站点级授权：还原属写操作；站点自身用主键，其余用行内 site_id
            $this->guardSite($type === 'site' ? (int) $row->id : (int) ($row->site_id ?? 0));

            $ok = $service::restore((string) $id);
            if (!$ok) {
                throw new \RuntimeException('还原失败（记录可能已被还原）');
            }

            // 还原后清缓存：站点/页面/区块/内容都可能影响前台
            $siteId = (int) ($row->site_id ?? 0);
            if ($siteId > 0) {
                \app\api\service\SiteApiService::purgeCache($siteId);
            }

            return $this->ok([
                'type' => $type,
                'id'   => $id,
            ], '已还原');
        });
    }
}
