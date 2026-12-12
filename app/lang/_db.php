<?php
// +----------------------------------------------------------------------
// | 动态界面词条语言包（所有 DB 启用语言共用一份薄壳）
// +----------------------------------------------------------------------
// 与 app/lang/zh-cn.php、app/lang/en-us.php 等价，区别是语言标识在运行期取"当前语言"：
//   TP 的 Lang::switchLangSet() 先 setLangSet($lang) 再 load 语言包，
//   因此此处 Lang::getLangSet() 就是本次请求的语言 —— 无需为每种语言各放一个文件。
// 注册方：extend/base/DbLang.php（AppInit 事件把「语言字典」启用语言并入
//   config('lang.allow_lang_list') 与 config('lang.extend_list')）。
// 词条数据源：cd_ui_lang（经 base\UiLang 读取并缓存）；请勿在此手写词条，
//   维护入口＝后台「界面语言」菜单 或 CLI `php gtsys lang patch/list`。
return \base\UiLang::pack(\think\facade\Lang::getLangSet());
