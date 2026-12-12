<?php

namespace base\http\signer;

use base\http\SignerInterface;

/**
 * 有道智云翻译签名器（v3 文本翻译）
 *
 * ============ 端点侧怎么配 ============
 * ```
 * url_template = https://openapi.youdao.com/api        （单条）
 *               https://openapi.youdao.com/v2/api      （批量，q 重复出现）
 * method       = POST
 * signer       = youdao
 * ```
 * 调用参数：
 * ```
 * 单条：{"q": "你好，世界", "from": "zh-CN", "to": "en"}
 * 批量：{"q": ["你好", "世界"], "from": "zh-CN", "to": "en"}   ← q 为数组，会重复输出 q=…
 * ```
 * `salt`/`curtime`/`sign`/`signType`/`appKey` 由本签名器补齐。
 *
 * ============ 为什么需要签名器 ============
 * 有道 v3 要求每次请求带上**动态签名**：
 * ```
 * sign = sha256(appKey + truncate(q) + salt + curtime + appSecret)
 * ```
 * `salt`/`curtime`/`sign` 都是**运行期算出来的**，静态配置表达不了 —— 正是 `SignerInterface` 存在的意义。
 * 批量口径与 `base\TranslateService` **逐字同源**：多值时把**全部 q 直接拼接**（无分隔符）后再 truncate。
 *
 * ============ 密钥来源（2026-10-12 起优先凭据） ============
 *   ① **优先**：端点绑定的「认证方式」所引用的**对接凭据**（`auth.credential_id` → `Vault::resolve()`），
 *      键名约定 `app_id`（appKey）与 `app_key`（密钥）；
 *   ② **回退**：`config('my.youdao_appid')` / `config('my.youdao_appkey')`。
 *
 * 保留回退是为了**零回归**：既有端点 `http_ep_c66tqxf0`（单条 `/api`）本来就没绑认证，靠 config 工作；
 * 待它绑上凭据后，config 那两个键即可移除（本类无需再改）。
 * 两者都取不到时 fail-closed 抛 `\RuntimeException`（由调用方转 status=01）。
 *
 * ============ 纪律（见 SignerInterface 类注释）============
 * 失败抛 RuntimeException；密钥与签名原文不进日志；不引用 `app\sys\*` / `app\api\*`（红线 R5）。
 *
 * @author guangtui
 */
class YoudaoSigner implements SignerInterface
{
    /**
     * 给业务请求补签名参数（`stage='token'` 不涉及：有道无取令牌流程）
     *
     * @param array $ctx 请求上下文（见 SignerInterface 类注释）
     * @return array 覆盖项：`body`（表单串）+ `headers`（显式表单 Content-Type）
     */
    public function sign(array $ctx): array
    {
        // 只签业务请求：有道没有"先取令牌再调用"的两跳流程
        if ((string) ($ctx['stage'] ?? 'call') !== 'call') {
            return [];
        }

        [$appKey, $secKey] = self::keys($ctx);

        $params = is_array($ctx['params'] ?? null) ? $ctx['params'] : [];
        $qs     = self::queries($params);
        if ($qs === []) {
            throw new \RuntimeException('有道翻译缺少参数 q（待翻译文本）');
        }

        $salt    = (string) random_int(10000, 99999);
        $curtime = (string) time();
        $sign    = hash('sha256', $appKey . self::truncate(implode('', $qs)) . $salt . $curtime . $secKey);

        // `+` 是并集：业务侧显式传了 from/to 就尊重它，没传才补默认值
        $all = $params + [
            'from' => 'auto',
            'to'   => 'en',
        ];
        // q 由 buildForm 重复输出（数组无法当标量编码），故从标量字段里剔除
        unset($all['q']);
        $all += [
            'appKey'   => $appKey,
            'salt'     => $salt,
            'sign'     => $sign,
            'signType' => 'v3',
            'curtime'  => $curtime,
        ];

        // 有道 v3 **只吃表单编码**：实测用 JSON body 会得到 errorCode=101「缺少必填参数」、`l` 为 null2null。
        // 故这里用 `body` 覆盖项**原样给出表单串**（跳过内核的 json_encode），并显式声明 Content-Type。
        // ⚠️ `headers` 必须是**字符串数组**（`['K: V']`）而非关联数组：内核 `RequestBuilder::hasHeader()`
        //    用 `str_starts_with($h, 'content-type:')` 比对，关联写法会被判成"没有 Content-Type"，
        //    于是**再补一条 `application/json`** —— 两个头并存，服务端按 JSON 解析又是一次 101
        //    （2026-10-12 读内核实现确认并修正）。
        return [
            'body'    => self::buildForm($qs, $all),
            'headers' => ['Content-Type: application/x-www-form-urlencoded'],
        ];
    }

    /**
     * 取签名密钥：**优先对接凭据**，缺失回退 config
     *
     * @return array{0:string,1:string} [appKey, secKey]
     * @throws \RuntimeException 两处都取不到
     */
    private static function keys(array $ctx): array
    {
        $credId = trim((string) ($ctx['auth']['credential_id'] ?? ''));
        if ($credId !== '') {
            try {
                $v      = \base\interop\Vault\Vault::resolve($credId);
                $appKey = trim((string) ($v['app_id'] ?? ''));
                $secKey = trim((string) ($v['app_key'] ?? ''));
                if ($appKey !== '' && $secKey !== '') {
                    return [$appKey, $secKey];
                }
            } catch (\Throwable $e) {
                // 凭据停用/解不开 → 落到 config 回退；两者都不行时由下方统一报错（不吞异常语义）
            }
        }

        $appKey = trim((string) config('my.youdao_appid'));
        $secKey = trim((string) config('my.youdao_appkey'));
        if ($appKey === '' || $secKey === '') {
            throw new \RuntimeException(
                '未配置有道智云密钥：请在「对接中心 → 对接凭据」配好 youdao_key（app_id / app_key）并让端点绑定它，'
                . '或回退到 config/my.php 的 youdao_appid / youdao_appkey'
            );
        }

        return [$appKey, $secKey];
    }

    /**
     * 待翻译文本列表：同时接受标量 `q`（单条）与数组 `q`（批量）
     *
     * `(array)` 转换在这里正好合适：字符串 → `['str']`，null → `[]`，数组原样。
     * 空白项直接丢弃（与 `TranslateService::translate()` 的短路口径一致：空串不送接口）。
     *
     * @return string[]
     */
    private static function queries(array $params): array
    {
        $list = [];
        foreach ((array) ($params['q'] ?? null) as $one) {
            $one = (string) $one;
            if (trim($one) !== '') {
                $list[] = $one;
            }
        }

        return $list;
    }

    /**
     * 组装 form 请求体：`q` **重复出现**（有道 v2 批量要求），其余字段普通编码
     *
     * @param string[]             $queries 原文列表
     * @param array<string,scalar> $fields  其它字段
     */
    private static function buildForm(array $queries, array $fields): string
    {
        $parts = [];
        foreach ($queries as $q) {
            $parts[] = 'q=' . rawurlencode((string) $q);
        }
        foreach ($fields as $k => $v) {
            $parts[] = rawurlencode((string) $k) . '=' . rawurlencode((string) $v);
        }

        return implode('&', $parts);
    }

    /**
     * 有道签名用的 q 截断规则：≤20 字符原样；否则「前 10 + 总长 + 后 10」
     *
     * 口径来源：有道官方规则（≤20 字符原样；否则「前 10 + 总长 + 后 10」），按 **mb 字符数**计算
     * —— 写成 `strlen` 会在中文长文本上静默错签，而短文本用例永远发现不了。规则写错会得到
     * "签名校验失败"（错误码 108）。2026-10-12 起本类是**唯一实现**：`TranslateService` 已不再自签
     * （它只传 `q` 数组，签名与请求体全部由本类产出）。
     */
    protected static function truncate(string $q): string
    {
        $len = mb_strlen($q, 'UTF-8');
        if ($len <= 20) {
            return $q;
        }

        return mb_substr($q, 0, 10, 'UTF-8') . $len . mb_substr($q, $len - 10, 10, 'UTF-8');
    }
}
