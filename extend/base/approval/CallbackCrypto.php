<?php

namespace base\approval;

/**
 * 外部 OA 回调的加解密与验签（厂商协议实现）
 *
 * 为什么**不能**复用 `base\SecretBox`：那是本系统自己的密钥库格式（AES-256-GCM + `gcm1:` 前缀），
 * 而钉钉/企微回调用的是**厂商自有协议**（AES-CBC 家族 + 自定明文结构 + 自定签名算法），
 * 两者不是一回事 —— 混用会得到"能加密但不能被厂商解密"的假成功。
 *
 * 钉钉协议（本类当前实现的唯一一套，按官方加密公式）：
 *   密文 = Base64( AES_Encrypt[ random(16B) + msg_len(4B, 网络字节序) + msg + $key ] )
 *   密钥 = base64_decode(aes_key)（官方口径："aes_key 是 AES 密钥的 Base64 编码"，解出 32 字节 = AES-256）
 *   签名 = sha1( 字典序排序(token, timestamp, nonce, encrypt) 拼接 )
 *
 * ⚠ 已核实边界：**官方文档没有写明 AES 的具体模式与 IV 处理**（只给了上面那条公式）。
 *   本类按钉钉官方示例库 `dingtalk-callback-Crypto` 的既有实现口径取 **AES-256-CBC + IV=密钥前16字节**，
 *   并保留了 `decryptWithKey()`（显式传 key/iv）作为真机联调时的兜底入口 —— 若客户环境实测解密失败，
 *   先用它换参数验证，再回来固化。**真机联调时这是第一优先验证项**。
 *
 * 交付红线：本类在 extend/base/（交付物），不得引用 app\sys\* / app\api\*（R5）。
 */
class CallbackCrypto
{
    /** 钉钉明文字段长度：16 字节随机串 + 4 字节消息长度（网络字节序） */
    protected const RANDOM_BLOCK = 16;
    protected const LENGTH_BLOCK = 4;

    /**
     * 解密厂商回调密文
     *
     * @param string $encrypt 密文（Base64，来自回调体的 encrypt 字段）
     * @param string $aesKey  厂商后台配置的 aes_key（**Base64 编码字符串**，非裸密钥）
     * @param string $corpId  企业标识；非空时校验明文尾部的 CorpId 是否匹配（防串企业）
     * @return string 明文 JSON
     * @throws \RuntimeException 任一环节失败（格式/密钥长度/解密/长度越界/CorpId 不符）
     */
    public static function decrypt(string $encrypt, string $aesKey, string $corpId = ''): string
    {
        $key = self::aesKeyBytes($aesKey);

        $cipherRaw = base64_decode($encrypt, true);
        if ($cipherRaw === false || $cipherRaw === '') {
            throw new \RuntimeException('密文不是合法 Base64');
        }

        $plain = openssl_decrypt($cipherRaw, self::cipherName($key), $key, OPENSSL_RAW_DATA, self::ivOf($key));
        if ($plain === false || $plain === '') {
            throw new \RuntimeException('AES 解密失败（密钥或模式不匹配）');
        }

        return self::unpackMessage($plain, $corpId);
    }

    /**
     * 加密明文（用于回调应答：钉钉要求把 "success" 加密后回给它）
     *
     * @return string Base64 密文
     * @throws \RuntimeException
     */
    public static function encrypt(string $plain, string $aesKey, string $corpId = ''): string
    {
        $key = self::aesKeyBytes($aesKey);

        // 明文结构：random(16B) + len(4B 网络字节序) + msg + corpId
        $random  = random_bytes(self::RANDOM_BLOCK);
        $len     = pack('N', strlen($plain));
        $message = $random . $len . $plain . $corpId;

        $cipherRaw = openssl_encrypt($message, self::cipherName($key), $key, OPENSSL_RAW_DATA, self::ivOf($key));
        if ($cipherRaw === false) {
            throw new \RuntimeException('AES 加密失败');
        }

        return base64_encode($cipherRaw);
    }

    /**
     * 显式指定密钥/IV 的解密（真机联调兜底入口）
     *
     * 用途：当厂商实际模式与官方公式推导不一致时，用它逐组参数试（CBC/ECB、IV=key 前16字节/全零），
     * 验证出真口径后再改回 `decrypt()`。**生产链路不调用本方法**。
     */
    public static function decryptWithKey(string $encrypt, string $keyBytes, string $iv, string $cipher = 'aes-256-cbc'): string
    {
        $cipherRaw = base64_decode($encrypt, true);
        if ($cipherRaw === false) {
            throw new \RuntimeException('密文不是合法 Base64');
        }
        $plain = openssl_decrypt($cipherRaw, $cipher, $keyBytes, OPENSSL_RAW_DATA, $iv);
        if ($plain === false) {
            throw new \RuntimeException("AES 解密失败（cipher={$cipher}）");
        }
        return self::unpackMessage($plain, '');
    }

    /**
     * 计算签名：sha1( 字典序排序后拼接 )
     *
     * 钉钉口径：把 token、timestamp、nonce、encrypt 四个值按**字典序**排序后直接拼接，取 sha1。
     */
    public static function signature(string $token, string $timestamp, string $nonce, string $encrypt): string
    {
        $arr = [$token, $timestamp, $nonce, $encrypt];
        sort($arr, SORT_STRING);
        return sha1(implode('', $arr));
    }

    /**
     * 校验签名（定长比较，防时序侧信道）
     *
     * 空签名一律判失败：没带签名的回调不可信（宁可拒掉，也不能让伪造的审批结果入库）。
     */
    public static function verifySignature(string $token, string $timestamp, string $nonce, string $encrypt, string $signature): bool
    {
        if ($signature === '' || $token === '') {
            return false;
        }
        return hash_equals(self::signature($token, $timestamp, $nonce, $encrypt), strtolower($signature));
    }

    /**
     * 从厂商配置的 aes_key 字符串解出裸密钥字节
     *
     * 兼容两种写法（实测都有人配）：43 位 EncodingAESKey 风格（补 `=` 后 base64 解码）
     * 与已是合法 Base64 的 32 字节密钥。解出的长度必须是 16/24/32 之一。
     */
    protected static function aesKeyBytes(string $aesKey): string
    {
        $aesKey = trim($aesKey);
        if ($aesKey === '') {
            throw new \RuntimeException('回调 AES 密钥为空');
        }

        // 43 位且无 padding：按企微/钉钉 EncodingAESKey 口径补一个 '=' 再解
        if (strlen($aesKey) === 43 && !str_contains($aesKey, '=')) {
            $aesKey .= '=';
        }

        $raw = base64_decode($aesKey, true);
        if ($raw === false || !in_array(strlen($raw), [16, 24, 32], true)) {
            throw new \RuntimeException('回调 AES 密钥不是合法的 Base64 密钥（解出长度须为 16/24/32 字节）');
        }

        return $raw;
    }

    /**
     * 由密钥长度推导 cipher 名（16→aes-128、24→aes-192、32→aes-256）
     */
    protected static function cipherName(string $keyBytes): string
    {
        return match (strlen($keyBytes)) {
            16      => 'aes-128-cbc',
            24      => 'aes-192-cbc',
            default => 'aes-256-cbc',
        };
    }

    /**
     * IV 取值：钉钉示例库用「密钥前 16 字节」作为 IV（CBC 固定 IV）
     */
    protected static function ivOf(string $keyBytes): string
    {
        return substr($keyBytes, 0, 16);
    }

    /**
     * 拆解明文结构：random(16B) + len(4B,网络字节序) + msg + corpId
     *
     * 逐项校验，避免"解出来一坨乱码还当成功"：长度字段越界即失败（那是解错了的典型症状）。
     */
    protected static function unpackMessage(string $plain, string $corpId): string
    {
        if (strlen($plain) < self::RANDOM_BLOCK + self::LENGTH_BLOCK) {
            throw new \RuntimeException('解密结果长度不足（密文或密钥不对）');
        }

        $lenRaw = substr($plain, self::RANDOM_BLOCK, self::LENGTH_BLOCK);
        $unpack = unpack('N', $lenRaw);
        $msgLen = (int) ($unpack[1] ?? 0);

        $msgStart = self::RANDOM_BLOCK + self::LENGTH_BLOCK;
        $available = strlen($plain) - $msgStart;
        if ($msgLen <= 0 || $msgLen > $available) {
            throw new \RuntimeException("解密结果长度字段非法（声明 {$msgLen} 字节，实际可用 {$available} 字节）");
        }

        $msg   = substr($plain, $msgStart, $msgLen);
        $trail = substr($plain, $msgStart + $msgLen);

        // CorpId 校验：非空且明文尾部带 CorpId 时必须一致（不一致说明密钥对但企业不对，属于配置串味）
        if ($corpId !== '' && $trail !== '' && !hash_equals($corpId, $trail)) {
            throw new \RuntimeException('解密结果的 CorpId 与连接配置不一致（请检查连接的 corp_id / aes_key）');
        }

        return $msg;
    }
}
