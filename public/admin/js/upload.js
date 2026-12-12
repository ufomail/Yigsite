/*
picker 按钮ID
thumb input输入框ID
num 上传图片的数量
multiple false 单图上传 true多图上传
srcs  初始化已经上传的多图
filetype   image 图片上传 file 文件上传
*/

/**
 * 解析上传字段存储值（多图/多文件描述，2026-09-11）
 * 存储约定（与 PHP app/common.php 的 upload_items() 一一对应，改一侧必须同步另一侧）：
 *   条目之间以 | 分隔（沿用原约定 → 存量数据 url1|url2 天然兼容，无 @@ 即视为无描述）；
 *   条目内 URL 与描述以 @@ 分隔：url@@描述，描述为 encodeURIComponent 百分号编码
 *   （另把 encodeURIComponent 漏掉的单引号额外编码为 %27，原因见 buildUploadValue）
 *   —— 描述里的 | 与 @@ 都会被编码，不会破坏分隔语义；编码结果不含引号/尖括号/&，
 *   可原样通过后端全局 html_in 过滤（app/Request.php 的 filter）。
 * @param  {String} value 隐藏域存储值
 * @return {Array}  [{url: 原始URL, desc: 原始描述}]，已跳过空条目
 */
function parseUploadItems(value) {
	var items = [];
	var segments = String(value === null || value === undefined ? '' : value).split('|');
	for (var i = 0; i < segments.length; i++) {
		var seg = $.trim(segments[i]);
		if (!seg) continue;
		// 只按第一个 @@ 切分：描述已百分号编码，条目内不会再出现第二个 @@
		var pos = seg.indexOf('@@');
		var url = pos === -1 ? seg : seg.substring(0, pos);
		var desc = '';
		if (pos !== -1) {
			try {
				desc = decodeURIComponent(seg.substring(pos + 2));
			} catch (e) {
				// 存量/异常数据里的非法百分号序列：按原文兜底，不因解码失败丢掉整个条目
				desc = seg.substring(pos + 2);
			}
		}
		if (url) items.push({ url: url, desc: desc });
	}
	return items;
}

/**
 * 上传条目数组回写存储串（parseUploadItems 的逆运算）
 * 空描述不输出 @@ 段（保持存量「纯 URL」形态，避免产生无意义的 @@）
 * 注意：encodeURIComponent 不转义单引号（'），而生成视图里 srcs 是单引号 JS 字面量
 * （uploader('…', '…', 'image', true, '{$info.x}', …)），裸单引号会截断脚本 ——
 * 故额外编码为 %27（decodeURIComponent/rawurldecode 均能还原）。
 * @param  {Array}  items [{url, desc}]
 * @return {String} 存储串
 */
function buildUploadValue(items) {
	var parts = [];
	for (var i = 0; i < items.length; i++) {
		if (!items[i] || !items[i].url) continue;
		parts.push(items[i].desc
			? items[i].url + '@@' + encodeURIComponent(items[i].desc).replace(/'/g, '%27')
			: items[i].url);
	}
	return parts.join('|');
}

/**
 * HTML 属性值转义：描述为用户自由文本，写入 value/alt/title 前必须转义，
 * 否则描述里的引号会截断属性（upload.js 为独立脚本，不依赖 gtsys 命名空间，故本地实现）
 */
function escapeUploadAttr(str) {
	return String(str === null || str === undefined ? '' : str)
		.replace(/&/g, '&amp;')
		.replace(/</g, '&lt;')
		.replace(/>/g, '&gt;')
		.replace(/"/g, '&quot;')
		.replace(/'/g, '&#39;');
}

/**
 * 取（必要时创建）上传进度条容器 `li.{thumb}_process`
 *
 * 背景（2026-10-11 修 TB1/D10 · 方案 B「只补进度条」）：
 *   `onUploadProgress` 原本只写 `$('.'+thumb+'_process')` 并 appendTo 它，但**全仓没有任何地方
 *   创建过这个元素**（多图/多文件的 `createList` 只建文件条目 `li`，从不建 `_process` 项）——
 *   实测 `$li` 恒为空 jQuery 对象，`appendTo(空)` 被静默丢弃 ⇒ **进度条从来不会显示**（单上传与多图皆然）。
 *   单上传更彻底：`createList` 连文件条目都不建（只有 `multiple==true` 两个分支）。
 *
 * 方案 B 的边界：**只补进度条，不给单上传加文件列表**（避免改变既有观感）——
 *   故此处只创建进度容器，不碰文件条目逻辑。
 *
 * 锚点优先级（前三项沿用既有约定，第四项是本修复新增的单上传兜底）：
 *   ① 已存在的 `.{thumb}_process`（幂等复用，避免重复创建）；
 *   ② `$queue`（调用方传入的上传列表 `ul.filelist`，多图/多文件用）——
 *      **必须显式传参**：`UploaderList` 是 `uploader()` 内的局部对象，全局取不到；
 *   ③ `.{thumb}` 容器（多图/多文件模板的挂载类）；
 *   ④ **`#<thumb>_upload` 的父节点**（单上传模板的锚点：`<span id="{field}_upload">`）
 *      —— 插到该 span 之后，进度条与「上传图片」按钮同排，观感与既有控件一致。
 *
 * @param {string} thumb  上传域控件 id（如 'f_image'），约定其进度容器类名为 `{thumb}_process`
 * @param {jQuery} [$queue] 可选：上传列表 ul（调用方从 `UploaderList.queue` 传入）
 * @returns {jQuery} 进度容器（取不到锚点时返回空 jQuery 对象，调用方据此跳过渲染）
 */
function ensureUploadProgressBox(thumb, $queue) {
	var cls = thumb + '_process';
	var $box = $('.' + cls).first();
	if ($box.length) { return $box; }

	// ② 多图/多文件：挂到上传列表 ul 上（它本身就是该上传域的文件区）
	if ($queue && $queue.length) {
		$box = $('<li class="' + cls + ' list-unstyled"></li>').appendTo($queue);
		return $box;
	}

	// ③ 多图/多文件模板的容器类（与库调用第 2 参同名）
	var $wrap = $('.' + thumb).first();
	if ($wrap.length) {
		$box = $('<div class="' + cls + '"></div>').appendTo($wrap);
		return $box;
	}

	// ④ 单上传兜底：插到 `<span id="{thumb}_upload">` 之后（进度条与上传按钮同排）
	var $anchor = $('#' + thumb + '_upload');
	if ($anchor.length) {
		$box = $('<span class="' + cls + '" style="display:inline-block;min-width:120px;margin-left:6px;vertical-align:middle;"></span>')
			.insertAfter($anchor);
		return $box;
	}

	return $();   // 无锚点：调用方跳过（不抛错，避免打断同页其它初始化）
}

/**
 * 清理上传进度条（成功/失败后都要清，否则失败时会永久停在「上传中」）
 * @param {string} thumb 上传域控件 id
 */
function clearUploadProgressBox(thumb) {
	var $box = $('.' + thumb + '_process');
	if (!$box.length) { return; }
	var $p = $box.find('.progress');
	if ($p.length) { $p.fadeOut(); }
	// 单上传兜底容器是本函数创建的独立 span：淡出后自行移除，避免残留空白占位
	if ($box.is('span')) {
		setTimeout(function () { $box.remove(); }, 400);
	}
}

function uploader(picker,thumb,filetype,multiple,srcs,uploadUrl){
	// 幂等重建：tabform 的隐藏面板在 DOM ready 时初始化会导致 WebUploader 未绑定 pick 点击
	// （面板 display:none 时建立的结构无法响应点击，真实浏览器实测不弹文件选择框）。
	// 页面切换 Tab 后会再次调用本函数，此时容器已存在 → 清空重建，令 pick 重新获取并绑定事件。
	var $exist = $('#' + picker);
	if ($exist.hasClass('webuploader-container')) {
		$exist.removeClass('webuploader-container').html('');
	}

	var uploader,
	UploaderList = {
		init: function () {
			// 复用已存在的文件列表容器（重建/重复初始化时避免堆积多个 ul.filelist）
			var $ul = $('.' + thumb).children('ul.filelist').first();
			if (!$ul.length) {
				// 多文件列表用 list-group 美化（文件项走 list-group-item 样式，多图保持原版缩略图布局）
				$ul = $('<ul class="filelist' + (filetype == 'file' ? ' list-group' : '') + '"></ul>')
					.prependTo($('.' + thumb));
			}
			this.queue = $ul;
			// 已回显过列表项（编辑回显/重建后旧列表仍在）则不重复创建，防止叠加
			if (srcs && !$ul.children('li').length) {
				// image 与 file 回显值均以 | 分隔条目存储（单图=单个 URL，多图=url1|url2，
				// 多图条目还可带描述 url@@描述）。统一走 parseUploadItems 解析：
				// 原 image 分支用 eval('(...)') 期望 JSON 对象数组，与 gtsys 的 | 拼接约定不符，
				// 会使已存文件无法回显并抛正则标志语法错误（2026-09-03 已改）。
				var album = parseUploadItems(srcs);
				var length = 0;
				for(var i in album) {
					length++;
					UploaderList.createList({
						name: '',
						dir: album[i]['url'],
						title: album[i]['desc'], // 描述回填到条目下的「描述」输入框
						dom: null
					});
				}
				this.fileCounts = length;
			}
		},
		queue: null,
		files: [], // 上传文件操作数据数组
		// 设置第一张图片为封面
		
		createList: function (data) {
			if(multiple == true && filetype == 'image'){
				this.files.push(data);
				var index = this.files.length - 1;
				var title = '';
				if(this.files[index].title){
					title = this.files[index].title;
				}
				var classname = getFileName(this.files[index].dir);
				// 缩略图下带「描述」输入框（class=gtsys-file-desc，供 initFileDescSync 委托监听 +
				// syncFileListValue 取值）；描述为用户自由文本，写入 value 前必须属性转义
				var li_html = '<li draggable="true" style="margin:5px 5px 5px 0; position:relative; cursor:move" class='+classname+' data-url="' + this.files[index].dir + '">' + 
						'<p><img width="100" height="100" src="' + this.files[index].dir +'"/><div style="top:0;right:-30px; left:50px;position:absolute;"><button class="btn btn-danger btn-xs" onclick=delfile(\''+this.files[index].dir+'\',\''+thumb+'\')><i class="fa fa-trash"></i></button></div></p>' + 
						'<input type="text" class="gtsys-file-desc" value="'+escapeUploadAttr(title)+'" placeholder="描述" style="width:100px; padding:1px; margin-top:2px; border:1px solid #e5e6e7">' + 
						'</li>',
					$li = $(li_html),
					$wrap = $li.find('p.imgWrap'),
					$del = $li.find('p.cancel');
				this.files[index].dom = $li
				$li.appendTo( this.queue );	
			}else if(multiple == true && filetype == 'file'){
				this.files.push(data);
				var index = this.files.length - 1;
				var title = '';
				if(this.files[index].title){
					title = this.files[index].title;
				}
				var classname = getFileName(this.files[index].dir);
				var fname = this.files[index].dir.split('/').pop();
				// 列表组样式：图标 + 文件名（可点击下载/预览）+ 右侧删除按钮；
				// class 保留文件名（delfile 删除匹配用），叠加 list-group-item 组件样式
				// 缩略/条目下方带「描述」输入框（class=gtsys-file-desc，供 initFileDescSync 委托监听 +
				// syncFileListValue 取值），与多图一致；描述为用户自由文本，写入 value 前必须属性转义
				var li_html = '<li draggable="true" class="list-group-item '+classname+'" data-url="' + this.files[index].dir + '" style="cursor:move;position:relative;padding-right:60px;">'
						+ '<i class="fa fa-file-o"></i>&nbsp;<a href="' + this.files[index].dir + '" target="_blank" title="' + this.files[index].dir + '">' + fname + '</a>'
						+ '<button class="btn btn-danger btn-xs" style="position:absolute;right:8px;top:50%;margin-top:-11px;" onclick=delfile(\''+this.files[index].dir+'\',\''+thumb+'\')><i class="fa fa-trash"></i></button>'
						+ '<input type="text" class="gtsys-file-desc" value="'+escapeUploadAttr(title)+'" placeholder="描述" style="width:100%; padding:1px; margin-top:4px; border:1px solid #e5e6e7">'
						+ '</li>',
					$li = $(li_html),
					$wrap = $li.find('p.imgWrap'),
					$del = $li.find('p.cancel');
				this.files[index].dom = $li
				$li.appendTo( this.queue );	
			}else{
				// 单图：把上传结果写回输入框，并补一次 change —— 页面可据此做**即时预览**。
				// `.val()` 本身不触发事件，于是图片类字段原本"传完了页面上看不到任何变化"
				// （应用级「系统配置」的 LOGO 预览就靠这次 change 联动，见 admin/view/config/index.html）。
				$("#"+thumb).val(data.dir).trigger('change');
			}
			
		}
	};

	// 回显初始化异常隔离：旧数据/异常内容导致 createList 解析抛错时，
	// 不得向外抛出中断同页后续 uploader()/gtsys.initForm()/gtsys.initSubmit()
	// （否则表单校验与提交按钮绑定失效，出现「修改不生效」等连锁问题）；
	// 失败仅影响本上传域已有文件回显，上传功能不受影响。
	try {
		UploaderList.init();
	} catch (e) {
		console.error('uploader 回显初始化失败(' + picker + '):', e);
	}

	// 多图/多文件：启用拖拽排序（原生 HTML5 拖放，与 gtsys-form.js 复选框排序同模式），
	// 排序完成后按 DOM 顺序同步隐藏域 | 值
	if (multiple) {
		initFileListSortable(thumb);
		// 多图/多文件条目都带「描述」输入框：其值不进隐藏域就永远不会落库（历史缺陷），此处补监听
		initFileDescSync(thumb);
	}

	var label,title,extensions,mimeType;
	var urlarr = uploadUrl.split('&');
	if(filetype == 'image'){
		// 图片类按钮文字统一「图片上传」：单图/多图（multiple）都必须有 label，
		// 否则多图分支漏设 label → WebUploader 按钮无文字，叠加无样式时整块不可见
		label = '图片上传';
		if(multiple == true){
			title = 'images';
			extensions = 'gif,jpg,jpeg,bmp,png';
			mimeType = 'image/*';
		}else{
			title = 'images';
			extensions = 'gif,jpg,jpeg,bmp,png';
			mimeType = 'image/*';
		}
		
	}else if(filetype == 'file'){
		label = '文件上传';
		title = 'files';
		extensions = '*';
		mimeType = '*';
	};

	// 站点归属（2026-12-03）：把当前站点作用域带进上传请求，后端据此写 cd_file.site_id
	// （站点作用域条未启用时为空串 → 后端记 0 = 仅超管可见）
	var gtSiteId = (window.gtsysSiteScope && typeof window.gtsysSiteScope.current === 'function')
		? (window.gtsysSiteScope.current() || '') : '';

	// 初始化Web Uploader
	uploader = WebUploader.create({
		// 站点归属随每次上传提交（OSS 直传分支会覆盖 formData，那条路径本就不经本站后端记账）
		formData: gtSiteId ? { site_id: gtSiteId } : {},
		// 选完文件后，是否自动上传。
		auto: true,
		runtimeOrder: 'html5',
		// 文件接收服务端。
		server: uploadUrl,
		// CSRF token（2026-10-24）：上传走 webuploader 自己的 XHR，不经过 $.ajaxSetup，
		// 必须显式带 X-CSRF-Token（后端 my.csrf_enable 开启后否则 403）
		headers: (function () {
			var m = document.querySelector('meta[name="csrf-token"]');
			return (m && m.content) ? { 'X-CSRF-Token': m.content } : {};
		})(),
		compress: false,//不启用压缩
		resize: false,//尺寸不改变
		// 选择文件的按钮。可选。
		// 内部根据当前运行是创建，可能是input元素，也可能是flash.
		pick: {
			id: '#'+picker,
			multiple: multiple, // 多文件上传
			label: label, // 按钮文字
		},

		accept: {
			title: title,
			extensions: extensions,
			mimeTypes: mimeType
		},
		duplicate :true
	});
	
	
	uploader.on("uploadStart", function(file){
		if(urlarr[1]){
			 $.ajax({
				async:false,
				type: 'post',
				url: urlarr[1],
				data : {filename:get_suffix(file.name)},
				success: function (res) {
					uploader.options.formData = {
						token : res.token,
						key: res.key,
						policy:res.policy,
						OSSAccessKeyId:res.OSSAccessKeyId,
						callback:res.callback,
						Signature:res.sign
					}
				}
			});
		}
    });
	
	uploader.onUploadProgress = function (file, percentage) {
		// 取（必要时创建）进度容器 —— 修复前此处只查不建，而全仓无人创建该元素 ⇒ 进度条从不显示
		// （单上传与多图皆然）。详见 ensureUploadProgressBox 注释（2026-10-11 修 TB1/D10）
		var $li = ensureUploadProgressBox(thumb, UploaderList && UploaderList.queue);
		if (!$li.length) { return; }   // 无锚点（异常 DOM）：跳过渲染，不抛错
		var $percent = $li.find('.progress .progress-bar');
		// 避免重复创建
		if (!$percent.length) {
			$percent = $('<div class="progress progress-striped active">' +
					'<div class="progress-bar" role="progressbar" style="width: 0%">' +
					'</div>' +
					'</div>').appendTo($li).find('.progress-bar');
		 }
		var $state = $li.find('p.state');
		if ($state.length) { $state.text('上传中'); }
		$percent.css('width', percentage * 100 + '%');
	};
	
	// 上传成功后触发
	uploader.onUploadSuccess = function( file, response ) {
		if(response.code == 1 || (response.hash !== '' && response.key !== '')) {
			if(response.code !== 1){
				response.data = urlarr[2]+'/'+response.key;
			}
			UploaderList.createList({
				name: file.name,
				dir: response.data,
				dom: null,
				fileId: file.id,
			});
			// 多图/多文件：直接按当前 DOM 顺序回写隐藏域（createList append 到列表尾部）
			if(multiple == true){
				syncFileListValue(thumb);
			}
			$('.'+thumb+'_process').find('.progress').fadeOut();
			// 单上传兜底容器由 ensureUploadProgressBox 创建：进度条完成后一并移除，避免残留空占位
			clearUploadProgressBox(thumb);
		} else {
			alert("图片" + file.name + "上传失败！");
		}
		return true;
	};
	
	

	// 上传失败后触发
	uploader.onUploadError = function( file, reason ) {
		// 失败也必须清进度条（否则永久停在「上传中」，用户以为还在传）
		clearUploadProgressBox(thumb);
		alert('上传失败！');
		return false;
	};

	uploader.onError = function( code ) {
		// 同上：任何错误码路径都要清掉进度条（含超限/类型不符等在选择阶段就被拦下的情况）
		clearUploadProgressBox(thumb);
		var tx = '';
		if(code === 'F_EXCEED_SIZE') {
			tx = '请上传文件小于1M的图片';
		} else if(code === 'Q_EXCEED_SIZE_LIMIT') {
			tx = '添加的图片总大小超过10M';
		} else if(code === 'Q_TYPE_DENIED') {
			tx = '请上传gif,jpg,jpeg,bmp,png格式图片';
		} else if(code === 'Q_EXCEED_NUM_LIMIT') {
			tx = '最多添加10张图片';
		} else if(code === 'F_DUPLICATE') {
			tx = '请选择不同的图片';
		} else {
			tx = code;
		}
		alert( '错误: ' + tx );
	};
}

/**
 * 删除已上传文件项（多图/多文件通用）
 * @param src   被删除文件的 URL
 * @param thumb 所属上传域的控件 id（如 't_images'）——用于限定删除范围并同步隐藏域值；
 *              不传时回退为全文档删除（兼容无作用域的旧调用）。
 * 修复要点（两个历史缺陷）：
 *  1. 旧实现仅按文件名 class 做全文档 $("."+classname).remove()：同页存在多个上传域
 *     （多图 + 多文件等）且存有同名文件时，删除其中一个会把其它域的列表项一并删掉；
 *     现改为只在 .{thumb} 容器内移除匹配项，跨域互不影响。
 *  2. 旧实现删除后不更新隐藏 input(#thumb) 的值，提交时被删 URL 仍随表单保存，
 *     删除不生效；现按条目解析后同步剔除该 URL（条目可能带描述 url@@描述，
 *     故必须解析出 URL 再比对，直接拿整段比对会漏删）。
 */
function delfile(src, thumb)
{
    // 限定作用域：多图/多文件的上传列表容器为 .{thumb}；容器不存在时回退全文档（保留旧行为）
    var $scope = (thumb ? $('.' + thumb) : $());
    if (!$scope.length) {
        $scope = $(document);
    }

    // 只移除本域内「文件基本名（去扩展名）」匹配的列表项，避免跨域误删同名文件；
    // 用 filter 精确比对 class 属性，规避文件名含特殊字符时 CSS 选择器注入/语法错误。
    // 多文件列表项的 class 为 list-group-item + 文件名（复合 class），须按空格分词后包含比对
    var classname = getFileName(src);
    $scope.find('li').filter(function () {
        var cls = ($(this).attr('class') || '').split(/\s+/);
        return cls.indexOf(classname) !== -1;
    }).remove();

    // 同步隐藏域：把被删 URL 从条目串中剔除（保留其余条目的描述），保证提交时删除真正生效
    if (thumb) {
        var $input = $('#' + thumb);
        if ($input.length) {
            var keep = parseUploadItems($input.val()).filter(function (it) { return it.url !== src; });
            $input.val(buildUploadValue(keep));
        }
    }
}

function getFileName(o) {
    var pos = o.lastIndexOf('/');
    return o.substring(pos + 1).split('.')[0];
}

function setUploadButton(pick){
	$("#"+pick).find(".webuploader-pick").css({
		'width':'100px',
		'height':'125px',
		'background':'url("/static/img/upload.png")',
		'margin-top':'5px',
		'margin-right':'5px',
		'border':'1px solid #ddd',
	});
}

/**
 * 多图/多文件（multiple=true）上传列表启用拖拽排序——原生 HTML5 拖放，
 * 与 gtsys-form.js 的 initCheckboxSortable 同一模式，无需 jQuery UI。
 * dragstart 记录源项，dragover 在目标项前半/后半插入占位符，drop 完成 DOM 重排，
 * 重排后按 DOM 顺序回写隐藏域(#thumb)（多图条目含描述时写 url@@描述，见 syncFileListValue），
 * 提交顺序即视觉顺序。
 * 说明：li 由 createList 生成时已带 data-url（完整 URL），排序无需再反查。
 * @param thumb 上传域控件 id（如 't_images'），兼作列表容器 class
 */
function initFileListSortable(thumb) {
	var $ul = $('.' + thumb).children('ul.filelist').first();
	if (!$ul.length) return; // ul 未创建（UploaderList.init 已保证存在，兜底跳过）
	// 幂等：上传器在 ready/切 Tab 时可能被多次初始化，先清理旧绑定
	$ul.off('.gtsysFileSort');

	$ul.on('dragstart.gtsysFileSort', 'li', function (e) {
		e.originalEvent.dataTransfer.effectAllowed = 'move';
		$ul.data('gtsysDragEl', this);
		$(this).css('opacity', '0.4');
	});
	$ul.on('dragend.gtsysFileSort', 'li', function () {
		$(this).css('opacity', '');
		$ul.removeData('gtsysDragEl');
		$ul.find('.gtsys-file-sort-placeholder').remove();
	});
	// 阻止默认以允许放置；根据鼠标相对目标项的上/下半决定插前或插后
	$ul.on('dragover.gtsysFileSort', function (e) {
		e.preventDefault();
		e.originalEvent.dataTransfer.dropEffect = 'move';
		$ul.find('.gtsys-file-sort-placeholder').remove();
		var $srcEl = $ul.data('gtsysDragEl');
		var $target = $(e.target).closest('li');
		if (!$srcEl || $target.length === 0 || $target[0] === $srcEl) return;
		var rect = $target[0].getBoundingClientRect();
		// 注意：jQuery 2.x 的事件 fix 不会把 clientY 拷贝到 jQuery.Event 顶层（实测 undefined），
		// 必须读 originalEvent.clientY，否则插前/插后判定恒为插前
		var clientY = e.originalEvent ? e.originalEvent.clientY : (e.clientY || 0);
		var after = (clientY - rect.top) > (rect.height / 2);
		// 占位符：图片项为 float:left，须同尺寸同 float 才不换行跳动；
		// 文件项在 list-group 中为整行块，占位符用块级虚线撑出同位
		var isListGroup = $ul.hasClass('list-group');
		var phStyle = isListGroup
			? 'display:block;height:' + ($srcEl.offsetHeight || 36) + 'px;border:1px dashed #337ab7;background:#f2f7ff;'
			: 'float:left;width:'
				+ ($srcEl.offsetWidth || 100) + 'px;height:'
				+ ($srcEl.offsetHeight || 40) + 'px;border:1px dashed #337ab7;background:#f2f7ff;margin:5px 5px 5px 0;';
		var $ph = $('<div class="gtsys-file-sort-placeholder" style="' + phStyle + '"></div>');
		$ph[after ? 'insertAfter' : 'insertBefore']($target);
	});
	$ul.on('drop.gtsysFileSort', function (e) {
		e.preventDefault();
		var $src = $($ul.data('gtsysDragEl'));
		var $ph = $ul.find('.gtsys-file-sort-placeholder');
		$ul.removeData('gtsysDragEl');
		if ($src.length && $ph.length && $src[0] !== $ph[0]) {
			$ph.replaceWith($src); // 源项移到占位位置，完成 DOM 重排
		}
		$ul.find('.gtsys-file-sort-placeholder').remove();
		$src.css('opacity', '');
		syncFileListValue(thumb);
	});
}

/**
 * 多图/多文件条目「描述」输入框变更时回写隐藏域(#thumb)
 * 描述若不回写，提交时随表单走的只有隐藏域值 → 描述永远不落库（本函数即该缺陷的修复，
 * 2026-09-11 多图上线，同日扩展到多文件）。
 * 事件委托绑在 ul.filelist（条目由上传成功/回显动态 append，静态绑定会漏）；
 * 命名空间隔离 + 幂等重建（切 Tab 会重新初始化上传器，旧绑定须先清理）。
 * @param thumb 上传域控件 id（如 't_images'/'t_files'）
 */
function initFileDescSync(thumb) {
	var $ul = $('.' + thumb).children('ul.filelist').first();
	if (!$ul.length) return; // ul 未创建（UploaderList.init 已保证存在，兜底跳过）
	$ul.off('.gtsysFileDesc');
	// input 覆盖键入/粘贴/清空；change 兜住自动填充等不触发 input 的场景
	$ul.on('input.gtsysFileDesc change.gtsysFileDesc', 'input.gtsys-file-desc', function () {
		syncFileListValue(thumb);
	});
}

/**
 * 按当前 DOM 顺序将多图/多文件列表条目回写隐藏域(#thumb)
 * 条目含描述时写 url@@描述（描述百分号编码，见 parseUploadItems/buildUploadValue）；
 * 多图与多文件条目都带 input.gtsys-file-desc 描述输入框，取不到值即视为无描述。
 * @param thumb 上传域控件 id
 */
function syncFileListValue(thumb) {
	var items = [];
	$('.' + thumb).children('ul.filelist').first().children('li').each(function () {
		var url = $(this).data('url');
		if (!url) { return; }
		items.push({
			url: url,
			desc: $(this).find('input.gtsys-file-desc').val() || ''
		});
	});
	$('#' + thumb).val(buildUploadValue(items));
}

function get_suffix(filename) {
    pos = filename.lastIndexOf('.')
    suffix = ''
    if (pos != -1) {
        suffix = filename.substring(pos)
    }
    return suffix;
}

/**
 * 单图字段「当前图片」预览（2026-12-02 新增）
 *
 * 解决的问题（站点后台实测）：单图上传字段（`cd_field.type=10`）在表单里**只有一行路径文本** ——
 * 手动上传完、或从图库选完，页面上看不到图，用户确认不了"选中的是不是这张"；
 * 站点 Logo / 内容封面 / 区块配图这类字段尤其难用。
 *
 * 契约（与生成模板 `app/sys/template/gen/admin/view/field/image.php` 一一对应）：
 *   字段输入框 `#<field>` 之后紧跟 `<div data-preview-for="<field>"><img></div>`；
 *   本函数按 `data-preview-for` 找到输入框，值变化（手动上传 / 图库选择 / 手输路径 / 清除）
 *   时同步 `<img src>` 与容器显隐。模板没输出预览容器时不生效（老产物零回归）。
 *
 * 三条判定（都不抛异常，避免一个坏值打挂整页表单）：
 *   1. 空值 → 整个预览块隐藏（不显示裂图占位）；
 *   2. 图片扩展名（位图 + svg/webp/avif/ico，与列表 formatter 同清单）→ 显示预览；
 *   3. 其它扩展名（如误填 PDF/压缩包路径）→ 只隐藏 `<img>`，不显示破图。
 */
function initImageFieldPreview() {
	var $ = window.jQuery;
	if (!$) { return; }
	var imgRe = /\.(jpe?g|png|gif|bmp|webp|svg|avif|ico)(\?|#|$)/i;

	$('[data-preview-for]').each(function () {
		var $box = $(this);
		var field = $box.attr('data-preview-for');
		var $input = $('#' + field);
		if (!$input.length) { return; }
		var $img = $box.find('img').first();
		if (!$img.length) { return; }

		/** 按输入框当前值同步预览（空 → 隐藏整块；非图 → 只隐藏 img） */
		function sync() {
			var val = $.trim($input.val() || '');
			if (val === '') {
				$box.hide();
				return;
			}
			if (imgRe.test(val)) {
				$img.attr('src', val).show();
				$box.show();
				return;
			}
			$img.hide();
			$box.show();
		}

		// change 覆盖上传成功 / 图库回填（popupSelected 会 trigger('change')）；input 覆盖手动键入粘贴
		$input.off('.gtsysImgPreview').on('change.gtsysImgPreview input.gtsysImgPreview', sync);
		// 图片 404 / 跨域失败：只隐藏，不留破图图标
		$img.off('.gtsysImgPreview').on('error.gtsysImgPreview', function () { $(this).hide(); });
		// 「清除图片」：清空隐藏/可见输入框并触发 change，让校验与提交拿到空值
		$box.find('.gtsys-image-preview-clear').off('.gtsysImgPreview').on('click.gtsysImgPreview', function (e) {
			e.preventDefault();
			$input.val('').trigger('change');
			sync();
		});

		sync();
	});
}

// DOM 就绪后初始化：upload.js 在多数骨架里于 body 末尾引入，此时字段已在 DOM 中；
// 仍走 ready 以兼容"先引入脚本、后渲染表单"的页面。
if (typeof jQuery !== 'undefined') {
	jQuery(function () {
		try { initImageFieldPreview(); } catch (e) {
			if (window.console && console.warn) { console.warn('[gtsys] 图片预览初始化异常：' + (e && e.message)); }
		}
	});
}

