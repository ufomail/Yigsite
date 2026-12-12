/**
 * 页面区块编排（拖拽排序 / 放入移出 / 嵌套布局，2026-12-02）
 * ============================================================================
 * 谁在用：`app/admin/view/site_page/sortBlocks.html`（页面管理 · 行内 ⋯ →「区块编排」弹窗）。
 *
 * 数据模型：区块（`cd_site_block`）与页面是一对多，放置关系在 `cd_site_block_placement`
 * （block_id + page_id + region + parent_id + sortid）。
 *
 * ## 2026-12-02 起支持「嵌套布局」
 *
 * 节点分两种：
 *   · `block`  —— 内容区块（hero/feature-grid/…），叶子；
 *   · `layout` —— 布局容器（grid/split/container/tabs/collapse/stack），可装子节点。
 * 容器在卡片内部长出一个 `ul.bxs-slot`，把区块拖进去就成为它的子节点 —— 这就是"非等分/混排"的入口。
 *
 * ## 为什么卡片是 JS 渲染而不是服务端输出 HTML
 *
 * 支持任意深度后，服务端模板要写递归（TP 模板不支持），只能退化成 PHP 拼字符串；
 * 而拖拽本身就要重建 DOM。这里改成「JSON 下发 + JS 递归渲染」，一处逻辑、深度不限。
 *
 * ## 交互约定
 *
 *   · 拖动任何卡片可放到：区域根列表、任意容器的 slot、区块池；
 *   · **禁止拖进自己的子树**（前端拦 + 服务端防环）；
 *   · 子节点必须与父节点**同区域**（前端随父移动自动改 region，服务端再校验一次）；
 *   · 池里的卡片没有 ↑/↓/移出（池顺序不参与保存）。
 *
 * 契约（与服务端同源，改一处必须改另一处）：
 *   请求：POST data-save-url
 *        `{id, items: JSON.stringify([{block_id, temp_id, region, parent_id,
 *          node_type, layout_type, cols, title}...]), removed: JSON.stringify([blockId...]),
 *          inherit_off: JSON.stringify([region...])}`（2026-12-03：本页显式关闭继承的区域）
 *        · `block_id=0` + `temp_id` = 新建布局节点（服务端按顺序创建并回填真实 id）
 *        · `parent_id`：0 / 数字区块 id / `"new:N"`（父是本次新建的容器）
 *        · `inherit_off` 里的区域只能来自 `.bxs-inherit`（服务端还会再校验白名单）
 *   响应：`{status: '00'|'01', msg}`
 */
(function (window, document) {
    'use strict';

    /** 布局类型 → 中文名（与服务端 SiteBlockService::LAYOUT_LABELS 同源） */
    var LAYOUT_LABELS = {
        stack: '纵向堆叠',
        grid: '栅格',
        split: '分栏',
        container: '容器',
        tabs: '页签',
        collapse: '折叠'
    };

    var BlockSort = {
        init: function (root) {
            if (!root || root.getAttribute('data-bxs-ready') === '1') {
                return;
            }
            root.setAttribute('data-bxs-ready', '1');

            var self = this;
            this.root = root;
            this.$root = $(root);
            this.saveUrl = root.getAttribute('data-save-url') || '';
            this.pageId = root.getAttribute('data-page-id') || '';
            this.dirty = false;
            this.dragEl = null;
            this.newSeq = 0;
            this.menuEl = null;

            var dataEl = document.getElementById('bxsData');
            try {
                this.data = dataEl ? JSON.parse(dataEl.textContent || '{}') : {};
            } catch (e) {
                this.data = {};
            }

            // 首屏渲染：区域列表 + 区块池
            this.renderAll();

            // 初始就放在本页的区块（保存时用来算"哪些被移出了"）
            this.initialIds = {};
            this.$root.find('ul.bxs-list[data-region]').each(function () {
                if ($(this).attr('data-region')) {
                    self.walkCards(this, function (li) {
                        var id = parseInt(li.getAttribute('data-block-id'), 10) || 0;
                        if (id > 0) {
                            self.initialIds[id] = true;
                        }
                    });
                }
            });

            // 三层继承开关的初始状态（服务端已把 data-inherit-off 渲染进 DOM，2026-12-03）
            this.initialInheritOff = this.collectInheritOff();

            this.bindEvents();
        },

        /** 递归遍历某个 ul 下的所有卡片（含容器内部的） */
        walkCards: function (ul, fn) {
            var children = ul.children;
            for (var i = 0; i < children.length; i++) {
                var li = children[i];
                if (!li.classList || !li.classList.contains('bxs-card')) {
                    continue;
                }
                fn(li);
                var slot = li.querySelector(':scope > .bxs-main > .bxs-slot');
                if (slot) {
                    this.walkCards(slot, fn);
                }
            }
        },

        /** 区域列表与池：清空后按 JSON 递归渲染 */
        renderAll: function () {
            var self = this;
            var regions = this.data.regions || {};

            this.$root.find('ul.bxs-list[data-region]').each(function () {
                var region = this.getAttribute('data-region');
                self.emptyList(this);
                (regions[region] || []).forEach(function (node) {
                    self.appendCard(this, node, region);
                }, this);
                self.syncEmpty(this);
            });

            var $pool = this.$root.find('ul.bxs-list[data-role="pool"]').first();
            if ($pool.length) {
                this.emptyList($pool[0]);
                (this.data.pool || []).forEach(function (node) {
                    self.appendCard($pool[0], node, '');
                });
                this.syncEmpty($pool[0]);
            }
        },

        emptyList: function (ul) {
            while (ul.firstChild) {
                ul.removeChild(ul.firstChild);
            }
        },

        /** 追加一张卡片（含子树），返回 li */
        appendCard: function (ul, node, region) {
            var self = this;
            var li = this.cardEl(node, region);
            ul.appendChild(li);
            if (node.children && node.children.length) {
                var slot = li.querySelector(':scope > .bxs-main > .bxs-slot');
                if (slot) {
                    node.children.forEach(function (child) {
                        self.appendCard(slot, child, region);
                    });
                    this.syncEmpty(slot);
                }
            }

            return li;
        },

        /** 生成一张卡片的 DOM */
        cardEl: function (node, region) {
            var isLayout = (node.node_type || 'block') === 'layout';
            var li = document.createElement('li');
            li.className = 'bxs-card' + (isLayout ? ' bxs-card--layout' : '') + (Number(node.status) === 1 ? '' : ' is-off');
            li.setAttribute('draggable', 'true');
            li.setAttribute('data-block-id', String(node.id || 0));
            li.setAttribute('data-node', node.node_type || 'block');
            li.setAttribute('data-parent', String(node.parent_id || 0));
            li.setAttribute('data-region', region || '');
            if (isLayout) {
                li.setAttribute('data-layout-type', node.layout_type || '');
                li.setAttribute('data-cols', String(node.layout_cols || 0));
                li.setAttribute('data-title', node.title || '');
            }

            var tags = '';
            if (isLayout) {
                tags += '<span class="bxs-tag bxs-tag--layout">布局 · ' + this.esc(LAYOUT_LABELS[node.layout_type] || node.layout_type || '')
                    + (node.layout_cols ? ' · ' + node.layout_cols + ' 列' : '') + '</span>';
            } else {
                tags += '<span class="bxs-tag">' + this.esc(node.block_type || '') + '</span>';
                if (node.block_key && node.block_key !== node.block_type) {
                    tags += '<span class="bxs-tag">' + this.esc(node.block_key) + '</span>';
                }
            }
            if (Number(node.status) !== 1) {
                tags += '<span class="bxs-tag bxs-tag--off">已停用</span>';
            }
            if (node.used_pages > 0) {
                tags += '<span class="bxs-tag bxs-tag--used">已在 ' + node.used_pages + ' 个页面</span>';
            }
            if (!isLayout && region) {
                tags += '<span class="bxs-tag">sortid ' + (node.sortid || 0) + '</span>';
            }

            var name = node.display_name || node.title || node.block_key || node.block_type || ('区块 #' + node.id);

            li.innerHTML =
                '<span class="bxs-handle" title="按住拖动">⠿</span>' +
                '<div class="bxs-main">' +
                '  <div class="bxs-name">' + this.esc(name) + '</div>' +
                '  <div class="bxs-tags">' + tags + '</div>' +
                (isLayout ? '<ul class="bxs-slot" data-parent="' + node.id + '" data-region="' + this.esc(region || '') + '"></ul>' : '') +
                '</div>' +
                '<div class="bxs-tools">' +
                '  <button type="button" class="btn btn-default" data-bxs-up title="上移"><i class="fa fa-arrow-up"></i></button>' +
                '  <button type="button" class="btn btn-default" data-bxs-down title="下移"><i class="fa fa-arrow-down"></i></button>' +
                '  <button type="button" class="btn btn-default" data-bxs-out title="移出本页（回到区块池）"><i class="fa fa-sign-out"></i></button>' +
                '</div>';

            return li;
        },

        bindEvents: function () {
            var self = this;

            this.$root.on('dragstart', '.bxs-card', function (e) { self.onDragStart(e, this); });
            this.$root.on('dragend', '.bxs-card', function () { self.clearDragState(); });

            this.$root.on('dragover', 'ul.bxs-list, ul.bxs-slot', function (e) { self.onDragOver(e, this); });
            this.$root.on('dragleave', 'ul.bxs-list, ul.bxs-slot', function (e) { self.onDragLeave(e, this); });
            this.$root.on('drop', 'ul.bxs-list, ul.bxs-slot', function (e) { self.onDrop(e, this); });

            this.$root.on('click', '[data-bxs-up]', function () { self.moveByButton($(this).closest('.bxs-card'), -1); });
            this.$root.on('click', '[data-bxs-down]', function () { self.moveByButton($(this).closest('.bxs-card'), 1); });
            this.$root.on('click', '[data-bxs-out]', function () { self.moveToPool($(this).closest('.bxs-card')); });

            // 新建布局：点「+ 布局」弹菜单
            this.$root.on('click', '[data-bxs-add-layout]', function (e) {
                e.stopPropagation();
                self.openLayoutMenu(this);
            });
            $(document).on('click.bxsMenu', function () { self.closeMenu(); });

            // 三层继承开关（2026-12-03）：切换"本区不继承上级默认"
            this.$root.on('click', '[data-bxs-inherit-toggle]', function (e) {
                e.stopPropagation();
                self.toggleInherit(this);
            });

            $('#bxsSave').on('click', function () { self.save(); });
            $('#bxsReset').on('click', function () {
                if (!self.dirty) {
                    window.location.reload();
                    return;
                }
                if (window.Feng && Feng.confirm) {
                    Feng.confirm('确定放弃本次未保存的编排调整吗？', function () { window.location.reload(); });
                } else if (window.confirm('确定放弃本次未保存的编排调整吗？')) {
                    window.location.reload();
                }
            });

            $(window).on('beforeunload.bxsSort', function () {
                if (self.dirty) {
                    return '编排尚未保存，确定离开吗？';
                }
            });
        },

        /* —— 新建布局 —— */

        openLayoutMenu: function (btn) {
            var self = this;
            this.closeMenu();
            var region = btn.getAttribute('data-bxs-add-layout');
            var items = [
                { type: 'grid', cols: 2, label: '栅格 · 2 列' },
                { type: 'grid', cols: 3, label: '栅格 · 3 列' },
                { type: 'grid', cols: 4, label: '栅格 · 4 列' },
                { type: 'split', cols: 2, label: '分栏 · 左右两栏' },
                { type: 'container', cols: 1, label: '容器 · 通栏' },
                { type: 'stack', cols: 1, label: '纵向堆叠' },
                { type: 'tabs', cols: 1, label: '页签' },
                { type: 'collapse', cols: 1, label: '折叠' }
            ];

            var menu = document.createElement('div');
            menu.className = 'bxs-menu';
            menu.innerHTML = items.map(function (it) {
                return '<a href="javascript:;" data-bxs-layout="' + it.type + '" data-cols="' + it.cols + '">' + it.label + '</a>';
            }).join('') + '<div class="bxs-menu__sep"></div>'
                + '<a href="javascript:;" data-bxs-layout="grid" data-cols="2" style="color:#a3aebc">（布局容器可再嵌套）</a>';

            var rect = btn.getBoundingClientRect();
            menu.style.position = 'fixed';
            menu.style.left = Math.round(rect.left) + 'px';
            menu.style.top = Math.round(rect.bottom + 4) + 'px';
            document.body.appendChild(menu);
            this.menuEl = menu;

            $(menu).on('click', 'a[data-bxs-layout]', function (e) {
                e.stopPropagation();
                var type = this.getAttribute('data-bxs-layout');
                var cols = parseInt(this.getAttribute('data-cols'), 10) || 0;
                self.closeMenu();
                self.addLayout(region, type, cols);
            });
        },

        closeMenu: function () {
            if (this.menuEl && this.menuEl.parentNode) {
                this.menuEl.parentNode.removeChild(this.menuEl);
            }
            this.menuEl = null;
        },

        addLayout: function (region, type, cols) {
            var ul = this.$root.find('ul.bxs-list[data-region="' + region + '"]').first()[0];
            if (!ul) {
                return;
            }
            this.newSeq += 1;
            var tempId = 'new:' + this.newSeq;
            var title = (LAYOUT_LABELS[type] || type) + (cols > 1 ? ' ' + cols + ' 列' : '');

            var node = {
                id: 0,
                node_type: 'layout',
                layout_type: type,
                layout_cols: cols,
                title: title,
                display_name: title,
                status: 1,
                parent_id: 0,
                region: region,
                children: []
            };
            var li = this.cardEl(node, region);
            li.setAttribute('data-block-id', '0');
            li.setAttribute('data-temp-id', tempId);
            li.setAttribute('data-parent', '0');
            // ⚠ 容器的 slot 用**临时 id** 当 parent：新建节点还没有真实 block_id，
            // 若这里写 0，拖进去的子节点会以为父是"根"，保存后容器与子节点平级（2026-12-02 实测踩到）
            var slot = li.querySelector(':scope > .bxs-main > .bxs-slot');
            if (slot) {
                slot.setAttribute('data-parent', tempId);
            }
            ul.appendChild(li);
            this.syncEmpty(ul);
            this.markDirty();
            $('#bxsState').addClass('is-dirty').text('已插入「' + title + '」，把区块拖进它的虚线框里');
        },

        /* —— 拖拽 —— */

        onDragStart: function (e, el) {
            this.closeMenu();
            this.dragEl = el;
            $(el).addClass('is-dragging');
            try {
                e.dataTransfer.effectAllowed = 'move';
                e.dataTransfer.setData('text/plain', el.getAttribute('data-block-id') || '');
            } catch (err) {
                /* 老浏览器不支持 setData 也无妨：判断只靠 dragEl */
            }
        },

        /** 目标列表是否落在被拖节点自己的子树里（禁止把容器拖进自己） */
        isInsideSelf: function (targetUl) {
            if (!this.dragEl) {
                return false;
            }
            var owner = targetUl.closest ? targetUl.closest('.bxs-card') : null;

            return !!(owner && (owner === this.dragEl || this.dragEl.contains(owner)));
        },

        onDragOver: function (e, ul) {
            if (!this.dragEl || this.isInsideSelf(ul)) {
                return;
            }
            e.preventDefault();
            e.stopPropagation();
            e.dataTransfer.dropEffect = 'move';
            $(ul).addClass('is-over');

            var after = this.getAfterElement(ul, e.clientY);
            $(ul).children('.bxs-card').removeClass('is-drop-before is-drop-after');
            if (after) {
                $(after).addClass('is-drop-before');
            } else {
                var $last = $(ul).children('.bxs-card').not('.is-dragging').last();
                if ($last.length) {
                    $last.addClass('is-drop-after');
                }
            }
        },

        onDragLeave: function (e, ul) {
            var rect = ul.getBoundingClientRect();
            if (e.clientX <= rect.left || e.clientX >= rect.right || e.clientY <= rect.top || e.clientY >= rect.bottom) {
                $(ul).removeClass('is-over').children('.bxs-card').removeClass('is-drop-before is-drop-after');
            }
        },

        onDrop: function (e, ul) {
            if (!this.dragEl) {
                return;
            }
            if (this.isInsideSelf(ul)) {
                this.clearDragState();
                this.toast('不能把容器拖进它自己里面', true);
                return;
            }
            e.preventDefault();
            e.stopPropagation();

            var dragging = this.dragEl;
            var after = this.getAfterElement(ul, e.clientY);
            var $ul = $(ul);

            if (after && after === dragging) {
                this.clearDragState();
                return;
            }

            var oldRegion = dragging.getAttribute('data-region') || '';
            var newRegion = ul.getAttribute('data-region') || '';
            var newParent = ul.getAttribute('data-parent') || '0';
            var isPool = $ul.attr('data-role') === 'pool';

            if (isPool) {
                newRegion = '';
                newParent = '0';
            }

            if (after) {
                $ul.children('.bxs-card').removeClass('is-drop-before is-drop-after');
                $(dragging).insertBefore(after);
            } else {
                var $empty = $ul.children('.bxs-empty');
                if ($empty.length) {
                    $(dragging).insertBefore($empty);
                } else {
                    $ul.append(dragging);
                }
            }

            dragging.setAttribute('data-region', newRegion);
            dragging.setAttribute('data-parent', newParent);
            this.setSubtreeRegion(dragging, newRegion);
            this.syncAllEmpty();
            this.clearDragState();
            this.markDirty();

            var name = this.cardName(dragging);
            if (isPool) {
                $('#bxsState').addClass('is-dirty').text('「' + name + '」已移出本页（区块本身保留，可在池中找回）');
            } else if (newParent !== '0') {
                $('#bxsState').addClass('is-dirty').text('「' + name + '」已放进容器（随容器一起移动）');
            } else if (oldRegion !== newRegion) {
                $('#bxsState').addClass('is-dirty').text('「' + name + '」已放到 ' + newRegion + ' 区域');
            }
        },

        /** 容器被移动到别的区域时，内部子节点的 region 也要跟着改 */
        setSubtreeRegion: function (li, region) {
            var self = this;
            li.setAttribute('data-region', region);
            li.querySelectorAll(':scope > .bxs-main > .bxs-slot').forEach(function (slot) {
                slot.setAttribute('data-region', region);
                self.walkCards(slot, function (child) {
                    child.setAttribute('data-region', region);
                    child.querySelectorAll(':scope > .bxs-main > .bxs-slot').forEach(function (s) {
                        s.setAttribute('data-region', region);
                    });
                });
            });
        },

        clearDragState: function () {
            this.$root.find('.bxs-card').removeClass('is-dragging is-drop-before is-drop-after');
            this.$root.find('ul.bxs-list, ul.bxs-slot').removeClass('is-over');
            this.dragEl = null;
        },

        getAfterElement: function (ul, y) {
            var items = ul.querySelectorAll(':scope > .bxs-card:not(.is-dragging)');
            var closest = null;
            var closestOffset = Number.NEGATIVE_INFINITY;
            for (var i = 0; i < items.length; i++) {
                var box = items[i].getBoundingClientRect();
                var offset = y - box.top - box.height / 2;
                if (offset < 0 && offset > closestOffset) {
                    closestOffset = offset;
                    closest = items[i];
                }
            }

            return closest;
        },

        /* —— 按钮操作 —— */

        moveByButton: function ($card, delta) {
            if (!$card.length) {
                return;
            }
            var $list = $card.parent();
            if (!$list.is('ul.bxs-list, ul.bxs-slot')) {
                return;
            }
            var $siblings = $list.children('.bxs-card');
            var index = $siblings.index($card);
            var target = index + delta;
            if (target < 0 || target >= $siblings.length) {
                return;
            }
            if (delta < 0) {
                $card.insertBefore($siblings.eq(target));
            } else {
                $card.insertAfter($siblings.eq(target));
            }
            this.markDirty();
            this.syncAllEmpty();
        },

        moveToPool: function ($card) {
            if (!$card.length) {
                return;
            }
            var $pool = this.$root.find('ul.bxs-list[data-role="pool"]').first();
            if (!$pool.length) {
                return;
            }
            var $empty = $pool.children('.bxs-empty');
            if ($empty.length) {
                $card.insertBefore($empty);
            } else {
                $pool.append($card);
            }
            $card.attr('data-region', '').attr('data-parent', '0');
            this.setSubtreeRegion($card[0], '');
            this.markDirty();
            this.syncAllEmpty();
            $('#bxsState').addClass('is-dirty').text('「' + this.cardName($card[0]) + '」已移出本页（区块本身保留）');
        },

        /* —— 空态 / 脏标记 —— */

        syncEmpty: function (ul) {
            var $ul = $(ul);
            var isSlot = $ul.hasClass('bxs-slot');
            $ul.removeClass('is-empty');
            var $empty = $ul.children('.bxs-empty');
            var hasCard = $ul.children('.bxs-card').length > 0;
            if (hasCard) {
                $empty.remove();
                return;
            }
            if (isSlot) {
                $ul.addClass('is-empty');
                return;
            }
            if (!$empty.length) {
                var isPool = $ul.attr('data-role') === 'pool';
                $ul.append('<li class="bxs-empty">' + (isPool ? '本站点的区块都已放到本页了。' : '拖一个区块或布局到这里') + '</li>');
            }
        },

        syncAllEmpty: function () {
            var self = this;
            this.$root.find('ul.bxs-list, ul.bxs-slot').each(function () { self.syncEmpty(this); });
        },

        markDirty: function () {
            this.dirty = true;
            this.$root.data('gtsysDirty', true);
            $('#bxsState').addClass('is-dirty').text('有未保存的改动，点「保存编排」后生效');
        },

        clearDirty: function () {
            this.dirty = false;
            this.$root.data('gtsysDirty', false);
            $('#bxsState').removeClass('is-dirty').text('已保存，前台刷新即生效');
        },

        cardName: function (el) {
            var $name = $(el).find('.bxs-name').first();

            return $name.length ? $.trim($name.text()) : ('#' + (el.getAttribute('data-block-id') || ''));
        },

        /* —— 收集与保存 —— */

        /** 把 parent 属性归一成服务端认识的形态：0 / 数字 / "new:N" */
        normalizeParent: function (raw) {
            var v = String(raw === undefined || raw === null ? '0' : raw).trim();
            if (v === '' || v === '0') {
                return 0;
            }
            if (v.indexOf('new:') === 0) {
                return v;
            }
            var n = parseInt(v, 10);

            return isNaN(n) ? 0 : n;
        },

        /** 收集"本页显式关闭继承"的区域（2026-12-03） */
        collectInheritOff: function () {
            var regions = [];
            this.$root.find('.bxs-inherit[data-inherit-off="1"]').each(function () {
                var region = this.getAttribute('data-inherit-region') || '';
                if (region) {
                    regions.push(region);
                }
            });

            return regions.sort();
        },

        /** 继承开关是否有改动 */
        inheritOffChanged: function () {
            return JSON.stringify(this.collectInheritOff()) !== JSON.stringify(this.initialInheritOff || []);
        },

        /** 切换某区域的「不继承上级」 */
        toggleInherit: function (btn) {
            var region = btn.getAttribute('data-bxs-inherit-toggle') || '';
            var box = this.$root.find('.bxs-inherit[data-inherit-region="' + region + '"]').first();
            if (!box.length) {
                return;
            }
            var wasOff = box.attr('data-inherit-off') === '1';
            box.attr('data-inherit-off', wasOff ? '0' : '1');
            this.markDirty();
            $('#bxsState').addClass('is-dirty').text(
                (wasOff ? '已恢复 ' : '已关闭 ') + region + ' 区域的上级继承（保存后生效）'
            );
        },

        collect: function () {
            var self = this;
            var items = [];
            var current = {};

            var addFrom = function (ul, region) {
                $(ul).children('.bxs-card').each(function () {
                    var blockId = parseInt(this.getAttribute('data-block-id'), 10) || 0;
                    var tempId = this.getAttribute('data-temp-id') || '';
                    if (blockId > 0) {
                        current[blockId] = true;
                    }
                    items.push({
                        block_id: blockId,
                        temp_id: tempId,
                        region: region,
                        parent_id: self.normalizeParent(this.getAttribute('data-parent')),
                        node_type: this.getAttribute('data-node') || 'block',
                        layout_type: this.getAttribute('data-layout-type') || '',
                        cols: parseInt(this.getAttribute('data-cols'), 10) || 0,
                        title: this.getAttribute('data-title') || ''
                    });
                    var slot = this.querySelector(':scope > .bxs-main > .bxs-slot');
                    if (slot) {
                        addFrom(slot, region);
                    }
                });
            };

            this.$root.find('ul.bxs-list[data-region]').each(function () {
                var region = this.getAttribute('data-region');
                if (!region) {
                    return;   // 池
                }
                addFrom(this, region);
            });

            var removed = [];
            for (var key in this.initialIds) {
                if (this.initialIds.hasOwnProperty(key) && !current[key]) {
                    removed.push(parseInt(key, 10));
                }
            }

            return { items: items, removed: removed, inherit_off: this.collectInheritOff() };
        },

        save: function () {
            var self = this;
            if (!this.saveUrl) {
                this.toast('缺少保存地址（data-save-url），请刷新弹窗重开', true);
                return;
            }
            var payload = this.collect();
            if (!payload.items.length && !payload.removed.length && !this.inheritOffChanged()) {
                this.toast('没有需要保存的改动', true);
                return;
            }

            var $btn = $('#bxsSave');
            if ($btn.prop('disabled')) {
                return;
            }
            $btn.prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i>&nbsp;保存中…');

            $.post(this.saveUrl, {
                id: this.pageId,
                items: JSON.stringify(payload.items),
                removed: JSON.stringify(payload.removed),
                inherit_off: JSON.stringify(payload.inherit_off)
            }, null, 'json')
                .done(function (res) {
                    if (res && res.status === '00') {
                        self.clearDirty();
                        self.toast(res.msg || '保存成功');
                        setTimeout(function () { window.location.reload(); }, 700);
                        return;
                    }
                    self.toast((res && res.msg) || '保存失败', true);
                })
                .fail(function (xhr) {
                    self.toast('保存失败：请求未成功（HTTP ' + (xhr && xhr.status ? xhr.status : '错误') + '）', true);
                })
                .always(function () {
                    $btn.prop('disabled', false).html('<i class="fa fa-check"></i>&nbsp;保存编排');
                });
        },

        esc: function (str) {
            return String(str === undefined || str === null ? '' : str)
                .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        },

        toast: function (msg, isError) {
            if (window.Feng) {
                if (isError && Feng.error) { Feng.error(msg); return; }
                if (!isError && Feng.success) { Feng.success(msg); return; }
                if (Feng.info) { Feng.info(msg); return; }
            }
            window.alert(msg);
        }
    };

    window.gtsys = window.gtsys || {};
    window.gtsys.blockSort = BlockSort;
})(window, document);
