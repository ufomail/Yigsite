/**
 * sys 部署形态前端收口（IT-20261122-01-P1）
 *
 * 只做体验层：非 dev 形态把「生成 / 物理删除 / 应用构建 / 打包下载」类按钮置灰并拦截点击。
 * **安全边界仍在后端**（Admin::initialize 里的部署形态闸门），本脚本即使被绕过，服务端也会拒绝。
 *
 * 匹配口径：按钮的 `data-url` 含下列关键词即视为开发态动作。
 * 用 MutationObserver 是因为 bootstrap-table 的行内操作是渲染后才挂到 DOM 的。
 */
(function () {
    'use strict';

    var meta = document.querySelector('meta[name="sys-mode"]');
    var mode = meta ? String(meta.content || 'dev').trim() : 'dev';
    if (mode === 'dev') {
        return;
    }

    var PATTERNS = [
        'generateCode', 'genView', 'genController', 'genService', 'genValidate', 'genRegister',
        'genData', 'forceDelete', 'createApplication', 'packageDownload'
    ];

    function match(url) {
        url = String(url || '');
        for (var i = 0; i < PATTERNS.length; i++) {
            if (url.indexOf(PATTERNS[i]) !== -1) {
                return true;
            }
        }
        return false;
    }

    function mark() {
        var nodes = document.querySelectorAll('a[data-url], button[data-url]');
        for (var i = 0; i < nodes.length; i++) {
            var el = nodes[i];
            if (el.getAttribute('data-sys-mode-marked') === '1') {
                continue;
            }
            // data-url 为主；内联 onclick 也纳入（少数老页面把 URL 写进 onclick 字符串）
            var target = el.getAttribute('data-url') || el.getAttribute('onclick') || '';
            if (!match(target)) {
                continue;
            }
            el.setAttribute('data-sys-mode-marked', '1');
            el.classList.add('disabled');
            el.setAttribute('aria-disabled', 'true');
            el.setAttribute('title', '当前为 ' + mode + ' 部署形态，此操作已禁用');
            // 捕获阶段拦截，先于页面自身的委托点击处理
            el.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopImmediatePropagation();
            }, true);
        }
    }

    function startObserver() {
        // 本文件在 <head> 执行，document.body 可能还是 null（observe(null) 会抛错中断脚本）
        if (!window.MutationObserver || !document.body) {
            return;
        }
        new MutationObserver(mark).observe(document.body, { childList: true, subtree: true });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            mark();
            startObserver();
        });
    } else {
        mark();
        startObserver();
    }
})();
