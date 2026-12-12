/*
 * gtsys-file-drop.js —— 上传控件增强层（2026-09-30 新增）
 *
 * 把原生 `<input type="file" data-file-drop>` 变成「虚线拖拽区 + 文件卡片」：
 * 原生 file 控件的外观由浏览器绘制、CSS 基本改不动（`::file-selector-button` 只能改按钮本体且各家不一），
 * 故统一采用「隐藏原生 input + 自绘触发区」的做法。
 *
 * ★ 设计要点：**渐进增强** —— 选中的文件会写回 `input.files` 并派发原生 `change`，
 *   所以页面上既有逻辑（读 `input.files`、绑 `change`、FormData 追加）**一行都不用改**，
 *   只是外观换成拖拽区。这样同一个组件能直接挂到任意页面的 file 控件上。
 *
 * 用法（页面只需给原生控件加一个属性）：
 *   <input type="file" id="x" accept=".xlsx,.xls" data-file-drop
 *          data-max-mb="20" data-hint="表头行请用字段名">
 * 可选属性：data-max-mb（大小上限 MB，默认 10）、data-formats（覆盖自动推导的格式提示）、
 *          data-hint（拖拽区下方的补充说明）、multiple（多选，原生属性，组件会跟随）。
 *
 * 零依赖（不依赖 jQuery/layui/Bootstrap/Font Awesome，图标是内联 SVG），自带样式注入；
 * 五容器各引一份（与 gtsys-note-dismiss.js / gtsys-board-bar.js 同模式）。
 * 动态插入的控件可调 `window.gtsysFileDrop.refresh(scope)` 手动增强。
 */
(function (root) {
    'use strict';

    var STYLE_ID = 'gtFileDropStyle';
    var SEL = 'input[type="file"][data-file-drop]';
    var READY = 'data-file-drop-ready';
    var DROP_CLS = 'gtsys-fd-drop';
    var BOX_CLS = 'gtsys-fd-file';
    var ERR_CLS = 'gtsys-fd-err';

    /** 云上传图标（内联 SVG，不依赖图标字体） */
    var SVG_CLOUD = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M19.35 10.04A7.49 7.49 0 0 0 12 4a7.48 7.48 0 0 0-6.64 4.04A5.99 5.99 0 0 0 6 20h13a5 5 0 0 0 .35-9.96zM14 13v4h-4v-4H7l5-5 5 5h-3z"/></svg>';
    /** 文件图标 */
    var SVG_FILE = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6zm2 16H8v-2h8v2zm0-4H8v-2h8v2zm-3-5V3.5L18.5 9H13z"/></svg>';

    // ================================================================
    // 样式（注入一次；类名带 gtsys-fd- 前缀，避免与页面样式冲突）
    // ================================================================
    function ensureStyle(doc) {
        if (!doc || typeof doc.getElementById !== 'function' || doc.getElementById(STYLE_ID)) { return; }
        if (typeof doc.createElement !== 'function') { return; }
        var st = doc.createElement('style');
        st.id = STYLE_ID;
        st.type = 'text/css';
        var css = ''
            + '.' + DROP_CLS + '{border:2px dashed #c3cbd8;border-radius:6px;background:#fafbfd;padding:16px 14px;'
            + 'text-align:center;color:#7a8699;cursor:pointer;transition:all .15s;outline:none;}'
            + '.' + DROP_CLS + ':hover,.' + DROP_CLS + ':focus,.' + DROP_CLS + '.is-over'
            + '{border-color:#4472C4;background:#f0f5ff;color:#4472C4;}'
            + '.' + DROP_CLS + ' svg{width:26px;height:26px;display:block;margin:0 auto 6px;fill:#9fb3d1;}'
            + '.' + DROP_CLS + ':hover svg,.' + DROP_CLS + '.is-over svg{fill:#4472C4;}'
            + '.gtsys-fd-main{font-size:13px;}'
            + '.gtsys-fd-sub{font-size:12px;color:#9aa5b5;margin-top:4px;}'
            + '.' + BOX_CLS + '{display:none;border:1px solid #dbe3ef;border-radius:6px;padding:8px 10px;background:#fff;align-items:center;}'
            + '.' + BOX_CLS + '.is-on{display:flex;}'
            + '.' + BOX_CLS + ' svg{width:20px;height:20px;margin-right:8px;flex:none;}'
            + '.gtsys-fd-name{flex:1;word-break:break-all;font-size:13px;color:#333;}'
            + '.gtsys-fd-size{color:#9aa5b5;font-size:12px;margin:0 10px;white-space:nowrap;}'
            + '.gtsys-fd-act{white-space:nowrap;}'
            + '.gtsys-fd-btn,.gtsys-fd-link{font-size:12px;line-height:1.4;border-radius:3px;cursor:pointer;font-family:inherit;}'
            + '.gtsys-fd-btn{border:1px solid #ccd4e0;background:#f7f9fc;color:#44506a;padding:2px 8px;}'
            + '.gtsys-fd-btn:hover{background:#eef3fb;border-color:#a9bdd9;}'
            + '.gtsys-fd-link{border:0;background:none;color:#2b7bbd;padding:2px 6px;}'
            + '.gtsys-fd-link:hover{text-decoration:underline;}'
            + '.' + ERR_CLS + '{display:none;color:#c0392b;font-size:12px;margin-top:6px;}'
            + '.' + ERR_CLS + '.is-on{display:block;}'
            + '.gtsys-fd-hint{font-size:12px;color:#9aa5b5;margin-top:6px;}';
        if (typeof st.appendChild === 'function' && typeof doc.createTextNode === 'function') {
            st.appendChild(doc.createTextNode(css));
        }
        var head = doc.head || (typeof doc.getElementsByTagName === 'function' ? doc.getElementsByTagName('head')[0] : null)
            || doc.documentElement;
        if (head && typeof head.appendChild === 'function') { head.appendChild(st); }
    }

    // ================================================================
    // 工具
    // ================================================================
    function extOf(name) {
        var s = String(name || '');
        var i = s.lastIndexOf('.');
        return i < 0 ? '' : s.slice(i + 1).toLowerCase();
    }

    function sizeText(n) {
        n = Number(n) || 0;
        if (n >= 1024 * 1024) { return (n / 1024 / 1024).toFixed(2) + ' MB'; }
        if (n >= 1024) { return (n / 1024).toFixed(1) + ' KB'; }
        return n + ' B';
    }

    /** 允许的扩展名：优先 data-formats，其次从 accept 推导（accept 为空=不限） */
    function allowedExts(input) {
        var raw = String(input.getAttribute('data-formats') || input.getAttribute('accept') || '');
        var out = [];
        raw.split(',').forEach(function (part) {
            var p = part.trim().toLowerCase();
            if (p.indexOf('.') === 0) { out.push(p.slice(1)); }
        });
        return out;
    }

    function formatsText(input) {
        var explicit = String(input.getAttribute('data-formats') || '').trim();
        if (explicit !== '') { return explicit; }
        var exts = allowedExts(input);
        return exts.length ? exts.map(function (e) { return '.' + e; }).join(' / ') : '任意文件';
    }

    function showErr(input, msg) {
        var err = input._gtsysFdErr;
        if (!err) { return; }
        if (msg) {
            err.textContent = msg;
            err.className = ERR_CLS + ' is-on';
        } else {
            err.textContent = '';
            err.className = ERR_CLS;
        }
    }

    /** 把外部选中的文件写回原生 input，并派发 change（页面既有逻辑因此无需改动） */
    function assignFiles(input, files) {
        var ok = false;
        try {
            var dt = new DataTransfer();
            for (var i = 0; i < files.length; i++) { dt.items.add(files[i]); }
            input.files = dt.files;               // 现代浏览器可写；失败则退化（见下）
            ok = true;
        } catch (e) { ok = false; }
        input._gtsysFiles = files;                // 兜底：不支持赋值时页面可从这里取
        try {
            input.dispatchEvent(new Event('change', { bubbles: true }));
        } catch (e2) {
            if (typeof input.onchange === 'function') { input.onchange(); }
        }
        return ok;
    }

    function paint(input) {
        var box = input._gtsysFdBox;
        var drop = input._gtsysFdDrop;
        if (!box || !drop) { return; }
        var files = (input.files && input.files.length) ? input.files : (input._gtsysFiles || []);
        if (!files || !files.length) {
            box.className = BOX_CLS;
            drop.style.display = '';
            var n0 = box.querySelector('.gtsys-fd-name');
            var s0 = box.querySelector('.gtsys-fd-size');
            if (n0) { n0.textContent = ''; }      // 清空残留文本：否则清掉文件后卡片里还留着上一个文件名
            if (s0) { s0.textContent = ''; }
            return;
        }
        var f = files[0];
        var ext = extOf(f.name);
        var svg = box.querySelector('svg');
        if (svg) {
            // csv 蓝 / 其余绿（与导入模板的 Excel 语义一致，不依赖图标字体）
            svg.style.fill = (ext === 'csv') ? '#2b7bbd' : '#1d7044';
        }
        var nameEl = box.querySelector('.gtsys-fd-name');
        var sizeEl = box.querySelector('.gtsys-fd-size');
        if (nameEl) {
            nameEl.textContent = files.length > 1 ? (f.name + ' 等 ' + files.length + ' 个文件') : f.name;
        }
        if (sizeEl) {
            var total = 0;
            for (var i = 0; i < files.length; i++) { total += Number(files[i].size) || 0; }
            sizeEl.textContent = sizeText(total);
        }
        box.className = BOX_CLS + ' is-on';
        drop.style.display = 'none';
        showErr(input, '');
    }

    /** 纯校验：返回 {ok, msg}（不触碰 input 状态） */
    function validateFiles(input, files) {
        if (!files || !files.length) { return { ok: false, msg: '' }; }
        var exts = allowedExts(input);
        var maxMb = parseFloat(input.getAttribute('data-max-mb') || '10');
        if (isNaN(maxMb) || maxMb <= 0) { maxMb = 10; }
        var maxByte = maxMb * 1024 * 1024;
        for (var i = 0; i < files.length; i++) {
            var ext = extOf(files[i].name);
            if (exts.length && exts.indexOf(ext) < 0) {
                return { ok: false, msg: '只支持 ' + formatsText(input) + ' 文件，当前是「' + ext + '」' };
            }
            if ((Number(files[i].size) || 0) > maxByte) {
                return { ok: false, msg: '文件 ' + sizeText(files[i].size) + ' 超过 ' + maxMb + 'MB，请拆分后再上传' };
            }
        }
        return { ok: true, msg: '' };
    }

    /** 校验 + 采纳（返回是否通过）；来源是原生 input 自身时只校验不回写，避免 change 自触发成环 */
    function accept(input, fileList, fromInput) {
        var files = [];
        for (var i = 0; i < fileList.length; i++) { files.push(fileList[i]); }
        if (!files.length) { return false; }
        if (!input.multiple && files.length > 1) {
            files = [files[0]];
            showErr(input, '一次只能上传一个文件，已取第一个：' + files[0].name);
        } else {
            showErr(input, '');
        }
        var v = validateFiles(input, files);
        if (!v.ok) {
            // 不合格：清空选择并提示（"选了不支持的文件"在直觉上等于"没选上"，
            // 也避免页面后续读到不该上传的文件）
            if (fromInput) { clearInput(input); showErr(input, v.msg); }
            else { showErr(input, v.msg); }
            return false;
        }
        if (!fromInput) {
            assignFiles(input, files);
        } else {
            input._gtsysFiles = files;
        }
        paint(input);
        return true;
    }

    function clearInput(input) {
        input.value = '';                          // 必须清空：否则再选同一个文件不触发 change
        try { input.files = new DataTransfer().files; } catch (e) { /* 忽略 */ }
        input._gtsysFiles = [];
        paint(input);
        showErr(input, '');
        // 注意：清空**不派发 change**（多数页面的 change 会立刻读文件/自动上传，清空触发会误报错），
        // 需要感知清空的页面可监听自定义事件 gtsys:file-clear
        try { input.dispatchEvent(new CustomEvent('gtsys:file-clear', { bubbles: true })); } catch (e2) { }
    }

    // ================================================================
    // 增强单个控件
    // ================================================================
    function enhance(input) {
        if (!input || input.getAttribute(READY) === '1') { return false; }
        var doc = input.ownerDocument;
        if (!doc || typeof doc.createElement !== 'function' || !input.parentNode) { return false; }
        ensureStyle(doc);
        input.setAttribute(READY, '1');
        input.style.display = 'none';

        var hint = String(input.getAttribute('data-hint') || '');
        var multi = !!input.multiple;

        // 拖拽区
        var drop = doc.createElement('div');
        drop.className = DROP_CLS;
        drop.setAttribute('tabindex', '0');
        drop.setAttribute('role', 'button');
        drop.setAttribute('aria-label', '选择或拖入文件');
        drop.innerHTML = SVG_CLOUD
            + '<div class="gtsys-fd-main">点击选择文件，或把文件<b>拖到这里</b></div>'
            + '<div class="gtsys-fd-sub">支持 ' + formatsText(input) + '，单个文件不超过 '
            + (parseFloat(input.getAttribute('data-max-mb') || '10') || 10) + 'MB' + (multi ? '，可多选' : '') + '</div>';

        // 文件卡片
        var box = doc.createElement('div');
        box.className = BOX_CLS;
        box.innerHTML = SVG_FILE
            + '<span class="gtsys-fd-name"></span>'
            + '<span class="gtsys-fd-size"></span>'
            + '<span class="gtsys-fd-act">'
            + '<button type="button" class="gtsys-fd-btn" data-fd-act="pick">重新选择</button> '
            + '<button type="button" class="gtsys-fd-link" data-fd-act="remove">移除</button>'
            + '</span>';

        // 错误行 + 补充说明（紧跟控件，视觉上归成一组）
        var err = doc.createElement('div');
        err.className = ERR_CLS;
        var hintEl = null;
        if (hint !== '') {
            hintEl = doc.createElement('div');
            hintEl.className = 'gtsys-fd-hint';
            hintEl.textContent = hint;
        }

        var anchor = input;
        [drop, box, err, hintEl].forEach(function (el) {
            if (!el) { return; }
            if (anchor.nextSibling) { anchor.parentNode.insertBefore(el, anchor.nextSibling); }
            else { anchor.parentNode.appendChild(el); }
            anchor = el;
        });

        input._gtsysFdDrop = drop;
        input._gtsysFdBox = box;
        input._gtsysFdErr = err;

        // 点击 / 键盘
        drop.addEventListener('click', function () { input.click(); }, false);
        drop.addEventListener('keydown', function (e) {
            var k = e.key || '';
            if (k === 'Enter' || k === ' ' || k === 'Spacebar') {
                e.preventDefault();
                input.click();
            }
        }, false);

        // 拖拽
        drop.addEventListener('dragover', function (e) {
            e.preventDefault();                    // 不阻止默认行为，浏览器会直接打开该文件
            drop.className = DROP_CLS + ' is-over';
        }, false);
        ['dragenter'].forEach(function (ev) {
            drop.addEventListener(ev, function (e) { e.preventDefault(); drop.className = DROP_CLS + ' is-over'; }, false);
        });
        ['dragleave', 'dragend'].forEach(function (ev) {
            drop.addEventListener(ev, function (e) { e.preventDefault(); drop.className = DROP_CLS; }, false);
        });
        drop.addEventListener('drop', function (e) {
            e.preventDefault();
            drop.className = DROP_CLS;
            var dt = e.dataTransfer;
            if (dt && dt.files && dt.files.length) { accept(input, dt.files); }
        }, false);

        // 卡片按钮
        box.addEventListener('click', function (e) {
            var t = e.target || {};
            var act = t.getAttribute ? t.getAttribute('data-fd-act') : null;
            if (act === 'pick') { input.click(); }
            if (act === 'remove') { clearInput(input); }
        }, false);

        // 原生 change：用户从系统文件框选择，或页面程序化赋值 —— 同样过一遍校验
        // （accept 属性在系统框里可被"所有文件"绕过；不合格就清空并提示，避免页面拿到不该上传的文件）
        input.addEventListener('change', function () {
            if (input.files && input.files.length) {
                accept(input, input.files, true);
            } else {
                paint(input);
            }
        }, false);

        paint(input);
        return true;
    }

    function init(scope) {
        var doc = (scope && scope.nodeType === 9) ? scope : (scope && scope.ownerDocument) || root.document;
        if (!doc || typeof doc.querySelectorAll !== 'function') { return 0; }
        var nodes = doc.querySelectorAll(SEL);
        var n = 0;
        for (var i = 0; i < nodes.length; i++) { if (enhance(nodes[i])) { n++; } }
        return n;
    }

    function ready(fn) {
        var doc = root.document;
        if (!doc) { return; }
        if (doc.readyState === 'loading' && typeof doc.addEventListener === 'function') {
            doc.addEventListener('DOMContentLoaded', fn, false);
        } else {
            fn();
        }
    }

    var api = {
        init: init,
        enhance: enhance,
        /** 动态插入控件后调用：refresh() 或 refresh(容器元素) */
        refresh: function (scope) { return init(scope); },
        clear: clearInput,
        DROP_CLS: DROP_CLS,
        BOX_CLS: BOX_CLS,
        ERR_CLS: ERR_CLS,
        STYLE_ID: STYLE_ID,
        VERSION: '1.0.0'
    };
    root.gtsysFileDrop = api;

    ready(function () {
        try { init(root.document); } catch (e) { /* 单页异常不影响其它脚本 */ }
    });
})(typeof window !== 'undefined' ? window : this);
