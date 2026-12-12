/**
 * gtsys 通用交互引擎 · 动作引擎（按钮绑定 / 分发 / 各 action 处理器）
 *
 * 2026-09-08 由原 public/admin/js/gtsys.js 按依赖组拆分（方法文本零改动，仅改包装：
 * 方法挂到全局 gtsys 命名空间；模块间经 gtsys.xxx 运行期调用，加载顺序见
 * app/sys/view/common/_container.html —— 需在 gtsys-core.js 之后加载）。
 */
/* 依赖：gtsys-core.js 先行（window.gtsys 已存在） */
(function () {
    var part = {

    /** 绑定按钮点击事件，收集 data-* 属性后交给 dispatch 分发 */
    bindAction: function ($btn) {
        // 先解绑避免重复绑定（表格刷新/翻页时 actions 会反复渲染）
        $btn.off('click').click(function () {
            // 「未选行」守卫（2026-11-19 第 10 轮终评 R2 红线）：
            // 这类按钮不再用 `disabled`（浏览器不派发 click，用户点下去零反馈），
            // 改为 `aria-disabled` + `.gtsys-need-selection` 类，点击时给出明确提示。
            if ($btn.attr('aria-disabled') === 'true' || $btn.hasClass('gtsys-need-selection')) {
                if (window.layer && layer.msg) {
                    layer.msg('请先勾选一行记录再操作', { icon: 0, time: 1800 });
                } else if (window.Feng && Feng.info) {
                    Feng.info('请先勾选一行记录再操作');
                }
                return false;
            }
            // 查找所属表格：① 从 DOM 向上找 data-gtsys-table；② 卡片视图容器
            // （`data-card-source="#xxxTable"` —— 卡片里的行按钮不在表格 DOM 内，
            // 见 view_template=card 与 public/admin/js/gtsys-card.js）；③ 都找不到时按 toolbar 命名约定反推
            var $table = $btn.closest('[data-gtsys-table]');
            var $cardBox = $btn.closest('[data-card-source]');
            var tableId = $table.length
                ? $table.attr('id')
                : ($cardBox.length
                    ? String($cardBox.attr('data-card-source') || '').replace('#', '')
                    : ($btn.closest('[id$=\"Toolbar\"]').attr('id') || '').replace('Toolbar', ''));
            // 第四级兜底：**行内分组浮层里的按钮不在表格 DOM 内**（浮层由 rowGroupToggle append 到 body），
            // 上面三级全部落空 ⇒ opt.tableId 为空 ⇒ 成功后 `refreshByContext` 无处可刷（列表停在旧数据）。
            // 单表格页取页面首个表格即可（2026-10-11 测试床实测：分组里的动作点完不刷新）。
            if (!tableId) { tableId = $('[data-gtsys-table]').first().attr('id') || ''; }
            return gtsys.dispatch($btn.data('action'), {
                url: $btn.data('url'),
                title: $btn.data('title') || '',
                check: $btn.data('check') || 0,
                confirm: $btn.data('confirm') || '',
                // A7（2026-10-23）：尺寸经 clampDialogDim 钳制 —— 窄屏不溢出、宽屏保持原值。
                // 此处是 5 个弹窗（add/edit/view/pick/其它）**唯一**的 opt 构造点，改这一处即全覆盖。
                width: gtsys.clampDialogDim($btn.data('dialog-width') || '900px', 'w'),
                height: gtsys.clampDialogDim($btn.data('dialog-height') || '100%', 'h'),
                rowId: $btn.data('row-id'),
                // 批量上限（cd_action.batch_limit，2026-09-09 起消费）：批量语义按钮由生成器
                // 输出 data-batch-limit，处理器在确认/打开前按勾选数拦截
                batchLimit: parseInt($btn.data('batch-limit') || '0', 10) || 0,
                // type=9(open) 弹窗动作可自定义把当前行主键传给目标页的参数名；
                // 缺省用 id（保持既有弹窗打开单条记录的行为），跨控制器列表页可指定如 menu_id
                param: $btn.data('param') || 'id',
                // 成功回调（cd_action.success_callback，2026-10-11 接线启用）：生成器**仅在该列非空时**
                // 输出 data-success-callback，故未配置的动作此处恒为空串 → 行为与接线前逐字一致
                successCallback: $btn.data('success-callback') || '',
                // 响应载荷键（cd_action.output_schema.data_key）：服务返回值在该键下，处理器据此读
                // 运行期指令 `__ui`；未配置时为空串 → handleServiceResult 回落约定键 data
                responseKey: $btn.data('response-key') || '',
                // 按钮元素本身：成功回调的第二个实参（回调常需要它定位所在行/表单）
                $btn: $btn,
                tableId: tableId
            });
        });
    },

    /**
     * 动作分发：根据 typename 字符串查找对应的 handler 并执行
     * 对象映射表比 switch-case 更易扩展，新增动作只需添加一个映射项
     * 覆盖 sysaction.php 定义的全部动作类型（list 为根页本身，无按钮分发；
     * 登录/改密不占用动作类型——由应用蓝图 Login/Base 提供，见 2026-09-08 决策）。
     */
    dispatch: function (typename, opt) {
        var handlers = {
            add: gtsys.actionAdd,
            edit: gtsys.actionUpdate,
            delete: gtsys.actionDelete,
            view: gtsys.actionView,
            export: gtsys.actionExport,
            import: gtsys.actionImport,
            batch_update: gtsys.actionBatchUpdate,
            open: gtsys.actionCustom,
            redirect: gtsys.actionRedirect,
            update_field: gtsys.actionFieldOp,
            soft_delete: gtsys.actionSoftDelete,
            recycle: gtsys.actionRecycle,
            force_delete: gtsys.actionForceDelete,
            restore: gtsys.actionRestore,
            call_service: gtsys.actionCallService,
            service_form: gtsys.actionServiceForm,
            inc_dec: gtsys.actionRowPost,
            arrow_sort: gtsys.actionRowPost,
            call_http: gtsys.actionCallService,
            // HTTP 弹窗（type24 call_http_form）：形态同 service_form（打开参数表单弹窗，无需选行），
            // 差别在提交后由后端调 HTTP 端点而非本菜单 Service —— 前端复用同一 handler 即可
            call_http_form: gtsys.actionServiceForm,
            // 打印（type25 print）：模板驱动，无模板直接默认打印、有模板弹下拉选模板（新窗口打印）
            print: gtsys.actionPrint,
            // LODOP 打印（type28 lodop_print）：与 print 同一面板形态（同一公共实现），
            // 差异在打印引擎与模板实体：打印页由 base\LodopService 产出，交客户端控件（C-Lodop）执行
            lodop_print: gtsys.actionLodopPrint,
            // 外部集成同步（type27 integration_sync）：形态同 call_service（确认后 POST 行主键），
            // 服务端交给 base\integration\SyncService（推送/拉取由动作 config 与映射决定）
            integration_sync: gtsys.actionCallService,
            // 勾选复制（type29 copy_selected，2026-10-20）：**纯前端动作** —— 读勾选行 → 按按钮上的
            // data-copy-template 拼文本（列 \t / 行 \n / 可带表头）→ 写剪贴板。
            // 不发请求、无控制器方法（生成器对无方法模板的类型直接跳过）。
            // ⚠ 本表是**显式映射**，不是"action+驼峰"自动匹配 —— 漏登记这一行，handler 写得再对也调不到。
            copy_selected: gtsys.actionCopySelected
        };
        var handler = handlers[typename];
        // 把动作类型透传给处理器（2026-11-12，I2/G6）：确认文案要按类型区分
        // 「删除可还原 / 彻底删除不可恢复 / 恢复」，此前处理器只能拿到按钮上的 confirm 文案，
        // 无法在缺省文案里写清可恢复性。opt 每点击新建，回填不污染其它调用。
        if (opt && typeof opt === 'object') { opt.typename = typename; }
        if (handler) return handler(opt);
    },

    /** 添加：弹出 iframe 弹窗加载添加页面
     * 宿主归属上下文透传（2026-09-08 起声明驱动）：当前列表是"按宿主过滤"页面时
     * （列表 data-url 由控制器按 url_filter_fields 声明拼接 URL 上下文过滤参数，
     * 如 ?menu_id=2 的字段/动作管理、?table_id=13 的字段设置/表格关联、?app_id=N 的
     * 菜单管理），把该 data-url 中值非空的查询参数原样带入新增弹窗 —— 后端 add 非 POST
     * 分支按同名 GET 参数预填宿主归属字段作为默认值（后端 ControllerGenerator 与列表
     * data-url 同源消费）。取代旧版硬编码仅透传 menu_id 的特判，其它键（table_id/app_id）
     * 由 url_filter_fields 声明自动覆盖，未带上下文参数的普通列表零变化。
     */
    actionAdd: function (opt) {
        // 宿主上下文参数拼接入新增弹窗 URL：复用 core 的 appendContextQuery
        // （从所属列表 data-url 读 url_filter_fields 声明参数，值非空才带；见上方方法注释）
        var url = gtsys.appendContextQuery(Feng.ctxPath + '/' + opt.url, opt.tableId);
        // 打开即给加载反馈（2026-11-02 UI 走查）：重表单（45 字段 + 编辑器）在 dev server 下
        // 首次打开可能 3~6s 才出内容，此前弹窗区是纯白，用户会以为点坏了。
        // 口径：iframe load 即关；弹窗关闭兜底；8s 超时兜底（避免 load 不触发时永远转圈）。
        var loadIndex = layer.load(2, { shade: 0.08 });
        var loadTimer = null;
        var closeLoad = function () {
            if (loadTimer !== null) { clearTimeout(loadTimer); loadTimer = null; }
            if (loadIndex !== null) { layer.close(loadIndex); loadIndex = null; }
        };
        loadTimer = setTimeout(closeLoad, 8000);
        layer.open({
            type: 2, title: opt.title || '添加',
            // maxmin：标题栏显示最小化/最大化/还原按钮（layer 2.1 原生支持完整闭环）
            maxmin: true,
            area: [opt.width, opt.height],
            content: url,
            success: function (layero) {
                var iframe = layero.find('iframe')[0];
                if (iframe) {
                    // ⚠ 只绑 load 事件不够（2026-11-04 实测）：本地/快响应时 iframe 可能在
                    // success 回调执行前就已加载完，load 事件不会补发 ⇒ loading 遮罩一直盖在
                    // 弹窗上，直到超时才消失（原实现 20s，用户看到的是"弹窗打开但灰蒙蒙 20 秒"）。
                    // 故绑定后再同步判一次 readyState：已 complete 就立即关闭遮罩。
                    iframe.addEventListener('load', closeLoad);
                    try {
                        if (iframe.contentDocument && iframe.contentDocument.readyState === 'complete') {
                            closeLoad();
                        }
                    } catch (e) { /* 跨域 iframe 读不到 document，交给 load 事件 */ }
                }
                gtsys.addFrameTools(layero);
            },
            end: closeLoad
        });
        return false;
    },

    /** 获取表格的主键字段名 */
    getPkField: function (tableId) {
        return $('#' + tableId).data('_pkId') || 'id';
    },

    /**
     * 批量上限拦截（cd_action.batch_limit，2026-09-09 起消费，与生成控制器后端校验同口径）
     * 批量语义处理器（删除/彻底删除/还原/批量修改）在确认或打开前调用：
     * 勾选数量超过按钮 data-batch-limit（opt.batchLimit）时提示并阻止本次操作，
     * 避免误勾超量造成大范围删除/更新；0/未配置 = 不限制，恒放行。
     * @return boolean true=放行；false=已拦截（调用方应直接 return false）
     */
    checkBatchLimit: function (opt, ids) {
        var limit = opt && opt.batchLimit ? parseInt(opt.batchLimit, 10) : 0;
        if (limit <= 0) return true;
        var n = (ids && ids.length) ? ids.length : 0;
        if (n <= limit) return true;
        Feng.info((opt.title || '该操作') + '单次最多处理 ' + limit + ' 条记录（当前选择了 ' + n + ' 条，超出上限），请减少勾选数量');
        return false;
    },

    /**
     * 统一服务响应处理器（2026-10-11 新增）：把「status=00 之后做什么」从各 handler 收口到一处
     *
     * 消费两类来源：
     *   ① **元数据（生成期烘焙）**：`cd_action.success_callback`（成功回调 JS 名）与
     *      `cd_action.output_schema.data_key`（响应载荷键）—— 由按钮的 `data-success-callback` /
     *      `data-response-key` 带入（生成器仅在非空时输出这两个属性）；
     *   ② **运行期指令**：服务方法返回的数组里带 `__ui` 键（契约见
     *      docs/action-system-design.md §15.4），支持 msg/tip/refresh/close/url/redirect/download。
     *      有了它，type19 服务弹窗**不必**再自行 `echo json + exit` 劫持响应。
     *
     * 执行顺序（回调恒在最后，可在回调里覆盖后续行为；与 data-init-callback 的"回填后追加调用"同范式）：
     *   提示 → 跳转/开窗/下载 → 刷新列表 → 关闭弹窗 → 成功回调。
     *
     * @param {Object} res 后端响应（{status,msg,...}）
     * @param {Object} cfg {key,tableId,inDialog,callback,$btn,opt}
     * @returns {Object} 运行期指令对象（无指令时为空对象，便于调用方判空）
     */
    handleServiceResult: function (res, cfg) {
        cfg = cfg || {};
        // 载荷键：按钮声明（data-response-key）优先，否则约定键 data
        var key = cfg.key || 'data';
        var payload = (res && typeof res === 'object' && key) ? res[key] : undefined;
        var ui = (payload && typeof payload === 'object' && !Array.isArray(payload)
            && payload.__ui && typeof payload.__ui === 'object') ? payload.__ui : {};

        // ① 提示：指令 msg > 响应 msg > 默认文案；tip 取白名单，并**按实际可用方法回落**
        //
        // 为什么要回落链：admin 的 `Feng` 只提供 success / error / info（**没有 warning**，2026-10-11 实测），
        // 直接 `Feng[tip](msg)` 会静默落到 success —— `__ui.tip='warning'` 看起来"没生效"。
        // 语义相近的依次回落：warning → info → success；info → success。
        var tipChain = {
            success: ['success'],
            error:   ['error'],
            info:    ['info', 'success'],
            warning: ['warning', 'info', 'success'],
        };
        var msg = ui.msg || res.msg || gtsys.t('ui_operate_success', '操作成功');
        var chain = tipChain[ui.tip] || tipChain.success;
        var shown = false;
        for (var ti = 0; ti < chain.length; ti++) {
            if (typeof Feng[chain[ti]] === 'function') { Feng[chain[ti]](msg); shown = true; break; }
        }
        if (!shown) { Feng.success(msg); }

        // ② 开窗 / 下载 / 跳转（地址一律经白名单，拒伪协议）
        //    顶层 res.url 是"服务自行 echo 响应"时代的既成约定（如二维码演示），保留为兼容通道
        var openUrl = ui.url || res.url;
        if (openUrl) { var u = gtsys.safeUrl(openUrl); if (u) { window.open(u, '_blank'); } }
        if (ui.download) { var d = gtsys.safeUrl(ui.download); if (d) { gtsys.triggerDownload(d); } }
        // redirect 用**只做协议白名单**的判定，**不得**先补 ctxPath：`openMenuTab()` 内部
        // 自己会拼 `Feng.ctxPath + '/' + url` —— 先补一次就成 `/sys//sys/…`（2026-10-11 规划测试床时发现）
        if (ui.redirect) { var r = gtsys.denyUnsafeUrl(ui.redirect); if (r) { gtsys.openMenuTab(r, cfg.opt ? cfg.opt.title : ''); } }

        // ②.5 操作结果页（F1/G10，2026-11-12）：服务方法返回 `__ui.result` 时统一开回执页
        //     结构：{title?, total, success, failed, items?[{name,msg}], back?}
        if (ui.result && typeof ui.result === 'object') { gtsys.showResult(ui.result); }

        // ③ 刷新列表（refresh!==false；显式 false 用于"只提示不刷新"的纯通知型动作）
        if (ui.refresh !== false) { gtsys.refreshByContext(cfg); }

        // ④ 成功回调（元数据声明）
        //
        // ⚠ **必须排在关窗之前**（2026-10-11 真机实测）：弹窗场景的 `closeDialog()` 会移除 iframe，
        //   其 JS 上下文随之失效 —— 之后发起的任何调用（哪怕回调已正确解析到**父页面**的函数）
        //   都不会真正执行：调用栈显示 `handleServiceResult` 已进入、计数器却恒为 0。
        gtsys.runSuccessCallback(cfg.opt || cfg, res, cfg.$btn, cfg.inDialog);

        // ⑤ 关闭当前弹窗（close!==false；仅弹窗场景）—— 收尾动作放最后，不阻断回调
        if (ui.close !== false && cfg.inDialog) { gtsys.closeDialog(); }

        return ui;
    },

    /**
     * 打开操作结果页（F1 / G10，2026-11-12）
     *
     * 场景：批量/导入/同步等“执行之后”需要告诉用户「成功多少、失败哪些、为什么」，
     * 而不是一条 3 秒 toast 或裸 JSON。
     *
     * 入参结构（`__ui.result` 与服务端约定一致）：
     *   { title?:string, total?:int, success?:int, failed?:int,
     *     items?:[{name:string, msg:string}], back?:string }
     *
     * 实现：以 query 打开 `Base/result`（iframe 弹窗）。items 走 JSON + `$.param` 编码，
     * 页面侧显式 htmlspecialchars；只带前 50 条（GET URL 长度与 PHP 查询串限制），
     * 超出部分由页面“失败 N 条”计数表达。
     *
     * @param {Object} r 结果载荷
     * @returns {boolean} 恒 false（与其它 handler 口径一致）
     */
    showResult: function (r) {
        r = (r && typeof r === 'object') ? r : {};
        var items = Array.isArray(r.items) ? r.items.slice(0, 50) : [];
        var q = $.param({
            title:   r.title || '操作结果',
            total:   parseInt(r.total, 10) || 0,
            success: parseInt(r.success, 10) || 0,
            failed:  parseInt(r.failed, 10) || 0,
            items:   JSON.stringify(items),
            back:    r.back || '',
            hint:    r.hint || ''
        });
        layer.open({
            type: 2,
            title: r.title || '操作结果',
            // 有失败清单需要滚动空间；全成功时收短，避免大片空白
            area: [gtsys.clampDialogDim('560px', 'w'),
                gtsys.clampDialogDim((parseInt(r.failed, 10) || 0) > 0 ? '78%' : '52%', 'h')],
            content: Feng.ctxPath + '/Base/result?' + q,
            success: function (layero) { gtsys.addFrameTools(layero); }
        });
        return false;
    },

    /**
     * 批量操作回执（A1，2026-11-13）
     *
     * 批量删除 / 软删除 / 恢复 / 彻底删除成功后统一开结果页：给出总数、成功数与
     * 可还原/不可逆提示；单条操作仍走 toast（结果页对单条是打扰）。
     *
     * 说明：批量删除在服务端是原子 `whereIn` 更新，没有真实的“部分失败”，因此
     * `failed` 恒为 0；等将来服务端返回 `__ui.result` 时本函数可直接让位于它。
     *
     * @param {Object} opt  分发参数（用于标题）
     * @param {Array}  ids  本次操作的记录主键
     * @param {string} hint 可还原/不可逆提示
     */
    batchResult: function (opt, ids, hint) {
        return gtsys.showResult({
            title: (opt && opt.title) ? opt.title + '回执' : gtsys.t('ui_operate_result', '操作结果'),
            total: ids.length,
            success: ids.length,
            failed: 0,
            hint: hint || ''
        });
    },

    /**
     * 成功回调执行器（cd_action.success_callback，2026-10-11 接线启用）
     *
     * 回调名由后台「动作管理 → 成功回调」录入，取 `gtsys.resolveCallback()` 同款解析：
     * 顶层函数名（`myCb`）或命名空间点路径（`gtsys.reloadTable`）。
     * 调用签名 `(res, $btn, opt)`：响应体 / 触发的按钮元素 / 分发时的完整参数对象。
     *
     * **执行上下文（关键）**：弹窗场景（`inDialog=true`）优先在**父页面**解析并执行 —— 回调
     * 的典型用途是"刷新列表 / 跳转列表页"，而弹窗 iframe 里通常没有列表，在 iframe 内跑
     * `gtsys.reloadTable` 只会刷一个空表（静默无效）。列表页按钮（inDialog=false）保持当前页。
     *
     * 容错：名字写错（解析不到函数）静默跳过；回调内部抛错**只记控制台**，不影响主流程
     * （提示与列表刷新已经完成）—— 元数据里手填的 JS 名不该让业务操作看起来"失败"。
     *
     * @param {Object}  opt      分发参数（含 successCallback / $btn）
     * @param {Object}  res      后端响应体
     * @param {Element} $btn     触发的按钮元素（可选）
     * @param {boolean} inDialog 是否弹窗场景（决定是否上溯父页面执行）
     */
    runSuccessCallback: function (opt, res, $btn, inDialog) {
        var cb = (opt && opt.successCallback) ? String(opt.successCallback) : '';
        if (!cb) { return null; }
        // 解析宿主：弹窗场景优先父页面（同源），回落当前页。
        // ⚠ 必须把父窗口作为**解析根**传进去：`resolveCallback` 内部用的是它自己闭包里的 window，
        //   直接 `parent.gtsys.resolveCallback(cb)` 仍会在**弹窗 iframe** 里找同名函数
        //   （iframe 也加载了 gtsys 系列）→ 回调在弹窗里跑、列表页毫无反应（2026-10-11 真机实测）。
        var parentWin = (inDialog && window.parent && window.parent !== window) ? window.parent : null;
        var fn = null;
        if (parentWin && parentWin.gtsys && typeof parentWin.gtsys.resolveCallback === 'function') {
            fn = parentWin.gtsys.resolveCallback(cb, parentWin);
        }
        if (!fn) { fn = gtsys.resolveCallback(cb, window); }
        if (!fn) { return null; }
        try {
            return fn(res, $btn || (opt ? opt.$btn : null) || null, opt);
        } catch (e) {
            if (window.console && console.error) {
                console.error('[gtsys] success_callback 执行失败：' + cb, e);
            }
            return null;
        }
    },

    /**
     * 跳转/下载地址白名单（`__ui` 指令与顶层 res.url 共用）
     *
     * 放行：站内相对路径（补 Feng.ctxPath，与 openMenuTab/actionView 同约定）与 http(s)/`//` 绝对地址；
     * 显式拒绝 `javascript:` / `data:` / `vbscript:` / `file:` 等伪协议 —— 指令地址虽由服务端给出，
     * 但一旦其数据源被污染，前端直接当 URL 用就是一条脚本执行面（纵深防御）。
     * @returns {string} 合法地址；被拒或空值返回空串（调用方据此跳过该动作）
     */
    safeUrl: function (u) {
        var url = String(u === null || u === undefined ? '' : u).trim();
        if (!url) { return ''; }
        if (/^(javascript|data|vbscript|file|blob):/i.test(url)) { return ''; }
        return gtsys.resolveRowUrl(url);
    },

    /**
     * 伪协议白名单**判定**（不补前缀）：合法返回**原值**，伪协议/空值返回空串
     *
     * 与 `safeUrl()` 的分工：`safeUrl()` 会按站内约定补 `Feng.ctxPath`（适合交给 `window.open` /
     * 触发下载的完整地址）；而 `redirect` 指令的消费方 `openMenuTab()` **自己会补前缀**，
     * 先补一次就成 `/sys//sys/…`（2026-10-11 规划测试床时发现）。故跳转类走本判定。
     */
    denyUnsafeUrl: function (u) {
        var url = String(u === null || u === undefined ? '' : u).trim();
        if (!url) { return ''; }
        if (/^(javascript|data|vbscript|file|blob):/i.test(url)) { return ''; }
        return url;
    },

    /** 触发浏览器下载（隐藏 a 标签 + download，不打断当前页；下载地址请先过 safeUrl） */
    triggerDownload: function (url) {
        var a = document.createElement('a');
        a.href = url;
        // ⚠ **必须带 download 属性**：只设 href 再 click() 等于"导航到该地址"，
        // 图片/文件会把当前页直接顶掉（2026-10-11 测试床实测：点下载 → 整页变成那张图，
        // 上下文被销毁）。空值 = 用响应头/末段文件名。
        a.download = '';
        a.style.display = 'none';
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
    },

    // ===== 常用成功回调（cd_action.success_callback 直接填函数名即可用）=====
    // 约定：回调签名 (res, $btn, opt)，成功后由 runSuccessCallback() 调用。

    /**
     * 常用成功回调：刷新列表（`success_callback` 填 `gtsys.reloadTable`）
     *
     * 2026-10-11 补齐：`gtsys.reloadTable` 这个名字此前**只出现在演示元数据里、代码中并不存在**
     * （success_callback 是孤儿字段，没人消费 → 假名字从不报错）。接线后名字会被真正解析，
     * 故一并把它的实现补上 —— 语义 = "按当前上下文刷新列表"，与 handleServiceResult 的默认
     * 刷新同源（`refreshByContext`）。
     *
     * 注意：默认行为（未配 `__ui.refresh=false`）本来就会刷新一次；本回调用于**显式声明**
     * "这个动作成功后一定要刷新"，或在 `refresh=false` 时按需补刷。
     */
    reloadTable: function (res, $btn, opt) {
        gtsys.refreshByContext(opt || {});
        return true;
    },

    /**
     * 按上下文刷新列表
     *   · cfg.tableId 非空 → 直接刷新该表格（列表页按钮场景，与改造前 `gtsys.refreshTable(opt.tableId)` 等价）；
     *   · 否则（弹窗场景）→ 刷新**父页面第一个**表格（沿用 gtsys-form.js 既有口径）。
     */
    refreshByContext: function (cfg) {
        cfg = cfg || {};
        if (cfg.tableId) {
            gtsys.refreshTable(cfg.tableId);
            return;
        }
        var p = (window.parent && window.parent !== window) ? window.parent : null;
        if (!p || !p.gtsys || typeof p.gtsys.refreshTable !== 'function') { return; }
        var pid = p.$ ? p.$('[data-gtsys-table]').first().attr('id') : '';
        if (pid) { p.gtsys.refreshTable(pid); }
    },

    /** 修改：优先使用行内按钮的 rowId，无 rowId 时才从表格选中行获取 */
    actionUpdate: function (opt) {
        var pk = opt.rowId;
        if (!pk) {
            var sel = gtsys.getSelections(opt.tableId);
            if (!sel.length) { Feng.info(gtsys.t('ui_select_one_record', '请先选中一条记录')); return false; }
            // 单选守卫（2026-11-01）：data-check=1 的动作只作用于一条记录，原先只判了「空选择」，
            // 勾 2 条时**静默取第一条**打开编辑页（实测 tou 产品列表勾 2 条点「修改」，
            // 用户会误以为在批量改，实际只改了第一条）。多选一律拦下，与提示文案口径一致。
            if (String(opt.check) === '1' && sel.length > 1) {
                Feng.info(gtsys.t('ui_select_only_one', '只能选择一条记录')); return false;
            }
            pk = sel[0][gtsys.getPkField(opt.tableId)];
        }
        // 分隔符自适应（2026-09-19 修复）：生成器给每个动作 URL 追加了 `?src_menu_id=N`
        // （ViewActionTrait::withMenuId），URL 已带 query —— 硬编码 '?' 会拼成
        // `.../update?src_menu_id=1?id=2`（第二个 '?' 之后被当作查询值的延续，
        // 服务端读不到 id → 弹窗打开空表单）。故按 URL 是否已有 query 选 '?' / '&'，
        // 与 actionBatchUpdate / actionCustom / openInputPicker 同口径。
        var sep = (opt.url || '').indexOf('?') >= 0 ? '&' : '?';
        layer.open({
            type: 2, title: opt.title || '修改',
            // maxmin：标题栏显示最小化/最大化/还原按钮（layer 2.1 原生支持完整闭环）
            maxmin: true,
            area: [opt.width, opt.height],
            content: Feng.ctxPath + '/' + opt.url + sep + 'id=' + pk,
            success: function (layero) { gtsys.addFrameTools(layero); }
        });
        return false;
    },

    /**
     * 删除：智能适配单条/批量
     * - 有 opt.rowId → 单条删除（行内按钮场景）
     * - 无 opt.rowId → 取表格选中行，1 条走单条 id，N 条走批量 ids
     */
    actionDelete: function (opt) {
        var ids = opt.rowId ? [opt.rowId] : null;
        if (!ids) {
            var sel = gtsys.getSelections(opt.tableId);
            if (!sel.length) { Feng.info(gtsys.t('ui_select_one_record', '请先选中一条记录')); return false; }
            var pkField = gtsys.getPkField(opt.tableId);
            ids = sel.map(function (r) { return r[pkField]; });
        }
        // 批量上限拦截（cd_action.batch_limit，2026-09-09）
        if (!gtsys.checkBatchLimit(opt, ids)) return false;
        // 确认文案对象化（2026-11-12，I2/G6）：对象名 + 数量 + 可恢复性
        opt.count = ids.length;
        Feng.confirm(gtsys.confirmText(opt), function () {
          // 提交期忙态（2026-11-12，G7）：禁用并改文案，防连点
          gtsys.submitBusy(opt.$btn, function () {
            var ajax = new $ax(Feng.ctxPath + '/' + opt.url, function (data) {
                if (data.status === '00') {
                    // 批量（>1 条）开统一回执页；单条保持 toast（A1，2026-11-13）
                    if (ids.length > 1) {
                        gtsys.batchResult(opt, ids, gtsys.t('ui_result_recycle_hint', '已移入回收站，可在「回收站」中还原'));
                    } else {
                        Feng.success(data.msg);
                    }
                    gtsys.refreshTable(opt.tableId);
                    // 成功回调（cd_action.success_callback）：刷新之后执行；未配置时解析不到函数、空操作
                    gtsys.runSuccessCallback(opt, data, opt.$btn);
                }
                else { Feng.error(data.msg); }
            });
            ajax.set(ids.length > 1 ? 'ids' : 'id', ids.length > 1 ? ids.join(',') : ids[0]);
            ajax.start();
          });
        });
        return false;
    },

    /** 详情：优先使用行内按钮的 rowId，无 rowId 时才从表格选中行获取 */
    actionView: function (opt) {
        var pk = opt.rowId;
        if (!pk) {
            var sel = gtsys.getSelections(opt.tableId);
            if (!sel.length) { Feng.info(gtsys.t('ui_select_one_record', '请先选中一条记录')); return false; }
            // 单选守卫（2026-11-01）：同 actionUpdate —— 勾多条时详情页只会显示第一条，
            // 与用户看到的勾选状态不符，故 data-check=1 的多选一律拦下。
            if (String(opt.check) === '1' && sel.length > 1) {
                Feng.info(gtsys.t('ui_select_only_one', '只能选择一条记录')); return false;
            }
            pk = sel[0][gtsys.getPkField(opt.tableId)];
        }
        // 分隔符自适应：同 actionUpdate —— 动作 URL 由生成器带 `?src_menu_id=…`，
        // 硬编码 '?' 会拼出两个问号导致 id 丢失（2026-09-19 修复）。
        var sep = (opt.url || '').indexOf('?') >= 0 ? '&' : '?';
        // 弹窗标题带"业务编号"而不是主键（2026-11-18 第 31 轮评审）：
        // 评审看到的是「墓位管理 · 详情」→ 实际标题里若带主键会显示「编号 · 11」，像内部 ID。
        // 这里按行的业务编号字段优先（code / *_no），都没有才退回主键。
        var titleText = opt.title || '详情';
        var rowObj = null;
        try {
            var tableSel = gtsys.getSelections(opt.tableId);
            rowObj = tableSel && tableSel.length ? tableSel[0] : null;
        } catch (e) { rowObj = null; }
        if (rowObj) {
            var bizNo = rowObj.code || rowObj.pay_no || rowObj.burial_no || rowObj.menu_code || '';
            if (bizNo) { titleText = titleText + ' · ' + bizNo; }
        }
        layer.open({
            type: 2, title: titleText,
            // maxmin：标题栏显示最小化/最大化/还原按钮（layer 2.1 原生支持完整闭环）
            maxmin: true,
            area: [opt.width, opt.height],
            content: Feng.ctxPath + '/' + opt.url + sep + 'id=' + pk,
            success: function (layero) { gtsys.addFrameTools(layero); }
        });
        return false;
    },

    /** 软删除：优先使用行内按钮的 rowId，无 rowId 时从表格选中行获取 */
    actionSoftDelete: function (opt) {
        var ids = opt.rowId ? [opt.rowId] : null;
        if (!ids) {
            var sel = gtsys.getSelections(opt.tableId);
            if (!sel.length) { Feng.info(gtsys.t('ui_select_record_to_delete', '请先选中要删除的记录')); return false; }
            var pkField = gtsys.getPkField(opt.tableId);
            ids = sel.map(function (r) { return r[pkField]; });
        }
        // 批量上限拦截（cd_action.batch_limit，2026-09-09；彻底删除/还原委托本处理器同源生效）
        if (!gtsys.checkBatchLimit(opt, ids)) return false;
        // 确认文案对象化（2026-11-12，I2/G6）：force_delete / restore 也经本处理器，
        // 文案按 opt.typename 区分（彻底删除不可恢复、恢复后回列表）
        opt.count = ids.length;
        Feng.confirm(gtsys.confirmText(opt), function () {
          gtsys.submitBusy(opt.$btn, function () {
            var ajax = new $ax(Feng.ctxPath + '/' + opt.url, function (data) {
                if (data.status === '00') {
                    // 批量（>1 条）开统一回执页；提示按 typename 区分可还原/不可逆（A1，2026-11-13）
                    if (ids.length > 1) {
                        var batchHint = gtsys.t('ui_result_recycle_hint', '已移入回收站，可在「回收站」中还原');
                        if (String(opt.typename) === 'force_delete') {
                            batchHint = gtsys.t('ui_result_force_hint', '已彻底删除，不可恢复');
                        } else if (String(opt.typename) === 'restore') {
                            batchHint = gtsys.t('ui_result_restore_hint', '已从回收站还原');
                        }
                        gtsys.batchResult(opt, ids, batchHint);
                    } else {
                        Feng.success(data.msg);
                    }
                    gtsys.refreshTable(opt.tableId);
                    // 成功回调（cd_action.success_callback）：刷新之后执行；未配置时解析不到函数、空操作
                    gtsys.runSuccessCallback(opt, data, opt.$btn);
                }
                else { Feng.error(data.msg); }
            });
            ajax.set('ids', ids.join(','));
            ajax.start();
          });
        });
        return false;
    },

    /**
     * 行内单主键 AJAX 提交（type21 inc_dec 数值增减 / type22 arrow_sort 箭头排序共用）：
     * 优先取行按钮 rowId，无则取表格单选选中行；POST {id} 到动作 url，成功刷新列表；
     * confirm 非空时先弹确认框（与动作管理 confirm_text 联动）。字段/方向/步长已由
     * 生成期按动作 config 落码进控制器方法，前端无需再携带业务参数。
     */
    actionRowPost: function (opt) {
        var pk = opt.rowId;
        if (!pk) {
            var sel = gtsys.getSelections(opt.tableId);
            if (!sel.length) { Feng.info(gtsys.t('ui_select_one_record', '请先选中一条记录')); return false; }
            pk = sel[0][gtsys.getPkField(opt.tableId)];
        }
        // 树形列表（data-tree-config 启用）父节点透传（2026-09-15）：取当前行父节点字段值随请求
        // 上传（可为 0=根级），数据层据此按同父分组找相邻行；普通非树形列表无 tree-config，
        // 不携带 pid，回退全表相邻——与旧行为一致。
        var pid;
        var $postTable = $('#' + opt.tableId);
        var tree = $postTable.length ? $postTable.data('tree-config') : '';
        if (tree) {
            var pidField = String(tree).split(',')[0];
            var rows = $postTable.bootstrapTable('getData');
            var pkField = gtsys.getPkField(opt.tableId);
            // 行数据含该键（含值为 0）才上传；缺失则当作普通列表处理
            for (var ri = 0; ri < rows.length; ri++) {
                if (rows[ri][pkField] == pk && pidField in rows[ri]) {
                    pid = rows[ri][pidField];
                    break;
                }
            }
        }
        var doPost = function () {
          // 提交期忙态（2026-11-12，G7）：行内 ± / 排序点击后立刻给反馈，防连点重复增减
          gtsys.submitBusy(opt.$btn, function () {
            var ajax = new $ax(Feng.ctxPath + '/' + opt.url, function (data) {
                if (data.status === '00') {
                    Feng.success(data.msg);
                    gtsys.refreshTable(opt.tableId);
                    // 成功回调（cd_action.success_callback）：行内增减/排序同样支持成功后定制行为
                    gtsys.runSuccessCallback(opt, data, opt.$btn);
                } else {
                    Feng.error(data.msg);
                }
            });
            ajax.set('id', pk);
            if (pid !== undefined) { ajax.set('pid', pid); }
            ajax.start();
          });
        };
        if (opt.confirm) {
            opt.count = 1;
            Feng.confirm(gtsys.confirmText(opt), doPost);
        } else { doPost(); }
        return false;
    },

    /** 回收站：直接打开回收站列表弹窗（无需选中行，pid 由控制器自己处理） */
    actionRecycle: function (opt) {
        layer.open({
            type: 2, title: opt.title || '回收站',
            // maxmin：标题栏显示最小化/最大化/还原按钮（layer 2.1 原生支持完整闭环）
            maxmin: true,
            area: [opt.width, opt.height],
            content: Feng.ctxPath + '/' + opt.url,
            success: function (layero) { gtsys.addFrameTools(layero); }
        });
        return false;
    },

    /**
     * 重定向：站内相对路径经顶部选项卡打开，跨应用/外部地址改浏览器新标签页打开
     *
     * - 相对路径（如 `menu/index?app_id={pk}`）：复用 H+ 多标签结构在父窗口新增/激活选项卡
     *   （与 contabs.js 侧栏菜单 J_menuItem 行为一致），不替换当前 iframe 内容；
     * - 域内绝对路径（以 `/` 开头，如应用管理「跳转应用」的 `/admin/Index/index.html`）或
     *   外链（http(s)://、//）：**新标签页打开**——跨应用地址不能拼 Feng.ctxPath（会变成
     *   /sys/admin/...），且新标签可保留当前列表页上下文；
     * - `{pk}` 占位符：行内按钮场景用当前行主键（opt.rowId）替换；`{行字段}` 占位已在
     *   按钮渲染期由 formatter.actions 依行数据解析（见 gtsys.fillRowUrl）。工具栏按钮
     *   无行主键时不替换，也不应配置 {pk}。
     * - 仍含未解析占位符（该行缺目标列，如 cli 应用无入口地址）→ 提示并中止，不打开无效地址。
     */
    /**
     * 勾选复制（type29 `copy_selected`，2026-10-20）
     *
     * 把**勾选行**按模板拼成文本写入剪贴板。模板来自按钮的 `data-copy-template`
     * （生成期由 `config.copy_template` 落串），列分隔 `\t`、行分隔 `\n`（粘回 Excel 自动分列）。
     *
     * 与其它勾选类动作一致：勾选行**自己取**（`gtsys.getSelections(opt.tableId)`，分发器不传）。
     * 三条回退都在这里收口：
     *   ① 未配模板 ⇒ 按当前可见列 Tab 拼接；
     *   ② 某行缺值 ⇒ 该格留空；占位符指向的列不存在 ⇒ 原样保留 + `console.warn`；
     *   ③ 剪贴板 API 不可用（非安全上下文）⇒ `execCommand('copy')` 兜底。
     */
    actionCopySelected: function (opt) {
        var rows = gtsys.getSelections(opt.tableId);
        if (!rows.length) {
            Feng.info((opt.title || '勾选复制') + '：请先勾选要复制的行');
            return false;
        }
        var limit = parseInt((opt.$btn && opt.$btn.attr('data-batch-limit')) || 0, 10);
        if (limit > 0 && rows.length > limit) {
            Feng.info((opt.title || '勾选复制') + '：一次最多 ' + limit + ' 行（已勾选 ' + rows.length + '）');
            return false;
        }
        var tpl = $.trim((opt.$btn && opt.$btn.attr('data-copy-template')) || '');
        var text = gtsys.buildCopyText(rows, tpl, gtsys.copyColumns(opt.tableId), false);
        if (text === '') {
            Feng.info((opt.title || '勾选复制') + '：没有可复制的内容');
            return false;
        }
        gtsys.writeClipboard(text, function (ok) {
            if (ok) {
                Feng.success('已复制 ' + rows.length + ' 行');
            } else {
                Feng.error('复制失败：浏览器不允许写剪贴板（需 HTTPS，或手动选中后 Ctrl+C）');
            }
        });
        return false;
    },

    /**
     * 弹窗尺寸自适应（A7，2026-10-23）
     *
     * 背景：动作弹窗的尺寸由 `cd_action.dialog_width/height` 控制，生成器给的默认值是
     * **固定像素 `900px`**（`ViewActionTrait` 多处 `?? '900px'`）。宽屏没问题，但 1024/768 这类
     * 窄屏上 900px 会**超出视口**，而 layer 不会自动缩 —— 于是弹窗被裁掉、右侧按钮点不到。
     *
     * 本函数只对**像素值**做钳制（选它而不是改默认值为 `'90%'` 的原因：宽屏保持 900px 不变，
     * **不产生全局视觉变化**）：
     *   · 像素（`'900px'` / `900`）→ 宽高都不超过视口的 92%；
     *   · 百分比（`'90%'`）→ 原样返回（layer 按视口算，本就不会溢出）；
     *   · `'auto'` / 空 / 非法 → 原样返回（交给 layer 自己决定）。
     *
     * 调用点只有一处：`actionButton` 构造 `opt` 时（5 个弹窗共用同一个 opt）。
     *
     * @param {string|number} v    尺寸值（可能是 '900px' / '90%' / 'auto' / ''）
     * @param {string}        kind 'w' = 宽、'h' = 高
     * @returns {string}
     */
    clampDialogDim: function (v, kind) {
        var s = String(v == null ? '' : v).trim();
        if (s === '' || s === 'auto' || s.indexOf('%') >= 0) {
            return s;   // 百分比/auto 交给 layer，不干预
        }
        var px = parseFloat(s);
        if (isNaN(px) || px <= 0) {
            return s;
        }
        var vp = kind === 'h' ? (window.innerHeight || 800) : (window.innerWidth || 1280);
        // 高度按采用方案 I3 收口到 90vh（2026-11-12）：此前宽高统一 92%，
        // 900px 弹窗在小屏上高度仍可能压到浏览器工具栏；宽度保持 92% 不额外收紧。
        var max = Math.floor(vp * (kind === 'h' ? 0.9 : 0.92));
        return px > max ? (max + 'px') : s;
    },

    /**
     * 取当前操作对象名（I2/G6，2026-11-12）
     *
     * 来源优先级：
     *   ① 列表页 `document.title` —— 骨架把 `{block name="title"}` 写在 `<title>` 内，值即菜单标题
     *      （如「用户管理」）；去掉可能的「 - 后台管理」后缀；
     *   ② 动作按钮文案（opt.title）—— 弹窗内动作可能没有独立文档标题时的兜底；
     *   ③ 都取不到返回空串，确认文案自动退化为「该记录」，不硬造对象名。
     *
     * @param {Object} opt 动作参数
     * @returns {string}
     */
    actionObjectLabel: function (opt) {
        var t = '';
        try { t = String(document.title || ''); } catch (e) { t = ''; }
        t = t.replace(/\s*[-—|]\s*.*$/, '').trim();
        if (!t && opt && opt.title) {
            // 「批量修改」「添加」这类动词标题不是对象名，去掉后再判断
            t = String(opt.title).replace(/^(添加|新增|修改|编辑|删除|查看|详情|批量|导出|导入)/, '').trim();
        }
        return t;
    },

    /**
     * 生成确认文案（I2 / G6，2026-11-12）
     *
     * 规则：
     *   · 元数据里配了 `confirm_text` → 用它，并支持 `{count}` / `{object}` 两个占位符；
     *   · 没配 → 按动作类型给缺省文案，明确对象名、数量与可恢复性：
     *       删除 / 软删除 → 「删除后可在回收站还原」
     *       彻底删除     → 「彻底删除后不可恢复」
     *       恢复         → 「恢复后回到列表」
     *   · 数量取 `opt.count`（调用方按实际勾选数写入），单条走「该…记录」。
     *
     * @param {Object} opt 动作参数（需含 typename / count）
     * @returns {string}
     */
    confirmText: function (opt) {
        var n = parseInt(opt && opt.count, 10);
        if (isNaN(n) || n < 1) { n = 1; }
        var label = gtsys.actionObjectLabel(opt);
        var objectText = label ? '「' + label + '」' : '';
        var one = n === 1;
        var tpl = (opt && opt.confirm) ? String(opt.confirm) : '';
        var type = String((opt && opt.typename) || '');
        var destructive = (type === 'delete' || type === 'soft_delete'
            || type === 'force_delete' || type === 'restore');

        if (!tpl) {
            if (type === 'force_delete') {
                tpl = one
                    ? '确定彻底删除该' + objectText + '记录吗？彻底删除后不可恢复。'
                    : '确定彻底删除选中的 {count} 条' + objectText + '记录吗？彻底删除后不可恢复。';
            } else if (type === 'restore') {
                tpl = one
                    ? '确定恢复该' + objectText + '记录吗？恢复后回到列表。'
                    : '确定恢复选中的 {count} 条' + objectText + '记录吗？恢复后回到列表。';
            } else if (type === 'soft_delete' || type === 'delete') {
                tpl = one
                    ? '确定删除该' + objectText + '记录吗？删除后可在回收站还原。'
                    : '确定删除选中的 {count} 条' + objectText + '记录吗？删除后可在回收站还原。';
            } else {
                tpl = one
                    ? '确定对' + (objectText || '该记录') + '执行该操作吗？'
                    : '确定对选中的 {count} 条' + objectText + '记录执行该操作吗？';
            }
        } else if (destructive && label && tpl.indexOf(label) < 0) {
            // 元数据里是通用文案（如「确定删除选中的记录吗？」）时，补全 G6 三要素：
            // 对象名 + 数量 + 可恢复性。已写明对象名（{object} 占位或手写）则不重复追加。
            var recover = (type === 'force_delete')
                ? '，彻底删除后不可恢复'
                : (type === 'restore' ? '，恢复后回到列表' : '，删除后可在回收站还原');
            tpl += '（对象：' + label + '，共 ' + n + ' 条' + recover + '）';
        }
        return tpl
            .replace(/\{count\}/g, String(n))
            .replace(/\{object\}/g, label || '记录');
    },

    /**
     * 提交期按钮忙碌态（G7，2026-11-12）
     *
     * 背景：`$ax` 默认 `async:false`（同步请求），点击后浏览器主线程被占住，
     * 直接改按钮文案不会先绘制 —— 用户看到的是"点了没反应"，于是重复点。
     * 做法：先禁用按钮并换文案，**双 rAF 让浏览器先画一帧**，再执行真正的提交；
     * 同步请求返回后在 finally 里恢复原 HTML / 可点击状态。
     *
     * 只包「立即提交型」动作（删除/软删/彻底删除/恢复/行内增减排序/服务调用）；
     * 打开弹窗型动作（add/edit/view）不包 —— 它们已有 layer.load 遮罩。
     *
     * @param {jQuery}  $btn 触发按钮（可为空）
     * @param {Function} fn  真正的提交逻辑
     * @returns {boolean} 恒 false（与各 handler 口径一致）
     */
    submitBusy: function ($btn, fn) {
        var $b = ($btn && $btn.length) ? $btn : null;
        if ($b) {
            if ($b.data('gtsysBusy')) { return false; }   // 防连点：忙态期间直接丢弃
            $b.data('gtsysBusy', 1)
              .data('gtsysBusyHtml', $b.html())
              .data('gtsysBusyTitle', $b.attr('title') || '');
            $b.prop('disabled', true).addClass('gtsys-busy').attr('title', '处理中，请稍候…');
            if (String($b.text() || '').replace(/\s/g, '') !== '') {
                $b.html('<i class="fa fa-spinner fa-spin"></i> 处理中…');
            }
        }
        var finish = function () {
            if (!$b) { return; }
            var html = $b.data('gtsysBusyHtml');
            var title = $b.data('gtsysBusyTitle');
            $b.prop('disabled', false).removeClass('gtsys-busy').data('gtsysBusy', 0);
            if (html !== undefined) { $b.html(html); }
            if (title) { $b.attr('title', title); } else { $b.removeAttr('title'); }
        };
        var run = function () {
            try { fn(); } finally { finish(); }
        };
        // 双 rAF：第一帧把忙态画出来，第二帧再发同步请求（没有 rAF 的环境退回 30ms）
        if (window.requestAnimationFrame) {
            window.requestAnimationFrame(function () { window.requestAnimationFrame(run); });
        } else {
            setTimeout(run, 30);
        }
        return false;
    },

    /**
     * 按模板把行数据拼成剪贴板文本（纯函数，admin/layadmin 两段共用）
     *
     * @param {Array}   rows     勾选行（原始行对象）
     * @param {string}  tpl      模板，如 `{name}\t{code}`；空则回退「可见列 Tab 拼接」
     * @param {Array}   cols     [{field,title}]，用于回退模板与首行表头
     * @param {boolean} noHeader 为 true 时不输出表头行
     * @returns {string}
     */
    buildCopyText: function (rows, tpl, cols, noHeader) {
        var fields = [];
        var seen = {};
        var m;
        var re = /\{([A-Za-z_][A-Za-z0-9_]*)\}/g;
        while ((m = re.exec(tpl || '')) !== null) {
            if (!seen[m[1]]) {
                seen[m[1]] = 1;
                fields.push(m[1]);
            }
        }
        var useTpl = tpl;
        if (!useTpl) {
            fields = (cols || []).map(function (c) { return c.field; });
            useTpl = fields.map(function (f) { return '{' + f + '}'; }).join('\t');
        }
        var lines = [];
        if (!noHeader && fields.length) {
            var titleOf = {};
            (cols || []).forEach(function (c) { titleOf[c.field] = c.title || c.field; });
            lines.push(fields.map(function (f) { return titleOf[f] || f; }).join('\t'));
        }
        rows.forEach(function (row) {
            lines.push(useTpl.replace(re, function (all, name) {
                // 只认行数据自身属性，避免 prototype 链上的同名字段（如 constructor）被误取
                var v = Object.prototype.hasOwnProperty.call(row, name) ? row[name] : undefined;
                if (v === undefined) {
                    if (window.console && console.warn) {
                        console.warn('[gtsys] copy_template 占位符 {' + name + '} 在行数据里不存在，已原样保留');
                    }
                    return all;
                }
                return v === null ? '' : String(v);
            }));
        });
        return lines.join('\n');
    },

    /**
     * 取表格列的 field/title（供模板回退与表头用）
     *
     * 优先读表格上的 `data-columns`（生成期落串，含 title）；解析失败则回退「行数据的键」。
     */
    copyColumns: function (tableId) {
        var $t = tableId ? $('#' + tableId) : $('[data-gtsys-table]').first();
        var raw = $t.attr('data-columns');
        if (raw) {
            try {
                return JSON.parse(raw)
                    .filter(function (c) { return c && c.field && !c.checkbox && c.field !== 'selectItem'; })
                    .map(function (c) { return { field: c.field, title: c.title || c.field }; });
            } catch (e) { /* 落到下方回退 */ }
        }
        var rows = gtsys.getSelections(tableId);
        if (rows.length) {
            return Object.keys(rows[0]).map(function (k) { return { field: k, title: k }; });
        }
        return [];
    },

    /**
     * 写剪贴板（两段共用）：优先异步 API，失败回退 execCommand
     *
     * ⚠ `navigator.clipboard` 只在**安全上下文**（HTTPS / localhost）可用；内网 http 下它是
     * undefined ⇒ 必须回退 `execCommand('copy')`（屏幕外 textarea + select）。
     */
    writeClipboard: function (text, cb) {
        var done = function (ok) { if (typeof cb === 'function') { cb(ok); } };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(
                function () { done(true); },
                function () { done(gtsys.legacyCopy(text)); }
            );
            return;
        }
        done(gtsys.legacyCopy(text));
    },

    /** execCommand 兜底（返回是否成功） */
    legacyCopy: function (text) {
        var ta = document.createElement('textarea');
        ta.value = text;
        ta.setAttribute('readonly', 'readonly');
        ta.style.cssText = 'position:fixed;left:-9999px;top:0;opacity:0;';
        document.body.appendChild(ta);
        ta.select();
        if (ta.setSelectionRange) { ta.setSelectionRange(0, text.length); }
        var ok = false;
        try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
        document.body.removeChild(ta);
        return ok;
    },

    actionRedirect: function (opt) {
        var url = opt.url;
        if (opt.rowId) {
            url = url.replace(/\{pk\}/g, opt.rowId);
        }
        if (gtsys.hasUnfilledPlaceholder(url) || !url) {
            Feng.info((opt.title || '跳转') + '：当前行未解析到目标地址，已取消跳转');
            return false;
        }
        // 伪协议白名单（2026-10-11）：`{行字段}` 的值在渲染期由行数据填入，可能被业务数据污染
        // （如 `javascript:…` / `data:…`）——**外链本身是允许的**（type10 的既有能力，如跳转外部系统），
        // 这里只挡伪协议，不给"点一下就执行脚本"的面。与 `__ui.redirect`、服务端 `base\UrlGuard`
        // 同一份判定口径（三处同源，改动要同步）。
        url = gtsys.denyUnsafeUrl(url);
        if (!url) {
            Feng.info((opt.title || '跳转') + '：目标地址的协议不被允许，已取消跳转');
            return false;
        }
        // 跨应用/外部地址（域内绝对路径或外链）→ 新标签页打开
        if (/^https?:\/\//i.test(url) || url.indexOf('//') === 0 || url.charAt(0) === '/') {
            window.open(url, '_blank');
            return false;
        }
        // 顶部选项卡打开（标题取按钮名），非多标签框架环境回退普通整页跳转
        gtsys.openMenuTab(url, opt.title);
        return false;
    },

    /**
     * 在父窗口的顶部选项卡中打开页面（对应 contabs.js 中 menuItem() 的逻辑）：
     * - data-id 相同的选项卡已存在 → 激活它并切换对应内容区 iframe（不重复创建）；
     * - 不存在 → 在 .page-tabs-content 新增选项卡，并在 .J_mainContent 追加同名 iframe。
     * 打开/激活完成后调用父框架的 highLightMenuItem()（hplus.js），让左侧导航高亮跟随
     * 该选项卡对应的菜单项，实现"从页面内跳转打开"与"点击左侧菜单打开"一致的联动效果。
     * 仅当当前页面位于多标签框架的 iframe 内（父窗口存在 tab 结构）时生效，
     * 独立新窗口打开等无框架场景回退 window.location.href 整页跳转。
     */
    openMenuTab: function (url, title) {
        var dataUrl = Feng.ctxPath + '/' + url;
        var top = (window.parent && window.parent !== window) ? window.parent : window;
        var $top = top.$ || window.$;
        var $tabs = $top('.J_menuTabs .page-tabs-content');
        var $main = $top('.J_mainContent');
        // 非多标签框架环境（如"新窗口打开"独立页）：按普通页面跳转
        if (!$tabs.length || !$main.length) {
            window.location.href = dataUrl;
            return;
        }
        var label = title || '';
        // 已有同 URL 选项卡：激活并展示对应内容区，避免重复堆积选项卡
        var $exist = null;
        $tabs.find('.J_menuTab').each(function () {
            if ($top(this).data('id') === dataUrl) {
                $exist = $top(this);
                return false;
            }
        });
        if ($exist) {
            $exist.addClass('active').siblings('.J_menuTab').removeClass('active');
            $main.find('.J_iframe').each(function () {
                if ($top(this).data('id') === dataUrl) {
                    $top(this).show().siblings('.J_iframe').hide();
                    return false;
                }
            });
        } else {
            // 新增选项卡 + 内容区 iframe（结构对齐 contabs.js menuItem 生成的 DOM）
            $tabs.find('.J_menuTab').removeClass('active');
            $tabs.append('<li data-id="' + dataUrl + '" class="active J_menuTab">'
                + '<a class="top-menu">' + label + ' <i class="fa fa-times-circle"></i></a></li>');
            $main.find('iframe.J_iframe').hide();
            $main.append('<iframe class="J_iframe" name="iframe' + (+new Date()) + '" width="100%" height="100%" '
                + 'src="' + dataUrl + '" frameborder="0" data-id="' + dataUrl + '" seamless></iframe>');
        }
        // 联动左侧导航：按当前选项卡路径高亮对应侧栏菜单（路径归一化匹配在 hplus.js 内完成）
        if (top.highLightMenuItem) {
            top.highLightMenuItem(dataUrl);
        }
    },

    /** 字段操作：打开 iframe 弹窗（如字段配置、字段排序等，URL 由调用方定义） */
    actionFieldOp: function (opt) {
        layer.open({
            type: 2, title: opt.title || '字段操作',
            // maxmin：标题栏显示最小化/最大化/还原按钮（layer 2.1 原生支持完整闭环）
            maxmin: true,
            area: [opt.width, opt.height],
            content: Feng.ctxPath + '/' + opt.url,
            success: function (layero) { gtsys.addFrameTools(layero); }
        });
        return false;
    },

    /** 强制删除委托给 actionSoftDelete（走 delete_time 逻辑） */
    actionForceDelete: function (opt) { return gtsys.actionSoftDelete(opt); },
    /** 恢复委托给 actionSoftDelete（接口一致：更新 delete_time=null） */
    actionRestore: function (opt) { return gtsys.actionSoftDelete(opt); },

    /**
     * 导出：模板驱动（cd_export_template，菜单级，2026-09-16）
     * 交互语义 = "下载"（见 action-system-design §6 导出→跳转/文件下载），
     * 因此用隐藏 iframe + 表单 GET 提交而非 $ax AJAX——$ax 强制 dataType=json 无法承接文件流，
     * 且 iframe 目标可避免导出响应整页跳转离开当前列表页。
     * - 按钮 URL 由生成器附带 ?menu_id=X（buildToolbarActionVars，同 import）→ 先查启用模板：
     *   有模板 → 弹下拉选择面板（选模板或默认导出，含"管理模板"入口）；
     *   无模板 → 直接默认导出（行为与历史产物一致，零回归）。
     * - 有选中行 → 传 ids（row_check=4 允许"全部或选中"，带选中行时只导选中）
     * - 无选中行 → 仅带搜索/排序条件（导出当前查询下的全部数据）
     */
    actionExport: function (opt) {
        // 解析按钮 URL 附带的源菜单 id（生成器注入 `src_menu_id`，同 import）
        // 主键原生类型透传（2026-09-26）：src_menu_id 可为 ULID（CHAR(26)）——
        // 原 `(\d+)` + parseInt 只拿得到前导数字（'01M38Z…' → 1），模板列表会按错误菜单拉取
        var m = (opt.url || '').match(/[?&]src_menu_id=([0-9A-Za-z]+)/);
        var menuId = m ? m[1] : '';
        /**
         * @param {number} templateId  模板 id（0=默认列）
         * @param {string|undefined} templateName 动作级绑定的模板名（undefined=不传）
         * @param {boolean} selectedOnly 只导出勾选行（false=当前筛选全部）
         */
        var doExport = function (templateId, templateName, selectedOnly) {
            var url = Feng.ctxPath + '/' + opt.url;
            var params = gtsys.collectParams();
            // 附带排序信息（与表格当前展示一致）；表格未初始化时静默跳过，不阻断导出
            var $table = $('#' + opt.tableId);
            if ($table.length && $.fn.bootstrapTable && $table.data('bootstrap.table')) {
                try {
                    var sort = $table.bootstrapTable('getOptions');
                    if (sort && sort.sortName) {
                        params.sort = sort.sortName;
                        params.order = sort.sortOrder || 'asc';
                    }
                } catch (e) { /* 忽略排序读取失败，仅按搜索条件导出 */ }
            }
            if (templateId) { params.template_id = templateId; }
            // 按名导出（动作级模板绑定）：空串也是**有意义的值**（= 强制默认列，覆盖后端 config 默认），
            // 故用 `!== undefined` 判定而不是真值判定 —— 否则"强制默认"这一态传不出去。
            if (templateName !== undefined && templateName !== null) { params.template_name = templateName; }
            // 范围（F3，2026-11-13）：只有显式选择「选中行」才带 ids；
            // 此前勾了行就自动只导选中，用户无法在“当前筛选全部”和“选中”之间选择。
            if (selectedOnly) {
                var sel = gtsys.getSelections(opt.tableId);
                if (sel.length) {
                    var pkField = gtsys.getPkField(opt.tableId);
                    params.ids = sel.map(function (r) { return r[pkField]; }).join(',');
                }
            }
            gtsys.downloadByForm(url, params);
        };
        // 动作级模板绑定（`data-export-template`，2026-10-11）：**属性存在即接管**，不再弹面板 ——
        //   非空 ⇒ 固定该模板（传名字给后端按名解析，不存在/重名由后端 fail-closed）；
        //   空串 ⇒ 强制默认列。
        var bound = (opt && opt.$btn && opt.$btn.length) ? opt.$btn.attr('data-export-template') : undefined;
        if (bound !== undefined) { doExport(0, bound, false); return false; }
        // 无菜单参数 → 直接默认导出（存量按钮无 menu_id 时保持原行为）
        if (!menuId) { doExport(0, undefined, false); return false; }

        var openPanel = function (list) {
            var selCount = gtsys.getSelections(opt.tableId).length;
            var opts = ['<option value="0">默认导出（全部可导出列，CSV）</option>'];
            for (var i = 0; i < list.length; i++) {
                var t = list[i];
                opts.push('<option value="' + t.id + '">' + $('<span>').text(t.name).html()
                    + '（' + (t.format || 'csv').toUpperCase() + '）</option>');
            }
            // 有勾选时默认「选中行」（与旧行为一致）；无勾选则只能「全部」
            var selDisabled = selCount ? '' : ' disabled';
            var allChecked = selCount ? '' : ' checked';
            var selChecked = selCount ? ' checked' : '';
            var html = '<div style="padding:16px 20px" class="gtsys-export-panel">'
                + '<div class="form-group">'
                + '<label class="control-label" style="display:block;margin-bottom:6px">导出范围</label>'
                + '<label class="radio-inline"><input type="radio" name="expRange" value="all"' + allChecked + '> '
                + '全部（当前筛选）</label>'
                + '<label class="radio-inline"><input type="radio" name="expRange" value="sel"' + selChecked + selDisabled + '> '
                + '选中行（' + selCount + ' 条）</label>'
                + '</div>'
                + '<div class="form-group" style="margin-top:12px">'
                + '<label class="control-label" for="expTplPick" style="display:block;margin-bottom:6px">列与格式</label>'
                + '<select id="expTplPick" class="form-control">' + opts.join('') + '</select>'
                + '<p class="help-block" style="margin:6px 0 0">列由模板决定；需要自定义列/格式请进「管理模板」。</p>'
                + '</div>'
                + '<div class="text-right" style="margin-top:14px">'
                + '<button type="button" class="btn btn-default" id="expTplManage"><i class="fa fa-sliders"></i> 管理模板</button> '
                + '<button type="button" class="btn btn-default" id="expCancel">取消</button> '
                + '<button type="button" class="btn btn-primary" id="expTplOk"><i class="fa fa-download"></i> 导出</button>'
                + '</div></div>';
            layer.open({
                type: 1,
                title: opt.title || '导出',
                area: ['460px', 'auto'],
                content: html,
                success: function (layero, index) {
                    $('#expCancel').on('click', function () { layer.close(index); });
                    $('#expTplOk').on('click', function () {
                        // 先读值再关面板：layer.close 会移除面板 DOM，再取 .val() 将恒为默认值
                        var tid = parseInt($('#expTplPick').val() || '0', 10);
                        var range = $('input[name="expRange"]:checked').val() || 'all';
                        layer.close(index);
                        doExport(tid, undefined, range === 'sel');
                    });
                    $('#expTplManage').on('click', function () {
                        // 打开模板管理页（iframe 弹窗，按当前菜单过滤）
                        layer.open({
                            type: 2,
                            title: '导出模板管理',
                            maxmin: true,
                            area: ['900px', '90%'],
                            content: Feng.ctxPath + '/Export/manage?menu_id=' + menuId,
                            success: function (l) { gtsys.addFrameTools(l); }
                        });
                    });
                }
            });
        };
        // 查启用模板列表：模板 id/名称/格式；接口失败也开面板（只剩“默认列”可选），不再静默直下
        // ⚠ 参数名必须与接口一致：`Export::templates()` 读的是 **`src_menu_id`**
        $.getJSON(Feng.ctxPath + '/Export/templates?src_menu_id=' + menuId, function (res) {
            openPanel((res && res.status === '00') ? (res.data || []) : []);
        }).fail(function () { openPanel([]); });
        return false;
    },

    /**
     * 打印面板公共实现（type25 print / type28 lodop_print 共用）
     * - 按钮 URL 由生成器附带 ?menu_id=X（buildToolbarActionVars，同 export/import）→ 先查启用模板：
     *   **无模板 → 直接默认打印**（按导出列渲染表格，零配置可用）；
     *   **有模板 → 弹下拉选择面板**（默认打印 + 各模板，含"管理模板"入口）。
     * - 打印页以**新窗口**打开（GET 携带 ids / 搜索条件 / template_id）；页内行为由各自的运行时引擎承担
     *   （print → PrintService 浏览器 window.print；lodop_print → LodopService 客户端控件打印）。
     * - 有选中行 → 传 ids（row_check=4 允许"全部或选中"，带选中行时只打选中）。
     *
     * @param {object} opt   按钮选项（url / title / tableId）
     * @param {string} api   后端公共控制器名（Printout / Lodopout）
     * @param {string} title 面板标题（打印 / LODOP打印）
     */
    printWithTemplate: function (opt, api, title) {
        // 主键原生类型透传（2026-09-26）：src_menu_id 可为 ULID（CHAR(26)）——
        // 原 `(\d+)` + parseInt 只拿得到前导数字（'01M38Z…' → 1），模板列表会按错误菜单拉取
        var m = (opt.url || '').match(/[?&]src_menu_id=([0-9A-Za-z]+)/);
        var menuId = m ? m[1] : '';
        var doPrint = function (templateId, preview) {
            var url = Feng.ctxPath + '/' + opt.url;
            var params = gtsys.collectParams();
            if (templateId) { params.template_id = templateId; }
            // 预览模式（F4，2026-11-13）：服务端据此不自动唤起打印，先在页内看版式
            if (preview) { params.preview = '1'; }
            // 选中行：取表格主键字段拼接 ids
            var sel = gtsys.getSelections(opt.tableId);
            if (sel.length) {
                var pkField = gtsys.getPkField(opt.tableId);
                params.ids = sel.map(function (r) { return r[pkField]; }).join(',');
            }
            var qs = $.param(params);
            window.open(url + (url.indexOf('?') >= 0 ? '&' : '?') + qs, '_blank');
        };
        // 无菜单参数 → 直接默认打印（存量按钮无 menu_id 时仍可用）
        if (!menuId) { doPrint(0); return false; }
        // ⚠ 参数名必须与接口一致：`Printout/Lodopout::templates()` 读的是 **`src_menu_id`**
        //   （2026-11-13 实测：写成 menu_id 恒回“缺少菜单参数”→ 前端 fail 直下 → 打印模板选择与预览
        //   面板从未生效过，用户只能得到自动打印的默认版式）
        $.getJSON(Feng.ctxPath + '/' + api + '/templates?src_menu_id=' + menuId, function (res) {
            if (!res || res.status !== '00') { doPrint(0); return; }
            var list = (res.data || []).filter(function (t) {
                // 2026-11-24：templates 接口改为返回**全部**模板（含停用，管理页要能看到并重新启用），
                // 打印下拉只列启用的——停用模板不应出现在选单里。
                return parseInt(t.status, 10) === 1;
            });
            // 统一弹面板（F4，2026-11-13）：即使没有模板也停下，让用户选「预览」或「开始打印」；
            // 历史行为（无模板直接打印）只剩“按钮没带 menu_id”的存量路径。
            // 2026-11-24：动作级绑定（config.print_template / lodop_template）按模板名解析，
            // 弹窗默认选中「本按钮绑定的模板」，避免用户点「绑定模板」还得再选一次。
            var boundTitle = String(title || '');
            var selectedId = '0';
            for (var k = 0; k < list.length && selectedId === '0'; k++) {
                var boundNames = list[k].bound || [];
                for (var b = 0; b < boundNames.length; b++) {
                    if (String(boundNames[b]) === boundTitle) {
                        selectedId = String(list[k].id);
                        break;
                    }
                }
            }
            var opts = ['<option value="0"' + (selectedId === '0' ? ' selected' : '') + '>默认打印（不套模板）</option>'];
            for (var i = 0; i < list.length; i++) {
                var t = list[i];
                opts.push('<option value="' + t.id + '"' + (String(t.id) === selectedId ? ' selected' : '') + '>'
                    + $('<span>').text(t.name).html()
                    + (t.paper ? '（' + $('<span>').text(t.paper).html() + '）' : '') + '</option>');
            }
            // 预览只给浏览器打印（type25）；LODOP 的预览由控件自身负责，不混用这条参数
            var previewBtn = api === 'Printout'
                ? '<button type="button" class="btn btn-default" id="prtTplPreview"><i class="fa fa-eye"></i> 预览</button> '
                : '';
            // 提示文案按通道分开：LODOP 没有"页内预览"按钮，写"预览只展示版式"会误导
            var hintText = api === 'Printout'
                ? '预览只展示版式、不唤起打印；确认无误后再点「开始打印」。'
                : '选择模板后点「开始打印」；打印页里还可再切模板（终端需安装 C-Lodop 控件）。';
            var html = '<div style="padding:16px 20px">'
                + '<label class="control-label">选择打印模板：</label>'
                + '<select id="prtTplPick" class="form-control" style="margin:8px 0 4px">' + opts.join('') + '</select>'
                + '<p class="help-block" style="margin:6px 0 0">' + hintText + '</p>'
                + '<div class="text-right" style="margin-top:12px">'
                + '<button type="button" class="btn btn-link" id="prtTplManage">管理模板</button> '
                + previewBtn
                + '<button type="button" class="btn btn-primary" id="prtTplOk">开始打印</button>'
                + '</div></div>';
            layer.open({
                type: 1,
                title: title,
                area: ['440px', 'auto'],
                content: html,
                success: function (layero, index) {
                    $('#prtTplOk').on('click', function () {
                        // 先读选中值再关面板：layer.close 会移除面板 DOM，此时再取 .val() 将恒为 0
                        // 模板 id 是 ULID（26 位字符串）：`parseInt` 会把它截成前导数字
                        // （`01M7…` → `1`），后端按 id=1 查不到 → 「打印模板不存在」
                        // （2026-11-18 第 6 轮终评 P0-1，影响所有应用的打印模板）。
                        // 整串透传；`'0'` 仍表示"默认打印（不套模板）"。
                        var tid = String($('#prtTplPick').val() || '0');
                        layer.close(index);
                        doPrint(tid, false);
                    });
                    $('#prtTplPreview').on('click', function () {
                        // 模板 id 是 ULID（26 位字符串）：`parseInt` 会把它截成前导数字
                        // （`01M7…` → `1`），后端按 id=1 查不到 → 「打印模板不存在」
                        // （2026-11-18 第 6 轮终评 P0-1，影响所有应用的打印模板）。
                        // 整串透传；`'0'` 仍表示"默认打印（不套模板）"。
                        var tid = String($('#prtTplPick').val() || '0');
                        layer.close(index);
                        doPrint(tid, true);
                    });
                    $('#prtTplManage').on('click', function () {
                        // 打开模板管理页（iframe 弹窗，按当前菜单过滤）
                        // 2026-11-22：管理页改为「左编辑 + 右实时预览」双栏，弹窗加宽到 1220px
                        layer.open({
                            type: 2,
                            title: title + '模板管理',
                            maxmin: true,
                            area: ['1220px', '92%'],
                            content: Feng.ctxPath + '/' + api + '/manage?src_menu_id=' + menuId,
                            success: function (l) { gtsys.addFrameTools(l); }
                        });
                    });
                }
            });
        }).fail(function () { doPrint(0); });
        return false;
    },

    /**
     * 打印（type25 print）：浏览器侧打印（服务端产可打印 HTML，新窗口自动唤起打印预览）
     * 走 cd_print_template 菜单级模板；打印机/份数/纸张在浏览器打印对话框里选（跨平台零安装）。
     */
    actionPrint: function (opt) {
        return gtsys.printWithTemplate(opt, 'Printout', opt.title || '打印');
    },

    /**
     * LODOP 打印（type28 lodop_print）：客户端控件打印（打印终端需装 C-Lodop）
     * 走 cd_lodop_template 菜单级模板（**独立于 type25 的模板实体**）；打印页按模板的 print_mode
     * 执行预览 / 直接打印 / 打印维护，并支持指定打印机、份数、纸张与方向。
     */
    actionLodopPrint: function (opt) {
        return gtsys.printWithTemplate(opt, 'Lodopout', opt.title || 'LODOP打印');
    },

    /**
     * 通过隐藏 iframe + 表单提交触发浏览器下载/文件流响应
     * 表单 method 默认 get，提交后自动清理 iframe 与表单，不污染当前页面导航。
     */
    downloadByForm: function (url, params, method) {
        var frameId = 'gtsysDownloadFrame';
        var $frame = $('#' + frameId);
        if (!$frame.length) {
            $frame = $('<iframe>').attr({
                id: frameId,
                name: frameId,
                style: 'display:none'
            }).appendTo('body');
        }
        method = method || 'get';
        // GET 表单提交时浏览器会**丢弃 action URL 上的 query string**（W3C 行为，只编码表单控件），
        // 而导出/打印按钮 URL 带 ?menu_id=X → 会静默丢参（服务端收到 menu_id=0 报"菜单不存在"）。
        // 处理：把 action 已有 query 并入表单字段后 action 只留 path；同名参数以显式 params 优先。
        if (method.toLowerCase() === 'get') {
            var qPos = url.indexOf('?');
            if (qPos >= 0) {
                var qs = url.substring(qPos + 1);
                url = url.substring(0, qPos);
                params = params || {};
                $.each(qs.split('&'), function () {
                    var pair = this;
                    if (!pair) return;
                    var sep = pair.indexOf('=');
                    if (sep < 0) return;
                    var k = decodeURIComponent(pair.substring(0, sep));
                    var v = decodeURIComponent(pair.substring(sep + 1));
                    if (!params.hasOwnProperty(k)) { params[k] = v; }
                });
            }
        }
        var $form = $('<form>').attr({
            method: method,
            action: url,
            target: frameId,
            style: 'display:none'
        }).appendTo('body');
        $.each(params || {}, function (k, v) {
            if (v === '' || v === undefined || v === null) return;
            $form.append($('<input>').attr({ type: 'hidden', name: k, value: v }));
        });
        $form.submit();
        // 提交完成后清理表单与 iframe 内容，避免累积（iframe 本体保留复用）
        setTimeout(function () {
            $form.remove();
            $frame.contents().find('body').empty();
        }, 1000);
    },

    /**
     * 导入：打开导入弹窗（iframe 加载导入页面）
     * 后端约定：import() 非 POST 时 return view() 展示上传表单，POST 时处理文件。
     * 弹窗宽高优先取按钮 data-dialog-width/height，与 sysaction type7 默认 600x400 兜底。
     */
    actionImport: function (opt) {
        layer.open({
            type: 2,
            title: opt.title || '导入',
            // maxmin：标题栏显示最小化/最大化/还原按钮（layer 2.1 原生支持完整闭环）
            maxmin: true,
            area: [opt.width || '600px', opt.height || '400px'],
            content: Feng.ctxPath + '/' + opt.url,
            success: function (layero) { gtsys.addFrameTools(layero); }
        });
        return false;
    },

    /**
     * 批量修改：需要选中多行（row_check=2），打开批量修改弹窗
     * 选中记录的 ids 通过 URL 查询串传给批量修改页面，供其提交时回带；
     * 无选中时给出提示，避免打开空表单误导用户。
     */
    actionBatchUpdate: function (opt) {
        var ids = opt.rowId ? [opt.rowId] : [];
        if (!ids.length) {
            var sel = gtsys.getSelections(opt.tableId);
            if (!sel.length) { Feng.info(gtsys.t('ui_select_record_to_batch', '请先选中要批量修改的记录')); return false; }
            var pkField = gtsys.getPkField(opt.tableId);
            ids = sel.map(function (r) { return r[pkField]; });
        }
        // 批量上限拦截（cd_action.batch_limit，2026-09-09）
        if (!gtsys.checkBatchLimit(opt, ids)) return false;
        var sep = (opt.url || '').indexOf('?') >= 0 ? '&' : '?';
        layer.open({
            type: 2,
            title: opt.title || '批量修改',
            // maxmin：标题栏显示最小化/最大化/还原按钮（layer 2.1 原生支持完整闭环）
            maxmin: true,
            area: [opt.width || '900px', opt.height || '100%'],
            content: Feng.ctxPath + '/' + opt.url + sep + 'ids=' + encodeURIComponent(ids.join(',')),
            success: function (layero) {
                gtsys.addFrameTools(layero);
                // 批量表单"留空=不改"兜底（2026-11-18 真机评审 P0）：
                // 批量页是普通表单的克隆，数值/文本字段带**生成期默认值**（如单价 0.00）。
                // 用户只想改状态、没碰单价，提交时 0 也会一起发出去 —— 后端只剔空串，
                // 剔不掉 0，于是"批量改状态"把服务单价静默清零（评审现场把 1200/380 改成了 0）。
                // 这里在弹窗加载后清空文本/数值初值：用户填了才提交，没填就是空 → 后端不写。
                try {
                    var $doc = $(layero).find('iframe').contents();
                    $doc.find('input[data-field]').each(function () {
                        var $i = $(this);
                        // 只动纯文本/数字；日期（laydate）、下拉、开关、单/多选的初值有语义，保留
                        if ($i.is('select,textarea') || $i.attr('type') === 'checkbox' || $i.attr('type') === 'radio') {
                            return;
                        }
                        if ($i.attr('data-date-picker') !== undefined || $i.hasClass('laydate-icon')) {
                            return;
                        }
                        $i.val('');
                    });
                } catch (e) {
                    // 跨域或 iframe 未就绪：静默跳过（不影响弹窗本身）
                }
            }
        });
        return false;
    },

    /**
     * 弹窗操作（type=9 open / 自定义方法）：打开指定 URL 的 iframe 弹窗
     * 与 actionView 行为一致：优先行内 rowId，其次取表格选中行（单选）拼 ?param=；
     * param 为按钮 data-param 指定的参数名（缺省 id），便于打开跨控制器列表页时
     * 把当前行主键传给目标页的过滤参数（如 menu_id）；
     * 页面内由控制器 custom() 之类方法提供 GET 视图与 POST 处理（见 gen methods/open.php 模板）。
     *
     * 2026-09-19 增强：`data-check=2`（cd_action.row_check=2 的多选工具栏按钮，如菜单管理
     * 「生成插件包」）改为把**全部勾选行**以 `ids=1,2,3` 传给弹窗页 —— 原先只取 sel[0]，
     * 多选语义的按钮永远只拿到第一行。单选（check=1）与不选行（check=0）行为逐字不变。
     */
    actionCustom: function (opt) {
        var pk = opt.rowId;
        var suffix = '';
        if (String(opt.check) === '2') {
            // 多选：取全部勾选行主键（行内调用时只有 rowId 一条）
            var ids = pk ? [pk] : [];
            if (!ids.length) {
                var selMulti = gtsys.getSelections(opt.tableId);
                if (!selMulti.length) { Feng.info(gtsys.t('ui_select_record_to_batch', '请先选中要批量修改的记录')); return false; }
                var pkFieldMulti = gtsys.getPkField(opt.tableId);
                ids = selMulti.map(function (r) { return r[pkFieldMulti]; });
            }
            if (!gtsys.checkBatchLimit(opt, ids)) return false;
            suffix = '?ids=' + encodeURIComponent(ids.join(','));
        } else if (pk) {
            suffix = '?' + (opt.param || 'id') + '=' + pk;
        } else {
            var sel = gtsys.getSelections(opt.tableId);
            if (sel.length) {
                var pkField = gtsys.getPkField(opt.tableId);
                suffix = '?' + (opt.param || 'id') + '=' + sel[0][pkField];
            }
        }
        var sep = (opt.url || '').indexOf('?') >= 0 ? '&' : '?';
        layer.open({
            type: 2,
            title: opt.title || '操作',
            // maxmin：标题栏显示最小化/最大化/还原按钮（layer 2.1 原生支持完整闭环）
            maxmin: true,
            area: [opt.width || '600px', opt.height || '80%'],
            content: Feng.ctxPath + '/' + opt.url + (suffix ? sep + suffix.substring(1) : ''),
            success: function (layero) { gtsys.addFrameTools(layero); }
        });
        return false;
    },

    /**
     * 调用服务（type=16 call_service）：确认后把选中行 id POST 到后端服务方法
     * 后端约定：callService() 接收 post.id 调用 Service 指定静态方法（见 gen methods/call_service.php）。
     */
    actionCallService: function (opt) {
        var pk = opt.rowId;
        // 多选归一（2026-10-05 补）：此前无论勾几行都只取 `sel[0]` 并以单值 `id` 提交，
        // 于是**声明了 row_check=2 的 type16 动作实际只作用于第一条**（如「HTTP端点 · 批量巡检」：
        // 勾 3 行只探 1 个端点）。此处与 actionCustom 的既有口径对齐 —— 取全部勾选行、
        // 过批量上限、以 `ids=a,b,c` 提交；`check!=='2'` 的行为逐字不变（零 churn）。
        var ids = '';
        if (String(opt.check) === '2' && !pk) {
            var selBatch = gtsys.getSelections(opt.tableId);
            if (!selBatch.length) { Feng.info(gtsys.t('ui_select_record_to_batch', '请先选中要批量修改的记录')); return false; }
            var pkFieldBatch = gtsys.getPkField(opt.tableId);
            var pkList = selBatch.map(function (r) { return r[pkFieldBatch]; });
            if (!gtsys.checkBatchLimit(opt, pkList)) return false;
            ids = pkList.join(',');
            pk  = pkList[0];   // 兼容仍在读 post.id 的服务端实现（其语义 = 第一条）
        }
        if (!pk) {
            // data-check=0 时跳过选中行，优先取宿主上下文操作对象：
            // 如字段/动作管理列表（data-url 声明 menu_id）里的「生成代码」——始终对当前菜单
            // 生效，不应受勾选行影响。2026-09-08 起改从列表 data-url 声明读取（listContextQuery，
            // 与 actionAdd/actionServiceForm 同源），取代 location.search 硬编码 menu_id 特判；
            // 若将来有按 table_id/app_id 定位操作对象的 type16 动作，同样在 ctx 中按声明键取值。
            if (opt.check) {
                var sel = gtsys.getSelections(opt.tableId);
                if (sel.length) {
                    pk = sel[0][gtsys.getPkField(opt.tableId)];
                }
            } else {
                var ctx = gtsys.listContextQuery(opt.tableId);
                if (ctx.menu_id !== undefined) { pk = ctx.menu_id; }
            }
        }
        if (pk === undefined || pk === null || pk === '') {
            // 2026-09-08：data-check=0 的一键动作（如表格管理「同步数据库」全库同步）无需选中行，
            // URL 亦无 menu_id 时放行直接调用（服务端忽略空 id）；需选中行的按钮（check=1）仍拦截
            if (opt.check) { Feng.info(gtsys.t('ui_select_one_record', '请先选中一条记录')); return false; }
        }
        // 确认文案对象化 + 提交忙态（2026-11-12，I2/G6、G7）
        opt.count = ids ? String(ids).split(',').length : 1;
        Feng.confirm(gtsys.confirmText(opt), function () {
          gtsys.submitBusy(opt.$btn, function () {
            var ajax = new $ax(Feng.ctxPath + '/' + opt.url, function (data) {
                if (data.status === '00') {
                    // 统一响应处理（2026-10-11）：提示 → 指令跳转/下载 → 刷新本表 → 成功回调。
                    // 未配 output_schema.data_key / success_callback 的动作，其行为与改造前逐字等价
                    // （Feng.success(msg) + gtsys.refreshTable(tableId)）。
                    gtsys.handleServiceResult(data, {
                        key: opt.responseKey || 'data',
                        tableId: opt.tableId,
                        inDialog: false,   // 列表页按钮：不做关窗动作
                        opt: opt,
                        $btn: opt.$btn
                    });
                } else {
                    Feng.error(data.msg);
                }
            });
            ajax.set('id', pk);
            if (ids) { ajax.set('ids', ids); }   // 多选：服务端优先读 ids（单值 id 仍发，兼容旧实现）
            ajax.start();
          });
        });
        return false;
    },

    /**
     * 服务参数弹窗（type=19 service_form）：直接打开参数表单弹窗，无需选择行数据
     * 表单由 ViewGenerator 生成（字段 = 动作 cd_action.fields 勾选），GET 渲染 / POST 收集
     * 整包参数数组调用本菜单 Service 方法（config.service_method ?? action_name），
     * 成功返回 status=00 后关闭弹窗并刷新父列表（表单骨架 initSubmit 已处理）。
     */
    actionServiceForm: function (opt) {
        // 宿主归属上下文透传（2026-09-08 声明驱动，与 actionAdd 同构）：按宿主过滤页面
        // （列表 data-url 带 url_filter_fields 声明参数）打开参数表单时，把上下文参数原样
        // 带给表单 —— GET 的 fieldDefaults 会以 get.src_menu_id / get.table_id 等预选归属字段。
        // 取代旧版硬编码仅透传 menu_id 的特判；拼接复用 core 的 appendContextQuery。
        var url = gtsys.appendContextQuery(Feng.ctxPath + '/' + opt.url, opt.tableId);
        /**
         * 行内形态带主键（2026-10-20 修）：`service_form` 原本只当"工具栏参数表单"用（注释原话
         * "无需选择行数据"），**从不带行主键**。但把 type19 配成**行内按钮**时（如外部接口列表的
         * 「调试接口」= `testCall`，视图按 `?id=` 带出该接口的信息卡/入参/上次试调），
         * 生成器已输出 `data-param="id"` 与 `data-row-id`，分发器也把两者传进来了，
         * 本处理器却把它们丢了 ⇒ iframe 恒为 `…/testCall?src_menu_id=…`，
         * 弹窗只显示"未指定接口：请从列表的行内「调试接口」按钮打开" —— 而用户点的**正是**那个按钮。
         * 现补：有 rowId 时按 param（缺省 id）拼进 query；工具栏形态（无 rowId）行为不变。
         */
        if (opt.rowId) {
            url += (url.indexOf('?') >= 0 ? '&' : '?')
                + encodeURIComponent(opt.param || 'id') + '=' + encodeURIComponent(opt.rowId);
        }
        // 成功回调 + 响应载荷键透传（cd_action.success_callback / output_schema.data_key，2026-10-11）：
        // 弹窗内容页的提交按钮由表单骨架统一渲染，带不了动作级属性，故经 URL 参数交给 iframe 内的
        // 提交处理器（gtsys-form.js::initSubmit 读 gtsys.dialogCallback() / gtsys.dialogResponseKey()）。
        // 回调名与键名都来自元数据，前端解析不到即跳过 —— URL 上多一个参数不构成执行面。
        //
        // ⚠ 参数名**不得**写成 `gt_cb` / `gt_rk`：layer 用 HTML 字符串构造 iframe，而 `&gt` 是 HTML
        //   实体（`>`）—— `&gt_cb=` 会被解析成 `>_cb=`，参数名当场损坏（实测 2026-10-11：弹窗 URL
        //   变成 `…%3E_cb=…`，iframe 内读不到回调名）。`&gtcb=` 因"实体后紧跟字母数字则不解析"的
        //   浏览器兼容规则才是安全的，故定名 gtcb / gtrk。
        if (opt.successCallback) {
            url += (url.indexOf('?') >= 0 ? '&' : '?') + 'gtcb=' + encodeURIComponent(opt.successCallback);
        }
        if (opt.responseKey) {
            url += (url.indexOf('?') >= 0 ? '&' : '?') + 'gtrk=' + encodeURIComponent(opt.responseKey);
        }
        layer.open({
            type: 2, title: opt.title || '操作',
            // maxmin：标题栏显示最小化/最大化/还原按钮（layer 2.1 原生支持完整闭环）
            maxmin: true,
            area: [opt.width, opt.height],
            content: url,
            success: function (layero) { gtsys.addFrameTools(layero); }
        });
        return false;
    },

    /**
     * 读取由打开方经 URL 透传的成功回调名（`gtcb`）
     *
     * 场景：弹窗内容页（iframe）里的提交按钮由表单骨架统一渲染，拿不到"是哪个动作打开的"，
     * 故打开弹窗的处理器（`actionServiceForm` / `call_http_form` 复用同一 handler）把
     * `cd_action.success_callback` 拼进 URL 带进来。无该参数（绝大多数弹窗）返回空串。
     *
     * ⚠ 参数名是 `gtcb` 而非 `gt_cb`（原因见 actionServiceForm 内注释：`&gt` 是 HTML 实体，
     *   带下划线的名字会被 layer 的 HTML 字符串解析吃掉）。手写正则解析而非 URLSearchParams：
     *   与项目其余 URL 解析代码保持同一依赖面。
     */
    dialogCallback: function () {
        var m = /[?&]gtcb=([^&#]*)/.exec(window.location.search || '');
        return m ? decodeURIComponent(m[1]) : '';
    },

    /**
     * 读取由打开方经 URL 透传的**响应载荷键**（`gtrk` = cd_action.output_schema.data_key）
     *
     * 与 dialogCallback 同通道、同因：type19 弹窗内容页拿不到"是哪个动作打开的"，故控制器把
     * 服务返回值写进哪个键、前端就在这里读哪个键（两侧都来自同一份 output_schema，不会漂移）。
     * 无该参数（未配 data_key / 非弹窗打开）返回空串，调用方回落约定键 `data`。
     */
    dialogResponseKey: function () {
        var m = /[?&]gtrk=([^&#]*)/.exec(window.location.search || '');
        return m ? decodeURIComponent(m[1]) : '';
    },

    /**
     * 关闭当前 iframe 弹窗（在子页面中调用父页面的 layer 对象）
     *
     * G8（2026-11-12）：表单有未保存修改时先确认；`force=true` 跳过确认（X 按钮确认后回调、
     * 页签切换等内部路径用）。
     */
    closeDialog: function (force) {
        if (!force && typeof gtsys.hasDirtyForm === 'function' && gtsys.hasDirtyForm()) {
            Feng.confirm('表单有未保存的修改，确定离开吗？', function () {
                gtsys.closeDialog(true);
            });
            return false;
        }
        // 2026-11-17：弹窗套弹窗时 parent 可能取不到 layer，兜底当前窗口，避免关闭时抛错
        var topWin = (window.parent && window.parent.layer) ? window.parent : window;
        if (topWin.layer && typeof topWin.layer.getFrameIndex === 'function') {
            try {
                topWin.layer.close(topWin.layer.getFrameIndex(window.name));
                return;
            } catch (err) { /* 落到下面的兜底 */ }
        }
        if (topWin.layer && typeof topWin.layer.closeAll === 'function') {
            topWin.layer.closeAll();
        }
    },

    /**
     * 为 iframe 弹窗标题栏注入「刷新 / 新窗口打开」两个工具按钮
     * layer 2.1 弹窗内容页（extends _container）的右上角浮动工具在弹窗内已被隐藏，
     * 故在弹窗标题栏（.layui-layer-setwin，位于关闭按钮左侧）补齐等效操作：
     *   - 刷新：重新加载弹窗 iframe 内容（优先 contentWindow.reload，兜底重置 src）
     *   - 新窗口打开：以新标签页打开弹窗 iframe 当前地址
     * @param layero layer.open success 回调收到的弹层根元素（jQuery 对象或原生元素）
     */
    addFrameTools: function (layero) {
        var $layero = layero && layero.jquery ? layero : $(layero);
        if (!$layero || !$layero.length) return;
        var $setwin = $layero.find('.layui-layer-setwin');
        var $iframe = $layero.find('iframe');
        if (!$setwin.length || !$iframe.length) return;
        // 幂等：已注入过工具按钮则跳过（refresh 弹窗重复 success 时防重）
        if ($setwin.find('.gtsys-layer-tool').length) return;

        var src = $iframe.attr('src') || '';
        // 内联样式：继承 setwin a 的布局（16px 高、右侧间隔），用 fa 图标替代背景雪碧图
        var baseStyle = 'position:relative;display:inline-block;width:auto;height:16px;'
            + 'margin-left:10px;text-align:center;line-height:16px;font-size:13px;'
            + 'color:#2E2D3C;cursor:pointer;overflow:visible;';

        var $refresh = $('<a class="gtsys-layer-tool" href="javascript:;" title="刷新" style="' + baseStyle + '">'
            + '<i class="fa fa-refresh"></i></a>');
        var $open = $('<a class="gtsys-layer-tool" href="javascript:;" title="新窗口打开" style="' + baseStyle + '">'
            + '<i class="fa fa-external-link"></i></a>');

        // 刷新：同域弹窗优先用 contentWindow 重载（保留表单状态逻辑），失败兜底重置 src
        $refresh.on('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            var iframe = $iframe[0];
            if (!iframe) return;
            try {
                if (iframe.contentWindow && iframe.contentWindow.location) {
                    iframe.contentWindow.location.reload();
                } else {
                    iframe.src = iframe.src;
                }
            } catch (err) {
                iframe.src = iframe.src;
            }
        });

        // 新窗口打开：新标签页打开弹窗 iframe 当前地址
        $open.on('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            if (src) {
                window.open(src, '_blank');
            }
        });

        // 插到关闭按钮左侧（视觉顺序：最小化/最大化/新窗口打开/刷新/关闭）
        var $close = $setwin.find('.layui-layer-close1, .layui-layer-close2').last();
        if ($close.length) {
            $close.before($open);
            $close.before($refresh);
        } else {
            $setwin.append($refresh).append($open);
        }

        // G8（2026-11-12）：X 关闭前确认 —— 捕获阶段拦截 layer 自己的关闭 handler，
        // 表单 dirty 时先确认；确认后走 iframe 内的 closeDialog(true) 真正关闭。
        var closeEl = $close.length ? $close[0] : null;
        if (closeEl && !closeEl.__gtsysDirtyBound) {
            closeEl.__gtsysDirtyBound = true;
            closeEl.addEventListener('click', function (e) {
                var win = $iframe[0] && $iframe[0].contentWindow;
                if (!win || !win.gtsys || typeof win.gtsys.hasDirtyForm !== 'function') return;
                if (!win.gtsys.hasDirtyForm()) return;
                e.preventDefault();
                e.stopImmediatePropagation();
                Feng.confirm('表单有未保存的修改，确定离开吗？', function () {
                    try { win.gtsys.closeDialog(true); } catch (err) { /* 页面已卸载 */ }
                });
            }, true);
        }
    },

    /**
     * 弹窗选择录入（type 16/17 选择录入字段，popup 模板按钮调用）
     * 打开"选择页" iframe 弹窗让用户挑选记录，选中后经 popupSelected 回填。
     * 选择页地址读取约定（优先级）：
     *   1. 输入框容器 .input-group 上的 data-popup-url（模板/二开输出）
     *   2. 输入框自身 data-popup-url
     * 若均未配置则给出提示，避免无源静默失效。
     */
    openPopup: function (field) {
        var $input = $('#' + field);
        if (!$input.length) { Feng.info('字段不存在：' + field); return false; }
        var $group = $input.closest('.input-group');
        var url = ($group.length ? $group.data('popup-url') : null)
            || $input.data('popup-url');
        if (!url) { Feng.info('该字段未配置弹窗选择源（data-popup-url）'); return false; }
        // 选择页 URL 可能已带查询串，field 参数需用正确分隔符追加
        var sep = url.indexOf('?') >= 0 ? '&' : '?';
        // 弹窗标题读取优先级：容器 data-title（popup.php 模板输出于 input-group）→ 输入框自身
        var title = ($group.length ? $group.data('title') : null) || $input.data('title') || '';
        // —— 已选值预查（picker_value，2026-09-22）——
        // 父表单该字段已有值时，把已选主键一并带给选择页：选择页据此**先查出该记录**再让用户确认/改选
        // （后端按主键精确过滤，且只在首次请求生效；用户搜索/重置后自动回到全量列表，不锁死）。
        // 只认 `name={field}_id` 隐藏域：type17（存键）的键落在此域；type16（存值）的可见框内容
        // 不一定是主键（可能是 URL/名称文本），拿去按主键过滤会查出空列表 —— 故 type16 不传，
        // 与改造前行为完全一致（零回归）。
        var pickerValue = '';
        var $keyInput = $('input[name="' + field + '_id"]');
        if ($keyInput.length) {
            pickerValue = $.trim($keyInput.val() || '');
        }
        var pickerExtra = pickerValue !== '' ? '&picker_value=' + encodeURIComponent(pickerValue) : '';
        // 联动回填（2026-11-17）：表单级选择器此前不传 sync，导致"选车辆不回填车主/车牌/里程"。
        // 配置来源与子网格同源：容器 data-popup-sync="目标:源;..."（由 popup.php 从 config.sync 输出）。
        var syncSpec = ($group.length ? $group.data('popup-sync') : null) || $input.data('popup-sync') || '';
        // 双 sync 参数修复（2026-11-17）：子网格 popup 单元格（gtsys-subgrid.js）已把**带行内 uid 前缀**
        // 的 sync 拼进 data-popup-url（?sync=sgpopXX_item_name:name;...）。若此处再从 data 属性拼一次原始
        // sync（item_name:name;...），URL 会出现两个 sync —— parseSearch 取第一个虽恰好正确，但参数冗余且
        // 脆弱。凡 URL 已带 sync= 一律不再拼（表单级选择器 url 通常不带，行为不变）。
        var urlHasSync = /[?&]sync=/.test(url);
        var syncExtra = (!urlHasSync && syncSpec !== '') ? '&sync=' + encodeURIComponent(syncSpec) : '';
        // 回填文本列（2026-11-17）：config.text → ?text_field=，避免"车辆框显示主键 95"
        var textField = ($group.length ? $group.data('popup-text') : null) || $input.data('popup-text') || '';
        var urlHasText = /[?&]text_field=/.test(url);
        var textExtra = (!urlHasText && textField !== '') ? '&text_field=' + encodeURIComponent(textField) : '';
        // 站点隔离（2026-12-03）：把当前站点作用域带给选择页，选择页据此只列本站（或本人可见站点）的图/文件。
        // **始终传参**（含空值）：后端据此区分"显式选了全部站点"与"没传"，并把值记进 session 供翻页 AJAX 沿用。
        var gtSiteScope = (window.gtsysSiteScope && typeof window.gtsysSiteScope.current === 'function')
            ? (window.gtsysSiteScope.current() || '') : '';
        var urlHasSite = /[?&]site_id=/.test(url);
        var siteExtra = urlHasSite ? '' : '&site_id=' + encodeURIComponent(gtSiteScope);
        layer.open({
            type: 2,
            // 弹窗标题：调用方 data-title 已经带「选择」二字时不再重复拼前缀
            // （2026-12-02：媒体库字段的 data-title 是「从图库选择」，原写法拼出「选择从图库选择」）
            title: (title !== '' && title.indexOf('选择') !== -1) ? title : ('选择' + title),
            // maxmin：标题栏显示最小化/最大化/还原按钮（layer 2.1 原生支持完整闭环）
            maxmin: true,
            area: ['900px', '80%'],
            content: Feng.ctxPath + '/' + url + sep + 'field=' + encodeURIComponent(field) + pickerExtra + syncExtra + textExtra + siteExtra,
            success: function (layero) { gtsys.addFrameTools(layero); }
        });
        return false;
    },

    /**
     * 选择页回填回调：选择页在 iframe 内选中记录后调用
     *   parent.gtsys.popupSelected(field, value, text)
     * 将选中值写入输入框（value 写隐藏键值对按字段约定）：
     *   - 输入框 readonly 展示 text
     *   - 同名 hidden（若存在，如 field_id）写入 value，供表单提交真正落库
     * 选择页调用方也可直接父窗口写 input，此方法只是统一收口协议。
     *
     * 注意：本函数只负责「回填」，不关闭任何弹窗。关闭选择弹窗必须由选择页自身在
     * 其 iframe 上下文调用 gtsys.closeDialog()（该函数靠 window.name 定位"自己所在
     * 的弹窗"）；若在此处（父窗口上下文）调用 closeDialog，会按父窗口的 window.name
     * 误关承载表单的父弹窗——实测 2026-09-10：表单弹窗内选择录入保存后整个添加/编辑
     * 弹窗被关闭、回填值随之丢失，已移除此处的关窗调用。
     */
    popupSelected: function (field, value, text) {
        var $input = $('#' + field);
        if ($input.length) {
            $input.val(text !== undefined && text !== null ? text : value);
            $input.trigger('change');
        } else {
            // 无 id 的「单选/多选组」（2026-09-22 补）：如动作表单的「数据源类型」radio 组，
            // 其 name=data_source_type 且各 input 无 id，旧实现只认 #field → 弹窗联动回填静默失效。
            // 语义：radio 组按 value 精确命中；checkbox 组 value 支持逗号串（命中勾选、未命中取消）。
            // 视觉同步：layui 的 radio/checkbox 是美化容器（原生 input 被隐藏），改 checked 后
            // 必须 form.render() 才同步选中态，否则"值已写、界面没变"。
            var $group = $('input[name="' + field + '"]');
            if ($group.length) {
                var raw = (value === undefined || value === null) ? '' : String(value);
                var picked = ',' + raw + ',';
                var changed = false;
                $group.each(function () {
                    var on = this.type === 'checkbox'
                        ? picked.indexOf(',' + this.value + ',') >= 0
                        : this.value === raw;
                    if (this.checked !== on) {
                        this.checked = on;
                        changed = true;
                        $(this).trigger('change');
                    }
                });
                if (changed && window.layui && layui.form) {
                    try { layui.form.render(); } catch (e) { /* 非 layui 页面：忽略 */ }
                }
            }
        }
        // 若存在同名 _id 隐藏域（存键）一并写入
        var $hidden = $('input[name="' + field + '_id"]');
        if ($hidden.length) $hidden.val(value);
        return false;
    },

    /**
     * 通用"弹窗选择 → 回填父页任意输入框"触发（B2，2026-09-09）
     *
     * 与 openPopup（依赖输入框/容器上的 data-popup-url）同属一套选择页/回填协议：
     * 选择页单选后调 parent.gtsys.popupSelected(field, 键, 文本)，文本写 #field 输入框、
     * 键写同名 [name=field_id] 隐藏域（若存在）并触发 change。
     * 本函数差异在触发载体是"任意按钮"（工具栏/搜索区/其它自定义位置），选择页 URL
     * 与回填目标由按钮 data-* 属性声明，不要求目标输入框或其容器带 data-popup-url。
     *
     * 按钮 data-* 约定：
     *   data-picker-url     选择页控制器路径（如 Menu/select，必填）
     *   data-picker-target  回填输入框的 id（必填，选择页以 ?field=target 打开）
     *   data-picker-title   弹窗标题（可选，缺省"选择"）
     * 例：<button type="button" class="btn btn-primary"
     *        data-picker-url="Menu/select" data-picker-target="myInput"
     *        data-picker-title="选择菜单" onclick="gtsys.openInputPicker(this)">选择</button>
     * 回填后输入框触发 change：需要联动（如立即按新值查询）请在目标输入框上自行绑定。
     */
    openInputPicker: function (btn) {
        var $btn = btn && btn.jquery ? btn : $(btn);
        var url = $btn.data('picker-url');
        var target = $btn.data('picker-target');
        if (!url || !target) {
            Feng.info('未配置弹窗选择源或回填目标（data-picker-url / data-picker-target）');
            return false;
        }
        var title = $btn.data('picker-title') || '';
        var sep = url.indexOf('?') >= 0 ? '&' : '?';
        layer.open({
            type: 2,
            title: title || '选择',
            // maxmin：标题栏显示最小化/最大化/还原按钮（layer 2.1 原生支持完整闭环）
            maxmin: true,
            area: ['900px', '80%'],
            content: Feng.ctxPath + '/' + url + sep + 'field=' + encodeURIComponent(target),
            success: function (layero) { gtsys.addFrameTools(layero); }
        });
        return false;
    },

    /**
     * 上传字段（type10 单图 / type14 单文件）的「从素材库选择」入口（2026-09-30）
     *
     * 与 openPopup 同一套选择页协议，差别只在回填后**重建上传控件**：值虽已写进可见输入框
     * （popupSelected 的第一条路径），但 upload.js 的文件列表/缩略图是初始化时按当时 srcs
     * 渲染的静态 DOM —— 不重建就是"路径变了、预览没变"。
     *
     * 字段 config 写 JSON {"picker":"…"} 时模板才输出按钮并把本函数接在 onclick 上；
     * 未配 picker 的字段产物里不含本调用（零回归）。
     *
     * @param {string} field     字段名（回填目标 #field，与手动上传写同一列）
     * @param {string} pickerId  上传按钮容器 id（{field}_upload，uploader() 第 1 参）
     * @param {string} filetype  'image' | 'file'
     * @param {string} uploadUrl 上传接口（模板里 {:getUploadServerUrl()} 在页面渲染期求值）
     */
    pickUpload: function (field, pickerId, filetype, uploadUrl) {
        var self = this;
        var orig = self.popupSelected;
        // 选择页回填走 parent.gtsys.popupSelected(field, value, text)：临时接管一次，
        // 回填完成后重建上传控件并立刻还原（避免长期劫持影响其它选择录入字段）。
        self.popupSelected = function (f, value, text) {
            var ret = orig.apply(self, arguments);
            if (f === field) {
                self.popupSelected = orig;
                if (typeof window.uploader === 'function') {
                    window.uploader(pickerId, field, filetype || 'image', false,
                        $('#' + field).val() || '', uploadUrl || '');
                }
            }
            return ret;
        };
        return self.openPopup(field);
    }
    };
    for (var k in part) {
        if (Object.prototype.hasOwnProperty.call(part, k)) { gtsys[k] = part[k]; }
    }
})();
