<?php
// +----------------------------------------------------------------------
// | 应用公共文件
// +----------------------------------------------------------------------
// | Copyright (c) 2006-2016 http://thinkphp.cn All rights reserved.
// +----------------------------------------------------------------------
// | Licensed ( http://www.apache.org/licenses/LICENSE-2.0 )
// +----------------------------------------------------------------------
// | Author: 
// +----------------------------------------------------------------------


use think\helper\Str;

error_reporting(0);


/**
 * 多级控制器（如 Sys/Goods）工具函数组 —— 应用层便捷入口
 *
 * 解析口径与生成器 app\sys\builder\business\ControllerName **同源**：层级分隔符 `/`（或 `\`）
 * 拆段，目录层保留原样大小写（目录名/URL 层名直接取自存库值，额外变形会让 TP 在 Linux
 * 大小写敏感下按 URL 层名找不到目录）。单级控制器下各函数退化为历史行为；
 * 三级及以上同样可用（历史实现 explode('/')[1] 会丢段）。
 *
 * 说明：代码生成链不使用这些函数（生成器在 app/sys，交付应用不得反向依赖工具台），
 * 此处供应用运行时、模板与手写代码使用。
 */

/** 拆段：'Sys/Goods' → ['Sys','Goods']；空或含空段时返回 [] */
function controllerNameSegments($controller_name)
{
	$controller_name = trim(str_replace('\\', '/', (string) $controller_name));
	if ($controller_name === '') {
		return [];
	}
	$parts = [];
	foreach (explode('/', $controller_name) as $seg) {
		$seg = trim($seg);
		if ($seg === '') {
			return [];
		}
		$parts[] = $seg;
	}
	return $parts;
}

//多级控制器 获取控制器名称（末段类名，Studly：与 TP parseClass 与生成器类名同源）
function getControllerName($controller_name){
	$parts = controllerNameSegments($controller_name);
	if(!$parts){
		return $controller_name;
	}
	return str_replace(' ','',ucwords(str_replace(['_','-'],' ',(string) end($parts))));
}

//多级控制器 获取use名称（命名空间形态：目录层原样 + 末段类名）
function getUseName($controller_name){
	$parts = controllerNameSegments($controller_name);
	if(!$parts){
		return $controller_name;
	}
	$class = getControllerName($controller_name);
	array_pop($parts);
	return $parts ? implode('\\',$parts).'\\'.$class : $class;
}

//多级控制器 获取db命名空间（目录层，单级为空串）
function getDbName($controller_name){
	$parts = controllerNameSegments($controller_name);
	if(count($parts) < 2){
		return '';
	}
	array_pop($parts);
	return '\\'.implode('\\',$parts);
}


//多级控制器获取视图名称（目录层原样 + 末段蛇形）
function getViewName($controller_name){
	$parts = controllerNameSegments($controller_name);
	if(!$parts){
		return Str::snake((string) $controller_name);
	}
	$last = Str::snake((string) array_pop($parts));
	return $parts ? implode('/',$parts).'/'.$last : $last;
}

//多级控制器获取url名称（层级用点号连接）
function getUrlName($controller_name){
	$parts = controllerNameSegments($controller_name);
	return $parts ? implode('.',$parts) : $controller_name;
}

function getClassUrl($class){
	if(empty($class['jumpurl'])){
		$url_type = config('url_type') ? config('url_type') : 1;
		if($url_type == 1){
			$url =  url('index/About/index',['class_id'=>$class['class_id']]);
		}else{
			if($class['filepath'] == '/'){
				$url = '/'.$class['filename'];
			}else{
				$url =  $class['filepath'].'/'.$class['filename'];
			}	
		}		
	}else{
		$url =$class['jumpurl'];
	}
	return $url;
}

function getListUrl($newslist){
	if(!empty($newslist['jumpurl'])){
		$url =  $newslist['jumpurl'];
	}else{
		$url_type = config('base.url_type') ? config('base.url_type') : 1;
		if($url_type == 1){
			$url =  url('index/View/index',['content_id'=>$newslist['content_id']]);
		}else{
			$info = db('content')->alias('a')->join('catagory b','a.class_id=b.class_id')->where(['a.content_id'=>$newslist['content_id']])->field('a.content_id,b.filepath')->find();
			$url = $info['filepath'].'/'.$info['content_id'].'.html';
		}
		
	}
	return $url;
}

//返回图片缩略后 或水印后不覆盖情况下的图片路径
function getSpic($newslist){
	if($newslist){
		$targetimages = pathinfo($newslist['pic']);
		$newpath = $targetimages['dirname'].'/'.'s_'.$targetimages['basename'];
		return $newpath;
	}
}

function U($classid){
	$url_type = config('base.url_type') ? config('base.url_type') : 1;
	if($url_type == 1){
		$url = url('index/About/index',['class_id'=>$classid]);
	}else{
		$info = db('catagory')->where('class_id',$classid)->find();
		if(!$info) return '';
		$filepath = $info['filepath'] == '/' ? '' : '/'.trim($info['filepath'],'/');
		$filename = $info['filename'] == 'index.html' ? '' : $info['filename'];
		$url = $filepath.'/'.$filename;
	}
	return $url;
}

// 注意：$length 必须有默认值——PHP 8 下"可选参数在必选参数之前"会触发 Deprecated，
// 而框架把该警告转为 ErrorException，会导致整个应用在加载 common.php 时中断（2026-09-11 实测踩坑）
function killword($str, $start=0, $length=0, $charset="utf-8", $suffix=true) {
	if(function_exists("mb_substr"))
		$slice = mb_substr($str, $start, $length, $charset);
	elseif(function_exists('iconv_substr')) {
		$slice = iconv_substr($str,$start,$length,$charset);
	}else{
		$re['utf-8']   = "/[\x01-\x7f]|[\xc2-\xdf][\x80-\xbf]|[\xe0-\xef][\x80-\xbf]{2}|[\xf0-\xff][\x80-\xbf]{3}/";
		$re['gb2312'] = "/[\x01-\x7f]|[\xb0-\xf7][\xa0-\xfe]/";
		$re['gbk']    = "/[\x01-\x7f]|[\x81-\xfe][\x40-\xfe]/";
		$re['big5']   = "/[\x01-\x7f]|[\x81-\xfe]([\x40-\x7e]|\xa1-\xfe])/";
		preg_match_all($re[$charset], $str, $match);
		$slice = join("",array_slice($match[0], $start, $length));
	}
	return $suffix ? $slice.'...' : $slice;
}
	
function killhtml($str, $length=0){
	if(is_array($str)){
		$data = [];
		foreach($str as $k => $v) $data[$k] = killhtml($v, $length);
		return $data;
	}

	if(!empty($length)){
		$estr = htmlspecialchars( preg_replace('/(&[a-zA-Z]{2,5};)|(\s)/','',strip_tags(str_replace('[CHPAGE]','',$str))) );
		if($length<0) return $estr;
		return killword($estr,0,$length);
	}
	return htmlspecialchars( trim(strip_tags($str)) );
}

