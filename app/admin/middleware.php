<?php
/**
 * admin 前台应用级中间件
 *
 * @author guangtui
 */

return [
    // 写操作后失效前台整页缓存（2026-12-02）：后台直接改库不经过 api 的
    // purgeCache，没有这层的话运营改完要等 60 秒 TTL 才在前台可见。
    \app\admin\middleware\PageCacheInvalidate::class,
];
