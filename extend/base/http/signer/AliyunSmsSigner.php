<?php

namespace base\http\signer;

use base\http\SignerInterface;

/**
 * 阿里云短信签名器（Dysmsapi SendSms，2026-09-30）
 *
 * ============ 端点侧怎么配 ============
 * ```
 * url_template = https://dysmsapi.aliyuncs.com/     （实际 URL 也由本签名器返回，配什么都行）
 * method       = POST
 * signer       = aliyun_sms
 * ```
 * 调用参数（业务侧给这几个，其余由签名器补齐）：
 * ```json
 * {"PhoneNumbers":"13800138000","TemplateParam":{"code":"1234"}}
 * ```
 * `SignName`（签名）与 `TemplateCode`（模板）**不传则回落到 `config/my.php` 的
 * `ali_sms_signname` / `ali_sms_tempCode`**，所以常规调用只需给手机号与模板变量。
 *
 * ============ 签名算法 ============
 * 阿里云 RPC 风格签名（`SignatureMethod=HMAC-SHA1`、`SignatureVersion=1.0`）：
 * ```
 * ① 参数按 Key 升序排列，逐项 urlencode（+ → %20、* → %2A、%7E → ~）拼成 query
 * ② stringToSign = "POST&%2F&" + urlencode(query)
 * ③ Signature   = base64(hmac_sha1(stringToSign, accessKeySecret . "&"))
 * ④ 请求体 = "Signature={Signature}&{query}"（**表单**，非 JSON）
 * ```
 * 与 qipeima 旧项目 `extend/utils/sms/AliSmsService.php` 的实现同口径 ——
 * 该实现已用「只读 QuerySendDetails + 错误 secret 对照」双向验证过（正确值返回 `Code=OK`，
 * 错误 secret 返回 `SignatureDoesNotMatch`）。
 *
 * ============ 纪律 ============
 * 失败抛 `\RuntimeException`；**密钥与签名原文不进日志**；不引用 `app\*`（红线 R5）。
 *
 * ⚠ 本端点会**真实发送短信并计费**，请用测试号或自己的号码调用。
 */
class AliyunSmsSigner implements SignerInterface
{
    /** 阿里云短信服务端点（固定，不随端点配置走） */
    protected const DOMAIN = 'dysmsapi.aliyuncs.com';

    /**
     * 补签名并把请求体改成阿里云要求的表单形态
     *
     * @param array $ctx 请求上下文（见 SignerInterface 类注释）
     * @return array 覆盖项：url / method / body / headers
     */
    public function sign(array $ctx): array
    {
        if ((string) ($ctx['stage'] ?? 'call') !== 'call') {
            return [];
        }

        $ak = trim((string) config('my.ali_sms_accessKeyId'));
        $sk = trim((string) config('my.ali_sms_accessKeySecret'));
        if ($ak === '' || $sk === '') {
            throw new \RuntimeException('未配置阿里云短信密钥：请在 config/my.php 填写 ali_sms_accessKeyId / ali_sms_accessKeySecret');
        }

        $biz = is_array($ctx['params'] ?? null) ? $ctx['params'] : [];

        // 模板变量：业务侧传数组时自动转 JSON 字符串（阿里云要求 TemplateParam 是 JSON 文本）
        if (isset($biz['TemplateParam']) && is_array($biz['TemplateParam'])) {
            $biz['TemplateParam'] = (string) json_encode($biz['TemplateParam'], JSON_UNESCAPED_UNICODE);
        }
        // 签名名与模板 Code 未传则回落配置（常规调用只需给手机号 + 变量）
        $biz += [
            'SignName'     => trim((string) config('my.ali_sms_signname')),
            'TemplateCode' => trim((string) config('my.ali_sms_tempCode')),
        ];

        $phone = trim((string) ($biz['PhoneNumbers'] ?? ''));
        if ($phone === '') {
            throw new \RuntimeException('阿里云短信缺少参数 PhoneNumbers（接收手机号）');
        }

        $api = $biz + [
            'Action'           => 'SendSms',
            'Version'          => '2017-05-25',
            'RegionId'         => 'cn-hangzhou',
            'Format'           => 'JSON',
            'SignatureMethod'  => 'HMAC-SHA1',
            'SignatureVersion' => '1.0',
            'SignatureNonce'   => uniqid((string) mt_rand(0, 0xffff), true),
            'Timestamp'        => gmdate('Y-m-d\TH:i:s\Z'),
            'AccessKeyId'      => $ak,
        ];
        ksort($api);

        $query = '';
        foreach ($api as $k => $v) {
            $query .= '&' . self::encode((string) $k) . '=' . self::encode((string) $v);
        }
        $stringToSign = 'POST&%2F&' . self::encode(substr($query, 1));
        $signature    = self::encode(base64_encode(hash_hmac('sha1', $stringToSign, $sk . '&', true)));

        return [
            'url'     => 'https://' . self::DOMAIN . '/',
            'method'  => 'POST',
            'body'    => 'Signature=' . $signature . $query,
            'headers' => ['Content-Type: application/x-www-form-urlencoded'],
        ];
    }

    /** 阿里云对签名字符串的编码口径（+ → %20、* → %2A、%7E → ~），与官方 SDK 一致 */
    protected static function encode(string $str): string
    {
        $res = urlencode($str);
        $res = (string) preg_replace('/\+/', '%20', $res);
        $res = (string) preg_replace('/\*/', '%2A', $res);

        return (string) preg_replace('/%7E/', '~', $res);
    }
}
