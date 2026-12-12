<?php
namespace base\job\handler;

use base\job\Handler;

/**
 * 恒定失败任务（**验收判据②「失败可重试且不产生重复数据」的载体**）
 *
 * 它永远失败，因此可以稳定观察三件事：
 *   1. **退避是否生效**：`run_at` 依次后推 base、2×base、4×base…（钳到上限）；
 *   2. **重试用尽是否判失败**：`attempt > max_retry` 后落 `status=3`（终态），不再自动重跑；
 *   3. **幂等键是否拦住重复提交**：同一 `idempotent_key` 反复提交只会有**一条**任务
 *      —— 这正是"失败重试不产生重复数据"的机制证据（重试推进的是**同一行**，不是新建任务）。
 *
 * | 载荷键 | 作用 |
 * |--------|------|
 * | `msg` | 自定义失败文案 |
 *
 * @author guangtui
 */
final class DemoFail implements Handler
{
    public function handle(array $payload, array $job): array
    {
        return [
            'status' => '01',
            'msg'    => sprintf(
                '恒定失败示例（第 %d 次尝试，最多重试 %d 次）：%s',
                (int) ($job['attempt'] ?? 0) + 1,
                (int) ($job['max_retry'] ?? 0),
                (string) ($payload['msg'] ?? '未给载荷')
            ),
        ];
    }
}
