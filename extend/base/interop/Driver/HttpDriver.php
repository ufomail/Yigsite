<?php
namespace base\interop\Driver;

use base\interop\Contract\DriverInterface;
use base\interop\Exception\InteropException;
use base\interop\Support\ConcurrencyGate;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJarInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * HTTP(S) 协议驱动（2026-10-08，Interop P0）—— **本体系唯一的出站传输实现**
 *
 * ## 它负责什么 / 不负责什么
 *
 * 负责（**只做传输**）：连接级超时（连接/读取分段）、TLS 校验开关、代理、Cookie 罐、
 * 最小请求间隔（限速）、协议白名单与内网拦截、把网络异常统一成 `InteropException::transport()`。
 *
 * 不负责（交给治理层）：认证注入、签名、映射、成功判定、重试、调用流水 ——
 * 那些是 `ApiClient` 与各 Middleware 的职责，放在这里会让"换驱动"变得不可能（D4）。
 *
 * ## 两个刻意的口径
 *
 *   · **`http_errors = false`**：外部系统的 4xx/5xx 常带业务错误体，抛掉就失去了判定机会；
 *     成败一律由 `ApiClient` 按 `response_schema` 判定（HTTP 200 + 业务错误体也要拦下）。
 *   · **不跟随跳转（默认）**：跟随会把请求带到另一个域名（凭据随之外泄的风险），
 *     由端点行 `follow_redirect` 显式打开。
 *
 * ## 唯一性守卫
 *
 * 新体系内**只有本文件**允许出现 `curl_*` / guzzle 依赖（架构守卫判据，见设计稿 §6.5）；
 * guzzle 自己内部走 curl 属 vendor 行为，不在判据范围内。
 */
class HttpDriver implements DriverInterface
{
    /** 协议白名单默认值（可用 config('my.interop_allowed_schemes') 覆盖） */
    public const DEFAULT_SCHEMES = ['http', 'https'];

    /** 默认 UA：标明来源身份（采集场景的合规要求之一） */
    public const USER_AGENT = 'gtsys-interop/1.0';

    /** @var array 连接级配置（来自 cd_interop_connection 行） */
    protected array $cfg;

    /** @var Client guzzle 客户端（已装配超时/代理/SSL/Cookie） */
    protected Client $client;

    /** @var array<string,float> 限速用：连接键 → 上次发送完成的微秒时间 */
    protected static array $lastSentAt = [];

    /**
     * @param array $connection 连接行（可含 id/base_url/timeout_connect/timeout_read/verify_ssl/proxy/rate_limit_ms）
     * @param CookieJarInterface|null $jar 会话 Cookie 罐（采集用；不传即无状态）
     */
    public function __construct(array $connection = [], ?CookieJarInterface $jar = null)
    {
        $this->cfg = $connection;
        $this->client = new Client($this->guzzleConfig($jar));
    }

    public function protocol(): string
    {
        return 'http';
    }

    public function label(): string
    {
        return 'HTTP(S)';
    }

    public function capabilities(): array
    {
        return [
            'cookie_jar'      => true,
            'stream_body'     => true,
            'follow_redirect' => true,
            'proxy'           => true,
        ];
    }

    /**
     * 发送请求（PSR-18 语义；**非 2xx 不抛**，见类注释）
     *
     * @throws InteropException 协议不允许 / 网络失败（kind=config|transport）
     */
    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->assertUrlAllowed((string) $request->getUri());
        $this->throttle();

        // 并发闸门（P4）：管"同时在途数"——限速管的是"频率"，两者互补，缺一不可。
        // 用 finally 保证归还：异常路径下不归还，槽位会被本进程一直占着（进程退出才由内核释放）。
        $gateKey = (string) ($this->cfg['id'] ?? ($this->cfg['code'] ?? 'default'));
        $slot    = ConcurrencyGate::acquire($gateKey, $this->concurrency(), $this->gateWaitMs());
        try {
            return $this->client->sendRequest($request);
        } catch (GuzzleException $e) {
            // guzzle 的异常消息可能带上游响应片段，故**不回显**原文，只留类名与短因
            throw InteropException::transport(
                'HTTP 请求失败（' . (new \ReflectionClass($e))->getShortName() . '）',
                $e
            );
        } catch (\Throwable $e) {
            throw InteropException::transport('HTTP 请求失败（' . $e->getMessage() . '）', $e);
        } finally {
            ConcurrencyGate::release($gateKey, $slot);
        }
    }

    /** 并发上限（`cd_interop_connection.concurrency`；≤0 或未配 = 不限） */
    protected function concurrency(): int
    {
        return max(0, (int) ($this->cfg['concurrency'] ?? 0));
    }

    /** 闸门等待上限（毫秒）：未配则**不等待**（拿不到就抛，宁可让调用方看见"并发满"） */
    protected function gateWaitMs(): int
    {
        return max(0, (int) ($this->cfg['gate_wait_ms'] ?? 0));
    }

    /**
     * 构造 guzzle 配置（分段超时是 P0 的关键补强：旧体系只有总超时，没有连接超时）
     */
    protected function guzzleConfig(?CookieJarInterface $jar): array
    {
        $read    = max(1, (int) ($this->cfg['timeout_read'] ?? 15));
        $connect = max(1, (int) ($this->cfg['timeout_connect'] ?? 5));
        $proxy   = trim((string) ($this->cfg['proxy'] ?? ''));

        $cfg = [
            'timeout'         => $read,
            'connect_timeout' => min($connect, $read),   // 连接超时不该超过总超时
            'verify'          => $this->resolveVerify(),
            'http_errors'     => false,                  // 自行判定（见类注释）
            'allow_redirects' => false,                  // 默认不跟随
            'headers'         => ['User-Agent' => self::USER_AGENT],
        ];
        if ($proxy !== '') {
            $cfg['proxy'] = $proxy;
        }
        if ($jar !== null) {
            $cfg['cookies'] = $jar;
        }

        return $cfg;
    }

    /**
     * TLS 校验口径（2026-11-26 补）
     *
     * 返回 `true`（用系统默认 CA）、`false`（连接行 verify_ssl=0 显式关闭）或**证书包路径**。
     *
     * 为什么需要第三条：Windows 官方 PHP 包**不带** CA 包，`curl.cainfo`/`openssl.cafile`
     * 也默认留空 → 任何 https 请求都是 `cURL error 60: unable to get local issuer certificate`，
     * 而表面症状是"凭据正确但换不到令牌"（2026-11-26 实测：企业微信 gettoken 就撞在这）。
     * 正确处置是**装 CA 包**而不是把 verify_ssl 关掉（关掉等于放弃中间人校验）。
     *
     * @return bool|string
     */
    protected function resolveVerify()
    {
        if (!(bool) ($this->cfg['verify_ssl'] ?? true)) {
            return false;
        }
        $ca = trim((string) config('my.interop_ca_bundle', ''));
        // 配了但文件不存在时仍按系统默认走（不静默降级成 false —— 那会悄悄关掉校验）
        return ($ca !== '' && is_file($ca)) ? $ca : true;
    }

    /**
     * URL 安全闸门（协议白名单 + 可选内网拦截）
     *
     * 为什么必须有：curl 原生支持 `file://` / `gopher://` / `smb://` 等协议（本机 curl 8.12.1 实测），
     * 而 `path` 是可以配的 —— 没有白名单就等于给"能配接口的人"开了读服务器任意文件的口子。
     *
     * @throws InteropException::config
     */
    protected function assertUrlAllowed(string $url): void
    {
        // 判据统一收敛到 `UrlGuard`（协议白名单 + 内网/保留地址）：包下载（PackageService）等
        // "也要拉外部资源"的地方共用同一份实现，避免两处判据各自漂移
        // （2026-10-10 抽公共类，行为与本方法原实现**逐字等价**：文案与判定顺序都一样）。
        //
        // 2026-11-22（IT-20261122-01-C）：**默认拦截内网**——原先 `!config('my.interop_block_private')`
        // 在配置缺失时得到 true（放行），等于闸门默认全开；现改为缺省拦截，
        // 本机桩服务走 my.interop_allow_hosts 显式白名单，不再靠关总闸。
        $blockPrivate = filter_var(config('my.interop_block_private', true), FILTER_VALIDATE_BOOLEAN);
        $allowHosts   = array_filter(array_map('trim', explode(',', (string) config('my.interop_allow_hosts', ''))));
        $host         = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host !== '' && in_array($host, array_map('strtolower', $allowHosts), true)) {
            $blockPrivate = false;
        }
        \base\interop\Support\UrlGuard::assertAllowed($url, !$blockPrivate);
    }

    /**
     * 最小请求间隔（限速）
     *
     * 采集场景的合规要求之一：同一连接上的相邻请求至少间隔 `rate_limit_ms` 毫秒。
     * 状态按**连接键**存在静态属性里 —— 同进程内的连续调用（如一轮采集的几十个请求）才有效；
     * 跨进程不限速（那要靠调度侧，见设计稿 §7"不做常驻"）。
     */
    protected function throttle(): void
    {
        $ms = (int) ($this->cfg['rate_limit_ms'] ?? 0);
        if ($ms <= 0) {
            return;
        }
        $key  = (string) ($this->cfg['id'] ?? '') ?: (string) ($this->cfg['base_url'] ?? 'default');
        $now  = microtime(true);
        $last = self::$lastSentAt[$key] ?? 0.0;
        $wait = ($last + $ms / 1000) - $now;
        if ($wait > 0) {
            usleep((int) round($wait * 1000000));
        }
        self::$lastSentAt[$key] = microtime(true);
    }

    /** 清空限速状态（测试收尾用） */
    public static function resetThrottle(): void
    {
        self::$lastSentAt = [];
    }
}
