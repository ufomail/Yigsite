<?php
/**
 * 逐页美化：功能页 / 快速开始页 / 关于页
 *
 * 功能页：
 *   - hero 加 CTA
 *   - 「后台能改什么」7 段文字墙 → feature-grid 8 项（文字墙缩成一段导读）
 *   - 登录页图换清晰版；深色模式图换成暗色首屏裁图
 *   - 规格表补标题
 * 快速开始页：
 *   - hero 加 CTA
 *   - 插入 steps（三步走），rich-text 精简为「命令都在这里」
 * 关于页：
 *   - hero 加 CTA
 *   - 插入 timeline（这个项目怎么来的）
 */
declare(strict_types=1);

$bpFile = 'D:/www/yigsite/ops/marketing-blueprint.json';
$bag = json_decode((string) file_get_contents($bpFile), true);
if (!is_array($bag)) {
    exit("蓝图解析失败\n");
}

$log = [];

/* ============ 功能页 ============ */

$gridItems = [
    ['icon' => 'layout', 'title' => '页面', 'desc' => '独立管理 slug、SEO 标题与描述、显示顺序、是否首页；页面之间可以复制区块结构。'],
    ['icon' => 'layers', 'title' => '区块', 'desc' => '一页由若干区块自上而下拼成，43 种任选；可调顺序、单独下线、逐块改参数。'],
    ['icon' => 'file-text', 'title' => '内容', 'desc' => '10 种内容类型 + 分类 + 封面 + 摘要 + 定时发布；列表筛选可存成自己的方案。'],
    ['icon' => 'list', 'title' => '导航', 'desc' => '页头与页脚各一套菜单，支持多级与拖拽排序，站内路径和外链都能放。'],
    ['icon' => 'image', 'title' => '媒体', 'desc' => '上传即入库并按哈希去重；默认落本地 public/uploads，也能切到对象存储。'],
    ['icon' => 'users', 'title' => '账号与权限', 'desc' => '用户、角色、节点权限三层，够小团队分工：谁能改内容、谁只能看线索。'],
    ['icon' => 'cpu', 'title' => '接口', 'desc' => 'REST + JWT，站点/页面/区块/内容/菜单/CSS 都有端点；蓝图接口一次灌入整站结构。'],
    ['icon' => 'sparkles', 'title' => 'AI 技能包', 'desc' => '随包附带说明书，Agent 读完就能按契约改站，不需要你写代码。'],
];

$gridHtml = '<p>下面这些都能在后台点出来，也能通过接口改——AI 建站就是走后面这条。</p>'
    . '<p>把「页面、区块、内容、导航、媒体、账号、接口」拆开看，会发现它们共同指向一件事：'
    . '内容与表现是可配置的，程序逻辑不是。这条界线决定了 AI 能帮你做到哪一步。</p>';

/* ============ 快速开始页 ============ */

$startSteps = [
    ['title' => '拿到代码', 'desc' => 'git clone 仓库，或下载 Release 压缩包（vendor 已内置，不用 composer install）'],
    ['title' => '起服务', 'desc' => 'php think run -p 9000；或者 docker compose up -d 一条命令（8080 端口）'],
    ['title' => '进后台', 'desc' => '访问 /admin/Login/index，用 admin / demo123 登录，首次登录会强制改密'],
];

/* ============ 关于页 ============ */

$timelineItems = [
    ['time' => '起点', 'title' => '一套多站点系统', 'desc' => '服务批量交付的场景：装数据库、配缓存、管权限。功能全，但对「只想有自己一个官网」的人太重。'],
    ['time' => '裁剪', 'title' => '砍到只剩单站点', 'desc' => '只留 SQLite、只留 40 张表，砍掉导入导出、任务队列、数据查询这些这个包里用不到的能力。'],
    ['time' => '转折', 'title' => '把接口当第一等公民', 'desc' => '既然后台有完整 REST 接口，就把它写成契约：43 种区块有参数定义，整站结构能用一份蓝图重放。'],
    ['time' => '现在', 'title' => '给 Agent 写说明书', 'desc' => '仓库里附带技能包，Agent 读完就知道该怎么落页面、区块与内容——这是它和传统 CMS 最大的不同。'],
];

$walk = function (array $node) use (&$walk, &$log, $gridItems, $gridHtml, $startSteps, $timelineItems): array {
    foreach ($node as $k => $v) {
        if (is_array($v)) {
            $node[$k] = $walk($v);
        }
    }
    return $node;
};

foreach ($bag['blueprint']['pages'] as &$page) {
    $slug = $page['slug'] ?? '';

    /* ---------- 功能页 ---------- */
    if ($slug === 'features') {
        $out = [];
        foreach ($page['blocks'] as $b) {
            $key = $b['block_key'] ?? '';
            if ($key === 'hero-features') {
                $b['config']['subtitle'] = '单站点、内容管理、区块排版、权限、接口。多出来的能力都没塞进来——'
                    . '但「能配置的」和「能通过接口改的」是同一套东西。';
                $b['config']['ctas'] = [
                    ['text' => '看区块与版式清单', 'url' => '/p/blocks', 'style' => 'primary'],
                    ['text' => '打开在线演示', 'url' => 'https://demo.yigsite.cn', 'style' => 'ghost'],
                ];
                $log[] = 'features: hero 加 CTA';
            }
            // 文字墙 → 图文导语 + 功能网格
            if ($key === 'features-body') {
                $out[] = [
                    'block_type' => 'rich-text', 'block_key' => 'features-intro', 'title' => '导读', 'region' => 'main',
                    'config' => ['title' => '后台能改什么', 'html' => $gridHtml], 'sortid' => 20,
                ];
                $out[] = [
                    'block_type' => 'feature-grid', 'block_key' => 'features-grid', 'title' => '能力网格', 'region' => 'main',
                    'config' => [
                        'title' => '八件事，都在后台里',
                        'subtitle' => '每一项都能在界面上点，也能通过接口改。',
                        'columns' => 4,
                        'items' => $gridItems,
                    ], 'sortid' => 30,
                ];
                $log[] = 'features: 文字墙 → feature-grid(8)';
                continue;
            }
            if ($key === 'features-login') {
                $b['config']['image'] = '/static/site/shots/admin-login-c.jpg';
                $b['config']['html'] = '<p>原创的 yig 皮肤，MIT 授权，不含任何商业主题文件。登录页、侧栏、表格、表单是一套。</p>'
                    . '<p>主题有 32 套、版式有 6 种骨架，换一套只要在站点设置里改一个字段——不需要重新部署。</p>';
                $log[] = 'features: 登录页图换清晰版';
            }
            if ($key === 'features-dark') {
                $b['config']['image'] = '/static/site/shots/main-dark-hero.jpg';
                $log[] = 'features: 深色图换成暗色首屏';
            }
            if ($key === 'spec-features') {
                $b['config']['title'] = '技术规格';
                $b['config']['subtitle'] = '没有隐藏的依赖，也没有需要额外安装的服务。';
                $log[] = 'features: 规格表补标题';
            }
            $out[] = $b;
        }
        $page['blocks'] = $out;
    }

    /* ---------- 快速开始页 ---------- */
    if ($slug === 'start') {
        $out = [];
        $inserted = false;
        foreach ($page['blocks'] as $b) {
            $key = $b['block_key'] ?? '';
            if ($key === 'hero-start') {
                $b['config']['subtitle'] = '需要 PHP 8.0+（含 pdo_sqlite、mbstring、gd、zip）。两种方式任选：本机 PHP，或者 Docker。';
                $b['config']['ctas'] = [
                    ['text' => '去 GitHub 拿代码', 'url' => 'https://github.com/ufomail/Yigsite', 'style' => 'primary'],
                    ['text' => '先看在线演示', 'url' => 'https://demo.yigsite.cn', 'style' => 'ghost'],
                ];
                $log[] = 'start: hero 加 CTA';
            }
            $out[] = $b;
            if ($key === 'hero-start' && !$inserted) {
                $out[] = [
                    'block_type' => 'steps', 'block_key' => 'start-steps', 'title' => '三步走', 'region' => 'main',
                    'config' => [
                        'title' => '三步，跑起来',
                        'subtitle' => '不需要先学一套框架，也不需要配环境',
                        'items' => $startSteps,
                    ], 'sortid' => 21,
                ];
                $inserted = true;
                $log[] = 'start: 插入 steps(三步)';
            }
            if ($key === 'start-code') {
                $b['config']['title'] = '命令都在这里';
                $log[] = 'start: 代码段改标题';
            }
        }
        $page['blocks'] = $out;
    }

    /* ---------- 关于页 ---------- */
    if ($slug === 'about') {
        $out = [];
        $inserted = false;
        foreach ($page['blocks'] as $b) {
            $key = $b['block_key'] ?? '';
            if ($key === 'hero-about') {
                $b['config']['subtitle'] = '因为「给自己做一个官网」这件事，常常被环境配置劝退；'
                    . '而现在，它还可以被另一个问题劝退——AI 想帮你改，却没有能改的接口。';
                $b['config']['ctas'] = [
                    ['text' => '去 GitHub 看代码', 'url' => 'https://github.com/ufomail/Yigsite', 'style' => 'primary'],
                    ['text' => '读 AI 建站说明', 'url' => '/p/aiwork', 'style' => 'ghost'],
                ];
                $log[] = 'about: hero 加 CTA + 补第二动机';
            }
            $out[] = $b;
            // 正文之前插一条时间线，避免整页只有文字
            if ($key === 'hero-about' && !$inserted) {
                $out[] = [
                    'block_type' => 'timeline', 'block_key' => 'about-timeline', 'title' => '演进', 'region' => 'main',
                    'config' => [
                        'title' => '它是怎么变成现在这样的',
                        'subtitle' => '四步：太重 → 砍掉 → 做成契约 → 交给 Agent',
                        'items' => $timelineItems,
                    ], 'sortid' => 15,
                ];
                $inserted = true;
                $log[] = 'about: 插入 timeline(4)';
            }
        }
        $page['blocks'] = $out;
    }
}
unset($page);

file_put_contents($bpFile, json_encode($bag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
foreach ($log as $l) {
    echo "  {$l}\n";
}
