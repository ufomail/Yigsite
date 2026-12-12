<?php
namespace app\api\controller;

use base\ApiDebugService;
use data\model\Application as ApplicationModel;
use think\response\Json;

/**
 * API 调试页（api 应用内置形态，蓝图文件）
 *
 * 定位：随 api 应用骨架克隆带上（app/sys/template/api/ → app/{应用}/），供该应用有权限的开发者自助调试。
 *   - **鉴权**：继承 `Auth`（session 会话 + 节点权限，与 admin 同构）→ 未登录跳本应用登录页，
 *     登录后还需具备 `{app_dir}/Debug/index` 节点权限（超管豁免）；节点由应用创建时登记的
 *     「接口调试」菜单/动作派生（见 ApplicationService::ensureApiDebugMenu）；
 *   - 应用身份按当前应用目录（app('http')->getName()）反查 cd_application，**不接受前端指定**；
 *   - 公共能力全部在 extend/base/ApiDebugService.php（本文件不引用 app\sys\*，交付边界要求）；
 *   - 响应格式用 {code,msg,data}（与 sys 侧一致，便于复用同一份前端 JS）——这是调试工具页，
 *     不适用业务接口的 {status,msg,data} 约定；
 *   - 多应用直解 URL：/{app_dir}/Debug/index
 *
 * 关闭策略：即便登录且有权限，仍需通过调试开关（`assertEmbeddedEnabled`：本机沿用 app_debug，
 * 远程必须显式配置 api_debug_enable=1）。
 */
class Debug extends Auth
{
    /**
     * 当前应用（按应用目录反查；未登记时抛错）
     */
    private function currentApp(): array
    {
        $appDir = (string) app('http')->getName();
        $app = ApplicationModel::where('app_dir', $appDir)->find();
        if (!$app) {
            throw new \RuntimeException('当前应用未在 cd_application 登记（app_dir=' . $appDir . '），无法确定调试上下文');
        }
        if ((int) $app['app_type'] !== ApiDebugService::APP_TYPE_API) {
            throw new \RuntimeException('当前应用不是 api 类型（app_type=' . (int) $app['app_type'] . '），不提供调试页');
        }
        return ['app_id' => $app['app_id'], 'app_dir' => $appDir];
    }

    /**
     * 调试页入口（关闭时返回 403 JSON，不渲染页面）
     */
    public function index()
    {
        try {
            $ctx = $this->currentApp();
            // 内置页准入（比 sys 后台更严）：非本机访问必须显式配置 api_debug_enable=1
            ApiDebugService::assertEmbeddedEnabled($ctx['app_id']);
        } catch (\Throwable $e) {
            return json(['code' => 1, 'msg' => $e->getMessage()], 403);
        }

        // 视图渲染走应用自身 view 目录（app/{应用}/view/debug/index.html）
        return view('debug/index', [
            'apiDebugAppId'  => $ctx['app_id'],
            'apiDebugAppDir' => $ctx['app_dir'],
        ]);
    }

    /**
     * 当前应用信息（前端首屏用；应用固定，无需下拉）
     */
    public function apps(): Json
    {
        return $this->respond(function () {
            $ctx = $this->currentApp();
            ApiDebugService::assertEmbeddedEnabled($ctx['app_id']);
            return [
                'apps'    => [['app_id' => $ctx['app_id'], 'name' => $ctx['app_dir'], 'app_dir' => $ctx['app_dir'], 'domain' => '', 'status' => 1]],
                'enabled' => true,
            ];
        });
    }

    /**
     * 接口清单（仅当前应用）
     */
    public function interfaces(): Json
    {
        return $this->respond(function () {
            $ctx = $this->currentApp();
            ApiDebugService::assertEmbeddedEnabled($ctx['app_id']);
            // 忽略前端传入的 app_id，恒用当前应用（防越权）
            return ApiDebugService::buildInterfaces($ctx['app_id'], trim((string) $this->param('keyword')));
        });
    }

    /**
     * 代理执行调试请求（仅限当前应用的路径，越权路径由 Service 的 normalizePath 拒绝）
     */
    public function send(): Json
    {
        return $this->respond(function () {
            $ctx = $this->currentApp();
            ApiDebugService::assertEmbeddedEnabled($ctx['app_id']);

            return ApiDebugService::proxy([
                'app_id'     => $ctx['app_id'],
                // 主键可为 int 自增或 CHAR(26) ULID（2026-09-26）：**不得 (int) 强转** ——
                // ULID 会被截成 1 → proxy() 的归属校验按 action_id=1 反查，恒报
                // "动作不存在或已删除（action_id=1）"，调试台无法发送请求。
                'action_id'  => (string) $this->param('action_id', ''),
                'path'       => $this->param('path', ''),
                'method'     => $this->param('method', 'POST'),
                'body_type'  => $this->param('body_type', 'form'),
                'body'       => $this->param('body', ''),
                'confirm'    => (int) $this->param('confirm', 0) === 1,
                'mode'       => $this->param('mode', 'auto'),
                'timeout'    => (int) $this->param('timeout', 10),
                'query'      => $this->decodeJsonField($this->param('query_json', '')),
                'headers'    => $this->decodeJsonField($this->param('headers_json', '')),
                // multipart 上传调试：文件以 base64 随 JSON 字段传入（[{field,name,content_base64}]）
                'files'      => $this->decodeJsonField($this->param('files_json', '')),
            ]);
        });
    }

    /**
     * 本地签发调试 token
     */
    public function token(): Json
    {
        return $this->respond(function () {
            $ctx = $this->currentApp();
            ApiDebugService::assertEmbeddedEnabled($ctx['app_id']);
            $uid = trim((string) $this->param('uid'));
            if ($uid === '') {
                throw new \RuntimeException('请先填写用户标识（uid）');
            }
            return ApiDebugService::signToken($ctx['app_id'], $uid);
        });
    }

    /**
     * 取参并还原 HTML 实体
     *
     * 与 sys 侧同源问题：TP 全局过滤会把 POST 值里的引号转成实体（&quot;），
     * 调试页的 path/body/JSON 字段必须字节级还原，否则发出去的请求体是错的。
     */
    private function param(string $key, $default = '')
    {
        $v = $this->_data[$key] ?? $default;
        if (is_array($v)) {
            return $default;
        }
        return htmlspecialchars_decode((string) $v, ENT_QUOTES);
    }

    /**
     * JSON 字符串字段解码（空串按空数组；非法 JSON 直接报错）
     */
    private function decodeJsonField(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException(
                '参数 JSON 解析失败：' . json_last_error_msg() . '（收到：' . mb_substr($raw, 0, 120) . '）'
            );
        }
        return $decoded;
    }

    /**
     * 统一响应包装：{code:0,msg:'',data:…} / 失败 {code:1,msg}
     */
    private function respond(callable $fn): Json
    {
        try {
            return json(['code' => 0, 'msg' => '', 'data' => $fn()]);
        } catch (\Throwable $e) {
            return json(['code' => 1, 'msg' => $e->getMessage()]);
        }
    }
}
