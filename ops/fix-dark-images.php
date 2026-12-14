<?php
/**
 * 暗色版图片统一：首屏与「AI 建出来的站长这样」都换成演示站的暗色首屏截图
 *   —— 原来的 main-dark-hero.jpg 里印着旧文案「一个人，一个网站」，出镜会误导。
 */
declare(strict_types=1);

$bpFile = 'D:/www/yigsite/ops/marketing-blueprint.json';
$bag = json_decode((string) file_get_contents($bpFile), true);
if (!is_array($bag)) {
    exit("蓝图解析失败\n");
}

$old = '/static/site/shots/main-dark-hero.jpg';
$oldFront = '/static/site/shots/frontend-hero.png';
$new = '/static/site/shots/demo-dark-hero.jpg';
$n = 0;

foreach ($bag['blueprint']['pages'] as &$page) {
    if (($page['slug'] ?? '') !== 'home') {
        continue;
    }
    foreach ($page['blocks'] as &$b) {
        $key = $b['block_key'] ?? '';
        if (in_array($key, ['home-split-hero', 'home-front'], true) && isset($b['config']['html'])) {
            $html = (string) $b['config']['html'];
            $html = str_replace([$old, $oldFront], $new, $html);
            $b['config']['html'] = $html;
            $n++;
        }
        if ($key === 'home-front' && isset($b['config']['image'])) {
            $b['config']['image'] = $new;
            $n++;
        }
    }
    unset($b);
}
unset($page);

file_put_contents($bpFile, json_encode($bag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
echo "图片引用已统一为 demo-dark-hero.jpg（{$n} 处）\n";
