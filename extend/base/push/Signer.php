<?php
namespace base\push;

/**
 * worker 与 gtsys 之间的共享密钥签名工具（gtsys 侧实现）
 *
 * ## 为什么单独抽一个类
 * 常驻服务（`worker/`，见 `docs/worker-service-design.md`）是两个进程：
 * gtsys 跑 php-fpm、worker 跑 Workerman，**没有共享的 session、没有共享的容器**，
 * 所以两者之间只能靠**对称密钥签名**互相认证。
 *
 * ⚠ **本类有一份镜像实现**：`worker/app/service/Signer.php`。worker 是独立 composer 项目，
 * 不能引入 ThinkPHP 的 `config()` 之外的东西，所以算法必须各写一份。两边的**格式与算法必须逐字节一致**，
 * 由 `tests/Unit/Base/PushSignerParityTest.php` 把两份实现放在同一组输入上对拍守卫——
 * 只改一边、忘了另一边，测试立刻变红。
 *
 * ## 两类凭据，不要混用
 * | 用途 | 方法 | 有效期 | 谁验 |
 * |------|------|--------|------|
 * | 浏览器连 WebSocket 的**握手票据** | {@see ticket()} / {@see verifyTicket()} | 秒级（默认 30s，一次性） | worker |
 * | 服务间 HTTP 调用的**请求签名** | {@see sign()} / {@see verify()} | 无状态（随请求体） | gtsys / worker |
 *
 * ## 为什么票据不查库
 * 票据里自带 uid 与过期时间，验签即可，**worker 侧零状态**：
 * 进程重启、多机扩容都不需要同步任何数据。代价是**无法主动吊销**——
 * 所以 TTL 必须短（30 秒只够握手用），且不要在票据里放权限位。
 *
 * ## 密钥来源
 * `config('push.secret')`（读 `.env` 的 `PUSH_WORKER_SECRET`）。**两侧必须完全一致**，
 * 不一致的典型表现是：gtsys 签得出票、worker 一律拒绝握手。
 *
 * @author guangtui
 */
final class Signer
{
    /** URL 安全的 base64（去掉 `=` 填充，`+/` 换成 `-_`），便于塞进 query string */
    private static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function unb64(string $encoded): string
    {
        return (string) base64_decode(strtr($encoded, '-_', '+/'), true);
    }

    /**
     * 共享密钥（两侧同值）
     *
     * 缺失即抛异常：宁可让调用方立刻失败，也不要悄悄用一个空密钥"降低安全性"——
     * 空密钥下任何人都能伪造票据，且系统看起来一切正常。
     */
    public static function secret(): string
    {
        $secret = (string) config('push.secret');
        if ($secret === '') {
            throw new \RuntimeException('未配置 PUSH_WORKER_SECRET：worker 鉴权不可用（见 config/push.php）');
        }
        return $secret;
    }

    /**
     * 签发 WebSocket 握手票据
     *
     * 格式：`base64url(uid).exp.hex(hmac_sha256("base64url(uid)|exp"))`
     * 三段用 `.` 分隔，与 JWT 的三段式同形（但**不是 JWT**：不编码、不校验 iss/aud，
     * 也不走 `base\JwtToken`，别拿 `jwt_secret` 来签）。
     *
     * @param string      $uid    用户主键（session `admin.pk_id`，字符串化以兼容 ULID）
     * @param int         $exp    过期时间戳（绝对秒）
     * @param string|null $secret 显式密钥（仅供两侧对拍测试注入；业务调用一律省略）
     */
    public static function ticket(string $uid, int $exp, ?string $secret = null): string
    {
        $u   = self::b64($uid);
        $mac = hash_hmac('sha256', $u . '|' . $exp, $secret ?? self::secret());
        return $u . '.' . $exp . '.' . $mac;
    }

    /**
     * 校验票据，通过返回 uid，失败返回 null（**不抛异常**：握手失败是常态，业务不该被异常打断）
     */
    public static function verifyTicket(string $ticket, ?int $now = null, ?string $secret = null): ?string
    {
        $parts = explode('.', $ticket);
        if (count($parts) !== 3) {
            return null;
        }
        [$u, $exp, $mac] = $parts;
        if ($exp === '' || !ctype_digit($exp)) {
            return null;
        }

        // 先验签再看过期：顺序反了会变成"能杀过期票"的旁路（伪造者只需猜时间戳）
        $expect = hash_hmac('sha256', $u . '|' . $exp, $secret ?? self::secret());
        if (!hash_equals($expect, $mac)) {
            return null;
        }

        if ((int) $exp < ($now ?? time())) {
            return null;
        }

        $uid = self::unb64($u);
        return $uid === '' ? null : $uid;
    }

    /**
     * 请求签名（对**原始请求体**签名，不是对解析后的数组）
     *
     * 必须用原始字节：只要中间经过一次 `json_decode` + `json_encode`，
     * 空格/转义/浮点格式就可能变化，两边签出的值对不上。
     */
    public static function sign(string $body, ?string $secret = null): string
    {
        return hash_hmac('sha256', $body, $secret ?? self::secret());
    }

    /**
     * 校验请求签名（恒定时间比较，防时序侧信道）
     */
    public static function verify(string $body, string $signature, ?string $secret = null): bool
    {
        if ($signature === '') {
            return false;
        }
        return hash_equals(self::sign($body, $secret), $signature);
    }
}
