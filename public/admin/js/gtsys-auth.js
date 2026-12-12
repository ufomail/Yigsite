/**
 * gtsys 按钮权限层（2026-10-22）
 * ============================================================================
 * 解决"只读角色仍看到添加/修改/删除按钮，点了才报 '你没操作权限'"。
 *
 * 数据来源：Admin 基类在渲染时注入
 *   window.__AUTH_IS_SUPER__  int   1=超管（全部放行，本层零动作）
 *   window.__AUTH_NODES__     array 当前用户权限节点，口径与后端 node_url() 一致：
 *                                   `{app}/{controller}/{action}` 全小写
 *
 * 判定方式：取按钮的 data-url（如 `Myitem/add?src_menu_id=...`），
 *   app 从 location.pathname 第一段取，controller/action 从 data-url 取，
 *   拼成节点后比对；不在集合里 → 隐藏该按钮。
 *
 * 设计取舍：
 *   · 只隐藏、不删除——排障时 `data-auth-denied="1"` 标记可查；
 *   · 后端 Admin::initialize 的节点校验**保留**，本层仅收敛展示（双保险）；
 *   · 未见 data-url 的按钮（纯前端动作）不处理，避免误伤；
 *   · DOM 动态插入的按钮（表格行渲染）用 MutationObserver 兜底，一次性扫描 + 增量。
 *
 * 作者：guangtui
 */
(function () {
    'use strict';

    if (window.__AUTH_IS_SUPER__) {
        return; // 超管：全部放行
    }

    var nodes = window.__AUTH_NODES__;
    if (!nodes || typeof nodes.length !== 'number' || nodes.length === 0) {
        // 无节点（登录页 / 未登录 / 角色未授权任何节点）：不处理，交给后端拦截
        return;
    }

    var allow = Object.create(null);
    for (var i = 0; i < nodes.length; i++) {
        allow[String(nodes[i]).toLowerCase()] = true;
    }

    // 应用目录：/merchant/Myitem/index → merchant
    function appDir() {
        var seg = String(location.pathname || '').split('/').filter(Boolean);
        return (seg[0] || '').toLowerCase();
    }

    // data-url → 节点串：Myitem/add?x=1 → merchant/myitem/add
    function nodeOf(url) {
        var path = String(url || '').split('?')[0].replace(/^\/+/, '');
        var seg = path.split('/').filter(Boolean);
        if (seg.length < 2) {
            return '';
        }
        return appDir() + '/' + seg[0].toLowerCase() + '/' + seg[1].toLowerCase();
    }

    function hideOne(el) {
        if (el.getAttribute('data-auth-checked') === '1') {
            return;
        }
        var node = nodeOf(el.getAttribute('data-url'));
        if (!node) {
            return;
        }
        el.setAttribute('data-auth-checked', '1');
        if (!allow[node]) {
            el.style.display = 'none';
            el.setAttribute('data-auth-denied', '1');
        }
    }

    function scan(root) {
        var scope = root || document;
        var list = scope.querySelectorAll('[data-url]');
        for (var i = 0; i < list.length; i++) {
            hideOne(list[i]);
        }
    }

    function boot() {
        scan(document);
        // 表格/工具栏常在 AJAX 后渲染，再补扫一次
        if (window.jQuery) {
            window.jQuery(document).ajaxComplete(function () {
                scan(document);
            });
        }
        // 动态插入兜底（只观察新增节点，避免整树重扫）
        if (window.MutationObserver) {
            var mo = new MutationObserver(function (records) {
                for (var i = 0; i < records.length; i++) {
                    var added = records[i].addedNodes;
                    for (var j = 0; j < added.length; j++) {
                        var n = added[j];
                        if (n.nodeType !== 1) {
                            continue;
                        }
                        if (n.hasAttribute && n.hasAttribute('data-url')) {
                            hideOne(n);
                        }
                        if (n.querySelectorAll) {
                            scan(n);
                        }
                    }
                }
            });
            mo.observe(document.body, { childList: true, subtree: true });
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
