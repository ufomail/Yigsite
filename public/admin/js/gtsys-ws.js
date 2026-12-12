/**
 * gtsys 实时推送 · 前端客户端（2026-10-19 新增）
 *
 * 对应服务端：常驻 worker（`worker/`）与 `docs/worker-service-design.md`。
 * 本文件只做**一件事**：在后台外壳页建一条 WebSocket，把收到的 `push` 广播给当前页面与各 iframe。
 *
 * ## 为什么挂在外壳页（index），而不是每个业务页各连一条
 * 后台是 H+ 的多页签结构：外壳 + 多个 iframe。如果每页各连一条，开 8 个页签就是一个用户
 * 8 条连接，且推送要在 8 个页面里各处理一遍。挂在外壳意味着**一个用户一条连接**，
 * 页签切换、iframe 重载都不重连。
 *
 * ## 为什么票据每次重连都要重新申请
 * 服务端票据 TTL 默认 30 秒且不查库（见 `base\push\Signer`），**不能缓存复用**。
 * 所以重连流程固定是：先 `GET {app}/Push/ticket` 拿新票 → 再连。
 *
 * ## 降级（最重要的一条）
 * 长连接只是**加速通道**，真相源是服务端落库的站内通知。所以本文件：
 *   · 任何一步失败都**不抛异常、不阻塞页面**，只在控制台留一行；
 *   · 当前应用没有签票接口（404，例如 demo 应用）→ **直接停用，不再重试**；
 *   · 未登录 / 服务未启用（`status=01`）→ 放慢到 60 秒再试一次，避免刷日志。
 *
 * ## 断线重连
 * 指数退避 1s → 2s → 4s … 上限 30s，带 ±20% 抖动（防多客户端同时重连把 worker 打满）。
 * 网络恢复（`online`）、页面重新可见（`visibilitychange`）时立即补一次。
 *
 * ## 对外 API
 *   gtsysWs.endpointFor(pathname)        从路径推出签票地址（纯函数）
 *   gtsysWs.buildWsUrl(base, ticket)     拼 ws 地址（纯函数，含 ws→wss 升级）
 *   gtsysWs.backoffDelay(attempt)        第 N 次重连的等待毫秒（纯函数）
 *   gtsysWs.classifyTicket(data)         签票回执归类（纯函数）
 *   gtsysWs.on(event, fn)                订阅 'open' | 'push' | 'close'
 *   gtsysWs.connect() / close()          手动连接/断开
 *   window 事件：`gtsys:ws:open`、`gtsys:push`、`gtsys:ws:close`（detail 为载荷）
 *
 * ## 依赖
 * 无。不依赖 jQuery / layui。有 `layer` 时用它的轻提示，没有就退回 console。
 *
 * 作者：guangtui
 */
(function (root, factory) {
    'use strict';
    var api = factory(root);
    if (typeof module === 'object' && module.exports) {
        module.exports = api;               // Node 沙箱单测（tests/js/gtsys-ws-test.js）
    } else {
        root.gtsysWs = api;
        if (root.document) {
            api.boot();
        }
    }
}(typeof window !== 'undefined' ? window : this, function (root) {
    'use strict';

    /* ───────────────────────────── 常量 ───────────────────────────── */

    var HEARTBEAT_MS  = 25000;   // 心跳间隔：比 nginx 常见的 60s 空闲断开短
    var SILENCE_MS    = 90000;   // 静默上限：超过即判定半开连接，主动重连
    var MAX_BACKOFF   = 30000;   // 重连上限
    var RETRY_AUTH_MS = 60000;   // 未登录/未启用的重试间隔（不是故障，别猛重试）
    var TICKET_TIMEOUT = 5000;   // 签票请求超时

    /* ───────────────────────── 纯函数（可单测） ───────────────────────── */

    /**
     * 从页面路径推出签票地址：`/admin/Index/index` → `/admin/Push/ticket`
     *
     * 为什么按首段取应用名：多应用下一个域名下同时有 `/admin/*`、`/sys/*`，
     * 各自的会话互不相通，票据必须找**本应用**要。
     * 取不到首段（部署在根路径）时回退 `/Push/ticket`，由调用方决定是否可用。
     */
    function endpointFor(pathname) {
        var seg = String(pathname || '').replace(/^\/+/, '').split('/')[0] || '';
        return '/' + (seg ? seg + '/' : '') + 'Push/ticket';
    }

    /**
     * 拼 WebSocket 地址并附带票据
     *
     * `base` 为空时按当前域拼 `/ws`（生产由 nginx 反代到 worker）。
     * **https 页面必须用 wss**：否则浏览器按混合内容直接拦掉，表现为"连不上但没有任何报错"。
     */
    function buildWsUrl(base, ticket) {
        var url = String(base || '').replace(/\s+/g, '');
        var proto = (root.location && root.location.protocol === 'https:') ? 'wss://' : 'ws://';
        if (!url) {
            url = proto + ((root.location && root.location.host) || '') + '/ws';
        } else if (proto === 'wss://' && /^ws:\/\//i.test(url)) {
            url = url.replace(/^ws:\/\//i, 'wss://');
        }
        return url + (url.indexOf('?') >= 0 ? '&' : '?') + 'ticket=' + encodeURIComponent(String(ticket || ''));
    }

    /**
     * 第 N 次重连的等待毫秒：1s, 2s, 4s … 封顶 30s，再叠 ±20% 抖动
     *
     * 抖动是必需项：worker 重启时几百个客户端会在同一毫秒一起重连，
     * 没有抖动就是一次自己造的小型 DDoS。
     */
    function backoffDelay(attempt) {
        var n = Math.max(0, Math.floor(Number(attempt) || 0));
        // 连续失败 5 次后进入"慢速探测"（2026-11-22 低垂修）：worker 未启动时
        // 不再每 30s 撞一次（浏览器会持续在 console 报 ERR_CONNECTION_REFUSED），
        // 改为 5 分钟一次；网络恢复 / 页面重新可见仍会立即补一次（见 online / visibilitychange）。
        if (n >= 5) {
            return 300000;
        }
        var base = Math.min(MAX_BACKOFF, 1000 * Math.pow(2, Math.min(n, 10)));
        var jitter = base * 0.2 * (Math.random() * 2 - 1);
        return Math.max(500, Math.round(base + jitter));
    }

    /**
     * 签票回执归类
     *
     * @return {kind:'ok'|'unauthenticated'|'unsupported'|'network', msg:string, data:object}
     *   ok            → 可以连
     *   unauthenticated→ 未登录/未启用：慢速重试（用户可能刚登录另一个页签）
     *   unsupported   → 当前应用没开通（404）：永久停用
     *   network       → 网络/服务异常：指数退避
     */
    function classifyTicket(httpStatus, res) {
        if (httpStatus === 404) {
            return { kind: 'unsupported', msg: '当前应用未提供签票接口', data: {} };
        }
        if (httpStatus !== 200) {
            return { kind: 'network', msg: '签票 HTTP ' + httpStatus, data: {} };
        }
        if (!res || typeof res !== 'object') {
            return { kind: 'network', msg: '签票回执非 JSON', data: {} };
        }
        if (res.status === '00' && res.data && res.data.ticket) {
            return { kind: 'ok', msg: 'ok', data: res.data };
        }
        // 应用未开通长连接：返回 PUSH_DISABLED，永久停用，不要按“未登录”每 60s 重试
        if (res.code === 'PUSH_DISABLED') {
            return { kind: 'unsupported', msg: (res && res.msg) || '长连接服务未启用', data: {} };
        }
        return { kind: 'unauthenticated', msg: (res && res.msg) || '签票失败', data: {} };
    }

    /* ───────────────────────────── 运行时状态 ───────────────────────────── */

    var state = {
        ws: null,
        uid: '',
        attempt: 0,
        retryTimer: null,
        heartbeatTimer: null,
        lastSeen: 0,
        stopped: false,       // 404 后永久停用
        manuallyClosed: false,
        endpoint: '',
        listeners: { open: [], push: [], close: [] }
    };

    function log(msg) {
        if (root.console && root.console.log) {
            root.console.log('[gtsys-ws] ' + msg);
        }
    }

    /** 触发订阅回调（回调抛异常不能影响其它订阅者） */
    function emit(event, payload) {
        var list = state.listeners[event] || [];
        for (var i = 0; i < list.length; i++) {
            try {
                list[i](payload);
            } catch (e) {
                log('订阅回调异常：' + (e && e.message));
            }
        }
    }

    /** 派发 DOM 事件（业务页可以直接 addEventListener 监听，不必依赖本对象） */
    function dispatchDom(name, detail) {
        try {
            var doc = root.document;
            if (!doc) {
                return;
            }
            var ev;
            if (typeof root.CustomEvent === 'function') {
                ev = new root.CustomEvent(name, { detail: detail });
            } else if (doc.createEvent) {
                ev = doc.createEvent('CustomEvent');
                ev.initCustomEvent(name, false, false, detail);
            }
            if (ev) {
                doc.dispatchEvent(ev);
            }
        } catch (e) {
            /* 事件派发失败不影响主流程 */
        }
    }

    /**
     * 把消息转给各 iframe（业务页在 iframe 里，收不到外壳的 DOM 事件）
     *
     * targetOrigin 用当前 origin 而不是 `*`：后者会把消息投递给任意源的 frame。
     */
    function broadcastToFrames(type, payload) {
        var doc = root.document;
        if (!doc || !doc.getElementsByTagName) {
            return 0;
        }
        var frames = doc.getElementsByTagName('iframe');
        var origin = (root.location && root.location.origin) || '*';
        var n = 0;
        for (var i = 0; i < frames.length; i++) {
            try {
                if (frames[i].contentWindow) {
                    frames[i].contentWindow.postMessage({ type: type, payload: payload }, origin);
                    n++;
                }
            } catch (e) {
                /* 跨域/已卸载的 frame 跳过 */
            }
        }
        return n;
    }

    /** 轻提示：有 layer 就用它，没有就退回 console（不引入新依赖） */
    function notify(payload) {
        var p = payload || {};
        var title = String(p.title || p.type || '新消息');
        var body = p.body ? String(p.body) : '';
        var text = body ? (title + '：' + body) : title;
        if (root.layer && typeof root.layer.msg === 'function') {
            try {
                root.layer.msg(text, { time: 4000, shift: 5 });
                return;
            } catch (e) {
                /* 落到 console */
            }
        }
        log(text);
    }

    /* ───────────────────────────── 连接流程 ───────────────────────────── */

    function scheduleRetry(delayMs, reason) {
        if (state.stopped || state.manuallyClosed) {
            return;
        }
        if (state.retryTimer) {
            root.clearTimeout(state.retryTimer);
        }
        log('将在 ' + Math.round(delayMs / 1000) + ' 秒后重连（' + reason + '）');
        state.retryTimer = root.setTimeout(function () {
            state.retryTimer = null;
            connect();
        }, delayMs);
    }

    /** 取一张新票 → 建立连接 */
    function connect() {
        if (state.stopped || state.manuallyClosed) {
            return;
        }
        if (state.ws && (state.ws.readyState === 0 || state.ws.readyState === 1)) {
            return; // 已连接/正在连接
        }

        state.endpoint = state.endpoint || endpointFor((root.location && root.location.pathname) || '');
        requestTicket(state.endpoint, function (result) {
            if (result.kind === 'ok') {
                openSocket(result.data);
                return;
            }
            if (result.kind === 'unsupported') {
                // 当前应用没开通长连接：永久停用，别在控制台反复报错
                state.stopped = true;
                log('已停用：' + result.msg);
                return;
            }
            var delay = (result.kind === 'unauthenticated')
                ? RETRY_AUTH_MS
                : backoffDelay(state.attempt++);
            scheduleRetry(delay, result.msg);
        });
    }

    /** 用 XMLHttpRequest 而不是 fetch：本文件不引入 polyfill，且要能被 Node 沙箱单测绕开 */
    function requestTicket(endpoint, cb) {
        var xhr;
        try {
            xhr = new root.XMLHttpRequest();
        } catch (e) {
            cb({ kind: 'network', msg: 'XMLHttpRequest 不可用', data: {} });
            return;
        }

        function done(result) {
            cb(result);
        }

        try {
            xhr.open('GET', endpoint, true);
            xhr.withCredentials = true;                      // 带上后台会话 cookie
            xhr.timeout = TICKET_TIMEOUT;
            xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
            xhr.onreadystatechange = function () {
                if (xhr.readyState !== 4) {
                    return;
                }
                var res = null;
                try {
                    res = JSON.parse(xhr.responseText || '{}');
                } catch (e) {
                    res = null;
                }
                done(classifyTicket(xhr.status, res));
            };
            xhr.ontimeout = function () {
                done({ kind: 'network', msg: '签票超时', data: {} });
            };
            xhr.onerror = function () {
                done({ kind: 'network', msg: '签票请求失败', data: {} });
            };
            xhr.send();
        } catch (e) {
            done({ kind: 'network', msg: (e && e.message) || '签票异常', data: {} });
        }
    }

    function openSocket(data) {
        var url;
        try {
            url = buildWsUrl(data.url, data.ticket);
        } catch (e) {
            scheduleRetry(backoffDelay(state.attempt++), '地址拼装失败');
            return;
        }

        var ws;
        try {
            ws = new root.WebSocket(url);
        } catch (e) {
            scheduleRetry(backoffDelay(state.attempt++), 'WebSocket 创建失败');
            return;
        }
        state.ws = ws;

        ws.onopen = function () {
            state.lastSeen = Date.now();
            startHeartbeat();
        };

        ws.onmessage = function (ev) {
            state.lastSeen = Date.now();
            var msg;
            try {
                msg = JSON.parse(ev.data);
            } catch (e) {
                return; // 非 JSON 一律忽略（服务端只发 JSON）
            }
            handleMessage(msg);
        };

        ws.onerror = function () {
            /* 具体信息在 onclose 里统一处理 */
        };

        ws.onclose = function () {
            stopHeartbeat();
            state.ws = null;
            emit('close', {});
            dispatchDom('gtsys:ws:close', {});
            if (state.manuallyClosed || state.stopped) {
                return;
            }
            scheduleRetry(backoffDelay(state.attempt++), '连接已断开');
        };
    }

    function handleMessage(msg) {
        if (!msg || !msg.type) {
            return;
        }
        if (msg.type === 'ready') {
            // 握手成功：这是"可用"的唯一信号，退避计数在这里才清零
            state.attempt = 0;
            state.uid = String(msg.uid || '');
            log('已连接 uid=' + state.uid);
            emit('open', msg);
            dispatchDom('gtsys:ws:open', msg);
            broadcastToFrames('gtsys:ws:open', msg);
            return;
        }
        if (msg.type === 'push') {
            var payload = msg.payload || {};
            notify(payload);
            emit('push', payload);
            dispatchDom('gtsys:push', payload);
            broadcastToFrames('gtsys:push', payload);
            return;
        }
        if (msg.type === 'error') {
            log('服务端拒绝：' + (msg.msg || ''));
        }
    }

    /* ───────────────────────────── 心跳 ───────────────────────────── */

    function startHeartbeat() {
        stopHeartbeat();
        state.heartbeatTimer = root.setInterval(function () {
            if (!state.ws || state.ws.readyState !== 1) {
                return;
            }
            // 静默超时：TCP 层面"看起来还连着"但早已半开的连接只能这样发现
            if (Date.now() - state.lastSeen > SILENCE_MS) {
                log('心跳超时，主动重连');
                try {
                    state.ws.close();
                } catch (e) {
                    /* ignore */
                }
                return;
            }
            try {
                state.ws.send('ping');
            } catch (e) {
                /* 发送失败交给 onclose */
            }
        }, HEARTBEAT_MS);
    }

    function stopHeartbeat() {
        if (state.heartbeatTimer) {
            root.clearInterval(state.heartbeatTimer);
            state.heartbeatTimer = null;
        }
    }

    /* ───────────────────────────── 生命周期 ───────────────────────────── */

    function close() {
        state.manuallyClosed = true;
        stopHeartbeat();
        if (state.retryTimer) {
            root.clearTimeout(state.retryTimer);
            state.retryTimer = null;
        }
        if (state.ws) {
            try {
                state.ws.close();
            } catch (e) {
                /* ignore */
            }
            state.ws = null;
        }
    }

    function boot() {
        // iframe 里的业务页**不自建连接**，改为把外壳 postMessage 过来的消息转成 DOM 事件。
        // 这样业务页统一写 `document.addEventListener('gtsys:push', ...)` 就行，
        // 不必各页面自己解析 message 协议（协议变更只需改这一处）。
        if (root.top && root.top !== root) {
            if (root.addEventListener) {
                var origin = (root.location && root.location.origin) || '';
                root.addEventListener('message', function (e) {
                    var d = e && e.data;
                    // 只收同源、且是本协议前缀的消息：postMessage 的发送方可伪造任意 type
                    if (!d || typeof d.type !== 'string' || d.type.indexOf('gtsys:') !== 0) {
                        return;
                    }
                    if (origin && e.origin && e.origin !== origin) {
                        return;
                    }
                    dispatchDom(d.type, d.payload);
                });
            }
            return false;
        }

        if (typeof root.WebSocket !== 'function') {
            log('浏览器不支持 WebSocket，已跳过');
            return false;
        }

        connect();

        // 页面被卸载：主动关，避免留下一条服务端还没察觉的死连接
        if (root.addEventListener) {
            root.addEventListener('pagehide', close);
            // 网络恢复 / 页面重新可见：立即补一次，不要等退避走完
            root.addEventListener('online', function () {
                if (!state.ws && !state.stopped) {
                    state.attempt = 0;
                    connect();
                }
            });
            root.document.addEventListener('visibilitychange', function () {
                if (!root.document.hidden && !state.ws && !state.stopped) {
                    state.attempt = 0;
                    connect();
                }
            });
        }
        return true;
    }

    return {
        // 纯函数
        endpointFor: endpointFor,
        buildWsUrl: buildWsUrl,
        backoffDelay: backoffDelay,
        classifyTicket: classifyTicket,
        // 运行时
        boot: boot,
        connect: connect,
        close: close,
        on: function (event, fn) {
            if (state.listeners[event] && typeof fn === 'function') {
                state.listeners[event].push(fn);
                // 已经连上时订阅 'open' 要**立刻**回调一次：
                // 否则晚挂载的订阅方（业务页初始化慢于外壳）只能干等下一次重连才收到，
                // 表现为"推送能用、但页面不知道当前是已连接状态"
                if (event === 'open' && state.ws && state.ws.readyState === 1) {
                    try {
                        fn({ type: 'ready', uid: state.uid });
                    } catch (e) {
                        log('订阅回调异常：' + (e && e.message));
                    }
                }
            }
            return this;
        },
        state: function () {
            return {
                readyState: state.ws ? state.ws.readyState : -1,
                stopped: state.stopped,
                attempt: state.attempt
            };
        }
    };
}));
