<?php
/**
 * 把「多站点矩阵」相关表述链到商业线 https://gtsites.guangtuitech.com/
 * 三处同语境保持一致：能力清单「没有」、FAQ「能管多个站点吗」、关于页叙事。
 */
declare(strict_types=1);

$bpFile = 'D:/www/yigsite/ops/marketing-blueprint.json';
$bag = json_decode((string) file_get_contents($bpFile), true);
if (!is_array($bag)) {
    exit("蓝图解析失败\n");
}

$url = 'https://gtsites.guangtuitech.com/';
$link = '<a href="' . $url . '" target="_blank" rel="noopener">gtsites 站群系统</a>';
$hit = [];

$replaceIn = function (string $html) use ($link, &$hit): string {
    // 1) 能力清单「没有」里的那一条
    $old1 = '<li>多站点矩阵（那是另一个产品线）</li>';
    $new1 = '<li>多站点矩阵 —— 那是另一条产品线：' . $link . '</li>';
    if (str_contains($html, $old1)) {
        $html = str_replace($old1, $new1, $html);
        $hit['能力清单'] = ($hit['能力清单'] ?? 0) + 1;
    }
    return $html;
};

foreach ($bag['blueprint']['pages'] as &$page) {
    // 能力清单（首页 rich-text）
    foreach ($page['blocks'] as &$b) {
        $key = $b['block_key'] ?? '';
        if ($key === 'home-capability' && isset($b['config']['html'])) {
            $b['config']['html'] = $replaceIn((string) $b['config']['html']);
        }
        // FAQ：能管多个站点吗？
        if ($key === 'faq-home' && isset($b['config']['items'])) {
            foreach ($b['config']['items'] as &$item) {
                if (($item['q'] ?? '') === '能管多个站点吗？') {
                    $item['a'] = '不能，这是单站点版。多站点矩阵属于另一条产品线：' . $link . '，不在开源范围。';
                    $hit['FAQ'] = ($hit['FAQ'] ?? 0) + 1;
                }
            }
            unset($item);
        }
        // 关于页：那套多站点系统是哪个
        if ($key === 'about-body' && isset($b['config']['html'])) {
            $html = (string) $b['config']['html'];
            $old = '<p>做这个项目之前，我们维护着一套多站点的建站系统，服务的是需要批量交付的场景。';
            $new = '<p>做这个项目之前，我们维护着一套多站点的建站系统（也就是 ' . $link . '），服务的是需要批量交付的场景。';
            if (str_contains($html, $old)) {
                $b['config']['html'] = str_replace($old, $new, $html);
                $hit['关于页'] = ($hit['关于页'] ?? 0) + 1;
            }
        }
    }
    unset($b);
}
unset($page);

file_put_contents($bpFile, json_encode($bag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
foreach (['能力清单', 'FAQ', '关于页'] as $k) {
    printf("  %-6s %s\n", $k, isset($hit[$k]) ? "已加链接（{$hit[$k]} 处）" : '未命中');
}
