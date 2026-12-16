<?php
/**
 * 站点 Feed：RSS 2.0 与 sitemap（索引 + 分片）
 * ============================================================================
 * 都是按当前解析出的站点输出（SiteResolver 已注入 site），只包含已发布内容。
 *
 * ## 为什么 sitemap 要分片（2026-12-01）
 *
 * 原实现一次查 `limit(500)` 并输出单文件：内容超过 500 条后，后半部分**永远不进 sitemap**，
 * 搜索引擎发现不了。现改为 sitemapindex + 分片：
 *   · `/sitemap.xml`            → 索引（列 static 与各 content 分片）
 *   · `/sitemap-static.xml`     → 首页 / 普通页面 / 频道页 / 分类页
 *   · `/sitemap-content-{n}.xml`→ 内容详情分片，每片 1000 条
 *
 * 协议上限是单文件 50000 条，取 1000 是为了单文件足够小、抓取失败时损失可控。
 *
 * @author guangtui
 */

namespace app\siteweb\controller;

use data\model\SiteContent;
use data\model\SiteContentCategory;
use data\model\SitePage;

class Feed extends Base
{
    /** 每个 sitemap 分片的内容条数（协议上限 50000，取小值更稳） */
    private const SITEMAP_PAGE_SIZE = 1000;

    /**
     * robots.txt（按站点动态生成，2026-12-02）
     *
     * 为什么必须动态：`public/robots.txt` 是静态文件，Nginx 的 `try_files` 会直接返回，
     * 多站点下没法为每个站点写各自的 sitemap 地址（sitemap 是站点级的）。
     * 所以删掉静态文件、改由本方法按 Host 解析出的站点输出。
     *
     * AI 爬虫分两类处理（企业站常见取向）：
     *   · **允许**检索/引用类（会带来真实点击）；
     *   · **禁止**纯训练类（只吃内容不带来流量）。
     * 要全放开或全禁止，改下面两段即可。
     *
     * 2026-12-12 调整（用户批复 D-03）：`Bytespider` 从"纯训练类"移入**允许**段，
     * 并补 `Baiduspider` / `Baiduspider-render` / `Sogou` / `360Spider` / `YisouSpider`。
     * 依据（GEO 调研，2026-12）：不存在独立的"AI 索引"——豆包走 Bytespider → 头条索引、
     * 千问走夸克、百度 AI 走 Baiduspider，禁掉它们等于放弃这些入口；而禁 `Google-Extended`
     * **不影响** AIO / AI Mode（Google 官方把"训练"与"从搜索索引做 grounding"二分）。
     * 蓝图 `app/sys/template/sites/controller/Feed.php` 必须逐字节同步（`tools/skeleton-drift.php`）。
     *
     * @return \think\response\Html
     */
    public function robots()
    {
        $base = rtrim((string) request()->domain(), '/');

        $lines = [
            'User-agent: *',
            'Allow: /',
            '',
            '# 后台、接口、选型页不索引',
            'Disallow: /api/',
            'Disallow: /admin/',
            'Disallow: /sys/',
            'Disallow: /themes',
            'Disallow: /blocks',
            'Disallow: /search',
            '',
            '# ================= 搜索 / AI 爬虫 =================',
            '# 允许：检索与用户主动访问类（会带来真实点击与引用）',
            '# 2026-12-12（用户批复 D-03）新增：Bytespider（豆包 → 头条索引）、Baiduspider(-render)（百度）、',
            '# Sogou / 360Spider / YisouSpider（搜狗 / 360 / 夸克·神马）—— 都是搜索侧入口，不是纯训练抓取。',
            'User-agent: OAI-SearchBot',
            'Allow: /',
            '',
            'User-agent: ChatGPT-User',
            'Allow: /',
            '',
            'User-agent: Claude-SearchBot',
            'Allow: /',
            '',
            'User-agent: Claude-User',
            'Allow: /',
            '',
            'User-agent: PerplexityBot',
            'Allow: /',
            '',
            'User-agent: Bytespider',
            'Allow: /',
            '',
            'User-agent: Baiduspider',
            'Allow: /',
            '',
            'User-agent: Baiduspider-render',
            'Allow: /',
            '',
            'User-agent: Sogou',
            'Allow: /',
            '',
            'User-agent: 360Spider',
            'Allow: /',
            '',
            'User-agent: YisouSpider',
            'Allow: /',
            '',
            '# 禁止：纯模型训练用途（不带来点击；禁掉不影响 AI 答案侧可见性）',
            'User-agent: GPTBot',
            'Disallow: /',
            '',
            'User-agent: ClaudeBot',
            'Disallow: /',
            '',
            'User-agent: Google-Extended',
            'Disallow: /',
            '',
            'User-agent: CCBot',
            'Disallow: /',
            '',
            'Sitemap: ' . $base . '/sitemap.xml',
            'Sitemap: ' . $base . '/sitemap-static.xml',
        ];

        return response(implode("\n", $lines) . "\n", 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    /**
     * llms.txt（生成式引擎优化入口，2026-12-02）
     *
     * 给 AI 一屏看完本站的结构化摘要（Markdown）：定位、关键页面、频道、最新内容。
     * 比起让模型去爬 sitemap 的几千条 URL，这里给的是**精选入口**。
     *
     * 规范参考 llmstxt.org：`# 站点名` + `> 一句话简介`，下面按 `##` 分组。
     * 控制在 30 条以内 —— 太长会被截断，反而抓不到重点。
     *
     * @return \think\response\Html
     */
    public function llms()
    {
        $domain = rtrim((string) request()->domain(), '/');
        $site   = $this->site;
        $budget = 30;

        $out = '# ' . trim((string) $site->name) . "\n\n";
        $desc = trim((string) ($site->seo_description ?? ''));
        if ($desc !== '') {
            $out .= '> ' . $desc . "\n";
        }
        // 让 AI 顺藤摸到完整内容（llmstxt.org 的 llms-full.txt 约定）
        $out .= '> 完整内容：' . $domain . "/llms-full.txt\n\n";

        // 页面（首页 + 普通页）
        $pages = SitePage::where('site_id', $site->id)
            ->where('status', 1)
            ->whereNull('delete_time')
            ->order('sortid asc, id asc')
            ->select()
            ->toArray();

        // 三段配额（2026-12-12 修）：页面 ≤10 / 频道 ≤5 / 最新内容 ≤15，总数 ≤30。
        // 此前是"输出后才 `--$budget`"，会多输出一条（实测 cases / hifiline = 31 条）；
        // 且页面段会把预算吃光，导致"最新内容"段（新鲜度信号）在 6 个域整体缺失。
        $pageCap = 10;
        if ($pages !== []) {
            $out .= "## 页面\n";
            $cap = min($pageCap, $budget);
            foreach ($pages as $p) {
                if ($cap <= 0) {
                    break;
                }
                $url = (int) $p['is_home'] === 1 ? $domain . '/' : $domain . '/p/' . $p['slug'];
                $out .= '- [' . trim((string) $p['title']) . '](' . $url . ")\n";
                $cap--;
                $budget--;
            }
            $out .= "\n";
        }

        // 频道
        $channels = [];
        foreach ($this->contentTypes() as $def) {
            $ch = $def['channel'] ?? null;
            if (is_array($ch) && !empty($ch['path'])) {
                $channels[] = [
                    'title' => (string) ($ch['title'] ?? $def['label'] ?? ''),
                    'url'   => $domain . $ch['path'],
                    'desc'  => (string) ($ch['subtitle'] ?? ''),
                ];
            }
        }
        // 频道段配额 5 条（2026-12-12 修，理由同上）
        $chanCap = 5;
        if ($channels !== []) {
            $out .= "## 频道\n";
            $cap = min($chanCap, $budget);
            foreach ($channels as $ch) {
                if ($cap <= 0) {
                    break;
                }
                $out .= '- [' . $ch['title'] . '](' . $ch['url'] . ')'
                    . ($ch['desc'] !== '' ? ': ' . $ch['desc'] : '') . "\n";
                $cap--;
                $budget--;
            }
            $out .= "\n";
        }

        // 最新内容（按发布时间倒序，跨类型）
        if ($budget > 0) {
            $query = SiteContent::where('site_id', $site->id)
                ->where('status', 1)
                ->whereNull('delete_time');
            $this->publishedOnly($query);

            $items = $query->order('publish_at desc, id desc')
                ->limit(min($budget, 15))
                ->select()
                ->toArray();

            if ($items !== []) {
                $out .= "## 最新内容\n";
                foreach ($items as $item) {
                    if ($budget <= 0) {
                        break;
                    }
                    $summary = trim((string) ($item['summary'] ?? ''));
                    $out .= '- [' . trim((string) $item['title']) . '](' . $domain . '/c/' . $item['slug'] . ')'
                        . ($summary !== '' ? ': ' . $summary : '') . "\n";
                    $budget--;
                }
                $out .= "\n";
            }
        }

        return response($out, 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    /**
     * llms-full.txt（生成式引擎完整内容，2026-12-16 加）
     *
     * llmstxt.org 约定：`llms.txt` 给精选入口，`llms-full.txt` 把内容展开，
     * 让模型一次读完而不必逐页爬。这里按页面分组输出：URL、页面描述、
     * 以及本页区块里的可见文案（从 config 递归提取，去掉标签/样式/URL/技术键）。
     *
     * 为什么从 config 取而不是渲染 HTML：前台渲染链在 Base 里且依赖请求上下文，
     * 在这里重跑会形成自我请求；config 里的文案就是渲染源，同源且不改库。
     *
     * @return \think\response\Html
     */
    public function llmsFull()
    {
        $domain = rtrim((string) request()->domain(), '/');
        $site   = $this->site;

        $out = '# ' . trim((string) $site->name) . "（完整内容）\n\n";
        $desc = trim((string) ($site->seo_description ?? ''));
        if ($desc !== '') {
            $out .= '> ' . $desc . "\n\n";
        }
        $out .= '精简索引见 ' . $domain . "/llms.txt\n\n";

        $pages = SitePage::where('site_id', $site->id)
            ->where('status', 1)
            ->whereNull('delete_time')
            ->order('sortid asc, id asc')
            ->select()
            ->toArray();

        foreach ($pages as $p) {
            $isHome = (int) $p['is_home'] === 1;
            $url    = $isHome ? $domain . '/' : $domain . '/p/' . $p['slug'];

            $out .= '## ' . trim((string) $p['title']) . "\n\n";
            $out .= 'URL: ' . $url . "\n\n";

            $seoDesc = trim((string) ($p['seo_description'] ?? ''));
            if ($seoDesc !== '') {
                $out .= $seoDesc . "\n\n";
            }

            $text = $this->pagePlainText((int) $p['id']);
            if ($text !== '') {
                $out .= $text . "\n\n";
            }
            $out .= "---\n\n";
        }

        return response($out, 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    /**
     * 取一页区块里的可见文案（llms-full 用）
     *
     * @return string 每行一条，已去重
     */
    private function pagePlainText(int $pageId): string
    {
        $blocks = $this->placedBlocks($pageId);
        if ($blocks === []) {
            return '';
        }

        $lines = [];
        foreach ($blocks as $block) {
            $cfg = $this->decodeConfig((string) ($block['config'] ?? ''));
            if ($cfg !== []) {
                $this->collectPlainText($cfg, $lines);
            }
        }

        $lines = array_values(array_unique(array_filter($lines, static fn ($v) => $v !== '')));

        return implode("\n", array_slice($lines, 0, 200));
    }

    /**
     * 递归收集 config 里像「人读的文案」的字符串
     *
     * @param array            $node
     * @param array<int,string> $lines
     */
    private function collectPlainText(array $node, array &$lines, string $key = ''): void
    {
        static $skipKeys = [
            'url', 'href', 'src', 'link', 'cta_url', 'icon', 'class', 'style', 'target',
            'type', 'key', 'id', 'code', 'preset', 'easing', 'align', 'motion', 'reveal',
            'image', 'cover', 'alt', 'layout_type', 'cols', 'sortid', 'status', 'block_key',
            'image_template', 'anchor', 'bg', 'color', 'video', 'file', 'template',
            'side', 'ratio', 'size', 'variant', 'theme', 'tone', 'shape', 'position',
            'direction', 'width', 'height', 'columns', 'gap', 'padding', 'background',
            'opacity', 'duration', 'delay', 'trigger', 'once', 'stagger', 'distance',
        ];

        foreach ($node as $k => $v) {
            $childKey = is_string($k) ? strtolower($k) : $key;
            if (is_array($v)) {
                $this->collectPlainText($v, $lines, $childKey);
                continue;
            }
            if (!is_string($v) || in_array($childKey, $skipKeys, true)) {
                continue;
            }

            $text = $v;
            // raw-html / rich-text 的 html 字段：先剥离样式与脚本，再去标签
            if (str_contains($text, '<')) {
                $text = preg_replace('#<(style|script)\b[^>]*>[\s\S]*?</\1>#i', '', $text);
                $text = strip_tags((string) $text);
                $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
            $text = trim((string) preg_replace('/\s+/u', ' ', $text));
            if ($text === '' || mb_strlen($text) < 2) {
                continue;
            }
            // 过滤 URL / 站内路径 / JSON 片段 / 纯数字等技术值
            if (preg_match('~^(https?://|/|\#|\{|\[)|[{}]|^\d+(\.\d+)?$~', $text)) {
                continue;
            }
            $lines[] = $text;
        }
    }

    /**
     * RSS 2.0：最新新闻（type=2）优先，无新闻时回退案例（type=1）
     *
     * @return \think\response\Html
     */
    public function rss()
    {
        $domain = rtrim((string) request()->domain(), '/');
        $e = static fn ($value): string => htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        // 取数口径（2026-12-12 改）：新闻优先、案例兜底 ——
        // 空 RSS 频道会被聚合器与 AI 抓取当作"站点停更"信号，而我们有多个站只发案例、不发新闻。
        $items = $this->rssItems();

        $xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<rss version="2.0">' . "\n" . '<channel>' . "\n";
        $xml .= '<title>' . $e($this->site->name) . '</title>' . "\n";
        $xml .= '<link>' . $e($domain . '/') . '</link>' . "\n";
        $xml .= '<description>' . $e($this->site->seo_description) . '</description>' . "\n";
        $xml .= '<language>zh-cn</language>' . "\n";
        $xml .= '<lastBuildDate>' . date('r') . '</lastBuildDate>' . "\n";

        foreach ($items as $item) {
            $link = $domain . '/c/' . $item['slug'];
            $publish = (string) ($item['publish_at'] ?? '');
            $ts = ($publish !== '' && $publish !== '0000-00-00 00:00:00')
                ? (int) strtotime($publish)
                : (int) ($item['create_time'] ?? time());

            $xml .= '<item>' . "\n";
            $xml .= '<title>' . $e($item['title']) . '</title>' . "\n";
            $xml .= '<link>' . $e($link) . '</link>' . "\n";
            $xml .= '<guid isPermaLink="true">' . $e($link) . '</guid>' . "\n";
            $xml .= '<description>' . $e($item['summary']) . '</description>' . "\n";
            $xml .= '<pubDate>' . date('r', $ts) . '</pubDate>' . "\n";
            $xml .= '</item>' . "\n";
        }

        $xml .= '</channel>' . "\n" . '</rss>';

        return response($xml, 200, ['Content-Type' => 'application/rss+xml; charset=utf-8']);
    }

    /**
     * RSS 取数（2026-12-12）：新闻（type=2）优先，空则回退案例（type=1）。
     *
     * 为什么兜底：空 `<channel>` 对聚合器与 AI 抓取是"停更"负信号，
     * 而本站点有多个站点只发案例（type=1）、不发新闻（type=2）。
     *
     * @return array<int,array<string,mixed>>
     */
    private function rssItems(): array
    {
        foreach ([2, 1] as $type) {
            $query = SiteContent::where('site_id', $this->site->id)
                ->where('type', $type)
                ->where('status', 1)
                ->whereNull('delete_time');
            $this->publishedOnly($query);

            $items = $query
                ->order('publish_at desc, id desc')
                ->limit(20)
                ->select()
                ->toArray();

            if ($items !== []) {
                return $items;
            }
        }

        return [];
    }

    /**
     * sitemap 索引：列 static 分片与各内容分片
     *
     * @return \think\response\Html
     */
    public function sitemap()
    {
        $domain = rtrim((string) request()->domain(), '/');
        $e = static fn ($value): string => htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $now = date('c');

        $total  = $this->publishedContentQuery()->count();
        $chunks = max(1, (int) ceil($total / self::SITEMAP_PAGE_SIZE));

        $xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        $xml .= '<sitemap><loc>' . $e($domain . '/sitemap-static.xml') . '</loc><lastmod>' . $now . '</lastmod></sitemap>' . "\n";
        for ($i = 1; $i <= $chunks; $i++) {
            $xml .= '<sitemap><loc>' . $e($domain . '/sitemap-content-' . $i . '.xml') . '</loc>'
                . '<lastmod>' . $now . '</lastmod></sitemap>' . "\n";
        }
        $xml .= '</sitemapindex>';

        return response($xml, 200, ['Content-Type' => 'application/xml; charset=utf-8']);
    }

    /**
     * 静态分片：首页 + 普通页面 + 频道页 + 分类页
     *
     * @return \think\response\Html
     */
    public function sitemapStatic()
    {
        $domain = rtrim((string) request()->domain(), '/');
        $e = static fn ($value): string => htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $today = date('Y-m-d');

        $urls = [
            ['loc' => $domain . '/', 'lastmod' => $today, 'priority' => '1.0'],
        ];

        // 普通页面（首页已在上面）
        // 频道外壳页（slug 与频道路径同名，如 `cases`）不单独收录：`/p/cases` 与 `/cases`
        // 是同一份内容的两个入口，同时提交会形成重复 URL，而外壳页本身也没有独立正文。
        $channelSlugs = [];
        foreach ($this->contentTypes() as $def) {
            $ch = $def['channel'] ?? null;
            if (is_array($ch) && !empty($ch['path'])) {
                $channelSlugs[] = trim((string) $ch['path'], '/');
            }
        }

        $pages = SitePage::where('site_id', $this->site->id)
            ->where('status', 1)
            ->whereNull('delete_time')
            ->order('sortid asc, id asc')
            ->select()
            ->toArray();

        foreach ($pages as $page) {
            if ((int) $page['is_home'] === 1) {
                continue;
            }
            if (in_array(trim((string) $page['slug']), $channelSlugs, true)) {
                continue;
            }
            $urls[] = [
                'loc'      => $domain . '/p/' . $page['slug'],
                'lastmod'  => $this->sitemapDate($page['update_time'] ?: $page['create_time']),
                'priority' => '0.8',
            ];
        }

        // 频道页：清单来自 sitecontent.php（新增内容类型自动进 sitemap）
        // 2026-12-12：只收录**本站该类型有已发布内容**的频道——空频道页是「暂无内容」的空壳，
        // 提交给搜索引擎只会稀释整站质量（实测 datahub 站曾提交 9 个空频道）。
        // 一次 group 拿到各类型计数，避免 9 次 count 查询。
        $typeCounts = [];
        $countRows  = $this->publishedContentQuery()
            ->field('type, COUNT(*) AS cnt')
            ->group('type')
            ->select()
            ->toArray();
        foreach ($countRows as $countRow) {
            $typeCounts[(int) $countRow['type']] = (int) $countRow['cnt'];
        }

        foreach ($this->contentTypes() as $type => $def) {
            $channel = $def['channel'] ?? null;
            if (!is_array($channel) || empty($channel['path'])) {
                continue;
            }
            if (($typeCounts[(int) $type] ?? 0) <= 0) {
                continue;
            }
            $urls[] = ['loc' => $domain . $channel['path'], 'lastmod' => $today, 'priority' => '0.9'];
        }

        // 分类页（只收录启用分类，且该分类下确实有已发布内容）
        // 2026-12-13：空分类页与空频道页同性质——200 但无内容，提交只会稀释站点质量。
        // 注：这里判断的是「内容直接挂在分类上」；当前站点的分类都是单层，
        // 若将来出现父子分类，父分类需改用后代分类集合判断（Page::categoryDescendantIds）。
        $usedCatIds = array_map('intval', SiteContent::where('site_id', $this->site->id)
            ->where('status', 1)
            ->whereNull('delete_time')
            ->where('category_id', '>', 0)
            ->group('category_id')
            ->column('category_id'));

        $categories = SiteContentCategory::where('site_id', $this->site->id)
            ->where('status', 1)
            ->whereNull('delete_time')
            ->order('sortid asc, id asc')
            ->select()
            ->toArray();

        foreach ($categories as $category) {
            if (!in_array((int) $category['id'], $usedCatIds, true)) {
                continue;
            }
            $urls[] = [
                'loc'      => $domain . '/category/' . $category['slug'],
                'lastmod'  => $today,
                'priority' => '0.7',
            ];
        }

        return $this->sitemapXml($urls, $e);
    }

    /**
     * 内容分片：第 n 页（1000 条/片）
     *
     * @param int $page 分片序号（从 1 开始）
     * @return \think\response\Html
     */
    public function sitemapContent(int $page = 1)
    {
        $page = max(1, $page);
        $domain = rtrim((string) request()->domain(), '/');
        $e = static fn ($value): string => htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        $contents = $this->publishedContentQuery()
            ->order('publish_at desc, id desc')
            ->page($page, self::SITEMAP_PAGE_SIZE)
            ->select()
            ->toArray();

        $urls = [];
        foreach ($contents as $content) {
            $publish = (string) ($content['publish_at'] ?? '');
            $ts = ($publish !== '' && $publish !== '0000-00-00 00:00:00')
                ? (int) strtotime($publish)
                : (int) ($content['create_time'] ?? time());

            $urls[] = [
                'loc'      => $domain . '/c/' . $content['slug'],
                'lastmod'  => date('Y-m-d', $ts),
                'priority' => '0.6',
            ];
        }

        return $this->sitemapXml($urls, $e);
    }

    /**
     * 已发布内容查询（sitemap 两处共用，保证"索引计数"与"分片内容"同源）
     *
     * @return \think\db\Query
     */
    private function publishedContentQuery()
    {
        $query = SiteContent::where('site_id', $this->site->id)
            ->where('status', 1)
            ->whereNull('delete_time');

        $this->publishedOnly($query);

        return $query;
    }

    /**
     * sitemap 的 lastmod：兼容时间戳与 datetime 字符串（2026-12-16 修）
     *
     * 站点页的 update_time / create_time 在库里是 datetime 字符串（如 2026-12-14 18:52:15）。
     * 早先直接 `(int)` 强转只得到年份 2026，`date('Y-m-d', 2026)` 即 1970-01-01，
     * 内页 lastmod 全部失真，等于没给搜索引擎新鲜度信号。
     * 这里两种形态都认：纯数字按时间戳，日期串取前 10 位，取不到回落今天。
     *
     * @param mixed $value
     * @return string
     */
    private function sitemapDate($value): string
    {
        $raw = trim((string) ($value ?? ''));
        if ($raw === '' || $raw === '0') {
            return date('Y-m-d');
        }
        if (ctype_digit($raw)) {
            return date('Y-m-d', (int) $raw);
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $raw, $m)) {
            return $m[0];
        }
        $ts = strtotime($raw);

        return $ts !== false ? date('Y-m-d', $ts) : date('Y-m-d');
    }

    /**
     * urlset 输出
     *
     * @param array    $urls
     * @param callable $e
     * @return \think\response\Html
     */
    private function sitemapXml(array $urls, callable $e)
    {
        $xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

        foreach ($urls as $url) {
            $xml .= '<url>' . "\n";
            $xml .= '<loc>' . $e($url['loc']) . '</loc>' . "\n";
            $xml .= '<lastmod>' . $e($url['lastmod']) . '</lastmod>' . "\n";
            $xml .= '<changefreq>weekly</changefreq>' . "\n";
            $xml .= '<priority>' . $e($url['priority']) . '</priority>' . "\n";
            $xml .= '</url>' . "\n";
        }

        $xml .= '</urlset>';

        return response($xml, 200, ['Content-Type' => 'application/xml; charset=utf-8']);
    }
}
