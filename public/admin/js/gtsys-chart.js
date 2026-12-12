/**
 * gtsys 图表渲染引擎（2026-09-20 图表看板第一批；2026-09-21 支持多场景挂载）
 *
 * 职责：读页面上的图表容器（`.gtsys-chart` + `data-chart-*` 属性），逐容器向本菜单的
 * **type26 chart_data 动作**取数，按返回契约渲染图表。
 *
 * 两种初始化入口（同一套挂载/取数/渲染逻辑）：
 *   · `gtsys.chart.init({cards:[…],refresh,menuId})` —— **board 骨架**用（服务端把每张卡的契约落成 JSON）；
 *   · `gtsys.chart.initFromDom({refresh})` —— **其它骨架**（列表页/详情页/表单页）用：
 *     直接扫 DOM 里的 `.gtsys-chart[data-chart-url]` 自建卡片，故字段模板只要出容器即可。
 *   两路都必须能用：容器契约只有一份（`data-chart-url/type/title/link`），页面形态却很多。
 *
 * 为什么独立成一个文件而不是塞进骨架：页面上"取数 + 渲染"的行为必须只有一份实现
 * （admin/layadmin 两段共用；与 gtsys-table/gtsys-form 同族）。骨架/字段模板只出**容器标记**。
 *
 * 数据契约（服务端 `extend/base/ChartData.php` 产出，唯一认这种）：
 *   {code:0, data:{chart:{type,unit,stack,empty_text,category_name}, categories:[], series:[{name,type,data:[]}], total}}
 *   {code:1, msg:'…'}   → 卡片内红字显示 msg（**不静默留白**：列配错/数据范围档位不支持都要看得见）
 *
 * 图表库：**ECharts 2.2.7**（`public/admin/js/echarts-all.js`，仓内离线可用版本）。
 * 2.x 的 option 方言与 3.x+ 有差异（无 `radius:[内,外]`、legend 用 x/y/orient，且 **data 项级
 * `itemStyle` 会抛内部异常**），故 option 构造集中在本文件的 buildOption()，升级 echarts 时只改这一处。
 * `card`（大数字）与 `table`（明细表）两种形态**不用图表库**，纯 DOM 渲染。
 *
 * 卡片三态（2026-09-30 升级）：loading = 骨架屏、empty = 空态引导、error = 错误 + 「重试」按钮
 * （此前只有灰字「加载中…」与红字错误，取数失败后页面无从恢复）。
 *
 * 看板页工具条（2026-09-30）：本引擎只暴露能力（`setRefresh/refreshCard/exportPng/exportAllPng/
 * getCards/getData` + 取数完成事件 `gtsys:chart-updated`），UI 由运行时层
 * `public/admin/js/gtsys-board-bar.js` 注入 —— 该层只认看板页标记 `[data-gtsys-board]`，
 * 列表页顶部的图表区不会被注入工具条。
 *
 * 依赖：**无**（vanilla XHR + DOM）。搜索筛选复用 `gtsys.collectParams()`（admin 引擎已有），
 * 拿不到时退化为自己扫 `[data-search-field]`，保证 layadmin 段也能用。
 *
 * @author guangtui
 */
(function (window, document) {
    'use strict';

    var gtsys = window.gtsys = window.gtsys || {};

    /** 已初始化卡片：index → {card, chart(实例|null), data(最近一次契约 data)} */
    var mounted = [];
    /** 自动刷新定时器 */
    var timer = null;
    /** 页面配置（init 传入） */
    var page = { refresh: 0, menuId: 0 };
    /** 最近一次"全部卡片取数完成"的时刻（HH:mm:ss；供工具条显示"最后更新"） */
    var lastUpdated = '';

    // ============================================================
    // 工具
    // ============================================================

    /** 查询字符串序列化（只序列化标量） */
    function encodeParams(params) {
        var parts = [];
        for (var k in params) {
            if (!Object.prototype.hasOwnProperty.call(params, k)) continue;
            var v = params[k];
            if (v === null || v === undefined || v === '' || typeof v === 'object') continue;
            parts.push(encodeURIComponent(k) + '=' + encodeURIComponent(v));
        }
        return parts.join('&');
    }

    /**
     * 搜索栏参数（图表取数的筛选来源）
     *
     * 采集顺序（三档，谁先拿到非空结果就用谁）：
     *   1. `gtsys.collectParams()`（admin 引擎的列表页口径，两段一致时优先）；
     *   2. 表单里带 `data-search-field` 的控件（admin 段搜索栏模板会打这个标记）；
     *   3. **表单内具名控件**（layadmin 段搜索栏不打 `data-search-field`，只写 name/id ——
     *      2026-09-30 实测：看板页在 layadmin 段"填了筛选却没生效"，根因就是这里扫不到字段）。
     *      第 3 档排除按钮类与文件框，保留 hidden（日期区间的 `_start/_end` 就是隐藏域）。
     */
    function collectSearchParams() {
        if (gtsys.collectParams) {
            try {
                var shared = gtsys.collectParams() || {};
                for (var k in shared) {
                    if (Object.prototype.hasOwnProperty.call(shared, k)) { return shared; }  // 非空才采信
                }
            } catch (e) { /* 回落自行扫描 */ }
        }
        var out = {};
        var nodes = scanFieldNodes();
        for (var i = 0; i < nodes.length; i++) {
            var el = nodes[i];
            var key = el.getAttribute('data-search-key') || el.id || el.name;
            var val = el.value;
            if (el.type === 'checkbox' || el.type === 'radio') {
                if (!el.checked) { continue; }
            }
            if (key && val !== '' && val !== null && val !== undefined && typeof val !== 'object') out[key] = val;
        }
        return out;
    }

    /**
     * 搜索栏字段节点（第 2/3 档口径的唯一实现，运行时层也按同一份口径回显筛选条件）
     *
     * @returns {Array<Element>}
     */
    function scanFieldNodes() {
        var form = document.getElementById('searchForm');
        var marked = document.querySelectorAll('[data-search-field]');
        if (marked.length || !form) { return marked; }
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

    /** HTML 转义（三态文案可能来自服务端 msg，必须转义后再进 DOM） */
    function esc(text) {
        return String(text == null ? '' : text).replace(/[&<>"]/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c];
        });
    }

    /**
     * 卡片三态渲染（2026-09-30 升级；原实现是 showMessage()：只能出一行灰字或红字）
     *
     * 三种状态共用一层 `.gtsys-chart-state`（样式在 public/admin/css/gtsys-chart.css）：
     *   · loading —— 骨架屏（4 条流光占位条 + 「加载中…」），比纯文字更明确"这里将出现图表"；
     *   · empty   —— 空态：符号 + 服务端 `empty_text`（默认"暂无数据"）；
     *   · error   —— 错误：符号 + 服务端 msg + 「重试」按钮（只重取这一张卡，不必整页刷新）。
     *
     * 符号用 Unicode 字符而非 FontAwesome：两段容器对图标字体的可用性并不一致，
     * 三态是"取数失败也要看得见"的兜底 UI，不该再依赖一个可能没加载的字体。
     *
     * @param {HTMLElement} el   卡片容器
     * @param {string}      kind loading | empty | error
     * @param {string}      text 文案（error 为服务端 msg）
     * @param {Object}      [card] 挂载卡片；error 态的重试按钮需要它回调 fetchCard()
     */
    function showState(el, kind, text, card) {
        if (!el) return;
        if (kind === 'loading') {
            el.innerHTML = '<div class="gtsys-chart-state is-loading">'
                + '<div class="gtsys-skeleton"><i></i><i></i><i></i><i></i></div>'
                + '<div class="gtsys-chart-state-text">加载中…</div></div>';
            return;
        }
        var isError = (kind === 'error');
        var html = '<div class="gtsys-chart-state ' + (isError ? 'is-error' : 'is-empty') + '">'
            + '<div class="gtsys-chart-state-mark">' + (isError ? '⚠' : '∅') + '</div>'
            + '<div class="gtsys-chart-state-text">' + esc(text) + '</div>';
        if (isError && card) {
            html += '<button type="button" class="gtsys-chart-retry">重试</button>';
        }
        el.innerHTML = html + '</div>';
        if (isError && card) {
            var btn = el.querySelector('.gtsys-chart-retry');
            if (btn) {
                btn.onclick = function () { fetchCard(card); };
            }
        }
    }

    /** 数值格式化：千分位 + 保留必要小数 */
    function fmtNumber(v) {
        var n = parseFloat(v);
        if (!isFinite(n)) return String(v == null ? '' : v);
        var s = (Math.round(n * 100) / 100).toString();
        var seg = s.split('.');
        seg[0] = seg[0].replace(/\B(?=(\d{3})+(?!\d))/g, ',');
        return seg.join('.');
    }

    /** 取数值数组（series[i].data） */
    function seriesData(series) {
        var out = [];
        if (!series || !series.length) return out;
        var d = series[0].data || [];
        for (var i = 0; i < d.length; i++) out.push(parseFloat(d[i]) || 0);
        return out;
    }

    // ============================================================
    // option 构造（ECharts 2.2.7 方言，只此一处）
    // ============================================================

    /**
     * 从契约 data 段取"名称×值"条目（形状族 B）
     *
     * 形状族 B（pie/gauge）由服务端出 `items:[{name,value}]`；但为兼容早期产物/手写接口，
     * 这里保留"从 A 族 categories+series[0] 就地配对"的回落 —— 两条路都通向同一套渲染。
     *
     * @returns {Array<{name:string,value:number}>}
     */
    function shapeBItems(data) {
        if (Array.isArray(data.items) && data.items.length) {
            return data.items.map(function (it) {
                return { name: String(it.name == null ? '' : it.name), value: parseFloat(it.value) || 0 };
            });
        }
        var cats = data.categories || [];
        var first = (data.series || [])[0] || { data: [] };
        var out = [];
        for (var i = 0; i < cats.length; i++) {
            out.push({ name: String(cats[i]), value: parseFloat(first.data[i]) || 0 });
        }
        return out;
    }

    /**
     * 按形态构造 option
     *
     * 形态决定**细节**，形状族决定**数据从哪取**：
     *   · A 族（bar/line/table/card）→ `categories` + `series[]`；
     *   · B 族（pie/gauge）→ `items[]`（缺省回落 A 族首条指标配对，见 shapeBItems）。
     *
     * @param {string} type  形态（bar/line/pie/gauge；card/table 不走这里）
     * @param {Object} data  服务端契约的 data 段（含 shape 标识）
     * @param {Object} meta  卡片元信息（title 等）
     */
    function buildOption(type, data, meta) {
        var cats = data.categories || [];
        var list = data.series || [];
        var unit = (data.chart && data.chart.unit) ? data.chart.unit : '';

        if (type === 'pie') {
            var pieData = shapeBItems(data);
            return {
                tooltip: { trigger: 'item', formatter: '{b}: {c}' + unit + ' ({d}%)' },
                legend: { orient: 'horizontal', y: 'bottom', data: pieData.map(function (x) { return x.name; }) },
                series: [{ type: 'pie', radius: '58%', center: ['50%', '45%'], data: pieData }]
            };
        }

        if (type === 'gauge') {
            var gItems = shapeBItems(data);
            var g = gItems.length ? gItems[0] : { name: '', value: 0 };
            var v = parseFloat(g.value) || 0;
            var max = Math.max(100, Math.ceil(v * 1.2));
            return {
                tooltip: { formatter: '{b}: {c}' + unit },
                series: [{
                    type: 'gauge',
                    min: 0,
                    max: max,
                    data: [{ value: v, name: g.name || (data.chart && data.chart.value_name) || meta.title || '' }]
                }]
            };
        }

        // bar / line（可混合：每条 series 自带 type）
        // 堆叠由**动作侧**声明（config.chart.stack=true → 契约里的 chart.stack）：
        // ECharts 按同名 stack 分组堆叠，故所有序列共用一个组名即可；
        // 未声明时不写 stack 键（写 null 在老版本里语义不一，宁可不加）。
        var stacked = !!(data.chart && data.chart.stack);
        var names = [], series = [];
        for (var j = 0; j < list.length; j++) {
            names.push(String(list[j].name));
            var one = {
                name: String(list[j].name),
                type: (list[j].type === 'line' || list[j].type === 'bar') ? list[j].type : 'bar',
                data: (list[j].data || []).map(function (x) { return parseFloat(x) || 0; })
            };
            if (stacked) {
                one.stack = 'gtsys-chart-stack';
            }
            series.push(one);
        }
        return {
            tooltip: { trigger: 'axis' },
            legend: { y: 'top', data: names },
            grid: { x: 60, y: 35, x2: 25, y2: 45 },
            xAxis: [{ type: 'category', data: cats.map(String), axisLabel: { rotate: cats.length > 6 ? 30 : 0 } }],
            yAxis: [{ type: 'value', name: unit }],
            series: series
        };
    }

    // ============================================================
    // 渲染
    // ============================================================

    /**
     * 渲染大数字卡（card 形态，不依赖图表库）
     *
     * 数据来源兼容两族：A 族取 `series[0].data[0]`；B 族（服务端出 items）取 `items[0]`。
     */
    function renderBigNumber(el, data) {
        var list = data.series || [];
        var v, label;
        if (Array.isArray(data.items) && data.items.length) {
            v = parseFloat(data.items[0].value) || 0;
            label = String(data.items[0].name == null ? '' : data.items[0].name);
        } else {
            var vals = seriesData(list);
            v = vals.length ? vals[0] : 0;
            label = (list[0] && list[0].name) ? list[0].name : '';
        }
        var unit = (data.chart && data.chart.unit) ? data.chart.unit : '';
        el.innerHTML = '<div style="height:100%;display:flex;flex-direction:column;align-items:center;'
            + 'justify-content:center;"><div style="font-size:34px;font-weight:600;color:#1c84c6;">'
            + fmtNumber(v) + '<span style="font-size:14px;margin-left:4px;color:#999;">' + unit + '</span></div>'
            + '<div style="margin-top:6px;color:#999;font-size:13px;">' + label + '</div></div>';
    }

    /** 渲染明细表（table） */
    function renderTable(el, data) {
        var cats = data.categories || [];
        var list = data.series || [];
        // 形状族 B 的载荷也能出表（两列："名称 / 值"）——把 items 就地摊成 A 族形状，渲染逻辑不重复
        if (!cats.length && Array.isArray(data.items) && data.items.length) {
            cats = data.items.map(function (it) { return it.name; });
            list = [{
                name: (data.chart && data.chart.value_name) ? data.chart.value_name : '值',
                data: data.items.map(function (it) { return it.value; })
            }];
        }
        var html = '<div style="height:100%;overflow:auto;"><table class="table table-condensed" '
            + 'style="margin:0;font-size:13px;"><thead><tr><th>'
            + String((data.chart && data.chart.category_name) || '维度') + '</th>';
        for (var i = 0; i < list.length; i++) {
            html += '<th style="text-align:right;">' + String(list[i].name) + '</th>';
        }
        html += '</tr></thead><tbody>';
        for (var r = 0; r < cats.length; r++) {
            html += '<tr><td>' + String(cats[r] == null ? '' : cats[r]) + '</td>';
            for (var c = 0; c < list.length; c++) {
                html += '<td style="text-align:right;">' + fmtNumber((list[c].data || [])[r]) + '</td>';
            }
            html += '</tr>';
        }
        if (!cats.length) {
            html += '<tr><td colspan="' + (list.length + 1) + '" style="text-align:center;color:#999;">'
                + String((data.chart && data.chart.empty_text) || '暂无数据') + '</td></tr>';
        }
        el.innerHTML = html + '</tbody></table></div>';
    }

    /**
     * 渲染单张卡片
     *
     * @param {Object} card  已挂载卡片（含 dom / meta）
     * @param {Object} resp  服务端响应（{code,data} / {code:1,msg}）
     */
    function renderCard(card, resp) {
        var el = card.dom;
        if (!resp || typeof resp !== 'object') {
            showState(el, 'error', '响应格式异常（非 JSON）', card);
            return;
        }
        if (String(resp.code) !== '0') {
            showState(el, 'error', resp.msg || '取数失败', card);
            return;
        }
        var data = resp.data || {};
        var total = parseInt(data.total, 10) || 0;
        var emptyText = (data.chart && data.chart.empty_text) ? data.chart.empty_text : '暂无数据';
        // 缓存最近一次契约数据：导出（PNG/CSV）、工具条与排障都靠它，避免二次取数。
        // **空结果也要更新**（2026-09-30 修）：过滤后没数据是"真实结果"，若沿用上一份缓存，
        // `getData()` 会读回筛选前的旧值（表现为"筛了没反应"，实际页面已是空态）。
        card.data = data;
        if (!total) {
            showState(el, 'empty', emptyText);
            return;
        }
        var type = card.meta.type || (data.chart && data.chart.type) || 'bar';

        if (type === 'card') { renderBigNumber(el, data); return; }
        if (type === 'table') { renderTable(el, data); return; }

        var lib = window.echarts;
        if (!lib) {
            showState(el, 'error', '图表库未加载（public/admin/js/echarts-all.js）', card);
            return;
        }
        if (card.chart) { card.chart.dispose(); card.chart = null; }
        el.innerHTML = '';
        card.chart = lib.init(el);
        card.chart.setOption(buildOption(type, data, card.meta));
    }

    // ============================================================
    // 取数
    // ============================================================

    /**
     * 向卡片的数据动作取数（POST 搜索参数）
     *
     * 关键：把**字段定的形态**以 `chart_type` 一起传给动作接口 —— 这是「字段定形态、动作定数据」
     * 的落点：动作据此选形状族出 payload（同一次取数，pie 出 items、bar/table 出 categories+series）。
     */
    function fetchCard(card, done) {
        var params = collectSearchParams();
        if (card.meta.type) {
            params.chart_type = card.meta.type;
        }
        var body = encodeParams(params);
        var xhr = new XMLHttpRequest();
        xhr.open('POST', card.meta.url, true);
        xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8');
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        // CSRF（2026-10-31）：本请求是**原生 XHR**，不走 jQuery 的 $.ajaxSetup ⇒ 必须显式带 token。
        // 后端 `my.csrf_enable` 开启后，缺这一行会让全部看板图表 403（实测页面显示「页面已过期」）。
        var csrfMeta = document.querySelector('meta[name="csrf-token"]');
        if (csrfMeta && csrfMeta.content) {
            xhr.setRequestHeader('X-CSRF-Token', csrfMeta.content);
        }
        xhr.onreadystatechange = function () {
            if (xhr.readyState !== 4) return;
            var resp = null;
            try { resp = JSON.parse(xhr.responseText); } catch (e) { resp = null; }
            if (!resp && xhr.status !== 200) {
                resp = { code: 1, msg: 'HTTP ' + xhr.status + '：' + (xhr.responseText || '').slice(0, 120) };
            }
            renderCard(card, resp);
            if (done) done();
        };
        showState(card.dom, 'loading');
        xhr.send(body);
    }

    /**
     * 全部卡片重新取数
     *
     * 全部回包后统一打点：写 `data-chart-updated` 到看板容器 + 派发 `gtsys:chart-updated`
     * —— 工具条显示「最后更新 HH:mm:ss」就靠这个事件（取数完成时刻对用户可见）。
     */
    function reloadAll() {
        if (!mounted.length) return;
        var pending = mounted.length;
        var done = function () {
            pending--;
            if (pending > 0) return;
            var d = new Date();
            lastUpdated = ('0' + d.getHours()).slice(-2) + ':' + ('0' + d.getMinutes()).slice(-2)
                + ':' + ('0' + d.getSeconds()).slice(-2);
            var board = document.querySelector('.gtsys-chartboard');
            if (board) { board.setAttribute('data-chart-updated', lastUpdated); }
            try {
                document.dispatchEvent(new CustomEvent('gtsys:chart-updated', { detail: { time: lastUpdated } }));
            } catch (e) { /* 极老浏览器不支持 CustomEvent 构造器：打点失败不影响渲染 */ }
        };
        for (var i = 0; i < mounted.length; i++) {
            fetchCard(mounted[i], done);
        }
    }

    // ============================================================
    // 导出（工具条/卡片菜单调用）
    // ============================================================

    /** 触发浏览器下载（PNG 与 CSV 共用；a[download] 对同源 dataURL/blobURL 均有效） */
    function download(href, filename) {
        var a = document.createElement('a');
        a.href = href;
        a.download = filename;
        a.style.display = 'none';
        document.body.appendChild(a);
        a.click();
        setTimeout(function () { document.body.removeChild(a); }, 0);
    }

    /** 导出文件名：卡片标题 + 时间戳（剔除文件系统不友好字符） */
    function fileNameOf(card, ext) {
        var d = new Date();
        var stamp = '' + d.getFullYear() + ('0' + (d.getMonth() + 1)).slice(-2) + ('0' + d.getDate()).slice(-2)
            + '-' + ('0' + d.getHours()).slice(-2) + ('0' + d.getMinutes()).slice(-2) + ('0' + d.getSeconds()).slice(-2);
        var title = String((card && card.meta && card.meta.title) || 'chart')
            .replace(/[\\/:*?"<>|\s]+/g, '_').slice(0, 60);
        return title + '-' + stamp + '.' + ext;
    }

    /** CSV 单元格转义（含逗号/引号/换行时用双引号包裹） */
    function csvCell(v) {
        var s = String(v == null ? '' : v);
        return /[",\r\n]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s;
    }

    /**
     * 导出单张卡为 PNG（`card`/`table` 形态没有 canvas → 返回 false，由调用方跳过）
     * ECharts 2.2.7 实例自带 `getDataURL('png')`（已实测），无需自绘。
     */
    function exportPng(i) {
        var card = mounted[i];
        if (!card || !card.chart || typeof card.chart.getDataURL !== 'function') return false;
        var url = '';
        try { url = card.chart.getDataURL('png'); } catch (e) { return false; }
        if (!url) return false;
        download(url, fileNameOf(card, 'png'));
        return true;
    }

    /**
     * 导出单张卡的数据为 CSV（契约矩阵：维度列 + 各指标列）
     * 形状族 B（items）就地摊平成 A 族形状，与 renderTable 同一口径。
     */
    function exportCsv(i) {
        var card = mounted[i];
        if (!card || !card.data) return false;
        var data = card.data;
        var cats = data.categories || [];
        var list = data.series || [];
        if (!cats.length && Array.isArray(data.items) && data.items.length) {
            cats = data.items.map(function (it) { return String(it.name == null ? '' : it.name); });
            list = [{
                name: (data.chart && data.chart.value_name) ? data.chart.value_name : '值',
                data: data.items.map(function (it) { return it.value; })
            }];
        }
        if (!cats.length) return false;
        var rows = [];
        var head = [csvCell((data.chart && data.chart.category_name) || '维度')];
        for (var s = 0; s < list.length; s++) head.push(csvCell(list[s].name));
        rows.push(head.join(','));
        for (var r = 0; r < cats.length; r++) {
            var line = [csvCell(cats[r])];
            for (var c = 0; c < list.length; c++) line.push(csvCell((list[c].data || [])[r]));
            rows.push(line.join(','));
        }
        var blob = new Blob(['\ufeff' + rows.join('\r\n')], { type: 'text/csv;charset=utf-8' });
        download(URL.createObjectURL(blob), fileNameOf(card, 'csv'));
        return true;
    }

    /**
     * 按 page.refresh 重建自动刷新定时器（0 = 关闭）
     *
     * 抽成独立函数：mount 首次装配与工具条 `setRefresh()` 运行时切换共用同一份实现，
     * 避免"两处各管一个定时器"导致切换后出现双份刷新。
     */
    function applyRefresh() {
        if (timer) { clearInterval(timer); timer = null; }
        if (page.refresh > 0) {
            timer = setInterval(reloadAll, page.refresh * 1000);
        }
    }

    /**
     * 容器尺寸观测：解决「隐藏容器里初始化 → 切回来被压成一条竖线」
     *
     * 背景（2026-11-02 UI 走查）：ECharts 按**初始化那一刻**的容器宽度建坐标系。容器若处于
     * `display:none` 的隐藏页签 / 折叠面板 / 未展开弹窗里，`clientWidth` 为 0，实例就按 0 宽出图；
     * 之后页签切到前台，浏览器只改 display，**不会触发 window.resize**，图就永久停在 0 宽
     * （实测 sys 字段测试床的「内容与结构」页签：图表看板被压成约 60px 的竖线）。
     *
     * 做法：给每个卡片容器挂 ResizeObserver，宽度由 0 变正（或明显变化）时按新宽度重排。
     * 不能只绑页签事件：隐藏场景还有折叠面板、弹窗、看板工具条切换，观测容器本身更通用。
     */
    function bindSizeObserver(item) {
        if (!item || !item.dom || typeof ResizeObserver === 'undefined' || item.__ro) { return; }
        var lastW = 0;
        item.__ro = new ResizeObserver(function () {
            var w = item.dom.clientWidth || 0;
            if (w <= 0 || w === lastW) { return; }   // 仍隐藏 或 宽度未变 → 不重排，避免自触发循环
            lastW = w;
            if (item.chart) { try { item.chart.resize(); } catch (e) { /* 单图重排失败不影响其它卡片 */ } }
        });
        item.__ro.observe(item.dom);
    }

    /**
     * 挂载一批卡片并开始取数（init / initFromDom 的唯一汇合点）
     *
     * @param {Array}  list    [{dom, meta},…]
     * @param {number} [refresh] 自动刷新秒数；不传则沿用已设值（board 路径由 init 先写 page.refresh）
     */
    function mount(list, refresh) {
        // 重挂前先断开旧观测器（同一容器重复 mount 时避免多个 observer 叠加）
        for (var j = 0; j < mounted.length; j++) {
            if (mounted[j].__ro) { try { mounted[j].__ro.disconnect(); } catch (e) {} }
        }
        mounted = [];
        for (var i = 0; i < list.length; i++) {
            // data-chart-index：把"卡片序号"写到容器上 —— 运行时层（gtsys-board-bar.js）
            // 靠它把 DOM 卡片与引擎内的实例精确对应，**不依赖"DOM 顺序 == 卡片顺序"**这种脆假设
            if (list[i].dom && list[i].dom.setAttribute) {
                list[i].dom.setAttribute('data-chart-index', String(i));
            }
            mounted.push({ dom: list[i].dom, meta: list[i].meta, chart: null, data: null });
            // 绑容器尺寸观测：隐藏容器（页签/折叠面板/弹窗）里初始化后，切出来能自动重排
            bindSizeObserver(mounted[mounted.length - 1]);
        }
        if (typeof refresh === 'number') {
            page.refresh = refresh > 0 ? refresh : 0;
        }

        reloadAll();
        applyRefresh();

        if (!gtsys.chart.__resizeBound) {
            gtsys.chart.__resizeBound = true;
            var t = null;
            window.addEventListener('resize', function () {
                if (t) clearTimeout(t);
                t = setTimeout(function () {
                    for (var k = 0; k < mounted.length; k++) {
                        if (mounted[k].chart) { try { mounted[k].chart.resize(); } catch (e) {} }
                    }
                }, 200);
            });
        }
    }

    // ============================================================
    // 对外 API
    // ============================================================

    gtsys.chart = {
        /**
         * 初始化看板（**board 骨架**路径：卡片契约由服务端落成 JSON）
         *
         * @param {Object} opts {cards:[{el,url,title,type,link,chart}], refresh:秒, menuId}
         */
        init: function (opts) {
            opts = opts || {};
            page.refresh = parseInt(opts.refresh, 10) || 0;
            // 主键原生类型透传（2026-09-26）：menuId 可为 ULID 串，**不得 parseInt**
            // （`parseInt('01M38Z…')` = 1，会把看板上下文换成别的菜单）
            page.menuId = (opts.menuId === null || opts.menuId === undefined) ? '' : String(opts.menuId);

            var cards = opts.cards || [];
            var list = [];
            for (var i = 0; i < cards.length; i++) {
                var meta = cards[i];
                var dom = document.querySelector(meta.el);
                if (!dom) {
                    // 容器缺失属于"生成产物与初始化数据不一致"，必须显式报错而不是静默跳过
                    if (window.console) console.error('[gtsys.chart] 卡片容器不存在：' + meta.el);
                    continue;
                }
                // data-chart-* 属性优先（骨架可在不改初始化 JSON 的情况下微调）
                meta.url = dom.getAttribute('data-chart-url') || meta.url;
                meta.type = dom.getAttribute('data-chart-type') || meta.type || '';
                meta.title = dom.getAttribute('data-chart-title') || meta.title || '';
                list.push({ dom: dom, meta: meta });
            }
            mount(list);
        },

        /**
         * 初始化页面上的全部图表容器（**非 board 骨架**路径：列表页 / 详情页 / 表单页）
         *
         * 扫 `.gtsys-chart[data-chart-url]` 自建卡片：字段模板与骨架只负责出容器，
         * 新增一种页面形态时**不必再改本引擎**。容器缺 `data-chart-url` 一律跳过（避免空请求）。
         *
         * @param {Object} opts {refresh:秒}
         */
        initFromDom: function (opts) {
            opts = opts || {};
            var nodes = document.querySelectorAll('.gtsys-chart[data-chart-url]');
            var list = [];
            for (var i = 0; i < nodes.length; i++) {
                var dom = nodes[i];
                var url = dom.getAttribute('data-chart-url') || '';
                if (url === '') continue;
                list.push({
                    dom: dom,
                    meta: {
                        el: '#' + (dom.id || ''),
                        url: url,
                        type: dom.getAttribute('data-chart-type') || '',
                        title: dom.getAttribute('data-chart-title') || '',
                        link: dom.getAttribute('data-chart-link') || '',
                        chart: dom.getAttribute('data-chart-action') || ''
                    }
                });
            }
            // 刷新间隔：显式参数优先，其次最近的看板容器上的 data-chart-refresh
            var refresh = parseInt(opts.refresh, 10) || 0;
            if (!refresh) {
                var board = document.querySelector('.gtsys-chartboard[data-chart-refresh]');
                refresh = board ? (parseInt(board.getAttribute('data-chart-refresh'), 10) || 0) : 0;
            }
            mount(list, refresh);
        },

        /** 重新取数（筛选"查询"按钮 / 外部调用） */
        reloadAll: reloadAll,

        /** 清空筛选条件并重新取数 */
        resetFilters: function () {
            var form = document.getElementById('searchForm');
            if (form) {
                var nodes = form.querySelectorAll('input, select, textarea');
                for (var i = 0; i < nodes.length; i++) {
                    var el = nodes[i];
                    if (el.type === 'checkbox' || el.type === 'radio') { el.checked = false; continue; }
                    if (el.tagName === 'SELECT') { el.selectedIndex = 0; continue; }
                    el.value = '';
                }
            }
            reloadAll();
        },

        // ========================================================
        // 看板工具条所需能力（2026-09-30）——UI 在 gtsys-board-bar.js
        // ========================================================

        /**
         * 运行时切换自动刷新间隔（0 = 关闭）
         *
         * @param {number|string} sec 秒
         * @returns {number} 生效后的秒数（非法值一律关成 0）
         */
        setRefresh: function (sec) {
            var n = parseInt(sec, 10) || 0;
            if (n < 0 || n > 86400) n = 0;
            page.refresh = n;
            applyRefresh();
            return page.refresh;
        },

        /** 当前自动刷新间隔（秒） */
        getRefresh: function () { return page.refresh; },

        /** 最近一次"全部卡片取数完成"的时刻（HH:mm:ss；未取过数为空串） */
        lastUpdated: function () { return lastUpdated; },

        /** 卡片清单（工具条/排障用；不暴露 DOM 之外的内部结构） */
        getCards: function () {
            return mounted.map(function (c, i) {
                return {
                    index: i,
                    title: (c.meta && c.meta.title) || '',
                    type: (c.meta && c.meta.type) || '',
                    hasChart: !!c.chart,
                    hasData: !!c.data
                };
            });
        },

        /** 单卡重新取数（卡片级「刷新」） */
        refreshCard: function (i) {
            if (!mounted[i]) return false;
            fetchCard(mounted[i]);
            return true;
        },

        /** 单卡导出 PNG（图表卡）；card/table 卡无 canvas → false */
        exportPng: exportPng,

        /** 单卡导出 CSV（有数据即可） */
        exportCsv: exportCsv,

        /**
         * 导出全部图表卡为 PNG（逐张下载；返回尝试导出的张数）
         *
         * 为什么逐张而不是拼一张：ECharts 2.2.7 只有单实例 `getDataURL`，
         * 拼图要自绘 canvas 合成（易与缩放/高分屏打架），而逐张下载与 Grafana 的
         * "面板级导出"口径一致，也不会因某张卡失败而整包失败。
         * 每张错开 300ms：同步连点多个下载，部分浏览器会静默丢弃后面的。
         */
        exportAllPng: function () {
            var idx = [];
            for (var i = 0; i < mounted.length; i++) {
                if (mounted[i] && mounted[i].chart) idx.push(i);
            }
            for (var k = 0; k < idx.length; k++) {
                (function (cardIndex, order) {
                    setTimeout(function () { exportPng(cardIndex); }, order * 300);
                })(idx[k], k);
            }
            return idx.length;
        },

        /** 单卡最近一次契约数据（只读副本用途；导出/排障） */
        getData: function (i) { return mounted[i] ? mounted[i].data : null; }
    };
})(window, document);
