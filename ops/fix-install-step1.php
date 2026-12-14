<?php
/**
 * 修 /p/install 第 1 步的排版断裂
 *
 * 问题：install-step1（富文本：标题 + 一句引导语）和 install-box（raw-html 组件）是两个独立区块，
 * raw-html 自带 76px 上下内边距 → 「第 1 步」说完一句引导语后空出一大块，组件看起来像另一个板块。
 *
 * 修法：把组件 HTML 并入 install-step1 的正文，删掉独立的 install-box 区块。
 */
declare(strict_types=1);

$bpFile = 'D:/www/yigsite/ops/marketing-blueprint.json';
$bag = json_decode((string) file_get_contents($bpFile), true);
if (!is_array($bag)) {
    exit("蓝图解析失败\n");
}

$boxHtml = null;
foreach ($bag['blueprint']['pages'] as $page) {
    if (($page['slug'] ?? '') !== 'install') {
        continue;
    }
    foreach ($page['blocks'] as $b) {
        if (($b['block_key'] ?? '') === 'install-box') {
            $boxHtml = (string) ($b['config']['html'] ?? '');
        }
    }
}
if ($boxHtml === null || trim($boxHtml) === '') {
    exit("没找到 install-box（可能已经并过了）\n");
}

$merged = 0;
foreach ($bag['blueprint']['pages'] as &$page) {
    if (($page['slug'] ?? '') !== 'install') {
        continue;
    }
    $list = [];
    foreach ($page['blocks'] as $b) {
        $key = $b['block_key'] ?? '';
        if ($key === 'install-box') {
            continue; // 并入下面的 step1
        }
        if ($key === 'install-step1') {
            $html = (string) ($b['config']['html'] ?? '');
            $b['config']['html'] = rtrim($html) . "\n" . $boxHtml;
            $merged++;
        }
        $list[] = $b;
    }
    $page['blocks'] = $list;
}
unset($page);

file_put_contents($bpFile, json_encode($bag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
echo $merged > 0 ? "已把安装组件并入第 1 步，删除独立区块\n" : "未找到 install-step1\n";
