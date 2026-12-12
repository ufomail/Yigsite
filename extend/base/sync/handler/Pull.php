<?php

namespace base\sync\handler;

use base\job\Handler;
use base\sync\Contract;
use base\sync\Executor;
use base\sync\Sync;
use base\sync\SyncException;

/**
 * 拉取任务（`sync.pull`）：外部 → 本地
 *
 * 载荷：`{"code": "<契约 code>"}`（可选 `limit` 用于联调限量）
 *
 * 失败语义（**别把"配置错"当成"可重试"**）：
 *   - `SyncException`（契约缺项、映射指向不存在的列…）→ 返回 `00`：**重试一百次也不会好**，
 *     直接把原因写进 `cd_job.result_msg` 提示人改配置；
 *   - 其它异常（网络/落库瞬时错）→ 返回 `01` 交给队列退避重试；
 *   - 严格模式下出现行级错误 → `Sync::pull()` 已给 `ok=false` → 返回 `01`（水位线未推进，下一轮重拉）。
 *
 * @author guangtui
 */
final class Pull implements Handler
{
    public function handle(array $payload, array $job): array
    {
        $code = trim((string) ($payload['code'] ?? ''));
        if ($code === '') {
            return ['status' => '00', 'msg' => '载荷缺少 code（契约标识），不重试'];
        }

        $opt = [
            'job_id'  => (string) ($job['id'] ?? ''),
            'attempt' => (int) ($job['attempt'] ?? 1),
        ];
        if (isset($payload['limit'])) {
            $opt['limit'] = (int) $payload['limit'];
        }

        try {
            $stat = Sync::pull($code, $opt);
        } catch (SyncException $e) {
            return ['status' => '00', 'msg' => '配置/数据问题（不重试）：' . $e->getMessage()];
        } catch (\Throwable $e) {
            return ['status' => '01', 'msg' => '拉取异常：' . $e->getMessage()];
        }

        $msg = sprintf(
            '契约「%s」拉取 %d 行（新建 %d / 更新 %d / 跳过 %d / 失败 %d），翻页 %d%s',
            $code,
            $stat['fetched'],
            $stat['created'],
            $stat['updated'],
            $stat['skipped'],
            $stat['failed'],
            $stat['pages'],
            $stat['watermark'] !== null ? '，水位线 → ' . $stat['watermark'] : ''
        );
        if ($stat['errors'] !== []) {
            $msg .= '；首条错误：' . $stat['errors'][0];
        }

        return [
            'status' => $stat['ok'] ? '00' : '01',
            'msg'    => $msg,
            'data'   => $stat,
        ];
    }
}
