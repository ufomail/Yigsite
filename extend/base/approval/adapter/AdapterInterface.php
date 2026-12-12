<?php

namespace base\approval\adapter;

/**
 * 外部 OA 审批平台适配器统一契约
 *
 * 设计要点（与 `base\integration\AdapterInterface` 同范式，便于本项目内保持一致）：
 *   1. 只定义「外部审批平台能做什么」，不掺任何钉钉/企微细节 —— 钉钉只是首个实现；
 *   2. 失败一律抛 \RuntimeException（由生成的方法体/服务层收口成 status=01），**不静默降级**；
 *   3. 返回**归一化后**的结构（状态用本系统的 0/2/3/4 口径），厂商差异在适配器内部消化；
 *   4. HTTP 层一律走**对接中心**（`base\interop\Interop::api($code)`，接口配置化），适配器不自己拼 curl。
 *
 * 交付红线：本接口不得引用 app\sys\* / app\api\*（R5）。
 */
interface AdapterInterface
{
    /**
     * 本适配器支持的驱动标识（与 cd_approval_connection.driver 对应，如 `dingtalk`）
     *
     * 注册表按驱动名查表后，由管理端再核一次 supported()：注册错类时 fail-closed，
     * 而不是"配置写着钉钉、实际走了别家实现"这种静默串味。
     */
    public function supported(): string;

    /**
     * 注入连接配置（合并后的 cfg）
     *
     * 约定传入的键（缺项由适配器自行 fail-closed 判断）：
     *   - `submit_endpoint_id`  发起审批实例的**对接中心接口 code**（`cd_interop_api.code`）
     *   - `detail_endpoint_id`  查询审批实例详情的接口 code
     *   - `list_endpoint_id`    （可选）批量查询审批实例 id 列表的接口 code，用于轮询兜底
     *   - `agent_id`            应用标识（钉钉 microappAgentId / 企微 agentid）
     *   - `corp_id`             企业标识（企微 corpid；钉钉仅作留痕）
     *
     * > 为什么键名仍叫 `*_endpoint_id`：这是 `cd_approval_connection` 的**真实列名**，改列名要动表结构，
     * > 而语义已由"旧 HTTP 端点自增 id"变成"对接中心接口 code"（`DingTalkAdapter::resolveCode()`
     * > 仍兼容存量库里残留的旧端点 ULID，按迁移标记反查）。
     *
     * @param array $cfg 非敏感连接配置（凭据在对接中心凭据库 `cd_interop_credential`，
     *                    由认证 config 的 `cred:<凭据code>.<键名>` 引用）
     */
    public function connect(array $cfg): void;

    /**
     * 连通性自检（配置页「测试连通」用）
     *
     * 不抛异常，失败也返回结构化结果，便于界面直接展示原因。
     *
     * @return array{ok:bool,msg:string}
     */
    public function test(): array;

    /**
     * 发起审批实例
     *
     * @param string $processCode 外部审批模板/流程编码（钉钉 processCode、企微 template_id）
     * @param string $originator  发起人在外部平台的 userId
     * @param array  $formValues  表单值（已按厂商控件口径组装好；空数组表示不带表单）
     * @param array  $opts        可选控制项：
     *                            - `dept_id`  发起人部门 id（钉钉 approvers 未传时必填，根部门 -1）
     *                            - `approvers` 直接指定审批人（给定即覆盖外部平台后台配置的流程）
     *                            - `biz_url`  外部平台回跳本系统详情页的地址（钉钉 bizDetailPageUrl，OA 高级版专享）
     * @return string 外部审批实例 id（钉钉 InstanceId / 企微 sp_no）—— **必须持久化**，后续查询全靠它
     * @throws \RuntimeException 传输失败 / 业务错误码非 0 / 响应缺实例 id
     */
    public function submit(string $processCode, string $originator, array $formValues, array $opts = []): string;

    /**
     * 查询单个审批实例的归一化详情
     *
     * @param string $extInstanceId 外部审批实例 id
     * @return array{status:int, result:string, title:string, form:array, records:array, finish_time:int, raw:array}
     *
     * 返回键含义（2026-11-16 修正：多行 array{} 内混写中文说明会让 phpDoc 解析失败，
     * 故形状收敛为单行、键说明下沉到本段）：
     *   - status      本系统状态口径：0 审批中 / 1 待提交 / 2 通过 / 3 驳回 / 4 撤销
     *   - result      原始结果标识（agree/refuse/…，仅留痕用）
     *   - title       审批标题
     *   - form        表单值（键值对，键为控件名）
     *   - records     审批记录（每项：user/name/result/remark/time）
     *   - finish_time 完成时间戳（0 = 未完成）
     *   - raw         厂商原始响应（供排障，**不落日志**）
     * @throws \RuntimeException
     */
    public function query(string $extInstanceId): array;

    /**
     * 批量拉取审批实例 id（轮询兜底用）
     *
     * @param int $startTime 起始时间戳（秒）
     * @param int $endTime   结束时间戳（秒）
     * @param int $max       最多拉取条数（厂商各有上限，适配器内部钳制）
     * @return string[] 外部审批实例 id 列表（拉不到返回空数组，不算失败）
     * @throws \RuntimeException
     */
    public function listIds(int $startTime, int $endTime, int $max = 20): array;

    /**
     * 解析回调事件（验签 + 解密 + 归一化）
     *
     * 两条硬要求（厂商文档原文口径）：
     *   1. **必须验签**，不验签的公开入口等于让人伪造审批结果；
     *   2. **不能拖慢响应**：钉钉要求 1200~2500ms 内应答、企微 5 秒内且失败重试 3 次，
     *      故本方法只做"验签+解密+归一化"，业务处理由调用方异步/后置完成。
     *
     * @param array  $query 回调 URL 上的查询参数（GET/POST 通用）
     * @param string $body  回调请求体原文
     * @return array{ok:bool, ok_msg:string, event_type:string, ext_instance_id:string, status:int, event_id:string, idem_key:string, idem_ttl:int, event_time:int, user_id:string, raw:array}
     *
     * 返回键含义（同上，形状单行、键说明下沉）：
     *   - ok          是否解析成功；ok=false 时 ok_msg 给出失败原因（供排障，**不回显给外部**）
     *   - event_type  事件类型标识
     *   - ext_instance_id 涉及的审批实例 id（可能为空）
     *   - status      归一化状态（0/2/3/4；未知为 0）
     *   - event_id    厂商事件唯一 id（幂等键的一半；厂商不给时由内容摘要补）
     *   - idem_key    幂等键（调用方直接用它去重）
     *   - idem_ttl    幂等键建议保留秒数（钉钉事件不含时长，给足即可）
     *   - event_time  事件发生时间戳（0 = 厂商未给）
     *   - user_id     操作人外部 userId（可能为空）
     *   - raw         厂商原始事件体（供落库留痕）
     */
    public function parseCallback(array $query, string $body): array;

    /**
     * 撤回（撤销）审批实例
     *
     * 语义：由**发起人**撤下自己提交的审批单（钉钉 termStartProcessInstance）。
     * 不是"审批人拒绝"——拒绝由审批人在外部 OA 完成，本系统只同步结果。
     *
     * 部分平台/场景不支持撤回（或仅发起人可撤、或需 OA 高级版），此时抛异常说明原因，
     * 由界面回 `status=01` 让用户去外部 OA 处理 —— **不静默假装成功**（那会让本地状态与外部真相对不上）。
     *
     * @param string $processCode     外部审批模板/流程编码
     * @param string $extInstanceId   外部审批实例 id
     * @param string $operatorUserId  操作人在外部平台的 userId（撤回一般要求是发起人本人）
     * @param string $remark          撤回说明（可选）
     * @throws \RuntimeException 平台不支持 / 无权限 / 实例不在可撤状态
     */
    public function withdraw(string $processCode, string $extInstanceId, string $operatorUserId, string $remark = ''): void;

    /**
     * 回调应答体（厂商要求的确认格式）
     *
     * 与 parseCallback 分离的原因：应答格式是**协议细节**（钉钉要求回一串加密的 "success" JSON），
     * 调用方只该关心"回什么内容"，不该知道加密怎么算。
     *
     * @return array{content_type:string, body:string}
     */
    public function callbackAck(): array;
}
