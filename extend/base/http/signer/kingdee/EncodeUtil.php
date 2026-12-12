<?php

namespace base\http\signer\kingdee;

/**
 * 金蝶 SDK 编码工具（移植自 pure_old `extend/tui/jdy/util/EncodeUtil.class.php`）
 *
 * ⚠ 关键怪癖：签名 = **base64(HMAC-SHA256 的十六进制字符串)**，而不是对二进制摘要做 base64。
 *   `hash_hmac(..., false)` 返回 hex 串，这里再 base64 一次 —— 2026-09-20 真机实测该形态被服务端接受，
 *   改成 `base64_encode(hash_hmac(..., true))` 会直接 `errcode=4008 Signature is invalid`。
 *
 * 位置沿革：原住 `base\integration\kingdee`（旧外部集成栈）；2026-10-10 随 S0「反依赖解耦」搬到
 * `base\http\signer\kingdee` —— 因为签名器 `base\http\signer\KingdeeSigner` 是它的唯一消费者，
 * 而旧栈即将整体退役（搬迁只改命名空间，算法逐字未动）。
 */
class EncodeUtil
{
    /**
     * 金蝶签名算法：base64(hex(HMAC-SHA256(data, key)))
     *
     * @param string $data 待签名原文（见 ApiRequester::buildSignString）
     * @param string $key  密钥（应用 Secret；第二跳的 app_signature 用 appSecret 做 key）
     */
    public static function hmacSha256(string $data, string $key): string
    {
        return base64_encode(hash_hmac('sha256', $data, $key, false));
    }
}
