<?php
namespace protocol;

/**
 * 独立协议层 · 响应信封（前后端分离，2026-10-12）
 *
 * ============================================================================
 * ## 一个响应里同时回答三个问题
 *
 * ```
 * {
 *   "code":   "TOKEN_EXPIRED",   // ① 业务语义（稳定字符串枚举，新消费方读它）
 *   "http":   401,               // ② 本次应答应使用的 HTTP 状态码（新消费方读它）
 *   "status": "101",             // ③ ★兼容键：与 api 段既有取值逐值一致（老消费方读它）
 *   "msg":    "登录状态已过期",
 *   "data":   { ... }            // 仅成功信封出现
 * }
 * ```
 *
 * ## 兼容策略（为什么能"不破坏既有消费方"）
 *
 * 老消费方（只读 `status`）与 api 段的判定代码**一字不用改** ——
 * `status` 的取值域被 `BizCode::legacyStatus()` 锁死在 api 段历史值域内
 * （`200/201/101/102/403/404/405/411/429/500/503`），且语义逐值对齐：
 *
 * | 老代码里的判定 | 现在的含义 | 新码 |
 * |---|---|---|
 * | `status === '200'` | 成功 | `OK` |
 * | `status === '201'` | 业务失败 / 缺凭证 | `BIZ_FAIL` / `UNAUTHENTICATED` |
 * | `status === '101'` | 过期 → 跳登录 | `TOKEN_EXPIRED` |
 * | `status === '102'` | 失效 → 跳登录 | `TOKEN_INVALID` |
 * | `status === 411` | 参数问题 → 提示 | `VALIDATION_FAILED` |
 * | `status === 404` | 接口不存在（配置问题） | `NOT_FOUND` |
 * | `status === 500` / `'01'` | 系统错误 → 可重试 | `SERVER_ERROR` |
 *
 * ⚠ 唯一的**有意差异**：老实现把这些错误一律用 **HTTP 200** 承载（实测 8 种里 6 种是 200），
 * 本层按 HTTP 语义给出真码（401/403/422/500…）。这**不会**影响只读 `status` 的老消费方，
 * 但会影响"按 HTTP 码判成败"的客户端 —— 故新端必须**优先读 `code`**，
 * 且服务端要保证 `http` 键与实际应答的 HTTP 状态码一致（由 `applyTo()` 落地）。
 *
 * ## 键集是封闭的（有守卫测试锁定）
 *
 * 成功：`code, http, status, msg, data`；失败：`code, http, status, msg`（**无 `data`**）。
 * `trace_id` 是**可选**键：显式请求才出现 —— 缺省不凭空造随机值，否则测试无法稳定断言。
 * ============================================================================
 *
 * @author guangtui
 */
final class Envelope
{
    /** 私有构造：纯静态工具类 */
    private function __construct()
    {
    }

    /**
     * 成功信封
     *
     * @param mixed $data    业务数据（默认空数组，保证成功信封恒有 data 键）
     * @param array $options 可选：`msg`（缺省"操作成功"）、`trace_id`
     * @return array{code:string,http:int,status:string,msg:string,data:mixed}
     */
    public static function ok(mixed $data = [], array $options = []): array
    {
        $res = self::base(BizCode::OK, (string) ($options['msg'] ?? '操作成功'));
        $res['data'] = $data;
        return self::withTrace($res, $options);
    }

    /**
     * 失败信封
     *
     * @param string $code    业务码（必须是 `BizCode` 已注册的，否则 fail-closed 抛错）
     * @param string $msg     给用户看的文案；**空串回落业务码说明**（绝不放行空 msg）
     * @param array  $options 可选：`trace_id`
     * @return array{code:string,http:int,status:string,msg:string}
     */
    public static function fail(string $code, string $msg = '', array $options = []): array
    {
        $text = trim($msg);
        $res  = self::base($code, $text === '' ? BizCode::describe($code) : $text);
        return self::withTrace($res, $options);
    }

    /**
     * 把信封里的 `http` 落到**真实的** HTTP 状态码上（ThinkPHP Response）
     *
     * 为什么单独一个方法：`http` 键只是"本次应答应当用的码"，
     * 真正决定客户端看到什么的是框架 Response 的状态码 —— 两者必须一起给，
     * 否则又回到"body 说 401、HTTP 说 200"的老问题。
     *
     * @param array $envelope `ok()` / `fail()` 的返回值
     * @return \think\response\Json
     */
    public static function applyTo(array $envelope): \think\response\Json
    {
        // 框架 JSON helper 的 stub 返回 Response、运行期是 Json；显式收窄，
        // 调用方（mp/api 控制器）声明 `: Json` 才能通过静态检查
        /** @var \think\response\Json $resp */
        $resp = json($envelope, (int) ($envelope['http'] ?? 200));
        return $resp;
    }

    /**
     * 公共前缀：`code` / `http` / `status` / `msg` 四键（顺序固定，便于人工比对与快照测试）
     *
     * @return array{code:string,http:int,status:string,msg:string}
     */
    private static function base(string $code, string $msg): array
    {
        return [
            'code'   => $code,
            'http'   => BizCode::httpStatus($code),
            'status' => BizCode::legacyStatus($code),
            'msg'    => $msg,
        ];
    }

    /**
     * 附加可选 `trace_id`（显式传入才出现）
     *
     * @param array<string,mixed> $res
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    private static function withTrace(array $res, array $options): array
    {
        $trace = trim((string) ($options['trace_id'] ?? ''));
        if ($trace !== '') {
            $res['trace_id'] = $trace;
        }
        return $res;
    }
}
