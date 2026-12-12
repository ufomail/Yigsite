/**
 * 安葬单详情：服务项目明细只读块（2026-11-18 第 7 轮评审 D5）
 *
 * 背景：生成器的 view 骨架不渲染 hasMany 子表，详情弹窗只显示表头信息，
 * 用户在明细里录了金额，详情里完全看不到（经理评审："我在子表录了 1200，详情三块里没有它"）。
 *
 * 为什么放独立 JS 而不是内联到视图：视图是 ThinkPHP 模板，内联 JS 里的 `{` `}` 会被
 * 模板引擎当成标签起始（本项目已踩过多次），必须用 `{literal}` 包裹；而视图会被
 * `gen view` 重写 —— 独立文件 + 一行 script 引用最稳（引用行本身不含花括号）。
 *
 * 数据来源：`Burial/items?id=` 只读 JSON（控制器 `items()`，@gen:keep 保护）。
 */
(function () {
    if (typeof jQuery === 'undefined') { return; }
    var m = /[?&]id=(\d+)/.exec(window.location.search || '');
    if (!m) { return; }
    var burialId = m[1];
    var ctxPath = (window.Feng && Feng.ctxPath) ? Feng.ctxPath : '';

    jQuery.getJSON(ctxPath + '/Burial/items?id=' + burialId, function (res) {
        if (!res || res.status !== '00' || !res.data || !res.data.rows || !res.data.rows.length) { return; }
        var rows = res.data.rows;
        var esc = function (s) {
            return String(s === null || s === undefined ? '' : s)
                .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
        };
        var html = '<div class="panel panel-default" style="margin:14px 0 0">'
            + '<div class="panel-heading"><b>服务项目明细</b>'
            + '<span class="text-muted" style="margin-left:10px;font-size:12px">共 ' + rows.length
            + ' 项，合计 ¥' + res.data.total + '</span></div>'
            + '<table class="table table-bordered" style="margin:0">'
            + '<thead><tr><th>服务项目</th><th style="width:80px">数量</th>'
            + '<th style="width:110px">单价</th><th style="width:120px">金额</th><th>备注</th></tr></thead><tbody>';
        rows.forEach(function (r) {
            var qty = Number(r.qty || 0);
            var price = Number(r.price || 0).toFixed(2);
            html += '<tr><td>' + esc(r.item_name || '—') + '</td>'
                + '<td class="text-right">' + qty + '</td>'
                + '<td class="text-right">¥' + price + '</td>'
                + '<td class="text-right">¥' + esc(r.amount_fmt || '0.00') + '</td>'
                + '<td>' + esc(r.remark || '—') + '</td></tr>';
        });
        html += '</tbody></table></div>';

        // 详情页没有 form / .gtsys-form-compact（骨架是 div + 折叠卡），
        // 统一追加到主容器 `.wrapper-content` 末尾（最稳，也最贴近"看完表头看明细"的阅读顺序）。
        // 插到「打印/关闭」按钮行**之前**（2026-11-18 第 42 轮终评 V1）：
        // 详情页骨架的 DOM 顺序是 字段区 → 按钮行 →（本块）。追加到卡片末尾会让
        // 单据明细排到按钮后面，评审读起来像"到按钮就结束了"。这里优先插在按钮行前，
        // 找不到按钮行时退回卡片末尾（不阻断展示）。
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
