/**
 * CSS 片段编辑器增强（2026-11-30）
 * ============================================================================
 * 在原生 textarea 上叠一层高亮预览，保持提交字段/校验不变：
 *   · CSS 管理（#SiteCssInfoForm #content）
 *   · 主题样式编辑（textarea[data-css-editor]）
 * 另提供「去注释/空行」按钮，做保守精简，不动字符串和选择器。
 *
 * 不依赖 CodeMirror/Monaco，避免额外大体积静态资源；失败时静默回退原生 textarea。
 */
(function () {
    'use strict';

    var TOKEN_RE = /(\/\*[\s\S]*?\*\/)|("(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*')|(@[a-zA-Z-]+)|([\w-]+)(?=\s*:)|(-?\d+(?:\.\d+)?(?:px|em|rem|%|vh|vw|s|ms|deg)?)/g;

    function escapeHtml(str) {
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;');
    }

    function highlight(raw) {
        var out = '';
        var last = 0;
        var match;

        TOKEN_RE.lastIndex = 0;
        while ((match = TOKEN_RE.exec(raw)) !== null) {
            out += escapeHtml(raw.slice(last, match.index));
            var cls = 'tok-prop';
            if (match[1]) {
                cls = 'tok-comment';
            } else if (match[2]) {
                cls = 'tok-string';
            } else if (match[3]) {
                cls = 'tok-at';
            } else if (match[5]) {
                cls = 'tok-num';
            }
            out += '<span class="' + cls + '">' + escapeHtml(match[0]) + '</span>';
            last = TOKEN_RE.lastIndex;
        }

        return out + escapeHtml(raw.slice(last));
    }

    function simplify(raw) {
        return String(raw)
            .replace(/\/\*[\s\S]*?\*\//g, '')
            .split(/\r?\n/)
            .map(function (line) { return line.replace(/\s+$/g, ''); })
            .filter(function (line) { return line.trim() !== ''; })
            .join('\n');
    }

    function openPreview(css) {
        var mask = document.createElement('div');
        mask.className = 'gtsys-css-preview-mask';

        var box = document.createElement('div');
        box.className = 'gtsys-css-preview-box';

        var head = document.createElement('div');
        head.className = 'gtsys-css-preview-head';
        head.textContent = 'CSS 预览（示例内容，不保存）';

        var close = document.createElement('button');
        close.type = 'button';
        close.className = 'btn btn-default btn-xs';
        close.textContent = '关闭';
        close.addEventListener('click', function () {
            document.body.removeChild(mask);
        });

        var frame = document.createElement('iframe');
        frame.className = 'gtsys-css-preview-frame';
        frame.setAttribute('title', 'CSS 预览');
        frame.srcdoc = '<!doctype html><html><head><meta charset="utf-8">'
            + '<link rel="stylesheet" href="/static/site/css/tokens.css">'
            + '<style>' + css + '</style></head><body class="site-body site-theme-default">'
            + '<header class="site-header"><div class="site-container"><strong>站点标题</strong></div></header>'
            + '<main class="site-main"><section class="site-hero"><div class="site-container">'
            + '<h1>标题预览</h1><p>这是正文示例。修改左侧 CSS 后点「预览」查看效果。</p>'
            + '<button type="button" class="site-btn site-btn--primary">主要按钮</button> '
            + '<button type="button" class="site-btn site-btn--outline">次要按钮</button>'
            + '</div></section><section class="site-section"><div class="site-container">'
            + '<h2>区块标题</h2><p>卡片/按钮/标题会跟随站点 tokens 与当前 CSS。</p>'
            + '</div></section></main>'
            + '<footer class="site-footer"><div class="site-container">页脚示例</div></footer>'
            + '</body></html>';

        head.appendChild(close);
        box.appendChild(head);
        box.appendChild(frame);
        mask.appendChild(box);
        mask.addEventListener('click', function (event) {
            if (event.target === mask) {
                document.body.removeChild(mask);
            }
        });
        document.body.appendChild(mask);
    }

    function init(textarea) {
        if (!textarea || textarea.dataset.cssEditorReady === '1') {
            return;
        }
        textarea.dataset.cssEditorReady = '1';

        var stage = document.createElement('div');
        stage.className = 'gtsys-css-stage';

        var pre = document.createElement('pre');
        pre.className = 'gtsys-css-highlight';
        pre.setAttribute('aria-hidden', 'true');
        var code = document.createElement('code');
        pre.appendChild(code);

        var parent = textarea.parentNode;
        parent.insertBefore(stage, textarea);
        stage.appendChild(pre);
        stage.appendChild(textarea);
        textarea.classList.add('gtsys-css-input');

        var toolbar = document.createElement('div');
        toolbar.className = 'gtsys-css-toolbar';
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'btn btn-default btn-xs';
        btn.textContent = '去注释/空行';
        btn.title = '只删注释与空行，不动选择器、字符串和属性值';
        btn.addEventListener('click', function () {
            textarea.value = simplify(textarea.value);
            textarea.dispatchEvent(new Event('input', { bubbles: true }));
        });
        toolbar.appendChild(btn);

        var previewBtn = document.createElement('button');
        previewBtn.type = 'button';
        previewBtn.className = 'btn btn-info btn-xs';
        previewBtn.style.marginLeft = '6px';
        previewBtn.textContent = '预览';
        previewBtn.title = '用当前 CSS 预览示例区块（不保存）';
        previewBtn.addEventListener('click', function () {
            openPreview(textarea.value || '');
        });
        toolbar.appendChild(previewBtn);
        parent.insertBefore(toolbar, stage);

        function sync() {
            code.innerHTML = highlight(textarea.value || '') + '\n';
            pre.scrollTop = textarea.scrollTop;
            pre.scrollLeft = textarea.scrollLeft;
        }

        textarea.addEventListener('input', sync);
        textarea.addEventListener('scroll', sync);
        textarea.addEventListener('change', sync);
        sync();
    }

    function boot() {
        var list = document.querySelectorAll('#SiteCssInfoForm #content, textarea[data-css-editor]');
        Array.prototype.forEach.call(list, init);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
