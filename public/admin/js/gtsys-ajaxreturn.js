/**
 * gtsys 交互引擎 · 接口取值字段回填（虚拟字段类型 39 `ajaxreturn`，2026-09-16）
 *
 * 职责：把页面上「占位节点」的显示值补齐——
 *   ① 收集带 `data-gtar-field` 的占位节点（未取过 / 取值参数已变的才收）；
 *   ② 按字段分组，**一次请求取一页的值**（POST `{应用}/AjaxReturn/index`，参数 menu_id/field/pks/params）；
 *      为什么批量：PHP 会话文件锁会把同一会话的并发请求串行化，逐行请求 = N 次串行往返；
 *   ③ 成功按 `data.values[主键]` 回填文本（空值用 `data-gtar-empty`），失败静默保留占位并 console.warn。
 *
 * 三种场景（占位来源不同，本文件对三者统一"扫描 + 回填"）：
 *   · 列表 admin（Bootstrap Table）：列 formatter `gtsys.formatter.ajaxreturn` 直接产出占位 span；
 *   · 列表 layadmin（layui table）：**不能用 templet**（layui 会 HTML 转义输出，占位会变成字面量），
 *     由 injectLayui() 按 td[data-field] + layui 行数据注入占位 span；
 *   · 表单/详情：字段模板 ajaxreturn.php 产出占位 span；**表单场景（新增）无行主键** → 单次取数。
 *
 * 动态参数（config.params，典型：填表时按「币种」下拉取现时汇率）：
 *   占位节点带 `data-gtar-params='{"base":"currency"}'`（端点参数名 → 页面控件 name）；
 *   本文件读取这些控件的**当前值**随请求发出，并在每次扫描时比对签名——控件一变（或页面重绘）
 *   签名就变，于是自动重新取数（无需为每个控件单独挂钩子，只在 document 上收 change/input 触发扫描）。
 *
 * 引擎无关（不依赖 jQuery/layui 全局）：
 *   - 两套列表骨架的渲染时机不同（BT 的 post-body / layui 的 done），统一用
 *     **MutationObserver 观察节点出现**（去抖 120ms），因此**无需改 tui.js / initTable**；
 *   - 老浏览器无 fetch / MutationObserver 时退化为不取值（保留占位文案，不报错）。
 *
 * 页面配置（生成器注入：列表与 layadmin 骨架见 ViewGenerator::buildValueMaps 的 {$sqlMaps} 位，
 *   admin 表单/详情骨架见 ViewGenerator::buildAjaxReturnScript 的 {$ajaxReturnScript} 位）：
 *   window.GTSYS_AJAXRETURN = {
 *     menuId: 142,
 *     fields: { "rate_info": { "pk": "id", "empty": "—", "form": true, "params": {"base":"currency"} } }
 *   };
 *   未注入（页面没有该类型字段）→ 本文件空转，零开销。
 */
(function (root) {
    'use strict';

    var FETCHING = {};      // 正在请求的字段（同字段同参数并发只发一次）
    var DONE = {};          // 已取值：{身份键: 值}
    var FORM_MARK = '?form'; // 表单场景（无行主键）的身份标记
    var timer = null;

    /** 代理接口地址：admin 用 Feng.ctxPath（已含应用目录）；layadmin 用 APP_BASE（= CTX + 应用目录） */
    function endpoint() {
        if (root.Feng && typeof root.Feng.ctxPath === 'string' && root.Feng.ctxPath) {
            return root.Feng.ctxPath + '/AjaxReturn/index';
        }
        var base = root.APP_BASE || root.CTX || '';
        return base + '/AjaxReturn/index';
    }

    /** 页面配置里的字段声明（未登记 → 不请求，避免误打接口） */
    function fieldCfg(field) {
        var cfg = root.GTSYS_AJAXRETURN || {};
        var fs = cfg.fields || {};
        return fs[field] || null;
    }

    function attr(el, name) {
        return el && el.getAttribute ? (el.getAttribute(name) || '') : '';
    }

    function escapeAttr(s) {
        return String(s === null || s === undefined ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    function cssVal(v) {
        return String(v === null || v === undefined ? '' : v).replace(/["\\]/g, '\\$&');
    }

    /** 读页面控件的当前值（优先 name，其次 id） */
    function controlValue(name) {
        var doc = root.document;
        if (!doc || !name) { return ''; }
        var el = doc.querySelector('[name="' + cssVal(name) + '"]') || doc.getElementById(name);
        if (!el) { return ''; }
        if (el.type === 'checkbox' || el.type === 'radio') {
            return el.checked ? (el.value || '1') : '';
        }
        return el.value === undefined || el.value === null ? '' : String(el.value);
    }

    /**
     * 列表行：按占位节点上的行主键，从 Bootstrap Table 取回**本行数据对象**（修复 D16 用）
     *
     * 为什么不在 formatter 里直接绑：formatter 只能返回 HTML 字符串，拿不到节点引用；
     * 也不把行对象序列化进 DOM（体积 + 转义双重风险）。这里在扫描期按需查一次并缓存在节点上
     * （`__gtarRow`），同一节点后续重复扫描零开销。
     *
     * 取值链：`data-gtar-id`（行主键）→ `$table.bootstrapTable('getData')` → 按 `formatPk`
     * 指定的主键列（缺省 id）匹配。取不到就返回 null（调用方回落到 controlValue 语义）。
     */
    function rowOf(el) {
        if (!el || !root.jQuery) { return null; }
        var $t = root.jQuery(el).closest('table[data-toggle="table"], .bootstrap-table table').first();
        if (!$t.length || typeof $t.bootstrapTable !== 'function') { return null; }
        var pkAttr = attr(el, 'data-gtar-id');
        if (pkAttr === '') { return null; }
        var cfg = fieldCfg(attr(el, 'data-gtar-field')) || {};
        var pkCol = cfg.pk || 'id';
        var rows = null;
        try { rows = $t.bootstrapTable('getData'); } catch (e) { return null; }
        if (!rows || !rows.length) { return null; }
        for (var i = 0; i < rows.length; i++) {
            if (String(rows[i][pkCol]) === String(pkAttr)) { el.__gtarRow = rows[i]; return rows[i]; }
        }
        return null;
    }

    /**
     * 计算某个占位节点的请求参数（来自 data-gtar-params 的映射）
     * 空值不发出（避免 `base=` 这种空参把远端接口打歪）；返回对象按 key 排序保证签名稳定
     *
     * **两种取值语义（2026-10-10 修复 D16）**：
     *   · 默认（表单/详情场景）：`{"接口参数名":"页面控件name"}` —— 值取自**页面上的控件**
     *     （由 controlValue 按 name/id 查控件）；
     *   · **行内（列表场景）**：列表页**没有**这些控件（每行的值在行数据里），
     *     故值改从**本行数据**取：`row[映射值]`。
     *     判定依据：节点上挂了 `__gtarRow`（由 formatter 在渲染时绑定的行对象）。
     *
     * 修 D16 前的症状：列表侧虽然在列上配了 params，但 `pending()` 走 controlValue
     * 在**列表页找不到控件** ⇒ 恒返空 ⇒ 签名恒为 '' ⇒ `fetchGroup` 不追加 `params`
     * ⇒ 服务端拿到空参数 ⇒ 整列恒显示占位文案。
     */
    function paramsOf(el) {
        var raw = attr(el, 'data-gtar-params');
        if (!raw) { return {}; }
        var map = null;
        try { map = JSON.parse(raw); } catch (e) { return {}; }
        if (!map || typeof map !== 'object') { return {}; }
        var row = el && el.__gtarRow ? el.__gtarRow : null;
        if (!row && attr(el, 'data-gtar-row') === '1') {
            // 列表行：经 bt 公开 API 按行主键取回行数据（不在 DOM 里序列化行对象）
            row = rowOf(el);
        }
        var keys = Object.keys(map).sort();
        var out = {};
        keys.forEach(function (pKey) {
            var src = map[pKey];
            var v;
            if (row) {
                // 列表场景：按**行内列值**取（如 {"keyword":"f_text"} → 取本行 f_text 的值）
                v = row[src];
                v = (v === undefined || v === null) ? '' : String(v);
            } else {
                // 表单/详情场景：按**页面控件**取（既有语义，勿改）
                v = controlValue(src);
            }
            if (v !== '') { out[pKey] = v; }
        });
        return out;
    }

    /** 参数签名（判断"控件变了 → 需重新取数"） */
    function sigOf(params) {
        var keys = Object.keys(params || {}).sort();
        if (!keys.length) { return ''; }
        return keys.map(function (k) { return k + '=' + params[k]; }).join('&');
    }

    /** 身份键：field|主键|参数签名（表单场景主键为 ?form） */
    function keyOf(field, pk, sig) {
        return field + '|' + (pk === '' ? FORM_MARK : pk) + '|' + sig;
    }

    /** 收集待取值节点，按「字段 + 参数签名」分组 */
    function pending() {
        var out = {};
        var nodes = root.document ? root.document.querySelectorAll('.gtsys-ajaxreturn[data-gtar-field]') : [];
        for (var i = 0; i < nodes.length; i++) {
            var el = nodes[i];
            var field = attr(el, 'data-gtar-field');
            if (field === '' || !fieldCfg(field)) { continue; }
            var params = paramsOf(el);
            var sig = sigOf(params);
            // 表单场景（新增）：模板输出的主键为空串 → 单次取数
            var pk = attr(el, 'data-gtar-id');
            var key = keyOf(field, pk, sig);
            // 已取过但参数变了（控件被改）→ 清标记重取；参数没变则直接命中缓存
            if (el.getAttribute('data-gtar-done') === '1') {
                if (attr(el, 'data-gtar-sig') === sig) { continue; }
                el.removeAttribute('data-gtar-done');
            }
            if (DONE[key] !== undefined) {
                fillOne(el, DONE[key], sig);
                continue;
            }
            var groupKey = field + '|' + sig;
            if (!out[groupKey]) { out[groupKey] = { field: field, sig: sig, params: params, pks: [], form: false }; }
            if (pk !== '') {
                if (out[groupKey].pks.indexOf(pk) < 0) { out[groupKey].pks.push(pk); }
            } else {
                out[groupKey].form = true;   // 该组存在"无主键"节点 → 单次取数
            }
        }
        return out;
    }

    /**
     * layadmin 侧：**把占位节点注入单元格**（该引擎的列不走 formatter，也不便用 templet——
     * layui 的 templet 输出默认 HTML 转义，`<th escape="false">` 经 tui.js 读出是字符串 "false"
     * 而 layui 只认布尔 false，实测占位会变成 `&lt;span …` 字面量）。
     * 这里按 `td[data-field]` 定位 + 从 layui 行数据取主键，再复用同一套批量取值逻辑。
     */
    function injectLayui() {
        var cfg = root.GTSYS_AJAXRETURN || {};
        var lay = root.layui;
        var doc = root.document;
        if (!cfg.fields || !doc || !lay || !lay.table) { return; }
        var views = doc.querySelectorAll('.layui-table-view[lay-table-id]');
        for (var v = 0; v < views.length; v++) {
            var tableId = views[v].getAttribute('lay-table-id') || '';
            var rows = (typeof lay.table.getData === 'function') ? (lay.table.getData(tableId) || []) : [];
            Object.keys(cfg.fields).forEach(function (field) {
                var one = cfg.fields[field] || {};
                if (!one.list) { return; }   // 只在列表里出现的字段才注入
                var tds = views[v].querySelectorAll('td[data-field="' + cssVal(field) + '"]');
                for (var i = 0; i < tds.length; i++) {
                    var td = tds[i];
                    if (td.getAttribute('data-gtar-injected') === '1') { continue; }
                    var tr = td.closest ? td.closest('tr[data-index]') : null;
                    var idx = tr ? parseInt(tr.getAttribute('data-index'), 10) : -1;
                    var row = (idx >= 0 && rows[idx]) ? rows[idx] : null;
                    var pk = row ? row[one.pk || 'id'] : '';
                    if (pk === undefined || pk === null || pk === '') { continue; }
                    var empty = one.empty || '—';
                    var spanHtml = '<span class="gtsys-ajaxreturn" data-gtar-field="' + escapeAttr(field) + '"'
                        + ' data-gtar-id="' + escapeAttr(pk) + '"'
                        + ' data-gtar-empty="' + escapeAttr(empty) + '">' + escapeAttr(empty) + '</span>';
                    // 注入位置（2026-09-30 修）：layui 的每个单元格都有一层
                    // `<div class="layui-table-cell laytable-cell-N-M">`，它**同时是该列的宽度约束载体**
                    // （`.laytable-cell-*` 规则里带 width，由 layui 渲染时动态生成）。
                    // 早先直接写 `td.innerHTML` 会把这层一并抹掉 → 该 td 在 `table-layout: auto`
                    // 下失去宽度依据、塌陷成内容宽度：实测「接口取值(f_api)」列 120px → **37px**，
                    // 横向滚到最右时被右固定列（操作列）压住，用户报「接口取值仍被挡」。
                    // 故：有该层时只填它内部（保留列宽约束），没有时才退回整格写入。
                    var cell = td.firstElementChild;
                    if (cell && (' ' + cell.className + ' ').indexOf(' layui-table-cell ') >= 0) {
                        cell.innerHTML = spanHtml;
                    } else {
                        td.innerHTML = spanHtml;
                    }
                    td.setAttribute('data-gtar-injected', '1');
                }
            });
        }
    }

    function fillOne(el, value, sig) {
        var cfg = fieldCfg(attr(el, 'data-gtar-field')) || {};
        var empty = attr(el, 'data-gtar-empty') || cfg.empty || '—';
        el.textContent = (value === undefined || value === null || value === '') ? empty : String(value);
        el.setAttribute('data-gtar-sig', sig === undefined ? '' : sig);
        el.setAttribute('data-gtar-done', '1');
    }

    /**
     * 标记"该行取数失败"（P1-H8 第①步，2026-10-05）
     *
     * 背景：批量取值时第 2..N 行失败会被后端吞成空值、前端只 `console.warn` ——
     * 用户看到的是与"对方确实没数据"一模一样的空白，无从分辨。
     *
     * 刻意**不写** `data-gtar-done`：与"失败保留占位、下轮扫描可重试"的既有语义一致；
     * 但红字 + `title`（悬停看原因）让失败**当场可见**。
     */
    function markFailed(el, reason) {
        el.setAttribute('data-gtar-failed', '1');
        el.setAttribute('title', '接口取值失败：' + (reason || '未知原因'));
        el.style.color = '#c00';
    }

    /** 拉取一组（字段 + 参数签名）的值；pks 为空 = 表单场景单次取数 */
    function fetchGroup(group) {
        var field = group.field;
        var flightKey = field + '|' + group.sig;
        if (FETCHING[flightKey]) { return; }
        FETCHING[flightKey] = 1;
        var cfg = root.GTSYS_AJAXRETURN || {};
        var body = 'menu_id=' + encodeURIComponent(cfg.menuId || 0)
            + '&field=' + encodeURIComponent(field)
            + '&pks=' + encodeURIComponent(group.pks.join(','));
        if (group.sig !== '') {
            body += '&params=' + encodeURIComponent(JSON.stringify(group.params));
        }

        // CSRF（2026-10-31）：原生 fetch 不走 jQuery 的 $.ajaxSetup，必须显式带头，
        // 否则 `my.csrf_enable` 开启后这里一律 403、字段值取不回来。
        var csrfMeta = root.document && root.document.querySelector('meta[name="csrf-token"]');
        var csrfHeaders = { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' };
        if (csrfMeta && csrfMeta.content) { csrfHeaders['X-CSRF-Token'] = csrfMeta.content; }

        var req = root.fetch ? root.fetch(endpoint(), {
            method: 'POST',
            credentials: 'same-origin',
            headers: csrfHeaders,
            body: body
        }) : null;

        if (!req) { delete FETCHING[flightKey]; return; }   // 老浏览器：不取值，保留占位
        req.then(function (r) { return r.json(); }).then(function (res) {
            delete FETCHING[flightKey];
            var data = (res && res.data) || {};
            if (!res || res.status !== '00') {
                if (root.console && console.warn) {
                    console.warn('[gtsys] 接口取值失败：' + field + ' → ' + ((res && res.msg) || '未知原因'));
                }
                // 失败保留占位（不写 data-gtar-done，下次扫描可重试）
                return;
            }
            var values = data.values || {};
            Object.keys(values).forEach(function (pk) {
                DONE[keyOf(field, pk, group.sig)] = values[pk];
            });

            // P1-H8 第①步（2026-10-05）：失败行**可见** —— 后端在 data.failed 里给出
            // 「pk => 原因」，这里把对应单元格标红并挂 title；有失败时另给一次轻提示。
            var failed  = data.failed || {};
            var failPks = Object.keys(failed);
            if (failPks.length) {
                failPks.forEach(function (pk) {
                    var hit = root.document.querySelectorAll(
                        '.gtsys-ajaxreturn[data-gtar-field="' + cssVal(field) + '"][data-gtar-id="' + cssVal(pk) + '"]'
                    );
                    for (var i = 0; i < hit.length; i++) { markFailed(hit[i], failed[pk]); }
                });
                if (root.console && console.warn) {
                    console.warn('[gtsys] 接口取值：' + failPks.length + ' 行失败（已标红，悬停看原因）');
                }
                if (root.layer && root.layer.msg) {
                    root.layer.msg('接口取值失败 ' + failPks.length + ' 行（已标红，悬停看原因）', { time: 3000 });
                }
            }
            // 回填：本轮同字段同签名、且尚未取值的节点
            var nodes = root.document.querySelectorAll('.gtsys-ajaxreturn[data-gtar-field="' + cssVal(field) + '"]');
            for (var i = 0; i < nodes.length; i++) {
                var el = nodes[i];
                if (el.getAttribute('data-gtar-done') === '1') { continue; }
                if (sigOf(paramsOf(el)) !== group.sig) { continue; }
                var pk = attr(el, 'data-gtar-id');
                var hitKey = keyOf(field, pk, group.sig);
                if (DONE[hitKey] !== undefined) { fillOne(el, DONE[hitKey], group.sig); }
            }
        }).catch(function (e) {
            delete FETCHING[flightKey];
            if (root.console && console.warn) { console.warn('[gtsys] 接口取值请求异常：' + field, e); }
        }).then(function () {
            // 收尾再扫一遍：请求在途期间若表格翻页/表单重绘，新占位会被 FETCHING 挡掉，
            // 而此后若没有新的 DOM 变更就再也不会重试 → 这里补一次（幂等，去抖 120ms）
            schedule();
        });
    }

    /** 主流程：注入 layui 占位（若有）→ 扫描 → 分组批量取数 */
    function fill() {
        if (!root.GTSYS_AJAXRETURN || !root.document) { return; }
        try { injectLayui(); } catch (e) { /* layadmin 未就绪时忽略，下一轮观察器会再来 */ }
        var groups = pending();
        Object.keys(groups).forEach(function (k) { fetchGroup(groups[k]); });
    }

    function schedule() {
        if (timer) { return; }
        if (!root.setTimeout) { fill(); return; }
        timer = root.setTimeout(function () {
            timer = null;
            try { fill(); } catch (e) { /* 取值失败不影响页面 */ }
        }, 120);
    }

    /** 初始化（幂等）：观察节点出现 + 参数控件变化 + DOM ready 各跑一次 */
    function init() {
        var doc = root.document;
        if (!doc || doc.__gtsysAjaxReturnBound) { return; }
        doc.__gtsysAjaxReturnBound = true;
        if (root.MutationObserver) {
            var ob = new root.MutationObserver(schedule);
            var target = doc.body || doc.documentElement;
            if (target) { ob.observe(target, { childList: true, subtree: true }); }
        }
        // 参数控件变化 → 重新扫描（签名比对会判定"该字段需重取"；捕获阶段收，避免被组件 stopPropagation）
        doc.addEventListener('change', schedule, true);
        doc.addEventListener('input', schedule, true);
        if (doc.readyState === 'loading') {
            doc.addEventListener('DOMContentLoaded', schedule, false);
        } else {
            schedule();
        }
    }

    root.gtsysAjaxReturn = { fill: fill, init: init, _done: DONE };

    if (root.document) { init(); }
})(typeof window !== 'undefined' ? window : this);
