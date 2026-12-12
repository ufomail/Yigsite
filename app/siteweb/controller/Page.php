<?php
/**
 * 前台内页控制器（页面 / 案例 / 新闻 / 分类 / 详情）
 *
 * @author guangtui
 */

namespace app\siteweb\controller;

use data\model\SiteContent;
use data\model\SiteContentCategory;
use data\model\SitePage;
use think\facade\View;

class Page extends Base
{
    /**
     * 普通页面：按 slug 取本站点页面
     *
     * @param string $slug 路径标识
     * @return string
     */
    public function show(string $slug = '')
    {
        $slug = trim($slug);
        if ($slug === '') {
            $this->notFound('你访问的页面不存在或已下线');
        }

        $page = SitePage::where('site_id', $this->site->id)
            ->where('slug', $slug)
            ->where('status', 1)
            ->whereNull('delete_time')
            ->find();

        if (!$page) {
            $this->notFound('你访问的页面不存在或已下线');
        }

        return $this->renderPage($page);
    }

    /**
     * 通用频道页（2026-12-01）
     *
     * 频道清单、路径、标题全部来自 `app/sys/config/sitecontent.php`：
     * 新增一种内容类型，只要配置里有 `channel`，加一个一行方法与一条路由即可。
     *
     * 外壳（页头/页脚/侧栏）：若本站点有一个 `slug` 等于频道名的页面（如 `events`），
     * 就用它的区块 —— 让频道页也能被运营配置（2026-12-01，见 Base::channelShellId()）。
     *
     * @param int $type 内容类型（`cd_site_content.type`）
     * @return string
     */
    public function channel(int $type)
    {
        $channel = $this->channelOf($type);
        if ($channel === []) {
            $this->notFound('该频道暂未开通');
        }

        return $this->renderContentList(
            $type,
            (string) ($channel['title'] ?? $this->typeLabel($type)),
            (string) ($channel['subtitle'] ?? ''),
            (string) $channel['path']
        );
    }

    /**
     * 案例列表：/cases
     *
     * @return string
     */
    public function cases()
    {
        return $this->channel(1);
    }

    /**
     * 新闻频道：/news
     *
     * @return string
     */
    public function news()
    {
        return $this->channel(2);
    }

    // —— 2026-12-01 新增频道的显式入口（路由见 route/route.php）——
    // 为什么不用 TP 路由的默认参数：本项目 route.php 只有显式写法，
    // 一行方法 + 一条路由最不容易在后续重构里被静默改坏。

    /** 产品：/products */
    public function products()
    {
        return $this->channel(4);
    }

    /** 服务与方案：/services */
    public function services()
    {
        return $this->channel(5);
    }

    /** 活动与展会：/events */
    public function events()
    {
        return $this->channel(6);
    }

    /** 资料下载：/downloads */
    public function downloads()
    {
        return $this->channel(7);
    }

    /** 招聘岗位：/jobs */
    public function jobs()
    {
        return $this->channel(8);
    }

    /** 团队与专家：/team */
    public function team()
    {
        return $this->channel(9);
    }

    /** 公告通知：/notices */
    public function notices()
    {
        return $this->channel(10);
    }

    /**
     * 站内搜索：/search?q=关键词
     *
     * 范围：本站已发布内容（type 1/2/4~10；单页走 /p/{slug}，不进结果），
     * 匹配标题 / 摘要 / 正文；结果统一成「标题 + 类型 + 摘要 + 时间 + 链接」。
     * 搜索页 noindex：结果页没有独立收录价值，避免成为低质着陆页。
     *
     * @return string
     */
    public function search()
    {
        $keyword = trim((string) input('get.q', ''));
        // 去标签 + 截断：关键词只用于回显与 LIKE，不做 HTML 解析
        $keyword = mb_substr(strip_tags($keyword), 0, 50);

        // 单页（type=3）没有列表语义，不进搜索结果
        $types = array_values(array_filter(
            array_keys($this->contentTypes()),
            static fn (int $type): bool => $type !== 3
        ));

        $perPage = 12;
        $page    = max(1, (int) input('get.page', 1));
        $items   = [];
        $total   = 0;

        if ($keyword !== '') {
            // LIKE 通配符按字面转义：用户输入的 % _ 不当作通配符
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $keyword) . '%';

            $query = SiteContent::where('site_id', $this->site->id)
                ->whereIn('type', $types)
                ->where('status', 1)
                ->whereNull('delete_time')
                ->where(function ($sub) use ($like) {
                    $sub->whereLike('title', $like)
                        ->whereOr('summary', 'like', $like)
                        ->whereOr('body', 'like', $like);
                });

            $this->publishedOnly($query);

            $total = (clone $query)->count();
            $page  = min($page, max(1, (int) ceil($total / $perPage)));

            $rows  = $query->order('publish_at desc, id desc')->page($page, $perPage)->select()->toArray();
            $rows  = $this->attachCategoryNames($rows);
            $root  = $this->siteBase();

            $items = array_map(function (array $row) use ($root): array {
                return [
                    'title'      => (string) $row['title'],
                    'url'        => $root . '/c/' . $row['slug'] . $this->siteQuery(),
                    'summary'    => (string) $row['summary'],
                    'type_label' => $this->typeLabel((int) $row['type']),
                    'date'       => site_date($row['publish_at'] ?: $row['create_time']),
                ];
            }, $rows);
        }

        $vars = array_merge([
            'site'            => $this->site,
            'items'           => $items,
            'total'           => $total,
            'keyword'         => $keyword,
            'pager'           => $this->pager($total, $perPage, $page, '/search', '', 'q=' . urlencode($keyword)),
            'page_title'      => $keyword !== '' ? '搜索：' . $keyword : '站内搜索',
            'page_subtitle'   => $keyword !== ''
                ? '共找到 ' . $total . ' 条结果'
                : '输入关键词，搜索案例、新闻、产品与服务。',
            // 搜索页不进搜索引擎索引（canonical 仍指向 /search，避免参数页扩散）
            'noindex'         => true,
            'canonical'       => $this->canonicalUrl('/search'),
            'base'            => $this->siteBase(),
            'site_query'      => $this->siteQuery(),
            'css_url'         => $this->cssUrl('search'),
            'seo_title'       => $keyword !== '' ? '搜索：' . $keyword : '站内搜索',
            'seo_description' => (string) $this->site->seo_description,
            'seo_keywords'    => (string) ($this->site->seo_keywords ?? ''),
            'og_image'        => $this->contentOgImage(''),
            'og_url'          => $this->absoluteUrl(),
            'favicon'         => $this->faviconUrl(),
        ], $this->navContext());

        return $this->renderWithSkeleton(
            View::fetch('page/search', $vars),
            $vars,
            'search',
            $this->channelShellId('/search')
        );
    }

    /**
     * 分类页：/category/{slug}
     *
     * @param string $slug 分类标识
     * @return string
     */
    public function category(string $slug = '')
    {
        $slug = trim($slug);
        if ($slug === '') {
            $this->notFound('你访问的分类不存在或已下线');
        }

        $category = SiteContentCategory::where('site_id', $this->site->id)
            ->where('slug', $slug)
            ->where('status', 1)
            ->whereNull('delete_time')
            ->find();

        if (!$category) {
            $this->notFound('你访问的分类不存在或已下线');
        }

        // 该分类下所有内容（含子分类；按分类适用类型限定内容类型）
        $catType = (int) $category->content_type;
        // 0 = 全部类型（排除单页：单页走 /p/{slug}，不进频道列表）
        $types = $catType > 0
            ? [$catType]
            : array_values(array_filter(
                array_keys($this->contentTypes()),
                static fn (int $t): bool => $t !== 3
            ));

        // 分类所属频道的路径（产品分类回到 /products，而不是 /cases）
        $channelPath = $catType > 0 ? ($this->channelUrl($catType) ?: '/cases') : '/cases';

        $categoryIds = $this->categoryDescendantIds((int) $category->id);

        $perPage = 12;
        $page    = max(1, (int) input('get.page', 1));

        $baseQuery = SiteContent::where('site_id', $this->site->id)
            ->whereIn('category_id', $categoryIds)
            ->whereIn('type', $types)
            ->where('status', 1)
            ->whereNull('delete_time');

        $this->publishedOnly($baseQuery);

        $total = (clone $baseQuery)->count();
        $page  = min($page, max(1, (int) ceil($total / $perPage)));

        $items = $this->attachCategoryNames(
            $baseQuery->order('sortid asc, publish_at desc, id desc')->page($page, $perPage)->select()->toArray()
        );

        // 分类页封面走站点图片模板（2026-12-08；无模板时原样返回）
        $items = $this->applyImageTemplateToItems($items, $this->siteImageTemplate());

        $pager = $this->pager($total, $perPage, $page, $channelPath, (string) $category->slug);

        // 子分类（分类树第二层）
        $children = SiteContentCategory::where('site_id', $this->site->id)
            ->where('parent_id', (int) $category->id)
            ->where('status', 1)
            ->whereNull('delete_time')
            ->order('sortid asc, id asc')
            ->select()
            ->toArray();

        $children = array_map(function (array $child) use ($category, $channelPath) {
            $child['url'] = $this->categoryUrl($channelPath, (string) $child['slug']);
            $child['parent_slug'] = (string) $category->slug;

            return $child;
        }, $children);

        // 只传纯标题：骨架模板会统一拼 ` - {站点 seo_title}`，这里再拼一次会重复
        $seoTitle = trim((string) $category->seo_title);
        if ($seoTitle === '') {
            $seoTitle = (string) $category->name;
        }

        $seoDesc = trim((string) $category->seo_description);
        if ($seoDesc === '') {
            $seoDesc = (string) $this->site->seo_description;
        }

        $vars = array_merge([
            'site'             => $this->site,
            'items'            => $items,
            'pager'            => $pager,
            'categories'       => $this->categoryTree($channelPath, $catType),
            'children'         => $children,
            'current_category' => (string) $category->slug,
            'page_title'       => (string) $category->name,
            'page_subtitle'    => '',
            // 面包屑的频道级：跟随分类所属类型（新闻分类 → 新闻，不再一律写「案例」）
            'channel_name'     => $catType > 0 ? $this->typeLabel($catType) : '案例',
            'channel_path'     => $channelPath,
            // 规范地址：分类页用分类 slug（不带 ?page / ?category）
            'canonical'        => $this->canonicalUrl('/category/' . (string) $category->slug),
            'base'             => $this->siteBase(),
            'site_query'       => $this->siteQuery(),
            // 页面级自定义 CSS：分类页也要能命中 `page_slug=category` 的片段（2026-12-01 补）
            'css_url'          => $this->cssUrl('category'),
            // 分享卡片与图标：此前列表页没有这三件，分享到微信/推特是空白卡片
            'seo_keywords'     => (string) ($this->site->seo_keywords ?? ''),
            'og_image'         => $this->contentOgImage((string) ($items[0]['cover'] ?? '')),
            'og_url'           => $this->absoluteUrl(),
            'favicon'          => $this->faviconUrl(),
            'seo_title'        => $seoTitle,
            'seo_description'  => $seoDesc,
            'jsonld'           => $this->jsonLd([
                [
                    '@type' => 'CollectionPage',
                    'name'  => (string) $category->name,
                    'url'   => rtrim((string) request()->domain(), '/') . '/category/' . $category->slug,
                ],
            ]),
        ], $this->navContext());

        // 分类页走与 /p/* 同一套骨架（2026-12-01）
        // 外壳跟随它所属的频道页（如 /category/auto 归属 /products ⇒ 用 slug=products 的页面外壳）
        // Banner 区（2026-12-03）：本页/外壳页 → 频道列表默认 → 站点默认，第一个非空生效
        $shellId = $this->channelShellId($channelPath);
        $vars['banner_html'] = $this->bannerHtmlInherited($shellId, 'channel');

        return $this->renderWithSkeleton(
            View::fetch('page/cases', $vars),
            $vars,
            'category',
            $shellId,
            'channel'
        );
    }

    /**
     * 内容详情：/c/{slug}（带相关推荐）
     *
     * 2026-12-01 版式统一（第二批）：详情页不再自带整页 `<head>/<header>/<footer>`，
     * 改为「骨架 + 正文片段」，与 `/cases`、`/p/*` 同源。
     * 此前详情页页脚写死一行版权，「页面编排 → 导航菜单」里维护的页脚菜单
     * （`footer-links` 区块）在这一页整块消失 —— 首页/列表页有页脚菜单、点进详情就没了。
     * 改走骨架后 header/footer 取首页区块，全站一致。
     *
     * @param string $slug 内容路径标识
     * @return string
     */
    public function detail(string $slug = '')
    {
        $slug = trim($slug);
        if ($slug === '') {
            $this->notFound('你访问的内容不存在或已下线');
        }

        // 2026-12-02 预览：先按 slug 取（不限制状态），再由签名决定是否放行草稿/未到点内容。
        // 不能沿用 `where('status',1) + publishedOnly`：那样草稿根本查不出来，预览无从谈起。
        $content = SiteContent::where('site_id', $this->site->id)
            ->where('slug', $slug)
            ->whereNull('delete_time')
            ->find();

        if (!$content) {
            $this->notFound('你访问的内容不存在或已下线');
        }

        $previewToken = trim((string) input('get.preview', ''));
        $isPreview    = $previewToken !== '' && $this->verifyPreviewToken((int) $content->id, $previewToken);

        if (!$isPreview) {
            $publishAt = (string) ($content->publish_at ?? '');
            $notYet    = $publishAt !== '' && $publishAt !== '0000-00-00 00:00:00' && strtotime($publishAt) > time();
            if ((int) $content->status !== 1 || $notYet) {
                $this->notFound('你访问的内容不存在或已下线');
            }
        }

        // 分类名：以分类表为准，旧文本兜底
        $categoryName = (string) $content->category;
        if ((int) $content->category_id > 0) {
            $category = SiteContentCategory::find((int) $content->category_id);
            if ($category) {
                $categoryName = (string) $category->name;
            }
        }
        $content->category_name = $categoryName;

        // 发布时间统一格式化（publish_at 是 datetime，create_time 是时间戳）
        $publish = (string) ($content->publish_at ?? '');
        $ts = ($publish !== '' && $publish !== '0000-00-00 00:00:00') ? (int) strtotime($publish) : 0;
        if (!$ts) {
            $ts = (int) ($content->create_time ?? time());
        }
        $content->publish_date = $ts ? date('Y-m-d', $ts) : '';

        // 更新时间归一（2026-12-12 修复 `dateModified` 输出 1970）：
        // `update_time` 在模型侧是 `Y-m-d H:i:s` 字符串，此前 `(int)` 强转只会取到年份（如 2026），
        // 拼成 epoch+2026 秒 = 1970-01-01T08:33:46+08:00 —— 等于向 AI 声明"本条更新于 1970 年"。
        // 口径：数字直接用；字符串日期走 strtotime；空 / 0 / `0000-00-00` 回退发布时间，
        // 再兜底创建时间与当前时间。**禁止再用 (int) 强转字符串日期。**
        $modifiedTs  = 0;
        $rawModified = $content->update_time ?? null;
        if (is_numeric($rawModified)) {
            $modifiedTs = (int) $rawModified;
        } elseif (is_string($rawModified)) {
            $modifiedTs = (int) strtotime($rawModified);
        }
        if ($modifiedTs <= 0) {
            $modifiedTs = $ts > 0 ? $ts : (int) ($content->create_time ?? time());
        }
        if ($modifiedTs <= 0) {
            $modifiedTs = time();
        }

        // 面包屑的「频道级」：按内容类型决定（2026-12-01 修）
        // 此前模板与 JSON-LD 都把这一级写死成「案例 / /cases」，新闻详情页也显示「案例」。
        // 单页（type=3）没有频道页，两级面包屑（首页 / 详情）即可。
        // 面包屑的「频道级」：来自 sitecontent 配置（2026-12-01）
        // 新增内容类型只要有 channel，面包屑自动跟随，不必再改这里。
        $channel     = $this->channelOf((int) $content->type);
        $channelName = (string) ($channel['name'] ?? '');
        $channelPath = (string) ($channel['path'] ?? '');

        // 相关推荐的区块标题同样跟随类型：案例→「相关案例」、新闻→「相关新闻」、
        // 产品→「相关产品」，无频道的单页→「相关内容」。
        // 此前模板把标题写死成「相关案例」，新闻详情的推荐位也显示「相关案例」（2026-12-01 修）。
        $relatedTitle = $channelName !== '' ? '相关' . $channelName : '相关内容';

        $relatedQuery = SiteContent::where('site_id', $this->site->id)
            ->where('type', (int) $content->type)
            ->where('id', '<>', (int) $content->id)
            ->where('status', 1)
            ->whereNull('delete_time');

        $this->publishedOnly($relatedQuery);

        $related = $relatedQuery
            ->order('sortid asc, publish_at desc, id desc')
            ->limit(3)
            ->select()
            ->toArray();

        // 图片显示模板（2026-12-08）：详情封面与相关推荐封面走站点默认模板。
        // 库里仍存原图，这里只改本次渲染用的值；contentOgImage 对已套版地址幂等。
        $imageTpl = $this->siteImageTemplate();
        if ($imageTpl !== '') {
            $content->cover = $this->imageTemplateUrl((string) $content->cover, $imageTpl);
            $related        = $this->applyImageTemplateToItems($related, $imageTpl);
        }

        // 面包屑（页面 + JSON-LD 同源）：有频道才加第二级，单页只有「首页 / 详情」
        $domain = rtrim((string) request()->domain(), '/');
        $crumbs = [
            ['@type' => 'ListItem', 'position' => 1, 'name' => '首页', 'item' => $domain . '/'],
        ];
        if ($channelName !== '') {
            $crumbs[] = [
                '@type'    => 'ListItem',
                'position' => count($crumbs) + 1,
                'name'     => $channelName,
                'item'     => $domain . $channelPath,
            ];
        }
        $crumbs[] = [
            '@type'    => 'ListItem',
            'position' => count($crumbs) + 1,
            'name'     => (string) $content->title,
        ];

        // 详情页模板变量：全部喂给「骨架 + 正文片段」两处
        // （片段读 content/related/channel_*，骨架读 seo_*/og_*/css_url/jsonld）
        $vars = [
            'site'         => $this->site,
            'content'      => $content,
            'related'      => $this->attachCategoryNames($related),
            // 相关推荐标题（模板不再写死「相关案例」）
            'related_title' => $relatedTitle,
            'base'         => $this->siteBase(),
            'site_query'   => $this->siteQuery(),
            // 面包屑的频道级（案例 / 新闻 / 空=单页）
            'channel_name' => $channelName,
            'channel_path' => $channelPath,
            // 规范地址：详情页用 /c/{slug}
            'canonical'    => $this->canonicalUrl('/c/' . (string) $content->slug),
            // 结构化分享：详情页是 article，带发布时间
            'og_type'      => 'article',
            'article_time' => date('c', $ts),
            // 页面级自定义 CSS：详情页用 `detail` 做 slug（内容 slug 太多，不做逐条 CSS）
            'css_url'    => $this->cssUrl('detail'),
            // 分享卡片与图标（2026-12-01 补）：详情页取本文封面
            'seo_keywords' => (string) ($content->category_name ?: $this->site->seo_keywords),
            // 摘要进 meta description（走骨架后由骨架输出，此前是模板里直接写 $content['summary']）
            'seo_description' => (string) ($content->summary ?: $this->site->seo_description),
            'og_image'   => $this->contentOgImage((string) $content->cover),
            'og_url'     => $this->absoluteUrl(),
            'favicon'    => $this->faviconUrl(),
            'seo_title'  => (string) ($content->title ?: ''),
            'jsonld'     => $this->jsonLd([
                [
                    '@type'         => 'Article',
                    'headline'      => (string) $content->title,
                    'description'   => (string) $content->summary,
                    'datePublished' => date('c', $ts),
                    'dateModified'  => date('c', $modifiedTs),
                    // 2026-12-02 改：有署名就用 Person（E-E-A-T 与 AI 引用都偏好具体作者），
                    // 没有署名才退回 Organization —— 别让"作者=公司"这种空泛信号占位。
                    'author'        => trim((string) ($content->author ?? '')) !== ''
                        ? ['@type' => 'Person', 'name' => trim((string) $content->author)]
                        : ['@type' => 'Organization', 'name' => (string) $this->site->name],
                    'publisher'     => ['@type' => 'Organization', 'name' => (string) $this->site->name],
                ],
                [
                    '@type'           => 'BreadcrumbList',
                    'itemListElement' => $crumbs,
                ],
            ]),
        ];

        // 与 /p/*、/cases 同一套骨架。外壳按**所属频道**取（2026-12-01）：
        // 案例详情用 `slug=cases` 的页面、新闻详情用 `slug=news` 的页面 —— 这样「案例详情放客户评价侧栏、
        // 新闻详情放订阅侧栏」用已有的 aside 就能表达，不需要给每种内容类型各建一套外壳（矩阵会爆炸）。
        // 单页（type=3，无频道）与"频道页没建外壳"两种情况，`channelShellId('')` 返回 0 → 继承链从用途默认页开始。
        // Banner 区（2026-12-03）：本频道外壳 → 详情页默认 → 站点默认；渲染在文章标题区之上，不替代标题。
        $shellId = $this->channelShellId($channelPath);
        $vars['banner_html'] = $this->bannerHtmlInherited($shellId, 'detail');

        return $this->renderWithSkeleton(
            View::fetch('page/detail', $vars),
            $vars,
            'detail',
            $shellId,
            'detail'
        );
    }

    /**
     * 通用内容列表（案例 / 新闻共用）
     *
     * @param int    $type     1=案例 2=新闻
     * @param string $title    默认标题
     * @param string $subtitle 默认副标题
     * @param string $path     列表路径（用于分类链接与 JSON-LD）
     * @return string|\think\Response 分类与频道不符时返回重定向响应（2026-12-12）
     */
    protected function renderContentList(int $type, string $title, string $subtitle, string $path)
    {
        $categories = $this->categoryTree($path, $type);
        $current    = trim((string) input('get.category'));

        $query = SiteContent::where('site_id', $this->site->id)
            ->where('type', $type)
            ->where('status', 1)
            ->whereNull('delete_time');

        $this->publishedOnly($query);

        $currentName = '';
        if ($current !== '') {
            $cat = SiteContentCategory::where('site_id', $this->site->id)
                ->where('slug', $current)
                ->whereNull('delete_time')
                ->find();
            if ($cat) {
                // 分类绑定到别的内容类型时，跳到它所属的频道（2026-12-12）：
                // 例 /cases?category=news —— 新闻分类不会出现在案例频道的 tab 里，
                // 直连旧链时若不跳转，会因为「类型对不上」静默渲染成空列表（对 SEO 是软 404）。
                $catType = (int) $cat->content_type;
                if ($catType > 0 && $catType !== $type) {
                    $target = $this->channelUrl($catType);
                    if ($target !== '' && rtrim($target, '/') !== rtrim($path, '/')) {
                        // 带上调试模式的 ?site=code（生产为空串）；不补的话本地多站共用域名会跳到默认站
                        return redirect(
                            $target . '?category=' . urlencode((string) $cat->slug)
                            . str_replace('?', '&', $this->siteQuery())
                        );
                    }
                }
                $query->whereIn('category_id', $this->categoryDescendantIds((int) $cat->id));
                $currentName = (string) $cat->name;
            }
        }

        $perPage = 12;
        $page    = max(1, (int) input('get.page', 1));
        $total   = (clone $query)->count();
        $page    = min($page, max(1, (int) ceil($total / $perPage)));

        $items = $this->attachCategoryNames(
            $query->order('sortid asc, publish_at desc, id desc')->page($page, $perPage)->select()->toArray()
        );

        // 列表封面走站点图片模板（2026-12-08；无模板时原样返回）
        $items = $this->applyImageTemplateToItems($items, $this->siteImageTemplate());

        $pager = $this->pager($total, $perPage, $page, $path, $current);

        $pageTitle = $currentName !== '' ? $currentName : $title;

        // 列表页 SEO 标题（2026-12-03）：外壳页面（slug=频道名）配了 seo_title 时优先。
        // 目的：站点可把系统频道名「产品中心 / 成功案例 / 新闻动态」改成自己的导航名
        // （「产品 / 案例 / 推荐」），而不必改全局 sitecontent 配置、不影响其他站点。
        $shellId = $this->channelShellId($path);
        $shellSeoTitle = '';
        if ($shellId > 0) {
            $shellPage = SitePage::find($shellId);
            if ($shellPage) {
                $shellSeoTitle = trim((string) $shellPage->seo_title);
                // 外壳页标题若已带站点名（如「成功案例｜点仓WMS」），骨架还会再拼一次，
                // 这里去掉后缀，避免「成功案例｜点仓WMS - 点仓WMS」重复。
                $siteName = trim((string) $this->site->seo_title);
                if ($siteName !== '' && $shellSeoTitle !== '') {
                    foreach ([' - ' . $siteName, '｜' . $siteName, '|' . $siteName, ' -' . $siteName] as $suffix) {
                        if (str_contains($shellSeoTitle, $suffix)) {
                            $shellSeoTitle = trim(str_replace($suffix, '', $shellSeoTitle));
                            break;
                        }
                    }
                }
            }
        }

        $vars = array_merge([
            'site'             => $this->site,
            'items'            => $items,
            'pager'            => $pager,
            'categories'       => $categories,
            'children'         => [],
            'current_category' => $current,
            'page_title'       => $pageTitle,
            'page_subtitle'    => $subtitle,
            // 面包屑的频道级：取 channel.name（比 label 更适合面包屑，如「服务与方案」→「服务」）
            'channel_name'     => (string) ($this->channelOf($type)['name'] ?? $this->typeLabel($type)),
            'channel_path'     => $path,
            // 规范地址：列表页取频道路径，分页/筛选参数不进 canonical
            'canonical'        => $this->canonicalUrl($path),
            'base'             => $this->siteBase(),
            'site_query'       => $this->siteQuery(),
            // 页面级自定义 CSS：/cases 与 /news 各用路径名做 slug，便于按频道写片段
            'css_url'          => $this->cssUrl(trim($path, '/')),
            // 分享卡片与图标（2026-12-01 补）：列表页取首条内容的封面
            'seo_keywords'     => (string) ($this->site->seo_keywords ?? ''),
            'og_image'         => $this->contentOgImage((string) ($items[0]['cover'] ?? '')),
            'og_url'           => $this->absoluteUrl(),
            'favicon'          => $this->faviconUrl(),
            // 只传纯标题：骨架模板统一拼 ` - {站点 seo_title}`（2026-12-01 走骨架后由骨架负责）
            // 外壳页面有 seo_title 时用它（见上方 2026-12-03 注释）
            'seo_title'        => $shellSeoTitle !== '' ? $shellSeoTitle : $pageTitle,
            'seo_description'  => (string) $this->site->seo_description,
            // 空频道页不进搜索引擎索引（2026-12-12）：整站只开了少量内容类型时，
            // 其余频道会渲染成「暂无内容」的空壳页——200 但无价值，收录会拉低站点质量。
            'noindex'          => $total === 0,
            'jsonld'           => $this->jsonLd([
                [
                    '@type' => 'CollectionPage',
                    'name'  => $pageTitle,
                    'url'   => rtrim((string) request()->domain(), '/') . $path,
                ],
                [
                    '@type'           => 'ItemList',
                    'itemListElement' => array_map(static function ($item, $index) {
                        return [
                            '@type'    => 'ListItem',
                            'position' => $index + 1,
                            'url'      => rtrim((string) request()->domain(), '/') . '/c/' . $item['slug'],
                            'name'     => (string) $item['title'],
                        ];
                    }, $items, array_keys($items)),
                ],
            ]),
        ], $this->navContext());

        // 列表页走与 /p/* 同一套骨架（2026-12-01）：header/footer 取继承链（外壳页 → 频道默认 → 站点默认），main 是本片段。
        // Banner 区（2026-12-03）：第一个非空的来源生效；全都没配则模板回退到自动标题条。
        // $shellId 已在标题段取过（2026-12-03），这里复用。
        $vars['banner_html'] = $this->bannerHtmlInherited($shellId, 'channel');

        return $this->renderWithSkeleton(
            View::fetch('page/cases', $vars),
            $vars,
            trim($path, '/'),
            $shellId,
            'channel'
        );
    }

    /**
     * 分类树（两级）：一级项带 children 与 url
     *
     * @param string $path 列表路径
     * @return array
     */
    protected function categoryTree(string $path, int $type = 0): array
    {
        $query = SiteContentCategory::where('site_id', $this->site->id)
            ->where('status', 1)
            ->whereNull('delete_time');

        // 按适用类型过滤：0=全部，1=案例，2=新闻（分类自身 0=通用，两边都显示）
        if ($type > 0) {
            $query->whereIn('content_type', [0, $type]);
        }

        $rows = $query->order('sortid asc, id asc')->select()->toArray();

        if ($rows === []) {
            return [];
        }

        $map = [];
        foreach ($rows as $row) {
            $row['url'] = $this->categoryUrl($path, (string) $row['slug']);
            $row['children'] = [];
            $map[(int) $row['id']] = $row;
        }

        // 先按父级归组，再递归挂载（PHP 数组按值传递，不能"先入树后改"）
        $children = [];
        $roots    = [];
        foreach ($map as $id => $row) {
            $pid = (int) $row['parent_id'];
            if ($pid > 0 && isset($map[$pid])) {
                $children[$pid][] = $row;
            } else {
                $roots[] = $row;
            }
        }

        $build = function (array $row) use (&$build, $children): array {
            $row['children'] = $children[(int) $row['id']] ?? [];
            foreach ($row['children'] as $k => $child) {
                $row['children'][$k] = $build($child);
            }

            return $row;
        };

        return array_map($build, $roots);
    }

    /**
     * 分类链接（带调试参数）
     *
     * @param string $path 列表路径
     * @param string $slug 分类标识
     * @return string
     */
    protected function categoryUrl(string $path, string $slug): string
    {
        $base = $this->siteBase();
        $q    = $this->siteQuery();
        $url  = $base . $path . '?category=' . urlencode($slug);
        if ($q !== '') {
            $url .= '&' . ltrim($q, '?');
        }

        return $url;
    }

    /**
     * 分页数据：保留 category 与调试参数
     *
     * @param int    $total    总条数
     * @param int    $perPage  每页条数
     * @param int    $current  当前页
     * @param string $path     列表路径
     * @param string $category 当前分类 slug
     * @param string $extra    额外查询串（如 `q=关键词`，搜索页分页用）
     * @return array
     */
    protected function pager(int $total, int $perPage, int $current, string $path, string $category = '', string $extra = ''): array
    {
        $pages   = max(1, (int) ceil($total / max(1, $perPage)));
        $current = min(max(1, $current), $pages);
        $base    = $this->siteBase();
        $q       = $this->siteQuery();

        $link = static function (int $p) use ($base, $path, $category, $extra, $q): string {
            $url = $base . $path . '?page=' . $p;
            if ($category !== '') {
                $url .= '&category=' . urlencode($category);
            }
            if ($extra !== '') {
                $url .= '&' . ltrim($extra, '&');
            }
            if ($q !== '') {
                $url .= '&' . ltrim($q, '?');
            }

            return $url;
        };

        $items = [];
        for ($i = 1; $i <= $pages; $i++) {
            // 页数多时只保留首尾与当前页附近
            if ($pages > 7 && $i > 2 && $i < $pages - 1 && abs($i - $current) > 1) {
                continue;
            }
            $items[] = ['page' => $i, 'url' => $link($i), 'active' => $i === $current];
        }

        return [
            'total'    => $total,
            'per_page' => $perPage,
            'page'     => $current,
            'pages'    => $pages,
            'prev'     => $current > 1 ? $link($current - 1) : '',
            'next'     => $current < $pages ? $link($current + 1) : '',
            'items'    => $items,
        ];
    }

    /**
     * 列表/详情页的分享图：内容封面优先 → 站点 logo → 内置兜底图
     *
     * 骨架页走 `Base::ogImage($pageId)`（按页面 main 区区块推导），但列表/详情页没有
     * 对应的 `site_page` 记录，只能按内容封面推导；安全校验复用 `isSafeAssetUrl()`，
     * 防止脏值（`javascript:` / `data:`）混进 `og:image`。
     *
     * @param string $cover 内容封面（可能为空）
     * @return string 绝对地址
     */
    protected function contentOgImage(string $cover): string
    {
        $cover = trim($cover);
        if ($cover !== '' && $this->isSafeAssetUrl($cover)) {
            // 2026-12-08：分享图同样走站点图片模板（爬虫拿到的是绝对地址）
            return $this->absoluteUrl($this->imageTemplateUrl($cover, $this->siteImageTemplate()));
        }

        // page_id=0 查不到区块，等价于"按站点 logo / 兜底图推导"
        return $this->ogImage(0);
    }

    /**
     * 调试模式下的 ?site=code 后缀（生产为空串）
     *
     * @return string
     */
    protected function siteQuery(): string
    {
        return app()->isDebug() && input('get.site')
            ? '?site=' . urlencode((string) input('get.site'))
            : '';
    }
}
