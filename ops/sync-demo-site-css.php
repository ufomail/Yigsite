<?php
/**
 * 把 ops/demo-site.css 同步进演示站数据（主题 + 站点 CSS 行），不重建任何内容。
 *
 * 为什么需要：演示站数据整包放在 database/yigsite.db，二进制库没法做代码审查；
 * 所以设计层以 ops/demo-site.css 为唯一文本源，发布前跑一次本脚本写回库里。
 * 与主站的 ops/sync-site-css.php 分开：主站只认 code=yigsite-home，
 * 这里只认 code=yigsite，两边都不会串库。
 *
 * 用法：php ops/sync-demo-site-css.php
 *   - 把演示站 theme_code 设为 paper
 *   - 只动 cd_site_css 里该站的「全站」行（page_slug 为空）；没有则插入
 *   - 不动页面、区块、内容、菜单、账号
 */
declare(strict_types=1);

$root = is_file(__DIR__ . '/vendor/autoload.php') ? __DIR__ : dirname(__DIR__);
require $root . '/vendor/autoload.php';

$opsDir = is_dir($root . '/ops') ? $root . '/ops' : __DIR__;
$cssFile = $opsDir . '/demo-site.css';
if (!is_file($cssFile)) {
    fwrite(STDERR, "缺少 ops/demo-site.css\n");
    exit(2);
}
$css = (string) file_get_contents($cssFile);
if (trim($css) === '') {
    fwrite(STDERR, "ops/demo-site.css 为空，跳过\n");
    exit(2);
}

$app = new \think\App();
$app->initialize();

use think\facade\Db;

// 定位演示站：只认 code=yigsite。找不到就退出，绝不退回「唯一站点」。
$site = Db::name('site')->where('code', 'yigsite')->whereNull('delete_time')->find();
if (!$site) {
    fwrite(STDERR, "没找到 code=yigsite 的站点（这不是演示站实例？），跳过\n");
    exit(2);
}
$siteId = (int) $site['id'];
$now = time();

if ((string) $site['theme_code'] !== 'paper') {
    Db::name('site')->where('id', $siteId)->update([
        'theme_code'  => 'paper',
        'update_time' => $now,
    ]);
    printf("演示站主题：%s → paper\n", $site['theme_code']);
} else {
    echo "演示站主题已是 paper\n";
}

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
        'title'       => '晨光咖啡 · 编辑式版式',
        'content'     => $css,
        'status'      => 1,
        'update_time' => $now,
    ]);
    printf("已更新演示站 CSS 行 #%d（%d 字节，站点 #%d %s）\n", $row['id'], strlen($css), $siteId, $site['code']);
} else {
    $id = Db::name('site_css')->insertGetId([
        'site_id'     => $siteId,
        'title'       => '晨光咖啡 · 编辑式版式',
        'page_slug'   => '',
        'content'     => $css,
        'status'      => 1,
        'sortid'      => 0,
        'create_time' => $now,
        'update_time' => $now,
    ]);
    printf("已插入演示站 CSS 行 #%s（%d 字节，站点 #%d %s）\n", $id, strlen($css), $siteId, $site['code']);
}
