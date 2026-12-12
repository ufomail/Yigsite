<?php
use think\facade\Env;

// +----------------------------------------------------------------------
// | 缓存设置
// +----------------------------------------------------------------------

return [
    // 默认缓存驱动
    'default' => Env::get('cache.driver', 'file'),

    // 缓存连接方式配置
    'stores'  => [
        'file' => [
            // 驱动方式
            'type'       => 'File',
            // 缓存保存目录
            'path'       => '',
            // 缓存前缀
            'prefix'     => '',
            // 缓存有效期 0表示永久缓存
            'expire'     => 0,
            // 缓存标签前缀
            'tag_prefix' => 'tag:',
            // 序列化机制 例如 ['serialize', 'unserialize']
            'serialize'  => [],
        ],
        // 更多的缓存连接
        // Redis（2026-10-09 启用；驱动来自 topthink/framework 的 cache\driver\Redis，需 php_redis 扩展）
        // 说明：`.env` 的 `[CACHE] driver` 决定默认驱动；改回 `file` 即回退（两套驱动可并存，互不干扰）
        'redis' => [
            'type'       => 'redis',
            'host'       => Env::get('cache.host', '127.0.0.1'),
            'port'       => (int) Env::get('cache.port', 6379),
            'password'   => Env::get('cache.password', ''),
            'select'     => (int) Env::get('cache.select', 0),
            'timeout'    => (float) Env::get('cache.timeout', 2.0),
            'persistent' => (bool) Env::get('cache.persistent', false),
            'prefix'     => Env::get('cache.prefix', 'gtsys:'),
            'expire'     => 0,
            'tag_prefix' => 'tag:',
            'serialize'  => [],
        ],
    ],
];
