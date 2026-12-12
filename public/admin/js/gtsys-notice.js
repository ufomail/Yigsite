/**
 * gtsys 站内通知 · 未读补拉层（2026-10-19 新增）
 *
 * ## 它解决的问题
 * `gtsys-ws.js` 只管"实时推"。但长连接会断：页面刷新、断网、手机切后台——
 * 断线期间产生的通知**不会补发**。这一层就是补发通路：连上（含每次重连成功）就拉一次未读，
 * 有新的才提示。服务端对应 `app/admin/controller/Notice.php`，真相源是 `cd_notice` 表。
 *
 * ## 与 gtsys-ws.js 的分工
 * | 文件 | 职责 | 挂了会怎样 |
 * |------|------|-----------|
 * | `gtsys-ws.js` | 传输：建连、重连、心跳、派发 `gtsys:push` | 没有实时提示 |
 * | **本文件** | 收件箱：拉未读、去重提示 | 有实时提示，但断线期间的会漏 |
 * 两者独立：任一加载失败都不影响另一个，也不影响后台任何既有功能。
 *
 * ## 只提示"新"的
 * 未读列表按 id 倒序返回，本层把"看过的最大 id"记在 localStorage
 * （`gtsys.notice.last.<app>`），只有更大的 id 才弹提示——否则每次刷新页面都会
 * 对着同一批未读反复弹。
 *
 * ## 对外 API
 *   gtsysNotice.refresh()            立刻拉一次未读（返回 Promise-like 结果）
 *   gtsysNotice.count()              当前缓存的未读总数
 *   gtsysNotice.noticeEndpointFor(p) 从路径推接口地址（纯函数）
 *   gtsysNotice.isNewer(a, b)        a 是否比 b 新（纯函数，单测用）
 *   window 事件：`gtsys:notice`（detail = {count, items}）
 *
 * 作者：guangtui
 */
(function (root, factory) {
    'use strict';
    var api = factory(root);
    if (typeof module === 'object' && module.exports) {
        module.exports = api;               // Node 沙箱单测（tests/js/gtsys-notice-test.js）
    } else {
        root.gtsysNotice = api;
        if (root.document) {
            api.boot();
        }
    }
}(typeof window !== 'undefined' ? window : this, function (root) {
    'use strict';

    /** 单次拉多少条（只需够提示用；全量列表走通知中心） */
    var FETCH_LIMIT = 20;

    var state = {
        count: 0,
        items: [],
        lastId: 0,
        booted: false,
        // 本应用不支持通知（404/403）时置真：一次之后不再请求（见 refresh 里的注释）
        disabled: false
    };

    /* ───────────────────────── 纯函数（可单测） ───────────────────────── */

    /** `/admin/Index/index` → `/admin/Inbox/unread`（与 gtsys-ws 同口径：按首段取应用名） */
    function noticeEndpointFor(pathname) {
        var seg = String(pathname || '').replace(/^\/+/, '').split('/')[0] || '';
        return '/' + (seg ? seg + '/' : '') + 'Inbox/unread';
    }

    /** a 是否比 b 新（兼容数字 id 与字符串 id；空值一律视为旧） */
    function isNewer(a, b) {
        var x = Number(a), y = Number(b);
        if (!isFinite(x)) {
            return false;
        }
        if (!isFinite(y)) {
            return true;
        }
        return x > y;
    }

    /* ───────────────────────── 本地记忆 ───────────────────────── */

    function storageKey() {
        var seg = '';
        try {
            seg = (root.location && root.location.pathname || '').replace(/^\/+/, '').split('/')[0] || '';
        } catch (e) {
            seg = '';
        }
        return 'gtsys.notice.last' + (seg ? '.' + seg : '');
    }

    function readLastId() {
        try {
            var v = root.localStorage && root.localStorage.getItem(storageKey());
            return v ? Number(v) || 0 : 0;
        } catch (e) {
            return 0;   // 隐私模式/禁用存储：退化为"本次会话内去重"
        }
    }

    function writeLastId(id) {
        try {
            if (root.localStorage) {
                root.localStorage.setItem(storageKey(), String(id));
            }
        } catch (e) {
            /* 存不下不影响功能 */
        }
    }

    /* ───────────────────────── 提示 ───────────────────────── */

    function toast(text) {
        if (root.layer && typeof root.layer.msg === 'function') {
            try {
                root.layer.msg(text, { time: 4000, shift: 5 });
                return;
            } catch (e) {
                /* 落到 console */
            }
        }
        if (root.console && root.console.log) {
            root.console.log('[gtsys-notice] ' + text);
        }
    }

    function dispatchDom(detail) {
        try {
            var doc = root.document;
            if (!doc) {
                return;
            }
            var ev;
            if (typeof root.CustomEvent === 'function') {
                ev = new root.CustomEvent('gtsys:notice', { detail: detail });
            } else if (doc.createEvent) {
                ev = doc.createEvent('CustomEvent');
                ev.initCustomEvent('gtsys:notice', false, false, detail);
            }
            if (ev) {
                doc.dispatchEvent(ev);
            }
        } catch (e) {
            /* ignore */
        }
    }

    /* ───────────────────────── 拉取 ───────────────────────── */

    /**
     * 本应用的收件箱接口是否意味着"不支持通知"（应停用本层）
     *
     * 404 = 没有该接口（如 sys / demoform 壳页也加载了本层）；403 = 无权限。
     * 其余（200 / 网络抖动 / timeout 的 0）不停用，保持可重试。
     */
    function shouldDisable(status) {
        return status === 404 || status === 403;
    }

    function refresh(silent) {
        // 本应用没有通知中心（404）或无权限（403）时已停用：不再重复打接口
        if (state.disabled) {
            return;
        }
        var endpoint = noticeEndpointFor((root.location && root.location.pathname) || '');
        var xhr;
        try {
            xhr = new root.XMLHttpRequest();
        } catch (e) {
            return;
        }

        xhr.open('GET', endpoint + '?limit=' + FETCH_LIMIT, true);
        xhr.withCredentials = true;
        xhr.timeout = 5000;
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');

        xhr.onreadystatechange = function () {
            if (xhr.readyState !== 4) {
                return;
            }
            // 2026-10-31：本应用**没有通知中心**时（sys / demoform 等壳页也会加载本层），
            // `/sys/Inbox/unread` 恒 404，且 ws 每次重连都会再打一次 ⇒ console 刷 404。
            // 口径：404（无此接口）/ 403（无权限）都只可能是"本应用不支持通知"，直接停用本层；
            // 真正的网络抖动（timeout / 0）仍保持可重试。
            if (shouldDisable(xhr.status)) {
                state.disabled = true;
                return;
            }
            if (xhr.status !== 200) {
                return;
            }
            var res;
            try {
                res = JSON.parse(xhr.responseText || '{}');
            } catch (e) {
                return;
            }
            if (!res || res.status !== '00' || !res.data) {
                return;
            }
            handle(res.data, silent === true);
        };

        try {
            xhr.send();
        } catch (e) {
            /* 网络异常静默：本层只是提示，不该影响页面 */
        }
    }

    /**
     * @param {object}  data   服务端回执
     * @param {boolean} silent 静默模式：只更新计数与"看过的最大 id"，不弹提示
     *                         —— 实时推送到达时用静默刷新，避免与传输层的提示**弹两次**
     */
    function handle(data, silent) {
        state.count = Number(data.count) || 0;
        state.items = data.items || [];

        dispatchDom({ count: state.count, items: state.items });

        if (state.count <= 0 || state.items.length === 0) {
            return;
        }

        // 最新一条（列表按 id 倒序）
        var newest = state.items[0];
        var newestId = newest && newest.id;

        if (!isNewer(newestId, state.lastId)) {
            return;   // 全是"看过的"，不再打扰
        }

        state.lastId = Number(newestId) || state.lastId;
        writeLastId(state.lastId);

        if (silent) {
            return;   // 传输层已经弹过了
        }

        // 一条就报标题，多条报总数（避免刷屏）
        var text = state.count > 1
            ? ('你有 ' + state.count + ' 条未读通知：' + String(newest.title || ''))
            : String(newest.title || '新通知');
        toast(text);
    }

    /* ───────────────────────── 启动 ───────────────────────── */

    function boot() {
        // 只在顶层窗口：iframe 里的业务页不重复拉，避免一个用户开 N 个页签打 N 次接口
        if (root.top && root.top !== root) {
            return false;
        }
        if (state.booted) {
            return true;
        }
        state.booted = true;
        state.lastId = readLastId();

        // ① 首屏拉一次：覆盖"上次没看完就关页面"的通知
        refresh();

        // ② 每次连上/重连成功再拉一次：这就是"断线期间的消息补回来"的钩子。
        //    用 DOM 事件而不是直接调 gtsysWs.on()，是为了让本层与传输层**互不依赖**
        //    （传输层没加载时本层仍能靠首屏那一次工作）
        if (root.document && root.document.addEventListener) {
            root.document.addEventListener('gtsys:ws:open', function () {
                refresh();
            });
            // 实时推送到达时**静默**刷新一次：只为了让 count() 与"看过的最大 id"跟上，
            // 不再弹提示（这次提示由传输层负责），避免同一条通知弹两次
            root.document.addEventListener('gtsys:push', function () {
                refresh(true);
            });
        }
        return true;
    }

    return {
        noticeEndpointFor: noticeEndpointFor,
        isNewer: isNewer,
        shouldDisable: shouldDisable,
        isDisabled: function () {
            return state.disabled === true;
        },
        boot: boot,
        refresh: refresh,
        count: function () {
            return state.count;
        }
    };
}));
