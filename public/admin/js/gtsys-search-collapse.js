/**
 * gtsys 搜索栏折叠层（2026-09-29 新增）
 *
 * 需求：列表页搜索字段**超过 6 个**时，只显示前 6 个，其余字段先隐藏，
 *       并在「搜索 / 重置」按钮旁提供一个「更多 / 收起」切换按钮。
 *
 * 为什么不做进生成器 / 模板（与 gtsys-shortcut.js 的决策同源，见其文件头）：
 *   搜索栏是**每菜单生成产物**（admin 系骨架 `form#searchForm`、layadmin 系 `search_shell`
 *   片段 `#gtSearchForm`）。若把折叠结构写进骨架/片段/字段模板，则全部存量列表页产物都要
 *   `gen view --force` 重生成（本仓 admin 66 + layadmin 73 个视图文件），且 `gen check` 会
 *   全库报"产物陈旧"（骨架注释里已记过这条代价）。而折叠是**纯视觉行为**——不改字段语义、
 *   不改提交参数、不改校验，放在引擎无关的 DOM 层即可一次覆盖两套引擎 + 全部存量页面：
 *   零元数据改动、零视图重生成。
 *
 * 口径（改行为前先读）：
 *   · 只数「字段栅格列」，不数按钮列；阈值 LIMIT=6。字段列 ≤ LIMIT 时**什么都不做**
 *     （不插按钮、不加类、不动 DOM）；
 *   · 收起只隐藏列（`display:none`），**控件保留在 DOM 内**：已填的值照旧随搜索提交
 *     （收起是视觉收起，不是清空）；「重置」仍会清空隐藏列里的值（它按 form 逐控件清空）；
 *   · 区间控件（起止两个输入框）占一列 → 算**一个**搜索字段；
 *   · 两套引擎只有按钮样式与词条来源不同，隐藏/切换逻辑同一份。
 *   · **视口断点**（2026-11-13 补，S7 遗留）：可见上限随 `(max-width: 767px)` 变化——
 *     手机 PHONE_LIMIT(2)、桌面非卡片 LIMIT(6)、桌面卡片全部平铺。跨断点时由 matchMedia 的
 *     change 回调调用 relayout(form) 重算；**每次重算都重置为收起态**（手动展开的状态不跨断点）。
 *     只对桌面初始化时已接管（卡片 5~8 或字段 > LIMIT）的搜索栏生效；≤LIMIT 的非卡片页仍由
 *     gtsys-mobile.js / gtsys-layui-mobile.js 处理，避免一个搜索栏出现两套「更多」按钮。
 *
 * **2026-11-16 v2「紧凑搜索条」**（用户反馈"搜索栏占空间太大、box 内 padding 过大"）：
 *   筛选卡（`gtsys-filter-card`，5~8 个搜索字段的 admin 列表页）从 v1 的
 *   「标签置顶 + 控件在下、动作区独占一行」（5 字段页实测 199px）收敛为
 *   「标签左置 + 控件同行、动作区同行右对齐」（同页实测 52px，带条件 chips 时 96px）。
 *   改动**全部集中在 ensureStyle() 注入的卡片样式**：不动搜索栏结构、不动生成器与骨架，
 *   故存量页面刷新即生效、零 `gen view` 重生成；≤4 字段（非卡片）与 layadmin 页面零影响。
 *   逐档实测高度与断点口径见样式段注释、归档 logdocs/works/2026-11/2026-11-16-搜索栏紧凑化.md。
 *
 * 文案：默认中文；layadmin 段容器注入了 `window.GTSYS_LANG`（`cd_ui_lang` 当前语言包）时
 *       优先取词条 `ui_search_more` / `ui_search_less`（缺词条回退中文），与「搜索/重置」
 *       按钮同一套词条机制；admin/sys 段不消费界面词条（`sysapp.ui_lang=false`）→ 恒中文。
 *
 * 契约（生成器/骨架侧改搜索栏结构时**必须同步**本文件）：
 *   admin 系 ：`<form id="searchForm">`，字段列 = form 的直接子元素（内置 `[data-search-field]`）
 *   layadmin ：`<div id="gtSearchForm"><div class="layui-row">` 字段列在 .layui-row 里
 *               （少数骨架——layadmin 看板——用 `form#searchForm` 直排字段，两条路径都支持）
 *   按钮位   ：搜索/重置按钮（含看板骨架的"查询/重置"）的**父元素**；找不到则该页不折叠
 *   两处识别都按"列里有没有搜索控件"判断（`isFieldColumn()`），新增字段类型无需改本文件。
 *
 * 加载：`app/{sys,admin,layadmin}/view/common/_container.html` 与 admin 蓝图各引一份
 *       （静态资源根 `public/admin/`，layadmin 段跨目录引用——先例同 `gtsys-shortcut.js`）。
 *       文件**不依赖 jQuery、不依赖 gtsys 命名空间**（layadmin 页全局无 `$` / 无 `gtsys`），
 *       只用 ES5 + 原生 DOM，以免在任一引擎下加载即报错。
 *
 * 验证：`node tests/js/gtsys-search-collapse-test.js`（Node 沙箱直载真码，假 DOM 驱动）；
 *       契约侧 `tests/Unit/Builder/SearchCollapseAssetTest.php`（五个容器都引了本文件）；
 *       端到端 `docs/test/browser/search-collapse-smoke.js`（两套引擎真机）。
 */
(function (root) {
    'use strict';

    // ================================================================
    // 1. 契约常量（单一真源；改搜索栏结构 / 阈值只改这里）
    // ================================================================
    /** 可见搜索字段上限：超过则其余字段先收起 */
    var LIMIT = 6;
    /** admin 系（Bootstrap Table）搜索表单 id */
    var ADMIN_FORM_ID = 'searchForm';
    /** layadmin 系（layui）搜索壳 id */
    var LAY_FORM_ID = 'gtSearchForm';
    /** 搜索控件选择器：admin 靠 `data-search-field` 标记，layadmin 靠 `name`（tui.js 按 name 收集） */
    var FIELD_SEL = '[data-search-field], input[name], select[name], textarea[name]';
    /** 搜索/重置按钮选择器（含看板骨架的"查询/重置"）：只用于定位**按钮所在元素** */
    var BTN_SEL = '[lay-on="search_bar"], [onclick*="gtsys.search"],'
        + ' [onclick*="gtsys.resetSearch"], [onclick*="gtsys.chart"]';
    /** 收起列标记类（样式由 ensureStyle() 注入，带 !important 压住主题的 display 设定） */
    var HIDDEN_CLS = 'gt-search-extra';
    /** 展开/收起切换按钮标记类 */
    var BTN_CLS = 'gt-search-toggle';
    /** 注入样式块 id（只注入一次） */
    var STYLE_ID = 'gtSearchCollapseStyle';
    /** 筛选卡：5~8 个搜索字段时的结构（采用方案 S1-B，2026-11-12） */
    var CARD_MIN = 5;
    var CARD_MAX = 8;
    var CARD_CLS = 'gtsys-filter-card';
    /** 手机端只露前 2 个字段（与 gtsys-mobile.js 的 SEARCH_LIMIT 同值，避免两套“更多”按钮） */
    var PHONE_LIMIT = 2;
    /** 手机断点媒体查询（与 gtsys-mobile.css 的 @media (max-width: 768px) 对齐口径：≤767px） */
    var PHONE_MEDIA = '(max-width: 767px)';
    /** 按钮图标：两套图标字体各自的口径（[展开态向下=更多, 收起态向上=收起]） */
    var ICON = {
        admin: ['fa fa-angle-down', 'fa fa-angle-up'],
        layadmin: ['layui-icon layui-icon-down', 'layui-icon layui-icon-up']
    };

    // ================================================================
    // 2. 识别（列 / 宿主 / 按钮位 / 引擎）
    // ================================================================
    /**
     * 是否搜索控件本身
     *
     * 为什么要在"列"以外单独判控件：admin 的部分 search 模板（file/files/inputs/num_range/
     * select/switch/popup）把控件直接挂在表单下也可能成为一个直接子元素，而 `querySelector()`
     * **只查后代、不查自身** → 只靠 FIELD_SEL 会漏计这类列。
     * `type="hidden"` 一律不算（分 Tab 列表的页签隐藏域带 `data-search-field`，那是参数通道、不是字段列）。
     */
    function isSearchControl(el) {
        if (!el || el.nodeType !== 1 || typeof el.getAttribute !== 'function') { return false; }
        var tag = String(el.tagName || '').toUpperCase();
        if (tag === 'INPUT' && String(el.getAttribute('type') || '').toLowerCase() === 'hidden') { return false; }
        if (el.getAttribute('data-search-field') !== null) { return true; }
        if (tag === 'INPUT' || tag === 'SELECT' || tag === 'TEXTAREA') {
            return el.getAttribute('name') !== null;
        }
        return false;
    }

    /** 是否"字段栅格列"：自身是搜索控件，或内部含搜索控件（按钮列两者都不满足 → 不算字段） */
    function isFieldColumn(el) {
        if (isSearchControl(el)) { return true; }
        if (!el || typeof el.querySelector !== 'function') { return false; }
        return !!el.querySelector(FIELD_SEL);
    }

    /** 字段列的宿主：layadmin 搜索壳下字段列在 `.layui-row` 里；admin 直接挂在 form 上 */
    function hostOf(form) {
        if (!form || typeof form.querySelector !== 'function') { return null; }
        return form.querySelector('.layui-row') || form;
    }

    /** 字段列清单（保持 DOM 顺序；区间控件的起止两框算一列 = 一个搜索字段） */
    function fieldColumns(form) {
        var host = hostOf(form);
        if (!host || !host.children) { return []; }
        var cols = [];
        for (var i = 0; i < host.children.length; i++) {
            if (isFieldColumn(host.children[i])) { cols.push(host.children[i]); }
        }
        return cols;
    }

    /** 搜索/重置按钮所在元素（其父元素即"按钮位"）；找不到则回退搜索栏宿主（看板骨架的裸按钮） */
    function buttonBox(form) {
        var btn = (form && typeof form.querySelector === 'function') ? form.querySelector(BTN_SEL) : null;
        if (btn && btn.parentNode) { return btn.parentNode; }
        return hostOf(form);
    }

    /** 引擎判定：layadmin 搜索壳里的按钮走 layui 样式，其余（admin/sys）走 Bootstrap 样式 */
    function engineOf(form) {
        if (!form) { return 'admin'; }
        if (form.id === LAY_FORM_ID) { return 'layadmin'; }
        return (typeof form.querySelector === 'function' && form.querySelector('[lay-on="search_bar"]'))
            ? 'layadmin' : 'admin';
    }

    // ================================================================
    // 3. 纯逻辑（单测重点）
    // ================================================================
    /**
     * 折叠计划（纯函数，不碰 DOM）
     *
     * @param {number} count 字段列数
     * @param {number} [limit] 可见上限（缺省 LIMIT=6；手机端筛选卡传 3）
     * @return {{collapse:boolean, visible:number, hidden:number}}
     */
    function collapsePlan(count, limit) {
        var n = parseInt(count, 10);
        if (isNaN(n) || n < 0) { n = 0; }
        var max = parseInt(limit, 10);
        if (isNaN(max) || max < 1) { max = LIMIT; }
        return { collapse: n > max, visible: Math.min(n, max), hidden: Math.max(0, n - max) };
    }

    /** 是否手机视口（≤767px；与 gtsys-mobile.js 同断点）。matchMedia 不存在时视为桌面 */
    function isPhone() {
        return !!(root.matchMedia && root.matchMedia(PHONE_MEDIA).matches);
    }

    /** 界面词条：有 `window.GTSYS_LANG` 词条则取词条，否则回退中文（与 ui_lang() 同口径） */
    function langText(key, fallback) {
        var pack = root.GTSYS_LANG;
        if (pack && typeof pack === 'object' && typeof pack[key] === 'string' && pack[key] !== '') {
            return pack[key];
        }
        return fallback;
    }

    /** 单类名增删（不用 classList：与 H+ / layui 两套老主题的兼容面更大） */
    function toggleClass(el, cls, on) {
        if (!el) { return; }
        var list = String(el.className || '').split(/\s+/);
        var out = [];
        for (var i = 0; i < list.length; i++) {
            if (list[i] && list[i] !== cls) { out.push(list[i]); }
        }
        if (on) { out.push(cls); }
        el.className = out.join(' ');
    }

    // ================================================================
    // 4. DOM 行为（样式注入 / 按钮文案 / 应用折叠态）
    // ================================================================
    /** 注入收起样式（只注入一次） */
    function ensureStyle(doc) {
        if (!doc || typeof doc.getElementById !== 'function' || doc.getElementById(STYLE_ID)) { return; }
        if (typeof doc.createElement !== 'function') { return; }
        var st = doc.createElement('style');
        st.id = STYLE_ID;
        st.type = 'text/css';
        if (typeof st.appendChild === 'function' && typeof doc.createTextNode === 'function') {
            st.appendChild(doc.createTextNode('.' + HIDDEN_CLS + '{display:none !important;}'
                // 筛选卡（S1-B，2026-11-12 引入；2026-11-16 v2「紧凑搜索条」）：
                // v1 是「标签置顶 + 控件在下、四列、动作区独占一行」，真机实测整块 199px，
                // 用户反馈「占空间太大、box 内 padding 过大」。v2 收敛为**单行工具条**：
                //   · 标签从字段上方移到控件左侧（同行）→ 字段高度 61px → 30px；
                //   · 归零 Bootstrap 栅格列的 15px 内边距（卡片左留白 33px → 14px）；
                //   · 控件高 34px → 30px、字号 14px → 12px、内边距 6px 12px → 3px 8px；
                //   · 动作区（搜索/重置）不再独占一行，跟字段同行右对齐，放不下才换行；
                //   · 卡片内外边距 14px 18px 10px → 10px 14px，去掉独占行的虚线分隔。
                // 只加在 form 上（卡片类由本脚本打），不动骨架与生成产物 → 零视图重生成。
                + '.' + CARD_CLS + '{background:#fff;border:1px solid #e7eaec;border-radius:3px;'
                + 'padding:10px 14px;margin:0 0 10px;}'
                // 承载行归零：row 的 -15px 外边距会让卡片比列表宽 30px、左移 15px（与列表外框不对齐）
                + '.gtsys-filter-row{margin-left:0 !important;margin-right:0 !important;}'
                // 搜索栏本体：flex 工具条；**顶部对齐**（不是 flex-end）——
                // H+ 皮肤 `#searchForm .input-group{margin-bottom:5px}`（style.css L14）会给每组控件
                // 留 5px 下外边距，列就比控件高 5px；按"列底"对齐会把搜索/重置整体压低 5px（2026-11-16 用户截图）。
                // 卡片模式里把该外边距归零 + 顶部对齐，按钮与输入框同一条水平线。
                + '#searchForm.' + CARD_CLS + '{display:flex;flex-wrap:wrap;align-items:flex-start;'
                + 'gap:8px 16px;}'
                + '#searchForm.' + CARD_CLS + ' .input-group{margin-bottom:0;}'
                + '#searchForm.' + CARD_CLS + ' > [class*="col-"]{float:none;flex:1 1 168px;'
                + 'width:auto;max-width:360px;min-width:180px;padding-left:0;padding-right:0;margin:0;}'
                // 范围类字段（起止整数/起止日期，生成器给 col-md-4/6）内容更宽 → 占两列
                + '#searchForm.' + CARD_CLS + ' > .col-md-4,#searchForm.' + CARD_CLS + ' > .col-md-6{'
                + 'flex:2 1 300px;}'
                // 动作区：跟在字段行末、贴右；必须带 #searchForm 提高优先级，压过 gtsys-form.css 里
                // `#searchForm > [class*="col-"]:last-child{flex:0 0 auto;margin-left:auto}`
                + '#searchForm.' + CARD_CLS + ' > .gtsys-filter-actions{flex:0 0 auto;width:auto;'
                + 'margin:0 0 0 auto;padding:0;display:flex;align-items:center;gap:6px;border-top:0;}'
                + '#searchForm.' + CARD_CLS + ' > .gtsys-filter-actions .btn{height:30px;'
                + 'padding:0 12px;font-size:12px;line-height:28px;border-radius:3px;}'
                // 字段：标签左置（不再置顶），控件吃满剩余宽度。placeholder 与标签同值时
                // 视觉上不再叠成两行重复文案（v1 的重复正是被逼出置顶标签的原因，现已由单行消化）
                + '#searchForm.' + CARD_CLS + ' .input-group{display:flex;flex-direction:row;'
                + 'align-items:center;width:100%;gap:8px;}'
                + '#searchForm.' + CARD_CLS + ' .input-group .input-group-btn{display:block;'
                + 'width:auto;flex:0 0 auto;min-width:52px;}'
                + '#searchForm.' + CARD_CLS + ' .input-group .input-group-btn .btn{display:block;'
                + 'width:auto;padding:0;border:0;background:transparent;box-shadow:none;'
                + 'font-size:12px;line-height:1.4;font-weight:400;color:#66737f;white-space:nowrap;}'
                + '#searchForm.' + CARD_CLS + ' .input-group .form-control{flex:1 1 auto;min-width:0;'
                + 'height:30px;padding:3px 8px;font-size:12px;border-radius:3px;box-shadow:none;}'
                // placeholder 与左侧标签常常是同一句话（生成器把 label 同时写进占位文本）：
                // 标签已说明字段名，占位文字只作为输入提示，压成浅灰避免「一个字段两遍字段名」的负重感
                + '#searchForm.' + CARD_CLS + ' .input-group .form-control::placeholder{color:#c3ccd6;}'
                + '#searchForm.' + CARD_CLS + ' .input-group select.form-control{padding-right:22px;}'
                // 范围字段（同一 input-group 里两个 input + “至”）：标签在左，两个输入框**同行并排**，
                // 不叠成三行（否则字段高度是别人的三倍）
                + '#searchForm.' + CARD_CLS + ' .input-group:has(input ~ input){display:grid;'
                + 'grid-template-columns:auto minmax(0,1fr) auto minmax(0,1fr);column-gap:6px;'
                + 'align-items:center;}'
                + '#searchForm.' + CARD_CLS + ' .input-group:has(input ~ input) .input-group-btn{'
                + 'grid-column:1;grid-row:1;}'
                + '#searchForm.' + CARD_CLS + ' .input-group:has(input ~ input) .form-control{width:100%;}'
                + '#searchForm.' + CARD_CLS + ' .input-group:has(input ~ input) input:nth-of-type(1){'
                + 'grid-column:2;grid-row:1;}'
                + '#searchForm.' + CARD_CLS + ' .input-group:has(input ~ input) .input-group-addon{'
                + 'grid-column:3;grid-row:1;border:0;background:transparent;color:#8a94a6;}'
                + '#searchForm.' + CARD_CLS + ' .input-group:has(input ~ input) input:nth-of-type(2){'
                + 'grid-column:4;grid-row:1;}'
                // 窄屏：先降到两列（768px 档 5 个字段 = 3 行，不再每字段独占一行），再降到单列
                + '@media (max-width:900px){#searchForm.' + CARD_CLS + ' > [class*="col-"]{'
                + 'flex:1 1 45%;max-width:none;min-width:0;}'
                + '#searchForm.' + CARD_CLS + ' > .gtsys-filter-actions{width:100%;margin-left:0;'
                + 'justify-content:flex-end;}}'
                + '@media (max-width:480px){#searchForm.' + CARD_CLS + ' > [class*="col-"]{flex:1 1 100%;}}'
                // 条件 chips：只在卡片模式出现（S1）
                + '.gtsys-filter-chips{flex:0 0 100%;width:100%;display:flex;flex-wrap:wrap;'
                + 'align-items:center;gap:8px;margin-top:2px;padding-top:10px;'
                + 'border-top:1px dashed #edf0f2;font-size:12px;color:#8b9aa8;}'
                + '.gtsys-filter-chips .gtsys-chip{display:inline-flex;align-items:center;gap:6px;'
                + 'padding:2px 8px;border:1px solid #d7ece7;border-radius:2px;background:#f2f8f6;color:#2f4050;}'
                + '.gtsys-filter-chips .gtsys-chip b{font-weight:600;}'
                + '.gtsys-filter-chips .gtsys-chip a{color:#8b9aa8;text-decoration:none;cursor:pointer;}'
                + '.gtsys-filter-chips .gtsys-chip a:hover{color:#ed5565;}'
                + '.gtsys-filter-chips .gtsys-chip-clear{color:#1ab394;cursor:pointer;text-decoration:none;}'));
        }
        var head = doc.head || (typeof doc.getElementsByTagName === 'function' ? doc.getElementsByTagName('head')[0] : null)
            || doc.documentElement;
        if (head && typeof head.appendChild === 'function') { head.appendChild(st); }
    }

    /** 按钮文案 + 图标（展开态：收起 + 上箭头；收起态：更多 + 下箭头） */
    function paintButton(btn, engine, expanded) {
        var icons = ICON[engine] || ICON.admin;
        var text = expanded ? langText('ui_search_less', '收起') : langText('ui_search_more', '更多');
        var tip = expanded ? '收起隐藏的搜索条件' : '显示更多搜索条件';
        if (typeof btn.setAttribute === 'function') { btn.setAttribute('title', tip); }
        btn.innerHTML = text + ' <i class="' + icons[expanded ? 1 : 0] + '"></i>';
    }

    /**
     * 应用折叠态：收起时给第 limit+1 列起的字段列打隐藏类；展开时全部还原
     *
     * 逐列判定而不是只处理"后段"：断点变化后 limit 可能变大（手机 2 → 桌面 6），
     * 上一轮被藏起来、这一轮应露出的前段列必须显式去掉隐藏类，否则会一直藏着。
     * 不折叠（桌面 / 卡片全平铺）时同样走这里，等于把残留隐藏类全部清掉。
     */
    function applyCollapse(form, expanded, limit) {
        var cols = fieldColumns(form);
        var plan = collapsePlan(cols.length, limit);
        for (var i = 0; i < cols.length; i++) {
            var hide = !expanded && plan.collapse && i >= plan.visible;
            toggleClass(cols[i], HIDDEN_CLS, hide);
        }
        return plan;
    }

    // ================================================================
    // 3.5 筛选卡：条件 chips（S1，2026-11-12）
    // ================================================================

    /** 字段标签：input-group 前缀按钮 > label > placeholder/name */
    function fieldLabel(col) {
        if (!col || typeof col.querySelector !== 'function') { return ''; }
        var btn = col.querySelector('.input-group-btn button');
        if (btn && String(btn.textContent || '').trim()) { return String(btn.textContent).trim(); }
        var lab = col.querySelector('label');
        if (lab && String(lab.textContent || '').trim()) { return String(lab.textContent).trim(); }
        var ctl = col.querySelector('[data-search-field], input, select');
        if (!ctl) { return ''; }
        return String(ctl.getAttribute('placeholder') || ctl.getAttribute('name') || '').trim();
    }

    /** 字段当前值：跳过 hidden；区间控件（同一列两个输入框）用 `起 ~ 止` 展示 */
    function fieldValue(col) {
        if (!col || typeof col.querySelectorAll !== 'function') { return ''; }
        var els = col.querySelectorAll('input,select,textarea');
        var parts = [];
        for (var i = 0; i < els.length; i++) {
            var el = els[i];
            if (String(el.type || '').toLowerCase() === 'hidden') { continue; }
            var v = String(el.value == null ? '' : el.value).replace(/^\s+|\s+$/g, '');
            // 下拉框显示选项文案（如 value=0 → 「禁用」），不直接暴露存储值
            if (v !== '' && String(el.tagName || '').toUpperCase() === 'SELECT'
                && el.options && typeof el.selectedIndex === 'number' && el.selectedIndex >= 0) {
                var opt = el.options[el.selectedIndex];
                var text = opt ? String(opt.textContent || '').replace(/^\s+|\s+$/g, '') : '';
                if (text) { v = text; }
            }
            if (v !== '') { parts.push(v); }
        }
        return parts.join(' ~ ');
    }

    /** 清空一列的控件值（保留控件本身；清完由调用方触发搜索） */
    function clearColumn(col) {
        if (!col || typeof col.querySelectorAll !== 'function') { return; }
        var els = col.querySelectorAll('input,select,textarea');
        for (var i = 0; i < els.length; i++) {
            if (String(els[i].type || '').toLowerCase() === 'hidden') { continue; }
            els[i].value = '';
        }
    }

    /** 触发该页的「搜索」按钮（重算列表；chips 随之刷新） */
    function clickSearch(form) {
        var btn = (typeof form.querySelector === 'function')
            ? form.querySelector('[onclick*="gtsys.search"], [onclick*="gtsys.resetSearch"]')
            : null;
        if (btn && typeof btn.click === 'function') { setTimeout(function () { btn.click(); }, 0); }
    }

    /**
     * 渲染筛选条件 chips（卡片模式下，条件区底部一行）
     *
     * 为什么只在卡片模式：单行筛选（≤4）本来就一眼看得全，再加一行 chips 反而占高度。
     * chips 的 × 只清该控件并重新搜索；「清空全部」清所有控件后搜索（与「重置」同语义）。
     */
    function renderChips(form) {
        var box = form && form.__gtsysChips;
        if (!box) { return; }
        var doc = box.ownerDocument || root.document;
        while (box.firstChild) { box.removeChild(box.firstChild); }
        var cols = fieldColumns(form);
        var count = 0;
        for (var i = 0; i < cols.length; i++) {
            var v = fieldValue(cols[i]);
            if (!v) { continue; }
            count++;
            var chip = doc.createElement('span');
            chip.className = 'gtsys-chip';
            var name = doc.createElement('b');
            name.textContent = fieldLabel(cols[i]) || '条件';
            chip.appendChild(name);
            chip.appendChild(doc.createTextNode(' ' + v));
            var x = doc.createElement('a');
            x.textContent = '×';
            x.title = '移除该条件';
            (function (col) {
                x.onclick = function () {
                    clearColumn(col);
                    renderChips(form);
                    clickSearch(form);
                    return false;
                };
            })(cols[i]);
            chip.appendChild(x);
            box.appendChild(chip);
        }
        if (count) {
            var all = doc.createElement('a');
            all.className = 'gtsys-chip-clear';
            all.textContent = '清空全部';
            all.onclick = function () {
                for (var j = 0; j < cols.length; j++) { clearColumn(cols[j]); }
                renderChips(form);
                clickSearch(form);
                return false;
            };
            box.appendChild(all);
        }
        if (box.style) { box.style.display = count ? 'flex' : 'none'; }
    }

    /** 在卡片里挂 chips 容器 + 搜索/重置后刷新（只做一次） */
    function initChips(form) {
        var doc = form.ownerDocument || root.document;
        if (!doc || typeof doc.createElement !== 'function' || form.__gtsysChips) { return; }
        var box = doc.createElement('div');
        box.className = 'gtsys-filter-chips';
        // 测试沙箱的假 DOM 不一定有 style 对象（Node 单测）；有才设置，避免单测为这一行加桩
        if (box.style) { box.style.display = 'none'; }
        // 动作列（搜索/重置）用显式类标记整行：chips 追加后它不再是 :last-child
        var actions = buttonBox(form);
        if (actions && actions !== form) { toggleClass(actions, 'gtsys-filter-actions', true); }
        form.appendChild(box);
        form.__gtsysChips = box;
        // 搜索/重置后刷新（捕获阶段，先于业务 onclick 记录目标；结果在下一 tick 读取）
        if (typeof form.addEventListener === 'function') {
            form.addEventListener('click', function (e) {
                var t = e.target;
                var oc = t && typeof t.getAttribute === 'function' ? String(t.getAttribute('onclick') || '') : '';
                if (oc.indexOf('gtsys.search') >= 0 || oc.indexOf('gtsys.resetSearch') >= 0) {
                    setTimeout(function () { renderChips(form); }, 0);
                }
            }, true);
        }
        renderChips(form);
    }

    // ================================================================
    // 4.5 视口断点：跨 767px 时重算并应用（2026-11-13，S7 遗留）
    // ================================================================
    /** 当前视口的可见上限：手机 = PHONE_LIMIT；桌面 = 卡片全部平铺、非卡片 = LIMIT */
    function limitFor(isCard, count) {
        return isPhone() ? PHONE_LIMIT : (isCard ? count : LIMIT);
    }

    /**
     * 创建「更多/收起」按钮（每个搜索栏只建一次）
     *
     * 桌面卡片初始化时先不建按钮（全平铺不需要）；缩到手机断点才建。
     * 之后跨断点只切换 `display`、**不删不重建**，保证页面上永远只有一套按钮。
     *
     * @param {Element} form 搜索栏
     * @param {Object} state 初始化时登记的折叠状态
     * @return {Element|null} 按钮元素；按钮位/文档能力缺失时返回 null
     */
    function ensureToggle(form, state) {
        if (state.btn) { return state.btn; }
        var box = buttonBox(form);
        if (!box || typeof box.appendChild !== 'function') { return null; }
        var doc = form.ownerDocument || root.document;
        if (!doc || typeof doc.createElement !== 'function') { return null; }
        var btn = doc.createElement('button');
        btn.type = 'button';
        btn.className = (state.engine === 'layadmin' ? 'layui-btn layui-btn-primary ' : 'btn btn-default ')
            + BTN_CLS;
        paintButton(btn, state.engine, false);
        // 点击互斥：只切"隐藏/显示"，不清值、不触发搜索（搜索仍由用户点「搜索/查询」）
        btn.onclick = function () {
            state.expanded = !state.expanded;
            applyCollapse(form, state.expanded, state.limit);
            paintButton(btn, state.engine, state.expanded);
            return false;
        };
        box.appendChild(btn);
        state.btn = btn;
        return btn;
    }

    /**
     * 按当前视口重算并应用折叠态（对外导出，单测可直接调用）
     *
     * 断点切换一律回到"收起态"：用户手动展开过的状态不跨断点保留
     * （否则手机展开态会被带到桌面、桌面展开态又带回手机）。
     *
     * @param {Element} form 已由 init() 初始化的搜索栏
     * @return {boolean} 是否完成重算（未初始化 / 按钮位缺失时 false，不抛错）
     */
    function relayout(form) {
        var state = form && form.__gtsysSearchState;
        if (!state) { return false; }
        var count = fieldColumns(form).length;
        var limit = limitFor(state.isCard, count);
        var plan = collapsePlan(count, limit);
        state.limit = limit;
        state.expanded = false;      // 断点切换一律重置为收起态
        if (plan.collapse) {
            var btn = state.btn || ensureToggle(form, state);
            // 没有按钮位时宁可全展开，也不把字段藏死（用户没有展开入口）
            if (!btn) { return false; }
            if (btn.style) { btn.style.display = ''; }
            paintButton(btn, state.engine, false);
        } else if (state.btn && state.btn.style) {
            state.btn.style.display = 'none';
        }
        applyCollapse(form, false, limit);
        return true;
    }

    /**
     * 绑定 `(max-width: 767px)` 断点监听（每个搜索栏只绑一次）
     *
     * 优先 `addEventListener('change')`，老浏览器回退 `addListener`；
     * `matchMedia` 不存在（Node 沙箱 / 旧浏览器）时静默跳过，不抛错。
     */
    function bindBreakpoint(form) {
        if (!root.matchMedia || form.__gtsysSearchCollapseBound) { return; }
        var mql = root.matchMedia(PHONE_MEDIA);
        if (!mql) { return; }
        if (typeof mql.addEventListener !== 'function' && typeof mql.addListener !== 'function') { return; }
        form.__gtsysSearchCollapseBound = true;
        var onChange = function () {
            try { relayout(form); } catch (e) { /* 重算失败不影响搜索功能本身 */ }
        };
        if (typeof mql.addEventListener === 'function') {
            mql.addEventListener('change', onChange);
        } else {
            mql.addListener(onChange);
        }
    }

    /** 初始化一个搜索栏（入参：搜索栏表单/容器元素）。不需要折叠且非筛选卡时返回 false 且不动 DOM */
    function init(form) {
        if (!form || form.__gtsysSearchCollapse) { return false; }
        var cols = fieldColumns(form);
        var count = cols.length;
        var doc = form.ownerDocument || root.document;
        // 只认 Bootstrap 栅格列（admin 段）：layadmin 的看板骨架也用 form#searchForm，
        // 但字段列是 layui-col-md2 —— 不能按 form id 判引擎，否则会把 layui 搜索壳套上 Bootstrap 卡片。
        var bootstrapGrid = !!(cols.length && String(cols[0].className || '').indexOf('col-md-') >= 0);
        // 筛选卡模式（S1-B，2026-11-12）：5~8 个搜索字段且为 admin 段（app_type=1）时，
        // 搜索区改为独立卡片、桌面四列平铺不折叠；手机端仍折叠到 2 个（见下方 limit）。
        var isCard = bootstrapGrid && count >= CARD_MIN && count <= CARD_MAX;
        if (isCard) {
            if (!doc) { return false; }
            ensureStyle(doc);
            toggleClass(form, CARD_CLS, true);
            // 筛选卡要和列表外框对齐（2026-11-13 用户截图）：卡片外层常是 Bootstrap `.row`，
            // 它带 -15px 左右外边距，会把卡片拉到内容区外、比列表宽 30px。把承载行归零。
            var wrap = form.parentNode;
            while (wrap && wrap.nodeType === 1 && !(wrap.classList && wrap.classList.contains('row'))) {
                wrap = wrap.parentNode;
            }
            if (wrap && wrap.classList && wrap.classList.contains('row')) {
                wrap.classList.add('gtsys-filter-row');
            }
            initChips(form);
        }
        // 可见上限：手机 2（与 gtsys-mobile 同值）；桌面卡片=全部（不折叠）；桌面非卡片=6
        var limit = limitFor(isCard, count);
        var plan = collapsePlan(count, limit);
        // 桌面既不需要折叠、又不是卡片：本层不接管（≤LIMIT 的非卡片页由
        // gtsys-mobile.js / gtsys-layui-mobile.js 按各自断点处理），零 DOM 改动
        if (!plan.collapse && !isCard) { return false; }
        // 登记折叠状态（卡片桌面虽然暂时不折叠，也要登记：缩到手机断点要折叠到 2 个）
        var state = {
            isCard: isCard,
            engine: engineOf(form),
            limit: limit,
            expanded: false,
            btn: null
        };
        form.__gtsysSearchState = state;
        if (plan.collapse) {
            if (!doc || typeof doc.createElement !== 'function') {
                form.__gtsysSearchState = null;
                return false;
            }
            ensureStyle(doc);
            var btn = ensureToggle(form, state);
            if (!btn) {                 // 按钮位缺失：整层放弃（初始化返回 false，不动 DOM）
                form.__gtsysSearchState = null;
                return false;
            }
            if (btn.style) { btn.style.display = ''; }
            applyCollapse(form, false, limit);   // 初始 = 收起态（只显示前 limit 个）
        }
        // 断点监听：桌面加载后缩到手机 / 手机放大回桌面都要重算（每个搜索栏只绑一次）
        bindBreakpoint(form);
        // 占位标记：卡片桌面也置 true，防止 gtsys-mobile.js 再插一套「更多」按钮
        form.__gtsysSearchCollapse = true;
        return true;
    }

    /** 页面引导：按 id 找搜索栏（admin 系 form#searchForm / layadmin 系 #gtSearchForm） */
    function boot(doc) {
        if (!doc || doc.__gtsysSearchCollapseBound || typeof doc.getElementById !== 'function') { return false; }
        doc.__gtsysSearchCollapseBound = true;
        var form = doc.getElementById(ADMIN_FORM_ID) || doc.getElementById(LAY_FORM_ID);
        if (!form) { return false; }
        return init(form);
    }

    /** DOM 就绪回调（脚本在 <head> 里加载，此时搜索栏还没解析出来） */
    function ready(doc, fn) {
        if (!doc) { return; }
        if (doc.readyState === 'loading' && typeof doc.addEventListener === 'function') {
            doc.addEventListener('DOMContentLoaded', function () { fn(); }, false);
        } else {
            fn();
        }
    }

    // ================================================================
    // 5. 对外暴露（浏览器自动初始化；Node 沙箱取纯逻辑与 DOM 行为做单测）
    // ================================================================
    root.gtsysSearchCollapse = {
        LIMIT: LIMIT,
        ADMIN_FORM_ID: ADMIN_FORM_ID,
        LAY_FORM_ID: LAY_FORM_ID,
        FIELD_SEL: FIELD_SEL,
        BTN_SEL: BTN_SEL,
        HIDDEN_CLS: HIDDEN_CLS,
        BTN_CLS: BTN_CLS,
        STYLE_ID: STYLE_ID,
        PHONE_LIMIT: PHONE_LIMIT,
        PHONE_MEDIA: PHONE_MEDIA,
        CARD_CLS: CARD_CLS,
        CARD_MIN: CARD_MIN,
        CARD_MAX: CARD_MAX,
        isSearchControl: isSearchControl,
        isFieldColumn: isFieldColumn,
        hostOf: hostOf,
        fieldColumns: fieldColumns,
        buttonBox: buttonBox,
        engineOf: engineOf,
        collapsePlan: collapsePlan,
        limitFor: limitFor,
        relayout: relayout,
        langText: langText,
        toggleClass: toggleClass,
        ensureStyle: ensureStyle,
        paintButton: paintButton,
        applyCollapse: applyCollapse,
        fieldLabel: fieldLabel,
        fieldValue: fieldValue,
        renderChips: renderChips,
        initChips: initChips,
        init: init,
        boot: boot
    };

    if (root.document) {
        ready(root.document, function () {
            try { boot(root.document); } catch (e) { /* 折叠失败不影响搜索功能本身 */ }
        });
    }
})(typeof window !== 'undefined' ? window : this);
