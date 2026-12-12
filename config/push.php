<?php
/**
 * 实时推送（常驻 worker 服务）配置
 *
 * 对应设计：`docs/worker-service-design.md`
 * 对端实现：`worker/`（Webman 独立进程，WebSocket + 秒级调度触发）
 *
 * 全部键都可留空 —— **留空 = 功能关闭**，不影响后台任何既有行为。
 * 开启只需在 `.env` 增加：
 *
 * ```ini
 * [PUSH]
 * ENABLE            = true
 * WORKER_URL        = http://127.0.0.1:8090
 * WS_URL            = wss://后台域名/ws
 * WORKER_SECRET     = 与 worker/.env 的 WORKER_SECRET 完全一致
 * TICKET_TTL        = 30
 * ```
 *
 * ⚠ `WORKER_SECRET` 两侧必须逐字节一致；不一致的表现是"签得出票、握手一律被拒"。
 * 生成方式：`php -r "echo bin2hex(random_bytes(32));"`
 *
 * @author guangtui
 */
return [
    // 总开关：false 时 Dispatcher 一律返回"未启用"，签票接口返回未启用提示
    'enable' => filter_var(env('push.enable', false), FILTER_VALIDATE_BOOLEAN),

    // worker 的 HTTP 入口（只监听内网回环，不对外暴露）
    'worker_url' => (string) env('push.worker_url', 'http://127.0.0.1:8090'),

    // 浏览器侧连的 WebSocket 地址（同域反代后的 wss:// 地址；留空则前端自行拼装）
    'ws_url' => (string) env('push.ws_url', ''),

    // 两侧共享密钥（WebSocket 票据 + 服务间请求签名）
    'secret' => (string) env('push.worker_secret', ''),

    // 握手票据有效期（秒）：只够"申请 → 立刻握手"这一瞬间，长了等于给了伪造窗口
    'ticket_ttl' => (int) env('push.ticket_ttl', 30),

    // 推送投递超时（秒）：宁可丢一次实时提示，也不能把业务请求拖住
    'timeout' => (int) env('push.timeout', 2),
];
