/**
 * 上下文作用域左侧条（gtsys-site-scope，2026-12-02；同日泛化为"任意维度"）
 *
 * 名字里的 `site` 是历史：最初只为 admin 的「站点」而做，现已用 `window.GT_SCOPE`
 * 参数化维度，同一份脚本可服务 站点 / 门店 / 租户 / 仓库 等任何"列表上下文"。
 * 默认维度仍是 `site_id`（不配 GT_SCOPE 时行为与之前完全一致）。
 *
 * 背景：多站点后台（站点 → 页面 → 区块 → 内容）的列表原本把各站点数据混在一起，
 * 运营每次都要先在搜索栏选站点。本脚本把「当前上下文」提升为**页面级状态**：
 * 列表页左侧常驻一条维度列表，点哪一条，右侧列表就只看它；选择记在本机，切一次所有列表页都跟着。
 *
 * 启用条件（全部满足才渲染，其它应用/页面零影响）：
 *   1. 当前列表（table[data-gtsys-table]）确实带该维度——列定义含 `<field>`，或搜索区有 `#<field>`；
 *   2. 页面有 `.wrapper-content` 容器（admin 骨架的内容区）；
 *   3. 维度简表接口可用（默认 `Site/siteOptions`；不可达 → 静默退出，页面照常）。
 *
 * 配置（**可选**，写在页面里任意早于本脚本的 `<script>` 中）：
 *   window.GT_SCOPE = {
 *     field:   'store_id',            // 业务字段名：列定义字段 / 表单控件 id / 列表查询参数名
 *     api:     '/Store/options',      // 简表接口，返回 {code:1,data:[{id,name}]}
 *     label:   '门店',                 // 侧栏标题 + 折叠徽标的兜底字
 *     allText: '全部门店'              // "不筛选"那一项的文案
 *   };
 * 不写任何一项就用默认值（site_id / Site/siteOptions / 站点 / 全部站点）。
 *
 * 与列表的关系：本脚本**不自己发列表请求**，只做三件事——
 *   ① 维护 localStorage 里的当前值（供 gtsys-table.js 的 queryParams 注入默认值）；
 *   ② 把当前值同步到搜索栏的 `#<field>`（保证"用户改搜索栏"与"点侧栏"最终一致）；
 *   ③ 切换后调用 `gtsys.search(tableId)` 触发列表重查。
 *
 * 首次进入（无记忆）：接口返回后默认选**第一条**并刷新一次列表。
 *
 * 作者：guangtui
 */
(function (root, factory) {
    'use strict';
    var api = factory(root);
    if (typeof module === 'object' && module.exports) {
        module.exports = api;             // Node 沙箱单测（纯逻辑）
    }
    if (root) {
        root.gtsysSiteScope = api;        // 旧名（历史引用）
        root.gtsysScope = api;            // 新名（泛化后的推荐引用）
        // 镜像一份到 gtsys 命名空间（项目里其它引擎按 gtsys.xxx 取件）。
        // 注意加载顺序：gtsys-core.js 先于本文件，正常情况下 gtsys 已存在；
        // 万一不存在则等 DOM 就绪再补挂，绝不报错。
        if (root.gtsys) {
            root.gtsys.scope = api;
            root.gtsys.siteScope = api;   // 旧名兼容
        }
    }
})(typeof window !== 'undefined' ? window : (typeof globalThis !== 'undefined' ? globalThis : null), function (root) {
    'use strict';

    /** 默认配置：维度=站点，接口=站点简表（不配 GT_SCOPE 时与旧行为一致） */
    var DEFAULTS = {
        field: 'site_id',
        api: '/Site/siteOptions',
        label: '站点',
        allText: '全部站点'
    };

    /** 旧版 localStorage 键（仅在默认维度 site_id 下做一次性迁移） */
    var LEGACY_KEY = 'gtsys.siteScope.current';

    var cfgCache = null;

    /**
     * 读页面配置（window.GT_SCOPE），一次缓存
     *
     * 只认对象；缺项用默认值补齐。**不做类型强校验**——配错最多是"不渲染"，
     * 不能因为一个配置项让整个后台的列表页报错。
     */
    function cfg() {
        if (cfgCache) {
            return cfgCache;
        }
        var raw = (root && root.GT_SCOPE && typeof root.GT_SCOPE === 'object') ? root.GT_SCOPE : {};
        var pick = function (k) {
            var v = raw[k];
            return (typeof v === 'string' && v.replace(/^\s+|\s+$/g, '') !== '') ? v : DEFAULTS[k];
        };
        cfgCache = {
            field: pick('field'),
            api: pick('api'),
            label: pick('label'),
            allText: pick('allText')
        };
        return cfgCache;
    }

    /** localStorage 键：按维度隔离，避免两个后台（站点/门店）互相覆盖 */
    function keyOf(suffix) {
        return 'gtsys.scope.' + cfg().field + (suffix ? '.' + suffix : '');
    }

    var state = {
        list: null,        // 维度简表 [{id,name}]；null = 未加载
        current: null,     // 当前值；null = 尚未初始化（回落到 localStorage）
        tableId: '',       // 列表表格 id（用于 gtsys.search）
        enabled: null,     // 是否启用（惰性判定，见 isEnabled）
        bar: null,         // 侧栏 DOM
        colHidden: false   // 是否已由本脚本隐藏「维度列」（用于「全部」时只还原自己动过的）
    };

    /** 去首尾空白 */
    function trim(s) {
        return String(s === null || s === undefined ? '' : s).replace(/^\s+|\s+$/g, '');
    }

    /** HTML 属性/文本转义（站点名来自库，仍按不可信处理） */
    function esc(s) {
        return String(s === null || s === undefined ? '' : s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    /** 应用上下文前缀（/admin） */
    function ctx() {
        return (root.Feng && root.Feng.ctxPath) || '';
    }

    /**
     * 读本地记忆的当前值（localStorage 不可用时返回空串，不影响页面）
     *
     * 迁移：泛化前键名是 `gtsys.siteScope.current`。默认维度（site_id）下若新键还没有，
     * 把旧键的值搬过来一次，老用户的"当前站点"不丢。
     */
    function stored() {
        try {
            var v = root.localStorage.getItem(keyOf(''));
            if (v === null && cfg().field === DEFAULTS.field) {
                v = root.localStorage.getItem(LEGACY_KEY);
                if (v !== null) {
                    root.localStorage.setItem(keyOf(''), v);
                }
            }
            return trim(v || '');
        } catch (e) {
            return '';
        }
    }

    /**
     * 是否"有过选择"（区分「未初始化」与「用户主动选了全部」）
     *
     * 只按 null 判断：`''` = 用户选了全部（合法的记忆），`null` = 从没选过（首次进入）。
     * 早前把空串也当成未初始化，导致"点全部 → 刷新又跳回第一条"（2026-12-02 实测）。
     */
    function hasMemory() {
        try {
            if (root.localStorage.getItem(keyOf('')) !== null) {
                return true;
            }
            // 旧键兼容（同 stored 的迁移口径）
            return cfg().field === DEFAULTS.field && root.localStorage.getItem(LEGACY_KEY) !== null;
        } catch (e) {
            return false;
        }
    }

    /** 写本地记忆（空串也要存 —— 它代表"用户选了全部"） */
    function store(id, name) {
        try {
            root.localStorage.setItem(keyOf(''), id || '');
            // 名字一起记：首帧接口未返回时用它先渲染当前项（避免"加载…"闪烁）。
            // 只有"具体一条"才记名字；选「全部」时清掉，免得折叠徽标还显示旧首字。
            if (id && name) {
                root.localStorage.setItem(keyOf('name'), String(name));
            } else if (!id) {
                root.localStorage.removeItem(keyOf('name'));
            }
        } catch (e) { /* 隐私模式等：忽略，仅失去记忆 */ }
    }

    /** 读记忆里的名称（未记过返回空串） */
    function storedName() {
        try {
            return trim(root.localStorage.getItem(keyOf('name')) || '');
        } catch (e) {
            return '';
        }
    }

    /** 侧栏是否处于折叠态 */
    function isCollapsed() {
        try {
            return root.localStorage.getItem(keyOf('collapsed')) === '1';
        } catch (e) {
            return false;
        }
    }

    /** 记折叠态 */
    function setCollapsed(on) {
        try {
            root.localStorage.setItem(keyOf('collapsed'), on ? '1' : '0');
        } catch (e) { /* 忽略 */ }
    }

    /** 当前值（同步可读，gtsys-table.js 的 queryParams 会调它） */
    function current() {
        return state.current === null ? stored() : state.current;
    }

    /** 搜索栏里的维度控件（生成视图里是 select#&lt;field&gt;） */
    function scopeField() {
        return root.document ? root.document.getElementById(cfg().field) : null;
    }

    /** 当前列表是否带该维度 */
    function hasDim($table) {
        var cols = $table.attr('data-columns') || '';
        // 列定义里的字段名按字面比对（转义一下防正则元字符）
        var field = cfg().field.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        return new RegExp('"field"\\s*:\\s*"' + field + '"').test(cols) || !!scopeField();
    }

    /**
     * 是否启用（惰性、同步）
     *
     * 关键点：**不依赖接口返回**。首次列表请求可能早于简表加载完成，
     * 若此时返回 false，默认值就不会应用到首个请求上（会先闪一次全量列表）。
     * 这里只做 DOM 检测，纯同步。
     */
    function isEnabled() {
        if (state.enabled !== null) {
            return state.enabled;
        }
        var $ = root.jQuery;
        if (!$ || !root.document || !root.document.querySelector('.wrapper-content')) {
            state.enabled = false;
            return state.enabled;
        }
        var $table = $('table[data-gtsys-table]').first();
        if (!$table.length) {
            state.enabled = false;
            return state.enabled;
        }
        state.tableId = $table.attr('id') || '';
        state.enabled = hasDim($table);
        return state.enabled;
    }

    /**
     * 维度列随作用域联动（2026-12-02）
     *
     * 选了具体一条时，列表里那列（如「站点」）每行都是同一个值，纯占宽度；「全部」时才有信息量。
     * 规则：**只还原本脚本隐藏过的列**（state.colHidden）——用户自己用「列」按钮关掉的列，
     * 不会因为切到「全部」被强行打开。
     */
    function syncScopeColumn() {
        var $ = root.jQuery;
        if (!$ || !state.tableId) {
            return;
        }
        var $table = $('#' + state.tableId);
        if (!$table.length || typeof $table.bootstrapTable !== 'function') {
            return;
        }
        // 列定义里没有该字段就不折腾（例如某些列表只按站点筛、不展示站点列）
        var cols = $table.attr('data-columns') || '';
        if (cols.indexOf('"field":"' + cfg().field + '"') === -1) {
            return;
        }
        var specific = current() !== '';
        try {
            // 只在"状态变化"时调 hide/show：bootstrap-table 的这两个方法会整表重绘，
            // 每次 post-body 都无脑调用会形成 重绘→post-body→重绘 的死循环（2026-12-02 实测）。
            if (specific && !state.colHidden) {
                $table.bootstrapTable('hideColumn', cfg().field);
                state.colHidden = true;
            } else if (!specific && state.colHidden) {
                $table.bootstrapTable('showColumn', cfg().field);
                state.colHidden = false;
            }
        } catch (e) { /* 表格尚未初始化：等 post-body 再同步 */ }
    }

    /** 绑定表格渲染事件：每次重绘后把列可见性跟作用域对齐 */
    function bindTable() {
        var $ = root.jQuery;
        if (!$ || !state.tableId) {
            return;
        }
        var $table = $('#' + state.tableId);
        if (!$table.length) {
            return;
        }
        $table.on('post-body.bs.table', syncScopeColumn);
        // 首次可能在表格初始化之前，交一轮事件循环再试
        setTimeout(syncScopeColumn, 0);
    }

    /** 把当前值同步到搜索栏控件（不触发事件，避免与用户输入互相打转） */
    function applyToForm(id) {
        var f = scopeField();
        if (f && trim(f.value) !== trim(id)) {
            f.value = id;
        }
    }

    /** 触发列表重查（走 gtsys 的语义搜索入口，会同步 URL 搜索条件） */
    function search() {
        if (root.gtsys && typeof root.gtsys.search === 'function' && state.tableId) {
            root.gtsys.search(state.tableId);
        }
    }

    /** 维度项名称（「全部」给 allText，找不到时回落到空串） */
    function nameOf(id) {
        if (!id) {
            return cfg().allText;
        }
        var list = state.list || [];
        for (var i = 0; i < list.length; i++) {
            if (String(list[i].id) === String(id)) {
                return String(list[i].name || '');
            }
        }
        return '';
    }

    /** 渲染站点条（首次创建容器，之后只更新高亮 / 折叠态） */
    function render() {
        if (!isEnabled() || !root.document) {
            return;
        }
        var doc = root.document;
        var host = doc.querySelector('.wrapper-content');
        if (!host) {
            return;
        }
        if (!state.bar) {
            host.classList.add('gtsys-scope-host');
            var bar = doc.createElement('div');
            bar.className = 'gtsys-site-scope';
            bar.setAttribute('data-gt-scope-bar', cfg().field);
            bar.innerHTML = '<div class="gtsys-site-scope__head">'
                + '<span class="gtsys-site-scope__title">' + esc(cfg().label) + '</span>'
                + '<button type="button" class="gtsys-site-scope__toggle" title="收起' + esc(cfg().label) + '条">«</button>'
                + '</div>'
                + '<div class="gtsys-site-scope__list"></div>';
            host.insertBefore(bar, host.firstChild);
            state.bar = bar;
            // 折叠开关：只绑一次（listBox 会被反复重建，头部不重建）
            var toggleBtn = bar.querySelector('.gtsys-site-scope__toggle');
            if (toggleBtn) {
                toggleBtn.addEventListener('click', function () {
                    setCollapsed(!isCollapsed());
                    render();
                });
            }
        }

        // 折叠态：宽度收成一条，只留展开按钮 + 当前项首字
        var collapsed = isCollapsed();
        state.bar.classList.toggle('is-collapsed', collapsed);
        var toggle = state.bar.querySelector('.gtsys-site-scope__toggle');
        if (toggle) {
            toggle.textContent = collapsed ? '»' : '«';
            toggle.title = (collapsed ? '展开' : '收起') + cfg().label + '条';
        }

        var listBox = state.bar.querySelector('.gtsys-site-scope__list');
        if (!listBox) {
            return;
        }

        if (collapsed) {
            var curId = current();
            var curName = nameOf(curId) || storedName() || cfg().allText;
            listBox.innerHTML = '<div class="gtsys-site-scope__badge" title="' + esc(curName) + '">'
                + esc(curName.charAt(0)) + '</div>';
            return;
        }

        if (state.list === null) {
            // 首帧（接口未回）：有记忆名就先把它画出来，别让用户只看到"加载…"
            var memName = storedName();
            if (memName && current()) {
                listBox.innerHTML = '<div class="gtsys-site-scope__item is-active" title="' + esc(memName) + '">'
                    + esc(memName) + '</div>'
                    + '<div class="gtsys-site-scope__hint">同步' + esc(cfg().label) + '列表…</div>';
            } else {
                listBox.innerHTML = '<div class="gtsys-site-scope__hint">加载' + esc(cfg().label) + '…</div>';
            }
            return;
        }
        if (!state.list.length) {
            listBox.innerHTML = '<div class="gtsys-site-scope__hint">暂无可选' + esc(cfg().label) + '</div>';
            return;
        }

        var cur = current();
        var html = '<button type="button" class="gtsys-site-scope__item'
            + (cur === '' ? ' is-active' : '') + '" data-scope-id="">' + esc(cfg().allText) + '</button>'
            + '<div class="gtsys-site-scope__sep"></div>';
        for (var i = 0; i < state.list.length; i++) {
            var one = state.list[i];
            var id = String(one.id);
            html += '<button type="button" class="gtsys-site-scope__item'
                + (cur === id ? ' is-active' : '')
                + '" data-scope-id="' + esc(id) + '" title="' + esc(one.name || '') + '">'
                + esc(one.name || '') + '</button>';
        }
        listBox.innerHTML = html;

        // 事件委托：侧栏内容会被 innerHTML 重建，绑在容器上更稳
        if (!listBox.__gtBound) {
            listBox.__gtBound = true;
            listBox.addEventListener('click', function (evt) {
                var btn = evt.target && evt.target.closest ? evt.target.closest('[data-scope-id]') : null;
                if (!btn) {
                    return;
                }
                setSite(btn.getAttribute('data-scope-id') || '');
            });
        }
    }

    /**
     * 切换当前作用域值
     * @param {string} id 目标值；空串 = 不筛选（「全部」）
     */
    function setSite(id) {
        var next = trim(id);
        if (next === current()) {
            return;
        }
        state.current = next;
        store(next, nameOf(next));
        applyToForm(next);
        render();
        syncScopeColumn();
        search();
    }

    /** 拉维度简表；失败（非 JSON / 404 / 未登录跳转）时静默不渲染 */
    function load() {
        if (typeof root.fetch !== 'function') {
            return;
        }
        var api = cfg().api;
        // 允许配置成站内相对路径（/Store/options）或省略前导斜杠（Store/options）两种写法
        var url = api.charAt(0) === '/' ? ctx() + api : ctx() + '/' + api;
        root.fetch(url, { credentials: 'same-origin' })
            .then(function (res) {
                if (!res.ok) {
                    throw new Error('HTTP ' + res.status);
                }
                return res.json();
            })
            .then(function (json) {
                var list = (json && json.data) || [];
                state.list = Array.isArray(list) ? list : [];
                if (!state.list.length) {
                    render();
                    return;
                }
                // 首次进入（无记忆）或记忆已失效（站点被删/停用）→ 回落第一个站点
                var cur = current();
                var exists = false;
                for (var i = 0; i < state.list.length; i++) {
                    if (String(state.list[i].id) === cur) {
                        exists = true;
                        break;
                    }
                }
                if (!hasMemory()) {
                    // 真·首次（从未选过）：选第一个站点并刷新一次（用户可在站点条点「全部站点」退出）
                    state.current = String(state.list[0].id);
                    store(state.current, state.list[0].name);
                    applyToForm(state.current);
                    render();
                    search();
                    return;
                }
                if (!exists && cur !== '') {
                    state.current = '';
                    store('');
                    applyToForm('');
                } else {
                    // 记忆命中：把站点同步进搜索栏控件 —— 列表本身已靠 queryParams 注入过滤，
                    // 但搜索栏若显示「全部」会与左侧条不一致（用户会以为没筛）。
                    applyToForm(cur);
                    // 名字也跟着刷新（站点可能在后台改过名，首帧记忆名会过期）
                    if (cur !== '') {
                        store(cur, nameOf(cur));
                    }
                }
                render();
            })
            .catch(function () {
                // 接口不可用（非站点后台 / 未登录跳转 / 网络异常）：不渲染站点条，页面照常
                state.list = [];
            });
    }

    /** 搜索栏的维度控件被用户改动时，同步回侧栏与记忆（双向一致） */
    function bindForm() {
        var f = scopeField();
        if (!f || f.__gtScopeBound) {
            return;
        }
        f.__gtScopeBound = true;
        var $ = root.jQuery;
        if (!$) {
            return;
        }
        $(f).on('change', function () {
            var v = trim(this.value);
            state.current = v;
            store(v, nameOf(v));
            render();
        });
    }

    /**
     * 把搜索栏里的维度控件藏起来
     *
     * 侧栏已经承担"按维度筛"，搜索栏再摆一个同字段下拉就是两处改同一件事。
     * 只隐藏视觉容器（col / form-group），控件本身留在 DOM —— applyToForm 还要写它的值，
     * 列表的 collectParams 也仍会读它（保证"搜索栏被程序化同步"的路径不变）。
     */
    function hideFormScopeField() {
        var f = scopeField();
        if (!f || !f.closest) {
            return;
        }
        var box = f.closest('.form-group') || f.closest('[class*="col-"]');
        if (box) {
            box.classList.add('gtsys-site-scope-hidden');
        }
    }

    /** 启动：DOM 就绪后判定是否启用，启用则拉简表并渲染 */
    function boot() {
        if (!isEnabled()) {
            return false;
        }
        hideFormScopeField();
        bindForm();
        bindTable();
        render();
        load();
        return true;
    }

    var api = {
        /** 当前维度字段名（gtsys-table.js 的 queryParams 注入时用） */
        field: function () {
            return cfg().field;
        },
        /** 当前生效配置（只读副本，便于排障/单测） */
        config: function () {
            var c = cfg();
            return { field: c.field, api: c.api, label: c.label, allText: c.allText };
        },
        isEnabled: isEnabled,
        current: current,
        setSite: setSite,
        boot: boot
    };

    if (root && root.document) {
        var ready = function () {
            // 补救挂载：脚本早于 gtsys-core 执行时（极端顺序），DOM 就绪后补到命名空间
            if (root.gtsys && !root.gtsys.scope) {
                root.gtsys.scope = api;
            }
            if (root.gtsys && !root.gtsys.siteScope) {
                root.gtsys.siteScope = api;
            }
            try {
                boot();
            } catch (e) {
                if (root.console && root.console.warn) {
                    root.console.warn('[gtsys] 上下文作用域初始化异常：' + (e && e.message));
                }
            }
        };
        if (root.document.readyState === 'loading') {
            root.document.addEventListener('DOMContentLoaded', ready, false);
        } else {
            ready();
        }
    }

    return api;
});
