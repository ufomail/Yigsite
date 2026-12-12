<?php

namespace base\sync\handler;

use base\job\Handler;
use base\sync\Executor;
use base\sync\Sync;
use base\sync\SyncException;

/**
 * 推送任务（`sync.push`）：本地 → 外部（保存即同步的落点）
 *
 * 载荷：`{"code": "<契约 code>", "pk": "<本地主键值>"}`
 *
 * 失败语义（**核心是"非幂等动作不许自动重试"**）：
 *   - 传输类可重试错 + 契约 `unsafe_retry=1` → `01`（交给队列退避重试）；
 *   - 可重试错但 `unsafe_retry=0`（默认）→ `00` + 明确提示"需人工重放"：**外部可能已经写入**，
 *     自动重试有造重复单据的风险（对齐 Stripe「同键重放」与 OIC「同步流不可重发」的口径）；
 *   - 业务错/配置错 → `00`（不重试），原因写进 `cd_job.result_msg` 与 `cd_sync_log`。
 *
 * @author guangtui
 */
final class Push implements Handler
{
    public function handle(array $payload, array $job): array
    {
        $code = trim((string) ($payload['code'] ?? ''));
        $pk   = trim((string) ($payload['pk'] ?? ''));
        if ($code === '' || $pk === '') {
            return ['status' => '00', 'msg' => '载荷缺少 code/pk，不重试'];
        }

        try {
            $r = Sync::push($code, $pk, [
                'job_id'  => (string) ($job['id'] ?? ''),
                'attempt' => (int) ($job['attempt'] ?? 1),
            ]);
        } catch (SyncException $e) {
            return ['status' => '00', 'msg' => '配置/数据问题（不重试）：' . $e->getMessage()];
        } catch (\Throwable $e) {
            return ['status' => '01', 'msg' => '推送异常：' . $e->getMessage()];
        }

        if ($r['ok']) {
            return ['status' => '00', 'msg' => sprintf('契约「%s」推送成功（外部 ID %s）', $code, $r['ext_id']), 'data' => $r];
        }

        // 不可重试：明确告诉人"这次要手动处理"，而不是让队列默默重试三次
        if (!$r['retryable']) {
            return [
                'status' => '00',
                'msg'    => sprintf('契约「%s」推送失败（不自动重试，需人工重放）：%s', $code, $r['msg']),
                'data'   => $r,
            ];
        }

        return ['status' => '01', 'msg' => sprintf('契约「%s」推送失败：%s', $code, $r['msg']), 'data' => $r];
    }
}
