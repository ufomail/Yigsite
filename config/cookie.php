<?php
// +----------------------------------------------------------------------
// | Cookie设置
// | 2026-10-24（P1 安全整改）：会话 Cookie 默认 HttpOnly + SameSite=Lax；
// | secure 由 .env 的 [COOKIE] secure 控制（生产 HTTPS 置 1，本地 HTTP 保持 0）。
// +----------------------------------------------------------------------
use think\facade\Env;

return [
    // cookie 保存时间
    'expire'    => 0,
    // cookie 保存路径
    'path'      => '/',
    // cookie 有效域名
    'domain'    => '',
    //  cookies 启用安全传输（仅 HTTPS 发送）：生产 .env 设 COOKIE_SECURE=1
    'secure'    => (bool) Env::get('cookie.secure', false),
    // HttpOnly：禁止 JS 读取会话 Cookie（防 XSS 窃取 PHPSESSID）
    'httponly'  => true,
    // SameSite：Lax 可挡跨站 POST 携带 Cookie，同时不影响本站跳转/iframe 同源弹窗
    'samesite'  => 'Lax',
    // 是否使用 setcookie
    'setcookie' => true,
];
