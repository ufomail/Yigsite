<?php

namespace base\sync\handler;

use base\job\Handler;
use base\sync\Sync;
use base\sync\SyncException;

/**
 * 删除任务（`sync.delete`）：本地删除 → 外部删除（**先删后回查复核**）
 *
 * 载荷：`{"code": "<契约 code>", "pk": "<本地主键值>"}`
 *
 * 与推送同样的重试纪律：外部删除是**非幂等动作**，默认不自动重试；
 * 且删除接口多数是"软删/停用"（金蝶的禁用即如此），故回查判定为"仍存在"时**只记台账不重试** ——
 * 让人来判断"这是禁用还是真没删掉"，避免自动重试把别的记录误删。
 *
 * @author guangtui
 */
final class Delete implements Handler
{
    public function handle(array $payload, array $job): array
    {
        $code = trim((string) ($payload['code'] ?? ''));
        $pk   = trim((string) ($payload['pk'] ?? ''));
        if ($code === '' || $pk === '') {
            return ['status' => '00', 'msg' => '载荷缺少 code/pk，不重试'];
        }

        try {
            $r = Sync::delete($code, $pk, [
                'job_id'  => (string) ($job['id'] ?? ''),
                'attempt' => (int) ($job['attempt'] ?? 1),
            ]);
        } catch (SyncException $e) {
            return ['status' => '00', 'msg' => '配置/数据问题（不重试）：' . $e->getMessage()];
        } catch (\Throwable $e) {
            return ['status' => '01', 'msg' => '删除异常：' . $e->getMessage()];
        }

        if ($r['ok']) {
            return ['status' => '00', 'msg' => sprintf('契约「%s」删除完成（外部 ID %s）：%s', $code, $r['ext_id'], $r['msg']), 'data' => $r];
        }

        return [
            'status' => $r['retryable'] ? '01' : '00',
            'msg'    => sprintf('契约「%s」删除未完成：%s', $code, $r['msg']),
            'data'   => $r,
        ];
    }
}
