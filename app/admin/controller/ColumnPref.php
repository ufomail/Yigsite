<?php
declare(strict_types=1);

namespace app\admin\controller;

use data\model\UserColumnPref;
use think\response\Json;

/**
 * 列表列偏好控制器（每用户：显示列 + 列序，跨浏览器持久化）
 *
 * 背景与范围见 docs/superpowers/specs/2026-09-06-user-column-preference-design.md：
 * 列表页（Bootstrap Table，`data-gtsys-table`）由 gtsys.js 在渲染前按
 * 「生成期默认列 × 本用户偏好」merge，偏好按 user + menu_id + view_name 唯一存储
 * （cd_user_column_pref），只存"期望列序 + 显式隐藏集合"，字段增删后按默认列自动容错。
 *
 * 数据来源：列表 `<table>` 上的 `data-menu-id` / `data-view-name`（ViewGenerator 生成期输出）。
 * 安全：user_id 一律取登录 session（不信任客户端传参）；menu_id/view/列名均做白名单清洗。
 *
 * 本文件是应用蓝图（template/admin）副本：新建 admin 应用时随骨架一起克隆，
 * 因此每个业务后台都自带列偏好能力，无需逐个二开。
 */
class ColumnPref extends Admin
{
    /**
     * 读取当前用户在某菜单/视图下的列偏好（未设置返回空 order/hidden）
     */
    public function get(): Json
    {
        $userId = $this->userId();
        if ($userId <= 0) {
            return json(['status' => '01', 'msg' => '登录信息失效']);
        }
        $menuId = $this->request->get('menu_id', 0);
        if (empty($menuId)) {
            return json(['status' => '01', 'msg' => '缺少 menu_id']);
        }
        $view = $this->viewName((string) $this->request->get('view', ''));

        $row  = $this->findRow($userId, $menuId, $view);
        $pref = [];
        if ($row && !empty($row->pref)) {
            $decoded = json_decode((string) $row->pref, true);
            $pref    = is_array($decoded) ? $decoded : [];
        }

        return json([
            'status' => '00',
            'data'   => [
                'order'  => $this->cleanList((array) ($pref['order'] ?? [])),
                'hidden' => $this->cleanList((array) ($pref['hidden'] ?? [])),
            ],
        ]);
    }

    /**
     * 保存列偏好（全量覆盖该 user+menu+view 的偏好）
     */
    public function save(): Json
    {
        $userId = $this->userId();
        if ($userId <= 0) {
            return json(['status' => '01', 'msg' => '登录信息失效']);
        }
        $menuId = $this->request->post('menu_id', 0);
        if (empty($menuId)) {
            return json(['status' => '01', 'msg' => '缺少 menu_id']);
        }
        $view   = $this->viewName((string) $this->request->post('view', ''));
        $order  = $this->cleanList((array) $this->request->post('order/a', []));
        $hidden = $this->cleanList((array) $this->request->post('hidden/a', []));

        $pref = json_encode(['order' => $order, 'hidden' => $hidden], JSON_UNESCAPED_UNICODE);
        $row  = $this->findRow($userId, $menuId, $view);
        if ($row) {
            $row->save(['pref' => $pref, 'update_time' => time()]);
        } else {
            UserColumnPref::create([
                'user_id'     => $userId,
                'menu_id'     => $menuId,
                'view_name'   => $view,
                'pref'        => $pref,
                'update_time' => time(),
            ]);
        }

        return json(['status' => '00', 'msg' => '已保存列设置']);
    }

    /**
     * 恢复默认列（删除该 user+menu+view 的偏好行）
     */
    public function reset(): Json
    {
        $userId = $this->userId();
        if ($userId <= 0) {
            return json(['status' => '01', 'msg' => '登录信息失效']);
        }
        $menuId = $this->request->post('menu_id', 0);
        if (empty($menuId)) {
            return json(['status' => '01', 'msg' => '缺少 menu_id']);
        }
        $view = $this->viewName((string) $this->request->post('view', ''));

        $row = $this->findRow($userId, $menuId, $view);
        if ($row) {
            // 偏好属配置数据，物理删除（避免软删记录随反复保存堆积）
            $row->force()->delete();
        }

        return json(['status' => '00', 'msg' => '已恢复默认列']);
    }

    /**
     * 当前登录用户主键（按应用登录配置的 login_pk 读取会话）
     */
    private function userId(): string
    {
        $cfg = app_login_cfg();
        // 主键可为 int 自增或 CHAR(26) ULID（2026-09-24）：统一按字符串返回，不得 (int) 强转
        return (string) session('admin.' . $cfg['login_pk']);
    }

    /**
     * 查偏好行
     */
    private function findRow($userId, $menuId, string $view): ?UserColumnPref
    {
        return UserColumnPref::where('user_id', $userId)
            ->where('menu_id', $menuId)
            ->where('view_name', $view)
            ->find();
    }

    /**
     * 视图名白名单化（index / recycle / batchUpdate…），非法值回落 index
     */
    private function viewName(string $view): string
    {
        $view = trim($view);
        return preg_match('/^\w{1,30}$/', $view) ? $view : 'index';
    }

    /**
     * 列名清单清洗：去空、去重、只保留合法标识符，防脏键入库
     */
    private function cleanList(array $list): array
    {
        $out = [];
        foreach ($list as $item) {
            $item = trim((string) $item);
            if ($item !== '' && preg_match('/^\w{1,64}$/', $item)) {
                $out[$item] = $item;
            }
        }
        return array_values($out);
    }
}
