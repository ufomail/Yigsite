<?php
/**
 * api 路由表
 * ============================================================================
 * 设计原则：
 *   1. **资源化**：`/sites/{site}/pages` 表达"某站点的页面集合"，读起来就是数据关系；
 *   2. **动词克制**：可逆/幂等用 PUT（如布局整组保存、菜单整组替换），危险操作用 DELETE；
 *   3. **兼容 POST**：部分客户端/网关不支持 PUT/DELETE，因此每个写操作都留了
 *      `POST .../{id}` 或 `POST .../{id}/delete` 别名；
 *   4. **固定路径优先**：`sites/apply`、`contents/batch`、`blocks/validate` 等固定
 *      路径必须注册在 `:id` 之前，否则会被参数路由吃掉；
 *   5. **完整匹配**：全局 `route_complete_match=false`，不显式 completeMatch 时
 *      `sites` 会连 `sites/demo/context` 一起吃掉（实测：所有子路由都落到站点列表）。
 *      因此本文件所有规则统一走下面的 `$get/$post/$put/$delete` 包装。
 *
 * 约定：`{site}` 接受站点主键（数字）或站点 code；`{id}` 一律为数字主键。
 *
 * @author guangtui
 */

use think\facade\Route;

$sitePattern = ['site' => '[A-Za-z0-9_\-]+'];
$idPattern   = ['id' => '\d+'];
$filePattern = ['file' => '[A-Za-z0-9_\-]+\.css'];
// 快照 id 由服务层生成：YmdHis-6位hex（见 SiteReleaseService::safeId，前后端同一口径）
$releasePattern = ['release' => '[0-9]{14}-[0-9a-f]{6}'];

$get    = static fn (string $rule, string $route) => Route::get($rule, $route)->completeMatch();
$post   = static fn (string $rule, string $route) => Route::post($rule, $route)->completeMatch();
$put    = static fn (string $rule, string $route) => Route::put($rule, $route)->completeMatch();
$delete = static fn (string $rule, string $route) => Route::delete($rule, $route)->completeMatch();

// ── 首页/文档 ───────────────────────────────────────────────────────────
$get('/', 'System/catalog');
$get('meta', 'System/meta');

// ── 认证 ───────────────────────────────────────────────────────────────
$post('auth/login', 'AuthApi/login');
$get('auth/me', 'AuthApi/me');
$post('auth/can', 'AuthApi/can');
$post('auth/logout', 'AuthApi/logout');
$post('auth/refresh', 'AuthApi/refresh');

// ── 系统元数据 ───────────────────────────────────────────────────────────
$get('system/health', 'System/health');
$get('system/catalog', 'System/catalog');
$get('system/openapi', 'System/openapi');
$get('system/block-types', 'Block/types');
$get('system/themes', 'Css/themes');
$get('system/design-tokens', 'Css/tokens');
$get('system/theme-files', 'Css/themeFiles');
$get('system/theme-files/:file', 'Css/readThemeFile')->pattern($filePattern);
$put('system/theme-files/:file', 'Css/saveThemeFile')->pattern($filePattern);
$post('system/theme-files/:file', 'Css/saveThemeFile')->pattern($filePattern);

// ── 站点 ───────────────────────────────────────────────────────────────
$get('sites', 'Site/index');
$post('sites', 'Site/create');
$post('sites/apply', 'Site/apply');            // 必须早于 sites/:site
$get('sites/:site/context', 'Site/context')->pattern($sitePattern);
$get('sites/:site/health', 'Site/health')->pattern($sitePattern);
$get('sites/:site/publish', 'Site/lastPublish')->pattern($sitePattern);
$post('sites/:site/publish', 'Site/publish')->pattern($sitePattern);
// 发布快照与回滚（2026-12-10）：列表/摘要/差异只读，回滚与删除需管理档
$get('sites/:site/releases', 'Site/releases')->pattern($sitePattern);
$get('sites/:site/releases/:release/diff', 'Site/releaseDiff')->pattern($sitePattern + $releasePattern);
$get('sites/:site/releases/:release', 'Site/release')->pattern($sitePattern + $releasePattern);
$post('sites/:site/releases/:release/rollback', 'Site/rollback')->pattern($sitePattern + $releasePattern);
$delete('sites/:site/releases/:release', 'Site/deleteRelease')->pattern($sitePattern + $releasePattern);
$post('sites/:site/releases/:release/delete', 'Site/deleteRelease')->pattern($sitePattern + $releasePattern);
$post('sites/:site/cache/purge', 'Site/purge')->pattern($sitePattern);
$get('sites/:site/schedule', 'Site/schedule')->pattern($sitePattern);
$post('sites/:site/schedule/run', 'Site/runSchedule')->pattern($sitePattern);
$get('sites/:site/domains', 'Site/domains')->pattern($sitePattern);
$post('sites/:site/domains', 'Site/addDomain')->pattern($sitePattern);
$get('sites/:site', 'Site/read')->pattern($sitePattern);
$put('sites/:site', 'Site/update')->pattern($sitePattern);
$post('sites/:site', 'Site/update')->pattern($sitePattern);
$delete('sites/:site', 'Site/delete')->pattern($sitePattern);
$post('sites/:site/delete', 'Site/delete')->pattern($sitePattern);

// 域名（资源级）
$put('domains/:id', 'Site/updateDomain')->pattern($idPattern);
$post('domains/:id', 'Site/updateDomain')->pattern($idPattern);
$delete('domains/:id', 'Site/deleteDomain')->pattern($idPattern);
$post('domains/:id/delete', 'Site/deleteDomain')->pattern($idPattern);

// ── 页面与布局 ───────────────────────────────────────────────────────────
$get('sites/:site/pages', 'Page/index')->pattern($sitePattern);
$post('sites/:site/pages', 'Page/create')->pattern($sitePattern);
$get('pages/:id/layout', 'Page/layout')->pattern($idPattern);
$put('pages/:id/layout', 'Page/saveLayout')->pattern($idPattern);
$post('pages/:id/layout', 'Page/saveLayout')->pattern($idPattern);
$post('pages/:id/blocks', 'Page/addBlock')->pattern($idPattern);
$post('pages/:id/publish', 'Page/publish')->pattern($idPattern);
$post('pages/:id/unpublish', 'Page/unpublish')->pattern($idPattern);
$post('pages/:id/duplicate', 'Page/duplicate')->pattern($idPattern);
$get('pages/:id', 'Page/read')->pattern($idPattern);
$put('pages/:id', 'Page/update')->pattern($idPattern);
$post('pages/:id', 'Page/update')->pattern($idPattern);
$delete('pages/:id', 'Page/delete')->pattern($idPattern);
$post('pages/:id/delete', 'Page/delete')->pattern($idPattern);

// ── 区块与放置 ───────────────────────────────────────────────────────────
$get('sites/:site/blocks', 'Block/index')->pattern($sitePattern);
$post('sites/:site/blocks', 'Block/create')->pattern($sitePattern);
$post('blocks/validate', 'Block/validate');     // 必须早于 blocks/:id
$post('blocks/:id/placement', 'Block/placement')->pattern($idPattern);
$delete('blocks/:id/placement', 'Block/unplacement')->pattern($idPattern);
$post('blocks/:id/unplacement', 'Block/unplacement')->pattern($idPattern);
$get('blocks/:id', 'Block/read')->pattern($idPattern);
$put('blocks/:id', 'Block/update')->pattern($idPattern);
$post('blocks/:id', 'Block/update')->pattern($idPattern);
$delete('blocks/:id', 'Block/delete')->pattern($idPattern);
$post('blocks/:id/delete', 'Block/delete')->pattern($idPattern);

// ── 内容与分类 ───────────────────────────────────────────────────────────
$get('sites/:site/contents', 'Content/index')->pattern($sitePattern);
$post('sites/:site/contents', 'Content/create')->pattern($sitePattern);
$post('sites/:site/contents/batch', 'Content/batch')->pattern($sitePattern);
$post('sites/:site/contents/import', 'Content/import')->pattern($sitePattern);
$get('sites/:site/contents/export', 'Content/export')->pattern($sitePattern);
$get('sites/:site/categories', 'Content/categories')->pattern($sitePattern);
$post('sites/:site/categories', 'Content/createCategory')->pattern($sitePattern);
$post('contents/batch', 'Content/batch');       // 兼容无 site 前缀的客户端
$get('contents/:id', 'Content/read')->pattern($idPattern);
$put('contents/:id', 'Content/update')->pattern($idPattern);
$post('contents/:id', 'Content/update')->pattern($idPattern);
$delete('contents/:id', 'Content/delete')->pattern($idPattern);
$post('contents/:id/delete', 'Content/delete')->pattern($idPattern);
$post('contents/:id/publish', 'Content/publish')->pattern($idPattern);
$post('contents/:id/unpublish', 'Content/unpublish')->pattern($idPattern);
$put('categories/:id', 'Content/updateCategory')->pattern($idPattern);
$post('categories/:id', 'Content/updateCategory')->pattern($idPattern);
$delete('categories/:id', 'Content/deleteCategory')->pattern($idPattern);
$post('categories/:id/delete', 'Content/deleteCategory')->pattern($idPattern);

// ── 菜单 ───────────────────────────────────────────────────────────────
$get('sites/:site/menus', 'Menu/index')->pattern($sitePattern);
$put('sites/:site/menus', 'Menu/save')->pattern($sitePattern);
$post('sites/:site/menus', 'Menu/save')->pattern($sitePattern);
$post('sites/:site/menus/item', 'Menu/create')->pattern($sitePattern);
$put('menus/:id', 'Menu/update')->pattern($idPattern);
$post('menus/:id', 'Menu/update')->pattern($idPattern);
$delete('menus/:id', 'Menu/delete')->pattern($idPattern);
$post('menus/:id/delete', 'Menu/delete')->pattern($idPattern);

// ── CSS ────────────────────────────────────────────────────────────────
$get('sites/:site/css', 'Css/index')->pattern($sitePattern);
$post('sites/:site/css', 'Css/create')->pattern($sitePattern);
$get('sites/:site/css/compiled', 'Css/compiled')->pattern($sitePattern);
$post('css/validate', 'Css/validate');          // 必须早于 css/:id
$get('css/:id', 'Css/read')->pattern($idPattern);
$put('css/:id', 'Css/update')->pattern($idPattern);
$post('css/:id', 'Css/update')->pattern($idPattern);
$delete('css/:id', 'Css/delete')->pattern($idPattern);
$post('css/:id/delete', 'Css/delete')->pattern($idPattern);

// ── JS ────────────────────────────────────────────────────────────────
$get('sites/:site/js', 'Js/index')->pattern($sitePattern);
$post('sites/:site/js', 'Js/create')->pattern($sitePattern);
$get('sites/:site/js/compiled', 'Js/compiled')->pattern($sitePattern);
$post('js/validate', 'Js/validate');           // 必须早于 js/:id
$get('js/:id', 'Js/read')->pattern($idPattern);
$put('js/:id', 'Js/update')->pattern($idPattern);
$post('js/:id', 'Js/update')->pattern($idPattern);
$delete('js/:id', 'Js/delete')->pattern($idPattern);
$post('js/:id/delete', 'Js/delete')->pattern($idPattern);

// ── 回收站 ─────────────────────────────────────────────────────────────
$get('recycle/list', 'Recycle/index');
$post('recycle/restore', 'Recycle/restore');

// ── 上传 ───────────────────────────────────────────────────────────────
$post('upload/image', 'Upload/image');
$post('upload/file', 'Upload/file');
$get('upload/files', 'Upload/index');
