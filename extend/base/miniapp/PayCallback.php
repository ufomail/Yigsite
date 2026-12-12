<?php

namespace base\miniapp;

use base\PayOrderResolver;
use think\facade\Db;
use think\facade\Log;

/**
 * 支付成功回调 → 业务订单状态（通用映射版，2026-10-23）
 *
 * `PaymentService::notify()` 在业务钩子配置为空、但已配 `wx_pay_order_table` 时，
 * 默认调用本类 `handle()`：按商户订单号定位订单、校验金额、把状态推进为已支付。
 * 业务订单表结构不同，用 `wx_pay_order_*` 字段映射覆盖；复杂履约/发货/分账仍应
 * 配 `wx_pay_callback_class` 指向业务 Service。
 *
 * 幂等：已是 `wx_pay_order_paid_status` 的订单直接返回；金额不一致/订单不存在抛异常，
 * PaymentService 会把流水置 FAIL 并回 400，让微信重推而不是静默吞掉。
 */
class PayCallback
{
    /** @throws \RuntimeException 未配置/订单不存在/金额不一致/更新失败 */
    public static function handle(array $notify): void
    {
        $tradeState = strtoupper((string) ($notify['trade_state'] ?? ''));
        if ($tradeState !== 'SUCCESS') {
            return; // 非成功状态不改业务订单；微信仍会收到 SUCCESS 确认
        }
        $outTradeNo = trim((string) ($notify['out_trade_no'] ?? ''));
        $paidAmount = (int) ($notify['amount']['total'] ?? 0);
        if ($outTradeNo === '') {
            throw new \RuntimeException('回调缺少 out_trade_no');
        }

        $table = trim((string) app_cfg(null, 'wx_pay_order_table', ''));
        if ($table === '') {
            throw new \RuntimeException('未配置订单表（wx_pay_order_table）');
        }
        $ident = '/^[A-Za-z_][A-Za-z0-9_]{0,63}$/';
        $pk       = trim((string) app_cfg(null, 'wx_pay_order_pk_field', 'order_no'));
        $amountF  = trim((string) app_cfg(null, 'wx_pay_order_amount_field', 'amount'));
        $statusF  = trim((string) app_cfg(null, 'wx_pay_order_status_field', 'status'));
        $paidFlag = trim((string) app_cfg(null, 'wx_pay_order_paid_status', '1'));
        $timeF    = trim((string) app_cfg(null, 'wx_pay_order_pay_time_field', ''));
        $transF   = trim((string) app_cfg(null, 'wx_pay_order_transaction_field', ''));
        foreach (['table' => $table, 'pk' => $pk, 'amount' => $amountF, 'status' => $statusF, 'paid' => $paidFlag] as $label => $val) {
            if ($val === '' || preg_match($ident, $val) !== 1) {
                throw new \RuntimeException("订单回调配置标识符非法（{$label}）");
            }
        }
        foreach (['time' => $timeF, 'trans' => $transF] as $label => $val) {
            if ($val !== '' && preg_match($ident, $val) !== 1) {
                throw new \RuntimeException("订单回调配置标识符非法（{$label}）");
            }
        }

        $row = Db::name($table)->where($pk, $outTradeNo)->find();
        if (!$row) {
            throw new \RuntimeException('回调订单不存在：' . $outTradeNo);
        }
        $rawAmount = $row[$amountF] ?? 0;
        $expected = PayOrderResolver::amountToFen($rawAmount, (string) app_cfg(null, 'wx_pay_order_amount_unit', 'fen'));
        if ($paidAmount > 0 && $expected > 0 && $paidAmount !== $expected) {
            throw new \RuntimeException('回调金额与订单不一致');
        }
        if ((string) ($row[$statusF] ?? '') === $paidFlag) {
            return; // 已处理，幂等
        }

        $update = [$statusF => $paidFlag];
        if ($timeF !== '') {
            $update[$timeF] = time();
        }
        if ($transF !== '') {
            $update[$transF] = (string) ($notify['transaction_id'] ?? '');
        }
        try {
            Db::name($table)->where($pk, $outTradeNo)->update($update);
        } catch (\Throwable $e) {
            throw new \RuntimeException('订单状态更新失败', 0, $e);
        }
        Log::info('[支付回调] 订单已置为已支付：' . $outTradeNo);
    }
}
