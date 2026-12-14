<?php
/**
 * 只把 ops/site.css 同步进主站活库的站点 CSS 行（不重建任何内容）。
 *
 * 为什么需要：主站内容已「脱离蓝图」——部署不再 apply 蓝图（apply 会删站重建，
 * 覆盖掉后台/Agent 改过的页面与区块）。但站点样式仍以 ops/site.css 为唯一源，
 * 所以发布时单独同步这一行即可。
 *
 * 用法：php ops/sync-site-css.php
 *   - 只动 cd_site_css 里 site 的「全站」行（page_slug 为空）；没有则插入
 *   - 不动页面、区块、内容、菜单
 */
declare(strict_types=1);

$root = is_file(__DIR__ . '/vendor/autoload.php') ? __DIR__ : dirname(__DIR__);
require $root . '/vendor/autoload.php';

$opsDir = is_dir($root . '/ops') ? $root . '/ops' : __DIR__;
$cssFile = $opsDir . '/site.css';
if (!is_file($cssFile)) {
    fwrite(STDERR, "缺少 ops/site.css\n");
    exit(2);
}
$css = (string) file_get_contents($cssFile);
if (trim($css) === '') {
    fwrite(STDERR, "ops/site.css 为空，跳过\n");
    exit(2);
}

$app = new \think\App();
$app->initialize();

use think\facade\Db;

// 定位主站：只认 code=yigsite-home。
// 不要做"找不到就退回唯一站点"——演示站的 code 也是 yigsite，
// 那样会把主站 CSS 写进演示库（本地试跑时踩过）。
$site = Db::name('site')->where('code', 'yigsite-home')->whereNull('delete_time')->find();
if (!$site) {
    fwrite(STDERR, "没找到 code=yigsite-home 的站点（这不是主站实例？），跳过 CSS 同步\n");
    exit(2);
}
$siteId = (int) $site['id'];

$row = Db::name('site_css')
    ->where('site_id', $siteId)
    ->where(function ($q) {
        $q->whereNull('page_slug')->whereOr('page_slug', '');
    })
    ->whereNull('delete_time')
    ->order('sortid asc, id asc')
    ->find();

if ($row) {
    Db::name('site_css')->where('id', (int) $row['id'])->update([
        'content'    => $css,
        'status'     => 1,
        'update_time' => date('Y-m-d H:i:s'),
    ]);
    printf("已更新主站 CSS 行 #%d（%d 字节，站点 #%d %s）\n", $row['id'], strlen($css), $siteId, $site['code']);
} else {
    $id = Db::name('site_css')->insertGetId([
        'site_id'   => $siteId,
        'title'     => '主站设计层',
        'page_slug' => '',
        'content'   => $css,
        'status'    => 1,
        'sortid'    => 0,
        'create_time' => date('Y-m-d H:i:s'),
        'update_time' => date('Y-m-d H:i:s'),
    ]);
    printf("已插入主站 CSS 行 #%s（%d 字节，站点 #%d %s）\n", $id, strlen($css), $siteId, $site['code']);
}
