<?php
namespace base\push;

use data\model\Notice;

/**
 * 站内通知投递（落库 + 尽力实时推送）
 *
 * ## 为什么不能只调 `Dispatcher`
 * 长连接会断（页面刷新、网络抖动、手机切后台）。只推不存 = 断线期间的消息**永久丢失**，
 * 用户永远不知道自己漏了什么。所以正确的调用顺序是：
 *
 * ```
 * Notifier::send()  →  ① 每人落一行 cd_notice（真相源）
 *                   →  ② 再尽力 Dispatcher::push（加速通道，失败无所谓）
 * ```
 *
 * ## 调用方约定
 * 业务代码**只调本类**，不要直接调 `Dispatcher` 发业务通知——
 * 直接调 Dispatcher 等于绕过了真相源，前端重连后补拉就补不到。
 * `Dispatcher` 留给"纯提示类、丢了也无所谓"的消息。
 *
 * ## 失败语义
 * 落库失败 → 返回 `saved=0` 并带 error（调用方自行决定是否重试/告警）；
 * 推送失败 → 只影响 `pushed`，**不影响已落库的通知**（用户下次连上仍能看到）。
 *
 * @author guangtui
 */
final class Notifier
{
    /** 一次最多发给多少人（防止误传大数组把一次请求拖成几千条 INSERT） */
    private const MAX_RECIPIENTS = 200;

    /**
     * 发一条通知给一批接收人
     *
     * @param string[] $uids    接收人主键（去重）
     * @param array    $payload 必须含 `title`；可选 `type` / `body` / `link`
     * @param string   $appDir  来源应用（多应用隔离用，可空）
     * @return array{saved:int,ids:array,pushed:bool,error:string}
     */
    public static function send(array $uids, array $payload, string $appDir = ''): array
    {
        $fail = static fn (string $msg): array => ['saved' => 0, 'ids' => [], 'pushed' => false, 'error' => $msg];

        $uids = array_values(array_unique(array_filter(array_map('strval', $uids), static fn ($u) => $u !== '')));
        if ($uids === []) {
            return $fail('接收人为空');
        }
        if (count($uids) > self::MAX_RECIPIENTS) {
            return $fail('接收人过多（上限 ' . self::MAX_RECIPIENTS . '）');
        }

        $type  = (string) ($payload['type'] ?? '');
        $title = trim((string) ($payload['title'] ?? ''));
        if ($title === '') {
            return $fail('title 不能为空（前端提示与列表都靠它）');
        }

        $now  = time();
        $ids  = [];
        $errs = [];

        // ① 落库：按接收人一人一行（同一通知发给多人 = 多行，便于各自标记已读）
        foreach ($uids as $uid) {
            try {
                $model = Notice::create([
                    'user_id'     => $uid,
                    'type'        => mb_substr($type, 0, 50),
                    'title'       => mb_substr($title, 0, 200),
                    'body'        => (string) ($payload['body'] ?? ''),
                    'link'        => mb_substr((string) ($payload['link'] ?? ''), 0, 500),
                    'is_read'     => 0,
                    'read_time'   => 0,
                    'app_dir'     => mb_substr($appDir, 0, 50),
                    'create_time' => $now,
                    'update_time' => $now,
                ]);
                $ids[] = $model->id;
            } catch (\Throwable $e) {
                $errs[] = $e->getMessage();
            }
        }

        if ($ids === []) {
            return $fail('落库失败：' . ($errs[0] ?? '未知错误'));
        }

        // ② 实时推送：**尽力而为**，异常与失败都不改变"已落库"这个事实
        $pushed = false;
        $pushErr = '';
        try {
            $targets = array_map(static fn ($u) => 'u:' . $u, $uids);
            $res     = Dispatcher::push($targets, $payload);
            $pushed  = (bool) ($res['ok'] ?? false);
            $pushErr = (string) ($res['error'] ?? '');
        } catch (\Throwable $e) {
            $pushErr = $e->getMessage();
        }

        return [
            'saved'  => count($ids),
            'ids'    => $ids,
            'pushed' => $pushed,
            'error'  => $pushed ? '' : ('已落库但实时推送失败：' . $pushErr),
        ];
    }
}
