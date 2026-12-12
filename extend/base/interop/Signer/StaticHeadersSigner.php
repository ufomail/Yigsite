<?php
namespace base\interop\Signer;

use base\interop\Contract\SignerInterface;
use base\interop\Exception\InteropException;
use base\interop\Vault\Vault;

/**
 * 静态头签名器（2026-10-19）—— 按规则**追加固定请求头**，不做任何摘要
 *
 * ## 为什么需要它
 *
 * 有些接口的调用条件根本不是"签名"，而是**几个固定头**：
 *   · 明觉要求 `product-code: W0602`，且 `Content-Type` **必须带 charset**
 *     （实测：不带 charset → `code=1011 请求VIN的配件数据不存在`，带 charset → `0000` 成功，
 *      同一 URL/同一 body/同一令牌，只差这一个头）；
 *   · 007 要求把 `open_id`/`token` 放 query（那种用 `encode=none` 的配置化签名器即可）。
 *
 * 而内核的接口行/连接行**没有自定义头列**（`cd_interop_api` 29 列、`cd_interop_connection` 24 列，实测无 headers 列），
 * `ConfigurableSigner` 的 `inject` 又只能加**一个**头。于是"固定两三个头"就成了配置面的空白。
 * 本类正是这块空白的最小实现：**不改表结构**，靠签名器注册表挂上去即可。
 *
 * ## 规则（`cd_interop_signer.rules`，`mode=static_headers`）
 *
 * ```jsonc
 * {
 *   "stage": "call",                                  // call(默认) / token / both
 *   "headers": {
 *     "Content-Type": "application/json;charset=utf-8",
 *     "product-code": "W0602",
 *     "X-Api-Key": "cred:mj_cred.business_id"         // 支持凭据引用（值里不出现明文）
 *   }
 * }
 * ```
 *
 * ## 纪律
 *
 *   · 头名/头值为空、凭据引用格式非法、引用取不到 → **抛 `InteropException`**（fail-closed，不静默少发头）；
 *   · 同名头**覆盖**（`ApiClient::applySigner()` 用 `withHeader`）—— 这正是"改 Content-Type charset"要的语义；
 *   · 不落日志、不缓存任何东西（纯函数）。
 */
final class StaticHeadersSigner implements SignerInterface
{
    /** 工厂分派用的 mode 名（`cd_interop_signer.mode`） */
    public const MODE = 'static_headers';

    /** @var array 规则体 */
    private array $rule;

    /** @param array $rule 规则体（见类注释；空 headers 即抛） */
    public function __construct(array $rule)
    {
        $headers = $rule['headers'] ?? null;
        if (!is_array($headers) || $headers === []) {
            throw InteropException::config('静态头签名器缺少 headers（应为「头名 => 值」对象）');
        }
        $this->rule = $rule;
    }

    public function sign(array $ctx): array
    {
        // 阶段过滤：不匹配则"不改动"（与 ConfigurableSigner 同口径）
        $want  = strtolower(trim((string) ($this->rule['stage'] ?? 'call')));
        $stage = strtolower(trim((string) ($ctx['stage'] ?? 'call')));
        if ($want !== 'both' && $want !== $stage) {
            return [];
        }

        $lines = [];
        foreach ((array) $this->rule['headers'] as $name => $value) {
            $name = trim((string) $name);
            if ($name === '') {
                throw InteropException::config('静态头签名器存在空头名');
            }
            $lines[] = $name . ': ' . $this->resolveValue((string) $value);
        }

        return ['headers' => $lines];
    }

    /**
     * 解析头值：`cred:<凭据code>.<键名>` 取明文，其余按字面量
     *
     * @throws InteropException 引用格式非法 / 取不到
     */
    private function resolveValue(string $value): string
    {
        $ref = trim($value);
        if (!str_starts_with($ref, 'cred:')) {
            return $value;
        }
        $rest = substr($ref, 5);
        $pos  = strrpos($rest, '.');
        if ($pos === false || $pos === 0 || $pos === strlen($rest) - 1) {
            throw InteropException::config("凭据引用格式应为 cred:<凭据code>.<键名>：{$ref}");
        }
        $val = Vault::get(substr($rest, 0, $pos), substr($rest, $pos + 1));
        if (trim($val) === '') {
            throw InteropException::config("静态头引用的凭据项为空：{$ref}");
        }
        return $val;
    }
}
