<?php
namespace app\api\controller;

use think\exception\ValidateException;

/**
 * api 应用登录（独立登录页，2026-09-14）
 *
 * 与 admin 蓝图 Login.php 同构，差异仅在"面向 JSON/页面混合"的响应方式：
 *   - GET  → 渲染本应用独立登录页 `app/{应用}/view/login/index.html`
 *   - POST → 校验账号密码（AJAX 返回 JSON、普通表单提交成功跳转/失败回显）
 * 登录表与字段由应用 config 决定（`app_login_cfg()`：login_table/login_user_field/login_pwd_field/login_pk，
 * 缺省回落 admin 表）；口令口径与 admin 完全一致：校验走 pwd_verify()（兼容现行 bcrypt
 * 与历史 md5(明文密码 + my.password_secrect)），历史 md5 登录成功后透明升级为 bcrypt。
 * 权限：角色经 `user_role_ids()`（cd_user_role 中间表），节点并集按应用 app_id 过滤（防跨应用节点渗透），
 * 超管（`role_is_super`）跳过节点校验。登录态写入 session，由 Auth 基类校验。
 */
class Login extends Auth
{
    /**
     * 登录页 / 登录提交
     */
    public function index()
    {
        $captchaEnabled = (bool) app_cfg(null, 'login_captcha', 1);

        if (!$this->request->isPost()) {
            return view('login/index', $this->loginViewVars($captchaEnabled));
        }

        $data = $this->request->only(explode(',', 'username,password,verify'), 'post');
        // 全局输入过滤（app/Request.php 的 html_in）会把引号转义，登录参数统一还原后再比对
        foreach ($data as $k => $v) {
            $data[$k] = is_string($v) ? htmlspecialchars_decode($v, ENT_QUOTES) : $v;
        }

        try {
            // 验证码：开启时校验（兼容全局万能验证码 captcha_master）
            if ($captchaEnabled) {
                $verify = (string) ($data['verify'] ?? '');
                if (!captcha_master_check($verify)) {
                    throw new ValidateException('验证码错误');
                }
            }
            $this->checkLogin($data);
        } catch (ValidateException $e) {
            if ($this->request->isAjax()) {
                return $this->ajaxReturn($this->errorCode, $e->getMessage());
            }
            // 普通表单提交：回显错误到登录页（不抛到框架异常页，保持体验）
            return view('login/index', $this->loginViewVars($captchaEnabled, $e->getMessage()));
        }

        $home = $this->homeUrl();
        if ($this->request->isAjax()) {
            return $this->ajaxReturn($this->successCode, '登录成功', ['url' => $home]);
        }
        return redirect($home);
    }

    /**
     * 退出登录
     */
    public function out()
    {
        $appDir = (string) app('http')->getName();
        session($appDir, null);
        session($appDir . '_sign', null);

        if ($this->request->isAjax()) {
            return $this->ajaxReturn($this->successCode, '已退出');
        }
        return redirect((string) url($appDir . '/Login/index'));
    }

    /**
     * 登录成功后的跳转地址：应用 config `login_home` 优先，缺省跳本应用**管理首页**
     * （2026-09-14 B14：原先跳「接口调试」页，现改为管理首页 Index/index，
     *  首页内提供「接口清单 / 接口调试」入口）
     */
    protected function homeUrl(): string
    {
        $home = trim((string) app_cfg(null, 'login_home', ''));
        return $home !== '' ? $home : (string) url(app('http')->getName() . '/Index/index');
    }

    /**
     * 登录页视图变量
     * @param bool   $captchaEnabled 是否启用验证码（应用 config login_captcha）
     * @param string $error          错误文案（回显在页面上）
     */
    protected function loginViewVars(bool $captchaEnabled, string $error = ''): array
    {
        $appDir = (string) app('http')->getName();
        $name   = (string) (\data\model\Application::where('app_dir', $appDir)
            ->whereNull('delete_time')->value('name') ?: $appDir);

        return [
            'captchaEnabled' => $captchaEnabled,
            'appName'        => (string) app_cfg(null, 'doc_title', $name),
            'successCode'    => (string) config('my.successCode'),   // 供前端判定 {status} 是否成功
            'error'          => $error,
        ];
    }

    /**
     * 账号密码校验 + 登录态写入（逻辑同 admin 蓝图 Login::checkLogin）
     *
     * @throws ValidateException 账号不存在 / 密码错误 / 账号被禁用
     */
    protected function checkLogin(array $data): bool
    {
        // 登录表/字段约定（应用 config，见 app/common.php 的 app_login_cfg）
        $cfg   = app_login_cfg();
        $userF = $cfg['login_user_field'];
        $pwdF  = $cfg['login_pwd_field'];

        $account = (string) ($data[$userF] ?? ($data['username'] ?? ''));
        $plain   = (string) ($data[$pwdF] ?? ($data['password'] ?? ''));

        // 登录失败锁定（B 档）：处于锁定窗口内直接拒绝，不查库（防撞库消耗）
        login_fail_check($account);

        // 登录表由应用 config 指定（骨架装配逻辑；默认 admin 表），此处按既有蓝图口径直查；
        // 注意：口令不能进 where 条件（bcrypt 与历史 md5 并存），先按账号取行再走 pwd_verify 比对
        try {
            $info = \think\facade\Db::name($cfg['login_table'])->where($userF, $account)->find();
        } catch (\Throwable $e) {
            abort(config('my.error_log_code'), $e->getMessage());
        }
        if (!$info || !pwd_verify($plain, (string) ($info[$pwdF] ?? ''))) {
            login_fail_hit($account); // 累计失败次数，达阈值即锁定
            throw new ValidateException('请检查用户名或者密码');
        }
        login_fail_clear($account); // 登录成功清零计数

        // 历史 md5 哈希透明升级为 bcrypt（登录成功后一次性完成，用户无感）
        if (pwd_needs_rehash((string) $info[$pwdF])) {
            $newHash = pwd_make($plain);
            \think\facade\Db::name($cfg['login_table'])
                ->where($cfg['login_pk'], $info[$cfg['login_pk']])
                ->update([$pwdF => $newHash]);
            $info[$pwdF] = $newHash;
        }

        $info['username'] = $info[$userF] ?? ($data['username'] ?? '');
        $info['pk_id']    = $info[$cfg['login_pk']] ?? null;

        // 账号状态检查（应用 config login_status_field，默认 status；字段缺失时不检查）
        $statusField = (string) app_cfg(null, 'login_status_field', 'status');
        $statusVal   = ($statusField !== '') ? ($info[$statusField] ?? null) : null;
        if ($statusVal !== null && (string) $statusVal !== '1') {
            throw new ValidateException('账号已被禁用，请联系管理员');
        }

        // 多角色（cd_user_role 中间表为真源）→ 超管判定 → 节点并集（按本应用 app_id 过滤）
        $roleIds = user_role_ids($info['pk_id']);
        $info['is_super'] = role_is_super($roleIds);
        $info['role_ids'] = $roleIds;

        $appId = \data\model\Application::where('app_dir', app('http')->getName())
            ->whereNull('delete_time')->value('app_id');
        $info['nodes'] = $info['is_super'] ? [] : array_values(array_unique(
            \data\model\Access::where('role_id', 'in', $roleIds)
                ->where('app_id', $appId)
                ->column('purviewval')
        ));

        // 密码字段不写入会话（避免敏感值随 session 序列化）
        unset($info[$pwdF], $info['password']);

        session(app('http')->getName(), $info);
        session(app('http')->getName() . '_sign', data_auth_sign($info));

        event('LoginLog', $info);   // 登录日志（与 admin 同事件；未注册监听者时为空操作）

        return true;
    }
}
