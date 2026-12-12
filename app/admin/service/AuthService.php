<?php

namespace app\admin\service;
use \think\facade\Db; 

class AuthService
{

    /**
     * 根据用户名密码，验证用户是否能成功登陆
     * 
     * @param string $user
     * @param string $pwd
     * @throws \Exception
     * @return mixed
     */
    public static function checkLogin($user, $pwd) {
		// 登录表/登录字段约定从应用 config 读取（app_login_cfg，见 app/common.php）
		$cfg = app_login_cfg();
		// 口令不能进 where 条件（bcrypt 与历史 md5 两种哈希并存）：先按账号取行，再走
		// pwd_verify() 比对（2026-09-14 B 档，见 app/common.php 登录安全族）
		$info = \think\facade\Db::name($cfg['login_table'])
			->where($cfg['login_user_field'], $user)
			->find();
		if(!$info || !pwd_verify((string) $pwd, (string) ($info[$cfg['login_pwd_field']] ?? ''))){
			throw new \Exception("请检查用户名或者密码");
		}
		
		if(!$info['role']){
			$info['role'] = 1;	
		}
		
		$userF = $cfg['login_user_field'];
		if(!$info['username']){
			$info['username'] = $info[$userF];
		}
		$info['pk_id'] = $info[$cfg['login_pk']] ?? null;
		
		session('admin', $info);
		session('admin_sign', data_auth_sign($info));
		
		event('AdminLogin',$info);	//写入登录日志
		
        return true;
    }
    
    
}
