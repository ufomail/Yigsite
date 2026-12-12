/**
 * 站点区块参数联动表单（2026-12-01）
 * ============================================================================
 * 把「选区块类型 → 显示对应参数」的表单渲染出来，并把结果写回 `config` 的 JSON textarea。
 *
 * 设计要点：
 *   1. **表单是主入口，JSON 是最终提交值**：提交的仍是隐藏/折叠的 `config` textarea，
 *      后端完全不用改（控制器照旧收 config 字符串）。
 *   2. **未知键保留**：保存时以"原有 JSON + 表单覆盖"合并，专家手写的额外键不会被抹掉。
 *   3. **双向**：用户直接改原始 JSON，失焦后反向填表单（解析失败只提示、不覆盖输入）。
 *   4. **不依赖外部库**：纯原生 DOM，避免后台再多一个前端依赖。
 *
 * 契约来源：`app/sys/config/syssiteblock.php`，由字段模板在**生成期**烘焙进 `data-contract`。
 * 消费位置：`app/sys/template/gen/{admin,layadmin}/view/field/blockconfig.php`
 */
(function (window, document) {
  'use strict';

  /**
   * 动效预设（2026-12-08）
   *
   * 与 `app/sys/config/sysblockmotion.php` 的 presets **键名必须一致**：
   * 后台选出来的 preset 会写进 `config.motion.preset`，服务端按契约白名单校验，
   * 对不上就会静默不动效。`tests/Unit/Builder/SiteBlockMotionTest.php` 守着这条同步。
   */
  var MOTION_PRESETS = [
    { key: 'fade', label: '淡入', group: '基础' },
    { key: 'fade-up', label: '上浮淡入', group: '基础' },
    { key: 'fade-down', label: '下沉淡入', group: '基础' },
    { key: 'fade-left', label: '左滑淡入', group: '基础' },
    { key: 'fade-right', label: '右滑淡入', group: '基础' },
    { key: 'zoom-in', label: '放大淡入', group: '强调' },
    { key: 'zoom-out', label: '缩小淡入', group: '强调' },
    { key: 'blur-in', label: '模糊淡入', group: '强调' },
    { key: 'flip-up', label: '翻转入场', group: '强调' },
    { key: 'rotate-in', label: '旋入', group: '强调' },
    { key: 'clip-up', label: '遮罩上推', group: '强调' },
    { key: 'stagger-up', label: '子项依次上浮', group: '群体' },
    { key: 'stagger-zoom', label: '子项依次放大', group: '群体' },
    { key: 'pulse', label: '呼吸（循环）', group: '持续' },
    { key: 'float', label: '漂浮（循环）', group: '持续' }
  ];

  /** 触发方式（键名与契约 triggers 一致） */
  var MOTION_TRIGGERS = [
    ['scroll', '进入视口（默认）'],
    ['load', '页面加载'],
    ['hover', '鼠标悬停'],
    ['click', '点击播放']
  ];

  /** 缓动（键名与契约 easings 一致） */
  var MOTION_EASINGS = [
    ['expo', '指数缓出（推荐）'],
    ['soft', '柔和缓出'],
    ['in-out', '缓入缓出'],
    ['back', '轻微回弹'],
    ['linear', '匀速']
  ];

  /** 时长档位（与契约 durations 一致） */
  var MOTION_DURATIONS = [300, 500, 600, 700, 900, 1200, 1600];

  /** 默认参数（与契约 defaults 一致） */
  var MOTION_DEFAULTS = {
    trigger: 'scroll',
    duration: 700,
    delay: 0,
    easing: 'expo',
    distance: 24,
    stagger: 80,
    once: 1
  };

  var GtsysBlockForm = {
    /** 初始化一个容器（可重复调用；同一容器只初始化一次） */
    init: function (root) {
      if (!root || root.getAttribute('data-blockform-ready') === '1') {
        return;
      }
      root.setAttribute('data-blockform-ready', '1');

      var contract = {};
      try {
        contract = JSON.parse(root.getAttribute('data-contract') || '{}');
      } catch (e) {
        root.querySelector('.gtsys-blockform__fields').innerHTML =
          '<div class="alert alert-danger">区块参数契约解析失败：' + (e.message || e) + '</div>';
        return;
      }

      var targetName = root.getAttribute('data-target') || 'config';
      var form = root.closest('form') || document;
      var typeSelect = form.querySelector('select[name="block_type"]') ||
                       document.querySelector('select[name="block_type"]');
      var raw = form.querySelector('textarea[name="' + targetName + '"]');
      var fieldsBox = root.querySelector('.gtsys-blockform__fields');
      /** 上传接口地址（字段模板里由 {:getUploadServerUrl()} 生成；缺失则不给上传按钮） */
      var uploadUrl = root.getAttribute('data-upload-url') || '';
      /** 图片字段自增 id（保证每个 input 有唯一 id，pickUpload 才能定位） */
      var uid = 0;
      /** 上一次渲染的区块类型：用于区分"首次/回填"与"用户切换类型" */
      var lastType = null;
      /** 事件只绑一次（每渲染一次就绑会累积重复监听） */
      var bound = false;

      if (!typeSelect || !raw) {
        fieldsBox.innerHTML = '<div class="alert alert-warning">未找到区块类型选择器或 config 输入框，联动表单不可用。</div>';
        return;
      }

      /** 当前生效的区块类型 */
      function currentType() {
        return String(typeSelect.value || '').trim();
      }

      /** 读取原有 JSON（失败返回空对象） */
      function readRaw() {
        var txt = String(raw.value || '').trim();
        if (txt === '') {
          return {};
        }
        try {
          var v = JSON.parse(txt);
          return (v && typeof v === 'object' && !Array.isArray(v)) ? v : {};
        } catch (e) {
          return {};
        }
      }

      /** 渲染表单（按类型） */
      function render() {
        var type = currentType();
        var def = contract[type];
        fieldsBox.innerHTML = '';

        if (!type) {
          fieldsBox.innerHTML = '<div class="text-muted" style="padding:8px 0;">请先选择「区块类型」。</div>';
          lastType = type;
          return;
        }
        if (!def) {
          fieldsBox.innerHTML = '<div class="alert alert-warning" style="margin:8px 0;">该区块类型尚未登记参数契约（' +
            escapeHtml(type) + '），请用下方「原始 JSON」填写。</div>';
          lastType = type;
          return;
        }

        // 用户**切换了类型**：清掉属于"其它区块类型"的参数键，避免上一种类型的残留
        // （例如从 marquee-text 切到 banner-bar，残留的 items 对 banner-bar 毫无意义）。
        // 注意只在切换时做：首次加载/回填不清，否则会把已保存的值删掉。
        if (lastType !== null && lastType !== type) {
          pruneCrossTypeKeys(def);
        }
        lastType = type;

        var data = readRaw();

        // 动效面板（2026-12-08）：跨类型的附加配置，放在所有类型字段之前
        fieldsBox.appendChild(buildMotionPanel(data));

        // 标量字段
        (def.fields || []).forEach(function (f) {
          fieldsBox.appendChild(buildScalarRow(f, data));
        });

        // 列表字段
        if (def.items && def.items.fields) {
          fieldsBox.appendChild(buildItemsBlock(def, data));
        }

        if (!bound) {
          bindSync();
          bound = true;
        }

        // 图片上传必须在**元素进入 DOM 之后**初始化（webuploader 按 id 找挂载点）
        initUploads();
      }

      /**
       * 初始化图片上传控件（2026-12-01 修）
       *
       * 此前按钮直接调 `gtsys.pickUpload()` —— 那是「从素材库选择」，要求输入框容器上有
       * `data-popup-url`；区块表单没有该属性，点击只会弹「该字段未配置弹窗选择源」，
       * 表现就是**上传按钮不可用**。
       *
       * 这里改用与单图字段（`field/image.php` + `fragment/uploader_row.php`）同源的
       * `uploader()`：webuploader 直接上传。
       *   · 挂载点 id = `{inputId}_upload`（uploader 的 pick 容器，也是进度条锚点）
       *   · 写回目标 = `{inputId}`（uploader 内 `$('#'+thumb).val(...)`）
       */
      function initUploads() {
        if (!uploadUrl || typeof window.uploader !== 'function') {
          return;
        }
        fieldsBox.querySelectorAll('[data-bf-type="image"]').forEach(function (input) {
          var id = input.id;
          if (!id) {
            return;
          }
          var box = document.getElementById(id + '_upload');
          if (!box || box.getAttribute('data-upload-ready') === '1') {
            return;
          }
          box.setAttribute('data-upload-ready', '1');
          window.uploader(id + '_upload', id, 'image', false, String(input.value || '').trim(), uploadUrl);

          // 上传成功后 uploader 会 `$(input).val(url).trigger('change')`：
          // jQuery 的 trigger 不会派发原生事件，`addEventListener('change')` 收不到，
          // 所以这里补一条 jQuery 绑定，保证缩略图跟着更新。
          if (window.jQuery) {
            window.jQuery(input).on('change.bfupload', function () {
              var thumb = document.getElementById(id + '_up');
              if (thumb) {
                thumb.innerHTML = renderPreview(String(this.value || '').trim());
              }
            });
          }
        });
      }

      /**
       * 给区块表单的图片字段补「从图库选择」按钮（2026-12-02）
       *
       * 为什么先探测再打开：gtsys-block-form.js 是 admin 类应用**共用**的静态脚本，
       * 而媒体库选择窗口（`Picker/Image`）只有装了它的应用（sys / layadmin / admin）才有；
       * 其它应用直接点开会拿到 404 页面。故点击时先发一次 HEAD：200 才挂弹窗源并打开，
       * 非 200 给出明确提示（而不是让用户看到 404）。
       *
       * 回填与手动上传写同一列：`gtsys.pickUpload` 走 select 页协议（parent.gtsys.popupSelected），
       * 回填后由它重建 webuploader 控件；缩略图靠上面 `change.bfupload` / 原生 change 监听刷新。
       */
      function addLibraryButton(el, group, btnWrap, upBox, uploadUrl) {
        if (!window.gtsys || typeof window.gtsys.pickUpload !== 'function') {
          return;
        }
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'btn btn-default';
        btn.title = '从图库选择';
        btn.innerHTML = '<i class="fa fa-search"></i> 图库';
        btn.style.marginLeft = '4px';
        btn.addEventListener('click', function () {
          var url = 'Picker.Image/select?text_field=filepath';
          var base = (window.Feng && window.Feng.ctxPath) || '';
          fetch(base + '/' + url, { method: 'HEAD', credentials: 'same-origin' })
            .then(function (r) {
              if (!r.ok) {
                if (window.Feng) { window.Feng.info('当前应用未安装「图库」选择窗口'); }
                return;
              }
              group.setAttribute('data-popup-url', url);
              group.setAttribute('data-title', '从图库选择');
              window.gtsys.pickUpload(el.id, upBox.id, 'image', uploadUrl || '');
            })
            .catch(function () {
              if (window.Feng) { window.Feng.info('图库窗口不可用'); }
            });
        });
        btnWrap.insertBefore(btn, upBox);
      }

      /**
       * url 字段 + 媒体库选择按钮（2026-12-02）
       *
       * 契约里声明了 `'picker' => 'file'|'image'` 的 url 字段才会走这里（背景视频 mp4、
       * 资料下载地址这类"本质是媒体文件地址"的字段）。按钮与图片字段的「图库」同款：
       * 点击先 HEAD 探测窗口存在，再交给 `gtsys.openPopup` 打开选择页；
       * 选择页回填后 `popupSelected` 会写 `#id` 并 trigger('change')，
       * 事件冒泡到 fieldsBox 触发 JSON 同步（见 bindSync）。
       *
       * @param {HTMLInputElement} el        已创建好的 url 输入框
       * @param {string}           pickerType 'file' | 'image'
       * @returns {HTMLDivElement} 包好的 .input-group
       */
      function wrapUrlWithPicker(el, pickerType) {
        var wid = 'bfurl_' + (++uid);
        el.id = wid;
        var isImg = pickerType === 'image';
        var group = document.createElement('div');
        group.className = 'input-group';
        group.appendChild(el);

        var btnWrap = document.createElement('span');
        btnWrap.className = 'input-group-btn';
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'btn btn-default';
        btn.innerHTML = '<i class="fa fa-search"></i> ' + (isImg ? '选图' : '选文件');
        btn.title = isImg ? '从图库选择图片地址' : '从媒体库选择文件地址';
        btn.addEventListener('click', function () {
          if (!window.gtsys || typeof window.gtsys.openPopup !== 'function') { return; }
          var url = isImg
            ? 'Picker.Image/select?text_field=filepath'
            : 'Picker.File/select?text_field=filepath';
          var base = (window.Feng && window.Feng.ctxPath) || '';
          fetch(base + '/' + url, { method: 'HEAD', credentials: 'same-origin' })
            .then(function (r) {
              if (!r.ok) {
                if (window.Feng) { window.Feng.info('当前应用未安装媒体库选择窗口'); }
                return;
              }
              group.setAttribute('data-popup-url', url);
              group.setAttribute('data-title', isImg ? '从图库选择' : '从媒体库选择');
              window.gtsys.openPopup(wid);
            })
            .catch(function () {
              if (window.Feng) { window.Feng.info('媒体库窗口不可用'); }
            });
        });
        btnWrap.appendChild(btn);
        group.appendChild(btnWrap);
        return group;
      }

      /**
       * 删除"其它类型声明了、但当前类型没声明"的参数键
       *
       * 判据全部来自契约（`data-contract`），不写死任何键名。
       */
      function pruneCrossTypeKeys(def) {
        var mine = {};
        (def.fields || []).forEach(function (f) { mine[f.key] = 1; });
        if (def.items && def.items.fields) {
          mine[def.items_key || 'items'] = 1;
        }

        var foreign = {};
        Object.keys(contract).forEach(function (t) {
          (contract[t].fields || []).forEach(function (f) { foreign[f.key] = 1; });
          if (contract[t].items && contract[t].items.fields) {
            foreign[contract[t].items_key || 'items'] = 1;
          }
        });

        var data = readRaw();
        var changed = false;
        Object.keys(foreign).forEach(function (k) {
          if (!mine[k] && Object.prototype.hasOwnProperty.call(data, k)) {
            delete data[k];
            changed = true;
          }
        });
        if (changed) {
          raw.value = Object.keys(data).length ? JSON.stringify(data, null, 2) : '';
        }
      }

      /** 一个标量字段行 */
      function buildScalarRow(f, data) {
        var row = document.createElement('div');
        row.className = 'form-group';
        row.style.marginBottom = '10px';

        var label = document.createElement('label');
        label.className = 'col-xs-12 col-sm-3 control-label';
        label.style.paddingTop = '6px';
        label.innerHTML = (f.required ? '<span class="gtsys-required" title="必填">*</span>' : '') +
          escapeHtml(f.label || f.key) + '：';
        row.appendChild(label);

        var col = document.createElement('div');
        col.className = 'col-xs-12 col-sm-9';
        row.appendChild(col);

        var el;
        if (f.type === 'select') {
          el = document.createElement('select');
          el.className = 'form-control';
          el.setAttribute('lay-ignore', '');
          var opts = f.options || {};
          Object.keys(opts).forEach(function (v) {
            var o = document.createElement('option');
            o.value = v;
            o.textContent = opts[v];
            el.appendChild(o);
          });
          var cur = pick(data, f.key, f.default);
          el.value = cur === null || cur === undefined ? '' : String(cur);
        } else if (f.type === 'textarea') {
          el = document.createElement('textarea');
          el.className = 'form-control';
          el.rows = 3;
          el.value = valueOf(data, f.key, f.default);
        } else if (f.type === 'button') {
          el = buildButtonGroup(f, data);
        } else {
          el = document.createElement('input');
          el.type = f.type === 'number' ? 'number' : 'text';
          el.className = 'form-control';
          el.value = valueOf(data, f.key, f.default);
        }

        if (el && el.getAttribute) {
          el.setAttribute('data-bf-key', f.key);
          el.setAttribute('data-bf-type', f.type || 'text');
        }

        if (f.type === 'image') {
          // 图片：文本框 + 上传挂载点 + 缩略预览
          // 上传按钮由 uploader() 渲染（webuploader），不用 pickUpload（那需要 data-popup-url）
          var id = 'bfimg_' + (++uid);
          el.id = id;
          var group = document.createElement('div');
          group.className = 'input-group';
          group.appendChild(el);

          var btnWrap = document.createElement('span');
          btnWrap.className = 'input-group-btn';
          var upBox = document.createElement('span');
          upBox.id = id + '_upload';
          btnWrap.appendChild(upBox);
          group.appendChild(btnWrap);
          // 图库按钮挂在 btnWrap 内、上传挂载点之前（上传控件由 uploader 渲染在 upBox 里）
          addLibraryButton(el, group, btnWrap, upBox, uploadUrl);

          col.appendChild(group);

          var thumb = document.createElement('span');
          thumb.id = id + '_up';
          thumb.style.cssText = 'display:inline-block;margin-top:6px;';
          thumb.innerHTML = renderPreview(valueOf(data, f.key, ''));
          col.appendChild(thumb);

          var syncThumb = function () {
            thumb.innerHTML = renderPreview(el.value.trim());
          };
          el.addEventListener('input', syncThumb);
          // 上传成功走的是 change（uploader 内 trigger('change')），只监听 input 会看不到预览
          el.addEventListener('change', syncThumb);
        } else if (f.type === 'url' && f.picker) {
          // 媒体文件地址（背景视频 / 下载地址）：文本框 + 「选文件/选图」按钮
          col.appendChild(wrapUrlWithPicker(el, f.picker));
        } else if (el) {
          col.appendChild(el);
        }

        if (f.note) {
          var note = document.createElement('span');
          note.className = 'text-muted gtsys-field-note';
          note.textContent = f.note;
          col.appendChild(note);
        }

        return row;
      }

      /**
       * 动效面板（2026-12-08）
       *
       * 动效是**跨区块类型**的附加配置，不属于任何一种类型的契约字段，所以单独一段渲染；
       * 控件统一带 `data-bf-motion-field`，由 sync() 收集成 `config.motion`。
       *
       * 为什么放在「区块参数」里而不是单独做成一个字段：
       *   ① 运营的动线是"选区块 → 配参数"，动效是参数的一部分；
       *   ② 不新增数据库列 / cd_field 类型，存量站点升级零迁移；
       *   ③ 契约由 sysblockmotion.php 统一管，后台、前台、演示页三处不会各写一套。
       */
      function buildMotionPanel(data) {
        var cur = (data && data.motion && typeof data.motion === 'object') ? data.motion : {};
        if (typeof cur === 'string') {
          cur = { preset: cur };
        }

        var box = document.createElement('div');
        box.className = 'gtsys-blockform__motion';
        box.setAttribute('data-bf-motion', '1');
        box.style.cssText = 'margin:2px 0 14px;padding:10px 12px;border:1px solid #e3e8ef;border-radius:6px;background:#f8fbff;';

        var head = document.createElement('div');
        head.style.cssText = 'display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:8px;';
        head.innerHTML = '<strong style="font-size:13px;">动效（可选，绑定本区块）</strong>';
        var toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.className = 'btn btn-xs btn-default';
        toggle.textContent = '收起';
        head.appendChild(toggle);
        box.appendChild(head);

        var body = document.createElement('div');
        box.appendChild(body);

        var grid = document.createElement('div');
        grid.style.cssText = 'display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px;';
        body.appendChild(grid);

        /** 单个下拉控件 */
        function selectField(label, attr, options, current) {
          var wrap = document.createElement('label');
          wrap.style.cssText = 'display:flex;flex-direction:column;gap:3px;margin:0;font-size:12px;color:#5c6b80;';
          wrap.textContent = label;
          var sel = document.createElement('select');
          sel.className = 'form-control';
          sel.setAttribute('lay-ignore', '');
          sel.setAttribute('data-bf-motion-field', attr);
          options.forEach(function (pair) {
            var opt = document.createElement('option');
            opt.value = String(pair[0]);
            opt.textContent = String(pair[1]);
            sel.appendChild(opt);
          });
          sel.value = String(current === null || current === undefined ? '' : current);
          wrap.appendChild(sel);
          grid.appendChild(wrap);
          return sel;
        }

        /** 单个数字控件 */
        function numberField(label, attr, current, min, max, step) {
          var wrap = document.createElement('label');
          wrap.style.cssText = 'display:flex;flex-direction:column;gap:3px;margin:0;font-size:12px;color:#5c6b80;';
          wrap.textContent = label;
          var input = document.createElement('input');
          input.type = 'number';
          input.className = 'form-control';
          input.min = String(min);
          input.max = String(max);
          input.step = String(step);
          input.setAttribute('data-bf-motion-field', attr);
          input.value = String(current === null || current === undefined ? '' : current);
          wrap.appendChild(input);
          grid.appendChild(wrap);
          return input;
        }

        // 预设：按组下拉（"无"排最前，选它就是不动效）
        var presetOptions = [['', '无（不绑定动效）']];
        var groups = {};
        MOTION_PRESETS.forEach(function (p) {
          if (!groups[p.group]) {
            groups[p.group] = [];
          }
          groups[p.group].push([p.key, p.label]);
        });
        // optgroup 用扁平数组模拟：{group:'基础', items:[...]}
        var presetSel = document.createElement('select');
        presetSel.className = 'form-control';
        presetSel.setAttribute('lay-ignore', '');
        presetSel.setAttribute('data-bf-motion-field', 'preset');
        presetOptions.forEach(function (pair) {
          var opt = document.createElement('option');
          opt.value = pair[0];
          opt.textContent = pair[1];
          presetSel.appendChild(opt);
        });
        Object.keys(groups).forEach(function (name) {
          var og = document.createElement('optgroup');
          og.label = name;
          groups[name].forEach(function (pair) {
            var opt = document.createElement('option');
            opt.value = pair[0];
            opt.textContent = pair[1];
            og.appendChild(opt);
          });
          presetSel.appendChild(og);
        });
        var presetWrap = document.createElement('label');
        presetWrap.style.cssText = 'display:flex;flex-direction:column;gap:3px;margin:0;font-size:12px;color:#5c6b80;';
        presetWrap.textContent = '动效预设';
        presetWrap.appendChild(presetSel);
        grid.appendChild(presetWrap);
        presetSel.value = String(cur.preset || '');

        selectField('触发时机', 'trigger', MOTION_TRIGGERS, cur.trigger || MOTION_DEFAULTS.trigger);
        selectField(
          '时长 (ms)',
          'duration',
          MOTION_DURATIONS.map(function (d) { return [d, String(d)]; }),
          cur.duration || MOTION_DEFAULTS.duration
        );
        numberField('延迟 (ms)', 'delay', cur.delay === undefined ? MOTION_DEFAULTS.delay : cur.delay, 0, 3000, 50);
        selectField('缓动', 'easing', MOTION_EASINGS, cur.easing || MOTION_DEFAULTS.easing);
        numberField('位移距离 (px)', 'distance', cur.distance === undefined ? MOTION_DEFAULTS.distance : cur.distance, 0, 120, 4);
        numberField('子项错峰 (ms)', 'stagger', cur.stagger === undefined ? MOTION_DEFAULTS.stagger : cur.stagger, 0, 400, 10);
        selectField('播放次数', 'once', [['1', '只播放一次'], ['0', '每次进入都播放']],
          String(cur.once === undefined ? MOTION_DEFAULTS.once : (cur.once ? 1 : 0)));

        var note = document.createElement('div');
        note.className = 'text-muted';
        note.style.cssText = 'margin-top:6px;font-size:12px;line-height:1.6;';
        note.textContent = '动效只影响入场/交互表现，不影响内容；用户开启「减少动态效果」时自动关闭。'
          + '「子项错峰」只对“子项依次…”预设和卡片/格子类结构生效。';
        body.appendChild(note);

        // 预设为空时其余参数没意义：禁用它们，避免让人以为填了会生效
        function syncEnabled() {
          var on = String(presetSel.value || '') !== '';
          Array.prototype.forEach.call(body.querySelectorAll('[data-bf-motion-field]'), function (el) {
            if (el === presetSel) {
              return;
            }
            el.disabled = !on;
          });
          body.style.opacity = on ? '1' : '.55';
        }
        presetSel.addEventListener('change', syncEnabled);
        syncEnabled();

        toggle.addEventListener('click', function () {
          body.hidden = !body.hidden;
          toggle.textContent = body.hidden ? '展开' : '收起';
        });

        return box;
      }

      /** 按钮对象（text / url / style） */
      function buildButtonGroup(f, data) {
        var cur = (data && data[f.key] && typeof data[f.key] === 'object') ? data[f.key] : {};
        var wrap = document.createElement('div');
        wrap.style.cssText = 'display:flex;gap:8px;flex-wrap:wrap;';
        wrap.setAttribute('data-bf-key', f.key);
        wrap.setAttribute('data-bf-type', 'button');

        [['text', '按钮文案', 'text', '立即咨询'],
         ['url', '链接', 'text', '/p/contact'],
         ['style', '样式 primary/secondary/ghost', 'text', 'primary']].forEach(function (cfg) {
          var inp = document.createElement('input');
          inp.type = 'text';
          inp.className = 'form-control';
          inp.style.flex = cfg[0] === 'text' ? '1 1 40%' : '1 1 30%';
          inp.setAttribute('data-bf-sub', cfg[0]);
          inp.placeholder = cfg[1];
          inp.value = cur[cfg[0]] !== undefined && cur[cfg[0]] !== null ? String(cur[cfg[0]]) : '';
          if (cfg[0] === 'text' && !inp.value) {
            inp.placeholder = cfg[1] + '（如：' + cfg[3] + '）';
          }
          wrap.appendChild(inp);
        });

        return wrap;
      }

      /** items 列表块 */
      function buildItemsBlock(def, data) {
        var key = def.items_key || 'items';
        var box = document.createElement('div');
        box.className = 'gtsys-blockform__items';
        box.setAttribute('data-bf-items-key', key);

        var head = document.createElement('div');
        head.style.cssText = 'display:flex;align-items:center;justify-content:space-between;margin:14px 0 8px;padding-top:10px;border-top:1px dashed #e3e8ef;';
        head.innerHTML = '<strong style="font-size:13px;">' + escapeHtml(def.items.label || '列表') + '</strong>';
        var addBtn = document.createElement('button');
        addBtn.type = 'button';
        addBtn.className = 'btn btn-sm btn-default';
        addBtn.textContent = '+ 添加一条';
        head.appendChild(addBtn);
        box.appendChild(head);

        var list = document.createElement('div');
        list.className = 'gtsys-blockform__itemlist';
        box.appendChild(list);

        function addRow(itemData, index) {
          var card = document.createElement('div');
          card.className = 'gtsys-blockform__item';
          card.style.cssText = 'border:1px solid #e3e8ef;border-radius:6px;padding:10px 12px;margin-bottom:8px;background:#fcfdff;';

          var bar = document.createElement('div');
          bar.style.cssText = 'display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;';
          bar.innerHTML = '<span class="text-muted" style="font-size:12px;">' +
            escapeHtml(def.items.label || '条目') + ' ' + (index + 1) + '</span>';
          var tools = document.createElement('span');
          [['↑', '上移', -1], ['↓', '下移', 1], ['删除', '删除', 0]].forEach(function (t) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'btn btn-xs ' + (t[0] === '删除' ? 'btn-danger' : 'btn-default');
            b.textContent = t[0];
            b.title = t[1];
            b.style.marginLeft = '4px';
            b.addEventListener('click', function () {
              if (t[0] === '删除') {
                card.remove();
              } else {
                var sib = t[2] < 0 ? card.previousElementSibling : card.nextElementSibling;
                if (sib) {
                  if (t[2] < 0) { list.insertBefore(card, sib); } else { list.insertBefore(sib, card); }
                }
              }
              sync();
            });
            tools.appendChild(b);
          });
          bar.appendChild(tools);
          card.appendChild(bar);

          def.items.fields.forEach(function (f) {
            var line = document.createElement('div');
            line.className = 'form-group';
            line.style.marginBottom = '6px';

            var lb = document.createElement('label');
            lb.className = 'col-xs-12 col-sm-3 control-label';
            lb.style.cssText = 'padding-top:6px;font-size:12px;';
            lb.innerHTML = (f.required ? '<span class="gtsys-required" title="必填">*</span>' : '') +
              escapeHtml(f.label || f.key) + '：';
            line.appendChild(lb);

            var cc = document.createElement('div');
            cc.className = 'col-xs-12 col-sm-9';
            line.appendChild(cc);

            var el;
            if (f.type === 'select') {
              el = document.createElement('select');
              el.className = 'form-control';
              el.setAttribute('lay-ignore', '');
              Object.keys(f.options || {}).forEach(function (v) {
                var o = document.createElement('option');
                o.value = v;
                o.textContent = f.options[v];
                el.appendChild(o);
              });
              var cv = pick(itemData, f.key, f.default);
              el.value = cv === null || cv === undefined ? '' : String(cv);
            } else if (f.type === 'textarea') {
              el = document.createElement('textarea');
              el.className = 'form-control';
              el.rows = 2;
              el.value = valueOf(itemData, f.key, f.default);
            } else if (f.type === 'button') {
              el = buildButtonGroup(f, itemData || {});
            } else {
              el = document.createElement('input');
              el.type = f.type === 'number' ? 'number' : 'text';
              el.className = 'form-control';
              el.value = valueOf(itemData, f.key, f.default);
            }
            if (el && el.setAttribute) {
              el.setAttribute('data-bf-key', f.key);
              el.setAttribute('data-bf-type', f.type || 'text');
              el.setAttribute('data-bf-in-item', '1');
            }

            if (f.type === 'image') {
              // 条目内的图片字段：与标量字段同一套（文本框 + 上传挂载点 + 缩略图）
              var iid = 'bfimg_' + (++uid);
              el.id = iid;
              var ig = document.createElement('div');
              ig.className = 'input-group';
              ig.appendChild(el);

              var iw = document.createElement('span');
              iw.className = 'input-group-btn';
              var iup = document.createElement('span');
              iup.id = iid + '_upload';
              iw.appendChild(iup);
              ig.appendChild(iw);
              // 条目内图片同样给「图库」入口（与标量字段同一实现，避免两处漂移）
              addLibraryButton(el, ig, iw, iup, uploadUrl);

              cc.appendChild(ig);

              var ith = document.createElement('span');
              ith.id = iid + '_up';
              ith.style.cssText = 'display:inline-block;margin-top:4px;';
              ith.innerHTML = renderPreview(valueOf(itemData, f.key, ''));
              cc.appendChild(ith);
              var syncThumb = function () {
                ith.innerHTML = renderPreview(el.value.trim());
              };
              el.addEventListener('input', syncThumb);
              // 上传成功走的是 change（uploader 内 trigger('change')），只监听 input 会看不到预览
              el.addEventListener('change', syncThumb);
            } else if (f.type === 'url' && f.picker) {
              // 条目内的媒体文件地址（如「资料下载」里的下载地址）：同样接媒体库选择
              cc.appendChild(wrapUrlWithPicker(el, f.picker));
            } else if (el) {
              cc.appendChild(el);
            }

            card.appendChild(line);
          });

          card.addEventListener('input', sync);
          card.addEventListener('change', sync);
          list.appendChild(card);
          return card;
        }

        var existing = data[key];
        if (Array.isArray(existing) && existing.length) {
          existing.forEach(function (it, i) { addRow(it && typeof it === 'object' ? it : {}, i); });
        } else if ((def.items.min || 0) > 0) {
          addRow({}, 0);
        }

        addBtn.addEventListener('click', function () {
          addRow({}, list.children.length);
          sync();
        });

        return box;
      }

      /** 收集表单 → 写回 JSON（保留未知键） */
      function sync() {
        var type = currentType();
        var def = contract[type];
        if (!def) {
          return;
        }
        var base = readRaw();     // 保留专家手写的未知键
        var out = {};

        // 已知标量键：先剔除，后面按表单值重建
        (def.fields || []).forEach(function (f) { delete base[f.key]; });

        // 标量
        (def.fields || []).forEach(function (f) {
          var el = fieldsBox.querySelector('[data-bf-key="' + f.key + '"][data-bf-type="' + (f.type || 'text') + '"]:not([data-bf-in-item])');
          if (!el) {
            return;
          }
          if (f.type === 'button') {
            var b = {};
            el.querySelectorAll('[data-bf-sub]').forEach(function (sub) {
              var v = String(sub.value || '').trim();
              if (v !== '') {
                b[sub.getAttribute('data-bf-sub')] = v;
              }
            });
            if (Object.keys(b).length) {
              out[f.key] = b;
              if (!b.url) { b.url = '#'; }
            }
          } else {
            var val = String(el.value || '').trim();
            if (val !== '') {
              out[f.key] = f.type === 'number' ? Number(val) : val;
            }
          }
        });

        // 列表
        if (def.items && def.items.fields) {
          var key = def.items_key || 'items';
          var rows = [];
          fieldsBox.querySelectorAll('.gtsys-blockform__item').forEach(function (card) {
            var obj = {};
            def.items.fields.forEach(function (f) {
              var el = card.querySelector('[data-bf-key="' + f.key + '"][data-bf-type="' + (f.type || 'text') + '"]');
              if (!el) {
                return;
              }
              if (f.type === 'button') {
                var b2 = {};
                el.querySelectorAll('[data-bf-sub]').forEach(function (sub) {
                  var v2 = String(sub.value || '').trim();
                  if (v2 !== '') { b2[sub.getAttribute('data-bf-sub')] = v2; }
                });
                if (Object.keys(b2).length) { obj[f.key] = b2; }
              } else {
                var v3 = String(el.value || '').trim();
                if (v3 !== '') { obj[f.key] = f.type === 'number' ? Number(v3) : v3; }
              }
            });
            if (Object.keys(obj).length) {
              rows.push(obj);
            }
          });
          if (rows.length) {
            out[key] = rows;
          }
          delete base[key];
        }

        // 动效（2026-12-08）：跨类型附加键，不在 def.fields 里，单独收集
        var motionBox = fieldsBox.querySelector('[data-bf-motion]');
        if (motionBox) {
          var presetEl = motionBox.querySelector('[data-bf-motion-field="preset"]');
          var preset = presetEl ? String(presetEl.value || '').trim() : '';
          delete base.motion;
          if (preset) {
            var motionOut = { preset: preset };
            ['trigger', 'duration', 'delay', 'easing', 'distance', 'stagger', 'once'].forEach(function (key) {
              var el = motionBox.querySelector('[data-bf-motion-field="' + key + '"]');
              if (!el) {
                return;
              }
              var value = String(el.value || '').trim();
              if (value === '') {
                return;
              }
              // 数值项统一转数字：服务端会再收敛一次范围（sysblockmotion.php limits）
              motionOut[key] = (key === 'trigger' || key === 'easing')
                ? value
                : Number(value);
            });
            base.motion = motionOut;
          }
        }

        // 合并：未知键 + 新值
        Object.keys(out).forEach(function (k) { base[k] = out[k]; });

        raw.value = Object.keys(base).length
          ? JSON.stringify(base, null, 2)
          : '';
      }

      /** 原始 JSON → 表单（用户手改后失焦） */
      function pullFromRaw() {
        render();
      }

      function bindSync() {
        fieldsBox.addEventListener('input', sync);
        fieldsBox.addEventListener('change', sync);
        // jQuery 触发的 change 不会走到上面的原生监听（`uploader()` 与 `gtsys.popupSelected`
        // 都用 `$(input).val(v).trigger('change')`）—— 结果就是"选完图/选完文件，输入框有值、
        // config JSON 没变"。补一条 jQuery 委托把这类回填也同步进 JSON（2026-12-02 实测踩到）。
        if (window.jQuery) {
          window.jQuery(fieldsBox).on('change.gtsysBfSync input.gtsysBfSync', 'input,textarea,select', sync);
        }
      }
      // 首次渲染 + 事件绑定
      render();
      typeSelect.addEventListener('change', function () { render(); });
      raw.addEventListener('blur', pullFromRaw);

      // 提交前再同步一次，保证"只填表单、没触发 input"的情形也写入 JSON
      var formEl = root.closest('form');
      if (formEl) {
        formEl.addEventListener('submit', sync);
      }
    },

    /** 扫描并初始化页面上所有容器 */
    initAll: function () {
      document.querySelectorAll('.gtsys-blockform').forEach(function (el) {
        GtsysBlockForm.init(el);
      });
    }
  };

  // —— 小工具 ——
  function escapeHtml(s) {
    return String(s === null || s === undefined ? '' : s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }

  function valueOf(obj, key, dft) {
    if (obj && obj[key] !== undefined && obj[key] !== null) {
      return String(obj[key]);
    }
    return dft !== undefined && dft !== null ? String(dft) : '';
  }

  function pick(obj, key, dft) {
    if (obj && obj[key] !== undefined && obj[key] !== null) {
      return obj[key];
    }
    return dft;
  }

  function renderPreview(url) {
    if (!url) {
      return '';
    }
    return '<img src="' + escapeHtml(url) + '" alt="" style="max-height:60px;border:1px solid #e3e8ef;border-radius:4px;padding:2px;background:#fff;" onerror="this.style.display=\'none\'">';
  }

  window.GtsysBlockForm = GtsysBlockForm;

  // DOM 就绪即初始化（后台表单是整页渲染，不需要事件委托）
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', GtsysBlockForm.initAll);
  } else {
    GtsysBlockForm.initAll();
  }
})(window, document);
