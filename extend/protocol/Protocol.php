<?php
namespace protocol;

/**
 * 独立协议层 · 门面（前后端分离接入点，2026-10-12）
 *
 * ============================================================================
 * ## 一次列表请求的完整链路（把三件事串起来）
 *
 * ```php
 * use protocol\FieldPolicy;
 * use protocol\ListQuery;
 * use protocol\Protocol;
 *
 * // ① 声明（可来自 .php 文件；没有声明就传 null —— "不写不碰"）
 * $policy = FieldPolicy::fromFile(root_path() . 'extend/policies/order.php');
 *
 * // ② 解析请求（白名单 fail-closed，脏参数打不穿）
 * $q = ListQuery::parse($request->param(), $spec);
 *
 * // ③ 取数（门面不查库 —— 调用方用自己熟悉的方式取，保持本层纯函数）
 * $result = OrderService::indexList(['where' => $q->toWhere(), 'order' => $q['order'],
 *                                    'page' => $q['page'], 'limit' => $q['limit']]);
 *
 * // ④ 出响应（字段服务端裁剪 + 统一信封 + HTTP 码）
 * return Envelope::applyTo(Protocol::listResponse($request->param(), $spec, $result, $policy, $ctx));
 * ```
 *
 * ## 为什么取数不进本层
 *
 * 一旦本层去查库，它就会依赖数据层（`data\`）与数据库连接 ——
 * 既违反本任务"不改数据层公共行为"的边界，也让"换身份看不同列"这件事
 * 无法用纯单元测试覆盖。**取数是调用方的事，本层只管契约。**
 *
 * ## 与现有四段的关系
 *
 * **零关系**：四段产物不引用本类（由 `tests/Unit/Protocol/ProtocolIsolationTest.php` 扫描锁定），
 * 行为逐字节不变。本类只服务**新写的**前后端分离端。
 * ============================================================================
 *
 * @author guangtui
 */
final class Protocol
{
    /** 私有构造：纯静态门面 */
    private function __construct()
    {
    }

    /**
     * 列表接口的完整响应
     *
     * 组装顺序：`ListQuery::respond()`（分页五键）→ 字段服务端裁剪 → 追加 `query` 回显 → 包信封。
     *
     * @param array            $input  请求参数
     * @param array            $spec   列表声明（见 `ListQuery::parse()`）
     * @param array            $result 数据层结果 `['rows'=>[…], 'total'=>int]`
     * @param FieldPolicy|null $policy 字段权限声明；**null = 不裁剪**（"不写不碰"）
     * @param array            $ctx    判定上下文 `['uid'=>…, 'roles'=>[…], 'is_super'=>bool]`
     * @param array            $options 可选：`msg`、`trace_id`
     * @return array 信封（含 `data.rows/page/limit/total/pages/query`）
     */
    public static function listResponse(
        array $input,
        array $spec,
        array $result,
        ?FieldPolicy $policy,
        array $ctx = [],
        array $options = []
    ): array {
        $q    = ListQuery::parse($input, $spec);
        $data = ListQuery::respond($result, (int) $q['page'], (int) $q['limit']);

        // 服务端裁剪：不可见字段的**键**在这里被彻底摘掉（不是置 null）
        if ($policy !== null) {
            $data['rows'] = $policy->filterRows($data['rows'], $ctx);
        }

        // query 回显：让客户端看到"服务端实际用了什么条件"，排查"为什么搜不到"时不必抓包
        $data['query'] = [
            'order'      => $q['order'],
            'q'          => $q['q'],
            'conditions' => $q['conditions'],
            'errors'     => $q['errors'],
        ];

        return Envelope::ok($data, $options);
    }

    /**
     * 字段清单接口的响应（前端据此**决定渲染哪些列**）
     *
     * ⚠ 语义边界：这个接口是给前端"知道有哪些字段、哪些能写"用的，
     * **不是**用来让前端隐藏已下发的敏感数据 —— 数据侧由 `listResponse()` 在服务端裁掉。
     *
     * @param string[] $fields 字段名清单（顺序原样保留）
     * @return array 信封（含 `data.fields`）
     */
    public static function schemaResponse(
        FieldPolicy $policy,
        array $fields,
        array $ctx = [],
        array $options = []
    ): array {
        return Envelope::ok(['fields' => $policy->schema($fields, $ctx)], $options);
    }

    /**
     * 写入白名单过滤（写接口在落库前调它）
     *
     * @param array $data 提交数据
     * @return array 只含"已声明且可写"的字段
     */
    public static function writeFilter(FieldPolicy $policy, array $data, array $ctx = []): array
    {
        return $policy->writeFilter($data, $ctx);
    }

    /**
     * 失败响应（转发 `Envelope::fail`，让调用方只需 use 一个类）
     *
     * @param string $code 业务码（`BizCode` 常量）
     */
    public static function fail(string $code, string $msg = '', array $options = []): array
    {
        return Envelope::fail($code, $msg, $options);
    }
}
