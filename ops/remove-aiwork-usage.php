<?php
/**
 * 移除 /p/aiwork 的「实际长这样」区块（aiwork-usage）
 * 内容已在「一句话安装」与「看完整教程」两处覆盖，这段命令清单是重复的。
 */
declare(strict_types=1);

$bpFile = 'D:/www/yigsite/ops/marketing-blueprint.json';
$bag = json_decode((string) file_get_contents($bpFile), true);
if (!is_array($bag)) {
    exit("蓝图解析失败\n");
}

$target = 'aiwork-usage';
$hit = 0;
foreach ($bag['blueprint']['pages'] as &$page) {
    if (($page['slug'] ?? '') !== 'aiwork') {
        continue;
    }
    $list = [];
    foreach ($page['blocks'] as $b) {
        if (($b['block_key'] ?? '') === $target) {
            $hit++;
            continue;
        }
        $list[] = $b;
    }
    $page['blocks'] = $list;
}
unset($page);

file_put_contents($bpFile, json_encode($bag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
echo $hit > 0 ? "蓝图已移除 {$target}\n" : "蓝图里已无 {$target}\n";
