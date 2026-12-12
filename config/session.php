<?php
// +----------------------------------------------------------------------
// | 会话设置
// +----------------------------------------------------------------------
use think\facade\Env;

return [
    // session name
    'name'           => 'PHPSESSID',
    // SESSION_ID的提交变量,解决flash上传跨域
    'var_session_id' => '',
    // 驱动方式 支持 file cache
    // 2026-10-09：会话默认改走 **cache 驱动 + redis 存储**（键 = 缓存前缀 + 会话前缀 + sid，TTL 取下方 expire）
    // 回退：`.env` 里 `[SESSION] type = file`（或把这里默认值改回 file）——文件会话与 Redis 会话可并存，互不干扰
    'type'           => Env::get('session.type', 'cache'),
    // 存储连接标识 当type使用cache的时候有效（对应 config/cache.php 的 stores 键）
    'store'          => Env::get('session.store', 'redis'),
    // 过期时间
    'expire'         => 3600*12,
    // 前缀（Redis 里的最终键形如 `gtsys:sess:<sid>`，便于运维辨认与单独清理）
    'prefix'         => 'sess:',
];
