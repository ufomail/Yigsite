<?php
// +----------------------------------------------------------------------
// | 应用设置
// +----------------------------------------------------------------------

use think\facade\Env;

return [
    // 应用地址
    'app_host'         => Env::get('app.host', ''),
    // 应用的命名空间
    'app_namespace'    => '',
    // 是否启用路由
    'with_route'       => true,
    // 是否启用事件
    'with_event'       => true,

    // 默认应用（2026-10-20 起由 .env 的 [APP] DEFAULT_APP 配置；缺省回落 sys）
    // 只决定「URL 不带应用段」时的落点（多应用中间件读 config('app.default_app')），
    // 与元数据层的「默认应用」（cd_application.is_default）是两回事，别混用。
    'default_app'      => Env::get('app.default_app', 'sys'),
    // 默认时区（2026-10-20 起由 .env 的 [APP] DEFAULT_TIMEZONE 配置；缺省 Asia/Shanghai）
    'default_timezone' => Env::get('app.default_timezone', 'Asia/Shanghai'),

    // 应用映射（自动多应用模式有效）
    'app_map'          => [
		//'manage'	=> 'admin',
		//'supp'	=> 'supplier',
	],
    // 域名绑定（自动多应用模式有效）
    // ⚠ 生产（单域名三应用，2026-12-02 起）**留空**：前台路由是根路径（/p/about、/news…），
    //   由 nginx 按前缀分流 /admin /api /cli 与其余（见 docker/nginx-bt-rewrite.conf）。
    //   若在这里绑定域名，框架会强制所有路径进该应用，/api、/admin 会 404。
    //   真要用域名绑定时，键必须是**实际访问的域名**（曾因 zq.sy-l.com / zq.xy-l.com 一字之差线上 404）。
    'domain_bind'      => [
		//'admin.me'	=> 'admin',
		//'supplier.me'	=> 'supplier',
		//'api.vueadmin.com'	=> 'api',
        //'supplier.vueadmin.me'=> 'supp'
	],
    // 禁止URL访问的应用列表（自动多应用模式有效）
    'deny_app_list'    => [],
	
    // 异常页面的模板文件
    'exception_tmpl'   => app()->getThinkPath() . 'tpl/think_exception.tpl',

	'dispatch_success_tmpl' => app()->getRootPath() . 'extend/tpl/dispatch_jump.tpl',

    // 错误显示信息,非调试模式有效
    'error_message'    => '页面错误！请稍后再试～',
    // 显示错误信息
    'show_error_msg'   => true,
];
