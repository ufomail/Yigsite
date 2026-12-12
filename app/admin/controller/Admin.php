<?php

namespace app\admin\controller;

use app\BaseController;
use think\exception\HttpResponseException;
use think\exception\ValidateException;

class Admin extends BaseController
{
	public function initialize(): void
	{
		$controller = $this->request->controller();
		$action     = $this->request->action();
		$app        = app('http')->getName();

		$sessionName = session('admin');
		$isValid     = session('admin_sign') === data_auth_sign($sessionName);

		// 会话空闲超时（B 档，应用 config login_idle_timeout，默认 0=关闭）：
		// 超时即清会话并回登录页；未启用时不写 session，行为与旧版一致
		if ($isValid && session_idle_expired()) {
			session('admin', null);
			session('admin_sign', null);
			$response = response('<script type="text/javascript">top.parent.frames.location.href="' . url('admin/Login/index') . '";</script>');
			throw new HttpResponseException($response);
		}

		// 会话重签（2026-09-17 修复）：data_auth_sign() 对整份会话数组签名，而空闲超时检查会写入
		// admin.last_active、改密会写入 admin.pwd_reset；只改会话不重签，
		// 会让下一次请求签名失配、被误判未登录（实测：首登强制改密成功后立即被踢回登录页）。
		if ($isValid) {
			session('admin_sign', data_auth_sign(session('admin')));
		}

		// 角色有效性守卫（2026-12-03）：会话里的 role_ids 是**登录时的快照**，角色被软删/停用后不会自动更新。
		// 页面级节点校验虽是实时查库（删角色会级联软删授权行 ⇒ 403），但 `login_only` 动作（上传族
		// Upload/uploadUeditor 等）**不校验节点**，它们内部的行级范围会因"取不到角色"回落"不限"
		// ⇒ 残留可见性口子（如在线图片管理能看到全部站点素材）。故快照失效即清会话、回登录页。
		if ($isValid && !role_snapshot_fresh(session('admin.role_ids'))) {
			session('admin', null);
			session('admin_sign', null);
			$response = response('<script type="text/javascript">top.parent.frames.location.href="' . url('admin/Login/index') . '";</script>');
			throw new HttpResponseException($response);
		}

		// 未登录跳转登录页：放行登录方法（action=login 的方法名约定）与本应用的登录控制器
		// （Login 由本蓝图 Login.php 克隆提供；登录/改密不占用动作类型，2026-09-08 起）
		if (!$isValid && $action !== 'login' && ($app !== 'admin' || $controller !== 'Login')) {
			// 回灌运行时修复（2026-09-11）：用 HttpResponseException 抛响应，替代 echo + exit()。
			// echo+exit 会**绕过框架响应管线**（中间件 / 事件 / 统一响应处理全部跳过），
			// 抛异常则交 ExceptionHandle 处理（其业务异常分支已显式排除 HttpResponseException，
			// 会放行给 parent::render），与其他未登录跳转行为一致。
			$response = response('<script type="text/javascript">top.parent.frames.location.href="' . url('admin/Login/index') . '";</script>');
			throw new HttpResponseException($response);
		}

		// 个人偏好类动作（2026-09-30 新增快捷入口定制）：只读写「当前登录用户自己的配置」，
		// 既不碰元数据也不碰业务数据，故不占用 cd_action 节点（普通角色天然无此节点），
		// 必须在此放行——否则非超管保存自己的快捷入口会被拦成「你没操作权限」。
		// 改密闸门同样放行：否则首登强制改密期间，弹窗里的 AJAX 会被重定向成改密页 HTML。
		$isPersonalAction = in_array(strtolower($action), ['quickoptions', 'quicksave', 'quickreset'], true);

		// 强制改密闸门（B 档）：管理员重置密码 / 新建账号后首登必须先改密（会话 pwd_reset=1）；
		// 放行改密页自身（Base/password）、登录/退出与列偏好接口，避免重定向死循环
		if ($isValid && pwd_reset_required() && $action !== 'password' && $action !== 'login'
			&& $controller !== 'Login' && $controller !== 'ColumnPref' && !$isPersonalAction) {
			$response = response('<script type="text/javascript">top.parent.frames.location.href="' . url('admin/Base/password') . '";</script>');
			throw new HttpResponseException($response);
		}

		// 免校验 URL 列表：nocheck 配置以 admin/ 为历史前缀，按当前应用名替换后统一小写
		$nocheck = [];
		foreach (config('my.nocheck') ?? [] as $val) {
			$nocheck[] = strtolower(preg_replace('/^admin(\/|$)/', $app . '$1', $val));
		}

		// 需要登录、但不需要节点的动作（IT-20261122-01-C）：上传族从 nocheck 移到这里。
		// 未登录仍会被上面的登录闸门拦下；登录用户不依赖 cd_action 节点即可上传。
		$loginOnly = [];
		foreach (config('my.login_only') ?? [] as $val) {
			$loginOnly[] = strtolower(preg_replace('/^admin(\/|$)/', $app . '$1', $val));
		}

		// 节点串统一由 node_url() 构造（全局唯一入口，见 docs/admin-app-design.md §2.3）
		$url = node_url($app, $controller, $action);

		// 超级管理员：登录时写入 is_super；兼容旧 session（无该键）按 role_id 实时判定
		$isSuper = (bool) session('admin.is_super') || role_is_super(session('admin.role_ids'));

		// 站点参数守卫（2026-12-02）：表单里的站点下拉是静态 SQL（会列出全部站点），
		// 客户账号可以改 POST 里的 site_id 往别站写。这里在入口统一拒绝，不依赖页面隐藏。
		if (!$isSuper) {
			$siteId = (int) ($this->request->param('site_id') ?: 0);
			if ($siteId > 0 && !$this->canAccessSite($siteId)) {
				throw new ValidateException('无权访问该站点');
			}
		}

		// 登录方法（action=login）与登录控制器（Login）不依赖登录态，一并免除节点权限校验
		// 免除节点校验：个人入口（password 修改本人密码，本身仍需校验旧密码；
		// ColumnPref 个人列偏好）、导入向导（startImport）、唯一性探针（checkUnique，生成器按
		// unique 字段自动追加，不在 cd_action、无法授权，只回构建表单内字段是否存在）与登录族（login / Login 控制器）
		if (!in_array($url, $nocheck) && !in_array($url, $loginOnly) && $action !== 'startImport'
			&& $action !== 'checkUnique' && $action !== 'password' && $action !== 'login'
			&& $action !== 'result'
			&& $controller !== 'Login' && $controller !== 'ColumnPref' && !$isPersonalAction) {
			// 节点校验走 has_node()：RBAC 节点 + cd_policy 策略（S1，2026-11-24）
			// 超管在 has_node 内部直通；但 deny 策略仍可覆盖超管（deny-overrides，刻意语义）
			if (!has_node($url)) {
				throw new ValidateException('你没操作权限');
			}
		}

		event('DoLog');

		// 站点配置由 config/base.php 与系统配置页（ConfigFileService）承载；
		// 不再从 cd_config 表读取（该表不存在，读取会抛 SQLSTATE 42S02 中断整个后台，2026-09-11 实测踩坑）

		// 计算应用上下文路径，供视图模板 _container.html 使用
		$app = app('http')->getName();
		$domains = config('app.domain_bind');
		if (in_array($app, $domains)) {
			$ctxPathUrl = $this->request->domain();
		} else {
			$mapPrefix  = getKeyByVal(config('app.app_map'), $app);
			$ctxPathUrl = $mapPrefix
				? $this->request->domain() . '/' . $mapPrefix
				: $this->request->domain() . '/' . $app;
		}
		$this->view->assign('ctxPathUrl', $ctxPathUrl);

		// 视图层按钮显隐（2026-10-22）：把当前用户的权限节点交给前端，节点口径与 node_url() 一致
		// （app/controller/action 全小写）。超管给空数组 + authIsSuper=1，前端据此全部放行。
		// 用途：列表工具栏/行按钮无权限时直接隐藏，而不是等点了才报「你没操作权限」
		// （后端校验仍在 initialize 里，保持双保险）。
		$authNodes = $isSuper ? [] : array_values((array) session('admin.nodes'));
		$this->view->assign('authNodes', $authNodes);
		$this->view->assign('authNodesJson', json_encode($authNodes, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
		$this->view->assign('authIsSuper', $isSuper ? 1 : 0);
	}

	/**
	 * 当前用户是否可访问指定站点（行级数据权限 owner 版）
	 *
	 * 仅用于入口参数守卫：超管/范围=0 时 data_scope_where 返回 null，直接放行。
	 *
	 * @param int $siteId
	 * @return bool
	 */
	protected function canAccessSite(int $siteId): bool
	{
		if ($siteId <= 0) {
			return false;
		}

		$query = \data\model\Site::where('id', $siteId);
		$scope = data_scope_where('owner_id');
		if (is_array($scope)) {
			$query->where($scope[0], $scope[1], $scope[2]);
		} elseif ($scope !== null) {
			$query->whereRaw((string) $scope);
		}

		return $query->count() > 0;
	}
}
