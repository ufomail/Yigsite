<?php
namespace app\api\controller;

use base\ApiDebugService;

/**
 * API 管理首页 + 接口清单页（api 应用内置页面，蓝图文件）
 *
 * 定位：随 api 应用骨架克隆带上（app/sys/template/api/ → app/{应用}/），作为 api 应用的
 * **登录后落地页**（替代原「登录后直接跳调试页」），并提供独立的「接口清单」浏览页。
 *   - 应用身份按当前应用目录（`app('http')->getName()`）反查 cd_application，**不接受前端指定**；
 *   - 公共能力全部在 `extend/base/ApiDebugService.php`（本文件不引用 app\sys\*，交付边界要求）；
 *   - 接口清单与调试台**同源**：都是 cd_menu × cd_action 派生（`buildInterfaces()`），
 *     首页的调用量/最近错误来自 cd_log（骨架 ApiLog 中间件 + 全局异常日志写入）；
 *   - 多应用直解 URL：`/{app_dir}/Index/index`（首页）、`/{app_dir}/Index/interfaces`（接口清单）。
 *
 * 鉴权（与调试页同构）：继承 `Auth` —— 未登录跳本应用登录页；登录后需具备
 * `{app_dir}/Index/index` / `{app_dir}/Index/interfaces` 节点权限（超管豁免）。
 * 节点由应用创建时登记的「管理首页」菜单/动作派生（见 ApplicationService::ensureApiHomeMenu）。
 *
 * 与调试页的分工：**本页只读**（概览 + 清单），需要实际发请求调试时跳 `/{app_dir}/Debug/index`
 * （调试页另有 `api_debug_enable` 开关准入，本页不额外设开关，仅受登录与节点权限约束）。
 */
class Index extends Auth
{
    /**
     * 管理首页：接口规模 + 调用量 + 最近错误/调用
     */
    public function index()
    {
        try {
            $ctx = ApiDebugService::appContextByDir((string) app('http')->getName());
        } catch (\Throwable $e) {
            return json(['code' => 1, 'msg' => $e->getMessage()], 403);
        }

        // 统计窗口天数：?days=7（1~90，Service 内部收敛）
        $days = (int) request()->get('days', 7);

        return view('index/index', [
            'apiHomeAppId'  => $ctx['app_id'],
            'apiHomeAppDir' => $ctx['app_dir'],
            'apiHomeStats'  => ApiDebugService::stats($ctx['app_id'], $days),
            'apiHomeDebugEnabled' => ApiDebugService::isEnabled($ctx['app_id']),
        ]);
    }

    /**
     * 接口清单页：按控制器分组列出全部接口，支持关键字过滤
     */
    public function interfaces()
    {
        try {
            $ctx = ApiDebugService::appContextByDir((string) app('http')->getName());
        } catch (\Throwable $e) {
            return json(['code' => 1, 'msg' => $e->getMessage()], 403);
        }

        $keyword = trim((string) request()->get('keyword', ''));

        return view('index/interfaces', [
            'apiHomeAppId'   => $ctx['app_id'],
            'apiHomeAppDir'  => $ctx['app_dir'],
            'apiHomeKeyword' => $keyword,
            'apiHomeList'    => ApiDebugService::buildInterfaces($ctx['app_id'], $keyword),
        ]);
    }
}
