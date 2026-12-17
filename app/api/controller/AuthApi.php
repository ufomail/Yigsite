<?php
/**
 * api 认证接口
 * ============================================================================
 * 与会话轨（`app/api/controller/Login.php` + `Auth.php`）并存：
 *   · 浏览器打开 `/api/Index/index` 走 session（骨架自带，给运维看接口清单/调试页）；
 *   · **AI Agent / 外部程序**走本控制器签发 JWT（`Authorization: <token>`）。
 *
 * 账号来源 = `app_login_cfg()`（应用 config 的 login_table / login_user_field /
 * login_pwd_field / login_pk），默认与 admin 共用 `user` 表 —— 建站人员
 * 不需要在接口应用里再维护一套账号。
 *
 * 口令口径与后台完全一致：`pwd_verify()`（兼容历史 md5 与现行 bcrypt），
 * 历史 md5 登录成功后透明升级为 bcrypt。
 *
 * @author guangtui
 */

namespace app\api\controller;

use app\api\service\SiteGrantService;
use base\ApiException;
use base\ApiProduct;
use base\miniapp\TokenService;
use think\exception\ValidateException;
use think\facade\Db;
use think\facade\Log;

class AuthApi extends Api
{
    /**
     * 登录公开；其余动作必须带 JWT。
     */
    protected $middleware = ['JwtAuth' => ['except' => ['login']]];

    /**
     * 账号密码登录
     *
     * POST /api/auth/login
     * Body: {"username":"admin","password":"demo123"}
     *
     * @return \think\response\Json
     */
    public function login()
    {
        return $this->run(function () {
            $username = $this->str('username');
            $password = (string) ($this->input()['password'] ?? '');

            if ($username === '' || $password === '') {
                throw new ValidateException('账号与密码不能为空');
            }

            // 可选图形验证码：默认关闭（程序调用不该被验证码卡住），
            // 需要防撞库时在应用 config 设 `api_login_captcha=1`
            if ((int) app_cfg(null, 'api_login_captcha', 0) === 1) {
                $code = $this->str('captcha');
                if (!captcha_master_check($code)) {
                    throw new ValidateException('验证码错误');
                }
            }

            $cfg     = app_login_cfg();
            $userF   = (string) $cfg['login_user_field'];
            $pwdF    = (string) $cfg['login_pwd_field'];
            $pk      = (string) $cfg['login_pk'];
            $table   = (string) $cfg['login_table'];

            login_fail_check($username);

            $user = Db::name($table)->where($userF, $username)->find();
            if (!$user || !pwd_verify($password, (string) ($user[$pwdF] ?? ''))) {
                login_fail_hit($username);
                throw new ValidateException('账号或密码错误');
            }
            login_fail_clear($username);

            // 历史 md5 透明升级
            if (pwd_needs_rehash((string) $user[$pwdF])) {
                Db::name($table)->where($pk, $user[$pk])->update([$pwdF => pwd_make($password)]);
                $user[$pwdF] = pwd_make($password);
            }

            $statusField = (string) app_cfg(null, 'login_status_field', 'status');
            if ($statusField !== '' && isset($user[$statusField]) && (string) $user[$statusField] !== '1') {
                throw new ValidateException('账号已被禁用');
            }
            if (isset($user['delete_time']) && !empty($user['delete_time'])) {
                throw new ValidateException('账号不存在或已删除');
            }

            $uid   = (string) $user[$pk];
            $token = TokenService::issue($uid);

            event('LoginLog', $user);

            $context = $this->accountContext($uid);

            return $this->ajaxReturn($this->successCode, '登录成功', [
                'token'      => $token,
                'token_type' => 'raw',   // 直接放在 Authorization 头，前缀 Bearer 也兼容
                'expires_in' => (int) app_cfg(null, 'jwt_expire', 7200),
                'user'       => $this->publicUser($user, $cfg),
                'product'    => $context['product'],
                'is_super'   => $context['is_super'],
                'global_capabilities' => $context['global_capabilities'],
                'tenant'     => $context['tenant'],
                'sites'      => $context['sites'],
            ], $token);
        });
    }

    /**
     * 当前登录用户
     *
     * GET /api/auth/me
     *
     * @return \think\response\Json
     */
    public function me()
    {
        return $this->run(function () {
            $cfg  = app_login_cfg();
            $user = $this->request->user ?? [];

            $context = $this->accountContext($this->userId());

            return $this->ajaxReturn($this->successCode, 'ok', [
                'user'       => $this->publicUser(is_array($user) ? $user : [], $cfg),
                'product'    => $context['product'],
                'is_super'   => $context['is_super'],
                'global_capabilities' => $context['global_capabilities'],
                'tenant'     => $context['tenant'],
                'sites'      => $context['sites'],
            ]);
        });
    }

    /**
     * 退出登录（把当前 token 写入黑名单）
     *
     * POST /api/auth/logout
     *
     * @return \think\response\Json
     */
    public function logout()
    {
        return $this->run(function () {
            $token = trim((string) $this->request->header('Authorization'));
            $token = (string) preg_replace('/^Bearer\s+/i', '', $token);

            if ($token !== '') {
                try {
                    TokenService::revoke($token);
                } catch (\Throwable $e) {
                    // 已过期/格式异常：没有可注销的有效期，直接视为已退出
                    Log::info('[api] logout 忽略无效 token：' . $e->getMessage());
                }
            }

            return $this->ajaxReturn($this->successCode, '已退出登录');
        });
    }

    /**
     * 刷新 token（旧 token 立即失效）
     *
     * POST /api/auth/refresh
     *
     * @return \think\response\Json
     */
    public function refresh()
    {
        return $this->run(function () {
            $uid = $this->userId();
            if ($uid === '') {
                throw new \RuntimeException('当前登录态缺少用户标识');
            }

            $old = trim((string) $this->request->header('Authorization'));
            $old = (string) preg_replace('/^Bearer\s+/i', '', $old);

            $token = TokenService::issue($uid);
            if ($old !== '') {
                try {
                    TokenService::revoke($old);
                } catch (\Throwable $e) {
                    Log::info('[api] refresh 旧 token 注销跳过：' . $e->getMessage());
                }
            }

            return $this->ajaxReturn($this->successCode, '刷新成功', [
                'token'      => $token,
                'token_type' => 'raw',
                'expires_in' => (int) app_cfg(null, 'jwt_expire', 7200),
            ], $token);
        });
    }

    /**
     * 操作权限预检
     *
     * POST /api/auth/can
     * Body: {"site":"kesui","action":"page/update"}（动作同时兼容 page.update）
     *
     * 返回 allowed/required_level/current_level 等结构化结果；
     * 这是“查询”接口，成功时 HTTP/信封仍为 200，无权限时 allowed=false + code。
     * 真正的写操作仍由各业务接口的服务端守卫做最终校验。
     *
     * @return \think\response\Json
     */
    public function can()
    {
        return $this->run(function () {
            $uid     = $this->userId();
            $siteKey = trim($this->str('site'));
            $rawAct  = strtolower(trim($this->str('action')));
            if ($siteKey === '') {
                throw new ValidateException('缺少 site');
            }
            if ($rawAct === '') {
                throw new ValidateException('缺少 action');
            }

            $actionKey = str_replace('.', '/', $rawAct);
            $parts     = explode('/', $actionKey, 2);
            if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
                throw new ApiException('动作格式应为 controller/action 或 controller.action：' . $rawAct, 'ACTION_UNKNOWN');
            }
            $need = SiteGrantService::levelFor($parts[0], $parts[1]);

            $isSuper = SiteGrantService::isSuper($uid);
            $site    = \app\api\service\SiteApiService::findSite($siteKey, false);
            $current = 0;
            if ($site !== null) {
                $current = $isSuper ? SiteGrantService::L_ADMIN : SiteGrantService::levelOf($uid, (int) $site->id);
            }

            $data = [
                'allowed'             => false,
                'action'              => $parts[0] . '/' . $parts[1],
                'site'                => $site ? [
                    'id'   => (int) $site->id,
                    'code' => (string) $site->code,
                    'name' => (string) $site->name,
                ] : ['key' => $siteKey],
                'is_super'            => $isSuper,
                'required_level'      => $need,
                'required_level_name' => SiteGrantService::levelName($need),
                'current_level'       => $current,
                'current_level_name'  => $current > 0 ? SiteGrantService::levelName($current) : '无授权',
                'code'                => null,
                'reason'              => null,
            ];

            if ($site === null) {
                $data['code']   = 'SITE_FORBIDDEN';
                $data['reason'] = '站点不存在或无权操作';
                return $this->ok($data, '无权限');
            }

            if (!ApiProduct::apiEnabled($uid)) {
                $data['code']   = 'FEATURE_NOT_ENABLED';
                $data['reason'] = '当前产品/套餐未开放 API';
                return $this->ok($data, '未开放 API');
            }

            if ($need >= SiteGrantService::L_SUPER && !$isSuper) {
                $data['code']   = 'SUPER_ONLY';
                $data['reason'] = '该操作仅限管理员';
                return $this->ok($data, '无权限');
            }

            if ($isSuper) {
                $data['allowed'] = true;
                return $this->ok($data, '允许');
            }

            if ($current === 0) {
                $data['code']   = 'SITE_FORBIDDEN';
                $data['reason'] = '站点不存在或无权操作';
                return $this->ok($data, '无权限');
            }

            if ($current < $need) {
                $data['code']   = 'SITE_LEVEL_REQUIRED';
                $data['reason'] = '当前账号对该站点的权限不足（' . SiteGrantService::levelName($current)
                    . '），该操作需要' . SiteGrantService::levelName($need) . '档';
                return $this->ok($data, '权限不足');
            }

            $data['allowed'] = true;
            return $this->ok($data, '允许');
        });
    }

    /**
     * 当前账号的产品身份、权限与站点上下文
     *
     * @param string $uid
     * @return array
     */
    private function accountContext(string $uid): array
    {
        $isSuper = SiteGrantService::isSuper($uid);

        return [
            'product'             => ApiProduct::info(),
            'is_super'            => $isSuper,
            'global_capabilities' => ApiProduct::globalCapabilities($isSuper),
            'tenant'              => ApiProduct::tenantInfo($uid),
            'sites'               => $this->siteOptions($uid),
        ];
    }

    /**
     * 当前账号可管理的站点（2026-12-03 起按站点授权收窄：超管=全部启用站点，普通账号=被授权站点）
     *
     * @param string $uid 当前登录账号主键
     * @return array
     */
    private function siteOptions(string $uid): array
    {
        $rows    = SiteGrantService::grantedSites($uid, true);
        $isSuper = SiteGrantService::isSuper($uid);

        foreach ($rows as &$row) {
            $model = \data\model\Site::find((int) $row['id']);
            $row['urls'] = $model ? \app\api\service\SiteApiService::siteUrls($model) : [];
            // 站点档位：超管等价于管理档；普通账号读取 cd_site_user.level
            $level = $isSuper ? SiteGrantService::L_ADMIN : SiteGrantService::levelOf($uid, (int) $row['id']);
            $row['level']        = $level;
            $row['level_name']   = SiteGrantService::levelName($level);
            $row['capabilities'] = ApiProduct::siteCapabilities($level, $isSuper);
        }
        unset($row);

        return $rows;
    }

    /**
     * 去掉口令类字段后的用户信息
     *
     * @param array $user
     * @param array $cfg
     * @return array
     */
    private function publicUser(array $user, array $cfg): array
    {
        unset($user[$cfg['login_pwd_field'] ?? 'pwd'], $user['pwd'], $user['password'], $user['secret']);
        unset($user['access_hash'], $user['refresh_hash'], $user['openid'], $user['unionid'], $user['session_key']);

        return $user;
    }
}
