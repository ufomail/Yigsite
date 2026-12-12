<?php
namespace base\collect;

use base\collect\Contract\SiteHookInterface;
use base\interop\Exception\InteropException;
use data\model\CollectSite;
use data\model\InteropAuth;
use data\model\InteropConnection;

/**
 * 采集站点值对象（2026-10-08，Interop P2）
 *
 * 一次装配站点所需的全部信息：站点本体 + 内核连接（基址/超时/限速/代理）+ 可选认证 + 可选钩子。
 * 与内核 `ApiDefinition` 同范式：**校验在这里一次做完**，之后跑流程不再碰库。
 *
 * ## 钩子 fail-closed
 *
 * `hook_class` 非空时：类不存在 / 未实现 {@see SiteHookInterface} → **直接抛**。
 * 绝不静默降级为"纯配置化"——那会让"钩子明明配了却没生效"变成悬案（与签名器同口径）。
 */
final class SiteDefinition
{
    /** @var array 站点行 */
    public array $site;

    /** @var array 连接行（内核 cd_interop_connection） */
    public array $connection;

    /** @var array 认证行（内核 cd_interop_auth；可空数组 = 无需登录） */
    public array $auth;

    /** @var SiteHookInterface|null 站点钩子（无 hook_class 时为 null） */
    public ?SiteHookInterface $hook;

    private function __construct(array $site, array $connection, array $auth, ?SiteHookInterface $hook)
    {
        $this->site       = $site;
        $this->connection = $connection;
        $this->auth       = $auth;
        $this->hook       = $hook;
    }

    /**
     * 按 code 或 id 装配
     *
     * @throws InteropException 站点/连接不存在或停用、钩子类不可用
     */
    public static function find(string $codeOrId): self
    {
        $codeOrId = trim($codeOrId);
        if ($codeOrId === '') {
            throw InteropException::config('站点标识为空');
        }

        $site = CollectSite::where('id', $codeOrId)->whereNull('delete_time')->find()
            ?: CollectSite::where('code', $codeOrId)->whereNull('delete_time')->find();
        if (!$site) {
            throw InteropException::config("采集站点「{$codeOrId}」不存在或已删除");
        }
        if ((int) ($site['status'] ?? 1) === 0) {
            throw InteropException::config('采集站点「' . (string) $site['name'] . '」已停用');
        }
        $siteArr = $site->toArray();

        // 连接（硬依赖：基址/超时/限速/代理都在内核）
        $conn = InteropConnection::where('id', (string) $siteArr['connection_id'])->whereNull('delete_time')->find();
        if (!$conn) {
            throw InteropException::config('站点「' . (string) $siteArr['name'] . '」引用的连接不存在或已删除');
        }
        if ((int) ($conn['status'] ?? 1) === 0) {
            throw InteropException::config('连接「' . (string) $conn['name'] . '」已停用');
        }

        // 认证（可空 = 无需登录）
        $auth = [];
        $authId = trim((string) ($siteArr['auth_id'] ?? ''));
        if ($authId !== '') {
            $row = InteropAuth::where('id', $authId)->whereNull('delete_time')->find();
            if (!$row) {
                throw InteropException::config('站点「' . (string) $siteArr['name'] . '」引用的认证不存在或已删除');
            }
            if ((int) ($row['status'] ?? 1) === 0) {
                throw InteropException::config('认证「' . (string) $row['name'] . '」已停用');
            }
            $auth = $row->toArray();
        }

        return new self($siteArr, $conn->toArray(), $auth, self::resolveHook((string) ($siteArr['hook_class'] ?? '')));
    }

    /**
     * 解析钩子类（fail-closed）
     *
     * @throws InteropException 类不存在 / 未实现接口
     */
    private static function resolveHook(string $class): ?SiteHookInterface
    {
        $class = trim($class);
        if ($class === '') {
            return null;   // 纯配置化站点
        }
        if (!class_exists($class)) {
            throw InteropException::config("站点钩子类不存在：{$class}");
        }
        $obj = new $class();
        if (!$obj instanceof SiteHookInterface) {
            throw InteropException::config("站点钩子类未实现 SiteHookInterface：{$class}");
        }
        return $obj;
    }

    public function id(): string
    {
        return (string) $this->site['id'];
    }

    public function code(): string
    {
        return (string) $this->site['code'];
    }

    public function name(): string
    {
        return (string) $this->site['name'];
    }

    /** 页面编码（默认 utf-8；GBK 站点由调用方转码后交给 Extractor） */
    public function charset(): string
    {
        $cs = strtolower(trim((string) ($this->site['charset'] ?? '')));
        return $cs !== '' ? $cs : 'utf-8';
    }

    /** 单次采集最大翻页数（防跑飞；最小 1） */
    public function maxPages(): int
    {
        return max(1, (int) ($this->site['max_pages'] ?? 10));
    }

    public function baseUrl(): string
    {
        return trim((string) ($this->connection['base_url'] ?? ''));
    }

    /** 是否需要登录 */
    public function needsAuth(): bool
    {
        return $this->auth !== [];
    }

    /** 连接级限速（毫秒；0 = 不限速） */
    public function rateLimitMs(): int
    {
        return max(0, (int) ($this->connection['rate_limit_ms'] ?? 0));
    }

    /**
     * 相对 URL 补全（抽到的 `href` 多为相对路径）
     */
    public function absolute(string $url): string
    {
        $url = trim($url);
        if ($url === '' || preg_match('#^https?://#i', $url)) {
            return $url;
        }
        $base = $this->baseUrl();
        if ($base === '') {
            return $url;
        }
        if (str_starts_with($url, '/')) {
            $parts = parse_url($base);
            $origin = ($parts['scheme'] ?? 'http') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
            return $origin . $url;
        }
        return rtrim($base, '/') . '/' . ltrim($url, '/');
    }

    /** 钩子上下文的基础部分（各钩子调用点按需合并更多键） */
    public function hookCtx(): array
    {
        return [
            'site'       => $this->site,
            'connection' => $this->connection,
            'auth'       => $this->auth,
        ];
    }
}
