<?php
/**
 * 前台应用中间件
 *
 * @author guangtui
 */

return [
    // 正式版路径规范化（2026-12-08）：/siteweb 前缀与 ?site= 调试参数 301/308 回根路径。
    // 必须最先执行：命中直接重定向，省掉后面解析站点/查库/缓存的开销。
    // 仅非调试环境生效，本地 `/siteweb/?site=code` 调试不受影响。
    \app\siteweb\middleware\CanonicalPath::class,
    // 域名/默认站 → 站点上下文（必须最先执行）
    \app\siteweb\middleware\SiteResolver::class,
    // 慢请求 / 4xx-5xx 日志（2026-12-01）：不阻塞出页，只追加文本
    \app\siteweb\middleware\Observability::class,
    // 动态响应加 ETag / Cache-Control（2026-12-01）
    \app\siteweb\middleware\CacheHeaders::class,
    // 整页缓存（2026-12-01）：内层，命中时连控制器都不进
    \app\siteweb\middleware\PageCache::class,
];
