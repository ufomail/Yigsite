<?php
// 全局中间件定义文件
return [
    // 跨域中间件（应用级白名单）：由 cd_application.config 的 cors_origins 驱动，
    // 替代框架内置 think\middleware\AllowCrossDomain（内置仅按 cookie.domain 回显，无法配白名单）
    app\api\middleware\Cors::class,
    // 限流中间件（2026-10-22）：按 IP/token 哈希分桶；配置见应用 config `api_rate_limit`
    app\api\middleware\RateLimit::class,
    // API 请求日志中间件（2026-09-06）：写操作（POST/PUT/PATCH/DELETE）记录 cd_log（type=2），
    // 失败静默不阻断请求
    app\api\middleware\ApiLog::class,
];
