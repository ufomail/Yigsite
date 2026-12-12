<?php

namespace base\miniapp;

/**
 * 通用订单支付回调（2026-10-23）
 *
 * 把微信回调接到 `OrderService::markPaid()`：按 order_no 推进 trade_order +
 * trade_payment（幂等、金额校验）。业务有发货/分账等履约时，用业务回调覆盖
 * `wx_pay_callback_class`，不要直接改本类。
 */
class TradeOrderCallback
{
    public static function handle(array $notify): void
    {
        if (strtoupper((string) ($notify['trade_state'] ?? '')) !== 'SUCCESS') {
            return;
        }
        $orderNo = (string) ($notify['out_trade_no'] ?? '');
        $transactionId = (string) ($notify['transaction_id'] ?? '');
        $paid = (int) ($notify['amount']['total'] ?? 0);
        (new OrderService())->markPaid($orderNo, $transactionId, $paid);
    }
}
