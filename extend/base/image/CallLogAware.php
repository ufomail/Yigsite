<?php
namespace base\image;

/**
 * 「能报告最近一次出站调用流水 id」的引擎
 *
 * ## 为什么用**可选接口**而不是往 `Engine` 里加方法
 * `Engine` 是三个驱动的公共契约（http / multipart / local），往它加方法就得让
 * `LocalEngine` 也实现一个它根本没有的概念（本地算子不会产生出站调用流水）。
 * 而"能不能对账"只对**走 HTTP 的**引擎有意义 —— 于是做成可选接口，谁有能力谁实现，
 * 上层用 `instanceof` 探测（见 `Matting::costLogId()`）。
 */
interface CallLogAware
{
    /**
     * 最近一次出站调用在 `cd_interop_log` 里的记录 id
     *
     * @return string 空串 = 本次没写流水（被配置关掉 / 库只读 / 写入异常）
     */
    public function lastCallLogId(): string;
}
