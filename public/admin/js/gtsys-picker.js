/**
 * gtsys 选择页共享层（admin / Bootstrap Table 段，2026-09-30 新增；同日 P1 扩充）
 *
 * 背景：选择页（动作 view_template=select / select-aside，弹窗"挑一行回填父表单"）此前把同一段
 * 约 90 行交互**内联在 admin 两个骨架产物**里（select.php 与 select-aside.php 各抄一份），
 * 且已发生漂移——select-aside 漏解析 `?sync=`，联动回填在左搜右表布局下静默失效。
 * 本批次按 layadmin 侧「逐页内联 JS 下沉」的同一口径，把选择页交互收敛到本文件：
 *   骨架只出 markup + `data-gt-picker` 标记 + 底部操作条，行为全站一份。
 *
 * 触发条件（显式标记，向后兼容）：`table[data-gt-picker]`。
 *   老产物（内联副本、无标记）不被接管，不会双重绑定。
 *
 * 职责：
 *   P0 —— ① 行单击选中（.picker-selected 高亮）+ 双击行即确认；
 *         ② 键盘快速路径：打开聚焦搜索框、↑↓ 移行、Enter 确认（搜索框内为搜索）、Esc 关闭；
 *         ③ 已选反馈栏「已选：xxx」+ 未选时「保存」按钮禁用；
 *         ④ 已选值预查（?picker_value=）首屏定位高亮；加载失败提示；
 *         ⑤ 回填协议：parent.gtsys.popupSelected(field, 值, 文本) / rowPopupSelected（行内）、
 *            `?sync=` 联动回填（修复 select-aside 漂移）。
 *   P1 —— ⑥ 输入即搜（防抖 300ms）+ 结果计数「共 N 条」；
 *         ⑦ 多选模式（`data-gt-picker-multiple="true"`，列契约 checkbox）：勾选多行 → 逗号串回填，
 *            已选栏显示「已选 N 项」，键盘 Space 勾选/取消当前行。
 *
 * 与 gtsys-shortcut.js 的共存：快捷层在**捕获阶段**监听且已占用 Enter/双击/Esc（作用于「修改」按钮，
 * 选择页无该按钮 → 不命中、不 preventDefault）；本层在**冒泡阶段**补齐，二者不冲突、不双触发。
 *
 * 打开参数（沿用既有协议，与 layadmin 侧同源）：
 *   ?field=<目标控件名>           回填目标（必填）
 *   ?text_field=<列名>            回填文本列声明（缺省 title→name→主键兜底）
 *   ?mode=row&table=&pk=&fmturl=  行内编辑模式（回填走 rowPopupSelected）
 *   ?sync=目标字段:取值列[;...]   选中后把行数据指定列同步写到父表单其它控件
 *   ?picker_value=<主键>          父表单已有值 → 首屏把它查出来先高亮（一次性，仅单选）
 *
 * 兼容：继续输出全局 `window.pickerSelected` / `window.pickerTextField`（既有浏览器冒烟脚本在用）。
 *
 * 作者：guangtui
 */
(function (root, factory) {
    'use strict';
    var api = factory(root);
    if (typeof module === 'object' && module.exports) {
        module.exports = api;             // Node 沙箱单测（只用纯逻辑）
    }
    if (root) {
        root.gtsysPicker = api;
    }
})(typeof window !== 'undefined' ? window : (typeof globalThis !== 'undefined' ? globalThis : null), function (root) {
    'use strict';

    /** 接管标记属性 */
    var MARK = 'data-gt-picker';

    // ================================================================
    // 1. 纯逻辑（Node 沙箱可直接单测）
    // ================================================================

    /**
     * 解析选择页 URL 参数
     *
     * @param {string} search location.search（含前导 ?，可空）
     * @returns {Object} {field, textField, mode, sync:[{field,col}], pickerValue}
     *                   mode 非 null 时为 {table, pk, fmturl}（行内编辑）
     */
    function parseSearch(search) {
        var q = {};
        var s = String(search || '').replace(/^\?/, '');
        if (s !== '') {
            var pairs = s.split('&');
            for (var i = 0; i < pairs.length; i++) {
                if (pairs[i] === '') { continue; }
                var eq = pairs[i].indexOf('=');
                var k = eq < 0 ? pairs[i] : pairs[i].slice(0, eq);
                var v = eq < 0 ? '' : pairs[i].slice(eq + 1);
                try { k = decodeURIComponent(k.replace(/\+/g, ' ')); } catch (e) { /* 保留原样 */ }
                try { v = decodeURIComponent(v.replace(/\+/g, ' ')); } catch (e) { /* 保留原样 */ }
                if (!(k in q)) { q[k] = v; }
            }
        }
        var out = {
            field: ('field' in q) ? q.field : '',
            textField: ('text_field' in q) ? (q.text_field || '') : '',
            mode: null,
            sync: [],
            pickerValue: ('picker_value' in q) ? (q.picker_value || '') : ''
        };
        if (q.mode === 'row') {
            out.mode = { table: q.table || '', pk: q.pk, fmturl: q.fmturl || '' };
        }
        var syncRaw = q.sync || '';
        if (syncRaw !== '') {
            var items = syncRaw.split(';');
            for (var j = 0; j < items.length; j++) {
                var p = items[j].split(':');
                if (p.length === 2 && trim(p[0]) !== '' && trim(p[1]) !== '') {
                    out.sync.push({ field: trim(p[0]), col: trim(p[1]) });
                }
            }
        }
        return out;
    }

    /** 去首尾空白（不依赖 jQuery，便于 Node 单测） */
    function trim(s) {
        return String(s === null || s === undefined ? '' : s).replace(/^\s+|\s+$/g, '');
    }

    /**
     * 解析回填文本：声明列（?text_field=）优先 → title → name → 主键值兜底
     * @param {Object} row       行数据
     * @param {string} textField 声明列名（可空）
     * @param {string} pkField   主键列名
     * @returns {string} 展示/回填文本
     */
    function resolveText(row, textField, pkField) {
        row = row || {};
        pkField = pkField || 'id';
        var first = function (v) { return v !== undefined && v !== null && v !== ''; };
        if (textField !== '' && first(row[textField])) { return String(row[textField]); }
        if (first(row.title)) { return String(row.title); }
        if (first(row.name)) { return String(row.name); }
        return first(row[pkField]) ? String(row[pkField]) : '';
    }

    /**
     * 计算移动后的行下标（↑↓ 移行，越界钳制）
     * @param {number} current 当前下标（无选中 -1）
     * @param {number} delta   +1/-1
     * @param {number} count   可见行数
     * @returns {number} 新下标（无行时 -1）
     */
    function nextIndex(current, delta, count) {
        if (count <= 0) { return -1; }
        if (current < 0) { return delta > 0 ? 0 : count - 1; }
        var n = current + delta;
        if (n < 0) { n = 0; }
        if (n > count - 1) { n = count - 1; }
        return n;
    }

    /** 防抖（搜索输入即搜） */
    function debounce(fn, ms) {
        var timer = null;
        return function () {
            var self = this, args = arguments;
            if (timer) { clearTimeout(timer); }
            timer = setTimeout(function () { timer = null; fn.apply(self, args); }, ms);
        };
    }

    // ================================================================
    // 2. DOM 层
    // ================================================================

    /**
     * 绑定一个选择页
     * @param {Element} tableEl 带 data-gt-picker 的表格元素
     * @returns {boolean} 是否接管
     */
    function init(tableEl) {
        var $ = root.jQuery;
        if (!$ || !tableEl || typeof tableEl.getAttribute !== 'function') { return false; }
        if (tableEl.getAttribute(MARK) === null) { return false; }
        if (tableEl.__gtPickerBound) { return true; }
        tableEl.__gtPickerBound = true;

        var $table = $(tableEl);
        var tableId = tableEl.id || '';
        var doc = tableEl.ownerDocument || root.document;
        var pkField = tableEl.getAttribute('data-pk-id') || 'id';
        var multiple = tableEl.getAttribute('data-gt-picker-multiple') === 'true';
        var params = parseSearch(root.location ? root.location.search : '');

        // 兼容全局（既有浏览器冒烟脚本读 pickerSelected / pickerTextField）
        root.pickerSelected = null;
        root.pickerTextField = params.textField;

        var state = { selected: null };
        var $bar = $(doc).find('[data-gt-picker-bar]').first();
        var $count = $(doc).find('[data-gt-picker-count]').first();
        var $save = $(doc).find('#pickerSaveBtn').first();
        var $close = $(doc).find('#pickerCloseBtn').first();

        /** 已勾选行（多选模式） */
        function selections() {
            try { return $table.bootstrapTable('getSelections') || []; } catch (e) { return []; }
        }

        /** 更新计数 / 已选反馈栏 / 保存按钮可用态 */
        function renderBar() {
            if (multiple) {
                var n = selections().length;
                if (n > 0) {
                    $bar.text('已选 ' + n + ' 项').removeClass('text-muted');
                    $save.prop('disabled', false);
                } else {
                    $bar.text($bar.attr('data-empty') || '已选：—').addClass('text-muted');
                    $save.prop('disabled', true);
                }
                return;
            }
            if (state.selected) {
                var txt = resolveText(state.selected, params.textField, pkField);
                $bar.text('已选：' + (txt === '' ? '（无文本）' : txt)).removeClass('text-muted');
                $save.prop('disabled', false);
            } else {
                $bar.text($bar.attr('data-empty') || '已选：—').addClass('text-muted');
                $save.prop('disabled', true);
            }
        }

        /** 更新结果计数「共 N 条」（server 分页读 res.total；client/树形读数组长度） */
        function renderCount(res) {
            var n = '';
            if (res && typeof res === 'object' && 'total' in res && res.total !== undefined) { n = res.total; }
            else if (Array.isArray(res)) { n = res.length; }
            else if (res && res.data && res.data.length !== undefined) { n = res.data.length; }
            if (n === '' || n === null) { return; }
            $count.text('共 ' + n + ' 条');
        }

        /** 选中一行（单选高亮 + 反馈栏 + 按钮态） */
        function setSelected(row, $tr) {
            state.selected = row || null;
            root.pickerSelected = state.selected;
            $table.find('tbody tr').removeClass('picker-selected');
            if ($tr && $tr.length) { $tr.addClass('picker-selected'); }
            renderBar();
        }

        /** 确认回填：按单选/多选、表单/行内分别组装值并交给父窗口 */
        function save() {
            var rows, value, text;
            if (multiple) {
                rows = selections();
                if (!rows.length) { if (root.Feng && root.Feng.info) { root.Feng.info('请先选择至少一行'); } return false; }
                value = rows.map(function (r) { return r[pkField]; }).join(',');
                text = rows.map(function (r) { return resolveText(r, params.textField, pkField); }).join(',');
            } else {
                if (!state.selected) { if (root.Feng && root.Feng.info) { root.Feng.info('请先选择一行'); } return false; }
                rows = [state.selected];
                value = state.selected[pkField];
                text = resolveText(state.selected, params.textField, pkField);
            }
            try {
                if (params.mode) {
                    // 行内编辑通常单值；多选退化为取首行文本（行内域一般非多值）
                    root.parent.gtsys.rowPopupSelected(params.field, text, params.mode);
                } else {
                    if (!multiple) {
                        for (var i = 0; i < params.sync.length; i++) {
                            var sv = rows[0][params.sync[i].col];
                            if (sv === undefined || sv === null || sv === '') { continue; }
                            root.parent.gtsys.popupSelected(params.sync[i].field, sv, sv);
                        }
                    }
                    root.parent.gtsys.popupSelected(params.field, value, text);
                }
            } catch (e) { /* 父窗口无约定回调：忽略，仍关窗 */ }
            if (root.gtsys && typeof root.gtsys.closeDialog === 'function') { root.gtsys.closeDialog(); }
            return true;
        }

        /** 关闭（不保存）：自身 iframe 上下文关窗 */
        function close() {
            if (root.gtsys && typeof root.gtsys.closeDialog === 'function') { root.gtsys.closeDialog(); }
        }

        /** 可见数据行（剔除"无记录/加载中"占位行） */
        function visibleRows() {
            var out = [];
            $table.find('tbody > tr').each(function () {
                var $tds = $(this).children('td');
                if (!$tds.length || $tds.first().attr('colspan') || $tds.length < 2) { return; }
                out.push(this);
            });
            return out;
        }

        /** ↑↓ 移行：单选记选中；多选只移动高亮（Space 勾选） */
        function move(delta) {
            var trs = visibleRows();
            if (!trs.length) { return; }
            var current = -1;
            for (var i = 0; i < trs.length; i++) {
                if ($(trs[i]).hasClass('picker-selected')) { current = i; break; }
            }
            var idx = nextIndex(current, delta, trs.length);
            if (idx < 0) { return; }
            var $tr = $(trs[idx]);
            if ($tr[0] && $tr[0].scrollIntoView) { $tr[0].scrollIntoView({ block: 'nearest' }); }
            if (multiple) {
                $table.find('tbody tr').removeClass('picker-selected');
                $tr.addClass('picker-selected');
                return;
            }
            var dataIdx = parseInt($tr.attr('data-index'), 10);
            var rows = $table.bootstrapTable('getData') || [];
            var row = (!isNaN(dataIdx) && rows[dataIdx]) ? rows[dataIdx] : rows[idx];
            setSelected(row, $tr);
        }

        /** Space：多选模式下勾选/取消当前高亮行 */
        function toggleCurrent() {
            var $tr = $table.find('tbody > tr.picker-selected').first();
            if (!$tr.length) { return; }
            var dataIdx = parseInt($tr.attr('data-index'), 10);
            if (isNaN(dataIdx)) { return; }
            var checked = $tr.find('input[type="checkbox"]').prop('checked');
            try { $table.bootstrapTable(checked ? 'uncheck' : 'check', dataIdx); } catch (e) { /* 忽略 */ }
            renderBar();
        }

        // —— 事件绑定 ——
        if (!multiple) {
            $table.on('click-row.bs.table', function (e, row, $tr) { setSelected(row, $tr); });
        } else {
            $table.on('check.bs.table uncheck.bs.table check-all.bs.table uncheck-all.bs.table', function () {
                renderBar();
            });
        }
        // 2026-12-02 修正事件名：Bootstrap Table 真实触发的是 `dbl-click-row.bs.table`
        // （见 bootstrap-table.min.js：`d.trigger("click"===b.type?"click-row":"dbl-click-row", ...)`），
        // 旧写法 `dblclick-row` 少一个连字符 → 监听永远不触发，双击行等于没反应、只能点「保存」。
        // 用户反馈「选择页双击行就应该直接选中并保存」正是这个失效导致的。
        $table.on('dbl-click-row.bs.table', function (e, row, $tr) {
            if (!multiple) { setSelected(row, $tr); }
            save();
        });
        $save.on('click', function () { save(); return false; });
        $close.on('click', function () { close(); return false; });

        // 加载成功：预查已选行高亮（?picker_value=，一次性，仅单选）+ 结果计数 + 多选反馈栏
        $table.on('load-success.bs.table', function (e, res) {
            renderCount(res);
            if (multiple) { renderBar(); return; }
            if (params.pickerValue !== '') {
                var rows = $table.bootstrapTable('getData') || [];
                var $trs = $table.find('tbody > tr');
                for (var i = 0; i < rows.length; i++) {
                    if (String(rows[i][pkField]) === String(params.pickerValue)) {
                        setSelected(rows[i], $trs.eq(i));
                        break;
                    }
                }
            }
        });
        // 加载失败：反馈栏给可重试提示（刷新按钮由骨架恢复）
        $table.on('load-error.bs.table', function () {
            $bar.text('加载失败，请点右上角「刷新」重试').removeClass('text-muted');
        });

        // 输入即搜（P1）：搜索控件 input/change 防抖 300ms → 触发搜索
        var doSearch = debounce(function () {
            if (root.gtsys && typeof root.gtsys.search === 'function' && tableId) { root.gtsys.search(tableId); }
        }, 300);
        $(doc).find('#searchForm [data-search-field]').on('input change', doSearch);

        // 键盘（冒泡阶段，避开快捷层捕获；search 控件内 Enter 触发搜索）
        doc.addEventListener('keydown', function (evt) {
            var key = evt.key;
            if (key === 'ArrowDown' || key === 'ArrowUp') {
                move(key === 'ArrowDown' ? 1 : -1);
                evt.preventDefault();
                return;
            }
            if (key === ' ' || key === 'Spacebar') {
                if (multiple && !isSearchTarget(evt.target)) { toggleCurrent(); evt.preventDefault(); }
                return;
            }
            if (key === 'Enter') {
                if (isSearchTarget(evt.target)) {
                    if (root.gtsys && typeof root.gtsys.search === 'function' && tableId) { root.gtsys.search(tableId); }
                } else if (multiple ? selections().length > 0 : !!state.selected) {
                    save();
                } else {
                    return;
                }
                evt.preventDefault();
                return;
            }
            if (key === 'Escape' || key === 'Esc') {
                // 快捷层若已关窗会 stopPropagation，这里只在未处理时兜底
                close();
            }
        }, false);

        // 打开聚焦搜索控件（无搜索字段时聚焦表格容器，保证键盘可用）
        var $search = $(doc).find('#searchForm [data-search-field], #searchForm input, #searchForm select').first();
        var focusable = $search.length ? $search[0] : $table[0];
        if (focusable && typeof focusable.focus === 'function') {
            try { focusable.focus({ preventScroll: true }); } catch (e) { try { focusable.focus(); } catch (e2) { /* 忽略 */ } }
        }

        renderBar();
        return true;
    }

    /** 焦点是否落在搜索控件上（Enter 语义分流：搜索 vs 确认） */
    function isSearchTarget(node) {
        if (!node || node.nodeType !== 1 || typeof node.closest !== 'function') { return false; }
        return !!(node.closest('#searchForm') || node.closest('[data-search-field]'));
    }

    /** DOM 就绪：接管带 data-gt-picker 的表格 */
    function boot(doc) {
        if (!doc || doc.__gtsysPickerBooted || typeof doc.querySelector !== 'function') { return false; }
        doc.__gtsysPickerBooted = true;
        var tables = doc.querySelectorAll('table[' + MARK + ']');
        var taken = false;
        for (var i = 0; i < tables.length; i++) {
            if (init(tables[i])) { taken = true; }
        }
        return taken;
    }

    /** DOM 就绪回调 */
    function ready(doc, fn) {
        if (!doc) { return; }
        if (doc.readyState === 'loading' && typeof doc.addEventListener === 'function') {
            doc.addEventListener('DOMContentLoaded', function () { fn(); }, false);
        } else {
            fn();
        }
    }

    var api = {
        MARK: MARK,
        parseSearch: parseSearch,
        resolveText: resolveText,
        nextIndex: nextIndex,
        debounce: debounce,
        isSearchTarget: isSearchTarget,
        init: init,
        boot: boot
    };

    if (root && root.document) {
        ready(root.document, function () {
            try { boot(root.document); } catch (e) {
                if (root.console && root.console.warn) { root.console.warn('[gtsys] 选择页初始化异常：' + (e && e.message)); }
            }
        });
    }
    return api;
});
