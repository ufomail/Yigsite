/**
 * 对接中心 · 接入工作台（前端交互）2026-10-10 第二版：外部接口调试器
 * ============================================================================
 *
 * 页面只做两件事：挑外部接口 → 调通它。**配置管理一律弹窗调用原生成页**（右上角一个下拉）。
 *
 * 服务端：`/sys/Interop.Workbench/{overview,lists,options,detail,preview,send,logs,replay,doctor}`
 * 视图：  `app/sys/view/Interop/workbench/index.html`（**元素 id 不可改名**）
 *
 * 三处要点：
 *   1. 参数表单由接口自己的 `request_schema` 渲染 —— 字段名是 **key**（内核口径；写成 field 会被
 *      RequestBuilder 拒发），`source=const` 的项由内核填常量，不做输入框；
 *   2. **认证 / 凭据可在调试时临时切换**（`withAuthOverride`）：只影响这一次发送，不改接口元数据 ——
 *      "换一套认证能不能通"是联调最常见的问题，为了试一次去改元数据再改回来不可接受；
 *      可选范围按**接口所属连接**过滤（跨连接的认证配在一起跑没有意义）；
 *   3. 非幂等接口必须勾「确认执行」（服务端二次校验；`发送` 前先 `预览` 不出网，可先看最终 URL）。
 */
layui.use(['form', 'layer', 'element'], function () {
    var form = layui.form, layer = layui.layer, $ = layui.$;

    var ROOT = document.getElementById('wbRoot');
    if (!ROOT) { return; }

    var BASE    = ROOT.getAttribute('data-wb-base') || '/sys/Interop.Workbench';
    var ENABLED = ROOT.getAttribute('data-wb-enabled') === '1';
    var MGRS    = [];
    try { MGRS = JSON.parse(ROOT.getAttribute('data-wb-mgrs') || '[]'); } catch (e) { MGRS = []; }

    var ST = {
        rows: [], total: 0, page: 1, size: 20,
        current: null, options: {}, logs: [], logTotal: 0, idem: true
    };

    // ── 本地记忆（localStorage）─────────────────────────────────────────────────
    // 记两样东西，都是"少点几下"：① 上次选中的接口（重开自动回到现场）② 每个接口最后用的参数。
    // 只存在浏览器本地，不进库、不上传（调试参数里可能有业务数据，别落服务端）。
    var LS = {
        get: function (k, d) {
            try { var v = window.localStorage.getItem('wb.' + k); return v === null ? d : v; } catch (e) { return d; }
        },
        set: function (k, v) {
            try { window.localStorage.setItem('wb.' + k, v); } catch (e) { /* 隐私模式等：静默降级 */ }
        },
        del: function (k) {
            try { window.localStorage.removeItem('wb.' + k); } catch (e) { /* 同上 */ }
        }
    };

    function post(action, data, cb) {
        $.post(BASE + '/' + action, data || {}, function (res) {
            if (!res || res.code !== 0) {
                layer.msg((res && res.msg) ? res.msg : '请求失败', { icon: 2, time: 4000 });
                if (cb) { cb(null); }
                return;
            }
            if (cb) { cb(res.data); }
        }, 'json').fail(function () { layer.msg('网络错误：' + action, { icon: 2 }); if (cb) { cb(null); } });
    }

    function esc(s) {
        return String(s === null || s === undefined ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function clip(s, n) {
        s = String(s === null || s === undefined ? '' : s);
        return s.length > n ? s.slice(0, n) + '…' : s;
    }

    function pretty(v) {
        if (v === null || v === undefined || v === '') { return ''; }
        if (typeof v === 'object') { return JSON.stringify(v, null, 2); }
        var s = String(v);
        try { return JSON.stringify(JSON.parse(s), null, 2); } catch (e) { return s; }
    }

    // ── 管理入口：带"当前接口"上下文的做成同行按钮，其余收进下拉 ────────────────
    //
    // 为什么分开：带上下文的两个入口（接口日志 / 数据映射）**依赖左侧选中哪个接口**，
    // 埋进下拉里点开才知道"要用哪个接口"太绕；做成与下拉同行的按钮，一眼可见、一次点击。
    function renderMgrs() {
        var dd = '', ctx = '';
        MGRS.forEach(function (m) {
            var attrs = 'data-url="' + esc(m.list) + '" data-edit="' + esc(m.edit || '') + '"'
                + ' data-ctx="' + esc(m.ctx || '') + '" data-title="' + esc(m.title) + '"';
            if (m.ctx) {
                // 带上下文的：同行按钮（初始置灰，选中接口后可用）—— 用蓝色与右侧"配置管理"区分开
                ctx += '<button type="button" class="layui-btn layui-btn-sm layui-btn-normal wb-mgr wb-ctx-btn" ' + attrs + '>'
                    + '<i class="layui-icon ' + esc(m.icon || 'layui-icon-set') + '"></i> ' + esc(m.title) + '</button> ';
                return;
            }
            dd += '<a href="javascript:;" class="wb-mgr" ' + attrs + '>'
                + '<i class="layui-icon ' + esc(m.icon || 'layui-icon-set') + '"></i> ' + esc(m.title) + '</a>';
        });
        $('#wbMgrMenu').html(dd || '<a href="javascript:;">（没有可用的管理入口）</a>');
        $('#wbCtxBtns').html(ctx);
        updateCtxBtns();
    }

    /** 同行按钮的可用态跟着"是否选中接口"走（未选中时置灰并给出提示，点了不打开空列表） */
    function updateCtxBtns() {
        var has = !!(ST.current && (ST.current.id || ST.current.code));
        $('#wbCtxBtns .wb-ctx-btn').each(function () {
            var $b = $(this);
            var title = $b.attr('data-title') || '';
            $b.toggleClass('layui-btn-disabled', !has);
            $b.attr('title', has
                ? ('按当前接口「' + (ST.current.name || ST.current.code) + '」打开' + title)
                : '先在左侧选一个接口，再点这里按它筛选');
        });
    }

    function openMgr(url, title) {
        if (!url) { return; }
        layer.open({
            type: 2, title: title + '（原页面）', area: ['92%', '88%'], maxmin: true, content: url,
            end: function () { loadOptions(); if (ST.current) { selectApi(ST.current.code); } loadLogs(); }
        });
    }

    /**
     * 点管理入口：按 ctx 决定要不要带"当前选中接口"的上下文
     *
     *   · ctx=api_id  → 接口日志：URL 上带 api_id，列表只显示该接口的调用记录
     *                   （日志菜单的列表动作声明了 url_filter_fields=api_id，控制器据此 GET 兜底）
     *   · ctx=mapping → 数据映射：接口行上的 mapping_id 就是它用的那份映射，直接开该行编辑页；
     *                   没配映射则退回列表（映射表没有"所属接口"列，按接口筛列表筛不出东西）
     *   其余入口不带上下文，按原样打开列表页。
     */
    function clickMgr($a) {
        var url = $a.attr('data-url') || '';
        var editUrl = $a.attr('data-edit') || '';
        var ctx = $a.attr('data-ctx') || '';
        var title = $a.attr('data-title') || '';

        if (ctx === '' ) { openMgr(url, title); return; }

        if (!ST.current) {
            layer.msg('请先在左侧选一个外部接口，' + title + '将按它筛选', { icon: 0, time: 3000 });
            return;
        }
        var apiKey = encodeURIComponent(ST.current.id || ST.current.code);

        if (ctx === 'api_id') {
            openMgr(url + '&api_id=' + apiKey, title + '：' + (ST.current.name || ST.current.code));
            return;
        }
        if (ctx === 'mapping') {
            // 数据映射：**直接进编辑页**（不落列表）
            //   ① 接口配了 mapping_id → 就开它；
            //   ② 没配、但全库只有一份映射 → 开那一份（实测这个部署里 347 个接口只有 1 个配了映射，
            //      映射表也只有 1 条 —— 落到列表页等于让人自己再找一遍）；
            //   ③ 其余（0 份或多份）→ 才退回列表。
            var maps = ST.options.mapping_detail || [];
            var mid = ST.current.mapping_id || '';
            var hint = '';
            if (mid === '' && maps.length === 1) {
                mid = maps[0].id;
                hint = '该接口未配置映射，已打开全库唯一的一份映射';
            }
            if (mid === '') {
                layer.msg(maps.length === 0
                    ? '全库还没有数据映射，已打开映射列表（可先新建一份）'
                    : '该接口未配置映射，请从列表里选一份', { icon: 0, time: 3200 });
                openMgr(url, title);
                return;
            }
            if (hint !== '') { layer.msg(hint, { icon: 0, time: 2600 }); }
            openMgr(editUrl + '&id=' + encodeURIComponent(mid), title + '：' + (ST.current.name || ST.current.code));
            return;
        }
        openMgr(url, title);
    }

    // ── 清单 ──────────────────────────────────────────────────────────────────
    function loadOptions() {
        post('options', {}, function (data) {
            if (!data) { return; }
            ST.options = data;
            var h = '<option value="">全部连接</option>';
            var conns = data.connection || {};
            Object.keys(conns).forEach(function (id) { h += '<option value="' + esc(id) + '">' + esc(conns[id]) + '</option>'; });
            var keep = $('#wbConnFilter').val();
            $('#wbConnFilter').html(h).val(keep || '');
            form.render('select');
        });
    }

    function loadList() {
        post('lists', {
            entity: 'api',
            keyword: $('#wbKeyword').val() || '',
            connection_id: $('#wbConnFilter').val() || '',
            status: $('#wbStatusFilter').val() || '',
            page: ST.page, size: ST.size
        }, function (data) {
            if (!data) { return; }
            ST.rows = data.rows || [];
            ST.total = data.total || 0;
            $('#wbCount').text('共 ' + ST.total + ' 个接口');
            $('#wbPageInfo').text('第 ' + data.page + '/' + Math.max(1, Math.ceil(ST.total / ST.size)) + ' 页');

            var conns = ST.options.connection || {};
            var h = '';
            ST.rows.forEach(function (r) {
                var off = String(r.status) === '0';
                var m = String(r.method || '').toUpperCase();
                // 最近一次调用的结果：未调用 / ✓ / ✗ —— 一眼看出哪些接口是坏的、哪些还没碰过
                var badge = '<span class="wb-api-sub">未调用</span>';
                if (r.last) {
                    badge = r.last.ok
                        ? '<span class="wb-api-sub wb-ok">✓ ' + r.last.ms + 'ms · ' + esc(r.last.at_text) + '</span>'
                        : '<span class="wb-api-sub wb-err">✗ HTTP' + r.last.http_code + ' · ' + esc(r.last.at_text) + '</span>';
                }
                h += '<div class="wb-api' + (off ? ' wb-off' : '') + '" data-code="' + esc(r.code) + '">'
                    + '<div class="wb-api-name"><span class="wb-method wb-method-' + esc(m) + '">' + esc(m) + '</span>'
                    + esc(clip(r.name || '(未命名)', 40)) + '</div>'
                    + '<div class="wb-api-code">' + esc(clip(r.code, 46)) + '</div>'
                    + '<div>' + badge + '<span class="wb-api-sub" style="float:right;">'
                    + esc(conns[r.connection_id] || '（未挂连接）') + (off ? ' · 已停用' : '') + '</span></div>'
                    + '</div>';
            });
            $('#wbApiList').html(h || '<div class="wb-hint" style="padding:12px;text-align:center;">（没有匹配的接口）</div>');

            // 首次加载：回到上次选中的接口（找不到就静默不动）
            if (!ST.current && !ST.restored) {
                ST.restored = true;
                var lastCode = LS.get('lastApi', '');
                if (lastCode && $('#wbApiList .wb-api[data-code="' + lastCode + '"]').length) {
                    selectApi(lastCode);
                }
            }
        });
    }

    // ── 调试台 ────────────────────────────────────────────────────────────────
    function selectApi(code) {
        post('detail', { entity: 'api', id_or_code: code }, function (row) {
            if (!row) { return; }
            ST.current = row;
            $('#wbApiList .wb-api').removeClass('wb-api-active');
            $('#wbApiList .wb-api[data-code="' + code + '"]').addClass('wb-api-active');
            $('#wbEmpty').hide();
            $('#wbDebugPane').show();

            var conns = ST.options.connection || {};
            $('#wbApiTitle').text(row.name || row.code);
            $('#wbApiMeta').html(esc(row.method) + ' ' + esc(row.path)
                + '　·　连接：' + esc(conns[row.connection_id] || '（未挂连接）'));
            $('#wbApiPills').html(renderPills(row));

            renderAuthSelects(row);
            renderParams(row);
            // 参数按接口记忆：切回来就填回上次用过的（空=没记过）
            $('#wbParamsJson').val(LS.get('params.' + code, ''));
            LS.set('lastApi', code);
            $('#wbResult').html('');
            $('#wbConfirm').prop('checked', false);
            form.render('checkbox');
            updateCtxBtns();     // 选中接口后，同行的"接口日志/数据映射"按钮变为可用
            loadLogs();
        });
    }

    /** 接口头部的标记：幂等 / 认证 / 签名器 / body_type */
    function renderPills(row) {
        var conns = ST.options.connection || {};
        var creds = ST.options.credential || {};
        var auths = {};
        (ST.options.auth_detail || []).forEach(function (a) { auths[a.id] = a; });

        var auth = auths[row.auth_id];
        var pills = '';
        pills += row.method && String(row.method).toUpperCase() === 'GET'
            ? '<span class="wb-pill wb-pill-ok">幂等</span>'
            : '<span class="wb-pill wb-pill-warn">非幂等</span>';
        pills += auth
            ? '<span class="wb-pill wb-pill-info">认证：' + esc(auth.name) + '</span>'
            : '<span class="wb-pill wb-pill-info">匿名</span>';
        if (row.signer_id) { pills += '<span class="wb-pill wb-pill-info">已配签名器</span>'; }
        if (row.body_type) { pills += '<span class="wb-pill wb-pill-info">body=' + esc(row.body_type) + '</span>'; }
        ST.idem = !(row.method && String(row.method).toUpperCase() !== 'GET');
        $('#wbIdemHint').text(ST.idem ? '（该接口幂等，无需勾确认）' : '（该接口非幂等，发送前必须勾确认）');
        return pills;
    }

    /** 认证 / 凭据下拉：可选范围 = 接口所属连接下的认证与凭据（跨连接混搭没有意义） */
    function renderAuthSelects(row) {
        var connId = String(row.connection_id || '');
        var curAuth = null;
        (ST.options.auth_detail || []).forEach(function (a) { if (String(a.id) === String(row.auth_id)) { curAuth = a; } });

        var auths = (ST.options.auth_detail || []).filter(function (a) { return String(a.connection_id) === connId; });
        var creds = (ST.options.credential_detail || []).filter(function (c) { return String(c.connection_id) === connId; });

        var ha = '<option value="">接口自带' + (curAuth ? '（' + esc(curAuth.name) + '）' : '（匿名）') + '</option>';
        auths.forEach(function (a) {
            ha += '<option value="' + esc(a.id) + '">' + esc(a.name) + '（' + esc(a.kind || '') + '）</option>';
        });
        // 若接口自带的认证不属本连接（历史数据），也把它列出来，避免"看不到当前用的那套"
        if (curAuth && String(curAuth.connection_id) !== connId) {
            ha += '<option value="' + esc(curAuth.id) + '">' + esc(curAuth.name) + '（接口自带·异连接）</option>';
        }
        $('#wbAuthSel').html(ha).val('');

        var hc = '<option value="">认证自带</option>';
        creds.forEach(function (c) {
            var hint = '';
            try { hint = c.hint ? (typeof c.hint === 'string' ? JSON.parse(c.hint) : c.hint) : ''; } catch (e) { hint = ''; }
            var mask = hint && typeof hint === 'object' ? Object.keys(hint).map(function (k) { return hint[k]; }).join(' ') : '';
            hc += '<option value="' + esc(c.id) + '">' + esc(c.name) + (mask ? '（' + esc(mask) + '）' : '') + '</option>';
        });
        $('#wbCredSel').html(hc).val('');
        form.render('select');
        updateAuthNote();
    }

    /** 实时说明"这次会用哪套认证/凭据" —— 防"以为换了其实没换"（调试结论最容易跑偏处） */
    function updateAuthNote() {
        if (!ST.current) { return; }
        var authRef = $('#wbAuthSel').val() || '';
        var credRef = $('#wbCredSel').val() || '';
        var auths = ST.options.auth_detail || [];
        var creds = ST.options.credential_detail || [];
        var curAuth = null, pickAuth = null, pickCred = null;
        auths.forEach(function (a) {
            if (String(a.id) === String(ST.current.auth_id)) { curAuth = a; }
            if (authRef && String(a.id) === authRef) { pickAuth = a; }
        });
        creds.forEach(function (c) { if (credRef && String(c.id) === credRef) { pickCred = c; } });

        if (authRef === '' && credRef === '') {
            $('#wbAuthNote').html('只影响本次发送，不改元数据；本次将用：<b>接口自带</b>'
                + (curAuth ? '「' + esc(curAuth.name) + '」' : '（匿名）'));
            return;
        }
        var txt = '只影响本次发送；本次将用：<b>'
            + (pickAuth ? esc(pickAuth.name) : (curAuth ? esc(curAuth.name) + '（沿用）' : '匿名'))
            + '</b>';
        if (pickCred) { txt += ' + 凭据 <b>' + esc(pickCred.name) + '</b>'; }
        if (!pickAuth && !pickCred && credRef === '') { txt += '（未变）'; }
        $('#wbAuthNote').html(txt);
    }

    /** 按接口 request_schema 渲染参数表单（字段名 key；const 项不做输入框） */
    function renderParams(row) {
        var schema = row.request_schema;
        if (typeof schema === 'string') { try { schema = JSON.parse(schema); } catch (e) { schema = null; } }

        var h = '', consts = [];
        if (schema && schema.length) {
            schema.forEach(function (it, i) {
                var f = it.key || it.field || ('p' + i);
                if (String(it.source || '').toLowerCase() === 'const') {
                    consts.push(f + '=' + (it.value === undefined ? '' : it.value));
                    return;
                }
                var need = (it.required === 1 || it.required === true) ? ' <span class="wb-err">*</span>' : '';
                h += '<div class="layui-form-item"><label class="layui-form-label">' + esc(it.label || f) + need + '</label>'
                    + '<div class="layui-input-block"><input type="text" class="layui-input" data-wb-param="' + esc(f) + '"'
                    + ' value="' + esc(it.default === undefined ? '' : it.default) + '" placeholder="' + esc(f) + '"></div></div>';
            });
            if (consts.length) {
                h += '<div class="wb-hint" style="padding:0 0 8px 122px;">常量参数（内核自动填）：' + esc(consts.join('、')) + '</div>';
            }
        } else {
            h = '<div class="wb-hint" style="padding:0 0 8px 6px;">该接口未声明 request_schema，请直接用下方「参数 JSON」传参。</div>';
        }
        $('#wbParamsForm').html(h);
    }

    function collectParams() {
        var raw = ($('#wbParamsJson').val() || '').trim();
        if (raw !== '') {
            try { return JSON.parse(raw); } catch (e) { layer.msg('参数 JSON 非法', { icon: 2 }); return null; }
        }
        var p = {};
        $('#wbParamsForm [data-wb-param]').each(function () {
            var v = $(this).val();
            if (v !== '' && v !== null) { p[$(this).attr('data-wb-param')] = v; }
        });
        return p;
    }

    // ── 结果区（状态条 + 分页签）───────────────────────────────────────────────
    function showStatus(text, cls) {
        $('#wbStatusBar').remove();
        $('#wbResult').prepend('<div id="wbStatusBar" class="wb-status ' + cls + '">' + text + '</div>');
    }

    function showResultTabs(d) {
        // 默认展开「解码结果」—— 调试九成时间只看这个，别让人每次多点一下
        var h = '<div class="layui-tab layui-tab-brief" lay-filter="wbRes">'
            + '<ul class="layui-tab-title">'
            + '<li class="layui-this">解码结果</li><li>响应原文</li><li>请求</li><li>响应头</li><li>错误</li>'
            + '</ul><div class="layui-tab-content">'
            + '<div class="layui-tab-item layui-show"><pre>' + esc(d.decoded === null || d.decoded === undefined ? '（无）' : JSON.stringify(d.decoded, null, 2)) + '</pre>'
            + '<div style="padding-top:6px;">'
            + '<button type="button" class="layui-btn layui-btn-xs layui-btn-primary wb-copy" data-copy="decoded">复制解码 JSON</button>'
            + '<button type="button" class="layui-btn layui-btn-xs layui-btn-primary wb-copy" data-copy="raw">复制响应原文</button>'
            + '<button type="button" class="layui-btn layui-btn-xs layui-btn-primary wb-copy" data-copy="url">复制请求 URL</button>'
            + '</div></div>'
            + '<div class="layui-tab-item"><pre>' + esc(d.raw || '（空）') + '</pre></div>'
            + '<div class="layui-tab-item"><pre>' + esc(JSON.stringify(d.request || {}, null, 2)) + '</pre>'
            + '<div class="wb-hint" style="padding-top:6px;">接口地址（含参数、已按内核规则拼装）</div></div>'
            + '<div class="layui-tab-item"><pre>' + esc(JSON.stringify(d.headers || {}, null, 2)) + '</pre></div>'
            + '<div class="layui-tab-item"><pre>' + esc(d.error ? JSON.stringify(d.error, null, 2) : '（无错误）') + '</pre></div>'
            + '</div></div>';
        $('#wbResTabs').remove();
        $('#wbResult').append('<div id="wbResTabs">' + h + '</div>');
        layui.element.render('tab', 'wbRes');
    }

    /** 一键复制（调试完常要把 URL / 响应贴到别处：工单、群、curl 复现） */
    function bindCopy(d) {
        $('#wbResult').off('click', '.wb-copy').on('click', '.wb-copy', function () {
            var what = $(this).attr('data-copy');
            var text = what === 'url' ? ((d.request || {}).url || '')
                : (what === 'raw' ? (d.raw || '') : JSON.stringify(d.decoded === undefined ? null : d.decoded, null, 2));
            if (text === '') { layer.msg('没有可复制的内容', { icon: 0 }); return; }
            var done = function () { layer.msg('已复制', { icon: 1, time: 1200 }); };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(done, function () { fallbackCopy(text, done); });
            } else {
                fallbackCopy(text, done);
            }
        });
    }

    /** 复制兜底（非 https / 老浏览器没有 clipboard API） */
    function fallbackCopy(text, done) {
        var $ta = $('<textarea>').val(text).css({ position: 'fixed', top: '-1000px' }).appendTo('body');
        $ta[0].select();
        try { document.execCommand('copy'); done(); } catch (e) { layer.msg('复制失败，请手动选中复制', { icon: 2 }); }
        $ta.remove();
    }

    function showPreview(d) {
        var extra = (d.missing && d.missing.length) ? '　⚠ 缺必填参数：' + d.missing.join('、') : '';
        showStatus('预览（未出网）：<b>' + esc(d.method) + '</b> <span class="wb-url">' + esc(d.url) + '</span>' + esc(extra)
            + '　·　body_type=' + esc(d.body_type) + '　·　' + (d.idempotent ? '幂等' : '非幂等'), 'wb-status-none');
        $('#wbResTabs').remove();
    }

    // ── 流水 ──────────────────────────────────────────────────────────────────
    function loadLogs() {
        var code = ST.current ? ST.current.code : '';
        post('logs', { api_code: code, size: 10 }, function (data) {
            if (!data) { return; }
            ST.logs = data.rows || [];
            ST.logTotal = data.total || 0;
            $('#wbLogCount').text(code ? ('该接口共 ' + ST.logTotal + ' 条调用记录（点一条可重放）') : '（先选一个接口）');
            var h = '';
            ST.logs.forEach(function (r, i) {
                var ok = String(r.ok) === '1';
                h += '<div class="wb-log-row" data-log="' + i + '">'
                    + '<span class="' + (ok ? 'wb-ok' : 'wb-err') + '">' + (ok ? '✓' : '✗') + '</span> '
                    + '<b>' + esc(r.method || '') + '</b> <span class="wb-log-url">' + esc(clip(r.url, 90)) + '</span>'
                    + '<span class="wb-hint" style="float:right;">HTTP ' + esc(r.http_code) + ' · ' + esc(r.ms) + 'ms</span>'
                    + '</div>';
            });
            $('#wbLogList').html(h || '<div class="wb-hint" style="padding:8px;">（暂无调用记录）</div>');
        });
    }

    function renderDoctor(d) {
        if (!d) { return; }
        var h = '<div class="' + (d.ok ? 'wb-ok' : 'wb-err') + '" style="font-weight:600;padding-bottom:6px;">'
            + (d.ok ? '✓ 体检通过' : '✗ 体检发现问题') + (d.message ? '：' + esc(d.message) : '') + '</div>';
        (d.items || []).forEach(function (it) {
            var ok = (it.ok === true || it.ok === 1);
            h += '<div class="wb-hint" style="padding:2px 0;"><span class="' + (ok ? 'wb-ok' : 'wb-err') + '">'
                + (ok ? '✓' : '✗') + '</span> ' + esc(it.label || it.name || '') + ' —— ' + esc(it.message || '') + '</div>';
        });
        $('#wbDoctor').html(h);
    }

    // ── 事件 ──────────────────────────────────────────────────────────────────
    $('#wbMgrBtn').on('click', function (e) {
        e.stopPropagation();
        $('#wbMgrMenu').toggleClass('wb-open');
    });
    $(document).on('click', function () { $('#wbMgrMenu').removeClass('wb-open'); });
    $('#wbMgrMenu').on('click', '.wb-mgr', function () {
        $('#wbMgrMenu').removeClass('wb-open');
        clickMgr($(this));
    });
    // 同行按钮走同一个分发（clickMgr 里对"未选接口"有兜底提示）
    $('#wbCtxBtns').on('click', '.wb-mgr', function () { clickMgr($(this)); });

    form.on('select(wbAuthSel)', updateAuthNote);
    form.on('select(wbCredSel)', updateAuthNote);
    form.on('select(wbConnFilter)', function () { ST.page = 1; loadList(); });

    $('#wbSearch').on('click', function () { ST.page = 1; loadList(); });
    $('#wbKeyword').on('keydown', function (e) { if (e.keyCode === 13) { ST.page = 1; loadList(); } });
    $('#wbReload').on('click', function () { loadOptions(); loadList(); if (ST.current) { selectApi(ST.current.code); } });
    $('#wbPrev').on('click', function () { if (ST.page > 1) { ST.page--; loadList(); } });
    $('#wbNext').on('click', function () { if (ST.page * ST.size < ST.total) { ST.page++; loadList(); } });
    $('#wbApiList').on('click', '.wb-api', function () { selectApi($(this).attr('data-code')); });
    $('#wbLogReload').on('click', loadLogs);
    $('#wbDoctorReload').on('click', function () { post('doctor', {}, renderDoctor); });

    $('#wbPreview').on('click', function () {
        if (!ST.current) { return; }
        var p = collectParams(); if (p === null) { return; }
        rememberParams(p);
        post('preview', { api: ST.current.code, params_json: JSON.stringify(p) }, function (d) { if (d) { showPreview(d); } });
    });

    /** 记住当前接口这次用的参数（下次打开自动填回） */
    function rememberParams(p) {
        if (ST.current) { LS.set('params.' + ST.current.code, JSON.stringify(p)); }
    }

    $('#wbClearParams').on('click', function () {
        if (!ST.current) { return; }
        LS.del('params.' + ST.current.code);
        $('#wbParamsJson').val('');
        $('#wbParamsForm [data-wb-param]').val('');
        layer.msg('已清空该接口记住的参数', { icon: 1, time: 1500 });
    });

    // 快捷键：参数框里 Enter=预览、Ctrl/⌘+Enter=发送（连续试参数时手不用离开键盘）
    $('#wbDebugPane').on('keydown', '#wbParamsJson, [data-wb-param]', function (e) {
        if (e.keyCode !== 13) { return; }
        e.preventDefault();
        if (e.ctrlKey || e.metaKey) { $('#wbSend').trigger('click'); } else { $('#wbPreview').trigger('click'); }
    });

    $('#wbSend').on('click', function () {
        if (!ST.current) { return; }
        if (!ENABLED) { layer.msg('调试开关未打开，发送已被服务端禁用', { icon: 2 }); return; }
        var p = collectParams(); if (p === null) { return; }
        rememberParams(p);
        layer.load(2);
        post('send', {
            api: ST.current.code,
            params_json: JSON.stringify(p),
            confirm: $('#wbConfirm').prop('checked') ? 1 : 0,
            auth_ref: $('#wbAuthSel').val() || '',
            credential_ref: $('#wbCredSel').val() || ''
        }, function (d) {
            layer.closeAll('loading');
            if (!d) { return; }
            var cls = (d.ok && !d.error) ? 'wb-status-ok' : 'wb-status-bad';
            var head = 'HTTP ' + d.http_status + '　·　' + d.ms + 'ms　·　' + (d.ok ? '成功' : '失败')
                + (d.error ? '　·　错误分类：' + esc(d.error.kind) + (d.error.retryable ? '（可重试）' : '（不可重试）') : '')
                + '　·　' + esc(d.auth_note || '');
            showStatus(head, cls);
            showResultTabs(d);
            bindCopy(d);
            loadLogs();
        });
    });

    $('#wbLogList').on('click', '.wb-log-row', function () {
        var r = ST.logs[parseInt($(this).attr('data-log'), 10)];
        if (!r) { return; }
        $('#wbLogDetail').html('<div class="wb-hint" style="padding-bottom:4px;">这条流水</div>'
            + '<pre>' + esc(JSON.stringify(r, null, 2)) + '</pre>'
            + '<button type="button" class="layui-btn layui-btn-xs layui-btn-primary" id="wbReplay">按此流水重放</button>');
        $('#wbReplay').on('click', function () {
            if (!ENABLED) { layer.msg('调试开关未打开，重放已被服务端禁用', { icon: 2 }); return; }
            post('replay', { log_id: r.id, params_json: '{}' }, function (d) {
                if (!d) { return; }
                showStatus('重放完成（沿用原请求）', 'wb-status-ok');
                loadLogs();
            });
        });
    });

    // ── 启动 ──────────────────────────────────────────────────────────────────
    renderMgrs();
    post('overview', {}, function (d) { if (d) { renderDoctor(d.doctor); } });
    loadOptions();
    loadList();
});
