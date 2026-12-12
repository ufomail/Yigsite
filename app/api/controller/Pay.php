<?php
namespace app\api\controller;

use base\miniapp\PaymentService;
use think\response\Json;

/**
 * 支付协议端点（统一下单 / 回调 / 退款 / 查单；2026-10-11，2026-10-23 服务化）
 *
 * 能力层（金额/openid 解析、SDK 下单、paySign、退款、查单、回调验签/解密/幂等/业务钩子）
 * 全部在 {@see \base\miniapp\PaymentService}；本控制器只做 JWT 放行、参数透传和响应信封。
 *
 * 鉴权：notify 匿名（微信服务器回调，准入=平台证书验签）；unifiedOrder/refund/query 需 JWT。
 *
 * 证书/流水/回调钩子约定见 `base\miniapp\PaymentService` 与 docs/api-default-endpoints-design.md。
 */
class Pay extends Common
{
    /** JWT 放行清单：notify 匿名（微信服务器回调），其余需 JWT */
    protected $middleware = ['JwtAuth' => ['except' => ['notify']]];

    /** 统一下单（POST，需 JWT）：jsapi / native / h5 */
    public function unifiedOrder(): Json
    {
        $r = (new PaymentService())->prepay($this->_data, $this->uid(), $this->request->domain());
        if (!$r['ok']) {
            return $this->ajaxReturn($this->errorCode, $r['msg'], $r['data'] ?? '');
        }
        return $this->ajaxReturn($this->successCode, '下单成功', $r['data']);
    }

    /**
     * 支付回调（POST，匿名；微信服务器调用）
     *
     * 控制器只负责取原始体/四个签名头并映射 HTTP 码；验签、解密、幂等、业务钩子
     * 全部在 PaymentService::notify()，失败时返回非 SUCCESS，微信会重推。
     */
    public function notify(): Json
    {
        $r = (new PaymentService())->notify((string) $this->request->getInput(), [
            'timestamp' => (string) $this->request->header('Wechatpay-Timestamp', ''),
            'nonce'     => (string) $this->request->header('Wechatpay-Nonce', ''),
            'signature' => (string) $this->request->header('Wechatpay-Signature', ''),
            'serial'    => (string) $this->request->header('Wechatpay-Serial', ''),
        ]);
        $body = ['code' => $r['code']];
        if (!empty($r['message'])) {
            $body['message'] = $r['message'];
        }
        return json($body, (int) ($r['http'] ?? 200));
    }

    /** 申请退款（POST，需 JWT） */
    public function refund(): Json
    {
        $r = (new PaymentService())->refund($this->_data);
        if (!$r['ok']) {
            return $this->ajaxReturn($this->errorCode, $r['msg'], $r['data'] ?? '');
        }
        return $this->ajaxReturn($this->successCode, '退款已受理', $r['data']);
    }

    /** 订单查询（GET，需 JWT；只读，不落流水） */
    public function query(): Json
    {
        $r = (new PaymentService())->query((string) ($this->_data['out_trade_no'] ?? ''));
        if (!$r['ok']) {
            return $this->ajaxReturn($this->errorCode, $r['msg'], $r['data'] ?? '');
        }
        return $this->ajaxReturn($this->successCode, 'ok', $r['data']);
    }
}
