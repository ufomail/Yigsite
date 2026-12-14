<?php
/**
 * 新增「教程与技巧」列表页 /p/guides
 *
 * 定位：不是长文教程（那些在 /p/install 与 /p/aiwork），而是**索引**——
 * 把一个开发者/运营真正会问的问题按场景分组，每条给一句话答案 + 跳转。
 */
declare(strict_types=1);

$bpFile = 'D:/www/yigsite/ops/marketing-blueprint.json';
$bag = json_decode((string) file_get_contents($bpFile), true);
if (!is_array($bag)) {
    exit("蓝图解析失败\n");
}

$groups = [
    [
        'title' => '先跑起来',
        'desc'  => '从零到能在浏览器里看到站点，三件事。',
        'items' => [
            ['一句话装技能', '复制一条命令，把技能包解压进 Claude Code / opencode / WorkBuddy 的技能目录', '/p/aiwork#install', '3 分钟'],
            ['本地跑起来', 'clone 仓库 → php check.php → php think run -p 9000，不需要 composer', '/p/start', '5 分钟'],
            ['连演示站试手', '演示站每天 04:10 重置，改坏了也没关系，适合先熟悉对话式改站', 'https://demo.yigsite.cn', '1 分钟'],
        ],
    ],
    [
        'title' => '日常改站',
        'desc'  => '这四件事占了日常操作的大半，都是「说一句」的活。',
        'items' => [
            ['装修首页', '改标题、换图、调区块顺序——Agent 读页面结构后逐个改区块参数', '/p/aiwork#scenes', '对话'],
            ['加动效', '15 个预设 + 时长/延迟/错峰/距离，写在区块配置里而不是 CSS', '/p/aiwork#scenes', '对话'],
            ['定时发文', '把 publish_at 设成未来时间即可，不需要定时任务；到点自动出现', '/p/aiwork#scenes', '对话'],
            ['批量传图', '接口一次收一张，Agent 逐张上传再回填封面——批量是接口能力', '/p/aiwork#scenes', '对话'],
        ],
    ],
    [
        'title' => '进阶玩法',
        'desc'  => '把「改一个页面」升级成「按图重建一个站」。',
        'items' => [
            ['截图改站', '发一张截图 + 页面链接，Agent 比对版式与配色后改区块与站点 CSS', '/p/aiwork#scenes', '进阶'],
            ['快速仿站', '抓目标站的区块序列与栅格，映射到 43 种区块，内容和图换成你自己的', '/p/aiwork#scenes', '进阶'],
            ['用蓝图重建整站', '整站结构是一份 JSON：页面清单 + 区块顺序 + 每个区块的参数，可重放', 'https://github.com/ufomail/Yigsite/blob/main/aiwork/siteweb-builder/references/blueprint-schema.md', '进阶'],
            ['看 43 种区块长什么样', '每个区块的用途、可配参数与主题适配，一页看完', '/p/blocks', '参考'],
        ],
    ],
    [
        'title' => '容易踩的技巧',
        'desc'  => '这几条不知道的话，会以为「改了没生效」。',
        'items' => [
            ['改完看不到变化？', '整页缓存 60 秒。等一分钟，或让 Agent 清缓存后再看', '', '提示'],
            ['错峰动效没反应？', 'stagger-* 只对 24 种容器型区块生效，普通区块用什么预设都一样', '', '提示'],
            ['备份别只拷主库', 'SQLite 跑在 WAL 模式，database/ 下还有 .db-wal 与 .db-shm，三个一起复制', '', '提示'],
            ['改样式改哪一层？', '站点 CSS 层（后台「CSS 管理」），不要改主题文件——主题升级会覆盖', '', '提示'],
            ['后台为什么只能传一张图？', '上传接口设计成单文件；批量是接口循环做的事，不在界面上', '', '提示'],
            ['能换 MySQL 吗？', '能，但不建议：单站点读多写少，SQLite 换来的是「一个文件就是全部数据」', '', '提示'],
        ],
    ],
];

$html = '<div class="yg-wrap" id="guides">'
    . '<div class="yg-g-head">'
    . '<p class="yg-g-intro">按场景分组的索引：每条一句话说清「怎么做」，需要细节就点进去。'
    . '长教程在 <a href="/p/install">安装教程</a> 与 <a href="/p/aiwork">AI 建站</a> 两个页面。</p>'
    . '</div>';

foreach ($groups as $gi => $g) {
    $items = '';
    foreach ($g['items'] as $it) {
        [$title, $desc, $url, $tag] = $it;
        $titleHtml = $url !== ''
            ? '<a href="' . htmlspecialchars($url, ENT_QUOTES) . '"' . (str_starts_with($url, 'http') ? ' target="_blank" rel="noopener"' : '') . '>' . htmlspecialchars($title, ENT_QUOTES) . '</a>'
            : htmlspecialchars($title, ENT_QUOTES);
        $arrow = $url !== '' ? '<span class="yg-g-go" aria-hidden="true">→</span>' : '';
        $items .= '<li class="yg-g-item">'
            . '<div class="yg-g-item-main"><h4>' . $titleHtml . '</h4>'
            . '<p>' . htmlspecialchars($desc, ENT_QUOTES) . '</p></div>'
            . '<span class="yg-g-tag">' . htmlspecialchars($tag, ENT_QUOTES) . '</span>'
            . $arrow
            . '</li>';
    }
    $html .= '<section class="yg-g-group">'
        . '<div class="yg-g-group-head"><h3>' . htmlspecialchars($g['title'], ENT_QUOTES) . '</h3>'
        . '<p>' . htmlspecialchars($g['desc'], ENT_QUOTES) . '</p></div>'
        . '<ul class="yg-g-list">' . $items . '</ul>'
        . '</section>';
}

$html .= '</div>
<style>
.yg-wrap{max-width:1180px;margin:0 auto;padding:0 24px}
.yg-g-intro{margin:0 0 30px;font-size:15px;line-height:1.75;color:var(--color-text-muted);max-width:76ch}
.yg-g-head p{margin:0 0 30px;color:var(--color-text-muted);max-width:74ch}
.yg-g-head a{color:var(--color-brand);text-decoration:none}
.yg-g-head a:hover{text-decoration:underline}
.yg-g-group{margin:0 0 34px}
.yg-g-group-head h3{margin:0 0 .25em;font-size:18px;letter-spacing:-.01em}
.yg-g-group-head p{margin:0 0 14px;font-size:13.5px;color:var(--color-text-muted)}
.yg-g-list{list-style:none;margin:0;padding:0;display:grid;gap:10px}
.yg-g-item{display:flex;align-items:flex-start;gap:14px;padding:15px 18px;border:1px solid var(--color-border);border-radius:12px;background:var(--color-bg)}
.yg-g-item-main{flex:1;min-width:0}
.yg-g-item h4{margin:0 0 4px;font-size:15px;font-weight:600}
.yg-g-item h4 a{color:inherit;text-decoration:none}
.yg-g-item h4 a:hover{color:var(--color-brand)}
.yg-g-item p{margin:0;font-size:13px;line-height:1.65;color:var(--color-text-muted)}
.yg-g-tag{flex:none;font-size:11.5px;padding:2px 9px;border-radius:999px;border:1px solid var(--color-border);color:var(--color-text-muted);margin-top:2px}
.yg-g-go{flex:none;color:var(--color-brand);font-size:14px;margin-top:1px}
@media (max-width:640px){
  .yg-g-item{flex-wrap:wrap;gap:8px}
  .yg-g-tag{order:3}
}
</style>';

$page = [
    'title' => '教程与技巧',
    'slug' => 'guides',
    'is_home' => 0,
    'default_scope' => 'site',
    'layout_key' => 'full-width',
    'status' => 1,
    'sortid' => 24,
    'blocks' => [
        ['block_type' => 'nav', 'block_key' => 'nav-guides', 'title' => '导航', 'region' => 'header',
         'config' => ['cta_text' => '在线演示', 'cta_url' => 'https://demo.yigsite.cn']],
        ['block_type' => 'hero', 'block_key' => 'hero-guides', 'title' => '页头', 'region' => 'main',
         'config' => [
             'title' => '教程与技巧',
             'subtitle' => '四组场景、十六条一句话答案。看不懂的地方再点进去看长教程。',
             'align' => 'left',
             'ctas' => [['text' => '先看安装教程', 'url' => '/p/install', 'style' => 'primary'],
                        ['text' => '看 43 种区块', 'url' => '/p/blocks', 'style' => 'ghost']],
         ]],
        ['block_type' => 'raw-html', 'block_key' => 'guides-body', 'title' => '教程列表', 'region' => 'main',
         'config' => ['html' => $html], 'sortid' => 20],
        ['block_type' => 'cta', 'block_key' => 'cta-guides', 'title' => '结尾', 'region' => 'main',
         'config' => ['title' => '还有没说清的？',
                      'subtitle' => '提一个 Issue，或者直接问 Agent——它读了技能包就能答。',
                      'button' => ['text' => '去仓库提问', 'url' => 'https://github.com/ufomail/Yigsite/issues', 'style' => 'primary']]],
        ['block_type' => 'footer-links', 'block_key' => 'footer-guides', 'title' => '页脚', 'region' => 'footer',
         'config' => ['brand_name' => '艺个站 Yigsite', 'brand_desc' => 'PHP + SQLite 单站点建站后台。', 'items' => []]],
        ['block_type' => 'copyright', 'block_key' => 'copy-guides', 'title' => '版权', 'region' => 'footer',
         'config' => ['text' => '艺个站 Yigsite · MIT']],
    ],
];

$pages = [];
$replaced = false;
foreach ($bag['blueprint']['pages'] as $p) {
    if (($p['slug'] ?? '') === 'guides') {
        $pages[] = $page;
        $replaced = true;
    } else {
        $pages[] = $p;
    }
}
if (!$replaced) {
    $pages[] = $page;
}
$bag['blueprint']['pages'] = $pages;

// 主导航加「教程」入口（插在「快速开始」之后）——注意键名是 header，不是 main。
// 幂等：先把已有的 /p/guides 全部剔掉，再统一插一次，避免重复跑出两个「教程」。
$newHeader = [];
foreach ($bag['blueprint']['menus']['header'] as $m) {
    if (($m['url'] ?? '') === '/p/guides') {
        continue;
    }
    $newHeader[] = $m;
}
$inserted = false;
$finalHeader = [];
foreach ($newHeader as $m) {
    $finalHeader[] = $m;
    if (!$inserted && ($m['url'] ?? '') === '/p/start') {
        $finalHeader[] = ['title' => '教程', 'url' => '/p/guides'];
        $inserted = true;
    }
}
if (!$inserted) {
    $finalHeader[] = ['title' => '教程', 'url' => '/p/guides'];
}
$bag['blueprint']['menus']['header'] = $finalHeader;

// 页脚「开源」列也加一条
foreach ($bag['blueprint']['menus']['footer'] as &$col) {
    if (($col['title'] ?? '') !== '开源') {
        continue;
    }
    $has = false;
    foreach ($col['children'] as $c) {
        if (($c['url'] ?? '') === '/p/guides') {
            $has = true;
        }
    }
    if (!$has) {
        $col['children'][] = ['title' => '教程与技巧', 'url' => '/p/guides'];
    }
}
unset($col);
file_put_contents($bpFile, json_encode($bag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
echo "已创建 /p/guides（" . count($page['blocks']) . " 区块），主导航与页脚已加入口\n";
echo "主导航顺序：" . implode(' / ', array_map(fn($m) => $m['title'] ?? '', $bag['blueprint']['menus']['header'])) . "\n";
