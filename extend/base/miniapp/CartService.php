<?php

namespace base\miniapp;

use data\model\TradeCart;

/**
 * 通用购物车服务（2026-10-23）
 *
 * 基于平台表 `trade_cart`，按 user_id 隔离；商品价格/标题由业务 Service 先校验后传入，
 * 本服务只做“同 SKU 合并、数量、选中、删除”，不信任客户端价格做结算。
 *
 * 未来应用扩展购物车属性：业务表用 cart_id 关联 trade_cart，或写 extra_json。
 *
 * @author guangtui
 */
class CartService
{
    private function uid(string $uid): string
    {
        $uid = trim($uid);
        if ($uid === '' || str_starts_with($uid, 'c:')) {
            throw new \RuntimeException('请使用用户身份操作');
        }
        return $uid;
    }

    /** 加入购物车：同 user+product_type+product_id+sku_id 合并数量 */
    public function add(string $uid, array $item): array
    {
        $uid = $this->uid($uid);
        $qty = max(1, (int) ($item['qty'] ?? 1));
        $pid = trim((string) ($item['product_id'] ?? ''));
        if ($pid === '') {
            throw new \RuntimeException('product_id不能为空');
        }
        $type = trim((string) ($item['product_type'] ?? ''));
        $sku  = trim((string) ($item['sku_id'] ?? ''));

        $row = TradeCart::where('user_id', $uid)
            ->where('product_type', $type)
            ->where('product_id', $pid)
            ->where('sku_id', $sku)
            ->find();
        if ($row) {
            $row->save(['qty' => (int) $row['qty'] + $qty, 'selected' => 1]);
            return $row->toArray();
        }
        // 兼容历史软删行：唯一键包含软删行，必须先物理清掉才能重新加同一 SKU
        $trashed = TradeCart::onlyTrashed()
            ->where('user_id', $uid)
            ->where('product_type', $type)
            ->where('product_id', $pid)
            ->where('sku_id', $sku)
            ->find();
        if ($trashed) {
            $trashed->force()->delete();
        }

        $data = [
            'app_id'        => trim((string) ($item['app_id'] ?? '')),
            'user_id'       => $uid,
            'product_type'  => $type,
            'product_id'    => $pid,
            'sku_id'        => $sku,
            'title'         => trim((string) ($item['title'] ?? '')),
            'image'         => trim((string) ($item['image'] ?? '')),
            'price'         => max(0, (int) ($item['price'] ?? 0)),
            'qty'           => $qty,
            'selected'      => 1,
            'snapshot_json' => $this->json($item['snapshot'] ?? null),
            'extra_json'    => $this->json($item['extra'] ?? null),
            'create_time'   => time(),
            'update_time'   => time(),
            'delete_time'   => null,
        ];
        $cart = TradeCart::create($data);
        return $cart->toArray();
    }

    /** 修改数量/选中（只能改自己的行） */
    public function update(string $uid, string $cartId, array $data): array
    {
        $uid = $this->uid($uid);
        $row = TradeCart::where('user_id', $uid)->where('id', $cartId)->find();
        if (!$row) {
            throw new \RuntimeException('购物车记录不存在或无权操作');
        }
        $save = [];
        if (array_key_exists('qty', $data)) {
            $qty = (int) $data['qty'];
            if ($qty <= 0) {
                throw new \RuntimeException('数量必须大于0');
            }
            $save['qty'] = $qty;
        }
        if (array_key_exists('selected', $data)) {
            $save['selected'] = ((int) $data['selected']) === 1 ? 1 : 0;
        }
        if ($save !== []) {
            $save['update_time'] = time();
            $row->save($save);
        }
        return $row->toArray();
    }

    /** 列表（默认只未删除；模型 SoftDelete 已处理） */
    public function list(string $uid): array
    {
        $uid = $this->uid($uid);
        return TradeCart::where('user_id', $uid)->order('create_time desc')->select()->toArray();
    }

    /** 删除一行（只能删自己的） */
    public function remove(string $uid, string $cartId): void
    {
        $uid = $this->uid($uid);
        $row = TradeCart::where('user_id', $uid)->where('id', $cartId)->find();
        if (!$row) {
            throw new \RuntimeException('购物车记录不存在或无权操作');
        }
        // 购物车是瞬时数据：物理删除，避免唯一键 user|product|sku 被软删行占住
        $row->force()->delete();
    }

    /** 清空当前用户购物车（物理删除，理由同上） */
    public function clear(string $uid): void
    {
        $uid = $this->uid($uid);
        TradeCart::where('user_id', $uid)->select()->each(static function ($row) {
            $row->force()->delete();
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
