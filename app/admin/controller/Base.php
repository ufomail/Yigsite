<?php

namespace app\admin\controller;

class Base extends Admin
{
   
    /*修改密码（与运行时 sys/controller/Base.php 同款语义：校验旧密码后更新；登录表/主键列按应用 config 读取）
      口令口径（2026-09-14 B 档）：校验走 pwd_verify()（兼容历史 md5），写入一律 pwd_make()（bcrypt）；
      改密成功同时清零 pwd_reset（库 + 会话），解除「首登/重置后强制改密」闸门。*/
    public function password(){
	    if (!$this->request->isPost()){	
			// 强制改密场景（首登/被重置）：换说明文案，并让页面隐藏没处可去的「关闭」
			$isReset = pwd_reset_required();
			$this->view->assign([
				'pwdReset' => $isReset ? 1 : 0,
				'desc'     => $isReset
					? '首次登录或密码已被重置，设置新密码后即可继续使用后台。'
					: '修改后立即生效，下次登录请使用新密码。',
			]);
			return view('password');
		}else{
			$oldPassword = $this->request->post('old_password','','trim');
			$password = $this->request->post('password','','trim');
			// 新密码策略（2026-11-24）：空值 / 弱口令在写库前拦掉；判据与视图 validateFields 逐字一致
			$policyError = self::passwordPolicyError($password);
			if ($policyError !== '') {
				return json(['status'=>'01','msg'=>$policyError]);
			}
			// 当前登录用户主键：本应用登录会话（admin 占位，建应用时替换为 app_dir）内
			// 按应用 config 的 login_pk 键名读取（app_login_cfg，见 app/common.php）
			$cfg = app_login_cfg();
			$userId = session('admin.' . $cfg['login_pk']);
			if (!$userId) {
				return json(['status'=>'01','msg'=>'登录信息失效']);
			}
			// 校验旧密码：兼容历史 md5 与现行 bcrypt（不得再直接比对 md5 密文）
			$user = \think\facade\Db::name($cfg['login_table'])->where($cfg['login_pk'], $userId)->find();
			if (!$user || !pwd_verify($oldPassword, (string) ($user[$cfg['login_pwd_field']] ?? ''))) {
				return json(['status'=>'01','msg'=>'旧密码错误']);
			}
			// 待更新列：新密码一律 bcrypt；登录表含 pwd_reset 列时一并清零并同步会话
			$update = [$cfg['login_pwd_field'] => pwd_make($password)];
			if (array_key_exists('pwd_reset', $user)) {
				$update['pwd_reset'] = 0;
			}
			try {
				\think\facade\Db::name($cfg['login_table'])->where($cfg['login_pk'], $userId)->update($update);
				if (array_key_exists('pwd_reset', $user)) {
					session('admin.pwd_reset', 0);
					// 重签会话（2026-09-17）：admin_sign 是对整份会话数组的签名，
					// 改密只清 pwd_reset 不重签会让下一次请求被误判未登录（改密成功即被踢回登录页）
					session('admin_sign', data_auth_sign(session('admin')));
				}
			} catch (\Throwable $e) {
				abort(config('my.error_log_code'), $e->getMessage());
			}
            // 登录改密场景（强制改密闸门整页跳来，见 Admin.php 的 pwd_reset 闸门）：成功后跳首页，
            // 别把用户留在改密页。首页口径与登录一致 —— 应用 config login_home 优先，缺省本应用首页。
            // 非该场景（个人入口主动改密）保持原行为：只回 status/msg，由页面自己关窗。
            if (array_key_exists('pwd_reset', $user) && (int) ($user['pwd_reset'] ?? 0) === 1) {
                // url() 返回的是 think\route\Url 对象，直接塞进 json 会被序列化成 {}，
                // 前端拼地址就变成 "/admin/Base/[object Object]" → 404（2026-12-14 实测踩到）。
                // 这里必须显式转成字符串。
                $loginUrl = (string) url('admin/Login/index');
                // 强制改密（首登 / 被重置）成功后**要求用新口令重新登录**：
                // 口令已经变了，旧会话继续有效会让人误以为还在用旧口令，也验证不了新口令能否登录。
                // 清会话口径与 Login::out 一致。
                session('admin', null);
                session('admin_sign', null);
                return json(['status'=>'00','msg'=>'密码已更新，请用新密码重新登录','url'=>$loginUrl]);
            }
            return json(['status'=>'00','msg'=>'修改成功']);
		}
    }

	/**
	 * 新密码策略（与视图 validateFields.password.regexp 逐字一致；改一处必须同步另一处）
	 *
	 * 判据：6~20 位，且同时包含字母和数字。返回空串 = 通过。
	 * 服务端必须自己再查一遍：前端校验只是体验，直接 POST 能绕过 —— 而这里写库的是登录口令。
	 */
	private static function passwordPolicyError(string $password): string
	{
		if ($password === '') {
			return '新密码不能为空';
		}
		if (preg_match('/^(?![0-9]+$)(?![a-zA-Z]+$)[0-9A-Za-z]{6,20}$/', $password) !== 1) {
			return '新密码需 6~20 位，且同时包含字母和数字';
		}
		return '';
	}
	
	
	//获取oss的token以及key
	/**
	 * 操作结果页（F1/G10/D3，2026-11-12）
	 *
	 * 批量删除/导入/同步等“执行之后”的统一回执页：成功 / 部分成功 / 失败三态 + 失败清单。
	 * 打开方式：
	 *   · 前端 `gtsys.showResult({title,total,success,failed,items,message})`；
	 *   · 或服务方法返回 `__ui.result` 同结构（handleServiceResult 自动打开）。
	 *
	 * 参数走 query（items 为 JSON，最多回显 500 条）；模板显式 htmlspecialchars。
	 */
	public function result()
	{
		// items 是 JSON：必须用**不过滤**的原始值读取（默认过滤器会把引号实体化 → json_decode 失败）
		$raw = (string) $this->request->get('items', '', null);
		$items = [];
		if ($raw !== '') {
			$decoded = json_decode($raw, true);
			if (is_array($decoded)) {
				$items = array_slice(array_values(array_filter($decoded, 'is_array')), 0, 500);
			}
		}
		$lines = [];
		foreach ($items as $it) {
			$lines[] = (string) ($it['name'] ?? '') . '：' . (string) ($it['msg'] ?? '');
		}
		$this->view->assign([
			'title'    => mb_substr((string) input('get.title', '操作结果'), 0, 60),
			'total'    => max(0, (int) input('get.total', 0)),
			'success'  => max(0, (int) input('get.success', 0)),
			'failed'   => max(0, (int) input('get.failed', 0)),
			'items'    => $items,
			'copyText' => implode("\n", $lines),
			'back'     => (string) input('get.back', ''),
			// 可还原/不可逆等补充提示（批量操作回执用；空串时页面不渲染）
			'hint'     => mb_substr((string) input('get.hint', ''), 0, 120),
		]);
		return view('result');
	}

	public function getOssToken(){
		if(config('my.oss_status')){	
			$filename = $this->request->post('filename');
			$ossname = \utils\oss\OssService::setKey('01',['extension'=>end(explode('.', $filename))]);
			switch(config('my.oss_default_type')){
				case 'qiniuyun':
					$auth = new \Qiniu\Auth(config('my.qny_oss_accessKey'), config('my.qny_oss_secretKey'));
					$upToken = $auth->uploadToken(config('my.qny_oss_bucket'));
					$domain = config('my.qny_oss_domain');
					$key = $ossname;
					$res = ['token'=>$upToken,'key'=>$key];
				break;
				
				case 'ali':
					$options = array();
					$expire = 30;  //设置该policy超时时间是10s. 即这个policy过了这个有效时间，将不能访问。
					$now = time();
					$end = $now + $expire;
					$options['expiration'] = $this->gmtIso8601($end); /// 授权过期时间
					$conditions = array();
					array_push($conditions, array('bucket'=>config('my.ali_oss_bucket')));
					
					//$callbackUrl = 'http://b.cdlfvip.com/admin/Login/test';
					$callbackUrl = '{:url("admin/Login/aliOssCallBack")}';

					$callback_param = array('callbackUrl'=>$callbackUrl,
						'callbackBody'=>'${object}',
						'callbackBodyType'=>"application/x-www-form-urlencoded");
					$callback_string = json_encode($callback_param);

					$base64_callback_body = base64_encode($callback_string);
					
					$content_length_range = array();
					array_push($content_length_range, 'content-length-range');
					array_push($content_length_range, 0);
					array_push($content_length_range, 2048 * 1024 * 1024);
					array_push($conditions, $content_length_range);
					$options['conditions'] = $conditions;
					$policy = base64_encode(stripslashes(json_encode($options)));
					$sign = base64_encode(hash_hmac('sha1',$policy,config('my.ali_oss_accessKeySecret'), true));
					
					$domain = config('my.ali_oss_endpoint');
					$key = $ossname;
					
					$res = ['sign'=>$sign,'policy'=>$policy,'key'=>$key,'callback'=>$base64_callback_body,'OSSAccessKeyId'=>config('my.ali_oss_accessKeyId')];
				break;
			}
		}
		return json($res);
	}
	
	public function gmtIso8601($time) {
        $dtStr = date("c", $time);
        $mydatetime = new \DateTime($dtStr);
        $expiration = $mydatetime->format(\DateTime::ISO8601);
        $pos = strpos($expiration, '+');
        $expiration = substr($expiration, 0, $pos);
        return $expiration."Z";
    }

    /**
     * 清理运行缓存（顶栏「清除缓存」入口）
     *
     * 统一走 base\RuntimeCleaner：只清 cache/temp/apidbg/当前应用 runtime，
     * 不整目录删 runtime；清 cache 后若会话走文件缓存，需要重新登录。
     */
    public function clearData()
    {
        try {
            \base\RuntimeCleaner::clear();
        } catch (\Throwable $e) {
            return json(['status' => '01', 'msg' => $e->getMessage()]);
        }
        return json(['status' => '00', 'msg' => '删除成功']);
    }
  
	

}
