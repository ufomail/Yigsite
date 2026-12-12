/*!
 * 艺个站 Yigsite · 后台外壳脚本（原创 MIT，yig 皮肤专用）
 * ----------------------------------------------------------------------------
 * 作用：一个文件等价实现历史 H+ 皮肤里「侧边栏外壳（hplus.js）+ 多标签页（contabs.js）」
 *       的运行时能力，自有版权，可随开源版分发；不包含任何 H+ 专有代码。
 *
 * 设计约定（HTML 结构不改，只认这些类名 / id）：
 *   侧栏：#side-menu（metisMenu）、.navbar-minimalize（汉堡）、.nav-close（手机端关闭叉）
 *   顶栏：.J_menuTabs（标签条）、.page-tabs-content（标签容器）、
 *         .J_tabLeft/.J_tabRight（左右滚动）、.navbar-right
 *   内容：.J_mainContent 内多个 .J_iframe（按 data-id 切换显示）
 *   菜单：.J_menuItem / a[name=tabMenuItem]（叶子入口，data-open-mode=dialog 走 layer 弹窗）
 *
 * 依赖：jQuery、metisMenu、bootstrap(collapse)、slimScroll、layer（均为 MIT 组件，页面已先加载）。
 * 窄屏（≤768px）抽屉开合交给 gtsys-mobile.js；本文件只保留桌面端 mini-navbar 行为。
 *
 * @author guangtui
 */
(function ($) {
    'use strict';

    if (!$) {
        // 没有 jQuery 时无法工作（页面插件链异常），静默退出，不抛错打断页面
        return;
    }

    /* =====================================================================
     * 0. 常量与小工具
     * ===================================================================== */

    // 多标签页上限：超过先淘汰最旧的非当前标签（低内存客户机防 iframe 堆积）
    var MAX_TABS = 6;

    function storageOk() {
        try {
            return ('localStorage' in window) && window.localStorage !== null;
        } catch (e) {
            return false;
        }
    }

    // URL 归一化：仅保留路径（去协议/域名/.html 后缀/查询串/尾部斜杠，统一小写），
    // 用于「侧栏 href」与「标签 data-id」写法不一致时仍能对上
    function normalizeUrl(u) {
        var a;
        try {
            a = document.createElement('a');
            a.href = u;
        } catch (e) {
            return String(u).toLowerCase();
        }
        var p = (a.pathname || '').toLowerCase();
        p = p.replace(/\.html$/, '').replace(/\/+$/, '');
        return p || '/';
    }

    /* =====================================================================
     * 1. 侧边栏外壳（等价 hplus.js 的必要子集）
     * ===================================================================== */

    // 收起/展开时的过渡动画（用类切换 + requestAnimationFrame，避免直接操作 display 闪烁）
    function smoothlyMenu() {
        var $body = $('body');
        var $side = $('#side-menu');
        if (!$body.hasClass('mini-navbar')) {
            // 展开：先隐藏再淡入
            $side.hide();
            window.setTimeout(function () { $side.fadeIn(220); }, 60);
        } else {
            // 收起（固定侧栏场景）
            $side.hide();
            window.setTimeout(function () { $side.fadeIn(180); }, 120);
        }
    }

    // 切换桌面端折叠；手机端转交 gtsys-mobile
    function toggleNavbar() {
        if (window.gtsysMobile && typeof window.gtsysMobile.isPhone === 'function' && window.gtsysMobile.isPhone()) {
            window.gtsysMobile.toggleDrawer();
            return;
        }
        $('body').toggleClass('mini-navbar');
        smoothlyMenu();
    }

    // 清掉侧栏所有选中标记
    function clearTabMenuItem() {
        $('#side-menu a.tab-menu-selected').removeClass('tab-menu-selected');
    }

    /**
     * 高亮左侧菜单中与指定 URL（当前标签）对应的项，并展开其祖先分组。
     * 暴露为全局 highLightMenuItem（多标签页切换/关闭时调用，名字沿用历史契约）。
     */
    function highLightMenuItem(hrefVal) {
        clearTabMenuItem();
        var target = normalizeUrl(hrefVal);
        var $hit = null;

        $('#side-menu a.J_menuItem, #side-menu a[name="tabMenuItem"]').each(function () {
            if (normalizeUrl(this.href) === target) {
                $hit = $(this);
                return false;
            }
        });
        if (!$hit || !$hit.length) {
            $hit = $('a[href="' + $.escapeSelector ? $.escapeSelector(hrefVal) : hrefVal + '"]').first();
        }
        if (!$hit || !$hit.length) {
            return;
        }
        $hit.addClass('tab-menu-selected');

        var $li = $hit.closest('#side-menu li');
        if (!$li.length) {
            return;
        }
        // 同级去激活并收起子菜单
        $li.siblings('li').removeClass('active').children('ul.in').collapse('hide');
        // 目标项与各级祖先进激活态、展开分组（走 bootstrap collapse，与 metisMenu 状态一致）
        $li.addClass('active');
        $li.parents('#side-menu li').each(function () {
            $(this).addClass('active')
                .siblings('li').removeClass('active').children('ul.in').collapse('hide');
            $(this).children('ul').collapse('show');
        });
    }

    // 暴露给历史代码 / contabs 等价逻辑调用
    window.highLightMenuItem = highLightMenuItem;
    window.NavToggle = toggleNavbar;
    window.clearTabMenuItem = clearTabMenuItem;

    // 全屏（历史 fullScreen() 被内联 onclick 调用）
    function fullScreen() {
        var el = document.documentElement;
        if (el.requestFullscreen) { el.requestFullscreen(); }
        else if (el.msRequestFullscreen) { el.msRequestFullscreen(); }
        else if (el.mozRequestFullScreen) { el.mozRequestFullScreen(); }
        else if (el.webkitRequestFullscreen) { el.webkitRequestFullscreen(); }
    }
    function exitFullscreen() {
        if (document.exitFullscreen) { document.exitFullscreen(); }
        else if (document.msExitFullscreen) { document.msExitFullscreen(); }
        else if (document.mozCancelFullScreen) { document.mozCancelFullScreen(); }
        else if (document.webkitExitFullscreen) { document.webkitExitFullscreen(); }
    }
    window.fullScreen = fullScreen;
    window.exitFullscreen = exitFullscreen;

    /* =====================================================================
     * 2. 多标签页（等价 contabs.js，标签 / iframe 同一套 data-id 契约）
     * ===================================================================== */

    // 标签条可视宽度（顶栏多标签容器内容宽度）
    function visibleWidth() {
        var $nav = $('.gt-topbar .J_menuTabs');
        if (!$nav.length) { $nav = $('.J_menuTabs').first(); }
        return $nav.length ? $nav.width() : 0;
    }

    function sumWidth($els) {
        var w = 0;
        $els.each(function () { w += $(this).outerWidth(true); });
        return w;
    }

    // 把标签条滚动到指定标签可见
    function scrollToTab($el) {
        if (!$el || !$el.length) { return; }
        var marginLeft = sumWidth($el.prevAll());
        var marginRight = sumWidth($el.nextAll());
        var vw = visibleWidth();
        var selfW = $el.outerWidth(true) || 0;
        var nextW = ($el.next().outerWidth(true)) || 0;
        var prevW = ($el.prev().outerWidth(true)) || 0;
        var $strip = $('.page-tabs-content');
        var scrollVal = 0;

        if ($strip.outerWidth() < vw) {
            scrollVal = 0;
        } else if (marginRight <= vw - selfW - nextW) {
            scrollVal = marginLeft;
        } else if (marginLeft > vw - selfW - prevW) {
            scrollVal = marginLeft - prevW;
        }
        $strip.stop(true).animate({ marginLeft: -scrollVal + 'px' }, 180);
    }

    function scrollTabLeft() {
        var $strip = $('.page-tabs-content');
        var marginLeftVal = Math.abs(parseInt($strip.css('margin-left'), 10) || 0);
        var vw = visibleWidth();
        if ($strip.width() < vw) { return; }
        var $tab = $('.J_menuTab:first');
        var offset = 0;
        while ($tab.length && (offset + $tab.outerWidth(true)) <= marginLeftVal) {
            offset += $tab.outerWidth(true);
            $tab = $tab.next();
        }
        var scrollVal = 0;
        if (sumWidth($tab.prevAll()) > vw) {
            offset = 0;
            while ($tab.prev().length && (offset + $tab.outerWidth(true)) < vw) {
                offset += $tab.outerWidth(true);
                $tab = $tab.prev();
            }
            scrollVal = sumWidth($tab.prevAll());
        }
        $strip.stop(true).animate({ marginLeft: -scrollVal + 'px' }, 180);
    }

    function scrollTabRight() {
        var $strip = $('.page-tabs-content');
        var marginLeftVal = Math.abs(parseInt($strip.css('margin-left'), 10) || 0);
        var vw = visibleWidth();
        if ($strip.width() < vw) { return; }
        var $tab = $('.J_menuTab:first');
        var offset = 0;
        while ($tab.length && (offset + $tab.outerWidth(true)) <= marginLeftVal) {
            offset += $tab.outerWidth(true);
            $tab = $tab.next();
        }
        offset = 0;
        while ($tab.length && (offset + $tab.outerWidth(true)) < vw) {
            offset += $tab.outerWidth(true);
            $tab = $tab.next();
        }
        var scrollVal = sumWidth($tab.prevAll());
        if (scrollVal > 0) {
            $strip.stop(true).animate({ marginLeft: -scrollVal + 'px' }, 180);
        }
    }

    // 超上限时淘汰最旧的非当前标签（复用关闭流程，连带删 iframe 释放内存）
    function evictOldestTab() {
        var closed = 0;
        var guard = 0;
        while ($('.J_menuTab').length >= MAX_TABS && guard < MAX_TABS + 2) {
            guard++;
            var $victim = $('.J_menuTab').not('.active').first();
            if (!$victim.length) { break; }
            var before = $('.J_menuTab').length;
            $victim.find('i.fa-times-circle').trigger('click');
            if ($('.J_menuTab').length >= before) { break; }
            closed++;
        }
        if (closed && window.console && console.info) {
            console.info('[艺个站后台] 已自动关闭 ' + closed + ' 个最旧标签（上限 ' + MAX_TABS + '）');
        }
    }

    // 切换到某个已存在的标签 + 对应 iframe
    function activateExisting(url) {
        var done = false;
        $('.J_menuTab').each(function () {
            if ($(this).data('id') == url) {
                if (!$(this).hasClass('active')) {
                    $(this).addClass('active').siblings('.J_menuTab').removeClass('active');
                    scrollToTab($(this));
                    $('.J_mainContent .J_iframe').each(function () {
                        if ($(this).data('id') == url) {
                            $(this).show().siblings('.J_iframe').hide();
                            return false;
                        }
                    });
                }
                highLightMenuItem(url);
                done = true;
                return false;
            }
        });
        return done;
    }

    // 点击侧栏叶子菜单
    function onMenuItem() {
        var url = $(this).attr('href');
        var index = $(this).data('index');
        var name = $.trim($(this).text());
        if (url === undefined || $.trim(url).length === 0) {
            return false;
        }

        // 弹窗形态：dialog[:宽,高]: 前缀已由后端解析为 data-* 属性
        if ($(this).attr('data-open-mode') === 'dialog') {
            var dw = $(this).attr('data-dialog-width') || '900px';
            var dh = $(this).attr('data-dialog-height') || '100%';
            if (window.layer && layer.open) {
                layer.open({ type: 2, title: name, content: url, area: [dw, dh], maxmin: true });
            } else {
                window.open(url);
            }
            return false;
        }

        if (activateExisting(url)) {
            return false;
        }

        // 新建标签
        evictOldestTab();
        var tab = '<li data-id="' + url + '" class="active J_menuTab"><a class="top-menu">' +
            name + ' <i class="fa fa-times-circle"></i></a></li>';
        $('.J_menuTab').removeClass('active');

        var frame = '<iframe class="J_iframe" name="iframe' + index + '" width="100%" height="100%" ' +
            'src="' + url + '" frameborder="0" data-id="' + url + '" seamless></iframe>';
        $('.J_mainContent').find('iframe.J_iframe').hide().parents('.J_mainContent').append(frame);

        $('.J_menuTabs .page-tabs-content').append(tab);
        scrollToTab($('.J_menuTab.active'));
        highLightMenuItem(url);
        return false;
    }

    // 关闭单个标签（点 ×）
    function closeTab() {
        var $tab = $(this).parents('.J_menuTab');
        var closeId = $tab.data('id');
        var currentWidth = $tab.width();

        if (!$tab.hasClass('active')) {
            // 关的是非当前标签：直接移除
            $tab.remove();
            $('.J_mainContent .J_iframe').each(function () {
                if ($(this).data('id') == closeId) { $(this).remove(); return false; }
            });
            scrollToTab($('.J_menuTab.active'));
            return false;
        }

        // 关的是当前标签：优先激活右侧，否则左侧
        var $next = $tab.next('.J_menuTab').eq(0);
        var $prev = $tab.prev('.J_menuTab').last();
        var $target = $next.length ? $next : ($prev.length ? $prev : $());

        if ($target.length) {
            var activeId = $target.data('id');
            $target.addClass('active');
            $('.J_mainContent .J_iframe').each(function () {
                if ($(this).data('id') == activeId) {
                    $(this).show().siblings('.J_iframe').hide();
                    return false;
                }
            });
            if ($next.length) {
                var marginLeftVal = parseInt($('.page-tabs-content').css('margin-left'), 10) || 0;
                if (marginLeftVal < 0) {
                    $('.page-tabs-content').stop(true).animate({
                        marginLeft: (marginLeftVal + currentWidth) + 'px'
                    }, 180);
                }
            }
            highLightMenuItem(activeId);
        }

        $tab.remove();
        $('.J_mainContent .J_iframe').each(function () {
            if ($(this).data('id') == closeId) { $(this).remove(); return false; }
        });
        return false;
    }

    function closeOtherTabs() {
        $('.page-tabs-content').children('[data-id]').not(':first').not('.active').each(function () {
            $('.J_iframe[data-id="' + $(this).data('id') + '"]').remove();
            $(this).remove();
        });
        $('.page-tabs-content').css('margin-left', '0');
    }

    function closeAllTabs() {
        $('.page-tabs-content').children('[data-id]').not(':first').each(function () {
            $('.J_iframe[data-id="' + $(this).data('id') + '"]').remove();
            $(this).remove();
        });
        $('.page-tabs-content').children('[data-id]:first').each(function () {
            $('.J_iframe[data-id="' + $(this).data('id') + '"]').show();
            $(this).addClass('active');
        });
        $('.page-tabs-content').css('margin-left', '0');
    }

    // 点标签条切换 iframe
    function onActiveTab() {
        if ($(this).hasClass('active')) { return; }
        var id = $(this).data('id');
        highLightMenuItem(id);
        $('.J_mainContent .J_iframe').each(function () {
            if ($(this).data('id') == id) {
                $(this).show().siblings('.J_iframe').hide();
                return false;
            }
        });
        $(this).addClass('active').siblings('.J_menuTab').removeClass('active');
        scrollToTab($(this));
    }

    // 把顶栏左右固定区宽度写进 CSS 变量，供皮肤 CSS 让位/裁切（替代 contabs 的同名能力）
    function syncTopbarMetrics() {
        var $nav = $('.gt-topbar .J_menuTabs');
        if (!$nav.length) { return; }
        var root = document.documentElement;
        var $left = $nav.children('.navbar-top-links').not('.page-tabs-content').first();
        if ($left.length) {
            root.style.setProperty('--gt-topbar-left-w', Math.ceil($left.outerWidth(true) || 0) + 'px');
        }
        var $right = $('.gt-topbar .nav.navbar-top-links.navbar-right').first();
        if ($right.length) {
            root.style.setProperty('--gt-topbar-right-w', Math.ceil($right.outerWidth(true) || 0) + 'px');
        }
    }

    /* =====================================================================
     * 3. 初始化
     * ===================================================================== */

    $(function () {
        // 3.1 侧栏菜单插件
        if ($.fn.metisMenu) {
            $('#side-menu').metisMenu();
        }
        // 侧栏 slimScroll（存在该插件时）
        if ($.fn.slimScroll) {
            $('.sidebar-collapse').slimScroll({ height: '100%', railOpacity: 0.9, alwaysVisible: false });
        }
        // 右侧主题/工具抽屉（_theme.html 里的 #right-sidebar）
        $('.right-sidebar-toggle').on('click', function () {
            $('#right-sidebar').toggleClass('sidebar-open');
        });

        // 3.2 汉堡 / 关闭叉
        $('.navbar-minimalize').on('click', toggleNavbar);
        $('.nav-close').on('click', function () {
            if (window.gtsysMobile && typeof window.gtsysMobile.isPhone === 'function' && window.gtsysMobile.isPhone()) {
                window.gtsysMobile.closeDrawer();
                return;
            }
            toggleNavbar();
        });

        // 3.2.1 顶部用户菜单悬停展开（等价历史 dropdownHover：data-hover="dropdown"）。
        //   触摸设备不绑（交给点击）；鼠标进入加 .open，移出延时收起。
        if (!('ontouchstart' in document)) {
            $(document).on('mouseenter.yignav', '[data-hover="dropdown"]', function () {
                var $this = $(this);
                clearTimeout($this.data('yigHoverTimer'));
                $this.parent().addClass('open');
            }).on('mouseleave.yignav', '[data-hover="dropdown"]', function () {
                var $this = $(this);
                var timer = setTimeout(function () {
                    $this.parent().removeClass('open');
                }, 200);
                $this.data('yigHoverTimer', timer);
            });
        }

        // 3.3 折叠状态记忆
        if (storageOk() && localStorage.getItem('collapse_menu') === 'on') {
            if (!$('body').hasClass('body-small')) {
                $('body').addClass('mini-navbar');
            }
        }

        // 3.4 窄屏自动收起；放回宽屏时撤销自动收起（用户手动收起的保留）
        $(window).on('load resize', function () {
            var $body = $('body');
            if ($(window).width() < 769) {
                $body.addClass('mini-navbar');
            } else if ($body.hasClass('mini-navbar') &&
                (!storageOk() || localStorage.getItem('collapse_menu') !== 'on')) {
                $body.removeClass('mini-navbar');
                $('.navbar-static-side, #side-menu').removeAttr('style');
            }
        });

        // iOS：内容区开启纵向滚动兼容
        if (/(iPhone|iPad|iPod|iOS)/i.test(navigator.userAgent)) {
            $('#content-main').css('overflow-y', 'auto');
        }

        // 3.5 给菜单项编 data-index，并绑定点击
        $('.J_menuItem').each(function (index) {
            if (!$(this).attr('data-index')) {
                $(this).attr('data-index', index);
            }
        });
        $('.J_menuItem').on('click', onMenuItem);

        // 3.6 标签条事件
        $('.J_menuTabs').on('click', '.J_menuTab i', closeTab);
        $('.J_menuTabs').on('click', '.J_menuTab', onActiveTab);
        $('.J_menuTabs').on('dblclick', '.J_menuTab', function () {
            // 双击标签：刷新对应 iframe（直接重置 src）
            var $f = $('.J_iframe[data-id="' + $(this).data('id') + '"]');
            var src = $f.attr('src');
            if (src) { $f.attr('src', src); }
        });
        $('.J_tabLeft').on('click', scrollTabLeft);
        $('.J_tabRight').on('click', scrollTabRight);
        $('.J_tabCloseOther').on('click', closeOtherTabs);
        $('.J_tabCloseAll').on('click', closeAllTabs);
        $('#fullScreen').on('click', fullScreen);
        $('#exitFullScreen').on('click', exitFullscreen);

        // 3.7 顶栏宽度量测
        syncTopbarMetrics();
        $(window).on('resize', syncTopbarMetrics);
        if (window.ResizeObserver) {
            var ro = new ResizeObserver(syncTopbarMetrics);
            $(
                '.gt-topbar .J_menuTabs > .navbar-top-links:not(.page-tabs-content),' +
                '.gt-topbar .nav.navbar-top-links.navbar-right'
            ).each(function () {
                try { ro.observe(this); } catch (e) { /* 旧内核忽略 */ }
            });
        }
    });

})(window.jQuery);
