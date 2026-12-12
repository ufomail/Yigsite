<?php
// 全局中间件定义文件
return [
    // 全局请求缓存
    // \think\middleware\CheckRequestCache::class,
    // 多语言加载（2026-09-14 多语言批次 4b 启用）：
    // 按 config('lang') 的 detect_var(?lang=) → cookie(think_lang) 顺序决定当前语言，
    // 并在请求早期加载对应语言包（app/lang/{lang}.php → base\UiLang::pack()）。
    // 注意：config 已显式设 auto_detect_browser=false —— 不做浏览器语言推断，
    // 避免"浏览器非中文 → 整站切英文"的意外（语言只由显式切换决定）。
    \think\middleware\LoadLangPack::class,
    // Session初始化
    \think\middleware\SessionInit::class,
    // CSRF 守卫（2026-10-24，P1）：仅当 `my.csrf_enable` 开启时生效（默认关，先做真机回归）；
    // 校验后台写方法（POST/PUT/PATCH/DELETE）的 X-CSRF-Token / _token，详见 middleware\CsrfGuard
    \app\middleware\CsrfGuard::class
];
