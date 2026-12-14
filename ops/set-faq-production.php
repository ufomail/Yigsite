<?php
/**
 * 首页 FAQ「能放生产环境吗？」改为生产可用口径：
 *   Nginx + PHP-FPM 单机就够、图片可上 OSS、机器要求低、读多写少有整页缓存兜底；
 *   真正需要评估的是「同时大量写入」，那类场景才考虑换库或加队列。
 */
declare(strict_types=1);

$bpFile = 'D:/www/yigsite/ops/marketing-blueprint.json';
$bag = json_decode((string) file_get_contents($bpFile), true);
if (!is_array($bag)) {
    exit("蓝图解析失败\n");
}

$newA = '能。它本来就是个正经的生产站：Nginx + PHP-FPM 部署，页面有整页缓存（TTL 60 秒），'
    . '图片可以放到 OSS 走对象存储，机器 1～2 核就够——没有数据库服务、没有 Redis，'
    . '吃内存和 CPU 的环节很少。'
    . '站点流量以「读」为主，SQLite 扛得住；真正需要评估的是「同时大量写入」——'
    . '比如一秒几十条表单提交或批量导入，那种量级才要考虑换库或加写队列。';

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
            if (($item['q'] ?? '') === '能放生产环境吗？') {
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
echo $hit > 0 ? "FAQ 已更新\n\n{$newA}\n" : "未找到该 FAQ\n";
