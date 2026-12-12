/**
 * gtsys 手机端适配层（2026-10-20）
 *
 * 只在 ≤768px 生效（桌面端零动作），负责三件 CSS 做不到的事：
 *
 *   ① 左侧导航抽屉的开合状态
 *      H+ 在窄屏把左栏压成 70px 图标条，并把 #page-wrapper 的左边距归零 →
 *      内容被图标条盖住 70px、汉堡按钮也被盖住点不到（2026-10-20 390px 实测）。
 *      现在窄屏改成「默认收起的浮层抽屉 + 遮罩」，本文件只维护 body.gt-drawer-open；
 *      汉堡按钮 / 菜单点击 / 关闭叉的入口在 hplus.js 里转交给本层（见其 3 处 gtsysMobile 分支）。
 *
 *   ② layer 弹窗尺寸收敛到视口
 *      layer 的 area 来自 cd_action.dialog_width（常见 900px / 800px），在 390px 视口下
 *      left=-255px，标题栏与左侧字段整块出屏。本层包一层 layer.open，把**超过视口的 px 宽高**
 *      改成 100%；`100%` / 百分比 / auto 一律不动（小弹窗保持小）。这样一次覆盖全部动作弹窗，
 *      不用改生成器里每一个 dialog_width。
 *
 *   ③ 列表页搜索栏折叠（字段 > 2 时只显示前 2 个，给「更多筛选 / 收起」）
 *      搜索栏是每菜单生成产物（form#searchForm）。折叠是纯视觉行为：不改字段语义、不改提交参数、
 *      不清值 —— 隐藏列里的值照旧随搜索提交（与 gtsys-search-collapse.js 同一口径）。
 *      字段 > 6 时该层已接管（它有自己的「更多/收起」），本层让位，避免两套按钮打架。
 *
 * 为什么不做进生成器 / 视图模板：
 *   与 gtsys-search-collapse.js / gtsys-shortcut.js 同源决策 —— 做成运行时层可一次覆盖
 *   sys 全部存量列表/表单/弹窗产物，零元数据改动、零 `gen view --force` 重生成。
 *
 * 依赖：不依赖 jQuery / gtsys 命名空间（脚本在 <head> 加载，且要能在任何引擎页里安全跑）；
 *       layer 存在时才打补丁（框架页 / 内容页都引了 layer.min.js）。
 * 加载：`app/{sys,admin}/view/common/_container.html`、`app/sys/template/admin/view/common/_container.html`
 *       各一份（内容页：弹窗收敛 + 搜索折叠）；
 *       `app/{sys,admin}/view/index/index.html`、`app/sys/template/admin/view/index/index.html`
 *       各一份（框架页：抽屉 + 弹窗收敛）。
 *
 * 验证：
 *   · 纯逻辑：`node tests/js/gtsys-mobile-test.js`（面积收敛 / 折叠阈值 / 断点判定）；
 *   · 接线：`tests/Unit/Builder/MobileAssetTest.php`；
 *   · 真机：`node docs/test/browser/mobile-adapt-smoke.js`（390×844：抽屉 / 卡片列表 / 弹窗不出屏）。
 */
(function (root) {
    'use strict';

    /** 窄屏断点：与 gtsys-mobile.css 的 @media (max-width: 768px) 严格一致 */
    var PHONE_MAX = 768;
    /** 手机端搜索栏默认展示的字段数（其余折叠，点「更多筛选」展开） */
    var SEARCH_LIMIT = 2;
    /** 折叠列的标记类（样式在 gtsys-mobile.css：display:none !important） */
    var HIDDEN_CLS = 'gt-m-search-extra';
    /** 「更多筛选 / 收起」按钮标记类 */
    var TOGGLE_CLS = 'gt-m-search-toggle';
    /** 搜索栏 id（admin 系契约；layadmin 系不引本文件） */
    var SEARCH_FORM_ID = 'searchForm';

    var doc = root.document || null;

    // ================================================================
    // 1. 基础工具（不引 jQuery）
    // ================================================================
    function isPhone() {
        var w = root.innerWidth;
        if (!w && doc && doc.documentElement) {
            w = doc.documentElement.clientWidth;
        }
        return !!w && w <= PHONE_MAX;
    }

    function hasClass(el, cls) {
        if (!el) { return false; }
        if (el.classList) { return el.classList.contains(cls); }
        return (' ' + (el.className || '') + ' ').indexOf(' ' + cls + ' ') >= 0;
    }

    function addClass(el, cls) {
        if (!el || hasClass(el, cls)) { return; }
        if (el.classList) { el.classList.add(cls); return; }
        el.className = (el.className ? el.className + ' ' : '') + cls;
    }

    function removeClass(el, cls) {
        if (!el || !hasClass(el, cls)) { return; }
        if (el.classList) { el.classList.remove(cls); return; }
        var list = String(el.className || '').split(/\s+/);
        var out = [];
        for (var i = 0; i < list.length; i++) {
            if (list[i] && list[i] !== cls) { out.push(list[i]); }
        }
        el.className = out.join(' ');
    }

    /** 向上找匹配选择器的祖先（Element.closest 的 ES5 兜底） */
    function closest(el, selector) {
        var node = el;
        while (node && node.nodeType === 1) {
            if (node.matches && node.matches(selector)) { return node; }
            node = node.parentNode;
        }
        return null;
    }

    // ================================================================
    // 2. layer 弹窗尺寸收敛（纯函数，Node 单测直接驱动）
    // ================================================================
    /** 把 "900px" / 900 解析成数字；百分比、auto、空值返回 null（表示「不按像素判断」） */
    function pxOf(value) {
        if (typeof value === 'number' && isFinite(value)) { return value; }
        if (typeof value !== 'string') { return null; }
        var m = /^\s*(\d+(?:\.\d+)?)px\s*$/i.exec(value);
        return m ? parseFloat(m[1]) : null;
    }

    /**
     * 收敛弹窗尺寸：只把**超过视口的像素宽/高**改成 100%，其余原样返回。
     *
     * @param {Array|string} area layer.open 的 area（['900px','100%'] / 'auto'）
     * @param {number} vw 视口宽
     * @param {number} vh 视口高
     * @return {Array|string} 新的 area（数组入参时返回新数组，不改原对象）
     */
    function normalizeArea(area, vw, vh) {
        if (!area || typeof area === 'string' || !area.length) { return area; }
        var out = [area[0], area[1]];
        var w = pxOf(out[0]);
        var h = pxOf(out[1]);
        // 宽度：900px 在 390px 视口下必然出屏；高度同理（'100%' / 80% 不动）
        if (w !== null && vw > 0 && w > vw) { out[0] = '100%'; }
        if (h !== null && vh > 0 && h > vh) { out[1] = '100%'; }
        return out;
    }

    var layerPatched = false;

    /** 给 layer.open 套一层尺寸收敛（幂等；layer 不存在时静默跳过） */
    function patchLayer() {
        var L = root.layer;
        if (layerPatched || !L || typeof L.open !== 'function') { return false; }
        var rawOpen = L.open;
        L.open = function (options) {
            try {
                if (options && options.area && isPhone()) {
                    options.area = normalizeArea(options.area, root.innerWidth, root.innerHeight);
                }
            } catch (e) { /* 尺寸收敛失败不影响弹窗本身 */ }
            return rawOpen.apply(this, arguments);
        };
        layerPatched = true;
        return true;
    }

    // ================================================================
    // 3. 抽屉开合（框架页）
    // ================================================================
    function isDrawerOpen() {
        return !!(doc && doc.body && hasClass(doc.body, 'gt-drawer-open'));
    }

    /** 统一出口：body 类 + 汉堡按钮 aria + 遮罩可见性 */
    function setDrawer(open) {
        if (!doc || !doc.body) { return; }
        if (open) {
            addClass(doc.body, 'gt-drawer-open');
        } else {
            removeClass(doc.body, 'gt-drawer-open');
        }
        var btn = doc.querySelector('.navbar-minimalize');
        if (btn && btn.setAttribute) {
            btn.setAttribute('aria-expanded', open ? 'true' : 'false');
            btn.setAttribute('title', open ? '收起左侧导航' : '打开左侧导航');
        }
        var mask = doc.querySelector('.gt-drawer-mask');
        if (mask && mask.setAttribute) {
            mask.setAttribute('aria-hidden', open ? 'false' : 'true');
        }
    }

    function openDrawer() {
        if (isPhone()) { setDrawer(true); }
    }

    function closeDrawer() {
        setDrawer(false);
    }

    function toggleDrawer() {
        if (!isPhone()) { return false; }
        setDrawer(!isDrawerOpen());
        return isDrawerOpen();
    }

    /** 框架页事件：点遮罩关闭 / 点叶子菜单后关闭 / Esc 关闭 */
    function bindShell() {
        if (!doc) { return; }
        if (!doc.querySelector('.gt-side') || !doc.querySelector('#page-wrapper')) { return; }

        // 用**捕获阶段**监听：contabs.js 的菜单 handler 以 `return false` 收尾
        // （jQuery 语义 = preventDefault + stopPropagation），冒泡到 document 的监听永远收不到；
        // 捕获阶段先拿到事件，再用 setTimeout(0) 把"关闭抽屉"排到导航逻辑之后执行。
        doc.addEventListener('click', function (ev) {
            if (!isPhone()) { return; }
            var target = ev.target;
            // ① 遮罩：点击即关
            if (closest(target, '.gt-drawer-mask')) {
                closeDrawer();
                return;
            }
            // ② 叶子菜单（J_menuItem）：导航后收起抽屉；
            //    分组菜单（href="#" 的父级）不收起 —— 用户还要在抽屉里选子项
            var link = closest(target, 'a');
            if (link && closest(link, '#side-menu') && hasClass(link, 'J_menuItem')) {
                root.setTimeout(closeDrawer, 0);
            }
        }, true);

        doc.addEventListener('keydown', function (ev) {
            var key = ev.key || '';
            if ((key === 'Escape' || key === 'Esc') && isDrawerOpen()) {
                closeDrawer();
            }
        }, false);
    }

    // ================================================================
    // 4. 搜索栏折叠（列表页）
    // ================================================================
    /** 是否搜索控件本身（hidden 不算：分 Tab 列表的页签隐藏域是参数通道，不是字段列） */
    function isSearchControl(el) {
        if (!el || el.nodeType !== 1) { return false; }
        var tag = String(el.tagName || '').toUpperCase();
        if (tag === 'INPUT' && String(el.getAttribute('type') || '').toLowerCase() === 'hidden') {
            return false;
        }
        if (el.getAttribute('data-search-field') !== null) { return true; }
        if (tag === 'INPUT' || tag === 'SELECT' || tag === 'TEXTAREA') {
            return el.getAttribute('name') !== null;
        }
        return false;
    }

    function isFieldColumn(el) {
        if (isSearchControl(el)) { return true; }
        if (!el || typeof el.querySelectorAll !== 'function') { return false; }
        var list = el.querySelectorAll('[data-search-field], input[name], select[name], textarea[name]');
        for (var i = 0; i < list.length; i++) {
            if (isSearchControl(list[i])) { return true; }
        }
        return false;
    }

    /** 字段列（form 的直接子元素，保持 DOM 顺序；区间控件的起止两框算一列） */
    function fieldColumns(form) {
        var cols = [];
        if (!form || !form.children) { return cols; }
        for (var i = 0; i < form.children.length; i++) {
            if (isFieldColumn(form.children[i])) { cols.push(form.children[i]); }
        }
        return cols;
    }

    /** 搜索/重置按钮所在列（折叠按钮插在它里面）；看板页的「查询」是 gtsys.chart(...) */
    function buttonBox(form) {
        if (!form || typeof form.querySelector !== 'function') { return null; }
        var btn = form.querySelector(
            'button[onclick*="gtsys.search"], button[onclick*="gtsys.chart"],'
            + ' button[onclick*="gtsys.resetSearch"]'
        );
        return btn && btn.parentNode ? btn.parentNode : null;
    }

    /** 折叠计划（纯函数）：>SEARCH_LIMIT 才折叠 */
    function collapsePlan(count) {
        var n = parseInt(count, 10);
        if (isNaN(n) || n < 0) { n = 0; }
        return {
            collapse: n > SEARCH_LIMIT,
            visible: Math.min(n, SEARCH_LIMIT),
            hidden: Math.max(0, n - SEARCH_LIMIT)
        };
    }

    function paintToggle(btn, expanded) {
        if (!btn) { return; }
        btn.innerHTML = (expanded ? '收起' : '更多筛选')
            + ' <i class="fa ' + (expanded ? 'fa-angle-up' : 'fa-angle-down') + '"></i>';
        btn.setAttribute('aria-expanded', expanded ? 'true' : 'false');
        btn.setAttribute('title', expanded ? '收起隐藏的搜索条件' : '显示更多搜索条件');
    }

    function applySearchCollapse(form, state, expanded) {
        var plan = collapsePlan(state.cols.length);
        if (!plan.collapse) { return; }
        for (var i = plan.visible; i < state.cols.length; i++) {
            if (expanded) {
                removeClass(state.cols[i], HIDDEN_CLS);
            } else {
                addClass(state.cols[i], HIDDEN_CLS);
            }
        }
    }

    function makeToggle(form, state) {
        var btn = doc.createElement('button');
        btn.type = 'button';
        btn.className = 'btn btn-default ' + TOGGLE_CLS;
        paintToggle(btn, false);
        // 只切显示/隐藏：不清值、不触发搜索（与 gtsys-search-collapse.js 同口径）
        btn.onclick = function () {
            state.expanded = !state.expanded;
            applySearchCollapse(form, state, state.expanded);
            paintToggle(btn, state.expanded);
            return false;
        };
        state.box.appendChild(btn);
        return btn;
    }

    /** 按当前视口应用/回退折叠（横竖屏切换、窗口缩放时也走这里） */
    function syncSearch(form) {
        var state = form && form.__gtsysMobileSearch;
        if (!state) { return; }
        var plan = collapsePlan(state.cols.length);
        if (isPhone() && plan.collapse) {
            if (!state.btn) { state.btn = makeToggle(form, state); }
            state.btn.style.display = '';
            state.expanded = false;
            applySearchCollapse(form, state, false);
            paintToggle(state.btn, false);
        } else {
            // 桌面端恢复全部字段；下一次回到手机端重新从「收起」开始
            for (var i = 0; i < state.cols.length; i++) {
                removeClass(state.cols[i], HIDDEN_CLS);
            }
            if (state.btn) { state.btn.style.display = 'none'; }
            state.expanded = false;
        }
    }

    function setupSearch() {
        if (!doc || typeof doc.getElementById !== 'function') { return; }
        var form = doc.getElementById(SEARCH_FORM_ID);
        if (!form || form.__gtsysMobileSearch) { return; }
        // 字段 >6 时 gtsys-search-collapse.js 已接管（同一入口，避免出现两套「更多」按钮）
        if (form.__gtsysSearchCollapse) { return; }
        var box = buttonBox(form);
        if (!box) { return; }
        form.__gtsysMobileSearch = {
            cols: fieldColumns(form),
            box: box,
            btn: null,
            expanded: false
        };
        syncSearch(form);
    }

    // ================================================================
    // 5. 手写宽表兜底（Docker 管理页）
    // ================================================================
    /**
     * Docker 管理是 sys 里唯一没有 `data-mobile-responsive` 的列表（手写 7 列表格），
     * 390px 下整页会被撑到 700+px。给每张表套一层横向滚动容器，把滚动限制在面板内。
     * 只认 `#dockerAdmin` → 其它页面零动作；桌面端不套（CSS 的 .gt-m-table-scroll 也只在窄屏生效）。
     */
    function wrapWideTables() {
        if (!doc || !isPhone()) { return; }
        var root = doc.getElementById('dockerAdmin');
        if (!root || typeof root.querySelectorAll !== 'function') { return; }
        var tables = root.querySelectorAll('table');
        for (var i = 0; i < tables.length; i++) {
            var table = tables[i];
            var parent = table.parentNode;
            if (!parent || hasClass(parent, 'gt-m-table-scroll')) { continue; }
            var wrap = doc.createElement('div');
            wrap.className = 'gt-m-table-scroll';
            parent.insertBefore(wrap, table);
            wrap.appendChild(table);
        }
    }

    // ================================================================
    // 6. 启动 / 视口变化
    // ================================================================
    var resizeTimer = null;

    function onResize() {
        if (resizeTimer) { root.clearTimeout(resizeTimer); }
        resizeTimer = root.setTimeout(function () {
            resizeTimer = null;
            if (!isPhone()) {
                // 旋转/放大回桌面：抽屉必须复位，否则左侧导航仍是浮层且内容不带左边距
                closeDrawer();
            }
            if (doc) {
                var form = doc.getElementById(SEARCH_FORM_ID);
                if (form && form.__gtsysMobileSearch) { syncSearch(form); }
                wrapWideTables();
            }
        }, 150);
    }

    function boot() {
        patchLayer();
        bindShell();
        setupSearch();
        wrapWideTables();
        // 首次进入窄屏时按钮的 aria 初始态
        if (doc && doc.querySelector('.navbar-minimalize')) {
            setDrawer(isDrawerOpen());
        }
    }

    function ready(fn) {
        if (!doc) { return; }
        if (doc.readyState === 'loading' && typeof doc.addEventListener === 'function') {
            doc.addEventListener('DOMContentLoaded', fn, false);
        } else {
            fn();
        }
    }

    // ================================================================
    // 6. 对外暴露（浏览器自动初始化；Node 单测取纯逻辑）
    // ================================================================
    root.gtsysMobile = {
        PHONE_MAX: PHONE_MAX,
        SEARCH_LIMIT: SEARCH_LIMIT,
        HIDDEN_CLS: HIDDEN_CLS,
        TOGGLE_CLS: TOGGLE_CLS,
        isPhone: isPhone,
        pxOf: pxOf,
        normalizeArea: normalizeArea,
        collapsePlan: collapsePlan,
        isSearchControl: isSearchControl,
        isFieldColumn: isFieldColumn,
        fieldColumns: fieldColumns,
        buttonBox: buttonBox,
        patchLayer: patchLayer,
        isDrawerOpen: isDrawerOpen,
        openDrawer: openDrawer,
        closeDrawer: closeDrawer,
        toggleDrawer: toggleDrawer,
        syncSearch: syncSearch,
        setupSearch: setupSearch
    };

    // layer 可能已经加载好：先打补丁，避免 DOM 就绪前的弹窗漏掉收敛
    patchLayer();
    ready(function () {
        try { boot(); } catch (e) { /* 适配层失败不影响页面任何既有功能 */ }
    });

    if (doc) {
        root.addEventListener('resize', onResize, false);
    }

    // Node 沙箱单测（tests/js/gtsys-mobile-test.js）：只取纯逻辑（断点 / 尺寸收敛 / 折叠阈值）
    if (typeof module === 'object' && module.exports) {
        module.exports = root.gtsysMobile;
    }
})(typeof window !== 'undefined' ? window : this);
