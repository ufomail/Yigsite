/**
 * gtsys LODOP 打印驱动（动作类型 type28 `lodop_print` 的打印页专用）
 *
 * 定位：type25（print）在**浏览器侧**打印（window.print，跨平台零安装）；
 *       本脚本走 **LODOP 客户端控件**（C-Lodop / LODOP 打印控件），换来的是
 *       「指定打印机、份数、免预览直打、打印维护（设计器微调）、精确定位到 0.1mm」。
 *       两者模板实体互相独立（cd_print_template / cd_lodop_template）。
 *
 * 数据来源：打印页由 `base\LodopService::renderDocument()` 产出，页面里注入
 *   - `window.__GL_LODOP__`：任务名 / 纸张 / 方向 / 打印机 / 份数 / 打印方式 / 授权号 / 行片段
 *   - `#glRows .gl-row`：每行内容 HTML（LODOP 直接取这些内容送 ADD_PRINT_HTM / ADD_PRINT_TABLE）
 *
 * 与模板的对应关系：
 *   - `content`（打印内容 HTML）→ 逐行 ADD_PRINT_HTM；内容含 `{{__table__}}` 或未套模板时走 ADD_PRINT_TABLE（整表跨页）
 *   - `setup_code`（设置代码）→ 每行执行一次，可写任意 `LODOP.ADD_PRINT_*` 指令
 *   - `print_css`（打印样式）→ 随每段片段以 `<style>` 内联下发（LODOP 不继承页面样式）
 *
 * 安全提示：`setup_code` 经 `new Function` 执行 —— 它是**后台管理员录入的受信内容**，
 *   不得把普通业务用户输入拼进模板（与 type25 的 HTML 模板同一安全口径）。
 *
 * 未安装控件时：本脚本只给提示并禁用按钮，不抛异常（打印页不因缺控件而白屏）。
 */
(function (window, document) {
    'use strict';

    var cfg = window.__GL_LODOP__ || null;
    var client = null;

    function byId(id) { return document.getElementById(id); }

    /** 状态提示（右上角） */
    function msg(text, ok) {
        var el = byId('glMsg');
        if (!el) { return; }
        el.textContent = text || '';
        el.className = 'gl-msg' + (ok ? ' gl-ok' : '');
    }

    /**
     * 取 LODOP 控件对象；未安装返回 null。
     * `getLodop()` 由 LodopFuncs.js 提供（缺失/控件未装时可能抛异常，故 try 包住）。
     */
    function getClient() {
        if (client) { return client; }
        if (typeof window.getLodop !== 'function') { return null; }
        try { client = window.getLodop(); } catch (e) { client = null; }
        if (!client) { return null; }
        // 商业授权号（后台配置，默认空 = 不调用 SET_LICENSES，不内置任何第三方授权号）
        if (cfg && cfg.certno) {
            try { client.SET_LICENSES('', cfg.certno, '', ''); } catch (e) { /* 授权失败不阻断打印 */ }
        }
        return client;
    }

    /** 固定打印机记忆键（同一台终端下次打开同一模板/其它模板时沿用） */
    var PRINTER_KEY = 'gtsys.lodop.printer';

    /** 填充本机打印机下拉（模板指定了打印机则默认选中；本机没有则提示并回落默认打印机） */
    function fillPrinters() {
        var L = getClient(), sel = byId('glPrinter');
        if (!L || !sel || sel.getAttribute('data-filled') === '1') { return; }
        var count = 0;
        try { count = parseInt(L.GET_PRINTER_COUNT(), 10) || 0; } catch (e) { count = 0; }
        for (var i = 0; i < count; i++) {
            var name = '';
            try { name = L.GET_PRINTER_NAME(i) || ''; } catch (e) { continue; }
            if (!name) { continue; }
            var opt = document.createElement('option');
            opt.value = name;
            opt.textContent = name;
            if (cfg && cfg.printer && cfg.printer === name) { opt.selected = true; }
            sel.appendChild(opt);
        }
        sel.setAttribute('data-filled', '1');
        if (cfg && cfg.printer) {
            var found = false;
            for (var j = 0; j < sel.options.length; j++) {
                if (sel.options[j].value === cfg.printer) { found = true; break; }
            }
            if (!found) {
                msg('模板指定的打印机「' + cfg.printer + '」在本机不存在，已改用默认打印机');
            }
        }
        // 记住上次选的打印机（模板未指定时用；下次同一台终端不用重新选）
        if ((!cfg || !cfg.printer) && !sel.value) {
            var saved = '';
            try { saved = window.localStorage.getItem(PRINTER_KEY) || ''; } catch (e) { saved = ''; }
            if (saved) {
                for (var k = 0; k < sel.options.length; k++) {
                    if (sel.options[k].value === saved) { sel.selectedIndex = k; break; }
                }
            }
        }
        // 用户改选后立即记忆（隐私模式/禁用 localStorage 时静默忽略）
        sel.onchange = function () {
            try { window.localStorage.setItem(PRINTER_KEY, sel.value || ''); } catch (e) { /* ignore */ }
        };
    }

    /** 执行一行的「设置代码」（模板作者写的 LODOP 指令；占位符已由服务端替换） */
    function runSetupCode(L, row, index) {
        if (!row || !row.setup) { return; }
        try {
            // 参数注入：LODOP=控件对象、row=本行原始数据、index=行序号（从 1 起）
            var fn = new Function('LODOP', 'row', 'index', row.setup);
            fn(L, row.data || {}, index);
        } catch (e) {
            msg('设置代码执行出错（第 ' + index + ' 行）：' + (e && e.message ? e.message : e));
        }
    }

    /** 组装打印任务（纸张/份数/打印机 + 逐行或整表内容） */
    function buildTask() {
        var L = getClient();
        if (!L) { return null; }
        L.PRINT_INIT((cfg && cfg.task) || 'gtsys 打印');
        // 纸张：模板未指定则跟随打印机默认（SET_PRINT_PAGESIZE 的宽高传 0 = 用纸张名自带的尺寸）
        if (cfg && cfg.paper) {
            L.SET_PRINT_PAGESIZE(cfg.landscape ? 2 : 1, 0, 0, cfg.paper);
        }
        // 份数：以打印页输入框为准（可现场改），非法值回落模板配置
        var copiesEl = byId('glCopies');
        var copies = copiesEl ? parseInt(copiesEl.value, 10) : 0;
        if (!(copies > 0)) { copies = (cfg && cfg.copies) || 1; }
        L.SET_PRINT_COPIES(copies);
        // 打印机：下拉选中项（空 = 系统默认打印机）
        // ⚠ 真机实测（2026-09-29，C-Lodop 6.5.6.7）：`SET_PRINTER_INDEX` 写的是**索引**键
        //   （PageData.printerindex，服务端按数字解析）—— 传打印机名会匹配成功但服务端解析失败，
        //   任务**静默落到系统默认打印机**（实测落进 Pantum 队列，用户以为"点了没反应"）。
        //   按名称必须用 A 后缀版 `SET_PRINTER_INDEXA`（写 printerindexa 键，服务端按名称处理）。
        var sel = byId('glPrinter');
        var printer = sel ? sel.value : '';
        if (printer) {
            var applied = (typeof L.SET_PRINTER_INDEXA === 'function')
                ? L.SET_PRINTER_INDEXA(printer)
                : L.SET_PRINTER_INDEX(printer);
            // 返回值 false = 本机没有这台打印机（LODOP 会回落默认打印机）→ 明确告知，别让用户以为打对了
            if (applied === false) {
                msg('本机没有打印机「' + printer + '」，本次将使用系统默认打印机');
            }
        }

        var css = '<style>' + ((cfg && cfg.css) || '') + '</style>';
        var rows = (cfg && cfg.rows) || [];
        var tableMode = !!(cfg && cfg.tableMode);
        for (var i = 0; i < rows.length; i++) {
            // 逐行模式：第 1 行不换页，之后每行新起一页（标签/单据场景）
            if (i > 0 && !tableMode) { L.NewPage(); }
            runSetupCode(L, rows[i], i + 1);
            if (rows[i] && rows[i].html) {
                var html = css + rows[i].html;
                if (tableMode) {
                    L.ADD_PRINT_TABLE(0, 0, '100%', '100%', html);
                } else {
                    L.ADD_PRINT_HTM(0, 0, '100%', '100%', html);
                }
            }
        }
        return L;
    }

    /**
     * 按方式执行：preview=预览 / print=直接打印 / setup=打印维护
     * LODOP 的 PRINT/PREVIEW 失败返回 0（或 false），此时用 GET_LAST_ERROR 取原因。
     *
     * @param {string}  kind    preview|print|setup
     * @param {boolean} manual  true = 用户手动点按钮（直接打印前二次确认，防误触出纸）；
     *                          false = 打开页面时按模板 print_mode 自动执行（不需要确认，
     *                          否则"免预览直打"每次都要多点一下，等于废掉该能力）
     */
    function exec(kind, manual) {
        if (kind === 'print' && manual) {
            var selNow = byId('glPrinter');
            var target = (selNow && selNow.value) ? selNow.value : '默认打印机';
            if (!window.confirm('即将直接打印到「' + target + '」，确认出纸吗？')) {
                return false;
            }
        }
        var L = buildTask();
        if (!L) {
            msg('未检测到 LODOP 打印控件：请在本机安装 C-Lodop 后重试（安装包见 LODOP 官网）');
            return false;
        }
        var ret;
        try {
            if (kind === 'print') { ret = L.PRINT(); }
            else if (kind === 'setup') { ret = L.PRINT_SETUP(); }
            else { ret = L.PREVIEW(); }
        } catch (e) {
            msg('调用打印控件出错：' + (e && e.message ? e.message : e));
            return false;
        }
        if (ret === false || ret === 0 || ret === '0') {
            var err = '';
            try { err = L.GET_LAST_ERROR() || ''; } catch (e) { err = ''; }
            msg('打印失败：' + (err || '控件未返回成功（检查打印机是否就绪）'));
            return false;
        }
        var label = kind === 'print' ? '直接打印' : (kind === 'setup' ? '打印维护' : '打印预览');
        msg('已提交 LODOP：' + label, true);
        return true;
    }

    /** 高亮当前方式按钮（视觉上反映模板配置的 print_mode） */
    function highlight(kind) {
        var map = { glPreview: 'preview', glPrint: 'print', glSetup: 'setup' };
        for (var id in map) {
            if (!map.hasOwnProperty(id)) { continue; }
            var el = byId(id);
            if (!el) { continue; }
            if (map[id] === kind) { el.className = 'gl-primary'; } else { el.className = ''; }
        }
    }

    /** 未装控件：禁用按钮（不抛异常，页面仍可读） */
    function disableButtons(reason) {
        ['glPreview', 'glPrint', 'glSetup'].forEach(function (id) {
            var el = byId(id);
            if (el) { el.disabled = true; }
        });
        msg(reason);
    }

    /** 官方控件被静默的 alert 文本（2026-11-23：原生 alert 会打断页面，改为页内提示） */
    function lastAlert() {
        try {
            var list = window.__GL_ALERTS__ || [];
            return list.length ? String(list[list.length - 1]) : '';
        } catch (e) {
            return '';
        }
    }

    function boot() {
        if (!cfg) { return; }
        if (typeof window.getLodop !== 'function' || !getClient()) {
            var why = lastAlert();
            disableButtons('未检测到 LODOP 打印控件：请在本机安装 C-Lodop 后刷新本页'
                + (why ? '（控件返回：' + why + '）' : ''));
            return;
        }
        fillPrinters();
        var preview = byId('glPreview'), print = byId('glPrint'), setup = byId('glSetup');
        if (preview) { preview.onclick = function () { exec('preview', true); }; }
        if (print) { print.onclick = function () { exec('print', true); }; }
        if (setup) { setup.onclick = function () { exec('setup', true); }; }
        var mode = (cfg.mode === 'print' || cfg.mode === 'setup') ? cfg.mode : 'preview';
        highlight(mode);
        // 模板切换（URL 带 preview=1）只重渲染版式：不再自动执行，避免切模板就出一张纸
        if (cfg && cfg.auto === false) {
            msg('已切换模板：核对版式后点「打印预览 / 直接打印」');
            return;
        }
        // 与 type25 打印页「加载后自动唤起」同口径：按模板配置的方式自动执行一次，用户可再手动重打
        window.setTimeout(function () { exec(mode, false); }, 300);
    }

    /**
     * 模板切换：保留当前查询串（选中行 ids / 搜索条件），只改 template_id 后重新加载
     * （打印页工具栏 select 的 onchange 直接调用，故挂 window 全局）
     */
    window.glSwitchTemplate = function (value) {
        var url = new window.URL(window.location.href);
        // 显式传 0（而不是删除参数）：动作级绑定在"未传 template_id"时会按模板名回流，
        // 删除参数会让用户选「默认打印」后又被绑定值拉回模板（切换器被锁死）
        url.searchParams.set('template_id', (value && value !== '0') ? value : '0');
        // 2026-11-22：切模板只重渲染版式，不再按 print_mode 自动执行（否则每切一次就出纸）
        url.searchParams.set('preview', '1');
        window.location.href = url.toString();
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})(window, document);
