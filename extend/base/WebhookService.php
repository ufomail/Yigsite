<?php
/**
 * Webhook 回调接收服务（API 应用动作类型 webhook / type31 的服务端实现）
 * ============================================================================
 * 背景（IDE-20261113-12 第二批，2026-11-14）：名片小程序的 `Pay::notify`、`Approval::callback`
 * 都是“第三方回调进来”的同一形态，却各写一份：验签、解析、异常处理口径全靠人记。本类把
 * 「验签 → 解析 → 分发到业务处理器」收口成一处，供生成动作 `type31 webhook` 复用。
 *
 * 契约：
 *   handle($cfg, $rawBody, $signature, $formParams) → ['ok'=>bool,'msg'=>string,'data'=>mixed]
 *   · 验签不过 / 未配密钥 / 处理器非法 / 处理器抛错 → ok=false，msg 为可读中文（调用方转错误码，不 500）
 *   · 处理器返回值原样放进 data（通常是业务结果或 null）
 *
 * 配置来源（生成期落码进方法体）：
 *   handler     服务方法，形如 `CardPayCallback::handle` 或 `\data\service\X::m`（缺省前缀 data\service\）
 *   secret_key  取哪个**应用配置键**作为密钥（缺省 webhook_secret）
 *   sign_type   none | hmac_sha256 | hmac_sha1（缺省 none）
 *   sign_header 签名头名（缺省 X-Signature；值可带 `sha256=` 前缀）
 *   payload     json | form（缺省 json；form 直接取表单参数）
 *
 * 幂等：本类**不做**持久化去重（不新建平台表）—— 处理器必须按业务键自行幂等
 * （如 `card_point_order.out_trade_no` 唯一 + 事务），这是支付类回调的既定做法。
 *
 * 作者 guangtui
 */

namespace base;

final class WebhookService
{
    /**
     * 一站式处理：验签 → 解析 → 分发
     *
     * @param array  $cfg        生成期落码的配置（见类注释）
     * @param string $rawBody    原始请求体（验签必须用原文，不能用解析后的数组重编码）
     * @param string $signature  请求头里的签名值
     * @param array  $formParams 表单参数（payload=form 时使用）
     * @return array{ok:bool,msg:string,data:mixed}
     */
    public static function handle(array $cfg, string $rawBody, string $signature, array $formParams = []): array
    {
        $verified = self::verify($cfg, $rawBody, $signature);
        if (!$verified['ok']) {
            return ['ok' => false, 'msg' => $verified['msg'], 'data' => null];
        }

        $payload = self::payload($cfg, $rawBody, $formParams);
        if ($payload === null) {
            return ['ok' => false, 'msg' => '回调内容不是合法 JSON', 'data' => null];
        }

        return self::dispatch((string) ($cfg['handler'] ?? ''), $payload);
    }

    /**
     * 验签
     *
     * @return array{ok:bool,msg:string}
     */
    public static function verify(array $cfg, string $rawBody, string $signature): array
    {
        $type = strtolower((string) ($cfg['sign_type'] ?? 'none'));
        if ($type === '' || $type === 'none') {
            return ['ok' => true, 'msg' => ''];
        }
        if (!in_array($type, ['hmac_sha256', 'hmac_sha1'], true)) {
            return ['ok' => false, 'msg' => '不支持的签名算法：' . $type];
        }

        $secret = self::secret($cfg);
        if ($secret === '') {
            return ['ok' => false, 'msg' => '未配置回调密钥（应用配置 ' . (string) ($cfg['secret_key'] ?? 'webhook_secret') . '）'];
        }
        if ($signature === '') {
            return ['ok' => false, 'msg' => '缺少签名'];
        }

        $algo     = $type === 'hmac_sha1' ? 'sha1' : 'sha256';
        $expected = hash_hmac($algo, $rawBody, $secret);
        $given    = strtolower(trim($signature));
        // 兼容 `sha256=<hex>` 前缀（微信/支付宝等常见格式）
        if (strpos($given, '=') !== false) {
            $given = substr($given, (int) strpos($given, '=') + 1);
        }

        return hash_equals($expected, $given)
            ? ['ok' => true, 'msg' => '']
            : ['ok' => false, 'msg' => '签名校验失败'];
    }

    /**
     * 解析回调内容；JSON 非法返回 null（由调用方转错误码）
     *
     * @return array<string,mixed>|null
     */
    public static function payload(array $cfg, string $rawBody, array $formParams = []): ?array
    {
        $mode = strtolower((string) ($cfg['payload'] ?? 'json'));
        if ($mode === 'form') {
            return $formParams;
        }
        if (trim($rawBody) === '') {
            return [];
        }
        $decoded = json_decode($rawBody, true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * 分发到业务处理器
     *
     * @return array{ok:bool,msg:string,data:mixed}
     */
    public static function dispatch(string $handler, array $payload): array
    {
        $handler = trim($handler);
        if ($handler === '') {
            return ['ok' => false, 'msg' => '未配置回调处理器（config.webhook_handler）', 'data' => null];
        }
        if (preg_match('/^\\\\?[A-Za-z_][A-Za-z0-9_\\\\]*::[A-Za-z_][A-Za-z0-9_]*$/', $handler) !== 1) {
            return ['ok' => false, 'msg' => '回调处理器格式非法（应形如 CardPayCallback::handle）', 'data' => null];
        }

        [$class, $method] = explode('::', ltrim($handler, '\\'), 2);
        if (strpos($class, '\\') === false) {
            $class = 'data\\service\\' . $class;
        }
        if (!class_exists($class) || !method_exists($class, $method)) {
            return ['ok' => false, 'msg' => '回调处理器不存在：' . $handler, 'data' => null];
        }

        try {
            $data = $class::$method($payload);
            return ['ok' => true, 'msg' => '', 'data' => $data];
        } catch (\Throwable $e) {
            \think\facade\Log::error('[webhook] 处理器执行失败：' . $handler . ' · ' . $e->getMessage());
            return ['ok' => false, 'msg' => '回调处理失败：' . $e->getMessage(), 'data' => null];
        }
    }

    /** 取密钥：显式 cfg.secret（测试/特殊场景）优先，否则按 secret_key 读应用配置 */
    private static function secret(array $cfg): string
    {
        if (isset($cfg['secret']) && (string) $cfg['secret'] !== '') {
            return (string) $cfg['secret'];
        }
        $key = (string) ($cfg['secret_key'] ?? 'webhook_secret');
        return (string) app_cfg(null, $key, '');
    }
}
