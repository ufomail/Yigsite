<?php
/**
 * 从主站移除首页区块「AI 建出来的站长这样」（block_key = home-front）
 *
 * 为什么两步：BlueprintService 是 merge 语义，**不会删除蓝图中已移除的区块**，
 * 只删蓝图的话库里那条还在、前台照样渲染。所以：
 *   ① 蓝图移除（保证可复现）
 *   ② 库中按 block_key 物理删除（含 placement）
 *
 * 在目标实例里执行：php remove-home-front.php /path/to/marketing-blueprint.json
 */
declare(strict_types=1);

$root = is_file(__DIR__ . '/vendor/autoload.php') ? __DIR__ : dirname(__DIR__);
require $root . '/vendor/autoload.php';

const TARGET_KEY = 'home-front';

// ---------- ① 蓝图 ----------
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
$removedBp = 0;
foreach ($bag['blueprint']['pages'] as &$page) {
    if (($page['slug'] ?? '') !== 'home') {
        continue;
    }
    $list = [];
    foreach ($page['blocks'] as $b) {
        if (($b['block_key'] ?? '') === TARGET_KEY) {
            $removedBp++;
            continue;
        }
        $list[] = $b;
    }
    $page['blocks'] = $list;
}
unset($page);
if ($removedBp > 0) {
    file_put_contents($bpFile, json_encode($bag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
}

// ---------- ② 库 ----------
$app = new \think\App();
$app->initialize();

use think\facade\Db;

$rows = Db::name('site_block')->where('block_key', TARGET_KEY)->column('id');
$deleted = 0;
if ($rows !== []) {
    Db::name('site_block_placement')->whereIn('block_id', $rows)->delete();
    $deleted = Db::name('site_block')->whereIn('id', $rows)->delete();
}

echo $removedBp > 0 ? "蓝图移除 1 个区块\n" : "蓝图里已无 " . TARGET_KEY . "\n";
echo $deleted > 0 ? "库中删除 {$deleted} 个区块（含放置行）\n" : "库中已无 " . TARGET_KEY . "\n";

// 复查首页区块顺序
$home = Db::name('site_page')->where('slug', 'home')->find();
if ($home) {
    echo "\n首页当前区块顺序：\n";
    foreach (Db::name('site_block')->where('page_id', (int) $home['id'])->order('sortid asc')->select() as $b) {
        printf("  %-3s %-20s %s\n", $b['sortid'], $b['block_key'], $b['block_type']);
    }
}
