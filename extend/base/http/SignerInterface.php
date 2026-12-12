<?php

namespace base\http;

/**
 * 外部接口**签名器**契约（动态签名扩展点，2026-09-30）
 *
 * > **2026-10-09 现状**：这是**旧签名器接口**，仍被对接中心的
 * > `base\interop\Signer\LegacySignerAdapter` 支持 —— 迁移时 `cd_interop_signer.class`
 * > **原样保留旧类名**，`SignerFactory` 发现实现类只实现本接口就自动包一层适配器
 * > （金蝶/有道/阿里云短信/ThinkAPI 四个手写签名器走的就是这条路）。
 * > 新写签名器请实现 `base\interop\Contract\SignerInterface`；本接口只作**兼容面**维护。
 *
 * ============ 为什么需要这一层 ============
 * 旧引擎是静态类，且**调用点写死在生成产物与代理里**
 * （type23/24 动作生成的调用语句、type39 的 `base\AjaxReturnResolver`），
 * 所以"继承引擎覆盖钩子"够不着这些链路。厂商签名又是**代码级知识**
 * （签名原文怎么拼、几跳、编码怪癖），配置面永远追不上 —— 于是中间加一层
 * "接口行声明标识 → 注册表查实现类"的分派，范式与 `base\integration\IntegrationManager`
 * 的适配器注册表完全同源（延迟加载 + fail-closed）。
 *
 * ============ 接口侧配置 ============
 * `cd_interop_api.signer_id` → `cd_interop_signer.code`（字典行声明 `class` 或配置化 `rules`）：
 *   - **未配 = 不启用签名**（零 churn：不取实例、不调 sign、请求逐字节不变）；
 *   - 填了但查不到/已停用 → **fail-closed 抛异常**
 *     （绝不静默发出"没签名"的请求，那在下游只会表现为 4008/401 类含糊错误）。
 *
 * ============ `sign()` 的调用时机与入参 ============
 * 共两处（都在请求发出**前**）：
 *   ① `stage='token'`：换取令牌的请求（`token_url`）——用来给"取令牌接口"补签名参数；
 *   ② `stage='call'`：业务请求（接口 `path`）——用来给每次业务调用补签名头/参数。
 *
 * `$ctx` 结构（只读，签名器不要改它，返回覆盖项即可）：
 * ```php
 * [
 *   'endpoint'    => array,     // 接口行（`cd_interop_api`；可读 signer_id 等配置）
 *   'auth'        => array,     // 认证行（`cd_interop_auth`；config 已平铺到行顶层）
 *   'endpoint_id' => string,    // 接口 code（**不要 (int) 强转**）
 *   'stage'       => 'token',   // 'token' | 'call'
 *   'url'         => string,    // 当前请求 URL（含已替换的 {pk}/{token}）
 *   'method'      => string,    // GET / POST
 *   'params'      => array,     // 当前请求参数（GET 拼 query / POST 发 JSON body）
 *   'body'        => ?array,    // 调用方业务体（stage='call'）：POST 且 sign() 未返回 raw_body 时由内核编码为请求体；GET 忽略
 *   'headers'     => array,     // 当前请求头，形如 ['K: V']（已含 headers 与认证注入）
 *   'token'       => string,    // stage='call' 时为当前令牌明文，'token' 时为空串
 *   'timeout'     => int,       // 接口超时（秒），签名器自行发请求时请沿用
 *   'transport'   => callable,  // fn(string $url, array $curlOpts): array [httpCode, rawBody]
 *                               // —— 由内核注入（默认走连接层，单测为替身），
 *                               //    签名器要多跳就自己用它发前置请求，**不要自己 curl**
 * ]
 * ```
 *
 * ============ `sign()` 的返回 ============
 * 返回可覆盖项（**只需给要改的键**，其余保持原样）：
 * ```php
 * [
 *   'url'     => string,   // 覆盖 URL
 *   'method'  => string,   // 覆盖方法（GET/POST 白名单外会被内核拒绝）
 *   'params'  => array,    // 覆盖参数（整体替换；要追加就 `$ctx['params'] + $add`）
 *   'headers' => array,    // **追加**请求头（同名以签名器为准，与认证注入同口径）
 *   'body'    => string,   // 原样作为请求体（**跳过 json_encode**）——用于"签名参数进 query、
 *                          //   业务体另传"的厂商形态；要发空对象请传 `'{}'`（金蝶网关收 `[]` 会拒）
 * ]
 * ```
 * 返回空数组即"不改动"（合法：签名器可在某阶段选择不签）。
 *
 * ============ 写签名器的纪律 ============
 *   1. **失败一律抛 `\RuntimeException`**（生成方法捕捉后转 `status=01`，绝不 500）；
 *   2. **密钥与签名原文不得进日志**（只记接口 code 与阶段）；
 *   3. 多跳取到的中间凭据（如 appKey/appSecret）由签名器**自行缓存**
 *      （`cache()` 或静态属性；缓存键请含 `endpoint_id`，多接口并存时不串号）；
 *   4. 实现类放 `extend/`（交付物）——**不得引用 `app\sys\*` / `app\api\*`**（红线 R5）；
 *   5. 读凭据一律用 `base\http\SecretRef::resolve('cred:<凭据code>.<键名>')`
 *      （**认不出的前缀会原样返回**，写错格式会把引用串当密钥发出去 —— 2026-10-09 金蝶 5002 的事故形态）。
 */
interface SignerInterface
{
    /**
     * 请求签名（在请求发出前调用，见类注释的时机/入参/返回契约）
     *
     * @param array $ctx 请求上下文（结构见类注释）
     * @return array 可含 `url` / `method` / `params` / `headers` 的覆盖项；空数组 = 不改动
     */
    public function sign(array $ctx): array;
}
