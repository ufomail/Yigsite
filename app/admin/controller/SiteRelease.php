<?php
/**
 * 发布与回滚
 * ============================================================================
 * 数据来源：`data\service\SiteReleaseService`（runtime/api/releases/{siteId}/）
 * 页面只做三件事：列快照、看摘要、回滚。
 * 回滚是破坏性操作：服务层会先自动备份当前状态，再在事务里整体替换。
 *
 * @author guangtui
 */

namespace app\admin\controller;

use data\model\Site;
use data\model\User;
use data\service\SiteReleaseService;
use think\response\Json;
use think\response\View;

class SiteRelease extends Admin
{
    /**
     * 快照列表
     */
    public function index(): View
    {
        $sites  = $this->scopeSites(Site::field('id,name,code'))->order('sortid asc,id asc')->select();
        $siteId = (int) input('get.site_id', 0);
        if ($siteId <= 0 && count($sites) > 0) {
            $siteId = (int) $sites[0]->id;
        }
        // 非超管只能看自己站点的快照；URL 里换 site_id 也拿不到别站数据
        if ($siteId > 0 && !$this->canAccessSite($siteId)) {
            $siteId = 0;
        }

        $rows = $siteId > 0 ? SiteReleaseService::history($siteId) : [];
        $rows = $this->withOperatorName($rows);

        $this->view->assign([
            'sites'  => $sites,
            'siteId' => $siteId,
            'rows'   => $rows,
        ]);

        return view('index');
    }

    /**
     * 快照摘要（layer 弹窗）
     */
    public function view(): View
    {
        $siteId = (int) input('get.site_id', 0);
        $id     = (string) input('get.id', '');
        if ($siteId > 0 && !$this->canAccessSite($siteId)) {
            $siteId = 0;
        }
        $snap   = $siteId > 0 ? SiteReleaseService::read($siteId, $id) : null;

        $meta   = null;
        $counts = [];
        if ($snap !== null) {
            $operator = (string) ($snap['operator'] ?? '');
            if ($operator !== '') {
                $rows     = $this->withOperatorName([['operator' => $operator]]);
                $operator = (string) ($rows[0]['operator_name'] ?? $operator);
            }
            $meta = [
                'created_at' => (string) ($snap['created_at'] ?? ''),
                'operator'   => $operator,
                'remark'     => (string) ($snap['remark'] ?? ''),
            ];
            $labels = [
                'pages' => '页面', 'blocks' => '区块', 'placements' => '放置',
                'contents' => '内容', 'categories' => '分类', 'menus' => '菜单',
                'css' => 'CSS', 'js' => 'JS',
            ];
            foreach ((array) ($snap['counts'] ?? []) as $key => $value) {
                $counts[$labels[$key] ?? $key] = (int) $value;
            }
        }

        $this->view->assign([
            'siteId' => $siteId,
            'id'     => $id,
            'snap'   => $snap,
            'meta'   => $meta,
            'counts' => $counts,
            'pages'  => $snap ? array_slice((array) ($snap['data']['pages'] ?? []), 0, 10) : [],
        ]);

        return view('view');
    }

    /**
     * 回滚到指定快照（POST）
     */
    public function rollback(): Json
    {
        $siteId = (int) input('post.site_id', 0);
        $id     = (string) input('post.id', '');
        if ($siteId <= 0 || !$this->canAccessSite($siteId)) {
            return json(['status' => '01', 'msg' => '站点不存在或无权操作']);
        }
        $site   = Site::find($siteId);

        if ($site === null) {
            return json(['status' => '01', 'msg' => '站点不存在']);
        }

        try {
            $result = SiteReleaseService::restore($site, $id, $this->operator());
        } catch (\Throwable $e) {
            return json(['status' => '01', 'msg' => '回滚失败：' . $e->getMessage()]);
        }

        if (empty($result['ok'])) {
            return json(['status' => '01', 'msg' => (string) ($result['msg'] ?? '回滚失败')]);
        }

        return json([
            'status' => '00',
            'msg'    => (string) $result['msg'] . '；回滚前状态已备份为 ' . (string) $result['backup'],
        ]);
    }

    /**
     * 站点查询追加行级数据权限（owner_id）
     *
     * @param mixed $query
     * @return mixed
     */
    private function scopeSites($query)
    {
        $scope = data_scope_where('owner_id');
        if (is_array($scope)) {
            $query->where($scope[0], $scope[1], $scope[2]);
        } elseif ($scope !== null) {
            $query->whereRaw((string) $scope);
        }

        return $query;
    }

    /**
     * 当前用户是否可访问该站点（超管/全部范围恒真）
     *
     * 沿用 Admin::canAccessSite()：父类已按 data_scope_where('owner_id') 收口。
     */

    /**
     * 操作人标识（用于快照元信息）
     */
    private function operator(): string
    {
        $session = (array) session('admin');

        return (string) ($session['user'] ?? $session['name'] ?? $session['user_id'] ?? 'admin');
    }

    /**
     * 把 user_id 型 operator 换成用户名（发布接口传的是 user_id）
     */
    private function withOperatorName(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $op = (string) ($row['operator'] ?? '');
            if ($op !== '' && strlen($op) >= 20) {
                $ids[] = $op;
            }
        }
        $names = [];
        if ($ids !== []) {
            try {
                $names = User::whereIn('user_id', array_values(array_unique($ids)))->column('user', 'user_id');
            } catch (\Throwable $e) {
                $names = [];
            }
        }
        foreach ($rows as &$row) {
            $op = (string) ($row['operator'] ?? '');
            $row['operator_name'] = $op === '' ? '系统' : (string) ($names[$op] ?? $op);
        }
        unset($row);

        return $rows;
    }
}
