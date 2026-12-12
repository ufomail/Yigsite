/**
 * gtsys 看板页工具条层（2026-09-30 新增）
 *
 * 需求：`view_template=board` 的看板页（骨架 `.gtsys-chartboard`）此前只有"筛选 + 一堆卡片"，
 * 没有任何页面级操作：不能手动刷新、不能自动刷新（`config.board.refresh` 只能配死）、
 * 看不到"数据是什么时候取的"、图也导不出来；筛选条件生效后也看不出"当前看的是哪一档数据"。
 * 本层补上这一条工具条与卡片级操作。
 *
 * 为什么做成**运行时 DOM 层**（与 `gtsys-chart-collapse.js` / `gtsys-search-collapse.js` / `gtsys-note-dismiss.js` 同源决策）：
 *   · 工具条是**纯视觉 + 调引擎 API**，与生成物无关；写进骨架则两段骨架各写一份、
 *     4 个存量看板菜单都要 `gen view --force` 重生成、`gen check` 报陈旧；
 *   · 只服务看板页 → 认骨架下发的 `[data-gtsys-board]` 标记，列表页顶部的图表区
 *     （同为 `.gtsys-chartboard`）**不会被注入**。
 *
 * 与图表引擎的分工（`public/admin/js/gtsys-chart.js`，单一职责）：
 *   · 引擎出**能力**：`reloadAll / setRefresh / refreshCard / exportPng / exportCsv / exportAllPng /
 *     getCards / getData / lastUpdated`，并在"全部卡片取数完成"时写 `data-chart-updated`
 *     到 `.gtsys-chartboard` 且派发 `gtsys:chart-updated` 事件；
 *   · 本层出**界面与交互**，不碰 ECharts 实例、不改 option、不参与取数。
 *
 * 加载：两段 `_container`（admin 蓝图 / admin 实例 / sys / layadmin 蓝图 / layadmin 实例）各引一份；
 *       样式在 `public/admin/css/gtsys-chart.css`（5 个容器已统一引入，故本层不再注入 <style>）。
 *       文件不依赖 jQuery / layui / gtsys 命名空间（纯 DOM + ES5），两段都能安全加载。
 *
 * 对外 API（Node 单测可直接 require 纯函数部分）：
 *   gtsysBoardBar.langText(key, fallback)        词条取值（缺词条回退中文）
 *   gtsysBoardBar.refreshChoices()               自动刷新下拉项
 *   gtsysBoardBar.collectFilters(doc)            当前生效的筛选条件（[{el,label,value}]）
 *   gtsysBoardBar.groupFilters(list)             按字段名分组（区间字段合成一条）
 *   gtsysBoardBar.chipText(group)                条件回显文案
 *   gtsysBoardBar.init(doc)                      注入工具条与卡片操作（返回是否接管）
 *   gtsysBoardBar.boot(doc)                      按看板页标记自动接管（幂等）
 *
 * 作者：guangtui
 */
(function (root, factory) {
    'use strict';
    var api = factory(root);
    if (typeof module === 'object' && module.exports) {
        module.exports = api;               // Node 沙箱单测
    }
    if (root) {
        root.gtsysBoardBar = api;
    }
})(typeof window !== 'undefined' ? window : (typeof globalThis !== 'undefined' ? globalThis : null), function (root) {
    'use strict';

    /** 看板页标记（board 骨架下发；列表页的图表区没有它） */
    var PAGE_SEL = '[data-gtsys-board]';
    /** 看板区容器（与 gtsys-chart.css 的类名契约同源） */
    var BOARD_SEL = '.gtsys-chartboard';
    /** 工具条 / 条件回显 / 卡片操作 类名 */
    var BAR_CLS = 'gtsys-board-bar';
    var CHIPS_CLS = 'gtsys-board-chips';
    var OPS_CLS = 'gtsys-card-ops';
    /** 被本层接管的标记（幂等：重复 boot 不重复注入） */
    var BOUND_ATTR = 'data-gtsys-board-bar';
    /** 自动刷新下拉项（秒 → 文案；0 = 不自动刷新） */
    var REFRESH_CHOICES = [
        { sec: 0, key: 'ui_board_refresh_off', text: '不自动刷新' },
        { sec: 30, key: 'ui_board_refresh_30', text: '每 30 秒' },
        { sec: 60, key: 'ui_board_refresh_60', text: '每 1 分钟' },
        { sec: 300, key: 'ui_board_refresh_300', text: '每 5 分钟' }
    ];
    /** 区间字段的值连接符（同一字段名的多个生效值合成一条回显） */
    var RANGE_JOIN = ' ~ ';

    // ================================================================
    // 纯逻辑（Node 单测覆盖）
    // ================================================================

    /** 界面词条：命中 window.GTSYS_LANG 用词条，否则回退中文（与其它运行时层同口径） */
    function langText(key, fallback) {
        var pack = root && root.GTSYS_LANG;
        if (pack && typeof pack === 'object' && typeof pack[key] === 'string' && pack[key] !== '') {
            return pack[key];
        }
        return fallback;
    }

    /** 自动刷新下拉项（含词条解析） */
    function refreshChoices() {
        return REFRESH_CHOICES.map(function (c) {
            return { sec: c.sec, text: langText(c.key, c.text) };
        });
    }

    /**
     * 当前生效的筛选条件（只读 DOM，不触发任何请求）
     *
     * 生效口径 = 搜索表单里"值非空"的 `[data-search-field]`（与引擎取数时序列化的口径一致；
     * 复选框按勾选态计、下拉空选项不计）。
     *
     * @returns {Array<{el:Element,label:string,value:string,key:string}>}
     */
    function collectFilters(doc) {
        if (!doc || typeof doc.getElementById !== 'function') { return []; }
        var form = doc.getElementById('searchForm');
        if (!form || typeof form.querySelectorAll !== 'function') { return []; }
        var nodes = fieldNodes(form);
        var out = [];
        for (var i = 0; i < nodes.length; i++) {
            var el = nodes[i];
            var val = el.value;
            if (el.type === 'checkbox' || el.type === 'radio') {
                if (!el.checked) { continue; }
                val = val === '' ? langText('ui_board_yes', '是') : val;
            }
            if (val === '' || val === null || val === undefined) { continue; }
            out.push({
                el: el,
                key: String(el.getAttribute('data-search-key') || el.id || el.name || ''),
                label: labelOf(el),
                value: String(val)
            });
        }
        return out;
    }

    /**
     * 搜索栏字段节点（与引擎 `gtsys-chart.js::scanFieldNodes()` 同一口径）
     *
     * admin 段搜索控件带 `data-search-field`；**layadmin 段不带**（只写 name/id，日期区间还是两个
     * hidden 域）—— 2026-09-30 实测：只看 `data-search-field` 会让 layadmin 段的条件回显恒为空。
     */
    function fieldNodes(form) {
        var marked = form.querySelectorAll('[data-search-field]');
        if (marked.length) { return marked; }
        var all = form.querySelectorAll('input, select, textarea');
        var out = [];
        for (var i = 0; i < all.length; i++) {
            var el = all[i];
            var t = String(el.type || '').toLowerCase();
            if (t === 'button' || t === 'submit' || t === 'reset' || t === 'file') { continue; }
            if (!el.name && !el.id) { continue; }
            out.push(el);
        }
        return out;
    }

    /**
     * 字段显示名：admin 段取输入组左按钮文本，layadmin 段取 label / placeholder，最后退化字段名
     *
     * 两段搜索控件的结构不同（admin：`.input-group > .input-group-btn > button` 显示字段名；
     * layadmin：`.layui-form-item` 内 input 的 placeholder 带"起/止"后缀），这里统一归一。
     */
    function labelOf(el) {
        var box = closest(el, '.input-group') || closest(el, '.layui-form-item') || el.parentNode;
        if (box && typeof box.querySelector === 'function') {
            var btn = box.querySelector('button');
            if (btn && okLabel(btn.textContent)) { return String(btn.textContent).replace(/\s+/g, ''); }
            var lab = box.querySelector('label');
            if (lab && okLabel(lab.textContent)) { return String(lab.textContent).replace(/\s+/g, ''); }
            // layadmin 段：同栏里带 placeholder 的可见输入框才是"字段名"的载体
            // （区间字段的两个 hidden 域自己没有 placeholder）
            var named = box.querySelector('input[placeholder], textarea[placeholder]');
            if (named && okLabel(named.getAttribute('placeholder'))) {
                return String(named.getAttribute('placeholder')).replace(/\s+/g, '').replace(/(起始|结束|开始|止|起)$/, '');
            }
        }
        var ph = el.getAttribute ? String(el.getAttribute('placeholder') || '') : '';
        if (okLabel(ph)) {
            return ph.replace(/\s+/g, '').replace(/(起始|结束|开始|止|起)$/, '');
        }
        return String((el.getAttribute && el.getAttribute('data-search-key')) || el.id || el.name || '');
    }

    /**
     * 候选文案能否当字段名用
     *
     * layui 渲染下拉后会生成一个 `placeholder="请选择"` 的显示框，而 layadmin 段搜索控件没有字段名标签，
     * 于是条件条会显示成「请选择：开发管理系统」这类没有信息量的文案（2026-09-30 实测）。
     * 命中通用占位词时一律退回字段名（如 app_name）—— 宁可技术化，也不要"请选择"。
     */
    function okLabel(text) {
        var t = String(text == null ? '' : text).replace(/\s+/g, '');
        if (t === '') { return false; }
        return ['全部', '请选择', '请选择…', '请选择...', '选择', '至', '-', '—'].indexOf(t) === -1;
    }

    /** 向上找最近的匹配祖先（ES5 手写：不依赖 Element.closest） */
    function closest(el, sel) {
        var node = el;
        while (node && node.nodeType === 1) {
            if (matches(node, sel)) { return node; }
            node = node.parentNode;
        }
        return null;
    }

    /** 单选择器匹配（够用即可：本文件只用到类选择器） */
    function matches(el, sel) {
        if (!el || sel.charAt(0) !== '.' || !el.className) { return false; }
        return (' ' + String(el.className) + ' ').indexOf(' ' + sel.slice(1) + ' ') !== -1;
    }

    /** 按字段名分组（区间字段的起/止两框合成一条回显，避免"父ID 起 / 父ID 止"两条） */
    function groupFilters(list) {
        var groups = [], map = {};
        for (var i = 0; i < list.length; i++) {
            var label = list[i].label || list[i].key;
            var g = map[label];
            if (!g) {
                g = { label: label, items: [] };
                map[label] = g;
                groups.push(g);
            }
            g.items.push(list[i]);
        }
        return groups;
    }

    /** 条件回显文案：`字段名：值`（多值用 ` ~ ` 连接；过长截断，避免撑破一行） */
    function chipText(group) {
        var vals = [];
        for (var i = 0; i < group.items.length; i++) { vals.push(group.items[i].value); }
        var text = vals.join(RANGE_JOIN);
        if (text.length > 32) { text = text.slice(0, 32) + '…'; }
        return group.label + '：' + text;
    }

    /** 清除一组条件（下拉置回首项；清完由调用方触发重取） */
    function clearGroup(group) {
        for (var i = 0; i < group.items.length; i++) {
            var el = group.items[i].el;
            if (el.tagName === 'SELECT') { el.selectedIndex = 0; } else { el.value = ''; }
        }
    }

    // ================================================================
    // DOM 层
    // ================================================================

    /** 引擎引用（脚本可能先于图表脚本加载：每次都现取，未就绪时按钮点击为安全空转） */
    function chartApi() {
        return (root && root.gtsys && root.gtsys.chart) ? root.gtsys.chart : null;
    }

    /** 加/去类（优先 classList，退化 className 字符串） */
    function toggleClass(el, cls, on) {
        if (!el) { return; }
        if (el.classList && typeof el.classList.toggle === 'function') {
            el.classList.toggle(cls, !!on);
            return;
        }
        var has = (' ' + String(el.className) + ' ').indexOf(' ' + cls + ' ') !== -1;
        if (on && !has) { el.className = String(el.className) + ' ' + cls; }
        if (!on && has) { el.className = String(el.className).replace(new RegExp('\\s*' + cls), ''); }
    }

    /** 派发 resize：图表全屏/退出全屏后让引擎按新容器尺寸重算（引擎自己绑了 resize 监听） */
    function fireResize() {
        try {
            if (root && typeof root.dispatchEvent === 'function') {
                root.dispatchEvent(typeof root.Event === 'function' ? new root.Event('resize') : { type: 'resize' });
            }
        } catch (e) { /* 派发失败不影响布局切换本身 */ }
    }

    /** 提示 layui 重绘表单（清空下拉后让 layui 的显示同步；无 layui 时静默） */
    function refreshLayuiForm() {
        try {
            if (root && root.layui && root.layui.form && typeof root.layui.form.render === 'function') {
                root.layui.form.render();
            }
        } catch (e) { /* 忽略 */ }
    }

    /** 造一个按钮 */
    function makeButton(doc, text, primary) {
        var btn = doc.createElement('button');
        btn.type = 'button';
        btn.className = primary ? 'is-primary' : '';
        btn.textContent = text;
        return btn;
    }

    /** 造一个卡片操作链接（data-op 供幂等比对：按钮种类变了才重建） */
    function makeOp(doc, text, handler, op) {
        var a = doc.createElement('a');
        a.href = 'javascript:;';
        a.textContent = text;
        a.setAttribute('data-op', op);
        a.onclick = handler;
        return a;
    }

    /**
     * 卡片级操作（导出图片 / 导出 CSV / 全屏）
     *
     * 幂等要点：本层首次注入时图表**还没取数完**（`hasChart/hasData` 全是 false），
     * 事件与兜底定时器会再调一次 —— 若"已存在就跳过"，导出按钮永远补不上
     * （2026-09-30 实测踩到：卡片上只剩"全屏"）。故这里按**应有按钮集合**比对，
     * 不一致就整组重建；一致则不动（避免无谓闪动）。
     *
     * 索引映射：引擎在挂载时给每个 `.gtsys-chart` 容器写了 `data-chart-index`，
     * 故这里按属性取索引，不依赖"DOM 顺序 == 卡片顺序"这种脆假设。
     */
    function injectCardOps(doc) {
        var api = chartApi();
        if (!api || typeof api.getCards !== 'function') { return 0; }
        var cards = api.getCards();
        var cells = doc.querySelectorAll('.gtsys-chart-cell');
        var n = 0;
        for (var i = 0; i < cells.length; i++) {
            var cell = cells[i];
            var host = cell.querySelector ? cell.querySelector('.gtsys-chart') : null;
            var idx = host ? parseInt(host.getAttribute('data-chart-index'), 10) : NaN;
            if (isNaN(idx) || !cards[idx]) { continue; }
            var head = cell.querySelector('.ibox-title') || cell.querySelector('.layui-card-header');
            if (!head) { continue; }

            var want = [];
            if (cards[idx].hasChart) { want.push('png'); }
            if (cards[idx].hasData) { want.push('csv'); }
            want.push('full');

            var old = head.querySelector('.' + OPS_CLS);
            if (old) {
                var now = [];
                var links = old.querySelectorAll('a');
                for (var k = 0; k < links.length; k++) {
                    now.push(String(links[k].getAttribute('data-op') || ''));
                }
                if (now.join(',') === want.join(',')) { continue; }     // 已然一致
                old.parentNode.removeChild(old);
            }

            var ops = doc.createElement('div');
            ops.className = OPS_CLS;
            if (cards[idx].hasChart) {
                ops.appendChild(makeOp(doc, langText('ui_board_card_png', '导出图片'), (function (j) {
                    return function () { var a = chartApi(); if (a && a.exportPng) { a.exportPng(j); } return false; };
                })(idx), 'png'));
            }
            if (cards[idx].hasData) {
                ops.appendChild(makeOp(doc, langText('ui_board_card_csv', '导出 CSV'), (function (j) {
                    return function () { var a = chartApi(); if (a && a.exportCsv) { a.exportCsv(j); } return false; };
                })(idx), 'csv'));
            }
            ops.appendChild(makeOp(doc, langText('ui_board_card_full', '全屏'), (function (c) {
                return function () {
                    var on = !(c.classList ? c.classList.contains('is-fullscreen')
                        : (' ' + c.className + ' ').indexOf(' is-fullscreen ') !== -1);
                    toggleClass(c, 'is-fullscreen', on);
                    fireResize();
                    return false;
                };
            })(cell), 'full'));
            head.appendChild(ops);
            n++;
        }
        return n;
    }

    /** 工具条：标题 + 最后更新 + 自动刷新 + 刷新 + 导出 */
    function buildBar(doc, board, cardsCount) {
        var bar = doc.createElement('div');
        bar.className = BAR_CLS;

        var title = doc.createElement('div');
        title.className = BAR_CLS + '-title';
        var name = (doc.title || '').replace(/\s*[-|].*$/, '');
        title.appendChild(doc.createTextNode(name || langText('ui_board_title', '数据看板')));
        var sub = doc.createElement('small');
        sub.textContent = String(cardsCount) + langText('ui_board_cards', ' 张图表');
        title.appendChild(sub);
        bar.appendChild(title);

        // 最后更新：初值取容器属性/引擎记忆，之后由 gtsys:chart-updated 事件刷新
        var updated = doc.createElement('span');
        updated.className = 'gtsys-board-updated';
        var dot = doc.createElement('i');
        dot.className = 'dot';
        updated.appendChild(dot);
        var updatedText = doc.createElement('span');
        var known = board.getAttribute('data-chart-updated') || (chartApi() && chartApi().lastUpdated && chartApi().lastUpdated()) || '';
        updatedText.textContent = langText('ui_board_updated', '最后更新') + ' ' + (known || '—');
        updated.appendChild(updatedText);
        bar.appendChild(updated);

        // 自动刷新：默认选中骨架下发的 data-chart-refresh（不在预设档内时补一个选项，配置不被吞）
        var sel = doc.createElement('select');
        sel.className = 'gtsys-board-refresh';
        var choices = refreshChoices();
        var current = parseInt(board.getAttribute('data-chart-refresh'), 10) || 0;
        var seen = false;
        for (var i = 0; i < choices.length; i++) {
            if (choices[i].sec === current) { seen = true; }
        }
        if (!seen) { choices.push({ sec: current, text: langText('ui_board_refresh_n', '每 ') + current + langText('ui_board_refresh_s', ' 秒') }); }
        for (var j = 0; j < choices.length; j++) {
            var opt = doc.createElement('option');
            opt.value = String(choices[j].sec);
            opt.textContent = choices[j].text;
            if (choices[j].sec === current) { opt.selected = true; }
            sel.appendChild(opt);
        }
        sel.onchange = function () {
            var api = chartApi();
            if (api && api.setRefresh) { api.setRefresh(sel.value); }
        };
        bar.appendChild(sel);

        var doBtn = makeButton(doc, langText('ui_board_refresh', '刷新'), true);
        doBtn.onclick = function () {
            var api = chartApi();
            if (api && api.reloadAll) { api.reloadAll(); }
        };
        bar.appendChild(doBtn);

        var expBtn = makeButton(doc, langText('ui_board_export', '导出图片'), false);
        expBtn.onclick = function () {
            var api = chartApi();
            if (api && api.exportAllPng) { api.exportAllPng(); }
        };
        bar.appendChild(expBtn);

        bar.__gtsysUpdatedText = updatedText;   // 供事件回调更新（避免再查一次 DOM）
        bar.__gtsysExportBtn = expBtn;
        return bar;
    }

    /** 条件回显区（无生效条件时返回 null —— 不占位） */
    function buildChips(doc) {
        var groups = groupFilters(collectFilters(doc));
        if (!groups.length) { return null; }
        var wrap = doc.createElement('div');
        wrap.className = CHIPS_CLS;
        for (var i = 0; i < groups.length; i++) {
            (function (group) {
                var chip = doc.createElement('span');
                chip.className = 'gtsys-board-chip';
                var lab = doc.createElement('b');
                lab.textContent = chipText(group);
                chip.appendChild(lab);
                var x = doc.createElement('i');
                x.textContent = '×';
                x.title = langText('ui_board_chip_clear', '清除该条件');
                x.onclick = function () {
                    clearGroup(group);
                    refreshLayuiForm();
                    var api = chartApi();
                    if (api && api.reloadAll) { api.reloadAll(); }
                    renderChips(doc);
                };
                chip.appendChild(x);
                wrap.appendChild(chip);
            })(groups[i]);
        }
        return wrap;
    }

    /** 重建条件回显（工具条下方；无工具条时插在看板区之前） */
    function renderChips(doc) {
        var host = doc.querySelector(PAGE_SEL);
        var board = host ? host.querySelector(BOARD_SEL) : doc.querySelector(BOARD_SEL);
        if (!host || !board) { return; }
        var old = host.querySelector('.' + CHIPS_CLS);
        var next = buildChips(doc);
        if (old && old.parentNode) { old.parentNode.removeChild(old); }
        if (next) {
            if (board.parentNode === host) { host.insertBefore(next, board); } else { host.appendChild(next); }
        }
    }

    /**
     * 卡片级操作（导出图片 / 导出 CSV / 全屏）
     *
     * 索引映射：引擎在挂载时给每个 `.gtsys-chart` 容器写了 `data-chart-index`，
     * 故这里按属性取索引，不依赖"DOM 顺序 == 卡片顺序"这种脆假设。
     */
    /** ESC 退出全屏（全屏后不记住状态：刷新即恢复常规栅格） */
    function bindEsc(doc) {
        if (doc.__gtsysBoardBarEsc) { return; }
        doc.__gtsysBoardBarEsc = true;
        doc.addEventListener('keydown', function (e) {
            if (e.keyCode !== 27) { return; }
            var cells = doc.querySelectorAll('.gtsys-chart-cell.is-fullscreen');
            if (!cells.length) { return; }
            for (var i = 0; i < cells.length; i++) { toggleClass(cells[i], 'is-fullscreen', false); }
            fireResize();
        }, false);
    }

    /** 内容变化后补齐"迟早要出现"的 UI（卡片操作按钮依赖取数结果） */
    function syncDynamic(doc) {
        var bar = doc.querySelector('.' + BAR_CLS);
        var board = doc.querySelector(BOARD_SEL);
        var api = chartApi();
        if (bar && bar.__gtsysUpdatedText && api && api.lastUpdated) {
            var t = api.lastUpdated();
            if (t) { bar.__gtsysUpdatedText.textContent = langText('ui_board_updated', '最后更新') + ' ' + t; }
        }
        if (board) { renderChips(doc); }
        injectCardOps(doc);
    }

    /**
     * 接管看板页（幂等）
     *
     * @param {Document} doc
     * @return {boolean} 是否接管
     */
    function init(doc) {
        doc = doc || (root && root.document);
        if (!doc || typeof doc.querySelector !== 'function') { return false; }
        var host = doc.querySelector(PAGE_SEL);
        if (!host) { return false; }                        // 非看板页（含列表页图表区）零动作
        var board = host.querySelector(BOARD_SEL) || doc.querySelector(BOARD_SEL);
        if (!board) { return false; }
        if (host.getAttribute(BOUND_ATTR) === '1') { return false; }
        host.setAttribute(BOUND_ATTR, '1');

        var api = chartApi();
        var cardsCount = (api && api.getCards) ? api.getCards().length : (board.querySelectorAll('.gtsys-chart').length || 0);
        var bar = buildBar(doc, board, cardsCount);
        if (board.parentNode === host) { host.insertBefore(bar, board); } else { host.appendChild(bar); }
        renderChips(doc);
        injectCardOps(doc);
        bindEsc(doc);

        // 取数完成后：更新时间、补齐卡片按钮、重建条件回显
        doc.addEventListener('gtsys:chart-updated', function () { syncDynamic(doc); }, false);
        // 兜底：引擎可能在容器脚本之前尚未初始化（首次同步时拿不到卡片信息）
        var tries = 0;
        var t = setInterval(function () {
            tries++;
            syncDynamic(doc);
            if (tries >= 5 || (chartApi() && chartApi().getCards && chartApi().getCards().length)) { clearInterval(t); }
        }, 700);
        return true;
    }

    /** DOM 就绪回调（脚本在容器 head 加载，页面主体此时尚未解析） */
    function ready(doc, fn) {
        if (!doc) { return; }
        if (doc.readyState === 'loading' && typeof doc.addEventListener === 'function') {
            doc.addEventListener('DOMContentLoaded', function () { fn(); }, false);
        } else {
            fn();
        }
    }

    /** 自动接管 */
    function boot(doc) {
        try { return init(doc || (root && root.document)); } catch (e) { return false; }
    }

    var api = {
        PAGE_SEL: PAGE_SEL,
        BOARD_SEL: BOARD_SEL,
        BAR_CLS: BAR_CLS,
        CHIPS_CLS: CHIPS_CLS,
        OPS_CLS: OPS_CLS,
        BOUND_ATTR: BOUND_ATTR,
        REFRESH_CHOICES: REFRESH_CHOICES,
        langText: langText,
        refreshChoices: refreshChoices,
        collectFilters: collectFilters,
        labelOf: labelOf,
        groupFilters: groupFilters,
        chipText: chipText,
        clearGroup: clearGroup,
        injectCardOps: injectCardOps,
        init: init,
        boot: boot,
    };

    if (root && root.document) {
        ready(root.document, function () { boot(root.document); });
    }
    return api;
});
