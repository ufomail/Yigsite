/**
 * gtsys 动作说明区（使用帮助）可关闭层（2026-09-30 新增）
 *
 * 需求：列表/表单页顶部的**说明区**（`cd_action.note` 生成期落进视图骨架的 `.gtsys-action-note`，
 * `alert alert-info`）可以关掉，免得每页都占一块高度。
 *
 * 为什么做成**运行时 DOM 层**（与 `gtsys-search-collapse.js` / `gtsys-chart-collapse.js` 同源决策）：
 *   说明区外壳只有一处实现（`template/gen/{admin,layadmin}/view/fragment/action_note.php`），却出现在
 *   50+ 个产物里（sys / layadmin / admin 三段的列表页、表单页、详情页）。把关闭按钮写进片段 → 这些页面
 *   全部要 `gen view --force` 重生成、`gen check` 报陈旧；而"可关闭"是**纯视觉行为**（不改 note 内容、
 *   不改生成口径、不影响提交），放 DOM 层即可一次覆盖三段与全部存量页面：零元数据、零视图重生成。
 *
 * 状态记忆（与看板折叠层同口径，但**用内容指纹而不是简单开关**）：
 *   · 按**菜单**存 `localStorage['gtsys.note.<menuId>']`（`data-menu-id` 取不到时退化为
 *     `gtsys.note.path:<pathname>`），值是**已关闭说明的指纹列表**（逗号分隔，FNV-1a 32 位 + 长度）；
 *   · 进页面时算当前说明的指纹，命中"已关闭列表"→ 直接隐藏；不命中（含说明被改过）→ 照常显示。
 *   这样"关掉后别再烦我"与"说明更新了要让我看见"两个诉求同时成立 —— 单纯记一个布尔开关会让
 *   改过 note 的页面永远看不到新说明（本层刻意不用布尔）。
 *
 * 与说明区渲染的分工：本层**只加一个关闭按钮 + 切 `display`**，不动 `{$note}` 文本、不动片段模板，
 * 故 `ActionNoteHelpTest`（片段契约）与 `action-note-help-smoke.js`（备注渲染冒烟）都不受影响。
 * 关闭按钮用真实文本 `×`（不依赖 font-awesome，layadmin 段图标字体未必在），`type="button"`
 * 避免落在表单里被当成提交按钮。
 *
 * 加载：两段 `_container`（admin 蓝图 / admin 实例 / sys / layadmin 蓝图 / layadmin 实例）各引一份；
 *       文件不依赖 jQuery / layui / gtsys 命名空间（纯 DOM + ES5），两段都能安全加载。
 *
 * 对外 API（Node 单测直接 require 纯函数部分）：
 *   gtsysNoteDismiss.fingerprint(text)           说明指纹（纯）
 *   gtsysNoteDismiss.stateKey(menuId, path)      记忆键（纯）
 *   gtsysNoteDismiss.parseStored(raw)            解析已关闭指纹列表（纯）
 *   gtsysNoteDismiss.shouldHide(fp, raw)         本次是否该隐藏（纯）
 *   gtsysNoteDismiss.appendStored(raw, fp)       把指纹并入已关闭列表（纯，去重 + 截断）
 *   gtsysNoteDismiss.close(note, fp, key)        关闭一条说明并记指纹
 *   gtsysNoteDismiss.init(doc)                   注入按钮并接线（返回是否接管）
 *   gtsysNoteDismiss.boot(doc)                   按 `.gtsys-action-note` 自动接管（幂等）
 *
 * 作者：guangtui
 */
(function (root, factory) {
    'use strict';
    var api = factory(root);
    if (typeof module === 'object' && module.exports) {
        module.exports = api;               // Node 沙箱单测（tests/js/gtsys-note-dismiss-test.js）
    }
    if (root) {
        root.gtsysNoteDismiss = api;
    }
})(typeof window !== 'undefined' ? window : (typeof globalThis !== 'undefined' ? globalThis : null), function (root) {
    'use strict';

    /** 说明区选择器（与 fragment/action_note.php 的类名契约同源） */
    var NOTE_SEL = '.gtsys-action-note';
    /** 关闭按钮类名 / "已接管"标记类名 */
    var BTN_CLS = 'gtsys-note-close';
    var MARK_CLS = 'gtsys-note-closable';
    /** 注入样式块 id（只注入一次） */
    var STYLE_ID = 'gtNoteDismissStyle';
    /** 记忆键前缀（localStorage；值是"已关闭说明的指纹列表"） */
    var KEY_PREFIX = 'gtsys.note.';
    /** 已关闭列表最多记多少条（防键值无限增长；超出丢最早的） */
    var KEEP_MAX = 20;

    // ================================================================
    // 纯逻辑（Node 单测覆盖）
    // ================================================================

    /**
     * 说明文本指纹（FNV-1a 32 位 + 归一化后长度）
     *
     * 归一化：所有空白折叠成一个空格再 trim —— 生成产物里 note 的换行/缩进随骨架变，不能让
     * "只是重新生成了一次"就被当成"说明变了"（会白弹一次）；长度拼在后面进一步降碰撞概率。
     */
    function fingerprint(text) {
        var s = String(text === null || text === undefined ? '' : text).replace(/\s+/g, ' ').trim();
        var h = 0x811c9dc5;
        for (var i = 0; i < s.length; i++) {
            h ^= s.charCodeAt(i);
            // FNV 质数 16777619 的移位展开（ES5 无 Math.imul）：>>> 0 保持 32 位无符号
            h = (h + ((h << 1) + (h << 4) + (h << 7) + (h << 8) + (h << 24))) >>> 0;
        }
        return ('0000000' + h.toString(16)).slice(-8) + ':' + s.length;
    }

    /** 记忆键：优先按菜单，取不到菜单 id 时退化为路径（一页一个状态，不串台） */
    function stateKey(menuId, path) {
        var id = String(menuId === null || menuId === undefined ? '' : menuId).trim();
        if (id !== '') { return KEY_PREFIX + id; }
        return KEY_PREFIX + 'path:' + String(path || '').replace(/[?#].*$/, '');
    }

    /** 解析已关闭指纹列表（脏值 / 空值一律当"没关过"） */
    function parseStored(raw) {
        if (raw === null || raw === undefined) { return []; }
        var parts = String(raw).split(',');
        var out = [];
        for (var i = 0; i < parts.length; i++) {
            var p = parts[i].replace(/^\s+|\s+$/g, '');
            if (p !== '') { out.push(p); }
        }
        return out;
    }

    /** 本次是否该隐藏：当前说明的指纹在"已关闭列表"里 → 是 */
    function shouldHide(fp, raw) {
        var list = parseStored(raw);
        for (var i = 0; i < list.length; i++) {
            if (list[i] === fp) { return true; }
        }
        return false;
    }

    /** 把指纹并入已关闭列表（去重、保序、截断到最近 KEEP_MAX 条） */
    function appendStored(raw, fp) {
        var list = parseStored(raw);
        var out = [];
        for (var i = 0; i < list.length; i++) {
            if (list[i] !== fp) { out.push(list[i]); }
        }
        out.push(fp);
        if (out.length > KEEP_MAX) { out = out.slice(out.length - KEEP_MAX); }
        return out.join(',');
    }

    /** 界面词条：命中 window.GTSYS_LANG 用词条，否则回退中文（与搜索栏/看板折叠层同口径） */
    function langText(key, fallback) {
        var pack = root.GTSYS_LANG;
        if (pack && typeof pack === 'object' && typeof pack[key] === 'string' && pack[key] !== '') {
            return pack[key];
        }
        return fallback;
    }

    // ================================================================
    // DOM 层
    // ================================================================

    /**
     * 注入样式（框架无关：不借 Bootstrap 的 alert-dismissible / close 类，两段都只认自己的类名）
     *
     * 尺寸口径（2026-09-30 用户反馈"关闭图标太小"后调大）：
     *   · 按钮 **28×28**、字形 **20px**（原 16px 且无尺寸约束，实际热区只有约 20×16）；
     *   · `top:50% + margin-top:-14px` 垂直居中 —— 说明区换行（多行）时按钮不会再"贴在第一行顶部"；
     *   · hover 给浅底 + 全不透明（可点感），`:focus-visible` 描边（键盘可达）；
     *   · 说明区右侧留白同步加到 42px，避免文字被按钮压住。
     */
    function ensureStyle(doc) {
        if (!doc || typeof doc.getElementById !== 'function' || doc.getElementById(STYLE_ID)) { return; }
        if (typeof doc.createElement !== 'function') { return; }
        var st = doc.createElement('style');
        st.id = STYLE_ID;
        st.type = 'text/css';
        // ⚠ `NOTE_SEL` 自带前导点（'.gtsys-action-note'），拼接时**不能再补一个点**：
        //   曾写成 `'.' + NOTE_SEL + …` → 生成 `..gtsys-action-note…`，整条规则被浏览器**静默丢弃**
        //   （选择器非法不报错），于是说明区一直没有 position:relative、关闭按钮相对 body 定位。
        //   症状随定位值而变：`top:6px` 时"看着还行"，`top:50%` 时按钮直接跑到视口垂直中部
        //   （2026-09-30 用户报"关闭图标定位错了"）。守卫见 tests/js/gtsys-note-dismiss-test.js。
        var css = NOTE_SEL + '.' + MARK_CLS + '{position:relative;padding-right:42px;}'
            + '.' + BTN_CLS
            + '{position:absolute;top:50%;right:8px;margin-top:-14px;width:28px;height:28px;'
            + 'padding:0;border:0;border-radius:4px;background:none;cursor:pointer;color:inherit;'
            + 'opacity:.6;font-size:20px;line-height:28px;text-align:center;font-family:inherit;}'
            + '.' + BTN_CLS + ':hover{opacity:1;background:rgba(0,0,0,.07);}'
            + '.' + BTN_CLS + ':focus-visible{outline:2px solid currentColor;outline-offset:2px;}';
        if (typeof st.appendChild === 'function' && typeof doc.createTextNode === 'function') {
            st.appendChild(doc.createTextNode(css));
        }
        var head = doc.head || (typeof doc.getElementsByTagName === 'function' ? doc.getElementsByTagName('head')[0] : null)
            || doc.documentElement;
        if (head && typeof head.appendChild === 'function') { head.appendChild(st); }
    }

    /** 取菜单 id（列表/表单容器上的 data-menu-id；取不到则为空 → 回退路径记忆） */
    function menuIdOf(doc) {
        if (!doc || typeof doc.querySelector !== 'function') { return ''; }
        var el = doc.querySelector('[data-menu-id]');
        return el ? String(el.getAttribute('data-menu-id') || '') : '';
    }

    /** 读记忆（localStorage 不可用/被禁用时安全返回 null） */
    function readStored(key, win) {
        try {
            var w = win || root;
            return w.localStorage ? w.localStorage.getItem(key) : null;
        } catch (e) { return null; }
    }

    /** 写记忆（隐私模式/配额异常一律忽略，不影响本次关闭） */
    function writeStored(key, raw, win) {
        try {
            var w = win || root;
            if (w.localStorage) { w.localStorage.setItem(key, raw); }
        } catch (e) { /* 忽略 */ }
    }

    /** 隐藏一条说明（只切 display，不摘 DOM —— 保留原文便于 DevTools 复核与将来"恢复"扩展） */
    function hide(note) {
        if (note && note.style) { note.style.display = 'none'; }
    }

    /**
     * 关闭一条说明：隐藏 + 把它的指纹并入"已关闭列表"
     *
     * @param {Element} note 说明区元素
     * @param {string}  fp   该说明的指纹（关闭前算好，避免把按钮文案算进去）
     * @param {string}  key  记忆键
     */
    function close(note, fp, key) {
        hide(note);
        writeStored(key, appendStored(readStored(key, root), fp), root);
    }

    /**
     * 接管一个页面上的说明区（一页可能多条说明，各自独立关闭）
     *
     * @param {Document} doc
     * @return {boolean} 是否接管
     */
    function init(doc) {
        doc = doc || (root && root.document);
        if (!doc || typeof doc.querySelectorAll !== 'function') { return false; }
        if (doc.__gtsysNoteDismissBound) { return false; }
        var notes = doc.querySelectorAll(NOTE_SEL);
        if (!notes || !notes.length) { return false; }
        doc.__gtsysNoteDismissBound = true;
        ensureStyle(doc);

        var key = stateKey(menuIdOf(doc), (root && root.location) ? root.location.pathname : '');
        var raw = readStored(key, root);

        for (var i = 0; i < notes.length; i++) {
            (function (note) {
                // 指纹必须在**插入按钮之前**取：按钮的 × 也住在说明区里，晚了就算进指纹
                var fp = fingerprint(note.textContent || note.innerText || '');
                if (shouldHide(fp, raw)) { hide(note); return; }   // 关过（且内容没变）→ 本次直接隐藏

                var btn = doc.createElement('button');
                btn.type = 'button';                                // 表单页里防被当成提交按钮
                btn.className = BTN_CLS;
                btn.setAttribute('title', langText('ui_close', '关闭'));
                btn.setAttribute('aria-label', langText('ui_close', '关闭'));
                btn.innerHTML = '<span aria-hidden="true">&#215;</span>';
                btn.onclick = function () { close(note, fp, key); return false; };
                note.appendChild(btn);
                note.className = (note.className ? note.className + ' ' : '') + MARK_CLS;  // 触发定位/右内边距
            })(notes[i]);
        }
        return true;
    }

    /** DOM 就绪回调（脚本在外壳 head/body 加载，说明区此时可能尚未解析） */
    function ready(doc, fn) {
        if (!doc) { return; }
        if (doc.readyState === 'loading' && typeof doc.addEventListener === 'function') {
            doc.addEventListener('DOMContentLoaded', function () { fn(); }, false);
        } else {
            fn();
        }
    }

    /** 自动接管（无说明区时零动作） */
    function boot(doc) {
        try { return init(doc || (root && root.document)); } catch (e) { return false; }
    }

    var api = {
        NOTE_SEL: NOTE_SEL,
        BTN_CLS: BTN_CLS,
        MARK_CLS: MARK_CLS,
        STYLE_ID: STYLE_ID,
        KEY_PREFIX: KEY_PREFIX,
        KEEP_MAX: KEEP_MAX,
        fingerprint: fingerprint,
        stateKey: stateKey,
        parseStored: parseStored,
        shouldHide: shouldHide,
        appendStored: appendStored,
        langText: langText,
        menuIdOf: menuIdOf,
        readStored: readStored,
        writeStored: writeStored,
        ensureStyle: ensureStyle,
        hide: hide,
        close: close,
        init: init,
        boot: boot,
    };

    if (root && root.document) {
        ready(root.document, function () { boot(root.document); });
    }
    return api;
});
