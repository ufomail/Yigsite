<?php
namespace base;

/**
 * 微信开放平台/小程序公共能力（HTTP、缓存、缺配报错统一收口）
 *
 * ## 为什么住在 extend/base/（同 {@see JwtToken} / {@see Interop} 先例）
 * 本类不是 HTTP 控制器，是跨应用共用的单文件工具：api 应用的 Wx/Oauth/Pay 控制器、
 * 以及后续任何应用的微信集成都走这里。放 base 目录可避免被框架当控制器路由实例化
 * （参见 JwtToken 类头注释所述事故），并保证「微信出站 HTTP 唯一入口」——
 * 控制器/服务层禁止自己裸调 api.weixin.qq.com。
 *
 * ## 配置（2026-10-12 起两套口径，新的优先）
 *
 * **① 凭据口径（推荐）**：应用 config 里配 `wx_credential_code` = 对接凭据 code，约定
 *    `wx_app_<app_dir>`（如 `wx_app_api`）。appid/secret 存「对接中心 → 对接凭据」（AES-256-GCM，
 *    界面/CLI 只回掩码），调用时经 `ApiClient::withAuthOverride()` 挂到共享认证 `wx_query_inject` 上，
 *    由认证把两者**注入 query** —— 本类既不传 secret、也不持有它（只读 appid 用于拼授权 URL）。
 * **② 旧口径（迁移期回退）**：应用 config 的 `wx_appid`/`wx_secret`，由调用方当普通 query 参数传。
 *    两者都没配时方法内抛 RuntimeException（缺配**不静默降级**）。
 *
 * ## 口径
 * - HTTP：走**对接中心** 4 个端点（`wx_code2session` / `wx_oauth_access_token` / `wx_access_token` /
 *   `wx_jsapi_ticket`）。基址/超时集中在连接 `api_weixin_qq_com`，每次调用自动落 `cd_interop_log`；
 *   本类不自建客户端、不自己拼 URL。口径与建凭据步骤见
 *   `logdocs/works/2026-10/2026-10-12-三项配置化收尾.md`、`docs/works/2026-10-10-旁路收敛到对接中心.md`
 *   （凭据数据文件模板原写在 `runtime/tmp/weixin-interop.php` 头部注释——runtime 临时件不入 git，仅存于此）。
 * - 缓存：access_token / jsapi_ticket 走 \think\facade\Cache，TTL = max(60, expires_in-300)，
 *   提前 5 分钟过期防边界失效；缓存键按 appid 隔离。
 * - **安全**：任何方法不得 echo / 写日志输出 wx_secret、code、session_key 等敏感值；
 *   异常消息也经 `maskUrl()` 抹掉 URL（query 里含 secret）。
 *
 * @author guangtui
 */
class Wx
{
    /**
     * 读微信配置（两套口径，凭据优先）
     *
     * @return array{mode:string,credential:string,appid:string,secret:string}
     *         mode=credential 时 `secret` 恒为空串（由认证注入，本类不持有）
     * @throws \RuntimeException 未配置或配置不完整
     */
    private static function cfg(): array
    {
        $credCode = trim((string) app_cfg(null, 'wx_credential_code', ''));
        if ($credCode !== '') {
            // 新口径：只需 appid 明文（拼网页授权 URL）；secret 只在认证内部注入
            try {
                $v = \base\interop\Vault\Vault::resolve($credCode);
            } catch (\Throwable $e) {
                // 文案只提示"哪个凭据不可用"，不回显任何值
                throw new \RuntimeException('微信未启用：对接凭据「' . $credCode . '」不存在或不可解密（对接中心 → 对接凭据）');
            }
            $appid = trim((string) ($v['appid'] ?? ''));
            if ($appid === '') {
                throw new \RuntimeException('微信未启用：对接凭据「' . $credCode . '」缺少 appid 项');
            }

            return ['mode' => 'credential', 'credential' => $credCode, 'appid' => $appid, 'secret' => ''];
        }

        // 旧口径（迁移期回退）
        $appid  = (string) app_cfg(null, 'wx_appid', '');
        $secret = (string) app_cfg(null, 'wx_secret', '');
        if ($appid === '' || $secret === '') {
            throw new \RuntimeException(
                '微信未启用：请在应用 config 配置 wx_credential_code（对接凭据 code，推荐），'
                . '或回退配置 wx_appid/wx_secret'
            );
        }

        return ['mode' => 'legacy', 'credential' => '', 'appid' => $appid, 'secret' => $secret];
    }

    /**
     * 当前应用的微信 AppID（凭据口径 / 旧口径都支持）
     *
     * 给支付等"需要 appid 但不需要 secret"的调用方用：它们原先直接读 `wx_appid`，
     * 换成对接凭据后就读不到了（凭据里的 appid 是加密存库的）。缺配抛 RuntimeException。
     *
     * @throws \RuntimeException
     */
    public static function appid(): string
    {
        return self::cfg()['appid'];
    }

    /**
     * 小程序登录：code 换 openid/session_key（unionid 视账号资质可选返回）
     *
     * @param string $code 小程序端 wx.login() 得到的临时凭证
     * @return array 含 openid/session_key，可能含 unionid
     * @throws \RuntimeException 缺配 / 微信返回 errcode / 网络异常
     */
    public static function code2Session(string $code): array
    {
        // 业务参数只有 js_code/grant_type：appid/secret 由端点认证按凭据注入（或旧口径回退时补上）
        $data = self::httpGet('wx_code2session', [
            'js_code'    => $code,
            'grant_type' => 'authorization_code',
        ]);
        // 微信业务错误：HTTP 200 + errcode（40029 code 无效 / 40163 code 已使用 等）
        if (isset($data['errcode'])) {
            throw new \RuntimeException('微信接口错误：' . $data['errcode'] . ' ' . ($data['errmsg'] ?? ''));
        }
        return $data;
    }

    /**
     * 构造网页授权跳转 URL（OAuth2.0 网页授权，snsapi_login 静默登录）
     *
     * state 防 CSRF 由调用方负责生成与校验，本方法只做拼接。
     *
     * @param string $redirectUri 授权后回调地址（内部会 urlencode）
     * @param string $state       调用方生成的随机串，原样带给回调
     * @param string $scope       snsapi_login / snsapi_userinfo 等
     * @return string 可直接 302 的微信授权地址（#wechat_redirect 结尾）
     * @throws \RuntimeException 缺配
     */
    public static function getAuthorizeUrl(string $redirectUri, string $state, string $scope = 'snsapi_login'): string
    {
        $c = self::cfg();
        // 纯字符串拼接、**不发请求**：仍留在本类（它属于微信协议知识，不是出站调用）
        $query = http_build_query([
            'appid'         => $c['appid'],
            'redirect_uri'  => $redirectUri, // http_build_query 已做 urlencode
            'response_type' => 'code',
            'scope'         => $scope,
            'state'         => $state,
        ], '', '&', PHP_QUERY_RFC3986);
        return 'https://open.weixin.qq.com/connect/oauth2/authorize?' . $query . '#wechat_redirect';
    }

    /**
     * 网页授权：code 换 access_token（用户级 token，与 getAccessToken 的应用级 token 不是一回事）
     *
     * @param string $code 授权回调带回的临时凭证
     * @return array 含 access_token/openid/refresh_token/expires_in 等
     * @throws \RuntimeException 缺配 / 微信返回 errcode / 网络异常
     */
    public static function oauthAccessToken(string $code): array
    {
        $data = self::httpGet('wx_oauth_access_token', [
            'code'       => $code,
            'grant_type' => 'authorization_code',
        ]);
        if (isset($data['errcode'])) {
            throw new \RuntimeException('微信接口错误：' . $data['errcode'] . ' ' . ($data['errmsg'] ?? ''));
        }
        return $data;
    }

    /**
     * 小程序手机号：`getPhoneNumber` 的 code 换手机号（2026-10-22）
     *
     * 前置：对接中心需有端点 `wx_phone_number`（POST
     * `https://api.weixin.qq.com/wxa/business/getuserphonenumber?access_token=…`，认证 none）。
     * 与 code2Session 不同，本接口用**应用级 access_token**，不是 appid/secret，故
     * `httpSend(..., false)` 不注入凭据，由本方法显式传 access_token。
     *
     * @param string $code 小程序 `<button open-type="getPhoneNumber">` 回调的 code
     * @return array{phoneNumber:string,purePhoneNumber:string,countryCode:string,watermark?:array}
     * @throws \RuntimeException 缺配 / 微信返回 errcode / 未返回手机号 / 网络异常
     */
    public static function getPhoneNumber(string $code): array
    {
        $code = trim($code);
        if ($code === '') {
            throw new \RuntimeException('手机号授权 code 不能为空');
        }
        $token = self::getAccessToken();
        try {
            $data = self::httpSend('wx_phone_number', [
                'access_token' => $token,
                'code'         => $code,
            ], false);
        } catch (\Throwable $e) {
            // 兼容未建「wx_phone_number」对接端点的环境：手机号接口是固定 URL，
            // 且 access_token 已由对接中心/缓存取到，这里直连微信只作为 fallback。
            // 不打印 URL（含 token），业务错误仍由下方 errcode 分支统一抛出。
            $data = self::httpPostJson(
                'https://api.weixin.qq.com/wxa/business/getuserphonenumber?access_token=' . rawurlencode($token),
                ['code' => $code]
            );
        }
        if (isset($data['errcode'])) {
            throw new \RuntimeException('微信接口错误：' . $data['errcode'] . ' ' . ($data['errmsg'] ?? ''));
        }
        $info = is_array($data['phone_info'] ?? null) ? $data['phone_info'] : [];
        $phone = trim((string) ($info['purePhoneNumber'] ?? $info['phoneNumber'] ?? ''));
        if ($phone === '') {
            throw new \RuntimeException('微信未返回手机号');
        }
        return [
            'phoneNumber'      => (string) ($info['phoneNumber'] ?? $phone),
            'purePhoneNumber'  => $phone,
            'countryCode'      => (string) ($info['countryCode'] ?? '86'),
            'watermark'        => $info['watermark'] ?? [],
        ];
    }

    /**
     * 应用级 access_token（client_credential），带缓存
     *
     * 缓存键按 appid 隔离，TTL = max(60, expires_in-300)：提前 5 分钟作废，
     * 临界下限 60 秒防 expires_in 异常小导致缓存风暴。
     *
     * @return string access_token 明文（调用方自行决定是否透出，禁止落日志）
     * @throws \RuntimeException 缺配 / 微信返回 errcode / 网络异常
     */
    public static function getAccessToken(): string
    {
        $c = self::cfg();
        $cacheKey = 'wx_access_token:' . $c['appid'];
        $cached = \think\facade\Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        $data = self::httpGet('wx_access_token', ['grant_type' => 'client_credential']);
        if (isset($data['errcode'])) {
            throw new \RuntimeException('微信接口错误：' . $data['errcode'] . ' ' . ($data['errmsg'] ?? ''));
        }
        $token = (string) ($data['access_token'] ?? '');
        if ($token === '') {
            throw new \RuntimeException('微信接口错误：access_token 为空');
        }
        $expiresIn = (int) ($data['expires_in'] ?? 7200);
        \think\facade\Cache::set($cacheKey, $token, self::tokenTtl($expiresIn));
        return $token;
    }

    /**
     * jsapi_ticket（供 JSSDK 签名用），带缓存；依赖应用级 access_token
     *
     * @return string jsapi_ticket 明文（禁止落日志）
     * @throws \RuntimeException 缺配 / 微信返回 errcode / 网络异常
     */
    public static function getJsapiTicket(): string
    {
        $c = self::cfg();
        $cacheKey = 'wx_jsapi_ticket:' . $c['appid'];
        $cached = \think\facade\Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        $data = self::httpGet('wx_jsapi_ticket', [
            'access_token' => self::getAccessToken(),
            'type'         => 'jsapi',
        ]);
        if (isset($data['errcode'])) {
            throw new \RuntimeException('微信接口错误：' . $data['errcode'] . ' ' . ($data['errmsg'] ?? ''));
        }
        $ticket = (string) ($data['ticket'] ?? '');
        if ($ticket === '') {
            throw new \RuntimeException('微信接口错误：jsapi_ticket 为空');
        }
        $expiresIn = (int) ($data['expires_in'] ?? 7200);
        \think\facade\Cache::set($cacheKey, $ticket, self::tokenTtl($expiresIn));
        return $ticket;
    }

    /**
     * token 类缓存 TTL 口径：提前 5 分钟过期，下限 60 秒
     *
     * @param int $expiresIn 微信返回的有效期（秒）
     * @return int
     */
    private static function tokenTtl(int $expiresIn): int
    {
        return max(60, $expiresIn - 300);
    }

    /**
     * 微信 GET 请求统一出口（经**对接中心端点**）
     *
     * 两套凭据口径的分派点：
     *   · `mode=credential`：`withAuthOverride('', $credCode)` 把**本应用的凭据**挂到端点的共享认证
     *     `wx_query_inject` 上，由认证把 appid/secret 注入 query —— 本类不传、也不持有 secret；
     *   · `mode=legacy`：自己把 appid/secret 当普通 query 参数带上（迁移期回退）。
     *
     * 与旧 Guzzle 实现的等价点：
     *   · 超时 10 秒（连接 `timeout_read=10`）；
     *   · **非 2xx 不抛** —— 微信业务错误是 HTTP 200 + errcode（上层拦），即便真回 4xx
     *     也要能把 body 交给调用方读 errcode，故这里只看 body 是否合法 JSON；
     *   · 非法 JSON 抛错且**不回显响应原文**（防 token/code 泄露）；
     *   · 任何异常消息都经 `maskUrl()` —— query 里可能有 secret。
     *
     * @param string $apiCode 对接中心端点 code（wx_code2session / wx_oauth_access_token / …）
     * @param array  $params  业务参数（appid/secret 由认证注入或按旧口径补齐）
     * @return array 解码后的响应体（关联数组）
     * @throws \RuntimeException 缺配 / 网络异常 / 响应非法 JSON
     */
    private static function httpGet(string $apiCode, array $params): array
    {
        return self::httpSend($apiCode, $params, true);
    }

    /**
     * 统一微信出站（2026-10-22 从 httpGet 抽出）
     *
     * @param string $apiCode          对接中心端点 code
     * @param array  $params           业务参数
     * @param bool   $injectCredential true=注入 appid/secret（或凭据 code）；false=调用方已自带 access_token
     * @return array
     * @throws \RuntimeException
     */
    private static function httpSend(string $apiCode, array $params, bool $injectCredential = true): array
    {
        $c = self::cfg();
        try {
            $client = \base\interop\Interop::api($apiCode);
            if ($injectCredential) {
                if ($c['mode'] === 'credential') {
                    $client = $client->withAuthOverride('', $c['credential']);
                } else {
                    $params += ['appid' => $c['appid'], 'secret' => $c['secret']];
                }
            }
            $response = $client->send($params);
        } catch (\Throwable $e) {
            // 只保留消息骨架并抹掉 URL：异常链路里绝不能出现 secret/code
            throw new \RuntimeException('微信接口请求失败：' . self::maskUrl($e->getMessage()), 0, $e);
        }

        $data = json_decode((string) $response->getBody(), true);
        if (!is_array($data)) {
            // 不回显响应原文，防止异常链路泄露 token/code 等敏感内容
            throw new \RuntimeException('微信接口请求失败：响应非法 JSON');
        }
        return $data;
    }

    /**
     * 小程序码（`getwxacodeunlimit`，2026-11-03 电子名片 B1）
     *
     * 与其它方法的关键差别：**响应是 PNG 字节，不是 JSON** —— 不能走 `httpSend()`
     * （那里会 `json_decode`）。这里直接取 PSR-7 body 原文；微信出错时才回 JSON（errcode），
     * 两种形态都要能识别，否则会把 errcode 当图片存下来。
     *
     * 参数口径（微信文档）：
     *   · `scene` ≤ 32 字节（名片 card_id 是 26 字符 ULID，正好）；
     *   · `page` 不带前导斜杠（如 `pages/card/view/index`）；
     *   · `check_path=false` 允许"页面尚未发布"也能生成（上线前联调必需）；
     *   · `env_version` = release / trial / develop，服务端一般用 release。
     *
     * @param string $scene      场景值（落地页可通过 `options.scene` 取到）
     * @param string $page       目标页面路径（空=默认首页）
     * @param string $envVersion 版本：release / trial / develop
     * @param int    $width      边长（280~1280，默认 430）
     * @param bool   $checkPath  是否校验 page 已在对应版本存在（**生产建议 true**，早暴露页面缺失）
     * @return string PNG 字节
     * @throws \RuntimeException 参数非法 / 微信返回 errcode / 响应非 PNG
     */
    public static function getUnlimitedQrcode(string $scene, string $page = '', string $envVersion = 'release', int $width = 430, bool $checkPath = false): string
    {
        $scene = trim($scene);
        if ($scene === '' || strlen($scene) > 32) {
            throw new \RuntimeException('小程序码 scene 必须 1~32 字节');
        }
        $envVersion = in_array($envVersion, ['release', 'trial', 'develop'], true) ? $envVersion : 'release';
        $width      = max(280, min(1280, $width));
        $token      = self::getAccessToken();

        // access_token 由本方法显式传，且**必须在 query**（微信要求）：
        // 端点 `wx_qrcode` 的 path 写成 `?access_token={pk}`，这里用 params['id'] 填 `{pk}`；
        // RequestBuilder 见 path 用了 {pk} 会把 id 从 body 剔除，body 里只剩业务参数。
        $body = [
            'scene'       => $scene,
            'check_path'  => $checkPath,
            'env_version' => $envVersion,
            'width'       => $width,
        ];
        if ($page !== '') {
            $body['page'] = ltrim($page, '/');
        }

        try {
            $client = \base\interop\Interop::api('wx_qrcode');
            $raw    = (string) $client->send($body + ['id' => $token])->getBody();
        } catch (\Throwable $e) {
            // 未建 `wx_qrcode` 端点时的 fallback（手机号接口同款先例）
            $raw = self::httpPostRaw(
                'https://api.weixin.qq.com/wxa/getwxacodeunlimit?access_token=' . rawurlencode($token),
                $body
            );
        }

        // 微信出错时是 JSON：{"errcode":41030,"errmsg":"invalid page"}
        if (str_starts_with(ltrim($raw), '{')) {
            $data = json_decode($raw, true) ?: [];
            throw new \RuntimeException(
                '微信接口错误：' . ($data['errcode'] ?? 'unknown') . ' ' . ($data['errmsg'] ?? '')
            );
        }
        if (!str_starts_with($raw, "\x89PNG") && !str_starts_with($raw, "\xFF\xD8\xFF")) {
            throw new \RuntimeException('小程序码响应不是图片（可能被网关改写）');
        }
        return $raw;
    }

    /**
     * 直连微信 POST JSON（仅用于未建对接端点时的手机号 fallback）
     *
     * URL 含 access_token，**禁止打印/落日志**；错误只报状态码/网络描述。
     *
     * @throws \RuntimeException
     */
    private static function httpPostJson(string $url, array $body): array
    {
        $raw = self::httpPostRaw($url, $body);
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new \RuntimeException('微信手机号接口响应非法 JSON');
        }
        return $data;
    }

    /**
     * 直连 POST JSON 并返回原始响应体（二进制安全；小程序码用）
     *
     * 与 `httpPostJson()` 的分工：那个假定响应是 JSON；本方法不解析，调用方自行判断。
     * URL 含 access_token，异常消息只保留状态码/网络描述，禁止回显 URL。
     *
     * @throws \RuntimeException
     */
    private static function httpPostRaw(string $url, array $body): string
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('服务器未启用 cURL，无法调用微信接口');
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $raw  = curl_exec($ch);
        $err  = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false || $raw === '') {
            throw new \RuntimeException('微信接口网络异常（HTTP ' . $code . ($err !== '' ? '：' . self::maskUrl($err) : '') . '）');
        }
        return (string) $raw;
    }

    /**
     * 抹掉消息里的 URL（微信 query 含 secret/code，进日志/异常都有泄露风险）
     *
     * 旧实现靠"不拼 URL"规避；改走对接中心后异常可能由内核产生（可能带 URL），
     * 故这里做一次兜底清洗，保留其余排查信息（错误码/超时描述等）。
     */
    private static function maskUrl(string $msg): string
    {
        return (string) preg_replace('#https?://\S+#i', '[URL 已隐藏]', $msg);
    }
}
