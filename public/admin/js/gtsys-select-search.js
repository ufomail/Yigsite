/**
 * 大下拉筛选（2026-11-22，遗留：`所属表格` 333 项无法快速定位）
 *
 * 纯运行时增强：给页面上选项数 ≥50 的 <select> 自动插一个筛选输入框，
 * 输入时按 option 文本过滤（`option.hidden`）。
 *
 * 为什么自动而不是给每个下拉加标记：下拉来自生成视图，逐个改视图/生成器成本高；
 * 阈值 50 保证只作用于"选项确实很多"的下拉，普通枚举（状态/类型）不受影响。
 * 与 gtsys-sys-mode.js 同属"零视图重生成"的运行时层。
 */
(function () {
    'use strict';

    var THRESHOLD = 50;
    var INIT_FLAG = 'selectSearchInited';

    function enhance(sel) {
        if (sel.getAttribute(INIT_FLAG) === '1') {
            return;
        }
        if (sel.options.length < THRESHOLD) {
            return;
        }
        sel.setAttribute(INIT_FLAG, '1');

        var input = document.createElement('input');
        input.type = 'text';
        input.className = 'form-control input-sm';
        input.placeholder = '筛选…（共 ' + sel.options.length + ' 项）';
        input.style.marginBottom = '4px';
        input.setAttribute('data-select-search-for', sel.id || '');

        input.addEventListener('input', function () {
            var kw = input.value.trim().toLowerCase();
            for (var i = 0; i < sel.options.length; i++) {
                var opt = sel.options[i];
                opt.hidden = kw !== '' && opt.text.toLowerCase().indexOf(kw) === -1;
            }
        });

        if (sel.parentNode) {
            sel.parentNode.insertBefore(input, sel);
        }
    }

    function scan() {
        var list = document.querySelectorAll('select');
        for (var i = 0; i < list.length; i++) {
            enhance(list[i]);
        }
    }

    function startObserver() {
        // 本文件在 <head> 执行，此时 document.body 还是 null：
        // 直接 observe(null) 会抛 TypeError 并**中断整个脚本**（记住筛选那段因此没跑过）
        if (!window.MutationObserver || !document.body) {
            return;
        }
        new MutationObserver(scan).observe(document.body, { childList: true, subtree: true });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            scan();
            startObserver();
        });
    } else {
        scan();
        startObserver();
    }
})();

/**
 * 记住上次筛选（2026-11-22 遗留）：字段设置页的「所属表格」选中后存 localStorage，
 * 下次进入（URL 未显式带 table_id）自动恢复并触发一次搜索，避免每次从 3937 条开始翻。
 *
 * 注意：本文件在 <head> 里加载（_container 的脚本都在 head），必须等 DOMContentLoaded
 * 才拿得到 #table_id（首版直接查 DOM 恒为 null，实测未写入 localStorage）。
 */
(function () {
    'use strict';

    function init() {
        // 只在字段设置页生效：#table_id 在别的页面可能是表单里的同名控件
        if (!/\/Fieldset\//i.test(window.location.pathname)) {
            return;
        }
        var sel = document.getElementById('table_id');
        if (!sel) {
            return;
        }

        var KEY = 'gtsys.fieldset.table_id';
        var urlHas = /[?&]table_id=/.test(window.location.search);

        sel.addEventListener('change', function () {
            try {
                if (sel.value) {
                    localStorage.setItem(KEY, sel.value);
                } else {
                    localStorage.removeItem(KEY);
                }
            } catch (e) {
                /* 隐私模式禁用 localStorage 时静默 */
            }
        });

        if (urlHas) {
            return;
        }

        var saved = '';
        try {
            saved = localStorage.getItem(KEY) || '';
        } catch (e) {
            return;
        }
        if (!saved) {
            return;
        }

        // 等 bootstrap-table 初始化完再恢复，并点一次搜索让列表与下拉一致
        window.setTimeout(function () {
            var exists = false;
            for (var i = 0; i < sel.options.length; i++) {
                if (sel.options[i].value === saved) {
                    exists = true;
                    break;
                }
            }
            if (!exists) {
                return;
            }
            sel.value = saved;
            var btns = [];
            var all = document.querySelectorAll('button');
            for (var j = 0; j < all.length; j++) {
                if (/搜索/.test(all[j].textContent || '')) {
                    btns.push(all[j]);
                }
            }
            if (btns[0]) {
                btns[0].click();
            }
        }, 600);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
