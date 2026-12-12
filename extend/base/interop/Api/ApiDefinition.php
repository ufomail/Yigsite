<?php
namespace base\interop\Api;

use base\interop\Exception\InteropException;
use data\model\InteropApi;
use data\model\InteropAuth;
use data\model\InteropConnection;
use data\model\InteropMapping;
use data\model\InteropSigner;

/**
 * 接口定义值对象（2026-10-08，Interop P0）
 *
 * ## 一次装配全部关联
 *
 * 调用一条接口需要六张表的信息：api（本体）+ connection（在哪/超时/SSL/代理/限速）
 * + auth（怎么认证）+ signer（怎么签名）+ mapping（怎么转换）+ credential（由 auth 间接引用）。
 * 本类负责**一次查齐并校验**，之后的装请求/判定响应都不再碰库 —— 也让中间件保持无状态。
 *
 * ## 校验口径（fail-closed，全部抛 InteropException::config）
 *
 *   · 接口/连接不存在或已停用；
 *   · 方法不在白名单（GET/POST/PUT/PATCH/DELETE/HEAD/OPTIONS）；
 *   · `path` 为空；连接 `base_url` 为空且 path 又不是绝对 URL；
 *   · `body_type` / `response_type` 取值越界（回落默认值，不抛 —— 写错一个值不该炸掉存量接口）；
 *   · 引用的 auth/signer/mapping 存在性：**auth 必须存在且可用**（认证是硬依赖）；
 *     signer/mapping 停用或缺失时**在用到的那一刻**抛（由各自中间件负责），此处只做软校验。
 *
 * 主键一律 `string`：本库主键是 ULID，**不得 `(int)` 强转**。
 */
final class ApiDefinition
{
    /** 方法白名单（D5：GET/POST/PUT/PATCH/DELETE/HEAD/OPTIONS 全开） */
    public const METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'];

    /** 请求体形态 */
    public const BODY_TYPES = ['json', 'form', 'multipart', 'raw', 'none'];

    /** 响应形态 */
    public const RESPONSE_TYPES = ['json', 'text', 'xml', 'binary'];

    /** @var array 接口行（cd_interop_api） */
    public array $api;

    /** @var array 连接行（cd_interop_connection） */
    public array $connection;

    /** @var array 认证行（cd_interop_auth，可空数组 = 匿名） */
    public array $auth;

    /** @var array 签名器行（cd_interop_signer，可空数组 = 不签名） */
    public array $signer;

    /** @var array 映射行（cd_interop_mapping，可空数组 = 不转换） */
    public array $mapping;

    private function __construct(array $api, array $connection, array $auth, array $signer, array $mapping)
    {
        $this->api        = $api;
        $this->connection = $connection;
        $this->auth       = $auth;
        $this->signer     = $signer;
        $this->mapping    = $mapping;
    }

    /**
     * 按 code 或 id 装配一条接口定义
     *
     * @throws InteropException 任一硬依赖缺失/停用/取值非法
     */
    public static function find(string $codeOrId): self
    {
        $codeOrId = trim($codeOrId);
        if ($codeOrId === '') {
            throw InteropException::config('接口标识为空');
        }

        try {
            $api = InteropApi::where('id', $codeOrId)->whereNull('delete_time')->find();
            if (!$api) {
                $api = InteropApi::where('code', $codeOrId)->whereNull('delete_time')->find();
            }
        } catch (\Throwable $e) {
            // 轻应用/独立部署里可能根本没有对接中心表（cd_interop_* 不随包）：
            // 把 PDO 的 "no such table" 翻译成可读结论，别把 SQL 异常甩给用户
            if (stripos($e->getMessage(), 'no such table') !== false) {
                throw InteropException::config(
                    '本环境未安装对接中心（缺少接口注册表），该按钮不可用；'
                    . '轻应用导出时加 --with-interop 可随包带上接口定义（凭据值需在客户环境重填）'
                );
            }
            throw $e;
        }
        if (!$api) {
            throw InteropException::config("接口「{$codeOrId}」不存在或已删除");
        }
        if ((int) ($api['status'] ?? 1) === 0) {
            throw InteropException::config('接口「' . (string) $api['name'] . '」已停用');
        }
        $apiArr = $api->toArray();

        // 连接（硬依赖）
        $conn = InteropConnection::where('id', (string) $apiArr['connection_id'])->whereNull('delete_time')->find();
        if (!$conn) {
            throw InteropException::config('接口「' . (string) $apiArr['name'] . '」引用的连接不存在或已删除');
        }
        if ((int) ($conn['status'] ?? 1) === 0) {
            throw InteropException::config('连接「' . (string) $conn['name'] . '」已停用');
        }

        // 方法白名单
        $method = strtoupper(trim((string) ($apiArr['method'] ?? '')));
        if (!in_array($method, self::METHODS, true)) {
            throw InteropException::config("接口「{$apiArr['name']}」的请求方法不支持：{$method}");
        }

        // 认证（可空 = 匿名；填了就必须存在且可用）
        $auth = [];
        $authId = trim((string) ($apiArr['auth_id'] ?? ''));
        if ($authId !== '') {
            $row = InteropAuth::where('id', $authId)->whereNull('delete_time')->find();
            if (!$row) {
                throw InteropException::config('接口「' . (string) $apiArr['name'] . '」引用的认证方式不存在或已删除');
            }
            if ((int) ($row['status'] ?? 1) === 0) {
                throw InteropException::config('认证方式「' . (string) $row['name'] . '」已停用');
            }
            $auth = $row->toArray();
        }

        // 签名器 / 映射：软校验（存在性由各自中间件在使用时判）
        $signer  = self::softRow(InteropSigner::class, trim((string) ($apiArr['signer_id'] ?? '')));
        $mapping = self::softRow(InteropMapping::class, trim((string) ($apiArr['mapping_id'] ?? '')));

        $def = new self($apiArr, $conn->toArray(), $auth, $signer, $mapping);
        $def->assertTarget();

        return $def;
    }

    /** 软取关联行（空 id → 空数组；查不到 → 也返回空数组，留给中间件报错） */
    private static function softRow(string $modelClass, string $id): array
    {
        if ($id === '') {
            return [];
        }
        /** @var \think\Model|null $row */
        $row = $modelClass::where('id', $id)->whereNull('delete_time')->find();
        return $row ? $row->toArray() : [];
    }

    /** 目标地址校验：path 必须有；base_url 与绝对 URL 二者至少有一个 */
    private function assertTarget(): void
    {
        $path = trim((string) ($this->api['path'] ?? ''));
        if ($path === '') {
            throw InteropException::config('接口「' . $this->code() . '」未配置路径（path）');
        }
        $isAbsolute = (bool) preg_match('#^https?://#i', $path);
        if (!$isAbsolute && trim((string) ($this->connection['base_url'] ?? '')) === '') {
            throw InteropException::config('连接「' . $this->connectionName() . '」未配置基址（base_url），且接口路径不是绝对 URL');
        }
    }

    public function id(): string
    {
        return (string) $this->api['id'];
    }

    public function code(): string
    {
        return (string) $this->api['code'];
    }

    public function name(): string
    {
        return (string) $this->api['name'];
    }

    public function connectionName(): string
    {
        return (string) ($this->connection['name'] ?? '');
    }

    public function method(): string
    {
        return strtoupper(trim((string) $this->api['method']));
    }

    /** 请求体形态（取值越界回落 json —— 与旧体系"写错一个值不该炸存量"同口径） */
    public function bodyType(): string
    {
        $t = strtolower(trim((string) ($this->api['body_type'] ?? '')));
        return in_array($t, self::BODY_TYPES, true) ? $t : 'json';
    }

    /** 响应形态（越界回落 json） */
    public function responseType(): string
    {
        $t = strtolower(trim((string) ($this->api['response_type'] ?? '')));
        return in_array($t, self::RESPONSE_TYPES, true) ? $t : 'json';
    }

    /** 是否幂等（仅 GET/HEAD 允许重试） */
    public function idempotent(): bool
    {
        return in_array($this->method(), ['GET', 'HEAD'], true);
    }

    /** 读取超时（端点级覆盖连接级） */
    public function timeoutRead(): int
    {
        $own = (int) ($this->api['timeout_read'] ?? 0);
        return $own > 0 ? $own : max(1, (int) ($this->connection['timeout_read'] ?? 15));
    }

    /** 连接超时（连接级） */
    public function timeoutConnect(): int
    {
        return max(1, (int) ($this->connection['timeout_connect'] ?? 5));
    }

    /** 是否跟随跳转（端点级开关） */
    public function followRedirect(): bool
    {
        return (int) ($this->api['follow_redirect'] ?? 0) === 1;
    }

    /** 重试次数（仅幂等方法生效；上限 5，防跑飞） */
    public function retry(): int
    {
        return max(0, min(5, (int) ($this->api['retry'] ?? 0)));
    }

    /**
     * 是否启用**结果缓存**（2026-10-29 新增；口径参考 qipeima 的"同样请求只打一次"）
     *
     * 三条同时满足才生效：
     *   ① `cd_interop_api.cache_enabled = 1`；
     *   ② 方法是 **GET / HEAD** —— 写接口（POST/PUT/PATCH/DELETE）**永远不缓存**：
     *      它们有副作用，缓存等于"第二次不真的写"，是最危险的一类"优化"；
     *   ③ 未显式 `withoutCache()`（调试/试调一律绕过缓存，否则测不出真实行为）。
     * 方法级的判断放在这里（而不是调用方），是为了让"配置写错了也不会误缓存写接口"。
     */
    public function cacheEnabled(): bool
    {
        return (int) ($this->api['cache_enabled'] ?? 0) === 1 && $this->idempotent();
    }

    /** 缓存有效期（秒；0 = 永久 —— 与 qipeima 的 `Cache::set($key, $res)` 同口径） */
    public function cacheTtl(): int
    {
        return max(0, (int) ($this->api['cache_ttl'] ?? 0));
    }

    /**
     * 参与缓存键的入参白名单（逗号/空白分隔；空数组 = 全部入参都参与）
     *
     * 用途：有些接口会带 `_t=时间戳` / `random=随机数` 这类"每次都不同、但不影响结果"的参数，
     * 全参做键会导致**永远命中不了**；把真正决定结果的参数列进来即可。
     *
     * @return string[]
     */
    public function cacheVary(): array
    {
        $raw = trim((string) ($this->api['cache_vary'] ?? ''));
        if ($raw === '') {
            return [];
        }
        $out = [];
        foreach (preg_split('/[\s,，]+/u', $raw) ?: [] as $one) {
            $one = trim($one);
            if ($one !== '') {
                $out[] = $one;
            }
        }
        return array_values(array_unique($out));
    }

    /** 入参声明（JSON 列 → 数组；非法即抛 —— 它是装配请求的唯一依据） */
    public function requestSchema(): array
    {
        return $this->jsonColumn('request_schema', true);
    }

    /** 出参声明（JSON 列 → 数组；空/非法回落空数组 = 只按状态码判成败） */
    public function responseSchema(): array
    {
        return $this->jsonColumn('response_schema', false);
    }

    /** 请求映射规则（空 = 不转换） */
    public function requestRules(): array
    {
        return $this->mappingRules('request_rules');
    }

    /** 响应映射规则（空 = 不转换） */
    public function responseRules(): array
    {
        return $this->mappingRules('response_rules');
    }

    private function mappingRules(string $column): array
    {
        if ($this->mapping === [] || (int) ($this->mapping['status'] ?? 1) === 0) {
            return [];
        }
        $raw = trim((string) ($this->mapping[$column] ?? ''));
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * 解析 JSON 列
     *
     * @param bool $strict true=非法即抛（请求声明）；false=非法回落空数组（响应声明，宽松）
     */
    private function jsonColumn(string $column, bool $strict): array
    {
        $raw = trim((string) ($this->api[$column] ?? ''));
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            if ($strict) {
                throw InteropException::config("接口「{$this->code()}」的 {$column} 不是合法 JSON");
            }
            return [];
        }
        return $decoded;
    }

    /**
     * 拼目标 URL（base_url + path，`{pk}` 占位替换）
     *
     * `{pk}` 取值来自 `$params['id']`（与旧体系同口径，动作产物据此传行主键）；
     * query 串由调用方追加（`RequestBuilder` 负责），此处只出"路径部分"。
     */
    public function url(array $params): string
    {
        $path = (string) $this->api['path'];
        if (array_key_exists('id', $params)) {
            $path = str_replace('{pk}', rawurlencode((string) $params['id']), $path);
        }
        // 未提供 id 时也要把字面量占位去掉，别把 `{pk}` 原样发出去
        $path = str_replace('{pk}', '', $path);

        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }
        return rtrim((string) $this->connection['base_url'], '/') . '/' . ltrim($path, '/');
    }
}
