<?php
namespace protocol;

/**
 * 独立协议层 · 业务码表（前后端分离，2026-10-12）
 *
 * ============================================================================
 * ## 存在的理由
 *
 * 现状（实测见 `docs/api-segment-contract-gaps.md` §3）里，"业务码"这个概念其实是缺的：
 * api 段把 **8 种语义**塞进同一个 `status` 字段，且字符串与整数混用 ——
 * `'200'`/`'201'`/`'101'`/`'102'`/`'01'` 与 `411`/`404`/`500`。
 * 客户端只能靠一张硬编码映射表猜"该重试还是该跳登录"。
 *
 * 本类把语义**显式化**：一个稳定的字符串枚举 `code` + 一张到 HTTP 状态码的映射表 +
 * 一张到 api 段既有 `status` 取值的**兼容映射**。
 *
 * ## 三条硬约束（均由 `tests/Unit/Protocol/EnvelopeContractTest.php` 锁定）
 *
 * 1. **兼容值域封闭**：`legacyStatus()` 只能产出 api 段历史上真正出现过的取值
 *    （`200/201/101/102/403/404/405/411/429/500/503`）—— 新造一个值等于悄悄改契约，
 *    既有消费方的 `if` 分支会漏掉它。
 * 2. **映射表全覆盖**：每个码都必须有 HTTP 映射与中文说明（防"加了码忘了接线"）。
 * 3. **未注册码 fail-closed**：查不到就抛 `InvalidArgumentException`，
 *    **绝不**静默回落成成功码（历史上 `'01'` 就是 admin 段口径漏进 api 段的产物）。
 *
 * ## 与现有四段的关系
 *
 * **零关系**：本类不读写任何全局状态、不依赖框架，也不会被 admin/layadmin/api/cli
 * 四段的任何产物引用 —— 四段行为逐字节不变。它只服务于**新写的**前后端分离端。
 * ============================================================================
 *
 * @author guangtui
 */
final class BizCode
{
    /** 成功 */
    public const OK = 'OK';

    /** 业务失败（服务端处理了请求，但业务规则不通过）—— 兼容 api 段 `status='201'` */
    public const BIZ_FAIL = 'BIZ_FAIL';

    /** 未认证：缺凭证（无 token / 无会话）—— 兼容 api 段 `status='201'`（同值不同因） */
    public const UNAUTHENTICATED = 'UNAUTHENTICATED';

    /** 凭证过期，需重新登录 —— 兼容 api 段 `status='101'` */
    public const TOKEN_EXPIRED = 'TOKEN_EXPIRED';

    /** 凭证无效（签名错 / iss 不符 / claim 缺失）—— 兼容 api 段 `status='102'` */
    public const TOKEN_INVALID = 'TOKEN_INVALID';

    /** 参数校验失败 —— 兼容 `ExceptionHandle` 的 `status=411` */
    public const VALIDATION_FAILED = 'VALIDATION_FAILED';

    /** 已认证但无权限（节点 / 字段级 / 行级） */
    public const FORBIDDEN = 'FORBIDDEN';

    /** 资源不存在 —— 兼容 `ExceptionHandle` 的 `status=404` */
    public const NOT_FOUND = 'NOT_FOUND';

    /** 方法不允许 */
    public const METHOD_NOT_ALLOWED = 'METHOD_NOT_ALLOWED';

    /** 触发限流 */
    public const RATE_LIMITED = 'RATE_LIMITED';

    /** 服务端错误 —— 兼容 `ExceptionHandle` 的 `status=500` */
    public const SERVER_ERROR = 'SERVER_ERROR';

    /** 服务暂不可用（可重试） */
    public const SERVICE_UNAVAILABLE = 'SERVICE_UNAVAILABLE';

    /** 预览次数已用完（每日额度；HTTP 200，靠 code 分流） */
    public const PREVIEW_LIMIT = 'PREVIEW_LIMIT';

    /** 点数不足（保存时需要扣点） */
    public const QUOTA_NOT_ENOUGH = 'QUOTA_NOT_ENOUGH';

    /** 生成失败（可原地重试；失败不扣点） */
    public const GEN_FAILED = 'GEN_FAILED';

    /**
     * 码表：`业务码 => [HTTP 状态码, api 段兼容 status, 中文说明, 可重试, 需重新登录]`
     *
     * 后两列是给客户端用的**判定收口**：客户端不必自己写 `if (status === '101' || ...)`，
     * 读协议文档里这两列即可（`isRetryable()` / `requiresRelogin()` 是同一份事实的查询口）。
     */
    private const TABLE = [
        self::OK                  => [200, '200', '成功',                 false, false],
        self::BIZ_FAIL            => [200, '201', '业务失败',             false, false],
        self::UNAUTHENTICATED     => [401, '201', '未登录或缺少凭证',     false, true],
        self::TOKEN_EXPIRED       => [401, '101', '登录状态已过期',       false, true],
        self::TOKEN_INVALID       => [401, '102', '登录凭证无效',         false, true],
        self::VALIDATION_FAILED   => [422, '411', '参数校验失败',         false, false],
        self::FORBIDDEN           => [403, '403', '没有该操作的权限',     false, false],
        self::NOT_FOUND           => [404, '404', '资源不存在',           false, false],
        self::METHOD_NOT_ALLOWED  => [405, '405', '请求方法不被允许',     false, false],
        self::RATE_LIMITED        => [429, '429', '请求过于频繁',         true,  false],
        self::SERVER_ERROR        => [500, '500', '服务端处理异常',       true,  false],
        self::SERVICE_UNAVAILABLE => [503, '503', '服务暂不可用',         true,  false],
        // 业务型失败：HTTP 200 + 兼容 status=201，前端按 code 弹不同层（2026-11-04 B2/B3）
        self::PREVIEW_LIMIT       => [200, '201', '预览次数已用完',       false, false],
        self::QUOTA_NOT_ENOUGH    => [200, '201', '点数不足',             false, false],
        self::GEN_FAILED          => [200, '201', '生成失败',             true,  false],
    ];

    /** 私有构造：本类是纯静态码表，不需要实例 */
    private function __construct()
    {
    }

    /**
     * 全部已注册业务码
     *
     * @return string[]
     */
    public static function all(): array
    {
        return array_keys(self::TABLE);
    }

    /**
     * 业务码 → HTTP 状态码
     *
     * @throws \InvalidArgumentException 未注册的码（fail-closed）
     */
    public static function httpStatus(string $code): int
    {
        return self::row($code)[0];
    }

    /**
     * 业务码 → **api 段兼容 status 值**（字符串）
     *
     * 这是"不破坏既有消费方"的实现点：老客户端只读 `status`，
     * 本表保证它在旧值域内取值（详见类注释约束 1）。
     *
     * @throws \InvalidArgumentException 未注册的码
     */
    public static function legacyStatus(string $code): string
    {
        return self::row($code)[1];
    }

    /**
     * 业务码 → 中文说明（缺省 msg 的回落文案）
     *
     * @throws \InvalidArgumentException 未注册的码
     */
    public static function describe(string $code): string
    {
        return self::row($code)[2];
    }

    /**
     * 该码是否**值得客户端重试**（限流 / 服务端异常 / 暂不可用）
     *
     * 语义边界：参数校验失败、权限不足、资源不存在都**不**值得重试 ——
     * 原样重发只会得到同样的结果。
     *
     * @throws \InvalidArgumentException 未注册的码
     */
    public static function isRetryable(string $code): bool
    {
        return self::row($code)[3];
    }

    /**
     * 该码是否要求客户端**重新登录**（跳登录页 / 清本地凭证）
     *
     * @throws \InvalidArgumentException 未注册的码
     */
    public static function requiresRelogin(string $code): bool
    {
        return self::row($code)[4];
    }

    /**
     * 取码表一行；未注册即抛 —— 全类唯一的查表入口，保证 fail-closed 只有一处实现
     *
     * @return array{0:int,1:string,2:string,3:bool,4:bool}
     */
    private static function row(string $code): array
    {
        if (!isset(self::TABLE[$code])) {
            throw new \InvalidArgumentException(
                '未知业务码「' . $code . '」；已注册：' . implode(', ', self::all())
            );
        }
        return self::TABLE[$code];
    }
}
