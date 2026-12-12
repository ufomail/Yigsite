(function () {
	var $ax = function (url, success, error) {
		this.url = url;
		this.type = "post";
		this.data = {};
		this.dataType = "json";
		this.async = false;
		this.success = success;
		this.error = error;
	};
	
	$ax.prototype = {
		start : function () {	
			var me = this;
			
			$.ajax({
		        type: this.type,
		        url: this.url,
		        dataType: this.dataType,
		        async: this.async,
		        data: this.data,
				beforeSend: function(xhr) {
					// CSRF（2026-11-01）：$ax 是**独立封装**，不经过 Feng.js 的 $.ajaxSetup。
					// 登录页正是用 $ax 提交的 —— 不加这一行，"已登录状态下再登录（切换账号）"
					// 会被 CsrfGuard 判成"已登录写请求"而回 403「页面已过期」（实测）。
					// 取不到 meta 时静默跳过（未开 CSRF 的环境零影响）。
					var m = document.querySelector('meta[name="csrf-token"]');
					if (m && m.content) { xhr.setRequestHeader('X-CSRF-Token', m.content); }
				},
		        success: function(data) {
					me.success(data);
//		        	1===data.code ? me.success(data) : me.success(data);
		        },
		        error: function(data) {
		        	me.error(data);
		        }
		    });
		}, 
		
		set : function (key, value) {
			if (typeof key == "object") {
				for (var i in key) {
					if (typeof i == "function")
						continue;
					this.data[i] = key[i];
				}
			} else {
				this.data[key] = (typeof value == "undefined") ? $("#" + key).val() : value;
			}
			return this;
		},
		
		setData : function(data){
			this.data = data;
			return this;
		},
		
		clear : function () {
			this.data = {};
			return this;
		}
	};
	
	window.$ax = $ax;
	
} ());