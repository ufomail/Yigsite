<?php
namespace base\interop\Api;

use base\interop\Auth\AuthFactory;
use base\interop\Auth\AuthStrategyInterface;
use base\interop\Contract\DriverInterface;
use base\interop\Driver\HttpDriver;
use base\interop\Exception\InteropException;
use base\interop\Mapping\DataMapper;
use base\interop\Signer\SignerFactory;
use base\interop\Support\CallLog;
use data\model\InteropAuth;
use data\model\InteropCredential;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * 接口调用客户端（2026-10-08，Interop P0）—— **治理链的唯一编排点**
 *
 * ## 一次调用的完整流程
 *
 * ```
 * ① 装配请求   RequestBuilder 按 request_schema（{pk} 占位 / body_type 决定体形态）
 * ② 认证注入   InjectAuth（凭据由 Vault 统一解析 —— 没有"字符串引用没人解析"的缺口）
 * ③ 请求映射   DataMapper.request_rules
 * ④ 传输       DriverInterface（默认 HttpDriver：分段超时/TLS/代理/限速/协议闸门）
 * ⑤ 重试       仅幂等方法（GET/HEAD）且仅传输错；线性退避 200ms×n
 * ⑥ 成败判定   response_schema：HTTP 状态码 + **业务码**（HTTP 200 + 业务错误体必须拦下）
 * ⑦ 响应映射   DataMapper.response_rules + data_key 提取
 * ⑧ 观测       每条路径都落 cd_interop_log（不落 payload 与凭据）
 * ```
 *
 * ## 为什么不把中间件塞进 guzzle 的 HandlerStack
 *
 * HandlerStack 是 guzzle 的实现细节：一旦依赖它，换驱动（D4）就得重写治理链。
 * 这里用**普通 PHP 编排**，每一步都是可单独测试的纯函数式调用。
 *
 * ## 失败口径
 *
 * 一切失败抛 `InteropException`（分型见该类注释）→ 调用方转 `status=01`，
 * **绝不 500、绝不静默返回空数据**（"失败伪装成成功"是旧体系最贵的坑）。
 */
final class ApiClient
{
    /** 单次重试的退避基准（毫秒） */
    public const RETRY_BACKOFF_MS = 200;

    private ApiDefinition $def;
    private DriverInterface $driver;

    /**
     * 调试用覆盖：`['auth' => 认证id/code, 'credential' => 凭据id/code]`（空串=沿用接口自带）
     *
     * 只影响**本客户端实例的这一次调用** —— 生产调用不设置它就是原行为；
     * 用途见 `withAuthOverride()`。
     */
    private ?array $authOverride = null;

    /**
     * 本实例是否**绕过结果缓存**（2026-10-29）
     *
     * 默认 false = 按接口元数据决定（`cache_enabled=1` 且 GET/HEAD 才走缓存）；
     * `withoutCache()` 置 true = 强制真实请求 —— **调试/试调路径一律置 true**：
     * 调试的意义就是看对方真实返回，命中缓存会让人误判"接口正常"。
     */
    private bool $cacheOff = false;

    private function __construct(ApiDefinition $def, DriverInterface $driver)
    {
        $this->def    = $def;
        $this->driver = $driver;
    }

    /**
     * 调试：本次调用**改用另一套认证 / 凭据**（2026-10-10 加，供「接入工作台」切换调试）
     *
     * 场景：同一个接口在切认证、换凭据时需要逐一对拍（"换一套认证能不能通"是最常见的联调问题），
     * 而认证行本身是按接口固定的 —— 总不能为了试一次就去改接口元数据（改完还得改回来）。
     *
     * 实现要点：**只替换认证行数组**。凭据值仍由策略内部按 `credential_id` 现取（`Vault::resolve`），
     * 所以换凭据 = 改写该行的 `credential_id`，不需要碰 Vault、也不需要动接口定义。
     *
     * @param string $authRef       认证方式 id 或 code
     * @param string $credentialRef 凭据 id 或 code（该认证自带的凭据不满足时用）
     */
    public function withAuthOverride(string $authRef = '', string $credentialRef = ''): self
    {
        $this->authOverride = ['auth' => trim($authRef), 'credential' => trim($credentialRef)];

        return $this;
    }

    /**
     * 本实例**绕过结果缓存**（2026-10-29）
     *
     * 只有 `call()` 消费它（`raw()` / `send()` 本来就直连底层，不缓存）；
     * 调试台、快速试调、批量试调、`Interop::replay()` 都该用 —— "试调看到的是缓存"是最坏结果。
     */
    public function withoutCache(): self
    {
        $this->cacheOff = true;

        return $this;
    }

    /** 本实例当前是否会被缓存（供上层判断"这次调用要不要提示已读缓存"） */
    public function cacheActive(): bool
    {
        return !$this->cacheOff && $this->def->cacheEnabled();
    }

    /** 本次调用的缓存键（未启用缓存时也返回键，便于运维定位/手动清理） */
    public function cacheKey(array $params = [], ?string $rawBody = null): string
    {
        return \base\interop\Support\ResponseCache::key($this->def, $params, $rawBody);
    }

    /**
     * 本次生效的认证行：覆盖优先，读法与校验口径与 `ApiDefinition::find()` 保持一致
     *
     * 为什么不静默兜底：调试台"以为换了认证、其实还是原来那套"是最坏结果（结论会指向错误方向），
     * 故 id/code 找不到、或行已停用，一律**报错**而不是回退。
     */
    private function effectiveAuth(): array
    {
        $auth = $this->def->auth;
        if ($this->authOverride === null) {
            return $auth;
        }

        $authRef = $this->authOverride['auth'];
        $credRef = $this->authOverride['credential'];

        if ($authRef !== '') {
            $row = InteropAuth::where('id', $authRef)->whereNull('delete_time')->find()
                ?: InteropAuth::where('code', $authRef)->whereNull('delete_time')->find();
            if (!$row) {
                throw InteropException::config('调试指定的认证方式不存在或已删除：' . $authRef);
            }
            if ((int) ($row['status'] ?? 1) === 0) {
                throw InteropException::config('调试指定的认证方式已停用：' . (string) $row['name']);
            }
            $auth = $row->toArray();
        }

        if ($credRef !== '') {
            if ($auth === []) {
                throw InteropException::config('指定了调试凭据，但该接口没有认证方式可挂载（先选一个认证方式）');
            }
            $cred = InteropCredential::where('id', $credRef)->whereNull('delete_time')->find()
                ?: InteropCredential::where('code', $credRef)->whereNull('delete_time')->find();
            if (!$cred) {
                throw InteropException::config('调试指定的凭据不存在或已删除：' . $credRef);
            }
            if ((int) ($cred['status'] ?? 1) === 0) {
                throw InteropException::config('调试指定的凭据已停用：' . (string) $cred['name']);
            }
            $auth['credential_id'] = (string) $cred['id'];
        }

        return $auth;
    }

    /** 按接口 code/id 装配（可注入自定义驱动：测试替身或未来协议） */
    public static function for(string $codeOrId, ?DriverInterface $driver = null): self
    {
        $def = ApiDefinition::find($codeOrId);
        return new self($def, $driver ?? new HttpDriver($def->connection));
    }

    public function definition(): ApiDefinition
    {
        return $this->def;
    }

    /**
     * 调用并返回**解码后的数据**（数组）
     *
     * @param array      $params 入参（含 `id` 时用于 `{pk}`）
     * @param array|null $body   额外业务体：非 null 时以 JSON 作为请求体（对齐旧体系 call 第三参）
     * @throws InteropException
     */
    public function call(array $params = [], ?array $body = null): array
    {
        $rawBody = $body === null ? null : (string) json_encode($body, JSON_UNESCAPED_UNICODE);

        // 结果缓存（2026-10-29）：命中即返回，**不打对方接口、也不落 cd_interop_log 流水**
        // （没有真实请求就没有流水，这是对的：否则观测面会被"缓存命中"灌满）。
        // 只缓存成功解码的结果 —— 异常在缓存写入之前就抛出去了，故"一次失败被永久记住"不会发生。
        $cacheKey = null;
        if ($this->cacheActive()) {
            $cacheKey = $this->cacheKey($params, $rawBody);
            $hit = \base\interop\Support\ResponseCache::get($cacheKey);
            if ($hit !== null) {
                return $hit;
            }
        }

        $data = $this->decode($this->send($params, $rawBody));

        if ($cacheKey !== null) {
            \base\interop\Support\ResponseCache::put($cacheKey, $data, $this->def->cacheTtl());
        }

        return $data;
    }

    /**
     * 调用并返回**原始响应体**
     *
     * @throws InteropException
     */
    public function raw(array $params = [], ?string $rawBody = null, array $extraHeaders = []): string
    {
        return (string) $this->send($params, $rawBody, $extraHeaders)->getBody();
    }

    /**
     * 发送（返回 PSR-7 响应；成败判定不在此处 —— 见 {@see decode()}）
     *
     * @throws InteropException
     */
    public function send(array $params = [], ?string $rawBody = null, array $extraHeaders = []): ResponseInterface
    {
        $start = microtime(true);
        $stage = 'api';

        // ① 装配（`$extraHeaders` 供 `body_type=raw` 场景带自定义头 —— 如 multipart 的 boundary；
        //    内核只在**没有** Content-Type 时才补默认，故这里的头会原样生效）
        $request = RequestBuilder::build($this->def, $params, $rawBody, $extraHeaders);

        // ② 认证（auth 为空 = 匿名；策略按 kind 分派，未知 kind fail-closed）
        //    认证行经 effectiveAuth()：调试台可临时换认证/凭据（未设置覆盖时即接口自带那套）
        $effectiveAuth = $this->effectiveAuth();
        $strategy = null;
        if ($effectiveAuth !== []) {
            $strategy = AuthFactory::make($effectiveAuth, $this->def->connection);
            $request  = $strategy->apply($request);
        }

        // ③ 请求映射（位置在 {pk} 取值之后 —— RequestBuilder 已完成取值）
        $reqRules = $this->def->requestRules();
        if ($reqRules !== []) {
            $params  = DataMapper::apply($reqRules, $params);
            $request = RequestBuilder::build($this->def, $params, $rawBody, $extraHeaders);
            if ($strategy !== null) {
                $request = $strategy->apply($request);   // 重建后认证头需重新注入
            }
        }

        // ④ 签名（stage=call；未配 signer 则一个分支都不进）
        $request = $this->applySigner($request, $params, $rawBody, 'call');

        // ⑤⑥ 传输 + 重试（仅幂等方法、仅传输错；认证失效的重试由 afterResponse 单独处理，最多一次）
        $attempts = $this->def->idempotent() ? $this->def->retry() + 1 : 1;
        $last     = null;

        for ($i = 0; $i < $attempts; $i++) {
            try {
                $response = $this->driver->sendRequest($request);

                // 认证失效（401/403、302 跳登录页…）→ 策略重登/重取令牌 → **只重试一次**
                if ($strategy !== null) {
                    $retry = $strategy->afterResponse($request, $response);
                    if ($retry !== null) {
                        $request  = $retry;
                        $response = $this->driver->sendRequest($request);
                    }
                }

                CallLog::write([
                    'connection_id' => (string) ($this->def->connection['id'] ?? ''),
                    'api_id'        => $this->def->id(),
                    'stage'         => $stage,
                    'method'        => $this->def->method(),
                    'url'           => (string) $request->getUri(),
                    'http_code'     => $response->getStatusCode(),
                    'ms'            => (int) round((microtime(true) - $start) * 1000),
                    'ok'            => $response->getStatusCode() >= 200 && $response->getStatusCode() < 300 ? 1 : 0,
                    'error'         => '',
                ]);
                return $response;
            } catch (InteropException $e) {
                $last = $e;
                if (!$e->retryable() || $i >= $attempts - 1) {
                    break;
                }
                usleep(self::RETRY_BACKOFF_MS * 1000 * ($i + 1));
            }
        }

        CallLog::write([
            'connection_id' => (string) ($this->def->connection['id'] ?? ''),
            'api_id'        => $this->def->id(),
            'stage'         => $stage,
            'method'        => $this->def->method(),
            'url'           => (string) $request->getUri(),
            'http_code'     => 0,
            'ms'            => (int) round((microtime(true) - $start) * 1000),
            'ok'            => 0,
            'error'         => $last instanceof InteropException ? $last->getMessage() : '未知失败',
        ]);
        throw $last ?? InteropException::transport('请求失败（未捕获到具体原因）');
    }

    /**
     * 应用签名器（未配 signer_id 时**一个分支都不进** —— 零 churn）
     *
     * 签名器拿到的 `params` 是**原始入参**（不是从请求里反解的），因为有些厂商的签名原文
     * 就是"客户端提交的原始字段"；返回的 `params` 视为**整体替换**，故重建请求后
     * 认证与映射需重新施加（重建会丢掉头与 query）。
     *
     * @param array       $params  当前入参
     * @param string|null $rawBody 原始请求体
     * @param string      $stage   `call` | `token`
     */
    protected function applySigner(RequestInterface $request, array $params, ?string $rawBody, string $stage): RequestInterface
    {
        if ($this->def->signer === []) {
            return $request;
        }
        $signer = SignerFactory::make($this->def->signer);
        $ctx    = [
            'api'        => $this->def->api,
            'auth'       => $this->def->auth,
            'connection' => $this->def->connection,
            'api_code'   => $this->def->code(),
            'stage'      => $stage,
            'url'        => (string) $request->getUri(),
            'method'     => $request->getMethod(),
            'params'     => $params,
            'headers'    => self::headerLines($request),
            'body'       => $rawBody,
            'token'      => '',   // P1：令牌明文不传给签名器（签名器需要时用 cred: 引用自行取）
            'timeout'    => $this->def->timeoutRead(),
            'http'       => $this->driver,
            // ★ 兼容**从旧体系迁来的签名器**（2026-10-09 实测定位）：
            // 旧引擎传的是 `transport`（curl 风格闭包 `fn($url,$opts)=>[code,raw]`），
            // 而 `KingdeeSigner` 正是靠它发**第一跳**（换 appKey/appSecret）。新内核此前只给 `http`（PSR-18），
            // → 金蝶签名器抛「缺少传输闭包」→ **金蝶在新体系下完全无法工作**。
            // 这里按旧契约补上，但**内部仍走 HttpDriver**（不自己 curl，保持"传输唯一"架构约束）。
            'transport'  => self::legacyTransport($this->driver),
        ];

        $override = $signer->sign($ctx);
        if (!is_array($override) || $override === []) {
            return $request;
        }

        // ① params 整体替换 → 重建请求（重建后认证要重新注入）
        if (isset($override['params']) && is_array($override['params'])) {
            $params  = $override['params'];
            $request = RequestBuilder::build($this->def, $params, $rawBody);
            if ($this->def->auth !== []) {
                $request = AuthFactory::make($this->def->auth, $this->def->connection)->apply($request);
            }
        }

        // ② URL / 方法 / 原始体覆盖
        if (isset($override['url']) && trim((string) $override['url']) !== '') {
            $request = $request->withUri(new Uri((string) $override['url']));
        }
        if (isset($override['method']) && trim((string) $override['method']) !== '') {
            $request = $request->withMethod(strtoupper(trim((string) $override['method'])));
        }
        if (isset($override['body'])) {
            $request = $request->withBody(Utils::streamFor((string) $override['body']));
        }

        // ③ headers **追加**（同名以签名器为准）
        foreach ((array) ($override['headers'] ?? []) as $line) {
            $pos = strpos((string) $line, ':');
            if ($pos !== false && $pos > 0) {
                $request = $request->withHeader(trim(substr((string) $line, 0, $pos)), trim(substr((string) $line, $pos + 1)));
            }
        }

        return $request;
    }

    /**
     * 从 PSR-7 请求取请求头（还原成 `['K: V']` 形态，与签名器契约一致）
     *
     * @return string[]
     */
    /**
     * 把「能发 PSR-7 请求的客户端」适配成**旧签名器的 `transport` 契约**（2026-10-09 实测定位后补）
     *
     * 旧契约：`fn(string $url, array $curlOpts): array{0:int,1:string}` —— 签名器传的是 **curl 选项数组**。
     * 旧引擎用 `hookTransport()` 提供它；而新内核此前只给 `http`（PSR-18），
     * 于是 `KingdeeSigner` 抛「缺少传输闭包」→ **金蝶在新体系下完全无法工作**（不只换令牌，业务请求同样挂）。
     *
     * 只翻译签名器实际会用到的选项（方法 / 头 / 体），其余**忽略而不抛错**
     * （以免旧签名器加个新选项就整体不可用）；请求**仍由传入的 client 发**，
     * 保持"传输唯一"架构约束 —— 限速、并发闸门、代理、TLS、分段超时都还在那一层。
     *
     * ⚠ 参数**不限定类型**：`ApiClient` 用的是 `DriverInterface`，`OAuth2Auth` 用的是 PSR-18
     * `ClientInterface`，两者都提供 `sendRequest(RequestInterface): ResponseInterface`。
     */
    public static function legacyTransport(object $http): callable
    {
        return static function (string $url, array $opts) use ($http): array {
            $headers = [];
            foreach ((array) ($opts[CURLOPT_HTTPHEADER] ?? []) as $line) {
                $pos = strpos((string) $line, ':');
                if ($pos !== false && $pos > 0) {
                    $headers[trim(substr((string) $line, 0, $pos))] = trim(substr((string) $line, $pos + 1));
                }
            }
            $method = self::methodFromCurlOpts($opts);
            $body   = isset($opts[CURLOPT_POSTFIELDS]) ? (string) $opts[CURLOPT_POSTFIELDS] : null;

            $resp = $http->sendRequest(new Request($method, $url, $headers, $body));

            return [$resp->getStatusCode(), (string) $resp->getBody()];
        };
    }

    /**
     * 从旧 curl 选项数组判定 HTTP 方法（**两处 transport 桥接的唯一口径**）
     *
     * ⚠ 必须**同时**认 `CURLOPT_CUSTOMREQUEST` 与 `CURLOPT_POST`：金蝶云星辰第一跳
     * （`push_app_authorize` 换 appKey/appSecret）**只设 `CURLOPT_POST`** 且无请求体，
     * 只认 CUSTOMREQUEST 的桥接会把它译成 GET → 金蝶网关回
     * `HTTP 519 / errcode=5002「Method not allowed[GW]」`
     * （2026-10-09 真机实测：同一套签名头 POST → 200、GET → 519）。
     *
     * @param array $curlOpts 旧签名器传入的 curl 选项数组
     */
    public static function methodFromCurlOpts(array $curlOpts): string
    {
        $custom = trim((string) ($curlOpts[CURLOPT_CUSTOMREQUEST] ?? ''));
        if ($custom !== '') {
            return strtoupper($custom);
        }
        return !empty($curlOpts[CURLOPT_POST]) ? 'POST' : 'GET';
    }

    /**
     * 从错误响应体里**只提取厂商错误字段**（errcode/description 等），拼成一句可读提示
     *
     * 为什么只认字段名、不回显整段 body：错误消息会进 `last_test` 履历、日志与界面，
     * 整段 body 可能带业务数据甚至令牌（换令牌链路另有"不回显响应体"的明确口径）。
     * 实测收益（2026-10-09）：金蝶的**必填校验 / 元数据不存在 / 字段类型不符**等原因
     * 全在这些字段里（「请填写"供应商"」「基本单位不允许为空」「invalid value for string type」），
     * 丢掉它只剩一个 HTTP 码，排障要多写一轮原始探针。
     */
    protected static function errorHint(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '' || !str_starts_with($raw, '{')) {
            return '';   // 非 JSON（HTML/纯文本）一律不带，避免把无关内容灌进履历
        }
        $j = json_decode($raw, true);
        if (!is_array($j)) {
            return '';
        }
        $parts = [];
        foreach (['errcode', 'code', 'error_code'] as $k) {
            if (isset($j[$k]) && is_scalar($j[$k])) {
                $parts[] = 'errcode=' . $j[$k];
                break;
            }
        }
        foreach (['description', 'description_cn', 'message', 'msg', 'error_description', 'error'] as $k) {
            $v = $j[$k] ?? null;
            if (!is_string($v) || trim($v) === '') {
                continue;
            }
            $v = trim($v);
            // 金蝶常见"套娃"形态：外层 description 本身又是一段 JSON（内层才有中文原因）→ 再解一层
            if (str_starts_with($v, '{') && is_array($inner = json_decode($v, true))) {
                $v = trim((string) ($inner['description'] ?? $inner['message'] ?? $inner['msg'] ?? $v));
            }
            $parts[] = mb_substr($v, 0, 160);
            break;
        }
        return $parts === [] ? '' : '（' . implode('：', $parts) . '）';
    }

    protected static function headerLines(RequestInterface $request): array
    {
        $out = [];
        foreach ($request->getHeaders() as $name => $values) {
            foreach ($values as $v) {
                $out[] = $name . ': ' . $v;
            }
        }
        return $out;
    }

    /**
     * 业务成败判定（2026-11-18 从 `decode()` 抽出，供直接单测）
     *
     * ## 为什么把它抽出来
     *
     * 原逻辑内嵌在 `decode()` 里，而 `decode()` 必须先拿到一个 `ApiClient`（要查库装配定义）——
     * 于是"业务码判错"这类最该被锁死的规则反而没有单测。抽成纯函数后，
     * 一份 `response_schema` + 一份响应数组就能直接判，不碰库、不发请求。
     *
     * ## 三种判据（按顺序，任一命中即失败）
     *
     * | 键 | 语义 | 典型场景 |
     * |----|------|----------|
     * | `fail_key` | 该路径**存在且非空**即判失败 | HTTP 200 + 错误信封（金蝶星空 `{"actionname":"ShowErrMsg"}`） |
     * | `code_key` + `ok_value` | 业务码**不等于** `ok_value` 即失败（字段缺失也算失败） | 常规 `{"code":0}` 类接口 |
     * | `only_if_present` | 与 `code_key` 搭配：**业务码字段缺失时不判失败** | 成功返回数组、失败才返回状态对象的接口（`ExecuteBillQuery`） |
     *
     * `msg_key` / `fail_msg_key` 分别取两类失败的提示文案；取值失败只丢文案，不丢判定。
     *
     * @param array $schema 出参声明（`cd_interop_api.response_schema` 解析后的数组）
     * @param array $data   已解码的响应体
     * @return string|null 失败描述（**已含**"业务失败"字样）；null = 通过
     */
    public static function judgeError(array $schema, array $data): ?string
    {
        $err = is_array($schema['error'] ?? null) ? $schema['error'] : [];
        if ($err === []) {
            return null;
        }

        // ① 失败哨兵：某路径存在且非空 = 失败。专治"成功是数据、失败是另一种信封"的厂商
        //    （金蝶星空错误信封固定带 `actionname`，成功响应里没有这个键）
        $failKey = trim((string) ($err['fail_key'] ?? ''));
        if ($failKey !== '') {
            $flag = DataMapper::pick($data, $failKey);
            if (!self::blank($flag)) {
                $msg = self::pickMessage($data, (string) ($err['fail_msg_key'] ?? ($err['msg_key'] ?? '')));
                return '业务失败（' . $failKey . '=' . (is_scalar($flag) ? (string) $flag : '…') . '）'
                    . ($msg !== '' ? '：' . mb_substr($msg, 0, 200) : '');
            }
        }

        // ② 业务码
        $codeKey = trim((string) ($err['code_key'] ?? ''));
        if ($codeKey === '') {
            return null;
        }
        $codeVal = DataMapper::pick($data, $codeKey);
        if ($codeVal === null && !empty($err['only_if_present'])) {
            // 约定"该字段只在失败时才出现"：缺失即视为通过（成功形态里本就没有它）
            return null;
        }
        $okVal = $err['ok_value'] ?? 0;
        $isOk  = $codeVal === null
            ? false                                   // 约定的业务码键不存在 = 响应形状不对
            : (string) $codeVal === (string) $okVal;
        if ($isOk) {
            return null;
        }

        $msg = self::pickMessage($data, (string) ($err['msg_key'] ?? ''));
        return '业务失败'
            . ($codeVal !== null ? "（{$codeKey}={$codeVal}）" : '（响应缺少业务码字段）')
            . ($msg !== '' ? '：' . mb_substr($msg, 0, 200) : '');
    }

    /** 取错误文案（路径为空或取不到 → 空串；不因为少个文案就改变成败判定） */
    private static function pickMessage(array $data, string $key): string
    {
        $key = trim($key);
        if ($key === '') {
            return '';
        }
        $val = DataMapper::pick($data, $key);
        return is_scalar($val) ? trim((string) $val) : '';
    }

    /**
     * "空"的口径：null / 空串 / false / 空数组 —— 用于 {@see judgeError()} 的哨兵判定
     *
     * 为什么把 `false` 也算空：`{"success":false}` 这类布尔标记，语义是"没有失败标记"，
     * 把它当失败会让"成功也带一个 false 字段"的接口全部误判。
     */
    private static function blank(mixed $v): bool
    {
        return $v === null || $v === '' || $v === false || $v === [];
    }

    /**
     * 解码 + 成败判定 + 响应映射
     *
     * @throws InteropException business（HTTP 非 2xx / 业务码失败）/ config（响应不是合法 JSON）
     */
    public function decode(ResponseInterface $response): array
    {
        $code = $response->getStatusCode();
        $raw  = (string) $response->getBody();
        $type = $this->def->responseType();

        // ① HTTP 层
        if ($code < 200 || $code >= 300) {
            throw InteropException::business(
                "接口「{$this->def->code()}」调用失败：HTTP {$code}" . self::errorHint($raw)
            );
        }

        // ② 解析
        $data = [];
        if ($type === 'json') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $data = $decoded;
            } elseif ($raw !== '') {
                // 声明 json 却回了非 JSON：不静默吞（那会让下游拿到空数组还以为成功）
                throw InteropException::business(
                    "接口「{$this->def->code()}」响应不是合法 JSON（前 120 字节：" . mb_substr($raw, 0, 120) . '）'
                );
            }
        } else {
            $data = ['raw' => $raw];
        }

        // ③ 业务成败判定（HTTP 200 里塞错误体是外部接口的常态，必须拦下）
        $schema  = $this->def->responseSchema();
        $verdict = self::judgeError($schema, $data);
        if ($verdict !== null) {
            throw InteropException::business("接口「{$this->def->code()}」{$verdict}");
        }

        // ④ data_key 提取（把响应里的数据段摘出来）
        $dataKey = trim((string) ($schema['data_key'] ?? ''));
        if ($dataKey !== '') {
            $picked = DataMapper::pick($data, $dataKey);
            $data   = is_array($picked) ? $picked : ['data' => $picked];
        }

        // ⑤ 响应映射
        $respRules = $this->def->responseRules();
        if ($respRules !== []) {
            $data = DataMapper::apply($respRules, $data);
        }

        return $data;
    }
}
