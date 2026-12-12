/**
 * 图片模板「预览」入口层 —— 给图片模板的管理页加上"看得见"的能力
 *
 * ## 解决什么
 * 图片模板的 `layout` 是一坨 JSON。此前改完只能靠**保存 → 去工作台套一次**才知道对不对，
 * 而工作台又要求先有模板、还得有源图。结果是"编版式"这件事在界面上是瞎编。
 * 本层把预览直接放到列表与表单上：
 *   · **列表**：每行一个「预览」→ 看这个模板渲染出来是什么样；
 *   · **表单**：一个「预览」→ **用 JSON 编辑器里的当前值**（哪怕是刚敲的、还没保存的）渲染 ——
 *     这是最要紧的一条：不为了看一眼而写脏数据。
 *
 * ## 为什么是运行时 DOM 层，而不是改字段模板/加动作
 *   · 图片模板的 4 个视图都是生成产物，改模板就要全部 `gen view --force` 重生成；
 *   · 动作里的 type10（跳转链接）其 URL 来自**点击时的 query**，不是元数据，加行按钮还要另配前端；
 *   · 本层挂在对所有页面都生效的 `common/_container.html` 上、只认"这两个页面"，
 *     **产物零漂移**（与 `gtsys-search-collapse` / `gtsys-imageviewer` 等同一手法）。
 *
 * ## 三条纪律
 *   · **只认自己的页面**：靠 URL 里的控制器名与页面上的表格 id 判定，别的页面一行都不动；
 *   · **失败要说人话**：版式写错是编辑期的常态，服务端返回的原因原样显示在弹窗里；
 *   · **不碰表单数据**：只读 JSON 编辑器的当前值，不写回、不触发校验。
 */
(function (window, document) {
    'use strict';

    /** 目标页面：控制器名（小写比对）→ 该页表格 id */
    var PAGE = { controller: 'imagetemplate', tableId: 'ImagetemplateTable' };
    var PREVIEW_URL = null;   // 懒解析（要用到当前应用名）

    function appDir() {
        var seg = (window.location.pathname || '/').split('/').filter(Boolean);
        return seg.length ? seg[0] : 'admin';
    }
    function controllerName() {
        // /admin/Imagetemplate/index.html → imagetemplate
        var seg = (window.location.pathname || '').split('/').filter(Boolean);
        return (seg[1] || '').toLowerCase();
    }
    function previewUrl() {
        if (!PREVIEW_URL) { PREVIEW_URL = '/' + appDir() + '/Imageviewer/preview.html'; }
        return PREVIEW_URL;
    }

    /** 取弹窗实现（父窗口的 layer 更可靠：工作台弹窗挂在父文档上） */
    function layerApi() {
        if (window.layer && typeof window.layer.open === 'function') { return window.layer; }
        if (window.top && window.top !== window && window.top.layer
            && typeof window.top.layer.open === 'function') { return window.top.layer; }
        return null;
    }

    /** 在弹窗里显示预览结果 */
    function showPreview(data, title) {
        var L = layerApi();
        var html = ''
            + '<div style="padding:10px;text-align:center;background:#2b2f36;">'
            + '<img src="' + data.url + '" style="max-width:100%;max-height:70vh;">'
            + '</div>'
            + '<div style="padding:8px 12px;font-size:12px;color:#6b7684;">'
            + (title ? ('<b>' + title + '</b>　') : '')
            + data.w + '×' + data.h + '　已画 ' + data.layers + ' 层　' + data.ms + 'ms'
            + (data.skipped && data.skipped.length
                ? ('　<span style="color:#c77">跳过 ' + data.skipped.length + ' 层</span>')
                : '')
            + '</div>';
        if (L) {
            L.open({ type: 1, title: '模板预览', area: ['auto', 'auto'], content: html, shadeClose: true });
        } else {
            var w = window.open('', '_blank');
            if (w) { w.document.write('<title>模板预览</title>' + html); }
        }
    }

    function showError(msg) {
        var L = layerApi();
        if (L && typeof L.msg === 'function') { L.msg(msg, { icon: 2, time: 5000 }); return; }
        window.alert(msg);
    }

    /** 统一发起预览请求 */
    function request(body, title) {
        var params = new URLSearchParams();
        Object.keys(body).forEach(function (k) { if (body[k] !== undefined && body[k] !== '') { params.set(k, body[k]); } });
        // CSRF（2026-10-31）：原生 fetch 不走 $.ajaxSetup，缺 token 在 `my.csrf_enable` 开启后一律 403。
        var csrfHeaders = { 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/x-www-form-urlencoded' };
        var csrfMeta = document.querySelector('meta[name="csrf-token"]');
        if (csrfMeta && csrfMeta.content) { csrfHeaders['X-CSRF-Token'] = csrfMeta.content; }
        fetch(previewUrl(), {
            method: 'POST',
            headers: csrfHeaders,
            body: params.toString()
        }).then(function (r) { return r.json(); }).then(function (j) {
            if (!j || j.code !== 1) { showError((j && j.msg) || '预览失败'); return; }
            showPreview(j.data, title);
        }).catch(function (e) { showError('预览请求失败：' + e.message); });
    }

    /**
     * 读 JSON 编辑器里的**当前值**（未保存也算）
     *
     * 实例位置是实测出来的：`gtsys.initJsonEditor` 用 `$ta.data('jsonEditor', editor)` 挂在
     * **textarea 的 jQuery data** 上（`gtsys-form.js`），不是容器元素的自定义属性。
     * 取 `getText()` 而不是 `get()` —— 用户刚敲的 JSON 可能是**非法**的，
     * 原样送服务端让它报出真正的解析错误，比静默拿旧值预览诚实得多。
     */
    function currentLayout() {
        var ta = document.getElementById('layout');
        if (!ta) { return ''; }
        var $ = window.jQuery;
        var editor = ($ && $.fn) ? $(ta).data('jsonEditor') : null;
        if (editor) {
            try {
                var t = editor.getText();
                if (typeof t === 'string' && t !== '') { return t; }
            } catch (e) { /* 落到 get() / textarea */ }
            try { return JSON.stringify(editor.get()); } catch (e) { /* 落到 textarea */ }
        }
        return ta.value || '';
    }
    function formValue(id, fallback) {
        var el = document.getElementById(id);
        return el && el.value !== '' ? el.value : fallback;
    }

    /** 表单页：加一个「预览」按钮（**插在「确认提交」右边**，与「取消」同一行） */
    function bindForm() {
        if (document.getElementById('ivTplPreviewBtn')) { return; }
        // 选择器认项目约定：表单的提交按钮是 `<button type="button" data-gtsys-submit data-form-id=…>`，
        // **不是** `type="submit"` —— 用后者会匹配到页面顶部搜索表单的按钮（实测：按钮被插到了左上角）。
        var submit = document.querySelector('[data-gtsys-submit]');
        if (!submit || !submit.parentNode) { return; }

        var btn = document.createElement('button');
        btn.type = 'button';
        btn.id = 'ivTplPreviewBtn';
        btn.className = 'btn btn-info';
        btn.style.marginLeft = '8px';
        btn.textContent = '预览';
        btn.title = '用当前编辑中的版式渲染一次（不保存）';
        btn.addEventListener('click', function () {
            var layout = currentLayout();
            if (!layout) { showError('版式为空，没什么可预览的'); return; }
            request({
                code: formValue('code', ''),
                layout: layout,
                width: formValue('width', 600),
                height: formValue('height', 600),
                background: formValue('background', '')
            }, '编辑中（未保存）');
        });
        // 插到提交按钮**右边**（不是 appendChild 到父容器）：后者会掉到页面角落，
        // 看着像坏了 —— 实测第一版就是这样，截图里那个孤零零的按钮在左下角。
        submit.parentNode.insertBefore(btn, submit.nextSibling);
    }

    /** 列表页：给每行加「预览」 */
    function bindList() {
        var $ = window.jQuery;
        if (!$ || !$.fn || !$.fn.bootstrapTable) { return; }
        var $table = $('#' + PAGE.tableId);
        if (!$table.length) { return; }

        function decorate() {
            var rows;
            try { rows = $table.bootstrapTable('getData'); } catch (e) { return; }
            if (!rows || !rows.length) { return; }
            $table.find('tbody tr').each(function (i) {
                var $tr = $(this);
                if ($tr.data('ivPreview')) { return; }
                var row = rows[i];
                if (!row || !row.code) { return; }
                var $cell = $tr.find('td').last();
                if (!$cell.length) { return; }
                $tr.data('ivPreview', true);
                $('<button type="button" class="btn btn-xs btn-info" style="margin-left:4px;">预览</button>')
                    .on('click', function (e) {
                        e.preventDefault(); e.stopPropagation();
                        request({ code: row.code }, row.name || row.code);
                    })
                    .appendTo($cell);
            });
        }

        // bootstrap-table 每次重载都会重建 tbody → 挂在它的事件上（不轮询）
        $table.on('post-body.bs.table', function () { setTimeout(decorate, 0); });
        setTimeout(decorate, 800);
    }

    function boot() {
        if (controllerName() !== PAGE.controller) { return; }   // 只认图片模板的管理页
        // 表单页：有 layout 输入即认为是表单
        if (document.getElementById('layout')) { bindForm(); return; }
        bindList();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})(window, document);
