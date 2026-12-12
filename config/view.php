<?php
// +----------------------------------------------------------------------
// | 模板设置
// +----------------------------------------------------------------------

$viewCachePath = dirname(__DIR__) . '/runtime/temp/';
if (!is_dir($viewCachePath)) {
    @mkdir($viewCachePath, 0755, true);
}

return [
    // 模板引擎类型使用Think
    'type'          => 'Think',
    // 模板编译缓存目录：必须绝对路径 —— PHP-FPM 的 cwd 不一定是项目根，
    // 相对 `./runtime/temp/` 会落到错误位置并在页面渲染时报 cache write error（登录页空白）
    'cache_path'    => $viewCachePath,
    // 默认模板渲染规则 1 解析为小写+下划线 2 全部转换小写 3 保持操作方法
    'auto_rule'     => 1,
    // 模板目录名
    'view_dir_name' => 'view',
    // 模板后缀
    'view_suffix'   => 'html',
    // 模板文件名分隔符
    'view_depr'     => DIRECTORY_SEPARATOR,
    // 模板引擎普通标签开始标记
    'tpl_begin'     => '{',
    // 模板引擎普通标签结束标记
    'tpl_end'       => '}',
    // 标签库标签开始标记
    'taglib_begin'  => '{',
    // 标签库标签结束标记
    'taglib_end'    => '}',
	
	
	'default_filter' => '',
	
	'taglib_pre_load'  => 'taglib\FragmentTag',
    'taglib_build_in'  =>  'cx,taglib\FragmentTag',
	
	'tpl_replace_string' => [
		'__PUBLIC__' => '',
	]
];
