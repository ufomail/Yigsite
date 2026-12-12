/**
 * 扫码输入（字段类型 56）—— 2026-10-19 新增
 *
 * 一个输入框 + 一个「扫码」按钮，两种取码方式按**有没有扫码硬件**自动选：
 *
 *   ① **PDA / 扫码枪（有物理扫码键）**：这类设备扫码时会把条码内容以**键盘事件**注入页面
 *      （表现为"极短间隔的一串字符 + Enter"）。本文件在页面级监听 keydown 做**被动探测**：
 *      字符间隔 ≤ 40ms、连续 ≥ 3 个、以 Enter 收尾 ⇒ 判定"存在扫码硬件"，记进 sessionStorage，
 *      并**隐藏所有摄像头按钮**——有硬件键再弹摄像头纯属多余。探测是幂等的、无感，不影响正常打字。
 *   ② **普通电脑 / 手机（无扫码键）**：保留按钮，点击后开摄像头，用浏览器**原生
 *      `BarcodeDetector`** 逐帧识别**二维码与常见一维码**，命中即回填。
 *
 * ⚠ 为什么用原生 `BarcodeDetector`，而不是 jsQR / ZXing / html5-qrcode：
 *   · 需求要**二维码 + 一维码**：jsQR 只支持 QR；ZXing 与 html5-qrcode 是 200~300KB 的整包依赖，
 *     本系统内网/离线部署，不值得为**一个控件**背一个大包；
 *   · `BarcodeDetector` 在 Android Chrome 与主流 PDA 浏览器可用（PDA 正是主场景），桌面 Chrome/Edge 多数可用；
 *   · **不可用时明确降级**（提示改用扫码枪/PDA 键），不静默失败、也不假装能扫。
 *   若将来要在 iOS Safari 等环境也走摄像头，只需在 `decodeLoop` 里换掉那一处解码调用（本文件其余逻辑不动）。
 *
 * ⚠ 两条真实环境约束（文档同步写明，避免"配了却扫不出来"被当成 bug）：
 *   · `getUserMedia` 要求**安全上下文**（HTTPS 或 localhost）。内网走 http 且非 localhost 时，
 *     浏览器的 `navigator.mediaDevices` 直接是 undefined —— 本文件会给出明确提示，而不是静默无反应；
 *   · 摄像头权限被拒（用户点"拒绝"或系统策略禁用）同样给可读提示。
 *
 * 与页面其它部分的契约：
 *   · 输入框必须带 `data-scan-input`，按钮带 `data-scan-for="<字段名>"`（由字段模板输出，两段一致）；
 *   · 回填后派发 `input` 与 `change` 事件 —— 让 `data-rule` 校验、联动、字数统计等既有逻辑**照常生效**，
 *     扫码输入与手工输入在提交/校验上完全等价。
 */
(function (window, document) {
    'use strict';

    // 幂等：同一页面有多个扫码字段时，字段模板会重复输出 <script>，这里保证只初始化一次
    if (window.gtsysScan) {
        return;
    }

    var STORAGE_KEY = 'gtsys_scan_has_hardware';
    var GAP_MS = 40;      // 相邻字符间隔上限（超过即判断为人手逐字敲键盘）
    var MIN_LEN = 3;      // 至少连续这么多个字符才可能是条码内容

    /** 探测状态 */
    var probe = { buf: '', last: 0, timer: 0 };

    /** 是否已判定"有扫码硬件"（跨字段、跨弹窗复用；sessionStorage 让同标签页刷新后仍记得） */
    function hasHardware() {
        try {
            return window.sessionStorage.getItem(STORAGE_KEY) === '1';
        } catch (e) {
            return false;
        }
    }

    /** 标记"有扫码硬件"，并把摄像头按钮全部藏起来 */
    function markHardware() {
        try {
            window.sessionStorage.setItem(STORAGE_KEY, '1');
        } catch (e) {
            /* 隐私模式下 sessionStorage 可能不可写：不影响功能，只是刷新后会重探一次 */
        }
        hideCameraButtons();
    }

    /** 隐藏所有扫码按钮（按钮存在的意义就是"没有硬件键时兜底"） */
    function hideCameraButtons() {
        var btns = document.querySelectorAll('.gtsys-scan-btn');
        for (var i = 0; i < btns.length; i++) {
            btns[i].style.display = 'none';
        }
    }

    /**
     * 被动探测扫码硬件：只看"像扫码枪注入"的输入，人手打字一律不命中
     *
     * 判据（三者同时成立）：相邻字符间隔 ≤ GAP_MS、缓冲区长度 ≥ MIN_LEN、以 Enter 收尾。
     * 命中后只做两件事：记标记 + 隐藏按钮；**不拦截事件**（内容照常进入当前焦点元素）。
     */
    function onProbeKeydown(e) {
        if (hasHardware()) {
            return;
        }
        var now = Date.now();
        if (e.key === 'Enter') {
            if (probe.buf.length >= MIN_LEN && now - probe.last <= GAP_MS * 2) {
                markHardware();
            }
            probe.buf = '';
            probe.last = 0;
            return;
        }
        // 只关心可打印单字符（扫码注入的都是这种）；方向键/功能键不参与
        if (!e.key || e.key.length !== 1) {
            return;
        }
        if (probe.last && now - probe.last > GAP_MS) {
            probe.buf = '';   // 间隔太慢 ⇒ 人手输入，重新计数
        }
        probe.buf += e.key;
        probe.last = now;
        if (probe.buf.length > 64) {
            probe.buf = probe.buf.slice(-64);   // 防长按堆积
        }
    }

    /** 取一个可用的解码器；不支持则 null（调用方负责提示降级） */
    function createDetector() {
        if (typeof window.BarcodeDetector !== 'function') {
            return Promise.resolve(null);
        }
        // 想要的格式：QR + 常见一维码。各浏览器支持面不同，先问能力再构造
        var wanted = ['qr_code', 'code_128', 'code_39', 'code_93', 'ean_13', 'ean_8', 'upc_a', 'upc_e', 'itf', 'codabar'];
        if (typeof window.BarcodeDetector.getSupportedFormats !== 'function') {
            try {
                return Promise.resolve(new window.BarcodeDetector());
            } catch (e) {
                return Promise.resolve(null);
            }
        }
        return window.BarcodeDetector.getSupportedFormats().then(function (list) {
            var formats = wanted.filter(function (f) {
                return list.indexOf(f) >= 0;
            });
            // 一个都匹配不上时退回默认构造（让浏览器自选支持的格式）
            return formats.length ? new window.BarcodeDetector({ formats: formats }) : new window.BarcodeDetector();
        }).catch(function () {
            return null;
        });
    }

    /** 把识别结果写回输入框，并通知所有关心这个值的既有逻辑 */
    function fill(input, code) {
        input.value = code;
        // 派发事件：data-rule 校验、字段联动、字数统计等都挂在这两个事件上
        input.dispatchEvent(new window.Event('input', { bubbles: true }));
        input.dispatchEvent(new window.Event('change', { bubbles: true }));
        input.focus();
    }

    /** 一行可读的提示（不依赖 layer：layadmin 段没有 layer，两段共用同一实现） */
    function tip(msg, isError) {
        var box = document.createElement('div');
        box.style.cssText = 'position:fixed;left:50%;top:24px;transform:translateX(-50%);z-index:99999;'
            + 'max-width:80%;padding:10px 16px;border-radius:4px;font-size:14px;line-height:1.6;'
            + 'box-shadow:0 2px 12px rgba(0,0,0,.2);background:' + (isError ? '#f8d7da' : '#d9edf7')
            + ';color:' + (isError ? '#a94442' : '#31708f') + ';';
        box.textContent = msg;
        document.body.appendChild(box);
        window.setTimeout(function () {
            if (box.parentNode) {
                box.parentNode.removeChild(box);
            }
        }, isError ? 6000 : 3000);
    }

    /**
     * 打开摄像头扫码
     *
     * 流程：能力检测 → 开流 → 遮罩层放 <video> → 逐帧 detect → 命中回填并收尾。
     * 无论成功、取消还是出错，`stop()` 都会关摄像头（避免指示灯常亮、耗电）。
     */
    function openCamera(input) {
        if (!navigator.mediaDevices || typeof navigator.mediaDevices.getUserMedia !== 'function') {
            tip('当前浏览器/地址无法调用摄像头：需要 HTTPS 或 localhost，且浏览器支持 getUserMedia。'
                + '可改用扫码枪或 PDA 的扫码键直接输入。', true);
            return;
        }
        createDetector().then(function (detector) {
            if (!detector) {
                tip('当前浏览器不支持原生条码识别（缺 BarcodeDetector）。'
                    + '可改用扫码枪或 PDA 的扫码键直接输入。', true);
                return;
            }
            navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' }, audio: false })
                .then(function (stream) {
                    startPreview(input, detector, stream);
                })
                .catch(function (err) {
                    var name = (err && err.name) || '';
                    var msg = name === 'NotAllowedError' || name === 'SecurityError'
                        ? '摄像头权限被拒绝。可在浏览器地址栏的站点设置里允许，再重试。'
                        : ('无法打开摄像头（' + (name || '未知错误') + '）。可改用扫码枪或 PDA 的扫码键输入。');
                    tip(msg, true);
                });
        });
    }

    /** 起预览层并开始逐帧识别 */
    function startPreview(input, detector, stream) {
        var mask = document.createElement('div');
        mask.className = 'gtsys-scan-mask';
        mask.style.cssText = 'position:fixed;left:0;top:0;right:0;bottom:0;z-index:99998;'
            + 'background:rgba(0,0,0,.72);display:flex;align-items:center;justify-content:center;';
        mask.innerHTML = '<div style="position:relative;background:#000;border-radius:6px;overflow:hidden;'
            + 'max-width:92vw;max-height:86vh;">'
            + '<video playsinline muted style="display:block;max-width:92vw;max-height:80vh;"></video>'
            + '<div style="padding:10px 12px;color:#fff;font-size:13px;text-align:center;">'
            + '把二维码 / 条形码对准取景框，识别后自动填入'
            + '</div>'
            + '<button type="button" data-scan-close style="position:absolute;right:8px;top:8px;'
            + 'width:32px;height:32px;border:0;border-radius:16px;background:rgba(0,0,0,.55);color:#fff;'
            + 'font-size:18px;line-height:32px;cursor:pointer;">×</button>'
            + '</div>';
        document.body.appendChild(mask);

        var video = mask.querySelector('video');
        var closed = false;
        var raf = 0;

        /** 收尾：停帧、关流、移除遮罩（幂等，可重复调用） */
        function stop() {
            if (closed) {
                return;
            }
            closed = true;
            if (raf) {
                window.cancelAnimationFrame(raf);
            }
            var tracks = stream.getTracks ? stream.getTracks() : [];
            for (var i = 0; i < tracks.length; i++) {
                try {
                    tracks[i].stop();
                } catch (e) {
                    /* 忽略：个别嵌入式浏览器 stop() 会抛 */
                }
            }
            if (mask.parentNode) {
                mask.parentNode.removeChild(mask);
            }
        }

        mask.querySelector('[data-scan-close]').addEventListener('click', stop);
        // 点遮罩空白处也关闭（点内容框不关）
        mask.addEventListener('click', function (e) {
            if (e.target === mask) {
                stop();
            }
        });
        document.addEventListener('keydown', function onEsc(e) {
            if (e.key === 'Escape') {
                stop();
                document.removeEventListener('keydown', onEsc);
            }
        });

        video.srcObject = stream;
        var played = video.play ? video.play() : null;
        if (played && played.catch) {
            played.catch(function () {
                tip('摄像头已启动但预览被浏览器拦截，请再点一次扫码按钮。', true);
                stop();
            });
        }

        /** 逐帧识别：命中即回填并收尾；未命中继续下一帧 */
        function decodeLoop() {
            if (closed) {
                return;
            }
            // 视频尚未就绪时跳过本帧（readyState < 2 表示还没有可用帧）
            if (video.readyState < 2) {
                raf = window.requestAnimationFrame(decodeLoop);
                return;
            }
            detector.detect(video).then(function (codes) {
                if (closed) {
                    return;
                }
                if (codes && codes.length && codes[0].rawValue) {
                    fill(input, codes[0].rawValue);
                    tip('已扫码填入：' + codes[0].rawValue);
                    stop();
                    return;
                }
                raf = window.requestAnimationFrame(decodeLoop);
            }).catch(function () {
                // 单帧解码失败（模糊/瞬间丢焦）不算错误，继续下一帧
                if (!closed) {
                    raf = window.requestAnimationFrame(decodeLoop);
                }
            });
        }
        raf = window.requestAnimationFrame(decodeLoop);
    }

    /** 事件委托：点任一扫码按钮 ⇒ 找它对应的输入框开摄像头 */
    document.addEventListener('click', function (e) {
        var btn = e.target && e.target.closest ? e.target.closest('.gtsys-scan-btn') : null;
        if (!btn) {
            return;
        }
        e.preventDefault();
        var name = btn.getAttribute('data-scan-for') || '';
        // 同一字段可能在页面上出现多次（如弹窗叠弹窗），取同一表单/文档内第一个可见的
        var input = name
            ? (btn.closest('[data-gtsys-form],form') || document).querySelector('[data-scan-input][name="' + name + '"]')
              || document.querySelector('[data-scan-input][name="' + name + '"]')
            : null;
        if (!input) {
            tip('找不到扫码目标输入框（字段名：' + name + '）', true);
            return;
        }
        if (input.readOnly || input.disabled) {
            tip('该字段为只读，不能扫码填入。', true);
            return;
        }
        openCamera(input);
    }, true);

    // 硬件探测只在页面级挂一次；已判定有硬件时直接隐藏按钮，省掉一次无谓点击
    document.addEventListener('keydown', onProbeKeydown, true);
    if (hasHardware()) {
        // DOM 可能还没就绪：在两个时机各试一次（readyState 完整时立刻执行，否则等 DOMContentLoaded）
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', hideCameraButtons);
        } else {
            hideCameraButtons();
        }
    }

    window.gtsysScan = {
        hasHardware: hasHardware,
        hideCameraButtons: hideCameraButtons,
        openCamera: openCamera,
        // 供测试/集成方复用：直接对某个输入框开摄像头或回填
        fill: fill
    };
})(window, document);
