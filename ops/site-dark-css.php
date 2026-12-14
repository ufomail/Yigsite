<?php
/**
 * 给站点级 CSS 补深色变量（site CSS 在 tokens.css 之后加载，会用 --paper/--ink 覆盖 body 底色）。
 * 用法：php ops/site-dark-css.php            # 作用于演示站 yigsite
 */
declare(strict_types=1);

$root = is_file(__DIR__ . '/vendor/autoload.php') ? __DIR__ : dirname(__DIR__);
require $root . '/vendor/autoload.php';

$app = new \think\App();
$app->initialize();

use think\facade\Db;

$site = Db::name('site')->where('code', 'yigsite')->find();
if (!$site) {
    fwrite(STDERR, "找不到演示站\n");
    exit(2);
}

$dark = <<<'CSS'

/* 深色模式：站点级变量（本文件在主题 tokens.css 之后加载，必须在这里覆盖） */
@media (prefers-color-scheme: dark){
  :root{
    --paper:#12141a;
    --ink:#e8e9f2;
    --muted:#a2a7bb;
    --line:#2a2e3c;
  }
  body{ background:var(--paper) !important; color:var(--ink) !important; }
}
CSS;

$row = Db::name('site_css')->where('site_id', (int) $site['id'])->find();
if (!$row) {
    fwrite(STDERR, "该站点没有 CSS 记录\n");
    exit(2);
}
$content = (string) $row['content'];
if (str_contains($content, 'prefers-color-scheme: dark')) {
    echo "已经含深色块，跳过\n";
    exit(0);
}
Db::name('site_css')->where('id', (int) $row['id'])->update(['content' => $content . $dark]);
echo "已追加深色变量到 cd_site_css#{$row['id']}（原 " . strlen($content) . " 字节）\n";
