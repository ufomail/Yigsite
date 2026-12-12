/**
 * tabform 表单：按内容类型显隐「案例信息 / 新闻信息」Tab
 * ============================================================================
 * 仅在同时满足以下条件时生效（其余页面零影响）：
 *   ① 页面存在 `[data-field="type"]`（内容类型单选）；
 *   ② 存在标题为「案例信息」或「新闻信息」的 layui-tab。
 *
 * 规则：type=1（案例）显示案例信息、隐藏新闻信息；type=2（新闻）反之；
 *      type=3（单页）两者都隐藏；被隐藏的当前 tab 自动切回第一个可见 tab。
 *
 * @author guangtui
 */
(function () {
    'use strict';

    function init() {
        // 生成器只在首个 radio 上加 data-field，需按 name 覆盖整组
        var typeInputs = document.querySelectorAll('[data-field="type"], input[name="type"]');
        if (!typeInputs.length) {
            return;
        }

        var tabs = document.querySelectorAll('.layui-tab-title li');
        var panels = document.querySelectorAll('.layui-tab-content > .layui-tab-item');
        if (!tabs.length || panels.length !== tabs.length) {
            return;
        }

        var idx = { 'case': -1, 'news': -1 };
        Array.prototype.forEach.call(tabs, function (li, i) {
            var text = (li.textContent || '').trim();
            if (text === '案例信息') {
                idx['case'] = i;
            }
            if (text === '新闻信息') {
                idx['news'] = i;
            }
        });

        if (idx['case'] < 0 && idx['news'] < 0) {
            return;
        }

        function currentType() {
            for (var i = 0; i < typeInputs.length; i++) {
                if (typeInputs[i].checked) {
                    return String(typeInputs[i].value);
                }
            }
            return '';
        }

        function apply() {
            var type = currentType();

            if (idx['case'] >= 0) {
                var showCase = type === '1';
                tabs[idx['case']].style.display = showCase ? '' : 'none';
                panels[idx['case']].style.display = showCase ? '' : 'none';
            }

            if (idx['news'] >= 0) {
                var showNews = type === '2';
                tabs[idx['news']].style.display = showNews ? '' : 'none';
                panels[idx['news']].style.display = showNews ? '' : 'none';
            }

            var active = document.querySelector('.layui-tab-title li.layui-this');
            if (active && active.style.display === 'none') {
                for (var j = 0; j < tabs.length; j++) {
                    if (tabs[j].style.display !== 'none') {
                        tabs[j].click();
                        break;
                    }
                }
            }
        }

        Array.prototype.forEach.call(typeInputs, function (el) {
            el.addEventListener('change', apply);
        });

        apply();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
