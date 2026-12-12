/**
 * gtsys 通用交互引擎 · core（命名空间 / init 启动 / 通用工具）
 *
 * 2026-09-08 由原 public/admin/js/gtsys.js 按依赖组拆分（方法文本零改动，仅改包装：
 * 方法挂到全局 gtsys 命名空间；模块间经 gtsys.xxx 运行期调用，加载顺序见
 * app/sys/view/common/_container.html —— core 最先（定义命名空间与 init 启动））。
 */
var gtsys = window.gtsys || {};
(function () {
    var part = {
    init: function () {
        // 初始化异常隔离（2026-09-15）：jQuery 的 ready 回调在 fire 中一旦抛异常，其后再注册的
        // ready 回调将永久不再执行（Callbacks 的 firing 标志卡死），表现为"后加载的视图骨架页脚
        // $(function(){}) 整块不跑"——弹窗控件不渲染、校验器未初始化、提交按钮无 click 绑定
        // （实测 gtsys.initForm 解析畸形 ?ids=%E4 抛 URIError 即此形态）。故逐项隔离：单项失败
        // 仅记录到控制台，不阻断其它组件与后续 ready 回调。
        var safe = function (name, fn) {
            try {
                fn();
            } catch (e) {
                if (window.console && console.error) {
                    console.error('[gtsys.init] ' + name + ' 初始化失败：', e);
                }
            }
        };
        // 列表：根据 data-gtsys-table 初始化 Bootstrap Table
        safe('table', function () { $('[data-gtsys-table]').each(function () { gtsys.initTable($(this)); }); });
        // 表单验证器：根据 data-gtsys-form 从 data-field data-rule 构建验证规则
        safe('form', function () { $('[data-gtsys-form]').each(function () { gtsys.initForm($(this)); }); });
        // 提交按钮：根据 data-gtsys-submit 绑定表单异步提交
        safe('submit', function () { $('[data-gtsys-submit]').each(function () { gtsys.initSubmit($(this)); }); });
        // 操作按钮：根据 data-action 绑定点击行为（添加/修改/删除等）
        safe('action', function () { $('[data-action]').each(function () { gtsys.bindAction($(this)); }); });
        // 远程下拉：select[data-url] 自动加载远程选项
        safe('select-url', function () { $('select[data-url]').each(function () { gtsys.loadSelect($(this)); }); });
        // 同步映射：select[data-to] 变化时将选中的值写入指定 input[type=hidden]
        safe('select-to', function () { $('select[data-to]').change(function () { gtsys.syncSelectValue($(this)); }); });
        // 详情规范布局（S3，2026-11-13）：身份头 + 两列键值 + 分组编号/计数（先编号，再挂 caret）
        safe('view-detail', function () { if (gtsys.initViewDetail) { gtsys.initViewDetail(); } });
        // 详情分组折叠（S3，2026-11-13）：只作用于 .gtsys-form-section；表单页由两列布局接管
        safe('view-sections', function () { if (gtsys.initViewSections) { gtsys.initViewSections(); } });
        // 一键初始化按钮（字段模板按 note 指令渲染，见 combo-input/combo-textarea 模板头注释）：
        // 调用 cd_action 注册动作，服务端返回 config 文本回填到所在字段，供确认后随表单提交
        safe('init-config', function () { $('.js-init-config').on('click', function () { gtsys.initConfigAction($(this)); }); });
        // 级联下拉：select[data-for] 变化时刷新目标下拉的选项（支持多层级联）
        safe('select-for', function () { $('select[data-for]').change(function () { gtsys.cascadeSelect($(this)); }); });
        // url 源联动（2026-09-08）：select[data-depends] 声明依赖的父控件名（逗号分隔），
        // 任一父级 select 变化 → 以 refresh 模式重载子级选项并清空旧选中（防止残留旧子值误提交）；
        // 编辑回显时父级值已由服务端回显，loadSelect 的"父值齐 + data-key"分支自然兜住
        safe('select-depends', function () {
            $(document).on('change', 'select', function () {
                var name = this.name;
                if (!name) return;
                $('select[data-depends]').each(function () {
                    var deps = String($(this).data('depends') || '').split(',');
                    for (var i = 0; i < deps.length; i++) {
                        if ($.trim(deps[i]) === name) {
                            gtsys.loadSelect($(this), true);
                            break;
                        }
                    }
                });
            });
        });
        // 日期控件：data-date-picker 元素初始化为 laydate，选择后触发 change 让验证器重验
        safe('date-picker', function () { $('[data-date-picker]').each(function () { gtsys.initDatePicker($(this)); }); });
        // 日期区间搜索控件：data-date-range 元素按 layui 2.7 laydate range 双框联动初始化
        // （参照官方文档 docs/modules/laydate.html 的 range: ['#start', '#end'] 用法）
        safe('date-range', function () { $('[data-date-range]').each(function () { gtsys.initDateRange($(this)); }); });
        // 多选框（type=7 checkbox 组）拖拉排序：data-sortable 容器内 draggable 项可重排，
        // 重排后 collectFormData 按 DOM 顺序逗号拼接选中值，故保存顺序即视觉顺序
        safe('sortable', function () { $('[data-sortable]').each(function () { gtsys.initCheckboxSortable($(this)); }); });
        // 子表网格（master-detail 主子表单，2026-09-16）：[data-subgrid] 容器绑定行增删/排序/合计。
        // 只读判定由容器属性 data-subgrid-readonly 自描述（masterview 只读页与编辑页共用同一扫描），
        // 故此处无需区分骨架；骨架内的显式 gtsys.initSubgrid() 调用因幂等标记不会重复绑定。
        safe('subgrid', function () {
            if (typeof gtsys.initSubgrid === 'function') { gtsys.initSubgrid($(document)); }
        });
    },

    /**
     * 遍历 columns，将字符串形式的 formatter/footerFormatter 转为 window 下的实际函数
     * 这样 data-columns JSON 中可以写函数名（如 "gtsys.formatter.switch"），
     * initTable 自动完成字符串→函数的转换。
     */
    resolveColumnFormatters: function (columns) {
        columns.forEach(function (col) {
            ['formatter', 'footerFormatter'].forEach(function (key) {
                if (typeof col[key] === 'string') {
                    var fn = gtsys.resolveFunc(col[key]);
                    if (typeof fn === 'function') col[key] = fn;
                }
            });
        });
    },

    /** 将点号路径（如 "gtsys.formatter.switch"）逐级解析为 window 下的实际函数引用 */
    resolveFunc: function (path) {
        var parts = path.split('.');
        var obj = window;
        for (var i = 0; i < parts.length; i++) {
            if (obj == null) return undefined;
            obj = obj[parts[i]];
        }
        return typeof obj === 'function' ? obj : undefined;
    },

    /**
     * 求值行级可见条件 visible_rule（契约见 docs/action-system-design.md §14）
     * 支持完整格式 {"condition":"AND","rules":[{field,op,value}]}（condition 缺省 AND）与
     * 简化格式 {"field": value}（eq 语义）/ {"field":[v1,v2]}（in 语义）。
     * op：eq|neq|gt|gte|lt|lte|in|nin；值比较宽松（'0'==0），字段缺失/为空的数值比较判不满足。
     * 用于行内按钮显隐（formatter.actions 按行过滤）与行内编辑可用性（列 editRule）。
     * 规则为空/非法/未知 op → 恒 true（不限制，向后兼容）。
     */
    visibleRuleMatch: function (row, rule) {
        if (!rule) return true;
        if (typeof rule === 'string') {
            try { rule = JSON.parse(rule); } catch (e) { return true; }
        }
        if (!rule || typeof rule !== 'object') return true;

        var rules = [];
        var cond = 'AND';
        if (Array.isArray(rule.rules)) {
            // 完整格式
            cond = String(rule.condition || 'AND').toUpperCase() === 'OR' ? 'OR' : 'AND';
            rules = rule.rules;
        } else {
            // 简化格式：单条件对象 {field: value} / {field:[v1,v2]}；跳过保留键
            for (var f in rule) {
                if (Object.prototype.hasOwnProperty.call(rule, f) && f !== 'condition' && f !== 'rules') {
                    rules.push({ field: f, op: Array.isArray(rule[f]) ? 'in' : 'eq', value: rule[f] });
                }
            }
        }
        if (!rules.length) return true;

        // 宽松数值化：可转数值转数值（'0'→0、'2.5'→2.5），否则原样保留用于宽松相等比较
        function num(x) {
            if (x === null || x === undefined || x === '') return x;
            var n = Number(x);
            return isNaN(n) ? x : n;
        }
        // 单条规则求值
        function matchOne(r) {
            if (!r || typeof r !== 'object') return true;
            var v = row ? row[r.field] : undefined;
            var op = r.op || 'eq';
            if (op === 'eq') return v == r.value;       // 宽松相等：'0'==0、null==null
            if (op === 'neq') return !(v == r.value);
            if (op === 'in' || op === 'nin') {
                var arr = Array.isArray(r.value) ? r.value : [r.value];
                var hit = false;
                for (var i = 0; i < arr.length; i++) {
                    if (arr[i] == v) { hit = true; break; }
                }
                return op === 'in' ? hit : !hit;
            }
            // 数值比较：任一参与方为空则判不满足
            var a = num(v), b = num(r.value);
            if (a === null || a === undefined || a === '' || b === null || b === undefined || b === '') return false;
            if (op === 'gt')  return a > b;
            if (op === 'gte') return a >= b;
            if (op === 'lt')  return a < b;
            if (op === 'lte') return a <= b;
            return true; // 未知 op：不限制
        }
        if (cond === 'OR') {
            for (var j = 0; j < rules.length; j++) {
                if (matchOne(rules[j])) return true;
            }
            return false;
        }
        for (var k = 0; k < rules.length; k++) {
            if (!matchOne(rules[k])) return false;
        }
        return true;
    },

    /**
     * 只读单元格文本：行不满足列 editRule（updateField 行内编辑可见条件）时替代编辑控件展示。
     * 复用 label/badge 的值映射：静态 formatMap 优先，其次 SQL 数据源 FMTMAP，最后原值。
     */
    readonlyCell: function (c, value) {
        if (value === null || value === undefined || value === '') return '';
        var m = c.formatMap || {};
        var sm = (window.FMTMAP && window.FMTMAP[c.field]) || {};
        return String(value).split(',').map(function (v) {
            v = v.trim();
            return m[v] !== undefined ? m[v] : (sm[v] !== undefined ? sm[v] : v);
        }).join(' ');
    },

    /** 收集所有 [data-search-field] 元素的值，构造查询参数对象 */
    collectParams: function () {
        var p = {};
        $('[data-search-field]').each(function () {
            // 优先使用 data-search-key，其次取元素 id
            var key = $(this).data('search-key') || $(this).attr('id');
            var v = $(this).val();
            if (v !== '') p[key] = v;
        });
        return p;
    },

    /**
     * 读取所属列表 data-url 上的 URL 上下文查询参数（声明驱动，2026-09-08）
     * data-url 由控制器在生成时按 url_filter_fields 声明拼接上下文过滤参数并渲染成
     * 静态值（如 "Field/index?menu_id=2"、"TableRelation/index?table_id=13"），
     * 与后端控制器 GET 兜底、add/update 表单预填同源。
     * 供 actionAdd（新增弹窗透传宿主键）、actionServiceForm（type19 参数弹窗透传）、
     * actionCallService（data-check=0 一键动作定位当前宿主操作对象）三处统一消费，
     * 取代各自的 location.search / menu_id 硬编码特判（menu_id/table_id/app_id 全声明覆盖）。
     * 请求未带上下文（data-url 无 ? 或值全空）时返回空对象，调用方按原语义兜底。
     *
     * @param {string} tableId 所属表格 id（bindAction 已由 DOM 或 toolbar 名反推）
     * @returns {Object} 值非空的上下文参数键值映射
     */
    listContextQuery: function (tableId) {
        var q = {};
        var listUrl = (tableId && $('#' + tableId).length)
            ? ($('#' + tableId).data('url') || '') : '';
        var qi = listUrl.indexOf('?');
        if (qi < 0) return q;
        var parts = listUrl.substring(qi + 1).split('&');
        for (var i = 0; i < parts.length; i++) {
            var kv = parts[i].split('=');
            var k = decodeURIComponent(kv[0] || '');
            var v = kv[1] !== undefined ? decodeURIComponent(kv[1]) : '';
            // 仅收录值非空的上下文参数：data-url 在请求未带上下文时仍会拼出
            // 形如 "?table_id=" 的空值段（模板表达式求值为空串），跳过即可
            if (!k || v === '') continue;
            q[k] = v;
        }
        return q;
    },

    /**
     * 把所属列表 URL 上下文查询参数（值非空）拼接到目标相对 URL（控制器/方法路径）
     * actionAdd（新增弹窗透传宿主键）/ actionServiceForm（type19 参数弹窗透传）共用，
     * 消除各自重复的拼接循环；无上下文（data-url 无 ? 或值全空）返回原 URL。
     *
     * @param {string} url     目标相对 URL（如 "TableRelation/add"）
     * @param {string} tableId 所属表格 id
     * @returns {string} 拼接上下文参数后的 URL
     */
    appendContextQuery: function (url, tableId) {
        var ctx = gtsys.listContextQuery(tableId);
        for (var k in ctx) {
            if (!ctx.hasOwnProperty(k)) continue;
            url += (url.indexOf('?') >= 0 ? '&' : '?')
                + encodeURIComponent(k) + '=' + encodeURIComponent(ctx[k]);
        }
        return url;
    },

    /**
     * 解析上传类字段存储值：条目以 | 分隔，条目内 URL 与描述以 @@ 分隔（url@@描述，
     * 描述为 encodeURIComponent 百分号编码）。无 @@ 视为无描述 → 存量 url1|url2 天然兼容。
     * 三处消费方共用：列表 formatter（gtsys-format.js imageslist）、预览（gtsys-preview.js）、
     * 后端解析为 app/common.php upload_items()（改一侧必须同步另一侧）。
     * @param   {String} value 字段值
     * @returns {Array}  [{url: 原始URL, desc: 原始描述}]（已去空条目）
     */
    parseUploadItems: function (value) {
        var items = [];
        var segments = String(value === null || value === undefined ? '' : value).split('|');
        for (var i = 0; i < segments.length; i++) {
            var seg = $.trim(segments[i]);
            if (!seg) continue;
            var pos = seg.indexOf('@@');
            var url = pos === -1 ? seg : seg.substring(0, pos);
            var desc = '';
            if (pos !== -1) {
                try {
                    desc = decodeURIComponent(seg.substring(pos + 2));
                } catch (e) {
                    // 非法百分号序列（存量/异常数据）按原文兜底，不因解码失败丢条目
                    desc = seg.substring(pos + 2);
                }
            }
            if (url) items.push({ url: url, desc: desc });
        }
        return items;
    },

    /** HTML 属性值转义（描述/文案写入 title、alt、value 等属性前必须转义） */
    escapeAttr: function (str) {
        return String(str === null || str === undefined ? '' : str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    },

    /**
     * JS 字符串字面量编码（**内联事件属性专用**；2026-09-30 新增，修 ULID 行内编辑全线失效）
     *
     * 为什么必须有：行内编辑控件（`gtsys-format.js` 的 select/input/switch/incDec/arrow/sort）
     * 把主键拼进内联事件，形如
     * `onchange="gtsys.saveField('Action/updateField',<pk>,'action_name',this.value)"`。
     * 历史主键是自增整数，裸拼合法；**主键 ULID 化后**（26 位字母数字、常以数字开头）裸拼产出
     * `…,01M3GD6MJ5ANP6JCA3CR05JG2H,'action_name'…` —— 不是合法 JS 字面量，事件处理器**编译期**
     * 抛 `SyntaxError: Invalid or unexpected token`：页面加载不报错、**改值那一刻才炸**，且提交从不发出
     * （2026-09-30 实测：动作管理 56 行 × 8 列 = 448 个可编辑单元格 100% 编译失败）。
     *
     * 为什么是**单引号**字面量：内联事件写在双引号 HTML 属性里，`JSON.stringify` 产出的双引号会截断
     * 属性；故值里的 `"` 一律写成 `\x22`（属性文本中不出现裸引号），`'` / `\` 走 JS 转义，
     * `<` 写 `\x3c` 防 HTML 解析歧义。
     *
     * 注意：**数字主键同样加上引号**（统一为字符串字面量）——后端行内接口按主键字段查库
     * （`where('id', $pk)`），字符串与数字等价，且免去"整数/ULID 两套拼法"的分支。
     *
     * @param {*} v 任意值（null/undefined → 空串）
     * @returns {String} 形如 `'01M3GD…'` 的 JS 字符串字面量（含首尾单引号）
     */
    jsStr: function (v) {
        return "'" + String(v === null || v === undefined ? '' : v)
            .replace(/\\/g, '\\\\')
            .replace(/'/g, "\\'")
            .replace(/"/g, '\\x22')
            .replace(/\r/g, '\\r')
            .replace(/\n/g, '\\n')
            .replace(/</g, '\\x3c') + "'";
    },

    /**
     * 复制文本到剪贴板（ULID 列「复制 ID」按钮的落点，2026-09-30 新增）
     *
     * 两级通道，覆盖安全上下文与非安全上下文：
     *   ① state安全上下文（https / localhost）走 navigator.clipboard.writeText（异步、需权限）；
     *   ② 兜底同步通道 textarea + document.execCommand('copy')——http 站点与老浏览器可用
     *      （项目内先例：gtsys-apidebug.js 的 copyCurl）。
     * 复制结果以**按钮自身的轻量反馈**呈现（图标短暂换成对勾 / 失败换成叉），不弹层打断列表浏览。
     *
     * @param {String} text 待复制文本（空值直接返回 false，不做任何动作）
     * @param {Object} [el] 触发的按钮 DOM，用于视觉反馈；可省略（省略时静默复制）
     * @returns {Boolean} 是否已发起复制（异步通道的结果由反馈呈现）
     */
    copyText: function (text, el) {
        text = (text === null || text === undefined) ? '' : String(text);
        if (text === '') { return false; }
        // 反馈：图标换对勾/叉并高亮，1.2s 后还原；多次点击以最后一次为准
        var feedback = function (ok) {
            if (!el || !el.innerHTML) { return; }
            var old = el.getAttribute ? el.getAttribute('data-copy-icon') : '';
            if (!old) {
                old = el.innerHTML;
                if (el.setAttribute) { el.setAttribute('data-copy-icon', old); }
            }
            el.innerHTML = '<i class="fa ' + (ok ? 'fa-check' : 'fa-times') + '"></i>';
            el.style.color = ok ? '#5fb878' : '#ff5722';
            setTimeout(function () {
                el.innerHTML = old;
                el.style.color = '';
            }, 1200);
        };
        // ① 现代异步 API（不可用时直接回落 ②）
        if (window.navigator && navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(
                function () { feedback(true); },
                function () { feedback(gtsys.copyFallback(text)); }
            );
            return true;
        }
        feedback(gtsys.copyFallback(text));
        return true;
    },

    /**
     * 复制兜底通道：临时 textarea + document.execCommand('copy')
     * textarea 固定定位到视口外且 readonly，避免复制瞬间页面滚动/弹出软键盘
     * @param {String} text 待复制文本
     * @returns {Boolean} execCommand 是否报告成功
     */
    copyFallback: function (text) {
        var ta = document.createElement('textarea');
        ta.value = text;
        ta.setAttribute('readonly', 'readonly');
        ta.style.position = 'fixed';
        ta.style.top = '0';
        ta.style.left = '-9999px';
        document.body.appendChild(ta);
        ta.select();
        var ok = false;
        try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
        document.body.removeChild(ta);
        return ok;
    },

    /**
     * 「复制」按钮的行内入口（formatter 输出的 a[data-copy] 直接调它）
     * 从 data-copy 取完整值后交给 copyText，并返回 false 阻止 href 跳转
     * @param {Object} el 触发按钮 DOM
     * @returns {Boolean} 恒 false
     */
    copyEl: function (el) {
        var text = (el && el.getAttribute) ? (el.getAttribute('data-copy') || '') : '';
        gtsys.copyText(text, el);
        return false;
    },

    /**
     * 行数据 URL 占位替换（{pk} 与任意 {行字段}，2026-09-14 由 cellOpen 抽出为通用工具）
     *
     * 占位符约定与 cell_click_url 一致（见 docs/cd_field-cell-click-design.md §3）：
     * - {pk}：行主键（行内按钮传 rowId / 表格 data-pk-id 取值；缺省回退 row 的主键别名）
     * - {字段名}：行数据同名列，如应用管理「跳转应用」动作 jump=`{entry_url}`
     *   （entry_url 由业务层列表数据注入，随行的 app_type/app_dir 变化）
     * - **值为空串/空值时视为未命中**（保留原文）：空值替换会把 URL 变成空地址
     *   （如 cli 应用 entry_url=''→ 打开 /sys/），保留原文交由 hasUnfilledPlaceholder 判定更安全；
     * - 未命中的键保留原文并由调用方决定处置（hasUnfilledPlaceholder 判定 → 不渲染/拦截），
     *   不静默产生空参 URL；同时 console.warn 便于排查。
     *
     * @param {string} url 含占位符的 URL 模板
     * @param {Object} row 行数据对象（可为空：工具栏按钮无行数据）
     * @param {string|number} [pk] 行主键值（缺省时回退 row[pkField] 同名键）
     * @returns {string} 替换后的 URL；入参为空时返回 ''
     */
    fillRowUrl: function (url, row, pk) {
        if (url === null || url === undefined) return '';
        var tpl = String(url);
        var pkVal = (pk === null || pk === undefined) ? '' : pk;
        var out = tpl.replace(/\{([A-Za-z_][A-Za-z0-9_]*)\}/g, function (m, name) {
            if (name === 'pk' && pkVal !== '') return pkVal;
            if (row && row[name] !== undefined && row[name] !== null && row[name] !== '') return row[name];
            if (window.console && typeof console.warn === 'function') {
                console.warn('[gtsys] 占位符 {' + name + '} 在行数据中不存在或为空，URL 保留原文：' + tpl);
            }
            return m;
        });

        // 查询串 / 锚点归一（2026-12-01、2026-12-02 两起实测缺陷，都是"占位符展开后改写了后半段"）：
        //
        // ① 双 `?`：占位符解析出的值自带查询串时，生成期拼上去的 `?src_menu_id=…` 会与它撞车 ——
        //    实测 /admin/Site/index 的「访问网站」拿到 `/siteweb/?site=expo?src_menu_id=…`，
        //    后一个 `?` 被当成查询值，前台站点解析失败；
        // ② 锚点被污染：生成期把参数追加到**整串末尾**，模板里有 `#` 锚点时参数就落进了片段 ——
        //    实测 /admin/SiteMenu/index 的「预览」拿到 `/siteweb/?site=expo#core-features&src_menu_id=…`，
        //    浏览器按 id `core-features&src_menu_id=…` 找锚点，必然找不到。
        //
        // 生成期的 appendQuery 只看**模板**（那时占位符还没展开），管不到这里，故在替换完成后兜底：
        // 先把片段里被追加的参数挪回查询串，再把第二个及以后的 `?` 降级为 `&`。
        var hi = out.indexOf('#');
        var head = hi === -1 ? out : out.slice(0, hi);
        var frag = hi === -1 ? '' : out.slice(hi + 1);
        // 片段里出现 `&`/`?` 说明生成期追加的参数落进了 `#` 之后（分隔符可能是 ? 或 &，
        // 取决于模板里当时有没有查询串），按第一个分隔符切开：前者当参数，后者留作锚点。
        var sep = frag.search(/[&?]/);
        if (sep !== -1) {
            var extra = frag.slice(sep + 1);
            frag = frag.slice(0, sep);
            head += (head.indexOf('?') === -1 ? '?' : '&') + extra;
        }
        var q = head.indexOf('?');
        if (q !== -1 && head.indexOf('?', q + 1) !== -1) {
            head = head.slice(0, q + 1) + head.slice(q + 1).replace(/\?/g, '&');
        }
        return hi === -1 ? head : head + '#' + frag;
    },

    /**
     * 是否仍含未解析的行数据占位符（{字段名}）
     * 行按钮渲染/动作执行前的兜底判定：仍含占位符说明该行缺少目标列（如 cli 应用无入口地址），
     * 此时不渲染按钮 / 拦截动作并提示，避免打开 404 地址。
     * @param {string} url
     * @returns {boolean}
     */
    hasUnfilledPlaceholder: function (url) {
        return /\{[A-Za-z_][A-Za-z0-9_]*\}/.test(String(url === null || url === undefined ? '' : url));
    },

    /**
     * URL 解析：外链（http(s):// 或 //）与域内绝对路径（以 / 开头）原样返回，
     * 其余站内相对路径补当前应用前缀 Feng.ctxPath（与 openMenuTab/actionView 的约定一致）。
     * 绝对路径用于**跨应用**跳转（如 /admin/Index/index.html，拼 ctxPath 会得到 /sys/admin/...）。
     * @param {string} u
     * @returns {string}
     */
    resolveRowUrl: function (u) {
        var url = String(u === null || u === undefined ? '' : u);
        return (/^https?:\/\//i.test(url) || url.indexOf('//') === 0 || url.charAt(0) === '/')
            ? url : Feng.ctxPath + '/' + url;
    },

    /**
     * 读取界面词条（服务端注入的 window.GTSYS_LANG，来自 cd_ui_lang 当前语言包）
     *
     * 注：admin/sys 应用的界面词条机制已于 2026-09-15 移除（无 GTSYS_LANG 注入），
     * 本函数恒返回调用方传入的 fallback 中文原文，保留仅为兼容既有调用写法。
     *
     * @param {string} key      词条键（约定 {域}_{对象id}_{属性}，如 field_341_name）
     * @param {string} fallback 缺词条时的回退文案
     * @returns {string}
     */
    t: function (key, fallback) {
        var pack = window.GTSYS_LANG || {};
        var k = String(key === null || key === undefined ? '' : key).toLowerCase();
        var v = k ? pack[k] : undefined;
        if (v === undefined || v === null || v === '') {
            return fallback === undefined ? k : fallback;
        }
        return String(v);
    },

    /**
     * 通用图片渲染端点 `/api/pic/show` 的拼 src 工具
     *
     * 原先住在独立的 `gtsys-imageurl.js`（2026-10-09），但它只有这一个函数、约 1.2KB，
     * 且**零调用点**（设计里是给字段模板/动作将来拼图 URL 用的预留工具）——
     * 2026-10-10 层级收敛：并入 core，避免为单个纯函数多占一个文件与一处容器引入。
     * 设计：docs/superpowers/specs/2026-10-09-api-pic-render-design.md §8。
     * 用法：img.src = gtsys.imageUrl({src: 'md5hash', template: 'poster_v2', matting: '1', tx: '标题', ctx: {name: '甲'}});
     * 端点免验 + ETag 缓存：同参数重复引用走浏览器 304，不重复渲染、不重复扣点。
     *
     * @param {Object} opts {src, template, matting, tx, ctx:{k:v}}
     * @returns {string} 形如 /api/pic/show?src=…&template=…
     */
    imageUrl: function (opts) {
        opts = opts || {};
        var params = [];
        function push(k, v) {
            if (v !== undefined && v !== null && v !== '') {
                params.push(encodeURIComponent(k) + '=' + encodeURIComponent(v));
            }
        }
        push('src', opts.src);
        push('template', opts.template);
        push('matting', opts.matting);
        push('tx', opts.tx);
        var ctx = opts.ctx || {};
        Object.keys(ctx).forEach(function (k) {
            // 键名形态与服务端 parse 的白名单一致（[A-Za-z0-9_]{1,32}）
            if (/^[A-Za-z0-9_]{1,32}$/.test(k)) {
                push('ctx[' + k + ']', ctx[k]);
            }
        });
        return '/api/pic/show?' + params.join('&');
    }
    };
    for (var k in part) {
        if (Object.prototype.hasOwnProperty.call(part, k)) { gtsys[k] = part[k]; }
    }
})();

// 启动：gtsys-*.js 均为 head 同步脚本，DOM ready 必然晚于它们全部执行完，
// 故此处注册的 init() 运行时各模块方法均已挂载（原 gtsys.js 末尾同款）。
$(document).ready(function () { gtsys.init(); });

// 兼容别名（2026-10-10）：图片端点拼 URL 工具原先是独立文件导出的全局函数 `gtsysImageUrl`，
// 并入 core 后保留同名全局量（零调用点，保留别名只为不改变既有对外契约）。
window.gtsysImageUrl = function (opts) { return gtsys.imageUrl(opts); };
