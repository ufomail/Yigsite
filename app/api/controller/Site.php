<?php
/**
 * api 站点接口
 * ============================================================================
 * 覆盖：站点 CRUD、域名绑定、站点上下文、发布、缓存清理、定时发布、站点巡检、蓝图建站。
 *
 * 路由总览（前缀 /api）：
 *   GET    /sites                      站点列表
 *   POST   /sites                      新建站点
 *   POST   /sites/apply                按蓝图建站/改站（推荐入口）
 *   GET    /sites/{site}               站点详情（id 或 code）
 *   PUT    /sites/{site}               修改站点
 *   DELETE /sites/{site}               软删除（需 confirm=code）
 *   GET    /sites/{site}/context       全量上下文（建站前一次性读全）
 *   GET    /sites/{site}/health        站点巡检评分
 *   POST   /sites/{site}/publish       发布（清缓存 + 记发布快照）
 *   POST   /sites/{site}/cache/purge   仅清缓存
 *   GET    /sites/{site}/schedule      定时发布队列
 *   POST   /sites/{site}/schedule/run  触发一次"到点发布"检查
 *   GET    /sites/{site}/domains       域名列表
 *   POST   /sites/{site}/domains       新增域名
 *   PUT    /domains/{id}               修改域名
 *   DELETE /domains/{id}               删除域名
 *
 * @author guangtui
 */

namespace app\api\controller;

use app\api\service\BlueprintService;
use app\api\service\SiteApiService;
use app\api\service\SiteGrantService;
use data\model\SiteContent;
use data\model\SiteDomain;
use data\service\SiteReleaseService;
use data\service\SiteService;
use think\exception\ValidateException;

class Site extends Api
{
    /**
     * 站点列表
     *
     * GET /api/sites?status=1&keyword=expo&page=1&limit=20
     *
     * @return \think\response\Json
     */
    public function index()
    {
        return $this->run(function () {
            $query = \data\model\Site::whereNull('delete_time');

            // 站点授权（2026-12-03）：非超管只列自己名下的站点；无授权 = 空列表（返回 0 条，不报错）
            // grantedSiteIds 返回 null 表示"不限"（超管），空数组表示"一条都没有"
            $grantedIds = SiteGrantService::grantedSiteIds($this->userId());
            if ($grantedIds !== null) {
                $query->whereIn('id', $grantedIds === [] ? [0] : $grantedIds);
            }

            if ($this->str('status') !== '') {
                $query->where('status', $this->int('status'));
            }
            $keyword = $this->str('keyword');
            if ($keyword !== '') {
                $query->where(function ($q) use ($keyword) {
                    $q->whereLike('name', '%' . $keyword . '%')
                        ->whereOr('code', 'like', '%' . $keyword . '%')
                        ->whereOr('domain', 'like', '%' . $keyword . '%');
                });
            }

            [$page, $limit] = $this->pageParams();
            $total = (clone $query)->count();
            $rows  = $query->order('sortid asc, id asc')->page($page, $limit)->select();

            $items = [];
            foreach ($rows as $site) {
                $items[] = SiteApiService::siteSummary($site);
            }

            return $this->paginate($items, $total, $page, $limit);
        });
    }

    /**
     * 新建站点
     *
     * POST /api/sites
     * Body: {"name":"广推展会","code":"expo2","theme_code":"nova","layout_key":"default",
     *        "seo_title":"...","seo_description":"...","logo":"/uploads/...","status":1,
     *        "with_defaults":1}
     *
     * `with_defaults=1` 会额外建：首页（slug=home）+ 页头 nav + 页脚 footer-links/copyright，
     * 让站点"创建即可访问"，适合快速起步；正式建站建议走 `/sites/apply` 蓝图。
     *
     * @return \think\response\Json
     */
    public function create()
    {
        return $this->run(function () {
            // 站点授权（2026-12-03 决策）：新建站点只允许超管；客户账号由运营在后台开站后授权
            $this->guardSuper();

            $data = $this->input();

            $name = trim((string) ($data['name'] ?? ''));
            $code = trim((string) ($data['code'] ?? ''));
            if ($name === '') {
                throw new ValidateException('站点名称不能为空');
            }
            if (mb_strlen($name) > 100) {
                throw new ValidateException('站点名称最长 100 个字符');
            }
            if ($code === '') {
                throw new ValidateException('站点标识 code 不能为空（用于 /siteweb/?site={code} 与图片目录）');
            }
            if (!preg_match('/^[a-z][a-z0-9\-_]{1,31}$/', $code)) {
                throw new ValidateException('站点标识只能是小写字母开头的 2~32 位字母/数字/连字符/下划线');
            }

            $theme = trim((string) ($data['theme_code'] ?? 'default')) ?: 'default';
            if ($theme !== 'default' && !isset(SiteApiService::themes()[$theme])) {
                throw new ValidateException('主题包不存在：' . $theme);
            }
            $layout = trim((string) ($data['layout_key'] ?? 'default')) ?: 'default';
            if (!isset(SiteApiService::layouts()[$layout])) {
                throw new ValidateException('骨架不存在：' . $layout);
            }

            $row = [
                'name'            => $name,
                'code'            => $code,
                'domain'          => trim((string) ($data['domain'] ?? '')),
                'theme_code'      => $theme,
                'layout_key'      => $layout,
                'default_lang'    => trim((string) ($data['default_lang'] ?? 'zh-cn')) ?: 'zh-cn',
                'logo'            => trim((string) ($data['logo'] ?? '')),
                'phone'           => trim((string) ($data['phone'] ?? '')),
                'email'           => trim((string) ($data['email'] ?? '')),
                'address'         => trim((string) ($data['address'] ?? '')),
                'icp'             => trim((string) ($data['icp'] ?? '')),
                'seo_title'       => trim((string) ($data['seo_title'] ?? '')),
                'seo_keywords'    => trim((string) ($data['seo_keywords'] ?? '')),
                'seo_description' => trim((string) ($data['seo_description'] ?? '')),
                'status'          => isset($data['status']) ? (int) $data['status'] : 1,
                'sortid'          => (int) ($data['sortid'] ?? 0),
            ];

            $siteId = SiteService::add($row);
            $site   = \data\model\Site::find($siteId);

            if ($this->bool('with_defaults', false)) {
                SiteApiService::seedStarter($site);
            }

            SiteApiService::publish($site, $this->userId());

            return $this->ok([
                'site' => SiteApiService::siteSummary($site),
            ], '站点已创建');
        });
    }

    /**
     * 站点详情
     *
     * GET /api/sites/{site}
     *
     * @return \think\response\Json
     */
    public function read()
    {
        return $this->run(function () {
            $site = $this->siteOrFail($this->str('site'));

            return $this->ok(SiteApiService::siteSummary($site));
        });
    }

    /**
     * 修改站点
     *
     * PUT /api/sites/{site}
     *
     * 只更新提交了的字段（PATCH 语义）；code 变更会改变前台调试入口与图片目录，慎用。
     *
     * @return \think\response\Json
     */
    public function update()
    {
        return $this->run(function () {
            $site = $this->siteOrFail($this->str('site'));
            $data = $this->input();

            $allowed = [
                'name', 'code', 'domain', 'theme_code', 'layout_key', 'default_lang',
                'logo', 'phone', 'email', 'address', 'icp',
                'seo_title', 'seo_keywords', 'seo_description', 'status', 'sortid',
                // 站点级扩展配置（JSON 文本）：统计 ID、预览开关等（2026-12-02）
                'extra',
            ];
            $patch = [];
            foreach ($allowed as $field) {
                if (array_key_exists($field, $data)) {
                    $patch[$field] = is_string($data[$field]) ? trim($data[$field]) : $data[$field];
                }
            }

            // extra 是 JSON 文本列：非法 JSON 会让前台解析静默失败，这里前置拦截
            if (isset($patch['extra']) && trim((string) $patch['extra']) !== '') {
                if (!is_array(json_decode((string) $patch['extra'], true))) {
                    throw new ValidateException('extra 必须是合法的 JSON 对象，例如 {"analytics":"G-XXXX"}');
                }
            }
            if ($patch === []) {
                throw new ValidateException('没有可更新的字段');
            }

            if (isset($patch['theme_code']) && $patch['theme_code'] !== 'default'
                && !isset(SiteApiService::themes()[(string) $patch['theme_code']])) {
                throw new ValidateException('主题包不存在：' . $patch['theme_code']);
            }
            if (isset($patch['layout_key']) && !isset(SiteApiService::layouts()[(string) $patch['layout_key']])) {
                throw new ValidateException('骨架不存在：' . $patch['layout_key']);
            }
            if (isset($patch['code']) && !preg_match('/^[a-z][a-z0-9\-_]{1,31}$/', (string) $patch['code'])) {
                throw new ValidateException('站点标识只能是小写字母开头的 2~32 位字母/数字/连字符/下划线');
            }

            $patch['id'] = (int) $site->id;
            $warnings = [];
            if (isset($patch['code']) && (string) $patch['code'] !== (string) $site->code) {
                $warnings[] = '站点 code 已变更：已有上传仍留在 site/' . $site->code . '/（本地或 OSS），不会自动迁移；新上传走新前缀';
            }
            SiteService::update($patch);
            $site = \data\model\Site::find((int) $site->id);

            SiteApiService::publish($site, $this->userId());

            return $this->ok([
                'site'     => SiteApiService::siteSummary($site),
                'warnings' => $warnings,
            ], '站点已更新');
        });
    }

    /**
     * 软删除站点（级联软删页面/区块/内容/域名，并清理菜单与 CSS）
     *
     * DELETE /api/sites/{site}?confirm={code}
     *
     * 危险操作必须显式确认：`confirm` 必须等于站点 code，避免 AI Agent 误删。
     *
     * @return \think\response\Json
     */
    public function delete()
    {
        return $this->run(function () {
            $site    = $this->siteOrFail($this->str('site'));
            $confirm = $this->str('confirm');

            if ($confirm !== (string) $site->code) {
                throw new ValidateException('删除站点需要确认：请传 confirm=' . $site->code);
            }

            SiteService::delete((string) $site->id);
            // 数据层级联到页面/区块/内容/域名；菜单与 CSS 不在其级联清单里，这里补齐
            \data\model\SiteMenu::where('site_id', (int) $site->id)->update(['delete_time' => time()]);
            \data\model\SiteCss::where('site_id', (int) $site->id)->update(['delete_time' => time()]);

            SiteApiService::purgeCache((int) $site->id);

            return $this->ok(null, '站点已移入回收站');
        });
    }

    /**
     * 站点全量上下文
     *
     * GET /api/sites/{site}/context
     *
     * @return \think\response\Json
     */
    public function context()
    {
        return $this->run(function () {
            $site = $this->siteOrFail($this->str('site'));

            return $this->ok(SiteApiService::siteContext($site));
        });
    }

    /**
     * 发布快照列表
     *
     * GET /api/sites/{site}/releases
     *
     * 返回按时间倒序的快照元信息（不含快照正文）：id / 时间 / 操作者 / 备注 / 各表计数。
     *
     * @return \think\response\Json
     */
    public function releases()
    {
        return $this->run(function () {
            $site = $this->siteOrFail($this->str('site'));

            return $this->ok(['items' => SiteReleaseService::history((int) $site->id)]);
        });
    }

    /**
     * 单份快照摘要
     *
     * GET /api/sites/{site}/releases/{release}
     *
     * 不返回 data 正文（可能几 MB），只给元信息与计数；要看差异用 /diff。
     *
     * @return \think\response\Json
     */
    public function release()
    {
        return $this->run(function () {
            $site = $this->siteOrFail($this->str('site'));
            $id   = $this->str('release');
            $snap = SiteReleaseService::read((int) $site->id, $id);
            if ($snap === null) {
                throw new \RuntimeException('快照不存在或不属于本站点');
            }
            unset($snap['data']);

            return $this->ok($snap);
        });
    }

    /**
     * 快照与当前状态的差异
     *
     * GET /api/sites/{site}/releases/{release}/diff
     *
     * 回滚前用它判断影响面：各表新增/删除/修改条数 + 前 5 条样例主键。
     *
     * @return \think\response\Json
     */
    public function releaseDiff()
    {
        return $this->run(function () {
            $site = $this->siteOrFail($this->str('site'));
            $diff = SiteReleaseService::diff((int) $site->id, $this->str('release'));
            if ($diff === null) {
                throw new \RuntimeException('快照不存在或不属于本站点');
            }

            return $this->ok($diff);
        });
    }

    /**
     * 回滚到指定快照
     *
     * POST /api/sites/{site}/releases/{release}/rollback
     *
     * 服务层会先自动备份当前状态，再在事务内整体替换；回滚后立即清缓存。
     *
     * @return \think\response\Json
     */
    public function rollback()
    {
        return $this->run(function () {
            $site = $this->siteOrFail($this->str('site'));
            $id   = $this->str('release');
            $res  = SiteReleaseService::restore($site, $id, $this->userId());
            if (empty($res['ok'])) {
                throw new \RuntimeException((string) ($res['msg'] ?? '回滚失败'));
            }

            return $this->ok($res, '回滚成功');
        });
    }

    /**
     * 删除一份快照
     *
     * DELETE /api/sites/{site}/releases/{release}
     *
     * @return \think\response\Json
     */
    public function deleteRelease()
    {
        return $this->run(function () {
            $site = $this->siteOrFail($this->str('site'));
            $id   = $this->str('release');
            if (!SiteReleaseService::delete((int) $site->id, $id)) {
                throw new \RuntimeException('快照删除失败或不存在');
            }

            return $this->ok(null, '快照已删除');
        });
    }

    /**
     * 站点巡检
     *
     * GET /api/sites/{site}/health
     *
     * @return \think\response\Json
     */
    public function health()
    {
        return $this->run(function () {
            $site = $this->siteOrFail($this->str('site'));

            return $this->ok(SiteApiService::audit($site));
        });
    }

    /**
     * 最近一次发布记录
     *
     * GET /api/sites/{site}/publish
     *
     * 返回发布快照（操作者/时间/计数/URL），没有发布过时 `last_publish` 为 null。
     *
     * @return \think\response\Json
     */
    public function lastPublish()
    {
        return $this->run(function () {
            $site = $this->siteOrFail($this->str('site'));

            return $this->ok([
                'last_publish' => SiteApiService::lastPublish((int) $site->id),
                'urls'         => SiteApiService::siteUrls($site),
            ]);
        });
    }

    /**
     * 发布站点（清缓存 + 记录快照）
     *
     * POST /api/sites/{site}/publish
     *
     * @return \think\response\Json
     */
    public function publish()
    {
        return $this->run(function () {
            $site = $this->siteOrFail($this->str('site'));

            return $this->ok(SiteApiService::publish($site, $this->userId()), '发布成功');
        });
    }

    /**
     * 仅清理整页缓存
     *
     * POST /api/sites/{site}/cache/purge
     *
     * @return \think\response\Json
     */
    public function purge()
    {
        return $this->run(function () {
            $site = $this->siteOrFail($this->str('site'));
            $count = SiteApiService::purgeCache((int) $site->id);

            return $this->ok(['cache_cleared' => $count], '缓存已清理');
        });
    }

    /**
     * 定时发布队列
     *
     * GET /api/sites/{site}/schedule
     *
     * 返回：待发布（status=1 且 publish_at 未来）、最近已发布（status=1 且到点）、草稿。
     * 前台的"到点自动可见"由 publish_at 条件实现，本接口只做可观测与触发缓存失效。
     *
     * @return \think\response\Json
     */
    public function schedule()
    {
        return $this->run(function () {
            $site   = $this->siteOrFail($this->str('site'));
            $siteId = (int) $site->id;
            $now    = date('Y-m-d H:i:s');

            $pending = SiteContent::where('site_id', $siteId)
                ->where('status', 1)
                ->where('publish_at', '>', $now)
                ->order('publish_at asc')
                ->limit(50)
                ->select()
                ->toArray();

            $published = SiteContent::where('site_id', $siteId)
                ->where('status', 1)
                ->where(function ($q) use ($now) {
                    $q->whereNull('publish_at')->whereOr('publish_at', '<=', $now);
                })
                ->order('publish_at desc, id desc')
                ->limit(20)
                ->select()
                ->toArray();

            $drafts = SiteContent::where('site_id', $siteId)
                ->where('status', 0)
                ->order('update_time desc, id desc')
                ->limit(50)
                ->select()
                ->toArray();

            return $this->ok([
                'now'       => $now,
                'pending'   => $pending,
                'published' => $published,
                'drafts'    => $drafts,
                'counts'    => [
                    'pending'   => count($pending),
                    'published' => count($published),
                    'drafts'    => count($drafts),
                ],
            ]);
        });
    }

    /**
     * 触发一次"到点发布"检查
     *
     * POST /api/sites/{site}/schedule/run
     *
     * 设计说明：前台按 `publish_at <= now` 实时过滤，**不需要**把 status 从 0 改成 1；
     * 本接口只负责"清掉可能缓存了旧结果的整页缓存"，并回执当前到点条目。
     *
     * @return \think\response\Json
     */
    public function runSchedule()
    {
        return $this->run(function () {
            $site   = $this->siteOrFail($this->str('site'));
            $siteId = (int) $site->id;
            $now    = date('Y-m-d H:i:s');

            $due = SiteContent::where('site_id', $siteId)
                ->where('status', 1)
                ->where('publish_at', '<=', $now)
                ->where('publish_at', '>', date('Y-m-d H:i:s', time() - 3600))
                ->order('publish_at asc')
                ->select()
                ->toArray();

            $cleared = SiteApiService::purgeCache($siteId);

            return $this->ok([
                'checked_at'    => $now,
                'due'           => $due,
                'due_count'     => count($due),
                'cache_cleared' => $cleared,
            ], '已检查到点内容');
        });
    }

    /**
     * 域名列表
     *
     * GET /api/sites/{site}/domains
     *
     * @return \think\response\Json
     */
    public function domains()
    {
        return $this->run(function () {
            $site = $this->siteOrFail($this->str('site'));

            return $this->ok(['rows' => SiteApiService::domains((int) $site->id)]);
        });
    }

    /**
     * 新增域名
     *
     * POST /api/sites/{site}/domains
     * Body: {"domain":"www.example.com","is_primary":1,"status":1}
     *
     * @return \think\response\Json
     */
    public function addDomain()
    {
        return $this->run(function () {
            $site   = $this->siteOrFail($this->str('site'));
            $domain = $this->normalizeDomain($this->str('domain'));
            // 唯一索引不含 delete_time：回收站里的同名域名也占位，命中则还原复用
            $exists = SiteDomain::withTrashed()->where('domain', $domain)->find();
            if ($exists) {
                if (empty($exists->delete_time) && (int) $exists->site_id !== (int) $site->id) {
                    throw new ValidateException('域名已被占用：' . $domain);
                }
                if (!empty($exists->delete_time)) {
                    $exists->restore();
                }
                $primary = $this->bool('is_primary', false);
                if ($primary) {
                    SiteDomain::where('site_id', (int) $site->id)->update(['is_primary' => 0]);
                }
                $exists->save([
                    'site_id'    => (int) $site->id,
                    'is_primary' => $primary ? 1 : 0,
                    'status'     => $this->int('status', 1) ? 1 : 0,
                ]);
                SiteApiService::publish($site, $this->userId());

                return $this->ok(['domain' => $exists->toArray()], '域名已恢复并绑定');
            }

            $primary = $this->bool('is_primary', false);
            if ($primary) {
                SiteDomain::where('site_id', (int) $site->id)->update(['is_primary' => 0]);
            }

            $row = SiteDomain::create([
                'site_id'    => (int) $site->id,
                'domain'     => $domain,
                'is_primary' => $primary ? 1 : 0,
                'status'     => $this->int('status', 1) ? 1 : 0,
                'create_time' => time(),
            ]);

            SiteApiService::publish($site, $this->userId());

            return $this->ok(['domain' => $row->toArray()], '域名已绑定');
        });
    }

    /**
     * 修改域名
     *
     * PUT /api/domains/{id}
     *
     * @return \think\response\Json
     */
    public function updateDomain()
    {
        return $this->run(function () {
            $id   = $this->int('id');
            $row  = SiteDomain::where('id', $id)->whereNull('delete_time')->find();
            if (!$row) {
                throw new \RuntimeException('域名记录不存在');
            }
            // 站点级授权：域名没有 site 参数，按行内 site_id 校验（domain 属管理档）
            $this->guardSite((int) $row->site_id);

            $data = [];
            if ($this->str('domain') !== '') {
                $domain = $this->normalizeDomain($this->str('domain'));
                // 含回收站：软删行仍占唯一索引，命中时明确提示而不是放行后撞 1062
                $dup = SiteDomain::withTrashed()
                    ->where('domain', $domain)
                    ->where('id', '<>', $id)
                    ->find();
                if ($dup) {
                    $hint = !empty($dup->delete_time) ? '（该域名在回收站里占着唯一槽）' : '';
                    throw new ValidateException('域名已被占用：' . $domain . $hint);
                }
                $data['domain'] = $domain;
            }
            if (array_key_exists('is_primary', $this->input())) {
                $primary = $this->bool('is_primary', false);
                if ($primary) {
                    SiteDomain::where('site_id', (int) $row->site_id)->update(['is_primary' => 0]);
                }
                $data['is_primary'] = $primary ? 1 : 0;
            }
            if (array_key_exists('status', $this->input())) {
                $data['status'] = $this->int('status') ? 1 : 0;
            }
            if ($data === []) {
                throw new ValidateException('没有可更新的字段');
            }

            $row->save($data);
            SiteApiService::purgeCache((int) $row->site_id);

            return $this->ok(['domain' => $row->toArray()], '域名已更新');
        });
    }

    /**
     * 删除域名（软删）
     *
     * DELETE /api/domains/{id}
     *
     * @return \think\response\Json
     */
    public function deleteDomain()
    {
        return $this->run(function () {
            $row = SiteDomain::where('id', $this->int('id'))->whereNull('delete_time')->find();
            if (!$row) {
                throw new \RuntimeException('域名记录不存在');
            }
            // 站点级授权：域名没有 site 参数，按行内 site_id 校验
            $this->guardSite((int) $row->site_id);
            $row->delete();
            SiteApiService::purgeCache((int) $row->site_id);

            return $this->ok(null, '域名已删除');
        });
    }

    /**
     * 按蓝图建站 / 改站（幂等）
     *
     * POST /api/sites/apply
     * Body: {
     *   "dry_run": 0,
     *   "mode": "merge",              // merge=已有则更新；create=只新建
     *   "blueprint": { "site": {...}, "pages": [...], "menus": {...},
     *                  "categories": [...], "contents": [...], "css": [...] }
     * }
     *
     * 返回逐项计划与落库结果；`dry_run=1` 只校验不写库。
     *
     * @return \think\response\Json
     */
    public function apply()
    {
        return $this->run(function () {
            $blueprint = $this->arr('blueprint');
            if ($blueprint === []) {
                // 允许直接把蓝图放在顶层（少一层嵌套，写脚本更顺手）
                $blueprint = $this->input();
                unset($blueprint['dry_run'], $blueprint['mode']);
            }
            if ($blueprint === []) {
                throw new ValidateException('缺少 blueprint');
            }

            // 站点授权（2026-12-03 决策）：
            //   · 新站 → 仅超管（开站由运营在后台做，客户不得自助扩站）；
            //   · 改站 → 按当前动作登记档位（site/apply = 可写）校验该站点授权。
            $bpSiteSpec = is_array($blueprint['site'] ?? null) ? $blueprint['site'] : [];
            $bpCode     = trim((string) ($bpSiteSpec['code'] ?? ''));
            $bpSite     = $bpCode === '' ? null : SiteApiService::findSite($bpCode);
            if ($bpSite === null) {
                $this->guardSuper();
            } else {
                SiteGrantService::assertSite($this->userId(), (int) $bpSite->id, $this->needLevel());
            }

            $result = BlueprintService::apply($blueprint, [
                'dry_run' => $this->bool('dry_run', false),
                'mode'    => $this->str('mode', 'merge'),
                'operator' => $this->userId(),
            ]);

            return $this->ok($result, !empty($result['dry_run']) ? '蓝图校验通过（未写库）' : '蓝图已应用');
        });
    }

    /**
     * 域名归一化：只存主机名（协议/端口/路径一律剥掉）
     *
     * @param string $domain
     * @return string
     * @throws ValidateException
     */
    private function normalizeDomain(string $domain): string
    {
        $domain = strtolower(trim($domain));
        $domain = (string) preg_replace('#^https?://#i', '', $domain);
        $domain = (string) preg_replace('#/.*$#', '', $domain);
        $domain = (string) preg_replace('#:\d+$#', '', $domain);

        if ($domain === '' || !preg_match('/^[a-z0-9]([a-z0-9\-\.]*[a-z0-9])?$/', $domain)) {
            throw new ValidateException('域名格式不正确：只填主机名，如 www.example.com');
        }

        return $domain;
    }
}
