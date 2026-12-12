//引用自原有菲尔奔宝的JS方法。
$(document).ready(function() {
	
	//删除确认
	$('.dele').click(function(){
		tt=confirm('确认删除此数据？');
		if (tt) 
			window.location=$(this).attr('href');
		else
			return false;
	});
	//操作确认
	$('.comfirm').click(function(){
		tt=confirm($(this).attr('info'));
		if (tt) 
			window.location=$(this).attr('href');
		else
			return false;
	});
	//删除确认
	$('.ajaxdele').click(function(){
			$.get($(this).attr('href'),'date='+Math.random(),function(data){
				eval(data);
			}); 
			return false
	});
	//删除确认
	$('.ajaxcomfirmdele').click(function(){
		tt=confirm('确认删除此数据？');
		if (tt) 
		{
			$.get($(this).attr('href'),'date='+Math.random(),function(data){
				eval(data);
			}); 
			return false
		}
		else
		{
			return false;
		}
	});
	$('.inputajax').bind('input propertychange', function() {  
		obj=this;
		tag=$(this).attr('for');
		if($(obj).val().length>=2)
		{
			$.get($(this).attr('href'),'val='+$(obj).val()+'&date='+Math.random(),function(data){
				if($('#'+tag)[0].tagName=='INPUT')
				{
					$('#'+tag).val(data);
				}else{
					$('#'+tag).show();
					$('#'+tag).html(data);
				}	
			}); 
		}
		return false;
    });  
	//changeajax
	$('.changeajax').change(function(){
		if($(this).attr('type')=='checkbox')
		{
			if($(this).is(':checked')==false)
			{
				var oldval=$(this).val();
				$(this).val(0);
			}
		}
		
		
		if($(this).attr('type')=='select')
		{
			//alert($(this).val());
		}
		if($(this).attr('save')!=undefined)
		{
			val=$(this).val();
			if($(this)[0].tagName=='SELECT')
			{
				val=$(this).children('option:selected').val();
			}
			$.get($(this).attr('save'),'val='+encodeURIComponent(val)+'&date='+Math.random(),function(data){
				eval(data);
			}); 
		}else{
			//console.log($(this).val());
			//alert($(this).val());
			$.get($(this).attr('url'),'val='+encodeURIComponent($(this).val())+'&date='+Math.random(),function(data){
				eval(data);
			}); 
		}
		//还原checkbox值
		if($(this).attr('type')=='checkbox')
		{
			if($(this).is(':checked')==false)
			{
				$(this).val(oldval);
			}
		}
	});
    //禁用disable的链接
	$('a.disable').click(function(){
		return false;
	});
	/*ajax return*/
	$('a.ajaxreturn').click(function(){
		obj=this;
		tag=$(this).attr('for');
		if($('#'+tag)[0].tagName=='INPUT')
		{
			$('#'+tag).val('正在加载');
		}else{
			$('#'+tag).html('<div class="loading"></div>');
		}
		$.get($(this).attr('href'),'date='+Math.random(),function(data){
			if($('#'+tag)[0].tagName=='INPUT')
			{
				$('#'+tag).val(data);
			}else{
				$('#'+tag).show();
				$('#'+tag).html(data);
			}	
		}); 
		return false;
	});
	/*ajax return*/
	$('.ajaxreturn').submit(function(){
		var str=$(this).serialize();
		if (Validator.Validate(this, 3) == true) {
            obj=this;
			tag=$(this).attr('for');
			oldhtml=$(obj).find('#'+tag).html();
			$(obj).find('#'+tag).html('<div class="loading"></div>');
			$.post($(this).attr('action'),str+'&date='+Math.random(),function(data){
				$(obj).find('#'+tag).show();
				$(obj).find('#'+tag).html(data);
			}); 
			return false;
        } else {
			$('#__ErrorMessagePanel').click(function(){$(this).remove()});
            return false;
        }
		
	});
	/*ajaxload*/
	$('.ajaxload').each(function(){
		var obj=this;
		//$(obj).html('<div class="loading"></div>');
		$.get($(obj).attr('url'),'date='+Math.random(),function(data){
			$(obj).html(data);
		}); 
	});
	
	//select 的默认值问题
	$('select').each(function(){
		key=$(this).attr('key');
		if (key!=''&&key!=null&&key!=undefined)
		{
			$(this).val(key);
			$(this).change();
		}
	});//加载所有的ajax select数据========================================================
	$('select[url]').each(function(){
		var url=$(this).attr('url');
		var obj=$(this);
		select_load(obj,url,'');
		
	});
	//给前面的输入框赋值
	$('select[to]').change(function(){
		$("input[name='"+$(this).attr('to')+"']").val($(this).val());
	});
	//多级关联
	$('select[for]').change(function(){
		var target=$(this).attr('for');
		pobj=$(this);
		$.each(target.split('|'), function(i, name){
			if(name!='')
			{
				var obj=$("select[name='"+name+"']");
				select_load(obj,obj.attr('url'),getparentval(pobj));
			}
		}); 
	});
	//发送短信
	$('.sendsms').click(function(){
		obj=$(this);
		able=obj.attr('able');
		if (able=='true')
		{
			//发送验证码
			phone=obj.parents('form').find('input[name="phone"]').val();
			if(phone=='')
			{
				winalert('请先输入手机号码');
				return false;
			}
			yzm=obj.parents('form').find('input[name="yzm"]').val();
			if(yzm=='')
			{
				winalert('请先输入验证码');
				return false;
			}
			$.post(obj.attr('href'),'phone='+phone+'&yzm='+yzm+'&date='+Math.random(),function(data){
				obj.html(data);
				obj.attr('able','false');
				obj.addClass('gray');
				window.setInterval(function(){
					obj.attr('able','true');
					obj.html('获取验证码');
					obj.removeClass('gray');
				}, 60000);
			});
		}
		return false;
	});
	//可编辑的单元格事件
	$("td.ajaxedit").bind('dblclick',function(){ajaxedit(this)}); 
});
function ajaxedit(obj)
{
	//创建文本框
	var val=$(obj).html();
	val = val.replace(/<br\/>/g, "\n");
	val = val.replace(/<br>/g, "\n");
	$(obj).unbind( "dblclick" );
	//把其它编辑状况的文本框取保存
	$("td.ajaxedit .tdtxt").each(function(){ajaxeditsave(this)});
	$(obj).html('<textarea class="tdtxt" style="width:'+$(obj).width()+'px;height:'+$(obj).height()+'px;" name="" rows="" cols="" onblur="ajaxeditsave(this)">'+val+'</textarea>') ;
}
//取消编辑状态并保存资料
function ajaxeditsave(obj)
{
	$(obj).parent().bind('dblclick',function(){ajaxedit(this)});
	var val=$(obj).val();
	val = val.replace(/\n/g,'<br/>');
	$.get($(obj).parent().parent('tr').attr('save'),'val='+encodeURIComponent(val)+'&col='+$(obj).parent('td').attr('Name')+'&date='+Math.random(),function(data){
		eval(data);
	}); 
	$(obj).parent().html(val);
}
//查找上级select的值，并组合在一起
function getparentval(obj)
{
	var pobj=$("select[for*='"+obj.attr('name')+"']");
	//alert(typeof(pobj.val())+obj.attr('name'));
	if (typeof(pobj.val())=='undefined')
	{
		return obj.val();
	}else{
		return getparentval(pobj)+'||'+obj.val();
	}
}
//select_load----------------------------------------------------------------------
function select_load(obj,url,search)
{
	if (typeof(obj)=='undefined')
	{
		return '';
	}
	$.post(url,'limit=500&'+obj.attr('search')+'='+search+'&date='+Math.random(),function(data){
		var field=obj.attr('field').split('|');
		//清空旧option
		obj.html("<option value=\"\">请选择</option>");
		if(data.rows!=false)
		{
		$.each(data.rows, function(i,item){
			var option="<option value=\""+item[field[0]]+"\">"+item[field[1]]+"</option>";  //动态添加数据  
			obj.append(option);
		});
		}
		//给select赋值
		var key=obj.attr('key');
		if (key!=''&&key!=null&&key!=undefined) 
		{
			obj.val(key);
			obj.change();
		}
	}); 
}
/*
*格式化从Exce粘贴的号码
*/
function FormatNumTxt(Obj)
{
	var NumTxt = $(Obj).val();
	var Len = NumTxt.Len;
	var arr = NumTxt.split(/\n/);
	var str = '';
	if(arr.length >1) {
		for(var i = 0;i<arr.length-1;i++) {
			var NumTxt1 = arr[i].replace(/(菲尔)/,'FREY');
			var field = arr[i].split(/\t+/);
			if(field.length == 2) {
				if(/[0-9]+/.test(field[0])) {
					var NumTxt2 = NumTxt1.replace(/\t+(\S+)/, '=$1');
				}else {
					var NumTxt2 = NumTxt1.replace(/\t+(\S+)/, ':$1');
				}
				str += NumTxt2+'\n';
			}else {
				var NumTxt2 = NumTxt1.replace(/\t+(\S+)/, ':$1');
				var NumTxt3 = NumTxt2.replace(/\t+(\S+)/, '=$1');
				str += NumTxt3+'\n';
			}
		}
	}else {
		str = arr;
	}
	$(Obj).val(str);
}
