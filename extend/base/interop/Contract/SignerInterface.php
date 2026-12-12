<?php
namespace base\interop\Contract;

/**
 * 签名器契约（2026-10-08，Interop P1）
 *
 * ## 为什么签名必须是"代码级扩展点"
 *
 * 厂商签名是**代码级知识**（原文怎么拼、几跳、编码怪癖），配置面追不上 —— 所以留这一层：
 * 能配置化的走 {@see \base\interop\Signer\ConfigurableSigner}（声明式规则），
 * 表达不了的按需写手写类（D15：**不预移植**旧体系那 4 个）。
 *
 * ## 调用时机
 *
 * 两处（都在请求发出**前**）：`stage='token'`（换取令牌的请求）与 `stage='call'`（业务请求）。
 * 规则/实现里可用 `stage` 声明自己只在某一阶段生效（`both` 表示两处都签）。
 *
 * ## `$ctx` 结构（只读；签名器**不要改它**，返回覆盖项即可）
 *
 * ```php
 * [
 *   'api'        => array,   // cd_interop_api 行
 *   'auth'       => array,   // cd_interop_auth 行（stage='token' 时用它拿换取配置）
 *   'connection' => array,   // cd_interop_connection 行
 *   'api_code'   => string,  // 接口标识（落日志用，别把密钥写进去）
 *   'stage'      => 'call',  // 'call' | 'token'
 *   'url'        => string,  // 当前 URL（`{pk}`/`{token}` 已替换）
 *   'method'     => string,  // GET / POST / PUT / …
 *   'params'     => array,   // 当前请求参数
 *   'headers'    => array,   // 当前请求头，形如 ['K: V']
 *   'body'       => ?string, // 当前原始请求体（可为 null）
 *   'token'      => string,  // stage='call' 时为令牌明文，'token' 阶段为空串
 *   'timeout'    => int,     // 读取超时（秒）
 *   'http'       => \Psr\Http\Client\ClientInterface,  // 需要多跳时用它发前置请求（**不要自己 curl**）
 * ]
 * ```
 *
 * ## 返回（只需给要改的键）
 *
 * ```php
 * [
 *   'url'     => string,   // 覆盖 URL
 *   'method'  => string,   // 覆盖方法
 *   'params'  => array,    // **整体替换**参数（要追加就 `[$k=>$v] + $ctx['params']`）
 *   'headers' => array,    // **追加**请求头（同名以签名器为准）
 *   'body'    => string,   // 原样作为请求体（跳过编码）；要发空对象传 `'{}'`
 * ]
 * ```
 *
 * ## 纪律
 *
 *   1. **失败一律抛 `InteropException`**（调用方转 `status=01`，绝不 500）；
 *   2. **密钥与签名原文不得进日志**（只记接口 code 与阶段）；
 *   3. 多跳取到的中间凭据由签名器自行缓存（缓存键含 `api_code`，多接口并存不串号）；
 *   4. 实现类放 `extend/`（交付物）——**不得引用 `app\*`**（红线 R5）。
 */
interface SignerInterface
{
    /**
     * 请求签名（请求发出前调用）
     *
     * @param array $ctx 请求上下文（结构见接口注释）
     * @return array 可含 `url` / `method` / `params` / `headers` / `body`；空数组 = 不改动
     */
    public function sign(array $ctx): array;
}
