/**
 * API 调试台前端逻辑（2026-09-14）
 *
 * 两处页面共用同一份：
 *   ① sys 后台「API 调试台」：app/sys/view/apidebug/index.html，apiBase='/sys/Apidebug'，应用可切换
 *   ② api 应用骨架内置调试页：app/{应用}/view/debug/index.html（蓝图 app/sys/template/api/），
 *      apiBase='/{应用目录}/Debug'，应用固定（fixedApp=true）
 *
 * 依赖：jQuery（两处页面均已引入）；不依赖 $ax/Feng（api 应用无后台骨架脚本）。
 * 与后端约定：
 *   POST {apiBase}/apps       → {code:0,data:{apps:[...],enabled:bool}}
 *   POST {apiBase}/interfaces → {code:0,data:{app,groups:[{title,items:[...]}],total}}
 *     items[].doc = 控制器 `@api` 注释解析结果（「接口说明」Tab 数据源；无注释为 null）
 *   POST {apiBase}/send       → {code:0,data:{http_code,headers,body,size,elapsed_ms,mode,curl,parsed,notes,error}}
 *   POST {apiBase}/token      → {code:0,data:{token,payload,claim,expire_at}}
 * 统一失败语义：{code:1,msg:'…'}
 */
;(function ($) {
    'use strict';

    window.gtsys = window.gtsys || {};
    if (window.gtsys.apiDebug) {
        return;
    }

    var HISTORY_LIMIT = 20;
    // sessionStorage 键前缀（2026-09-14 复查修复：此前该标识符从未定义 → 读写 historyKey() 抛
    // ReferenceError 被 try/catch 静默吞掉，导致"会话内历史"实际从未落盘、刷新即空且不报错）
    var HISTORY_KEY = 'gtsys_apidebug_history';
    var state = {
        opts: null,
        selected: null,   // 当前选中的接口项（含 action_id / danger / params）
        lastCurl: '',
        history: []
    };

    // ------------------------------------------------------------
    // 基础工具
    // ------------------------------------------------------------

    function apiUrl(method) {
        return (state.opts.apiBase || '') + '/' + method;
    }

    /** 统一 POST（dataType=json；失败按 {code:1,msg} 语义回调）；返回 jqXHR 供调用方链式 .always */
    function post(method, data, onOk, onFail) {
        return $.ajax({
            url: apiUrl(method),
            type: 'POST',
            dataType: 'json',
            data: data || {},
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            success: function (res) {
                if (res && res.code === 0) {
                    if (onOk) { onOk(res.data); }
                } else {
                    if (onFail) { onFail((res && res.msg) ? res.msg : '请求失败'); }
                }
            },
            error: function (xhr, textStatus, err) {
                if (onFail) { onFail('HTTP ' + xhr.status + ' ' + (err || textStatus)); }
            }
        });
    }

    /** 在调试台根容器内查找元素（避免影响页面其它区域） */
    function el(sel) {
        return window.jQuery(state.opts.root).find(sel);
    }

    /** 去空格（不依赖 $.trim，兼容 jQuery 3.5+ 移除计划） */
    function trim(s) {
        return String(s === null || s === undefined ? '' : s).replace(/^\s+|\s+$/g, '');
    }

    function escapeHtml(s) {
        return String(s === null || s === undefined ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    function toast(msg) {
        // layer.msg 按 HTML 插入，而服务端错误消息可能回显用户输入（方法名/文件名）→ 前端也做一次转义兜底
        var safe = escapeHtml(msg);
        if (window.layer && layer.msg) {
            layer.msg(safe);
        } else {
            el('#adHint').text(msg);
        }
    }

    /** layui 表单/元素重渲染：动态改动 select / checkbox 后必须调用（非 layui 页面自动跳过） */
    function renderLayui() {
        try {
            if (window.layui && layui.form) {
                layui.form.render();
            }
        } catch (e) { /* layui 未就绪时忽略，不影响功能 */ }
    }

    /** 当前激活的 Tab 判断：兼容 layui-tab（layui-show）与 bootstrap tab（active） */
    function activeTabIs(id) {
        var $p = el('#' + id);
        return $p.hasClass('layui-show') || $p.hasClass('active');
    }

    // ------------------------------------------------------------
    // 初始化
    // ------------------------------------------------------------

    function init(opts) {
        // 支持无参调用：配置从根容器 data-* 读取（api 应用内置页用此方式，避免在模板里写 JS 花括号）
        var rootSel = (opts && opts.root) || '#apiDebugRoot';
        var $r = window.jQuery(rootSel);
        if (!$r.length) {
            return;
        }
        state.opts = $.extend({
            root: rootSel,
            apiBase: $r.data('api-base') || '',
            // 主键原生类型透传（2026-09-26）：app_id 可为 ULID，**不得 parseInt**（'01M38Z…' → 1）
            appId: (function () {
                var v = $r.data('app-id');
                return (v === undefined || v === null) ? '' : String(v);
            })(),
            appDir: $r.data('app-dir') || '',
            fixedApp: String($r.data('fixed-app')) === '1'
        }, opts || {});

        bindEvents();

        if (state.opts.fixedApp) {
            // api 内置页：应用固定，appId 已从 data-* 就绪，可直接按应用取历史
            loadHistory();
            // 应用固定，隐藏应用下拉（兼容 layui-inline 与 bootstrap col-md-3 两种外层容器）
            var $wrap = el('#adApp').closest('.layui-inline');
            if (!$wrap.length) { $wrap = el('#adApp').closest('.col-md-3'); }
            $wrap.hide();
            loadInterfaces();
        } else {
            // sys 侧：应用列表就绪后才能确定 appId —— 历史按应用分键，必须等下拉有值再读
            loadApps();
        }
    }

    function bindEvents() {
        el('#adApp').on('change', function () {
            state.selected = null;
            setSelectedLabel(null);
            renderFields(null);
            renderDoc(null);
            updateEnabledNote();
            loadHistory();          // 切换应用 → 换一份历史（按应用分键）
            loadInterfaces();
        });
        // 搜索：输入即过滤（250ms 防抖，避免每次击键都打一次后端）+ Enter 立即执行 + Esc 清空
        var searchTimer = null;
        el('#adKeyword').on('input', function () {
            toggleSearchClear();
            clearTimeout(searchTimer);
            searchTimer = setTimeout(loadInterfaces, 250);
        }).on('keydown', function (e) {
            if (e.key === 'Enter') {
                clearTimeout(searchTimer);
                loadInterfaces();
            } else if (e.key === 'Escape') {
                // 搜索框内 Esc = 清空搜索并回到全量清单（与全局 Esc 的「取消选中」区分）
                clearTimeout(searchTimer);
                $(this).val('');
                toggleSearchClear();
                loadInterfaces();
                this.blur();
                e.stopPropagation();
            }
        });
        el('#adSearchClear').on('click', function () {
            el('#adKeyword').val('');
            toggleSearchClear();
            loadInterfaces();
            el('#adKeyword').focus();
        });
        el('#adReload').on('click', loadInterfaces);
        el('#adCustom').on('click', function () {
            state.selected = null;
            setSelectedLabel(null);
            el('#adMethod').val('POST');
            el('#adPath').val(currentAppDir() ? '/' + currentAppDir() + '/控制器/方法' : '');
            el('#adConfirmWrap').hide();
            el('#adConfirm').prop('checked', false);
            el('#adHint').text('自定义请求：请直接填写路径与参数（不受清单限制）');
            el('#adFields').html('<div class="ad-empty"><i class="layui-icon layui-icon-tips"></i>'
                + '自定义请求请在「原始请求」页填写 Query / Body，路径与请求方法直接写在上面两行。</div>');
            el('#adList').find('.ad-item').removeClass('ad-item-active');
            renderDoc(null);
            switchTab('adTabRaw');
        });
        el('#adSign').on('click', signToken);
        el('#adFiles').on('change', function () {
            var f = this.files;
            if (f && f.length) {
                el('#adBodyType').val('multipart');
                renderLayui();   // layui 下拉显示同步
                var names = [];
                for (var i = 0; i < f.length; i++) { names.push(f[i].name); }
                el('#adFilesInfo').text('已选 ' + f.length + ' 个文件：' + names.join('、') + '（将以 multipart 提交）');
            } else {
                el('#adFilesInfo').text('选择文件后将以 multipart 提交（单文件 ≤2MB，最多 5 个）。');
            }
        });
        el('#adSend').on('click', send);
        el('#adCopyCurl').on('click', copyCurl);
        el('#adCopyResp').on('click', copyResponse);
        // 分组折叠：状态按应用记在 sessionStorage（刷新/切回应用后保持用户收起来的组）
        el('#adList').on('click', '.ad-group-title', function () {
            var $t = $(this);
            var willFold = !$t.hasClass('is-folded');
            saveCollapsed($t.data('group'), willFold);
            $t.toggleClass('is-folded', willFold);
            $t.next('.ad-group-body').slideToggle(120);
        });
        el('#adList').on('click', '.ad-item', function () {
            var $it = $(this);
            var item = ($it.data('recent') !== undefined)
                ? findRecentItem($it.data('recent'))   // 「最近调试」条目：按方法 + 路径回填
                : findItem($it.data('idx'));
            if (item) { selectItem(item); }
            // 选中高亮（清单条目视觉反馈）
            el('#adList').find('.ad-item').removeClass('ad-item-active');
            $it.addClass('ad-item-active');
        });
        // 空态里的「清空搜索」快捷入口
        el('#adList').on('click', '.ad-empty-clear', function () {
            el('#adKeyword').val('');
            toggleSearchClear();
            loadInterfaces();
        });
        // 历史行：点击按原方法 + 路径回填（同一条请求快速重放）
        el('#adHistory').on('click', 'tr[data-hidx]', function () {
            var h = state.history[$(this).data('hidx')];
            if (!h) { return; }
            el('#adMethod').val(h.method);
            el('#adPath').val(h.path);
            renderLayui();
            el('#adHint').text('已按历史回填方法/路径；参数请在「原始请求」页核对后重发');
        });

        // 工具台快捷键（仅在调试台根容器存在时生效；sys 与 api 内置页共用同一份实现）：
        //   Ctrl / ⌘ + Enter 发送请求；Esc 取消当前选中（输入框内的 Esc 由输入框自己处理）
        $(document).on('keydown.apidebug', function (e) {
            if (!state.opts) { return; }
            var t = e.target || {};
            var typing = /^(input|textarea|select)$/i.test(t.tagName || '') || t.isContentEditable;
            if ((e.ctrlKey || e.metaKey) && (e.key === 'Enter' || e.keyCode === 13)) {
                e.preventDefault();
                send();
            } else if (e.key === 'Escape' && !typing) {
                clearSelection();
            }
        });
    }

    /** 搜索框清空按钮：有内容才出现（避免常驻占位） */
    function toggleSearchClear() {
        var on = trim(el('#adKeyword').val()) !== '';
        el('#adSearchClear').toggleClass('is-on', on);
    }

    /** 清空当前选中：取消高亮、收起危险确认、清掉摘要与提示 */
    function clearSelection() {
        state.selected = null;
        setSelectedLabel(null);
        el('#adConfirmWrap').hide();
        el('#adConfirm').prop('checked', false);
        el('#adHint').text('');
        el('#adList').find('.ad-item').removeClass('ad-item-active');
    }

    /** 「请求」卡头右侧的当前接口摘要（内置页无该元素时自动跳过） */
    function setSelectedLabel(item) {
        var $s = el('#adSelected');
        if (!$s.length) { return; }
        if (!item) {
            $s.text('').removeAttr('title');
            return;
        }
        var text = item.method + ' ' + item.path;
        $s.text(text).attr('title', text);
    }

    /** 折叠记忆：按应用分键存分组索引，避免切应用时状态串味 */
    function collapsedKey() {
        return 'gtsys_apidebug_collapsed:' + currentAppId();
    }

    function collapsedGroups() {
        try {
            var v = JSON.parse(sessionStorage.getItem(collapsedKey()) || '[]');
            return Array.isArray(v) ? v : [];
        } catch (e) {
            return [];
        }
    }

    function saveCollapsed(group, fold) {
        if (group === undefined || group === null) { return; }
        var list = collapsedGroups();
        var key = String(group);
        var at = list.indexOf(key);
        if (fold && at === -1) { list.push(key); }
        if (!fold && at !== -1) { list.splice(at, 1); }
        try { sessionStorage.setItem(collapsedKey(), JSON.stringify(list)); } catch (e) { /* 隐私模式忽略 */ }
    }

    /** 切换 Tab：兼容 layui-tab（li + layui-show）与 bootstrap nav-tabs（a[href]） */
    function switchTab(id) {
        var root = document.querySelector(state.opts.root);
        var $pane = window.jQuery('#' + id, root);
        if (!$pane.length) { return; }

        // ① layui-tab：按 pane 在同组中的序号高亮对应标题
        if ($pane.hasClass('layui-tab-item')) {
            var $wrap = $pane.closest('.layui-tab');
            $wrap.find('> .layui-tab-title > li').removeClass('layui-this');
            $wrap.find('> .layui-tab-content > .layui-tab-item').removeClass('layui-show');
            $pane.addClass('layui-show');
            var idx = $wrap.find('> .layui-tab-content > .layui-tab-item').index($pane);
            $wrap.find('> .layui-tab-title > li').eq(idx).addClass('layui-this');
            return;
        }

        // ② bootstrap tab 回退
        var $li = window.jQuery('a[href="#' + id + '"]', root);
        if ($li.length && !window.jQuery.fn.tab) {
            $li.closest('ul').find('li').removeClass('active');
            $li.closest('li').addClass('active');
            $li.closest('.tab-content').find('.tab-pane').removeClass('active in');
            $pane.addClass('active in');
        } else if ($li.length) {
            $li.tab('show');
        }
    }

    // ------------------------------------------------------------
    // 应用 / 清单
    // ------------------------------------------------------------

    function loadApps() {
        post('apps', {}, function (data) {
            var apps = data.apps || [];
            var html = '';
            for (var i = 0; i < apps.length; i++) {
                html += '<option value="' + apps[i].app_id + '">' + escapeHtml(apps[i].name)
                    + '（' + escapeHtml(apps[i].app_dir) + '）</option>';
            }
            if (!html) {
                html = '<option value="0">（无 api 应用）</option>';
            }
            el('#adApp').html(html);
            state.apps = apps;
            state.globalEnabled = !!data.enabled;
            updateEnabledNote();
            renderLayui();   // layui 下拉需重渲染才显示新选项
            if (apps.length) {
                el('#adApp').val(apps[0].app_id);
                loadHistory();          // 历史按应用分键：下拉有值后再读（否则读到空 appId 的键）
                loadInterfaces();
            } else {
                el('#adList').html('<div class="ad-empty"><i class="layui-icon layui-icon-tips"></i>'
                    + '库里还没有 api 类型应用（<code>cd_application.app_type=2</code>）。<br>'
                    + '先在「应用管理」新建一个 api 应用、再给它挂业务表菜单，接口才会出现在这里。</div>');
                el('#adCount').text('');
            }
        }, function (msg) {
            el('#adList').html('<div class="ad-empty" style="border-color:#f3c4bd;color:#b3261e;">'
                + '加载应用失败：' + escapeHtml(msg) + '（可点右上「刷新清单」重试）</div>');
        });
    }

    function currentAppId() {
        // 主键原生类型透传（2026-09-26）：app_id 可为 ULID，一律按**字符串**取（parseInt 会截成 1）
        var v = state.opts.fixedApp ? state.opts.appId : el('#adApp').val();
        return (v === undefined || v === null) ? '' : String(v);
    }

    /** 开关提示：优先用当前选中应用的开关状态（应用级 api_debug_enable 优先于全局） */
    function updateEnabledNote() {
        if (state.opts.fixedApp) {
            el('#adNotes').text('');
            return;
        }
        var on = state.globalEnabled !== false;
        var appId = currentAppId();
        var list = state.apps || [];
        for (var i = 0; i < list.length; i++) {
            if (String(list[i].app_id) === appId) {
                on = list[i].enabled !== false;
                break;
            }
        }
        el('#adNotes').text(on ? '' : '调试台已关闭（app_debug=false 且未配置 api_debug_enable），接口调用会被拒绝。');
    }

    function currentAppDir() {
        var opt = el('#adApp').find('option:selected');
        if (state.opts.fixedApp) {
            return state.opts.appDir || '';
        }
        var txt = opt.text() || '';
        var m = txt.match(/（(.+)）/);
        return m ? m[1] : '';
    }

    function loadInterfaces() {
        var appId = currentAppId();
        if (!appId) {
            el('#adList').html('<div class="ad-empty">请先在上方选择一个 api 应用。</div>');
            return;
        }
        el('#adList').html('<div class="ad-empty"><i class="layui-icon layui-icon-loading layui-anim layui-anim-rotate layui-anim-loop"></i>'
            + ' 正在加载接口清单…</div>');
        post('interfaces', { app_id: appId, keyword: el('#adKeyword').val() || '' }, function (data) {
            state.groups = data.groups || [];
            renderList(data);
        }, function (msg) {
            el('#adList').html('<div class="ad-empty" style="border-color:#f3c4bd;color:#b3261e;">'
                + '加载清单失败：' + escapeHtml(msg) + '</div>');
        });
    }

    /** HTTP 方法对应的 layui 徽章底色 */
    function methodColor(method) {
        switch (String(method || '').toUpperCase()) {
            case 'GET':    return 'layui-bg-green';
            case 'POST':   return 'layui-bg-blue';
            case 'PUT':
            case 'PATCH':  return 'layui-bg-orange';
            case 'DELETE': return 'layui-bg-red';
            default:       return 'layui-bg-gray';
        }
    }

    /** HTTP 方法 → 本页自定义徽章色（sys 侧覆盖 layui 底色；内置页无这些类时回退 layui-bg-*） */
    function methodClass(method) {
        switch (String(method || '').toUpperCase()) {
            case 'GET':    return 'ad-m-get';
            case 'POST':   return 'ad-m-post';
            case 'PUT':    return 'ad-m-put';
            case 'PATCH':  return 'ad-m-patch';
            case 'DELETE': return 'ad-m-delete';
            default:       return 'ad-m-other';
        }
    }

    /**
     * 单条接口的标记结构（sys 与 api 内置页共用）：
     *   .ad-item-head      方法徽章 + 名称 + 危险标记（一行，超出省略）
     *   small.ad-item-path 路径（等宽小字；内置页靠既有 `.ad-item small` 样式兜底，不依赖新样式）
     * 危险项保留内联红色：内置页没有 .ad-item-danger 样式，改类名会让危险语义丢色。
     */
    function itemHtml(it, idx) {
        var danger = it.danger === 1;
        return '<a href="javascript:;" class="ad-item' + (danger ? ' ad-item-danger' : '') + '"'
            + ' data-idx="' + idx + '" data-method="' + escapeHtml(it.method) + '"'
            + (danger ? ' style="color:#FF5722;"' : '') + '>'
            + '<span class="ad-item-head">'
            + '<span class="layui-badge ' + methodColor(it.method) + ' ad-m ' + methodClass(it.method) + '">'
            + escapeHtml(it.method) + '</span>'
            + '<span class="ad-item-name">' + escapeHtml(it.name) + '</span>'
            + (danger ? '<span class="layui-badge label label-danger ad-item-flag">危险</span>' : '')
            + '</span>'
            + '<small class="ad-item-path" style="display:block;">' + escapeHtml(it.path) + '</small></a>';
    }

    /**
     * 「最近调试」分组：来自本次浏览器会话历史（同一方法 + 路径去重，最多 8 条）。
     * 点击即按方法 + 路径回填，省去在长清单里重新翻找同一条接口。
     */
    function recentGroupHtml() {
        var hist = state.history || [];
        if (!hist.length) { return ''; }
        var seen = {};
        var rows = [];
        for (var i = 0; i < hist.length && rows.length < 8; i++) {
            var h = hist[i];
            var key = String(h.method) + ' ' + String(h.path);
            if (seen[key]) { continue; }
            seen[key] = 1;
            rows.push({ at: i, h: h });
        }
        var html = '<div class="ad-group ad-group-recent">'
            + '<a href="javascript:;" class="ad-group-title" data-group="recent">'
            + '<i class="layui-icon layui-icon-triangle-d"></i><span>最近调试</span>'
            + '<span class="text-muted ad-group-num">(' + rows.length + ')</span></a>'
            + '<div class="ad-group-body">';
        for (var j = 0; j < rows.length; j++) {
            var r = rows[j].h;
            html += '<a href="javascript:;" class="ad-item ad-item-recent" data-recent="' + rows[j].at + '">'
                + '<span class="ad-item-head">'
                + '<span class="layui-badge ' + methodColor(r.method) + ' ad-m ' + methodClass(r.method) + '">'
                + escapeHtml(r.method) + '</span>'
                + '<span class="ad-item-name">HTTP ' + escapeHtml(r.http_code) + ' · ' + escapeHtml(r.time) + '</span>'
                + '</span>'
                + '<small class="ad-item-path" style="display:block;">' + escapeHtml(r.path) + '</small></a>';
        }
        return html + '</div></div>';
    }

    /** 空态：区分「搜索无结果 / 该应用没有接口」，各自给下一步动作（教界面，而不是说"没有"） */
    function emptyListHtml(data) {
        var kw = trim(el('#adKeyword').val());
        if (kw) {
            return '<div class="ad-empty"><i class="layui-icon layui-icon-search"></i>'
                + '没有匹配「' + escapeHtml(kw) + '」的接口。换个关键词，或 '
                + '<a href="javascript:;" class="ad-empty-clear">清空搜索</a> 看全部。</div>';
        }
        return '<div class="ad-empty"><i class="layui-icon layui-icon-tips"></i>'
            + '该 api 应用还没有可调试的接口。<br>'
            + '清单由 <b>cd_menu × cd_action</b> 派生：给这个应用建一条业务表菜单并生成代码后，'
            + '接口会自动出现在这里；作为权限节点登记的控制台页按 <code>config/apidebug.php</code> 排除。'
            + (data && data.note ? '<br>' + escapeHtml(data.note) : '')
            + '</div>';
    }

    function renderList(data) {
        var groups = data.groups || [];
        var collapsed = collapsedGroups();
        var total = 0;
        var html = recentGroupHtml();
        for (var g = 0; g < groups.length; g++) {
            var grp = groups[g];
            var folded = collapsed.indexOf(String(g)) !== -1;
            html += '<div class="ad-group">';
            html += '<a href="javascript:;" class="ad-group-title' + (folded ? ' is-folded' : '') + '"'
                + ' data-group="' + g + '">'
                + '<i class="layui-icon layui-icon-triangle-d"></i>'
                + '<span>' + escapeHtml(grp.title) + '</span>'
                + '<span class="text-muted ad-group-num">(' + grp.items.length + ')</span></a>';
            html += '<div class="ad-group-body"' + (folded ? ' style="display:none;"' : '') + '>';
            for (var i = 0; i < grp.items.length; i++) {
                total++;
                html += itemHtml(grp.items[i], g + '-' + i);
            }
            html += '</div></div>';
        }
        // 没有可调试接口时给出「为什么空 / 怎么让它有」的说明（最近调试分组仍保留在上方）
        if (total === 0) {
            html += emptyListHtml(data);
        }
        el('#adList').html(html);
        el('#adCount').text(total ? ('共 ' + total + ' 个接口') : '');
    }

    function findItem(idx) {
        var parts = String(idx).split('-');
        var g = parseInt(parts[0], 10), i = parseInt(parts[1], 10);
        if (!state.groups || !state.groups[g] || !state.groups[g].items[i]) { return null; }
        return state.groups[g].items[i];
    }

    /** 「最近调试」条目 → 伪接口对象（历史不存参数体：只回填方法与路径，参数由用户在「原始请求」补） */
    function findRecentItem(at) {
        var h = state.history[parseInt(at, 10)];
        if (!h) { return null; }
        return {
            action_id: 0,
            name: '（历史）HTTP ' + h.http_code,
            method: h.method,
            path: h.path,
            danger: 0,
            params: [],
            fromHistory: true
        };
    }

    function selectItem(item) {
        state.selected = item;
        el('#adMethod').val(item.method);
        el('#adPath').val(item.path);
        setSelectedLabel(item);
        el('#adHint').text(item.fromHistory
            ? '已按最近一次调试回填方法/路径；参数请核对后重发'
            : '已选中：' + item.name + '（' + item.method + ' ' + item.path + '）');
        if (item.danger === 1) {
            el('#adConfirmWrap').css('display', 'flex');
            el('#adConfirm').prop('checked', false);
            toast('这是危险操作（删除族），执行前请勾选确认');
        } else {
            el('#adConfirmWrap').hide();
            el('#adConfirm').prop('checked', false);
        }
        renderFields(item);
        renderDoc(item);
        renderLayui();   // method select / 危险确认 checkbox 的值变化后同步 layui 显示
    }

    // ------------------------------------------------------------
    // 参数区
    // ------------------------------------------------------------

    /**
     * 参数区渲染：优先按 cd_action.input_schema 合约（D 批），否则按 cd_field 推导（零回归）
     * 合约字段带「合约」标记 + 类型/source + description 提示；source=config/session 为服务端配置项，禁用输入。
     */
    function renderFields(item) {
        if (!item) {
            el('#adFields').html('<div class="ad-empty"><i class="layui-icon layui-icon-tips"></i>'
                + '从左侧选一个接口，参数会按 <b>cd_action.input_schema</b> 合约或表格字段自动列出；'
                + '也可以点「自定义请求」直接手写路径与参数。</div>');
            return;
        }
        var contract = item && item.contract && item.contract.params ? item.contract.params : null;
        if (contract && contract.length) {
            renderContractFields(contract, item.contract);
            return;
        }
        var params = (item && item.params) || [];
        if (!params.length) {
            el('#adFields').html('<div class="ad-empty"><i class="layui-icon layui-icon-tips"></i>'
                + (item && item.fromHistory
                    ? '历史记录只保留方法与路径；参数请切到「原始请求」页按需补填后发送。'
                    : '该接口没有可推导的入参（<code>cd_action.input_schema</code> 未声明、菜单也没有字段）；'
                      + '需要带参时切到「原始请求」页手填。')
                + '</div>');
            return;
        }
        var html = '<div class="layui-row layui-col-space10">';
        for (var i = 0; i < params.length; i++) {
            var p = params[i];
            var name = 'ad-f-' + p.field;
            var req = p.required ? ' <span class="text-danger">*</span>' : '';
            html += '<div class="layui-col-md6 ad-field">';
            html += '<label class="control-label" style="font-weight:normal;">' + escapeHtml(p.name)
                + ' <code>' + escapeHtml(p.field) + '</code>' + req + '</label>';
            if (p.options && p.options.length) {
                html += '<select class="layui-input" id="' + name + '" data-field="' + escapeHtml(p.field) + '">';
                html += '<option value=""></option>';
                for (var k = 0; k < p.options.length; k++) {
                    html += '<option value="' + escapeHtml(p.options[k].value) + '">'
                        + escapeHtml(p.options[k].label) + '</option>';
                }
                html += '</select>';
            } else if (p.type === 4) {
                html += '<textarea class="layui-textarea" id="' + name + '" data-field="' + escapeHtml(p.field)
                    + '" rows="2"></textarea>';
            } else if (p.type === 2 || p.type === 3) {
                html += '<input type="number" step="' + (p.type === 3 ? '0.01' : '1') + '" class="layui-input" id="'
                    + name + '" data-field="' + escapeHtml(p.field) + '" value="' + escapeHtml(p.default) + '">';
            } else {
                html += '<input type="text" class="layui-input" id="' + name + '" data-field="'
                    + escapeHtml(p.field) + '" value="' + escapeHtml(p.default) + '">';
            }
            html += '</div>';
        }
        html += '</div>';
        el('#adFields').html(html);
        renderLayui();   // 动态生成的 select / 输入框需 layui 重渲染才能美化
    }

    /** 按入参合约渲染控件（cd_action.input_schema 轻量子集，契约见 docs/action-system-design.md §15.1） */
    function renderContractFields(params, contract) {
        var html = '<div class="layui-row layui-col-space10">';
        for (var i = 0; i < params.length; i++) {
            var p = params[i];
            var name = 'ad-f-' + p.field;
            var serverSide = (p.source === 'config' || p.source === 'session');
            var def = (p.default === null || p.default === undefined) ? '' : p.default;
            var req = p.required ? ' <span class="text-danger">*</span>' : '';
            var tip = p.description ? ' <span class="text-muted">' + escapeHtml(p.description) + '</span>' : '';

            html += '<div class="layui-col-md6 ad-field">';
            html += '<label class="control-label" style="font-weight:normal;">'
                + '<span class="label label-info">合约</span> ' + escapeHtml(p.field)
                + ' <small class="text-muted">' + escapeHtml(p.type)
                + (p.source ? ' / ' + escapeHtml(p.source) : '') + '</small>' + req + tip + '</label>';

            if (serverSide) {
                html += '<input type="text" class="layui-input" disabled placeholder="服务端配置项，调试端不可构造">';
            } else if (p.type === 'bool' || p.type === 'boolean') {
                html += '<select class="layui-input" id="' + name + '" data-field="' + escapeHtml(p.field) + '">'
                    + '<option value=""></option><option value="1">true</option><option value="0">false</option></select>';
            } else if (p.type === 'int' || p.type === 'integer' || p.type === 'float' || p.type === 'number') {
                html += '<input type="number" class="layui-input" id="' + name + '" data-field="'
                    + escapeHtml(p.field) + '" value="' + escapeHtml(def) + '">';
            } else {
                html += '<input type="text" class="layui-input" id="' + name + '" data-field="'
                    + escapeHtml(p.field) + '" value="' + escapeHtml(def) + '">';
            }
            html += '</div>';
        }
        html += '</div>';
        if (contract && contract.route) {
            html += '<p class="text-muted" style="margin-bottom:0;">路由模板：<code>' + escapeHtml(contract.route)
                + '</code>（路径参数需手动替换到接口路径）</p>';
        }
        el('#adFields').html(html);
        renderLayui();   // 合约里的 bool 下拉等需 layui 重渲染
    }

    // ------------------------------------------------------------
    // 接口说明（apidoc 注释解析结果，随接口清单下发）
    // ------------------------------------------------------------

    /**
     * 渲染「接口说明」Tab：内容来自控制器里的 `@api` 注释块（与 Node 版 apidoc 同源，见 docs/apidoc-generation.md）
     * 选中接口即刷新；未生成说明时提示如何补齐（重生成控制器），不显示空白区
     */
    function renderDoc(item) {
        var doc = item && item.doc;
        if (!doc || (!doc.params.length && !doc.success.length && !doc.description && !doc.title)) {
            el('#adDocBody').html('<p class="layui-word-aux">该接口暂无接口说明'
                + '（控制器里没有 <code>@api</code> 注释块）。用 <code>php gtsys gen controller &lt;menu_id&gt; --force</code>'
                + ' 重生成控制器即可补齐。</p>');
            return;
        }

        var html = '';
        if (doc.description) {
            html += '<p style="margin-bottom:8px;">' + escapeHtml(doc.description) + '</p>';
        }
        var meta = [];
        if (doc.method) { meta.push('<span class="layui-badge ' + methodColor(doc.method) + '">' + escapeHtml(doc.method) + '</span>'); }
        if (doc.url) { meta.push('<code>' + escapeHtml(doc.url) + '</code>'); }
        if (doc.group) { meta.push('<span class="text-muted">分组：' + escapeHtml(doc.group) + '</span>'); }
        if (doc.version) { meta.push('<span class="text-muted">版本：' + escapeHtml(doc.version) + '</span>'); }
        if (meta.length) {
            html += '<p style="margin-bottom:8px;">' + meta.join(' ') + '</p>';
        }

        html += docTable('公共请求头', doc.headers, true);
        html += docTable('请求参数', doc.params, false);
        html += docTable('返回字段', doc.success, false);

        if (doc.success_example) {
            html += '<label class="control-label" style="font-weight:600;">成功示例</label>'
                + '<pre>' + escapeHtml(doc.success_example) + '</pre>';
        }
        if (doc.error_example) {
            html += '<label class="control-label" style="font-weight:600;">失败示例</label>'
                + '<pre>' + escapeHtml(doc.error_example) + '</pre>';
        }
        el('#adDocBody').html(html);
    }

    /** 说明文档里的字段表（headers / params / success 共用）：name + 类型 + 必填 + 默认值 + 说明 */
    function docTable(title, rows, plainName) {
        if (!rows || !rows.length) { return ''; }
        var html = '<label class="control-label" style="font-weight:600;">' + escapeHtml(title) + '</label>';
        html += '<table class="layui-table" lay-size="sm" style="margin:6px 0 12px;">'
            + '<thead><tr><th style="width:26%;">名称</th><th style="width:14%;">类型</th>'
            + '<th style="width:10%;">必填</th><th style="width:16%;">默认值</th><th>说明</th></tr></thead><tbody>';
        for (var i = 0; i < rows.length; i++) {
            var r = rows[i];
            var name = plainName ? escapeHtml(r.name) : '<code>' + escapeHtml(r.name) + '</code>';
            html += '<tr><td>' + name + '</td><td>' + escapeHtml(r.type) + '</td><td>'
                + (r.required ? '<span class="text-danger">是</span>' : '否') + '</td><td>'
                + escapeHtml(r.default || '-') + '</td><td>' + escapeHtml(r.desc) + '</td></tr>';
        }
        return html + '</tbody></table>';
    }

    /**
     * 按字段/合约收集参数：合约声明 source=query 的进 query，其余按方法进 body（GET 一律进 query）
     * 无合约时沿用"全量字段按方法分流"的既有行为。
     */
    function buildFromFields(method, item) {
        var values = collectFields();
        var contract = item && item.contract && item.contract.params ? item.contract.params : null;
        var query = {};
        var bodyValues = {};

        if (contract) {
            for (var i = 0; i < contract.length; i++) {
                var p = contract[i];
                if (!Object.prototype.hasOwnProperty.call(values, p.field)) { continue; }
                if (p.source === 'query') {
                    query[p.field] = values[p.field];
                } else if (p.source === 'config' || p.source === 'session') {
                    continue; // 服务端配置项：调试端不发送
                } else {
                    bodyValues[p.field] = values[p.field];
                }
            }
        } else {
            bodyValues = values;
        }

        if (method === 'GET') {
            for (var k in bodyValues) {
                if (Object.prototype.hasOwnProperty.call(bodyValues, k)) { query[k] = bodyValues[k]; }
            }
            bodyValues = {};
        }
        return { query: query, body: $.param(bodyValues), bodyType: 'form' };
    }

    /** 收集字段值（跳过空串，保留 0） */
    function collectFields() {
        var out = {};
        el('#adFields').find('[data-field]').each(function () {
            var v = $(this).val();
            if (v === '' || v === null || v === undefined) { return; }
            out[$(this).data('field')] = v;
        });
        return out;
    }

    // ------------------------------------------------------------
    // 发送
    // ------------------------------------------------------------

    /**
     * 读取 input[type=file] 为 base64 数组（[{field,name,content_base64}]）
     * 字段名：单文件用 `file`（api 骨架 Base::upload 取 $_FILES 首个键），多文件用 file1/file2…
     */
    function readSelectedFiles(cb) {
        var input = el('#adFiles')[0];
        var list = input && input.files ? input.files : null;
        if (!list || !list.length) { cb([]); return; }
        if (list.length > 5) { toast('最多同时调试 5 个文件'); return; }

        var out = [];
        var done = 0;
        var failed = false;
        for (var i = 0; i < list.length; i++) {
            (function (f, idx) {
                if (f.size > 2097152) {
                    toast('文件超过 2MB：' + f.name);
                    failed = true;
                    return;
                }
                var reader = new FileReader();
                reader.onload = function () {
                    out[idx] = {
                        field: list.length === 1 ? 'file' : ('file' + (idx + 1)),
                        name: f.name,
                        content_base64: String(reader.result || '')
                    };
                    if (++done === list.length && !failed) {
                        cb(out.filter(function (x) { return !!x; }));
                    }
                };
                reader.onerror = function () {
                    toast('文件读取失败：' + f.name);
                    failed = true;
                };
                reader.readAsDataURL(f);
            })(list[i], i);
        }
    }

    function send() {
        var appId = currentAppId();
        if (!appId) { toast('请先选择 api 应用'); return; }

        var method = (el('#adMethod').val() || 'POST').toUpperCase();
        var path = trim(el('#adPath').val() || '');
        if (!path) { toast('请填写接口路径'); return; }

        if (state.selected && state.selected.danger === 1 && !el('#adConfirm').prop('checked')) {
            toast('危险操作需先勾选确认');
            return;
        }

        // 选中文件即走 multipart（base64 异步读取完成后发送）
        readSelectedFiles(function (files) {
            doSend(method, path, files);
        });
    }

    function doSend(method, path, files) {
        var appId = currentAppId();
        var activeFields = activeTabIs('adTabFields');
        var query = {};
        var bodyType = el('#adBodyType').val() || 'form';
        var body = el('#adBody').val() || '';

        if (files && files.length) {
            // multipart：文件走 files_json，表单字段仍取 body（urlencoded 串）
            bodyType = 'multipart';
        } else if (activeFields) {
            var built = buildFromFields(method, state.selected);
            query = built.query;
            bodyType = built.bodyType;
            body = built.body;
        } else {
            try {
                query = trim(el('#adQueryJson').val() || '') === ''
                    ? {} : JSON.parse(el('#adQueryJson').val());
            } catch (e) {
                toast('Query JSON 解析失败：' + e.message);
                return;
            }
        }

        var headers = {};
        var auth = trim(el('#adAuth').val() || '');
        if (auth) { headers['Authorization'] = auth; }

        el('#adSend').prop('disabled', true)
            .html('<i class="layui-icon layui-icon-loading layui-anim layui-anim-rotate layui-anim-loop"></i> 发送中…');
        post('send', {
            app_id: appId,
            action_id: state.selected ? state.selected.action_id : 0,
            path: path,
            method: method,
            query_json: JSON.stringify(query),
            headers_json: JSON.stringify(headers),
            body_type: bodyType,
            body: body,
            files_json: JSON.stringify(files || []),
            confirm: el('#adConfirm').prop('checked') ? 1 : 0,
            mode: el('#adMode').val() || 'auto',
            timeout: 15
        }, function (res) {
            renderResponse(res, method, path, query, bodyType, body, headers);
        }, function (msg) {
            // 服务端要求危险确认（自定义请求路径时前端无法预判）→ 显示确认勾选框，勾选后可重试；
            // 危险判定权威来源在后端（按 path 反查 cd_action.type），前端此处只负责把入口露出来
            if (msg && msg.indexOf('确认') !== -1) {
                el('#adConfirmWrap').css('display', 'flex');
                el('#adConfirm').prop('checked', false);
                renderLayui();
            }
            el('#adHttpCode').removeClass().addClass('layui-badge layui-bg-red label label-danger').text('请求失败');
            el('#adRespPrettyBody').text(msg);
            el('#adRespRawBody').text(msg);
            toast(msg);
        }).always(function () {
            el('#adSend').prop('disabled', false)
                .html('<i class="layui-icon layui-icon-release"></i> 发送请求');
        });
    }

    function renderResponse(res, method, path, query, bodyType, body, headers) {
        // 状态标签：同时挂 layui 徽章与 bootstrap label（两套页面皮肤通用）
        var okCls = 'layui-badge label ' + (res.http_code === 200 ? 'label-success layui-bg-green' : 'label-danger layui-bg-red');
        el('#adHttpCode').removeClass().addClass(okCls).text('HTTP ' + (res.http_code || 0));
        var biz = res.parsed ? (res.parsed.status !== undefined ? res.parsed.status : res.parsed.code) : undefined;
        var bizCls = 'layui-badge label ' + (biz === undefined ? 'label-default layui-bg-gray' : 'label-info layui-bg-blue');
        el('#adBizStatus').removeClass().addClass(bizCls)
            .text(biz === undefined ? '业务码 -' : '业务码 ' + biz);
        el('#adElapsed').text('耗时 ' + (res.elapsed_ms || 0) + ' ms');
        el('#adSize').text('大小 ' + (res.size || 0) + ' B' + (res.truncated ? '（已截断）' : ''));
        el('#adModeUsed').text('模式 ' + (res.mode || '-'));

        if (res.error) {
            el('#adRespPrettyBody').text('代理层错误：' + res.error);
            el('#adRespRawBody').text('代理层错误：' + res.error);
        } else if (res.parsed) {
            el('#adRespPrettyBody').text(JSON.stringify(res.parsed, null, 2));
            el('#adRespRawBody').text(res.body || '');
        } else {
            el('#adRespPrettyBody').text(res.body || '（空响应）');
            el('#adRespRawBody').text(res.body || '');
        }

        // 响应头
        var hlines = [];
        $.each(res.headers || {}, function (k, v) { hlines.push(k + ': ' + v); });
        el('#adRespHeadersBody').text(hlines.length ? hlines.join('\n') : '（无）');

        // curl 命令
        state.lastCurl = res.curl || '';
        el('#adRespCurlBody').text(state.lastCurl || '（不可用）');

        // 提示（模式局限说明）
        var notes = res.notes || [];
        el('#adNotes').text(notes.length ? ('提示：' + notes.join('；')) : '');

        // 历史（会话内）
        pushHistory({
            time: new Date().toLocaleTimeString(),
            method: method,
            path: path,
            http_code: res.http_code || 0,
            biz: (biz === undefined ? '' : biz),
            elapsed: res.elapsed_ms || 0,
            error: res.error || ''
        });
    }

    /**
     * 复制文本到剪贴板（textarea + execCommand 兜底）
     *
     * 不用 navigator.clipboard：后台页常跑在 layer iframe 里且站点多为 http，
     * clipboard API 在非安全上下文不可用；execCommand 在这种环境下实测稳定。
     */
    function copyText(text, okMsg) {
        var ta = document.createElement('textarea');
        ta.value = text;
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        var ok = false;
        try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
        document.body.removeChild(ta);
        toast(ok ? okMsg : '复制失败，请手动选中复制');
    }

    function copyCurl() {
        if (!state.lastCurl) { toast('暂无可复制的 curl 命令'); return; }
        copyText(state.lastCurl, '已复制 curl 命令');
    }

    /** 复制当前 Tab 的响应内容（历史页是列表不是响应体，不参与复制） */
    function copyResponse() {
        if (activeTabIs('adRespHistory')) { toast('历史页请点击某一行回填，不提供复制'); return; }
        var text;
        if (activeTabIs('adRespRaw')) { text = el('#adRespRawBody').text(); }
        else if (activeTabIs('adRespHeaders')) { text = el('#adRespHeadersBody').text(); }
        else if (activeTabIs('adRespCurl')) { text = el('#adRespCurlBody').text(); }
        else { text = el('#adRespPrettyBody').text(); }
        if (!trim(text) || trim(text) === '-') { toast('当前没有可复制的响应内容'); return; }
        copyText(text, '已复制响应内容');
    }

    // ------------------------------------------------------------
    // token 签发
    // ------------------------------------------------------------

    function signToken() {
        var appId = currentAppId();
        if (!appId) { toast('请先选择 api 应用'); return; }
        var uid = trim(el('#adUid').val() || '');
        if (!uid) { toast('请填写 uid（用户标识）'); return; }
        post('token', { app_id: appId, uid: uid }, function (data) {
            el('#adAuth').val(data.token);
            toast('已签发 token（有效期至 ' + data.expire_at + '），Authorization 头已自动填入');
        }, function (msg) {
            toast('签发失败：' + msg);
        });
    }

    // ------------------------------------------------------------
    // 历史（sessionStorage：仅本次浏览器会话，决策 D9）
    // ------------------------------------------------------------

    function historyKey() {
        return HISTORY_KEY + ':' + currentAppId();
    }

    function loadHistory() {
        try {
            state.history = JSON.parse(sessionStorage.getItem(historyKey()) || '[]') || [];
        } catch (e) {
            state.history = [];
        }
        renderHistory();
    }

    function pushHistory(row) {
        state.history.unshift(row);
        if (state.history.length > HISTORY_LIMIT) {
            state.history = state.history.slice(0, HISTORY_LIMIT);
        }
        try {
            sessionStorage.setItem(historyKey(), JSON.stringify(state.history));
        } catch (e) { /* 隐私模式等写入失败忽略 */ }
        renderHistory();
        refreshRecent();
    }

    function renderHistory() {
        if (!state.history.length) {
            el('#adHistory').html('<p class="text-muted">暂无历史（仅保留本次浏览器会话内记录）</p>');
            return;
        }
        var html = '<table class="layui-table table table-condensed table-hover" lay-size="sm"><thead><tr>'
            + '<th>时间</th><th>方法</th><th>路径</th><th>HTTP</th><th>业务码</th><th>耗时</th></tr></thead><tbody>';
        for (var i = 0; i < state.history.length; i++) {
            var h = state.history[i];
            html += '<tr data-hidx="' + i + '" style="cursor:pointer;" title="点击按该方法/路径回填">'
                + '<td>' + escapeHtml(h.time) + '</td><td>' + escapeHtml(h.method) + '</td><td>'
                + escapeHtml(h.path) + '</td><td>' + escapeHtml(h.http_code) + '</td><td>'
                + escapeHtml(h.biz) + '</td><td>' + escapeHtml(h.elapsed) + ' ms</td></tr>';
        }
        html += '</tbody></table>';
        el('#adHistory').html(html);
    }

    /** 「最近调试」分组增量刷新：发送成功后只替换该组，不重建整棵清单（保留折叠与滚动位置） */
    function refreshRecent() {
        if (!state.groups) { return; }
        var $list = el('#adList');
        if (!$list.length) { return; }
        var html = recentGroupHtml();
        var $rec = $list.find('.ad-group-recent');
        if ($rec.length) {
            if (html) { $rec.replaceWith(html); } else { $rec.remove(); }
        } else if (html) {
            $list.prepend(html);
        }
    }

    window.gtsys.apiDebug = {
        init: init,
        reload: loadInterfaces,
        signToken: signToken
    };

    // DOM ready 自动装配：页面存在调试台根容器且尚未手动 init 时自动初始化
    // （api 应用内置页即用此方式——视图里不写任何内联 JS，避免模板花括号冲突）
    $(function () {
        if (!state.opts && window.jQuery('#apiDebugRoot').length) {
            init();
        }
    });
})(jQuery);
