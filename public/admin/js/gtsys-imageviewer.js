/**
 * 通用图片查看/编辑台 —— 全局入口钩子
 *
 * ## 它解决什么
 * 「图片工作台」（`admin/Imageviewer`）是一个**独立页**，本身与任何模块无关；
 * 但"能被任意字段或列表复用"还差一步：**从哪儿点进去**。
 * 逐个字段模板加按钮的代价是改动全部 85 个生成视图（且每个都要 `gen view --force` 重生成）；
 * 而它们在首行都 `{extend name="common/_container"}` —— 于是在**那一个共享片段**里加载本文件，
 * 就同时覆盖了所有页面，**产物零漂移**。
 *
 * ## 三条设计约束
 *   · **不抢已有交互**：图标、头像、二维码这类小图默认跳过（尺寸阈值），
 *     且带 `data-no-viewer` 的元素永不接管 —— 否则会把页面里每张小图都变成入口，反而碍事；
 *   · **不递归**：工作台自己就在 iframe 里，其内部图片不再被接管；
 *   · **不改 DOM 结构**：只挂一个委托的 click 监听（capture 阶段早于业务处理器？
 *     不 —— 用冒泡阶段并在需要时 `stopPropagation`，避免与"点击查看大图"等既有行为打架）。
 *
 * ## 显式用法（推荐给需要精确定位的场景）
 * ```html
 * <!-- 任意元素加 data-image-viewer：点击即打开；值给图片地址，不给则取其 src -->
 * <img src="/uploads/a.png" data-image-viewer>
 * <button data-image-viewer="/uploads/a.png" data-viewer-field="cover">编辑封面</button>
 * ```
 * ```js
 * gtsys.imageViewer.open('/uploads/a.png', 'cover');   // 直接开
 * gtsys.imageViewer.bind(scopeEl);                     // 手动给某个容器挂委托
 * ```
 */
(function (window, document) {
    'use strict';

    /** 小于这个边长的图不接管（图标/头像/徽标） */
    var MIN_EDGE = 80;

    /** 当前页面所在应用目录（URL 第一段）—— 工作台的控制器在各应用下同名 */
    function appDir() {
        var seg = (window.location.pathname || '/').split('/').filter(Boolean);
        return seg.length ? seg[0] : 'admin';
    }

    function viewerUrl(src, field, extra) {
        var q = ['src=' + encodeURIComponent(src)];
        if (field) { q.push('field=' + encodeURIComponent(field)); }
        // 额外参数（如 `act=matting&save=file`）：由调用方给，本层不认识它们的语义
        if (extra) {
            Object.keys(extra).forEach(function (k) {
                if (extra[k] !== undefined && extra[k] !== null && extra[k] !== '') {
                    q.push(encodeURIComponent(k) + '=' + encodeURIComponent(extra[k]));
                }
            });
        }
        q.push('title=' + encodeURIComponent('图片查看 / 编辑'));
        return '/' + appDir() + '/Imageviewer/index.html?' + q.join('&');
    }

    /** 判断某张图是否值得接管 */
    function worth(el) {
        if (!el || el.nodeType !== 1) { return false; }
        if (el.hasAttribute('data-no-viewer')) { return false; }
        // 工作台自己（及 layer 弹窗内的同类页）不接管，防递归
        if (window.name && window.name.indexOf('layui-layer-iframe') === 0) {
            if (/\/Imageviewer\//i.test(window.location.pathname)) { return false; }
        }
        if (!el.getAttribute('src') && !el.getAttribute('data-image-viewer')) { return false; }
        if (el.hasAttribute('data-image-viewer')) { return true; }   // 显式声明：无条件接管
        // ⚠️ **自带点击行为的图不抢**（2026-10-05 实测踩到）：
        // 列表缩略图由 `gtsys-format.js` 的 formatter 渲染，本身就带
        // `onclick="gtsys.previewImage(…)"`（既有灯箱预览）。若这里也接管，
        // 一次点击会**同时弹出灯箱与工作台**两个层 —— 这正是本层自己立的
        // "不抢既有交互"要避免的事。要用工作台打开这类图，显式加 `data-image-viewer`。
        var inline = el.getAttribute('onclick') || '';
        if (inline !== '') { return false; }
        // ⚠️ **按钮/链接里的图不抢**（2026-11-24 实测双弹）：缩略图这类元素把 click 绑在
        // 外层 `<button>` 上，图片自己既没有 `onclick`、`naturalWidth` 又等于原图宽度（≥80），
        // 于是：① 按钮自己的处理打开工作台；② 同一次 click 冒泡到 body，本层委托也接管 → 又开一个。
        // 一次点击弹出两个「图片查看 / 编辑」层（实测 layers=2 / iframes=2）。
        // 祖先已是可点击元素时交给它自己处理即可；要用工作台打开这类图，给它加 `data-image-viewer`。
        if (el.closest && el.closest('button, a, [role="button"]')) { return false; }
        // 用**原始尺寸**判定（不是 CSS 尺寸）：列表缩略图常被 `max-width:50px` 限住，
        // 但它指向的原图可能是 800px —— 按 CSS 尺寸判会把列表整片漏掉。
        var w = el.naturalWidth || el.width || 0;
        var h = el.naturalHeight || el.height || 0;
        return w >= MIN_EDGE && h >= MIN_EDGE;
    }

    /** 看着像图片地址的字符串（用于"文本框型图片字段"的识别） */
    var IMG_RE = /\.(png|jpe?g|gif|webp|bmp|avif)(\?|#|$)/i;

    /**
     * 值是否"像个可访问地址"（2026-11-24）
     *
     * 用来把 `222.png` 这类**纯文件名**与真正的图片地址分开：前者是"文件名 / 存放路径"字段
     * 的常见值，页面上加「查看」只会点开一个打不开的相对路径。判据取宽：有协议头、
     * 以 / 开头、或含路径分隔符都算地址；只有"光秃秃一个文件名"被排除。
     */
    function looksLikeAddress(v) {
        return /^(?:https?:)?\/\//i.test(v) || /^data:/i.test(v) || v.indexOf('/') !== -1;
    }

    /** 工作台唯一的请求通道（与 `app/{app}/view/Imageviewer/index.html` 里的 `{:url("Imageviewer/index")}` 同址） */
    function opEndpoint() {
        return '/' + appDir() + '/Imageviewer/index.html';
    }

    /**
     * **后台批量**提交端点（同控制器、独立动作 `batchQueue`）
     *
     * 队列版批量（IT-20261113-05）只做"提交任务"这一件小事：校验 + `JobService::submit` + 回任务号，
     * 不处理像素、不写文件库。地址与 `opEndpoint()` 同一构造方式（各应用同名控制器）。
     */
    function queueEndpoint() {
        return '/' + appDir() + '/Imageviewer/batchQueue.html';
    }

    /** layer 可能挂在父窗口（弹窗页面里取不到 window.layer），与 {@link api.open} 同一取法 */
    function layerApi() {
        if (window.layer) { return window.layer; }
        try {
            return (window.top && window.top !== window) ? window.top.layer : null;
        } catch (e) {
            return null;   // 跨域父窗口读不到，退化为 window.alert
        }
    }

    /** 转义进 layer.alert 的文件名/错误消息：文件名来自用户上传，不能当 HTML 拼 */
    function escHtml(s) {
        return String(s === undefined || s === null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    /**
     * 发一次工作台 op 请求（POST `Imageviewer/index`）
     *
     * ## 为什么不用 `api.open()`
     * `api.open()` 只是**同步**地开一个 layer iframe（`layer.open` / `window.open`），
     * 返回值是 `undefined`，没有完成回调 —— 批量要"等上一张完成再发下一张"，
     * 它根本给不了这个信号。故这里直接走工作台内部用的**同一条**请求：
     *   · 地址：`/{app}/Imageviewer/index.html`（= 工作台 `OP_URL`）；
     *   · 请求体：`action` + `src` + 动作自己的参数（`white` 的 `color`、`fit` 的 `w/h/mode`）；
     *   · 请求头：`X-Requested-With`（控制器按 isAjax 分流）+ `X-CSRF-Token`（原生 fetch 不走 $.ajaxSetup）。
     * 参数与 `call()` **逐字对齐**，服务端仍是那一套 `ViewerService::run()/apply()`，后端零改动。
     *
     * @param {Object} fields 请求体字段（空串/undefined 不发送）
     * @returns {Promise<Object>} 解析后的 `data`；`code !== 1` / 网络错误一律 reject（消息可直接显示）
     */
    function postOp(fields) {
        return postJson(opEndpoint(), fields);
    }

    /**
     * 发一次 **POST 表单** 请求并解析统一响应 `{code,msg,data}`
     *
     * `postOp()` 与后台批量提交共用这一段：同一个 CSRF 头、同一套错误口径
     * （`code !== 1` / 网络错误一律 reject，消息可直接显示给用户）。
     *
     * @param {string} url    目标地址
     * @param {Object} fields 请求体字段（空串/undefined 不发送）
     * @returns {Promise<Object>} 解析后的 `data`
     */
    function postJson(url, fields) {
        var body = new URLSearchParams();
        Object.keys(fields).forEach(function (k) {
            var v = fields[k];
            if (v !== undefined && v !== null && v !== '') { body.set(k, v); }
        });
        var headers = {
            'X-Requested-With': 'XMLHttpRequest',
            'Content-Type': 'application/x-www-form-urlencoded'
        };
        var meta = document.querySelector('meta[name="csrf-token"]');
        if (meta && meta.content) { headers['X-CSRF-Token'] = meta.content; }
        return fetch(url, { method: 'POST', headers: headers, body: body.toString() })
            .then(function (r) {
                if (!r.ok) { throw new Error('HTTP ' + r.status); }
                return r.json();
            })
            .then(function (j) {
                if (!j || j.code !== 1) { throw new Error((j && j.msg) || '处理失败'); }
                return j.data || {};
            });
    }

    /**
     * 给「文件管理」列表补「抠图 / 白底 / 裁剪居中」三个行内按钮（每行，仅图片）
     *
     * ## 为什么是这里、而不是加个 cd_action
     * 文件管理的列表是生成产物，加行按钮要走动作元数据 + 控制器方法 + 视图重生成；
     * 而本层是**运行时挂载**（同 `bindImageInputs`）：产物零漂移，且判断条件（是不是图片）
     * 用的是行数据本身（`file_type === 1`），比在元数据里表达更直接。
     *
     * ## 行为（三个入口共用一条链路）
     * 点按钮 → 打开工作台并带 `act=<动作>&save=file` 与动作自己的参数，
     * 产出可「存入文件库」（登记进 `cd_file`，刷新列表即可见）：
     *   · 抠图（`act=matting`）：打开即自动抠一次 —— "文件管理里的抠图窗口"；
     *   · 白底（`act=white`）：把透明区填成白色（`color=FFFFFF`）；
     *   · 裁剪居中（`act=fit`）：去纯色边 → 等比缩放 → 居中补白，输出 800×800（`contain`）。
     * 三个动作的**像素处理全在服务端** `ViewerService::apply()`，本层只负责带对参数，
     * 不另起一套保存逻辑 —— 保存仍然只有一个入口：「存入文件库」。
     *
     * ## 只认自己的页面
     * 靠"表格 id = FileTable" + "路径在 /ops/file/ 下"两条同时成立，
     * 避免别的页面碰巧有同名表格时被误挂。
     *
     * ## 另：工具条的批量入口
     * 同一页工具条上还有「批量白底 / 批量裁剪居中」两颗按钮（默认禁用，勾选后启用），
     * 它们的绑定在本函数末尾交给 {@link bindFileBatch} —— 逐张串行调同一批单张动作，
     * 不打开弹窗、也不需要后端新增接口。
     */
    function bindFileList() {
        var $ = window.jQuery;
        if (!$ || !$.fn || !$.fn.bootstrapTable) { return; }
        var $table = $('#FileTable');
        if (!$table.length) { return; }
        // 路径判定要同时认两种写法：多级控制器在 URL 里既可能写成 `Ops/File`，
        // 也可能是 **点号** `Ops.file`（本仓实际用的是点号，实测踩到：只匹配斜杠形式 → 按钮不出现）
        if (!/\/ops[./]file\//i.test(window.location.pathname)) { return; }

        function decorate() {
            var rows;
            try { rows = $table.bootstrapTable('getData'); } catch (e) { return; }
            if (!rows || !rows.length) { return; }
            $table.find('tbody tr').each(function (i) {
                var $tr = $(this);
                if ($tr.data('ivMatting')) { return; }
                var row = rows[i];
                if (!row || !row.filepath) { return; }
                if (Number(row.file_type) !== 1) { return; }          // 仅图片
                if (!IMG_RE.test(String(row.filepath))) { return; }   // 双保险：扩展名也像图片
                $tr.data('ivMatting', true);
                var $cell = $tr.find('td').last();
                if (!$cell.length) { return; }
                // 三颗按钮同处「操作」列：只在本格声明 nowrap，窄屏也不把按钮折成两行。
                // 不走全局样式/新 CSS 文件 —— 这是本层运行时挂载的一处就地表态，别的地方不受影响。
                $cell.css('white-space', 'nowrap');
                $('<button type="button" class="btn btn-xs btn-info" style="margin-left:4px;" title="抠掉背景（可存入文件库）">抠图</button>')
                    .on('click', function (e) {
                        e.preventDefault(); e.stopPropagation();
                        api.open(row.filepath, '', { act: 'matting', save: 'file' });
                    })
                    .appendTo($cell);

                // ── 2026-11-13 新增两个**本地**增强入口（不花钱、无超时）：白底 / 裁剪居中 ──
                // 两者与「抠图」走**同一条**链路：`api.open(..., { act, save: 'file' })`
                // → 工作台把请求发给 `ViewerService::apply()` → 产物落中间态 → 可「存入文件库」。
                // 这里只负责带对参数，像素处理全在服务端（不在前端另起一套保存逻辑）。
                //
                // · white：透明区填白。`color` 必须是 6 位十六进制、不带 `#`（服务端 fail-closed 校验）；
                // · fit  ：去纯色边 → 等比缩放 → 居中补白，输出恰为 800×800（contain 模式）。
                $('<button type="button" class="btn btn-xs btn-info" style="margin-left:4px;" title="把透明背景填成白色（可存入文件库）"><i class="fa fa-square-o"></i> 白底</button>')
                    .on('click', function (e) {
                        e.preventDefault(); e.stopPropagation();
                        api.open(row.filepath, '', { act: 'white', color: 'FFFFFF', save: 'file' });
                    })
                    .appendTo($cell);
                $('<button type="button" class="btn btn-xs btn-info" style="margin-left:4px;" title="去掉纯色边后等比缩放并居中，输出 800×800 白底图（可存入文件库）"><i class="fa fa-crop"></i> 裁剪居中</button>')
                    .on('click', function (e) {
                        e.preventDefault(); e.stopPropagation();
                        api.open(row.filepath, '', { act: 'fit', w: 800, h: 800, mode: 'contain', save: 'file' });
                    })
                    .appendTo($cell);
            });
        }

        // bootstrap-table 每次重载都会重建 tbody → 挂它的事件（不轮询）
        $table.on('post-body.bs.table', function () { setTimeout(decorate, 0); });
        setTimeout(decorate, 800);

        // 同一张表上的「批量白底 / 批量裁剪居中」（工具条里那两颗按钮，见 bindFileBatch）
        bindFileBatch($table);
    }

    /**
     * 「文件管理」工具条的**批量**白底 / 裁剪居中（IT-20261113-04，2026-11-13）
     *
     * ## 两种执行方式（2026-11-14 / IT-20261113-05 起）
     * 点按钮先问一句「后台排队 / 前台逐张」：
     *   · **后台排队**（默认推荐）：把整批丢进队列（`Imageviewer::batchQueue` → `cd_job`），
     *     提交完立即释放浏览器，关页/断网都不影响；进度去「任务中心」看。
     *     这就是 {@link runQueue}，像素处理在 `base\job\handler\ImageEnhanceBatch`；
     *   · **前台逐张**：仍是原来的串行循环（{@link run}），好处是逐张进度就在本页、
     *     且每张会「存入文件库」（后台通道只产中间态，见 `runQueue` 注释的边界）。
     * 没有 layer（弹层不可用）时退回老行为（前台串行），保证不因新分支把按钮弄哑。
     *
     * ## 为什么前台批量是前端串行循环，而不是加一个后端批量接口
     * 单张动作早就有了（`ViewerService::apply()` 的 `white` / `fit`），批量只是"同一请求连发 N 次"。
     * 串行发（上一张 resolve 才发下一张）有三个直接好处：
     *   · 有逐张进度（N 张就是 N 次明确完成信号，进度不是猜的）；
     *   · 不会一次性把几十个请求同时压到 PHP-FPM / 网关，不会拖到超时；
     *   · 单张失败只是这一张 reject，链条继续 —— 天然满足"失败不中断"。
     *
     * ## 为什么不用 `api.open()`（读代码后的结论，不是猜）
     * `api.open()` 只做两件事：拼 URL、`layer.open({type:2, content:url})`（或 `window.open`）。
     * 它是**同步**的、返回 `undefined`，没有任何"这张处理完了"的回调 —— 拿它做串行循环只能靠
     * `setTimeout` 猜时长，既不准也会把请求叠在一起。故这里直接 `fetch` 打**同一个** op 端点
     * （`Imageviewer/index.html`），参数照抄工作台 `call()` 构造的请求体。
     *
     * ## 与单张 `save=file` 的对齐（两步一张）
     * 工作台里 `save=file` 的含义是"编辑完还能点『存入文件库』"，而**编辑产物本身落在
     * `public/tmp/image/`（定时清理的中间态）**。前台批量若只做编辑，几十张产物全在 tmp 里，
     * 文件管理列表根本看不到 —— 那不叫处理完。所以每张走两步：
     *   1) `action=white|fit` → 拿到产物 URL；
     *   2) `action=savefile`（同一个 op 端点）→ 登记进 `cd_file`（同 filepath 不重复登记）。
     * 两步任一失败都算这一张失败，原因原样汇总给用户。
     *
     * ## 不抢别人的页面
     * 门禁与行按钮一致（`#FileTable` + `/ops/file/` 路径），且按钮不存在时直接返回 ——
     * 别的页面即使碰巧有同名 id 也不会被这一段接管。
     *
     * @param {jQuery} $table 文件管理列表
     */
    function bindFileBatch($table) {
        var $ = window.jQuery;
        var $btns = $('#FileTableBatchWhite, #FileTableBatchFit');
        if (!$btns.length) { return; }                       // 本页没有批量按钮（别的页面/旧产物）
        var $bar = $($table.data('toolbar') || '#FileTableToolbar');
        if (!$bar.length) { return; }

        // 记住按钮原本的 title：禁用时换成"请先勾选图片"，重新启用时还原描述
        $btns.each(function () {
            if (!this.getAttribute('data-iv-title')) {
                this.setAttribute('data-iv-title', this.getAttribute('title') || '');
            }
        });

        // 页内状态条（不新起 layer：layer.msg 每次改文字都得重开一层，会闪）
        var $status = $('#FileTableBatchStatus');
        if (!$status.length) {
            $status = $('<span class="text-muted" id="FileTableBatchStatus" style="margin-left:8px;"></span>')
                .appendTo($bar);
        }

        var running = false;   // 批量进行中：忽略重复点击，禁用两颗按钮

        function notifyMsg(text) {
            var L = layerApi();
            if (L && typeof L.msg === 'function') { L.msg(text); return; }
            window.alert(text);
        }

        function notifyAlert(html, title) {
            var L = layerApi();
            if (L && typeof L.alert === 'function') {
                // 失败项多时（几十张）把内容限高滚动，别让弹层顶出屏幕
                L.alert('<div style="max-height:50vh;overflow:auto;">' + html + '</div>',
                    { title: title || '批量处理结果', area: ['560px', 'auto'] });
                return;
            }
            window.alert(String(html).replace(/<br\s*\/?>/gi, '\n'));
        }

        function selections() {
            try { return $table.bootstrapTable('getSelections') || []; } catch (e) { return []; }
        }

        /** 勾选 ≥1 行才启用（与工具条里 `data-check=2` 的既有按钮同一手感） */
        function syncEnabled() {
            if (running) { return; }
            var n = selections().length;
            $btns.prop('disabled', n === 0).each(function () {
                this.setAttribute('title', n === 0
                    ? '请先勾选图片'
                    : (this.getAttribute('data-iv-title') || ''));
            });
        }

        /** 只处理图片行：勾选里混入视频/文件时不发请求（服务端也会拒，但没必要白跑一趟） */
        function imageRows(rows) {
            return rows.filter(function (r) {
                return r && r.filepath
                    && Number(r.file_type) === 1
                    && IMG_RE.test(String(r.filepath));
            });
        }

        /** 串行跑完一批；`kind` = white | fit */
        function run(kind, rows) {
            var imgs = imageRows(rows);
            if (!imgs.length) { notifyMsg('请先勾选图片'); return; }

            var total = imgs.length;
            var skipped = rows.length - total;   // 选择里被跳过的非图片条数（汇总里如实说明）
            var fails = [];
            var ok = 0;

            running = true;
            $btns.prop('disabled', true);
            $status.text('处理中 0/' + total + '…');

            // 批量期间刷新/关页会中断后面的项（已完成的不会回滚）：给浏览器级确认
            var onBeforeUnload = function (e) {
                e.preventDefault();
                e.returnValue = '';
                return '';
            };
            window.addEventListener('beforeunload', onBeforeUnload);

            function step(i) {
                if (i >= total) { return Promise.resolve(); }
                var row = imgs[i];
                var path = String(row.filepath);
                var name = row.file_name || path.split('/').pop().split('?')[0] || ('第 ' + (i + 1) + ' 张');
                // 参数照抄单张入口：white 的 color 必须 6 位十六进制不带 #；fit 默认 800×800 contain
                var body = kind === 'white'
                    ? { action: 'white', src: path, color: 'FFFFFF' }
                    : { action: 'fit', src: path, w: 800, h: 800, mode: 'contain' };
                $status.text('处理中 ' + (i + 1) + '/' + total + '…');
                // Promise.resolve().then(...) 包一层：postOp 若**同步**抛错（如 URLSearchParams/fetch
                // 不可用）也变成 reject，交给下面的 catch 记成"这一张失败"，而不是把整条链打断
                return Promise.resolve().then(function () {
                    return postOp(body);
                }).then(function (data) {
                    // 编辑产物只是 tmp 中间态 → 立刻登记进文件库（同 filepath 不重复登记，重复跑不算错）
                    return postOp({ action: 'savefile', src: data.url });
                }).then(function () {
                    ok++;
                }).catch(function (e) {
                    // 单张失败不中断：记下文件名与原因，继续下一张
                    fails.push({ name: name, msg: (e && e.message) || '未知错误' });
                }).then(function () {
                    return step(i + 1);
                });
            }

            step(0).then(function () {
                running = false;
                window.removeEventListener('beforeunload', onBeforeUnload);

                var summary = '成功 ' + ok + ' 张，失败 ' + fails.length + ' 张';
                var html = summary;
                if (fails.length) {
                    html += '：<br>' + fails.map(function (f) {
                        return '· ' + escHtml(f.name) + '：' + escHtml(f.msg);
                    }).join('<br>');
                }
                if (skipped > 0) {
                    html += '<br>（另有 ' + skipped + ' 条非图片记录未参与处理）';
                }
                $status.text('完成：' + summary + (skipped > 0 ? '，跳过 ' + skipped + ' 条非图片' : ''));
                notifyAlert(html);

                syncEnabled();                                   // 先按当前勾选恢复可用态
                try { $table.bootstrapTable('refresh'); } catch (e) { /* 表格没初始化：忽略 */ }
            }).catch(function (e) {
                // 兜底：汇总步骤自身出错（弹窗不可用等）时，不能让按钮永远停在禁用态
                running = false;
                window.removeEventListener('beforeunload', onBeforeUnload);
                var why = (e && e.message) || '未知错误';
                $status.text('批量处理中断：' + why);
                syncEnabled();
                notifyMsg('批量处理中断：' + why);
            });
        }

        /**
         * **后台排队**跑完一批（IT-20261113-05）：只提交任务，不等处理
         *
         * 请求体只有一项 `items`（JSON 数组：[{src,act,params}]）—— 服务端
         * `Imageviewer::batchQueue()` 做参数校验 + `JobService::submit()`，返回任务号。
         * 提交成功即结束：**不轮询、不占页面**，进度交给任务中心（`/{app}/Job/index`）。
         *
         * ## 与前台通道的差异（如实告知用户，别让人以为文件库里会出现）
         * 后台处理器 `ImageEnhanceBatch` 只做编辑、产物落 `public/tmp/image/`（中间态，
         * 由 `php gtsys image gc` 回收），**不登记 `cd_file`** —— 任务由 CLI/cron 在无会话环境
         * 执行，写 `cd_file` 只会得到 `user_id` 空、`app_dir` 错位的脏记录。
         * 所以提示文案只说"去任务中心看进度"，不说"已存入文件库"。
         *
         * @param {string} kind white | fit
         * @param {Array}  rows 勾选行（可能混入非图片，这里再过一遍 imageRows）
         */
        function runQueue(kind, rows) {
            var imgs = imageRows(rows);
            if (!imgs.length) { notifyMsg('请先勾选图片'); return; }

            // 参数与前台逐张（run 里的 body）**逐字一致**：同一个动作、同一组参数，
            // 只是执行位置从浏览器换到了队列。两种通道的产物因此可以直接对比。
            var items = imgs.map(function (row) {
                var path = String(row.filepath);
                return kind === 'white'
                    ? { src: path, act: 'white', params: { color: 'FFFFFF' } }
                    : { src: path, act: 'fit', params: { w: 800, h: 800, mode: 'contain' } };
            });
            var skipped = rows.length - imgs.length;
            var label = kind === 'fit' ? '裁剪居中' : '白底';

            running = true;
            $btns.prop('disabled', true);
            $status.text('正在提交 ' + items.length + ' 张到后台…');

            Promise.resolve().then(function () {
                // items 走 JSON 串：服务端会按"原文"还原（html_out），与工作台提交 layers 同款
                return postJson(queueEndpoint(), { items: JSON.stringify(items) });
            }).then(function (data) {
                running = false;
                var id = String((data && data.id) || '');
                var n = Number((data && data.count) || items.length);
                var url = (data && data.url) || ('/' + appDir() + '/Job/index.html');

                // 需求原文的提示语：张数 + 任务号 + 去任务中心看进度
                $status.text('已提交 ' + n + ' 张，任务号 #' + id + '，后台执行中（可关本页）');
                notifyAlert(
                    '已提交 <b>' + n + '</b> 张' + escHtml(label) + '任务，任务号 <b>#' + escHtml(id) + '</b>，'
                    + '可在 <a href="' + escHtml(url) + '" target="_blank">任务中心</a> 查看进度。'
                    + '<br><span style="color:#888;">后台执行：提交完即可关闭本页，处理结果不会自动写回文件库'
                    + '（产物是临时中间图，需要入库的图请走单张「存入文件库」）。</span>'
                    + (skipped > 0 ? '<br>另有 ' + skipped + ' 条非图片记录未提交。' : ''),
                    '已提交后台任务'
                );
                syncEnabled();
            }).catch(function (e) {
                // 提交失败：明确报错，不留"以为提交了其实没有"的错觉
                running = false;
                var why = (e && e.message) || '未知错误';
                $status.text('后台提交失败：' + why);
                syncEnabled();
                notifyMsg('后台提交失败：' + why);
            });
        }

        /**
         * 点批量按钮后的**执行方式**选择（后台排队 / 前台逐张）
         *
         * 用 `layer.confirm` 的三键形态；取消 = 什么都不做。没有 layer 时退回前台串行
         * （老行为），这样本文件在极简页面上也不会把按钮弄哑。
         */
        function chooseMode(kind, rows) {
            var L = layerApi();
            if (!L || typeof L.confirm !== 'function') {
                run(kind, rows);
                return;
            }
            var label = kind === 'fit' ? '裁剪居中' : '白底';
            L.confirm(
                '「批量' + label + '」已勾选 <b>' + rows.length + '</b> 条。<br>'
                + '<span style="color:#666;">后台排队：丢给任务队列慢慢跑，提交完即可关页，进度去任务中心看；<br>'
                + '前台逐张：占着本页跑，能看到逐张进度，每张会自动存入文件库，关页即中断。</span>',
                { title: '选择执行方式', btn: ['后台排队处理（推荐）', '前台逐张处理', '取消'] },
                function (index) {
                    if (index === 0) { runQueue(kind, rows); }
                    else if (index === 1) { run(kind, rows); }
                }
            );
        }

        // 委托到工具条容器：按钮后续若被重生成/替换，绑定也不会丢（且不覆盖按钮自身的其它 click）
        $bar.off('click.ivBatch').on('click.ivBatch', '[data-iv-batch]', function (e) {
            e.preventDefault();
            if (running) { return; }
            var kind = String($(this).attr('data-iv-batch') || '');
            if (kind !== 'white' && kind !== 'fit') { return; }
            var rows = selections();
            if (!rows.length) { notifyMsg('请先勾选图片'); return; }
            chooseMode(kind, rows);
        });

        $table.off('.ivBatch').on(
            'check.bs.table.ivBatch uncheck.bs.table.ivBatch '
            + 'check-all.bs.table.ivBatch uncheck-all.bs.table.ivBatch '
            + 'post-body.bs.table.ivBatch',
            syncEnabled
        );

        syncEnabled();
    }

    /**
     * 给**文本框型的图片字段**补一个「查看」按钮
     *
     * 为什么需要：图片字段在**表单**里渲染的是 `<input type="text">`（值是一串地址），
     * 页面上根本没有 `<img>` —— 只靠"点图打开"的话，"能被任意**字段**复用"这半句是空的。
     * 这里按**值的形态**（扩展名）识别，不依赖字段类型元数据，因此对任何页面的任何输入框都成立。
     *
     * 不打扰：`readonly` 的也加（查看详情同样需要看图）；值不是图片地址的一律跳过。
     *
     * 2026-11-24：**只在「值像地址」时注入**（`looksLikeAddress`）。原先只认扩展名，
     * `222.png` 这种「原始文件名」「原始存放路径」也被当成图片地址 —— 点开只会是一个
     * 打不开的相对路径（实测 /admin/Ops.File/update 两处误判）。
     * 地址形态 = 有协议头 / 以 / 开头 / 含路径分隔符。
     *
     * 2026-11-24 晚：**撤掉缩略图**。用户明确"不需要缩略图"——该字段已被 34px 缩略图
     * 占掉一段按钮组宽度，而编辑路径时真正要看的是路径本身；预览交给「查看」按钮即可。
     */
    function bindImageInputs(scope) {
        var root = scope || document.body;
        var inputs = root.querySelectorAll('input[type="text"][name], input[type="text"][data-field]');
        for (var i = 0; i < inputs.length; i++) {
            var el = inputs[i];
            if (el.__ivBtn || el.hasAttribute('data-no-viewer')) { continue; }
            var v = (el.value || '').trim();
            if (!v || !IMG_RE.test(v)) { continue; }
            // 纯文件名（如 222.png）不是可访问地址：加了按钮只会点开坏图
            if (!looksLikeAddress(v)) { continue; }
            el.__ivBtn = true;

            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'btn btn-default';
            btn.title = '查看 / 编辑这张图（抠图、套模板、旋转裁剪）';
            btn.innerHTML = '<i class="fa fa-picture-o"></i> 查看';
            btn.addEventListener('click', function (input) {
                return function (e) {
                    e.preventDefault();
                    api.open((input.value || '').trim(), input.getAttribute('name') || input.getAttribute('data-field') || '');
                };
            }(el));

            // 挂载位置（2026-11-24 对齐修正）：
            //   · 有 `.input-group`（上传 / 选择类字段）：按钮塞进 `.input-group-btn`，与上传/选择按钮
            //     同一行、同高。原先直接 append 到 `.input-group`，在 bootstrap3 的 table 布局里
            //     会成为第 3 个匿名单元格 —— 宽度分不到（把输入框从 327px 挤到 246px）、高度按自身
            //     31px 走（比输入框低 15px），还溢出压到右侧字段（实测 /admin/Ops.File/update）。
            //   · 没有 `.input-group` 的普通文本框：`input.form-control` 是 display:block，按钮必然
            //     独占下一行；给控件列打 `.gtsys-field-inline`，由 gtsys-form.css 的 flex 规则排成一行。
            //     只认 bootstrap 的 `.form-control`（layadmin 的 `.layui-input` 页面结构不同，不打标，
            //     保持原状，避免把 layui 表单挤塌）。
            var group = el.closest ? el.closest('.input-group') : null;
            if (group) {
                var btnWrap = group.querySelector('.input-group-btn');
                (btnWrap || group).appendChild(btn);
            } else if (el.parentNode) {
                el.parentNode.insertBefore(btn, el.nextSibling);
                if (el.classList && el.classList.contains('form-control') && el.parentNode.classList) {
                    el.parentNode.classList.add('gtsys-field-inline');
                }
            }
        }
    }

    /**
     * 工作台**在本应用是否可用**（2026-11-24）
     *
     * 为什么需要：控制器只有 `app\admin` 与 `app\layadmin` 两处，但其余应用（demo / temple / …）
     * 的 `_container.html` 是从 admin 复制来的、**同样引入了本钩子** —— 在那些应用里点图片，
     * 会打开 `<app>/Imageviewer/index.html` 并拿到 **404**（实测 demo 就是）。
     *
     * 判据：对工作台地址发一次 `HEAD`，把结果按应用缓存进 `sessionStorage`（每应用每会话最多 1 次）。
     * 只把 **404** 当"不可用"——401/403（未登录/无权限）说明控制器存在，仍走原路径，
     * 免得把"没权限"误降级成"看不了"。
     */
    var AVAIL_CACHE = {};

    function viewerAvailable(cb) {
        var app = appDir();
        if (Object.prototype.hasOwnProperty.call(AVAIL_CACHE, app)) {
            cb(AVAIL_CACHE[app]);
            return;
        }
        var key = 'gtsysImageviewer.' + app;
        var saved = null;
        try { saved = window.sessionStorage.getItem(key); } catch (e) { /* 隐私模式 */ }
        if (saved === '1' || saved === '0') {
            AVAIL_CACHE[app] = saved === '1';
            cb(AVAIL_CACHE[app]);
            return;
        }
        if (typeof fetch !== 'function') {
            AVAIL_CACHE[app] = true;   // 老浏览器：保持既有行为，不做探测
            cb(true);
            return;
        }
        fetch(opEndpoint(), { method: 'HEAD', credentials: 'same-origin' })
            .then(function (r) { return r.status !== 404; })
            .catch(function () { return true; })   // 网络异常不武断禁用
            .then(function (ok) {
                AVAIL_CACHE[app] = ok;
                try { window.sessionStorage.setItem(key, ok ? '1' : '0'); } catch (e) { /* ignore */ }
                cb(ok);
            });
    }

    /** 实际打开工作台（可用性判定之后才调用） */
    function openNow(src, field, extra) {
        var url = viewerUrl(src, field || '', extra);
        var w = Math.min(window.innerWidth - 80, 1100);
        var h = Math.min(window.innerHeight - 80, 820);
        var layer = window.layer || (window.top && window.top.layer);
        if (layer && typeof layer.open === 'function') {
            // layer 在父窗口时，用父窗口尺寸更稳（弹窗挂在父文档上）
            if (window.top && window.top !== window) {
                w = Math.min(window.top.innerWidth - 80, 1100);
                h = Math.min(window.top.innerHeight - 80, 820);
            }
            layer.open({
                type: 2, title: '图片查看 / 编辑', area: [w + 'px', h + 'px'],
                content: url, maxmin: true, shadeClose: false
            });
        } else {
            window.open(url, '_blank');
        }
    }

    var api = {
        MIN_EDGE: MIN_EDGE,

        /** 打开工作台；`field` 非空时页面会显示「用这张」并把结果回填到该字段 */
        open: function (src, field, extra) {
            if (!src) { return; }
            viewerAvailable(function (ok) {
                if (!ok) {
                    // 降级为灯箱预览（纯查看）：本应用没装工作台控制器，开编辑页只会是 404
                    if (window.gtsys && typeof window.gtsys.previewImage === 'function') {
                        window.gtsys.previewImage(src);
                    } else {
                        window.open(src, '_blank');
                    }
                    return;
                }
                openNow(src, field, extra);
            });
        },

        /** 给容器挂委托（幂等：同一容器只挂一次） */
        bind: function (scope) {
            var root = scope || document.body;
            if (!root || root.__ivBound) { return; }
            root.__ivBound = true;
            root.addEventListener('click', function (e) {
                var el = e.target;
                // 从点击点向上找最近的可接管元素（点在图内的任意位置都算）
                while (el && el !== root && !worth(el)) {
                    if (el.hasAttribute && el.hasAttribute('data-image-viewer')) { break; }
                    el = el.parentNode;
                }
                if (!el || el === root || !worth(el)) { return; }
                var src = el.getAttribute('data-image-viewer') || el.getAttribute('src');
                if (!src) { return; }
                // 显式声明的元素接管后不再冒泡（它多半本身就是个按钮）；
                // 普通 <img> 不阻止冒泡 —— 有的列表点图还要触发行点击，两件事可以并存
                if (el.hasAttribute('data-image-viewer') && el.tagName !== 'IMG') {
                    e.preventDefault();
                    e.stopPropagation();
                }
                api.open(src, el.getAttribute('data-viewer-field') || '');
            }, false);
        },

        /** 给文本框型图片字段补「查看」按钮（见 bindImageInputs 注释） */
        bindInputs: bindImageInputs,

        /** 给「文件管理」列表补「抠图」按钮（见 bindFileList 注释） */
        bindFileList: bindFileList
    };

    // 暴露到 gtsys 命名空间（该对象由 gtsys-action.js 建立；若加载顺序在后则自建占位，稍后合并）
    window.gtsys = window.gtsys || {};
    window.gtsys.imageViewer = api;

    function boot() {
        api.bind(document.body);
        bindImageInputs(document.body);
        bindFileList();
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})(window, document);
