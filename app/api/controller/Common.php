<?php

namespace app\api\controller;
use base\miniapp\TokenService;   // 小程序/API JWT 生命周期（extend/base/miniapp，2026-10-23 抽出）
use think\App;
use think\facade\Log;
use think\exception\FuncNotFoundException;

class Common
{
    
	protected $request;
    protected $app;
	
	protected $_data;
	protected $successCode;
	protected $errorCode;
	
    /**
     * 构造方法
     * @access public
     * @param  App  $app  应用对象
     */
    public function __construct(App $app)
    {
		//exit('禁止访问');
        $this->app     = $app;
        $this->request = $this->app->request;
		// 统一取参（2026-09-14 修复）：原先用 isJson() 分流 —— 但 TP 的 isJson() 判定的是 **Accept 头**
		// （前端 jQuery dataType:'json' 会带 Accept: application/json，而请求体其实仍是表单编码），
		// 于是表单体被 json_decode() 解析失败 → 入参整体丢失，调试页表现为「接口路径不能为空」。
		// 现在统一取 param()：TP 已按**真实 Content-Type** 解析请求体（JSON 并入 post，表单走 $_POST）。
		// 注意：禁止再直接读 php://input 原始流——部分 SAPI（如 `php think run`）二次读流为空。
		$this->_data = $this->request->param();
		
		$this->_data['timestamp'] = date('Y-m-d H:i:s', time());
		
		$this->successCode = config('my.successCode');
		$this->errorCode = config('my.errorCode');

		// 请求入参日志开关：应用级 input_log 优先，未配置回退全局 my.api_input_log
		if (app_cfg(null, 'input_log', config('my.api_input_log'))) {
			Log::info('接口地址：'.request()->pathinfo().',接口输入：'.print_r($this->_data,true));
		}
    }
	
	 /**
     * 生成token
     * @param  uid 用户UID
     * JWT 参数：优先应用级 config（jwt_iss/jwt_aud/jwt_secret/jwt_expire，见
     * docs/application-config-design.md §2.2），未配置键回退全局 my.* 默认
     */
	protected function setToken($uid){
		// JWT 参数与应用配置的读取统一收口到 base\miniapp\TokenService；
		// 保留本方法签名，存量控制器无需改调用点。
		return TokenService::issue((string) $uid);
	}
	
	//接口返回
	protected function ajaxReturn($status,$msg,$data='',$token=''){
		$res = ['status'=>$status,'msg'=>$msg];
		!empty($data) && $res['data'] = $data;
		!empty($token) && $res['token'] = $token;
		return json($res);
	}

	/**
	 * 统一成功响应（2026-10-22 小程序/API 收口）
	 *
	 * 与 `ajaxReturn()` 同信封，只是把"成功码 + msg"的默认值收在一处，
	 * 新协议端点（Wx/Pay/Upload）不再各自散写 `$this->successCode, '操作成功'`。
	 */
	protected function ok($data = '', string $msg = '操作成功')
	{
		return $this->ajaxReturn($this->successCode, $msg, $data);
	}

	/**
	 * 统一失败响应
	 *
	 * @param string     $msg  面向客户端的错误文案（不得含 SQL/密钥/堆栈）
	 * @param string|int $code 业务码；缺省用应用错误码（默认 201）
	 */
	protected function fail(string $msg, $code = null)
	{
		return $this->ajaxReturn($code ?? $this->errorCode, $msg);
	}

	/**
	 * 当前 JWT 用户主键（JwtAuth 写入 request->uid；客户端凭证为 `c:{client_id}`）
	 */
	protected function uid(): string
	{
		return (string) ($this->request->uid ?? '');
	}

	/**
	 * 账号密码登录（2026-09-08 蓝图认证方法，公开接口：/Common/loginByPassword）
	 * 登录表/账号列/密码列/主键经 app_login_cfg() 按应用 config 读取
	 * （api 应用请在应用 config 配 login_table/login_user_field/login_pwd_field/login_pk，
	 *  缺省回退全局默认 admin.username/password，一般需显式配置指向实际用户表）
	 * 密码口径（2026-09-14 B 档）：校验走 pwd_verify()，兼容现行 bcrypt 与历史
	 * md5(密码 + my.password_secrect)；历史 md5 校验通过后透明升级为 bcrypt。
	 * @param string username 账号  @param string password 密码
	 * @return json {status:成功码, token, data:{uid}}；成功码/失败码取 my.successCode/errorCode
	 */
	public function loginByPassword(){
		$userF = trim((string) $this->_data['username'] ?? '');
		$pwdF  = (string) ($this->_data['password'] ?? '');
		if ($userF === '' || $pwdF === '') {
			return $this->ajaxReturn($this->errorCode,'账号密码不能为空');
		}
		$cfg = app_login_cfg();
		// 口令不能进 where（两种哈希并存）：按账号取行后 pwd_verify 比对
		$user = \think\facade\Db::name($cfg['login_table'])
			->where($cfg['login_user_field'], $userF)
			->find();
		if (!$user || !pwd_verify($pwdF, (string) ($user[$cfg['login_pwd_field']] ?? ''))) {
			return $this->ajaxReturn($this->errorCode,'账号或密码错误');
		}
		// 历史 md5 透明升级为 bcrypt
		if (pwd_needs_rehash((string) $user[$cfg['login_pwd_field']])) {
			\think\facade\Db::name($cfg['login_table'])
				->where($cfg['login_pk'], $user[$cfg['login_pk']])
				->update([$cfg['login_pwd_field'] => pwd_make($pwdF)]);
		}
		$uid  = $user[$cfg['login_pk']];
		$data = ['uid'=>$uid,'username'=>$user[$cfg['login_user_field']] ?? $userF];
		return $this->ajaxReturn($this->successCode,'登录成功',$data,$this->setToken($uid));
	}

	/**
	 * 发送短信验证码（2026-09-08 蓝图认证方法骨架，公开接口：/Common/sendSmsCode）
	 * 生成 6 位验证码存缓存（键 sms_code:{mobile}，TTL=应用 config login_sms_ttl，默认 300 秒），
	 * 发送动作触发事件 event('SmsSend',[mobile,code,ttl]) —— 请按短信服务商注册该事件监听器
	 * （或在方法体内二开直接调用短信 SDK）完成真实下发；未接入监听时接口仅生成缓存码，不真实发送。
	 * 联调便利：应用 config sms_debug_code=1 时响应附 data.code（生产务必关闭）。
	 * @param string mobile 手机号（11 位）
	 */
	public function sendSmsCode(){
		$mobile = trim((string) ($this->_data['mobile'] ?? ''));
		if (!preg_match('/^1\d{10}$/', $mobile)) {
			return $this->ajaxReturn($this->errorCode,'手机号格式不正确');
		}
		$code = (string) random_int(100000, 999999);
		$ttl  = (int) app_cfg(null, 'login_sms_ttl', 300);
		\think\facade\Cache::set('sms_code:' . $mobile, $code, $ttl);
		event('SmsSend', ['mobile' => $mobile, 'code' => $code, 'ttl' => $ttl]);
		$data = app_cfg(null, 'sms_debug_code', 0) ? ['code' => $code] : [];
		return $this->ajaxReturn($this->successCode,'验证码已发送',$data);
	}

	/**
	 * 手机号 + 短信验证码登录（2026-09-08 蓝图认证方法，公开接口：/Common/loginBySms）
	 * 先调 /Common/sendSmsCode 取码；本方法校验缓存码后按登录表手机号列定位用户并签发 token。
	 * 手机号列名 = 应用 config login_mobile_field（缺省 mobile），随登录表经 app_login_cfg() 定位。
	 * @param string mobile 手机号  @param string code 短信验证码
	 */
	public function loginBySms(){
		$mobile = trim((string) ($this->_data['mobile'] ?? ''));
		$code   = trim((string) ($this->_data['code'] ?? ''));
		if ($mobile === '' || $code === '') {
			return $this->ajaxReturn($this->errorCode,'手机号与验证码不能为空');
		}
		$cached = \think\facade\Cache::get('sms_code:' . $mobile);
		if ($cached === null || $cached !== $code) {
			return $this->ajaxReturn($this->errorCode,'验证码错误或已过期');
		}
		\think\facade\Cache::delete('sms_code:' . $mobile); // 验证通过即失效（防重放）
		$cfg = app_login_cfg();
		$mobileField = (string) app_cfg(null, 'login_mobile_field', 'mobile');
		$user = \think\facade\Db::name($cfg['login_table'])->where($mobileField, $mobile)->find();
		if (!$user) {
			return $this->ajaxReturn($this->errorCode,'该手机号未注册');
		}
		$uid  = $user[$cfg['login_pk']];
		$data = ['uid'=>$uid,'mobile'=>$mobile];
		return $this->ajaxReturn($this->successCode,'登录成功',$data,$this->setToken($uid));
	}
	
	public function __call($method, $args){
        throw new FuncNotFoundException('方法不存在',$method);
    }
	
}
