/**
 * gtsys 通用交互引擎 · 数据表引擎（Bootstrap Table 初始化 / 刷新 / 选中 / 吸顶）
 *
 * 2026-09-08 由原 public/admin/js/gtsys.js 按依赖组拆分（方法文本零改动，仅改包装：
 * 方法挂到全局 gtsys 命名空间；模块间经 gtsys.xxx 运行期调用，加载顺序见
 * app/sys/view/common/_container.html —— 需在 gtsys-core.js 之后加载）。
 */
/* 依赖：gtsys-core.js 先行（window.gtsys 已存在） */
(function () {
    var part = {

    // ================================================================
    // 2. 数据表引擎
    // ================================================================

    /**
     * 初始化 Bootstrap Table 列表
     * 从 $table 的 data-* 属性读取配置，覆盖 Bootstrap Table 默认行为。
     * 支持 data-url/data-page-size/data-toolbar/data-columns 等核心属性，
     * 以及树形列表、合计、导出、固定表头等扩展能力。
     */
    initTable: function ($table) {
        // 存储主键字段名，供动作处理器和表格操作使用
        $table.data('_pkId', $table.data('pk-id') || 'id');

        // URL 筛选条件回填控件（2026-11-18 第 8 轮评审）：必须在初始化取数**之前**，
        // 否则首帧列表已按 URL 筛过、控件却空着，用户看不出当前条件。
        gtsys.fillSearchFromUrl();

        // 深拷贝默认列：列偏好 merge 会就地修改列对象（visible 等），拷贝可保证重复初始化幂等
        var columns = $.extend(true, [], $table.data('columns') || []);
        // 将 columns 中字符串形式的 formatter/footerFormatter 转为 window 下的实际函数
        gtsys.resolveColumnFormatters(columns);
        // ---- 每用户列偏好（显示列 + 列序）----
        // 偏好键 = data-menu-id + data-view-name（ViewGenerator 生成期输出，设计见
        // docs/superpowers/specs/2026-09-06-user-column-preference-design.md）；
        // 先按本地缓存同步 merge（首帧即上次设置），服务端偏好随后异步校正（见本方法末尾）
        // 主键可为 ULID（2026-09-26）：取值走 menuKeyOf（**不得 parseInt**，ULID 会被截成 1）
        var prefMenuId = gtsys.columnPref.menuKeyOf($table.data('menu-id'));
        var prefView   = $table.data('view-name') || 'index';
        if (prefMenuId) {
            columns = gtsys.columnPref.apply(columns, gtsys.columnPref.load(prefMenuId, prefView));
        }
        // 维度列预热（2026-12-02）：上下文条（站点/门店…）已锁定具体一条时，该列每行同值、纯占宽度，
        // 初始就置 visible=false —— 否则首帧会先显示、再被侧栏的 post-body 隐藏（闪一下）。
        // 放在列偏好 merge **之后**：本条是"当前上下文下的必然隐藏"，优先级高于用户偏好。
        var scopeBoot = window.gtsysScope || window.gtsysSiteScope
            || (window.gtsys && (window.gtsys.scope || window.gtsys.siteScope));
        if (scopeBoot && typeof scopeBoot.isEnabled === 'function' && scopeBoot.isEnabled()
            && typeof scopeBoot.field === 'function' && scopeBoot.current()) {
            var scopeBootField = scopeBoot.field();
            for (var sc = 0; sc < columns.length; sc++) {
                if (columns[sc] && columns[sc].field === scopeBootField) {
                    columns[sc].visible = false;
                }
            }
        }
        var opts = {
            url: Feng.ctxPath + '/' + $table.data('url'),
            method: 'post',
            sidePagination: 'server',           // 默认服务端分页（树形模式自动切换为 client）
            // 分页控件默认开启（数据超过一页即可翻页），与后端 indexList/recycleList 的
            // page/limit 分页约定配套；个别页面无需分页时可在 table 上加 data-pagination="false" 关闭，
            // 树形列表（tree-config）随后在下方显式关闭分页。
            pagination: $table.data('pagination') !== false,
            pageSize: $table.data('page-size') || 20,
            pageList: $table.data('page-list') || [20, 50, 100, 500],
            toolbar: $table.data('toolbar') || ('#' + $table.attr('id') + 'Toolbar'),
            // 空态分流（I4，2026-11-12）：「筛选无结果」与「真无数据」给不同文案与下一步，
            // 取代 bootstrap-table 默认的一句“没有找到匹配的记录”。
            formatNoMatches: function () {
                return gtsys.emptyStateHtml($table.attr('id'));
            },
            columns: columns,
            sortable: $table.data('sortable') !== false,
            showColumns: $table.data('show-columns') !== false,
            showRefresh: $table.data('show-refresh') !== false,
            showToggle: true,
            icons: {
                refresh: 'glyphicon-repeat',
                toggle: 'glyphicon-list-alt',
                columns: 'glyphicon-list'
            },
            clickToSelect: true,                 // 点击行即选中（配合 checkbox/radio 列）
            queryParams: function (p) {
                // Bootstrap Table v1.11 服务端分页默认按 offset/limit 提交参数，
                // 而后端生成控制器（index/recycle）统一接收 page/limit：
                // 这里将 offset 换算为页码 page = offset/limit + 1 并剔除 offset，
                // 其余参数（sort/order/limit 及搜索条件）原样透传，保证翻页真正生效。
                // A8（2026-10-22）：URL 上的搜索条件作为**兜底**合并进来。
                // 优先级：分页/排序参数(p) < URL 搜索条件 < 表单当前值(collectParams) ——
                // 表单值最高，保证"用户在页面上改了条件"永远压过 URL 里的旧值。
                // **读**放在这里安全（每次请求都跑，但读 URL 是幂等的）；
                // **写**在 `search()` 里（语义事件），不在这里 —— 否则翻页也会改 URL。
                var q = $.extend({}, p, gtsys.readSearchUrl(), gtsys.collectParams());
                // 上下文作用域（2026-12-02）：列表默认只看「当前上下文」（站点/门店/租户…由
                // window.GT_SCOPE 配置，默认 site_id）。判定与记忆都在 public/admin/js/gtsys-site-scope.js。
                // 这里做一次注入：**URL / 表单 / 分页参数都没给该字段时**才补默认值，
                // 保证「用户在搜索栏显式选了全部」或「URL 带条件」永远压过默认值。
                // API 名做了三代兼容：gtsysScope（新）/ gtsysSiteScope（旧）/ gtsys.scope|siteScope（命名空间）。
                var scopeApi = window.gtsysScope || window.gtsysSiteScope
                    || (window.gtsys && (window.gtsys.scope || window.gtsys.siteScope));
                if (scopeApi && typeof scopeApi.isEnabled === 'function' && scopeApi.isEnabled()) {
                    var scopeFieldName = (typeof scopeApi.field === 'function') ? scopeApi.field() : 'site_id';
                    var scopeValue = scopeApi.current();
                    if (scopeValue && (q[scopeFieldName] === undefined || q[scopeFieldName] === null || q[scopeFieldName] === '')) {
                        q[scopeFieldName] = scopeValue;
                    }
                }
                if (typeof p.offset !== 'undefined' && p.offset !== null) {
                    var pageSize = parseInt(p.limit, 10) || 20;
                    q.page = Math.floor(parseInt(p.offset, 10) / pageSize) + 1;
                }
                // 选择页「已选值预查」（picker_value，2026-09-22）：
                // 选择页骨架把父表单当前已选主键**渲染期**输出到 table 的 data-picker-value-once 属性
                // （不能靠骨架脚本设 data —— `gtsys-core.js` 的 ready 回调早于骨架 ready，
                // 首次请求在骨架脚本执行前已发出，详见 skeleton/select.php 的说明）；
                // 本处**仅首次请求**带上该参数，随即将缓存清空 —— 后端按主键精确过滤，把已选记录
                // 先查出来（否则 id 序靠前的老记录根本不在首页），而用户一旦搜索/重置/翻页，
                // 参数已清空 → 自动回到全量列表，改选不受阻。未设置时零开销、行为不变。
                var pickerOnce = $table.data('picker-value-once');
                if (pickerOnce !== undefined && pickerOnce !== null && pickerOnce !== '') {
                    q.picker_value = pickerOnce;
                    $table.data('picker-value-once', '');
                }
                delete q.offset;
                return q;
            },
            responseHandler: function (res) {
                // 树形列表（tree-config 非空）由 initTable 切换为 client 分页后，
                // bootstrap-table v1.11 的 load() 只接受数组（或 {data:[...]}），
                // 若仍返回 {rows,total} 会被取 b.data → undefined，导致整表空白；
                // 故按分页模式分支：client 返回行数组，server 返回 {rows,total}。
                if (opts.sidePagination === 'client') {
                    return res.data || [];
                }
                return { rows: res.data, total: res.count };
            }
        };
        var height = $table.data('height');
        if (height) opts.height = height;
        // 加载成功回调：通过 data-on-load-success 指定函数名（如 \"myHandler\"）
        var callback = $table.data('on-load-success');
        if (callback && typeof window[callback] === 'function') {
            opts.onLoadSuccess = window[callback];
        }
        // 合计行（Footer）：配合 columns 中的 footerFormatter 使用
        if ($table.data('show-footer')) {
            opts.showFooter = true;
            // 空表隐藏合计行（2026-11-02 UI 走查）：无数据时 BT 会插入 `<tr class="no-records-found">`，
            // 而合计行仍按全部列渲染出一整排空格 —— 页面上同时出现"没有找到匹配的记录"和"合计"，
            // 看起来像渲染错误。判据用 no-records-found（BT 自己的空数据标记），不动有数据时的合计。
            opts.onPostBody = function () {
                var $tbody = $table.find('tbody');
                var isEmpty = $tbody.find('tr.no-records-found').length > 0 || $tbody.find('tr').length === 0;
                $table.closest('.fixed-table-container').find('.fixed-table-footer').toggle(!isEmpty);
            };
        }
        // 分页跳页（ADM-002，2026-11-25）：服务端分页才有页码，长列表可直达。
        // 保留可能已存在的 onPostBody（合计行），在其后追加跳页控件注入（幂等）。
        if (opts.pagination) {
            var prevPostBody = opts.onPostBody;
            opts.onPostBody = function (data) {
                if (typeof prevPostBody === 'function') prevPostBody.call(this, data);
                gtsys.ensurePageJump($table, opts);
            };
        }
        // 导出功能（需加载 tableExport.js 插件）
        if ($table.data('show-export')) {
            opts.showExport = true;
            opts.exportTypes = $table.data('export-types') || ['json', 'xml', 'csv', 'txt', 'sql', 'excel'];
        }
        // 固定表头：滚动时表头始终可见
        if ($table.data('sticky-header')) opts.stickyHeader = true;
        // 行样式回调：根据行数据动态设置背景色/字体等（如禁用行变灰）
        var rowStyle = $table.data('row-style');
        if (rowStyle && typeof window[rowStyle] === 'function') {
            opts.rowStyle = window[rowStyle];
        }
        // 明细行展开：点击 + 号展开子行，配合 data-detail-formatter 函数名使用
        if ($table.data('detail-view')) {
            opts.detailView = true;
            var df = $table.data('detail-formatter');
            if (df && typeof window[df] === 'function') {
                opts.detailFormatter = window[df];
            }
        }
        // 树形列表模式：tree_config 格式为 "pid_field,title_field"；
        // 切换为客户端渲染并关闭分页，设定父子关联字段（parentIdField=pid 字段，treeShowField=显示字段）
        var tree = $table.data('tree-config');
        if (tree) {
            var treeParts = tree.split(',');
            opts.sidePagination = 'client';
            opts.pagination = false;
            opts.treeView = true;
            opts.parentIdField = treeParts[0] || '';
            opts.treeShowField = treeParts[1] || '';
        }
        // 默认排序：格式为 \"fieldName asc\" 或 \"fieldName desc\"；
        // 后端 defaultOrderby 契约支持多字段 \"field dir[, field dir]\"，前端仅取首组，
        // 否则 sortOrder 会被截成 \"asc,\" 之类非法值发给后端导致 ORDER BY 语法错误（整表空白）
        var order = $table.data('default-order');
        if (order) {
            var parts = order.split(',')[0].trim().split(/\s+/);
            opts.sortName = parts[0];
            opts.sortOrder = parts[1] || 'desc';
        }
        // 单元格点击（cell_click）：存在含 cellClick 的列才注册 onClickCell，避免影响既有表格
        // （Bootstrap Table v1.11 点击 td 触发 click-cell.bs.table → onClickCell(field,value,row,$el)）
        for (var ci = 0; ci < columns.length; ci++) {
            if (columns[ci] && columns[ci].cellClick) {
                opts.onClickCell = function (field, value, row, $el) {
                    return gtsys.cellOpen($table, field, value, row, $el);
                };
                break;
            }
        }
        $table.bootstrapTable(opts);

        // 树形列表补画（2026-12-02）：bootstrap-table-treeview 只在 initBody 之后画一次树；
        // 之后任何一次 body 重绘（列偏好异步校正、维度列隐藏、数据刷新）都会重建 <td> 而
        // 保留 <tr class="tree-row"> —— 表现就是"树行标记还在、缩进和折叠开关却不见了"
        // （实测：内容分类首屏有 tree-row 但 0 个 toggle/guide）。这里每次重绘后补画一次。
        if (opts.treeView) {
            $table.on('post-body.bs.table', function () {
                var treeInst = $table.data('bootstrap.table');
                if (treeInst && typeof treeInst.renderTree === 'function') {
                    try { treeInst.renderTree(); } catch (e) { /* 防御：补画失败不影响列表 */ }
                }
            });
        }

        // 工具栏层级与批量前置条件（2026-11-12，G1/G2）：
        // 主操作只留一个实心色、删除改描边危险色、其余降为次色；需选行的按钮在未勾选时禁用。
        gtsys.applyToolbarHierarchy($table);

        // 页签溢出治理（2026-11-20）：.layui-tab-title 已改为可横滚 + 两端渐隐（gtsys-cell.css）。
        // 应用/数据源多时，当前选中页签会落在可视区外（菜单管理实测 16 个应用溢出 98px），
        // 用户看不出自己处在哪个应用下 —— 这里把它滚进视口（inline:nearest 只做最小滚动）。
        var $curTab = $('.layui-tab-title > li.layui-this');
        if ($curTab.length && $curTab[0].scrollIntoView) {
            $curTab[0].scrollIntoView({ inline: 'nearest', block: 'nearest' });
        }

        // 搜索字段标签与 placeholder 去重（2026-11-20）：生成器把字段名同时写进
        // input-group-btn 标签和输入框 placeholder，单行搜索区会读成「模块标题 | 模块标题」。
        // 标签已置顶（gtsys-form.css），placeholder 改为「请输入 + 字段名」即不再重复。
        // 只改与标签完全相同的 placeholder，自定义过 placeholder 的字段不动。
        $('#searchForm .input-group').each(function () {
            var $g = $(this);
            var label = $.trim($g.find('.input-group-btn .btn').first().text());
            var $input = $g.find('input[data-search-field]');
            if (label && $input.length && $input.attr('placeholder') === label) {
                $input.attr('placeholder', '请输入' + label);
            }
        });

        // 操作列吸附开关（2026-11-20）：只在横向滚动后给表格加 .gtsys-op-sticky
        // （样式见 gtsys-cell.css）。常驻吸附会遮住视口右侧 2~5 列 —— 1024px 下
        // 实测「生成数据库表」只剩一个"生"字露出，用户会以为列丢了；
        // 滚动后才吸附符合"冻结列浮现"的直觉，且滚到最右时操作列回原位、不遮内容。
        (function () {
            var $body = $table.closest('.bootstrap-table').find('.fixed-table-body').first();
            if (!$body.length) { return; }
            var syncSticky = function () {
                $table.toggleClass('gtsys-op-sticky', $body.scrollLeft() > 2);
            };
            $body.off('scroll.gtsticky').on('scroll.gtsticky', syncSticky);
            syncSticky();
        })();

        // 列偏好：工具栏注入「列设置」入口 + 服务端偏好异步校正（本地无缓存时按服务端重载一次）
        // 判空**必须与上方口径一致用真值判断**（2026-09-29 修复）：menu_id 已全量 ULID，
        // 旧写法对该变量做 `> 0` 数值比较会走 ToNumber('01M38Z…') = NaN，比较恒 false
        // → 「列设置」按钮在所有列表页静默消失（功能整体不可用），且服务端偏好永不校正。
        if (prefMenuId) {
            gtsys.columnPref.bindToolbar($table);
            gtsys.columnPref.sync($table, prefMenuId, prefView);
        }

        // 底部合计行横向滚动布局 + 列宽像素锁定（2026-09-09 横向滚动上移；2026-09-11 列宽锁定）：
        // 开启合计行的表格把横向滚动从 .fixed-table-body 上移到 .fixed-table-container，
        // 使横向滚动条落到合计行下方（合计行与数据列随同一滚动条对齐滚动）；
        // 并把表头列宽逐列复制到合计行，消除「合计行错位」（BT 自带 fitFooter 只是近似对齐）
        if ($table.data('show-footer')) {
            // 注入合计行专用 class（此字面量被 tests/Unit/Builder/ListSummaryFooterTest 契约锁定，勿改写链式写法）
            $table.closest('.fixed-table-container').addClass('gtsys-footer-scroll');
            var $footerContainer = $table.closest('.fixed-table-container');
            gtsys.syncFooterWidths($table);
            if (!$table.data('gtsysFooterDone')) {
                $table.data('gtsysFooterDone', true);
                var syncFooterSoon = function () {
                    // BT 的 fitFooter 用 setTimeout(0) 异步执行，故延后一拍；
                    // 再加一个尾随同步兜住"布局稳定晚于首帧"的情况（实测 TfieldBoard：
                    // 同步时列宽合计 1666px，稳定后 1733px，不补这一拍会残留 66.8px 错位）
                    setTimeout(function () { gtsys.syncFooterWidths($table); }, 0);
                    setTimeout(function () { gtsys.syncFooterWidths($table); }, 150);
                };
                // 数据重绘 / 列显隐 / 表头重排（resetView→post-header、reset-view）后重新锁定
                $table.on('load-success.bs.table post-body.bs.table column-switch.bs.table '
                    + 'post-header.bs.table reset-view.bs.table', syncFooterSoon);
                // 容器/表体尺寸变化（侧边栏收起、窗口缩放、滚动条出现）会重新摊分列宽，合计行需跟着重锁
                $(window).on('resize.gtsysFooter', syncFooterSoon);
                if (window.ResizeObserver) {
                    try {
                        var footerRo = new ResizeObserver(syncFooterSoon);
                        footerRo.observe($footerContainer[0]);
                        footerRo.observe($table[0]);
                    } catch (e) { /* 旧内核忽略 */ }
                }
            }
        }

        // 表头吸顶：克隆表头 fixed 定位跟随视口（默认启用，页面可用 data-sticky-header="false" 关闭）
        if ($table.data('sticky-header') !== false) {
            gtsys.initStickyHeader($table);
        }

        // 列宽保底（2026-10-10）：列多时浏览器会把「关键列」一起压垮（详情见 fitColumnWidths）。
        // 挂 load-success（取数完成、DOM 已重绘）与 resize（容器变宽/变窄后重新评估）；
        // 不需要"列设置"配合 —— 列显隐会触发 load-success/column-switch，本层自然重算。
        if (gtsys.fitColumnWidthsEnabled($table)) {
            $table.on('load-success.bs.table reset-view.bs.table', function () {
                gtsys.fitColumnWidths($table);
                // 2026-11-19 检查员回归：操作列按钮有一部分是运行时注入的
                // （图片查看器的抠图/白底/裁剪居中），首帧量不到真实按钮数；
                // 取数完成后再补算一次列宽，保证操作列宽度按**最终按钮数**给。
                clearTimeout($table.data('_colFitTimer'));
                $table.data('_colFitTimer', setTimeout(function () {
                    gtsys.fitColumnWidths($table);
                }, 400));
            });
            $(window).on('resize.gtsysColFit', function () { gtsys.fitColumnWidths($table); });

            // 容器尺寸变化时重新评估（2026-11-24 修：进入页面窄、刷新后正常）
            //
            // 现象（用户真机截图 + 本机受控复现）：从侧栏点进列表页时表格被压成"列宽之和"的定宽
            // （实测 1486px），而容器实际有 1601px —— 表格右侧空一截；F5 刷新后恢复正常铺满。
            //
            // 根因：`fitColumnWidths()` 用 `$container.width()` 判定 fitW（`finalSum <= avail ? '100%' : finalSum+'px'`）。
            // 首帧读到的是**还没稳定**的容器宽（iframe 刚插入 / 侧栏动画中 / 字体未加载完），
            // 于是走到"装不下 → 定宽 px"分支；之后容器撑开，却没有任何事件把它拉回 100% ——
            // `window.resize` 只在 **iframe 尺寸**变化时触发，容器自己撑开不会触发。
            // 受控复现：容器压到 900 并 trigger resize → width 变 1486px；恢复容器宽度（不 trigger resize）
            // → 仍是 1486px，容器 1601（差 115px 白边）。
            //
            // 处置：用 ResizeObserver 盯住表格容器，宽度变化 ≥4px 就重评估一次。
            // 不会递归：RO 观察的是 `.fixed-table-container`（宽度由父级决定），fitColumnWidths 只改
            // 表格自身宽度（在 `.fixed-table-body` 内 overflow），不改变容器宽度。
            // 另补一次 600ms 延时重算，兜住"容器宽没变、但字体/图标加载后列内容宽变了"的首帧偏差。
            if (window.ResizeObserver) {
                try {
                    var lastColFitW = -1;
                    var colFitRo = new ResizeObserver(function (entries) {
                        var w = Math.round(entries[0].contentRect.width);
                        if (lastColFitW >= 0 && Math.abs(w - lastColFitW) < 4) { return; }
                        lastColFitW = w;
                        gtsys.fitColumnWidths($table);
                    });
                    colFitRo.observe($table.closest('.fixed-table-container')[0]);
                    $table.data('gtsysColFitRo', colFitRo);
                } catch (e) { /* 旧内核忽略，退回 window.resize 兜底 */ }
            }
            clearTimeout($table.data('_colFitFirstTimer'));
            $table.data('_colFitFirstTimer', setTimeout(function () {
                gtsys.fitColumnWidths($table);
            }, 600));

            gtsys.fitColumnWidths($table);
        }
    },

    /**
     * 是否需要列宽保底（廉价判据，避免窄表白跑）
     *
     * 触发条件：列数 ≥ 6 且容器已就绪。列少的表（2~5 列）不可能出现"关键列被压垮"。
     * @param jQuery $table 已初始化完成的 data-gtsys-table 表格元素
     */
    fitColumnWidthsEnabled: function ($table) {
        var cols = $table.data('columns') || [];
        return cols.length >= 6 && $table.closest('.fixed-table-container').length > 0;
    },

    /**
     * 列宽保底（2026-10-10）
     *
     * 背景（实测 /sys/Menu/index.html，1600px 视口）：菜单表列定义宽合计 **2100px**
     * （跳转链接 400 + 说明 260 + 操作 392 + 图标 152…），远超容器 1552px。
     * bootstrap-table 生成的表是 `table-layout: auto`，浏览器在总宽超容器时会把**每列**按内容
     * 最小宽压扁 —— 结果 `width:260px` 的「模块标题」实测只剩 91px（树形缩进 + 标题折成 3 个字
     * "系统管理…"、"图片工作台"折行），操作列被切出视口、必须横向滚动才能点到按钮。
     *
     * 处置：给**不该被压垮的列**补 `min-width`（浏览器在 auto 布局下必须尊重），让被压缩的
     * 代价落到低价值列上，而不是关键列。三类保底列：
     *   ① 操作列（`_actions`）—— 按钮被切 = 功能不可达；
     *   ② 树形列表的层级缩进列（`data-tree-config="pid,title"` 的 title 列）—— 层级靠单元格
     *      内缩进表达，列一窄缩进就把标题挤没；下限额外加 `(预估深度+1)×18px` 的缩进预算；
     *   ③ 主标识列 —— 第一个非选择列的字段列（列表的"这一行是什么"，被压到 90px 就认不出行）。
     *   ④ **行内编辑列**（`col.editable`，2026-10-10 修 D8）—— 格内是**输入控件**不是纯文本：
     *      列被压扁时输入框跟着变窄，用户看不到自己正在改的值。实测测试床 `f_decimal`
     *      （`decimal(10,2)`、列定义 120px）：列被压到 **65px** ⇒ input 宽 48px、
     *      内容可用仅 **46px**，而 `99999999.99` 需 **71px** ⇒ **值被截断**（`scrollWidth 94 > clientWidth 46`）。

     * 口径：
     *   - **只补下限，不改宽度上限**，也不写死宽度 —— 容器够宽时 auto 布局照常摊分（零副作用）；
     *   - 下限取 `min(列定义宽, 200)` 且不低于 96px：列定义本就窄（如状态 80px）的列不被抬宽；
     *   - 列数过多导致总宽仍超容器时，**允许横向滚动**（滚动条 < 关键列被压垮）；
     *   - 选择列（checkbox/radio，无 field）不参与（固定窄列）。
     *
     * 调用时机：initTable（首帧）、load-success / reset-view（取数重绘）、窗口 resize。
     * 与合计行同步（syncFooterWidths）**先后无碍**：后者按实际渲染宽复制像素，本层只改 CSS 下限。
     *
     * @param jQuery $table 已初始化完成的 data-gtsys-table 表格元素
     */
    /**
     * 列宽收窄开关。
     *
     * 2026-11-18 第 47 轮：表头兜底（`headerNeed`）补上后重新启用 —— 之前"收窄没生效且截表头"
     * 的真因是表头兜底缺失 + 调试时误判；本轮先开，用 `tools/funeral-inspect.js` 读
     * colgroup 实际宽度复核，若仍异常再关。
     */
    colNarrowEnabled: true,

    fitColumnWidths: function ($table) {
        var $container = $table.closest('.fixed-table-container');
        if (!$container.length) { return; }
        var cols = $table.data('columns') || [];
        if (cols.length < 6) { return; }

        // 树形列表的层级缩进列（tree_config = "pid_field,title_field" → 取第二段）
        var treeField = '';
        var tree = $table.data('tree-config');
        if (tree) {
            var treeParts = String(tree).split(',');
            treeField = (treeParts[1] || '').replace(/^\s+|\s+$/g, '');
        }

        var ACTIONS_MIN    = 170;   // 操作列：2~3 个 btn-xs 按钮单行可容
        var TREE_BASE_MIN  = 190;   // 树形列：折叠图标 + 缩进之外还要放得下标题
        var IDENT_MIN      = 170;   // 主标识列（非树形时的行标识列）：容得下 8~10 个中文字的短标识
                                    // （实测「跟随本表连接（默认）」这类映射文本在 140px 下被截断）
        var EDIT_MIN       = 120;   // 行内编辑列（2026-10-10 修 D8）：单元格内边距 8px×2 之后
                                    // 还要给输入控件留 ~96px；实测被压到 65px 时 input 仅 48px、
                                    // 内容可用 46px 而 `99999999.99` 需 71px ⇒ 值被截断。
                                    // 取 120 = td 内边距 16 + input 约 96 + 边框/余量
        var TREE_INDENT_PX = 18;    // 每层缩进预算（gtsys 树形缩进实测 16~18px/层）
        var TREE_DEPTH_MAX = 4;     // 生成期不知道树深度，按 4 层预留；更深的树由横向滚动兜住
        var MIN_CAP        = 300;   // 关键列下限封顶：别再为"超长标题"把表撑出屏幕

        // 表头单元格按**列序**与 columns 一一对应（选择列在 columns 里同样占一位）
        var $ths = $container.find('.fixed-table-header > table > thead > tr:first > th');
        if (!$ths.length) { $ths = $table.find('> thead > tr:first > th'); }
        if ($ths.length !== cols.length) { return; }   // 列显隐重绘中间态：本轮跳过

        var identDone = treeField !== '';   // 树列本身就是行标识列 → 不再额外找标识列
        $ths.each(function (i) {
            var col = cols[i] || {};
            // 只给"被压垮就不可用"的列补下限；其余列保持 auto 摊分（**不**全表补下限，
            // 否则列一多就人为造出横向滚动条，把"压扁关键列"换成"整表必须横滚"，得不偿失）
            if (!col.field || col.checkbox === true || col.radio === true) { return; }
            var def = parseInt(String(col.width || '').replace(/\D+/g, ''), 10) || 0;

            var min = 0;
            if (col.field === '_actions') {
                min = ACTIONS_MIN;
            } else if (col.editable === true && col.formatUrl) {
                // ④ 行内编辑列（2026-10-10 修 D8）：格内是输入控件，被压扁就看不清正在改的值。
                // 判定用 `editable === true && formatUrl`（生成器给可编辑列同时下发这两个键），
                // 与主标识列分支并列且**优先**：可编辑列即使定义得够宽也应保底（顺序放前面）。
                min = EDIT_MIN;
            } else if (treeField !== '' && col.field === treeField) {
                // 缩进逐层累加，故树列下限随深度增长（封顶 MIN_CAP）
                min = TREE_BASE_MIN + TREE_DEPTH_MAX * TREE_INDENT_PX;
            } else if (!identDone && col.field.charAt(0) !== '_' && def >= IDENT_MIN) {
                // 主标识列 = 第一个**本身定义得够宽**的字段列（跳过 _sortArrows 等控制列，
                // 也跳过 ID/序号这类窄列 —— 它们不是"这一行是什么"的标识）
                min = IDENT_MIN;
                identDone = true;
            }
            if (min > MIN_CAP) { min = MIN_CAP; }
            if (min > 0) {
                this.style.minWidth = min + 'px';
            }
        });

        // ── 列宽按内容收窄（2026-11-18 第 37/43 轮终评 V3）──────────────────
        // 现象：祭扫预约「操作」列被拉到 459px，而三个按钮只占 129px（白占 330px）。
        // 根因：bootstrap-table 把"容器宽 − 建议宽之和"按比例摊给所有列；
        //      `table-layout: fixed` 实测也不改变（th 仍是等比结果）。
        // 口径：所有数据列都有建议宽时，按 `max(建议宽, 表头文字宽+24)` 建 colgroup +
        //      固定布局；只要有一列是弹性列（名称/备注没建议宽）整表不动。
        //
        // ⚠ 表头兜底是第 43 轮真机截图补的：生成器建议宽对中文表头偏窄（80px 装不下
        //   「所属墓区」），只按建议宽收窄会把表头截成「所属...」——比白占严重得多。
        function headerNeed(i) {
            var $th = $ths.eq(i);
            if (!$th.length) { return 0; }
            var label = String($th.text() || '').trim();
            if (!label) { return 0; }
            var w = 0;
            for (var k = 0; k < label.length; k++) {
                w += label.charCodeAt(k) > 255 ? 14 : 7;
            }
            // 表头兜底余量：中文 14px/字 + **44px**（不是 24）——th 的 padding 8px×2、
            // bootstrap-table 的 `.th-inner` 还有内边距与排序箭头占位，24 实测装不下
            // 4 个中文字（80px 列被截成「所属...」）。宁可宽一点，也不要截断。
            return w + 44;
        }
        // 2026-11-19 抽检：列宽按**实测内容**收紧。
        // 背景：生成器建议宽（如 260px）普遍偏大，17~18 列的列表在 1920 屏溢出、
        //       1280 屏 18/23 页要横向滚动；而实际内容多数只有 60~120px。
        // 口径：目标宽 = max(表头兜底, min(建议宽, 内容最大宽 + 32))，下限 60。
        //       - 内容比建议宽短 → 收窄（省出横向空间）
        //       - 内容超过建议宽 → 保留建议宽（宁可有横向滚动，也不把值截断）
        //       - 表头兜底始终生效（第 43 轮踩过的表头截断坑）
        var $tbl = $container.find('.fixed-table-body table').first();
        var contentCache = {};
        function contentNeed(i) {
            if (contentCache[i] !== undefined) { return contentCache[i]; }
            var max = 0;
            $tbl.find('tbody tr').each(function () {
                var td = this.children[i];
                if (!td) { return; }
                var txt = String(td.innerText || '').replace(/\s+/g, ' ').trim();
                if (!txt) { return; }
                var $probe = $('<span>').text(txt).css({
                    position: 'absolute', visibility: 'hidden', whiteSpace: 'nowrap',
                    font: getComputedStyle(td).font
                }).appendTo(document.body);
                var w = $probe.width();
                $probe.remove();
                if (w > max) { max = w; }
            });
            contentCache[i] = max;
            return max;
        }
        function colWidth(i) {
            var c = cols[i] || {};
            var w = parseInt(String(c.width || '').replace(/\D+/g, ''), 10) || 0;
            if (w <= 0 && (c.checkbox === true || c.radio === true)) { w = 40; }
            if (w <= 0) { return 0; }
            var need = headerNeed(i);
            // 操作列**按最终按钮数动态给宽**（2026-11-19 检查员二次回归）：
            // 固定 280 对只有 2 个按钮的页面浪费 140px，导致 1920/1280 溢出反弹；
            // 按内容收紧又会让运行时注入的图片按钮（抠图/白底/裁剪居中）被裁。
            // 口径：以 DOM 里**实际按钮数**为准（load-success 后会补算一次），
            //      每个按钮按 64px 估（最长「裁剪居中」约 73px，含间距），最少 136。
            if (c.field === '_actions') {
                var btnN = 0;
                $tbl.find('tbody tr').each(function () {
                    var k = $(this).find('td:last .btn').length;
                    if (k > btnN) { btnN = k; }
                });
                return Math.max(need, btnN * 64 + 24, 136);
            }
            var byContent = contentNeed(i) + 32;
            var target = Math.max(need, Math.min(w, byContent || w));
            return Math.max(target, 60);
        }

        var allFixed = true, sumW = 0;
        for (var i = 0; i < cols.length; i++) {
            var c = cols[i] || {};
            if (!c.field && !(c.checkbox === true || c.radio === true)) { continue; }
            var w0 = colWidth(i);
            if (w0 <= 0) { allFixed = false; break; }
            sumW += w0;
        }
        var avail = $container.width();
        // ⚠ 2026-11-18 第 43 轮真机截图：收窄分支实测**未生效**，但表头被截成
        //   「所属...」「墓位...」——比列宽白占严重得多（用户看不出列是什么）。
        //   排查方向已记在遗留里（`$ths.length !== cols.length` 提前 return、或
        //   bootstrap-table 二次重算覆盖 colgroup）。为避免继续带着截断交付，
        //   这里默认**关闭收窄**，只保留 R34 的限宽居中；开关置 true 可再试。
        // 2026-11-18 第 57 轮复评 P2-8：操作列宽随视口跳（1440=148 / 1280=184 / 1024=170）。
        // 根因是"只在容器够宽时才收窄"——窄屏时条件不成立，退回 bootstrap-table 的等比摊分。
        // 口径改为**内容优先**：只要所有列都有建议宽，任何视口都按 colgroup 定宽；
        // 容器装不下时由 `.fixed-table-body` 横向滚动兜住（比把列压扁好）。
        // 2026-11-19 抽检修复：≤768px 交给 bootstrap-table-mobile 的卡片视图。
        // 卡片视图是把每个 td 拆成"标签 + 值"的 flex 行，若此时仍按 colgroup 把列宽钉死，
        // 探针实测 390px 下值列被压到 ~30px（"cashier" 每字母一行）。窄屏一律不收窄。
        var narrowViewport = (window.innerWidth || document.documentElement.clientWidth || 0) <= 768;
        if (gtsys.colNarrowEnabled === true && !narrowViewport && allFixed && sumW > 0 && $tbl.length) {
            $tbl.find('colgroup').remove();
            var $cg = $('<colgroup>');
            var finalSum = 0;
            for (var j = 0; j < cols.length; j++) {
                var cw = colWidth(j);
                // 操作列宽度校准（2026-11-18 第 48 轮 + 2026-11-19 检查员修正）：
                // 生成器按"动作数"估的建议宽（210px）与实际按钮宽度不一定吻合。
                // ⚠ 不能用 `td.scrollWidth` —— `table-layout: fixed` 下 td 被撑满到列宽，
                //   scrollWidth 恒等于列宽，测不出内容宽（第 47 轮就栽在这）。改成遍历
                //   td 内的按钮累加 `outerWidth(true)`（含 margin）。
                // 2026-11-19 二次修正：
                //   ① 原实现只量首行，树形/分组列表首行按钮更少 → 改为遍历全部行取最大值；
                //   ② **只放大不缩小**：按钮里有运行时动态注入的（图片查看器的抠图/白底），
                //      初始化时量不到，若允许缩小就会把操作列压到 136px、按钮被裁；
                //   ③ 操作列已由 colWidth 保底 170，这里只补"实测比它更宽"的情况。
                if ((cols[j] || {}).field === '_actions' && cw > 0) {
                    var btnMax = 0;
                    $tbl.find('tbody tr').each(function () {
                        var rowSum = 0;
                        $(this).find('td:last').find('a.btn, button.btn, .btn').each(function () {
                            rowSum += $(this).outerWidth(true) || 0;
                        });
                        if (rowSum > btnMax) { btnMax = rowSum; }
                    });
                    if (btnMax > 0) {
                        // 按按钮实测宽 + 每个按钮的横向余量估一个保底值：
                        // 动态注入的按钮（图片查看器的抠图/白底/裁剪居中）在初始化时量不到，
                        // 只靠 btnMax 仍会把操作列压窄（检查员实测 5 按钮需 ~300px，
                        // btnMax 只算出 229）。按钮数 × 56 + 20 作为保底。
                        var btnCount = 0;
                        $tbl.find('tbody tr').each(function () {
                            var n = $(this).find('td:last .btn').length;
                            if (n > btnCount) { btnCount = n; }
                        });
                        var real = Math.max(Math.ceil(btnMax) + 16, btnCount * 56 + 20);
                        if (real > cw) { cw = real; }
                    }
                }
                if (cw > 0) {
                    $cg.append($('<col style="width:' + cw + 'px">'));
                    finalSum += cw;
                }
            }
            // col 数必须与列数严格相等，否则列整体错位 —— 不相等就不收窄
            if ($cg.children().length === cols.length) {
                $tbl.prepend($cg);
                // 左对齐（2026-11-18 第 50 轮复评 P1-3）：居中会让表体比工具栏右移
                // （表 101 / 工具栏 65），「添加」按钮与复选框列对不上。
                // 2026-11-19 抽检修复：容器比内容宽时（如 1920 大屏）表格必须**铺满**，
                // 否则表格按 finalSum 定宽后右侧空一截，而卡片已取消限宽，白边更刺眼；
                // colgroup 仍按内容给出各列比例，`width:100%` 下浏览器按比例放大。
                // 容器装不下时保持定宽 finalSum，由 `.fixed-table-body` 横向滚动兜住，
                // 避免列被压扁导致表头截断（第 43 轮踩过的坑）。
                var fitW = finalSum <= avail ? '100%' : (finalSum + 'px');
                $tbl.css({ width: fitW, marginLeft: '0', marginRight: '0', tableLayout: 'fixed' });
            }
        } else if ($tbl.length) {
            // 容器小于内容（或存在弹性列）：恢复默认摊分，避免上次收窄的残留
            $tbl.css({ width: '', marginLeft: '', marginRight: '', tableLayout: '' });
            $tbl.find('colgroup').remove();
        }
    },

    /**
     * 列表列偏好（每用户：显示列 + 列序，跨浏览器持久化）
     *
     * 键：user_id + menu_id + view_name（服务端 cd_user_column_pref 唯一一条）；
     * 本地 localStorage 作为首帧缓存，服务端为准并异步校正（见 sync）。
     * 不可配置列：checkbox 选择列（恒首位）、操作列与 switchable:false 列（恒末位）。
     */
    columnPref: {
        /**
         * 菜单主键归一（2026-09-26）：主键可为 int 自增或 CHAR(26) ULID。
         *
         * **不得 parseInt**：`parseInt('01M38Z3Q3C…', 10)` = 1 —— 全部菜单的列偏好会挤在
         * 同一个键上（本地缓存 `gtsys-colpref-1-*` 串台，服务端按 menu_id=1 查/存落空，
         * 本机 ULID 库实测 menu_id=1 不存在）。统一按字符串处理：空/0 视为"无菜单上下文"。
         *
         * @param {*} v HTML5 data-menu-id 原值
         * @returns {string} 菜单主键字符串；无有效主键时返回 ''
         */
        menuKeyOf: function (v) {
            var s = (v === null || v === undefined) ? '' : String(v).replace(/^\s+|\s+$/g, '');
            return (s === '0') ? '' : s;
        },
        cacheKey: function (menuId, view) {
            return 'gtsys-colpref-' + menuId + '-' + view;
        },
        /** 读本地缓存（缺失/损坏按无偏好处理，不影响默认列） */
        load: function (menuId, view) {
            try {
                var raw = window.localStorage.getItem(this.cacheKey(menuId, view));
                return raw ? JSON.parse(raw) : null;
            } catch (e) {
                return null;
            }
        },
        store: function (menuId, view, pref) {
            try {
                window.localStorage.setItem(this.cacheKey(menuId, view), JSON.stringify(pref || {}));
            } catch (e) { /* 隐私模式等写入失败：静默降级为仅服务端存储 */ }
        },
        clear: function (menuId, view) {
            try {
                window.localStorage.removeItem(this.cacheKey(menuId, view));
            } catch (e) { /* 同上 */ }
        },
        /** 列分区：head=选择列（恒首）、tail=操作列/不可切换列（恒尾）、body=可配置列 */
        splitable: function (c) {
            if (!c.field || c.checkbox === true) return 'head';
            if (c.switchable === false || c.field === '_actions') return 'tail';
            return 'body';
        },
        /**
         * 偏好 merge：order 中命中的列按偏好顺序排列，未命中的按默认顺序追加尾部；hidden 置 visible:false
         * 字段增删后自动容错（新字段追加尾部、已删字段忽略）
         */
        apply: function (columns, pref) {
            if (!pref) return columns;
            var order = pref.order || [], hidden = pref.hidden || [];
            if (!order.length && !hidden.length) {
                // 等价"无偏好"：复位可能残留的隐藏标记后原样返回。
                // （生成期不会输出 visible:false，该标记只可能来自偏好，复位是安全的）
                columns.forEach(function (c) { if (c.visible === false) c.visible = true; });
                return columns;
            }

            var head = [], body = [], tail = [];
            columns.forEach(function (c) {
                var pos = gtsys.columnPref.splitable(c);
                if (pos === 'head') head.push(c);
                else if (pos === 'tail') tail.push(c);
                else body.push(c);
            });

            var byField = {};
            body.forEach(function (c) { byField[c.field] = c; });

            var ordered = [];
            order.forEach(function (f) {
                if (byField[f] && ordered.indexOf(byField[f]) < 0) ordered.push(byField[f]);
            });
            body.forEach(function (c) { if (ordered.indexOf(c) < 0) ordered.push(c); });

            ordered.forEach(function (c) {
                if (hidden.indexOf(c.field) >= 0) c.visible = false;
                else if (c.visible === false) c.visible = true;
            });

            return head.concat(ordered, tail);
        },
        /**
         * 服务端偏好异步校正：本地无缓存（首次或换浏览器）且服务端有偏好时，按服务端重载一次
         * （重载后本地缓存已写入，不会再次触发，无死循环）
         */
        sync: function ($table, menuId, view) {
            $.getJSON(Feng.ctxPath + '/ColumnPref/get', { menu_id: menuId, view: view }, function (res) {
                if (!res || res.status !== '00' || !res.data) return;
                var local  = gtsys.columnPref.load(menuId, view);
                var remote = res.data;
                gtsys.columnPref.store(menuId, view, remote);
                var hasRemote = (remote.order || []).length > 0 || (remote.hidden || []).length > 0;
                if (!local && hasRemote) {
                    $table.bootstrapTable('destroy');
                    gtsys.initTable($table);
                }
            });
        },
        /**
         * 注入「列设置」按钮
         *
         * 位置优先：Bootstrap Table 原生按钮区（showColumns / showRefresh / showToggle 所在的
         * `.fixed-table-toolbar .columns`），**紧跟原生「列」按钮之后**——同属右侧按钮组，圆角/间距自然拼接；
         * 若该容器不存在（如自定义 toolbar 场景），回退挂到页面工具栏并保留文字标签。
         * 幂等：重复初始化（列偏好按服务端重载）不会重复注入。
         */
        bindToolbar: function ($table) {
            var $cols = $table.closest('.bootstrap-table').find('.fixed-table-toolbar .columns').first();
            if ($cols.length) {
                if ($cols.find('.gtsys-colset').length) return;
                var $btn = $('<button type="button" class="btn btn-default gtsys-colset" title="列设置（显示列与列序，保存后长期生效）"><i class="fa fa-columns"></i></button>');
                // 原生「列」按钮在本版 Bootstrap Table 中是 .keep-open 下拉组内的 dropdown-toggle
                // （标记为 aria-label="columns"，并非 name="columns"），故插到该下拉组**之后**；
                // 放进组内会被渲染成下拉菜单项，属错误位置
                var $native = $cols.find('.keep-open button[aria-label="columns"]').first();
                if ($native.length) {
                    $native.closest('.keep-open').after($btn);
                } else if ($cols.find('button[aria-label="columns"]').length) {
                    $cols.find('button[aria-label="columns"]').first().after($btn);
                } else {
                    $cols.prepend($btn);   // 原生列按钮被关闭（showColumns=false）时，仍归入该按钮组
                }
                $cols.on('click', '.gtsys-colset', function (e) {
                    e.preventDefault();
                    e.stopPropagation();   // 不再冒泡到 bootstrap-table 在 .columns 上的按钮委托
                    gtsys.columnPref.open($table);
                });
                return;
            }
            // 回退：无原生按钮区 → 挂到页面自定义工具栏（带文字标签，样式沿用 toolbar 按钮）
            var sel = $table.data('toolbar') || ('#' + $table.attr('id') + 'Toolbar');
            var $tb = $(sel);
            if (!$tb.length || $tb.find('.gtsys-colset').length) return;
            $tb.append('<button type="button" class="btn btn-default button-margin gtsys-colset" title="列设置"><i class="fa fa-columns"></i>&nbsp;列设置</button>');
            $tb.on('click', '.gtsys-colset', function () { gtsys.columnPref.open($table); });
        },
        /**
         * 列设置弹窗：勾选显示 + 拖拽排序（↑↓ 按钮同样可用）+ 保存 + 恢复默认
         *
         * 排序交互（2026-09-11 增强）：按住任意行即可拖动（原生 HTML5 拖放，零新依赖），
         * 拖动过程中在落点插入 2px 蓝色占位行，松手把源行搬到占位处；DOM 顺序即保存顺序。
         * ↑↓ 按钮保留，便于触屏/键盘场景微调。
         */
        open: function ($table) {
            var menuId = gtsys.columnPref.menuKeyOf($table.data('menu-id'));
            var view   = $table.data('view-name') || 'index';
            if (!menuId) return;

            // 以"当前生效列"为清单基底（默认列 × 本地偏好）
            var cols = gtsys.columnPref.apply($.extend(true, [], $table.data('columns') || []), gtsys.columnPref.load(menuId, view));
            // 拖拽样式随弹窗就地注入（gtsys.css 未在任何布局中引入，避免隐性依赖导致光标/占位无样式）
            var html = '<style>'
                + '.gtsys-colset-row{cursor:move;}'
                + '.gtsys-colset-row.gtsys-colset-dragging{opacity:.4;}'
                + '.gtsys-colset-ph>td{padding:0!important;height:0;line-height:0;border-top:2px solid #337ab7;}'
                + '.gtsys-colset-grip{color:#999;text-align:center;}'
                + '</style>'
                + '<div class="gtsys-colset-box" style="padding:12px 16px;max-height:430px;overflow:auto;">'
                + '<p class="text-muted" style="margin:0 0 8px;">勾选要显示的列，<strong>按住行拖动</strong>即可调整列顺序（也可用 ↑ ↓ 微调）；保存后对本账号长期生效（换浏览器同样有效）。</p>'
                + '<table class="table table-bordered" style="margin:0;"><tbody>';
            cols.forEach(function (c) {
                if (gtsys.columnPref.splitable(c) !== 'body') return;
                var checked = c.visible === false ? '' : ' checked';
                html += '<tr class="gtsys-colset-row" data-field="' + c.field + '" draggable="true">'
                    + '<td class="gtsys-colset-grip" style="width:24px;"><i class="fa fa-arrows-v"></i></td>'
                    + '<td style="width:44px;"><input type="checkbox" class="gtsys-colset-show"' + checked + '></td>'
                    + '<td>' + (c.title || c.field) + '</td>'
                    + '<td style="width:100px;text-align:right;">'
                    + '<button type="button" class="btn btn-xs btn-default gtsys-colset-up"><i class="fa fa-arrow-up"></i></button> '
                    + '<button type="button" class="btn btn-xs btn-default gtsys-colset-down"><i class="fa fa-arrow-down"></i></button>'
                    + '</td></tr>';
            });
            html += '</tbody></table></div>';

            layer.open({
                type: 1,
                title: gtsys.t('ui_column_settings', '列设置'),
                area: ['540px', '560px'],
                content: html,
                btn: [gtsys.t('ui_save', '保存'), gtsys.t('ui_restore_default', '恢复默认'), gtsys.t('ui_cancel', '取消')],
                yes: function (index) { gtsys.columnPref.save($table, index); },
                btn2: function () { gtsys.columnPref.reset($table); return true; }
            });

            gtsys.columnPref.bindSortable();

            // 上移/下移（事件委托，弹窗 DOM 是动态生成的）
            $(document).off('click.gtsysColset').on('click.gtsysColset', '.gtsys-colset-up, .gtsys-colset-down', function () {
                var $tr = $(this).closest('tr');
                if ($(this).hasClass('gtsys-colset-up')) {
                    $tr.prev().before($tr);
                } else {
                    $tr.next().after($tr);
                }
            });
        },
        /**
         * 弹窗内列序拖拽（原生 HTML5 拖放，与 gtsys-form.js 多选框拖拽同一范式，无新依赖）
         *
         * 时序：dragstart 记录源行并置拖拽态 → dragover 按落点在目标行上/下半，
         * 于目标行前/后插入占位行（仅一条 2px 蓝色上边线，作为落点提示）→
         * drop 用 replaceWith 把源行搬到占位处（replaceWith 会同时把源行从原位摘除并保留事件）。
         * 只重排 DOM、不动勾选状态；保存时按行先后读取 order，故视觉顺序即落库顺序。
         *
         * 事件一律委托到 document：弹窗 DOM 由 layer 动态生成，且拖动中行会换位置，
         * 委托在 document 上既免去时序等待，也不受行移动影响。
         * 幂等：重复打开弹窗前先解绑上一轮，避免多份 handler 叠加导致一次拖动被处理多次。
         */
        bindSortable: function () {
            var dragRow = null;
            var $doc = $(document);
            $doc.off('.gtsysColsetDrag');
            $doc.on('dragstart.gtsysColsetDrag', '.gtsys-colset-row', function (e) {
                var dt = e.originalEvent && e.originalEvent.dataTransfer;
                if (dt) {
                    dt.effectAllowed = 'move';
                    // Firefox 不 setData 就不会真正发起拖拽（仅设 effectAllowed 无效）
                    try { dt.setData('text/plain', String($(this).data('field') || '')); } catch (err) { /* 个别内核禁写：忽略 */ }
                }
                dragRow = this;
                $(this).addClass('gtsys-colset-dragging');
            });
            $doc.on('dragover.gtsysColsetDrag', '.gtsys-colset-box', function (e) {
                if (!dragRow) return;
                e.preventDefault();   // 不阻止默认行为则 drop 不触发
                var dt = e.originalEvent && e.originalEvent.dataTransfer;
                if (dt) dt.dropEffect = 'move';
                $('.gtsys-colset-ph').remove();
                var $target = $(e.target).closest('.gtsys-colset-row');
                if (!$target.length || $target[0] === dragRow) return;
                // 目标行上半落 → 插到其前；下半落 → 插到其后（before/after 对首末行同样成立）
                // 坐标一律取 originalEvent：jQuery 2.1.4 的 fixHooks 不把 drag* 当鼠标事件，
                // 包装后的 e.clientY 为空，直接用会让判定恒为"插到之前"（实测踩到）
                var oe = e.originalEvent || {};
                var clientY = typeof oe.clientY === 'number' ? oe.clientY : e.clientY;
                var after;
                if (typeof clientY === 'number') {
                    var rect = $target[0].getBoundingClientRect();
                    after = (clientY - rect.top) > rect.height / 2;
                } else {
                    // 极端情况取不到坐标：退回按拖动方向推断（源在目标下方则插到其下）
                    after = $(dragRow).index() > $target.index();
                }
                $('<tr class="gtsys-colset-ph"><td colspan="4"></td></tr>')[after ? 'insertAfter' : 'insertBefore']($target);
            });
            $doc.on('drop.gtsysColsetDrag', '.gtsys-colset-box', function (e) {
                e.preventDefault();
                var $ph = $('.gtsys-colset-ph');
                if (dragRow && $ph.length) $ph.replaceWith(dragRow);
                $('.gtsys-colset-ph').remove();
                $(dragRow).removeClass('gtsys-colset-dragging');
                dragRow = null;
            });
            $doc.on('dragend.gtsysColsetDrag', '.gtsys-colset-row', function () {
                // 拖拽被取消（按 Esc、落到弹窗外）时也要清干净，避免残留占位行
                $(this).removeClass('gtsys-colset-dragging');
                $('.gtsys-colset-ph').remove();
                dragRow = null;
            });
        },
        /** 保存：order 为弹窗中的完整顺序，hidden 为未勾选集合（全量覆盖） */
        save: function ($table, layerIndex) {
            var menuId = gtsys.columnPref.menuKeyOf($table.data('menu-id'));
            var view   = $table.data('view-name') || 'index';
            var order = [], hidden = [];
            $('.gtsys-colset-ph').remove();   // 拖拽占位行不参与保存（防拖动途中点「保存」）
            $('.gtsys-colset-box tbody tr').each(function () {
                var f = $(this).data('field');
                if (!f) return;
                order.push(String(f));
                if (!$(this).find('.gtsys-colset-show').prop('checked')) hidden.push(String(f));
            });

            var ajax = new $ax(Feng.ctxPath + '/ColumnPref/save', function (data) {
                if (data.status === '00') {
                    gtsys.columnPref.store(menuId, view, { order: order, hidden: hidden });
                    Feng.success(data.msg);
                    layer.close(layerIndex);
                    window.location.reload();
                } else {
                    Feng.error(data.msg);
                }
            }, function () { Feng.error(gtsys.t('ui_save_failed', '保存失败')); });
            ajax.set('menu_id', menuId);
            ajax.set('view', view);
            ajax.set('order', order);
            ajax.set('hidden', hidden);
            ajax.start();
        },
        /** 恢复默认：清服务端 + 本地缓存 |
         *  返回 true 让 layer 关闭弹窗（btn2 约定） */
        reset: function ($table) {
            var menuId = gtsys.columnPref.menuKeyOf($table.data('menu-id'));
            var view   = $table.data('view-name') || 'index';
            var ajax = new $ax(Feng.ctxPath + '/ColumnPref/reset', function (data) {
                if (data.status === '00') {
                    gtsys.columnPref.clear(menuId, view);
                    Feng.success(data.msg);
                    window.location.reload();
                } else {
                    Feng.error(data.msg);
                }
            }, function () { Feng.error(gtsys.t('ui_operate_failed', '操作失败')); });
            ajax.set('menu_id', menuId);
            ajax.set('view', view);
            ajax.start();
            return true;
        }
    },

    /**
     * 单元格点击（cell_click 功能，设计见 docs/cd_field-cell-click-design.md）
     *
     * initTable 中注册的 onClickCell（Bootstrap Table click-cell.bs.table）回调：
     * 按命中列的 cellClick 配置分发（2026-09-10 起目标统一由 cell_click_url 自描述，
     * 不再有动作 typename 分支）——mode=dialog layer iframe 弹窗（宽高/标题随列）、
     * mode=blank 外链新开、mode=tab ctx 相对路径经 openMenuTab 父框架选项卡打开。
     * 目标 URL 占位符：{pk}=行主键别名，并支持任意 {字段名} 引用行数据其它列（列表行
     * 返回该表全列记录）；引用的键在行数据中不存在时保留原文并 console 提示（便于排查，
     * 不静默产生空参 URL）。
     *
     * @param jQuery  $table 所属表格
     * @param string  $field 点击列 field
     * @param mixed   $value 单元格值
     * @param object  $row   行数据
     */
    cellOpen: function ($table, field, value, row, $el) {
        var columns = $table.data('columns') || [];
        var col = null;
        for (var i = 0; i < columns.length; i++) {
            if (columns[i] && columns[i].field === field) { col = columns[i]; break; }
        }
        if (!col || !col.cellClick) return;
        var cc = col.cellClick;
        var pkField = $table.data('_pkId') || 'id';
        var pk = (row && row[pkField] !== undefined && row[pkField] !== null) ? row[pkField] : '';
        // URL 占位替换（{pk}/{任意列名}）与地址解析（外链/绝对路径直用，相对路径补 ctxPath）
        // 统一走 gtsys-core 的通用工具：与行内按钮 URL 占位（formatter.actions）同一契约
        var fill = function (u) { return gtsys.fillRowUrl(u, row, pk); };
        var resolveUrl = function (u) { return gtsys.resolveRowUrl(u); };

        // —— dialog：layer iframe 弹窗（对齐原 view/open 动作族的弹窗语义）——
        if (cc.mode === 'dialog') {
            var dUrl = fill(cc.url);
            if (!dUrl) return;
            layer.open({
                type: 2, title: cc.title || '详情',
                // maxmin：标题栏显示最小化/最大化/还原按钮（layer 2.1 原生支持完整闭环）
                maxmin: true,
                area: [cc.dialogWidth || '900px', cc.dialogHeight || '100%'],
                content: resolveUrl(dUrl),
                success: function (layero) { gtsys.addFrameTools(layero); }
            });
            return;
        }
        // —— blank：外链新标签 ——
        if (cc.mode === 'blank') {
            var blankUrl = fill(cc.url);
            if (blankUrl) { window.open(resolveUrl(blankUrl), '_blank'); }
            return;
        }
        // —— tab：父框架顶部选项卡（mode 缺省按 tab 兜底，兼容手写/旧列配置）——
        var tabUrl = fill(cc.url);
        if (tabUrl) { gtsys.openMenuTab(tabUrl, cc.title || ''); }
    },

    /**
     * 合计行列宽像素同步（2026-09-11）
     *
     * 背景：合计行 (data-show-footer) 由 bootstrap-table 单独渲染成另一张表
     * （.fixed-table-footer > table），与数据表不是同一张表，列宽不会自动一致。
     * BT 自带的 fitFooter() 只把「表体首个数据行的单元格内宽」写入合计行的 .fht-cell，
     * 再靠内容最小宽近似摊分列宽——因此：
     *   - 表格总宽与容器宽不一致（列被「列设置」隐藏、容器比表宽/更宽）时逐列漂移；
     *   - 实测合计行与数据列存在 ~1px 的累积错位（用户反馈"合计行有错位"）。
     *
     * 方案：把真实表头每列的实际像素宽（border-box，含折叠边框）逐列复制到合计行对应
     * 单元格，并给合计行表设 table-layout:fixed + border-collapse:collapse（与数据表边框
     * 模型一致），表宽固定为列宽之和 —— 合计行与数据列逐列像素级对齐。
     * 列数不一致（列显隐重绘中间态、cardView 等）时直接跳过，保留 BT 原行为。
     *
     * 调用时机：initTable 注入 .gtsys-footer-scroll 后，以及 load-success / post-body /
     * column-switch / 窗口 resize（BT 的 fitFooter 是 setTimeout(0) 异步跑，故再延后一拍）。
     *
     * @param jQuery $table 已初始化完成的 data-gtsys-table 表格元素
     */
    syncFooterWidths: function ($table) {
        var $container = $table.closest('.fixed-table-container');
        if (!$container.length || !$container.hasClass('gtsys-footer-scroll')) { return; }
        var $footer = $container.find('.fixed-table-footer');
        var $footerTable = $footer.find('> table').first();
        if (!$footerTable.length) { return; }
        // 列宽权威来源：**表体首个"真实数据行"的单元格**（与 BT 自带 fitFooter 同源）。
        // 原因：有 height / 吸顶模式时 bootstrap-table 会把 thead 移到 .fixed-table-header
        // 成为另一张表，其列宽按"表头内容"自行摊分，与表体列宽可能明显不一致
        // （实测 TfieldBoard：表头列合计 1666px vs 表体 1733px，差 66.8px → 合计行错位）；
        // 无 height 时表头与表体同表，两者完全等价，故统一取表体行。
        // 注意要跳过"加载中/无记录"占位行（单格 colspan），否则列数对不上会误跳过同步。
        var $srcCells = $();
        var $rows = $table.find('> tbody > tr');
        for (var ri = 0; ri < $rows.length; ri++) {
            var $cells = $rows.eq(ri).children('td');
            // 占位行（no-records-found / loading）只有 1 个 colspan 单元格，跳过
            if (!$cells.length || $cells.first().attr('colspan') || $cells.length < 2) { continue; }
            $srcCells = $cells;
            break;
        }
        if (!$srcCells.length) {
            // 空表（无数据行）：退回表头；表头同样可能被移到 .fixed-table-header
            $srcCells = $table.find('> thead > tr:first > th');
        }
        if (!$srcCells.length) {
            $srcCells = $container.find('.fixed-table-header > table > thead > tr:first > th');
        }
        var $tds = $footerTable.find('> tbody > tr:first > td, > tr:first > td');
        if (!$srcCells.length || $srcCells.length !== $tds.length) { return; }

        var total = 0;
        $srcCells.each(function (i) {
            var w = this.getBoundingClientRect().width;
            total += w;
            $tds.eq(i).css({ width: w + 'px', minWidth: w + 'px', maxWidth: w + 'px' });
        });
        $footerTable.css({
            'table-layout': 'fixed',
            'border-collapse': 'collapse',
            width: total + 'px'
        });
    },

    /**
     * 表头吸顶（无第三方插件实现）
     *
     * 背景：Bootstrap Table v1.11 自身未提供表头吸顶能力（官方 sticky-header 为独立扩展，
     * 项目无该插件文件且 build 环境无法联网引入）。直接对 thead 用 CSS position:sticky 亦不可行：
     * v1.11 会把表格包进 .fixed-table-body（overflow:auto），sticky 相对该容器而非视口，滚动时表头仍被带走。
     *
     * 方案：克隆真实 thead 到一个 position:fixed 的吸顶容器，监听窗口滚动，
     * 当真实表头滚出视口上方、而表格内容仍在视口内时显示克隆表头；否则隐藏。
     * - 列宽同步：克隆容器采用 table-layout:fixed，每次显示前把真实表头各 th 的像素宽复制到克隆 th，
     *   保证吸顶条与原表头逐列对齐；
     * - 交互转发：克隆表头的点击/全选 checkbox 事件转发到真实表头对应元素，排序/全选仍走原逻辑；
     * - 自愈重建：真实表头因列显隐/刷新被 bootstrap-table 重建后（th 数量变化），下次 update 自动重新克隆。
     *
     * @param jQuery $table 已初始化完成的 data-gtsys-table 表格元素
     */
    initStickyHeader: function ($table) {
        // 防重复挂载：同一表格已初始化过吸顶（gtsys.init 可能被多次触发）则跳过
        if ($table.data('gtsysStickyDone')) return;
        var offsetTop = parseInt($table.data('sticky-offset'), 10) || 0;
        var $container = $table.closest('.fixed-table-container');
        if (!$container.length) return;          // 非标准 bootstrap-table 容器，跳过

        var $body = $container.find('.fixed-table-body');
        if (!$body.length) return;

        // 横向滚动宿主（2026-09-11）：默认是 .fixed-table-body（内容在容器内滚动，容器本身不动）；
        // 开启合计行时 style.css 的 .gtsys-footer-scroll 把横向滚动上移到 .fixed-table-container，
        // 此时 body 随容器整体平移——吸顶条的位置基准、可视宽、横向跟随量都必须取容器，
        // 否则沿用 body 会得到恒为 0 的 scrollLeft（列不跟随）与随滚动漂移的 left（右侧露白）
        function scrollHost() {
            return $container.hasClass('gtsys-footer-scroll') ? $container : $body;
        }

        // 注入吸顶条所需样式（仅执行一次）：克隆表脱离 .fixed-table-container 后，
        // bootstrap-table.css 中「.fixed-table-container thead th …」作用域样式不再命中，
        // 需手动补齐 th 内边距归零、th-inner 内边距/行高、表头边框等，保证与真实表头同高同貌
        if (!document.getElementById('gtsys-sticky-style')) {
            $('<style id="gtsys-sticky-style">' +
                '.gtsys-sticky-header{overflow:hidden;background:#fff}' +
                '.gtsys-sticky-header table{margin:0!important;width:auto;border-collapse:collapse}' +
                '.gtsys-sticky-header thead th{padding:0!important;border-left:1px solid #ddd}' +
                '.gtsys-sticky-header thead th:first-child{border-left:none}' +
                '.gtsys-sticky-header thead th .th-inner{display:block;padding:8px;line-height:24px;box-sizing:border-box;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}' +
                '.gtsys-sticky-header thead th .th-inner span{color:inherit}' +
                '.gtsys-sticky-header .bs-checkbox .th-inner{padding:8px 0}' +
                '.gtsys-sticky-header input[type=checkbox]{margin:0 auto!important}' +
                '</style>').appendTo('head');
        }

        // —— 吸顶容器：fixed 定位、默认隐藏，仅纵向跟随视口，不参与文档流 ——
        var $sticky = $('<div class="gtsys-sticky-header"></div>').css({
            position: 'fixed',
            top: offsetTop + 'px',
            left: 0,
            zIndex: 1000,
            display: 'none',
            overflow: 'hidden',
            background: '#fff',
            borderBottom: '1px solid #ddd',
            boxShadow: '0 2px 6px rgba(0,0,0,0.08)'
        }).appendTo('body');
        var $stickyTable = null;                  // 克隆表（含克隆 thead）

        // 真实表头：v1.11 无 height 时表头位于原 table（已移入 fixed-table-body）的 thead
        function realHead() {
            return $table.find('> thead').first();
        }

        // 克隆真实表头到吸顶容器（深拷贝样式结构；清掉重复 id 防选择器冲突）
        function rebuild() {
            var $src = realHead();
            if (!$src.length) return;
            $sticky.empty();
            var $clone = $src.clone(true);
            $clone.find('[id]').removeAttr('id');          // 防重复 id
            $clone.find('[name]').each(function () {
                // 克隆表头中可点击控件改名，避免与原表头同名控件行为冲突
                $(this).attr('name', $(this).attr('name') + '_sticky');
            });
            $stickyTable = $('<table class="' + ($table.attr('class') || 'table') + '"></table>')
                .css({ margin: 0, 'table-layout': 'fixed', width: 'auto', position: 'relative', left: 0 })
                .append($clone)
                .appendTo($sticky);

            // 点击转发：吸顶表头点击某列 → 触发真实表头同列（原排序逻辑经容器事件委托执行）
            $clone.on('click', 'th', function () {
                var idx = $clone.find('> tr:first > th').index(this);
                var $realTh = $src.find('> tr:first > th').eq(idx);
                if ($realTh.length) {
                    $realTh.find('.th-inner').trigger('click');
                }
            });
            // 全选 checkbox 转发：吸顶条勾选 → 同步真实表头同名 checkbox 并触发其 click
            // （v1.11 的 selectAll 逻辑监听 checkbox 的 click：读 checked 后 checkAll/uncheckAll）
            $clone.on('click', 'input[type="checkbox"]', function () {
                var idx = $clone.find('> tr:first > th').index($(this).closest('th'));
                var $realChk = $src.find('> tr:first > th').eq(idx).find('input[type="checkbox"]');
                if (!$realChk.length) return;
                var target = $(this).prop('checked');   // 浏览器已按默认行为翻转克隆框 → 目标态
                if ($realChk.prop('checked') !== target) $realChk.prop('checked', target);
                $realChk.trigger('click');
                // 真实表头处理（checkAll/uncheckAll + updateSelected）可能再次改写自身 checked，
                // 故在真实处理完成后的下一拍回写克隆框，保证视觉与真实一致
                var self = this;
                setTimeout(function () { $(self).prop('checked', $realChk.prop('checked')); }, 0);
            });
        }

        // 列宽同步：将真实表头每列像素宽复制到克隆表（fixed 布局下精确对齐），
        // 同时回同步每列的排序状态 class 与全选 checkbox 勾选态（真实表头是唯一状态源）
        function syncWidths() {
            var $src = realHead();
            if (!$src.length || !$stickyTable) return;
            var srcThs = $src.find('> tr:first > th');
            var dstThs = $stickyTable.find('> thead > tr:first > th');
            if (!srcThs.length || srcThs.length !== dstThs.length) { rebuild(); return; }
            srcThs.each(function (i) {
                var $srcTh = $(this);
                var $dstTh = dstThs.eq(i);
                var w = $srcTh[0].getBoundingClientRect().width;
                $dstTh.css({ width: w + 'px', minWidth: w + 'px', maxWidth: w + 'px' });
                // 回同步排序指示 class（asc/desc/both）——克隆表头保留与真实一致的视觉状态
                var sortClass = $srcTh.attr('class') || '';
                if ($dstTh.attr('class') !== sortClass) $dstTh.attr('class', sortClass);
                // 回同步表头 checkbox（行勾选后 bootstrap 的 updateSelected 会更新真实表头框）
                var $srcChk = $srcTh.find('input[type="checkbox"]');
                var $dstChk = $dstTh.find('input[type="checkbox"]');
                if ($srcChk.length && $dstChk.length && $srcChk.prop('checked') !== $dstChk.prop('checked')) {
                    $dstChk.prop('checked', $srcChk.prop('checked'));
                }
            });
            // 克隆表按整表宽（滚动宿主的 scrollWidth）布局：列总宽超出可视区时吸顶条靠
            // 容器 overflow:hidden + left 平移显示可视段（见 update）；若用 clientWidth
            // 会导致横向滚动时吸顶表头不跟随、列错位
            $stickyTable.css('width', scrollHost()[0].scrollWidth + 'px');
        }

        // 滚动判定 + 定位
        function update() {
            var $src = realHead();
            if (!$container.length || !$container.is(':visible') || !$src.length || !$src.is(':visible')) {
                $sticky.hide();
                return;
            }
            // 真实表头相对视口的几何信息（容器含边框，表头即容器首行）；
            // 合计行模式（横向滚动在 .fixed-table-container、body 随滚动平移）下须取容器几何，
            // 否则横向滚动时 bodyRect.left 一路左移，吸顶条会被推出视口
            var $host = scrollHost();
            var bodyRect = $host[0].getBoundingClientRect();
            var headRect = $src[0].getBoundingClientRect();
            var headH = headRect.height || $src.outerHeight() || 40;
            // 显示条件：表头已滚到 offsetTop 之上，且表格主体仍有一部分在视口内
            var need = headRect.top < offsetTop && bodyRect.bottom > offsetTop + headH;
            if (!need) { $sticky.hide(); return; }

            // 自愈：真实表头列数变化（列显隐/重建）时重新克隆
            var srcCount = $src.find('> tr:first > th').length;
            var dstCount = $stickyTable ? $stickyTable.find('> thead > tr:first > th').length : -1;
            if (!dstCount || srcCount !== dstCount) rebuild();

            syncWidths();
            // 吸顶容器固定覆盖表格可视区（left/width 不随滚动变化，避免整体平移后右侧露白）；
            // 克隆表头内容用 left:-scrollLeft 内部平移，与真实表头列保持对齐（容器 overflow:hidden 裁剪可视段）
            $sticky.css({
                display: 'block',
                left: (bodyRect.left + ($host[0].clientLeft || 0)) + 'px',
                width: $host[0].clientWidth + 'px',
                top: offsetTop + 'px'
            });
            if ($stickyTable) $stickyTable.css('left', -$host[0].scrollLeft + 'px');
        }

        // 标记防重复；bootstrap-table 每次重绘（刷新/列切换等）后重算；滚动/缩放实时判定
        $table.data('gtsysStickyDone', true);
        $table.on('load-success.bs.table post-body.bs.table column-switch.bs.table', function () {
            update();
        });
        // 横竖滚动均重算：窗口滚动驱动吸顶显示/隐藏；横向滚动驱动列对齐
        // （滚动宿主可能是 .fixed-table-body，也可能是合计行模式的 .fixed-table-container，两者都监听）
        $(window).on('scroll.gtsysSticky resize.gtsysSticky', function () { update(); });
        $body.on('scroll.gtsysSticky', function () { update(); });
        $container.on('scroll.gtsysSticky', function () { update(); });
        update();
    },

    /**
     * 列表空态（I4，2026-11-12）
     *
     * 规范要求「主区域先分流」：筛没了 vs 真没数据。
     *   · 有搜索条件 → 「没有符合当前筛选条件的记录」+ 已填条件数 + 清空筛选按钮；
     *   · 无搜索条件 → 「还没有数据」+ 新增入口（工具栏已有，正文不重复造按钮）。
     *
     * 判定来源：`#searchForm` 当前控件的值（搜索后值不会清空）+ 当前 URL 的搜索键
     * （A8 起搜索条件同步进 URL，刷新/分享后仍能判对）。
     *
     * 样式用一次性注入（同 gtsys-search-collapse.js 的 ensureStyle 做法）：
     * 不新增 CSS 文件、不改三份容器，避免"类名对了但样式没引"的常见事故。
     *
     * @param {string} tableId 表格 id（清空筛选时定位表格）
     * @returns {string} 空态 HTML
     */
    /**
     * 分页跳页控件（ADM-002，2026-11-25）
     *
     * 背景：bootstrap-table 默认只有上一页/下一页/页码，长列表无法直达。
     * 做法：在分页条右侧注入「跳至 [n] 页」输入框，回车调用 `selectPage(n)`。
     * 三个必须注意的点：
     *   · `selectPage` 源码条件是 `a > 0 && a <= totalPages`，越界**静默失效**，所以先 clamp；
     *   · 树形列表（sidePagination=client）没有服务端页码，直接跳过；
     *   · 只有 1 页时不显示；页数变化后清理/更新旧控件（幂等，可反复调用）。
     *
     * @param {jQuery} $table 表格
     * @param {Object} opts   初始化时的配置对象（含 pagination / sidePagination）
     */
    ensurePageJump: function ($table, opts) {
        if (!opts || !opts.pagination || opts.sidePagination === 'client') return;
        var $wrap = $table.closest('.bootstrap-table').find('.fixed-table-pagination');
        if (!$wrap.length) return;
        var bo = $table.bootstrapTable('getOptions') || {};
        var total = parseInt(bo.totalPages, 10) || 1;
        var $existing = $wrap.find('.gtsys-page-jump-wrap');
        if (total <= 1) { $existing.remove(); return; }
        if ($existing.length) { $existing.find('input').attr('max', total); return; }
        var $box = $('<span class="gtsys-page-jump-wrap" style="margin-left:8px;color:#666;">跳至 '
            + '<input type="number" min="1" max="' + total + '" step="1" class="form-control input-sm gtsys-page-jump"'
            + ' style="width:64px;display:inline-block;height:28px;padding:2px 6px;text-align:center;"> 页</span>');
        $box.find('input').on('keydown', function (e) {
            if (e.key !== 'Enter' && e.keyCode !== 13) return;
            var n = parseInt($(this).val(), 10);
            if (isNaN(n)) return;
            if (n < 1) n = 1;
            if (n > total) n = total;
            $(this).val(n);
            $table.bootstrapTable('selectPage', n);
        });
        var $detail = $wrap.find('.pagination-detail');
        ($detail.length ? $detail : $wrap).append($box);
    },

    /**
     * 搜索方案（E5，2026-11-26）
     *
     * 背景：搜索条件刷新后能保持（A8 已做），但"常用的那几组条件"每次还要重填。
     * 做法：整页一份、存 `localStorage`（键按 pathname 隔离），选择即回填并触发搜索。
     *
     * 为什么用 localStorage 而不是后端表：
     *   · 这是"个人习惯"数据，共享给全组织没有意义；
     *   · 存后端要多一张表 + 权限 + 同步策略，与"少一个功能"相比成本不成比例。
     *
     * 隔离粒度是**页面路径**：不同列表页的字段名不同，混存会互相污染。
     */
    searchPresetKey: function () {
        return 'gtsys:sp:' + (window.location.pathname || '');
    },

    /** 读当前页面的方案列表（容错：坏数据一律当空，不让 localStorage 把页面搞挂） */
    searchPresetLoad: function () {
        try {
            var raw = window.localStorage.getItem(gtsys.searchPresetKey());
            var arr = raw ? JSON.parse(raw) : [];
            return Array.isArray(arr) ? arr : [];
        } catch (e) {
            return [];
        }
    },

    searchPresetStore: function (arr) {
        try {
            window.localStorage.setItem(gtsys.searchPresetKey(), JSON.stringify(arr));
        } catch (e) {
            /* 隐私模式/配额满：静默失败，不影响搜索本身 */
        }
    },

    /** 收集 `#searchForm` 当前条件（跳过空值，空值不入方案） */
    searchPresetValues: function () {
        var out = {};
        var $form = $('#searchForm');
        if (!$form.length) return out;
        $form.find('input, select, textarea').each(function () {
            var $el = $(this);
            // 搜索控件用 `id`（生成器只输出 id + data-search-field，没有 name）
            var name = $el.attr('name') || $el.attr('id');
            if (!name) return;
            var type = ($el.attr('type') || '').toLowerCase();
            if (type === 'checkbox' || type === 'radio') {
                if ($el.is(':checked')) out[name] = $el.val();
                return;
            }
            var v = $el.val();
            if (v !== null && v !== undefined && String(v) !== '') out[name] = v;
        });
        return out;
    },

    /** 回填某个方案并触发一次搜索 */
    searchPresetApply: function (name) {
        var list = gtsys.searchPresetLoad();
        var hit = null;
        for (var i = 0; i < list.length; i++) {
            if (list[i] && list[i].name === name) { hit = list[i]; break; }
        }
        if (!hit) return;
        var values = hit.values || {};
        var $form = $('#searchForm');
        $form.find('input, select, textarea').each(function () {
            var $el = $(this);
            var n = $el.attr('name') || $el.attr('id');   // 同 searchPresetValues：id 才是搜索控件的键
            if (!n) return;
            var has = Object.prototype.hasOwnProperty.call(values, n);
            var type = ($el.attr('type') || '').toLowerCase();
            if (type === 'checkbox' || type === 'radio') {
                if (has) { $el.prop('checked', String($el.val()) === String(values[n])); }
                return;
            }
            $el.val(has ? values[n] : '');
        });
        // 触发搜索：点「搜索」按钮（各列表页的按钮文案固定为「搜索」）
        var $btn = $form.find('button').filter(function () {
            return /搜索/.test($(this).text() || '');
        }).first();
        if ($btn.length) { $btn.trigger('click'); }
    },

    /** 存为新方案（重名则覆盖，避免"同名两份"的困惑） */
    searchPresetSaveAs: function () {
        var values = gtsys.searchPresetValues();
        if (!Object.keys(values).length) {
            if (window.layer && layer.msg) { layer.msg('当前没有填写筛选条件'); } else { window.alert('当前没有填写筛选条件'); }
            return;
        }
        var defName = '方案' + (gtsys.searchPresetLoad().length + 1);
        var done = function (name) {
            name = String(name || '').trim();
            if (!name) return;
            var list = gtsys.searchPresetLoad();
            var replaced = false;
            for (var i = 0; i < list.length; i++) {
                if (list[i] && list[i].name === name) { list[i].values = values; replaced = true; break; }
            }
            if (!replaced) list.push({ name: name, values: values });
            gtsys.searchPresetStore(list);
            gtsys.searchPresetRender();
            if (window.layer && layer.msg) { layer.msg('已保存「' + name + '」'); }
        };
        if (window.layer && layer.prompt) {
            layer.prompt({ title: '给这组筛选条件起个名字', formType: 0, value: defName }, function (val, idx) {
                layer.close(idx);
                done(val);
            });
        } else {
            done(window.prompt('给这组筛选条件起个名字', defName));
        }
    },

    /** 重绘下拉选项 */
    searchPresetRender: function () {
        var $sel = $('#gtsysPresetSelect');
        if (!$sel.length) return;
        var list = gtsys.searchPresetLoad();
        var html = '<option value="">筛选方案…</option>';
        for (var i = 0; i < list.length; i++) {
            if (!list[i] || !list[i].name) continue;
            var name = String(list[i].name).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;');
            html += '<option value="' + name + '">' + name + '</option>';
        }
        $sel.html(html);
    },

    /**
     * 在有搜索栏的页面挂载「筛选方案」控件（幂等）
     *
     * 锚点：`#searchForm` 内最后一个按钮所在容器之后 —— 与「搜索 / 重置」同排，
     * 用户不用去找第二个位置。无搜索栏（如纯卡片页）直接返回。
     */
    ensureSearchPreset: function () {
        var $form = $('#searchForm');
        if (!$form.length || $form.data('presetReady')) return;
        $form.data('presetReady', true);
        var $anchor = $form.find('button').last().parent();
        if (!$anchor.length) { $anchor = $form; }
        var $box = $('<span class="gtsys-preset-box" style="display:inline-block;margin-left:8px;vertical-align:middle;"></span>');
        $box.append('<select id="gtsysPresetSelect" class="form-control" style="display:inline-block;width:132px;height:32px;padding:2px 6px;" title="选择已保存的筛选方案"></select>');
        $box.append('<button type="button" class="btn btn-default" style="margin-left:4px;" title="把当前筛选条件存为方案" onclick="gtsys.searchPresetSaveAs()"><i class="fa fa-bookmark-o"></i> 存为方案</button>');
        $anchor.after($box);
        gtsys.searchPresetRender();
        $('#gtsysPresetSelect').on('change', function () {
            var v = $(this).val();
            if (v) { gtsys.searchPresetApply(v); }
            $(this).val('');
        });
    },

    emptyStateHtml: function (tableId) {
        gtsys.ensureEmptyStyle();
        var count = gtsys.emptyFilterCount();
        if (count > 0) {
            return '<div class="gtsys-empty">'
                + '<i class="fa fa-search"></i>'
                + '<h4>没有符合当前筛选条件的记录</h4>'
                + '<p>已填写 ' + count + ' 个筛选条件；可以清空条件后重试，或换一个关键字。</p>'
                + '<button type="button" class="btn btn-default btn-sm"'
                + ' onclick="gtsys.resetSearch(\'searchForm\', \'' + tableId + '\')">'
                + '清空筛选条件</button>'
                + '</div>';
        }
        return '<div class="gtsys-empty">'
            + '<i class="fa fa-inbox"></i>'
            + '<h4>还没有数据</h4>'
            + '<p>新增第一条记录后，这里会显示列表。</p>'
            + '</div>';
    },

    /** 当前已填写的搜索条件数量（不含页码/排序等框架参数） */
    emptyFilterCount: function () {
        var n = 0;
        var $form = $('#searchForm');
        if ($form.length) {
            $form.find('input, select, textarea').each(function () {
                var v = $(this).val();
                if (v !== null && v !== undefined && String(v).replace(/\s/g, '') !== '') { n++; }
            });
        }
        if (!n && gtsys.readSearchUrl) {
            var q = gtsys.readSearchUrl();
            for (var k in q) {
                if (Object.prototype.hasOwnProperty.call(q, k)) { n++; }
            }
        }
        return n;
    },

    /** 空态样式一次性注入（幂等；不新增 CSS 文件与容器引用） */
    ensureEmptyStyle: function () {
        if (document.getElementById('gtsys-empty-style')) { return; }
        var css = ''
            + '.gtsys-empty{padding:46px 16px 50px;text-align:center;color:#8b9aa8;line-height:1.7}'
            + '.gtsys-empty i{display:block;margin-bottom:10px;font-size:30px;color:#c9d3da}'
            + '.gtsys-empty h4{margin:0 0 6px;font-size:14px;font-weight:600;color:#2f4050}'
            + '.gtsys-empty p{margin:0 0 14px;font-size:12px;color:#9aa7b2}'
            + '.gtsys-empty .btn{font-size:13px}';
        var el = document.createElement('style');
        el.id = 'gtsys-empty-style';
        el.type = 'text/css';
        el.appendChild(document.createTextNode(css));
        (document.head || document.body).appendChild(el);
    },

    /**
     * 工具栏层级 + 批量前置条件（G1 / G2 / S5，2026-11-12）
     *
     * 背景：工具栏颜色原本由 `cd_action.css_class` 逐动作决定，结果一屏出现
     * 主色/信息蓝/警告橙/危险红四种同权重按钮（用户管理 6 个按钮 4 种颜色），
     * 主操作（添加）不突出，误点删除的风险高。
     *
     * 规则（采用方案 G1「每屏一个主操作」+ G2「工具栏 ≤8」）：
     *   · 主操作：`add` 优先，没有 add 时取第一个 —— 保留 `btn-primary`；
     *   · 删除族（delete/soft_delete/force_delete）：`btn-danger btn-outline`（描边降权）；
     *   · 其余一律 `btn-default`（信息/警告/成功色降为次色）；
     *   · `data-check=1|2` 的按钮在未勾选时禁用（点了才提示属于无效点击）。
     *
     * 只处理工具栏容器内的按钮，行内按钮（`data-row-id`）与卡片容器不动。
     * 幂等：多次 initTable 结果一致。
     *
     * @param {jQuery} $table 表格
     */
    applyToolbarHierarchy: function ($table) {
        var $bar = $($table.data('toolbar') || ('#' + $table.attr('id') + 'Toolbar'));
        if (!$bar.length) { return; }
        var $btns = $bar.find('button[data-action]');
        if (!$btns.length) { return; }

        var $primary = $btns.filter('[data-action="add"]').first();
        if (!$primary.length) { $primary = $btns.first(); }

        $btns.each(function () {
            var $b = $(this);
            var act = String($b.data('action') || '');
            $b.removeClass('btn-primary btn-info btn-warning btn-success');
            if (this === $primary[0]) {
                $b.addClass('btn-primary');
                return;
            }
            if (act === 'delete' || act === 'soft_delete' || act === 'force_delete') {
                $b.addClass('btn-danger btn-outline');
                return;
            }
            $b.addClass('btn-default');
        });

        // 需选行（check=1 单条 / 2 多条）才算有效的按钮：未勾选时禁用。
        // check=4（导出等「当前筛选全部」语义）不禁用。
        var $needSel = $btns.filter(function () {
            var c = String($(this).data('check'));
            return c === '1' || c === '2';
        });
        if (!$needSel.length) { return; }
        var sync = function () {
            var n = ($table.bootstrapTable('getSelections') || []).length;
            // 2026-11-19 第 10 轮终评 R2（红线）：原来用 `prop('disabled', true)` 表示
            // "未选行不可用"——但**禁用按钮浏览器根本不派发 click 事件**，用户点下去零反馈，
            // 只能靠 hover title 猜。改成 `aria-disabled` + 类名（视觉仍是置灰），
            // 由 gtsys-action.js 的全局拦截给出"请先选择记录"提示。
            $needSel.each(function () {
                var $b = $(this);
                if (n === 0) {
                    $b.attr('aria-disabled', 'true').addClass('gtsys-need-selection')
                        .attr('title', '请先选择记录');
                    $b.prop('disabled', false);
                } else {
                    $b.removeAttr('aria-disabled').removeClass('gtsys-need-selection').removeAttr('title');
                }
            });
        };
        $table.off('check.bs.table.gtsysToolbar uncheck.bs.table.gtsysToolbar '
            + 'check-all.bs.table.gtsysToolbar uncheck-all.bs.table.gtsysToolbar '
            + 'post-body.bs.table.gtsysToolbar')
            .on('check.bs.table.gtsysToolbar uncheck.bs.table.gtsysToolbar '
                + 'check-all.bs.table.gtsysToolbar uncheck-all.bs.table.gtsysToolbar '
                + 'post-body.bs.table.gtsysToolbar', sync);
        sync();
    },

    /** 刷新指定表格，parms 可透传 bootstrapTable('refresh', parms) 选项 */
    refreshTable: function (id, parms) {
        $('#' + id).bootstrapTable('refresh', parms || {});
    },

    /** 搜索：收集 data-search-field 参数，可选追加额外参数，然后刷新表格 */
    search: function (id, extraParams) {
        var query = gtsys.collectParams();
        if (extraParams) $.extend(query, extraParams);
        // A8（2026-10-22）：搜索条件同步进 URL —— 刷新 / 分享 / 前进后退都能还原。
        // 只写"搜索项"，分页/排序/一次性参数/框架上下文由 syncSearchUrl 内的 SKIP 表挡掉。
        gtsys.syncSearchUrl(query);
        $('#' + id).bootstrapTable('refresh', { query: query });
    },

    /**
     * 把搜索条件写进当前 URL 的查询串（A8，2026-10-22）
     *
     * **为什么挂在 `search()` 而不是 `queryParams`**：`queryParams` 每次请求都跑（翻页、排序、
     * 刷新、首次加载都算），在里面写 URL 会反复 `replaceState`，且无法区分"用户点了搜索"与
     * "用户翻了一页"；`search()` 才是语义事件。
     *
     * `resetSearch()` 会先清空输入再调 `search()` ⇒ 重置时这里收到的是**空条件** ⇒ URL 上的搜索键
     * 被自动清掉，因此**不需要单独处理重置**。
     *
     * 用 `history.replaceState`（不新增历史记录）：否则用户每搜一次，浏览器"后退"就得多点一下。
     *
     * @param {Object} query 搜索条件（collectParams 的产出，可能混有分页/排序键）
     */
    syncSearchUrl: function (query) {
        if (!window.history || !window.history.replaceState || !window.URLSearchParams) {
            return;
        }
        // SKIP：不属于"用户可见搜索条件"的键，一律不进 URL
        //   · 分页/排序：翻页不该改变 URL 语义（若要收藏到第 N 页应另做，不混进搜索）
        //   · picker_value：选择页的一次性预查参数，进 URL 会让选择页永远只显示"已选"
        //   · 框架上下文：src_menu_id / menu_id / table_id / app_id 是页面定位参数，必须原样保留
        //   · 选择页打开参数（2026-12-02 补）：field / text_field / mode / table / pk / fmturl / sync
        //     是 `gtsys.openPopup` 传给选择页的**回填协议参数**，不是搜索条件。此前不在 SKIP 表里，
        //     选择页只要点一次「搜索」，URL 就被重写成不带 field 的地址 —— 刷新后回填目标丢失，
        //     保存时 popupSelected 找不到目标控件（实测：选择页内上传后自动刷新触发 search，参数被清）。
        var SKIP = {
            page: 1, limit: 1, offset: 1, sort: 1, order: 1, picker_value: 1,
            src_menu_id: 1, menu_id: 1, table_id: 1, app_id: 1,
            field: 1, text_field: 1, mode: 1, table: 1, pk: 1, fmturl: 1, sync: 1
        };
        var params = new window.URLSearchParams(window.location.search);
        // 先摘掉当前 URL 上的旧搜索键（SKIP 表内的保留不动），再由本次条件重建
        var drop = [];
        params.forEach(function (v, k) {
            if (!SKIP[k]) {
                drop.push(k);
            }
        });
        drop.forEach(function (k) { params.delete(k); });
        $.each(query || {}, function (k, v) {
            if (SKIP[k] || v === '' || v === null || v === undefined) {
                return;
            }
            params.set(k, String(v));
        });
        var qs = params.toString();
        window.history.replaceState(
            null,
            '',
            window.location.pathname + (qs !== '' ? '?' + qs : '') + (window.location.hash || '')
        );
    },

    /**
     * 从当前 URL 读回搜索条件（A8，2026-10-22）
     *
     * ⚠ 与 `syncSearchUrl` 的 SKIP 表**必须同源**：写进 URL 的键，读回来也要认，
     * 否则会出现"URL 上有参数、列表却不按它过滤"的静默失效（与 type57 的 `$mainT` 前缀 bug
     * 同一类：单侧改了对侧不认，表现是"配了没效果"且完全无报错）。
     *
     * @returns {Object} 纯搜索键对象（不含分页/排序/框架参数）
     */
    readSearchUrl: function () {
        var out = {};
        if (!window.URLSearchParams) {
            return out;
        }
        var SKIP = {
            page: 1, limit: 1, offset: 1, sort: 1, order: 1, picker_value: 1,
            src_menu_id: 1, menu_id: 1, table_id: 1, app_id: 1
        };
        var params = new window.URLSearchParams(window.location.search);
        params.forEach(function (v, k) {
            if (SKIP[k] || v === '') {
                return;
            }
            out[k] = v;
        });
        return out;
    },

    /**
     * 把 URL 里的筛选条件**回填到搜索控件**（2026-11-18 第 8 轮评审）
     *
     * 背景：`readSearchUrl()` 只让"取数"用上 URL 条件，控件本身仍是空的 ——
     * 用户从别处点链接（?kw=李秀英&status=3）进来，列表已经筛好，但输入框空着、
     * 下拉回到"全部"，看不出当前是什么条件（经理评审实测）。
     *
     * 口径：只回填搜索表单里**同名控件**，不碰分页/排序/框架参数（与 readSearchUrl 同一 SKIP 表）。
     * 范围参数（`x_start`/`x_end`）按同名回填；多选（name 带 []）按值匹配 option。
     */
    fillSearchFromUrl: function () {
        var q = gtsys.readSearchUrl ? gtsys.readSearchUrl() : {};
        var keys = Object.keys(q);
        if (!keys.length) {
            return;
        }
        var $form = $('#searchForm');
        if (!$form.length) {
            return;
        }
        keys.forEach(function (k) {
            var $el = $form.find('[name="' + k + '"]');
            if (!$el.length) {
                // 兼容 name="x[]" 的多选：按名字前缀找
                $el = $form.find('[name="' + k + '[]"]');
            }
            if (!$el.length) {
                // 兼容"只有 id 没有 name"的搜索控件（如 type36 关键字框 `#kw`，只有 data-search-field）
                $el = $form.find('#' + k);
            }
            if (!$el.length) {
                return;
            }
            if ($el.is('select')) {
                // 下拉按值选中；值可能来自枚举/外键，直接 val() 即可
                $el.val(q[k]);
            } else {
                $el.val(q[k]);
            }
        });
    },

    /** 重置搜索表单内容，清空输入后触发搜索 */
    resetSearch: function (formId, tableId, extraParams) {
        $('#' + formId).find('input, select').each(function () { $(this).val(''); });
        gtsys.search(tableId, extraParams);
    },

    /** 获取表格选中行（单条），单选/多选模式下均返回第一条或 null */
    getSelection: function (tableId) {
        var sel = $('#' + tableId).bootstrapTable('getSelections');
        return sel.length ? sel[0] : null;
    },

    /** 获取表格所有选中行（数组），无选中时返回空数组 */
    getSelections: function (tableId) {
        return $('#' + tableId).bootstrapTable('getSelections') || [];
    },

    /**
     * 表格操作代理：提供链式编程接口，借鉴 BSTable 的 set/setData/clear/refresh 风格
     * 通过 _queryPool 数据缓存实现参数隔离，不影响其他表格。
     * 用法：gtsys.table('tableId').set('status', 1).search()
     */
    table: function (tableId) {
        var $el = $('#' + tableId);
        var api = {
            /** 设置一个或多个查询参数，value 省略时自动从 DOM 读取 $(\\"#\\" + key).val() */
            set: function (key, value) {
                var pool = $el.data('_queryPool') || {};
                if (typeof key === 'object') {
                    $.extend(pool, key);
                } else {
                    pool[key] = (typeof value === 'undefined') ? $('#' + key).val() : value;
                }
                $el.data('_queryPool', pool);
                return api;
            },
            /** 批量替换所有查询参数 */
            setData: function (data) {
                $el.data('_queryPool', data || {});
                return api;
            },
            /** 清空所有查询参数 */
            clear: function () {
                $el.removeData('_queryPool');
                return api;
            },
            getSelection: function () {
                return gtsys.getSelection(tableId);
            },
            getSelections: function () {
                return gtsys.getSelections(tableId);
            },
            /** 刷新表格，合并 _queryPool 中的参数到 query 中发送 */
            refresh: function (parms) {
                var opts = $.extend({}, parms);
                var pool = $el.data('_queryPool');
                if (pool) {
                    opts.query = $.extend({}, opts.query, pool);
                }
                $el.bootstrapTable('refresh', opts);
                return api;
            },
            /** 搜索：合并全局 data-search-field 参数 + _queryPool 参数 + 传入参数 */
            search: function (extraParams) {
                var query = gtsys.collectParams();
                var pool = $el.data('_queryPool');
                if (pool) $.extend(query, pool);
                if (extraParams) $.extend(query, extraParams);
                $el.bootstrapTable('refresh', { query: query });
                return api;
            },
            /** 重载：等价于 search() 无额外参数 */
            reload: function () {
                return api.search();
            },
            /** 销毁表格实例并清除关联的查询参数缓存 */
            destroy: function () {
                $el.bootstrapTable('destroy');
                $el.removeData('_queryPool');
                return api;
            }
        };
        return api;
    },
    };
    for (var k in part) {
        if (Object.prototype.hasOwnProperty.call(part, k)) { gtsys[k] = part[k]; }
    }

    // 搜索方案（E5）：有 `#searchForm` 的页面自动挂载；无搜索栏的页面内部会直接返回
    if (window.jQuery) {
        window.jQuery(function () { gtsys.ensureSearchPreset(); });
    }
})();
