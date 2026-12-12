/**
 * gtsys 卡片视图渲染引擎（`view_template=card`）
 *
 * 职责：把**列表动作的行数据**渲染成卡片栅格（产品展示 / 图片展示场景）。骨架只出容器标记与
 * 槽位声明（`data-card-layout`），"取数 → 渲染"的行为只有这一份实现：
 *
 *   · admin 段：`gtsys.card.bind($table, '#xxxCard')` —— 复用 bootstrap-table 引擎
 *     （`gtsys.initTable`）取数/分页/排序/勾选/动作分发，表格被置为**隐藏载体**，
 *     卡片在其"重绘后"事件（`post-body.bs.table`）重渲染；
 *   · layadmin 段：`gtsys.card.bindLayui({table, grid, actions, actionRun})` —— 复用 tui.js 的
 *     layui table（同样隐藏表体），用 MutationObserver 监听表体重绘后重渲染。
 *
 * 为什么这样做（而不是自己发一次 XHR）：卡片视图是"表格列表的另一种展示形式"，
 * **不允许出现第二条取数链路** —— 否则搜索参数、数据范围、分页契约、动作分发都会各写一套，
 * 迟早与列表页漂移。故本引擎只做"把已经取回来的行数据换个排布"。
 *
 * 单元格渲染**不另写一套**：按列定义取渲染器 ——
 *   admin 侧列上的 `formatter`（`gtsys.formatter.*`，由 `gtsys.resolveColumnFormatters` 解析成函数）；
 *   layadmin 侧列上的 `templet`（`layadmin/gtsys-layui-columns.js` 生成的函数）。
 * 两者都没有时回落"原始值 + HTML 转义"。
 *
 * 依赖：**无**（vanilla DOM；admin 适配层用到 `window.jQuery`，layadmin 适配层用到 `layui.jquery`，
 * 都在各自 `bind*` 入口内，核心渲染与框架无关 —— 与 `gtsys-chart.js` 同款取舍）。
 *
 * @author guangtui
 */
(function (window, document) {
    'use strict';

    var gtsys = window.gtsys = window.gtsys || {};
    var card = gtsys.card = gtsys.card || {};

    // ============================================================
    // 工具
    // ============================================================

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    /** 属性值转义（URL 等） */
    function attr(s) {
        return esc(s);
    }

    function warn(msg) {
        if (window.console && window.console.warn) { window.console.warn('[gtsys.card] ' + msg); }
    }

    /** 列 formatter 串（`gtsys.formatter.image`）→ row_tpl 名（`image`） */
    function tplOf(formatter) {
        var s = String(formatter == null ? '' : formatter);
        return s.indexOf('gtsys.formatter.') === 0 ? s.slice('gtsys.formatter.'.length) : '';
    }

    /** 封面：值可能是 URL、多条目上传串（`url@@描述|url2`）或 formatter 已渲染好的 HTML */
    function coverHtml(value) {
        var s = value == null ? '' : String(value);
        if (s === '') { return ''; }
        if (s.charAt(0) === '<') { return s; }                 // formatter 输出（含多图 +N 角标）
        var first = s.split('|')[0].split('@@')[0].trim();      // 多条目取首图
        if (first === '' || /^javascript:/i.test(first)) { return ''; }
        return '<img src="' + attr(first) + '" alt="" loading="lazy">';
    }

    /**
     * 单元格渲染：按列定义取渲染器（templet → formatter → 原始值转义）
     *
     * @param {Object} col         列定义（layui 列或 admin 列契约）
     * @param {Object} row         行数据
     * @param {number} index       行下标
     * @param {string} tplOverride 只读展示模板名（`layout.tpls[field]`，可空）
     *                             —— 行内编辑列在列契约里带的是**编辑控件** formatter
     *                             （input/select/switch/popup），卡片是展示形态，必须回落
     *                             `sysfield.row_tpl` 对应的只读 formatter（生成期下发）
     */
    function cellHtml(col, row, index, tplOverride) {
        if (!col) { return ''; }
        try {
            // admin：只读展示 formatter 优先（同一份 gtsys.formatter.*，`this` 仍指向列定义，
            // 故 formatMap/valueMap/formatCss 等列属性照常可读）
            if (tplOverride && gtsys.formatter && typeof gtsys.formatter[tplOverride] === 'function') {
                return gtsys.formatter[tplOverride].call(col, row[col.field], row, index) || '';
            }
            if (typeof col.templet === 'function') {
                // layui：templet(d) → HTML 串（适配器生成的函数已自行转义）
                return col.templet(row) || '';
            }
            if (typeof col.formatter === 'function') {
                // admin：formatter(value, row, index)，`this` 指向列定义
                return col.formatter.call(col, row[col.field], row, index) || '';
            }
        } catch (e) {
            warn('单元格渲染失败：' + (col.field || '') + ' —— ' + (e && e.message));
        }
        var v = col.field ? row[col.field] : '';
        return esc(v == null ? '' : String(v));
    }

    /** 列表 → 字段索引（同名字段后写覆盖，与表格列口径一致） */
    function indexColumns(columns) {
        var byField = {};
        for (var i = 0; i < columns.length; i++) {
            var col = columns[i] || {};
            if (col.field) { byField[String(col.field)] = col; }
        }
        return byField;
    }

    // ============================================================
    // 核心渲染（框架无关）
    // ============================================================

    /**
     * 渲染卡片栅格
     *
     * @param {HTMLElement} grid     容器（`view/card/area.php` 产物）
     * @param {Array}       rows     行数据（当前页）
     * @param {Array}       columns  列定义（admin 已解析 formatter / layui 已带 templet）
     * @param {Object}      layout   槽位声明（data-card-layout）
     * @param {Object}      opts     {onCheck, checkedIndexes, actionsSelector, actionRun}
     */
    card.render = function (grid, rows, columns, layout, opts) {
        if (!grid) { return; }
        layout = layout || {};
        opts = opts || {};
        rows = rows || [];
        columns = columns || [];

        var byField = indexColumns(columns);
        var span = parseInt(layout.span, 10);
        if (!(span > 0)) { span = parseInt(grid.getAttribute('data-card-span'), 10) || 4; }
        grid.className = 'gtsys-cards gtsys-cards-span-' + span;

        if (!rows.length) {
            grid.innerHTML = '<div class="gtsys-cards-empty">'
                + esc(layout.empty || '暂无数据') + '</div>';
            return;
        }

        // 卡片操作区按钮：admin 走操作列的 formatter（自带分组与行级可见规则）；
        // layadmin 因按钮不在 layui 表格 DOM 内、拿不到 tool 事件，改由段件出**模板**再逐卡复制
        var actionsTemplate = '';
        if (opts.actionsSelector) {
            var src = document.querySelector(opts.actionsSelector);
            if (src) { actionsTemplate = src.innerHTML; }
        }

        var checked = {};
        var list = opts.checkedIndexes || [];
        for (var c = 0; c < list.length; c++) { checked[String(list[c])] = true; }

        var html = '';
        for (var i = 0; i < rows.length; i++) {
            html += cardHtml(rows[i], i, byField, layout, actionsTemplate, checked[String(i)]);
        }
        grid.innerHTML = html;

        // 事件绑定（每次重渲染后重绑：卡片 DOM 是整体替换的）
        bindEvents(grid, rows, opts);
    };

    /** 取某字段的只读展示模板名（生成期下发；无则返回空串 → 用列上自带的渲染器） */
    function slotTpl(layout, field) {
        var map = layout && layout.tpls ? layout.tpls : null;
        return (map && field && map[field]) ? String(map[field]) : '';
    }

    /** 单卡 HTML（栅格壳 `.gtsys-card` 管占宽，`.gtsys-card-box` 管边框与阴影） */
    function cardHtml(row, index, byField, layout, actionsTemplate, checked) {
        var html = '<div class="gtsys-card" data-index="' + index + '">';
        html += '<div class="gtsys-card-box">';

        // 卡片勾选：与隐藏数据表的选中态双向同步（批量动作用的是表格选中集）
        if (layout.select) {
            html += '<label class="gtsys-card-check" title="选择">'
                + '<input type="checkbox" class="gtsys-card-check-input" data-index="' + index + '"'
                + (checked ? ' checked' : '') + '></label>';
        }

        // 封面槽位
        if (layout.cover) {
            var cover = coverHtml(row[layout.cover]);
            html += '<div class="gtsys-card-cover">'
                + (cover || '<span class="gtsys-card-nocover"><i class="fa fa-picture-o"></i></span>')
                + '</div>';
        }

        html += '<div class="gtsys-card-body">';
        // 标题 + 角标
        html += '<div class="gtsys-card-head">';
        html += '<div class="gtsys-card-title">'
            + (layout.title
                ? cellHtml(byField[layout.title], row, index, slotTpl(layout, layout.title))
                : '')
            + '</div>';
        if (layout.badge) {
            html += '<div class="gtsys-card-badge">'
                + cellHtml(byField[layout.badge], row, index, slotTpl(layout, layout.badge)) + '</div>';
        }
        html += '</div>';

        // 摘要槽位（长文本）
        if (layout.desc) {
            html += '<div class="gtsys-card-desc">'
                + cellHtml(byField[layout.desc], row, index, slotTpl(layout, layout.desc)) + '</div>';
        }

        // 正文键值行（列名：值）
        var fields = layout.fields || [];
        if (fields.length) {
            html += '<ul class="gtsys-card-meta">';
            for (var f = 0; f < fields.length; f++) {
                var one = fields[f] || {};
                var val = cellHtml(byField[one.field], row, index, slotTpl(layout, one.field));
                html += '<li><span class="gtsys-card-k">' + esc(one.title || one.field) + '</span>'
                    + '<span class="gtsys-card-v">' + val + '</span></li>';
            }
            html += '</ul>';
        }
        html += '</div>';   // .gtsys-card-body

        // 操作区（两段来源不同，故"有列就用列的渲染器，没有才回落模板"）：
        //   · admin：操作列（field=_actions）在列契约里，formatter 自带分组下拉与行级可见规则；
        //   · layadmin：适配器把操作列换成了 layui 的 `{toolbar:'#gtRowTools'}`（无 field），
        //     故这里取不到列定义 → 回落段件给出的按钮模板
        var actions = (layout.actions && byField[layout.actions])
            ? cellHtml(byField[layout.actions], row, index, '')
            : '';
        if (!actions) { actions = actionsTemplate; }
        if (actions) {
            html += '<div class="gtsys-card-actions">' + actions + '</div>';
        }

        return html + '</div></div>';
    }

    /** 卡片区事件：勾选回写表格；layui 行按钮直调分发器 */
    function bindEvents(grid, rows, opts) {
        var boxes = grid.querySelectorAll('.gtsys-card-check-input');
        for (var i = 0; i < boxes.length; i++) {
            boxes[i].onchange = (function (el) {
                return function () {
                    var idx = parseInt(el.getAttribute('data-index'), 10);
                    if (typeof opts.onCheck === 'function') { opts.onCheck(idx, !!el.checked); }
                };
            })(boxes[i]);
        }

        if (typeof opts.actionRun !== 'function') { return; }
        var btns = grid.querySelectorAll('[lay-event]');
        for (var b = 0; b < btns.length; b++) {
            btns[b].onclick = (function (btn) {
                return function (ev) {
                    if (ev && ev.stopPropagation) { ev.stopPropagation(); }
                    var idx = parseInt(btn.getAttribute('data-card-index') || '-1', 10);
                    opts.actionRun(String(btn.getAttribute('lay-event') || ''), rows[idx], idx);
                    return false;
                };
            })(btns[b]);
        }
    }

    // ============================================================
    // admin 适配层（bootstrap-table）
    // ============================================================

    /**
     * 绑定 bootstrap-table 数据表（admin 段）
     *
     * @param {jQuery} $table       已 `gtsys.initTable()` 的数据表
     * @param {string} gridSelector 卡片容器选择器
     */
    card.bind = function ($table, gridSelector) {
        var $ = window.jQuery;
        if (!$ || !$table || !$table.length) { warn('admin 适配层需要 jQuery 与数据表元素'); return; }
        var $grid = $(gridSelector);
        if (!$grid.length) { warn('找不到卡片容器：' + gridSelector); return; }

        // 卡片模式：隐藏表体/表头/合计与表格自带工具按钮，保留分页条（样式见 gtsys-card.css）
        var $wrap = $table.closest('.bootstrap-table');
        if ($wrap.length) {
            $wrap.addClass('gtsys-card-mode');
            // 动作工具栏被 bootstrap-table 搬进了 .fixed-table-toolbar：卡片要排在它下面，
            // 故把工具条整体提到卡片区之前（DOM 顺序决定视觉顺序）
            var $toolbar = $wrap.children('.fixed-table-toolbar');
            if ($toolbar.length) { $toolbar.insertBefore($grid); }
        }

        // 列契约：与表格同一份 data-columns，formatter 串解析成函数（卡片与列表同源渲染）
        var columns = $.extend(true, [], $table.data('columns') || []);
        if (typeof gtsys.resolveColumnFormatters === 'function') { gtsys.resolveColumnFormatters(columns); }
        var layout = $grid.data('card-layout') || {};
        var pkField = $table.data('pk-id') || 'id';
        var lastRows = [];

        function render() {
            lastRows = $table.bootstrapTable('getData') || [];
            var checked = [];
            var sels = $table.bootstrapTable('getSelections') || [];
            for (var i = 0; i < lastRows.length; i++) {
                for (var s = 0; s < sels.length; s++) {
                    if (String(sels[s][pkField]) === String(lastRows[i][pkField])) { checked.push(i); break; }
                }
            }
            card.render($grid[0], lastRows, columns, layout, {
                checkedIndexes: checked,
                onCheck: function (index, isChecked) {
                    // 回写表格选中态：批量动作读的是表格选中集（getSelections）
                    $table.bootstrapTable(isChecked ? 'check' : 'uncheck', index);
                }
            });
        }

        // 数据表"重绘后"即重渲染：首屏、搜索、翻页、增删改后刷新都是这一条路径
        $table.on('post-body.bs.table', render);
        // 表格侧勾选（含表头全选）后同步卡片勾选框
        $table.on('check.bs.table uncheck.bs.table check-all.bs.table uncheck-all.bs.table', render);
        render();
    };

    // ============================================================
    // layadmin 适配层（layui table / tui.js）
    // ============================================================

    /**
     * 绑定 layui 数据表（layadmin 段）
     *
     * tui.js 在 DOM ready 时接管 `.tui-table` 并渲染表体，**没有可插桩的 done 回调**，
     * 故这里用 MutationObserver 监听表体重绘（翻页/搜索/动作后 reload 都会重建行 DOM）
     * 再重渲染卡片 —— 不修改 tui.js，也不引第二条取数链路。
     *
     * @param {Object} opt {table, grid, actions, actionRun}
     */
    card.bindLayui = function (opt) {
        opt = opt || {};
        var layui = window.layui;
        if (!layui || !layui.table || !layui.jquery) { warn('layadmin 适配层需要 layui'); return; }
        var $ = layui.jquery, table = layui.table;
        var tableId = String(opt.table || '');
        var gridId = String(opt.grid || '');
        var grid = document.getElementById(gridId);
        if (!grid || tableId === '') { warn('layadmin 适配层参数不完整'); return; }

        var tries = 0, done = false, timer = null;

        function view() { return $('.layui-table-view[lay-id="' + tableId + '"]'); }

        function setup() {
            var $v = view();
            if (!$v.length) { return false; }
            $v.addClass('gtsys-lay-card-mode');
            // 动作工具条提到卡片区上方（layui 的 tool 事件绑在工具条元素自身，移动 DOM 不影响分发）
            $v.children('.layui-table-tool').insertBefore($(grid));
            $v.find('.layui-table-tool-self').hide();   // layui 自带的筛选/导出/打印/重载图标
            observe($v);
            return true;
        }

        function observe($v) {
            var body = $v.find('.layui-table-body')[0];
            if (!window.MutationObserver || !body) { return; }
            var t = null;
            new MutationObserver(function () {
                clearTimeout(t);
                t = setTimeout(render, 0);   // 合并同一次渲染的多条 mutation
            }).observe(body, { childList: true, subtree: true });
        }

        function render() {
            var rows = [];
            try { rows = table.getData(tableId) || []; } catch (e) { rows = []; }
            var cols = (window.gtsysLayuiColumns && typeof window.gtsysLayuiColumns.fromTable === 'function')
                ? (window.gtsysLayuiColumns.fromTable($('#' + tableId)) || [])
                : [];
            // 行按钮标记：给每个按钮补一个"行下标"，点击时按它取行数据
            card.render(grid, rows, cols, $(grid).data('card-layout') || {}, {
                actionsSelector: opt.actions || '',
                actionRun: typeof opt.actionRun === 'function' ? opt.actionRun : null
            });
            markActionRows(grid);
        }

        /** 给卡片操作区按钮补 data-card-index（按钮模板是逐卡复制的，行下标运行时才知道） */
        function markActionRows(el) {
            var cards = el.querySelectorAll('.gtsys-card');
            for (var i = 0; i < cards.length; i++) {
                var btns = cards[i].querySelectorAll('.gtsys-card-actions [lay-event]');
                for (var b = 0; b < btns.length; b++) {
                    btns[b].setAttribute('data-card-index', cards[i].getAttribute('data-index') || '0');
                }
            }
        }

        if (setup()) { done = true; }
        if (done) { render(); }
        // 等 tui.js 渲染出表格视图（最多 ~5s）后接管
        timer = setInterval(function () {
            if (done) { clearInterval(timer); return; }
            if (setup()) { done = true; clearInterval(timer); render(); return; }
            if (++tries > 25) { clearInterval(timer); render(); }
        }, 200);
    };
})(window, document);
