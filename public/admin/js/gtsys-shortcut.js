/**
 * gtsys 交互引擎 · 键盘快捷键层（2026-09-16 新增，阶段一：固定键位）
 *
 * 设计意图（为什么不做 cd_action 配置化快捷键）：
 *   动作链路已完全"属性驱动"，两条派发链都收敛到单点——
 *     · admin/sys（Bootstrap Table）：`[data-action]` → gtsys.bindAction → dispatch(typename, opt)
 *     · layadmin（layui table）    ：`[lay-event]`  → tui.js table.on('toolbar|tool') → fun[event]
 *   因此快捷键**不需要新增任何语义**：按键 → 在"当前表格作用域"里找到 typename 匹配的真实按钮
 *   → 原生 `el.click()`。这样一到手就免费继承既有全部防护（权限节点 / row_check 提示 /
 *   confirm_text 二次确认 / batch_limit / visible_rule 隐藏后查不到即静默），且：
 *     零元数据改动、零视图重生成、零 cd_action 新字段。
 *   若改为配置化（cd_action 增 shortcut 列），要动 fieldset/CLI/生成模板/admin+layadmin 两套
 *   骨架/存量视图 regen，成本与冲突面都远超收益，故明确不做（档案见
 *   logdocs/works/2026-09/2026-09-16-动作快捷键层.md）。
 *
 * 键位（阶段一最小集，单一真源 = 下方 BINDINGS）：
 *   Ctrl+Enter  提交表单（弹窗内的新增/修改页）
 *   Enter       修改当前选中行（等价点工具栏/行内「修改」）
 *   双击行      同上（列表页行双击，与 Enter 同源）
 *   Ctrl+Alt+N  新增（**不用 Ctrl+N / Alt+N**：浏览器保留键不可拦截，Alt+E/F/D 在 Chrome 是菜单与地址栏）
 *   Esc         关闭最上层弹窗（文档内 layer → 兜底关掉承载本页的父页弹窗）
 *   /           定位搜索框
 *   ?           本页可用快捷键速查（发现性入口，按钮 title 亦会追加组合键提示）
 *
 * 两套引擎共用本文件：静态资源根是 public/admin/（见 docs/static-assets-knowledge.md），
 * layadmin 容器按同一路径引用；文件内**不依赖 jQuery、不依赖 gtsys 命名空间**（纯 DOM + 引擎探测），
 * 以免在 layui 页面（全局无 $ / 无 gtsys）加载即报错。
 *
 * 已知边界（阶段一有意为之，见知识库 §5 末条）：
 *   · 单键（Enter / / / ?）只在焦点不在可交互元素时生效（输入框、按钮、下拉、富文本编辑器一律让行，
 *     避免"打字触发动作""回车同时点中聚焦按钮"的双触发）；
 *   · 行内「分组下拉」里的动作（admin 的 .gt-group-items / layadmin 的 gtGroup_*）**不参与**快捷键，
 *     兜底是点工具栏同名按钮；需要时按 Esc 收起下拉即可；
 *   · 表格作用域靠"鼠标最后交互的表格"推断；一页多表且从未交互过时不动作（宁可不生效，也不打错表）。
 */
(function (root) {
    'use strict';

    // ================================================================
    // 1. 键位表（单一真源；新增键位只在此处加一行）
    // ================================================================
    /**
     * key   ：归一化组合键（normKey 产出的规范串）
     * act   ：submit=提交表单 / action=点动作按钮 / close=关弹窗 / search=定位搜索 / help=速查
     * arg   ：act=action 时的动作 typename（cd_action.type 对应的 typename）
     * bare  ：true=无修饰键的单键，仅在焦点不落在可交互元素时生效
     * tip   ：非空则把组合键提示追加到对应按钮的 title（发现性）
     */
    var BINDINGS = [
        { key: 'ctrl+enter', act: 'submit',  label: '提交表单',     disp: 'Ctrl+Enter' },
        { key: 'enter',      act: 'action',  arg: 'edit', label: '修改选中行', bare: true, disp: 'Enter', tip: true },
        { key: 'ctrl+alt+n', act: 'action',  arg: 'add',  label: '新增',       disp: 'Ctrl+Alt+N', tip: true },
        { key: 'esc',        act: 'close',   label: '关闭弹窗',     disp: 'Esc' },
        { key: '/',          act: 'search',  label: '定位搜索框', bare: true, disp: '/' },
        { key: '?',          act: 'help',    label: '快捷键速查', bare: true, disp: '?' }
    ];

    /** 组合键 → 键位项 的查表（init 前即构建，纯数据） */
    var MATCH = {};
    for (var bi = 0; bi < BINDINGS.length; bi++) { MATCH[BINDINGS[bi].key] = BINDINGS[bi]; }

    // ================================================================
    // 2. 纯逻辑：组合键归一化 / 焦点守卫 / 决策（Node 沙箱可直接单测）
    // ================================================================

    /** keyCode 兜底表（老浏览器无 event.key；本表只覆盖键位表用得到的键） */
    var KEYCODE_MAP = { 13: 'enter', 27: 'esc', 32: 'space', 191: '/' };

    /**
     * 把键盘事件归一化为规范组合串（如 'ctrl+alt+n' / '?' / 'enter'）
     *
     * 规则：
     *   · 修饰键顺序固定 ctrl → alt → meta → shift → 主键；
     *   · 单字符主键**已由浏览器体现 shift**（'?' / '+' 等符号态），故符号键不再重复计入 shift，
     *     否则 `?`（Shift+/）会因多一个 shift 段而匹配不上键位表；
     *   · 字母/数字仍保留 shift 段（'shift+n' 与 'n' 是不同键位）。
     * @param {KeyboardEvent|Object} evt 键盘事件（Node 单测可用同形对象）
     * @returns {string} 规范组合串；无法识别时返回空串
     */
    function normKey(evt) {
        if (!evt) { return ''; }
        var k = (typeof evt.key === 'string' && evt.key !== '') ? evt.key : '';
        if (k === '') {
            // 兜底路径（老浏览器无 event.key）：仅覆盖键位表用到的键
            var code = evt.keyCode || evt.which || 0;
            k = KEYCODE_MAP[code] || '';
            // Shift+/ 是 '?'，兜底路径下必须显式换算，否则 '?' 键位永远匹配不上
            if (code === 191 && evt.shiftKey) { k = '?'; }
        }
        if (k === '') { return ''; }
        if (k === 'Escape' || k === 'Esc') { k = 'esc'; }
        if (k === 'Enter') { k = 'enter'; }
        if (k === ' ') { k = 'space'; }

        var parts = [];
        if (evt.ctrlKey) { parts.push('ctrl'); }
        if (evt.altKey) { parts.push('alt'); }
        if (evt.metaKey) { parts.push('meta'); }
        if (k.length === 1) {
            k = k.toLowerCase();
            // 符号键：shift 已体现在字符本身（如 '?'），不再单列；字母/数字则保留 shift 段
            if (evt.shiftKey && /[a-z0-9]/.test(k)) { parts.push('shift'); }
        } else if (evt.shiftKey) {
            parts.push('shift');
        }
        parts.push(k);
        return parts.join('+');
    }

    /** 富文本/代码编辑器容器选择器（这些控件内部的按键一律不抢，交还控件自己） */
    var EDITOR_SEL = '.edui-editor,.CodeMirror,.xheditor,.ace_editor,.jsoneditor,.layui-layedit,' +
        '[contenteditable],[contenteditable="true"],[contenteditable=""]';

    /**
     * 焦点是否落在"编辑器"里（富文本 / 代码编辑器 / contenteditable）
     *
     * 注意 1：UEditor 的编辑区是**子 iframe 文档**，那里的 keydown 根本不会冒泡到本文档，
     * 其外层 iframe 元素位于 `.edui-editor` 内，由下面的 closest 分支覆盖。
     * 注意 2：**不能**把"任意 iframe 元素"一律当编辑器 —— 弹窗 iframe 刚被点击时，
     * 父文档里的 keydown target 会是 iframe 元素本身，若一律让行，弹窗内的 Esc 就再也关不掉弹窗
     * （本层 2026-09-16 冒烟实测踩到）。故 iframe 只按"是否位于编辑器容器内"判定。
     */
    function isEditorTarget(el) {
        if (!el || el.nodeType !== 1) { return false; }
        if (el.isContentEditable === true) { return true; }
        if (el.getAttribute && el.getAttribute('contenteditable') !== null) { return true; }
        if (typeof el.closest === 'function' && el.closest(EDITOR_SEL)) { return true; }
        return false;
    }

    /** 可交互元素标签（单键在这些元素上必须让行，否则"回车点按钮"会与浏览器原生激活撞车） */
    var INTERACTIVE_TAGS = {
        INPUT: 1, TEXTAREA: 1, SELECT: 1, BUTTON: 1, A: 1, OPTION: 1, LABEL: 1, SUMMARY: 1,
        // iframe：焦点落在弹窗 iframe 元素本身时，无修饰键的单键让行（Esc 不受限，见 decide）
        IFRAME: 1
    };

    /** 焦点是否落在可交互元素（输入框 / 按钮 / 链接…）上 */
    function isInteractiveTarget(el) {
        if (!el || el.nodeType !== 1) { return false; }
        if (INTERACTIVE_TAGS[String(el.tagName).toUpperCase()]) { return true; }
        if (el.isContentEditable === true) { return true; }
        if (typeof el.closest === 'function' && el.closest('[contenteditable]')) { return true; }
        return false;
    }

    /**
     * 决策：本次按键是否命中键位、以及是否被焦点守卫拦下
     * @param {Object} evt      键盘事件（同形对象即可）
     * @param {Object} activeEl 焦点元素（浏览器传 document.activeElement）
     * @returns {?Object} 命中的键位项；不命中/被守卫拦下返回 null
     */
    function decide(evt, activeEl) {
        var combo = normKey(evt);
        if (!combo) { return null; }
        var b = MATCH[combo];
        if (!b) { return null; }
        // 编辑器内一律让行（含 Esc：编辑器自己的 Esc 语义优先）
        if (isEditorTarget(activeEl)) { return null; }
        // 无修饰键的单键：焦点在可交互元素上时让行
        if (b.bare && isInteractiveTarget(activeEl)) { return null; }
        return b;
    }

    // ================================================================
    // 3. DOM 工具（本文件不引 jQuery，故自备最小工具）
    // ================================================================

    /** 元素是否可见（display:none / 未挂载 → 0 尺寸 → false） */
    function visible(el) {
        if (!el) { return false; }
        if (el.offsetWidth || el.offsetHeight) { return true; }
        return !!(el.getClientRects && el.getClientRects().length);
    }

    /** 从候选集中取"首个可见元素"，没有可见的则退回首个（分组下拉内隐藏项也允许程序化点击） */
    function pick(list) {
        if (!list || !list.length) { return null; }
        for (var i = 0; i < list.length; i++) {
            if (visible(list[i])) { return list[i]; }
        }
        return list[0] || null;
    }

    /** 程序化点击，返回是否点到（不抛出：属性选择器遇到畸形主键时按未命中处理） */
    function clickEl(el) {
        if (!el || typeof el.click !== 'function') { return false; }
        el.click();
        return true;
    }

    /** 属性选择器值转义（主键多为数字，但字符串主键/含引号值必须转义，否则 querySelector 抛异常） */
    function cssVal(v) {
        return String(v === null || v === undefined ? '' : v).replace(/["\\]/g, '\\$&');
    }

    /** DOM ready 后执行（脚本在 head 引入，body 尚未解析） */
    function ready(fn) {
        var doc = root.document;
        if (!doc) { return; }
        if (doc.readyState === 'loading') {
            doc.addEventListener('DOMContentLoaded', function () { fn(); }, false);
        } else {
            fn();
        }
    }

    // ================================================================
    // 4. 表格作用域与两套引擎适配
    // ================================================================

    /** 交互痕迹：当前表格 id、已装饰按钮、帮助浮层、mouseover 装饰节流标记 */
    var state = { tableId: '', helpEl: null, hintTimer: 0 };

    /** 页面上的表格 id 清单（admin 用 [data-gtsys-table]，layadmin 用 .tui-table） */
    function tableIds() {
        var doc = root.document, out = [], i;
        if (!doc || !doc.querySelectorAll) { return out; }
        var a = doc.querySelectorAll('[data-gtsys-table]');
        for (i = 0; i < a.length; i++) { if (a[i].id) { out.push(a[i].id); } }
        var b = doc.querySelectorAll('.tui-table');
        for (i = 0; i < b.length; i++) { if (b[i].id) { out.push(b[i].id); } }
        return out;
    }

    /** 由事件目标推断所属表格 id（layadmin 的行/工具栏在渲染出的表格视图内，.tui-table 本身是 layui-hide） */
    function scopeOf(node) {
        if (!node || typeof node.closest !== 'function') { return ''; }
        var view = node.closest('.layui-table-view');
        if (view) {
            // layui 2.13 把表格 id 写在 `lay-table-id`（老版本是 `lay-id`），两个都认
            var id = view.getAttribute('lay-table-id') || view.getAttribute('lay-id');
            if (id) { return id; }
        }
        var t = node.closest('[data-gtsys-table]');
        if (t && t.id) { return t.id; }
        var tb = node.closest('[id$="Toolbar"]');
        if (tb && tb.id) { return tb.id.replace(/Toolbar$/, ''); }
        return '';
    }

    /** 当前表格 id：优先"鼠标最后交互的表"，其次"全页只有一张表"，多表且无痕迹时返回空（不猜） */
    function activeTableId() {
        if (state.tableId) { return state.tableId; }
        var ids = tableIds();
        return ids.length === 1 ? ids[0] : '';
    }

    /** admin：工具栏容器（约定 <tableId>Toolbar，其次表格 data-toolbar 声明的选择器） */
    function adminToolbar(id) {
        var doc = root.document;
        var box = doc.getElementById(id + 'Toolbar');
        if (box) { return box; }
        var t = doc.getElementById(id);
        var sel = t && t.getAttribute ? t.getAttribute('data-toolbar') : '';
        return sel && doc.querySelector ? doc.querySelector(sel) : null;
    }

    /**
     * admin：按 typename 找按钮
     *
     * **顺序很关键**：给了主键时**先找该行的行内按钮**（它自带 data-row-id，直接打开目标记录、
     * 不依赖当前勾选状态），找不到才回退工具栏按钮（工具栏按钮靠 data-check 语义自行提示"请选择"）。
     * 反过来先点工具栏的话，"双击行"会因 bootstrap-table 的 clickToSelect 在双击时
     * 勾选→取消而落成"未选中" → 只弹一句提示、打不开编辑（实测踩到）。
     */
    function adminFind(typename, pk) {
        var doc = root.document, id = activeTableId();
        if (!doc || !id) { return null; }
        var hasPk = (pk !== '' && pk !== null && pk !== undefined);
        // ① 行内按钮（仅当已知主键）
        if (hasPk) {
            var t0 = doc.getElementById(id);
            var scope = (t0 && typeof t0.closest === 'function' && t0.closest('.fixed-table-container')) || (t0 && t0.parentNode);
            if (scope && scope.querySelectorAll) {
                var row = pick(scope.querySelectorAll('[data-action="' + cssVal(typename) + '"]' +
                    '[data-row-id="' + cssVal(pk) + '"]'));
                if (row) { return row; }
            }
        }
        // ② 工具栏按钮
        var box = adminToolbar(id);
        return box ? pick(box.querySelectorAll('[data-action="' + cssVal(typename) + '"]')) : null;
    }

    /**
     * layadmin：已渲染的表格视图容器
     * 选择器口径（2026-09-16 实测 layui 2.13）：视图容器是 `.layui-table-view`，
     * 表格 id 写在 **`lay-table-id`** 上（不是 `lay-id`，其 `lay-filter` 是 layui 内部的
     * `LAY-TABLE-FORM-DF-n`，与页面声明的 lay-filter 无关，**不能拿来认表**）；
     * 老版本兼容 `lay-id`；再退一步：全页只有一张视图时直接用它。
     */
    function layView(id) {
        var doc = root.document;
        if (!doc || !doc.querySelector) { return null; }
        var v = cssVal(id);
        var hit = doc.querySelector('.layui-table-view[lay-table-id="' + v + '"]')
            || doc.querySelector('.layui-table-view[lay-id="' + v + '"]');
        if (hit) { return hit; }
        var all = doc.querySelectorAll('.layui-table-view');
        return all.length === 1 ? all[0] : null;
    }

    /**
     * layadmin：当前页行数据（下标 = tbody 里 tr[data-index]）
     * 优先官方 API `table.getData(id)`（它会剔除 LAY_* 内部键），回退 `table.cache[id]` 内部缓存；
     * 两者都不可用（layui 未加载/版本差异）时返回 null，调用方按"行内按钮找不到"降级。
     */
    function layRows(id) {
        var lay = root.layui;
        if (!lay || !lay.table) { return null; }
        try {
            if (typeof lay.table.getData === 'function') {
                var d = lay.table.getData(id);
                if (d && d.length) { return d; }
            }
        } catch (e) { /* 回退 cache */ }
        return (lay.table.cache && lay.table.cache[id]) || null;
    }

    /** layadmin：某行的主键列名（表元素 pkkey 属性，缺省 id） */
    function layPkKey(id) {
        var tbl = root.document.getElementById(id);
        return (tbl && tbl.getAttribute ? tbl.getAttribute('pkkey') : '') || 'id';
    }

    /**
     * layadmin：按 typename 找按钮
     * 顺序同 adminFind：**先该行的行内按钮**（layui 会用该行数据算出 pkid 调 fun[event]），
     * 再回退工具栏（含分组隐藏清单 —— layui 在工具栏容器上做了 `*[lay-event]` 事件委托，隐藏项也点得动）。
     */
    function layFind(typename, pk) {
        var view = layView(activeTableId());
        if (!view) { return null; }
        var sel = '[lay-event="' + cssVal(typename) + '"]';
        var hasPk = (pk !== '' && pk !== null && pk !== undefined);
        if (hasPk) {
            // 行内按钮：按行数据（下标 = tbody 的 tr[data-index]）匹配 pkkey 值，再取该行内的同名事件按钮
            var id = activeTableId();
            var pkkey = layPkKey(id);
            var rows = layRows(id);
            var trs = view.querySelectorAll('.layui-table-body tbody tr[data-index]');
            for (var i = 0; i < trs.length; i++) {
                var idx = parseInt(trs[i].getAttribute('data-index'), 10);
                var row = rows ? rows[idx] : null;
                if (row && String(row[pkkey]) === String(pk)) {
                    var hit = pick(trs[i].querySelectorAll(sel));
                    if (hit) { return hit; }
                }
            }
        }
        return pick(view.querySelectorAll('.layui-table-tool ' + sel));
    }

    /** 统一入口：按 typename 触发动作（admin → layadmin 顺序探测，两引擎在页面内互斥） */
    function findActionEl(typename, pk) {
        return adminFind(typename, pk) || layFind(typename, pk);
    }

    /** admin：当前选中行主键（仅"恰好单选一行"时返回，多选/无选返回空 —— 交由按钮自身的 check 语义提示） */
    function adminSelectedPk(id) {
        var g = root.gtsys;
        if (!g || typeof g.getSelections !== 'function') { return ''; }
        var sel;
        try { sel = g.getSelections(id) || []; } catch (e) { return ''; }
        if (sel.length !== 1) { return ''; }
        var pkField = (typeof g.getPkField === 'function') ? g.getPkField(id) : 'id';
        var v = (sel[0] || {})[pkField];
        return (v === undefined || v === null) ? '' : String(v);
    }

    /** layadmin：当前选中行主键（同 admin 口径：恰好单选一行才返回） */
    function laySelectedPk(id) {
        var lay = root.layui;
        if (!lay || !lay.table || typeof lay.table.checkStatus !== 'function') { return ''; }
        var st;
        try { st = lay.table.checkStatus(id); } catch (e) { return ''; }
        var data = (st && st.data) || [];
        if (data.length !== 1) { return ''; }
        var tbl = root.document.getElementById(id);
        var pkkey = (tbl && tbl.getAttribute ? tbl.getAttribute('pkkey') : '') || 'id';
        var v = data[0][pkkey];
        return (v === undefined || v === null) ? '' : String(v);
    }

    /** 当前表格的选中行主键（两引擎取其一） */
    function selectedPk() {
        var id = activeTableId();
        if (!id) { return ''; }
        return adminSelectedPk(id) || laySelectedPk(id);
    }

    /**
     * 由"行元素"反查该行主键（双击行编辑用）
     *
     * 为什么不复用 selectedPk：admin 侧 bootstrap-table 开了 `clickToSelect`，
     * 双击 = 两次 click = 勾选后又取消 → 落点行**反而没有选中**，靠 getSelections 会取空。
     * 故按行元素直接反查，三级兜底：行内按钮 data-row-id（formatter.actions 输出）→ layui 行数据
     * （table.getData）→ jQuery + bootstrapTable('getData')[data-index]
     * （与知识库 §5「取行数据用 getData 下标」同口径）。
     * @param {Element} node 双击落点
     * @param {string}  id   所属表格 id
     * @returns {string} 主键值（取不到返回空串）
     */
    function pkFromNode(node, id) {
        if (!node || !id || typeof node.closest !== 'function') { return ''; }
        var tr = node.closest('tr[data-index]');
        if (!tr) { return ''; }
        // ① 行内按钮自带主键（admin：formatter.actions 输出 data-row-id）
        var holder = tr.querySelector('[data-row-id]');
        if (holder) { return holder.getAttribute('data-row-id') || ''; }
        var idx = parseInt(tr.getAttribute('data-index'), 10);
        if (isNaN(idx)) { return ''; }
        // ② layadmin：layui 行数据（下标即 tbody 的 data-index）
        var rows = layRows(id);
        if (rows && rows[idx]) {
            var v = rows[idx][layPkKey(id)];
            return (v === undefined || v === null) ? '' : String(v);
        }
        // ③ admin：jQuery + bootstrapTable('getData')（admin 页面全局有 jQuery）
        var $ = root.jQuery;
        if ($) {
            try {
                var btRows = $('#' + id).bootstrapTable('getData') || [];
                var row = btRows[idx] || {};
                var g = root.gtsys;
                var pkField = (g && typeof g.getPkField === 'function') ? g.getPkField(id) : 'id';
                var pv = row[pkField];
                return (pv === undefined || pv === null) ? '' : String(pv);
            } catch (e) { /* getData 不可用（表格未初始化）→ 放弃 */ }
        }
        return '';
    }

    // ---- 4.1 提交 / 关闭 / 搜索 三类非列表动作的目标元素 ----

    /** 表单页提交按钮：admin 用 [data-gtsys-submit]，layadmin 用 [lay-submit]（外部提交按钮 .tui-submit 兜底） */
    function submitEl() {
        var doc = root.document;
        if (!doc || !doc.querySelectorAll) { return null; }
        return pick(doc.querySelectorAll('[data-gtsys-submit]'))
            || pick(doc.querySelectorAll('[lay-submit]'))
            || pick(doc.querySelectorAll('.tui-submit'));
    }

    /** 搜索框：admin 用 [data-search-field]；layadmin 用搜索坑 [lay-filter="search_bar"] 内首个控件 */
    function searchEl() {
        var doc = root.document;
        if (!doc || !doc.querySelectorAll) { return null; }
        var el = pick(doc.querySelectorAll('[data-search-field]'));
        if (el) { return el; }
        el = pick(doc.querySelectorAll('[lay-filter="search_bar"] input, [lay-filter="search_bar"] select,' +
            ' [lay-filter="search_bar"] textarea'));
        if (el) { return el; }
        return pick(doc.querySelectorAll('#gtSearchForm input, #gtSearchForm select, #gtSearchForm textarea'));
    }

    /**
     * 本文档是否有"模态弹窗"—— 有则不误触列表动作
     *
     * 判据是**可见的模态 layer**（`.layui-layer` 中排除轻提示 msg/tips/loading），
     * 不按遮罩（`.layui-layer-shade`）判定：layer 关闭时遮罩会比弹层晚一步移除，
     * 按遮罩判定会出现"刚关掉弹窗的几百毫秒内所有动作快捷键失效"的抖动（冒烟实测）。
     */
    function dialogOpen() {
        var doc = root.document;
        if (!doc || !doc.querySelectorAll) { return false; }
        var layers = doc.querySelectorAll('.layui-layer');
        for (var i = 0; i < layers.length; i++) {
            if (!visible(layers[i])) { continue; }
            var cls = ' ' + ((layers[i].className || '') + ' ') + ' ';
            if (cls.indexOf(' layui-layer-msg ') >= 0 || cls.indexOf(' layui-layer-tips ') >= 0
                || cls.indexOf(' layui-layer-loading ') >= 0) { continue; }
            return true;
        }
        return false;
    }

    /**
     * 关闭最上层弹窗（Esc）
     * 顺序：本页帮助浮层 → 本文档 z-index 最大的 layer（优先点它自己的关闭按钮，保持 layer 回调语义）
     *       → 兜底：本页是 iframe 弹窗时关掉父页承载自己的那个 layer（与 gtsys.closeDialog / gtFormDone 同口径）。
     * 注：layer 2.1 / layui layer **原生不支持 Esc 关闭**（源码内无 escClose），故由本层承担。
     * @returns {boolean} 是否真的关掉了什么（false 时调用方不 preventDefault，交还浏览器语义）
     */
    function closeTop() {
        if (state.helpEl) { hideHelp(); return true; }
        var doc = root.document;
        if (doc && doc.querySelectorAll) {
            var layers = doc.querySelectorAll('.layui-layer');
            var top = null, topZ = -1;
            for (var i = 0; i < layers.length; i++) {
                if (!visible(layers[i])) { continue; }
                // 轻提示类不占用 Esc：layer.msg（.layui-layer-msg）/ tips / loading 无关闭语义，
                // 抢了 Esc 只会"吃掉一次按键"，用户还得再按一次（实测体验问题）
                var cls = ' ' + ((layers[i].className || '') + ' ') + ' ';
                if (cls.indexOf(' layui-layer-msg ') >= 0 || cls.indexOf(' layui-layer-tips ') >= 0
                    || cls.indexOf(' layui-layer-loading ') >= 0) { continue; }
                // layer 用内联 z-index 表达层级；取最大者即"最上层"
                var z = parseInt((layers[i].style && layers[i].style.zIndex) || '0', 10) || 0;
                if (z >= topZ) { top = layers[i]; topZ = z; }
            }
            if (top) {
                var btn = top.querySelector('.layui-layer-close');
                if (btn && clickEl(btn)) { return true; }
                var times = top.getAttribute('times');
                var L = root.layer || (root.layui && root.layui.layer);
                if (times !== null && L && typeof L.close === 'function') {
                    L.close(parseInt(times, 10));
                    return true;
                }
                return false;
            }
        }
        // 弹窗 iframe 内：父页的 layer 才是承载自己的那层（跨域/异常一律静默）
        try {
            if (root.parent && root.parent !== root && root.parent.layer && root.name) {
                var idx = root.parent.layer.getFrameIndex(root.name);
                // 页签 iframe（layuimini）拿不到 layer 索引 → undefined，天然不会误关页签
                if (idx !== undefined && idx !== null) { root.parent.layer.close(idx); return true; }
            }
        } catch (e) { /* 忽略：跨域或父页无 layer */ }
        return false;
    }

    /** 定位搜索框（并全选已有内容，便于直接改写条件） */
    function focusSearch() {
        var el = searchEl();
        if (!el) { return false; }
        try { el.focus(); } catch (e) { return false; }
        if (typeof el.select === 'function') { try { el.select(); } catch (e) { /* 非文本控件忽略 */ } }
        return true;
    }

    // ================================================================
    // 5. 快捷键速查浮层（自包含，不依赖 layer —— layui/admin 两引擎都能用）
    // ================================================================

    /** 当前页"确实可用"的键位清单（按钮不存在的不列出，避免教用户按无效键） */
    function availableBindings() {
        var out = [];
        for (var i = 0; i < BINDINGS.length; i++) {
            var b = BINDINGS[i];
            var ok = true;
            if (b.act === 'submit') { ok = !!submitEl(); }
            else if (b.act === 'action') { ok = !!findActionEl(b.arg, ''); }
            else if (b.act === 'search') { ok = !!searchEl(); }
            if (ok) { out.push(b); }
        }
        return out;
    }

    /** 展示快捷键速查浮层（再次按 ? 或 Esc / 点浮层关闭） */
    function showHelp() {
        var doc = root.document;
        if (!doc || !doc.body) { return; }
        hideHelp();
        var list = availableBindings();
        var box = doc.createElement('div');
        box.setAttribute('data-gtsys-kbd-help', '1');
        box.style.cssText = 'position:fixed;z-index:999999;top:50%;left:50%;transform:translate(-50%,-50%);' +
            'min-width:320px;max-width:90vw;background:#fff;border:1px solid #dcdcdc;border-radius:4px;' +
            'box-shadow:0 6px 24px rgba(0,0,0,.25);padding:14px 18px;font-size:13px;color:#333;line-height:1.9;';
        var html = '<div style="font-weight:600;margin-bottom:8px;font-size:14px;">键盘快捷键</div>';
        for (var i = 0; i < list.length; i++) {
            html += '<div><code style="display:inline-block;min-width:104px;background:#f5f5f5;' +
                'border:1px solid #e6e6e6;border-radius:3px;padding:0 6px;margin-right:8px;">' +
                (list[i].disp || list[i].key) + '</code>' + list[i].label + '</div>';
        }
        html += '<div style="margin-top:10px;color:#999;font-size:12px;">' +
            'Esc 或点空白处关闭 · 输入框/编辑器内单键快捷键让行</div>';
        box.innerHTML = html;
        // 点浮层外关闭：用一个透明遮罩承载"点击空白"，避免误触页面其它区域
        var mask = doc.createElement('div');
        mask.style.cssText = 'position:fixed;z-index:999998;left:0;top:0;right:0;bottom:0;background:transparent;';
        mask.onclick = hideHelp;
        doc.body.appendChild(mask);
        doc.body.appendChild(box);
        state.helpEl = box;
        state.helpMask = mask;
    }

    /** 收起速查浮层（幂等） */
    function hideHelp() {
        if (state.helpMask && state.helpMask.parentNode) { state.helpMask.parentNode.removeChild(state.helpMask); }
        if (state.helpEl && state.helpEl.parentNode) { state.helpEl.parentNode.removeChild(state.helpEl); }
        state.helpEl = null;
        state.helpMask = null;
    }

    // ================================================================
    // 6. 发现性：把组合键提示追加到对应按钮 title
    // ================================================================

    /** 给一个按钮追加组合键提示（幂等：已标注过的元素跳过） */
    function decorateEl(combo, el) {
        if (!el || !el.getAttribute || !el.setAttribute) { return; }
        if (el.getAttribute('data-gtsys-kbd')) { return; }
        var b = MATCH[combo];
        if (!b || !b.tip) { return; }
        var hint = b.disp || b.key;
        var t = el.getAttribute('title') || '';
        el.setAttribute('title', t ? (t + '（' + hint + '）') : hint);
        el.setAttribute('data-gtsys-kbd', combo);
    }

    /**
     * 为当前页已有按钮补提示。表格刷新会重建行内按钮，故由 mouseover 节流触发再装饰一次。
     */
    function decorate() {
        decorateEl('ctrl+alt+n', findActionEl('add', ''));
        decorateEl('enter', findActionEl('edit', ''));
        decorateEl('ctrl+enter', submitEl());
    }

    /** 装饰节流（mouseover 高频，最多每 400ms 一次） */
    function decorateSoon() {
        if (state.hintTimer) { return; }
        // 无 setTimeout 的宿主（Node 单测沙箱）直接同步装饰一次即可
        if (typeof root.setTimeout !== 'function') { decorate(); return; }
        state.hintTimer = root.setTimeout(function () {
            state.hintTimer = 0;
            try { decorate(); } catch (e) { /* 装饰失败不影响快捷键主流程 */ }
        }, 400);
    }

    // ================================================================
    // 7. 执行入口
    // ================================================================

    /** 执行命中的键位项；返回 true 表示已处理（调用方 preventDefault/stopPropagation） */
    function run(b) {
        if (b.act === 'help') { showHelp(); return true; }
        if (b.act === 'close') { return closeTop(); }
        if (b.act === 'search') { return focusSearch(); }
        if (b.act === 'submit') { return clickEl(submitEl()); }
        if (b.act === 'action') {
            // 本页有模态弹窗时不误触底层列表动作（层级/焦点差异下捕获阶段也可能收到按键）
            if (dialogOpen()) { return false; }
            return clickEl(findActionEl(b.arg, selectedPk()));
        }
        return false;
    }

    /** keydown 总入口（捕获阶段：先于组件自身的 keydown，避免"组件吃掉了按键"） */
    function onKeyDown(evt) {
        if (evt.defaultPrevented) { return; }
        var b = decide(evt, (evt.target && evt.target.nodeType === 1) ? evt.target : root.document.activeElement);
        if (!b) { return; }
        if (!run(b)) { return; }
        if (evt.preventDefault) { evt.preventDefault(); }
        if (evt.stopPropagation) { evt.stopPropagation(); }
    }

    /** 记录"最后交互的表格"（作用域推断的唯一依据） */
    function onScopeHint(evt) {
        var node = evt.target;
        if (!node || node.nodeType !== 1) { return; }
        var id = scopeOf(node);
        if (id) { state.tableId = id; }
        decorateSoon();
    }

    /** 行双击 → 修改（与 Enter 同源：都点同一个「修改」按钮；主键按"落点行"反查） */
    function onDblClick(evt) {
        var node = evt.target;
        if (!node || node.nodeType !== 1 || dialogOpen()) { return; }
        // 落点在输入框/按钮（含行内编辑控件、行内按钮）上时不触发，避免"双击开关"被当成打开编辑
        if (isInteractiveTarget(node) || isEditorTarget(node)) { return; }
        var id = scopeOf(node);
        if (id) { state.tableId = id; }
        id = activeTableId();
        if (!id) { return; }
        var pk = pkFromNode(node, id) || selectedPk();
        if (clickEl(findActionEl('edit', pk))) {
            if (evt.preventDefault) { evt.preventDefault(); }
        }
    }

    /** 初始化（幂等：重复调用/二次加载只绑一次） */
    function init() {
        var doc = root.document;
        if (!doc || doc.__gtsysShortcutBound) { return; }
        doc.__gtsysShortcutBound = true;
        doc.addEventListener('keydown', onKeyDown, true);
        doc.addEventListener('mouseover', onScopeHint, true);
        doc.addEventListener('click', onScopeHint, true);
        doc.addEventListener('dblclick', onDblClick, true);
        ready(function () { try { decorate(); } catch (e) { /* 装饰失败不影响按键 */ } });
    }

    // ================================================================
    // 8. 对外暴露（浏览器自动初始化；Node 沙箱只取纯逻辑做单测）
    // ================================================================
    root.gtsysShortcut = {
        BINDINGS: BINDINGS,
        normKey: normKey,
        decide: decide,
        isEditorTarget: isEditorTarget,
        isInteractiveTarget: isInteractiveTarget,
        init: init,
        // 以下为 DOM 层（单测不覆盖，浏览器 smoke 覆盖）
        decorate: decorate,
        showHelp: showHelp,
        hideHelp: hideHelp,
        closeTop: closeTop,
        focusSearch: focusSearch,
        submitEl: submitEl,
        searchEl: searchEl,
        activeTableId: activeTableId,
        _state: state
    };

    if (root.document) { init(); }
})(typeof window !== 'undefined' ? window : this);
