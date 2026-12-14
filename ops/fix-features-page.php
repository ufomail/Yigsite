<?php
/**
 * 功能页修复：
 *   1) 删掉库里遗留的旧文字墙区块（features-body）——merge 模式不会删除蓝图里已移除的区块
 *   2) feature-grid 去掉 icon 字段（契约里是图标枚举，写英文 key 会原样显示）
 */
declare(strict_types=1);

// 1) 蓝图：去掉 icon
$bpFile = 'D:/www/yigsite/ops/marketing-blueprint.json';
$bag = json_decode((string) file_get_contents($bpFile), true);
$n = 0;
foreach ($bag['blueprint']['pages'] as &$page) {
    if (($page['slug'] ?? '') !== 'features') {
        continue;
    }
    foreach ($page['blocks'] as &$b) {
        if (($b['block_key'] ?? '') === 'features-grid') {
            foreach ($b['config']['items'] as &$it) {
                if (isset($it['icon'])) {
                    unset($it['icon']);
                    $n++;
                }
            }
            unset($it);
        }
    }
    unset($b);
}
unset($page);
file_put_contents($bpFile, json_encode($bag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
echo "蓝图去掉 icon：{$n} 个\n";

// 2) 库：删除遗留的 features-body
$pdo = new PDO('sqlite:D:/www/.yigsite-polish/database/yigsite.db');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$ids = $pdo->query("SELECT id FROM cd_site_block WHERE block_key = 'features-body'")->fetchAll(PDO::FETCH_COLUMN);
if ($ids) {
    $in = implode(',', array_map('intval', $ids));
    $pdo->exec("DELETE FROM cd_site_block_placement WHERE block_id IN ({$in})");
    $pdo->exec("DELETE FROM cd_site_block WHERE id IN ({$in})");
    echo '删除旧区块 features-body：' . count($ids) . " 个\n";
} else {
    echo "没有遗留的 features-body\n";
}
