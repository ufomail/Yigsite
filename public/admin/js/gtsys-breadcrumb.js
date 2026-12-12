/**
 * admin 面包屑（ADM-001，2026-11-25）
 *
 * 背景：内容页顶部直接是工具栏，多级菜单下用户不知道自己在哪（探针 A1 长期失败）。
 *
 * 数据源：父窗口侧栏 `#side-menu`（`view/common/_tab.html:5`）。内容页在 iframe 里，
 *        同源可读父文档，按 `a[href]` 匹配当前路径，再沿 `li` 冒泡取父级链。
 *
 * 三重门（缺一不动）：
 *   ① 非顶层（window.parent !== window）——外壳页自己不加；
 *   ② 同源可读（try/catch 访问父 document）；
 *   ③ 侧栏 `#side-menu` 存在（layadmin 用 layui 侧栏，天然跳过）。
 * 另：`window.name` 以 `layui-layer-iframe` 开头时跳过（弹窗内不要面包屑）。
 *
 * 父级容器（侧栏里 href="#" 的分组）渲染为纯文本不可点——避免"点了没反应"。
 */
(function () {
    'use strict';

    /** 纯文本（折叠空白） */
    function txt(el) {
        return el ? String(el.innerText || '').replace(/\s+/g, ' ').trim() : '';
    }

    /** 规范化路径：去掉协议+host、查询串、hash */
    function norm(href) {
        return String(href || '')
            .split('#')[0]
            .split('?')[0]
            .replace(/^https?:\/\/[^/]+/, '');
    }

    /** 从父窗口侧栏反查当前页的父级链；取不到返回 null */
    function buildTrail(pathname) {
        var doc;
        try {
            doc = window.parent.document;
        } catch (e) {
            return null; // 跨域：静默退出
        }
        var root = doc && doc.getElementById('side-menu');
        if (!root) return null;

        var target = norm(pathname);
        var hit = null;
        var links = root.querySelectorAll('a[href]');
        for (var i = 0; i < links.length; i++) {
            var h = norm(links[i].getAttribute('href'));
            if (h && h === target) { hit = links[i]; break; }
        }
        if (!hit) return null;

        var trail = [];
        var li = hit.closest ? hit.closest('li') : null;
        while (li) {
            var own = li.querySelector('a');
            var t = txt(own);
            if (t && trail.indexOf(t) < 0) trail.unshift(t);
            var parentLi = li.parentElement ? li.parentElement.closest('li') : null;
            li = parentLi;
        }
        return trail;
    }

    function render() {
        // 三重门
        if (window.parent === window) return;
        if (window.name && window.name.indexOf('layui-layer-iframe') === 0) return;
        if (document.querySelector('[data-gt-breadcrumb]')) return;

        var trail = buildTrail(location.pathname);
        if (!trail || trail.length < 2) return; // 只有一级（如工作台）不显示

        var wrapper = document.querySelector('.wrapper') || document.body;
        if (!wrapper) return;

        // ── 落点选择（2026-12-02 第二起用户反馈：「面包屑有问题」，截图里它被挤成一列竖排中文）──
        // 根因：站点条脚本（gtsys-site-scope.js）会把 `.wrapper` 改成 `display:flex` 的**一行**
        //       （类名 `gtsys-scope-host`，站点条在左、内容是右侧 flex:1 的 `.row`）。
        //       面包屑原本插在 `.wrapper` 的首位 → 变成这一行的 flex 项，被压成 min-content
        //       （实测 103px 宽、高 52px：中文没空格，按字换行 ⇒ 竖排），且位于站点条左侧，
        //       既读不成一句话，也和下面白卡片左缘差一截。
        // 处理：宿主是 flex 行时，把面包屑改插到**内容列**里（`.row > .col-*`，自带 15px 内边距，
        //       正好与白卡片左缘齐），不再是 flex 项，宽度自然铺满内容列。
        var host = wrapper;
        var inColumn = false;
        try {
            var isFlexRow = getComputedStyle(wrapper).display === 'flex';
            if (isFlexRow) {
                var col = wrapper.querySelector('.row > [class^="col-"], .row > [class*=" col-"]');
                if (col) {
                    host = col;
                    inColumn = true;
                } else {
                    var row = wrapper.querySelector('.row');
                    if (row) host = row;
                }
            }
        } catch (e) { /* getComputedStyle 不可用就退回旧行为 */ }

        var box = document.createElement('div');
        box.setAttribute('data-gt-breadcrumb', '1');
        // 2026-12-02 视觉对齐修复（用户截图反馈「面包屑和页面的对齐、排列有点问题」）：
        // ① 旧版自带 20px 左内边距，而内容区 `.wrapper-content` 已经是 15px →
        //    面包屑文字落在 35px，比白卡片（`.ibox`，left 15px）右缩 20px，
        //    跟卡片左缘、跟卡片内字段都不齐，读作「半吊子缩进」。现改为左右 0，
        //    与页面白卡片左缘对齐（内容区只有一个 15px 基准）。
        // ② 旧版只有 padding-top 10px、没有下间距，实测面包屑底边与卡片顶边
        //    间隙 = 0（30.8 + 15 = 45.8 = 卡片 top），像卡片外挂的一行；现下方留 12px。
        // ③ 旧版分隔符是行内 `<i>` 靠基线排，图标比文字偏上；现整条用 flex + gap，
        //    图标与文字垂直居中，间距统一 8px，不再用 margin 手调。
        // ④ 保留 flex-wrap：超长菜单名宁可换行也不横向溢出（375px 判据同旧版）。
        // ⑤ 内边距按落点补：`.wrapper` 与 `.col-*` 自带 15px 内边距（补 0 才与白卡片齐），
        //    只有落进 `.row`（负外边距 + 无内边距）时才补 15px。
        var padH = 0;
        if (host !== wrapper && !/(^|\s)col-/.test(String(host.className || ''))) {
            padH = 15;
        }
        box.style.cssText = 'display:flex;flex-wrap:wrap;align-items:center;gap:0 8px;' +
            'padding:0 ' + padH + 'px 12px;font-size:13px;line-height:20px;color:#8b9aa8;';
        box.innerHTML = trail.map(function (t, idx) {
            var last = idx === trail.length - 1;
            var sep = idx ? '<i class="fa fa-angle-right" style="color:#c9d3dd;font-size:14px;line-height:1;"></i>' : '';
            var style = last
                ? 'color:#2f4050;font-weight:600;line-height:20px;'
                : 'color:#8b9aa8;line-height:20px;';
            return sep + '<span style="' + style + '">' + t + '</span>';
        }).join('');

        host.insertBefore(box, host.firstChild);
        // 落在内容列里时，给它加一个标记类，便于样式层/排查时区分两种落点
        if (inColumn) box.className = 'gt-breadcrumb gt-breadcrumb--in-col';
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', render);
    } else {
        render();
    }
})();
