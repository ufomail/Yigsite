<?php

namespace base;

use think\facade\Db;

/**
 * 通用支付订单解析器（2026-10-22）
 *
 * 业务订单表结构千差万别，但"按订单号 + 当前用户取金额/openid"这件事可以抽象成
 * 一组字段映射配置。配置后把 `wx_pay_order_resolver` 指向：
 *
 *   base\PayOrderResolver::resolve
 *
 * 配置（应用 config）：
 *   wx_pay_order_table              订单表名（不含前缀也可，按 Db::name 解析）
 *   wx_pay_order_pk_field           订单号列（默认 order_no）
 *   wx_pay_order_amount_field       金额列（默认 amount；单位见下一键）
 *   wx_pay_order_amount_unit        fen（默认）/ yuan（自动 ×100）
 *   wx_pay_order_uid_field          归属用户列（默认 user_id）
 *   wx_pay_order_status_field       状态列（默认 status；空=不校验状态）
 *   wx_pay_order_payable_status     可支付状态（逗号串，默认 0）
 *   wx_pay_order_description_field  商品描述列（可空）
 *   wx_pay_order_openid_field       openid 列（可空；空则由 Pay 按绑定兜底）
 *   wx_pay_order_delete_time        软删列（默认 delete_time；空=不校验）
 *   wx_pay_order_connect            目标连接（空=默认连接）
 *
 * 安全口径：订单号、uid、状态三重过滤；查不到/不属于当前用户/状态不可支付一律
 * 抛 RuntimeException（Pay 会转成结构化错误），不返回"订单是否存在"的差异。
 */
class PayOrderResolver
{
    /**
     * @return array{amount:int,openid:string,description:string}
     * @throws \RuntimeException 未配置/订单不存在/归属或状态不符/金额非法
     */
    public static function resolve(string $outTradeNo, string $uid): array
    {
        $outTradeNo = trim($outTradeNo);
        $uid = trim($uid);
        if ($outTradeNo === '' || $uid === '' || str_starts_with($uid, 'c:')) {
            throw new \RuntimeException('订单参数不完整');
        }

        $table = trim((string) app_cfg(null, 'wx_pay_order_table', ''));
        if ($table === '') {
            throw new \RuntimeException('未配置订单表（wx_pay_order_table）');
        }
        $ident = '/^[A-Za-z_][A-Za-z0-9_]{0,63}$/';
        $pk     = trim((string) app_cfg(null, 'wx_pay_order_pk_field', 'order_no'));
        $amountF = trim((string) app_cfg(null, 'wx_pay_order_amount_field', 'amount'));
        $uidF    = trim((string) app_cfg(null, 'wx_pay_order_uid_field', 'user_id'));
        $statusF = trim((string) app_cfg(null, 'wx_pay_order_status_field', 'status'));
        $descF   = trim((string) app_cfg(null, 'wx_pay_order_description_field', ''));
        $openidF = trim((string) app_cfg(null, 'wx_pay_order_openid_field', ''));
        $deleteF = trim((string) app_cfg(null, 'wx_pay_order_delete_time', 'delete_time'));
        $connect = trim((string) app_cfg(null, 'wx_pay_order_connect', ''));
        foreach (['table' => $table, 'pk' => $pk, 'amount' => $amountF, 'uid' => $uidF] as $label => $val) {
            if (preg_match($ident, $val) !== 1) {
                throw new \RuntimeException("订单配置标识符非法（{$label}）");
            }
        }
        foreach (['status' => $statusF, 'desc' => $descF, 'openid' => $openidF, 'delete' => $deleteF] as $label => $val) {
            if ($val !== '' && preg_match($ident, $val) !== 1) {
                throw new \RuntimeException("订单配置标识符非法（{$label}）");
            }
        }

        try {
            $query = $connect !== '' ? Db::connect($connect)->name($table) : Db::name($table);
            $query->where($pk, $outTradeNo)->where($uidF, $uid);
            if ($statusF !== '') {
                $statuses = array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', (string) app_cfg(
                    null,
                    'wx_pay_order_payable_status',
                    '0'
                )) ?: []), static fn($v) => $v !== ''));
                if ($statuses !== []) {
                    $query->whereIn($statusF, $statuses);
                }
            }
            if ($deleteF !== '') {
                $query->whereNull($deleteF);
            }
            $row = $query->find();
        } catch (\Throwable $e) {
            throw new \RuntimeException('订单查询失败', 0, $e);
        }
        if (!$row) {
            throw new \RuntimeException('订单不存在或不可支付');
        }

        $rawAmount = $row[$amountF] ?? 0;
        $amount = self::amountToFen($rawAmount, (string) app_cfg(null, 'wx_pay_order_amount_unit', 'fen'));
        if ($amount <= 0) {
            throw new \RuntimeException('订单金额无效');
        }
        $description = $descF !== '' ? trim((string) ($row[$descF] ?? '')) : '';
        $openid = $openidF !== '' ? trim((string) ($row[$openidF] ?? '')) : '';

        return [
            'amount'      => $amount,
            'openid'      => $openid,
            'description' => $description !== '' ? $description : ('订单 ' . $outTradeNo),
        ];
    }

    /**
     * 订单金额转“分”（纯函数，便于单测）
     *
     * @param mixed  $raw  订单表金额原值
     * @param string $unit fen（默认）/ yuan
     */
    public static function amountToFen($raw, string $unit = 'fen'): int
    {
        if (strtolower(trim($unit)) === 'yuan') {
            // 元转分必须保留小数（19.90 元 → 1990 分）；先 float 再 round，不能先 (int) 截断
            return (int) round(((float) $raw) * 100);
        }
        return (int) $raw;
    }
}
