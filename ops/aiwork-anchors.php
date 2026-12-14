<?php
/**
 * 给 /p/aiwork 的两个 raw-html 区块加锚点 id，配合 hero 的 #install / #scenes 按钮
 */
declare(strict_types=1);

$bpFile = 'D:/www/yigsite/ops/marketing-blueprint.json';
$bag = json_decode((string) file_get_contents($bpFile), true);
if (!is_array($bag)) {
    exit("蓝图解析失败\n");
}

$map = [
    'aiwork-install' => 'install',
    'aiwork-scenes'  => 'scenes',
];
$done = [];

foreach ($bag['blueprint']['pages'] as &$page) {
    if (($page['slug'] ?? '') !== 'aiwork') {
        continue;
    }
    foreach ($page['blocks'] as &$b) {
        $key = $b['block_key'] ?? '';
        if (!isset($map[$key]) || !isset($b['config']['html'])) {
            continue;
        }
        $anchor = $map[$key];
        $html = (string) $b['config']['html'];
        if (str_contains($html, 'id="' . $anchor . '"')) {
            continue;
        }
        // 把第一个 yg-wrap 容器换成带 id 的
        $html = preg_replace('/<div class="yg-wrap">/', '<div class="yg-wrap" id="' . $anchor . '">', $html, 1);
        $b['config']['html'] = $html;
        $done[] = $key . '#' . $anchor;
    }
    unset($b);
}
unset($page);

file_put_contents($bpFile, json_encode($bag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
echo $done ? '已加锚点：' . implode('，', $done) . "\n" : "无需修改\n";
