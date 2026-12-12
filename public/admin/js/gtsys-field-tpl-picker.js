/**
 * 字段管理 · 显示模板快速套用（2026-11-23）
 *
 * 背景：`cd_field.tpl_config` 是 JSON 覆盖层，显示模板（money/link/progress…）只能手写
 * `{"row_tpl":"money","show_tpl":"money"}` —— 模板名一多，用户既记不住也容易拼错。
 * 本层在「模板覆盖配置」JSON 编辑器上方注入两场景下拉（列表 / 详情）+ 套用/清除，
 * **运行时挂载、零生成产物漂移**（同 gtsys-imageviewer 的先例）。
 *
 * 契约：
 *   · 只合并 `row_tpl` / `show_tpl` 两个键，**绝不碰** form_tpl/search_tpl/row_edit_tpl
 *     或用户手写的其它键（JSON 里原有内容原样保留）；
 *   · 下拉选项 =「不改」（保留现状）/「关闭该场景」（写 null）/ 模板名；
 *     手改 JSON 形成的未知值显示为「当前为自定义值」，套用时不覆盖它；
 *   · 套用后同步 textarea 与 jsoneditor 实例（`$ta.data('jsonEditor')`，见 gtsys-form.js
 *     initJsonEditor），保证提交时读到的就是新值；
 *   · 当前 JSON 非法时拒绝套用并提示（不静默覆盖用户内容）。
 *
 * 模板清单必须与 `FieldTplConfig::DISPLAY_ONLY_TEMPLATES` 一致（PHP 守卫
 * `DisplayTemplatesTest::testPickerTemplateListMatchesRegistry` 钉住）；
 * qrcode 无行 formatter，故只出现在「详情」下拉。
 *
 * @param 浏览器全局 `gtsysFieldTplPicker` / CommonJS 双出口（Node 测纯函数）
 * 作者：guangtui
 */
(function (root, factory) {
    'use strict';
    var api = factory(root);
    if (typeof module === 'object' && module.exports) {
        module.exports = api;
    }
    if (root) {
        root.gtsysFieldTplPicker = api;
    }
}(typeof window !== 'undefined' ? window : (typeof globalThis !== 'undefined' ? globalThis : null), function (root) {
    'use strict';

    /**
     * 内置展示模板清单（顺序即下拉顺序）
     * scenes: 该模板支持的场景（qrcode 仅 show —— 无行 formatter）
     */
    var TEMPLATES = [
        { name: 'money',     label: '金额',           scenes: ['row', 'show'] },
        { name: 'link',      label: '链接/联系方式',  scenes: ['row', 'show'] },
        { name: 'colorshow', label: '颜色色块',       scenes: ['row', 'show'] },
        { name: 'progress',  label: '进度条',         scenes: ['row', 'show'] },
        { name: 'code',      label: '代码/JSON',      scenes: ['row', 'show'] },
        { name: 'avatar',    label: '头像',           scenes: ['row', 'show'] },
        { name: 'copy',      label: '可复制文本',     scenes: ['row', 'show'] },
        { name: 'video',     label: '视频播放',       scenes: ['row', 'show'] },
        { name: 'audio',     label: '音频播放',       scenes: ['row', 'show'] },
        { name: 'qrcode',    label: '二维码（仅详情）', scenes: ['show'] },
        { name: 'picapi',    label: '图片（接口合成）', scenes: ['row', 'show'] }
    ];

    /** 特殊下拉值：不改 / 关闭该场景 / 未知自定义值（套用时保留） */
    var KEEP = '__keep__';
    var NULL = '__null__';
    var CUSTOM = '__custom__';

    /** 解析 JSON 文本：空串合法（空对象），顶层必须是对象 */
    function parseObject(text) {
        var raw = String(text === null || text === undefined ? '' : text).trim();
        if (raw === '') {
            return { ok: true, data: {} };
        }
        try {
            var data = JSON.parse(raw);
            if (!data || typeof data !== 'object' || Object.prototype.toString.call(data) === '[object Array]') {
                return { ok: false, data: null };
            }
            return { ok: true, data: data };
        } catch (e) {
            return { ok: false, data: null };
        }
    }

    /** 深拷贝一层（覆盖层只有标量/数组值，浅拷贝足够且避免引用污染） */
    function clone(data) {
        var out = {};
        for (var k in data) {
            if (Object.prototype.hasOwnProperty.call(data, k)) {
                out[k] = data[k];
            }
        }
        return out;
    }

    /** 单个键的写入规则（KEEP / CUSTOM 不动，NULL 写 null，模板名写字符串） */
    function applyKey(out, key, value) {
        if (value === KEEP || value === CUSTOM) {
            return;
        }
        if (value === NULL) {
            out[key] = null;
            return;
        }
        if (typeof value === 'string' && value !== '') {
            out[key] = value;
        }
    }

    /**
     * 合并两个场景的选择到覆盖层
     *
     * @param   {Object} data      现有 tpl_config（会被复制，不改原对象）
     * @param   {String} rowValue  列表下拉值
     * @param   {String} showValue 详情下拉值
     * @returns {Object} 合并后的新对象
     */
    function merge(data, rowValue, showValue) {
        var out = clone(data || {});
        applyKey(out, 'row_tpl', rowValue);
        applyKey(out, 'show_tpl', showValue);
        return out;
    }

    /** 单个键的下拉回显值（缺失 → KEEP；null → NULL；已知模板 → 名字；其余 → CUSTOM） */
    function describeKey(data, key) {
        if (!data || !Object.prototype.hasOwnProperty.call(data, key)) {
            return KEEP;
        }
        var v = data[key];
        if (v === null) {
            return NULL;
        }
        if (typeof v !== 'string') {
            return CUSTOM;
        }
        for (var i = 0; i < TEMPLATES.length; i++) {
            if (TEMPLATES[i].name === v) {
                return v;
            }
        }
        return CUSTOM;
    }

    /** 回显两个下拉的当前值 */
    function describe(data) {
        return {
            row: describeKey(data, 'row_tpl'),
            show: describeKey(data, 'show_tpl')
        };
    }

    /** 某模板是否支持某场景（'row' | 'show'） */
    function hasTemplate(name, scene) {
        for (var i = 0; i < TEMPLATES.length; i++) {
            if (TEMPLATES[i].name === name) {
                return TEMPLATES[i].scenes.indexOf(scene) !== -1;
            }
        }
        return false;
    }

    // ================================================================
    // 浏览器层（Node 测纯函数时不会走到）
    // ================================================================

    function ready(fn) {
        if (typeof document === 'undefined') { return; }
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', fn);
        } else {
            fn();
        }
    }

    /** 取 jsoneditor 实例（可能尚未初始化/无 JSONEditor 资源） */
    function editorOf($ta) {
        var $ = root.jQuery || root.$;
        if (!$) { return null; }
        var ed = $($ta).data('jsonEditor');
        return ed && typeof ed.set === 'function' ? ed : null;
    }

    /**
     * 把合并后的对象写回 textarea + jsoneditor
     *
     * 空对象写成 `{}`（与 initJsonEditor 的空文档语义一致：解析器把空对象当"无覆盖"）。
     * `editor.set()` 不触发 onChange，故 textarea 必须自己同步。
     */
    function writeBack($ta, data) {
        var $ = root.jQuery || root.$;
        var text = Object.keys(data).length ? JSON.stringify(data, null, 2) : '{}';
        $($ta).val(text);
        var ed = editorOf($ta);
        if (ed) {
            try {
                ed.set(JSON.parse(text));
            } catch (e) {
                try { ed.setText(text); } catch (e2) { /* 编辑器异常不阻断表单提交 */ }
            }
        }
        return text;
    }

    function option(value, label, selected) {
        var o = document.createElement('option');
        o.value = value;
        o.textContent = label;
        if (selected) { o.selected = true; }
        return o;
    }

    /** 填充一个场景下拉（模板清单按 scenes 过滤；CUSTOM 由 syncSelects 动态补） */
    function fillSelect(sel, scene) {
        while (sel.firstChild) { sel.removeChild(sel.firstChild); }
        // lay-ignore：字段管理页是 layui 表单，Tab 切换时 form.render() 会把 <select> 换成
        // 全宽 layui 自定义下拉（把本层紧凑的双下拉挤成两行）。加 lay-ignore 保住原生控件。
        sel.setAttribute('lay-ignore', '');
        sel.appendChild(option(KEEP, '（不改）'));
        sel.appendChild(option(NULL, '（关闭该场景）'));
        for (var i = 0; i < TEMPLATES.length; i++) {
            if (TEMPLATES[i].scenes.indexOf(scene) !== -1) {
                sel.appendChild(option(TEMPLATES[i].name, TEMPLATES[i].label));
            }
        }
    }

    /** 设置下拉值；值不在选项里（自定义）时动态补一项「当前为自定义值」 */
    function setSelect(sel, value) {
        var found = false;
        for (var i = 0; i < sel.options.length; i++) {
            if (sel.options[i].value === value) { found = true; break; }
            if (sel.options[i].value === CUSTOM) { sel.removeChild(sel.options[i]); break; }
        }
        if (!found) {
            sel.appendChild(option(CUSTOM, '（当前为自定义值）'));
        }
        sel.value = value;
    }

    /** 从 textarea 回显两个下拉；JSON 非法时返回 null 并提示 */
    function syncSelects($ta, $row, $show, $msg) {
        var parsed = parseObject($ta.val());
        if (!parsed.ok) {
            $msg.text('当前模板覆盖配置不是合法 JSON，请先修正后再套用');
            return null;
        }
        var d = describe(parsed.data);
        setSelect($row[0], d.row);
        setSelect($show[0], d.show);
        return parsed.data;
    }

    /** 初始化（幂等：同一 textarea 只挂一次） */
    function init() {
        var $ = root.jQuery || root.$;
        if (!$ || typeof document === 'undefined') { return; }
        var $ta = $('#tpl_config');
        var $host = $('#tpl_config_json');
        if (!$ta.length || !$host.length || $ta.data('tplPickerReady')) { return; }
        $ta.data('tplPickerReady', true);

        var $box = $(
            '<div class="gtsys-tpl-picker" style="margin:0 0 8px;padding:8px 10px;background:#f8f8f8;'
            + 'border:1px solid #eee;border-radius:3px;">'
            + '<span class="text-muted" style="margin-right:8px;">显示模板快速套用：</span>'
            + '<label style="font-weight:normal;margin-right:4px;">列表</label>'
            + '<select class="form-control" style="display:inline-block;width:auto;height:30px;margin-right:10px;"></select>'
            + '<label style="font-weight:normal;margin-right:4px;">详情</label>'
            + '<select class="form-control" style="display:inline-block;width:auto;height:30px;margin-right:10px;"></select>'
            + '<button type="button" class="btn btn-sm btn-primary"><i class="fa fa-check"></i> 套用</button> '
            + '<button type="button" class="btn btn-sm btn-default">重新读取</button> '
            + '<button type="button" class="btn btn-sm btn-default">清除展示模板</button>'
            + '<div class="text-muted" style="margin-top:4px;"></div>'
            + '</div>'
        );
        var $row = $box.find('select').eq(0);
        var $show = $box.find('select').eq(1);
        var $apply = $box.find('button').eq(0);
        var $reload = $box.find('button').eq(1);
        var $clear = $box.find('button').eq(2);
        var $msg = $box.find('div.text-muted').last();

        fillSelect($row[0], 'row');
        fillSelect($show[0], 'show');
        $host.before($box);
        syncSelects($ta, $row, $show, $msg);

        $apply.on('click', function () {
            var parsed = parseObject($ta.val());
            if (!parsed.ok) {
                $msg.text('当前模板覆盖配置不是合法 JSON，请先修正后再套用');
                return;
            }
            var merged = merge(parsed.data, $row.val(), $show.val());
            writeBack($ta, merged);
            var d = describe(merged);
            $msg.text('已套用：列表=' + labelOf(d.row) + '，详情=' + labelOf(d.show)
                + '（其它 JSON 键原样保留）');
        });

        $reload.on('click', function () {
            var data = syncSelects($ta, $row, $show, $msg);
            if (data !== null) { $msg.text('已按当前 JSON 重新读取'); }
        });

        $clear.on('click', function () {
            var parsed = parseObject($ta.val());
            if (!parsed.ok) {
                $msg.text('当前模板覆盖配置不是合法 JSON，请先修正后再清除');
                return;
            }
            var data = clone(parsed.data);
            delete data.row_tpl;
            delete data.show_tpl;
            writeBack($ta, data);
            syncSelects($ta, $row, $show, $msg);
            $msg.text('已清除 row_tpl / show_tpl（恢复类型默认）');
        });
    }

    /** 下拉值 → 人话（提示用） */
    function labelOf(value) {
        if (value === KEEP) { return '不改'; }
        if (value === NULL) { return '关闭'; }
        if (value === CUSTOM) { return '自定义（未覆盖）'; }
        for (var i = 0; i < TEMPLATES.length; i++) {
            if (TEMPLATES[i].name === value) {
                // 选项文案里的括注（如「二维码（仅详情）」）不重复进提示
                var clean = TEMPLATES[i].label.replace(/（[^）]*）$/, '');
                return clean + '（' + value + '）';
            }
        }
        return value;
    }

    if (root && (root.jQuery || root.$)) {
        ready(init);
    }

    return {
        TEMPLATES: TEMPLATES,
        KEEP: KEEP,
        NULL: NULL,
        CUSTOM: CUSTOM,
        parseObject: parseObject,
        merge: merge,
        describe: describe,
        describeKey: describeKey,
        hasTemplate: hasTemplate,
        labelOf: labelOf,
        init: init,
        _writeBack: writeBack
    };
}));
