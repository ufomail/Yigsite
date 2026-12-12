/**
 * 安葬单：不让"已安葬"的墓位被再次选中（2026-11-18 第 44 轮终评 G6 防错）
 *
 * 背景：墓位下拉的选项文本已带状态（`SEED-T001（已安葬）`），但没有硬拦 ——
 * 评审原话"6 个墓位全列出、含 5 个已安葬的"。历史单据回填需要这些选项存在，
 * 所以不能从数据源里删，只能在**选中的那一刻**给反馈：
 *   - 选到"（已安葬）/（已售）/（维护中）"→ 立即提示 + 把该行标红；
 *   - 提交时若仍选中这些状态 → 拦下（服务端 assertMasterData 仍会兜底校验）。
 *
 * 为什么放独立文件：视图里的内联 JS 花括号会被 ThinkPHP 模板当标签解析
 * （本项目已踩过），独立文件 + 一行 script 引用最稳。
 */
(function () {
    if (typeof jQuery === 'undefined') { return; }

    // 允许开单的墓位状态（空闲 / 已售 可以预售后安葬；已安葬 / 维护中 不允许）
    var BLOCKED = /（已安葬）|（维护中）/;

    function checkSelect(sel) {
        var $s = jQuery(sel);
        var text = $s.find('option:selected').text() || '';
        var bad = BLOCKED.test(text);
        $s.closest('.form-group').toggleClass('has-error', bad);
        if (bad) {
            if (!$s.next('.fn-tomb-occupied').length) {
                $s.after('<span class="help-block fn-tomb-occupied">该墓位已安葬或维护中，不能用于新开单</span>');
            }
        } else {
            $s.next('.fn-tomb-occupied').remove();
        }
        return !bad;
    }

    jQuery(function () {
        // 只处理"墓位"字段（name=tomb_id），其它外键不动
        var $sel = jQuery('select[name="tomb_id"]');
        if (!$sel.length) { return; }

        $sel.on('change', function () { checkSelect(this); });
        checkSelect($sel);

        // 提交前拦下（表单是 ajax 提交，拦在 click 捕获阶段）
        jQuery(document).on('click', '[data-gtsys-submit], .gtsys-form-footer button', function (e) {
            var sel = jQuery('select[name="tomb_id"]')[0];
            if (sel && !checkSelect(sel)) {
                e.preventDefault();
                e.stopPropagation();
                if (window.layer && layer.msg) {
                    layer.msg('所选墓位已安葬或维护中，请换一个可用墓位', { icon: 2, time: 2500 });
                } else {
                    alert('所选墓位已安葬或维护中，请换一个可用墓位');
                }
                jQuery(sel).focus();
                return false;
            }
        });
    });
})();
