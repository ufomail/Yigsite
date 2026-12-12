<?php
namespace base\job\handler;

use base\job\Handler;
use base\job\JobRunner;

/**
 * 分批任务示例（**验收判据①「5000 条可断点续跑」的载体**）
 *
 * 它把一个"大集合"切成 `batch_total` 片，每片只处理 `batch_size` 个，处理完把**推进后的
 * 游标**通过 `data.cursor` 交回引擎。引擎据此做三件事：
 *   1. 片未跑完 → 退回待执行（同一次 work 循环里接着被抢到）；
 *   2. 游标没推进 → **判失败**（防 handler 空转把任务"跑成完成"）；
 *   3. 跑完的片（`stage`）不会因为后面的片失败而重跑。
 *
 * ## 载荷
 * | 键 | 作用 |
 * |----|------|
 * | `rows`        | 要处理的记录数组（给了就按它切；不给则按 `total` 造虚拟记录） |
 * | `total`       | 记录总条数（不给 `rows` 时用，默认 100） |
 * | `fail_at`     | 处理到第 N 条（1 基）时故意失败一次，用于验证"重试不重跑已完成的片" |
 * | `slow`        | 每条 sleep 的微秒数（验证协作式超时 `JobRunner::shouldStop`） |
 *
 * ## 为什么它"不写业务数据"
 * 内置 handler 住在 `extend/`（交付物），不得依赖 `app/`。所以本类只**统计**处理了多少条、
 * 把结果写进 `cd_job.result_msg`——断点续跑的正确性由"游标单调推进 + 片数到位"证明，
 * 不需要真写一张业务表。业务侧要样板时照这个形状抄即可。
 *
 * @author guangtui
 */
final class DemoBatch implements Handler
{
    public function handle(array $payload, array $job): array
    {
        $rows = is_array($payload['rows'] ?? null) ? array_values($payload['rows']) : null;
        if ($rows === null) {
            $rows = range(1, max(1, (int) ($payload['total'] ?? 100)));
        }
        $count = count($rows);

        $cursor = max(0, (int) ($job['cursor'] ?? 0));
        $size   = max(1, (int) ($job['batch_size'] ?? 100));
        $failAt = (int) ($payload['fail_at'] ?? 0);
        $slow   = max(0, (int) ($payload['slow'] ?? 0));

        $done = 0;
        $end  = min($count, $cursor + $size);
        for ($i = $cursor; $i < $end; $i++) {
            // 协作式超时：到点就把"已处理的这部分"作为一个批次交付掉（游标推进），下一轮接着跑
            if ($slow > 0 && JobRunner::shouldStop($job)) {
                return [
                    'status' => '00',
                    'msg'    => sprintf('到点收尾：本片处理到第 %d 条（共 %d 条），下一轮继续', $i, $count),
                    'data'   => ['cursor' => $i, 'touched' => $i - $cursor],
                ];
            }
            if ($slow > 0) {
                usleep($slow);
            }
            $done++;
            // 故意失败：**游标不推进**，因此这一条会被重试；已交付的片不会重跑
            if ($failAt > 0 && $i + 1 === $failAt) {
                return [
                    'status' => '01',
                    'msg'    => sprintf('按载荷要求在处理的第 %d 条失败（本片游标不推进，重试会从第 %d 条继续）', $failAt, $cursor),
                    'data'   => ['cursor' => $cursor, 'touched' => $done],
                ];
            }
        }

        return [
            'status' => '00',
            'msg'    => sprintf('本片处理 %d 条（游标 %d → %d，共 %d 条）', $done, $cursor, $end, $count),
            'data'   => ['cursor' => $end, 'touched' => $done],
        ];
    }
}
