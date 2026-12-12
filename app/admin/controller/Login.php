<?php

namespace app\admin\controller;

use think\exception\ValidateException;
use think\Response;

class Login extends Admin
{
	/**
	 * 用户登录
	 */
	public function index()
	{
		if (!$this->request->isPost()) {
			// 验证码开关：应用级 config login_captcha（默认开），页面据此隐藏验证码输入
			$this->view->assign('captchaEnabled', (bool) app_cfg(null, 'login_captcha', 1));
			// 微信扫码开关：应用config wx_login_enabled（默认开）+ 微信凭证齐备才显示入口
			$wxConfigured = (string) app_cfg(null, 'wx_credential_code', '') !== ''
				|| ((string) app_cfg(null, 'wx_appid', '') !== '' && (string) app_cfg(null, 'wx_secret', '') !== '');
			$wxEnabled = (int) app_cfg(null, 'wx_login_enabled', 1) === 1 && $wxConfigured;
			$this->view->assign('wxEnabled', $wxEnabled);
			// 登录背景图（2026-12-02）：应用级 config ui_login_bg，空 = 沿用 login.css 的默认背景。
			// 以 JSON 注入而非裸拼 CSS，避免地址里的引号/尖括号污染样式或形成注入。
			$loginBg = (string) app_cfg(null, 'ui_login_bg', '');
			$this->view->assign('loginBg', $loginBg);
			$this->view->assign('loginBgJson', (string) json_encode(
				$loginBg,
				JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
			));
			return view('index');
		}

		$data = $this->request->only(explode(',', 'username,password,verify'), 'post');

		// 验证码：开启时校验（兼容全局万能验证码 captcha_master）；关闭时跳过
		// 缺失即空串：**不得**把 null 直接传给 captcha_check()（形参是 string，PHP 8 抛 TypeError → 整个登录 500）
		$verify = (string) ($data['verify'] ?? '');
		if (app_cfg(null, 'login_captcha', 1)) {
			if (!captcha_master_check($verify)) {
				throw new ValidateException('验证码错误');
			}
		}

		if ($this->checkLogin($data)) {
			// 登录成功跳转：应用级 config login_home 优先，缺省首页（见 docs/application-config-design.md §2.1）
			$home = (string) app_cfg(null, 'login_home', '');
			$this->success('登录成功', $home !== '' ? $home : url('admin/Index/index'));
		}
	}

	public function checkLogin(array $data): bool
	{
		// 登录表/登录字段约定从应用 config 读取（app_login_cfg，见 app/common.php）
		$cfg   = app_login_cfg();
		$userF = $cfg['login_user_field'];
		$pwdF  = $cfg['login_pwd_field'];
		$account = (string) ($data[$userF] ?? $data['username'] ?? '');
		$plain   = (string) ($data[$pwdF] ?? $data['password'] ?? '');

		// 登录失败锁定（B 档）：处于锁定窗口内直接拒绝，不查库（防撞库消耗）
		login_fail_check($account);

		try {
			// 注意：不能再把密文放进 where 查询——bcrypt 与历史 md5 两种哈希并存时
			// 单条 SQL 无法同时命中，必须按账号取行后用 pwd_verify() 比对（见 app/common.php 登录安全族）
			$info = \think\facade\Db::name($cfg['login_table'])->where($userF, $account)->find();
		} catch (\Throwable $e) {
			abort(config('my.error_log_code'), $e->getMessage());
		}

		if (!$info || !pwd_verify($plain, (string) ($info[$pwdF] ?? ''))) {
			login_fail_hit($account); // 累计失败次数，达阈值即写锁定截止时间
			throw new ValidateException('请检查用户名或者密码');
		}
		login_fail_clear($account); // 登录成功清零计数

		// 历史 md5 哈希透明升级为 bcrypt：登录成功后一次性完成，用户无感、无需数据迁移
		if (pwd_needs_rehash((string) $info[$pwdF])) {
			$newHash = pwd_make($plain);
			\think\facade\Db::name($cfg['login_table'])
				->where($cfg['login_pk'], $info[$cfg['login_pk']])
				->update([$pwdF => $newHash]);
			$info[$pwdF] = $newHash;
		}

		$info['username'] = $info[$userF] ?: $data['username'];
		$info['pk_id']    = $info[$cfg['login_pk']] ?? null;

		$this->buildAdminSession($info, $pwdF);

		return true;
	}

	/**
	 * 建立 admin 会话（密码登录与微信扫码登录共用，确保两条轨道完全同权）
	 *
	 * 负责：账号状态检查 / 多角色与超管判定 / 权限节点并集 / session 写入 / 登录日志。
	 * 敏感字段（密码哈希）不随会话落地。
	 *
	 * @param array  $info     用户行（须含 username、pk_id）
	 * @param string $pwdField 密码列名（用于剔除哈希）
	 * @throws ValidateException 账号被禁用
	 */
	protected function buildAdminSession(array $info, string $pwdField): void
	{
		// 账号状态检查（应用 config login_status_field，默认 status；字段缺失时不检查）
		$statusField = (string) app_cfg(null, 'login_status_field', 'status');
		$statusVal   = ($statusField !== '') ? ($info[$statusField] ?? null) : null;
		if ($statusVal !== null && (string) $statusVal !== '1') {
			throw new ValidateException('账号已被禁用，请联系管理员');
		}

		// 多角色：用户-角色关联以 cd_user_role 中间表为真源，统一经 user_role_ids() 查询（app/common.php）；
		// 未分配角色的账号按"无任何权限"处理（不回落超管，避免越权）
		$roleIds = user_role_ids($info['pk_id']);

		// 超级管理员（应用 config login_super_role，默认 1）跳过节点校验，nodes 留空
		$info['is_super'] = role_is_super($roleIds);
		$info['role_ids'] = $roleIds;

		// 租户上下文（T1）：登录时解析默认租户写入会话（owner 优先、其次最早加入）；
		// 未绑定租户为空 —— data_scope=3 时运行期 fail closed，不会回落成"不限"
		$info['tenant_id'] = default_tenant_id($info['pk_id']);

		// 全部角色的权限节点并集（节点格式统一由 node_url() 构造，见 docs/admin-app-design.md §2.3；
		// 按应用过滤 app_id，防跨应用权限节点渗透）
		$appId = \data\model\Application::where('app_dir', app('http')->getName())
			->whereNull('delete_time')->value('app_id');

		$info['nodes'] = $info['is_super'] ? [] : array_values(array_unique(
			\data\model\Access::where('role_id', 'in', $roleIds)
				->where('app_id', $appId)
				->column('purviewval')
		));

		// 敏感字段不随会话落地（哈希无必要进 session；与 api 端口径一致）
		unset($info[$pwdField], $info['password']);

		session('admin', $info);
		session('admin_sign', data_auth_sign($info));

		event('LoginLog', $info); // 写入登录日志
	}

	/**
	 * 验证码
	 */
	public function verify(): Response
	{
		ob_clean();
		return captcha();
	}

	/**
	 * 退出
	 */
	public function out(): Response
	{
		session('admin', null);
		return redirect(url('admin/Login/index'));
	}

	/** ticket 有效期（秒） */
	private const WX_TICKET_TTL = 300;

	/** 票据缓存键（按应用隔离，防同库多应用串票） */
	private function wxTicketKey(string $ticket): string
	{
		return 'wx_login_ticket:' . app('http')->getName() . ':' . $ticket;
	}

	/** state → ticket 映射缓存键（按应用隔离） */
	private function wxStateKey(string $state): string
	{
		return 'wx_login_state:' . app('http')->getName() . ':' . $state;
	}

	/** 写入 ticket 且不延长创建时的有效期 */
	private function wxSaveTicket(string $ticket, array $t): void
	{
		$left = (int) ($t['expires_at'] ?? 0) - time();
		if ($left <= 0) {
			\think\facade\Cache::delete($this->wxTicketKey($ticket));
			return;
		}
		\think\facade\Cache::set($this->wxTicketKey($ticket), $t, $left);
	}

	/**
	 * 生成扫码登录/绑定票据（匿名）：返回 ticket + 二维码 data URI
	 *
	 * 二维码内容 = 微信网页授权地址（state 映射到 ticket）；手机微信扫码后在微信内置浏览器完成 OAuth。
	 * mode=bind 时必须已登录（ticket 记录当前管理员 uid，供 PC 侧确认绑定）。
	 */
	public function qrTicket(): Response
	{
		if ((int) app_cfg(null, 'wx_login_enabled', 1) !== 1) {
			return json(['status' => '01', 'msg' => '微信登录未启用']);
		}

		$mode = (string) $this->request->get('mode', 'login');
		if (!in_array($mode, ['login', 'bind'], true)) {
			$mode = 'login';
		}
		$bindUser = '';
		if ($mode === 'bind') {
			$admin = session('admin');
			// 绑定票记录当前管理员 uid：会话数据还须通过签名校验，防被篡改后冒用他人身份
			if (empty($admin) || (string) session('admin_sign') !== data_auth_sign($admin)) {
				return json(['status' => '01', 'msg' => '登录已失效，请重新登录']);
			}
			$cfg      = app_login_cfg();
			$bindUser = (string) ($admin[$cfg['login_pk']] ?? '');
			if ($bindUser === '') {
				return json(['status' => '01', 'msg' => '登录会话缺少用户标识']);
			}
		}

		try {
			$ticket = bin2hex(random_bytes(16));
			$state  = bin2hex(random_bytes(8));
			// 公众号网页授权必须显式用 snsapi_userinfo：`snsapi_login` 属网站应用 qrconnect 口径，
			// 与公众号 open.weixin.qq.com/connect/oauth2/authorize 端点不匹配（扫码后授权会失败）
			$url    = \base\Wx::getAuthorizeUrl(
				$this->request->domain() . url('admin/Login/wxCallback'),
				$state,
				'snsapi_userinfo'
			);
			$qr = \base\QrCodeService::makeDataUri($url, ['size' => 220]);
		} catch (\Throwable $e) {
			\think\facade\Log::error('微信二维码生成失败: ' . $e->getMessage());
			return json(['status' => '01', 'msg' => '微信服务暂不可用，请稍后重试']);
		}

		try {
			\think\facade\Cache::set($this->wxStateKey($state), $ticket, self::WX_TICKET_TTL);
			\think\facade\Cache::set($this->wxTicketKey($ticket), [
				'mode'       => $mode,
				'status'     => 'pending',
				'session_id' => \think\facade\Session::getId(),
				'uid'        => '',
				'openid'     => '',
				'unionid'    => '',
				'bind_user'  => $bindUser,
				'app'        => app('http')->getName(),
				'expires_at' => time() + self::WX_TICKET_TTL,
			], self::WX_TICKET_TTL);
		} catch (\Throwable $e) {
			\think\facade\Log::error('微信二维码生成失败: ' . $e->getMessage());
			return json(['status' => '01', 'msg' => '服务暂不可用，请稍后重试']);
		}

		return json(['status' => '00', 'msg' => 'ok', 'data' => [
			'ticket' => $ticket,
			'qr'     => $qr,
			'expire' => self::WX_TICKET_TTL,
		]]);
	}

	/**
	 * 轮询票据状态（匿名）：只返回状态，不返回 uid/openid（防身份泄漏）
	 */
	public function qrStatus(): Response
	{
		if ((int) app_cfg(null, 'wx_login_enabled', 1) !== 1) {
			return json(['status' => '00', 'msg' => 'ok', 'data' => ['state' => 'expired']]);
		}
		$ticket = trim((string) $this->request->get('ticket', ''));
		try {
			$t = $ticket === '' ? null : \think\facade\Cache::get($this->wxTicketKey($ticket));
		} catch (\Throwable $e) {
			\think\facade\Log::error('微信扫码状态查询失败: ' . $e->getMessage());
			return json(['status' => '00', 'msg' => 'ok', 'data' => ['state' => 'expired']]);
		}
		// 缓存存在不代表有效：过期即按 expired 处理（TTL 到期与缓存淘汰不同步）
		if (!is_array($t) || (int) ($t['expires_at'] ?? 0) <= time()) {
			return json(['status' => '00', 'msg' => 'ok', 'data' => ['state' => 'expired']]);
		}
		return json(['status' => '00', 'msg' => 'ok', 'data' => ['state' => (string) $t['status']]]);
	}

	/**
	 * 微信授权回调（手机侧执行，匿名）
	 *
	 * state → ticket 校验（验后即删，一次性）；按 ticket.mode 分流：
	 *  - login：按绑定表定位账号，未绑定 → rejected（永不自动注册）；
	 *  - bind：仅采集 openid/unionid 写入 ticket，归属确认留在 PC 侧（密码二次确认）。
	 * 本端点不校验 session_id（手机侧没有 PC 会话）。
	 */
	public function wxCallback(): Response
	{
		if ((int) app_cfg(null, 'wx_login_enabled', 1) !== 1) {
			return $this->wxNotice('微信登录未启用');
		}

		$state  = trim((string) $this->request->get('state', ''));
		$ticket = $state === '' ? null : \think\facade\Cache::get($this->wxStateKey($state));
		if (!is_string($ticket) || $ticket === '') {
			return $this->wxNotice('二维码已失效，请在电脑上刷新后重试');
		}
		\think\facade\Cache::delete($this->wxStateKey($state)); // 一次性，防重放

		$t = \think\facade\Cache::get($this->wxTicketKey($ticket));
		if (!is_array($t)) {
			return $this->wxNotice('二维码已失效，请在电脑上刷新后重试');
		}
		// 过期二次校验：缓存条目尚在但已超过创建时有效期 → 视为失效
		if ((int) ($t['expires_at'] ?? 0) <= time()) {
			return $this->wxNotice('二维码已失效，请刷新后重试');
		}

		$code = trim((string) $this->request->get('code', ''));
		if ($code === '') {
			return $this->wxNotice('未获得微信授权码，请重试');
		}
		try {
			$tok = \base\Wx::oauthAccessToken($code);
		} catch (\Throwable $e) {
			\think\facade\Log::error('微信授权换取失败: ' . $e->getMessage());
			return $this->wxNotice('微信服务暂不可用，请稍后重试');
		}
		$openid  = (string) ($tok['openid'] ?? '');
		$unionid = isset($tok['unionid']) ? (string) $tok['unionid'] : '';
		if ($openid === '') {
			return $this->wxNotice('微信未返回 openid');
		}

		if (($t['mode'] ?? 'login') === 'bind') {
			// 绑定：仅采集微信身份，归属与密码确认在 PC 侧完成
			$t['status']  = 'confirmed';
			$t['openid']  = $openid;
			$t['unionid'] = $unionid;
			$this->wxSaveTicket($ticket, $t);
			return $this->wxNotice('已获取微信身份，请回到电脑上确认绑定');
		}

		// 登录分支整体兜底：绑定表/用户表/缓存任一环节异常都收敛为通用提示，详情只进日志
		try {
			$ch   = \data\service\UserBindService::CHANNEL_WECHAT;
			$bind = \data\service\UserBindService::findByIdentity($ch, $openid);
			if (!$bind && $unionid !== '') {
				$bind = \data\service\UserBindService::findByUnionid($ch, $unionid);
				if ($bind) {
					// 命中即补绑新 openid；先确认用户行仍存在，避免给已删用户刷脏绑定
					$cfg = app_login_cfg();
					$bu  = \think\facade\Db::name($cfg['login_table'])->where($cfg['login_pk'], (string) $bind['user_id'])->find();
					if ($bu) {
						\data\service\UserBindService::bind((string) $bind['user_id'], $ch, $openid, $unionid);
					}
				}
			}
			if ($bind) {
				$cfg  = app_login_cfg();
				$user = \think\facade\Db::name($cfg['login_table'])->where($cfg['login_pk'], (string) $bind['user_id'])->find();
				if (!$user) {
					// 脏绑定：用户已物理删除 → 软删旧绑定后按未绑定处理
					\data\service\UserBindService::unbind((string) $bind['user_id'], $ch);
					$bind = null;
				} else {
					$statusField = (string) app_cfg(null, 'login_status_field', 'status');
					$statusVal   = $statusField !== '' ? ($user[$statusField] ?? null) : null;
					if ($statusVal !== null && (string) $statusVal !== '1') {
						$t['status'] = 'rejected';
						$this->wxSaveTicket($ticket, $t);
						return $this->wxNotice('账号已被禁用，请联系管理员');
					}
					$t['status'] = 'confirmed';
					$t['uid']    = (string) $bind['user_id'];
					// 记下本次授权 openid：wxGrant 兑换前复查绑定归属，防扫码后绑定被换走仍可登录
					$t['openid'] = $openid;
					$this->wxSaveTicket($ticket, $t);
					return $this->wxNotice('登录确认成功，请回到电脑上用「确认登录」完成登录');
				}
			}
			$t['status'] = 'rejected';
			$this->wxSaveTicket($ticket, $t);
			return $this->wxNotice('请先用账号密码登录后台，访问 /admin/Login/wxBind 完成绑定');
		} catch (\Throwable $e) {
			\think\facade\Log::error('微信登录回调失败: ' . $e->getMessage());
			return $this->wxNotice('服务暂不可用，请稍后重试');
		}
	}

	/**
	 * PC 端一次性兑换登录态（匿名但需 ticket + 同一 PC 会话）
	 */
	public function wxGrant(): Response
	{
		if ((int) app_cfg(null, 'wx_login_enabled', 1) !== 1) {
			return json(['status' => '01', 'msg' => '微信登录未启用']);
		}
		$ticket = trim((string) $this->request->get('ticket', ''));
		try {
			$t = $ticket === '' ? null : \think\facade\Cache::get($this->wxTicketKey($ticket));
		} catch (\Throwable $e) {
			\think\facade\Log::error('微信扫码登录失败: ' . $e->getMessage());
			return json(['status' => '01', 'msg' => '服务暂不可用，请稍后重试']);
		}
		if (!is_array($t) || ($t['mode'] ?? 'login') !== 'login') {
			return json(['status' => '01', 'msg' => '二维码已失效，请刷新后重试']);
		}
		// 过期二次校验：缓存条目尚在但已超过创建时有效期 → 视为失效
		if ((int) ($t['expires_at'] ?? 0) <= time()) {
			return json(['status' => '01', 'msg' => '二维码已失效，请刷新后重试']);
		}
		// 票据按应用隔离：非本应用的票据一律拒绝
		if (($t['app'] ?? '') !== app('http')->getName()) {
			return json(['status' => '01', 'msg' => '二维码无效，请刷新后重试']);
		}
		if (($t['status'] ?? '') !== 'confirmed' || (string) ($t['uid'] ?? '') === '') {
			return json(['status' => '01', 'msg' => '尚未完成微信确认']);
		}
		// 防二维码截屏/日志外泄后异地兑换：必须与创建 ticket 的 PC 会话一致
		if ((string) ($t['session_id'] ?? '') !== \think\facade\Session::getId()) {
			return json(['status' => '01', 'msg' => '会话已变化，请刷新二维码重试']);
		}
		try {
			\think\facade\Cache::delete($this->wxTicketKey($ticket)); // 一次性
		} catch (\Throwable $e) {
			\think\facade\Log::error('微信扫码登录失败: ' . $e->getMessage());
			return json(['status' => '01', 'msg' => '服务暂不可用，请稍后重试']);
		}

		try {
			$cfg  = app_login_cfg();
			$info = \think\facade\Db::name($cfg['login_table'])->where($cfg['login_pk'], (string) $t['uid'])->find();
			// 扫码后绑定可能被换绑/解绑：兑换前以本次授权 openid 复查归属，防「扫旧绑定、登他人号」
			$bind = \data\service\UserBindService::findByIdentity(
				\data\service\UserBindService::CHANNEL_WECHAT,
				(string) ($t['openid'] ?? '')
			);
			if (!$bind || (string) $bind['user_id'] !== (string) $t['uid']) {
				return json(['status' => '01', 'msg' => '微信绑定已变更，请重新扫码']);
			}
		} catch (\Throwable $e) {
			\think\facade\Log::error('微信扫码登录失败: ' . $e->getMessage());
			return json(['status' => '01', 'msg' => '服务暂不可用，请稍后重试']);
		}
		if (!$info) {
			return json(['status' => '01', 'msg' => '账号不存在']);
		}
		$info['username'] = $info[$cfg['login_user_field']] ?? '';
		$info['pk_id']    = $info[$cfg['login_pk']] ?? null;
		try {
			$this->buildAdminSession($info, $cfg['login_pwd_field']);
		} catch (\Throwable $e) {
			\think\facade\Log::error('微信扫码登录失败: ' . $e->getMessage());
			return json(['status' => '01', 'msg' => '登录失败，请稍后重试']);
		}

		$home = (string) app_cfg(null, 'login_home', '');
		return json(['status' => '00', 'msg' => '登录成功', 'data' => [
			'url' => $home !== '' ? $home : (string) url('admin/Index/index'),
		]]);
	}

	/**
	 * 校验当前登录态（会话数据 + 签名一致），无效返回 null
	 *
	 * 绑定/解绑只允许本人自助：除会话存在外还必须通过签名校验，
	 * 防止会话数据被篡改后冒用他人身份绑定或解绑。
	 */
	private function wxAdminSession(): ?array
	{
		$admin = session('admin');
		if (!is_array($admin) || $admin === [] || (string) session('admin_sign') !== data_auth_sign($admin)) {
			return null;
		}
		return $admin;
	}

	/**
	 * 微信绑定页（仅本人自助，须已登录）
	 */
	public function wxBind(): Response
	{
		$admin = $this->wxAdminSession();
		if ($admin === null) {
			return redirect(url('admin/Login/index'));
		}
		$cfg = app_login_cfg();
		$uid = (string) ($admin[$cfg['login_pk']] ?? '');
		if ($uid === '') {
			return redirect(url('admin/Login/index'));
		}
		$bind = \data\service\UserBindService::bindOf($uid, \data\service\UserBindService::CHANNEL_WECHAT);
		// 开关与凭证口径与登录页一致：开关开 + 凭证齐备才展示绑定入口
		$wxConfigured = (string) app_cfg(null, 'wx_credential_code', '') !== ''
			|| ((string) app_cfg(null, 'wx_appid', '') !== '' && (string) app_cfg(null, 'wx_secret', '') !== '');
		$wxEnabled = (int) app_cfg(null, 'wx_login_enabled', 1) === 1 && $wxConfigured;
		$this->view->assign('wxEnabled', $wxEnabled);
		$this->view->assign('wxConfigured', $wxConfigured);
		$this->view->assign('wxBound', $bind !== null);
		$this->view->assign('wxBindTime', $bind ? date('Y-m-d H:i:s', (int) $bind['create_time']) : '');
		return view('wxbind');
	}

	/**
	 * 确认绑定（POST）：ticket 已由手机扫码采集微信身份 → 密码二次确认 → 写绑定行
	 */
	public function wxBindConfirm(): Response
	{
		if ((int) app_cfg(null, 'wx_login_enabled', 1) !== 1) {
			return json(['status' => '01', 'msg' => '微信登录未启用']);
		}
		$admin = $this->wxAdminSession();
		if ($admin === null) {
			return json(['status' => '01', 'msg' => '会话已失效，请重新登录']);
		}
		$cfg = app_login_cfg();
		$uid = (string) ($admin[$cfg['login_pk']] ?? '');
		if ($uid === '') {
			return json(['status' => '01', 'msg' => '会话已失效，请重新登录']);
		}
		$ticket = trim((string) $this->request->post('ticket', ''));
		try {
			$t = $ticket === '' ? null : \think\facade\Cache::get($this->wxTicketKey($ticket));
		} catch (\Throwable $e) {
			\think\facade\Log::error('微信绑定票据操作失败: ' . $e->getMessage());
			return json(['status' => '01', 'msg' => '服务暂不可用，请稍后重试']);
		}
		if (!is_array($t) || ($t['mode'] ?? '') !== 'bind') {
			return json(['status' => '01', 'msg' => '二维码已失效，请刷新后重试']);
		}
		// 票据按应用隔离 + 过期二次校验（缓存条目尚在不代表有效）
		if (($t['app'] ?? '') !== app('http')->getName() || (int) ($t['expires_at'] ?? 0) <= time()) {
			return json(['status' => '01', 'msg' => '二维码已失效，请刷新后重试']);
		}
		// 防二维码截屏/外泄后异地确认：必须与创建 ticket 的 PC 会话及申请人一致
		if ((string) ($t['session_id'] ?? '') !== \think\facade\Session::getId() || (string) ($t['bind_user'] ?? '') !== $uid) {
			return json(['status' => '01', 'msg' => '会话已变化，请刷新后重试']);
		}
		if (($t['status'] ?? '') !== 'confirmed' || (string) ($t['openid'] ?? '') === '') {
			return json(['status' => '01', 'msg' => '请先用手机微信扫码确认']);
		}

		$pwd     = (string) $this->request->post('password', '');
		$lockKey = 'wxbind:' . $uid;
		// 绑定/解绑的密码确认独立计数（与扫码登录锁定语义无关：扫码不走密码，不应被密码失败连坐）
		try {
			login_fail_check($lockKey, 'admin');
		} catch (\Throwable $e) {
			return json(['status' => '01', 'msg' => $e->getMessage()]);
		}
		try {
			$user = \think\facade\Db::name($cfg['login_table'])->where($cfg['login_pk'], $uid)->find();
		} catch (\Throwable $e) {
			\think\facade\Log::error('微信绑定密码校验失败: ' . $e->getMessage());
			return json(['status' => '01', 'msg' => '服务暂不可用，请稍后重试']);
		}
		if (!$user || !pwd_verify($pwd, (string) ($user[$cfg['login_pwd_field']] ?? ''))) {
			login_fail_hit($lockKey, 'admin');
			return json(['status' => '01', 'msg' => '密码错误']);
		}
		login_fail_clear($lockKey, 'admin');

		$unionid = (string) ($t['unionid'] ?? '');
		$r = \data\service\UserBindService::bind(
			$uid,
			\data\service\UserBindService::CHANNEL_WECHAT,
			(string) $t['openid'],
			$unionid !== '' ? $unionid : null
		);
		if (!$r['ok']) {
			return json(['status' => '01', 'msg' => $r['msg']]);
		}
		try {
			\think\facade\Cache::delete($this->wxTicketKey($ticket)); // 一次性
		} catch (\Throwable $e) {
			// 绑定已成功：删票失败只记日志，不影响成功响应（票据 TTL 到期自然失效）
			\think\facade\Log::error('微信绑定票据操作失败: ' . $e->getMessage());
		}
		return json(['status' => '00', 'msg' => '绑定成功']);
	}

	/**
	 * 解绑微信（POST）：密码二次确认后软删
	 */
	public function wxUnbind(): Response
	{
		if ((int) app_cfg(null, 'wx_login_enabled', 1) !== 1) {
			return json(['status' => '01', 'msg' => '微信登录未启用']);
		}
		$admin = $this->wxAdminSession();
		if ($admin === null) {
			return json(['status' => '01', 'msg' => '会话已失效，请重新登录']);
		}
		$cfg = app_login_cfg();
		$uid = (string) ($admin[$cfg['login_pk']] ?? '');
		if ($uid === '') {
			return json(['status' => '01', 'msg' => '会话已失效，请重新登录']);
		}
		$pwd     = (string) $this->request->post('password', '');
		$lockKey = 'wxbind:' . $uid;
		// 绑定/解绑的密码确认独立计数（与扫码登录锁定语义无关：扫码不走密码，不应被密码失败连坐）
		try {
			login_fail_check($lockKey, 'admin');
		} catch (\Throwable $e) {
			return json(['status' => '01', 'msg' => $e->getMessage()]);
		}
		try {
			$user = \think\facade\Db::name($cfg['login_table'])->where($cfg['login_pk'], $uid)->find();
		} catch (\Throwable $e) {
			\think\facade\Log::error('微信解绑密码校验失败: ' . $e->getMessage());
			return json(['status' => '01', 'msg' => '服务暂不可用，请稍后重试']);
		}
		if (!$user || !pwd_verify($pwd, (string) ($user[$cfg['login_pwd_field']] ?? ''))) {
			login_fail_hit($lockKey, 'admin');
			return json(['status' => '01', 'msg' => '密码错误']);
		}
		login_fail_clear($lockKey, 'admin');
		if (!\data\service\UserBindService::unbind($uid, \data\service\UserBindService::CHANNEL_WECHAT)) {
			return json(['status' => '01', 'msg' => '当前未绑定微信']);
		}
		return json(['status' => '00', 'msg' => '已解绑']);
	}

	/**
	 * 手机侧提示页（微信内置浏览器）
	 */
	protected function wxNotice(string $msg): Response
	{
		$html = '<!DOCTYPE html><html><head><meta charset="utf-8">'
			. '<meta name="viewport" content="width=device-width,initial-scale=1">'
			. '<title>微信登录</title></head>'
			. '<body style="font-family:-apple-system,Helvetica,Arial,sans-serif;background:#f7f7f7;margin:0;padding:48px 24px;">'
			. '<div style="max-width:420px;margin:0 auto;background:#fff;border-radius:8px;padding:24px;line-height:1.7;color:#333;">'
			. '<h3 style="margin:0 0 12px;">微信登录</h3>'
			. '<p style="margin:0;color:#555;">' . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . '</p>'
			. '</div></body></html>';
		return Response::create($html, 'html');
	}
}
