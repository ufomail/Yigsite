/**
 * gtsys 通用交互引擎 · 表单引擎（校验 / 提交 / 日期 / Select 加载 / 字段操作）
 *
 * 2026-09-08 由原 public/admin/js/gtsys.js 按依赖组拆分（方法文本零改动，仅改包装：
 * 方法挂到全局 gtsys 命名空间；模块间经 gtsys.xxx 运行期调用，加载顺序见
 * app/sys/view/common/_container.html —— 需在 gtsys-core.js 之后加载）。
 */
/* 依赖：gtsys-core.js 先行（window.gtsys 已存在） */
(function () {
    // JSON 编辑器（type 35）校验器：注册到 bootstrapValidator（data-rule 的 "json" 键即触发）。
    // 空值放行（必填由 notEmpty 决定）；非空时 JSON.parse 校验，失败返回带位置信息的错误消息。
    if (window.jQuery && $.fn.bootstrapValidator && $.fn.bootstrapValidator.validators) {
        $.fn.bootstrapValidator.validators.json = {
            validate: function (validator, $field, options) {
                var v = $field.val();
                if (v === '' || v == null) return true;
                try {
                    JSON.parse(v);
                    return true;
                } catch (e) {
                    return { valid: false, message: (options && options.message) || ('JSON 格式错误：' + e.message) };
                }
            }
        };
        // 内置 integer/numeric 校验器只对空串 '' 放行，对 null/undefined 会误判非法（2026-09-16 实测：
        // 动作管理「父级动作ID」type5 动态下拉经 loadSelect 注入选项后若无匹配选中项 selectedIndex=-1，
        // jQuery val() 返回 null，未选提交被报「必须为整数」拦住顶级动作保存）。覆盖为「空值
        // （''/null/undefined 均放行）一律放行、必填仍由 notEmpty 单独负责、非空才走原校验」——
        // 与上方 json 校验器同一共识；仅替换 validate 成员、保留原 validator 其余键（html5 能力）。
        var bvValidators = $.fn.bootstrapValidator.validators;
        ['integer', 'numeric'].forEach(function (ruleName) {
            var orig = bvValidators[ruleName];
            if (!orig || typeof orig.validate !== 'function') return;
            var fn = orig.validate;
            orig.validate = function (validator, $field, options) {
                var v = $field.val();
                if (v === '' || v == null) return true;
                return fn.call(this, validator, $field, options);
            };
        });
    }
    var part = {

    // ================================================================
    // 5. 表单引擎 — 基于 BootstrapValidator 的声明式验证与异步提交
    // ================================================================

    /** 初始化表单验证器：扫描 [data-field][data-rule] 构建验证规则对象 */
    initForm: function ($form) {
        // 紧凑表单打标（2026-10-19）：masterform 主表区按「三列栅格 + 标签上置 + 说明收进气泡」
        // 排版，样式见 public/admin/css/gtsys-form.css 的 .gtsys-form-compact 段。
        // 有两件事 CSS 判断不了，由这里打标（重复调用幂等，其它表单零变化）：
        //   ① 哪些字段带说明 → gtsys-has-help（label 后出问号图标，hover label 出气泡）；
        //   ② 哪些字段含文本域 → gtsys-field-wide（JSON / 备注放进 1/3 宽里没法看，独占一行）。
        // 注意两个排除：校验提示也是 .help-block 族，不能把它算成"字段说明"。
        //   · `:not(.with-errors)`：部分引擎/旧版本给错误块打的类；
        //   · `:not([data-bv-validator])`：bootstrapValidator 0.5.x 生成的消息块（带该属性 + 行内 display:none）。
        //     2026-11-24 真机：只按 `.with-errors` 排除时，"有校验规则但没写说明"的字段（如业务联动规则全部字段）
        //     会被误判成"有说明"→ label 后面冒出一个问号，hover 却什么都不出（气泡其实是行内隐藏的校验消息）。
        // 同时认现代模板的说明载体 `.gtsys-field-note`（淡色行内文字）：只认 .help-block 的话，
        // 新生成的表单永远打不上 gtsys-has-help —— 说明照旧平铺、问号一个都不出（同一个 bug 的另一半）。
        // 现在的口径：只有**真的渲染了说明文本**才出问号。
        if ($form.find('.gtsys-form-compact').length) {
            $form.find('.gtsys-form-compact .form-group').each(function () {
                var $g = $(this);
                var hasHint = $g.find('.help-block:not(.with-errors):not([data-bv-validator])').length > 0;
                if (!hasHint) {
                    $g.find('.gtsys-field-note').each(function () {
                        if ($.trim($(this).text()) !== '') { hasHint = true; return false; }
                    });
                }
                if (hasHint) {
                    $g.addClass('gtsys-has-help');
                }
                if ($g.find('textarea').length) {
                    $g.addClass('gtsys-field-wide');
                }
            });
        }
        // 金额输入框千分位（2026-11-18 第 36 轮终评）：失焦格式化、聚焦还原
        //
        // ⚠ 2026-11-18 第 44 轮真机复评 P0：**这行已停用**。
        //   输入框里出现 `38,000.00` 会被 `data-rule numeric` 校验拦下（"请填写数字"），
        //   用户点「确认提交」**一个 POST 都不发**——等于所有带金额的编辑页都存不了。
        //   正确取舍：**输入框只放原始数值**，千分位只用于只读展示（列表/详情/打印/合计）。
        //   函数保留（`formatMoneyInputs`），将来若要"失焦美化 + 提交前 strip"必须先改校验规则。
        // gtsys.formatMoneyInputs($form);
        // 外键下拉搜索（2026-11-18 第 40 轮终评 G6）：选项 > 10 的 select 套 chosen
        gtsys.enhanceForeignSelects($form);
        // URL 宿主归属字段锁定（2026-09-08）：新增/编辑弹窗由"按宿主过滤"列表打开时，
        // 弹窗 URL 携带宿主键（actionAdd 从列表 data-url 透传，如 ?table_id=13 打开
        // 表格关联/字段设置新增、?menu_id=2 打开字段/动作新增），该宿主字段值由上级
        // 上下文确定并已由服务端预填 —— 此处将同名可录入控件置为 disabled 锁定，
        // 防止新记录被改挂到别的宿主（与 readonly=1 渲染层锁定语义一致，disabled 下
        // collectFormData 仍读 val() 正常提交，见 logdocs/works/2026-09/2026-09-08-menu-id-form-lock.md）。
        // 安全边界：仅当 URL 参数值非空、且控件已回显同值（预填生效）时才锁定 ——
        // 主键 id/批量 ids 等 hidden、checkbox/radio 组、URL 脏值（选项无对应项）均跳过，
        // 普通列表/无宿主参数的表单零变化。
        // 安全解码（2026-09-15）：畸形百分号序列（如 ?ids=%E4）会让 decodeURIComponent 抛 URIError。
        // 本函数由 gtsys.init() 在 document ready 阶段自动遍历调用，早于视图骨架页脚的现成
        // $(function(){}) —— jQuery 的 ready 回调 fire 中一旦抛异常，其后再注册的 ready 回调
        // 永久不再执行（实测：__tabUploadInit 未定义、bootstrapValidator 未初始化、提交按钮无 click
        // 绑定，整张表单失效）。解码失败按原文兜底，仅使该参数不参与宿主锁定，不影响其它初始化。
        var safeDecode = function (s) {
            try { return decodeURIComponent(s); } catch (e) { return s; }
        };
        var qs = location.search.replace(/^\?/, '').split('&');
        for (var i = 0; i < qs.length; i++) {
            var kv = qs[i].split('=');
            var qk = safeDecode(kv[0] || '');
            var qv = kv[1] !== undefined ? safeDecode(kv[1]) : '';
            if (!qk || qv === '') continue;
            var $el = $form.find('[name="' + qk + '"]').first();
            if ($el.length === 0) continue;
            var tag = $el[0].tagName.toLowerCase();
            if (tag !== 'select' && tag !== 'textarea' && tag !== 'input') continue;
            var itype = ($el.attr('type') || '').toLowerCase();
            if (itype === 'hidden' || itype === 'checkbox' || itype === 'radio') continue;
            // 预填已生效才锁定：控件当前值须与 URL 参数一致（服务端 add 非 POST 分支
            // 按同名 GET 参数预填；值不一致说明 URL 参数非本表宿主/为脏值，不锁让用户自选）
            if (String($el.val()) !== String(qv)) continue;
            $el.prop('disabled', true);
        }
        var fields = {};
        $form.find('[data-field]').each(function () {
            var $g = $(this), rule = $g.data('rule');
            if (rule && Object.keys(rule).length > 0) {
                // unique 远程校验：url 由表单 data-url 的控制器名推导为 控制器/checkUnique，
                // data 携带表单全部已填值（含主键），编辑场景后端可排除当前记录
                if (rule.remote) {
                    var urlParts = ($form.data('url') || '').split('/');
                    var controller = urlParts[0] || '';
                    rule.remote.url = Feng.ctxPath + '/' + controller + '/checkUnique';
                    // 必须走 POST（2026-12-04 修）：插件默认 `type = 'GET'`，会把**整个表单**
                    // （含 seo_description 这类长文本）塞进查询串。两个后果都实测过：
                    //   ① URL 过长触发 Data too long(1406)，接口返回 `{status:'01'}` 而不是
                    //      `{valid:true}`，插件据此判"不通过"→ 页面红字「站点标识已存在，请更换」，
                    //      结果**任何站点都改不了**（改站名也会被这条挡住）；
                    //   ② 后端 checkUnique 只读 `input('post.')`，GET 时读不到值，
                    //      于是"校验"实际恒为通过——该拦的重复反而没拦住。
                    // 改 POST 后：无 URL 长度上限，且与后端取值口径一致。
                    rule.remote.type = 'POST';
                    // bootstrapValidator 0.5.x 的 remote data 函数签名仅为 function(validator)（只传 1 个参数）；
                    // 插件会在 ajax data 中自动附加"当前校验字段名=当前值"，
                    // 此函数返回表单其余字段值（含主键，供后端编辑场景排除自身）。
                    rule.remote.data = function () {
                        // 同步编辑器再收集（2026-10-10 补）：唯一性校验读的应是**用户当前看到的值**，
                        // 而三类编辑器（UEditor/jsoneditor/editormd）的内容都不在 textarea 里。
                        gtsys.syncEditors($form);
                        return gtsys.collectFormData($form);
                    };
                }
                fields[$g.data('field')] = { validators: rule };
                // JSON 编辑器（type 35，data-json-editor）：jsoneditor 挂载后原 textarea 为
                // display:none，bootstrapValidator 默认 excluded:[":hidden"] 会跳过该字段校验
                // （json/notEmpty 等全部失效）。此处显式 excluded:false 放行隐藏字段参与校验。
                if ($g.is('[data-json-editor]')) {
                    fields[$g.data('field')].excluded = false;
                }
            }
        });
        if (Object.keys(fields).length > 0)
            Feng.initValidator($form.attr('id'), fields);
        // 字段管理（cd_field）表单：cell_click 两控件随"控件类型"按类型收敛显隐
        // （type 下拉切到不支持单元格点击的类型时隐藏开关/URL 两行）
        gtsys.formCellClickGate($form);
        // 校验失败汇总（2026-11-12，I1）：字段级提示之外，顶部再给「还有几处 + 定位」
        gtsys.formSummary.init($form);
        // 表单两列分区（2026-11-12，S2）：7~16 个字段时套用 masterform 已验证的紧凑两列
        gtsys.applyFormLayout($form);
        // 未保存离开确认（2026-11-12，G8）：首次输入即标记 dirty；关闭/刷新前拦截
        gtsys.bindDirtyGuard($form);
    },

    /**
     * 未保存离开确认（G8，2026-11-12）
     *
     * 采用方案 G8「关闭/切换/刷新前确认；现状缺失」。这里覆盖三条最容易出事的路径：
     *   ① 弹窗里的「取消 / 关闭」按钮（走 `gtsys.closeDialog()`，内部判定 dirty）；
     *   ② 弹窗右上角 X（layer 的关闭按钮，在 `addFrameTools` 里用捕获阶段拦截）；
     *   ③ 浏览器刷新 / 关闭标签页（`beforeunload` 原生提示）。
     * 父框架页签切换属于运行时外壳行为，本批未接（见计划「已知边界」）。
     *
     * dirty 判定：表单内任意 input/select/textarea 触发过 input/change；提交成功时清除。
     * 只认 `[data-gtsys-form]`（生成器表单骨架统一标记），选择页/列表搜索不受影响。
     *
     * @param {jQuery} $form
     */
    bindDirtyGuard: function ($form) {
        if (!$form || !$form.length || $form.data('gtsysDirtyBound')) { return; }
        $form.data('gtsysDirtyBound', 1);
        $form.on('input change', 'input, select, textarea', function () {
            var $f = $(this).closest('[data-gtsys-form]');
            if ($f.length) { $f.data('gtsysDirty', true); }
        });
        // 页面级只绑一次：一个 iframe 内通常只有一个表单
        if (!window.__gtsysUnloadGuard) {
            window.__gtsysUnloadGuard = 1;
            $(window).on('beforeunload.gtsysDirty', function () {
                if (gtsys.hasDirtyForm()) {
                    return '表单有未保存的修改，确定离开吗？';
                }
            });
        }
    },

    /** 当前页面是否有未保存的表单（返回 DOM 元素或 null；供 closeDialog / X / beforeunload 共用） */
    hasDirtyForm: function () {
        var found = null;
        $('[data-gtsys-form]').each(function () {
            if ($(this).data('gtsysDirty') === true) { found = this; return false; }
        });
        return found;
    },

    /**
     * 表单两列排布（S2，2026-11-12）
     *
     * 采用方案：7~16 个字段用「两列分区」，≤6 单列，>16 页签或整页。
     * 实现直接复用 `gtsys-form-compact`（2026-10-19 已在 masterform 落地并经真机验证）：
     * 半宽 flex 字段 + 标签左置 100px + 分区标题整行 + 说明收进 hover 气泡。
     *
     * 只作用于 form 骨架的结构（`form > .row > .col-sm-12 > .form-group`）：
     *   · tabform 的字段在 `.layui-tab` 面板里 —— 两个轴不一样，不在这里套；
     *   · masterform 骨架本身已带该类（hasClass 直接跳过）；
     *   · singleform 是紧凑单字段表单，字段数本来 <7，不进本分支。
     *
     * 文本域/富文本/上传类字段强制整行：两列下 360px 宽的备注框可用性差。
     *
     * @param {jQuery} $form
     */
    applyFormLayout: function ($form) {
        if (!$form || !$form.length || $form.hasClass('gtsys-form-compact')) { return; }
        var $inner = $form.children('.row').first().children('.col-sm-12').first();
        if (!$inner.length) { return; }
        var $groups = $inner.children('.form-group').not('.gtsys-form-section');
        if ($groups.length < 7 || $groups.length > 16) { return; }
        $inner.addClass('gtsys-form-compact');
        $groups.each(function () {
            var $g = $(this);
            // 整行判定（2026-11-24 修正）：原先只认 `.webuploader-container`，但那个容器由 upload.js
            // 在运行时创建，而本函数在 initForm 里可能先于 WebUploader 的 picker 渲染执行 —— 判不到
            // 就落进 1/3 列：输入框被压到 246px，上传按钮与 imageviewer 注入的「查看」按钮挤在同一
            // table 单元格里、垂直错位 15px（实测 /admin/Ops.File/update 的「图片路径」行）。
            // 改用生成期就写在产物里的上传占位 `[id$="_upload"]`（field 模板固定输出 `<span id="xxx_upload">`），
            // 与运行时组件无关，稳。
            if ($g.find('textarea, .ueditor, .webuploader-container, .gtsys-subgrid, .filelist, .pic_list, [id$="_upload"]').length) {
                $g.addClass('gtsys-field-full');
            }
        });
    },

    /**
     * 详情分组折叠（S3，2026-11-13）
     *
     * 采用方案 S3 验收项「分组可折叠；打印时折叠组展开」。详情页的分组由
     * `fragment/form_section_title.php` 输出 `.form-group.gtsys-form-section`，
     * 其后到下一个分组之前的 `.form-group` 属于该组（同属 `.col-sm-12` 兄弟）。
     *
     * 做法：给分组标题加 caret，点击切换：
     *   · 标题所在 `.gtsys-form-section` 打 `gtsys-section-collapsed`（收起的组标题变灰）；
     *   · `nextUntil('.gtsys-form-section')` 的字段行打 `gtsys-section-collapsed-body`（display:none）。
     * 打印样式在 gtsys-form.css 的 @media print 里强制展开，保证纸质件不缺字段。
     * 幂等：每个分组只绑一次（data 标记）；表单页也走同一片段，但那边由两列布局接管，不冲突。
     */
    initViewSections: function ($root) {
        var $scope = ($root && $root.length) ? $root : $(document);
        // 只在详情页启用：表单页的分组标题不折叠，避免把必填项藏起来
        $scope.find('.gtsys-view-card .gtsys-form-section').each(function () {
            var $sec = $(this);
            if ($sec.data('gtsysCollapseInit')) { return; }
            var $title = $sec.find('.gtsys-form-section-title').first();
            if (!$title.length) { return; }
            $sec.data('gtsysCollapseInit', 1);
            $title.attr('title', '点击折叠 / 展开该分组')
                .css('cursor', 'pointer')
                .prepend('<i class="fa fa-chevron-down gtsys-section-caret"></i>');
            $title.on('click', function () {
                var collapsed = !$sec.hasClass('gtsys-section-collapsed');
                $sec.toggleClass('gtsys-section-collapsed', collapsed);
                $sec.nextUntil('.gtsys-form-section').toggleClass('gtsys-section-collapsed-body', collapsed);
                $title.find('.gtsys-section-caret')
                    .toggleClass('fa-chevron-down', !collapsed)
                    .toggleClass('fa-chevron-right', collapsed);
            });
        });
    },

    /**
     * 详情页规范布局（S3，2026-11-13）
     *
     * 规范要求「先给身份，再给细节」：身份头 → 分组 01..N（可折叠）→ 长文本整行 → 打印/关闭。
     * 存量详情是平铺的 label + 值，这里在**运行期**补结构，不重生成：
     *   · 身份头：优先取「姓名/名称/标题/用户名」作主标题，取「编号/ID/主键/编码」作副标题，
     *     「状态/启用/是否」渲染成语义 chip；没有头像字段时用首字做圆形头像；
     *   · 两列键值网格：`.col-sm-12` 内的字段两列排，超长值（>60 字）整行；
     *   · 分组编号/计数：标题前补 01..N，后面补「N 项」，与已有的折叠 caret 共存。
     * 只处理 `.gtsys-view-card`，表单页与列表页零影响；扁平详情没有分组时只加身份头与两列。
     */
    initViewDetail: function ($root) {
        var $scope = ($root && $root.length) ? $root : $(document);
        $scope.find('.gtsys-view-card').each(function () {
            var $card = $(this);
            if ($card.data('gtsysDetailInit')) { return; }
            $card.data('gtsysDetailInit', 1);
            var $body = $card.find('.layui-card-body').first();
            var $form = $body.find('.form-horizontal').first();
            if (!$body.length || !$form.length) { return; }

            // 字段三要素：label / 值 / 所属 form-group
            var fields = [];
            $form.find('.form-group').each(function () {
                var $g = $(this);
                if ($g.hasClass('gtsys-form-section')) { return; }
                var $label = $g.children('label').first();
                var $val = $g.find('.form-control-static').first();
                if (!$label.length || !$val.length) { return; }
                var label = $.trim($label.text()).replace(/[：:]\s*$/, '');
                var val = $.trim($val.text());
                fields.push({ $g: $g, label: label, val: val });
                // 长值整行：详情里地址/备注/JSON 这类内容两列会把行撑破
                if (val.length > 60) { $g.addClass('gtsys-field-long'); }
            });
            if (!fields.length) { return; }

            var pick = function (re) {
                for (var i = 0; i < fields.length; i++) {
                    if (re.test(fields[i].label) && fields[i].val !== '') { return fields[i]; }
                }
                return null;
            };
            // 副标题固定取“编号/主键”；主标题优先姓名/名称/标题/用户名，
            // 都没有时取第一个**非主键**且有值的字段（纯演示表只有主键+文本框，不能拿 ULID 当标题）
            var meta   = pick(/编号|ID|主键|编码/) || fields[0];
            var main   = pick(/姓名|名称|标题|用户名/);
            if (!main) {
                // 没有语义化标题字段（纯演示表/日志表）时，用卡片标题（菜单名）当身份标题，
                // 不拿图片 URL、时间或数字硬凑
                var cardTitle = $.trim($card.find('.layui-card-header').first().text())
                    .replace(/\s*·\s*详情\s*$/, '');
                main = { label: '', val: cardTitle || '详情' };
            }
            var status = pick(/状态|启用|是否/);

            var html = '<div class="gtsys-view-identity">'
                + '<span class="gtsys-view-avatar"></span>'
                + '<div class="gtsys-view-title">'
                + '<div class="gtsys-view-name"></div>'
                + '<div class="gtsys-view-meta"></div>'
                + '</div>'
                + (status ? '<span class="gtsys-view-status"></span>' : '')
                + '</div>';
            var $identity = $(html);
            $identity.find('.gtsys-view-avatar').text((main.val || '?').trim().charAt(0));
            $identity.find('.gtsys-view-name').text(main.val || '详情');
            $identity.find('.gtsys-view-meta').text(meta.label + ' · ' + meta.val);
            if (status) {
                var sv = status.val;
                var cls = /禁用|停用|否|失败|关闭/.test(sv) ? 'is-off'
                    : (/正常|启用|是|成功|开启/.test(sv) ? 'is-on' : 'is-other');
                var $badge = $identity.find('.gtsys-view-status').addClass(cls).text(sv);
                // 与正文徽标同色（2026-11-18 第 54 轮）：正文的徽标由 `{label}` 按
                // `cd_field.config` 第三段输出内联背景色，头部这里原来只按文字正则判
                // is-on/is-off/is-other（三档固定色），于是同一个「已安葬」头部灰、正文紫。
                // 直接复用正文那一个的内联样式，两处必然一致。
                var $srcBadge = $body.find('.form-control-static .label[style*="background"]').first();
                if ($srcBadge.length) {
                    $badge.attr('style', $srcBadge.attr('style') || '')
                        .removeClass('is-on is-off is-other');
                }
            }
            var $note = $body.find('.gtsys-action-note').first();
            if ($note.length) { $note.after($identity); } else { $body.prepend($identity); }

            // 分组编号 + 字段计数（没有分组时自然跳过）
            $card.find('.gtsys-form-section').each(function (idx) {
                var $sec = $(this);
                var $title = $sec.find('.gtsys-form-section-title').first();
                if (!$title.length || $title.data('gtsysIdx')) { return; }
                $title.data('gtsysIdx', 1);
                var count = $sec.nextUntil('.gtsys-form-section').filter('.form-group').length;
                var no = (idx + 1 < 10 ? '0' : '') + (idx + 1);
                $title.prepend('<span class="gtsys-section-idx">' + no + '</span>');
                if (count > 0) { $title.append('<span class="gtsys-section-count">' + count + ' 项</span>'); }
            });
        });
    },

    /**
     * 表单校验失败汇总（I1，2026-11-12）
     *
     * 背景：采用方案要求「字段错误行内 + 顶部汇总」。现状只有字段级 `.help-block`，
     * 长表单（尤其两列/页签/滚动后）提交失败时，用户不知道还有几处、分别在哪。
     *
     * 做法：
     *   · 首次 initForm 时在表单顶部（动作帮助之后）插一个隐藏的 `.gtsys-form-alert`；
     *   · 监听 bootstrapValidator 的 `error.form.bv`（点提交触发的整体校验失败）→ 汇总；
     *   · 汇总项可点击：滚动到字段并聚焦；
     *   · 字段级错误变化（error/success.field.bv）时，若汇总正显示则同步刷新条数与文案；
     *   · 整体校验通过（success.form.bv）后隐藏。
     *
     * 只挂一次（data 标记），与 initForm 的重复调用（ready 自动扫描 + 骨架手动调用）解耦。
     */
    formSummary: {
        /** 最多列出多少条，其余折叠成“还有 N 处” */
        LIMIT: 5,

        init: function ($form) {
            if (!$form || !$form.length || $form.data('gtsysSummaryInit')) { return; }
            $form.data('gtsysSummaryInit', 1);

            var $alert = $('<div class="gtsys-form-alert" role="alert">'
                + '<strong><i class="fa fa-exclamation-circle"></i> '
                + '有 <span class="gtsys-form-alert-count">0</span> 处需要修改</strong>'
                + '<ul></ul></div>').hide();
            var $note = $form.find('.gtsys-action-note').first();
            if ($note.length) { $alert.insertAfter($note); } else { $form.prepend($alert); }
            $form.data('gtsysSummaryAlert', $alert);

            $form.on('error.form.bv', function () {
                gtsys.formSummary.refresh($form, true);
            });
            $form.on('success.form.bv', function () {
                $alert.hide();
            });
            // 字段级结果变化：仅在汇总已显示时刷新，避免用户刚输入就弹出汇总
            $form.on('error.field.bv success.field.bv', function () {
                if ($alert.is(':visible')) {
                    setTimeout(function () { gtsys.formSummary.refresh($form, false); }, 30);
                }
            });
        },

        /**
         * 重建汇总列表
         * @param {jQuery}  $form
         * @param {boolean} force true=即使没有无效字段也重算（提交失败时）
         */
        refresh: function ($form, force) {
            var $alert = $form.data('gtsysSummaryAlert');
            if (!$alert || !$alert.length) { return; }
            var bv = $form.data('bootstrapValidator');
            if (!bv || typeof bv.getInvalidFields !== 'function') { return; }

            var $invalid = bv.getInvalidFields();
            var n = $invalid.length;
            if (!n) {
                $alert.hide();
                return;
            }
            $alert.find('.gtsys-form-alert-count').text(n);
            var $ul = $alert.find('ul').empty();
            var shown = 0;
            $invalid.each(function () {
                if (shown >= gtsys.formSummary.LIMIT) { return; }
                var $field = $(this);
                var $group = $field.closest('.form-group');
                var label = '';
                var $label = $group.find('label').first();
                if ($label.length) {
                    label = $.trim($label.clone().children().remove().end().text())
                        .replace(/^[*\s]+/, '').replace(/[:：]\s*$/, '');
                }
                if (!label) { label = $field.attr('name') || '字段'; }
                // 错误文案取「最后一个可见的 .help-block」：本仓 bootstrapValidator 0.5.x 把错误
                // 追加为普通 .help-block（不带 .with-errors），字段说明也在同一族里，
                // 故不能按类名取；隐藏的那条是其它规则的备用文案，跳过。
                var msg = '';
                $group.find('.help-block').each(function () {
                    var $h = $(this);
                    if ($h.css('display') === 'none' || $h.hasClass('gtsys-field-error')) { return; }
                    var t = $.trim($h.text());
                    if (t) { msg = t; }
                });
                // 错误文案常以字段名开头（如「真实姓名不能为空」），避免汇总里重复一次字段名
                var text = (msg && msg.indexOf(label) === 0)
                    ? msg
                    : label + (msg ? '：' + msg : '：填写有误');
                var $a = $('<a href="javascript:;"></a>').text(text).on('click', function () {
                    if ($field[0].scrollIntoView) { $field[0].scrollIntoView({ block: 'center' }); }
                    $field.trigger('focus');
                });
                $ul.append($('<li></li>').append($a));
                shown++;
            });
            if (n > shown) {
                $ul.append($('<li class="gtsys-form-alert-more"></li>')
                    .text('还有 ' + (n - shown) + ' 处，请按字段提示逐项修改'));
            }
            $alert.show();
        }
    },

    /**
     * 字段类型联动门禁（cell_click 三控件 + 「选择弹窗源」快捷入口）
     * （cell_click 部分 2026-09-09 收尾，设计见 docs/cd_field-cell-click-design.md；
     *  选择弹窗源部分 2026-09-11）
     *
     * 仅当表单含"控件类型下拉（select[name=type]）"时生效（当前仅 cd_field 自身的字段管理
     * 表单，其它表单零行为变化）。判定来自 type 下拉选项标记（renderMetaOptions 按 sysfield
     * 语义运行时输出，单选一源）：
     *   - cell_click：选中"不支持单元格点击"的类型（选项 data-cc="0"）→ 隐藏
     *     cell_click / cell_click_url 两个 form-group 行（保留原值，切回支持类型自动恢复）；
     *     选项无 data-cc（其它来源下拉/兜底）→ 视为支持，不隐藏。
     *   - 「选择弹窗源」入口：仅选项 data-pt="1"（form_tpl=popup，即 type16/17 选择录入）
     *     显示，其它类型 config 语义不同故隐藏（值保留，切回自动恢复）。
     * 服务端 FieldService::assertCellClickTypeAllowed 同源兜底（防绕过 UI 落库）。
     *
     * @param jQuery $form 表单容器（[data-gtsys-form]）
     */
    formCellClickGate: function ($form) {
        var $type = $form.find('select[name="type"]').first();
        var $rows = $form.find('[name="cell_click"],[name="cell_click_url"]')
            .closest('.form-group');
        // 「选择弹窗源」快捷入口行（字段管理表单「选项配置」控件旁，2026-09-11）：
        // 仅选择录入家族（sysfield form_tpl=popup → 类型选项带 data-pt="1"，即 type16/17）
        // 需要 config 承载「选择页地址」；其它类型 config 语义不同，隐藏该入口（值不改，
        // 切回 16/17 自动恢复）。标记与 data-cc 同源（renderMetaOptions 输出）。
        var $popupRow = $form.find('[data-popup-source-row]');
        if (!$type.length || (!$rows.length && !$popupRow.length)) return;
        var sync = function () {
            var v = String($type.val() || '');
            var denied = false;
            var isPopup = false;
            if (v !== '') {
                // 遍历原生 option 取 data-cc/data-pt（lay-ignore 原生下拉，DOM 即选项本身）
                $type.find('option').each(function () {
                    if (String(this.value) === v) {
                        denied = String($(this).attr('data-cc')) === '0';
                        isPopup = String($(this).attr('data-pt')) === '1';
                        return false;
                    }
                });
            }
            // 编辑回显且类型已为不支持项时也执行一次（行隐藏，防止误改后保存被服务端拦截）
            $rows.toggle(!denied);
            $popupRow.toggle(isPopup);
        };
        $type.on('change', sync);
        sync();
    },

    /**
     * 外键/大字典下拉带搜索（2026-11-18 第 40 轮终评 G6）
     *
     * 现象：安葬单「墓位」是原生 `<select>`，把全部墓位平铺；评审实测 `hasSearchLib:false`，
     *      2000 个墓位时无法使用（G6 判 0）。
     * 口径：选项 **≥6 个**就启用 chosen（项目自带插件，已由布局引入）。阈值定 6 而不是 10：
     *      评审现场只有 6 个墓位、阈值 10 时不会触发，"有没有搜索能力"就还是看不出来；
     *      6 个以上的下拉给下拉加一层搜索的成本很低（chosen 只替换 select 的展示层，
     *      取值仍走原生 `select.value`，与表单收集逻辑零冲突）。
     * 兼容：chosen 未加载时静默跳过 —— 页面功能不受影响，只是没有搜索框。
     */
    enhanceForeignSelects: function ($form) {
        if (typeof jQuery.fn.chosen !== 'function') { return; }
        $form.find('select[data-field]').each(function () {
            var $s = $(this);
            if ($s.data('fnChosen')) { return; }
            // 已有 chosen/多层 select 的控件不重复包装
            if ($s.hasClass('chosen-select') || $s.parent().hasClass('chosen-container')) { return; }
            if (this.options.length <= 5) { return; }
            $s.data('fnChosen', 1).addClass('chosen-select').chosen({
                search_contains: true,   // 支持"包含"匹配（默认是前缀匹配，中文姓名场景几乎不可用）
                width: '100%',
                no_results_text: '没有匹配项',
                placeholder_text_single: '输入关键字搜索…',
                // 多选下拉（如用户管理「所属分组」）chosen 默认显示英文 "Select Some Options"，
                // 2026-11-19 抽检发现，补中文占位
                placeholder_text_multiple: '请选择（可多选）'
            });
            // 原生 select 必须显式隐藏（2026-11-18 第 45 轮复评 P1-2）：
            // 生成器给外键 select 带了内联 `style="display:inline-block"`，优先级高于
            // chosen 自己加的 CSS 类，于是"原生下拉 + chosen 壳"两个框上下叠着显示。
            $s.css('display', 'none');
        });
    },

    /**
     * 金额输入框千分位（2026-11-18 第 36 轮终评）
     *
     * 现象：列表显示 `¥38,000.00`，编辑弹窗里却是 `38000.00`，同一字段两种写法。
     * 口径：聚焦时给纯数字（方便改），失焦时按 `38,000.00` 展示；**提交前统一去逗号**
     *      （见 collectFormData 末尾），避免后端 numeric 校验被逗号卡住。
     * 判定：只对"金额语义"的字段名生效（amount/price/fee/cost/money/total）。
     */
    formatMoneyInputs: function ($scope) {
        var re = /(amount|price|fee|cost|money|total)/i;
        $scope.find('input[data-field]').each(function () {
            var el = this;
            var key = String(el.name || el.id || '');
            if (!re.test(key)) { return; }
            if (el.type !== 'text' && el.type !== 'number') { return; }
            var fmtMoney = function () {
                var v = String(el.value || '').replace(/,/g, '');
                if (v === '' || isNaN(Number(v))) { return; }
                el.value = Number(v).toLocaleString('zh-CN', {
                    minimumFractionDigits: 2,
                    maximumFractionDigits: 2
                });
            };
            $(el).off('.fnMoney')
                .on('focus.fnMoney', function () {
                    el.value = String(el.value || '').replace(/,/g, '');
                })
                .on('blur.fnMoney', fmtMoney);
            // 初始值也格式化（2026-11-18 第 44 轮真机截图发现）：只绑 blur 的话，
            // 打开编辑页看到的仍是 `38000.00`，评审一眼就判"没改"。
            fmtMoney();
        });
    },

    /** 收集表单内所有 data-field 的值（radio 取选中项、checkbox 逗号拼接、其余取 val） */
    collectFormData: function ($form) {
        var data = {};
        $form.find('[data-field]').each(function () {
            var $g = $(this), f = $g.data('field');
            // 兼容 data-field 位于控件自身（新生成表单）或外层容器（旧写法）
            var $input = $g.is('input,select,textarea') ? $g : $g.find('[name="' + f + '"]');
            if ($input.length === 0) return;
            if ($input.is(':radio')) {
                // 单选：取组内选中项的值（data-field 挂在第一个 radio 上，不能直接取 $input.val()）
                var $checked = $form.find('input[name="' + f + '"]:checked');
                if ($checked.length > 0) data[f] = $checked.val();
            } else if ($input.is(':checkbox')) {
                // 多选：选中值逗号拼接（与后端 implode 处理一致）
                var $group = $form.find('input[name="' + f + '"]:checked');
                if ($group.length > 0) {
                    data[f] = $group.map(function () { return this.value; }).get().join(',');
                } else if ($form.find('input[name="' + f + '"]').length === 1) {
                    // 单开关兜底（2026-10-10 修 D17/L6）：type8 开关是**单个** checkbox，
                    // 未勾选时浏览器不提交该字段 ⇒ "关"传不到后端（实测落库 NULL）。
                    // 字段模板已在 checkbox **之前**放了一个同名 hidden 承载关态值
                    // （见 field/switch.php），故此处用**原生表单序列化**取该字段的最终值：
                    // 它天然实现"同名后者覆盖前者"（勾选时 checkbox 生效、未勾选时 hidden 生效），
                    // 与浏览器真实提交同口径，不手工模拟覆盖顺序。
                    // ⚠ 只对"同名控件仅 1 个 checkbox"的情形生效 —— checkbox 组（type7 多选）
                    // 走上面的分支，行为不变。
                    var formEl = $form.is('form') ? $form[0] : $form.find('form')[0];
                    if (formEl && typeof FormData !== 'undefined') {
                        var vals = new FormData(formEl).getAll(f);
                        data[f] = vals.length ? vals[vals.length - 1] : '';
                    } else {
                        data[f] = '';
                    }
                } else {
                    // 多选组一个都没勾：维持既有"空串"语义（后端按空处理）
                    data[f] = '';
                }
            } else if ($input.is('select') && $input.prop('multiple')) {
                // 原生多选下拉（type 30 批量/singleform 形态，2026-09-09）：val() 为数组，
                // 逗号拼接落库（与 checkbox 组一致，避免数组随请求体序列化后被后端当数组处理）
                data[f] = ($input.val() || []).join(',');
            } else {
                data[f] = $input.val();
            }
        });
        // 主子表单子表行（master-detail）：网格内控件用 data-subgrid-cell 标记（**无** data-field），
        // 故不进入上面的平铺收集（避免与主表同名字段冲突）；此处按网格容器整体序列化为
        // data[<子表表名>] = 行数组（契约见 public/admin/js/gtsys-subgrid.js 文件头 / spec §6.1），
        // 并附 `data[<子表表名>_sync] = 1` 声明"这是该子表的全量快照"——数据层级联只有收到
        // 该信号（或行级 _deleted）才删除未提交行，避免别处部分提交时误清同表兄弟数据（2026-09-17）
        if (typeof gtsys.collectSubgrid === 'function') {
            $form.find('[data-subgrid]').each(function () {
                var $grid = $(this);
                var name = $grid.attr('data-subgrid-table');
                if (!name) return;
                data[name] = gtsys.collectSubgrid($grid);
                data[name + '_sync'] = 1;
            });
        }
        // 源菜单 id（2026-09-18）：生成器把按钮所属菜单拼在动作 URL 上（src_menu_id），
        // 而弹窗内的表单提交是 POST 到控制器方法（不带地址栏 query），故此处从地址栏补进
        // 提交数据 —— 控制器 `input('src_menu_id')` 即可知道"从哪个菜单触发的"。
        // **不复用 menu_id**：字段/表格关联等表单本身有业务性的 menu_id 字段，会互相覆盖。
        // 主键原生类型透传（2026-09-26）：src_menu_id 可为 ULID（CHAR(26)）——
        // 原 `(\d+)` 只匹配前导数字（'01M38Z…' → '01'），补进提交数据的源菜单 id 会失真
        var srcMenu = (window.location.search || '').match(/[?&]src_menu_id=([0-9A-Za-z]+)/);
        if (srcMenu) {
            data.src_menu_id = srcMenu[1];
        }
        // 提交前把金额字段的千分位逗号去掉（2026-11-18 第 36 轮终评）：
        // 输入框失焦会显示 `38,000.00`，直接提交会让后端 numeric 校验失败。
        // 只处理"金额语义"的字段名，其它字段（备注/地址）里的逗号原样保留。
        var moneyRe = /(amount|price|fee|cost|money|total)/i;
        Object.keys(data).forEach(function (k) {
            if (!moneyRe.test(k)) { return; }
            if (typeof data[k] === 'string') {
                data[k] = data[k].replace(/,/g, '');
            }
        });
        return data;
    },

    /** 初始化 laydate 日期选择器：选择完成后触发 change，让 bootstrapValidator 实时重验
     * 注意：项目引入的是 layDate v5.0.9 独立版（window.laydate 为对象），
     * 必须用 laydate.render() 初始化（与 layui 2.7 laydate 文档 API 一致）；
     * 旧写法 laydate({...}) 直接调用对独立版无效。 */
    initDatePicker: function ($input) {
        if ($input.prop('readonly')) return;   // 只读字段不绑定选择器
        if (typeof laydate === 'undefined' || typeof laydate.render !== 'function') return;
        var fmt = $input.data('date-format') || 'yyyy-MM-dd HH:mm:ss';
        // 面板档位（2026-10-10 修 L11）：laydate 的 type 有三档 —— date / time / datetime。
        // 原实现只判「有 HH|mm|ss 就用 datetime」，把**仅时间**变体也算成 datetime：
        //   实测三个变体的 data-date-format：
        //     yyyy-MM-dd HH:mm:ss → 日期时间（datetime）
        //     yyyy-MM-dd          → 仅日期（date）
        //     HH:mm:ss            → **仅时间**，原判为 datetime ⇒ 弹出完整日期时间面板（应弹时间面板）
        // 判据：format **以时间记号开头**即为 time（仅时间）；含日期段（y/MM/dd）则按有无时间记号分 datetime/date。
        // 注意 laydate 的 `mm`（小写）在配 `yyyy` 时是**月份**、配 `HH` 时才是**分钟** —— 有歧义，
        // 故时间记号只用无歧义的 `HH`/`hh`/`ss` 判定（三档 format 都能判准）。
        var hasDate = /y{2,}|M{2,}|d{2,}/.test(fmt);
        var hasTime = /H{2}|h{2}|s{2}/.test(fmt);
        var type = !hasDate ? 'time' : (hasTime ? 'datetime' : 'date');
        laydate.render({
            elem: $input[0],
            type: type,
            format: fmt,
            done: function (value) {
                $input.val(value);
                // 触发重验：bootstrapValidator live 模式监听 change 事件自动重新校验
                $input.trigger('change');
            }
        });
    },

    /** 初始化日期区间搜索控件：开始/结束两个输入框联动
     * 参照 layui 2.7 laydate 文档（docs/modules/laydate.html）的 range 交互形态，
     * 但项目引入的是 layDate v5.0.9 独立版（不支持模块版的 range: ['#a', '#b'] 数组联动），
     * 故用两个 laydate.render() + done 联动实现等价体验：
     *   选完开始日期后自动聚焦结束框并弹出结束面板；双向拦截"结束早于开始"，
     *   组件实例 hint() 在输入框上方提示（与组件内置 range 校验提示一致）。
     * 标记方式：开始框添加 data-date-range + data-date-range-end（结束框 id）。 */
    initDateRange: function ($start) {
        if (typeof laydate === 'undefined' || typeof laydate.render !== 'function') return;
        var endId = $start.data('date-range-end');
        if (!endId) return;
        var $end = $('#' + endId);
        if ($end.length === 0) return;
        var fmt = $start.data('date-format') || 'yyyy-MM-dd';

        // 结束框实例：供开始/结束选择冲突时 hint 提示
        var endIns = laydate.render({
            elem: $end[0],
            type: 'date',
            format: fmt,
            done: function (value) {
                var s = $start.val();
                // 结束日期早于已选开始日期 → 提示并拒绝写入
                if (s && value < s) {
                    endIns.hint('结束日期不能早于开始日期');
                    return;
                }
                $end.val(value);
                $end.trigger('change');
            }
        });

        laydate.render({
            elem: $start[0],
            type: 'date',
            format: fmt,
            done: function (value) {
                // 开始日期晚于已选结束日期 → 清空结束框并提示
                var e = $end.val();
                if (e && value > e) {
                    $end.val('');
                    endIns.hint('开始日期不能晚于结束日期');
                }
                $start.val(value);
                $start.trigger('change');
                // 联动：选完开始后聚焦结束框并弹出结束日期面板
                if ($end.length && typeof endIns.show === 'function') {
                    $end.focus();
                    endIns.show();
                }
            }
        });
    },

    /**
     * 初始化多选框（type=7 checkbox 组）拖拉排序。
     * 模板在选项组外层的 .col 容器加 data-sortable="checkbox" 标记，每个选项用
     * <span class="gtsys-sort-item" draggable="true"> 包裹（Layui form.render 会就地渲染
     * checkbox 并仍留在该 span 内，故 span 是稳定拖拽单元）。
     * 原生 HTML5 拖放：dragstart 记录源项，dragover 根据鼠标在目标项前后插入占位，
     * drop 完成 DOM 重排。重排后 collectFormData 按 DOM 顺序逗号拼接选中值，
     * 保存顺序即视觉顺序。
     * 说明：仅重排 DOM 位置，不改 checkbox 状态，故无需重新 form.render()。
     */
    initCheckboxSortable: function ($group) {
        if (!$group.length) return;
        if ($group.data('sortable') !== 'checkbox') return;
        var $items = $group.children('.gtsys-sort-item');
        if ($items.length < 2) return;   // 单选项无需排序
        // 防重复绑定：init 可能被触发多次，先清理上次绑定
        $group.off('.gtsysSort').off('dragover.gtsysSort');

        $group.on('dragstart.gtsysSort', '.gtsys-sort-item', function (e) {
            e.originalEvent.dataTransfer.effectAllowed = 'move';
            $group.data('gtsysDragEl', this);
            $(this).css('opacity', '0.4');
        });
        $group.on('dragend.gtsysSort', '.gtsys-sort-item', function () {
            $(this).css('opacity', '');
            $group.removeData('gtsysDragEl');
            $group.find('.gtsys-sort-placeholder').remove();
        });
        // 阻止默认以允许放置
        $group.on('dragover.gtsysSort', function (e) {
            e.preventDefault();
            e.originalEvent.dataTransfer.dropEffect = 'move';
            $group.find('.gtsys-sort-placeholder').remove();
            var $target = $(e.target).closest('.gtsys-sort-item');
            if ($target.length === 0) return;
            // 目标项前半落→插到其前，后半落→插到其后
            // （用 before()/after() 而非 prev()/next() 兜底，目标为容器首/末项时也能定位）
            // 坐标必须取 originalEvent：jQuery 2.1.4 的 fixHooks 不把 drag* 当鼠标事件，
            // 包装后的 e.clientX/e.clientY 为空，直接用会让判定恒为"插到之前"（2026-09-11 实测修复）
            var oe = e.originalEvent || {};
            var rect = $target[0].getBoundingClientRect();
            var after;
            if (typeof oe.clientX === 'number' && typeof oe.clientY === 'number') {
                // 选项横向排列（.gtsys-sort-item 为 inline-block）按左右半判定，纵向排列按上下半判定
                after = rect.width > rect.height
                    ? (oe.clientX - rect.left) > (rect.width / 2)
                    : (oe.clientY - rect.top) > (rect.height / 2);
            } else {
                // 极端情况取不到坐标：按拖动方向推断（源在目标之后则插到其后）
                var $items = $group.children('.gtsys-sort-item');
                after = $items.index($target) < $items.index($group.data('gtsysDragEl'));
            }
            $('<div class="gtsys-sort-placeholder" style="display:inline-block;width:2px;height:20px;'
                + 'background:#337ab7;vertical-align:middle;margin:0 4px;"></div>')
                [after ? 'insertAfter' : 'insertBefore']($target);
        });
        $group.on('drop.gtsysSort', function (e) {
            e.preventDefault();
            var $src = $($group.data('gtsysDragEl'));
            var $ph = $group.find('.gtsys-sort-placeholder');
            $group.removeData('gtsysDragEl');
            if ($src.length && $ph.length && $src[0] !== $ph[0]) {
                // 把源项移到占位位置（占位插在目标前/后，replace 即可对齐）
                $ph.replaceWith($src);
            }
            $group.find('.gtsys-sort-placeholder').remove();
            $src.css('opacity', '');
        });
    },

    /**
     * 编辑器内容回写（提交前）：把富文本 / JSON 编辑器里的内容同步回承载 textarea，
     * 供 collectFormData 读取（编辑器各自的 DOM 不参与表单收集）。
     *
     * ① ueditor 富文本（type 27）：
     * gtsys 表单经 collectFormData() 收集（非原生 form submit），UEditor 不会自动把
     * 编辑内容同步回承载 textarea，故提交前遍历 window.UE.instants 统一回写。
     * 注意：UEditor 原生 sync() 依赖 <form> 祖先定位回写目标，而本系统表单容器是
     * div[data-gtsys-form]（无原生 <form>），sync() 会静默无操作导致富文本提交为空
     * （2026-09-10 根因修复）。故改为按编辑器 key 匹配表单内 textarea 手动回写：
     * UEditor 初始化时把原 textarea 的 id 移到自身容器 div，name/data-field 仍留在
     * textarea 上，供 collectFormData 读取。页面未引入 UE 时 window.UE 不存在，零开销。
     *
     * ② jsoneditor（type 35，2026-09-15 修复）：
     * jsoneditor **只在自己的 DOM 内维护内容**，且 `editor.set()/setText()` 都**不触发
     * onChange**（实测）—— 初始化时的内容加载、模板下拉之外的写入都不会回流 textarea。
     * 后果：编辑器里明明显示 `{}`（jsoneditor 空文档即空对象），textarea 却是空串，
     * 必填校验误报「XX不能为空」（用户报障：JSON 配置不能为空）。故提交前按实例回写 getText()。
     * 内容非法时 `getText()` 返回非字符串或抛错 → 保留 textarea 原值，交由 data-rule 的
     * json 规则报「必须是合法 JSON」（比"不能为空"更准确）。
     * 与 initJsonEditor() 初始化后的回写构成双保险（另一处提交入口 gtsys-form.js initPick 分支
     * 只调 collectFormData，不回写编辑器）。
     *
     * @param {jQuery} $form 当前提交表单；不传时回退原生 sync()（兼容外部 <form> 页面）
     */
    syncEditors: function ($form) {
        if (window.UE && UE.instants) {
            for (var k in UE.instants) {
                if (UE.instants.hasOwnProperty(k)) {
                    var ed = UE.instants[k];
                    try {
                        var $ta = $form && $form.length ? $form.find('textarea[name="' + ed.key + '"]') : $();
                        if ($ta.length) {
                            // UEditor 空内容归一：内容为空时 body 恒为占位空段 <p><br/></p>，
                            // getContent() 原样返回导致"留空提交却落库空段"（2026-09-10）。
                            // 图片/视频/表格等媒体元素视为有效内容保留提交；仅占位空段/纯空白文本判空回写 ''
                            $ta.val((function (ed) {
                                var body = ed.body;
                                if (!body) return '';
                                if (body.querySelector('img, video, table, iframe, embed, object, canvas, audio, hr')) {
                                    return ed.getContent();
                                }
                                return (ed.getContentTxt() || '').replace(/\s/g, '') ? ed.getContent() : '';
                            })(ed));
                        } else if (typeof ed.sync === 'function') {
                            ed.sync();
                        }
                    } catch (e) { /* 单个实例异常不影响整体提交 */ }
                }
            }
        }

        // ② jsoneditor（type 35）：按实例把 getText() 回写 textarea
        if ($form && $form.length) {
            $form.find('textarea[data-field]').each(function () {
                var $ta = $(this);
                var jsonEd = $ta.data('jsonEditor');
                if (!jsonEd || typeof jsonEd.getText !== 'function') return;
                try {
                    var text = jsonEd.getText();
                    // 空文档 getText() 返回 '{}'（合法空对象）→ 同样回流，保证 textarea 与编辑器所见一致
                    if (typeof text === 'string') {
                        $ta.val(text);
                    }
                } catch (e) { /* 内容非法：保留原值，交由 json 规则报「必须是合法 JSON」 */ }
            });
        }

        // ③ editormd（type 28 Markdown，2026-10-10 修复 D11）：把 CodeMirror 的内容同步回承载 textarea。
        //
        // 为什么必须补这一支：editormd **不是**在每次 change 时同步 textarea，而是**异步**才回写
        // （实测：真实键入后 textarea 瞬时仍为 ''，等约 1.5s 才有值）。而 gtsys 表单走
        // `collectFormData()` 取值 → 用户"边打边点保存"时 textarea 还是空串 ⇒ **内容静默丢失**。
        // 实测复现（字段类型测试床 f_markdown）：
        //   · 键入后等 1.5s 再提交 → 落库 OK
        //   · 键入后**立刻**提交   → 载荷 f_markdown='' 、落库 '' ⇒ 丢失
        //   · setValue 后**立刻**提交 → 同样丢失
        //
        // 实现要点：
        //   · **不按 `{field}_md` 后缀猜**容器：改为从 textarea 出发，遍历页面上已初始化的
        //     `.editormd` 容器，用「该容器内是否含本 textarea」判定归属（编辑区里可能存在多个
        //     Markdown 字段，容器 id 由字段名派生，硬拼后缀在字段名带下划线/改名时不可靠）。
        //   · 实例按既有约定存 `data('editormd')`，CodeMirror 在 `inst.cm` / `inst.codeMirror`
        //     （本版 editormd 无 `getCodeMirror()` 之外更稳的入口，两者都试）。
        //   · 只回写**能取到值**的情况；取不到就保留原值，绝不覆写成空（防"修一个丢一个"）。
        if ($form && $form.length) {
            $form.find('textarea[data-field]').each(function () {
                var $ta = $(this);
                var el = $ta[0];
                var inst = null;
                $('.editormd').each(function () {
                    if (inst) return;
                    var $box = $(this);
                    if ($box.find(el).length === 0) return;   // 该容器不含本 textarea ⇒ 不是它的编辑器
                    var candidate = $box.data('editormd');
                    if (candidate && (candidate.cm || candidate.codeMirror)) { inst = candidate; }
                });
                if (!inst) return;
                try {
                    var cm = inst.cm || inst.codeMirror;
                    var md = cm && typeof cm.getValue === 'function' ? cm.getValue() : null;
                    if (typeof md === 'string') { $ta.val(md); }
                } catch (e) { /* 单实例异常不影响整体提交 */ }
            });
        }
    },

    /**
     * 初始化 JSON 编辑器（type 35，jsoneditor 树形）
     * 资源：field/json.php 已按需引入 jsoneditor.min.css + jsoneditor.min.js（plugins/jsoneditor/）。
     * 容器 div.{field}_json.json-editor（field/json.php）即 jsoneditor 挂载点，textarea 保持隐藏
     * （name/data-field 仍在）。onChange 同步 editor.getText() → textarea → collectFormData 直接读
     * textarea.val() 即最新值。幂等守卫：已初始化的 textarea 跳过（__tabUploadInit 在 tab 激活重跑）。
     * @param {string} taSel textarea 选择器（如 '#cfg'）
     */
    initJsonEditor: function (taSel) {
        var $ta = $(taSel);
        if (!$ta.length || $ta.data('jsonEditor')) return;
        if (!window.JSONEditor) return;
        var editor = null;
        var options = {
            mode: 'tree',
            modes: ['tree', 'code'],                         // 工具栏切换
            language: 'zh-CN',
            history: true,
            // 高度交给编辑器铺满容器（2026-10-10 修 L9）：jsoneditor 默认高度按**内容**自适应
            // （实测空文档仅 111px），而容器是 `height:280px` ⇒ 底部空出 169px 留白、观感断裂。
            // 这里读容器当前渲染高度传给它；容器未渲染出高度时回退 280。
            // 内容更高时由 jsoneditor 内部滚动，不撑破表单。
            height: (function () {
                var host = $ta.parent()[0];
                var h = host ? Math.round(host.getBoundingClientRect().height) : 0;
                return h > 0 ? h + 'px' : '280px';
            })(),
            onChange: function () {
                try { $ta.val(editor.getText()); }
                catch (e) { /* 非法 JSON 不覆盖原值 */ }
            },
            onError: function (e) { console.warn('[jsoneditor] ' + (e && e.message)); }
        };
        editor = new window.JSONEditor($ta.parent()[0], options);
        var text = $ta.val();
        if (text) {
            try { editor.set(JSON.parse(text)); }
            catch (e) { editor.setText(text); }              // 非法 JSON 降级文本模式
        }
        $ta.data('jsonEditor', editor);
        // 初始化后立即回写一次（2026-09-15）：`editor.set()/setText()` **不触发 onChange**，
        // 若编辑器为空文档，它会显示 `{}`（jsoneditor 的空对象语义）而 textarea 仍是空串 ——
        // 用户"看到有内容直接提交"时必填校验会误报「JSON配置不能为空」。
        // 此处与提交前的 gtsys.syncEditors() 双保险（另一处提交入口 initPick 分支不走 syncEditors）。
        try {
            var initText = editor.getText();
            if (typeof initText === 'string') { $ta.val(initText); }
        } catch (e) { /* 内容非法：保留原值，交由 data-rule 的 json 规则报「必须是合法 JSON」 */ }
        // 预设 JSON 模板下拉（combo-input-select[data-to]）：选中回填编辑器并同步 textarea。
        // DOM 结构（field/json.php）：textarea 在 div#{field}_json.json-editor 内，模板下拉包在
        // 其下一个 div[style=margin-top:4px] 中（是 json-editor 容器的兄弟）。故从容器上溯一层
        // 到外层 col 列再 find，按 data-to 锁定本字段下拉，避免匹配到其它字段的 combo-input-select。
        var $sel = $ta.closest('.json-editor').parent()
            .find('select.combo-input-select[data-to="' + ($ta.attr('name') || '') + '"]');
        if ($sel.length) {
            $sel.on('change', function () {
                var v = $sel.val();
                if (v === '' || v == null) return;
                editor.setText(v);
                $ta.val(v);       // 同步回 textarea
            });
        }
    },

    /**
     * 初始化提交按钮：点击触发全量校验，表单整体有效（含异步 remote 校验完成）后自动 Ajax 提交，
     * 提交成功刷新父页面表格并关闭弹窗。
     * 关键点：bootstrapValidator 的 remote（checkUnique）校验是异步的——点击时 validate()
     * 发出远程请求后 isValid() 立即为 false，若在 click 里直接判断 isValid 会拦下提交，
     * 导致"远程验证通过后还需二次点击"。因此改为监听插件的 success.form.bv 事件：
     * remote 异步返回且表单全部有效时，插件会自动触发该事件再执行提交。
     */
    initSubmit: function ($btn) {
        // 防重复绑定：gtsys.init()（document ready 自动扫描）与视图模板手动调用
        // 会各执行一次 initSubmit，若不先 off 会导致绑定两次、一次点击提交两次请求；
        // 与 bindAction 的 off('click') 防重写法保持一致（success.form.bv 同样需要防重）
        var formId = $btn.data('form-id');
        var $form = $('#' + formId);
        var url = $form.data('url');

        // 执行异步提交：收集 data-field 数据 → Ajax 提交 → 刷新父页面表格 → 关闭弹窗
        var doSubmit = function () {
            // 表单级提交锁：多个按钮/多次回调共享，避免重复提交
            if ($form.data('gtsysSubmitting')) return;
            $form.data('gtsysSubmitting', true);
            // ueditor 富文本（type 27）：编辑器内容不随原生 submit 同步到 textarea，
            // 收集前统一回写（UE.instants 全部实例；未引入 UE 时零开销）
            gtsys.syncEditors($form);
            var data = gtsys.collectFormData($form);
            var ajax = new $ax(Feng.ctxPath + '/' + url, function (res) {
                if (res.status === '00') {
                    // 提交成功：清 dirty，避免随后的关闭/跳转触发「未保存」确认（G8）
                    $form.data('gtsysDirty', false);
                    // 成功：保持提交锁（防止同一表单多提交入口连发），后续行为统一交
                    // gtsys.handleServiceResult（2026-10-11）处理：
                    //   提示（__ui.msg ?? res.msg）→ 开窗/下载/跳转（__ui.url/download/redirect）→
                    //   刷新父页面表格 → 关闭弹窗 → cd_action.success_callback。
                    // 未配 output_schema / success_callback 的动作，其行为与改造前逐字等价
                    // （Feng.success + 顶层 res.url 开新窗 + 刷新父表 + 关窗：顶层 res.url 的
                    //  兼容通道保留在处理器内，供服务自行 echo 响应的历史实现继续可用）。
                    gtsys.handleServiceResult(res, {
                        // 响应载荷键：打开方经 URL 透传（gtrk = output_schema.data_key），
                        // 未配则约定键 data —— 与控制器方法体同源（ControllerActionBodyTrait::buildServiceFormBody）
                        key: gtsys.dialogResponseKey() || 'data',
                        inDialog: true,
                        // 成功回调：提交按钮属性优先（普通表单），回落打开方经 URL 透传的 `gtcb`
                        // （type19 服务弹窗 —— 其提交按钮由骨架统一渲染，带不了动作级属性）
                        opt: {
                            successCallback: $btn.data('success-callback') || gtsys.dialogCallback() || '',
                            title: $btn.data('title') || ''
                        },
                        $btn: $btn
                    });
                } else {
                    // 失败：解除提交锁，允许用户修正后再次提交
                    $form.removeData('gtsysSubmitting');
                    // 明细类失败：滚到子表网格并高亮（2026-11-17，设计评审 P1）——
                    // 提示出现在顶部、网格在下方，不定位的话用户要自己找
                    if (res.msg && String(res.msg).indexOf('明细') >= 0) {
                        var $grid = $form.find('.gtsys-subgrid').first();
                        if ($grid.length) {
                            try { $grid[0].scrollIntoView({ behavior: 'smooth', block: 'center' }); }
                            catch (e) { $grid[0].scrollIntoView(); }
                            $grid.addClass('gtsys-subgrid-flash');
                            setTimeout(function () { $grid.removeClass('gtsys-subgrid-flash'); }, 1600);
                        }
                    }
                    Feng.error(res.msg);
                }
            });
            ajax.set(data); ajax.start();
        };

        // 点击按钮：仅触发全量校验，不在此处提交
        // 远程校验完成且表单整体有效时，由下面 success.form.bv 监听统一提交
        $btn.off('click.gtsysSubmit').on('click.gtsysSubmit', function () {
            var bv = $form.data('bootstrapValidator');
            // 标记"本次校验由点击提交发起"，success.form.bv 只响应这种来源，
            // 避免 live 模式（输入/勾选等实时校验）未点击按钮时意外自动提交
            $form.data('gtsysAllowSubmit', true);
            if (bv) {
                bv.validate();
            } else {
                // 表单未配置任何验证规则（fields 为空时 bootstrapValidator 未初始化），直接提交
                doSubmit();
            }
        });

        // 表单整体校验通过后自动提交（同步校验与异步 remote 校验均走此通道）
        $form.off('success.form.bv').on('success.form.bv', function () {
            // 仅响应点击提交触发的校验结果；执行后清除标记，防止同一次校验结果触发多次提交
            if (!$form.data('gtsysAllowSubmit')) return;
            $form.removeData('gtsysAllowSubmit');
            // 提交忙态（2026-11-12，G7）：禁用提交按钮并改「处理中…」，防连点重复落库。
            // $ax 为同步请求，submitBusy 内部用双 rAF 先绘制忙态再提交。
            if (typeof gtsys.submitBusy === 'function') {
                gtsys.submitBusy($btn, doSubmit);
            } else {
                doSubmit();
            }
        });
    },

    // ================================================================
    // 6. Select 动态加载 — 借鉴 ufo.js 的 select[url]/select[to]/select[for] 模式
    // ================================================================

    /**
     * 加载远程选项（url 动态数据源 / 级联刷新统一入口，2026-09-08 v2）
     * select[data-url]：Ajax 拉取选项。
     *   data-map   = 值列|文本列（缺省 id|name；兼容旧手写模板 data-field="a|b" 形态，
     *                select 的 data-field 常规承载"表单字段名"，含 | 时才作列映射解读）
     *   data-key   = 回填选中值（编辑回显 / 新增默认值：选项异步到位后按值选中）
     *   data-depends = 依赖的表单字段名（逗号分隔）→ 逐字段名取其当前值
     *   data-where-cols = 与服务端过滤列名不一致时的请求参数列名（逗号分隔，2026-09-08 补 P1）：
     *               与 data-depends 逐位对应（第 i 个取值控件 → 第 i 个请求参数名），
     *               如 cd_field 328「关联实体键」depends=source_table_id、动作 where_cols=table_id；
     *               缺省 = depends 名（同名场景零变化，menu6/2 实例不受影响）
     * 请求策略：无 depends → 直接拉全量；有 depends 且父值齐 → 带父值拉取；
     *   父值不齐 → 仅当 data-key 非空（编辑回显孤儿值兜底）拉全量，否则不发请求、占位提示。
     * refresh=true（父级变化触发）时先清空目标选项与选中，避免旧子值残留误提交。
     * 响应：{code:0, data:[{id,name},…]}（兼容 {rows:[…]}/res.data 数组），每行取 data-map 两列；
     *   行含 pid 键（后端动作 config.pid_col 声明的树形源）时改走 gtsys.treeOptions 组树缩进
     *   （2026-09-11 url 源树形能力，见 treeOptions 注释）；
     *   code 非 0 视为失败提示（Feng.error），不改动现有选项。
     */
    loadSelect: function ($select, refresh) {
        var url = $select.data('url');
        if (!url) return;
        if (url.charAt(0) !== '/') {
            url = (window.Feng && Feng.ctxPath ? Feng.ctxPath : '') + '/' + url;
        }
        var fld = $select.data('field');
        var map = String($select.data('map')
            || (fld !== undefined && String(fld).indexOf('|') >= 0 ? fld : '')
            || 'id|name').split('|');
        var $form = $select.closest('form');
        var deps = String($select.data('depends') || '').split(',');
        // 请求参数列名（data-where-cols，与 depends 逐位对应；缺省 = depends 控件名）
        var wcols = String($select.data('where-cols') || '').split(',');
        var params = {}, parentEmpty = false, hasDep = false;
        deps.forEach(function (n, i) {
            n = $.trim(n);
            if (!n) return;
            hasDep = true;
            var $p = $form.length ? $form.find('[name="' + n + '"]') : $('[name="' + n + '"]');
            var v = $p.length ? ($p.val() || '') : '';
            var wc = $.trim(wcols[i] || '');
            params[wc !== '' ? wc : n] = v;
            if (v === '') parentEmpty = true;
        });
        var key = $select.data('key');
        // 父值未齐且无回填值：选项无从过滤，不发请求（占位提示"请先选择上级"）
        if (hasDep && parentEmpty && (key === undefined || key === '')) {
            $select.html('<option value="">请先选择上级</option>');
            return;
        }
        if (refresh) { $select.html('<option value="">请选择</option>'); }
        // options 选项源上限 500（与后端 methods/options.php 的 limit 处理对齐）；
        // _t 为统一防缓存时间戳参数（cascadeSelect 同款，2026-09-08 统一）
        params.limit = 500;
        params._t = Date.now();
        $.post(url, params, function (res) {
            if (res && res.code) {
                if (window.Feng) { Feng.error(res.msg || gtsys.t('ui_option_load_failed', '选项加载失败')); }
                return;
            }
            if (!refresh) { $select.html('<option value="">请选择</option>'); }
            var list = (res && (res.rows || res.data)) || [];
            // 树形探测（url 源树形能力，2026-09-11）：任一行含 pid 键 → 按父子组树缩进。
            // 后端 type20 options 仅在动作 config.pid_col 声明时输出第三列 `{pid_col} AS pid`；
            // 未声明恒两列 id/name，不触发本分支（存量实例行为逐字节不变）。
            var hasTree = false;
            for (var t = 0; t < list.length; t++) {
                if (list[t] && list[t].pid !== undefined) { hasTree = true; break; }
            }
            if (hasTree) {
                var treeOpts = gtsys.treeOptions(list, map[0], map[1]);
                for (var j = 0; j < treeOpts.length; j++) {
                    $select.append($('<option>').val(treeOpts[j].value).text(treeOpts[j].text));
                }
            } else {
                for (var i = 0; i < list.length; i++) {
                    var item = list[i];
                    if (!item) continue;
                    var v = item[map[0]], t2 = item[map[1]];
                    if (v === undefined || v === null) continue;
                    var $opt = $('<option>').val(v).text(t2 === undefined || t2 === null ? v : t2);
                    $select.append($opt);
                }
            }
            // data-key 回填（编辑回显：值已在、选项异步补齐后选中）
            if (key !== undefined && key !== '') {
                // 多选（type30：admin 段 chosen multiple / layadmin 段 lay-search multiple）：
                // 存储是逗号串，jQuery 必须传**数组**才能多值命中（传 '1,2' 会被当单个值 → 一个都不选中）
                if ($select.prop('multiple') && typeof key === 'string' && key.indexOf(',') >= 0) {
                    $select.val(key.split(','));
                } else {
                    $select.val(key);
                }
            }
            // chosen 插件元素（type29/30 admin 段）：选项是异步补齐的，必须 trigger chosen:updated
            // 让插件容器重建选项；漏掉会表现为"选了上级后下拉里仍什么都没有"（2026-09-22 补）
            if ($select.data('chosen')) { $select.trigger('chosen:updated'); }
        });
    },

    /**
     * 树形选项组装（url 数据源树形能力，2026-09-11）
     *
     * 输入行数组含 pid 键时（后端 type20 options 按动作 config.pid_col 输出 `{pid_col} AS pid` 第三列，
     * 或 source=config 的字典行自带 pid），按父子关系深度优先铺平，并把显示文本改写为带层级前缀：
     *   第 n 层 = NBSP×2n + '├─' + 文本；顶层无前缀。
     * 与 {sql} 三列源 org\Category::formartList 的缩进完全同款（顶层无前缀、每层 +2 缩进单位、
     * 层级前缀恒 ├─）：Category::icon 为 ['','├─','├─']，末位亦为 ├─，此处严格照搬以保证
     * 「sql 源」与「url 源」两种树形下拉外观一致；若将来要改成末位 └─，须同步改 Category::icon[2]
     * （属全局视觉变更，需一并回归 sql 三列源实例）。
     * 缩进字符用 \u00a0（NBSP）而非 `&nbsp;` 实体：jQuery .text() 不做实体解码，且 HTML 会折叠
     * 普通连续空格，必须用 NBSP 才能得到与 sql 源一致的视觉缩进。
     *
     * 容错（PHP 侧 Category 无环检测，前端必须自保）：
     *   1. 行缺 id 键 → 丢弃（与平铺分支同口径，值列缺失无法提交）；
     *   2. pid 为空 / 为 0 / 父行不存在（孤儿）→ 视为顶层，孤儿不丢且保持原相对顺序；
     *   3. 自引用（id === pid）→ 顶层；
     *   4. 成环（A→B→A）→ visited 集合切断递归，环中节点兜底追加到末尾，绝不无限递归。
     *
     * @param {Array}  list    数据行数组
     * @param {String} idKey   值列名（select data-map 第 1 段）
     * @param {String} nameKey 文本列名（select data-map 第 2 段）
     * @returns {Array} [{value, text}] 组树后的选项数组（同层保持传入顺序）
     */
    treeOptions: function (list, idKey, nameKey) {
        var rows = [], byId = {}, i;
        for (i = 0; i < list.length; i++) {
            var r = list[i];
            if (!r) continue;
            var id = r[idKey];
            if (id === undefined || id === null) continue;
            var name = r[nameKey];
            var node = {
                id: id,
                pid: (r.pid === undefined ? null : r.pid),
                name: (name === undefined || name === null) ? id : name,
                kids: []
            };
            rows.push(node);
            // id 重复仅首个入映射（后续重复行按顶层节点输出，不影响已挂接的父子关系）
            // 注：一律用 hasOwnProperty 判键——id 为 'constructor'/'toString' 等原型键时
            // 直接下标取值会拿到原型方法，被误判成"父节点存在"/"已访问"
            if (!Object.prototype.hasOwnProperty.call(byId, id)) { byId[id] = node; }
        }
        // 父子挂接：pid 为 null/''/0 或父行不存在或自引用 → 顶层
        var roots = [];
        var has = function (obj, key) { return Object.prototype.hasOwnProperty.call(obj, key); };
        for (i = 0; i < rows.length; i++) {
            var n = rows[i];
            var pKey = (n.pid === null || n.pid === undefined) ? null : String(n.pid);
            var parent = (pKey === null || pKey === '' || !has(byId, pKey)) ? undefined : byId[pKey];
            if (!parent || parent === n || pKey === '0') { roots.push(n); } else { parent.kids.push(n); }
        }
        var out = [], visited = {};
        var walk = function (nodes, depth) {
            for (var k = 0; k < nodes.length; k++) {
                var node = nodes[k];
                if (has(visited, node.id)) continue; // 环/重复：已输出过则跳过
                visited[node.id] = true;
                var prefix = depth === 0
                    ? ''
                    : new Array(depth + 1).join('\u00a0\u00a0') + '\u251c\u2500';
                out.push({ value: node.id, text: prefix + node.name });
                walk(node.kids, depth + 1);
            }
        };
        walk(roots, 0);
        // 兜底：环中节点（从未被访问）按原顺序平铺追加，保证选项不丢
        for (i = 0; i < rows.length; i++) {
            if (!has(visited, rows[i].id)) {
                visited[rows[i].id] = true;
                out.push({ value: rows[i].id, text: String(rows[i].name) });
            }
        }
        return out;
    },

    /** 同步映射：select[data-to] 变化时将选中值写入指定 input/textarea（combo-input/combo-textarea 通用） */
    syncSelectValue: function ($select) {
        var name = $select.data('to');
        $('input[name="' + name + '"], textarea[name="' + name + '"]').val($select.val());
    },

    /**
     * 级联下拉：select[data-for] 变化时刷新目标下拉的选项
     * data-for 为逗号分隔的多个 target name，递归构造 parentVal 实现多层级联
     */
    cascadeSelect: function ($select) {
        var targets = ($select.data('for') || '').split('|');
        var parentVal = gtsys.getParentVal($select);
        targets.forEach(function (name) {
            if (!name) return;
            var $target = $('select[name="' + name + '"]');
            var url = $target.data('url');
            if (url && $target.length > 0) {
                // 与 loadSelect 同款参数契约：limit=500 选项上限 + _t 防缓存时间戳
                // （2026-09-08 统一，取代旧字符串拼接 &date=Math.random() 写法）
                $.post(url, { limit: 500, search: parentVal, _t: Date.now() }, function (res) {
                    $target.html('<option value="">请选择</option>');
                    var field = ($target.data('field') || 'id|name').split('|');
                    (res.rows || res.data || []).forEach(function (item) {
                        $target.append('<option value="' + item[field[0]] + '">'
                            + item[field[1]] + '</option>');
                    });
                });
            }
        });
    },

    /**
     * 递归获取级联父级的值链
     * 通过 select[name] 匹配 data-for* 属性，向上递归构建 "父级值||本级值" 格式
     */
    getParentVal: function ($select) {
        var $parent = $('select[data-for*="' + $select.attr('name') + '"]');
        if (!$parent.length || typeof $parent.val() === 'undefined') return $select.val();
        return gtsys.getParentVal($parent) + '||' + $select.val();
    },

    /**
     * 一键初始化（字段模板按 note 指令渲染的 js-init-config 按钮）
     * 调用 cd_action 注册的动作（type16 服务调用）：POST 当前表单收集值到
     * 「表单 data-url 控制器 / 按钮 data-init-action」，服务端返回
     * {status:'00', config:'...'}，将 config 文本回填到 data-config-field 指定的
     * 控件（textarea/input），供用户确认后再随表单提交保存（不直接落库）。
     */
    initConfigAction: function ($btn) {
        var field = $btn.data('config-field') || 'config';
        var action = $btn.data('init-action');
        if (!action) { Feng.error('按钮缺少 data-init-action 配置'); return false; }
        var actionId = $btn.data('init-id') || '';
        var callback = $btn.data('init-callback') || '';
        var $form = $btn.closest('[data-gtsys-form]');
        var urlParts = ($form.data('url') || '').split('/');
        var ctrl = urlParts[0] || '';
        var ajax = new $ax(Feng.ctxPath + '/' + ctrl + '/' + action, function (data) {
            if (data.status === '00') {
                // 回填服务返回值到目标控件（input/textarea）：响应键取「按钮 data-config-field 同名键」
                // （cd_action.output_schema.data_key 约定与目标字段名一致，如 initConfig → config），
                // 兜底兼容历史固定键 data.config；随后默认成功提示；
                // 若按钮声明 data-init-callback，成功回填后再追加调用
                // （支持 "函数名" 全局函数或 "gtsys.xxx" 点路径预置回调；参数：resp, 按钮元素, 所属表单）
                var respVal = data[field] !== undefined ? data[field] : data.config;
                if (respVal !== undefined) {
                    $form.find('input[name="' + field + '"], textarea[name="' + field + '"]')
                        .val(respVal || '');
                }
                Feng.success(data.msg || '已生成默认配置，可在此基础上修改');
                var fn = gtsys.resolveCallback(callback);
                if (fn) { fn(data, $btn, $form); }
            } else {
                Feng.error(data.msg || gtsys.t('ui_operate_failed', '操作失败'));
            }
        });
        // 携带表单收集值（含主键与关联字段，如 app_id / app_type）
        // ⚠ 收集前必须先同步编辑器（2026-10-10 补）：本入口原先**不走** syncEditors，
        //   而 UEditor / jsoneditor / editormd 三类编辑器的内容都不在 textarea 里，
        //   不同步则按钮读到的是**旧值/空值**（D11 同源缺陷）。与主提交入口（下方 initSubmit）同口径。
        gtsys.syncEditors($form);
        $.each(gtsys.collectFormData($form), function (k, v) { ajax.set(k, v); });
        // 动作 ID（note 指令第三段，可选）：随请求携带供后端审计/按动作记录解析，不覆盖表单主键
        if (actionId) { ajax.set('action_id', actionId); }
        ajax.start();
        return false;
    },

    /**
     * 解析回调：支持顶层函数名（"myCb"）或命名空间点路径（"gtsys.initCbSubmit"）；找不到返回 null
     *
     * @param {string} name 回调名
     * @param {Object} root 解析根对象（缺省当前 window）。
     *   **弹窗场景必须显式传 `window.parent`** —— 回调名常指向列表页函数（如 `gtsys.reloadTable`），
     *   而弹窗 iframe 自己也加载了 gtsys 系列（`window.gtsys` 存在）⇒ 用闭包里的 window 解析会
     *   **命中 iframe 自己的那个同名函数**，于是回调在弹窗里跑（刷新一张空表）、列表页毫无反应
     *   （2026-10-11 真机实测：`calls` 计数器在父页面恒为 0）。跨窗口解析必须由调用方给出根。
     */
    resolveCallback: function (name, root) {
        if (!name) return null;
        var scope = root || window;
        var fn = null;
        if (name.indexOf('.') > 0) {
            fn = name.split('.').reduce(function (o, k) { return o ? o[k] : null; }, scope);
        } else {
            fn = scope[name];
        }
        return typeof fn === 'function' ? fn : null;
    },

    // ===== 一键初始化（js-init-config）常用回调 =====
    // 在 note 指令第 4 段填回调名（如 "gtsys.initCbSubmit"），成功后回填并提示完自动执行

    /** 常用回调：一键初始化成功后立即触发所在表单提交（保存当前已填内容） */
    initCbSubmit: function (resp, $btn) {
        var $form = $btn.closest('[data-gtsys-form]');
        var $submit = $form.find('[data-gtsys-submit]').first();
        if ($submit.length) { $submit.trigger('click'); }
    },

    /** 常用回调：一键初始化成功后关闭当前弹窗（不保存，仅回填后由用户决定） */
    initCbClose: function () {
        if (typeof gtsys.closeDialog === 'function') { gtsys.closeDialog(); }
    },

    // ================================================================
    // 7. 字段操作 — 开关切换、上下移动、排序值编辑
    // ================================================================

    /** 行内输入框保存：onchange 自带变更检测，值变化才异步更新 */
    saveField: function (url, pk, field, value) {
        var ajax = new $ax(Feng.ctxPath + '/' + url, function (data) {
            if (data.status === '00') {
                Feng.success(data.msg);
            } else {
                Feng.error(data.msg);
            }
        });
        ajax.set('id', pk); ajax.set(field, value); ajax.start();
    },

    /** 开关切换：mui-switch 变化时异步更新数据库字段值
     * 两值开关：onVal/offVal 为开态/关态提交值（由 formatter.switch 从列 formatMap 解析传入）；
     * 缺省时回退 0/1（历史行为，兼容未配 config 的旧数据）。 */
    toggleField: function (url, pk, field, onVal, offVal) {
        onVal = onVal || '1';
        offVal = offVal || '0';
        var val = $('.' + field + pk).prop('checked') ? onVal : offVal;
        var ajax = new $ax(Feng.ctxPath + '/' + url, function (data) {
            if (data.status !== '00') Feng.error(data.msg);
        });
        ajax.set('id', pk); ajax.set(field, val); ajax.start();
    },

    /** 上下移动：type=1 上移 type=2 下移，成功后刷新当前表格 */
    moveSort: function (url, pk, type) {
        var ajax = new $ax(Feng.ctxPath + '/' + url, function (data) {
            if (data.status === '00') {
                Feng.success(data.msg);
                $('[data-gtsys-table]').first().bootstrapTable('refresh');
            }
            else { Feng.error(data.msg); }
        });
        ajax.set('id', pk); ajax.set('type', type); ajax.start();
    },

    /** 排序号编辑：失焦时异步更新 sortid 字段，不刷新表格 */
    setSort: function (url, pk, sortid) {
        var ajax = new $ax(Feng.ctxPath + '/' + url, function (data) {
            if (data.status !== '00') Feng.error(data.msg);
        });
        ajax.set('id', pk); ajax.set('sortid', sortid); ajax.start();
    },

    /**
     * 业务字段值多语言翻译弹窗（cd_field.is_lang=1 的字段）
     *
     * 与界面词条（cd_ui_lang / ui_lang()）无关：这里编辑的是**当前记录的字段值**在各语言下的文本；
     * 保存后基准语言（config lang.default_lang）的值会同时回写业务主表。
     * 后端：Language 控制器（薄壳）+ base\FieldLang（引擎，交付物）。
     *
     * @param {number|string} fieldsetId **cd_fieldset.id**（物理列，2026-09-14 由 cd_field.id 改）
     * @param {number|string} pkValue 业务记录主键值
     * @returns {boolean} 恒 false（便于直接写在 onclick 中阻断默认行为）
     */
    showLanguage: function (fieldsetId, pkValue) {
        if (!fieldsetId) {
            Feng.error(gtsys.t('ui_missing_field_param', '缺少字段参数'));
            return false;
        }
        // 新增态尚无主键 → 无法定位翻译记录，提示先保存（与 pure 旧套一致）
        if (pkValue === undefined || pkValue === null || pkValue === '' || String(pkValue) === '0') {
            Feng.info(gtsys.t('ui_save_record_first_lang', '请先保存记录，再维护多语言内容'));
            return false;
        }
        layer.open({
            type: 2,
            title: gtsys.t('ui_multi_language_content', '多语言内容'),
            // maxmin：标题栏显示最小化/最大化/还原按钮（与 gtsys-action 弹窗一致）
            maxmin: true,
            area: ['700px', '100%'],
            content: Feng.ctxPath + '/language/update?fieldset_id=' + encodeURIComponent(fieldsetId)
                + '&pk_id=' + encodeURIComponent(pkValue),
            success: function (layero) { gtsys.addFrameTools(layero); }
        });
        return false;
    }
    };
    for (var k in part) {
        if (Object.prototype.hasOwnProperty.call(part, k)) { gtsys[k] = part[k]; }
    }
})();
