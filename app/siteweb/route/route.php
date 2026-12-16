<?php
/**
 * 前台路由
 * ============================================================================
 * 说明：多应用模式下本文件只处理 ApplicationName 应用内的路径；
 * 生产环境由域名绑定（domain_bind）把官网域名落到本应用。
 *
 * slug 允许字母、数字、连字符与下划线（默认规则不匹配连字符，
 * 会导致 case-1 这类 slug 直接 404）。
 *
 * @author guangtui
 */

use think\facade\Route;

$slugPattern = ['slug' => '[A-Za-z0-9\-_]+'];

// 首页
Route::get('/', 'Index/index');

// 内页：/p/about
Route::get('p/:slug', 'Page/show')->pattern($slugPattern);

// 内容详情：/c/some-case
Route::get('c/:slug', 'Page/detail')->pattern($slugPattern);

// 案例列表：/cases
Route::get('cases', 'Page/cases');

// 新闻频道：/news
Route::get('news', 'Page/news');

// 站内搜索：/search?q=关键词（2026-12-02）
Route::get('search', 'Page/search');

// 通用频道页（2026-12-01）：类型清单、路径与标题统一在 app/sys/config/sitecontent.php，
// 新增类型 = 配置里加一段 + 这里加一条 + Page 里加一个一行方法。
Route::get('products', 'Page/products');
Route::get('services', 'Page/services');
Route::get('events', 'Page/events');
Route::get('downloads', 'Page/downloads');
Route::get('jobs', 'Page/jobs');
Route::get('team', 'Page/team');
Route::get('notices', 'Page/notices');

// 分类页：/category/auto-parts
Route::get('category/:slug', 'Page/category')->pattern($slugPattern);

// RSS 与 sitemap（sitemap 用索引 + 分片，见 Feed 类注释）
Route::get('rss.xml', 'Feed/rss');
Route::get('sitemap.xml', 'Feed/sitemap');
Route::get('sitemap-static.xml', 'Feed/sitemapStatic');
Route::get('sitemap-content-:page.xml', 'Feed/sitemapContent')->pattern(['page' => '[0-9]+']);

// robots.txt / llms.txt（2026-12-02）：按站点动态生成，静态文件已移除
// （`public/robots.txt` 会拦截所有域名的 /robots.txt，多站点下无法各自写 sitemap）
Route::get('robots.txt', 'Feed/robots');
Route::get('llms.txt', 'Feed/llms');
Route::get('llms-full.txt', 'Feed/llmsFull');

// 表单提交（POST）
Route::post('contact/submit', 'Contact/submit');

// 主题预览墙（2026-12-01）：一页看全部主题包；/theme-preview/{code} 是单套迷你样例
// 注意：这是**选主题的运维页面**，不是站点内容；上线前可在 nginx/app 层限制访问来源。
Route::get('themes', 'ThemePreview/index');
Route::get('theme-preview/:code', 'ThemePreview/preview')->pattern(['code' => '[a-z0-9\-_]+']);

// 区块总览（2026-12-01）：一页看全 43 种区块的参数契约 + 示例 JSON + 真实渲染。
// 与 /themes 成对：/themes 换主题看同一套内容，/blocks 换区块看同一套主题。
// 同样只给开发/售前用，控制器里有 `isDebug() || SITE_BLOCK_GALLERY` 闸门。
Route::get('blocks', 'BlockGallery/index');

// 单套骨架的真实渲染（2026-12-01）：「区块总览 → 骨架」卡的「看真实渲染」入口。
// 用本站首页内容套目标骨架跑同一条渲染链，控制器里有与 /blocks 同口径的闸门。
Route::get('layout-preview/:key', 'BlockGallery/layout')->pattern(['key' => '[a-z0-9\-]+']);
