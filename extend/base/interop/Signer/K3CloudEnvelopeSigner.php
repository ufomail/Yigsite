<?php
namespace base\interop\Signer;

use base\interop\Contract\SignerInterface;
use base\interop\Exception\InteropException;

/**
 * 金蝶云星空（K3Cloud）请求信封（2026-11-18）
 *
 * ## 它解决的问题：kdsvc 只认"带壳的 parameters"
 *
 * 星空的 `.common.kdsvc` 端点**不接受**裸的 `object[]`（那是老文档 C# 示例的口径），
 * 也不接受 `{"parameters":[...]}` 这种只剩一个键的壳。实测（9.1.728.3，账套 261112）：
 *
 * ```jsonc
 * // ✗ 裸数组           → {"actionname":"ShowErrMsg", "...Additional text found in JSON string..."}
 * ["BD_Currency", {"CreateOrgId":0,"Number":"PRE001"}]
 * // ✗ 只有 parameters  → 同上（业务接口能过，但鉴权/网关会挑它缺 rid/timestamp）
 * {"parameters":["BD_Currency",{"CreateOrgId":0,"Number":"PRE001"}]}
 * // ✓ 完整信封
 * {"format":1,"useragent":"ApiClient","rid":"{...}","parameters":[...],"timestamp":"2026-11-18","v":"1.0"}
 * ```
 *
 * 这套信封不是新造的：frey / tibao / wms_kingdee 三个项目的 `KingdeeService::create_postdata()`
 * 就是这六个键，星空各版本（含本机 9.1）都按它工作。
 *
 * ## 为什么挂在"签名器"上（它并不签名）
 *
 * 内核里能把**请求体整体换掉**的扩展点只有签名器（`SignerInterface::sign()` 可返回 `body`），
 * 而"固定请求头"也已经在同一位置用 `static_headers` 模式解决过（同样不签名）——
 * 这是既定惯例，不是把它当签名用。业务语义写在类名与注释里，别在别处再补一层。
 *
 * ## 参数从哪来
 *
 * 接口行的 `request_schema` 声明唯一入参 `parameters`，调用方按说明书的
 * `object[] Parameters` 顺序给数组：
 *
 * ```php
 * Interop::api('k3cloud_view')->call(['parameters' => ['BD_Currency', ['Number' => 'PRE001']]]);
 * ```
 *
 * 也容忍传 JSON 串（CLI `--param` 只能给字符串）：解析失败**明确报错**，不静默发空体。
 *
 * ## 边界
 *
 *   · 登录 `AuthService.ValidateUser` **不要挂本签名器** —— 它只吃裸对象体
 *     `{"acctID":…,"username":…,"password":…,"lcid":2052}`（挂了必回
 *     `response_error：当前尝试登录的数据中心无法获取到`，2026-11-18 实测）；
 *   · `AuthService.Logout` 也不要挂：空信封 `{}` 才返回 True，`{"parameters":[]}` 返回 False。
 */
final class K3CloudEnvelopeSigner implements SignerInterface
{
    /** 信封固定版本号（星空各版本一致） */
    public const VERSION = '1.0';

    /** 信封固定客户端标识（与官方 SDK 同值；网关按它区分调用方） */
    public const USERAGENT = 'ApiClient';

    public function sign(array $ctx): array
    {
        $args = self::extractArgs($ctx);

        $envelope = [
            'format'     => 1,
            'useragent'  => self::USERAGENT,
            'rid'        => self::guid(),
            'parameters' => $args,
            'timestamp'  => date('Y-m-d'),
            'v'          => self::VERSION,
        ];

        // JSON_UNESCAPED_UNICODE：单号/名称里的中文不必转义（体积更小，日志里也看得懂）
        $body = json_encode($envelope, JSON_UNESCAPED_UNICODE);
        if ($body === false) {
            throw InteropException::config('金蝶星空请求信封序列化失败：' . json_last_error_msg());
        }

        return ['body' => $body];
    }

    /**
     * 取出位置参数数组
     *
     * 三种来源（按优先级）：
     *   ① `params.parameters` 是数组 —— 常规调用；
     *   ② `params.parameters` 是 JSON 串 —— CLI `--param` 通道；
     *   ③ 请求体里的 `parameters` —— `call($params, $body)` 通道。
     *
     * 都没有 → 抛配置错（**不猜、不发空数组**：那只会让下游回一句含糊的"参数不能为空"）。
     */
    private static function extractArgs(array $ctx): array
    {
        $params = is_array($ctx['params'] ?? null) ? $ctx['params'] : [];
        $raw    = $params['parameters'] ?? null;

        if (is_array($raw)) {
            return array_values($raw);
        }
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode(trim($raw), true);
            if (is_array($decoded)) {
                return array_values($decoded);
            }
            throw InteropException::config(
                '金蝶星空接口的 parameters 参数不是合法 JSON 数组：' . mb_substr($raw, 0, 120)
            );
        }

        $body = (string) ($ctx['body'] ?? '');
        if (trim($body) !== '') {
            $decoded = json_decode($body, true);
            if (is_array($decoded) && is_array($decoded['parameters'] ?? null)) {
                return array_values($decoded['parameters']);
            }
        }

        throw InteropException::config(
            '金蝶星空接口必须传 parameters 数组（如 {"parameters":["BD_Currency",{"Number":"PRE001"}]}）'
        );
    }

    /** 信封 rid：与官方 SDK 同形态的 GUID 串（每次请求都不同） */
    private static function guid(): string
    {
        $hex = strtoupper(md5(uniqid((string) mt_rand(), true)));

        return '{' . substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
            . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12) . '}';
    }
}
