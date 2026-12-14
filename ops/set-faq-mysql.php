<?php
/**
 * 首页 FAQ「能换 MySQL 吗？」：由「不建议」改为「能换，但不建议」
 */
declare(strict_types=1);

$bpFile = 'D:/www/yigsite/ops/marketing-blueprint.json';
$bag = json_decode((string) file_get_contents($bpFile), true);
if (!is_array($bag)) {
    exit("蓝图解析失败\n");
}

$oldQ = '能换 MySQL 吗？';
$newA = '能。连接配置在 config/database.php，换成 MySQL 驱动、按 MySQL 语法重建表结构就能跑。'
    . '但不建议：整个设计围绕「单文件、零运维」，换库等于主动放弃这个核心优势，'
    . '还要自己处理方言差异与数据迁移，也不在维护范围内。';

$hit = 0;
foreach ($bag['blueprint']['pages'] as &$page) {
    if (($page['slug'] ?? '') !== 'home') {
        continue;
    }
    foreach ($page['blocks'] as &$b) {
        if (($b['block_key'] ?? '') !== 'faq-home') {
            continue;
        }
        foreach ($b['config']['items'] as &$item) {
            if (($item['q'] ?? '') === $oldQ) {
                $item['a'] = $newA;
                $hit++;
            }
        }
        unset($item);
    }
    unset($b);
}
unset($page);

file_put_contents($bpFile, json_encode($bag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
echo $hit > 0 ? "FAQ 已更新：{$oldQ}\n" : "未找到该 FAQ 条目\n";
echo "新答案：{$newA}\n";
