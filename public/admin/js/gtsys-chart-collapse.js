/**
 * gtsys 图表看板区折叠层（2026-09-30 新增）
 *
 * 需求：列表页顶部的**看板区**（type54 图表看板字段渲染的 `.gtsys-chartboard`，位于动作帮助与搜索栏之间）
 * 可以折叠/隐藏，免得占掉首屏高度。
 *
 * 为什么做成**运行时 DOM 层**（与 `gtsys-search-collapse.js` 同源决策）：
 *   看板区标记只有一处实现（`template/gen/{admin,layadmin}/view/chartboard/area.php`），却出现在
 *   15 个产物里（sys 8 / layadmin 7）。把折叠结构写进片段 → 全部有看板的菜单都要 `gen view --force`
 *   重生成、`gen check` 报陈旧；而折叠是**纯视觉行为**（不碰取数、不碰图表配置），放 DOM 层即可
 *   一次覆盖两段与全部存量页面：零元数据、零视图重生成。
 *
 * 与图表引擎的分工（`public/admin/js/gtsys-chart.js`）：
 *   · 折叠只切 `.gtsys-chartboard` 的 `display`，**不销毁/不重建** ECharts 实例（切回来不闪、不重新取数）；
 *   · 展开时派发一次 `window.resize` —— 引擎自己绑了 resize 监听（对每张已挂载的图 `chart.resize()`），
 *     隐藏期间尺寸为 0 的图由此重新按容器宽度自适应。故本文件**不改引擎**（单一职责 + 零回归）。
 *
 * 状态记忆：按**菜单**（表格上的 `data-menu-id`，缺省回退当前路径）记在 `localStorage`，默认**展开**
 * （不改变现有页面观感）；下次进入同一菜单保持上次选择。骨架将来若下发 `data-chart-collapse="1"`，
 * 则该页首次进入即为**收起**（无记忆时以属性为准）——给"按菜单设默认态"留的接线位。
 *
 * **看板页（`view_template=board`）不接管**（2026-09-30 用户反馈后加）：折叠的用途是"列表页顶部的
 * 图表区别占首屏高度"，而看板页整页就是看板 —— 在那里收起等于把页面清空，多出的"收起看板"按钮
 * 既无意义又和看板页自身的工具条（`gtsys-board-bar.js`）叠成两条。判据用骨架下发的
 * `[data-gtsys-board]` 标记（看板页骨架输出），不靠"页面有没有表格"这类间接特征。
 *
 * 加载：两段 `_container`（admin 蓝图 / admin 实例 / sys / layadmin 蓝图 / layadmin 实例）各引一份；
 *       文件不依赖 jQuery / layui / gtsys 命名空间（纯 DOM + ES5），两段都能安全加载。
 *
 * 对外 API（Node 单测直接 require 纯函数部分）：
 *   gtsysChartCollapse.stateKey(menuId, path)      记忆键（纯）
 *   gtsysChartCollapse.decide(attrDefault, stored) 首帧展开态判定（纯）
 *   gtsysChartCollapse.apply(board, collapsed)     切 display（纯 DOM 写）
 *   gtsysChartCollapse.isBoardPage(doc)            是否"整页即看板"的看板页（纯判定，这类页不接管）
 *   gtsysChartCollapse.init(doc)                   注入按钮并接线（返回是否接管）
 *   gtsysChartCollapse.boot(doc)                   按 `.gtsys-chartboard` 自动接管（幂等）
 *
 * 作者：guangtui
 */
(function (root, factory) {
    'use strict';
    var api = factory(root);
    if (typeof module === 'object' && module.exports) {
        module.exports = api;               // Node 沙箱单测（tests/js/gtsys-chart-collapse-test.js）
    }
    if (root) {
        root.gtsysChartCollapse = api;
    }
})(typeof window !== 'undefined' ? window : (typeof globalThis !== 'undefined' ? globalThis : null), function (root) {
    'use strict';

    /** 看板区容器选择器（与 public/admin/css/gtsys-chart.css 的类名契约同源） */
    var BOARD_SEL = '.gtsys-chartboard';
    /** 看板页标记（board 骨架下发；与 gtsys-board-bar.js 认的是同一个属性） */
    var BOARD_PAGE_ATTR = 'data-gtsys-board';
    /** 折叠工具条 / 切换按钮类名 */
    var BAR_CLS = 'gtsys-chartboard-bar';
    var BTN_CLS = 'gtsys-chartboard-toggle';
    /** 注入样式块 id（只注入一次） */
    var STYLE_ID = 'gtChartCollapseStyle';
    /** 记忆键前缀（localStorage；值 '1' = 收起 / '0' = 展开） */
    var KEY_PREFIX = 'gtsys.chartboard.';
    /** "按菜单设默认态"的接线位：骨架下发该属性且为真 → 首次进入即收起 */
    var ATTR = 'data-chart-collapse';

    // ================================================================
    // 纯逻辑（Node 单测覆盖）
    // ================================================================

    /**
     * 记忆键
     *
     * 优先按**菜单**（同一菜单在不同入口/参数下共享折叠状态）；取不到菜单 id 时退化为路径，
     * 至少保证"一页一个状态"而不串台（宁可记忆粒度粗，也不要互相覆盖）。
     */
    function stateKey(menuId, path) {
        var id = String(menuId === null || menuId === undefined ? '' : menuId).trim();
        if (id !== '') { return KEY_PREFIX + id; }
        return KEY_PREFIX + 'path:' + String(path || '').replace(/[?#].*$/, '');
    }

    /**
     * 首帧展开态判定
     *
     * @param {string} attrDefault 骨架下发的默认态（'1'/'0'/空）
     * @param {string} stored      localStorage 里的记忆值（'1'/'0'/null）
     * @return {boolean} true = 收起
     */
    function decide(attrDefault, stored) {
        var s = (stored === null || stored === undefined) ? '' : String(stored);
        if (s === '1' || s === '0') { return s === '1'; }      // 用户选择优先（含"展开"这一显式记忆）
        var a = String(attrDefault === null || attrDefault === undefined ? '' : attrDefault).trim();
        return a === '1' || a.toLowerCase() === 'true';        // 无记忆时看骨架默认态，缺省展开
    }

    /**
     * 高看板首帧默认收起判定（2026-11-02 UI 走查后新增）
     *
     * 背景：看板区默认展开时，看板字段多的菜单（实测 Demo/Alltype 10 块看板 1456px）
     * 会把工具栏与数据行**整体挤出首屏**（工具栏 y=1682，首屏 0 行数据）。
     * 口径：看板总高 ≥ 视口 38% 时，**无记忆、无骨架默认态**的首帧默认收起；
     * 只影响"首帧没记忆"的场合，用户点过展开/收起后一律以记忆为准（见 decide）。
     *
     * @param {number} boardHeight  看板区总高（px）
     * @param {number} viewportH    视口高（px）
     * @param {string} attrDefault  骨架下发的默认态
     * @param {string} stored       localStorage 记忆值
     * @return {boolean} true = 收起
     */
    function shouldAutoCollapse(boardHeight, viewportH, attrDefault, stored) {
        var s = (stored === null || stored === undefined) ? '' : String(stored);
        if (s === '1' || s === '0') { return s === '1'; }      // 有记忆：记忆优先
        var a = String(attrDefault === null || attrDefault === undefined ? '' : attrDefault).trim();
        if (a === '1' || a.toLowerCase() === 'true') { return true; }
        if (a === '0' || a.toLowerCase() === 'false') { return false; }
        var h = Number(boardHeight) || 0;
        var vh = Number(viewportH) || 0;
        if (h <= 0 || vh <= 0) { return false; }
        return h >= vh * 0.38;                                 // 看板吃掉近四成屏 → 默认收起
    }

    /** 看板区总高（多块看板累加；隐藏中的块按 0 计） */
    function boardHeight(boards) {
        var total = 0;
        for (var i = 0; i < boards.length; i++) {
            var r = boards[i].getBoundingClientRect ? boards[i].getBoundingClientRect() : null;
            if (r && r.height > 0) { total += r.height; }
        }
        return total;
    }

    /** 界面词条：命中 window.GTSYS_LANG 用词条，否则回退中文（与搜索栏折叠层同口径） */
    function langText(key, fallback) {
        var pack = root.GTSYS_LANG;
        if (pack && typeof pack === 'object' && typeof pack[key] === 'string' && pack[key] !== '') {
            return pack[key];
        }
        return fallback;
    }

    // ================================================================
    // DOM 层
    // ================================================================

    /** 注入样式（框架无关：两段都只用自己的类名，不借用 Bootstrap / layui 按钮类） */
    function ensureStyle(doc) {
        if (!doc || typeof doc.getElementById !== 'function' || doc.getElementById(STYLE_ID)) { return; }
        if (typeof doc.createElement !== 'function') { return; }
        var st = doc.createElement('style');
        st.id = STYLE_ID;
        st.type = 'text/css';
        var css = '.' + BAR_CLS + '{display:flex;justify-content:flex-end;margin:0 0 6px;}'
            + '.' + BAR_CLS + ' .' + BTN_CLS
            + '{background:none;border:0;padding:2px 4px;cursor:pointer;color:#1c84c6;font-size:12px;line-height:1.6;}'
            + '.' + BAR_CLS + ' .' + BTN_CLS + ':hover{text-decoration:underline;}'
            + '.' + BAR_CLS + ' .' + BTN_CLS + ' i{margin-right:3px;}';
        if (typeof st.appendChild === 'function' && typeof doc.createTextNode === 'function') {
            st.appendChild(doc.createTextNode(css));
        }
        var head = doc.head || (typeof doc.getElementsByTagName === 'function' ? doc.getElementsByTagName('head')[0] : null)
            || doc.documentElement;
        if (head && typeof head.appendChild === 'function') { head.appendChild(st); }
    }

    /** 切换按钮文案 + 图标（收起态：展开看板 + 下箭头；展开态：收起看板 + 上箭头） */
    function paintButton(btn, collapsed) {
        var text = collapsed
            ? langText('ui_chart_expand', '展开看板')
            : langText('ui_chart_collapse', '收起看板');
        var icon = collapsed ? 'fa fa-angle-down' : 'fa fa-angle-up';
        if (typeof btn.setAttribute === 'function') {
            btn.setAttribute('title', collapsed ? '展开看板区' : '收起隐藏看板区');
            btn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
        }
        btn.innerHTML = '<i class="' + icon + '"></i> ' + text;
    }

    /** 切 display（true = 收起）；展开时**派发 resize** 让引擎重算图表尺寸（见文件头分工） */
    function apply(board, collapsed, win) {
        if (!board) { return; }
        board.style.display = collapsed ? 'none' : '';
        if (!collapsed) {
            var w = win || root;
            try {
                if (w && typeof w.dispatchEvent === 'function' && typeof w.Event === 'function') {
                    w.dispatchEvent(new w.Event('resize'));
                } else if (w && w.dispatchEvent) {
                    w.dispatchEvent({ type: 'resize' });
                }
            } catch (e) { /* 事件派发失败不影响展开本身 */ }
        }
    }

    /** 读记忆（localStorage 不可用/被禁用时安全返回 null） */
    function readStored(key, win) {
        try {
            var w = win || root;
            var v = w.localStorage ? w.localStorage.getItem(key) : null;
            return (v === '1' || v === '0') ? v : null;
        } catch (e) { return null; }
    }

    /** 写记忆（隐私模式/配额异常一律忽略，不影响本次折叠） */
    function writeStored(key, collapsed, win) {
        try {
            var w = win || root;
            if (w.localStorage) { w.localStorage.setItem(key, collapsed ? '1' : '0'); }
        } catch (e) { /* 忽略 */ }
    }

    /** 取菜单 id（列表表格上的 data-menu-id；详情/卡片页取不到则为空 → 回退路径记忆） */
    function menuIdOf(doc) {
        if (!doc || typeof doc.querySelector !== 'function') { return ''; }
        var el = doc.querySelector('[data-menu-id]');
        return el ? String(el.getAttribute('data-menu-id') || '') : '';
    }

    /**
     * 是否"整页即看板"的看板页（`view_template=board` 骨架下发 `[data-gtsys-board]`）
     *
     * 这类页面**不接管折叠**：收起整页看板没有语义（列表页顶部的图表区才需要"别占首屏高度"），
     * 而且看板页已有自己的工具条（`gtsys-board-bar.js`），两条工具条叠在一起纯属噪音。
     */
    function isBoardPage(doc) {
        if (!doc || typeof doc.querySelector !== 'function') { return false; }
        return !!doc.querySelector('[' + BOARD_PAGE_ATTR + ']');
    }

    /**
     * 接管一个页面上的看板区（一页多块看板共用同一个切换按钮）
     *
     * @param {Document} doc
     * @return {boolean} 是否接管
     */
    function init(doc) {
        doc = doc || (root && root.document);
        if (!doc || typeof doc.querySelectorAll !== 'function') { return false; }
        if (doc.__gtsysChartCollapseBound) { return false; }
        // 看板页零动作（见 isBoardPage 注释）：不注入按钮、不动看板 display
        if (isBoardPage(doc)) { return false; }
        var boards = doc.querySelectorAll(BOARD_SEL);
        if (!boards || !boards.length) { return false; }
        doc.__gtsysChartCollapseBound = true;
        ensureStyle(doc);

        var first = boards[0];
        var key = stateKey(menuIdOf(doc), (root && root.location) ? root.location.pathname : '');
        // 首帧收起判定：记忆 > 骨架默认态 > "看板吃掉半屏则收起"（见 shouldAutoCollapse）
        var collapsed = shouldAutoCollapse(
            boardHeight(boards),
            (root && root.innerHeight) || 0,
            first.getAttribute(ATTR),
            readStored(key, root)
        );

        // 工具条：插在**第一块看板之前**（收起后按钮仍在视口内，才能再展开）
        var bar = doc.createElement('div');
        bar.className = BAR_CLS;
        var btn = doc.createElement('button');
        btn.type = 'button';
        btn.className = BTN_CLS;
        paintButton(btn, collapsed);
        btn.onclick = function () {
            collapsed = !collapsed;
            for (var i = 0; i < boards.length; i++) { apply(boards[i], collapsed, root); }
            paintButton(btn, collapsed);
            writeStored(key, collapsed, root);
            return false;
        };
        bar.appendChild(btn);
        var parent = first.parentNode;
        if (parent) { parent.insertBefore(bar, first); }

        for (var i = 0; i < boards.length; i++) { apply(boards[i], collapsed, root); }
        return true;
    }

    /** DOM 就绪回调（脚本在外壳 head/body 加载，看板区此时可能尚未解析） */
    function ready(doc, fn) {
        if (!doc) { return; }
        if (doc.readyState === 'loading' && typeof doc.addEventListener === 'function') {
            doc.addEventListener('DOMContentLoaded', function () { fn(); }, false);
        } else {
            fn();
        }
    }

    /** 自动接管（无看板区时零动作） */
    function boot(doc) {
        try { return init(doc || (root && root.document)); } catch (e) { return false; }
    }

    var api = {
        BOARD_SEL: BOARD_SEL,
        BOARD_PAGE_ATTR: BOARD_PAGE_ATTR,
        BAR_CLS: BAR_CLS,
        BTN_CLS: BTN_CLS,
        STYLE_ID: STYLE_ID,
        KEY_PREFIX: KEY_PREFIX,
        ATTR: ATTR,
        stateKey: stateKey,
        decide: decide,
        langText: langText,
        menuIdOf: menuIdOf,
        isBoardPage: isBoardPage,
        readStored: readStored,
        writeStored: writeStored,
        ensureStyle: ensureStyle,
        paintButton: paintButton,
        apply: apply,
        init: init,
        boot: boot,
    };

    if (root && root.document) {
        ready(root.document, function () { boot(root.document); });
    }
    return api;
});
