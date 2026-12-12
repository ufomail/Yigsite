/**
 * gtsys 通用交互引擎 · 列表列 formatter（行渲染控件集合）
 *
 * 2026-09-08 由原 public/admin/js/gtsys.js 按依赖组拆分（方法文本零改动，仅改包装：
 * 方法挂到全局 gtsys 命名空间；模块间经 gtsys.xxx 运行期调用，加载顺序见
 * app/sys/view/common/_container.html —— 需在 gtsys-core.js 之后加载）。
 */
/* 依赖：gtsys-core.js 先行（window.gtsys 已存在） */
(function () {
    var part = {

    // ================================================================
    // 3. Column formatter 集合 — 配合 data-columns 中的 formatter 字符串使用
    // 每个 formatter 的 this 指向列定义，可读取 formatUrl/formatMap/formatPk 等自定义属性
    // ================================================================

    formatter: {

/** select 行内下拉框：值变更时通过 gtsys.saveField 异步更新 */
        select: function (value, row, index) {
            var c = this;
            // 行级可见条件（updateField 动作 visible_rule）：不满足的行回退只读文本，不渲染编辑控件
            if (c.editRule && !gtsys.visibleRuleMatch(row, c.editRule)) return gtsys.readonlyCell(c, value);
            // 无行内编辑提交 URL（列被 select 形态等剥离 formatUrl）：回退只读展示文本，
            // 绝不渲染会向 'undefined' 地址提交的编辑控件（同 popup formatter 未配源只读约定）
            if (!c.formatUrl) return gtsys.readonlyCell(c, value);
            var f = c.formatField || c.field;
            var pk = row[c.formatPk || 'id'];
            // 选项来源与 label/badge 同口径（2026-10-10 修复）：列静态 formatMap 优先，
            // **没有静态字典时回退读运行期 window.FMTMAP[field]**。
            // 漏这条的后果（用户实测反馈「控件类型没有下拉项」）：`cd_field.config` 是 `@meta:<key>`
            // 形态的字段（运行期数据源，生成期拿不到静态字典），列定义里 formatMap 为空 →
            // 下拉只剩一个「请选择」，编辑控件形同虚设（字段管理页的「控件类型/所属字段集/数据源连接」
            // 等列即此形态；页面已注入 FMTMAP['type'] 45 项却没人读）。
            var m = c.formatMap;
            if (!m || !Object.keys(m).length) {
                m = (window.FMTMAP && window.FMTMAP[c.field]) || {};
            }
            var opts = ['<option value="">请选择</option>'];
            // 未命中字典的当前值必须**自成一项并选中**（2026-10-10 修 D6/L7）：
            // 只读形态 label/badge 遇到 map 里没有的值会**回落显示原值**（`m[v] !== undefined ? m[v] : v`），
            // 而本 select 原先只渲染 map 内的项 ⇒ 值为「未命中」时没有任何 option 被 selected，
            // 控件回落到「请选择」占位，用户看到"没选"却仍可编辑 —— 一旦误存，原值即被静默丢弃。
            // 处置：补一项 `<值>（未在选项内）` 并 selected，与只读形态口径一致，
            // 也让用户看得见"当前是个字典外的值"。
            var hit = (value === null || value === undefined || value === '') ? true : (m[value] !== undefined);
            if (!hit) {
                opts.push('<option value="' + gtsys.escapeAttr(value) + '" selected>'
                    + gtsys.escapeAttr(value) + '（未在选项内）</option>');
            }
            for (var k in m) {
                if (m.hasOwnProperty(k)) {
                    opts.push('<option value="' + k + '"' + (value == k ? ' selected' : '') + '>' + m[k] + '</option>');
                }
            }
            return '<select class="form-control input-sm" '
                + 'onchange="gtsys.saveField(\'' + c.formatUrl + '\',' + gtsys.jsStr(pk) + ',\'' + f + '\',this.value)">'
                + opts.join('') + '</select>';
        },

        /** input 行内输入框：值变更失焦时通过 gtsys.saveField 异步更新 */
        input: function (value, row, index) {
            var c = this;
            // 行级可见条件（updateField 动作 visible_rule）：不满足的行回退只读文本，不渲染编辑控件
            if (c.editRule && !gtsys.visibleRuleMatch(row, c.editRule)) return gtsys.readonlyCell(c, value);
            // 无行内编辑提交 URL（列被 select 形态等剥离 formatUrl）：回退只读展示（同上）
            if (!c.formatUrl) return gtsys.readonlyCell(c, value);
            var f = c.formatField || c.field;
            var pk = row[c.formatPk || 'id'];
            // 值渲染只把 null/undefined 当空（2026-10-19 修）：旧写法 `value || ''` 会把**数字 0**
            // 判成空串 ⇒ 行内编辑列的值看起来"丢了"（实测 `admin/Imagetemplate` 的「排序」列：
            // 库内 sortid=0，界面上却是一个空输入框；点进去不填也算"未修改"，极易被误读成脏数据）。
            // 注意：整型列经模型返回的是 number 0，字符串 '0' 本就为真值、不受影响。
            var shown = (value === null || value === undefined) ? '' : String(value);
            // 转义（2026-10-20 修）：原实现把原值直接拼进 `value="…"`，值里只要有一个双引号
            // （典型：JSON 字段，如 `{"vinCode":"A"}`）HTML 属性就会在那里提前闭合 ⇒
            // 输入框里只显示 `{`，看着像"值丢了"（实测 Interop.Api 的「试调入参」列行内编辑）。
            // escapeAttr 是 core 里给属性用的统一实现（& < > " '），与同文件其它落属性的地方同源。
            return '<input type="text" class="form-control input-sm" value="' + gtsys.escapeAttr(shown) + '" '
                + 'onchange="gtsys.saveField(\'' + c.formatUrl + '\',' + gtsys.jsStr(pk) + ',\'' + f + '\',this.value)">';
        },

        /** mui-switch 开关：两值切换（开态/关态值由列 formatMap 决定），通过 gtsys.toggleField 异步更新数据库
         * formatMap 由 ViewGenerator 将字段 config「名称|值,名称|值」解析后随列定义传入，
         * 首个键为开态值、次键为关态值；无 formatMap 时回退 0/1（历史行为，兼容未配 config 的旧数据）。
         * 注意：formatMap 的键为纯数字字符串（如 {"1":"启用","0":"禁用"}）时，JS 的 Object.keys
         * 按规范对数字样键恒作数值升序（"0" 总排在 "1" 前），会打乱 config「启用|1,禁用|0」的
         * 书写顺序，导致开态值被误判为 "0"——数据为启用(1) 时不带 checked 显示成关闭、点击切换
         * 提交值亦颠倒。故对 0/1 双态开关显式固定 1=开、0=关（与无 formatMap 的 0/1 回退约定一致）；
         * 非 0/1 取值（如 Y/N 等字符串键）不受该规则影响，仍按 Object.keys 的插入顺序取首键为开态。 */
        switch: function (value, row, index) {
            var c = this;
            // 行级可见条件（updateField 动作 visible_rule）：不满足的行回退只读文本，不渲染开关控件
            if (c.editRule && !gtsys.visibleRuleMatch(row, c.editRule)) return gtsys.readonlyCell(c, value);
            // 无行内编辑提交 URL（列被 select 形态等剥离 formatUrl）：回退只读展示（同上）
            if (!c.formatUrl) return gtsys.readonlyCell(c, value);
            var f = c.formatField || c.field;
            var pk = row[c.formatPk || 'id'];
            var keys = c.formatMap ? Object.keys(c.formatMap) : [];
            var onVal, offVal;
            if (keys.length > 0) {
                if (keys.indexOf('1') !== -1 && keys.indexOf('0') !== -1) {
                    // 0/1 双态开关：Object.keys 数字键升序导致 keys[0] 恒为 "0"，显式固定 1=开、0=关
                    onVal  = '1';
                    offVal = '0';
                } else {
                    // 非 0/1 取值：对象键非整数样，Object.keys 保留 config 书写顺序（首键为开态）
                    onVal  = keys[0];
                    offVal = keys[1];
                }
            } else {
                onVal  = '1';
                offVal = '0';
            }
            // 状态词（2026-11-20）：颜色不是唯一编码 —— 滑块位置（左/右）本身已构成第二编码；
            // 文案以 title / aria-label 补齐给读屏与悬停，不占行内宽度（实测可见文字会把
            // 72px 的状态列挤成两行、把行高撑回 47px，与行高收口目标冲突）。
            // 文案优先取 cd_field.config 的映射（如「显示/隐藏」），缺省「启用/禁用」。
            var onText = (c.formatMap && c.formatMap[onVal]) || '启用';
            var offText = (c.formatMap && c.formatMap[offVal]) || '禁用';
            var isOn = String(value) === String(onVal);
            var stateText = gtsys.escapeAttr(isOn ? onText : offText);
            return '<input class="mui-switch mui-switch-animbg ' + f + pk + '" type="checkbox" '
                + (isOn ? 'checked' : '')
                + ' title="' + stateText + '" aria-label="' + stateText + '"'
                + ' onclick="gtsys.toggleField(\'' + c.formatUrl + '\',' + gtsys.jsStr(pk) + ',\'' + f
                + '\',\'' + onVal + '\',\'' + offVal + '\')">';
        },

        /** 值映射：根据 formatMap 将原始值替换为显示文本（如 0→禁用 1→启用） */
        map: function (value, row, index) {
            var m = this.formatMap || {};
            return m[value] !== undefined ? m[value] : value;
        },

        /** 上下排序箭头：点击调用 gtsys.moveSort，type=1 上移 type=2 下移 */
        arrow: function (value, row, index) {
            var c = this;
            // 行级可见条件（updateField 动作 visible_rule）：不满足的行不渲染排序箭头（如系统行禁排）
            if (c.editRule && !gtsys.visibleRuleMatch(row, c.editRule)) return '';
            // 无行内编辑提交 URL（列被 select 形态等剥离 formatUrl）：箭头无提交目标，整格留空
            if (!c.formatUrl) return '';
            var pk = row[c.formatPk || 'id'];
            return '<i class="fa fa-long-arrow-up" style="cursor:pointer" '
                + 'onclick="gtsys.moveSort(\'' + c.formatUrl + '\',' + gtsys.jsStr(pk) + ',1)"></i>&nbsp;'
                + '<i class="fa fa-long-arrow-down" style="cursor:pointer" '
                + 'onclick="gtsys.moveSort(\'' + c.formatUrl + '\',' + gtsys.jsStr(pk) + ',2)"></i>';
        },

        /** 排序号编辑框：失焦时调用 gtsys.setSort 更新排序值 */
        sort: function (value, row, index) {
            var c = this;
            // 行级可见条件（updateField 动作 visible_rule）：不满足的行回退只读文本，不渲染排序输入框
            if (c.editRule && !gtsys.visibleRuleMatch(row, c.editRule)) return value;
            // 无行内编辑提交 URL（列被 select 形态等剥离 formatUrl）：原值只读展示，不渲染输入框
            if (!c.formatUrl) return value;
            var pk = row[c.formatPk || 'id'];
            return '<input type="text" value="' + value + '" style="width:50px;'
                + 'border:1px solid #ddd;text-align:center" '
                + 'onblur="gtsys.setSort(\'' + c.formatUrl + '\',' + gtsys.jsStr(pk) + ',this.value)">';
        },

        /** 带样式的标签：formatMap 做值映射，formatCss 控制 Bootstrap label 样式。
         * 支持逗号分隔的多选值（如多选框存储 1,2 → 苹果,香蕉），逐个映射拼接。
         * SQL 数据源映射：ViewGenerator 在列表页注入 window.FMTMAP[field]（{sql} 运行时
         * 查询 id→name），优先级高于静态 formatMap，列无 formatMap 时亦可翻译关联名称。
         * 默认颜色为绿色 label-success（2026-09-05）：未配置 per-value 颜色的值统一显示绿标签，
         * formatCss 已配置颜色的值仍按配置渲染。 */
        label: function (value, row, index) {
            var m = this.formatMap || {}, css = this.formatCss || {};
            var sm = (window.FMTMAP && window.FMTMAP[this.field]) || {};
            // 空值先查映射：字段值为空（NULL/空串）时，值本身就是**合法的映射键**
            //（典型：cd_field.connect 空值 = 跟随本表连接；ViewGenerator 注入的 FMTMAP 里
            // 键 `''` 即"跟随本表连接（默认）"）。原实现直接 return '' 会把这些空键映射吞掉，
            // 实测「字段管理」列表的「数据源连接」整列空白（2026-10-10 用户反馈）。
            // 无映射的空值仍返回空串（老行为不变，未配映射的空列不会凭空出现标签）。
            if (value === null || value === undefined || value === '') {
                var em = m[''] !== undefined ? m[''] : (sm[''] !== undefined ? sm[''] : undefined);
                // 2026-11-18 真机评审 R1-29：无映射的空值原来返回空串，列表里就出现
                // "有的显示 - 、有的留白"两套空值；统一成浅色 em dash（不抢注意力、也表明"确实没有"）。
                return em === undefined
                    ? '<span class="text-muted">—</span>'
                    : (css['']
                        ? '<span class="label ' + css[''] + '">' + em + '</span>'
                        : '<span class="gtsys-plain">' + em + '</span>');
            }
            // 2026-11-19 抽检：同名标签去重。用户角色关联表里同一用户可能有两条
            // 同名角色（不同 role_id），原实现逐个值渲染 → 列表出现「超级管理员 超级管理员」。
            // 口径：映射后的显示名相同只保留一次；不同名照常并排。
            var seenName = {};
            return String(value).split(',').map(function (v) {
                v = v.trim();
                // 外键列存 0（= 未选）且没有映射时同样显示 em dash，别把 0 当名字显示出来
                // （评审原话："逝者详情里 安葬墓位: 0，看着像个真墓位编号"）
                if (v === '0' && m[v] === undefined && sm[v] === undefined) {
                    return '<span class="text-muted">—</span>';
                }
                var name = m[v] !== undefined ? m[v] : (sm[v] !== undefined ? sm[v] : v);
                if (seenName[name]) { return ''; }
                seenName[name] = 1;
                // 2026-11-19：有关联值但**没有显式配色**的列（外键、纯 FMTMAP 映射）
                // 不再套默认蓝色 label —— 一行里客户/宠物/工单/格位全是同色蓝块，
                // 主次不分、状态色也被淹没。有显式配色（config 第三段/defaultCss）的
                // 状态/枚举列仍走 label 彩色标签。
                if (!css[v]) {
                    return '<span class="gtsys-plain">' + name + '</span>';
                }
                return '<span class="label ' + css[v] + '">' + name + '</span>';
            }).filter(function (s) { return s !== ''; }).join(' ');
        },

        /**
         * 操作按钮组：根据 actions 数组动态生成多个操作按钮
         * 按钮属性包含 data-action/url/title/confirm/row-id，\n         * 生成后通过 setTimeout 延迟绑定点击事件（确保渲染完成再绑定）\n         */
        actions: function (value, row, index) {
            var c = this, html = '';
            // 行主键：兼容两代操作列定义 ——
            // 旧版操作列 field=主键字段（value 即主键值）；新版 field='_actions' 占位名 + formatPk 声明主键
            // （避免操作列与主键数据列 field 重复，导致主键列表头无法点击排序）。
            // 这里 value 优先（旧版），否则从 row[formatPk] 取值（新版）。
            var pk = value !== undefined && value !== null ? value : row[c.formatPk || 'id'];
            var list = c.actions || [];
            // PHP json_encode 关联数组可能输出为对象（如 {"2":{...},"3":{...}}），统一转数组
            if (!Array.isArray(list)) {
                list = Object.keys(list).map(function (k) { return list[k]; });
            }
            // visible_rule 行级显隐（ViewGenerator 输出到按钮项 visibleRule）：
            // 行数据不满足条件的按钮不渲染（如 is_sys=1 的系统行隐藏修改/删除、link 菜单行隐藏字段/动作管理）
            var shown = [];
            for (var i = 0; i < list.length; i++) {
                if (!list[i].visibleRule || gtsys.visibleRuleMatch(row, list[i].visibleRule)) {
                    shown.push(list[i]);
                }
            }
            if (!shown.length) return '';   // 本行无任何可见按钮：整格留空
            // 行内动作收敛（2026-11-12，采用方案 §3 变化 3 / G2）：
            // >3 个可见动作时平铺前 2 个，其余收进「⋯」浮层 —— 操作列不再被 5~7 个按钮撑宽。
            // ≤3 个走原路径，产物与行为逐字节不变（多数页面零变化）。
            if (shown.length > 3) {
                return gtsys.formatter.renderRowActionsMore(shown, row, pk);
            }
            // 按钮组容器 nowrap：操作按钮宽度由列定义预留（ViewGenerator 按按钮文字估算 width），
            // 容器内禁止折行作为兜底，避免多按钮操作列（如打开字段列表/动作列表）挤压换行
            html += '<span style="white-space:nowrap;">';
            for (var j = 0; j < shown.length; j++) {
                var a = shown[j];
                // 行按钮 URL 占位解析（2026-09-14）：生成器把 cd_action.jump 原样输出
                // （如应用管理「跳转应用」jump=`{entry_url}`，入口地址随行的 app_type/app_dir 变化），
                // 此处按当前行数据替换 {pk}/{行字段}；仍含未解析占位说明该行缺目标列
                // （如 cli 应用无 HTTP 入口）→ 该按钮不渲染，避免点开 404 地址
                var aUrl = gtsys.fillRowUrl(a.url, row, pk);
                if (gtsys.hasUnfilledPlaceholder(aUrl)) continue;
                // 行内分组下拉项（生成器按 cd_action.group_name 聚合输出 group 键，2026-09-09）：
                // 渲染"组名 + caret"按钮，点击弹出 body 浮层菜单（规避 bootstrap-table
                // fixed 滚动容器 overflow 对下拉的裁剪）。组数据写入 gtsys.__rg 注册表
                // （键=行主键+组名），onclick 读取；组内成员行级可见规则在此求值，
                // 全隐藏则该组整体不渲染。
                if (a.group) {
                    var rgItems = a.group.items || [];
                    var rgVis = [];
                    for (var gi = 0; gi < rgItems.length; gi++) {
                        var gm = rgItems[gi];
                        if (!gm.visibleRule || gtsys.visibleRuleMatch(row, gm.visibleRule)) {
                            // 组内项 URL 占位与平铺按钮同契约：渲染期按行数据解析后再入注册表
                            // （rowGroupToggle 点击时直接取用 url，不再有行上下文）
                            var gmUrl = gtsys.fillRowUrl(gm.url, row, pk);
                            if (gtsys.hasUnfilledPlaceholder(gmUrl)) continue;
                            rgVis.push($.extend({}, gm, { url: gmUrl }));
                        }
                    }
                    if (!rgVis.length) continue;
                    gtsys.__rg = gtsys.__rg || {};
                    gtsys.__rg['p:' + pk + '|n:' + a.group.name] = rgVis;
                    // 组按钮固定中性色（2026-11-20 UI 一致性）：原实现取组内首成员的 css，
                    // 于是「更多」组首成员是「删除」时整组被染成危险红 —— 红色在全局只表示破坏性操作，
                    // 一个只是展开菜单的按钮用红底，用户会误以为点下去就删。组是"次要操作集合"，
                    // 统一 btn-default；组内含危险动作时由浮层项自身的颜色表达（浮层暂不着色）。
                    var rgCss = 'btn-default';
                    var rgStyle = rgVis[0].style ? ' style="' + rgVis[0].style + '"' : '';
                    html += '<button type="button" class="btn btn-xs ' + rgCss + ' gtsys-rg-toggle" '
                        + rgStyle
                        + ' title="' + a.group.name + '"'
                        + ' data-rgpk="' + pk + '" data-rgn="' + a.group.name + '"'
                        // 源菜单 id（2026-09-18）：分组触发按钮同样自描述归属（取组内首成员的值）
                        + (rgVis[0].menuId ? ' data-menu-id="' + rgVis[0].menuId + '"' : '')
                        + ' onclick="gtsys.rowGroupToggle(this)">' + a.group.name
                        + ' <span class="caret"></span></button>&nbsp;';
                    continue;
                }
                // label_color 背景色：ViewGenerator 把颜色编码进 a.style（如 background-color:#e4393c），
                // 有则作为内联样式输出，覆盖默认按钮颜色
                html += '<button type="button" class="btn btn-xs ' + gtsys.formatRowCss(a.css, a.typename) + '" '
                    + (a.style ? ' style="' + a.style + '"' : '')
                    // tooltip 悬浮提示：有配置才输出 title（与工具栏按钮 title 一致）
                    + (a.tooltip ? ' title="' + a.tooltip + '"' : '')
                    + ' data-action="' + (a.typename || '') + '" data-url="' + aUrl + '" '
                    + 'data-title="' + a.name + '" data-check="single" '
                    + 'data-confirm="' + (a.confirm || '') + '" data-row-id="' + pk + '"'
                    // 弹窗宽高：与工具栏按钮一样带 data-dialog-*，bindAction 读取后行内弹窗
                    // （修改/详情/导入/弹窗操作等）即可使用动作配置的 dialog_width/dialog_height
                    + ' data-dialog-width="' + (a.dialogWidth || '900px')
                    + '" data-dialog-height="' + (a.dialogHeight || '100%') + '"'
                    // 源菜单 id（2026-09-18）：生成器把动作所属菜单写进按钮项（a.menuId），
                    // 按钮自描述归属便于前端/调试；URL 上另带同名 query 供控制器读 get.src_menu_id
                    + (a.menuId ? ' data-menu-id="' + a.menuId + '"' : '')
                    // 成功回调 / 响应载荷键（2026-10-11）：生成器**仅在 cd_action.success_callback
                    // 与 output_schema.data_key 非空时**输出这两个键，故存量按钮产物逐字节不变
                    + (a.successCallback ? ' data-success-callback="' + a.successCallback + '"' : '')
                    + (a.responseKey ? ' data-response-key="' + a.responseKey + '"' : '')
                    + (a.param ? ' data-param="' + a.param + '"' : '') + '>'
                    + a.name + '</button>&nbsp;';
            }
            html += '</span>';
            // 延迟绑定，确保按钮已插入 DOM 再注册 click 事件
            setTimeout(function () {
                $('[data-row-id]').filter('[data-action]')
                    .each(function () { gtsys.bindAction($(this)); });
            }, 0);
            return html;
        },

        /**
         * 行内动作收敛：前二 + ⋯（2026-11-12，采用方案 §3 变化 3 / G2）
         *
         * 背景：用户管理一行 4 个按钮、菜单管理一行 7 个，操作列被撑到 300~400px，
         * 主字段被挤；规范要求行内 ≤2 常驻 + 其余进浮层。
         *
         * 实现：
         *   · 先把可见项归一化（URL 按行解析；组内成员先过滤再解析）；
         *   · 前两项平铺（分组算一项），其余压平进「⋯」浮层 —— 复用 2026-09-09 的
         *     `rowGroupToggle` 浮层机制（body 级 fixed，规避表格 overflow 裁剪），
         *     注册表键用 `p:{pk}|n:__more`，与 `group_name` 分组不冲突；
         *   · 分组被压平时，成员名加「组名 ·」前缀，避免浮层里看不出归属。
         *
         * 只在 `shown.length > 3` 时走本路径（≤3 仍走原平铺渲染，行为与产物零变化）。
         *
         * @param {Array}  shown 已过行级 visibleRule 的动作项（可能含 group）
         * @param {Object} row   行数据
         * @param {string} pk    行主键
         * @returns {string}
         */
        renderRowActionsMore: function (shown, row, pk) {
            var entries = [];
            for (var i = 0; i < shown.length; i++) {
                var a = shown[i];
                if (a.group) {
                    var members = [];
                    var src = a.group.items || [];
                    for (var gi = 0; gi < src.length; gi++) {
                        var gm = src[gi];
                        if (gm.visibleRule && !gtsys.visibleRuleMatch(row, gm.visibleRule)) { continue; }
                        // 组内项 URL 与平铺按钮同契约：渲染期按行数据解析后再入注册表
                        var gu = gtsys.fillRowUrl(gm.url, row, pk);
                        if (gtsys.hasUnfilledPlaceholder(gu)) { continue; }
                        members.push($.extend({}, gm, { url: gu }));
                    }
                    if (members.length) {
                        entries.push({ kind: 'group', name: a.group.name, items: members });
                    }
                } else {
                    var u = gtsys.fillRowUrl(a.url, row, pk);
                    if (gtsys.hasUnfilledPlaceholder(u)) { continue; }
                    entries.push({ kind: 'action', a: a, url: u });
                }
            }
            if (!entries.length) { return ''; }

            var bindLater = function () {
                setTimeout(function () {
                    $('[data-row-id]').filter('[data-action]')
                        .each(function () { gtsys.bindAction($(this)); });
                }, 0);
            };

            // 过滤掉 URL 解析失败的项后可能不足 3 个（例如该行缺跳转目标列）——
            // 此时仍走平铺，避免 entries[1] 不存在时抛错。
            if (entries.length <= 3) {
                var flat = '<span style="white-space:nowrap;">';
                for (var fi = 0; fi < entries.length; fi++) {
                    flat += gtsys.formatter.rowEntryHtml(entries[fi], pk);
                }
                flat += '</span>';
                bindLater();
                return flat;
            }

            var html = '<span style="white-space:nowrap;">';
            html += gtsys.formatter.rowEntryHtml(entries[0], pk);
            html += gtsys.formatter.rowEntryHtml(entries[1], pk);

            // 其余压平进「⋯」：组内成员加「组名 ·」前缀，浮层里仍能看出归属
            var more = [];
            for (var k = 2; k < entries.length; k++) {
                var e = entries[k];
                if (e.kind === 'group') {
                    for (var m = 0; m < e.items.length; m++) {
                        more.push($.extend({}, e.items[m], { name: e.name + ' · ' + e.items[m].name }));
                    }
                } else {
                    more.push($.extend({}, e.a, { url: e.url }));
                }
            }
            gtsys.__rg = gtsys.__rg || {};
            gtsys.__rg['p:' + pk + '|n:__more'] = more;
            html += '<button type="button" class="btn btn-xs btn-default gtsys-row-more"'
                + ' title="更多操作" aria-label="更多操作"'
                + ' data-rgpk="' + pk + '" data-rgn="__more"'
                + ' onclick="gtsys.rowGroupToggle(this)">⋯</button>&nbsp;';
            html += '</span>';

            // 与平铺路径同一套延迟绑定（组按钮走 inline onclick，不需要绑）
            bindLater();
            return html;
        },

        /**
         * 单个行内条目 → 按钮 HTML（供「前二 + ⋯」路径的平铺部分使用）
         *
         * 分组条目会把成员写进 `gtsys.__rg` 注册表（键=行主键+组名），
         * 点击时由 `rowGroupToggle` 读取并渲染 body 浮层。
         *
         * @param {Object} entry {kind:'action', a, url} 或 {kind:'group', name, items}
         * @param {string} pk    行主键
         * @returns {string}
         */
        rowEntryHtml: function (entry, pk) {
            if (entry.kind === 'group') {
                var items = entry.items;
                gtsys.__rg = gtsys.__rg || {};
                gtsys.__rg['p:' + pk + '|n:' + entry.name] = items;
                // 与 renderRowActionsMore 同一口径：组按钮固定中性色，不继承组内首成员（同上）
                var rgCss = 'btn-default';
                var rgStyle = items[0].style ? ' style="' + items[0].style + '"' : '';
                return '<button type="button" class="btn btn-xs ' + rgCss + ' gtsys-rg-toggle" '
                    + rgStyle
                    + ' title="' + entry.name + '"'
                    + ' data-rgpk="' + pk + '" data-rgn="' + entry.name + '"'
                    + (items[0].menuId ? ' data-menu-id="' + items[0].menuId + '"' : '')
                    + ' onclick="gtsys.rowGroupToggle(this)">' + entry.name
                    + ' <span class="caret"></span></button>&nbsp;';
            }
            var a = entry.a;
            return '<button type="button" class="btn btn-xs ' + gtsys.formatRowCss(a.css, a.typename) + '" '
                + (a.style ? ' style="' + a.style + '"' : '')
                + (a.tooltip ? ' title="' + a.tooltip + '"' : '')
                + ' data-action="' + (a.typename || '') + '" data-url="' + entry.url + '" '
                + 'data-title="' + a.name + '" data-check="single" '
                + 'data-confirm="' + (a.confirm || '') + '" data-row-id="' + pk + '"'
                + ' data-dialog-width="' + (a.dialogWidth || '900px')
                + '" data-dialog-height="' + (a.dialogHeight || '100%') + '"'
                + (a.menuId ? ' data-menu-id="' + a.menuId + '"' : '')
                + (a.successCallback ? ' data-success-callback="' + a.successCallback + '"' : '')
                + (a.responseKey ? ' data-response-key="' + a.responseKey + '"' : '')
                + (a.param ? ' data-param="' + a.param + '"' : '') + '>'
                + a.name + '</button>&nbsp;';
        },

        /**
         * 排序箭头列：type22（arrow_sort）行按钮的**纯图标**渲染（2026-09-30）
         *
         * 与操作列的区别只在渲染形态：数据同源（生成器把行按钮按是否"位置控制"拆开，
         * 箭头项进 `_sortArrows` 列的 actions，其余进 `_actions`），分发也复用同一套
         * `data-action`/`data-url`/`data-row-id` 契约与 `gtsys.bindAction`（arrow_sort →
         * actionRowPost：POST {id} 后刷新列表），故**没有新增任何分发代码**。
         *
         * 图标按方向定（up=fa-long-arrow-up / down=fa-long-arrow-down，与 layadmin 侧
         * `partial/_button.php` 的 $gtSortArrow 同款）；tooltip = 动作名（上移/下移）。
         * 行级可见规则（visibleRule）与 URL 占位解析口径与 formatter.actions 完全一致：
         * 不满足的行不渲染图标，URL 仍含未解析占位（该行缺目标列）也不渲染。
         */
        sortArrows: function (value, row, index) {
            var c = this;
            var pk = value !== undefined && value !== null ? value : row[c.formatPk || 'id'];
            var list = c.actions || [];
            if (!Array.isArray(list)) {
                list = Object.keys(list).map(function (k) { return list[k]; });
            }
            var html = '';
            for (var i = 0; i < list.length; i++) {
                var a = list[i];
                if (a.visibleRule && !gtsys.visibleRuleMatch(row, a.visibleRule)) { continue; }
                var aUrl = gtsys.fillRowUrl(a.url, row, pk);
                if (gtsys.hasUnfilledPlaceholder(aUrl)) { continue; }
                var down = (a.direction === 'down');
                html += '<i class="fa ' + (down ? 'fa-long-arrow-down' : 'fa-long-arrow-up')
                    + ' gtsys-sort-arrow" style="cursor:pointer" title="' + (a.name || '') + '"'
                    + ' data-action="' + (a.typename || '') + '" data-url="' + aUrl + '"'
                    + ' data-title="' + (a.name || '') + '" data-check="single"'
                    + ' data-row-id="' + pk + '"'
                    + (a.confirm ? ' data-confirm="' + a.confirm + '"' : '')
                    + (a.menuId ? ' data-menu-id="' + a.menuId + '"' : '')
                    + '></i> ';
            }
            if (!html) { return ''; }
            // 延迟绑定（与 actions 同款）：排序图标与操作按钮共用 bindAction 的 click 绑定
            setTimeout(function () {
                $('[data-row-id]').filter('[data-action]')
                    .each(function () { gtsys.bindAction($(this)); });
            }, 0);
            return '<span style="white-space:nowrap;">' + html + '</span>';
        },

        /**
         * 数值增减控件（type21 inc_dec 寄生在目标数值列，2026-09-30）
         *
         * 用户口径："数值+ 和数值-，能不能做到对应的行编辑控件中……怎么设置元数据来指定在哪些数字型字段里加，
         * 而且这个 +- 能否设定每点一次的步长？" —— 形态 `[－] 输入框 [＋];`：
         *   · ± 按钮 = 该数值字段上配置的 inc_dec 动作（`cd_action.config.field` 决定"加在哪个数值列"，
         *     `config.step` 决定每次步长，`config.direction` 决定加减），点击走**既有分发**
         *     （data-action/url/row-id + gtsys.bindAction → actionRowPost → POST {id} → 刷新列表），
         *     服务端 `updateInc` 是 SQL 层原子自增且含 is_sys 保护 —— 前端不新造通道；
         *   · 输入框 = 该字段开启了行内编辑（列上 `editable`）时可直接改值（走 gtsys.saveField），
         *     未开启时框**只读**（只显示当前值 + 提示），避免"看着能输入其实存不进去"。
         * 步长是**生成期落码**（改 `config.step` 需 `gen business --force`），前端只负责显示：
         * 按钮上**只画 `+` / `−`**（2026-09-30 用户口径："按钮上只显示 +-，悬停才显示步长"），
         * 步长放进 `title` 悬停提示「每次 N」—— 单元格更干净，鼠标停一下就能确认当前步长。
         * 行级可见规则（每个 inc_dec 动作各自的 visibleRule）与 URL 占位解析口径与 formatter.actions 一致。
         *
         * **形态 = Bootstrap 3 输入框组合**（2026-09-30 用户口径："能不能把这一整个用 layui 或是 bootcss
         * 的输入框组合成整体？"）：外层 `.input-group.input-group-sm`（display:table）把
         * `[－] 输入框 [＋]` 拼成**一个整体控件**（两侧 `.input-group-btn` 按钮与中间输入框边框相连、
         * 高度一致），不再是三个散件。固定宽度 128px（与生成期给承载列留的宽度下限配套，见
         * `ViewColumnTrait` 的 ± 列宽下限），避免撑满整格或被单元格 overflow 裁掉。
         */
        incDec: function (value, row, index) {
            var c = this;
            // 行级可见条件（updateField 动作 editRule）：不满足的行回退只读文本
            if (c.editRule && !gtsys.visibleRuleMatch(row, c.editRule)) return gtsys.readonlyCell(c, value);
            var f = c.formatField || c.field;
            var pk = row[c.formatPk || 'id'];
            var list = c.incActions || [];
            if (!Array.isArray(list)) {
                list = Object.keys(list).map(function (k) { return list[k]; });
            }
            var shown = [];
            for (var i = 0; i < list.length; i++) {
                var a = list[i];
                if (a.visibleRule && !gtsys.visibleRuleMatch(row, a.visibleRule)) { continue; }
                if (gtsys.hasUnfilledPlaceholder(gtsys.fillRowUrl(a.url, row, pk))) { continue; }
                shown.push(a);
            }
            // 本行无可见的增减动作：整格回退只读展示（不渲染"点了没目标"的空控件）
            if (!shown.length) { return gtsys.readonlyCell(c, value); }

            // 输入框可编辑性判据用列上的 `editable`（**不是** formatUrl）：只要菜单有 updateField 动作，
            // 生成器会给**所有**列带上 formatUrl，用它判定会把"未开行内编辑"的列渲染成假输入框
            var editable = !!c.editable && !!c.formatUrl;
            var input = '<input type="text" class="form-control gtsys-incdec-input"'
                + ' style="text-align:center;padding:0 4px"'
                + ' value="' + (value === null || value === undefined ? '' : value) + '"'
                + (editable
                    ? ' onchange="gtsys.saveField(\'' + c.formatUrl + '\',' + gtsys.jsStr(pk) + ',\'' + f + '\',this.value)"'
                    : ' readonly title="该字段未开启行内编辑：可直接用两侧 ± 步进"')
                + '>';

            // 组合内按钮：用 .input-group-btn 包裹，去掉圆角由 Bootstrap 的相邻选择器接管（视觉连成一体）
            var mkBtn = function (a) {
                var step = parseInt(a.step || 1, 10) || 1;
                var isInc = (a.direction === 'inc');
                var aUrl = gtsys.fillRowUrl(a.url, row, pk);
                var tip = (a.name || (isInc ? '数值+' : '数值-')) + '（每次 ' + step + '）';
                return '<span class="input-group-btn">'
                    + '<button type="button" class="btn btn-default gtsys-incdec-btn"'
                    + (a.style ? ' style="' + a.style + '"' : '')
                    + ' title="' + tip + '"'
                    + ' data-action="' + (a.typename || '') + '" data-url="' + aUrl + '"'
                    + ' data-title="' + (a.name || '') + '" data-check="single" data-row-id="' + pk + '"'
                    + (a.confirm ? ' data-confirm="' + a.confirm + '"' : '')
                    + (a.menuId ? ' data-menu-id="' + a.menuId + '"' : '')
                    + '>' + (isInc ? '+' : '&minus;') + '</button></span>';
            };
            var decHtml = '', incHtml = '';
            for (var j = 0; j < shown.length; j++) {
                if (shown[j].direction === 'inc') { incHtml += mkBtn(shown[j]); } else { decHtml += mkBtn(shown[j]); }
            }
            // 延迟绑定（与 actions/sortArrows 同款）：± 按钮复用 bindAction 的 click 绑定
            setTimeout(function () {
                $('[data-row-id]').filter('[data-action]')
                    .each(function () { gtsys.bindAction($(this)); });
            }, 0);
            return '<div class="input-group input-group-sm gtsys-incdec" style="width:128px">'
                + decHtml + input + incHtml + '</div>';
        },

        /** badge 徽标：与 label 类似但使用 badge 样式，formatMap 做值映射。
         * 支持逗号分隔的多选值（如多选框存储 1,2 → 苹果,香蕉），逐个映射拼接。
         * SQL 数据源映射：ViewGenerator 在列表页注入 window.FMTMAP[field]（{sql} 运行时
         * 查询 id→name），优先级高于静态 formatMap，列无 formatMap 时亦可翻译关联名称。
         * 文字颜色自适应（2026-09-05）：内联背景时按背景亮度取黑白字——浅底深字、深底白字，
         * 避免 H+ 主题 .badge 深灰字在深色背景（默认色板/深色自定义色）上对比弱，
         * 也避免统一白字在用户浅色自定义背景上看不清。 */
        badge: function (value, row, index) {
            var m = this.formatMap || {};
            var sm = (window.FMTMAP && window.FMTMAP[this.field]) || {};
            // 空值先查映射（口径同 label，2026-10-10）：空串/NULL 本身可能是合法映射键
            // （如 cd_field.connect 空值 = 跟随本表连接），无映射才返回空
            var isEmpty = (value === null || value === undefined || value === '');
            if (isEmpty) {
                var em = m[''] !== undefined ? m[''] : (sm[''] !== undefined ? sm[''] : undefined);
                if (em === undefined) return '';
                value = '';
            }
            var bg = this.formatCss || {};
            // 感知亮度阈值 150（0-255）：>150 判浅底 → 深字；否则深底 → 白字。
            // 支持 #rgb/#rrggbb/rgb()/rgba()；无法识别（颜色名/hsl 等）返回 null → 不设文字色沿用继承
            var textColor = function (color) {
                var c = String(color).trim();
                var m3 = /^#([0-9a-f]{3})$/i.exec(c);
                var m6 = /^#([0-9a-f]{6})$/i.exec(c);
                var mrgba = /^rgba?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)/i.exec(c);
                var r, g, b;
                if (m6) {
                    r = parseInt(m6[1].substring(0, 2), 16);
                    g = parseInt(m6[1].substring(2, 4), 16);
                    b = parseInt(m6[1].substring(4, 6), 16);
                } else if (m3) {
                    r = parseInt(m3[1].charAt(0) + m3[1].charAt(0), 16);
                    g = parseInt(m3[1].charAt(1) + m3[1].charAt(1), 16);
                    b = parseInt(m3[1].charAt(2) + m3[1].charAt(2), 16);
                } else if (mrgba) {
                    r = parseInt(mrgba[1], 10);
                    g = parseInt(mrgba[2], 10);
                    b = parseInt(mrgba[3], 10);
                } else {
                    return null;
                }
                return (0.299 * r + 0.587 * g + 0.114 * b) > 150 ? '#333333' : '#ffffff';
            };
            // 2026-11-19 抽检：同名徽标去重（与 label 同口径）。
            // 用户角色关联表里同一用户可能有两条同名角色（不同 role_id），
            // 原实现逐个值渲染 → 列表出现「超级管理员 超级管理员」。
            var seenName = {};
            return String(value).split(',').map(function (v) {
                v = v.trim();
                var name = m[v] !== undefined ? m[v] : (sm[v] !== undefined ? sm[v] : v);
                if (seenName[name]) { return ''; }
                seenName[name] = 1;
                // 2026-11-19：无显式配色的 badge 列（外键多选等）输出纯文本，
                // 不再套 Bootstrap 默认灰底 badge，避免整行灰块/蓝块。
                if (!bg[v]) {
                    return '<span class="gtsys-plain">' + name + '</span>';
                }
                var style = 'background-color:' + bg[v];
                var tc = textColor(bg[v]);
                if (tc) style += (style ? ';' : '') + 'color:' + tc;
                return '<span class="badge"' + ' style="' + style + '"' + '>' + name + '</span>';
            }).filter(function (s) { return s !== ''; }).join(' ');
        },

        /** text 纯文本：恒等函数，确保 formatter 字符串可被 resolveColumnFormatters 正确解析 */
        text: function (value, row, index) {
            // 空值统一占位（2026-11-18 真机评审 P2-6）：此前有的列显示 `-`、有的留白、
            // 有的显示 `—`，同一张表三种空值。统一成浅色 em dash（与 label formatter 同口径）。
            if (value === null || value === undefined || value === '') {
                return '<span class="text-muted">—</span>';
            }
            return value;
        },

        /**
         * money 金额：统一 `¥1,880.00`（千分位 + 两位小数 + 货币符号）
         *
         * 2026-11-18 真机评审 P0：同一笔 1,880 元在首页、列表、合计行、详情四处出现四种写法
         * （`¥1880` / `1,880.00` / `38000.00` / `1880`），对账时最容易被当成两个数。
         * 列定义由 `ViewColumnTrait` 按"金额语义字段"自动挂上（不靠人工逐个配）。
         */
        money: function (value, row, index) {
            if (value === null || value === undefined || value === '') {
                return '<span class="text-muted">—</span>';
            }
            var n = Number(value);
            if (!isFinite(n)) {
                return String(value);
            }
            return '¥' + n.toLocaleString('zh-CN', {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2
            });
        },

        /**
         * ulid ULID 标识（type22 ULID 主键列，2026-09-30）
         *
         * 用户口径：列表里的 26 位 ULID 太长，改成「.. 后 6 个字符」短形态，并在右侧带复制按钮，
         * 方便把完整 ID 复制到别处（如接口调试、外部系统对接）。
         *   · 短形态：仅取值长度 > 6 时截断为 '..' + 后 6 位（不足 6 位原样显示，极短值不误导）；
         *   · 完整值：写入 title（悬停可看）+ 复制按钮的 data-copy（复制到剪贴板）；
         *   · 复制动作走 gtsys.copyEl（core 内，含 clipboard → execCommand 两级兜底）。
         * 列表数据本身不截断（排序/搜索/导出/详情仍用完整值），只在单元格**显示层**收窄。
         */
        ulid: function (value, row, index) {
            if (value === null || value === undefined || value === '') return '';
            var full = String(value);
            var short = full.length > 6 ? '..' + full.substring(full.length - 6) : full;
            var esc = gtsys.escapeAttr(full);
            return '<span class="gtsys-ulid" style="white-space:nowrap">'
                + '<span class="gtsys-ulid-text" title="' + esc + '">' + gtsys.escapeAttr(short) + '</span>'
                + '<a href="javascript:void(0);" class="gtsys-ulid-copy" data-copy="' + esc + '"'
                + ' title="复制完整 ID" style="margin-left:4px" onclick="return gtsys.copyEl(this)">'
                + '<i class="fa fa-copy"></i></a></span>';
        },

        /**
         * 接口取值（虚拟字段类型 39 ajaxreturn，2026-09-16）——列表列只渲染**占位节点**，
         * 真值由 public/admin/js/gtsys-ajaxreturn.js 在页面渲染后按字段批量 ajax 取回并回填
         * （列上由 ViewGenerator 注入 formatAjaxPk / formatAjaxEmpty，见 buildFieldColumn）。
         *
         * 为什么不在 formatter 里直接请求：BT 逐单元格调用 formatter，逐行请求 N 次（且 PHP 会话锁
         * 会把这些请求串行化）；批量取数集中在回填脚本里，一页一次请求。
         */
        ajaxreturn: function (value, row, index) {
            var field = this.field || '';
            var pk = row[(this.formatAjaxPk || 'id')];
            if (pk === undefined || pk === null || pk === '') return '';
            var empty = this.formatAjaxEmpty || '—';
            // 动态参数（2026-10-10 修复 D16）：列上由生成器注入 `formatAjaxParams`
            // （= cd_field.config.params，形如 {"keyword":"f_text"}），这里渲染成
            // `data-gtar-params`，取值脚本的 paramsOf() 只从该属性读参数。
            //
            // 为什么必须补：此前**只有字段模板 ajaxreturn.php 输出 data-gtar-params**，
            // 列表侧 formatter 漏了它 ⇒ 列表请求的 body 里没有 params ⇒ 服务端拿到空参数
            // ⇒ 整列恒显示占位文案（实测：带 params 服务端返 "ST001"、不带返 ""）。
            // 空对象不输出该属性，保证"无动态参数"的既有菜单产物逐字节不变。
            var paramsAttr = '';
            if (this.formatAjaxParams && typeof this.formatAjaxParams === 'object') {
                var pKeys = Object.keys(this.formatAjaxParams);
                if (pKeys.length > 0) {
                    paramsAttr = ' data-gtar-params="'
                        + gtsys.escapeAttr(JSON.stringify(this.formatAjaxParams)) + '"';
                }
            }
            // 行内参数取值（2026-10-10 修复 D16）：列表页**没有** params 里映射的页面控件
            // （那是表单/详情场景的取值方式），每行的值只在**行数据**里。故打一个 `data-gtar-row`
            // 标记，由 gtsys-ajaxreturn.js 的 pending() 经 bt 公开 API 取回本行对象后按 `row[映射值]` 取值。
            // 只打标记、不把行数据序列化进 DOM（体积与转义双重风险）。
            var rowAttr = paramsAttr ? ' data-gtar-row="1"' : '';
            return '<span class="gtsys-ajaxreturn"' + rowAttr + ' data-gtar-field="' + gtsys.escapeAttr(field) + '"'
                + ' data-gtar-id="' + gtsys.escapeAttr(pk) + '"'
                + paramsAttr
                + ' data-gtar-empty="' + gtsys.escapeAttr(empty) + '">' + gtsys.escapeAttr(empty) + '</span>';
        },

        /**
         * muitext 多行文本（type 4 文本域 / 卡片摘要等）：**在列表里截断**（2026-10-10 修 L8）
         *
         * 原实现是恒等函数 ⇒ 长文本全量塞进单元格，按列宽折行后**把整行撑高**。
         * 实测（字段类型测试床 `f_textarea`，列宽 260px）：263 字的文本域让该行高达 **574px**
         * （普通行 54px），且因为表格行高按最高格取齐，**该行每一格都变成 574px**。
         *
         * 与 `richtext` 的分工（`ViewCardTrait` 已把两者并列为"长文本列"，定位相同）：
         *   · `richtext`（type27/28 富文本/Markdown）额外**剥 HTML 标签**并归一空白；
         *   · `muitext`（type4 纯文本）**没有标签可剥**，故只做截断，并**保留换行符**
         *     （多行文本的语义；不归一空白，避免把换行也压掉）。
         * 截断上限与 `richtext` 同约定：默认 120 字符，列定义可传 `formatMax` 覆盖。
         * 全文经 `title` 属性保留（用户悬停可见），避免"截断即丢信息"。
         */
        muitext: function (value, row, index) {
            if (value === null || value === undefined || value === '') return '';
            var text = String(value);
            var max = parseInt(this.formatMax, 10) > 0 ? parseInt(this.formatMax, 10) : 120;
            if (text.length <= max) return text;
            var cut = text.substring(0, max) + '…';
            // 全量值放 title（悬停可见）；转义交给 escapeAttr，避免长文里的引号截断属性。
            // `gtsys-muitext` 供 CSS 限行（见 public/admin/css/gtsys-cell.css）：即使 120 字在窄列里
            // 仍会折很多行，限行后只显示前几行 + 省略号，行高不再随内容长度增长。
            return '<span class="gtsys-muitext" title="' + gtsys.escapeAttr(text) + '">'
                + gtsys.escapeAttr(cut) + '</span>';
        },

        /** date 日期：支持 int 时间戳和日期字符串两种格式
         *  列定义可带 `dateFormat`（如 'Y-m-d'）声明显示格式；缺省保留全量 Y-m-d H:i:s。
         *  （2026-11-18：到期日/安葬日/收款日是日期语义，显示时分秒会误导为精确时点） */
        date: function (value, row, index) {
            // 1970 归一（2026-11-01）：服务端 `Model::toArray()` 会把 int 0 的 `*_time`
            // 格式化成 `1970-01-01 08:00:00`，列表原样显示会让人以为"该记录创建于 1970"。
            // 口径：时间为 1970 年（或数字 0）一律显示空 = 从未发生，与 CLI JSON（null）同口径。
            if (value === 0 || value === '0') {
                return '<span class="text-muted">—</span>';
            }
            if (value && /^1970-01-01[ T]\d{2}:\d{2}:\d{2}$/.test(String(value))) {
                return '<span class="text-muted">—</span>';
            }
            // 2026-11-18 第 3 轮复测 B6：空值占位符此前 "-"（日期列）与 "—"（外键列）混用，
            // 同一行出现两种。日期列统一为浅色 em dash。
            if (value === null || value === undefined || value === '') {
                return '<span class="text-muted">—</span>';
            }
            var onlyDate = !!(this && this.dateFormat && String(this.dateFormat).indexOf('H') === -1);
            if (value && /^\d+$/.test(value)) {
                var d = new Date(parseInt(value) * 1000);
                var pad = function (n) { return n < 10 ? '0' + n : n; };
                var ymd = d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
                if (onlyDate) { return ymd; }
                return ymd + ' ' + pad(d.getHours()) + ':' + pad(d.getMinutes()) + ':' + pad(d.getSeconds());
            }
            if (onlyDate && typeof value === 'string' && /^\d{4}-\d{2}-\d{2}/.test(value)) {
                return value.substring(0, 10);
            }
            return value;
        },

        /** image 文件路径：图片→缩略预览（点击调用 gtsys.previewImage 页面弹层放大），
         * 非图→下载按钮（供文件管理列表 filepath 列使用） */
        image: function (value, row, index) {
            // 空值统一给占位符（2026-12-02）：站点 Logo / 内容封面这类列大量为空，
            // 返回空串会留下一片看不出含义的空白格；「—」与其它空值列的展示口径一致。
            if (!value) return '—';
            // 非字符串值一律按文本输出（2026-10-31 事故）：字段类型配错时（int 列挂了「单图上传」控件）
            // value 会是数字，下面 value.split() 直接抛 TypeError，bootstrap-table 的整表渲染随之中断
            // （实测只渲出 1 行）。这里**绝不抛异常**：判不出扩展名就不当图片，原样显示——
            // 宁可难看，也不能让一个脏值把整张列表打挂。
            if (typeof value !== 'string') {
                return gtsys.escapeAttr(String(value));
            }
            // 扩展名白名单（2026-12-02 扩容）：站点演示图大量是 svg，老清单只认位图，
            // 于是封面/Logo 这类「明明是图」的列全被渲染成「下载」按钮 —— 站点后台实测踩到。
            // 补 svg / webp / avif / ico：浏览器原生可显示，灯箱（previewImage）同样支持。
            var imgExt = ['jpg', 'jpeg', 'gif', 'png', 'bmp', 'webp', 'svg', 'avif', 'ico'];
            var ext = (value.split('?')[0].split('.').pop() || '').toLowerCase();
            if (imgExt.indexOf(ext) > -1) {
                return '<img src="' + value + '" style="max-width:60px;max-height:40px;height:auto;cursor:pointer" '
                    + 'onclick="gtsys.previewImage(\'' + value + '\')" title="点击放大查看" />';
            }
            return '<a href="' + value + '" target="_blank" download class="btn btn-xs btn-default">'
                + '<i class="fa fa-download"></i> 下载</a>';
        },

        /** imageslist 多图缩略图列表：条目以 | 分隔，条目内可带描述 url@@描述（见 gtsys.parseUploadItems）。
         * 列表最多并排显示前 2 张缩略图（默认，可用列 formatMax 调整），避免一行塞满整列；
         * 超出张数不再逐个渲染，收敛为可点击的 "+N" 角标。
         * 整组放入 white-space:nowrap 容器，保证缩略图与 +N 恒在同一行（不换行）；
         * 点击任意已显示缩略图从该张起弹层浏览；点击 "+N" 从第一张未显示的图起弹层浏览
         * （gtsys.previewImages 多图支持左右切换与计数）。
         * 条目描述输出为 alt/title（悬停可见）；预览只吃 URL，故回传剥离描述后的 URL 串，
         * 索引与解析结果下标一一对应（避免描述段混入预览地址）。 */
        imageslist: function (value, row, index) {
            if (!value) return '';
            // 并排显示上限：默认 2，列定义可传 formatMax 覆盖
            var max = parseInt(this.formatMax, 10) > 0 ? parseInt(this.formatMax, 10) : 2;
            var items = gtsys.parseUploadItems(value);
            var urls = [], k;
            for (k = 0; k < items.length; k++) { urls.push(items[k].url); }
            var valueUrls = urls.join('|');   // 预览入参：仅 URL（与 items 下标对齐）
            var total = items.length;         // 实际图片总数（解析已去空条目）
            var hidden = total - max;         // 超出上限的图片张数
            var shown = 0;                    // 已渲染的缩略图计数
            var hiddenStart = -1;             // 第一张未显示图片的下标（+N 弹层起点）
            var html = '';
            for (k = 0; k < items.length; k++) {
                var src = items[k].url;
                var desc = items[k].desc;
                if (!src) continue;
                if (shown < max) {
                    shown++;
                    html += '<img src="' + src + '"' + (desc ? ' alt="' + gtsys.escapeAttr(desc) + '"' : '') + ' style="max-width:60px;max-height:60px;'
                        + 'display:inline-block;vertical-align:middle;margin-right:3px;'
                        + 'border-radius:4px;cursor:pointer" '
                        + 'onclick="gtsys.previewImages(\'' + valueUrls + '\',' + k + ')" title="'
                        + (desc ? gtsys.escapeAttr(desc) : '点击放大查看') + '">';
                } else if (hiddenStart < 0) {
                    hiddenStart = k; // 记录第一张未显示图，作为 +N 弹层浏览起点
                }
            }
            // 超出部分渲染 +N 角标：点击从第一张未显示的图起弹层查看
            if (hidden > 0) {
                html += '<span title="还有' + hidden + '张，点击查看" style="display:inline-block;min-width:26px;'
                    + 'height:22px;line-height:22px;padding:0 5px;margin-right:3px;text-align:center;'
                    + 'background:#f2f2f2;border:1px solid #dcdcdc;border-radius:4px;color:#666;'
                    + 'font-size:12px;cursor:pointer;vertical-align:middle;user-select:none;" '
                    + 'onclick="gtsys.previewImages(\'' + valueUrls + '\',' + (hiddenStart >= 0 ? hiddenStart : max) + ')">'
                    + '+' + hidden + '</span>';
            }
            // 单行容器：nowrap 阻止缩略图/badge 在单元格内折行，始终横向并排
            return '<span style="display:inline-block;white-space:nowrap;">' + html + '</span>';
        },

        /** file 文件下载链接 */
        file: function (value, row, index) {
            if (!value) return '';
            return '<a href="' + value + '" target="_blank" title="下载文件"><i class="fa fa-download"></i> 下载</a>';
        },

        /** files 多文件下载链接：条目以 | 分隔，条目内可带描述 url@@描述（见 gtsys.parseUploadItems）。
         * 条目描述输出为 title（悬停可见）；href 只吃 URL，故必须剥离描述段，
         * 否则下载地址会带上 @@百分号编码串。 */
        files: function (value, row, index) {
            if (!value) return '';
            var items = gtsys.parseUploadItems(value);
            var html = '';
            for (var i = 0; i < items.length; i++) {
                var src = items[i].url;
                if (!src) continue;
                html += '<a href="' + src + '" target="_blank" title="'
                    + (items[i].desc ? gtsys.escapeAttr(items[i].desc) : '下载文件') + '" style="margin-right:8px">'
                    + '<i class="fa fa-download"></i></a>';
            }
            return html;
        },

        /** video 视频路径（字段显示模板 row_tpl=video，2026-11-23）：
         * 单元格**不内联** `<video>` —— 每行一个播放器会让列表一次性预取全部视频流
         * （首屏卡顿 + 流量浪费）；只出「播放」按钮，点击经 gtsys.previewMedia 弹层播放。
         * 条目形态与上传类字段一致（`url` / `url@@描述` / `|` 分隔多值），多值各出一个按钮。
         * 非字符串值按文本原样输出，绝不抛异常（字段类型配错时 int 值会打挂整张列表，
         * 同 image formatter 的口径）。 */
        video: function (value, row, index) {
            return gtsys.mediaCell(value, 'video');
        },

        /** audio 音频路径（字段显示模板 row_tpl=audio，2026-11-23）：单元格出「音频」按钮，弹层播放 */
        audio: function (value, row, index) {
            return gtsys.mediaCell(value, 'audio');
        },

        /** link 链接/联系方式（显示模板 row_tpl=link，2026-11-23）：
         * URL / www. / 邮箱 / 电话 / 站内相对路径识别后输出 `<a>`；其余按文本，不构造 href
         * （协议走白名单，天然排除 javascript:/data:）。与 PHP `DisplayCell::link()` 同口径。 */
        link: function (value, row, index) {
            return gtsys.linkCell(value);
        },

        /** colorshow 颜色色块（显示模板 row_tpl=colorshow，2026-11-23）：
         * 色块 + 原值；颜色值只接受十六进制/rgb()/hsl() 白名单，非法值只显示文本（防注入）。 */
        colorshow: function (value, row, index) {
            return gtsys.colorCell(value);
        },

        /** progress 进度条（显示模板 row_tpl=progress，2026-11-23）：固定 0~100 百分比，越界夹逼 */
        progress: function (value, row, index) {
            return gtsys.progressCell(value, this.formatMax);
        },

        /** code 代码/JSON（显示模板 row_tpl=code，2026-11-23）：单行截断 + title 全量，JSON 自动美化 */
        code: function (value, row, index) {
            return gtsys.codeCell(value, this.formatMax);
        },

        /** avatar 头像（显示模板 row_tpl=avatar，2026-11-23）：圆形 40px，空值出占位图标 */
        avatar: function (value, row, index) {
            return gtsys.avatarCell(value, 40);
        },

        /** copy 可复制文本（显示模板 row_tpl=copy，2026-11-23）：截断显示 + 复制按钮 */
        copy: function (value, row, index) {
            return gtsys.copyCell(value, this.formatMax);
        },

        /** picapi 图片统一出图（显示模板 row_tpl=picapi，2026-11-24）：
         * 值经 `/api/pic/show` 现场合成后展示；模板 code 来自列上的 `formatPicTpl`
         * （生成器从 `cd_field.config.show_template` 写入），无参数时退化为原图直出。
         * 与 PHP `DisplayCell::pic()` 同口径（协议白名单 / matting 仅 hash / 空值 em dash）。 */
        picapi: function (value, row, index) {
            return gtsys.picCell(value, this);
        },

        /** password 密码掩码 */
        password: function (value, row, index) {
            return '******';
        },

        /** richtext 富文本摘要（type 27/28 列表列展示，2026-09-09）：
         * 编辑器存 HTML（ueditor）或 Markdown（meditor）原文，整段塞入列表格既撑爆行高
         * 又有注入风险，故剥标签取纯文本后截断。
         * 剥标签用 DOMParser（不执行脚本、不加载外部图片，安全）；
         * 截断上限默认 120 字符，列定义可传 formatMax 覆盖（与 imageslist 同键语义）。
         * 值不可解析时按普通文本原样截断（Markdown 原文无标签，直接可读）。 */
        richtext: function (value, row, index) {
            if (value === null || value === undefined || value === '') return '';
            var text = String(value);
            var plain = '';
            if (typeof DOMParser !== 'undefined') {
                try {
                    plain = new DOMParser().parseFromString(text, 'text/html')
                        .body.textContent.replace(/\s+/g, ' ').trim();
                } catch (e) { plain = ''; }
            }
            if (!plain) {
                // 兜底：正则剥简单标签（DOMParser 不可用/失败时）
                plain = text.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
            }
            var max = parseInt(this.formatMax, 10) > 0 ? parseInt(this.formatMax, 10) : 120;
            return plain.length > max ? plain.substring(0, max) + '…' : plain;
        },

        /**
         * popup 行内弹窗选择（type16 选择录入行内形态，2026-09-09）：
         * 单元格显示当前值文本 + 「选择」按钮；点击经 gtsys.openRowPopup 打开 cd_field.config
         * 指定的选择页（列 formatPopupUrl，单选），选择页「保存」后调父窗口
         * gtsys.rowPopupSelected，把选中文本提交到本列（updateField，存值语义），
         * 列表展示与库均存文本。未配置弹窗源或行不满足 editRule 时回退只读文本。
         */
        popup: function (value, row, index) {
            var c = this;
            // 行级可见条件（updateField 动作 visible_rule）：不满足的行回退只读文本
            if (c.editRule && !gtsys.visibleRuleMatch(row, c.editRule)) return gtsys.readonlyCell(c, value);
            var f = c.formatField || c.field;
            var pk = row[c.formatPk || 'id'];
            var url = c.formatPopupUrl || '';
            var text = value === null || value === undefined ? '' : String(value);
            // 未配弹窗源：只读展示（宁缺勿猜，同 popup.php 三态协议）
            if (!url) return gtsys.readonlyCell(c, value);
            var esc = function (s) {
                return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;')
                    .replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
            };
            var html = '<span style="white-space:nowrap"><span class="gtsys-popup-text">' + esc(text) + '</span>&nbsp;'
                + '<button type="button" class="btn btn-xs btn-primary" '
                + 'title="' + (c.formatPopupTitle ? esc(c.formatPopupTitle) : '弹窗选择') + '" '
                + 'data-popup-open="1" data-fmt-url="' + esc(c.formatUrl || '') + '" data-pk="' + esc(pk) + '" '
                + 'data-field="' + esc(f) + '" data-popup-url="' + esc(url) + '">'
                + '<i class="fa fa-search"></i> 选择</button></span>';
            // 延迟绑定（表格行渲染完成后再挂点击，避免行内 onclick 内联转义问题）
            setTimeout(function () {
                $('[data-popup-open]').each(function () {
                    var $b = $(this);
                    $b.off('click.popupRow').on('click.popupRow', function () { gtsys.openRowPopup($b); });
                });
            }, 0);
            return html;
        }
    },

    /**
     * 上传媒体单元格（视频 / 音频显示模板专用；`formatter.video` / `formatter.audio` 共用）
     *
     * 单元格**只出「播放」按钮**，点击由 `gtsys.previewMedia` 弹层播放 —— 不内联 `<video>`：
     * 每行一个播放器会让列表一次性预取全部媒体流（首屏卡顿 + 流量浪费）。
     * 取值形态：`url` / `url@@描述` / `|` 分隔多值；解析走 `gtsys.parseUploadItems`
     * （后端同源 `app/common.php upload_items()`）。非字符串值按纯文本输出，绝不抛异常
     * （字段类型配错时 int 值会打挂整张列表，同 image formatter 口径）。
     *
     * @param   {String} value 字段值
     * @param   {String} kind  'video' | 'audio'
     * @returns {String} 单元格 HTML
     */
    mediaCell: function (value, kind) {
        if (value === null || value === undefined || value === '') return '';
        if (typeof value !== 'string') return gtsys.escapeAttr(String(value));
        var items = gtsys.parseUploadItems(value);
        if (!items.length) return '';
        var isAudio = String(kind) === 'audio';
        var html = '';
        for (var i = 0; i < items.length; i++) {
            var url = items[i].url;
            if (!url) continue;
            var title = items[i].desc ? items[i].desc : (isAudio ? '播放音频' : '播放视频');
            html += '<button type="button" class="btn btn-xs btn-default"'
                + ' title="' + gtsys.escapeAttr(title) + '"'
                // 地址走 jsStr（内联事件专用转义）：URL 里的引号/尖括号不会截断 onclick 属性
                + ' onclick="gtsys.previewMedia(' + gtsys.jsStr(url) + ',\''
                + (isAudio ? 'audio' : 'video') + '\')">'
                + '<i class="fa ' + (isAudio ? 'fa-music' : 'fa-play') + '"></i> '
                + (isAudio ? '音频' : '视频') + '</button> ';
        }
        return html;
    },

    // ================================================================
    // 3.7 字段显示模板的单元格实现（2026-11-23）
    // 与 PHP 侧 `base\display\DisplayCell` **同口径**：改任一侧必须同步另一侧
    // （白名单/夹逼/转义规则见各方法注释；详情走 PHP，列表走这里）。
    // ================================================================

    /**
     * 链接/联系方式单元格（formatter.link → 本方法）
     *
     * 与 `DisplayCell::link()` 同一套白名单：http(s)、协议相对 `//`、`www.`、`mailto:`、
     * `tel:`、邮箱、6~20 位电话、以 `/` 开头的站内路径；其余按文本输出 ——
     * **只做白名单**（不从黑名单剔 `javascript:`），避免编码变形绕过。
     */
    linkCell: function (value) {
        if (value === null || value === undefined || value === '') {
            return '<span class="text-muted">—</span>';
        }
        var raw = String(value).trim();
        var info = gtsys.linkHref(raw);
        if (!info.href) {
            return gtsys.escapeAttr(raw);
        }
        var shown = (info.type === 'url' && raw.length > 120) ? raw.substring(0, 120) + '…' : raw;
        var target = info.type === 'url' ? ' target="_blank" rel="noopener"' : '';
        return '<a href="' + gtsys.escapeAttr(info.href) + '"' + target
            + ' title="' + gtsys.escapeAttr(raw) + '">' + gtsys.escapeAttr(shown) + '</a>';
    },

    /** 识别链接形态（与 PHP `DisplayCell::hrefOf()` 同规则） @returns {{type:string, href:string}} */
    linkHref: function (raw) {
        var s = String(raw === null || raw === undefined ? '' : raw).trim();
        if (!s) { return { type: 'text', href: '' }; }
        if (/^https?:\/\/\S+$/i.test(s) || /^\/\/[^\s\/]+\S*$/.test(s)) { return { type: 'url', href: s }; }
        if (/^www\.[^\s]+$/i.test(s)) { return { type: 'url', href: 'https://' + s }; }
        if (/^mailto:\S+$/i.test(s)) { return { type: 'email', href: s }; }
        if (/^tel:[+0-9()\-\s]+$/i.test(s)) { return { type: 'tel', href: 'tel:' + gtsys.telDigits(s.substring(4)) }; }
        if (/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(s)) { return { type: 'email', href: 'mailto:' + s }; }
        if (/^\+?[0-9][0-9()\-\s]{4,19}$/.test(s)) {
            var digits = s.replace(/\D/g, '');
            if (digits.length >= 6) { return { type: 'tel', href: 'tel:' + gtsys.telDigits(s) }; }
        }
        if (/^\/[^\s]*$/.test(s)) { return { type: 'url', href: s }; }
        return { type: 'text', href: '' };
    },

    /** 电话号归一：保留首位 +，其余只留数字 */
    telDigits: function (raw) {
        var s = String(raw === null || raw === undefined ? '' : raw).trim();
        var plus = s.charAt(0) === '+' ? '+' : '';
        return plus + s.replace(/\D/g, '');
    },

    /** 颜色单元格：白名单颜色 → 色块 + 原值；非法值只显示文本（与 `DisplayCell::color()` 同口径） */
    colorCell: function (value) {
        if (value === null || value === undefined || value === '') {
            return '<span class="text-muted">—</span>';
        }
        var raw = String(value).trim();
        var safe = gtsys.safeColor(raw);
        var swatch = safe === '' ? ''
            : '<i style="display:inline-block;width:14px;height:14px;border:1px solid #ddd;'
                + 'border-radius:2px;vertical-align:middle;margin-right:6px;background:' + safe + ';"></i>';
        return '<span class="gtsys-color">' + swatch + gtsys.escapeAttr(raw) + '</span>';
    },

    /** CSS 颜色白名单（十六进制 / rgb(a) / hsl(a)）；不合法返回空串 */
    safeColor: function (raw) {
        var s = String(raw === null || raw === undefined ? '' : raw).trim();
        if (/^#(?:[0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/i.test(s)) { return s; }
        var num = '[+-]?(?:\\d+\\.?\\d*|\\.\\d+)%?';
        if (new RegExp('^rgba?\\(\\s*' + num + '\\s*,\\s*' + num + '\\s*,\\s*' + num + '\\s*(?:,\\s*' + num + '\\s*)?\\)$', 'i').test(s)) { return s; }
        if (new RegExp('^hsla?\\(\\s*' + num + '\\s*,\\s*' + num + '\\s*,\\s*' + num + '\\s*(?:,\\s*' + num + '\\s*)?\\)$', 'i').test(s)) { return s; }
        return '';
    },

    /** 进度条单元格：固定 0~100 百分比（max 可覆盖分母）；非数值按文本输出 */
    progressCell: function (value, max) {
        if (value === null || value === undefined || value === '') {
            return '<span class="text-muted">—</span>';
        }
        var raw = String(value).trim();
        var n = Number(raw);
        if (raw === '' || !isFinite(n)) {
            return gtsys.escapeAttr(raw);
        }
        var m = parseFloat(max);
        if (!(m > 0)) { m = 100; }
        var pct = Math.max(0, Math.min(100, n / m * 100));
        var pctText = gtsys.trimNumber(pct, 1);
        var label = (m === 100)
            ? pctText + '%'
            : gtsys.trimNumber(n, 2) + ' / ' + gtsys.trimNumber(m, 2);
        return '<span class="gtsys-progress" style="display:inline-block;min-width:120px;max-width:220px;vertical-align:middle;">'
            + '<span style="display:block;height:6px;background:#ececec;border-radius:3px;overflow:hidden;">'
            + '<span style="display:block;height:100%;width:' + gtsys.escapeAttr(pctText) + '%;background:#1e9fff;border-radius:3px;"></span>'
            + '</span>'
            + '<span style="display:block;font-size:12px;line-height:16px;color:#666;">' + gtsys.escapeAttr(label) + '</span>'
            + '</span>';
    },

    /** 数值裁尾：85.0 → 85、85.50 → 85.5（与 PHP `DisplayCell::trimNumber()` 同口径） */
    trimNumber: function (value, decimals) {
        var n = Number(value);
        if (!isFinite(n)) { return String(value); }
        var text = n.toFixed(Math.max(0, parseInt(decimals, 10) || 0));
        var trimmed = text.replace(/\.?0+$/, '');
        return trimmed === '' ? '0' : trimmed;
    },

    /** 代码/JSON 单元格：JSON 自动美化 + 单行截断 + title 全量（与 `DisplayCell::code()` 同口径） */
    codeCell: function (value, max) {
        if (value === null || value === undefined || value === '') {
            return '<span class="text-muted">—</span>';
        }
        var text = String(value);
        var trimmed = text.trim();
        if (trimmed.charAt(0) === '{' || trimmed.charAt(0) === '[') {
            try {
                text = JSON.stringify(JSON.parse(trimmed), null, 2);
            } catch (e) {
                // 非法 JSON：保留原文（与 PHP 侧一致，不因美化失败丢内容）
            }
        }
        var oneLine = text.replace(/\s+/g, ' ').trim();
        var limit = parseInt(max, 10) > 0 ? parseInt(max, 10) : 90;
        var shown = oneLine.length > limit ? oneLine.substring(0, limit) + '…' : oneLine;
        var title = text.length > 500 ? text.substring(0, 500) + '…' : text;
        return '<code class="gtsys-code" title="' + gtsys.escapeAttr(title) + '">'
            + gtsys.escapeAttr(shown) + '</code>';
    },

    /** 头像单元格：圆形图片 + 空值占位图标（与 `DisplayCell::avatar()` 同口径） */
    avatarCell: function (value, size) {
        var px = parseInt(size, 10);
        px = px > 0 ? Math.min(160, Math.max(24, px)) : 40;
        var raw = (value === null || value === undefined) ? '' : String(value).trim();
        if (raw === '') {
            return '<span class="gtsys-avatar gtsys-avatar-empty" style="display:inline-flex;align-items:center;'
                + 'justify-content:center;width:' + px + 'px;height:' + px + 'px;border-radius:50%;'
                + 'background:#f2f2f2;color:#b0b0b0;"><i class="fa fa-user"></i></span>';
        }
        return '<img class="gtsys-avatar" src="' + gtsys.escapeAttr(raw) + '" alt=""'
            + ' style="width:' + px + 'px;height:' + px + 'px;border-radius:50%;object-fit:cover;'
            + 'background:#f2f2f2;vertical-align:middle;">';
    },

    /** 图片单元格（统一出图端点 `/api/pic/show`）：模板与尺寸从列定义读，与 `DisplayCell::pic()` 同口径 */
    picCell: function (value, col) {
        col = col || {};
        var raw = (value === null || value === undefined) ? '' : String(value).trim();
        if (raw === '') {
            return '<span class="text-muted">—</span>';
        }
        // 多值（type 13）：`a.png|b.png` / `a.png,b.png` 只取首图，与 PHP 侧同口径
        if (/[|,]/.test(raw)) {
            var segs = raw.split(/[|,]/);
            for (var si = 0; si < segs.length; si++) {
                if (segs[si].trim() !== '') { raw = segs[si].trim(); break; }
            }
        }
        // 协议白名单：本站相对路径 / http(s) / data:image / 32 位 hash —— 其余按纯文本，与 PHP 侧一致
        var safe = raw.charAt(0) === '/'
            || /^https?:\/\/\S+$/i.test(raw)
            || /^data:image\/(png|jpe?g|gif|webp);base64,/i.test(raw)
            || /^[0-9a-f]{32}$/i.test(raw);
        if (!safe) {
            return '<span class="text-muted">' + gtsys.escapeAttr(raw) + '</span>';
        }
        var tpl = (col.formatPicTpl || '').trim();
        var matting = (col.formatPicMatting || '').trim();
        // 免验端点的 matting 只认 32 位 hash 源图（防付费引擎被匿名刷），路径/URL 传了必 400
        if (matting !== '' && !/^[0-9a-f]{32}$/i.test(raw)) {
            matting = '';
        }
        var src = raw;
        if (tpl !== '' || matting !== '') {
            // 优先复用 core 的 gtsys.imageUrl（与 PHP 侧键顺序/编码同口径）；缺失时本地兜底
            if (typeof gtsys.imageUrl === 'function') {
                src = gtsys.imageUrl({ src: raw, template: tpl, matting: matting });
            } else {
                var parts = ['src=' + encodeURIComponent(raw)];
                if (tpl !== '') { parts.push('template=' + encodeURIComponent(tpl)); }
                if (matting !== '') { parts.push('matting=' + encodeURIComponent(matting)); }
                src = '/api/pic/show?' + parts.join('&');
            }
        }
        var w = parseInt(col.formatPicWidth, 10);
        w = w > 0 ? Math.min(300, w) : 60;
        // 合成失败回退原图（与 `DisplayCell::pic()` 同口径）：接口 4xx（SSRF 白名单/模板被删）
        // 在列表里就是一张裂图；回退后至少还能看到原图，且 onerror 置空防死循环。
        var fallback = (src === raw) ? ''
            : ' data-pic-fallback="' + gtsys.escapeAttr(raw) + '"'
              + ' onerror="if(this.dataset.picFallback){this.onerror=null;this.src=this.dataset.picFallback;}"';
        // 「点击查看」看的是**当前展示效果**（合成图），与 PHP 侧同口径。
        // `data-no-viewer` 阻止工作台钩子接管（它拿 src 开工作台，处理不了 `/api/pic/show?…`）；
        // onclick 优先灯箱、无灯箱时新标签打开。
        var viewer = (src === raw) ? ''
            : ' data-no-viewer'
              + ' onclick="window.gtsys&amp;&amp;gtsys.previewImage?gtsys.previewImage(this.src):window.open(this.src,\'_blank\')"'
              + ' title="点击查看大图"';
        return '<img class="gtsys-pic" src="' + gtsys.escapeAttr(src) + '" alt="" loading="lazy"'
            + ' style="max-width:' + w + 'px;max-height:' + w + 'px;vertical-align:middle;border-radius:3px;"'
            + fallback + viewer + '>';
    },

    /** 可复制文本单元格：截断显示 + 复制按钮（完整值写 data-copy） */
    copyCell: function (value, max) {
        var text = (value === null || value === undefined) ? '' : String(value).trim();
        if (text === '') {
            return '<span class="text-muted">—</span>';
        }
        var limit = parseInt(max, 10) > 0 ? parseInt(max, 10) : 40;
        var shown = text.length > limit ? text.substring(0, limit) + '…' : text;
        return '<span class="gtsys-copy" style="white-space:nowrap;">'
            + '<span title="' + gtsys.escapeAttr(text) + '">' + gtsys.escapeAttr(shown) + '</span>'
            + '<a href="javascript:void(0);" data-copy="' + gtsys.escapeAttr(text) + '" title="复制"'
            + ' style="margin-left:6px;" onclick="return gtsys.copyEl(this)">'
            + '<i class="fa fa-copy"></i></a></span>';
    },

    /** 行内弹窗选择：打开选择页（单选），并携带行内编辑回写元数据（mode=row/table/pk/fmturl） */
    openRowPopup: function ($btn) {
        var url = $btn.data('popup-url');
        if (!url) { Feng.info(gtsys.t('ui_field_no_popup_source', '该字段未配置弹窗选择源')); return false; }
        var pk = $btn.data('pk');
        var field = $btn.data('field');
        var fmtUrl = $btn.data('fmt-url');
        var $table = $btn.closest('[data-gtsys-table]');
        var tableId = $table.length ? $table.attr('id') : '';
        var sep = url.indexOf('?') >= 0 ? '&' : '?';
        var qs = 'field=' + encodeURIComponent(field || '')
            + '&mode=row&table=' + encodeURIComponent(tableId)
            + '&pk=' + encodeURIComponent(pk)
            + '&fmturl=' + encodeURIComponent(fmtUrl || '');
        layer.open({
            type: 2,
            title: $btn.attr('title') || '选择',
            // maxmin：标题栏显示最小化/最大化/还原按钮（layer 2.1 原生支持完整闭环）
            maxmin: true,
            area: ['900px', '80%'],
            content: Feng.ctxPath + '/' + url + sep + qs,
            success: function (layero) { gtsys.addFrameTools(layero); }
        });
        return false;
    },

    /**
     * 行内弹窗选择的「保存」返回动作（选择页以 mode=row 调用）：
     * 选中文本立即写回当前单元格（bootstrap-table updateCell）→ 提交 updateField
     * （id + 字段值，gtsys.saveField），落库后整表刷新对齐。
     * 选择弹窗的关闭由选择页自身负责（保存后在 iframe 上下文调 gtsys.closeDialog()，
     * 依靠 window.name 定位自身弹窗）——本函数执行于父页面，若在此调 closeDialog 会
     * 误关父页面自身所在弹窗，2026-09-10 实测修复。
     *
     * @param field 本列字段名（type16 存值语义：提交选中文本本身）
     * @param text  选中记录文本（落库值 = 单元格显示值）
     * @param meta  {table, pk, fmturl} 由 openRowPopup 打开时透传的行内编辑元数据
     */
    rowPopupSelected: function (field, text, meta) {
        meta = meta || {};
        var $table = meta.table ? $('#' + meta.table) : $('[data-gtsys-table]').first();
        var tableId = $table.length ? $table.attr('id') : meta.table || '';
        // 1) 即时把选中文本更新到当前行单元格（不等待服务端往返）
        if ($table.length && $table.data('bootstrap.table')) {
            try {
                var pkField = $table.data('_pkId') || 'id';
                var rows = $table.bootstrapTable('getData');
                for (var i = 0; i < rows.length; i++) {
                    if (String(rows[i][pkField]) === String(meta.pk)) {
                        $table.bootstrapTable('updateCell', { index: i, field: field, value: text });
                        break;
                    }
                }
            } catch (e) { /* 单元格即时更新失败不阻断提交 */ }
        }
        // 2) 行内保存（updateField 契约：id + 字段值）；成功回调再整表刷新，避免与提交竞态
        if (meta.fmturl && meta.pk !== undefined && meta.pk !== null && meta.pk !== '') {
            var ajax = new $ax(Feng.ctxPath + '/' + meta.fmturl, function (data) {
                if (data.status === '00') {
                    Feng.success(data.msg);
                    if (tableId) { gtsys.refreshTable(tableId); }
                } else {
                    Feng.error(data.msg);
                }
            });
            ajax.set('id', meta.pk);
            ajax.set(field, text);
            ajax.start();
        }
        return false;
    },

    /**
     * 行内分组下拉：切换 body 浮层菜单（2026-09-09，配合 formatter.actions 的 group 项）
     *
     * 为什么用 body 浮层而非 Bootstrap dropdown：操作列位于 bootstrap-table 的
     * fixed 滚动容器（.fixed-table-body overflow:auto）内，行高 ~37px，原生 dropdown
     * 绝对定位会被容器 overflow 裁掉（工具/调研见 specs/2026-09-09-row-actions-group-dropdown-design）。
     * 这里取按钮视口坐标在 document.body 下建 position:fixed 浮层，完全规避裁剪；
     * 浮层为单例：开新组自动收旧组，点击菜单项 / 点外部 / 任意滚动 / Esc 即收起。
     * 菜单项复用 bindAction 动作分发（data-action/data-url/data-row-id/data-dialog-* 全量透出，
     * 与平铺按钮同契约），动作执行成功后由既有回调刷新表格。
     *
     * @param btn 组按钮 DOM（含 data-rgpk 行主键 / data-rgn 组名）
     */
    rowGroupToggle: function (btn) {
        if (gtsys.__rgOpen === btn) { gtsys.rowGroupClose(); return false; }
        gtsys.rowGroupClose();
        var pk = btn.getAttribute('data-rgpk');
        var name = btn.getAttribute('data-rgn');
        var items = (gtsys.__rg || {})['p:' + pk + '|n:' + name];
        if (!items || !items.length) return false;
        var $dlg = $('<div class="gtsys-rg-dropdown"></div>');
        $dlg.css({
            position: 'fixed', zIndex: 99999, background: '#fff',
            border: '1px solid #dcdcdc', boxShadow: '0 2px 8px rgba(0,0,0,.18)',
            minWidth: '110px', padding: '4px 0'
        });
        for (var i = 0; i < items.length; i++) {
            var it = items[i];
            var $a = $('<a href="javascript:void(0)"></a>').text(it.name);
            $a.css({
                display: 'block', padding: '6px 16px', color: '#333',
                textDecoration: 'none', fontSize: '12px', whiteSpace: 'nowrap', cursor: 'pointer'
            });
            $a.attr('data-action', it.typename || '')
                .attr('data-url', it.url)
                .attr('data-title', it.name)
                .attr('data-check', 'single')
                .attr('data-confirm', it.confirm || '')
                .attr('data-row-id', pk)
                .attr('data-dialog-width', it.dialogWidth || '900px')
                .attr('data-dialog-height', it.dialogHeight || '100%');
            if (it.param) $a.attr('data-param', it.param);
            if (it.tooltip) $a.attr('title', it.tooltip);
            // 成功回调 / 响应载荷键（2026-10-11）：分组下拉项与平铺行按钮同契约（组内动作可配）
            if (it.successCallback) $a.attr('data-success-callback', it.successCallback);
            if (it.responseKey) $a.attr('data-response-key', it.responseKey);
            $dlg.append($a);
        }
        $dlg.appendTo(document.body);
        // 视口内定位：默认按钮正下方，右/下溢出时回折（末行按钮浮层向上展开）
        var r = btn.getBoundingClientRect();
        var left = r.left;
        var top = r.bottom + 2;
        var dw = $dlg.outerWidth();
        var dh = $dlg.outerHeight();
        if (left + dw > window.innerWidth - 6) left = Math.max(6, window.innerWidth - dw - 6);
        if (top + dh > window.innerHeight - 6) top = Math.max(6, r.top - dh - 2);
        $dlg.css({ left: left, top: top });
        // 点击菜单项即收起浮层（动作分发异步进行，不等待返回）
        $dlg.on('click', 'a', function () { gtsys.rowGroupClose(); });
        // 动作分发：与平铺按钮同走 bindAction（data-* 契约一致）
        $dlg.find('a').each(function () { gtsys.bindAction($(this)); });
        gtsys.__rgOpen = btn;
        gtsys.__rgDlg = $dlg;
        // 点外部 / 任意元素滚动（capture 捕获内嵌表格滚动容器）/ Esc 收起
        $(document).on('mousedown.rg', function (e) {
            if (!$dlg[0].contains(e.target) && e.target !== btn) gtsys.rowGroupClose();
        });
        $(document).on('scroll.rg keydown.rg', function (e) {
            if (e.type === 'keydown' && e.keyCode !== 27) return;
            gtsys.rowGroupClose();
        }, true);
        return false;
    },

    /** 收起行内分组浮层（单例清理 + 解绑一次性监听） */
    rowGroupClose: function () {
        if (gtsys.__rgDlg) {
            gtsys.__rgDlg.remove();
            gtsys.__rgDlg = null;
        }
        gtsys.__rgOpen = null;
        $(document).off('.rg');
    },

    /**
     * 行内按钮 css 归一（2026-11-20 列表页一致性）
     *
     * 存量产物的 data-columns 里，行内按钮 css 多数是按动作类型给的实心色
     * （修改=btn-default、详情=btn-info、生成/弹窗=btn-primary、删除=btn-danger），
     * 一屏 16 行 × 2 个色块把数据压成背景。生成器侧已改为输出 `btn-* + btn-outline`
     * （ViewActionTrait::rowActionCss），这里给**未重生成的存量页**做同口径兜底：
     *   1) 所有实心语义色 → 补 btn-outline（颜色语义保留，块面积消失）；
     *   2) 「修改」是行内唯一主操作，未显式配主色（btn-default）时提升为绿描边 ——
     *      否则同一后台会出现"应用管理白描边修改 / 菜单管理绿描边修改"两套权重。
     * 已是描边的原样返回（幂等，与生成器逐字对齐）。
     *
     * @param {string} css      列定义里的动作 css（可能为空）
     * @param {string} typename 动作类型名（edit/view/soft_delete…；仅用于「修改」档位提升）
     * @returns {string}
     */
    formatRowCss: function (css, typename) {
        css = (css || 'btn-default').replace(/\s+/g, ' ').trim();
        // 「修改」档位提升：只在没配主色时生效，显式配了 primary/success 等一律尊重原配置
        if (typename === 'edit' && css === 'btn-default') { return 'btn-primary btn-outline'; }
        if (css.indexOf('btn-outline') !== -1) { return css; }
        if (/\bbtn-(primary|success|info|warning|danger)\b/.test(css)) { return css + ' btn-outline'; }
        return css;
    },

    };
    for (var k in part) {
        if (Object.prototype.hasOwnProperty.call(part, k)) { gtsys[k] = part[k]; }
    }
})();
