<?php
/**
 * 按蓝图同步删除库里多余的区块（补 merge 语义的缺口）
 *
 * 用法：
 *   php ops/remove-block.php <蓝图.json> --sync           # 推荐：删掉「蓝图管理页」里所有不在蓝图中的区块
 *   php ops/remove-block.php <蓝图.json> <block_key>      # 只删指定 block_key
 *   php ops/remove-block.php <蓝图.json>                  # 默认 --sync
 *
 * 为什么需要：BlueprintService 是 merge 语义，只增改不删。蓝图里删掉的区块，
 * 库里那条仍在、前台照样渲染，每次 apply 也不会清掉。历史上已经因此翻过车
 * （home-front 删了两次才真删掉）。
 *
 * 安全边界：只处理**蓝图里出现过的那些页面**（按 slug 匹配）下的区块，
 * 不会碰其他站点或蓝图未管理的页面。
 */
declare(strict_types=1);

$root = is_file(__DIR__ . '/vendor/autoload.php') ? __DIR__ : dirname(__DIR__);
require $root . '/vendor/autoload.php';

$bpFile = $argv[1] ?? ($root . '/ops/marketing-blueprint.json');
if (!is_file($bpFile)) {
    fwrite(STDERR, "蓝图不存在：{$bpFile}\n");
    exit(2);
}

$bag = json_decode((string) file_get_contents($bpFile), true);
if (!is_array($bag)) {
    fwrite(STDERR, "蓝图解析失败\n");
    exit(2);
}

$mode  = $argv[2] ?? '--sync';
$pages = $bag['blueprint']['pages'] ?? [];

// 蓝图里管理的页面 slug 与全部 block_key
$bpSlugs = [];
$bpKeys  = [];
$bpPairs = [];   // slug => [key => true]，用于按页面判断
foreach ($pages as $p) {
    $slug = (string) ($p['slug'] ?? '');
    if ($slug === '') {
        continue;
    }
    $bpSlugs[$slug] = true;
    $bpPairs[$slug] = [];
    foreach ($p['blocks'] ?? [] as $b) {
        $k = (string) ($b['block_key'] ?? '');
        if ($k !== '') {
            $bpKeys[$k] = true;
            $bpPairs[$slug][$k] = true;
        }
    }
}

$app = new \think\App();
$app->initialize();

use think\facade\Db;

$deleted = 0;
$removed = [];

if ($mode === '--sync') {
    // 逐页比对
    $pageRows = Db::name('site_page')->whereIn('slug', array_keys($bpSlugs))->select();
    foreach ($pageRows as $page) {
        $slug = (string) $page['slug'];
        $expected = $bpPairs[$slug] ?? [];
        $rows = Db::name('site_block')->where('page_id', (int) $page['id'])->select();
        foreach ($rows as $r) {
            $key = (string) $r['block_key'];
            // 该页面里、蓝图没有的区块 → 删
            if (!isset($expected[$key])) {
                Db::name('site_block_placement')->where('block_id', (int) $r['id'])->delete();
                Db::name('site_block')->where('id', (int) $r['id'])->delete();
                $removed[] = "{$slug}/{$key}";
                $deleted++;
            }
        }
    }
} else {
    // 单个 block_key
    $target = (string) $mode;
    $ids = Db::name('site_block')->where('block_key', $target)->column('id');
    if ($ids !== []) {
        Db::name('site_block_placement')->whereIn('block_id', $ids)->delete();
        $deleted = Db::name('site_block')->whereIn('id', $ids)->delete();
        $removed[] = $target;
    }
}

if ($deleted > 0) {
    echo "已删除 {$deleted} 个多余区块：" . implode('、', $removed) . "\n";
} else {
    echo "库里没有多余区块（与蓝图一致）\n";
}

// 输出主站首页当前的区块序列，便于人工复核
$home = Db::name('site_page')->where('slug', 'home')->find();
if ($home) {
    echo "\n首页区块顺序：\n";
    foreach (Db::name('site_block')->where('page_id', (int) $home['id'])->order('sortid asc')->select() as $b) {
        printf("  %-3s %-20s %s\n", $b['sortid'], $b['block_key'], $b['block_type']);
    }
}
