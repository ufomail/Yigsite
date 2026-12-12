<?php

namespace base\miniapp;

use data\model\PayLog;
use think\facade\Log;
use WeChatPay\Builder as PayBuilder;
use WeChatPay\Crypto\AesGcm;
use WeChatPay\Crypto\Rsa;
use WeChatPay\Formatter;

/**
 * 微信支付 v3 能力（2026-10-23）
 *
 * 只负责：开关判定、订单解析、JSAPI 下单 + paySign、退款/查单/回调的 SDK/证书基础方法。
 * 不读 request、不返回 JSON：控制器传入 uid/domain，服务返回 `['ok'=>bool,...]` 或抛异常。
 *
 * 订单金额/openid 的信任边界在 resolveOrder()：配了 wx_pay_order_table 或
 * wx_pay_order_resolver 时以服务端订单为准；未配且 wx_pay_require_order=0 才兼容旧客户端。
 *
 * @author guangtui
 */
class PaymentService
{
    /** 支付开关：商户四证任一为空即未启用 */
    public function enabled(): bool
    {
        foreach (['wx_mch_id', 'wx_serial_no', 'wx_private_key_path', 'wx_v3_key'] as $key) {
            if ((string) app_cfg(null, $key, '') === '') {
                return false;
            }
        }
        return true;
    }

    /**
     * 统一下单（jsapi/native/h5）
     *
     * @param array  $input  amount/out_trade_no/description/type/openid
     * @param string $uid    当前用户（客户端凭证 c: 会被 resolver 拒绝）
     * @param string $domain h5 的 wap_url
     * @return array{ok:bool,msg:string,data:array}
     */
    public function prepay(array $input, string $uid, string $domain): array
    {
        if (!$this->enabled()) {
            return ['ok' => false, 'msg' => '支付未启用', 'data' => []];
        }
        $outTradeNo  = trim((string) ($input['out_trade_no'] ?? ''));
        $type        = trim((string) ($input['type'] ?? 'jsapi'));
        if ($outTradeNo === '') {
            return ['ok' => false, 'msg' => 'out_trade_no不能为空', 'data' => []];
        }
        if (!in_array($type, ['jsapi', 'native', 'h5'], true)) {
            return ['ok' => false, 'msg' => 'type仅支持jsapi/native/h5', 'data' => []];
        }

        try {
            $order = $this->resolveOrder(
                $outTradeNo,
                $type,
                (int) ($input['amount'] ?? 0),
                trim((string) ($input['openid'] ?? '')),
                trim((string) ($input['description'] ?? '')),
                $uid
            );
        } catch (\Throwable $e) {
            return ['ok' => false, 'msg' => $e->getMessage(), 'data' => []];
        }
        $amount      = (int) $order['amount'];
        $openid      = (string) $order['openid'];
        $description = (string) $order['description'];
        if ($amount <= 0) {
            return ['ok' => false, 'msg' => 'amount必须为大于0的整数（单位：分）', 'data' => []];
        }
        if ($description === '') {
            return ['ok' => false, 'msg' => 'description不能为空', 'data' => []];
        }
        if ($type === 'jsapi' && $openid === '') {
            return ['ok' => false, 'msg' => 'jsapi下单缺少openid（请绑定微信或配置订单解析器）', 'data' => []];
        }
        $notifyUrl = (string) app_cfg(null, 'wx_notify_url', '');
        if ($notifyUrl === '') {
            return ['ok' => false, 'msg' => '支付回调地址未配置（wx_notify_url）', 'data' => []];
        }
        // appid 统一从 base\Wx 取：兼容「对接凭据」（secret 加密、appid 在凭据里）与旧 wx_appid
        try {
            $appid = \base\Wx::appid();
        } catch (\Throwable $e) {
            return ['ok' => false, 'msg' => '微信未启用：' . $e->getMessage(), 'data' => []];
        }

        $payload = [
            'mchid'        => (string) app_cfg(null, 'wx_mch_id', ''),
            'appid'        => $appid,
            'out_trade_no' => $outTradeNo,
            'description'  => $description,
            'notify_url'   => $notifyUrl,
            'amount'       => ['total' => $amount, 'currency' => 'CNY'],
        ];
        if ($type === 'jsapi') {
            // 微信 v3 JSAPI 要求支付者信息嵌套在 payer.openid；平铺成顶层 openid 会被判
            // PARAM_ERROR（"输入源 /body/payer 映射到字段…"）——2026-11-04 实测踩中。
            $payload['payer'] = ['openid' => $openid];
        }
        if ($type === 'h5') {
            $payload['scene_info'] = ['h5_info' => [
                'type'     => 'Wap',
                'wap_url'  => $domain,
                'wap_name' => $description,
            ]];
        }

        $logBase = ['type' => 'order', 'out_trade_no' => $outTradeNo, 'amount' => $amount, 'create_time' => time()];
        try {
            $resp     = $this->client()->chain('v3/pay/transactions/' . $type)->post(['json' => $payload]);
            $httpCode = $resp->getStatusCode();
            $body     = (array) json_decode((string) $resp->getBody(), true);
            $ok       = $httpCode === 200;
            $log      = PayLog::create($logBase + ['status' => $ok ? 'SUCCESS' : 'FAIL']);
            if (!$ok) {
                return ['ok' => false, 'msg' => '下单失败（HTTP ' . $httpCode . '）', 'data' => $body];
            }
            $data = [
                'payload' => $body,
                'log_id'  => $log->getData('id'),
            ];
            if ($type === 'jsapi' && !empty($body['prepay_id'])) {
                try {
                    $data['pay_params'] = $this->buildJsapiPayParams((string) $body['prepay_id']);
                } catch (\Throwable $e) {
                    // 订单已在微信侧创建，签名失败不回滚；把错误作为可诊断字段返回，客户端可重试查单
                    Log::error('[支付下单] JSAPI 签名失败：' . $e->getMessage());
                    $data['pay_params_error'] = '支付签名失败，请稍后重试';
                }
            }
            return ['ok' => true, 'msg' => '下单成功', 'data' => $data];
        } catch (\Throwable $e) {
            PayLog::create($logBase + ['status' => 'FAIL']);
            Log::error('[支付下单] 异常：' . $e->getMessage());
            return ['ok' => false, 'msg' => '下单失败', 'data' => []];
        }
    }

    /**
     * 申请退款
     *
     * @param array $input out_trade_no/transaction_id/amount/total/out_refund_no/reason
     * @return array{ok:bool,msg:string,data:array}
     */
    public function refund(array $input): array
    {
        if (!$this->enabled()) {
            return ['ok' => false, 'msg' => '支付未启用', 'data' => []];
        }
        $outTradeNo   = trim((string) ($input['out_trade_no'] ?? ''));
        $transactionId = trim((string) ($input['transaction_id'] ?? ''));
        $refund       = (int) ($input['amount'] ?? 0);
        $total        = (int) ($input['total'] ?? 0);
        $outRefundNo  = trim((string) ($input['out_refund_no'] ?? ''));
        $reason       = trim((string) ($input['reason'] ?? ''));
        if ($outTradeNo === '') {
            return ['ok' => false, 'msg' => 'out_trade_no不能为空', 'data' => []];
        }
        if ($refund <= 0 || $total <= 0 || $refund > $total) {
            return ['ok' => false, 'msg' => 'amount/total必须为正整数（分），且amount不得大于total', 'data' => []];
        }
        if ($outRefundNo === '') {
            $outRefundNo = date('YmdHis') . mt_rand(1000, 9999);
        }

        $payload = [
            'out_refund_no' => $outRefundNo,
            'out_trade_no'  => $outTradeNo,
            'amount'        => ['refund' => $refund, 'total' => $total, 'currency' => 'CNY'],
        ];
        if ($transactionId !== '') {
            $payload['transaction_id'] = $transactionId;
        }
        if ($reason !== '') {
            $payload['reason'] = $reason;
        }

        $logBase = ['type' => 'refund', 'out_trade_no' => $outTradeNo, 'amount' => $refund, 'create_time' => time()];
        try {
            $resp     = $this->client()->chain('v3/refund/domestic/refunds')->post(['json' => $payload]);
            $httpCode = $resp->getStatusCode();
            $body     = (array) json_decode((string) $resp->getBody(), true);
            $ok       = $httpCode === 200;
            $log      = PayLog::create($logBase + ['status' => $ok ? 'SUCCESS' : 'FAIL']);
            if (!$ok) {
                return ['ok' => false, 'msg' => '退款失败（HTTP ' . $httpCode . '）', 'data' => $body];
            }
            return ['ok' => true, 'msg' => '退款已受理', 'data' => [
                'payload' => $body,
                'log_id'  => $log->getData('id'),
            ]];
        } catch (\Throwable $e) {
            PayLog::create($logBase + ['status' => 'FAIL']);
            Log::error('[支付退款] 异常：' . $e->getMessage());
            return ['ok' => false, 'msg' => '退款失败', 'data' => []];
        }
    }

    /** 订单查询（只读，不落流水） */
    public function query(string $outTradeNo): array
    {
        if (!$this->enabled()) {
            return ['ok' => false, 'msg' => '支付未启用', 'data' => []];
        }
        $outTradeNo = trim($outTradeNo);
        if ($outTradeNo === '') {
            return ['ok' => false, 'msg' => 'out_trade_no不能为空', 'data' => []];
        }
        try {
            // Path 变量用 {var} 直写：SDK 的 chain() 整串归一化不会展开多段 `_var_`
            // 微信 v3 该接口要求必带 mchid 查询参数，缺了恒 400（2026-11-04 实测）。
            // SDK 用 RFC6570 展开 URI 模板，query 必须写进模板（`?mchid={mchid}`），
            // 只放进 get() 的数组里不会出现在 URL 上。
            $resp = $this->client()
                ->chain('v3/pay/transactions/out-trade-no/{out_trade_no}?mchid={mchid}')
                ->get([
                    'out_trade_no' => $outTradeNo,
                    'mchid'        => (string) app_cfg(null, 'wx_mch_id', ''),
                ]);
            $body = (array) json_decode((string) $resp->getBody(), true);
            return ['ok' => true, 'msg' => 'ok', 'data' => $body];
        } catch (\Throwable $e) {
            Log::error('[支付查单] 异常：' . $e->getMessage());
            return ['ok' => false, 'msg' => '查单失败', 'data' => []];
        }
    }

    /**
     * 支付回调：验签 + 解密 + 幂等 + 业务钩子
     *
     * @param string $raw     原始回调体（控制器 request->getInput）
     * @param array  $headers timestamp/nonce/signature/serial
     * @return array{code:string,message?:string,http?:int}
     */
    public function notify(string $raw, array $headers): array
    {
        if (!$this->enabled()) {
            return ['code' => 'FAIL', 'message' => '支付未启用', 'http' => 400];
        }
        $ts     = (string) ($headers['timestamp'] ?? '');
        $nonce  = (string) ($headers['nonce'] ?? '');
        $sign   = (string) ($headers['signature'] ?? '');
        $serial = (string) ($headers['serial'] ?? '');

        if ($ts === '' || $nonce === '' || $sign === ''
            || abs(Formatter::timestamp() - (int) $ts) > 300) {
            Log::warning('[支付回调] 回调头无效或时间偏移超5分钟');
            return ['code' => 'FAIL', 'message' => '回调头无效', 'http' => 401];
        }
        try {
            $expectSerial = (string) app_cfg(null, 'wx_platform_public_key_id', '');
            if ($expectSerial !== '' && $serial !== $expectSerial) {
                return ['code' => 'FAIL', 'message' => '证书序列号不匹配', 'http' => 401];
            }
            $platformKey = Rsa::from(
                $this->certPem((string) app_cfg(null, 'wx_platform_public_key_path', ''), '微信支付平台证书', 'wx_platform_public_key_path'),
                Rsa::KEY_TYPE_PUBLIC
            );
            $verified = Rsa::verify(Formatter::joinedByLineFeed($ts, $nonce, $raw), $sign, $platformKey);
        } catch (\Throwable $e) {
            Log::error('[支付回调] 验签异常：' . $e->getMessage());
            return ['code' => 'FAIL', 'message' => '验签失败', 'http' => 401];
        }
        if (!$verified) {
            Log::warning('[支付回调] 验签失败');
            return ['code' => 'FAIL', 'message' => '验签失败', 'http' => 401];
        }

        try {
            $bodyArr  = (array) json_decode($raw, true);
            $resource = $bodyArr['resource'] ?? null;
            if (!is_array($resource)) {
                throw new \RuntimeException('回调体缺 resource');
            }
            $plainJson = AesGcm::decrypt(
                (string) ($resource['ciphertext'] ?? ''),
                (string) app_cfg(null, 'wx_v3_key', ''),
                (string) ($resource['nonce'] ?? ''),
                (string) ($resource['associated_data'] ?? '')
            );
            $notifyArray = (array) json_decode((string) $plainJson, true);
        } catch (\Throwable $e) {
            Log::error('[支付回调] 解密异常：' . $e->getMessage());
            return ['code' => 'FAIL', 'message' => '回调解密失败', 'http' => 400];
        }
        $outTradeNo = (string) ($notifyArray['out_trade_no'] ?? '');
        if ($outTradeNo === '') {
            return ['code' => 'FAIL', 'message' => '缺少out_trade_no', 'http' => 400];
        }

        // 幂等：该商户订单号已有 SUCCESS 的 notify 流水（重推）→ 直接确认
        $done = PayLog::where('out_trade_no', $outTradeNo)
            ->where('type', 'notify')
            ->where('status', 'SUCCESS')
            ->find();
        if ($done) {
            return ['code' => 'SUCCESS'];
        }

        // 落 RECEIVED（只存摘要不落原文）；SUCCESS 待业务钩子通过后再推进
        $transactionId = (string) ($notifyArray['transaction_id'] ?? '');
        $notifyAmount  = (int) ($notifyArray['amount']['total'] ?? 0);
        /** @var \think\Model $log 静态分析：PayLog::create() 声明返回 Modelable，运行期是 Model */
        $log = PayLog::create([
            'type'           => 'notify',
            'out_trade_no'   => $outTradeNo,
            'transaction_id' => $transactionId,
            'amount'         => $notifyAmount,
            'status'         => 'RECEIVED',
            'digest'         => substr(hash('sha256', $raw), 0, 16),
            'create_time'    => time(),
        ]);

        $cls = (string) app_cfg(null, 'wx_pay_callback_class', '');
        $method = (string) app_cfg(null, 'wx_pay_callback_method', 'call');
        // 未配业务钩子、但配了订单表映射时，默认用通用订单状态回调（幂等/金额校验）
        if ($cls === '' && trim((string) app_cfg(null, 'wx_pay_order_table', '')) !== '') {
            $cls = 'base\\miniapp\\PayCallback';
            $method = 'handle';
        }

        // ── 退款通知分流（2026-11-04）──
        // 微信把退款结果推到同一个 notify_url，事件形如 REFUND.SUCCESS；
        // 过去这类请求会落进支付钩子：它取不到 trade_state 就默认 SUCCESS，等于把退款当支付处理。
        // 现在按 event_type 分流，退款走独立钩子（缺省复用支付回调类的 handleRefund）。
        $eventType = strtoupper(trim((string) ($bodyArr['event_type'] ?? '')));
        if (strncmp($eventType, 'REFUND', 6) === 0) {
            $refundCls = (string) app_cfg(null, 'wx_refund_callback_class', '');
            if ($refundCls === '') {
                $refundCls = $cls;
            }
            $refundMethod = (string) app_cfg(null, 'wx_refund_callback_method', 'handleRefund');
            try {
                if ($refundCls !== '' && method_exists($refundCls, $refundMethod)) {
                    $refundCls::$refundMethod($notifyArray);
                } else {
                    Log::warning('[退款回调] 未配置退款钩子，已忽略：event=' . $eventType . ' out_trade_no=' . $outTradeNo);
                }
                $log->save(['status' => 'SUCCESS']);
                return ['code' => 'SUCCESS'];
            } catch (\Throwable $e) {
                $log->save(['status' => 'FAIL']);
                Log::error('[退款回调] 业务钩子异常：' . $e->getMessage());
                return ['code' => 'FAIL', 'message' => '退款处理失败，将重试', 'http' => 400];
            }
        }

        try {
            if ($cls !== '') {
                $cls::$method($notifyArray);
            }
            $log->save(['status' => 'SUCCESS']);
            return ['code' => 'SUCCESS'];
        } catch (\Throwable $e) {
            $log->save(['status' => 'FAIL']);
            Log::error('[支付回调] 业务钩子异常：' . $e->getMessage());
            return ['code' => 'FAIL', 'message' => '业务处理失败，将重试', 'http' => 400];
        }
    }

    /**
     * 服务端解析支付订单（金额/openid 以服务端为准）
     *
     * @return array{amount:int,openid:string,description:string,legacy:bool}
     * @throws \RuntimeException 订单不存在/金额非法/未绑定微信/强制解析未配置
     */
    public function resolveOrder(
        string $outTradeNo,
        string $type,
        int $clientAmount,
        string $clientOpenid,
        string $clientDescription,
        string $uid
    ): array {
        $resolver = trim((string) app_cfg(null, 'wx_pay_order_resolver', ''));
        $require  = (int) app_cfg(null, 'wx_pay_require_order', 0);
        // 只配了订单表映射、没显式写 Class::method 时，自动走内置通用解析器
        if ($resolver === '' && trim((string) app_cfg(null, 'wx_pay_order_table', '')) !== '') {
            $resolver = 'base\\PayOrderResolver::resolve';
        }
        if ($resolver === '') {
            if ($require === 1) {
                throw new \RuntimeException('支付未配置订单解析器（wx_pay_order_resolver），拒绝按客户端金额下单');
            }
            Log::warning('[支付下单] 未配置 wx_pay_order_resolver，金额/openid 仍取自客户端（仅兼容存量）');
            return [
                'amount'      => $clientAmount,
                'openid'      => $clientOpenid,
                'description' => $clientDescription,
                'legacy'      => true,
            ];
        }

        if (preg_match('/^([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)::([A-Za-z_][A-Za-z0-9_]*)$/', $resolver, $m) !== 1) {
            throw new \RuntimeException('wx_pay_order_resolver 格式应为 Class::method');
        }
        [$class, $method] = [$m[1], $m[2]];
        if (!class_exists($class) || !method_exists($class, $method)) {
            throw new \RuntimeException('支付订单解析器不存在：' . $resolver);
        }

        $uid = trim($uid);
        if ($uid === '' || str_starts_with($uid, 'c:')) {
            throw new \RuntimeException('请使用用户身份发起支付');
        }
        try {
            $order = $class::$method($outTradeNo, $uid);
        } catch (\Throwable $e) {
            throw new \RuntimeException('订单校验失败：' . $e->getMessage(), 0, $e);
        }
        if (!is_array($order)) {
            throw new \RuntimeException('订单解析器未返回有效订单');
        }

        $amount      = (int) ($order['amount'] ?? 0);
        $description = trim((string) ($order['description'] ?? $clientDescription));
        $openid      = trim((string) ($order['openid'] ?? ''));
        if ($amount <= 0) {
            throw new \RuntimeException('订单金额无效');
        }
        if ($type === 'jsapi' && $openid === '') {
            // 绑定作用域：应用配了 bind_app_id（如电子名片）就必须带，否则查不到自己的绑定行
            $bindScope = (string) app_cfg(null, 'bind_app_id', '');
            $bind = \data\service\UserBindService::bindOf($uid, \data\service\UserBindService::CHANNEL_WECHAT, $bindScope);
            $openid = $bind ? (string) ($bind['identity'] ?? '') : '';
            if ($openid === '') {
                throw new \RuntimeException('当前账号未绑定微信，无法发起 JSAPI 支付');
            }
        }

        return [
            'amount'      => $amount,
            'openid'      => $openid,
            'description' => $description,
            'legacy'      => false,
        ];
    }

    /**
     * 生成小程序 wx.requestPayment 五参数（JSAPI）
     *
     * @return array{timeStamp:string,nonceStr:string,package:string,signType:string,paySign:string}
     */
    public function buildJsapiPayParams(string $prepayId): array
    {
        $appid = \base\Wx::appid();
        $ts    = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $pkg   = 'prepay_id=' . $prepayId;
        $msg   = $appid . "\n" . $ts . "\n" . $nonce . "\n" . $pkg . "\n";
        $keyPem = $this->certPem(
            (string) app_cfg(null, 'wx_private_key_path', ''),
            '商户私钥',
            'wx_private_key_path'
        );
        $paySign = Rsa::sign($msg, Rsa::from($keyPem, Rsa::KEY_TYPE_PRIVATE));
        return [
            'timeStamp' => $ts,
            'nonceStr'  => $nonce,
            'package'   => $pkg,
            'signType'  => 'RSA',
            'paySign'   => $paySign,
        ];
    }

    /**
     * 组官方 v3 SDK 客户端（证书读文件、相对路径按项目根解析）
     *
     * @return \WeChatPay\BuilderChainable
     */
    public function client()
    {
        $mchId   = (string) app_cfg(null, 'wx_mch_id', '');
        $serial  = (string) app_cfg(null, 'wx_serial_no', '');
        $platId  = (string) app_cfg(null, 'wx_platform_public_key_id', '');
        if ($platId === '') {
            throw new \RuntimeException('微信支付平台证书ID未配置（wx_platform_public_key_id）');
        }
        if ($platId === $serial) {
            throw new \RuntimeException('wx_platform_public_key_id 不得与 wx_serial_no 相同');
        }
        return PayBuilder::factory([
            'mchid'      => $mchId,
            'serial'     => $serial,
            'privateKey' => Rsa::from($this->certPem((string) app_cfg(null, 'wx_private_key_path', ''), '商户私钥', 'wx_private_key_path'), Rsa::KEY_TYPE_PRIVATE),
            'certs'      => [$platId => Rsa::from($this->certPem((string) app_cfg(null, 'wx_platform_public_key_path', ''), '微信支付平台证书', 'wx_platform_public_key_path'), Rsa::KEY_TYPE_PUBLIC)],
            'secret'     => (string) app_cfg(null, 'wx_v3_key', ''),
        ]);
    }

    /** 读证书 PEM（相对路径按项目根解析；文件缺失抛 RuntimeException） */
    public function certPem(string $path, string $what, string $cfgKey): string
    {
        // `root_path()` 会给传入路径**追加目录分隔符**（它是为"目录"设计的），
        // 直接拿去 is_file() 对文件恒 false —— 2026-11-04 实测踩中（商户私钥明明存在却报"文件不存在"）。
        // 故拼接后按文件处理：去掉尾部分隔符再判读。
        $full = $path !== '' && is_file($path)
            ? $path
            : rtrim(root_path(ltrim(str_replace('\\', '/', $path), '/')), '/\\');
        if ($path === '' || !is_file($full)) {
            throw new \RuntimeException($what . '文件不存在（请检查应用 config 的 ' . $cfgKey . '）');
        }
        $pem = (string) file_get_contents($full);
        if ($pem === '') {
            throw new \RuntimeException($what . '文件为空（请检查应用 config 的 ' . $cfgKey . '）');
        }
        return $pem;
    }
}
