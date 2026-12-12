<?php

namespace base\http\signer;

use base\http\SignerInterface;
use base\http\signer\kingdee\ApiRequester;
use base\http\signer\kingdee\EncodeUtil;

/**
 * 金蝶云星辰签名器（接线：`cd_interop_signer.class = base\http\signer\KingdeeSigner`，
 * 由 `cd_interop_api.signer_id` 引用；本类实现的是**旧签名器契约**，
 * 内核经 `base\interop\Signer\LegacySignerAdapter` 适配后调用）
 *
 * ============ 它解决什么 ============
 * 金蝶开放平台的"取令牌"要**两跳**且第二跳要签名，业务请求每次还要带 6 个签名头：
 *
 *   ① `POST {base}/jdyconnector/app_management/push_app_authorize?outerInstanceId=OI`
 *      —— 用 ClientID/Secret 签 `X-Api-*`，返回 `data[0].{appKey,appSecret}`；
 *   ② `GET  {base}/jdyconnector/app_management/kingdee_auth_token?app_key=…&app_signature=…`
 *      —— `app_signature = base64(hex(HMAC-SHA256(app_key, appSecret)))`，返回 `data.{app-token,expires}`；
 *   ③ 业务请求：`app-token` 头（由端点 `token_header` 注入）+ `X-Api-*` 签名头 + 网关路由头。
 *
 * 签名原文与编码怪癖**逐字复刻 2026-09-20 真机验证过的实现**（`ApiRequester`，通过
 * `ApiRequester::buildBaseHeaders()` / `EncodeUtil::hmacSha256()` **同源调用**，不另写一份）：
 *   - 原文 = `METHOD\n{urlencode(path)}\n{双编码、**按 key 字典序**的参数串}\nx-api-nonce:{n}\nx-api-timestamp:{ms}\n`
 *     （字典序是 2026-10-09 真机实测结论：报表类多参数 GET 乱序 → `519/4008`，排序后 200）；
 *   - 签名 = `base64(hex(HMAC-SHA256))`（写成 `base64(二进制摘要)` 会 `errcode=4008`）；
 *   - **GET**：参数一律进查询串；**POST**：业务字段一律进 **JSON 体**（签名原文只覆盖 URL 自带 query）。
 *     实测（2026-10-09 客户保存）：字段进 query + 空体 → `519/errcode=4008「X-Api-Signature is invalid」`；
 *     同样字段进 JSON 体 → `200 / errcode=0 / success`。空体必须是 `{}`（`[]` 被网关拒）；
 *   - **已在 URL 查询串里的键不得再追加**（如 `{pk}` 替换出来的 `id`）——签名原文与实发查询串必须逐字一致。
 *
 * ============ 接口/认证侧怎么配（2026-10-09 迁到对接中心后）============
 * 签名器标识在**接口行**（`cd_interop_api.signer_id` → `cd_interop_signer.code`）；
 * token_* 配置在**认证行**（`ctx['auth']`，即 `cd_interop_auth.config`），接口以 `auth_id` 引用之：
 * | 所属 | 键 | 值 |
 * |------|----|-----|
 * | 接口 | `signer_id` | `kingdee_xingchen`（→ cd_interop_signer.code） |
 * | 接口 | `auth_id` | 引用认证方式（cd_interop_auth） |
 * | 认证 | `config.token_url` | 第二跳完整地址：`https://api.kingdee.com/jdyconnector/app_management/kingdee_auth_token` |
 * | 认证 | `config.token_method` | `GET` |
 * | 认证 | `config.token_params` | `{"outer_instance_id":"cred:<凭据code>.outer_instance_id","client_id":"cred:…","client_secret":"cred:…"[, "base_url":"…"]}` |
 * | 认证 | `config.token_pick` | `data.app-token` |
 * | 认证 | `config.token_expires_pick` | `data.expires`（毫秒时间戳，由内核的过期时间嗅探解析） |
 * | 认证 | `config.inject` | `{"in":"header","name":"app-token","prefix":""}`（令牌注入头） |
 * | 连接 | `base_url` | 业务接口基址（如 `https://api.kingdee.com`） |
 * | 接口 | `path` | 业务接口路径（如 `/jdy/v2/bd/customer`） |
 *
 * - `base_url` 可省（默认从 `token_url` 推导同域）；`outer_instance_id`/`client_id`/`client_secret` 必填；
 * - `token_params` 里放的是**金蝶连接配置**（不是第二跳参数）——第二跳的 `app_key`/`app_signature`
 *   由本签名器生成并**整体覆盖** `params`，两者不冲突。
 *
 * ============ 能力边界 ============
 * - `token_params` 支持 `cred:<凭据code>.<键名>` 引用（指向对接中心 `cd_interop_credential`），
 *   解析后才进签名与地址。**旧写法 `secret:<code>` 已 fail-closed**（见 `base\http\SecretRef`）。
 * - 覆盖"取令牌 + 读类业务接口"；**写类接口（推单）请走 `integration_sync`**——那里有完整适配器
 *   （body 语义、错误码映射、幂等 upsert），比在 `call_http` 里拼查询串可靠。
 * - 第一跳每次取令牌都实打实发一次（与已验收适配器同行为），不缓存 appKey/appSecret：
 *   少一层缓存就少一类"缓存里的旧凭据"故障。
 * - 失败一律抛 `\RuntimeException`（生成方法 catch → `status=01`）；**不落密钥与签名原文到日志**。
 */
class KingdeeSigner implements SignerInterface
{
    /** 第一跳路径（金蝶应用授权） */
    public const FIRST_HOP_PATH = '/jdyconnector/app_management/push_app_authorize';

    /** {@inheritdoc} */
    public function sign(array $ctx): array
    {
        $cfg = $this->config($ctx);

        return ($ctx['stage'] ?? 'call') === 'token'
            ? $this->signTokenRequest($ctx, $cfg)
            : $this->signBusinessRequest($ctx, $cfg);
    }

    /**
     * 取令牌请求（第二跳）：先走第一跳拿 appKey/appSecret，再补 `app_key` + `app_signature`
     *
     * 返回的 `params` 是**整体覆盖**：端点 `token_params` 里放的是连接配置，
     * 真正要发给 `kingdee_auth_token` 的参数只有这两个。
     */
    protected function signTokenRequest(array $ctx, array $cfg): array
    {
        $creds  = $this->credentials($ctx, $cfg);
        $params = [
            'app_key'       => $creds['app_key'],
            // 第二跳签名：原文是 app_key 本身，密钥是**第一跳返回的** appSecret
            'app_signature' => EncodeUtil::hmacSha256($creds['app_key'], $creds['app_secret']),
        ];
        $url = (string) ($ctx['url'] ?? '');

        return [
            'params'  => $params,
            'headers' => ApiRequester::buildBaseHeaders(
                strtoupper((string) ($ctx['method'] ?? 'GET')),
                $url,
                $params,
                (string) $cfg['client_id'],
                (string) $cfg['client_secret']
            ),
        ];
    }

    /**
     * 业务请求：参数进查询串 + `X-Api-*` 签名头 + 网关路由头（`app-token` 由 `token_header` 注入）
     */
    protected function signBusinessRequest(array $ctx, array $cfg): array
    {
        $method = strtoupper((string) ($ctx['method'] ?? 'GET'));
        $params = is_array($ctx['params'] ?? null) ? $ctx['params'] : [];
        $url    = (string) ($ctx['url'] ?? '');

        // {pk} 等模板占位符替换后，查询已在 URL 上：签名必须覆盖"实际发出的 query"，否则 id 等参数
        // 不在签名原文里 → 金蝶/桩验签 519（2026-10-05 详情链路实测）
        // ⚠ 必须先解析"已有 query"，再决定是否追加 params；解析追加后的 URL 会让本方参数
        //    经 http_build_query→parse_str 往返（parse_str 把键中 . / 空格转成 _），改变既有签名口径
        $urlParams = [];
        $query     = (string) (parse_url($url, PHP_URL_QUERY) ?? '');
        if ($query !== '') {
            parse_str($query, $urlParams);
        }

        if ($method === 'POST') {
            // ★ 金蝶**业务 POST 的字段一律走 JSON 体**（SDK 口径；2026-10-09 真机对拍）：
            //   字段进查询串 + 空体 → HTTP 519 / errcode=4008「X-Api-Signature is invalid」；
            //   同样字段进 JSON 体 → HTTP 200 / errcode=0 / success（客户保存实测）。
            //   故：① 体 = `ctx.body`（调用方显式给，如集成链推送）或 `params`
            //       （新内核 `body_type=json` 时 params 就是体字段，由 RequestBuilder 组装）；
            //       ② 签名原文**只覆盖 URL 自带 query** —— 这些字段不在 wire query 上，不能进签名。
            $biz        = is_array($ctx['body'] ?? null) ? (array) $ctx['body'] : $params;
            $signParams = $urlParams;
            $body       = (string) json_encode($biz === [] ? new \stdClass() : $biz, JSON_UNESCAPED_UNICODE);
        } else {
            // GET：参数一律进查询串（签名原文与实发查询串必须逐字一致）。
            // ⚠ **已在 URL 查询串里的键不得重复追加**：新内核把 `{pk}` 替换进 path 之后，仍会把**原始 params**
            //    传给签名器（旧引擎是先剔除再传），照单追加会发出 `?id=2&id=2` ——
            //    而签名原文只覆盖一份 `id=2`，实发与签名不齐 → 金蝶网关回 HTTP 519
            //    （2026-10-09 真机实测：客户详情接口；列表接口无 `{pk}`，所以只有详情挂）
            // ⚠ **参数必须按 key 字典序重排**：金蝶网关按字典序校验签名（2026-10-09 真机实测：
            //    报表类多参数 GET 乱序 → `519 / errcode=4008「X-Api-Signature is invalid」`；
            //    同一组参数按 key 排序后立刻 200）。故这里把 URL 已有 query 与 params 合并后**统一重排**，
            //    让"实发 query"与"签名原文"永远是同一串字典序
            $all = array_diff_key($params, $urlParams) + $urlParams;   // 合并（URL 已有键的值优先）
            ksort($all);
            $base = str_contains($url, '?') ? substr($url, 0, (int) strpos($url, '?')) : $url;
            $url  = $all === [] ? $base : $base . '?' . http_build_query($all);
            $signParams = $all;
            $body       = null;
        }

        $headers   = ApiRequester::buildBaseHeaders(
            $method,
            $url,
            $signParams,
            (string) $cfg['client_id'],
            (string) $cfg['client_secret']
        );
        $headers[] = 'X-GW-Router-Addr: ' . ApiRequester::GW_ROUTER_ADDR;

        $out = ['url' => $url, 'params' => [], 'headers' => $headers];
        if ($body !== null) {
            $out['body'] = $body;   // 空体也必须是 {}（`[]` 被金蝶网关拒）
        }
        return $out;
    }

    /**
     * 第一跳：用 ClientID/Secret 换 appKey/appSecret
     *
     * 与集成链换轨前适配器自管令牌的第一跳同形（真机验证过；原方法 2026-10-05 换轨后已删除）：
     * `POST /jdyconnector/app_management/push_app_authorize?outerInstanceId=…`，**无请求体**。
     *
     * @return array{app_key:string,app_secret:string}
     */
    protected function credentials(array $ctx, array $cfg): array
    {
        $params = ['outerInstanceId' => (string) $cfg['outer_instance_id']];
        $url    = $cfg['base_url'] . self::FIRST_HOP_PATH . '?' . http_build_query($params);
        $json   = $this->request(
            $ctx,
            $url,
            'POST',
            ApiRequester::buildBaseHeaders('POST', $url, $params, (string) $cfg['client_id'], (string) $cfg['client_secret'])
        );

        $first     = $json['data'][0] ?? $json['data'] ?? [];
        $appKey    = (string) (is_array($first) ? ($first['appKey'] ?? $first['app_key'] ?? '') : '');
        $appSecret = (string) (is_array($first) ? ($first['appSecret'] ?? $first['app_secret'] ?? '') : '');
        if ($appKey === '' || $appSecret === '') {
            throw new \RuntimeException('金蝶签名器：应用授权未返回 appKey/appSecret（请核对 outer_instance_id）');
        }
        return ['app_key' => $appKey, 'app_secret' => $appSecret];
    }

    /**
     * 发一次请求（走内核注入的 transport，**不自己 curl**：否则单测注入不到）
     *
     * @return array 解码后的响应体（关联数组）
     * @throws \RuntimeException 非 2xx / 非法 JSON
     */
    protected function request(array $ctx, string $url, string $method, array $headers, ?string $body = null): array
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('金蝶签名器：缺少 curl 扩展');
        }
        $transport = $ctx['transport'] ?? null;
        if (!is_callable($transport)) {
            throw new \RuntimeException('金蝶签名器：缺少传输闭包（ctx.transport）');
        }
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => max(1, (int) ($ctx['timeout'] ?? 15)),
            CURLOPT_HTTPHEADER     => $headers,
        ];
        if ($method === 'POST') {
            $opts[CURLOPT_POST] = true;
            if ($body !== null) {
                $opts[CURLOPT_POSTFIELDS] = $body;
            }
        }
        [$code, $raw] = $transport($url, $opts);
        $code         = (int) $code;
        if ($code < 200 || $code >= 300) {
            $j   = json_decode((string) $raw, true);
            $err = is_array($j) && (int) ($j['errcode'] ?? 0) !== 0
                ? sprintf('（errcode=%s）', (string) $j['errcode'])
                : '';
            // 只记状态码与 errcode，不记请求头/参数（里面有 app_signature 与 ClientID）
            throw new \RuntimeException("金蝶签名器：应用授权请求失败（HTTP {$code}）{$err}");
        }
        $json = json_decode((string) $raw, true);
        if (!is_array($json)) {
            throw new \RuntimeException('金蝶签名器：应用授权响应不是合法 JSON');
        }
        if ((int) ($json['errcode'] ?? 0) !== 0) {
            throw new \RuntimeException(sprintf(
                '金蝶签名器：应用授权失败（errcode=%s）',
                (string) ($json['errcode'] ?? '')
            ));
        }
        return $json;
    }

    /**
     * 解析端点配置（`token_params` JSON）
     *
     * 必填 `outer_instance_id` / `client_id` / `client_secret`；`base_url` 可省（从 `token_url` 推导同域）。
     * 缺项即抛（fail-closed）——配置错误要在第一次调用就报出来，别让它变成含糊的 4008。
     */
    protected function config(array $ctx): array
    {
        // 拆解后金蝶连接配置在「授权接口」行（ctx.auth）；未迁移场景回退端点行（ctx.endpoint）兼容
        $src = (is_array($ctx['auth'] ?? null) && ($ctx['auth'] ?? []) !== [])
            ? $ctx['auth']
            : (is_array($ctx['endpoint'] ?? null) ? $ctx['endpoint'] : []);
        $raw = (string) ($src['token_params'] ?? '');
        $cfg = json_decode($raw, true);
        if (!is_array($cfg)) {
            throw new \RuntimeException('金蝶签名器：授权接口 token_params 必须是 JSON 对象（outer_instance_id/client_id/client_secret）');
        }
        // 四键先解析 secret:<code> 引用（字面量原样返回，存量配置不受影响），再做必填校验：
        // 引用写法下"缺项"应报"引用解析失败"，别让未解密的 secret: 字符串被当成真密钥发出去
        foreach (['outer_instance_id', 'client_id', 'client_secret', 'base_url'] as $k) {
            if (array_key_exists($k, $cfg)) {
                $cfg[$k] = \base\http\SecretRef::resolve((string) $cfg[$k]);
            }
        }
        foreach (['outer_instance_id', 'client_id', 'client_secret'] as $key) {
            if (trim((string) ($cfg[$key] ?? '')) === '') {
                throw new \RuntimeException("金蝶签名器：授权接口 token_params 缺少 {$key}");
            }
        }
        $base = rtrim((string) ($cfg['base_url'] ?? ''), '/');
        if ($base === '') {
            $base = $this->originOf((string) ($src['token_url'] ?? ''));
        }
        if ($base === '') {
            throw new \RuntimeException('金蝶签名器：无法确定 base_url（请显式配置，或让 token_url 是完整地址）');
        }
        $cfg['base_url'] = $base;

        return $cfg;
    }

    /** 从 URL 取同源前缀（`https://host:port`）；取不到返回空串 */
    protected function originOf(string $url): string
    {
        $pos = strpos($url, '://');
        if ($pos === false) {
            return '';
        }
        $rest  = substr($url, $pos + 3);
        $slash = strpos($rest, '/');
        return substr($url, 0, $pos + 3) . ($slash === false ? $rest : substr($rest, 0, $slash));
    }
}
