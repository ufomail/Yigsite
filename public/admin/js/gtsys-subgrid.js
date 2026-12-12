/**
 * gtsys 主子表单 · 子表网格组件（master-detail subgrid，2026-09-16）
 *
 * 对应生成侧：SubgridRenderer::renderSubgridArea（骨架级 masterform/masterview 与
 * 字段级 field/subgrid.php 共用同一份网格 HTML）。前端只认 DOM 标记，不关心触发来源：
 *
 *   容器   div[data-subgrid][data-subgrid-table][data-subgrid-pk][data-subgrid-fk]
 *          [data-subgrid-sort="sort"][data-subgrid-row-total="amount=qty*price"]
 *          [data-subgrid-readonly]
 *   表头   th[data-subgrid-col] / th.gtsys-subgrid-check / th.gtsys-subgrid-ops
 *   行     tr.gtsys-subgrid-row（服务端回填行 + JS 新增行同构）
 *   单元格 [data-subgrid-cell="字段名"][data-cell-kind="text|number|textarea|switch"]
 *   行主键 input[data-subgrid-pk][data-subgrid-pk-field]（回填行有值，新增行空）
 *   合计   tfoot [data-subgrid-sum="字段名"]
 *   行模板 <script type="text/template" data-subgrid-row>（空值，供克隆新行）
 *
 * 提交契约（后端 base\SubgridService::reconcile 逐行对账，spec §6.1）：
 *   data[<子表表名>] = [ { [从表主键]: 12, 字段: 值, ..., _deleted: 0, _row_sn: 1 }, ... ]
 *   data[<子表表名>_sync] = 1（**全量同步声明**，2026-09-17）：本网格提交的是该子表的全量快照，
 *     数据层级联（service/hooks/cascade_update.php）据此才允许"删除未提交行"。
 *   - 行 DOM 顺序即数组顺序（同时写 _row_sn；从表有 sort/sortid 列时该列落 1..N）；
 *   - 删除行保留在数组中并置 _deleted=1（有主键者后端物理/软删，无主键者后端忽略）；
 *   - 行内字段用 data-subgrid-cell 标记，**不**用 data-field ⇒ 不进入 collectFormData
 *     的平铺收集，避免与主表同名字段冲突（spec §5.4）。
 *
 * 依赖：jQuery（admin 全局 $/jQuery；layadmin 取 layui.jquery）。纯逻辑部分不碰 DOM，
 * 由 tests/js/gtsys-subgrid-test.js 在 Node 沙箱直载断言；DOM 行为由浏览器 E2E 覆盖。
 */
var gtsysSubgrid = (function () {
    'use strict';

    /** jQuery 取值：admin 侧全局；layadmin 侧 layui 自带（tui.js 全篇用 layui.jquery） */
    function jq() {
        if (typeof window === 'undefined') return null;
        if (window.jQuery) return window.jQuery;
        if (window.$) return window.$;
        if (window.layui && window.layui.jquery) return window.layui.jquery;
        if (window.layui && window.layui.$) return window.layui.$;
        return null;
    }

    /** 归一为 jQuery 集合：入参既可是 jQuery 对象，也可是 DOM 节点/选择器 */
    function asJq(x) {
        if (x && typeof x.attr === 'function' && typeof x.find === 'function') return x;
        var $ = jq();
        return $ ? $(x) : null;
    }

    // ==================================================================
    // 一、纯逻辑（无 DOM 依赖：Node 沙箱直测；DOM 层只负责把值喂进来）
    // ==================================================================

    /** 宽松数值化：''/null/undefined/非数字 → 0（合计与行小计用） */
    function num(v) {
        if (v === null || v === undefined || v === '') return 0;
        var n = Number(String(v).replace(/,/g, ''));
        return isNaN(n) ? 0 : n;
    }

    /** 保留两位小数（避免 0.1*3=0.30000000000000004 这类浮点尾数入库） */
    function round2(n) {
        return Math.round((Number(n) || 0) * 100) / 100;
    }

    /**
     * 解析行小计声明（容器 data-subgrid-row-total）："目标列=列A*列B"（如 amount=qty*price）
     * 非法/缺失 → null（不产出小计，spec §8 首批口径）
     */
    function parseRowTotal(spec) {
        if (!spec) return null;
        // 支持 2~4 个因子（如 subtotal=price*qty*discount）：单据小计常带折扣，两因子会算错
        var m = /^([A-Za-z_][A-Za-z0-9_]*)\s*=\s*([A-Za-z_][A-Za-z0-9_]*(?:\s*\*\s*[A-Za-z_][A-Za-z0-9_]*){1,3})$/
            .exec(String(spec).trim());
        if (!m) return null;
        var factors = String(m[2]).split('*');
        for (var i = 0; i < factors.length; i++) { factors[i] = factors[i].trim(); }
        return { target: m[1], factors: factors, a: factors[0], b: factors[1] || '' };
    }

    /**
     * 单元格数组 → 提交契约行对象（纯函数）
     *
     * @param {Array} cells   [{field, value}]，顺序 = 列顺序
     * @param {Object} opts   {pkField, pk, deleted, order, sortCol, rowTotal}
     * @returns {Object} 行对象：主键（有则） + 各字段 + 小计列 + 排序列 + _deleted + _row_sn
     */
    function buildRow(cells, opts) {
        var o = opts || {};
        var row = {};
        var values = {};
        var i, c;

        // 行主键：仅已落库行有值（新增行为空 ⇒ 后端 insert）
        if (o.pk && o.pkField) {
            row[o.pkField] = String(o.pk);
        }
        for (i = 0; i < (cells || []).length; i++) {
            c = cells[i];
            if (!c || !c.field) continue;
            row[c.field] = (c.value === null || c.value === undefined) ? '' : String(c.value);
            values[c.field] = row[c.field];
        }
        // 行小计（配置了才产出；缺列按 0 计）
        var rt = parseRowTotal(o.rowTotal);
        if (rt) {
            row[rt.target] = round2(num(values[rt.a]) * num(values[rt.b]));
        }
        // 排序列：DOM 顺序落库（spec §8）
        if (o.sortCol) {
            row[o.sortCol] = o.order;
        }
        row._deleted = o.deleted ? 1 : 0;
        row._row_sn = o.order;
        return row;
    }

    /** 数值列合计（SUM）：默认排除 _deleted=1 的行（删除行不参与合计） */
    function sumField(rows, field) {
        var total = 0;
        for (var i = 0; i < (rows || []).length; i++) {
            var r = rows[i];
            if (!r || Number(r._deleted) === 1) continue;
            total += num(r[field]);
        }
        return round2(total);
    }

    // ==================================================================
    // 二、DOM 层（jQuery）
    // ==================================================================

    /** 单元格取值：开关取勾选态（1/0），其余取 val()；只读 span 无 val() → 取文本 */
    function cellValue($c, kind) {
        if (kind === 'switch') {
            return $c.prop('checked') ? 1 : 0;
        }
        // 主数据选择器（popup，2026-11-16）：可见框放的是名称文本，真正的键在同 td 的隐藏域里，
        // 隐藏域名 = 单元格动态 id + '_id'（gtsys.openPopup/popupSelected 的既有协议）。
        if (kind === 'popup') {
            var id = $c.attr('id') || '';
            if (id) {
                var $k = $c.closest('td').find('input[name="' + id + '_id"]');
                if ($k.length) {
                    return String($k.val() || '');
                }
            }
            return String($c.attr('data-value') || '');
        }
        var v = $c.val();
        // 只读网格（详情页）里单元格是 <span>：jQuery .val() 对它返回 '' 而不是 undefined，
        // 直接当值用会让"合计"恒为 0（明细 52、合计 0 的自相矛盾）。非表单控件一律回落到文本。
        if (v === undefined || v === null || (v === '' && !$c.is('input,select,textarea'))) {
            v = (typeof $c.text === 'function') ? $c.text() : '';
        }
        return (v === undefined || v === null) ? '' : String(v);
    }

    /** 网格配置（容器属性，一次读全） */
    function gridOpts($grid) {
        return {
            table: $grid.attr('data-subgrid-table') || '',
            pkField: $grid.attr('data-subgrid-pk') || 'id',
            fk: $grid.attr('data-subgrid-fk') || '',
            sortCol: $grid.attr('data-subgrid-sort') || '',
            rowTotal: $grid.attr('data-subgrid-row-total') || ''
        };
    }

    /** 只读判定：显式传参 或 容器带 data-subgrid-readonly */
    function isReadonly($grid, arg) {
        return !!arg || $grid.attr('data-subgrid-readonly') !== undefined;
    }

    /** 当前数据行数（不含行模板） */
    function rowCount($grid) {
        return $grid.find('tbody tr.gtsys-subgrid-row').length;
    }

    /** 收集网格行数组（提交契约，spec §6.1） */
    function collectGrid(gridEl) {
        var $grid = asJq(gridEl);
        if (!$grid || !$grid.length) return [];
        var opts = gridOpts($grid);
        var rows = [];
        var order = 0;
        $grid.find('tbody tr.gtsys-subgrid-row').each(function () {
            var $row = asJq(this);
            order++;
            var cells = [];
            $row.find('[data-subgrid-cell]').each(function () {
                var $c = asJq(this);
                var kind = $c.attr('data-cell-kind') || 'text';
                cells.push({ field: $c.attr('data-subgrid-cell'), value: cellValue($c, kind) });
            });
            var $pk = $row.find('[data-subgrid-pk]');
            rows.push(buildRow(cells, {
                pkField: opts.pkField,
                pk: $pk.length ? ($pk.val() || '') : '',
                deleted: $row.hasClass('gtsys-subgrid-deleted'),
                order: order,
                sortCol: opts.sortCol,
                rowTotal: opts.rowTotal
            }));
        });
        return rows;
    }

    /**
     * 表单级收集：把表单内所有网格合并进提交对象
     * data[<子表表名>] = 行数组（键 = 子表名，与后端 reconcile 的键一致）
     *
     * 同时写**全量同步声明** `data[<子表表名>_sync] = 1`（2026-09-17）：
     * 网格天然持有该子表的全量快照（服务端回填全部行 + 新增行 + 标记删除行都提交），
     * 故显式声明"终态同步"——后端数据层级联（模板 cascade_update.php）**只有**收到本信号
     * （或行级 `_deleted` 标记）时才删除未提交行，避免别处"只提交部分行"时误清同表兄弟数据。
     */
    function collectForm(formEl, fieldObj) {
        var $ = jq();
        var out = fieldObj || {};
        if (!$) return out;
        $(formEl).find('[data-subgrid]').each(function () {
            var $grid = asJq(this);
            var name = $grid.attr('data-subgrid-table');
            if (!name) return;
            out[name] = collectGrid($grid);
            out[name + '_sync'] = 1;
        });
        return out;
    }

    /** layui 控件重渲染（新增行/禁用态变化后，开关/下拉需要重新渲染才是控件形态） */
    function renderControls() {
        if (typeof window === 'undefined' || !window.layui) return;
        if (window.layui.form && typeof window.layui.form.render === 'function') {
            try { window.layui.form.render(); } catch (e) { /* 渲染失败不影响数据收集 */ }
        }
    }

    /** 空行模板 → 新行（清空值/勾选/主键，去掉删除标记） */
    function addRow(gridEl) {
        var $grid = asJq(gridEl);
        if (!$grid) return null;
        var $ = jq();
        var $tpl = $grid.find('script[data-subgrid-row]').first();
        var html = $tpl.length ? ($tpl.html() || '') : '';
        if (!html) return null;
        var $row = $(html);
        $row.find('input[type=text],input[type=number],input[type=password],textarea').val('');
        $row.find('input[type=checkbox]').prop('checked', false);
        $row.find('[data-subgrid-pk]').val('');
        $row.removeClass('gtsys-subgrid-deleted');
        $grid.find('tbody').append($row);
        renderControls();
        refresh($grid);
        return $row;
    }

    /** 删除行 = 标记 _deleted（可再次点击撤销；行不离开 DOM，提交时随数组带标记） */
    function toggleDelete($grid, $row) {
        if (!$row || !$row.length) return;
        var deleted = !$row.hasClass('gtsys-subgrid-deleted');
        $row.toggleClass('gtsys-subgrid-deleted', deleted);
        $row.find('[data-subgrid-cell]').prop('disabled', deleted);
        $row.find('.gtsys-subgrid-del').text(deleted ? '撤销' : '删除');
        refresh($grid);
    }

    /** 行上移/下移（首批不做拖拽，spec §5.3） */
    function moveRow($grid, $row, dir) {
        if (!$row || !$row.length) return;
        var $sib = dir < 0
            ? $row.prevAll('tr.gtsys-subgrid-row').first()
            : $row.nextAll('tr.gtsys-subgrid-row').first();
        if (!$sib.length) return;
        if (dir < 0) { $row.insertBefore($sib); } else { $row.insertAfter($sib); }
        refresh($grid);
    }

    /** 读某行某列的值（行小计用） */
    function valueOfCell($row, field) {
        var $c = $row.find('[data-subgrid-cell="' + field + '"]');
        if (!$c.length) return '';
        return cellValue($c, $c.attr('data-cell-kind') || 'text');
    }

    /** 行小计写回单元格（目标列可见，随行提交） */
    function applyRowTotals($grid) {
        var opts = gridOpts($grid);
        var rt = parseRowTotal(opts.rowTotal);
        if (!rt) return;
        $grid.find('tbody tr.gtsys-subgrid-row').each(function () {
            var $row = asJq(this);
            var product = 1;
            var factors = rt.factors || [rt.a, rt.b];
            for (var i = 0; i < factors.length; i++) {
                product = product * num(valueOfCell($row, factors[i]));
            }
            var $cell = $row.find('[data-subgrid-cell="' + rt.target + '"]');
            if ($cell.length && $cell.is('input,textarea')) {
                // 金额列统一两位小数（2026-11-17 评审：同屏出现 132 / 132.00 两种写法）
                $cell.val(Number(round2(product)).toFixed(2));
            }
        });
    }

    /**
     * 上移/下移按钮可用性（2026-10-19 补）
     *
     * 为什么必须做：`moveRow()` 找不到兄弟行时直接 `return` —— 于是**单行子表**
     * （只有 1 条从表记录，如 `Collect.Site` 的采集流程）点「上移/下移」完全没反应、
     * 也没有任何提示，用户只会判定"这功能坏了"（实测反馈）。
     * 同理首行上移、末行下移也都是静默空转。
     *
     * 口径：首行不能上移、末行不能下移、只有一行时两个都禁用。
     * 两套 class 一起 toggle：`disabled` 给 admin 段的 Bootstrap `.btn`，
     * `layui-btn-disabled` 给 layadmin 段的 `.layui-btn`（两段共用本组件）。
     */
    function refreshMoveButtons($grid) {
        var $rows = $grid.find('tbody tr.gtsys-subgrid-row');
        var n = $rows.length;
        $rows.each(function (i) {
            var $r = asJq(this);
            if (!$r) return;
            var noUp = n <= 1 || i === 0;
            var noDown = n <= 1 || i === n - 1;
            $r.find('.gtsys-subgrid-up')
                .prop('disabled', noUp)
                .toggleClass('disabled layui-btn-disabled', noUp);
            $r.find('.gtsys-subgrid-down')
                .prop('disabled', noDown)
                .toggleClass('disabled layui-btn-disabled', noDown);
        });
    }

    /**
     * 主表汇总回填（2026-11-16）：把子表合计写回主表的只读汇总字段
     *
     * 主表的「品种数 / 总册数 / 商品金额 / 实收金额」是明细的汇总，但这些字段是 readonly，
     * 用户填不了也没值 → 开单时看不到这单多少钱。这里按列名约定回填，**只写 readonly 输入框**。
     */
    function syncMasterTotals($grid) {
        var $ = jq();
        if (!$ || !$grid || !$grid.closest) { return; }
        var $form = $grid.closest('[data-gtsys-form], form');
        if (!$form.length) { return; }   // 详情页没有表单：跳过
        // 直接读 DOM（applyRowTotals 刚写过的值），不经 collectGrid：后者对只读单元格取值口径不同，
        // 会出现"小计 107.46、主表合计 119.40"的错位。
        // 2026-11-17 通用化：行小计列名兼容 subtotal / amount（修理厂用 amount），数量列 qty；
        // 主表汇总字段兼容书店（total_amount/book_count）与汽修（item_amount/receivable_amount）。
        var qty = 0, sub = 0, valid = 0;
        $grid.find('tbody tr.gtsys-subgrid-row').each(function () {
            var $row = asJq(this);
            if (!$row || $row.hasClass('gtsys-subgrid-deleted')) { return; }
            var ref = String(valueOfCell($row, 'book_id') || valueOfCell($row, 'part_id')
                || valueOfCell($row, 'service_item_id') || valueOfCell($row, 'item_name') || '');
            if (ref !== '' && ref !== '0') { valid++; }
            qty += num(valueOfCell($row, 'qty'));
            sub += num(valueOfCell($row, 'subtotal')) + num(valueOfCell($row, 'amount'));
        });
        var fill = {
            item_count: valid, book_count: valid,
            total_qty: round2(qty), qty: round2(qty),
            total_amount: Number(round2(sub)).toFixed(2), amount: Number(round2(sub)).toFixed(2),
            item_amount: Number(round2(sub)).toFixed(2)
        };
        Object.keys(fill).forEach(function (n) {
            var $i = $form.find('[name="' + n + '"]');
            if ($i.length && $i.prop('readonly')) { $i.val(fill[n]); }
        });
        // 提交栏摘要（2026-11-17）：N 行 · 合计 ¥X —— 接车页裁掉结算区后，这是唯一的总价入口
        var $summary = $form.find('[data-gtsys-summary]');
        if ($summary.length) {
            $summary.text(fill.item_count > 0
                ? '明细 ' + fill.item_count + ' 行 · 合计 ¥' + Number(fill.total_amount).toFixed(2)
                : '还没有明细：请至少填一行（名称 + 数量）');
            // 2026-11-18 第 3 轮复测 B9：原实现在**页面刚打开**就给摘要挂 `.is-empty`（红色），
            // 用户还没操作就先看到红字，像自己哪里做错了。提交时的拦截由服务端 assertMasterData
            // 与表单校验负责，这里只保留中性提示色。
            $summary.removeClass('is-empty');
        }
        // 应收 = 合计 − 优惠（只写只读字段；书店叫 pay_amount、修理厂叫 receivable_amount）
        var $total = $form.find('[name="total_amount"], [name="item_amount"]').first();
        var $disc = $form.find('[name="discount_amount"]');
        var $pay = $form.find('[name="pay_amount"], [name="receivable_amount"]');
        if ($pay.length && $pay.prop('readonly')) {
            var t = parseFloat($total.val() || 0) || 0;
            var d = parseFloat($disc.val() || 0) || 0;
            $pay.val((t - d > 0 ? t - d : 0).toFixed(2));
        }
    }

    /** 汇总刷新：上下移按钮可用性 → 行小计 → 底部合计 */
    function refresh(gridEl) {
        var $grid = asJq(gridEl);
        if (!$grid) return;
        refreshMoveButtons($grid);
        // 数量默认 1（2026-11-18 真机评审）：选了服务/商品但数量留空时，行小计恒 0、
        // 保存还会被"数量必须大于 0"拦下。这里在算小计**之前**补默认值，只补空值、不覆盖手填。
        $grid.find('tbody tr.gtsys-subgrid-row').each(function () {
            var $row = asJq(this);
            if (!$row || $row.hasClass('gtsys-subgrid-deleted')) { return; }
            var $qty = $row.find('[data-subgrid-cell="qty"]').first();
            if (!$qty.length || String($qty.val()).trim() !== '') { return; }
            var src = String(valueOfCell($row, 'service_id') || valueOfCell($row, 'product_id')
                || valueOfCell($row, 'book_id') || valueOfCell($row, 'part_id') || '');
            if (src !== '') { $qty.val('1'); }
        });
        // 行小计在只读网格（详情页用 span 渲染）里没有可写控件，若抛错会连带把下面的合计也跳过，
        // 于是出现"明细 52、合计 0"的自相矛盾。这里包一层，保证合计总能算。
        try { applyRowTotals($grid); } catch (e) { /* 只读网格无可写单元格：忽略 */ }
        var rows = collectGrid($grid);
        $grid.find('[data-subgrid-sum]').each(function () {
            var $s = asJq(this);
            var sumKey = $s.attr('data-subgrid-sum');
            var sumVal = sumField(rows, sumKey);
            // 金额类合计统一两位小数（2026-11-17 评审：行内 110.00 / 合计 132 两种写法）
            $s.text(/(amount|subtotal|price|cost)/.test(sumKey)
                ? Number(sumVal || 0).toFixed(2)
                : String(sumVal));
        });
        syncMasterTotals($grid);
    }

    /** 绑定单个网格（幂等：data-subgrid-init 标记，core 与骨架重复调用只生效一次） */
    function bindGrid($grid, readonly) {
        var $ = jq();
        if (!$) return;
        if ($grid.attr('data-subgrid-init') === '1') return;
        $grid.attr('data-subgrid-init', '1');

        if (!readonly) {
            // 空表格预置一行（新增页/无子表数据时直接可录入）
            if (rowCount($grid) === 0) addRow($grid);
            $grid.on('click', '.gtsys-subgrid-add', function () { addRow($grid); });
        // 主数据选择器单元格（popup，2026-11-16）：点「选择」按行分配唯一 id + 建同名隐藏域，
        // 再走既有 gtsys.openPopup(uid) —— 选择页回填协议不用改（value=文本、name=uid_id 隐藏域=键）。
        $grid.on('click', '.gtsys-subgrid-popup', function () {
            var $btn = $(this);
            var $td = $btn.closest('td');
            var $inp = $td.find('[data-cell-kind="popup"]').first();
            if (!$inp.length) { return; }
            var uid = $inp.attr('id');
            if (!uid) {
                uid = 'sgpop' + Date.now().toString(36) + Math.floor(Math.random() * 1e4).toString(36);
                $inp.attr('id', uid);
            }
            if (!$td.find('input[name="' + uid + '_id"]').length) {
                $td.append('<input type="hidden" name="' + uid + '_id" value="">');
            }
            // 联动回填（2026-11-16）：data-popup-sync="目标列:取值列;..."，选中主数据后把整行数据的
            // 取值列写回同行目标单元格。做法：先给同行目标单元格分配 "<uid>_<列名>" id，再把 sync
            // 参数（目标字段名用该 id）拼进选择页 URL —— 选择页的既有协议会逐个调 popupSelected(id, v, v)。
            var syncRaw = $inp.attr('data-popup-sync') || '';
            var base = $inp.attr('data-popup-base') || $inp.attr('data-popup-url') || '';
            if (!$inp.attr('data-popup-base')) { $inp.attr('data-popup-base', base); }
            var $tr = $inp.closest('tr');
            // 数量默认 1（2026-11-18 真机评审）：点「选择」时行内数量为空就先补 1，
            // 这样回填单价后小计/合计立即有数；只补空值，不覆盖手填。
            var $qtyCell = $tr.find('[data-subgrid-cell="qty"]').first();
            if ($qtyCell.length && String($qtyCell.val()).trim() === '') {
                $qtyCell.val('1');
            }
            var pairs = [];
            if (syncRaw) {
                syncRaw.split(';').forEach(function (one) {
                    var p = String(one).split(':');
                    var target = (p[0] || '').trim();
                    var col = (p[1] || '').trim();
                    if (!target || !col) { return; }
                    var $t = $tr.find('[data-subgrid-cell="' + target + '"]').first();
                    if (!$t.length) { return; }
                    $t.attr('id', uid + '_' + target);
                    pairs.push(uid + '_' + target + ':' + col);
                });
            }
            var url = base;
            if (pairs.length) {
                url += (url.indexOf('?') >= 0 ? '&' : '?') + 'sync=' + encodeURIComponent(pairs.join(';'));
            }
            // 来源互斥（2026-11-17 评审）：**不在点选择时清**——先清后取消会留下
            // "无来源但有名称/金额"的脏行（终评 P0）。改为下方 change 监听，回填成功后才清对端。
            $inp.attr('data-popup-url', url);
            if (window.gtsys && typeof window.gtsys.openPopup === 'function') {
                window.gtsys.openPopup(uid);
            }
        });
            $grid.on('click', '.gtsys-subgrid-del', function () { toggleDelete($grid, $(this).closest('tr')); });
            $grid.on('click', '.gtsys-subgrid-up', function () { moveRow($grid, $(this).closest('tr'), -1); });
            $grid.on('click', '.gtsys-subgrid-down', function () { moveRow($grid, $(this).closest('tr'), 1); });
            $grid.on('change', '.gtsys-subgrid-check-all', function () {
                var checked = $(this).prop('checked');
                $grid.find('.gtsys-subgrid-row-check').prop('checked', checked);
            });
            $grid.on('input change', '[data-subgrid-cell]', function () { refresh($grid); });
            // 来源互斥（2026-11-17 评审）：只在"回填了主键"之后清对端——先清后取消会留下
            // 无来源却有名称/金额的脏行（终评 P0）；同一来源重选不动数量，切换来源才重置为 1。
            $grid.on('change', '[data-subgrid-cell]', function () {
                var $cell = $(this);
                var col = $cell.attr('data-subgrid-cell') || '';
                var exclusive = ($grid.attr('data-subgrid-exclusive') || '').split(',');
                if (exclusive.length < 2 || exclusive.indexOf(col) < 0) { return; }
                var $tr = $cell.closest('tr');
                // 只看"文本值非空"：popupSelected 是先写文本、后写 <uid>_id 隐藏域，
                // 若用隐藏域判断，change 触发时还是空值（终评实测互斥不生效的原因）
                if (String($cell.val() || '') === '') { return; }
                var hadOther = false;
                exclusive.forEach(function (other) {
                    if (other === col || !other) { return; }
                    var $other = $tr.find('[data-subgrid-cell="' + other + '"]').first();
                    if (!$other.length) { return; }
                    var oid = $other.attr('id');
                    if (String($other.val() || '') !== '') { hadOther = true; }
                    $other.val('');
                    if (oid) { $tr.find('input[name="' + oid + '_id"]').val(''); }
                });
                // 切换来源时重置数量为 1 —— 但**新来源自己会带数量就不要重置**：
                // 维修项目的 sync 含 qty:std_hours，从配件切回项目时刚同步的 1.2h 会被打回 1
                var syncSpec = $cell.attr('data-popup-sync') || '';
                var providesQty = /(^|;)qty:/.test(syncSpec);
                if (hadOther && !providesQty) {
                    var $qty = $tr.find('[data-subgrid-cell="qty"]').first();
                    if ($qty.length) { $qty.val('1').trigger('change'); }
                } else if (!providesQty) {
                    // 新来源不带数量（配件只带价格）且数量还是空 → 默认 1 件
                    var $qtyEmpty = $tr.find('[data-subgrid-cell="qty"]').first();
                    if ($qtyEmpty.length && String($qtyEmpty.val() || '') === '') {
                        $qtyEmpty.val('1').trigger('change');
                    }
                }
                refresh($grid);
            });
        }
        // 合计显隐（只读网格同样支持）
        $grid.on('click', '.gtsys-subgrid-sum-toggle', function () { $grid.find('tfoot').toggle(); });
        refresh($grid);
    }

    /** 初始化入口：root 内所有网格（readonly 可显式传，也可由容器属性自描述） */
    function init(root, readonly) {
        var $ = jq();
        if (!$) return;
        var $root = $(root);
        $root.find('[data-subgrid]').addBack('[data-subgrid]').each(function () {
            var $grid = asJq(this);
            bindGrid($grid, isReadonly($grid, readonly));
        });
    }

    return {
        // DOM 层（生产 API）
        init: init,
        collectGrid: collectGrid,
        collectForm: collectForm,
        addRow: addRow,
        refresh: refresh,
        // 纯逻辑（Node 沙箱直测）
        num: num,
        round2: round2,
        parseRowTotal: parseRowTotal,
        buildRow: buildRow,
        sumField: sumField
    };
})();

// —— 全局挂载（两套前端共用）——
if (typeof window !== 'undefined') {
    window.gtsysSubgrid = gtsysSubgrid;
    // admin 侧 gtsys 命名空间由 gtsys-core.js 建立；这里补齐两个方法名，
    // 使骨架直接写 gtsys.initSubgrid(...) / gtsys.collectSubgrid(...) 即可
    var gtsys = window.gtsys = window.gtsys || {};
    if (!gtsys.initSubgrid) {
        gtsys.initSubgrid = function ($root, readonly) { return gtsysSubgrid.init($root, readonly); };
    }
    if (!gtsys.collectSubgrid) {
        gtsys.collectSubgrid = function ($grid) { return gtsysSubgrid.collectGrid($grid); };
    }
    gtsys.subgrid = gtsysSubgrid;
}
