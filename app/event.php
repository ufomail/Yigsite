<?php
// 事件定义文件
return [
    'bind'      => [
		
    ], 

    'listen'    => [
        // 注：语言字典（cd_language）启用语言并入 TP 语言包配置改由 Service 钩子完成
        // （\base\DbLang::register()，注册于 app/service.php）——必须早于 Lang 实例化，
        // AppInit 太晚（Lang 已快照旧 config），原因见 extend/base/DbLang.php 类注释。
        'AppInit'  => [],
        'HttpRun'  => [],
        'HttpEnd'  => [],
        'LogLevel' => [],
        'LogWrite' => [],
		'ExceptionLog'=>['listen\ExceptionLog'],	//异常日志
		'LoginLog'=>['listen\LoginLog'],	//登录日志
		'DoLog'=>['listen\DoLog'],	//操作日志
    ],

    'subscribe' => [
    ],
]; 
 