<?php

//异常日志写入数据库

namespace listen;
use think\facade\Db;

class ExceptionLog
{
	
    public function handle($event): void{
		$content = request()->except(['s', '_pjax']);
		if ($content) {
            foreach ($content as $k => $v) {
                if ((is_string($v) && strlen($v) > 200) || stripos($k, 'password') !== false) {
                    unset($content[$k]);
                }
            }
        }
		
        $data['application_name'] = app('http')->getName();
		$data['controller_name'] = request()->controller();
		$data['action_name'] = request()->action();
		$data['username'] = session(app('http')->getName().'.username');
		$data['url'] = \base\HttpLogRedactor::clampUrl(request()->url(true));   // 按 cd_log.url 列宽截断，避免 1406 把异常处理自身也打挂
		$data['ip'] = request()->ip();
		$data['useragent'] = request()->server('HTTP_USER_AGENT');
		$data['content'] = json_encode($content);
		$data['errmsg'] = $event;
		$data['create_time'] = time();
		$data['type'] = 3;
		
		\base\PkGen::insert('log', $data);
    }
	
}
