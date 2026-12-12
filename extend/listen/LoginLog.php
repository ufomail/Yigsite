<?php

//登录日志写入数据库

namespace listen;
use think\facade\Db;

class LoginLog
{
	
    public function handle($event): void{
        $data['application_name'] = app('http')->getName();
		$data['controller_name'] = request()->controller();
		$data['action_name'] = request()->action();
		$data['username'] = session(app('http')->getName().'.username');
		// 登录日志额外剔除授权码 code（显式合并默认键，避免覆盖默认脱敏集）
		$data['url'] = \base\HttpLogRedactor::url(request()->url(true), [
			'ticket', 'state', 'code', 'secret', 'wx_secret', 'wx_credential_code',
		]);
		$data['ip'] = request()->ip();
		$data['useragent'] = request()->server('HTTP_USER_AGENT');
		$data['create_time'] = time();
		$data['type'] = 1;
		
		\base\PkGen::insert('log', $data);
    }
}
