/**
 * gtsys 通用交互引擎 · 图片 / 视频 / 音频预览（layer.photos 懒加载 + 自绘回退弹层）
 *
 * 2026-09-08 由原 public/admin/js/gtsys.js 按依赖组拆分（方法文本零改动，仅改包装：
 * 方法挂到全局 gtsys 命名空间；模块间经 gtsys.xxx 运行期调用，加载顺序见
 * app/sys/view/common/_container.html —— 需在 gtsys-core.js 之后加载）。
 * 2026-11-23 增视频/音频播放入口：`previewMedia`（layer 弹层播放器），供字段显示模板
 * row_tpl=video|audio 使用（单元格渲染 `mediaCell` 在 gtsys-format.js，formatter 同模块）。
 */
/* 依赖：gtsys-core.js 先行（window.gtsys 已存在） */
(function () {
    var part = {

    // ================================================================
    // 3.5 图片预览 — 懒加载 layui.layer.photos（点击图片弹层放大）
    // （独立版 layer 2.1 不含 photos，photos 完整实现内置于 layui.all.js；
    //   为不影响全站首屏与 layer v2.1 弹窗，首次点击图片才动态注入 layui.all.js，
    //   加载失败/无 photos 时回退到自绘弹层，保证预览功能不失效）
    // ================================================================

    /** 入参归一为图片 URL 数组：数组原样，字符串按 "|" 拆分，逐项 trim 并去空。
     *  条目可能是 url@@描述 形态（多图描述，2026-09-11）：预览只取 URL 部分，
     *  描述由列表 formatter 作为 alt/title 呈现（见 gtsys.parseUploadItems）。 */
    normalizeImages: function (value) {
        var items;
        if (Object.prototype.toString.call(value) === '[object Array]') {
            items = value.slice();
        } else {
            items = String(value || '').split('|');
        }
        return items.map(function (s) {
            var str = String(s).trim();
            var pos = str.indexOf('@@');
            return pos === -1 ? str : str.substring(0, pos);
        }).filter(function (s) { return s; });
    },

    /** 计算 /admin/js/ 前缀：从页面已加载脚本路径推断（供动态注入 layui.all.js） */
    adminJsBase: function () {
        if (gtsys._adminJsBase) return gtsys._adminJsBase;
        var mark = '/admin/js/';
        var scripts = document.getElementsByTagName('script');
        for (var i = 0; i < scripts.length; i++) {
            var src = scripts[i].src || '';
            var pos = src.indexOf(mark);
            if (pos > -1) {
                gtsys._adminJsBase = src.substring(0, pos + mark.length);
                break;
            }
        }
        if (!gtsys._adminJsBase) {
            // 兜底：找不到标记脚本时按 ctxPath 拼接
            gtsys._adminJsBase = (window.Feng && Feng.ctxPath ? Feng.ctxPath : '') + '/admin/js/';
        }
        return gtsys._adminJsBase;
    },

    /**
     * layui.all.js 懒加载统一入口（一次性，多调用方共享队列）
     * 状态机：0=未开始 1=加载中 2=成功(layui.layer.photos 可用) 3=失败
     */
    _layuiState: 0,
    _layuiQueue: [],

    /** 触发加载（仅未开始时执行一次） */
    _layuiLoad: function () {
        if (gtsys._layuiState !== 0) return;
        gtsys._layuiState = 1;
        var s = document.createElement('script');
        s.src = gtsys.adminJsBase() + 'plugins/layui/layui.all.js';
        s.onload = function () {
            // 以 layer.photos 是否真实可用为准（layui.all 打包层可能因版本差异缺模块）
            gtsys._layuiState = (window.layui && layui.layer && layui.layer.photos) ? 2 : 3;
            gtsys._flushLayuiQueue();
        };
        s.onerror = function () {
            gtsys._layuiState = 3;
            gtsys._flushLayuiQueue();
        };
        document.head.appendChild(s);
    },

    /** 加载结束后按结果分发队列回调 */
    _flushLayuiQueue: function () {
        var q = gtsys._layuiQueue || [];
        gtsys._layuiQueue = [];
        var ok = gtsys._layuiState === 2;
        for (var i = 0; i < q.length; i++) {
            try { (ok ? q[i].ok : q[i].fail)(); } catch (e) { /* 单个回调异常不影响其余 */ }
        }
    },

    /** 就绪后执行 cb（layui.layer.photos），不可用/失败时执行 fb（回退弹层） */
    withLayuiPhotos: function (cb, fb) {
        if (gtsys._layuiState === 2) { cb(); return; }
        if (gtsys._layuiState === 3) { fb(); return; }
        if (gtsys._layuiState === 1) {
            gtsys._layuiQueue.push({ ok: cb, fail: fb });
            return;
        }
        // 未开始：入队并触发加载
        gtsys._layuiQueue.push({ ok: cb, fail: fb });
        gtsys._layuiLoad();
    },

    /** 打开图片放大查看：优先 layui.layer.photos（懒加载），失败回退自绘弹层 */
    previewImages: function (value, start) {
        var items = gtsys.normalizeImages(value);
        if (!items.length) return;
        var idx = Math.min(Math.max(parseInt(start, 10) || 0, 0), items.length - 1);
        gtsys.withLayuiPhotos(function () {
            // layui.layer.photos：多图弹层（左右切换 + 计数），data 每项 {src, thumb}
            layui.layer.photos({
                photos: {
                    data: items.map(function (src) {
                        return { src: src, thumb: src };
                    }),
                    start: idx
                },
                anim: 5,        // 缩放动画
                shade: 0.6,
                shadeClose: true,
                closeBtn: 1
            });
        }, function () {
            // 回退：自绘放大弹层（保留原左右切换交互，见 photosNav）
            gtsys._photosLegacyOpen(items, idx);
        });
    },

    /** 单图：点击页面弹层放大预览 */
    previewImage: function (src) {
        gtsys.previewImages([String(src || '').replace(/^['"]|['"]$/g, '')], 0);
    },

    // ================================================================
    // 3.6 视频 / 音频播放（2026-11-23，字段显示模板 row_tpl=video|audio 的弹层播放）
    // 单元格渲染在 gtsys-format.js 的 mediaCell（与 formatter 同模块，避免跨文件缺函数）
    // ================================================================

    /**
     * 弹层播放视频 / 音频（关闭弹层即销毁媒体元素，播放随之停止）
     *
     * 视频用 `<video controls autoplay>`、音频用 `<audio controls autoplay>`；两者都只
     * 接受**用户点击打开**的场景（浏览器允许该手势下的自动播放）。极端页面没有 layer 时
     * 退化成新标签直接打开原文件，保证功能不失效。
     *
     * @param {String} url  媒体地址
     * @param {String} kind 'video' | 'audio'
     */
    previewMedia: function (url, kind) {
        var u = String(url === null || url === undefined ? '' : url);
        if (!u) return;
        var isAudio = String(kind) === 'audio';
        var src = gtsys.escapeAttr(u);
        var player = isAudio
            ? '<audio controls autoplay preload="metadata" src="' + src + '" style="width:100%;"></audio>'
            : '<video controls autoplay preload="metadata" src="' + src
                + '" style="max-width:100%;max-height:70vh;background:#000;"></video>';
        var title = isAudio
            ? gtsys.t('ui_media_audio_play', '音频播放')
            : gtsys.t('ui_media_video_play', '视频播放');
        if (typeof window.layer === 'undefined') {
            window.open(u, '_blank');
            return;
        }
        layer.open({
            type: 1,
            title: title,
            area: isAudio ? ['420px', 'auto'] : ['80%', '80%'],
            shade: 0.6,
            shadeClose: true,
            closeBtn: 1,
            // 黑底居中：视频纵横比不定，黑底比白底更不容易"看着像坏了"
            content: '<div style="padding:10px;text-align:center;background:#000;">' + player + '</div>'
        });
    },

    // —— 回退实现（layui 不可用时使用）：layer.open 自绘单/多图弹层 ——

    /** 打开自绘放大弹层：items 为 URL 数组，start 为起始索引 */
    _photosLegacyOpen: function (items, start) {
        if (!items.length) return;
        var idx = Math.min(Math.max(parseInt(start, 10) || 0, 0), items.length - 1);

        // 渲染弹层内容：大图 + 上下张切换按钮 + 计数
        function render(i) {
            return '<div style="text-align:center;position:relative;">'
                + (items.length > 1 ? '<span style="position:absolute;left:-52px;top:50%;margin-top:-22px;width:44px;height:44px;line-height:44px;text-align:center;font-size:30px;color:#fff;cursor:pointer;background:rgba(0,0,0,.4);border-radius:50%;user-select:none;" onclick="gtsys.photosNav(' + i + ',-1)">&#8249;</span>' : '')
                + '<img src="' + items[i] + '" style="max-width:85vw;max-height:85vh;" />'
                + (items.length > 1 ? '<span style="position:absolute;right:-52px;top:50%;margin-top:-22px;width:44px;height:44px;line-height:44px;text-align:center;font-size:30px;color:#fff;cursor:pointer;background:rgba(0,0,0,.4);border-radius:50%;user-select:none;" onclick="gtsys.photosNav(' + i + ',1)">&#8250;</span>' : '')
                + '<div style="color:#fff;margin-top:8px;">' + (i + 1) + ' / ' + items.length + '</div>'
                + '</div>';
        }

        // 数据挂到 gtsys 供切换回调读取
        gtsys._photoItems = items;
        var index = layer.open({
            type: 1,
            title: false,
            closeBtn: 1,
            shadeClose: true,
            shade: 0.6,
            content: render(idx),
            success: function (layero) {
                // 记录本次弹层索引，供 photosNav 关闭时使用
                gtsys._photoLayero = layero;
            }
        });
        gtsys._photoIndex = index;
    },

    /** 回退弹层翻页：dir 1 下一页，-1 上一页；关闭当前弹层并重新打开新的 */
    photosNav: function (from, dir) {
        var items = gtsys._photoItems || [];
        if (!items.length) return;
        // 关闭当前弹层，弹出新的（定位清晰、避免复杂的状态同步）
        if (gtsys._photoLayero && gtsys._photoLayero.length) {
            layer.close(gtsys._photoIndex);
        }
        var next = from + dir;
        if (next < 0) next = items.length - 1;
        if (next >= items.length) next = 0;
        gtsys.previewImages(items, next);
    },
    };
    for (var k in part) {
        if (Object.prototype.hasOwnProperty.call(part, k)) { gtsys[k] = part[k]; }
    }
})();
