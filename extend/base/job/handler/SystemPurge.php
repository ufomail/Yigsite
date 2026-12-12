<?php
namespace base\job\handler;

use base\job\Handler;
use base\job\JobService;

/**
 * 系统维护任务：清理终态任务与执行日志
 *
 * **为什么内置而不是让业务自己写**：队列表会持续增长（`cd_job` + `cd_job_log`），不清就会
 * 变成"跑得越久越慢"的隐形债。清理本身是通用逻辑、不依赖任何业务表，属于引擎该自带的收尾。
 *
 * 建议配一条计划任务（`cd_job_cron`）每天执行一次，例如 `0 4 * * *`。
 *
 * | 载荷键 | 默认 | 作用 |
 * |--------|------|------|
 * | `keep_days` | 30 | 终态任务保留天数（早于它的才清） |
 * | `dry_run`   | false | 只统计不删（先看会清多少） |
 *
 * @author guangtui
 */
final class SystemPurge implements Handler
{
    public function handle(array $payload, array $job): array
    {
        $keep = max(0, (int) ($payload['keep_days'] ?? 30));
        $dry  = !empty($payload['dry_run']);

        // 先探活：表不存在时给一句人能看懂的话，而不是让 SQL 异常冒到日志里
        try {
            $stat = JobService::purge($keep, $dry);
        } catch (\Throwable $e) {
            return ['status' => '01', 'msg' => '清理失败：' . $e->getMessage()];
        }

        return [
            'status' => '00',
            'msg'    => sprintf(
                '%s：清理 %d 条终态任务、%d 条执行日志（保留最近 %d 天）',
                $dry ? '【干跑】' : '已完成',
                $stat['jobs'],
                $stat['logs'],
                $keep
            ),
            'data' => $stat,
        ];
    }
}
