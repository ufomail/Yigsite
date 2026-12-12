/**
 * 前台交互脚本（首轮只做表单异步提交）
 * ============================================================================
 * 约定：任何带 data-site-form 的表单都走 fetch，成功后提示并重置；
 * 失败时展示后端返回的 msg（统一响应 {status,msg}）。
 *
 * @author guangtui
 */
(function () {
    'use strict';

    var forms = document.querySelectorAll('[data-site-form]');

    Array.prototype.forEach.call(forms, function (form) {
        form.addEventListener('submit', function (event) {
            event.preventDefault();

            var msg = form.querySelector('.site-form__msg');
            var btn = form.querySelector('button[type="submit"]');

            if (btn) {
                btn.disabled = true;
            }

            fetch(form.action, {
                method: 'POST',
                body: new FormData(form),
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            })
                .then(function (res) { return res.json(); })
                .then(function (data) {
                    if (msg) {
                        msg.textContent = data && data.msg ? data.msg : '提交成功';
                    }
                    if (data && data.status === '00') {
                        form.reset();
                    }
                })
                .catch(function () {
                    if (msg) {
                        msg.textContent = '网络异常，请稍后重试';
                    }
                })
                .then(function () {
                    if (btn) {
                        btn.disabled = false;
                    }
                });
        });
    });
})();

/**
 * 轮播（2026-12-01）
 * ============================================================================
 * 结构来自 block/carousel.html。滚动本身交给原生 scroll-snap（触摸/触控板天然可用），
 * 本脚本只负责：自动播放、指示点同步、前后切换、键盘左右、悬停/聚焦暂停。
 * 尊重 prefers-reduced-motion：减动效用户不自动播放，但仍可手动切换。
 */
(function () {
    'use strict';

    var reduce = window.matchMedia ? window.matchMedia('(prefers-reduced-motion: reduce)') : null;

    Array.prototype.forEach.call(document.querySelectorAll('[data-carousel]'), function (box) {
        var viewport = box.querySelector('.site-carousel__viewport');
        var slides = box.querySelectorAll('.site-carousel__slide');
        var dots = box.querySelectorAll('[data-carousel-dot]');

        if (!viewport || slides.length < 2) {
            return;
        }

        var index = 0;
        var timer = null;
        var seconds = parseInt(box.getAttribute('data-interval'), 10);
        var interval = Math.max(2, isNaN(seconds) ? 5 : seconds) * 1000;
        var autoplay = box.getAttribute('data-autoplay') !== '0'
            && !(reduce && reduce.matches);

        function sync() {
            Array.prototype.forEach.call(dots, function (dot, k) {
                dot.classList.toggle('is-active', k === index);
            });
        }

        function go(i) {
            index = ((i % slides.length) + slides.length) % slides.length;
            viewport.scrollTo({ left: index * viewport.clientWidth, behavior: 'smooth' });
            sync();
        }

        function start() {
            if (!autoplay) {
                return;
            }
            stop();
            timer = window.setInterval(function () { go(index + 1); }, interval);
        }

        function stop() {
            if (timer) {
                window.clearInterval(timer);
                timer = null;
            }
        }

        // 手滑/拖动滚动条后同步当前页（这些不会触发 click）
        var settle = null;
        viewport.addEventListener('scroll', function () {
            if (settle) {
                window.clearTimeout(settle);
            }
            settle = window.setTimeout(function () {
                var width = viewport.clientWidth || 1;
                var next = Math.round(viewport.scrollLeft / width);
                if (next !== index && next >= 0 && next < slides.length) {
                    index = next;
                    sync();
                }
            }, 120);
        }, { passive: true });

        Array.prototype.forEach.call(dots, function (dot) {
            dot.addEventListener('click', function () {
                go(parseInt(dot.getAttribute('data-carousel-dot'), 10) || 0);
                start();
            });
        });

        var prev = box.querySelector('[data-carousel-prev]');
        var next = box.querySelector('[data-carousel-next]');
        if (prev) {
            prev.addEventListener('click', function () { go(index - 1); start(); });
        }
        if (next) {
            next.addEventListener('click', function () { go(index + 1); start(); });
        }

        box.addEventListener('mouseenter', stop);
        box.addEventListener('mouseleave', start);
        box.addEventListener('focusin', stop);
        box.addEventListener('focusout', start);

        box.addEventListener('keydown', function (event) {
            if (event.key === 'ArrowLeft') {
                event.preventDefault();
                go(index - 1);
            } else if (event.key === 'ArrowRight') {
                event.preventDefault();
                go(index + 1);
            }
        });

        sync();
        start();
    });
})();

/**
 * 悬浮联系条（2026-12-01）
 * ============================================================================
 * 滚动超过一屏后淡入，避免遮挡首屏；回顶按钮走平滑滚动。
 * 结构由 block/float-contact.html 输出，本脚本只负责显隐与回顶。
 */
(function () {
    'use strict';

    var bar = document.querySelector('[data-site-float]');
    if (!bar) {
        return;
    }

    var toggle = function () {
        if (window.scrollY > 240) {
            bar.classList.add('is-ready');
        } else {
            bar.classList.remove('is-ready');
        }
    };

    window.addEventListener('scroll', toggle, { passive: true });
    toggle();

    var top = bar.querySelector('[data-float-top]');
    if (top) {
        top.addEventListener('click', function () {
            window.scrollTo({ top: 0, behavior: 'smooth' });
        });
    }
})();


/**
 * 交互区块（2026-12-02，P3）
 * ============================================================================
 * 倒计时 / 价格切换 / 数字滚动 / 前后对比 / 页内目录。
 *
 * 共同底线：**无 JS 时内容仍可读** —— JS 只做增强，不负责"显示内容"。
 * 例如倒计时静态显示截止时间、数字滚动静态显示目标值、前后对比固定 50% 分割。
 * 这与 SiteMotionTest「不靠 opacity/动画藏内容」是同一条原则。
 *
 * 全部用原生 API，不引第三方库（与 carousel 同一套取舍）。
 */
(function () {
    'use strict';

    var reduce = window.matchMedia ? window.matchMedia('(prefers-reduced-motion: reduce)') : null;

    /* —— 倒计时 —— */
    Array.prototype.forEach.call(document.querySelectorAll('[data-countdown]'), function (box) {
        var raw = box.getAttribute('data-target') || '';
        var endedText = box.getAttribute('data-ended') || '';
        // 统一成 Safari 也能解析的形态（"2026-12-31 23:59" → 斜杠）
        var target = Date.parse(raw.replace(/-/g, '/').replace('T', ' '));
        if (isNaN(target)) {
            return;   // 解析失败：保持模板里的静态文本，不覆盖
        }

        var grid = box.querySelector('.site-countdown__grid');
        var out = {
            d: box.querySelector('[data-countdown-unit="d"]'),
            h: box.querySelector('[data-countdown-unit="h"]'),
            m: box.querySelector('[data-countdown-unit="m"]'),
            s: box.querySelector('[data-countdown-unit="s"]')
        };
        if (!grid || !out.d) {
            return;
        }

        function pad(n) {
            return n < 10 ? '0' + n : '' + n;
        }

        function finish() {
            if (endedText !== '') {
                grid.innerHTML = '<p class="site-countdown__ended">' + endedText + '</p>';
            } else {
                out.d.textContent = '0';
                out.h.textContent = '00';
                out.m.textContent = '00';
                out.s.textContent = '00';
            }
        }

        function tick() {
            var diff = target - Date.now();
            if (diff <= 0) {
                finish();
                return;
            }
            var sec = Math.floor(diff / 1000);
            out.d.textContent = String(Math.floor(sec / 86400));
            out.h.textContent = pad(Math.floor((sec % 86400) / 3600));
            out.m.textContent = pad(Math.floor((sec % 3600) / 60));
            out.s.textContent = pad(sec % 60);
            window.setTimeout(tick, 1000);
        }

        tick();
    });

    /* —— 价格切换（月付 / 年付）—— */
    Array.prototype.forEach.call(document.querySelectorAll('[data-pricing-toggle]'), function (box) {
        var buttons = box.querySelectorAll('[data-toggle-cycle]');
        var prices = box.querySelectorAll('[data-toggle-price]');
        if (!buttons.length || !prices.length) {
            return;
        }

        Array.prototype.forEach.call(buttons, function (btn) {
            btn.addEventListener('click', function () {
                var cycle = btn.getAttribute('data-toggle-cycle');
                Array.prototype.forEach.call(buttons, function (b) {
                    b.classList.toggle('is-active', b === btn);
                });
                Array.prototype.forEach.call(prices, function (p) {
                    p.hidden = p.getAttribute('data-toggle-price') !== cycle;
                });
            });
        });
    });

    /* —— 数字滚动：进入视口才动，只跑一次 —— */
    var counters = document.querySelectorAll('[data-counter]');

    function animateCounter(el) {
        var target = parseFloat(el.getAttribute('data-value') || '0');
        var out = el.querySelector('[data-counter-value]');
        if (isNaN(target) || !out) {
            return;
        }
        var decimals = (String(target).split('.')[1] || '').length;
        if (reduce && reduce.matches) {
            out.textContent = target.toFixed(decimals);
            return;
        }

        var startAt = null;
        var duration = 1200;

        function step(ts) {
            if (startAt === null) {
                startAt = ts;
            }
            var progress = Math.min(1, (ts - startAt) / duration);
            var eased = 1 - Math.pow(1 - progress, 3);
            out.textContent = (target * eased).toFixed(decimals);
            if (progress < 1) {
                window.requestAnimationFrame(step);
            } else {
                out.textContent = target.toFixed(decimals);
            }
        }

        window.requestAnimationFrame(step);
    }

    if (counters.length) {
        if ('IntersectionObserver' in window) {
            var counterObserver = new IntersectionObserver(function (entries) {
                entries.forEach(function (entry) {
                    if (entry.isIntersecting) {
                        animateCounter(entry.target);
                        counterObserver.unobserve(entry.target);
                    }
                });
            }, { threshold: 0.35 });
            Array.prototype.forEach.call(counters, function (el) {
                counterObserver.observe(el);
            });
        }
        // 没有 IntersectionObserver：保持模板里的静态数值（不主动改写）
    }

    /* —— 前后对比：range 驱动分割线（键盘可操作）—— */
    Array.prototype.forEach.call(document.querySelectorAll('[data-before-after]'), function (box) {
        var range = box.querySelector('[data-ba-range]');
        var before = box.querySelector('[data-ba-before]');
        var handle = box.querySelector('.site-ba__handle');
        if (!range || !before) {
            return;
        }

        function sync() {
            var value = parseInt(range.value, 10);
            if (isNaN(value)) {
                value = 50;
            }
            value = Math.max(0, Math.min(100, value));
            before.style.width = value + '%';
            if (handle) {
                handle.style.left = value + '%';
            }
        }

        range.addEventListener('input', sync);
        range.addEventListener('change', sync);
        sync();
    });

    /* —— 页内目录：扫描页面二级标题 —— */
    Array.prototype.forEach.call(document.querySelectorAll('[data-toc]'), function (nav) {
        var list = nav.querySelector('[data-toc-list]');
        var main = document.querySelector('main') || document.body;
        if (!list) {
            return;
        }

        var heads = Array.prototype.filter.call(main.querySelectorAll('h2'), function (h) {
            return (h.textContent || '').trim() !== '' && !h.closest('[data-toc]');
        });

        if (!heads.length) {
            // 页面没有二级标题：整块隐藏，不留一个空壳
            nav.style.display = 'none';
            return;
        }

        heads.forEach(function (h, i) {
            if (!h.id) {
                h.id = 'site-sec-' + (i + 1);
            }
            var li = document.createElement('li');
            var a = document.createElement('a');
            a.href = '#' + h.id;
            a.textContent = (h.textContent || '').trim();
            li.appendChild(a);
            list.appendChild(li);
        });

        if ('IntersectionObserver' in window) {
            var links = list.querySelectorAll('a');
            var tocObserver = new IntersectionObserver(function (entries) {
                entries.forEach(function (entry) {
                    if (!entry.isIntersecting) {
                        return;
                    }
                    Array.prototype.forEach.call(links, function (link) {
                        link.classList.toggle('is-active', link.getAttribute('href') === '#' + entry.target.id);
                    });
                });
            }, { rootMargin: '-80px 0px -70% 0px' });
            heads.forEach(function (h) {
                tocObserver.observe(h);
            });
        }
    });
})();

/**
 * 图片放大浏览（lightbox，2026-12-02）
 * ============================================================================
 * 方案 A：详情页「封面 + 正文图」与图集区块点击就地放大，支持左右切换。
 * 触发标记：容器上的 data-lightbox-group（图集区块用 block_key 区分同页多组）。
 * 降级：浏览器不支持 <dialog> 时本脚本直接不接管 —— 图集的 <a> 仍在新标签页打开原图；
 *       正文图在无 JS 时完整显示，只是不能放大（与「无 JS 内容仍可读」底线一致）。
 */
(function () {
    'use strict';

    if (typeof window.HTMLDialogElement === 'undefined'
        || typeof document.createElement('dialog').showModal !== 'function') {
        return;
    }

    var groups = document.querySelectorAll('[data-lightbox-group]');
    if (!groups.length) {
        return;
    }

    var dialog = null;
    var imgEl = null;
    var countEl = null;
    var prevBtn = null;
    var nextBtn = null;
    var items = [];
    var index = 0;
    var lastFocus = null;

    /* 首次打开时才建 DOM：没有图片的页面不产生多余节点 */
    function build() {
        dialog = document.createElement('dialog');
        dialog.className = 'site-lightbox';
        dialog.setAttribute('aria-label', '图片查看');
        dialog.innerHTML =
            '<button type="button" class="site-lightbox__close" aria-label="关闭">×</button>'
            + '<button type="button" class="site-lightbox__nav site-lightbox__prev" aria-label="上一张">‹</button>'
            + '<img class="site-lightbox__img" alt="">'
            + '<button type="button" class="site-lightbox__nav site-lightbox__next" aria-label="下一张">›</button>'
            + '<span class="site-lightbox__count" aria-live="polite"></span>';
        document.body.appendChild(dialog);

        imgEl = dialog.querySelector('.site-lightbox__img');
        countEl = dialog.querySelector('.site-lightbox__count');
        prevBtn = dialog.querySelector('.site-lightbox__prev');
        nextBtn = dialog.querySelector('.site-lightbox__next');

        dialog.querySelector('.site-lightbox__close').addEventListener('click', close);
        prevBtn.addEventListener('click', function () {
            step(-1);
        });
        nextBtn.addEventListener('click', function () {
            step(1);
        });

        /* 点遮罩关闭、点图片不关闭（避免误触） */
        dialog.addEventListener('click', function (event) {
            if (event.target === dialog) {
                close();
            }
        });

        /* 关闭：恢复滚动、清掉大图、焦点回到触发的那张图 */
        dialog.addEventListener('close', function () {
            document.body.classList.remove('site-lightbox-open');
            imgEl.removeAttribute('src');
            if (lastFocus && typeof lastFocus.focus === 'function') {
                lastFocus.focus();
            }
        });

        /* 键盘左右；Esc 由 dialog 原生 cancel 处理 */
        document.addEventListener('keydown', function (event) {
            if (!dialog.open) {
                return;
            }
            if (event.key === 'ArrowLeft') {
                event.preventDefault();
                step(-1);
            } else if (event.key === 'ArrowRight') {
                event.preventDefault();
                step(1);
            }
        });

        /* 移动端左右滑动：横向位移 > 40px 且明显大于纵向才算翻页 */
        var startX = 0;
        var startY = 0;

        dialog.addEventListener('touchstart', function (event) {
            if (event.touches.length) {
                startX = event.touches[0].clientX;
                startY = event.touches[0].clientY;
            }
        }, { passive: true });

        dialog.addEventListener('touchend', function (event) {
            if (!event.changedTouches.length) {
                return;
            }
            var dx = event.changedTouches[0].clientX - startX;
            var dy = event.changedTouches[0].clientY - startY;
            if (Math.abs(dx) > 40 && Math.abs(dx) > Math.abs(dy)) {
                step(dx < 0 ? 1 : -1);
            }
        }, { passive: true });
    }

    /* 收集组内所有图片（按 DOM 顺序，封面在前、正文在后） */
    function collect(group) {
        return Array.prototype.map.call(group.querySelectorAll('img'), function (img) {
            return {
                src: img.getAttribute('src') || '',
                alt: img.getAttribute('alt') || ''
            };
        }).filter(function (item) {
            return item.src !== '';
        });
    }

    function render() {
        var item = items[index];
        if (!item) {
            return;
        }

        imgEl.classList.add('is-loading');
        imgEl.onload = function () {
            imgEl.classList.remove('is-loading');
        };
        imgEl.onerror = function () {
            imgEl.classList.remove('is-loading');
        };
        imgEl.src = item.src;
        imgEl.alt = item.alt;

        countEl.textContent = items.length > 1 ? (index + 1) + ' / ' + items.length : '';
        prevBtn.hidden = items.length < 2;
        nextBtn.hidden = items.length < 2;
    }

    function step(direction) {
        if (items.length < 2) {
            return;
        }
        index = (index + direction + items.length) % items.length;
        render();
    }

    function open(group, at) {
        if (!dialog) {
            build();
        }

        items = collect(group);
        if (!items.length) {
            return;
        }

        index = Math.max(0, Math.min(at, items.length - 1));
        lastFocus = document.activeElement;

        render();
        dialog.showModal();
        document.body.classList.add('site-lightbox-open');
    }

    function close() {
        if (dialog && dialog.open) {
            dialog.close();
        }
    }

    /* 事件委托：点组内图片或图集的 <a> 都命中；其它链接不受影响 */
    Array.prototype.forEach.call(groups, function (group) {
        group.addEventListener('click', function (event) {
            var target = event.target;
            if (!target) {
                return;
            }

            var img = null;
            if (target.tagName === 'IMG') {
                img = target;
            } else if (target.closest) {
                var link = target.closest('a[data-lightbox]');
                if (link) {
                    img = link.querySelector('img');
                }
            }

            if (!img) {
                return;
            }

            var all = group.querySelectorAll('img');
            var at = Array.prototype.indexOf.call(all, img);
            if (at < 0) {
                return;
            }

            /* 图集：拦掉 <a target="_blank"> 的新标签页，改为就地放大 */
            event.preventDefault();
            open(group, at);
        });
    });
})();

/**
 * 区块动效（2026-12-08）
 * ============================================================================
 * 结构来自 `Base::wrapBlockKey()`：`.site-motion[data-motion][data-motion-trigger]`。
 * 本脚本只负责「何时加 `.is-motion-in`」这个播放开关，动画本身全在 motion.css：
 *
 *   · scroll —— IntersectionObserver 进入视口播一次；once=0 时离开视口可重播
 *   · load   —— 页面加载即播（首屏区块）
 *   · hover  —— 移入播放、移出复位（可重复播放）
 *   · click  —— 点击播放 / 再点复位
 *
 * 底线：**没有 JS 就不会加类，也就没有动画，内容始终可见** —— 与 tokens.css
 * 动效系统「不靠 opacity: 0 藏内容」是同一条原则（SiteBlockMotionTest 守着）。
 * 对外暴露 `window.SiteMotion`，供 `/blocks` 演示页手动重播。
 */
(function () {
    'use strict';

    /**
     * 子项容器清单（与 motion.css 的 :where(...) 列表一致）
     *
     * 只给「错峰」预设使用：给容器下的直接子项编号 --motion-i，
     * CSS 用 `calc(var(--motion-delay) + var(--motion-i) * var(--motion-stagger))` 算延迟。
     */
    var STAGGER_BOXES = [
        '.site-grid', '.site-bento', '.site-stats', '.site-steps', '.site-timeline',
        '.site-gallery', '.site-logos', '.site-quicklinks', '.site-downloads',
        '.site-faq', '.site-accordion', '.site-spec', '.site-list', '.site-story',
        '.site-carousel__track'
    ].join(',');

    /** 给错峰预设的子项编号（超过 12 个之后不再递增，避免末尾子项等太久） */
    function markStagger(el) {
        var preset = el.getAttribute('data-motion') || '';
        if (preset.indexOf('stagger') !== 0) {
            return;
        }

        Array.prototype.forEach.call(el.querySelectorAll(STAGGER_BOXES), function (box) {
            Array.prototype.forEach.call(box.children, function (child, i) {
                child.style.setProperty('--motion-i', String(Math.min(i, 12)));
            });
        });
    }

    /**
     * 播放（可重复调用）
     *
     * 先移除再强制重排再加回：浏览器才不会把"类一直在"当成没有变化而跳过重播。
     */
    function play(el) {
        if (!el) {
            return;
        }

        markStagger(el);
        el.classList.remove('is-motion-in');
        /* 读一次布局属性，强制浏览器提交"移除类"这一帧（重播必需） */
        void el.offsetWidth;
        el.classList.add('is-motion-in');
    }

    /** 复位（离开视口 / 鼠标移出）：内容回到无动画的常态，不隐藏 */
    function reset(el) {
        if (el) {
            el.classList.remove('is-motion-in');
        }
    }

    /** 记住事件监听，解绑时才能逐个摘掉（重复 attach 不会叠加处理器） */
    function listen(el, type, fn) {
        var ctl = el.__motionCtl;
        el.addEventListener(type, fn);
        ctl.handlers.push([type, fn]);
    }

    /**
     * 解除上一次绑定
     *
     * 演示页每次调参数都会重新 attach；不先解绑就会叠加
     * IntersectionObserver 与事件监听（同一块被播多次、且观察者在内存里堆积）。
     */
    function detach(el) {
        var ctl = el.__motionCtl;
        if (!ctl) {
            return;
        }
        if (ctl.observer) {
            ctl.observer.disconnect();
        }
        ctl.handlers.forEach(function (pair) {
            el.removeEventListener(pair[0], pair[1]);
        });
        el.__motionCtl = null;
        el.removeAttribute('data-motion-bound');
    }

    /** 绑定单个区块的触发方式 */
    function attach(el) {
        if (!el) {
            return;
        }
        if (el.getAttribute('data-motion-bound') === '1') {
            return;
        }

        detach(el); // 触发方式/预设可能刚被改过
        el.setAttribute('data-motion-bound', '1');
        el.__motionCtl = { handlers: [], observer: null };

        var trigger = el.getAttribute('data-motion-trigger') || 'scroll';
        var once = el.getAttribute('data-motion-once') === '1';
        var loop = el.getAttribute('data-motion-loop') === '1';

        if (trigger === 'load') {
            play(el);
            return;
        }

        if (trigger === 'hover') {
            listen(el, 'mouseenter', function () { play(el); });
            listen(el, 'mouseleave', function () { reset(el); });
            return;
        }

        if (trigger === 'click') {
            listen(el, 'click', function (event) {
                /* 只处理落在区块本身/空白处的点击：点链接、按钮时不拦截也不重播，
                   避免"想点 CTA 却被动画吃掉一次点击" */
                var tag = event.target && event.target.tagName ? event.target.tagName.toUpperCase() : '';
                if (tag === 'A' || tag === 'BUTTON' || tag === 'INPUT' || tag === 'SELECT' || tag === 'TEXTAREA') {
                    return;
                }
                if (el.classList.contains('is-motion-in')) {
                    reset(el);
                } else {
                    play(el);
                }
            });
            return;
        }

        /* 默认 scroll：不支持 IntersectionObserver 的老浏览器直接播到终态，
           不能停在"没播"的状态（本方案没有隐藏态，所以其实也不会卡内容） */
        if (!('IntersectionObserver' in window)) {
            play(el);
            return;
        }

        /* 观察对象必须是**有盒子的元素**：锚点层是 display:contents（不生成盒子），
           直接 observe 它会永远不命中（2026-12-08 实测）。故观察区块根节点，
           命中的是根节点，加类的是锚点层（CSS 只管开不开）。 */
        var target = el.firstElementChild || el;

        var observer = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (entry.isIntersecting) {
                    play(el);
                    /* once && !loop：播一次就停止观察；循环预设留在观察里，离开视口好停下 */
                    if (once && !loop) {
                        observer.unobserve(target);
                    }
                } else if (!once || loop) {
                    reset(el);
                }
            });
        }, { threshold: 0.08, rootMargin: '0px 0px -8% 0px' });

        el.__motionCtl.observer = observer;
        observer.observe(target);
    }

    /** 扫描并绑定页面上全部动效区块（可重复调用，已绑定的会跳过） */
    function initAll(root) {
        var scope = root && root.querySelectorAll ? root : document;
        Array.prototype.forEach.call(scope.querySelectorAll('[data-motion]'), attach);
        if (root && root.getAttribute && root.getAttribute('data-motion')) {
            attach(root);
        }
    }

    window.SiteMotion = {
        init: initAll,
        attach: attach,
        detach: detach,
        play: play,
        reset: reset
    };

    /* DOM 就绪即初始化（脚本在骨架里是 defer，通常在解析完成前执行） */
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { initAll(); });
    } else {
        initAll();
    }
})();
