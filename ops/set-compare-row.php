<?php
/**
 * 首页对比表「插件 / 模板生态」行：艺个站一列改为「用 aiwork 可随便换主题和样式」
 */
declare(strict_types=1);

$bpFile = 'D:/www/yigsite/ops/marketing-blueprint.json';
$bag = json_decode((string) file_get_contents($bpFile), true);
if (!is_array($bag)) {
    exit("蓝图解析失败\n");
}

$old = '暂无（区块可自由拼）';
$new = '用 aiwork 可随便换主题和样式';
$hit = 0;

foreach ($bag['blueprint']['pages'] as &$page) {
    if (($page['slug'] ?? '') !== 'home') {
        continue;
    }
    foreach ($page['blocks'] as &$b) {
        if (($b['block_key'] ?? '') !== 'compare-home') {
            continue;
        }
        foreach ($b['config']['rows'] as &$row) {
            if (!is_array($row)) {
                continue;
            }
            foreach ($row as $i => $cell) {
                if (is_string($cell) && $cell === $old) {
                    $row[$i] = $new;
                    $hit++;
                }
            }
        }
        unset($row);
    }
    unset($b);
}
unset($page);

file_put_contents($bpFile, json_encode($bag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
echo "已替换 {$hit} 处：{$old} → {$new}\n";
