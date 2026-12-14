<?php
/**
 * 暗色版收尾两处：
 *   1) 首屏左图换成暗色截图（浅色截图在暗底上是刺眼的白块）
 *   2) 能力清单里「AI 可操作」重复了两条，去重
 */
declare(strict_types=1);

$bpFile = 'D:/www/yigsite/ops/marketing-blueprint.json';
$bag = json_decode((string) file_get_contents($bpFile), true);
if (!is_array($bag)) {
    exit("蓝图解析失败\n");
}

$imgOld = '/static/site/shots/frontend-hero.png';
$imgNew = '/static/site/shots/main-dark-hero.jpg';
$dup = '<li><strong>AI 可操作</strong>：REST + JWT，区块参数有契约，整站结构可用蓝图一次写入</li>';

$fixImg = 0;
$fixDup = 0;

foreach ($bag['blueprint']['pages'] as &$page) {
    foreach ($page['blocks'] as &$b) {
        $key = $b['block_key'] ?? '';

        // 1) 首屏图
        if ($key === 'home-split-hero' && isset($b['config']['html'])) {
            $html = (string) $b['config']['html'];
            if (str_contains($html, $imgOld)) {
                $b['config']['html'] = str_replace($imgOld, $imgNew, $html);
                $fixImg++;
            }
        }

        // 2) 能力清单去重
        if ($key === 'home-capability' && isset($b['config']['html'])) {
            $html = (string) $b['config']['html'];
            $html = str_replace($dup . $dup, $dup, $html);
            $b['config']['html'] = $html;
            $fixDup = substr_count($html, 'AI 可操作');
        }
    }
    unset($b);
}
unset($page);

file_put_contents($bpFile, json_encode($bag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
echo "首屏图替换：{$fixImg} 处；能力清单里「AI 可操作」剩 {$fixDup} 条\n";
