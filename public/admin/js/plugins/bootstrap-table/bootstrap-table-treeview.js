/*
 * bootstrap-table - 树形列表扩展（兼容 v1.11.1 旧版原型扩展架构）
 * https://github.com/wenzhixin/bootstrap-table
 * Copyright (c) 2026 gtsys
 * Licensed MIT License
 *
 * 说明：在 data-tree-config="pid_field,title_field" 启用时（treeView=true），
 * 本扩展将扁平数据按 parentIdField 组树：深度优先展平并记录层级 _level、
 * 是否父级 _isParent、是否父节点末位子节点 _isLast、祖先延续列 _guide，
 * 渲染时对 treeShowField 单元格画出"目录连线"式引导线（层级延续用 │，
 * 子行按位置用 ├─ / └─ 前缀），父级节点再显示 [+]（折叠）/ [−]（展开）方块开关，
 * 叶节点无开关，标题直接跟在引导线后。
 * 折叠/展开基于"深度优先递归段"原理：某节点之后 _level 更大的连续行即其子树。
 */
(function ($) {
    'use strict';

    // 注册默认配置项（v1.11.1 约定：扩展选项注册到 defaults）
    $.extend($.fn.bootstrapTable.defaults, {
        treeView: false,
        treeShowField: undefined,  // 显示/缩进字段（如 title）
        parentIdField: 'parentId'  // 父 id 字段（如 pid）
    });

    var BootstrapTable = $.fn.bootstrapTable.Constructor;

    // —— 组树：数据加载后把扁平数据织成深度优先序，供渲染前重排 ——
    var _initData = BootstrapTable.prototype.initData;
    BootstrapTable.prototype.initData = function (data, type) {
        _initData.apply(this, arguments);
        if (this.options.treeView && this.options.treeShowField) {
            var flat = this.buildTree(this.data || []);
            // 同时覆盖 this.data 与 this.options.data，确保 initBody 按重排后的序渲染
            this.data = flat;
            this.options.data = flat;
            this.totalRows = flat.length;
        }
    };

    // 建父子映射并按深度优先展平；每行附加 _level（层级）、_isParent（是否有子）
    BootstrapTable.prototype.buildTree = function (rows) {
        var $table = this.$el;
        var idField = ($table ? $table.data('_pkId') : null) || this.options.idField || 'id';
        var pidField = this.options.parentIdField;
        var kids = {}, idSet = {}, i, r;
        for (i = 0; i < rows.length; i++) {
            r = rows[i];
            if (r === null || typeof r !== 'object') continue;
            idSet[r[idField]] = true;
            var p = String(r[pidField] === undefined ? '' : r[pidField]);
            (kids[p] = kids[p] || []).push(r);
        }
        var flat = [];
        var walked = {}; // 已访问标记，拦截父子循环引用/自引用，避免无限递归
        /**
         * 深度优先写入扁平序，同时为每行记录连线渲染所需元数据：
         * - _level   ：层级（根为 0）；
         * - _isParent：是否有子节点（父级节点显示展开/折叠方块开关）；
         * - _isLast  ：是否为父节点子列表中的末位（决定本行连接符 └/├）；
         * - _guide   ：祖先层级延续列文本（每级 3 字符，如 "│  " 竖线延续 / "   " 空列），
         *   不含本行连接符；根行无祖先列故为空串。
         */
        var walk = function (node, level, guide) {
            if (walked[node[idField]]) return; // 环检测：已访问节点直接跳过
            walked[node[idField]] = true;
            node._level = level;
            node._guide = guide || '';
            var children = kids[String(node[idField])] || [];
            node._isParent = children.length > 0;
            flat.push(node);
            for (var k = 0; k < children.length; k++) {
                var child = children[k];
                child._isLast = (k === children.length - 1);
                // 子行延续列 = 本行祖先列 + 本行列：本行非末位子节点时以 "│  " 竖线延续
                //（其后续兄弟及其子树仍排在本行子树之下），末位则用空列 "   "。
                // 根行（level=0）本身无列，其子行直接以连接符开头。
                var childGuide = (level === 0) ? '' : guide + (node._isLast ? '   ' : '│  ');
                walk(child, level + 1, childGuide);
            }
        };
        var seen = {};
        for (i = 0; i < rows.length; i++) {
            r = rows[i];
            if (r === null || typeof r !== 'object') continue;
            var pv = String(r[pidField] === undefined ? '' : r[pidField]);
            // 根：pid 为空/0/null，或父 id 不在数据集中（防孤儿挂树顶）
            var isRoot = pv === '' || pv === 'null' || pv === '0' || !idSet[pv];
            if (isRoot && !seen[r[idField]]) {
                seen[r[idField]] = true;
                r._isLast = true; // 根行自身不画连接符，末位标记仅占位
                walk(r, 0, '');
            }
        }
        // 孤儿兜底：父不在集合但 pid 非根 的行，按原序补充（避免丢失）。
        // 注意用 walked（已遍历标记）而非 seen（仅记录按根启动的节点）判断：
        // 子节点已在递归中遍历过，若误用 seen 会把所有子节点的 _isLast 覆盖为 true。
        for (i = 0; i < rows.length; i++) {
            r = rows[i];
            if (r === null || typeof r !== 'object') continue;
            if (!walked[r[idField]]) {
                r._isLast = true; // 孤儿按根行处理，末位标记仅占位
                walk(r, 0, '');
            }
        }
        return flat;
    };

    // —— 渲染：缩进 + 展开/折叠控制 ——
    var _initBody = BootstrapTable.prototype.initBody;
    BootstrapTable.prototype.initBody = function () {
        _initBody.apply(this, arguments);
        if (this.options.treeView && this.options.treeShowField) {
            this.renderTree();
        }
    };

    BootstrapTable.prototype.renderTree = function () {
        var self = this;
        var showField = this.options.treeShowField;
        var rows = this.data || [];
        var $rows = this.$el.find('tbody > tr:not(.no-records-found)');
        if (!showField || $rows.length === 0) return;

        // v1.11.1 正文 <td> 不设 data-field 属性（该属性仅在表头 <th> 上），
        // 故按列索引定位。**必须用"可见列"下标**（2026-12-02 修）：
        // 表头/正文都只为 `visible !== false` 的列渲染 th/td，而 `header.fields` 仍是**全列**清单
        // —— 一旦前面有隐藏列（如站点作用域把「站点」列藏了），按 header.fields 算出的下标会整体
        // 右移，缩进画到隔壁单元格（实测：内容分类树形完全不出现，导航菜单却正常）。
        var colDefsAll = (this.options && this.options.columns && this.options.columns[0]) || [];
        var visibleCols = [];
        for (var vi = 0; vi < colDefsAll.length; vi++) {
            if (colDefsAll[vi] && colDefsAll[vi].visible !== false) {
                visibleCols.push(colDefsAll[vi]);
            }
        }
        var colIndex = -1;
        for (var ci = 0; ci < visibleCols.length; ci++) {
            if (visibleCols[ci].field === showField) {
                colIndex = ci;
                break;
            }
        }
        // 兜底：列定义缺失时退回旧口径（全列清单），保持与历史行为一致
        if (colIndex < 0 && this.header && this.header.fields) {
            colIndex = this.header.fields.indexOf(showField);
        }
        // detailView 启用时 v1.11.1 会在数据列前多一个 detail 图标 <td>，需偏移 +1
        var detailOffset = this.options.detailView ? 1 : 0;

        // 树形连线所需样式一次性注入（连线列用等宽字体，保证各级 │ 纵向对齐）
        if (!document.getElementById('gtsys-tree-guide-style')) {
            $('<style id="gtsys-tree-guide-style">' +
                // 引导线降为浅灰：原 #999 比正文还显眼，树线抢了标题
                '.tree-guide{color:#d9dee5;white-space:pre;vertical-align:middle;' +
                'font-family:Consolas,Menlo,"Courier New",monospace;user-select:none}' +
                // 三角 caret（2026-11-20）：原 14×14 白底方框与行首多选框同形，
                // 用户会把它当成"未勾选的复选框"；换成无边框三角后语义唯一。
                // 字号 10px 在 390px 卡片里几乎看不出（实测像一个小圆点），调到 12px。
                '.tree-toggle{display:inline-block;width:14px;height:14px;line-height:14px;' +
                'text-align:center;border:0;background:none;color:#7b8794;' +
                'font-size:12px;cursor:pointer;margin-right:4px;' +
                'vertical-align:middle;user-select:none;box-sizing:border-box}' +
                '.tree-toggle:hover{color:#1ab394}' +
                '</style>').appendTo('head');
        }

        // 数据已按深度优先扁平序（buildTree 重排过 this.data），DOM 行顺序与 rows 一致
        $rows.each(function (idx) {
            var row = rows[idx];
            if (!row) return;
            if (colIndex < 0) return; // 找不到显示列则跳过（不报错）
            var $row = $(this).addClass('tree-row').data('treeLevel', row._level);
            var $td = $row.find('td').eq(colIndex + detailOffset);
            // 卡片模式（mobileResponsive，≤562px）：整行只剩 1 个 `td[colspan]`，各列被拆成
            // `.card-views > .card-view`（含 .title / .value）。原实现按列下标取 td，卡片模式下
            // `.eq(colIndex)` 必然落空 → 直接 return，父子层级在手机上完全消失，折叠开关也丢了。
            // 这里按列标题定位树标题列对应的卡片格，找不到再放弃（不报错）。
            if (!$td.length) {
                var $cells = $row.find('.card-views > .card-view');
                if (!$cells.length) {
                    return;
                }
                var colTitle = '';
                if (visibleCols[colIndex]) {
                    colTitle = visibleCols[colIndex].title || '';
                }
                $td = $cells.filter(function () {
                    return $.trim($(this).find('> .title').text()) === colTitle;
                }).first();
                if (!$td.length) {
                    return;
                }
            }
            // 清空旧连线/开关（重渲染时幂等）
            $td.find('.tree-guide,.tree-toggle').remove();

            // —— 画引导线：根行无前缀；子行 = 祖先延续列 + 本行连接符 ——
            // 末位子节点用 └─，其余用 ├─，可一眼看出节点属于哪一级、是否还有下级
            var level = row._level || 0;
            var guideText = level === 0 ? '' : (row._guide || '') + (row._isLast ? '└─ ' : '├─ ');

            // 卡片模式（mobileResponsive，≤562px）：bootstrap-table 把每个单元格拆成
            // .title（列名）+ .value（值），行内没有引导线的落点 —— 实测 390px 下父子菜单
            // 完全平铺、折叠开关也不见了。层级改用 .value 的左内边距 + 连接符表达，
            // 折叠开关挂到值前面（卡片模式仍能折叠子树）。
            var $cardValue = $td.find('.value').first();
            var $host = $cardValue.length ? $cardValue : $td;
            if ($cardValue.length) {
                $cardValue.css('padding-left', (level * 14) + 'px');
            } else {
                // 层级缩进（2026-11-20）：原实现所有层级统一 padding-left:8px，父级靠方块开关
                // +margin 占位，结果子节点文字比父节点更靠左（实测 87 vs 91），层级看起来是反的。
                // 现按层级递增，子级必然落在父级右侧；引导线随之整体右移，形成阶梯状树列。
                $td.css('padding-left', (8 + level * 18) + 'px');
            }

            if (row._isParent) {
                // 父级节点：三角 caret，展开态 ▾，折叠后变 ▸
                var $btn = $('<span class="tree-toggle" title="展开/折叠">&#9662;</span>');
                $btn.on('click', function (e) {
                    e.stopPropagation();
                    // 计算点击后的目标状态：展开 ⇄ 折叠，避免用点击前状态取反而差一次
                    var target = !$row.hasClass('tree-collapsed');
                    $row.toggleClass('tree-collapsed', target)
                        .find('.tree-toggle').html(target ? '&#9656;' : '&#9662;');
                    // 折叠/展开以"深度优先递归段"为准：其后 _level 更大的连续行即其子树；
                    // 目标折叠时隐藏子树（toggle(false)），目标展开时显示（toggle(true)）
                    var baseLevel = row._level;
                    var j = idx + 1;
                    var $rowsAll = self.$el.find('tbody > tr.tree-row');
                    for (; j < rows.length; j++) {
                        if (rows[j]._level <= baseLevel) break;
                        $rowsAll.eq(j).toggle(!target);
                    }
                });
                // jQuery prepend 依次把内容插到最前：先插折叠开关、后插的引导线会落在其左，
                // 最终单元格呈现 "├─ ▾ 标题" 的次序
                $host.prepend($btn);
            }
            // 引导线最后 prepend，落在最左；叶节点标题紧跟在引导线之后，无多余占位
            if (guideText) {
                $host.prepend($('<span class="tree-guide">' + guideText.replace(/ /g, '&nbsp;') + '</span>'));
            }
        });
    };
})(jQuery);
