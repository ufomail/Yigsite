<?php
namespace base\push;

/**
 * 实时推送投递客户端（gtsys → worker）
 *
 * ## 定位：**加速通道**，不是送达通道
 * 长连接会因为页面刷新、断网、多端登录、手机切后台而断开。所以本类**只负责"让已经打开的页面
 * 立刻看到"**，不承担"消息一定送到"的语义：
 *
 * - 落库（站内通知/未读表）才是真相源，必须由调用方在调本类**之前或之后**独立完成；
 * - 前端重连后要先拉一次未读全量，不能指望本类补发；
 * - 因此本类**失败一律静默**（返回 ok=false，绝不抛异常）——推送失败不能把业务事务带崩。
 *
 * ## 为什么是 HTTP 而不是 Redis 发布订阅
 * 交付环境可能只有 PHP + MySQL（见 `docs/job-queue-design.md` §0），Redis 是可选件；
 * 走内网 HTTP 则没有任何额外依赖，worker 崩了也只是这一个请求失败。
 *
 * ## 契约
 * ```
 * POST {push.worker_url}/internal/push
 * X-Worker-Sign: hex(hmac_sha256(原始请求体, 共享密钥))
 * {"targets":["u:01M...","r:admin"],"payload":{"type":"job.done","title":"导入完成"}}
 * ← {"ok":true,"delivered":2,"offline":1}
 * ```
 * `targets` 前缀语义：`u:` = 单个用户，`*` = 广播给全部在线连接。
 * ⚠ 角色定向（`r:`）**未实现**：角色信息不在握手票据里，worker 侧无法判权，
 * 现在硬发就等于"以为是定向、其实是全站"，所以 worker 会**忽略** `r:` 而非广播。
 *
 * @author guangtui
 */
final class Dispatcher
{
    /** 推送总开关：未启用时所有方法直接返回"未启用"，调用方不需要自己判断 */
    public static function enabled(): bool
    {
        return (bool) config('push.enable') && (string) config('push.secret') !== '';
    }

    /**
     * 推给一批目标
     *
     * @param array $targets 目标列表，如 `['u:01M38Z...', 'r:admin']`
     * @param array $payload 业务载荷（任意可 json 编码的数组；**不要塞大字段**，长连接是逐字节下发的）
     * @return array{ok:bool,delivered:int,offline:int,error:string}
     */
    public static function push(array $targets, array $payload): array
    {
        $fail = static fn (string $msg): array => ['ok' => false, 'delivered' => 0, 'offline' => 0, 'error' => $msg];

        if (!self::enabled()) {
            return $fail('未启用（push.enable=false 或密钥为空）');
        }
        $targets = array_values(array_filter(array_map('strval', $targets), static fn ($t) => $t !== ''));
        if ($targets === []) {
            return $fail('targets 为空');
        }

        // 请求体只序列化一次：签名与发送必须用**同一份字节**，
        // 否则重新 json_encode 后两边算出的签名可能不一致（键序/转义差异）
        $body = json_encode(
            ['targets' => $targets, 'payload' => $payload],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        if ($body === false) {
            return $fail('payload 无法 JSON 编码');
        }

        try {
            $sign = Signer::sign($body);
        } catch (\Throwable $e) {
            return $fail('密钥不可用：' . $e->getMessage());
        }

        $url = rtrim((string) config('push.worker_url'), '/') . '/internal/push';
        $ch  = curl_init($url);
        if ($ch === false) {
            return $fail('curl 初始化失败');
        }
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => max(1, (int) config('push.timeout')),
            CURLOPT_CONNECTTIMEOUT => 1,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'X-Worker-Sign: ' . $sign,
            ],
        ]);
        $resp = curl_exec($ch);
        $err  = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($resp === false) {
            return $fail('投递失败：' . $err);
        }
        if ($code !== 200) {
            return $fail('worker 返回 HTTP ' . $code . '：' . mb_substr((string) $resp, 0, 200));
        }

        $data = json_decode((string) $resp, true);
        if (!is_array($data)) {
            return $fail('worker 返回非 JSON');
        }
        return [
            'ok'        => (bool) ($data['ok'] ?? false),
            'delivered' => (int) ($data['delivered'] ?? 0),
            'offline'   => (int) ($data['offline'] ?? 0),
            'error'     => '',
        ];
    }

    /** 便捷：推给单个用户 */
    public static function toUser(string $uid, array $payload): array
    {
        return self::push(['u:' . $uid], $payload);
    }

    /**
     * 便捷：广播给全部在线连接
     *
     * 慎用：它不是"通知所有人"，而是"推给此刻恰好在线的人"。
     * 需要人人可见的消息，必须同时落站内通知（真相源），本方法只负责让在线页面立刻刷新。
     */
    public static function broadcast(array $payload): array
    {
        return self::push(['*'], $payload);
    }
}
