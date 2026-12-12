<?php
namespace app\admin\controller;

use app\BaseController;
use data\model\Notice as NoticeModel;

/**
 * 站内通知 · 收件箱接口（蓝图）
 *
 * 为什么要单独一个控制器：容器页会轮询 `/{app}/Inbox/unread` 拉未读通知；
 * 新应用若没有这个控制器，每页都会在控制台打 404（2026-11-18 宠物殡葬真机实测）。
 * 本文件是 `app/{应用}/controller/Inbox.php` 的克隆源，生成应用骨架时随控制器目录一起落地。
 *
 * 契约：
 *   GET  /{app}/Inbox/unread?limit=20 → {"status":"00","data":{"count":N,"items":[...]}}
 *   POST /{app}/Inbox/read {"ids":[...]} 或 {"all":1} → {"status":"00","data":{"read":N}}
 *
 * @author guangtui
 */
class Inbox extends BaseController
{
    /** 单次最多返回多少条 */
    private const MAX_LIMIT = 50;

    public function unread()
    {
        $uid = $this->sessionUid();
        if ($uid === null) {
            return json(['status' => '01', 'msg' => '未登录或会话已失效']);
        }

        $limit = (int) $this->request->param('limit', 20);
        $limit = max(1, min(self::MAX_LIMIT, $limit));

        $count = NoticeModel::where('user_id', $uid)->where('is_read', 0)->count();
        $rows  = NoticeModel::where('user_id', $uid)
            ->where('is_read', 0)
            ->field('id,type,title,body,link,create_time')
            ->order('id', 'desc')
            ->limit($limit)
            ->select()
            ->toArray();

        return json([
            'status' => '00',
            'msg'    => 'ok',
            'data'   => ['count' => (int) $count, 'items' => $rows],
        ]);
    }

    public function read()
    {
        $uid = $this->sessionUid();
        if ($uid === null) {
            return json(['status' => '01', 'msg' => '未登录或会话已失效']);
        }

        $all = (int) $this->request->param('all', 0) === 1;
        $now = time();

        if ($all) {
            $n = NoticeModel::where('user_id', $uid)->where('is_read', 0)
                ->update(['is_read' => 1, 'read_time' => $now, 'update_time' => $now]);
            return json(['status' => '00', 'msg' => 'ok', 'data' => ['read' => (int) $n]]);
        }

        $raw = $this->request->param('ids', []);
        if (is_string($raw)) {
            $raw = $raw === '' ? [] : explode(',', $raw);
        }
        $ids = [];
        foreach ((array) $raw as $v) {
            $v = trim((string) $v);
            if ($v !== '') {
                $ids[] = $v;
            }
        }
        if ($ids === []) {
            return json(['status' => '01', 'msg' => 'ids 不能为空（或用 all=1 全部已读）']);
        }

        $n = NoticeModel::where('user_id', $uid)->where('is_read', 0)->whereIn('id', $ids)
            ->update(['is_read' => 1, 'read_time' => $now, 'update_time' => $now]);

        return json(['status' => '00', 'msg' => 'ok', 'data' => ['read' => (int) $n]]);
    }

    private function sessionUid(): ?string
    {
        // 会话键随应用生成（Login 模板写的是 admin，生成时替换成 app_dir）
        $admin = session('admin');
        if (!is_array($admin) || $admin === [] || session('admin_sign') !== data_auth_sign($admin)) {
            return null;
        }
        $uid = (string) ($admin['pk_id'] ?? '');
        return $uid === '' ? null : $uid;
    }
}
