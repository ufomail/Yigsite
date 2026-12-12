<?php

namespace base\miniapp;

use data\model\TradeOrder;
use data\model\TradeOrderItem;
use data\model\TradePayment;
use think\facade\Db;

/**
 * 通用订单服务（2026-10-23）
 *
 * 平台表：`trade_order` + `trade_order_item` + `trade_payment`。
 * 只负责通用交易骨架（金额汇总、订单/明细落库、状态、付款记录、支付成功推进）；
 * 商品价格/库存/优惠必须由业务 Service 先解析成 items 再传入，**不得直接把客户端
 * 的 price/amount 当结算依据**。
 *
 * 未来应用扩展：业务表用 order_id 关联 trade_order，或写 order.extra_json。
 *
 * @author guangtui
 */
class OrderService
{
    private function uid(string $uid): string
    {
        $uid = trim($uid);
        if ($uid === '' || str_starts_with($uid, 'c:')) {
            throw new \RuntimeException('请使用用户身份操作');
        }
        return $uid;
    }

    /**
     * 创建订单（items 必须由业务层按商品表解析好价格）
     *
     * @param array $items 每项：product_type/product_id/sku_id/title/image/price(分)/qty/snapshot
     * @param array $options app_id/order_type/title/discount_amount/receiver/extra/order_no/remark
     * @return array{order:array,items:array}
     */
    public function create(string $uid, array $items, array $options = []): array
    {
        $uid = $this->uid($uid);
        if ($items === []) {
            throw new \RuntimeException('订单商品不能为空');
        }
        $normalized = [];
        $total = 0;
        foreach ($items as $item) {
            $pid = trim((string) ($item['product_id'] ?? ''));
            $qty = (int) ($item['qty'] ?? 0);
            $price = (int) ($item['price'] ?? 0);
            if ($pid === '' || $qty <= 0 || $price < 0) {
                throw new \RuntimeException('订单商品参数不合法');
            }
            $amount = $price * $qty;
            $total += $amount;
            $normalized[] = [
                'product_type'  => trim((string) ($item['product_type'] ?? '')),
                'product_id'    => $pid,
                'sku_id'        => trim((string) ($item['sku_id'] ?? '')),
                'title'         => trim((string) ($item['title'] ?? '')),
                'image'         => trim((string) ($item['image'] ?? '')),
                'price'         => $price,
                'qty'           => $qty,
                'amount'        => $amount,
                'snapshot_json' => $this->json($item['snapshot'] ?? null),
                'extra_json'    => $this->json($item['extra'] ?? null),
            ];
        }
        $discount = max(0, (int) ($options['discount_amount'] ?? 0));
        $payable = max(0, $total - $discount);
        $orderNo = trim((string) ($options['order_no'] ?? ''));
        if ($orderNo === '') {
            $orderNo = date('YmdHis') . bin2hex(random_bytes(4));
        }
        $appId = trim((string) ($options['app_id'] ?? ''));

        $result = Db::transaction(function () use ($uid, $normalized, $options, $appId, $orderNo, $total, $discount, $payable) {
            $order = TradeOrder::create([
                'app_id'          => $appId,
                'user_id'         => $uid,
                'order_no'        => $orderNo,
                'order_type'      => trim((string) ($options['order_type'] ?? '')),
                'title'           => trim((string) ($options['title'] ?? '')),
                'total_amount'    => $total,
                'discount_amount' => $discount,
                'payable_amount'  => $payable,
                'paid_amount'     => 0,
                'status'          => 'pending',
                'pay_status'      => 0,
                'pay_time'        => 0,
                'transaction_id'  => '',
                'receiver_json'   => $this->json($options['receiver'] ?? null),
                'extra_json'      => $this->json($options['extra'] ?? null),
                'remark'          => trim((string) ($options['remark'] ?? '')),
                'create_time'     => time(),
                'update_time'     => time(),
                'delete_time'     => null,
            ]);
            $rows = [];
            foreach ($normalized as $item) {
                $rows[] = TradeOrderItem::create($item + [
                    'app_id'      => $appId,
                    'order_id'    => (string) $order['id'],
                    'create_time' => time(),
                    'update_time' => time(),
                    'delete_time' => null,
                ])->toArray();
            }
            return ['order' => $order->toArray(), 'items' => $rows];
        });

        return $result;
    }

    /** 订单列表（按 uid 隔离；可选状态） */
    public function list(string $uid, string $status = '', int $page = 1, int $limit = 20): array
    {
        $uid = $this->uid($uid);
        $query = TradeOrder::where('user_id', $uid);
        if ($status !== '') {
            $query->where('status', $status);
        }
        $total = (clone $query)->count();
        $rows = $query->order('create_time desc')->page(max(1, $page), min(100, max(1, $limit)))->select()->toArray();
        return ['rows' => $rows, 'total' => (int) $total];
    }

    /** 订单详情（含明细） */
    public function detail(string $uid, string $orderId): array
    {
        $uid = $this->uid($uid);
        $order = TradeOrder::where('user_id', $uid)->where('id', $orderId)->find();
        if (!$order) {
            throw new \RuntimeException('订单不存在或无权操作');
        }
        $items = TradeOrderItem::where('order_id', $orderId)->order('id asc')->select()->toArray();
        return ['order' => $order->toArray(), 'items' => $items];
    }

    /** 取消（仅待支付；已支付/已取消不可取消） */
    public function cancel(string $uid, string $orderId): void
    {
        $uid = $this->uid($uid);
        $order = TradeOrder::where('user_id', $uid)->where('id', $orderId)->find();
        if (!$order) {
            throw new \RuntimeException('订单不存在或无权操作');
        }
        if ((int) $order['pay_status'] === 1 || (string) $order['status'] !== 'pending') {
            throw new \RuntimeException('当前订单状态不可取消');
        }
        $order->save(['status' => 'cancelled', 'update_time' => time()]);
    }

    /**
     * 创建/复用待支付记录（下单后调用，供 PaymentService 使用）
     *
     * @return array 付款记录
     */
    public function createPayment(string $uid, string $orderId, string $outTradeNo, array $extra = []): array
    {
        $uid = $this->uid($uid);
        $order = TradeOrder::where('user_id', $uid)->where('id', $orderId)->find();
        if (!$order) {
            throw new \RuntimeException('订单不存在或无权操作');
        }
        if ((int) $order['pay_status'] === 1) {
            throw new \RuntimeException('订单已支付');
        }
        $outTradeNo = trim($outTradeNo);
        if ($outTradeNo === '') {
            throw new \RuntimeException('out_trade_no不能为空');
        }
        $payment = TradePayment::where('out_trade_no', $outTradeNo)->find();
        if (!$payment) {
            $payment = TradePayment::create([
                'app_id'       => (string) $order['app_id'],
                'order_id'     => (string) $order['id'],
                'order_no'     => (string) $order['order_no'],
                'user_id'      => $uid,
                'channel'      => 'wechat',
                'out_trade_no' => $outTradeNo,
                'amount'       => (int) $order['payable_amount'],
                'status'       => 'pending',
                'extra_json'   => $this->json($extra),
                'create_time'  => time(),
                'update_time'  => time(),
                'delete_time'  => null,
            ]);
        }
        return $payment->toArray();
    }

    /**
     * 支付成功推进（回调/查单共用；幂等）
     *
     * @return bool true=本次推进，false=已处理
     * @throws \RuntimeException 订单不存在/金额不一致
     */
    public function markPaid(string $orderNo, string $transactionId, int $paidAmount = 0): bool
    {
        $orderNo = trim($orderNo);
        if ($orderNo === '') {
            throw new \RuntimeException('订单号不能为空');
        }
        return (bool) Db::transaction(function () use ($orderNo, $transactionId, $paidAmount) {
            $order = TradeOrder::where('order_no', $orderNo)->lock(true)->find();
            if (!$order) {
                // 允许 out_trade_no 与 order_no 不同：先按付款记录找回订单
                $paymentRow = TradePayment::where('out_trade_no', $orderNo)->find();
                if ($paymentRow) {
                    $order = TradeOrder::where('id', (string) $paymentRow['order_id'])->lock(true)->find();
                }
            }
            if (!$order) {
                throw new \RuntimeException('订单不存在：' . $orderNo);
            }
            if ((int) $order['pay_status'] === 1) {
                return false;
            }
            if ($paidAmount > 0 && $paidAmount !== (int) $order['payable_amount']) {
                throw new \RuntimeException('支付金额与订单不一致');
            }
            $amount = $paidAmount > 0 ? $paidAmount : (int) $order['payable_amount'];
            $order->save([
                'status'         => 'paid',
                'pay_status'     => 1,
                'paid_amount'    => $amount,
                'pay_time'       => time(),
                'transaction_id' => $transactionId,
                'update_time'    => time(),
            ]);
            $payment = TradePayment::where('out_trade_no', $orderNo)->find();
            if (!$payment) {
                $payment = TradePayment::where('order_no', $orderNo)->order('create_time desc')->find();
            }
            if ($payment) {
                $payment->save([
                    'status'         => 'success',
                    'transaction_id' => $transactionId,
                    'pay_time'       => time(),
                    'amount'         => $amount,
                    'update_time'    => time(),
                ]);
            } else {
                TradePayment::create([
                    'app_id'         => (string) $order['app_id'],
                    'order_id'       => (string) $order['id'],
                    'order_no'       => $orderNo,
                    'user_id'        => (string) $order['user_id'],
                    'channel'        => 'wechat',
                    'out_trade_no'   => $orderNo,
                    'transaction_id' => $transactionId,
                    'amount'         => $amount,
                    'status'         => 'success',
                    'pay_time'       => time(),
                    'create_time'    => time(),
                    'update_time'    => time(),
                    'delete_time'    => null,
                ]);
            }
            return true;
        });
    }

    private function json($value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if (is_string($value)) {
            return $value;
        }
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE);
    }
}
