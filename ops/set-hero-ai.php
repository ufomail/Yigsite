<?php
/**
 * 主站首屏改为「AI 能直接操作的后台」为第一主张。
 * 结构：主张（AI 能改建）→ 机制（契约 / 蓝图 / 接口 / 技能包）→ 底座（PHP + SQLite 一个人也能维护）
 */
declare(strict_types=1);

$bpFile = 'D:/www/yigsite/ops/marketing-blueprint.json';
$bag = json_decode((string) file_get_contents($bpFile), true);
if (!is_array($bag)) {
    exit("蓝图解析失败\n");
}

$hit = 0;

/* 1) 站点 SEO：标题与描述换成 AI 主张 */
$bag['blueprint']['site']['seo_title'] = '艺个站 Yigsite — AI 能直接操作的单站点建站后台';
$bag['blueprint']['site']['seo_description'] = '用 AI 建站，不再开盲盒——43 种区块都有参数契约，整站结构用一份蓝图一次写入，接口是 REST + JWT，仓库附带给 Agent 的技能说明书。底座是 PHP + SQLite：一个数据文件，解压即跑。';
$bag['blueprint']['site']['seo_keywords'] = 'AI 建站,Agent 建站,建站接口,PHP,SQLite,单站点,自托管,开源,MCP,Claude Code';

/* 2) 首屏 */
$heroTitle = 'AI 能直接操作的后台';
$heroSub = '用 AI 建站，不再开盲盒——43 种区块各有参数契约，整站结构用一份蓝图一次写入，接口是 REST + JWT，'
    . '仓库里还带了写给 Agent 的技能说明书。底座仍然是 PHP + SQLite —— 一个人也维护得动。';
$heroCtas = [
    ['text' => '看 AI 怎么建站', 'url' => '/p/aiwork', 'style' => 'primary'],
    ['text' => '打开在线演示', 'url' => 'https://demo.yigsite.cn', 'style' => 'ghost'],
];

/* 3) 首屏后的第一个证据块：换成 AI 视角 */
$frontTitle = 'AI 建出来的站长这样';
$frontHtml = '<p>这是包里的演示站「晨光咖啡」——虚构的咖啡豆小店。它的页面、区块、内容都不是在后台手点出来的，'
    . '而是通过接口写进去的：先给一份结构（页面清单 + 区块顺序 + 每个区块的参数），再灌内容。</p>'
    . '<p>你也可以让 Agent 照着一份蓝图重放一遍：同样的结构，换一套配色和文案，就是另一个站。</p>';

/* 4) 能力清单补一条「AI 可操作」 */
$capNeedle = '<li>站点资料、页面、区块、显示隐藏与排序</li>';
$capReplace = '<li><strong>AI 可操作</strong>：REST + JWT，区块参数有契约，整站结构可用蓝图一次写入</li>'
    . '<li>站点资料、页面、区块、显示隐藏与排序</li>';

$walk = function (array $node) use (&$walk, &$hit, $heroTitle, $heroSub, $heroCtas, $frontTitle, $frontHtml, $capNeedle, $capReplace): array {
    foreach ($node as $k => $v) {
        if (is_array($v)) {
            $node[$k] = $walk($v);
            continue;
        }
        if (!is_string($v)) {
            continue;
        }
        if (str_contains($v, $capNeedle)) {
            $node[$k] = str_replace($capNeedle, $capReplace, $v);
            $hit++;
        }
    }
    return $node;
};

$bag = $walk($bag);

foreach ($bag['blueprint']['pages'] as &$page) {
    if (($page['slug'] ?? '') !== 'home') {
        continue;
    }
    foreach ($page['blocks'] as &$b) {
        $key = $b['block_key'] ?? '';
        if ($key === 'hero-home') {
            $b['config']['title'] = $heroTitle;
            $b['config']['subtitle'] = $heroSub;
            $b['config']['ctas'] = $heroCtas;
            $hit++;
        }
        if ($key === 'home-front') {
            $b['config']['title'] = $frontTitle;
            unset($b['config']['subtitle']);
            $b['config']['html'] = $frontHtml;
            $b['config']['button'] = ['text' => '去演示站点点看', 'url' => 'https://demo.yigsite.cn'];
            $hit++;
        }
    }
    unset($b);
}
unset($page);

file_put_contents($bpFile, json_encode($bag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
echo "已修改 {$hit} 处（首屏标题/副标题/按钮 + 首个证据块 + 能力清单 + SEO）\n";
echo "新标题：{$heroTitle}\n";
