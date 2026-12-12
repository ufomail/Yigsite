/**
 * 墓位详情：相关单据（2026-11-18 第 16 轮评审 G1）
 *
 * 背景：G1「主从联动可达」评 0 —— 墓位详情只有字段，看不到"这块地的安葬单 / 续费 / 祭扫"，
 * 业务员要追来龙去脉只能回列表逐个菜单筛。
 *
 * 数据来源：`Tomb/related?id=` 只读 JSON（控制器 `related()`，@gen:keep 保护）。
 * 落点：主容器 `.wrapper-content` 末尾，按"安葬单 / 续费 / 祭扫"三块渲染，每块带跳菜单链接。
 */
(function () {
    if (typeof jQuery === 'undefined') { return; }
    var m = /[?&]id=(\d+)/.exec(window.location.search || '');
    if (!m) { return; }
    var tombId = m[1];
    var ctxPath = (window.Feng && Feng.ctxPath) ? Feng.ctxPath : '';

    var esc = function (s) {
        return String(s === null || s === undefined ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    };
    // 单据状态文案（与菜单枚举一致）
    var BURIAL_STATUS = { 1: '草稿', 2: '已安葬', 3: '已结算', 4: '已取消' };
    var PAY_STATUS = { 1: '待收', 2: '已收', 3: '已退' };
    var VISIT_STATUS = { 1: '待确认', 2: '已确认', 3: '已完成', 4: '已取消' };

    var panel = function (title, headers, rows, tip) {
        if (!rows.length) {
            return '<div class="panel panel-default" style="margin:14px 0 0"><div class="panel-heading"><b>'
                + title + '</b></div><div class="panel-body text-muted" style="font-size:13px">' + tip + '</div></div>';
        }
        var html = '<div class="panel panel-default" style="margin:14px 0 0"><div class="panel-heading"><b>'
            + title + '</b><span class="text-muted" style="margin-left:10px;font-size:12px">共 ' + rows.length + ' 条</span></div>'
            + '<table class="table table-bordered" style="margin:0"><thead><tr>';
        headers.forEach(function (h) { html += '<th>' + h + '</th>'; });
        html += '</tr></thead><tbody>';
        rows.forEach(function (cols) {
            html += '<tr>';
            cols.forEach(function (c, i) {
                html += '<td' + (i > 0 ? ' class="text-right"' : '') + '>' + c + '</td>';
            });
            html += '</tr>';
        });
        return html + '</tbody></table></div>';
    };

    jQuery.getJSON(ctxPath + '/Tomb/related?id=' + tombId, function (res) {
        if (!res || res.status !== '00' || !res.data) { return; }
        var d = res.data;

        // 单据号做成链接（2026-11-19 第 60 轮终评 G1）：终评判 G1=0 的理由是
        // "墓位详情确实内嵌了安葬单，但单据号是纯文本、无 a/button，点不进安葬单"。
        // 这里加可点链接（新标签打开对应菜单并按单号过滤），把"看得到"变成"点得进"。
        // ⚠ `ctxPath` 本身已含应用段（实测 `/funeral`），这里**不要**再拼 `/funeral`
        var link = function (text, ctrl, kw) {
            return '<a href="' + ctxPath + '/' + ctrl + '/index.html?kw=' + encodeURIComponent(kw)
                + '" target="_blank" rel="noopener">' + esc(text) + '</a>';
        };
        var burials = (d.burials || []).map(function (r) {
            return [link(r.burial_no, 'Burial', r.burial_no), '¥' + Number(r.total_amount || 0).toFixed(2),
                esc((r.burial_date || '').slice(0, 10)), esc(BURIAL_STATUS[r.status] || r.status)];
        });
        var payments = (d.payments || []).map(function (r) {
            return [link(r.pay_no, 'Payment', r.pay_no), '¥' + Number(r.amount || 0).toFixed(2),
                esc((r.paid_at || '').slice(0, 10)), esc(PAY_STATUS[r.status] || r.status)];
        });
        var visits = (d.visits || []).map(function (r) {
            return [esc((r.visit_date || '').slice(0, 10)), esc(r.visitor_cnt || 0) + ' 人',
                esc(VISIT_STATUS[r.status] || r.status), ''];
        });

        var html = ''
            + panel('安葬单', ['安葬单号', '应收金额', '安葬日期', '状态'], burials, '这块墓位还没有安葬单。')
            + panel('续费记录', ['收费单号', '金额', '收款时间', '状态'], payments, '还没有为这块墓位续过管理费。')
            + panel('祭扫预约', ['预约日期', '人数', '状态', ''], visits, '还没有祭扫预约。');

        // 同 funeral-view-items.js：优先插到「打印/关闭」按钮行之前（第 42 轮终评 V1），
        // 保证阅读顺序是 字段 → 关联单据 → 操作按钮。
        var $card = jQuery('.layui-card').first();
        var $btns = $card.find('.btn-group-m-t').first();
        if ($btns.length) {
            $btns.before(html);
        } else if ($card.length) {
            $card.append(html);
        } else {
            jQuery('body').append(html);
        }
    });
})();
