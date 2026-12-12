<?php
namespace base\job;

/**
 * 任务处理器契约
 *
 * 实现本接口的类可在 `config/job.php` 的 `handlers` 里按「类型 => 类名」登记。
 * 引擎只要求这一个方法 —— 不强制继承任何基类，业务侧怎么写都行。
 *
 * ## 两条必须遵守的约定（引擎无法替你保证）
 * 1. **幂等**：任务可能因失败重试、租约超时回收、人工重试而**被执行多次**。凡是写库/调外部
 *    的动作，都要用 `$job['idempotent_key']`（或"业务主键 + 目标状态"）自行防重。
 *    引擎保证的是"同一时刻只有一个 worker 在跑这一行"，**不保证"只跑一次"** —— 这是队列的
 *    常态，别指望引擎兜。
 * 2. **分批**：`batch_total > 1` 时，handler 只处理 `cursor` 起的 `batch_size` 个，处理完把
 *    **新的 cursor** 通过返回值带回（`data.cursor`）。不返回 cursor 视为"这一批没推进"，
 *    引擎会把任务判为失败（防"空转把任务跑成完成"）。
 *
 * @author guangtui
 */
interface Handler
{
    /**
     * 执行任务
     *
     * @param array $payload 业务载荷（`cd_job.payload` JSON 解码后的数组）
     * @param array $job     当前任务行快照（只读），关键键：
     *                       `id` / `type` / `attempt` / `batch_index` / `batch_total` / `batch_size` /
     *                       `cursor` / `total` / `idempotent_key`
     * @return array{status:string,msg?:string,data?:mixed,cursor?:int}
     *                       `status` 只认 `'00'`（成功）与 `'01'`（失败可重试）
     */
    public function handle(array $payload, array $job): array;
}
