<?php
declare(strict_types=1);

namespace app\admin\controller;

use base\AjaxReturnResolver;
use think\response\Json;

/**
 * 接口取值字段代理（虚拟字段类型 39 `ajaxreturn` 的浏览器侧端点）—— admin 族蓝图
 *
 * 链路：列表/详情渲染占位 → public/admin/js/gtsys-ajaxreturn.js 收集本页主键
 *   → POST {应用}/AjaxReturn/index {menu_id, field, pks}
 *   → base\AjaxReturnResolver::handle()（权限自查 → 读 cd_field.config → 对接中心内核调接口）
 *   → {status:'00', data:{values:{主键:值, …}, empty:'—'}}
 *
 * 为什么独立成控制器（而非在各业务控制器上生成方法）：
 *   ① 免校验只需在 config/my.php 的 nocheck 里加**一条** `admin/AjaxReturn/index`
 *      （该列表以 admin/ 为历史前缀，各应用基类按当前应用名改写）——不必改 4 个 Admin 基类 + 2 个蓝图；
 *   ② 与 admin/Base/popupSource、icon、cellClickUrl、ColumnPref 同类的"无菜单落点的只读辅助入口"，
 *      故同样免校验 + **控制器内自查准入**（base\AjaxReturnResolver::canAccessMenu）。
 * 只读保证：只调端点取值回显，不落任何库；凭据（令牌）始终留在服务端。
 *
 * 本文件为蓝图：`admin` 由 build 期替换为应用目录（同时决定会话前缀，
 * 与蓝图 Admin.php 的 `session('admin')` 同源）。改本文件须同步三处实例：
 *   app/sys/controller/AjaxReturn.php、app/admin/controller/AjaxReturn.php；
 *   layadmin 族蓝图见 app/sys/template/layadmin/controller/AjaxReturn.php。
 */
class AjaxReturn extends Admin
{
    /** 批量取值（一页一次请求；单次最多 200 个主键，见 resolver::values） */
    public function index(): Json
    {
        return json(AjaxReturnResolver::handle(
            'admin',
            current_app_id(),
            (string) app('http')->getName(),
            (array) input('post.')
        ));
    }
}
