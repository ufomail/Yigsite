<?php
namespace app\api\controller;

use base\approval\ApprovalManager;
use base\approval\ApprovalService;
use base\approval\SnapshotSigner;
use think\response\Json;

/**
 * 审批对外的两个**无需登录**入口：外部 OA 回调接收 + 免登录只读快照页
 *
 * 为什么必须匿名（且不能改走 JWT）：
 *   ① **回调**是钉钉服务器主动 POST 过来的，它不可能带本系统的 JWT/会话。厂商文档明确要求
 *      回调地址"公网可访问"，钉钉要求 1200~2500ms 内应答、企微要求 5 秒内且失败重试 3 次。
 *   ② **快照页**的用途就是"把链接发给任何人（含未登录的审批人/客户）即可查看审批内容"——
 *      这正是钉钉/企微官方都不提供的能力（两家都没有免登查看审批详情的链接），故只能自建。
 *
 * 安全性靠三件事，**不靠登录态**（这是本类最重要的设计约束）：
 *   ① 回调：厂商 AES 解密 + SHA1 签名校验（`base\approval\CallbackCrypto`），验签失败即拒；
 *   ② 回调：幂等键去重（同一 eventId 重推不重复处理）；
 *   ③ 快照：HMAC-SHA256 签名 + 绝对过期时间 + 可撤销标记，三者全过才渲染，且只读、不含敏感列。
 *
 * ⚠ 安全红线：**不要**把本控制器的方法挂到需要登录/权限的路径上，也不要在此打印回调体原文
 *   （含审批意见、金额、手机号等敏感数据）。排障请看 `cd_approval_event` 的结构化字段。
 *
 * 挂载的中间件：JwtAuth 对这两个方法放行（它们走厂商签名/自有令牌，而非用户 JWT）。
 */
class Approval extends Common
{
    /**
     * JWT 放行清单
     *
     * 与 `ApiVerify` 同款写法；`callback`/`snapshot` 的准入由各自的签名校验负责。
     */
    protected $middleware = ['JwtAuth' => ['except' => ['callback', 'snapshot']]];

    /**
     * 外部 OA 回调接收（POST，匿名）
     *
     * 请求形态（钉钉）：
     *   POST /api/Approval/callback?connection={连接id}&signature=..&timestamp=..&nonce=..
     *   Body: {"encrypt":"<AES 密文>"}
     *
     * 应答形态：钉钉要求 HTTP 200 + JSON，且 `encrypt` 是**把 "success" 加密后**的密文
     *          （格式回错会被判为"失败的回调信息"并持续重推）。
     *
     * @return Json
     */
    public function callback(): Json
    {
        $connectionId = trim((string) $this->request->param('connection', ''));
        if ($connectionId === '') {
            // 不指明连接就无法确定用哪套密钥验签：直接拒（但**不回显**细节）
            return json(['ok' => false, 'msg' => 'missing connection']);
        }

        $query = [
            'signature' => (string) $this->request->param('signature', ''),
            'timestamp' => (string) $this->request->param('timestamp', ''),
            'nonce'     => (string) $this->request->param('nonce', ''),
        ];
        // 回调体原文：骨架取参统一走 request->param()（见易错点知识库 §20：不要直接读 php://input）
        $body = (string) $this->request->getInput();

        try {
            $result = ApprovalService::handleCallback($connectionId, $query, $body);
            // 应答体由服务层随结果一并返回（厂商要的加密 success 格式）；
            // 无论业务成功与否都回"厂商要的确认格式"—— 业务失败已落事件表，靠轮询兜底补齐，
            // 回非 200 只会让厂商反复重推同一件事，并不能让它处理成功。
            $ack = $result['ack'] ?? [];
            $decoded = json_decode((string) ($ack['body'] ?? ''), true);
            return json(is_array($decoded) ? $decoded : ['ok' => true]);
        } catch (\Throwable $e) {
            // 异常一律收口成 200 + 结构化结果（不 500、不回显堆栈），细节靠日志与事件表排障
            \think\facade\Log::error('[审批回调] 处理异常：' . $e->getMessage());
            return json(['ok' => false, 'msg' => 'callback failed']);
        }
    }

    /**
     * 免登录只读快照页（GET，匿名）
     *
     * 请求形态：GET /api/Approval/snapshot?token={签发令牌}
     *
     * 三重校验（令牌签名 / 过期 / 未撤销）任一不过一律返回 404 统一文案 ——
     * 不区分"签名错"与"已过期"，避免把校验细节泄露给拿到链接的人。
     *
     * @return \think\response\View|Json
     */
    public function snapshot()
    {
        $token = trim((string) $this->request->param('token', ''));
        if ($token === '') {
            return $this->notFound();
        }

        // 令牌里不含连接信息，故按"所有启用连接"轮询验签：连接数是个位数，成本可忽略
        $snapshot = null;
        foreach (\data\model\ApprovalConnection::where('status', 1)->select() as $conn) {
            $hit = ApprovalService::readSnapshotByToken($token, (string) ($conn['sign_key'] ?? ''));
            if ($hit !== null) {
                $snapshot = $hit;
                break;
            }
        }
        if ($snapshot === null) {
            return $this->notFound();
        }

        $payload = $snapshot['payload'];
        // 浏览器直接访问时渲染 HTML（这才是"临时会话链接"的形态）；带 format=json 时给结构化数据
        if ((string) $this->request->param('format', '') === 'json') {
            return json(['ok' => true, 'data' => $payload]);
        }

        return view('approval_snapshot', [
            'payload'  => $payload,
            'expireAt' => (int) ($snapshot['snapshot']['link_expire'] ?? 0),
            'viewCount' => (int) ($snapshot['snapshot']['view_count'] ?? 0) + 1,
        ]);
    }

    /**
     * 统一的"链接无效"响应（**不区分**签名错/已过期/已撤销，不给探测者任何线索）
     */
    protected function notFound()
    {
        if ((string) $this->request->param('format', '') === 'json') {
            return json(['ok' => false, 'msg' => '链接无效或已过期'], 404);
        }
        return response(
            '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>链接无效</title></head><body style="font-family:system-ui,-apple-system,\'Microsoft YaHei\';'
            . 'padding:48px;text-align:center;color:#555">'
            . '<h2 style="color:#c9302c">链接无效或已过期</h2>'
            . '<p>该审批快照链接可能已过期、已被撤销，或地址不完整。</p>'
            . '<p style="color:#999;font-size:13px">如需查看，请向发起人索取新的链接。</p>'
            . '</body></html>',
            404
        )->contentType('text/html');
    }
}
