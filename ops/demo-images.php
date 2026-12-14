<?php
/**
 * 给演示站（code=yigsite）补图：内容封面 + 首页图文/图集区块。
 * 用法：php ops/demo-images.php
 */
declare(strict_types=1);

$root = is_file(__DIR__ . '/vendor/autoload.php') ? __DIR__ : dirname(__DIR__);
require $root . '/vendor/autoload.php';

$app = new \think\App();
$app->initialize();

use think\facade\Db;

$site = Db::name('site')->where('code', 'yigsite')->find();
if (!$site) {
    fwrite(STDERR, "找不到演示站（code=yigsite）\n");
    exit(2);
}
$siteId = (int) $site['id'];

// 1) 内容封面
$covers = [
    '晨光拼配 No.1'            => '/static/site/demo/bag.jpg',
    '耶加雪菲（演示）'          => '/static/site/demo/beans.jpg',
    '低因晨光（演示）'          => '/static/site/demo/cup.jpg',
    '烘焙计划：每周三出炉（演示）' => '/static/site/demo/roastery.jpg',
    '如何保存咖啡豆（演示）'     => '/static/site/demo/beans.jpg',
];
foreach ($covers as $title => $cover) {
    $n = Db::name('site_content')->where('site_id', $siteId)->where('title', $title)->update(['cover' => $cover]);
    printf("  封面 %-28s -> %s（%d 行）\n", $title, $cover, $n);
}

// 2) 首页补两个区块：图文（烘焙场景）+ 图集
$home = Db::name('site_page')->where('site_id', $siteId)->where('slug', 'home')->find();
if (!$home) {
    fwrite(STDERR, "找不到首页\n");
    exit(2);
}
$pageId = (int) $home['id'];

// 幂等：先删同名 block_key
foreach (['demo-roastery', 'demo-gallery'] as $key) {
    $old = Db::name('site_block')->where('site_id', $siteId)->where('block_key', $key)->column('id');
    if ($old !== []) {
        Db::name('site_block_placement')->whereIn('block_id', $old)->delete();
        Db::name('site_block')->whereIn('id', $old)->delete();
    }
}

// 现有区块最大 sortid，插在中间（首屏之后）
$maxSort = (int) Db::name('site_block')->where('page_id', $pageId)->max('sortid');
$insert = function (array $row) {
    $row['node_type']   = 'block';
    $row['parent_id']   = 0;
    $row['layout_type'] = '';
    $row['delete_time'] = null;
    $row['owner_id']    = null;
    $id = Db::name('site_block')->insertGetId($row);
    // 放置行必须带 region/sortid/status：渲染器按 placement.status=1 过滤、按 placement.sortid 排序，
    // 只写 block_id + page_id 会让区块「在库里但页面上不出现」（2026-12-14 踩到）。
    Db::name('site_block_placement')->insert([
        'block_id'  => $id,
        'page_id'   => $row['page_id'],
        'parent_id' => 0,
        'region'    => $row['region'],
        'sortid'    => $row['sortid'],
        'status'    => 1,
    ]);
    return $id;
};

$id1 = $insert([
    'site_id'    => $siteId,
    'page_id'    => $pageId,
    'region'     => 'main',
    'block_type' => 'image-text',
    'block_key'  => 'demo-roastery',
    'title'      => '烘焙场景',
    'config'     => json_encode([
        'title'  => '每周三，烘一锅',
        'html'   => '<p>小批量烘焙的好处是：每一锅都能记住它是什么味道。我们固定周三下午开炉，同一批豆子烘两次，比对曲线再决定出货。</p><p>这条流水线只有三个动作：称豆、下锅、摊凉。慢一点，但每次都能复现。</p>',
        'image'  => '/static/site/demo/roastery.jpg',
        'side'   => 'right',
        'ratio'  => 'balanced',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    'sortid'     => $maxSort + 5,
    'status'     => 1,
]);
printf("  新增图文区块 id=%s\n", $id1);

$id2 = $insert([
    'site_id'    => $siteId,
    'page_id'    => $pageId,
    'region'     => 'main',
    'block_type' => 'gallery',
    'block_key'  => 'demo-gallery',
    'title'      => '实拍图集',
    'config'     => json_encode([
        'title'   => '从豆子到杯子',
        'columns' => 4,
        'items'   => [
            ['image' => '/static/site/demo/bag.jpg',      'title' => '一袋刚封口'],
            ['image' => '/static/site/demo/beans.jpg',    'title' => '烘好的豆子'],
            ['image' => '/static/site/demo/cup.jpg',      'title' => '手冲一杯'],
            ['image' => '/static/site/demo/roastery.jpg', 'title' => '烘豆台一角'],
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    'sortid'     => $maxSort + 6,
    'status'     => 1,
]);
printf("  新增图集区块 id=%s\n", $id2);

echo "\n=== 结果 ===\n";
echo '封面已设: ' . Db::name('site_content')->where('site_id', $siteId)->where('cover', '<>', '')->count() . " 条\n";
echo '首页区块数: ' . Db::name('site_block')->where('page_id', $pageId)->count() . "\n";
