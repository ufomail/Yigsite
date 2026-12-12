<?php

/**
 * 已下沉：单一事实源在 `extend/base/config/sysblockmotion.php`
 *
 * 交付产物不含 `app/sys`；业务应用运行期由 `base\PlatformConfig` 回退读
 * `extend/base/config/`。本文件保留转发，只为兼容 sys 侧 `config('sysblockmotion')`。
 *
 * 改配置请改 `extend/base/config/sysblockmotion.php`，不要改这里。
 */
return require dirname(__DIR__, 3) . '/extend/base/config/sysblockmotion.php';
