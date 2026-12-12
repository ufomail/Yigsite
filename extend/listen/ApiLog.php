<?php

//操作日志写入数据库
// 弃用说明（2026-09-06）：本监听器从未注册/触发（孤儿）。API 写操作日志已由全局中间件
// app/api/middleware/ApiLog.php（含蓝图 app/sys/template/api/middleware/ApiLog.php）承担，
// 语义更完整（非登录也记、写方法过滤、404/405 跳过、失败静默）。本文件保留待清理或直接删除。

namespace listen;
use think\facade\Db;

class ApiLog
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
		if (request()->uid) {
			$data['application_name'] = app('http')->getName();
			$data['controller_name'] = request()->controller();
			$data['action_name'] = request()->action();
			$data['username'] = request()->uid;
			$data['url'] = \base\HttpLogRedactor::clampUrl(request()->url(true));   // 按 cd_log.url 列宽截断（日志不得反噬主请求）
			$data['ip'] = request()->ip();
			$data['useragent'] = request()->server('HTTP_USER_AGENT');
			$data['content'] = json_encode($content);
			$data['create_time'] = time();
			$data['type'] = 2;
			// 查询构造器不触发模型事件 → ULID 主键表须显式补主键（PkGen 双时代兼容）
			Db::name('log')->insert(\base\PkGen::fill('log', $data));
		}
    }
}
