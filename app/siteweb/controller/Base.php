<?php
/**
 * 前台页面渲染基类
 * ============================================================================
 * 职责：
 *   ① 持有当前站点与页面上下文；
 *   ② 把 `site_block` 树按区域渲染成 HTML（服务端组件模式）；
 *   ③ 统一注入 SEO/站点变量，供骨架模板使用。
 *
 * 为什么用「控制器里预渲染区块」而不是模板里动态 include：
 *   ThinkPHP 模板的 include 文件名必须是字面量，无法按 `block_type` 动态选。
 *   预渲染后模板只输出 `{$region_main|raw}`，区块类型与模板名解耦。
 *
 * @author guangtui
 */

namespace app\siteweb\controller;

use base\image\ViewerService;
use data\model\ImageTemplate;
use data\model\SiteBlock;
use data\model\SiteBlockPlacement;
use data\model\SiteContent;
use data\model\SiteContentCategory;
use data\model\SiteCss;
use data\model\SiteDomain;
use data\model\SiteJs;
use data\model\SiteMenu;
use data\model\SitePage;
use think\exception\HttpResponseException;
use think\facade\View;

class Base
{
    /** @var \data\model\Site 当前站点 */
    protected $site;

    /** @var SitePage|null 当前页面 */
    protected $page;

    /** @var array 区域键（与骨架模板的 block 名一一对应） */
    protected const REGIONS = ['header', 'main', 'aside-left', 'aside-right', 'footer'];

    /**
     * 自动翻译脚本默认地址（translate.js 官方 CDN）
     *
     * 生产建议：把 translate.js 下载到本站 `/static/site/js/translate.js` 后在站点
     * `extra.translate.script` 里改成本站路径，避免第三方 CDN 波动导致整页多语言不可用。
     */
    protected const TRANSLATE_SCRIPT = 'https://res.wang.market/translate/translate.js';

    /** @var array FAQ 区块收集（用于 FAQPage 结构化数据） */
    protected array $faqItems = [];

    /**
     * 动效契约缓存（`app/sys/config/sysblockmotion.php`，请求内只读一次）
     *
     * 用 static：同一请求要渲染几十个区块，每个都 file_get_contents 没必要。
     *
     * @var array|null
     */
    private static ?array $motionContractCache = null;

    /**
     * 本次渲染是否「跟随主题」（页面与站点都没显式指定骨架）
     *
     * 只有跟随主题时才套用主题的**区块排列顺序**；运营显式选了骨架
     * ⇒ 尊重运营自己的 sortid，主题不插手（2026-12-01）。
     *
     * @var bool
     */
    protected bool $followsTheme = false;

    public function __construct()
    {
        $this->site = app('site');

        // 到期停服（2026-12-02）：expire_at 次日起前台统一返回 404。
        // 不输出"已到期/请续费"——那等于把客户欠费状态公开给访客；后台/续费提醒走 admin。
        $expire = trim((string) ($this->site->expire_at ?? ''));
        if ($expire !== '' && $expire !== '0000-00-00 00:00:00') {
            $ts = strtotime($expire);
            if ($ts !== false && $ts < strtotime('today')) {
                throw new HttpResponseException(response(self::expiredHtml(), 404));
            }
        }

        // 站点统计脚本（cd_site.extra.analytics）：所有骨架都 include layout/meta，
        // 在这里 assign 一次即可覆盖全部渲染入口（renderPage / renderWithSkeleton / 列表 / 详情）。
        // 2026-12-02：放在 fetch 的 vars 里只能覆盖部分入口，实测首页拿不到（走了 View::fetch 直传）。
        View::assign('analytics_html', $this->analyticsHtml());
    }

    /**
     * 到期站的 404 页（最小 HTML，不依赖主题与区块）
     */
    private static function expiredHtml(): string
    {
        return '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>404 Not Found</title></head>'
            . '<body style="margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;'
            . 'background:#f6f8fb;color:#334155;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',sans-serif">'
            . '<div style="text-align:center;padding:24px"><p style="font-size:64px;font-weight:800;margin:0;color:#cbd5e1">404</p>'
            . '<p style="margin:12px 0 0;font-size:15px">页面不存在或已下线</p></div></body></html>';
    }

    /**
     * 用骨架渲染「非页面」内容（列表页 / 频道页）
     *
     * ## 为什么需要
     *
     * `/cases`、`/news`、`/category/{slug}` 在 `cd_site_page` 里**没有记录**（虚拟路由），
     * 此前各自手写完整的 `<head>/<header>/<footer>`，于是同站出现两套版式：
     * `/p/*` 跟随主题骨架，列表页写死单栏 —— 换主题时只有一半页面变。
     *
     * 本方法把列表页正文塞进与 `/p/*` 同一套骨架：
     *   · **骨架**：`resolveLayout()` 同一套优先级（页面/站点为 default ⇒ 跟随主题）；
     *   · **header/footer 区域**：取**首页**的区块 —— 导航与页脚本来就该全站一致，
     *     运营只在首页维护一份，列表页自动复用；
     *   · **main**：调用方传入的 HTML（列表 + 分页）。
     *
     * ## 2026-12-01 两处修正（用户实测反馈）
     *
     * 1. **不再复制首页的侧栏**：此前 `foreach` 把 `aside-left/aside-right` 也一起复制，
     *    而首页侧栏常放「常见问题/富文本」这类**页面内容** —— 于是每个频道页都莫名其妙
     *    冒出首页侧栏内容（`/events` 实测：页面上多出「常见问题」「富文本」两个区块）。
     *    侧栏只在**该页面自己有外壳记录**时才渲染（见 `$shellPageId`）。
     * 2. **支持"同名页面接管外壳"**：频道页（`/events`、`/cases`…）本身没有 `site_page` 记录，
     *    于是无法配置自己的页头/页脚/侧栏。现在运营在「页面管理」建一个 `slug` 等于频道名的
     *    页面（如 `events`），它的 header/footer/侧栏就用于该频道页；main 仍是列表片段
     *    （分类筛选与分页不受影响）。
     *
     * ## 2026-12-03 三层继承
     *
     * 页头/页脚/Banner 不再只有"外壳页 → 首页"两种来源，改为
     * **本页/外壳页 → 用途默认页（channel/detail/page）→ 站点默认页（未设 = 首页）**。
     * 每个区域独立判断、第一个非空生效；页面可在编排面板勾「不继承上级」显式断开。
     * `main` / `aside-*` 不参与继承（页面自有内容，见 `INHERIT_REGIONS` 注释）。
     *
     * header/footer 为空时骨架照常渲染（只是没有页头页脚），不会 500。
     *
     * @param string $mainHtml    正文 HTML（不含 `<main>`，骨架已有）
     * @param array  $vars        模板变量（覆盖默认值，如 seo_title / jsonld / css_url）
     * @param string $slug        伪页面标识（仅用于调试与页脚），可为空
     * @param int    $shellPageId 外壳页面主键（0=没有外壳页，页头/页脚直接按继承链取默认页）
     * @param string $typeScope   页面类型（channel / detail / page；空=不套类型默认页）
     * @return string
     */
    protected function renderWithSkeleton(string $mainHtml, array $vars = [], string $slug = '', int $shellPageId = 0, string $typeScope = ''): string
    {
        // 伪页面：没有 site_page 记录，layout_key 视为 default（⇒ 跟随主题）
        $fake = new SitePage();
        $fake->layout_key = '';
        $fake->slug       = $slug;
        $fake->title      = (string) ($vars['seo_title'] ?? '');
        $this->page       = $fake;

        $layout = $this->resolveLayout($fake);

        // 外壳页面：同名频道页记录（可有可无）
        $shell   = $shellPageId > 0 ? SitePage::find($shellPageId) : null;
        $shellId = $shell ? (int) $shell->id : 0;

        // 页头/页脚：三层继承 —— 外壳页 → 用途默认页 → 站点默认页（未设站点默认时 = 首页，
        // 与 2026-12-01 的"取首页导航/页脚"完全兼容）。空区域不再单独判一次首页，逻辑收口成一条。
        $regions = ['header' => '', 'aside-left' => '', 'aside-right' => '', 'footer' => ''];
        $regions['header'] = $this->renderRegionInherited($shellId, 'header', $typeScope);
        $regions['footer'] = $this->renderRegionInherited($shellId, 'footer', $typeScope);

        // 侧栏属"页面内容"，只取外壳页自己的，不跟着默认页跑
        // （2026-12-01 修：曾把首页侧栏复制到所有频道页，导致每页冒出「常见问题/富文本」）
        if ($shellId > 0) {
            $regions['aside-left']  = $this->renderRegion($shellId, 'aside-left');
            $regions['aside-right'] = $this->renderRegion($shellId, 'aside-right');
        }
        return View::fetch('layout/' . $layout, array_merge([
            'site'            => $this->site,
            'page'            => $fake,
            'region_header'   => $regions['header'],
            'region_main'     => $mainHtml,
            'region_aside_left'  => $regions['aside-left'],
            'region_aside_right' => $regions['aside-right'],
            // 兼容位：自定义骨架若仍只写 `{$region_aside}`，拿到的是两者拼接（2026-12-01 之前的契约）
            'region_aside'    => $regions['aside-left'] . $regions['aside-right'],
            'region_footer'   => $regions['footer'],
            'theme_classes'   => $this->themeClasses(),
            'theme_css_url'   => $this->themeCssUrl(),
            'theme_layout'    => $this->themeLayout(),
            'base'            => $this->siteBase(),
            'site_query'      => app()->isDebug() && input('get.site')
                ? '?site=' . urlencode((string) input('get.site'))
                : '',
            'seo_title'       => '',
            'seo_keywords'    => '',
            'seo_description' => '',
            'jsonld'          => '',
            'css_url'         => '',
            'js_url'          => $this->jsUrl((string) $fake->slug),
            'canonical'       => '',
            'rss_url'         => $this->canonicalUrl('/rss.xml'),
            'og_image'        => '',
            'og_url'          => '',
            'favicon'         => '',
            // 站点统计脚本（cd_site.extra.analytics，未配置则空串）
            'analytics_html'  => $this->analyticsHtml(),
            // 自动翻译（cd_site.extra.translate，未启用则空数组）
            'translate'       => $this->translateConfig(),
        ], $vars));
    }

    /**
     * 频道页的「外壳页面」（同名页面接管，2026-12-01）
     *
     * ## 约定
     *
     * 频道页（`/events`、`/cases`、`/products`…）是虚拟路由，本身没有 `site_page` 记录，
     * 所以以前**无法**给它们配自己的页头/页脚/侧栏，只能吃首页那份。
     *
     * 现在：运营在「页面管理」建一个 `slug` 等于**频道名**的页面（如 `events`），
     * 它的 header / footer / aside 区块就用于该频道页；main 仍是活动列表片段
     * （分类筛选与分页不受影响）。没建则回落首页的导航/页脚。
     *
     * ## 为什么用 slug 而不是新加一列
     *
     * `slug` 本来就唯一（`(site_id, slug)`），且"同名"是最直观的心智：
     * `/p/events` 与 `/events` 用同一份页面记录，一个配外壳、一个配正文，不会各配一套。
     * 加 `is_channel` 之类的列属于 DDL，收益不抵成本。
     *
     * @param string $channelPath 频道路径（如 `/events`；允许带尾斜杠）
     * @return int 页面主键；0 = 没有外壳页面（回落首页导航/页脚）
     */
    protected function channelShellId(string $channelPath): int
    {
        $slug = trim($channelPath, '/');
        if ($slug === '') {
            return 0;
        }

        $page = SitePage::where('site_id', $this->site->id)
            ->where('slug', $slug)
            ->where('status', 1)
            ->whereNull('delete_time')
            ->find();

        return $page ? (int) $page->id : 0;
    }

    // =====================================================================
    // 三层继承：本页设置 → 用途默认页 → 站点默认页（2026-12-03）
    // =====================================================================

    /**
     * 可继承上级默认的区域（页面外壳类）
     *
     * 只有这三个：页头 / Banner / 页脚属于"页面框架"，全站统一是常态。
     *   · `main` 是页面自有内容 —— 继承站点默认 main 会让一个空页面突然出现整页首页内容；
     *   · `aside-*` 属于页面内容性质 —— 2026-12-01 已明确不复制首页侧栏（否则每个频道页
     *     都会冒出首页的「常见问题/富文本」）。
     */
    protected const INHERIT_REGIONS = ['header', 'banner', 'footer'];

    /** 页面「默认用途」枚举（与 `cd_field default_scope` 的选项同源，改枚举两处必须同步） */
    protected const DEFAULT_SCOPES = ['site', 'channel', 'detail', 'page'];

    /** @var array<string,int> 本请求内的默认来源页缓存（scope/`__home` => page_id，0=没有） */
    protected array $defaultPageIds = [];

    /** @var array<int,array> 本请求内的页面行缓存（取 inherit_off / default_scope 用） */
    protected array $pageRowCache = [];

    /** @var array<string,array<int,array>> 放置关系请求内缓存（键 = `pageId|region`，2026-12-03） */
    private array $placedBlocksCache = [];

    /** @var string|null 前台 base 的请求内缓存（避免每个链接都查一次域名绑定） */
    private $siteBaseCache = null;

    /**
     * 前台站内链接的 base（多应用前缀）
     *
     * 本地/子目录部署：返回 `request()->root()`（如 `/siteweb`），多站调试靠它拼前缀；
     * 正式域名：线上 nginx 把 `/p/...` 内转到 `?s=/siteweb/p/...`，框架算出的 root 是
     * `/siteweb`，但浏览器地址是根路径。这里按 Host 是否命中 `cd_site_domain` 判定
     * “域名访问”，命中则返回空串 —— 否则列表/详情/分页/资源 URL 在源码里全带 `/siteweb`。
     *
     * @return string 带前导 `/` 的前缀，或空串
     */
    protected function siteBase(): string
    {
        if ($this->siteBaseCache !== null) {
            return $this->siteBaseCache;
        }

        $root = (string) request()->root();
        if ($root === '' || $root === '/') {
            return $this->siteBaseCache = '';
        }

        $host = strtolower(trim((string) request()->host(true)));

        // 本机调试：localhost / 127.0.0.1 / *.localhost 保留 /siteweb 前缀
        if ($host === '' || $host === 'localhost' || $host === '127.0.0.1' || $host === '::1'
            || str_ends_with($host, '.localhost')) {
            return $this->siteBaseCache = $root;
        }

        // 正式域名：精确绑定或泛解析命中，说明是域名访问，站内链接用根路径
        $bound = SiteDomain::where('domain', $host)
            ->where('status', 1)
            ->whereNull('delete_time')
            ->count();

        if (!$bound && str_contains($host, '.')) {
            $labels = explode('.', $host);
            for ($i = 1, $n = count($labels); $i < $n; $i++) {
                $wildcard = '*.' . implode('.', array_slice($labels, $i));
                $bound = SiteDomain::where('domain', $wildcard)
                    ->where('status', 1)
                    ->whereNull('delete_time')
                    ->count();
                if ($bound) {
                    break;
                }
            }
        }

        return $this->siteBaseCache = $bound > 0 ? '' : $root;
    }

    /**
     * 按「默认用途」取该站点的来源页（同用途多页时按 sortid/id 取第一条，确定性口径）
     *
     * @param string $scope site / channel / detail / page
     * @return int 页面主键；0 = 没设
     */
    protected function defaultPageId(string $scope): int
    {
        if ($scope === '' || !in_array($scope, self::DEFAULT_SCOPES, true)) {
            return 0;
        }
        if (array_key_exists($scope, $this->defaultPageIds)) {
            return $this->defaultPageIds[$scope];
        }

        $page = SitePage::where('site_id', $this->site->id)
            ->where('default_scope', $scope)
            ->where('status', 1)
            ->whereNull('delete_time')
            ->order('sortid asc, id asc')
            ->find();

        return $this->defaultPageIds[$scope] = $page ? (int) $page->id : 0;
    }

    /**
     * 站点默认来源页：优先 `default_scope=site`；没设则回落首页
     *
     * 回落首页是**刻意的兼容**：2026-12-01 起频道/详情页的页头页脚就是"取首页"，
     * 现在把口径升级为"站点默认（默认值是首页）"，存量站点行为零变化。
     */
    protected function siteDefaultPageId(): int
    {
        $id = $this->defaultPageId('site');

        return $id > 0 ? $id : $this->homePageId();
    }

    /** 首页页面主键（请求内缓存） */
    protected function homePageId(): int
    {
        if (array_key_exists('__home', $this->defaultPageIds)) {
            return $this->defaultPageIds['__home'];
        }

        $page = SitePage::where('site_id', $this->site->id)
            ->where('is_home', 1)
            ->where('status', 1)
            ->whereNull('delete_time')
            ->order('sortid asc, id asc')
            ->find();

        return $this->defaultPageIds['__home'] = $page ? (int) $page->id : 0;
    }

    /**
     * 取页面行（带缓存）
     *
     * @param int $pageId 页面主键
     * @return array
     */
    protected function pageRow(int $pageId): array
    {
        if ($pageId <= 0) {
            return [];
        }
        if (array_key_exists($pageId, $this->pageRowCache)) {
            return $this->pageRowCache[$pageId];
        }

        $page = SitePage::find($pageId);

        return $this->pageRowCache[$pageId] = $page ? $page->toArray() : [];
    }

    /**
     * 本页显式关闭继承的区域（`inherit_off`，由编排面板写 JSON 数组）
     *
     * @param int $pageId 页面主键
     * @return string[] 只返回合法区域键
     */
    protected function inheritOffRegions(int $pageId): array
    {
        $raw = trim((string) ($this->pageRow($pageId)['inherit_off'] ?? ''));
        if ($raw === '') {
            return [];
        }
        $list = json_decode($raw, true);
        if (!is_array($list)) {
            return [];
        }

        return array_values(array_filter(
            array_map('strval', $list),
            static fn (string $region): bool => in_array($region, self::INHERIT_REGIONS, true)
        ));
    }

    /**
     * 区域继承候选页（按优先级）
     *
     * 本页 → 类型默认 → 站点默认；页面显式关闭继承时只返回本页。
     * 非可继承区域（main / aside-*）只返回本页，保持原有"页面自有内容"语义。
     *
     * @param int    $pageId    本页主键（0 = 没有页面记录的虚拟页，如无外壳的频道页）
     * @param string $region    区域键
     * @param string $typeScope 页面类型（channel / detail / page；空 = 不套类型默认）
     * @return int[]
     */
    protected function regionCandidates(int $pageId, string $region, string $typeScope = ''): array
    {
        if (!in_array($region, self::INHERIT_REGIONS, true)) {
            return $pageId > 0 ? [$pageId] : [];
        }

        $ids = [];
        if ($pageId > 0) {
            $ids[] = $pageId;
            if (in_array($region, $this->inheritOffRegions($pageId), true)) {
                return $ids;   // 显式"不继承上级"：到此为止，不再往默认页找
            }
        }
        if ($typeScope !== '') {
            $ids[] = $this->defaultPageId($typeScope);
        }
        $ids[] = $this->siteDefaultPageId();

        return array_values(array_unique(array_filter(
            $ids,
            static fn (int $id): bool => $id > 0
        )));
    }

    /**
     * 按继承链渲染区域：第一个非空结果生效
     *
     * @param int    $pageId    本页主键
     * @param string $region    区域键
     * @param string $typeScope 页面类型
     * @return string
     */
    protected function renderRegionInherited(int $pageId, string $region, string $typeScope = ''): string
    {
        foreach ($this->regionCandidates($pageId, $region, $typeScope) as $candidate) {
            $html = $this->renderRegion($candidate, $region);
            if (trim($html) !== '') {
                return $html;
            }
        }

        return '';
    }

    /**
     * Banner 区（带继承）—— 片段模板需要在渲染前拿到，故单独暴露
     *
     * @param int    $pageId    本页/外壳页主键（0 = 无外壳页，直接从默认页继承）
     * @param string $typeScope 页面类型（channel / detail / page）
     * @return string
     */
    protected function bannerHtmlInherited(int $pageId, string $typeScope = ''): string
    {
        return $this->renderRegionInherited($pageId, 'banner', $typeScope);
    }

    /**
     * 页面的类型作用域（普通页面直连 vs 频道外壳）
     *
     * 页面 slug 与内容频道同名（如 `news`）时视为「频道」用途，这样 `/p/news` 与 `/news`
     * 的继承来源一致，不会出现"直连页面和频道页兜底不同"的怪现象。
     * 首页不套类型默认（它自己就是全站唯一）。
     *
     * @param SitePage $page 页面记录
     * @return string '' / channel / page
     */
    protected function pageTypeScope(SitePage $page): string
    {
        if ((int) ($page->is_home ?? 0) === 1) {
            return '';
        }
        $slug = trim((string) ($page->slug ?? ''));
        if ($slug === '') {
            return 'page';
        }
        foreach ($this->contentTypes() as $conf) {
            $channel = $conf['channel'] ?? null;
            if (is_array($channel) && trim((string) ($channel['path'] ?? ''), '/') === $slug) {
                return 'channel';
            }
        }

        return 'page';
    }

    /**
     * 渲染整页：骨架模板 + 五个区域
     *
     * @param SitePage $page 页面记录
     * @return string
     */
    protected function renderPage(SitePage $page): string
    {
        $this->page = $page;

        // 版式：页面级优先 → 站点默认 → **主题预设** → default
        // 2026-12-01 改造：`default` 的语义变为「跟随主题」（见 systhemelayout.php 头注释）。
        // 存量页面全是 default，因此换主题即换版式，不需要逐页改。
        // ⚠ 必须先算版式再渲染区域：区域里的区块**排列顺序**也取决于是否「跟随主题」。
        $layout = $this->resolveLayout($page);
        $this->followsTheme = $this->isFollowingTheme($page);

        $regions = [];
        $pageId    = (int) $page->id;
        $typeScope = $this->pageTypeScope($page);
        foreach (self::REGIONS as $region) {
            // 页头/页脚走三层继承（本页 → 用途默认 → 站点默认）；main/aside 是页面自有内容，只取本页
            $regions[$region] = in_array($region, self::INHERIT_REGIONS, true)
                ? $this->renderRegionInherited($pageId, $region, $typeScope)
                : $this->renderRegion($pageId, $region);
        }

        // Banner 区（2026-12-03）：主区之上的通栏区，同样走三层继承。
        // 单独取、拼在 main 之前 —— 不放进 REGIONS，因为它不参与主题的 main 排列预设，
        // 骨架模板也没有独立的 region_banner 占位（各骨架渲染位置一致：页头之下、主区之前）。
        $bannerHtml = $this->renderRegionInherited($pageId, 'banner', $typeScope);

        return View::fetch('layout/' . $layout, [
            'site'            => $this->site,
            'page'            => $page,
            'region_header'   => $regions['header'],
            // Banner 区拼在主区之前：效果等于「页头 → Banner → 主区」，
            // 这样普通页面同样能用 Banner 区块（子站首页首屏也可以放这里）。
            'region_main'     => $bannerHtml . $regions['main'],
            'region_aside_left'  => $regions['aside-left'],
            'region_aside_right' => $regions['aside-right'],
            // 兼容位：自定义骨架若仍只写 `{$region_aside}`，拿到的是两者拼接（2026-12-01 之前的契约）
            'region_aside'    => $regions['aside-left'] . $regions['aside-right'],
            'region_footer'   => $regions['footer'],
            // 主题版式变体 → body class（hero/nav/sections/width），骨架模板直接输出
            'theme_classes'   => $this->themeClasses() . $this->firstBlockClass((int) $page->id, $typeScope),
            'theme_css_url'   => $this->themeCssUrl(),
            'theme_layout'    => $this->themeLayout(),
            'seo_title'       => (string) ($page->seo_title ?: $page->title),
            'seo_keywords'    => (string) ($page->seo_keywords ?: $this->site->seo_keywords),
            'seo_description' => (string) ($page->seo_description ?: $this->site->seo_description),
            // 应用根路径（本地 /siteweb，生产空串）：模板里的站内链接统一拼它
            'base'            => $this->siteBase(),
            // 调试模式下把 ?site=code 带进站内链接，避免点击后跳回默认站
            'site_query'      => app()->isDebug() && input('get.site')
                ? '?site=' . urlencode((string) input('get.site'))
                : '',
            // JSON-LD 结构化数据（GEO：让 AI 搜索与富结果能解析页面）
            'jsonld'          => $this->jsonLd(),
            // 自定义 CSS 地址：带当前页面 slug，便于页面级片段生效
            'css_url'         => $this->cssUrl((string) $page->slug),
            // 自定义 JS 地址：与 CSS 同构（页面 slug + 片段版本号）
            'js_url'          => $this->jsUrl((string) $page->slug),
            // 规范地址：首页用根路径，其余用 /p/{slug}（多域名站必须有）
            'canonical'       => $this->canonicalUrl(
                (int) ($page->is_home ?? 0) === 1 ? '' : '/p/' . (string) $page->slug
            ),
            // RSS 自动发现：阅读器靠这条 link 找到订阅源
            'rss_url'         => $this->canonicalUrl('/rss.xml'),
            // 社交分享与站点图标（2026-12-01）：无字段依赖，按"页面首图 → 站点 logo → 默认图"推导
            'og_image'        => $this->ogImage((int) $page->id, $typeScope),
            'og_url'          => $this->absoluteUrl(),
            'favicon'         => $this->faviconUrl(),
        ]);
    }

    /**
     * 解析当前页该用哪个骨架（2026-12-01 · 主题携带版式）
     *
     * 优先级：页面 `layout_key`（非 default）> 站点 `layout_key`（非 default）
     *        > **主题的 skeleton** > `default`。
     *
     * 即 `default` 表示「**跟随主题**」。这样"换主题即换版式"成立，且存量页面
     * （layout_key 全是 default）无需逐条修改。
     *
     * fail-closed：解析出的骨架文件不存在时回落 `default`（并留 HTML 注释），
     * 不让"配置写错一个字母"变成整页 500。
     *
     * @param SitePage $page 页面记录
     * @return string 骨架键（default / showcase / magazine / split / full-width / landing）
     */
    protected function resolveLayout(SitePage $page): string
    {
        $pageLayout = trim((string) ($page->layout_key ?? ''));
        $siteLayout = trim((string) ($this->site->layout_key ?? ''));

        if ($pageLayout !== '' && $pageLayout !== 'default') {
            $candidate = $pageLayout;
        } elseif ($siteLayout !== '' && $siteLayout !== 'default') {
            $candidate = $siteLayout;
        } else {
            $candidate = (string) ($this->themeLayout()['skeleton'] ?? 'default');
        }

        if ($candidate === '' || !$this->hasLayoutTemplate($candidate)) {
            return 'default';
        }

        return $candidate;
    }

    /**
     * 骨架模板是否存在（`view/layout/{key}.html`）
     *
     * 与 `hasBlockTemplate()` 同理：按文件存在性判断，而不是靠捕模板异常 ——
     * 后者会把"模板语法错误"一起吞掉，真故障被静默。
     */
    protected function hasLayoutTemplate(string $key): bool
    {
        if (!preg_match('/^[a-z0-9][a-z0-9-]*$/', $key)) {
            return false;
        }

        return is_file($this->viewBasePath() . 'layout' . DIRECTORY_SEPARATOR . $key . '.html');
    }

    /**
     * 当前主题的版式预设（`app/sys/config/systhemelayout.php`）
     *
     * 未登记的主题回落 `__default`（等价改造前行为）。配置缺失时用内置兜底，
     * 保证前台任何情况下都能渲染。
     *
     * @return array{skeleton:string,variants:array<string,string>}
     */
    protected function themeLayout(): array
    {
        static $cache = [];
        $code = strtolower(trim((string) ($this->site->theme_code ?? 'default')));
        if (isset($cache[$code])) {
            return $cache[$code];
        }

        $all = \base\PlatformConfig::get('systhemelayout');
        $fallback = [
            'skeleton' => 'default',
            'variants' => ['hero' => 'center', 'nav' => 'sticky', 'sections' => 'normal', 'width' => 'normal'],
        ];

        $def = $all[$code] ?? $all['__default'] ?? $fallback;

        return $cache[$code] = [
            'skeleton' => (string) ($def['skeleton'] ?? 'default'),
            'variants' => array_merge($fallback['variants'], (array) ($def['variants'] ?? [])),
        ];
    }

    /**
     * 主题版式变体 → body class 串
     *
     * 输出形如 `site-hero-center site-nav-sticky site-sections-normal site-width-normal`，
     * 由 `tokens.css` 的「版式变体」段消费。取值已在配置里约束，此处再过滤一次
     * （防脏配置拼出任意 class）。
     */
    protected function themeClasses(): string
    {
        $allowed = [
            'hero'     => ['center', 'split', 'overlay', 'minimal', 'banner'],
            'nav'      => ['sticky', 'static', 'transparent'],
            'sections' => ['normal', 'tight', 'airy'],
            'width'    => ['normal', 'narrow', 'wide'],
        ];
        $variants = $this->themeLayout()['variants'];
        $classes = [];
        foreach ($allowed as $dim => $vals) {
            $v = (string) ($variants[$dim] ?? '');
            if (in_array($v, $vals, true)) {
                $classes[] = 'site-' . $dim . '-' . $v;
            }
        }

        return implode(' ', $classes);
    }

    /**
     * 清理视频区块的 `embed` / `url`（2026-12-01）
     *
     * 为什么必须做：`video.html` 直接 `<iframe src="{$props.embed}">` —— 后台录入的任意地址都会
     * 被原样塞进 iframe，等于把「在自家页面上加载任意第三方页面」的能力开放给任何能编辑区块的人。
     * 这不是理论风险：`javascript:` 协议、`data:` 协议、任意外站都能通过。
     *
     * 策略（**fail-closed**）：
     *   · `embed`：只允许 https/http，且主机名命中白名单（视频平台）→ 否则**丢弃 embed**，
     *     退回模板的"封面图 + 跳转链接"分支（不会整块消失）；
     *   · `url`：只允许 http(s) 或站内相对路径（`/` 开头），其余丢弃。
     *
     * 白名单写在 `app/sys/config/syssiteblock.php` 的 `video_embed_hosts`，与契约同源。
     *
     * @param array $props 已解码 + 补过前缀的区块参数
     * @return array
     */
    protected function sanitizeVideoProps(array $props): array
    {
        $hosts = $this->videoEmbedHosts();

        if (!empty($props['embed'])) {
            $embed = trim((string) $props['embed']);
            $ok = false;

            if (preg_match('#^https?://#i', $embed)) {
                $host = strtolower((string) parse_url($embed, PHP_URL_HOST));
                if ($host !== '') {
                    foreach ($hosts as $allowed) {
                        // 允许子域（player.bilibili.com 命中 bilibili.com）
                        if ($host === $allowed || str_ends_with($host, '.' . $allowed)) {
                            $ok = true;
                            break;
                        }
                    }
                }
            }

            if (!$ok) {
                // 丢弃不可信的 embed：模板会退回封面分支，页面不炸
                $props['embed'] = '';
                $props['_embed_rejected'] = 1;
            }
        }

        if (!empty($props['url'])) {
            $url = trim((string) $props['url']);
            $isRelative = str_starts_with($url, '/') && !str_starts_with($url, '//');
            if (!$isRelative && !preg_match('#^https?://#i', $url)) {
                $props['url'] = '';
            }
        }

        return $props;
    }

    /**
     * 允许内嵌的视频平台主机（`syssiteblock.php` 的 `video_embed_hosts`）
     *
     * @return string[]
     */
    protected function videoEmbedHosts(): array
    {
        static $hosts = null;
        if ($hosts !== null) {
            return $hosts;
        }

        $file = root_path() . 'app' . DIRECTORY_SEPARATOR . 'sys' . DIRECTORY_SEPARATOR . 'config'
            . DIRECTORY_SEPARATOR . 'syssiteblock.php';
        $cfg = is_file($file) ? (array) require $file : [];
        $list = (array) ($cfg['video_embed_hosts'] ?? []);

        return $hosts = array_values(array_filter(array_map(static fn ($h) => strtolower(trim((string) $h)), $list)));
    }

    /**
     * 取某页**已放置**的区块（区块定义 + 放置关系合并后的行）
     *
     * 2026-12-01 数据模型改造：`cd_site_block` 只保留"区块定义"（类型/参数/标题/启停），
     * 位置信息（page_id / region / parent_id / sortid）搬到 `cd_site_block_placement`，
     * 于是一个区块能复用到多个页面（**一对多**）。
     *
     * 本方法是页面取区块的**唯一入口**：`renderRegion` / `ogImage` / `firstBlockClass`
     * 都从这里拿，避免三处各写一遍 join 后口径分裂（历史教训：区域过滤、status 语义
     * 一旦三处不一致，就会出现"列表有、首屏图没有"这类难查的偏差）。
     *
     * 语义约定：
     *   · `status=1` 表示"该页面上这一处显示"，区块本身停用（`cd_site_block.status=0`）
     *     则不渲染 —— 两个开关是"与"关系；
     *   · 行里的 `id` 是**区块 id**（渲染树与 `data-block-key` 都用它）；
     *     `placement_id` 才是放置关系的主键（后台改优先级/解除放置时用）；
     *   · `parent_id` 指向**父区块 id**（与改造前 `cd_site_block.parent_id` 同义，迁移脚本原值复制）。
     *
     * @param int    $pageId 页面主键
     * @param string $region 区域键；空串 = 全部区域
     * @return array<int, array> 每项 = 区块字段 + placement_id/region/parent_id/sortid
     */
    protected function placedBlocks(int $pageId, string $region = ''): array
    {
        // 请求内缓存（2026-12-03 三层继承后同一页同区域会被"渲染 + 首屏判定 + og:image"多次取用）
        $cacheKey = $pageId . '|' . $region;
        if (array_key_exists($cacheKey, $this->placedBlocksCache)) {
            return $this->placedBlocksCache[$cacheKey];
        }

        $query = SiteBlockPlacement::where('page_id', $pageId)
            ->where('status', 1)
            ->whereNull('delete_time');
        if ($region !== '') {
            $query->where('region', $region);
        }

        $placements = $query->order('sortid asc, id asc')->select()->toArray();
        if ($placements === []) {
            return $this->placedBlocksCache[$cacheKey] = [];
        }

        $blockIds = array_values(array_unique(array_map(
            static fn (array $p): int => (int) ($p['block_id'] ?? 0),
            $placements
        )));

        $blocks = SiteBlock::whereIn('id', $blockIds)
            ->where('status', 1)
            ->whereNull('delete_time')
            ->select()
            ->toArray();

        $map = [];
        foreach ($blocks as $block) {
            $map[(int) $block['id']] = $block;
        }

        $rows = [];
        foreach ($placements as $placement) {
            $blockId = (int) ($placement['block_id'] ?? 0);
            if (!isset($map[$blockId])) {
                // 区块被停用/删除：该处放置不渲染（放置行保留，重新启用区块即恢复）
                continue;
            }
            $row                 = $map[$blockId];
            $row['placement_id'] = (int) $placement['id'];
            $row['region']       = (string) $placement['region'];
            $row['parent_id']    = (int) $placement['parent_id'];
            $row['sortid']       = (int) $placement['sortid'];
            $rows[]              = $row;
        }

        return $this->placedBlocksCache[$cacheKey] = $rows;
    }

    /**
     * 首屏是否为 hero 区块 → `site-body--no-hero`（2026-12-01）
     *
     * `showcase` 骨架的导航是 `position:absolute` 浮在首屏上；若首屏不是 hero
     * （例如运营先放了富文本/图集），导航就会压住内容。这里把"没有 hero"暴露成 body class，
     * 由 CSS 给首个区块预留导航高度 —— 比在模板里判断简单，也不影响其它骨架。
     *
     * 2026-12-03 三层继承：Banner 区可能来自继承链（本页 → 用途默认 → 站点默认），
     * 所以首屏判定也要沿同一条链找第一个非空来源，否则"继承来的 hero"会被误判成没有 hero。
     *
     * @param int    $pageId    页面 ID
     * @param string $typeScope 页面类型（channel / detail / page）
     * @return string 空串或 ` site-body--no-hero`
     */
    protected function firstBlockClass(int $pageId, string $typeScope = ''): string
    {
        $first = '';
        // Banner 区渲染在主区之前：按继承链找第一个有根节点的来源
        foreach ($this->regionCandidates($pageId, 'banner', $typeScope) as $candidate) {
            foreach ($this->placedBlocks($candidate, 'banner') as $row) {
                if ((int) ($row['parent_id'] ?? 0) === 0) {
                    $first = (string) ($row['block_type'] ?? '');
                    break 2;
                }
            }
        }
        // Banner 链上都没有内容，再看本页 main
        if ($first === '') {
            foreach ($this->placedBlocks($pageId, 'main') as $row) {
                if ((int) ($row['parent_id'] ?? 0) === 0) {
                    $first = (string) ($row['block_type'] ?? '');
                    break;
                }
            }
        }

        // 两个区域都没有区块时也算"没有 hero"（空页给骨架导航留白）
        return ($first === '' || $first === 'hero') ? '' : ' site-body--no-hero';
    }

    /**
     * 社交分享图（`og:image`，2026-12-01）
     *
     * 站点表没有 `og_image` 字段（也不打算为它加一列 DDL），改为**按内容推导**：
     *   ① 本页 main 区域首个带 `image`（或 `cover`）的区块 → 用它的图；
     *   ② 站点 `logo`；
     *   ③ 兜底 `/static/site/img/demo/hero/tech.svg`（保证分享卡片不会空图）。
     *
     * 2026-12-03 三层继承：Banner 区可能来自继承链，分享图也沿同一条链按渲染顺序取，
     * 否则"继承了横幅的主页"分享卡片会退化成站点 logo。
     *
     * 只返回站内路径或 http(s) 绝对地址；其它一律回落兜底（防 javascript: 混进 meta）。
     *
     * @param int    $pageId    页面 ID
     * @param string $typeScope 页面类型（channel / detail / page）
     * @return string
     */
    protected function ogImage(int $pageId, string $typeScope = ''): string
    {
        $image = '';
        // Banner 区渲染在主区之前：按继承链的顺序找第一张安全图片
        foreach ($this->regionCandidates($pageId, 'banner', $typeScope) as $candidate) {
            $image = $this->firstImageOfRegion($candidate, 'banner');
            if ($image !== '') {
                break;
            }
        }
        if ($image === '') {
            $image = $this->firstImageOfRegion($pageId, 'main');
        }

        if ($image === '') {
            $logo  = trim((string) ($this->site->logo ?? ''));
            $image = ($logo !== '' && $this->isSafeAssetUrl($logo))
                ? $logo
                : '/static/site/img/demo/hero/tech.svg';
        }

        // 2026-12-08：分享图同样走站点图片模板（爬虫拿到的是绝对地址）
        return $this->absoluteUrl($this->imageTemplateUrl($image, $this->siteImageTemplate()));
    }

    /**
     * 某页某区域第一个媒体图（`image` / `cover` / `avatar`）的绝对地址
     *
     * @param int    $pageId 页面主键
     * @param string $region 区域键
     * @return string 空串 = 没有可用图
     */
    protected function firstImageOfRegion(int $pageId, string $region): string
    {
        foreach ($this->placedBlocks($pageId, $region) as $row) {
            $cfg = $this->decodeConfig((string) ($row['config'] ?? ''));
            foreach (['image', 'cover', 'avatar'] as $k) {
                $v = trim((string) ($cfg[$k] ?? ''));
                if ($v !== '' && $this->isSafeAssetUrl($v)) {
                    return $this->absoluteUrl($v);
                }
            }
        }

        return '';
    }

    /**
     * 站点图标：extra.favicon 优先，其次站点 logo，最后内置 favicon
     *
     * 背景（2026-12-05）：品牌字标改成白版后，直接当 favicon 在浅色标签页上几乎看不见。
     * 站点可在 `cd_site.extra` JSON 里单独配 `favicon`（方形深色底图标），不改表结构。
     *
     * @return string
     */
    protected function faviconUrl(): string
    {
        // 站点级自定义图标（extra JSON）：优先于 logo，且同样过安全地址校验
        $extra = json_decode((string) ($this->site->extra ?? ''), true);
        if (is_array($extra) && !empty($extra['favicon'])) {
            $favicon = trim((string) $extra['favicon']);
            if ($favicon !== '' && $this->isSafeAssetUrl($favicon)) {
                return $this->absoluteUrl($favicon);
            }
        }

        $logo = trim((string) ($this->site->logo ?? ''));
        if ($logo !== '' && $this->isSafeAssetUrl($logo)) {
            return $this->absoluteUrl($logo);
        }

        return $this->absoluteUrl('/static/site/favicon.svg');
    }

    /**
     * @var string|null 站点图片模板解析缓存（每个请求一个实例，够用且不跨请求串味）
     */
    protected $imageTemplateCache = null;

    /**
     * @var array<string,string> 模板 code → 可用 code（''=不可用）
     */
    protected $imageTemplateKnown = [];

    /**
     * @var bool 自动翻译配置是否已解析（每请求一次）
     */
    protected $translateResolved = false;

    /**
     * @var array 自动翻译配置（空数组 = 未启用）
     */
    protected $translateCache = [];

    /**
     * 站点级图片模板（`extra.image_template`，2026-12-08）
     *
     * 用途：站点上传的图片在前台显示时，先经 `GET /api/pic/show` 套模板现场合成，
     * 数据库里仍存原图（成品不落库）。空 = 不启用，前台原图直出。
     *
     * 为什么放 extra：这是展示口径，不是站点身份字段；与 `extra.favicon` 同一套位置，
     * 且接口 `PUT /sites/{site}` 已支持写 extra，不需要为它加列。
     *
     * @return string 模板 code；未配置 / 模板不存在或已停用 → 空串
     */
    protected function siteImageTemplate(): string
    {
        if ($this->imageTemplateCache !== null) {
            return $this->imageTemplateCache;
        }

        return $this->imageTemplateCache = $this->usableImageTemplate(
            trim((string) ($this->siteExtra()['image_template'] ?? ''))
        );
    }

    /**
     * 区块级图片模板：`config.image_template` 覆盖站点默认
     *
     * 语义：区块里没写 → 跟随站点；写了但模板不存在/已停用 → 也跟随站点（不产 404 图）。
     *
     * @param array $node 区块行（含 config JSON）
     * @return string 空串 = 不套模板
     */
    protected function blockImageTemplate(array $node): string
    {
        $cfg = $this->decodeConfig((string) ($node['config'] ?? ''));
        $own = $this->usableImageTemplate(trim((string) ($cfg['image_template'] ?? '')));

        return $own !== '' ? $own : $this->siteImageTemplate();
    }

    /**
     * 模板 code 是否可用（存在 / 启用 / 未删）：一次请求内缓存，避免每张图查一次库
     *
     * @param string $code
     * @return string 可用时原样返回 code，否则空串
     */
    protected function usableImageTemplate(string $code): string
    {
        if ($code === '' || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,31}$/', $code)) {
            return '';
        }

        if (!array_key_exists($code, $this->imageTemplateKnown)) {
            $exists = ImageTemplate::where('code', $code)
                ->where('used', 1)
                ->whereNull('delete_time')
                ->count();
            $this->imageTemplateKnown[$code] = $exists ? $code : '';
        }

        return $this->imageTemplateKnown[$code];
    }

    /**
     * 图片地址 → 出图接口地址（套模板）
     *
     * 规则（2026-12-08）：
     *   · 只处理**本站上传**：`/uploads/site/{code}/…` 或 OSS 上的 `…/site/{code}/…`
     *     —— 主题演示图（`/static`）、品牌 logo（`site/brand`）、二维码都不在范围内；
     *   · 已经是 `/api/pic/show` 的地址原样返回（幂等，避免二次套版）；
     *   · 模板为空 / 地址不可套 → 原样返回。
     *
     * @param string $url 原图地址
     * @param string $tpl 模板 code（空 = 不套）
     * @return string
     */
    protected function imageTemplateUrl(string $url, string $tpl = ''): string
    {
        $url = trim($url);
        if ($url === '' || $tpl === '') {
            return $url;
        }

        // 同源绝对地址还原成站内路径：出图接口只接受站内路径或白名单主机
        $src = $this->siteAssetPath($url);
        if (!$this->isTemplatableImage($src)) {
            return $url;
        }

        return '/api/pic/show?src=' . rawurlencode($src) . '&template=' . rawurlencode($tpl);
    }

    /**
     * 同源绝对地址 → 站内路径（其它地址原样返回）
     *
     * `og:image` 走的是 `absoluteUrl()` 之后的地址；直接把 `http://本站/…` 交给出图接口
     * 会被取图白名单拦下（localhost 不在白名单）。故先按当前请求 Host 还原成路径。
     */
    protected function siteAssetPath(string $url): string
    {
        if (preg_match('#^https?://#i', $url) !== 1) {
            return $url;
        }

        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));
        $req  = strtolower((string) request()->host());
        $req  = preg_replace('/:\d+$/', '', $req) ?: '';
        if ($host === '' || $req === '' || $host !== $req) {
            return $url;
        }

        $path  = (string) (parse_url($url, PHP_URL_PATH) ?: '/');
        $query = (string) (parse_url($url, PHP_URL_QUERY) ?: '');

        return $path . ($query !== '' ? '?' . $query : '');
    }

    /**
     * 是否「本站上传的图片」（可套模板）
     *
     * 判据是**当前站点的上传前缀**，不是"所有图片都套"：logo/图标/二维码/主题图
     * 套上商品主图模板会糊成一片，故按站点 code 精确放行。
     *
     * @param string $url
     * @return bool
     */
    protected function isTemplatableImage(string $url): bool
    {
        if (str_contains($url, '/api/pic/show')) {
            return false;
        }
        if (preg_match('#^(data|blob|javascript|mailto|tel):#i', $url) === 1) {
            return false;
        }

        $siteCode = (string) ($this->site->code ?? '');
        if ($siteCode === '') {
            return false;
        }
        $needle = '/site/' . $siteCode . '/';

        // 本地：/uploads/site/{code}/…
        if (str_starts_with($url, '/uploads/')) {
            return str_contains($url, $needle);
        }

        // OSS：主机必须在取图白名单内（config/image.php src_allow_hosts，当前 OSS 主机自动并入）
        if (preg_match('#^https?://#i', $url) === 1) {
            $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));
            $path = (string) (parse_url($url, PHP_URL_PATH) ?: '');
            if ($host === '' || !str_contains($path, $needle)) {
                return false;
            }

            return in_array($host, array_map('strtolower', ViewerService::allowedHosts()), true);
        }

        return false;
    }

    /**
     * 区块参数套模板：递归替换图片语义键
     *
     * 只认 image / cover / avatar / before_image / after_image 这类"内容图"；
     * **不碰 logo / qr / wechat_qr** —— 图标与二维码套版会糊成一团。
     *
     * @param array  $props 已归一化的区块参数
     * @param string $tpl   模板 code
     * @return array
     */
    protected function applyImageTemplateToProps(array $props, string $tpl): array
    {
        static $imageKeys = ['image', 'cover', 'avatar', 'before_image', 'after_image', 'bg_image', 'poster'];

        foreach ($props as $k => $v) {
            if (is_string($v) && in_array($k, $imageKeys, true)) {
                $props[$k] = $this->imageTemplateUrl($v, $tpl);
            } elseif ($k === 'images' && is_array($v)) {
                // 存量 image-text 的 `images` 是字符串数组（2026-12-01 兼容层仍在读）
                $props[$k] = array_map(
                    fn ($one) => is_string($one) ? $this->imageTemplateUrl($one, $tpl) : $one,
                    $v
                );
            } elseif (is_array($v)) {
                $props[$k] = $this->applyImageTemplateToProps($v, $tpl);
            }
        }

        return $props;
    }

    /**
     * 内容行套模板：列表 / 相关推荐 / 详情封面都走这里
     *
     * @param array  $items cd_site_content 行（含 cover / avatar）
     * @param string $tpl   模板 code（空 = 原样返回）
     * @return array
     */
    protected function applyImageTemplateToItems(array $items, string $tpl): array
    {
        if ($tpl === '') {
            return $items;
        }

        foreach ($items as $i => $row) {
            if (!is_array($row)) {
                continue;
            }
            foreach (['cover', 'avatar'] as $k) {
                if (!empty($row[$k]) && is_string($row[$k])) {
                    $items[$i][$k] = $this->imageTemplateUrl($row[$k], $tpl);
                }
            }
        }

        return $items;
    }

    /**
     * 自动翻译（translate.js）配置（2026-12-08）
     *
     * 站点在 `extra.translate` 里开启后，前台在 `</body>` 前引入 translate.js 并初始化。
     * 这是**前端展示层**翻译（不改库、不改内容），与后台多语言词条/字段值翻译互不影响。
     *
     * 口径：
     *   · `enable=1` 才启用；
     *   · `local` 当前网页语种（默认简体中文）；
     *   · `languages` 切换器可选语种（逗号分隔 code，见 translate.zvo.cn 语种表）；
     *   · `auto=1` 按访客浏览器语言自动切换；
     *   · `position=nav|float` 切换器位置（nav 需导航区块配合挂载点，否则自动落到页底悬浮）；
     *   · `script` 官方 CDN 或自建路径（生产建议下载到本站 `/static`，避免第三方波动）；
     *   · `show=0` 不显示切换器（只按 url 参数 / 自动切换）。
     *
     * @return array 空数组 = 未启用
     */
    protected function translateConfig(): array
    {
        if ($this->translateResolved) {
            return $this->translateCache;
        }
        $this->translateResolved = true;

        $cfg = $this->siteExtra()['translate'] ?? null;
        if (!is_array($cfg) || empty($cfg['enable'])) {
            return $this->translateCache = [];
        }

        $local = strtolower(trim((string) ($cfg['local'] ?? '')));
        if (!preg_match('/^[a-z0-9_]{2,40}$/', $local)) {
            $local = 'chinese_simplified';
        }

        // 语种清单：只认 code 形态，去重、限数量（防止把整张语种表都塞进去）
        $rawLangs = $cfg['languages'] ?? '';
        if (is_array($rawLangs)) {
            $rawLangs = implode(',', $rawLangs);
        }
        $langs = [];
        foreach (explode(',', (string) $rawLangs) as $one) {
            $one = strtolower(trim($one));
            if ($one !== '' && preg_match('/^[a-z0-9_]{2,40}$/', $one) && !in_array($one, $langs, true)) {
                $langs[] = $one;
            }
            if (count($langs) >= 60) {
                break;
            }
        }
        if ($langs === []) {
            $langs = ['chinese_simplified', 'english', 'japanese', 'korean', 'chinese_traditional'];
        }

        $script = trim((string) ($cfg['script'] ?? ''));
        if ($script === '' || !$this->isSafeAssetUrl($script)) {
            $script = self::TRANSLATE_SCRIPT;
        }

        return $this->translateCache = [
            'local'     => $local,
            'languages' => implode(',', $langs),
            'auto'      => empty($cfg['auto']) ? 0 : 1,
            'position'  => (string) ($cfg['position'] ?? 'float') === 'nav' ? 'nav' : 'float',
            'script'    => htmlspecialchars($script, ENT_QUOTES, 'UTF-8'),
            'show'      => (array_key_exists('show', $cfg) && empty($cfg['show'])) ? 0 : 1,
        ];
    }

    /**
     * 站内路径或 http(s) 绝对地址（`javascript:` / `data:` / `//evil` 一律拒绝）
     *
     * @param string $url
     * @return bool
     */
    protected function isSafeAssetUrl(string $url): bool
    {
        if (str_starts_with($url, '//')) {
            return false;
        }
        if (str_starts_with($url, '/')) {
            return true;
        }

        return (bool) preg_match('#^https?://#i', $url);
    }

    /**
     * 站内路径 → 绝对地址（相对路径补当前域名；已是 http(s) 原样返回）
     *
     * @param string $path 站内路径（如 `/static/...`）；空则用当前请求地址
     * @return string
     */
    protected function absoluteUrl(string $path = ''): string
    {
        // 用 domain()（含协议与端口）而不是 host(true)（只有主机名，会丢 :9090 这类端口）
        $origin = rtrim((string) request()->domain(), '/');

        if ($path === '') {
            return $origin . (string) request()->url();
        }
        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }

        return $origin . (str_starts_with($path, '/') ? $path : '/' . $path);
    }

    /**
     * 渲染一个区域：取该区域所有启用的区块，组树后逐节点渲染
     *
     * 2026-12-01 起取数走 `placedBlocks()`（放置关系驱动），区块可以复用在同一站点的多个页面。
     *
     * @param int    $pageId 页面 ID
     * @param string $region 区域键
     * @return string
     */
    protected function renderRegion(int $pageId, string $region): string
    {
        $rows = $this->placedBlocks($pageId, $region);

        if ($rows === []) {
            return '';
        }

        // 主题排列（2026-12-01）：只作用于 main 区域，且只在「跟随主题」时生效。
        // 排序不改数据库：换主题即换排列，换回来即恢复。
        if ($region === 'main' && $this->followsTheme) {
            $rows = $this->applyThemeOrder($rows);
        }

        $tree = $this->buildTree($rows);

        return $this->renderNodes($tree);
    }

    /**
     * 是否「跟随主题」：页面与站点都没显式指定骨架
     *
     * @param SitePage $page 页面记录
     * @return bool
     */
    protected function isFollowingTheme(SitePage $page): bool
    {
        $pageLayout = trim((string) ($page->layout_key ?? ''));
        $siteLayout = trim((string) ($this->site->layout_key ?? ''));

        $explicit = static fn (string $v): bool => $v !== '' && $v !== 'default';

        return !$explicit($pageLayout) && !$explicit($siteLayout);
    }

    /**
     * 按主题预设重排区块（只动**根节点**的顺序；layout 节点内部的顺序归运营）
     *
     * 规则：按预设下标升序；未列入预设的类型排最后（彼此保持原有 sortid 顺序）。
     * PHP 8 的 `usort` 是稳定排序，故"未列入"的那批不会被打乱。
     *
     * @param array $rows cd_site_block 行（已按 sortid 升序）
     * @return array
     */
    protected function applyThemeOrder(array $rows): array
    {
        $order = $this->themeOrder();
        if ($order === []) {
            return $rows;
        }

        $rank = array_flip($order);
        $unknown = count($order);

        // 只排根节点（parent_id 为 0）；子节点跟随父节点移动
        $roots = [];
        $others = [];
        foreach ($rows as $row) {
            if ((int) ($row['parent_id'] ?? 0) === 0) {
                $roots[] = $row;
            } else {
                $others[] = $row;
            }
        }

        usort($roots, static function (array $a, array $b) use ($rank, $unknown): int {
            $ra = $rank[(string) ($a['block_type'] ?? '')] ?? $unknown;
            $rb = $rank[(string) ($b['block_type'] ?? '')] ?? $unknown;

            return $ra === $rb ? 0 : ($ra < $rb ? -1 : 1);
        });

        return array_merge($roots, $others);
    }

    /**
     * 主题声明的区块排列（预设名 → 具体清单）
     *
     * `order` 可写预设名（`order_presets` 的键）或直接内联数组；
     * 未声明/未命中预设 ⇒ 空数组 ⇒ 不排序（保持运营配置）。
     *
     * @return string[]
     */
    protected function themeOrder(): array
    {
        $all = \base\PlatformConfig::get('systhemelayout');

        $code = strtolower(trim((string) ($this->site->theme_code ?? 'default')));
        $def = $all[$code] ?? $all['__default'] ?? [];
        $order = $def['order'] ?? null;

        if (is_array($order)) {
            return array_values(array_filter(array_map('strval', $order)));
        }
        if (is_string($order) && $order !== '') {
            $preset = (array) ($all['order_presets'][$order] ?? []);
            return array_values(array_filter(array_map('strval', $preset)));
        }

        return [];
    }

    /**
     * 行列表 → 树（parent_id 自引用；父节点不在本区域时视为根）
     *
     * @param array $rows
     * @return array
     */
    protected function buildTree(array $rows): array
    {
        $byId = [];
        foreach ($rows as $row) {
            $row['children'] = [];
            $byId[$row['id']] = $row;
        }

        $roots = [];
        foreach ($byId as $id => $row) {
            $pid = (int) ($row['parent_id'] ?? 0);
            if ($pid > 0 && isset($byId[$pid])) {
                $byId[$pid]['children'][] = &$byId[$id];
            } else {
                $roots[] = &$byId[$id];
            }
        }

        return $roots;
    }

    /**
     * 递归渲染节点：layout 节点负责包裹，block 节点渲染自己的模板
     *
     * @param array $nodes
     * @return string
     */
    protected function renderNodes(array $nodes): string
    {
        $html = '';

        foreach ($nodes as $node) {
            if (($node['node_type'] ?? 'block') === 'layout') {
                $inner = $this->renderNodes($node['children'] ?? []);
                // 2026-12-02：空容器不输出。编排面板允许"先插一个布局再往里放区块"，
                // 中途保存就会留下空容器 —— 直接输出会变成一段空白（栅格还会带网格间距）。
                if (trim($inner) === '') {
                    continue;
                }
                $html .= $this->wrapBlockKey(
                    $node,
                    $this->wrapLayout((string) ($node['layout_type'] ?? 'stack'), $node, $inner)
                );
                continue;
            }

            $type = (string) ($node['block_type'] ?? '');
            if ($type === '') {
                continue;
            }

            $props = $this->decodeConfig((string) ($node['config'] ?? ''));
            // 区块 JSON 里的站内绝对路径（如 CTA/footer 的 /p/contact）统一补应用前缀与调试参数
            $props = $this->prefixPropsUrls($props);
            // 参数归一化（2026-12-01）：把「后台表单能填的一层字段」转成「模板读的嵌套结构」
            $props = $this->normalizeBlockProps($type, $props);
            // 视频内嵌地址白名单（2026-12-01）：见 sanitizeEmbed()
            if ($type === 'video') {
                $props = $this->sanitizeVideoProps($props);
            }

            $data = [
                'site'  => $this->site,
                'page'  => $this->page,
                'block' => $node,
                'props' => $props,
                // 区块模板里的站内链接也需要 base / site_query（此前只传给了骨架模板，
                // 导致 nav / case-list 的链接丢掉 /siteweb 前缀与 ?site=，点击 404）
                'base'       => $this->siteBase(),
                'site_query' => app()->isDebug() && input('get.site')
                    ? '?site=' . urlencode((string) input('get.site'))
                    : '',
                // 自动翻译配置（nav 区块据此决定是否放置语言切换挂载点）
                'translate'  => $this->translateConfig(),
            ];

            // 列表类区块：按站点取内容（案例 type=1 / 新闻 type=2 / 通用 content-list 按 props.type）
            if ($type === 'case-list' || $type === 'news-list') {
                $data['items'] = $this->contents(
                    $type === 'case-list' ? 1 : 2,
                    (int) ($props['limit'] ?? 6),
                    (string) ($props['category'] ?? '')
                );
            }
            if ($type === 'content-list') {
                $data['items'] = $this->contents(
                    (int) ($props['type'] ?? 1),
                    (int) ($props['limit'] ?? 6),
                    (string) ($props['category'] ?? '')
                );
            }

            // 导航区块：优先读站点菜单表；表为空时回退「已发布页面」
            if ($type === 'nav') {
                $data['menus'] = $this->navigation('header');
                $data['pages'] = SitePage::where('site_id', $this->site->id)
                    ->where('status', 1)
                    ->whereNull('delete_time')
                    ->order('sortid asc, id asc')
                    ->select()
                    ->toArray();
            }

            // FAQ 区块：收集问答，供 FAQPage 结构化数据使用
            if ($type === 'faq') {
                $this->faqItems = (array) ($props['items'] ?? []);
            }

            // 页脚链接区块：优先读站点菜单（position=footer），表空回退 JSON columns
            if ($type === 'footer-links') {
                $data['footerMenus'] = $this->navigation('footer');
            }

            // 图片显示模板（2026-12-08）：站点级默认 + 区块级覆盖。
            // 在交给模板前把「内容图」地址换成出图接口地址，模板本身不需要知道模板机制；
            // 覆盖值来自 config.image_template，空 = 跟随站点。
            $imageTpl = $this->blockImageTemplate($node);
            if ($imageTpl !== '') {
                $props         = $this->applyImageTemplateToProps($props, $imageTpl);
                $data['props'] = $props;
                if (!empty($data['items']) && is_array($data['items'])) {
                    $data['items'] = $this->applyImageTemplateToItems($data['items'], $imageTpl);
                }
            }

            // 模板缺失 fail-closed（2026-12-01）：未登记/已删除的 block_type 原先会让
            // View::fetch 抛"模板不存在"→ 整页 500。设计口径是"未在枚举内的类型不渲染"，
            // 故此处跳过该区块并留 HTML 注释（便于运维在源码里定位），不影响同页其它区块。
            if (!$this->hasBlockTemplate($type)) {
                $html .= '<!-- 未渲染区块：未知 block_type=' . htmlspecialchars($type, ENT_QUOTES, 'UTF-8')
                    . '（block_id=' . htmlspecialchars((string) ($node['id'] ?? ''), ENT_QUOTES, 'UTF-8') . '）-->';
                continue;
            }

            $html .= $this->wrapBlockKey($node, View::fetch('block/' . $type, $data));
        }

        return $html;
    }

    /**
     * 区块模板是否存在（`view/block/{type}.html`）
     *
     * 为什么不用 `View::fetch` 的异常来兜：ThinkPHP 抛的是模板异常，
     * 在区块渲染循环里捕获会把"模板语法错误"也一起吞掉（真故障被静默），
     * 而按文件存在性判断能区分"类型不存在"（跳过）与"模板写坏了"（照常报错）。
     *
     * @param string $type block_type（已校验非空）
     * @return bool
     */
    protected function hasBlockTemplate(string $type): bool
    {
        // 只允许安全字符，避免 `../` 之类的类型值穿出 block 目录
        if (!preg_match('/^[a-z0-9][a-z0-9-]*$/', $type)) {
            return false;
        }

        return is_file($this->viewBasePath() . 'block' . DIRECTORY_SEPARATOR . $type . '.html');
    }

    /**
     * 视图根目录（`app/{应用}/view/`）
     *
     * 不直接用 `app_path()`：多应用模式下它返回的是"当前应用"目录，
     * 而本方法在 CLI/测试上下文里也要能算对，故按应用名从根路径拼。
     */
    protected function viewBasePath(): string
    {
        $root = rtrim(str_replace('\\', '/', app()->getRootPath()), '/') . '/';

        return $root . 'app/' . app('http')->getName() . '/view/';
    }

    /**
     * 给区块套 data-block-key 锚点，并按 `config.motion` 绑定动效（2026-12-08）
     *
     * 锚点层始终 `display:contents`：它只做自定义 CSS `@scope` 的定位点，不参与布局。
     * 动效属性也挂在**这一层**：`motion.css` 一律写 `.site-motion[data-motion] > *`，
     * 由子元素（区块根节点）承接动画 —— 开不开动效，页面布局都不变。
     *
     * @param array  $node 区块行
     * @param string $html 已渲染 HTML
     * @return string
     */
    protected function wrapBlockKey(array $node, string $html): string
    {
        $key    = trim((string) ($node['block_key'] ?? ''));
        $motion = $this->resolveMotion($this->decodeConfig((string) ($node['config'] ?? '')));

        if ($key === '' && $motion === []) {
            return $html;
        }

        $style = 'display:contents';
        if ($motion !== []) {
            $style .= ';' . $this->motionStyle($motion);
        }

        return '<div class="site-block-scope' . ($motion === [] ? '' : ' site-motion') . '"'
            . ($key !== '' ? ' data-block-key="' . htmlspecialchars($key, ENT_QUOTES, 'UTF-8') . '"' : '')
            . $this->motionAttributes($motion)
            . ' style="' . $style . '">' . $html . '</div>';
    }

    /**
     * 读取动效契约（单一事实源 `extend/base/config/sysblockmotion.php`）
     *
     * 与区块契约（`syssiteblock.php`）同款：直接读文件而不是 `config()`，
     * 因为本方法可能在裸 App 引导的 CLI/测试上下文里执行，那种上下文里
     * `app/sys/config/*` 并未加载。
     *
     * 优先走 `base\PlatformConfig`（配置下沉后的统一入口）；该读取器缺失时
     * （历史部署 / 未带 `extend/base` 的产物）退回按候选路径直接 require，
     * 口径与它一致：`app/sys/config`（开发环境，内容是转发）→ `extend/base/config`。
     * 这条兜底是 2026-12-09 生产事故的产物：当时部署点没有该类，
     * 一给区块配动效就 `Class "base\PlatformConfig" not found` 白屏 500。
     *
     * @return array
     */
    protected function motionContract(): array
    {
        if (self::$motionContractCache !== null) {
            return self::$motionContractCache;
        }

        if (class_exists('\base\PlatformConfig')) {
            return self::$motionContractCache = \base\PlatformConfig::get('sysblockmotion');
        }

        $base = rtrim(str_replace('\\', '/', dirname(__DIR__, 3)), '/') . '/';
        foreach ([
            $base . 'app/sys/config/sysblockmotion.php',
            $base . 'extend/base/config/sysblockmotion.php',
        ] as $file) {
            if (!is_file($file)) {
                continue;
            }
            $data = require $file;

            return self::$motionContractCache = is_array($data) ? $data : [];
        }

        return self::$motionContractCache = [];
    }

    /**
     * 解析区块动效配置（`config.motion`）
     *
     * 支持两种写法：
     *   · 完整对象：`{"preset":"fade-up","duration":700,"delay":120,...}`
     *   · 简写字符串：`"fade-up"`（API / 配方向 JSON 里写起来短）
     *
     * 返回值已过白名单与范围收敛；**预设为空或未知时返回 []**（不输出动效属性）。
     * 这个"填错只会不动"的口径很重要：动效是锦上添花，不能因为一个拼写错误
     * 让整页报错或让内容半透明卡住。
     *
     * @param array $config 区块 config（原始 JSON 解码结果）
     * @return array{preset:string,trigger:string,duration:int,delay:int,easing:string,distance:int,stagger:int,once:int,loop:bool}
     */
    protected function resolveMotion(array $config): array
    {
        $raw = $config['motion'] ?? null;
        if (is_string($raw)) {
            $raw = ['preset' => $raw];
        }
        if (!is_array($raw)) {
            return [];
        }

        $contract = $this->motionContract();
        $presets  = (array) ($contract['presets'] ?? []);
        $preset   = trim((string) ($raw['preset'] ?? ''));

        if ($preset === '' || !isset($presets[$preset])) {
            return [];
        }

        $def      = (array) ($presets[$preset] ?? []);
        $defaults = array_merge((array) ($contract['defaults'] ?? []), (array) ($def['defaults'] ?? []));
        $limits   = (array) ($contract['limits'] ?? []);

        // 触发方式 / 缓动：未知一律回落默认，不认识的键不往下传
        $triggers = (array) ($contract['triggers'] ?? []);
        $trigger  = trim((string) ($raw['trigger'] ?? ($defaults['trigger'] ?? 'scroll')));
        if (!isset($triggers[$trigger])) {
            $trigger = 'scroll';
        }

        $easings = (array) ($contract['easings'] ?? []);
        $easing  = trim((string) ($raw['easing'] ?? ($defaults['easing'] ?? 'expo')));
        if (!isset($easings[$easing])) {
            $easing = 'expo';
        }

        return [
            'preset'   => $preset,
            'trigger'  => $trigger,
            'duration' => $this->clampMotionInt(
                $raw['duration'] ?? ($defaults['duration'] ?? 700),
                (array) ($limits['duration'] ?? []),
                700
            ),
            'delay'    => $this->clampMotionInt(
                $raw['delay'] ?? ($defaults['delay'] ?? 0),
                (array) ($limits['delay'] ?? []),
                0
            ),
            'easing'   => $easing,
            'distance' => $this->clampMotionInt(
                $raw['distance'] ?? ($defaults['distance'] ?? 24),
                (array) ($limits['distance'] ?? []),
                24
            ),
            'stagger'  => $this->clampMotionInt(
                $raw['stagger'] ?? ($defaults['stagger'] ?? 80),
                (array) ($limits['stagger'] ?? []),
                80
            ),
            'once'     => !empty($raw['once'] ?? ($defaults['once'] ?? true)) ? 1 : 0,
            'loop'     => !empty($def['loop']),
        ];
    }

    /**
     * 动效数：非法值回落默认，越界夹到区间
     *
     * 例：运营在 JSON 里手写 `"duration": 99999` 或 `"delay": "abc"`，
     * 都不该原样写进 CSS 变量。
     *
     * @param mixed $value
     * @param array $range    [min, max]（契约 limits 段）
     * @param int   $fallback 非数字时的默认值
     * @return int
     */
    private function clampMotionInt($value, array $range, int $fallback): int
    {
        if (!is_numeric($value)) {
            return $fallback;
        }

        $min = (int) ($range[0] ?? 0);
        $max = (int) ($range[1] ?? 4000);

        return max($min, min($max, (int) round((float) $value)));
    }

    /**
     * 动效 CSS 变量（写进锚点层 style）
     *
     * 预设只在 CSS 里声明**一组关键帧**，时长/延迟/距离/错峰由这里按区块注入：
     * 15 个预设 × 任意参数，不需要 15 套样式。
     *
     * @param array $motion resolveMotion() 的返回值
     * @return string
     */
    protected function motionStyle(array $motion): string
    {
        $easings = (array) ($this->motionContract()['easings'] ?? []);
        $ease    = (string) ($easings[$motion['easing']]['css'] ?? 'var(--ease-out-expo)');

        return '--motion-duration:' . (int) $motion['duration'] . 'ms'
            . ';--motion-delay:' . (int) $motion['delay'] . 'ms'
            . ';--motion-distance:' . (int) $motion['distance'] . 'px'
            . ';--motion-stagger:' . (int) $motion['stagger'] . 'ms'
            . ';--motion-ease:' . $ease;
    }

    /**
     * 动效 data 属性（供 motion.css 选预设、site.js 选触发时机）
     *
     * @param array $motion resolveMotion() 的返回值
     * @return string
     */
    protected function motionAttributes(array $motion): string
    {
        if ($motion === []) {
            return '';
        }

        $attr = ' data-motion="' . htmlspecialchars((string) $motion['preset'], ENT_QUOTES, 'UTF-8') . '"'
            . ' data-motion-trigger="' . htmlspecialchars((string) $motion['trigger'], ENT_QUOTES, 'UTF-8') . '"'
            . ' data-motion-once="' . (int) $motion['once'] . '"';

        // 循环预设（呼吸/漂浮）：site.js 看到它就"进出视口时才播放/停止"，不受 once 影响
        if (!empty($motion['loop'])) {
            $attr .= ' data-motion-loop="1"';
        }

        return $attr;
    }

    /**
     * 布局节点包裹：只提供最小语义类，样式由 CSS 主题接管
     *
     * @param string $type  layout_type
     * @param array  $node  节点
     * @param string $inner 子节点 HTML
     * @return string
     */
    protected function wrapLayout(string $type, array $node, string $inner): string
    {
        $props = $this->decodeConfig((string) ($node['config'] ?? ''));

        switch ($type) {
            case 'grid':
                $cols = (int) ($props['cols'] ?? 2);
                $cols = min(4, max(1, $cols));
                return '<div class="site-grid site-grid--' . $cols . '">' . $inner . '</div>';

            case 'split':
                $ratio = (string) ($props['ratio'] ?? '5-7');
                return '<div class="site-split site-split--' . htmlspecialchars($ratio) . '">' . $inner . '</div>';

            case 'container':
                $mode = ($props['mode'] ?? 'boxed') === 'full' ? 'full' : 'boxed';
                return '<div class="site-container site-container--' . $mode . '">' . $inner . '</div>';

            case 'tabs':
            case 'collapse':
                $title = htmlspecialchars((string) ($node['title'] ?? ''));
                return '<section class="site-section site-section--' . $type . '">'
                    . ($title !== '' ? '<h2 class="site-section__title">' . $title . '</h2>' : '')
                    . $inner . '</section>';

            case 'stack':
            default:
                return $inner;
        }
    }

    /**
     * 解析区块 JSON 参数；非法 JSON 按空数组处理（不抛错，避免整页 500）
     *
     * @param string $json
     * @return array
     */
    protected function decodeConfig(string $json): array
    {
        if (trim($json) === '') {
            return [];
        }
        $data = json_decode($json, true);

        return is_array($data) ? $data : [];
    }

    /**
     * 递归给区块参数里的站内绝对路径补前缀
     *
     * 只处理「以 / 开头、不是 // 开头、不是 /static/」的字符串；
     * 例如 CTA 的 `/p/contact` → `/siteweb/p/contact?site=expo`。
     *
     * @param array $props
     * @return array
     */
    protected function prefixPropsUrls(array $props): array
    {
        $base  = $this->siteBase();
        $query = app()->isDebug() && input('get.site')
            ? '?site=' . urlencode((string) input('get.site'))
            : '';

        $walk = static function ($value) use (&$walk, $base, $query) {
            if (is_array($value)) {
                return array_map($walk, $value);
            }

            if (!is_string($value) || $value === '' || $value[0] !== '/') {
                return $value;
            }

            // 站内页面链接：以 / 开头、非协议相对（//）、非静态资源/上传目录 → 补应用根
            // 2026-12-02：从"白名单"改成"排除法"——白名单漏了 /products、/jobs 等频道，
            // 导航 CTA 指向频道页时在本地会丢掉 /siteweb 前缀。
            $isAsset = str_starts_with($value, '//')
                || str_starts_with($value, '/static/')
                || str_starts_with($value, '/uploads/');

            if ($isAsset) {
                return $value;
            }

            $sep = strpos($value, '?') === false ? '?' : '&';

            return $base . $value . ($query !== '' ? $sep . ltrim($query, '?') : '');
        };

        return $walk($props);
    }

    /**
     * 区块参数归一化：把「后台表单能填的一层字段」转成「模板读的嵌套结构」
     *
     * ## 为什么需要
     *
     * `syssiteblock.php` 的字段类型只有一层（text/textarea/image/url/select/number/button），
     * 但部分模板读的是嵌套结构：
     *   · `hero`          → `ctas[]`（按钮组）、`stats[]`（指标条）
     *   · `footer-links`  → `brand{name,desc}` + `columns[{title, items[{text,url}]}]`
     *
     * 若强求"后台填什么模板就读什么"，只能给契约加 object / 二层列表 —— 那要同时改
     * `gtsys-block-form.js` 与两段字段模板。代价远大于收益，故改为**运行期归一化**：
     * 契约用能表单化的扁平键，这里转成模板要的结构。
     *
     * ## 兼容存量
     *
     * 归一化只补缺失键、不覆盖已有键，所以：
     *   · 存量 `brand`/`columns`（两层）原样生效；
     *   · 新增 `brand_name`/`brand_desc`/`items`（扁平）被转成同一结构。
     *
     * 调用点：`renderNodes()`（前台渲染）与 `BlockGallery::renderBlock()`（区块总览页）。
     *
     * @param string $type  block_type
     * @param array  $props 区块参数（已补过 URL 前缀）
     * @return array
     */
    protected function normalizeBlockProps(string $type, array $props): array
    {
        switch ($type) {
            case 'hero':
                // 旧契约字段 → 新契约字段：存量库若还是 desc/button，仍能正常显示
                if (!isset($props['subtitle']) && isset($props['desc'])) {
                    $props['subtitle'] = $props['desc'];
                }
                if (empty($props['ctas'])) {
                    $ctas = [];
                    foreach (['button', 'button2'] as $legacy) {
                        if (!empty($props[$legacy]) && is_array($props[$legacy])) {
                            $ctas[] = $props[$legacy];
                        }
                    }
                    if ($ctas !== []) {
                        $props['ctas'] = $ctas;
                    }
                }
                // 指标条（2026-12-01）：后台填「数值|说明」多行 → hero.html 读的 stats[]
                if (!isset($props['stats']) || !is_array($props['stats'])) {
                    $stats = [];
                    foreach ($this->splitLines((string) ($props['stats'] ?? '')) as $line) {
                        $parts   = explode('|', $line, 2);
                        $stats[] = ['value' => trim($parts[0]), 'label' => trim($parts[1] ?? '')];
                    }
                    if ($stats !== []) {
                        $props['stats'] = $stats;
                    }
                }
                // 标题逐词上浮（2026-12-01）：拆成词/字，模板逐个输出 span（纯 CSS 交错，不动 opacity）
                if ((string) ($props['reveal'] ?? '') === 'words' && isset($props['title'])) {
                    $words = $this->splitWords((string) $props['title']);
                    if ($words !== []) {
                        $props['title_words'] = $words;
                    }
                }
                break;

            case 'footer-links':
                // 扁平 brand_name/brand_desc → brand{name,desc}
                if (empty($props['brand']) && (isset($props['brand_name']) || isset($props['brand_desc']))) {
                    $props['brand'] = [
                        'name' => (string) ($props['brand_name'] ?? ''),
                        'desc' => (string) ($props['brand_desc'] ?? ''),
                    ];
                }
                // 扁平 items[{title,text,url}] → columns[{title, items[{text,url}]}]（同列标题归为一列）
                if (empty($props['columns']) && !empty($props['items']) && is_array($props['items'])) {
                    $group = [];
                    foreach ($props['items'] as $row) {
                        if (!is_array($row)) {
                            continue;
                        }
                        $title = trim((string) ($row['title'] ?? '')) ?: '链接';
                        $group[$title][] = [
                            'text' => (string) ($row['text'] ?? ''),
                            'url'  => (string) ($row['url'] ?? ''),
                        ];
                    }
                    $props['columns'] = [];
                    foreach ($group as $title => $links) {
                        $props['columns'][] = ['title' => (string) $title, 'items' => $links];
                    }
                }
                break;

            case 'image-text':
                // 2026-12-01 契约对齐：后台用 reverse(0/1)，模板用 side(left/right)
                if (empty($props['side']) && (string) ($props['reverse'] ?? '0') === '1') {
                    $props['side'] = 'right';
                }
                break;

            case 'pricing-toggle':
                // 2026-12-02：`features` 在后台是"一行一条"的 textarea，渲染期拆成数组，
                // 与 `pricing` 区块的 items[].features 对齐（模板里用 volist 循环）
                if (!empty($props['items']) && is_array($props['items'])) {
                    foreach ($props['items'] as $i => $plan) {
                        if (!is_array($plan)) {
                            continue;
                        }
                        if (isset($plan['features']) && is_string($plan['features'])) {
                            $props['items'][$i]['features'] = array_values(array_filter(
                                $this->splitLines($plan['features']),
                                static fn (string $v): bool => trim($v) !== ''
                            ));
                        }
                    }
                }
                break;

            case 'testimonial-slider':
                // 2026-12-02：星级由 rating(1-5) 生成 ★/☆ 串，模板直接输出（避免模板里写循环 + 条件）
                if (!empty($props['items']) && is_array($props['items'])) {
                    foreach ($props['items'] as $i => $quote) {
                        if (!is_array($quote)) {
                            continue;
                        }
                        $rating = (int) ($quote['rating'] ?? 5);
                        $rating = max(1, min(5, $rating));
                        $props['items'][$i]['stars'] = str_repeat('★', $rating) . str_repeat('☆', 5 - $rating);
                    }
                }
                break;

            case 'logo-wall':
                // 2026-12-01 契约对齐：契约是 items[{image,title,link}]，模板也读 items；
                // 存量手写 JSON 用的是 images 字符串数组，这里转成 items（不覆盖已有 items）
                if (empty($props['items']) && !empty($props['images']) && is_array($props['images'])) {
                    $items = [];
                    foreach ($props['images'] as $image) {
                        if (is_string($image) && $image !== '') {
                            $items[] = ['image' => $image];
                        }
                    }
                    if ($items !== []) {
                        $props['items'] = $items;
                    }
                }
                break;

            case 'module-tabs':
                // 2026-12-01 契约对齐：每个页签的要点列表在后台是 textarea（一行一条），
                // 模板读 tabs[].items 数组；存量已是数组则原样保留
                if (!empty($props['tabs']) && is_array($props['tabs'])) {
                    $tabs = $props['tabs'];
                    foreach ($tabs as $i => $tab) {
                        if (is_array($tab) && isset($tab['items']) && is_string($tab['items'])) {
                            $tabs[$i]['items'] = $this->splitLines($tab['items']);
                        }
                    }
                    $props['tabs'] = $tabs;
                }
                break;

            case 'comparison-table':
                // 2026-12-01 契约对齐：契约 columns（一行一个列名）+ items[].cells（一行一个单元格），
                // 模板读 columns + rows 二维数组；存量 head/cells 与表单的 rows[].cells 都要能转
                if (empty($props['columns'])) {
                    $columns = $this->splitLines((string) ($props['head'] ?? ''));
                    if ($columns !== []) {
                        $props['columns'] = $columns;
                    }
                }
                $rows = $this->cellsToRows($props['rows'] ?? ($props['items'] ?? []));
                if ($rows !== []) {
                    $props['rows'] = $rows;
                }
                break;

            case 'contact-form':
                // 2026-12-01 契约对齐：旧契约的 button 键 → submit_text
                if (empty($props['submit_text']) && !empty($props['button']) && is_string($props['button'])) {
                    $props['submit_text'] = $props['button'];
                }
                break;

            case 'map':
                // 2026-12-01：交通提示在后台是多行文本，模板按行渲染列表
                if (isset($props['traffic']) && is_string($props['traffic'])) {
                    $props['traffic'] = $this->splitLines($props['traffic']);
                }
                break;
        }

        return $props;
    }

    /**
     * 按行拆分文本（去空行、去首尾空白）
     *
     * @param string $text
     * @return string[]
     */
    protected function splitLines(string $text): array
    {
        if (trim($text) === '') {
            return [];
        }

        $lines = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    /**
     * 单元格条目 → 二维数组
     *
     * 兼容两种录入形态：
     *   · 后台表单：[{cells:"甲\n乙"}, …]（每行一个单元格）
     *   · 手写 JSON：[["甲","乙"], …]（已是二维数组）
     *
     * @param mixed $raw
     * @return array<int,string[]>
     */
    protected function cellsToRows(mixed $raw): array
    {
        if (!is_array($raw) || $raw === []) {
            return [];
        }

        $first = reset($raw);
        // 已是二维数组：原样返回
        if (is_array($first) && !array_key_exists('cells', $first)) {
            return array_values(array_filter($raw, 'is_array'));
        }

        $rows = [];
        foreach ($raw as $row) {
            if (!is_array($row)) {
                continue;
            }
            // cells 有两种合法形态：后台表单给的**多行文本**（按行拆），
            // 或接口/蓝图直接给的**数组**（原样用）。后者以前会被强转成字符串，
            // 触发 "Array to string conversion" 导致整页 500（2026-12-14 实测踩到）。
            $cellRaw = $row['cells'] ?? '';
            if (is_array($cellRaw)) {
                $cells = array_values(array_map(static fn($v): string => is_scalar($v) ? (string) $v : '', $cellRaw));
            } else {
                $cells = $this->splitLines((string) $cellRaw);
            }
            if ($cells !== []) {
                $rows[] = $cells;
            }
        }

        return $rows;
    }

    /**
     * 标题拆词（hero `reveal=words` 用）
     *
     * 中日韩按**字**拆（中文没有空格，逐字上浮才有节奏），拉丁按**空格**拆；
     * 拉丁词保留尾随空格，模板里靠 `white-space: pre` 保住词间距，避免英文单词粘连。
     *
     * @param string $text
     * @return string[]
     */
    protected function splitWords(string $text): array
    {
        if (trim($text) === '') {
            return [];
        }

        $out = [];
        $buf = '';
        $flush = static function () use (&$out, &$buf): void {
            if ($buf === '') {
                return;
            }
            foreach (preg_split('/(?<=\s)/u', $buf, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $piece) {
                $out[] = $piece;
            }
            $buf = '';
        };

        foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $ch) {
            // CJK 统一表意文字 + 日文假名：逐字
            if (preg_match('/[\x{3400}-\x{9FFF}\x{F900}-\x{FAFF}\x{3040}-\x{30FF}]/u', $ch)) {
                $flush();
                $out[] = $ch;
            } else {
                $buf .= $ch;
            }
        }
        $flush();

        return $out;
    }

    /**
     * 内容类型注册表（`app/sys/config/sitecontent.php`）
     *
     * 类型清单只在这一处维护：频道页、面包屑、列表区块下拉、sitemap 都读它。
     * 直接读文件而不走 `config()`：生成器/脚本等裸 App 引导下 `app/sys/config/*` 未加载。
     *
     * @return array<int,array> 键 = type 值
     */
    protected function contentTypes(): array
    {
        static $cache = null;
        if ($cache === null) {
            $all   = \base\PlatformConfig::get('sitecontent');
            $cache = (array) ($all['types'] ?? []);
        }

        return $cache;
    }

    /**
     * 单个类型定义；未登记返回空数组（不猜默认）
     *
     * @param int $type
     * @return array
     */
    protected function contentType(int $type): array
    {
        return (array) ($this->contentTypes()[$type] ?? []);
    }

    /**
     * 类型的频道页配置（path / name / title / subtitle）；无频道页返回空数组
     *
     * @param int $type
     * @return array
     */
    protected function channelOf(int $type): array
    {
        $channel = $this->contentType($type)['channel'] ?? null;

        return is_array($channel) ? $channel : [];
    }

    /**
     * 类型的频道路径（如 `/products`）；无频道页返回空串
     *
     * @param int $type
     * @return string
     */
    protected function channelUrl(int $type): string
    {
        return (string) ($this->channelOf($type)['path'] ?? '');
    }

    /**
     * 类型的中文名（后台与面包屑用）
     *
     * @param int $type
     * @return string
     */
    protected function typeLabel(int $type): string
    {
        return (string) ($this->contentType($type)['label'] ?? '内容');
    }

    /**
     * 分类自身 + 所有后代分类 id（BFS，防止无限递归）
     *
     * @param int $categoryId
     * @return int[]
     */
    protected function categoryDescendantIds(int $categoryId): array
    {
        $ids = [$categoryId];
        $frontier = [$categoryId];
        while ($frontier !== []) {
            $children = SiteContentCategory::where('site_id', $this->site->id)
                ->whereIn('parent_id', $frontier)
                ->where('status', 1)
                ->whereNull('delete_time')
                ->column('id');
            $children = array_values(array_diff(array_map('intval', $children), $ids));
            if ($children === []) {
                break;
            }
            $ids = array_merge($ids, $children);
            $frontier = $children;
        }

        return $ids;
    }

    /**
     * 取内容列表（案例/新闻），供 case-list / news-list 区块使用
     *
     * @param int    $type  1=案例 2=新闻 3=单页
     * @param int    $limit 条数
     * @param string $category 分类（空=不限）
     * @return array
     */
    protected function contents(int $type, int $limit = 6, string $category = ''): array
    {
        $query = SiteContent::where('site_id', $this->site->id)
            ->where('type', $type)
            ->where('status', 1)
            ->whereNull('delete_time');

        $this->publishedOnly($query);

        if ($category !== '') {
            // 分类参数按 slug 解析成 category_id（含所有后代分类）。
            // 只按旧文本列 category 过滤会让“分类页/案例列表”在新数据上永远空，
            // 因为新写入只回填 category_id，category 文本是历史兜底字段。
            $cat = SiteContentCategory::where('site_id', $this->site->id)
                ->where('slug', $category)
                ->whereNull('delete_time')
                ->find();
            if ($cat) {
                $query->whereIn('category_id', $this->categoryDescendantIds((int) $cat->id));
            } else {
                $query->where('category', $category);
            }
        }

        $items = $query->order('sortid asc, publish_at desc, id desc')
            ->limit($limit)
            ->select()
            ->toArray();

        return $this->attachCategoryNames($items);
    }

    /**
     * 为内容列表补 `category_name`
     *
     * 分类以 `category_id` 为准（分类表）；旧数据的 `category` 文本作为兜底，
     * 保证迁移期与未回填的记录仍能显示分类。
     *
     * @param array $items
     * @return array
     */
    protected function attachCategoryNames(array $items): array
    {
        $ids = [];
        foreach ($items as $k => $item) {
            // 统一发布时间：publish_at 为 datetime 字符串，create_time 为时间戳
            $publish = $item['publish_at'] ?? '';
            $ts = is_numeric($publish) ? (int) $publish : ($publish ? (int) strtotime((string) $publish) : 0);
            if (!$ts) {
                $ts = (int) ($item['create_time'] ?? time());
            }
            $items[$k]['publish_date'] = $ts ? date('Y-m-d', $ts) : '';

            $id = (int) ($item['category_id'] ?? 0);
            if ($id > 0) {
                $ids[$id] = true;
            }
        }

        if ($ids === []) {
            return $items;
        }

        $map = SiteContentCategory::whereIn('id', array_keys($ids))->column('name', 'id');

        foreach ($items as $k => $item) {
            $id = (int) ($item['category_id'] ?? 0);
            $items[$k]['category_name'] = (string) ($map[$id] ?? ($item['category'] ?? ''));
        }

        return $items;
    }

    /**
     * 读取站点菜单（按位置），组树并处理链接
     *
     * - 外链（http/https）原样保留；
     * - `#anchor` 转成「回首页再定位」（`{$base}/?site=xx#anchor`）；
     * - `/x` 补应用根与调试参数；
     * - `_blank` 之外一律 `_self`（防脏值）。
     *
     * @param string $position header / footer
     * @return array
     */
    protected function navigation(string $position = 'header'): array
    {
        $rows = SiteMenu::where('site_id', $this->site->id)
            ->where('position', $position)
            ->where('status', 1)
            ->whereNull('delete_time')
            ->order('sortid asc, id asc')
            ->select()
            ->toArray();

        if ($rows === []) {
            return [];
        }

        $base  = $this->siteBase();
        $query = app()->isDebug() && input('get.site')
            ? '?site=' . urlencode((string) input('get.site'))
            : '';

        // 当前路径（不含应用根与 query）：用于给菜单项打「当前页」标记。
        // 例：访问 `/siteweb/p/samples` → pathinfo 为 `p/samples` → 归一化成 `/p/samples`
        $currentPath = '/' . ltrim((string) request()->pathinfo(), '/');

        foreach ($rows as $i => $row) {
            $url = (string) $row['url'];

            // 先按**原始 url** 判当前页（此时还没拼 base/query，比对最干净）
            $rows[$i]['active'] = $this->menuMatchesPath($url, $currentPath);

            if (preg_match('#^https?://#i', $url)) {
                // 外链原样
            } elseif ($url !== '' && $url[0] === '#') {
                $rows[$i]['url'] = $base . '/' . $query . $url;
            } elseif ($url !== '' && $url[0] === '/') {
                $sep = strpos($url, '?') === false ? '?' : '&';
                $rows[$i]['url'] = $base . $url . ($query !== '' ? $sep . ltrim($query, '?') : '');
            }

            $rows[$i]['target']   = ($row['target'] ?? '_self') === '_blank' ? '_blank' : '_self';
            $rows[$i]['children'] = [];
        }

        // 组树：先把子项按父级归组，再递归挂载（PHP 数组按值传递，不能"先入树后改"）
        $index = [];
        foreach ($rows as $i => $row) {
            $index[(int) $row['id']] = $i;
        }

        $children = [];
        $roots    = [];
        foreach ($rows as $row) {
            $pid = (int) $row['parent_id'];
            if ($pid > 0 && isset($index[$pid])) {
                $children[$pid][] = $row;
            } else {
                $roots[] = $row;
            }
        }

        $build = static function (array $row) use (&$build, $children): array {
            $row['children'] = $children[(int) $row['id']] ?? [];
            foreach ($row['children'] as $k => $child) {
                $row['children'][$k] = $build($child);
            }

            return $row;
        };

        $markCurrent = static function (array $row) use (&$markCurrent): array {
            $childCurrent = false;
            foreach ($row['children'] as $k => $child) {
                $row['children'][$k] = $markCurrent($child);
                if (!empty($row['children'][$k]['current'])) {
                    $childCurrent = true;
                }
            }
            // current = 自己命中 或 任一子项命中（父项据此显示展开态/高亮）
            $row['current'] = !empty($row['active']) || $childCurrent;

            return $row;
        };

        return array_map($markCurrent, array_map($build, $roots));
    }

    /**
     * 菜单 url 是否命中当前路径（2026-12-02）
     *
     * 只做"页面级"比对：外链一律不命中；`#anchor` 只在首页命中；
     * 站内路径去 query 后逐字比（`/p/samples` vs pathinfo `p/samples`）。
     *
     * @param string $url        菜单原始 url
     * @param string $currentPath 已归一化的当前路径（形如 `/p/samples`，首页为 `/`）
     * @return bool
     */
    protected function menuMatchesPath(string $url, string $currentPath): bool
    {
        $url = trim($url);
        if ($url === '') {
            return false;
        }

        // 外链：不参与当前页高亮
        if (preg_match('#^https?://#i', $url) || str_starts_with($url, '//')) {
            return false;
        }

        // 纯 `#`：只是"下拉父项"的占位地址，不该被当成当前页（否则首页时父项也高亮）
        if ($url === '#') {
            return false;
        }

        // 纯锚点 `#pricing` / `/#pricing`：服务端拿不到浏览器的 fragment，
        // 若按"首页即命中"处理，首页上所有锚点菜单会同时高亮（2026-12-07 修复）。
        // 锚点只用于页内跳转，不参与"当前页"标记；当前页高亮交给真实页面路径。
        if ($url[0] === '#' || str_starts_with($url, '/#')) {
            return false;
        }

        $path = (string) (parse_url($url, PHP_URL_PATH) ?? $url);
        if ($path === '') {
            return false;
        }

        return rtrim($path, '/') === rtrim($currentPath, '/');
    }

    /**
     * 内页导航上下文：与首页 `nav` 区块共用同一套数据（菜单表 + CTA 配置）
     *
     * 内页（案例列表/详情）是独立模板，不能走区块树；用 `{include file="block/nav" /}`
     * 复用同一模板，变量由本方法提供，保证全站导航一致。
     *
     * @return array
     */
    protected function navContext(): array
    {
        $nav = SiteBlock::where('site_id', $this->site->id)
            ->where('block_type', 'nav')
            ->where('status', 1)
            ->whereNull('delete_time')
            ->order('sortid asc, id asc')
            ->find();

        return [
            'menus' => $this->navigation('header'),
            'pages' => SitePage::where('site_id', $this->site->id)
                ->where('status', 1)
                ->whereNull('delete_time')
                ->order('sortid asc, id asc')
                ->select()
                ->toArray(),
            'props' => $nav ? $this->decodeConfig((string) $nav->config) : [],
        ];
    }

    /**
     * 已到发布时间的条件（publish_at 为空或 <= 当前时间）
     *
     * 后台仍可在列表看到未来内容；前台列表/详情/Feed 不提前露出。
     *
     * @param mixed $query
     * @return mixed
     */
    protected function publishedOnly($query)
    {
        return $query->where(function ($q) {
            $q->whereNull('publish_at')->whereOr('publish_at', '<=', date('Y-m-d H:i:s'));
        });
    }

    /**
     * 内容预览签名（2026-12-02）
     *
     * 草稿（status=0）与"未到发布时间"的内容默认前台不可见，但运营需要发布前看效果。
     * 实际算法在 `utils\site\SitePreview`（后台"预览"按钮也用同一份，避免两处漂移）。
     *
     * @param int $contentId 内容主键
     * @param int $ttl       有效期（秒）
     * @return string
     */
    protected function previewToken(int $contentId, int $ttl = \utils\site\SitePreview::DEFAULT_TTL): string
    {
        return \utils\site\SitePreview::token((int) $this->site->id, $contentId, $ttl);
    }

    /**
     * 校验预览签名
     *
     * @param int    $contentId 内容主键
     * @param string $token     链接里的 preview 参数
     * @return bool
     */
    protected function verifyPreviewToken(int $contentId, string $token): bool
    {
        return \utils\site\SitePreview::verify((int) $this->site->id, $contentId, $token);
    }

    /**
     * 主题 CSS 的带版本地址；default（无主题文件）返回空串
     *
     * 抽成方法而不是在模板里拼：模板里要拼 `$site['theme_code']` 与版本号，
     * 可读性差且容易漏转义。
     *
     * @return string
     */
    protected function themeCssUrl(): string
    {
        $code = strtolower(trim((string) ($this->site->theme_code ?? 'default')));
        if ($code === '' || $code === 'default') {
            return '';
        }

        return site_asset('/static/site/theme/' . $code . '.css');
    }

    /**
     * 渲染 404 落地页并抛出 404 响应（2026-12-01）
     *
     * 为什么不用 `abort(404)`：框架默认错误页不像站点（没有导航/页脚），
     * 访客直接关页面。这里用当前骨架渲染，保留站点头尾与「返回首页」。
     *
     * 只适用于**站点上下文已就绪**的控制器（`$this->site` 存在）；
     * `SiteResolver` 里站点未解析时的 404 仍用 `abort()`（没有站点可渲染）。
     *
     * @param string $message 展示给访客的说明
     * @return never
     */
    protected function notFound(string $message = '你访问的页面不存在或已下线'): void
    {
        $html = $this->renderWithSkeleton(
            View::fetch('page/404', [
                'message'    => $message,
                'base'       => $this->siteBase(),
                'site_query' => app()->isDebug() && input('get.site')
                    ? '?site=' . urlencode((string) input('get.site'))
                    : '',
            ]),
            // 2026-12-04：404 也要带站点自定义 CSS（此前只传 seo_title/canonical，
            // 导致品牌页头/页脚按默认骨架裸排版，站点 CSS 完全没加载）
            ['seo_title' => '页面不存在', 'canonical' => '', 'css_url' => $this->cssUrl('404')]
        );

        throw new \think\exception\HttpResponseException(
            response($html, 404, [
                'Content-Type'  => 'text/html; charset=utf-8',
                // 404 不收录
                'X-Robots-Tag'  => 'noindex, nofollow',
            ])
        );
    }

    /**
     * 站点主域名（canonical 用）
     *
     * 优先级：`site_domain.is_primary=1` 且启用 → 其余启用绑定（id 最小）
     * → `site.domain`（历史字段）→ 当前请求 Host（本地/未绑域名）。
     *
     * @return string 纯主机名
     */
    protected function primaryHost(): string
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }

        // 用全限定名而不是 `use`：本文件被并行会话频繁覆盖，import 容易丢（曾导致
        // `Class "app\siteweb\controller\SiteDomain" not found`）；全限定名最稳。
        $row = \data\model\SiteDomain::where('site_id', $this->site->id)
            ->where('status', 1)
            ->whereNull('delete_time')
            ->order('is_primary desc, id asc')
            ->find();

        $host = $row ? trim((string) $row->domain) : '';
        if ($host === '') {
            $host = trim((string) ($this->site->domain ?? ''));
        }
        if ($host === '') {
            $host = (string) request()->host();
        }

        return $cache = $host;
    }

    /**
     * 规范地址（canonical）：主域名 + 路径
     *
     * `$path` 只传路径部分（如 `/cases`、`/c/foo`），**不带 query** ——
     * 分页与筛选参数不进 canonical，避免同一页被拆成多份。
     *
     * @param string $path 站内路径；空 = 站点根
     * @return string
     */
    protected function canonicalUrl(string $path = ''): string
    {
        $scheme = (string) request()->scheme() ?: 'http';
        $url    = $scheme . '://' . $this->primaryHost();

        if ($path !== '') {
            $url .= '/' . ltrim($path, '/');
        }

        return $url;
    }

    /**
     * 自定义 CSS 地址：带上当前页面 slug 与调试站参数
     *
     * @param string $pageSlug 页面路径标识；空串=只加载全站片段
     * @return string
     */
    protected function cssUrl(string $pageSlug = ''): string
    {
        $params = [];
        if ($pageSlug !== '') {
            $params['page'] = $pageSlug;
        }
        if (app()->isDebug() && input('get.site')) {
            $params['site'] = (string) input('get.site');
        }
        // CSS 片段新增/重建后 id 变，URL 跟着变，浏览器不会继续用旧样式
        $version = (int) SiteCss::where('site_id', (int) $this->site->id)
            ->whereNull('delete_time')
            ->max('id');
        $params['v'] = $version > 0 ? $version : 1;

        return $this->siteBase() . '/Css/site'
            . ($params ? '?' . http_build_query($params) : '');
    }

    /**
     * 自定义 JS 地址（2026-12-02）
     *
     * 与 `cssUrl()` 同构：带当前页面 slug 与片段版本号（`site_js` 最大 id）。
     * 片段新增/重建后 id 变、URL 跟着变，浏览器不会继续执行旧脚本。
     *
     * @param string $pageSlug 页面标识（空=只输出全站片段）
     * @return string
     */
    protected function jsUrl(string $pageSlug = ''): string
    {
        $params = [];
        if ($pageSlug !== '') {
            $params['page'] = $pageSlug;
        }
        if (app()->isDebug() && input('get.site')) {
            $params['site'] = (string) input('get.site');
        }

        $version = (int) SiteJs::where('site_id', (int) $this->site->id)
            ->whereNull('delete_time')
            ->max('id');
        $params['v'] = $version > 0 ? $version : 1;

        return $this->siteBase() . '/Js/site'
            . ($params ? '?' . http_build_query($params) : '');
    }

    /**
     * 生成 JSON-LD 结构化数据（GEO：面向 AI 搜索与富结果）
     *
     * 基础图固定包含 Organization + WebSite；页面有 FAQ 区块时附 FAQPage；
     * 内页可传 CollectionPage / Article / BreadcrumbList 等额外节点。
     *
     * @param array $extra 额外 @graph 节点
     * @return string
     */
    /**
     * 站点扩展配置（cd_site.extra，JSON 文本列）
     *
     * 2026-12-02 加：站点级零散配置（统计 ID、预览开关等）不值得各占一个字段，
     * 统一放这个 JSON 里。解析失败一律返回空数组 —— 配置写错不该让整站 500。
     *
     * @return array
     */
    protected function siteExtra(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }

        $raw = trim((string) ($this->site->extra ?? ''));
        if ($raw === '') {
            return $cache = [];
        }

        $data = json_decode($raw, true);

        return $cache = (is_array($data) ? $data : []);
    }

    /**
     * 统计脚本（按站点配置注入）
     *
     * 支持的写法（`extra.analytics`）：
     *   · `G-XXXXXXX`   → 按 GA4 注入 gtag.js
     *   · `https://...` → 直接作为脚本地址（Umami/Matomo 等自托管）
     *   · 32 位十六进制 → 百度统计 ID，注入 hm.js（也可写 `hm:<id>`）
     *
     * 另有 `extra.baidu_push`（2026-12-16 加）：置 1 时注入百度站长「自动推送」JS。
     * 这段 push.js 是通用代码、不含站点密钥，靠 Referer 归属站点；访客访问即提交 URL，
     * 对应 SOP 第十二步「网页有自动推送功能」。主动推送 API 见 ops/baidu-push.php。
     *
     * 没有配置就返回空串，模板那边原样输出即可（不会多一个空标签）。
     *
     * @return string
     */
    protected function analyticsHtml(): string
    {
        $html = '';
        $val  = trim((string) ($this->siteExtra()['analytics'] ?? ''));

        if ($val !== '') {
            $safe = htmlspecialchars($val, ENT_QUOTES, 'UTF-8');

            if (preg_match('#^https?://#i', $val)) {
                $html .= '<script defer src="' . $safe . '"></script>';
            } elseif (preg_match('/^(?:hm[:\/])?([0-9a-f]{32})$/i', $val, $m)) {
                // 百度统计：hm.js?<32 位 ID>
                $html .= '<script>var _hmt=_hmt||[];(function(){var hm=document.createElement("script");'
                    . 'hm.src="https://hm.baidu.com/hm.js?' . $m[1] . '";'
                    . 'var s=document.getElementsByTagName("script")[0];s.parentNode.insertBefore(hm,s);})();</script>';
            } else {
                // GA4（测量 ID 形如 G-XXXXXXX；GTM 也可用同一段）
                $html .= '<script async src="https://www.googletagmanager.com/gtag/js?id=' . $safe . '"></script>'
                    . '<script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}'
                    . 'gtag("js",new Date());gtag("config","' . $safe . '");</script>';
            }
        }

        if (!empty($this->siteExtra()['baidu_push'])) {
            $html .= '<script>(function(){var bp=document.createElement("script");'
                . 'var p=window.location.protocol.split(":")[0];'
                . 'bp.src=p==="https"?"https://zz.bdstatic.com/linksubmit/push.js"'
                . ':"http://push.zhanzhang.baidu.com/push.js";'
                . 'var s=document.getElementsByTagName("script")[0];s.parentNode.insertBefore(bp,s);})();</script>';
        }

        return $html;
    }

    /**
     * 社交主页 URL（用于 JSON-LD 的 Organization.sameAs）
     *
     * 为什么从页脚取而不是加站点字段：企业站习惯把社交账号放在页脚（菜单或
     * footer-links 区块），这里按**已知社交域名白名单**从两处 URL 里挑出来。
     * 零新增字段，运营照常维护页脚即可；没配就不输出 sameAs。
     *
     * @return array<int,string>
     */
    protected function socialProfiles(): array
    {
        $hosts = [
            'weibo.com', 'weibo.cn', 'linkedin.com', 'youtube.com', 'youtu.be',
            'facebook.com', 'twitter.com', 'x.com', 'instagram.com',
            'douyin.com', 'tiktok.com', 'bilibili.com', 'zhihu.com',
            'xiaohongshu.com', 'weixin.qq.com', 'wechat.com', 'github.com',
        ];

        $found = [];

        $collect = static function (string $url) use (&$found, $hosts): void {
            $url = trim($url);
            if ($url === '' || !preg_match('#^https?://#i', $url)) {
                return;
            }
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            if ($host === '') {
                return;
            }
            foreach ($hosts as $h) {
                if ($host === $h || str_ends_with($host, '.' . $h)) {
                    $found[$url] = true;
                    return;
                }
            }
        };

        try {
            // ① 页脚菜单
            $menus = SiteMenu::where('site_id', (int) $this->site->id)
                ->where('position', 'footer')
                ->where('status', 1)
                ->whereNull('delete_time')
                ->select();
            foreach ($menus as $menu) {
                $collect((string) $menu->url);
            }

            // ② 页脚链接区块
            $blocks = SiteBlock::where('site_id', (int) $this->site->id)
                ->where('block_type', 'footer-links')
                ->where('status', 1)
                ->whereNull('delete_time')
                ->select();
            foreach ($blocks as $block) {
                $cfg = $this->decodeConfig((string) $block->config);
                foreach ((array) ($cfg['items'] ?? []) as $item) {
                    $collect((string) ($item['url'] ?? ''));
                }
            }
        } catch (\Throwable $e) {
            // 取不到就不输出 sameAs：结构化数据不能因为一次查询失败让整页 500
        }

        return array_keys($found);
    }

    /**
     * 软件/产品结构化数据节点（由 extra.software 配置，未配置则不输出）
     *
     * 走 extra 而不是硬编码：Base 是站群通用控制器，产品信息属于站点级事实，
     * 应由各站在 cd_site.extra 里维护（与 favicon / analytics / translate 同一套位置）。
     * 字段白名单 + 类型收敛，避免把任意配置塞进 JSON-LD 形成非法 schema。
     *
     * 可用键：name / applicationCategory / operatingSystem / description /
     * softwareVersion / license / downloadUrl / installUrl / price / priceCurrency
     *
     * @return array|null
     */
    protected function softwareNode(string $domain, string $siteName): ?array
    {
        $cfg = $this->siteExtra()['software'] ?? null;
        if (!is_array($cfg) || $cfg === []) {
            return null;
        }

        $node = [
            '@type'     => 'SoftwareApplication',
            '@id'       => $domain . '/#software',
            'name'      => trim((string) ($cfg['name'] ?? '')) ?: $siteName,
            'url'       => $domain . '/',
            'publisher' => ['@id' => $domain . '/#organization'],
        ];

        $stringKeys = [
            'applicationCategory', 'operatingSystem', 'description',
            'softwareVersion', 'license', 'downloadUrl', 'installUrl',
        ];
        foreach ($stringKeys as $key) {
            $val = trim((string) ($cfg[$key] ?? ''));
            if ($val !== '') {
                $node[$key] = $val;
            }
        }

        // 描述缺省用站点 seo_description，别让节点只剩一个名字
        if (!isset($node['description'])) {
            $desc = trim((string) ($this->site->seo_description ?? ''));
            if ($desc !== '') {
                $node['description'] = $desc;
            }
        }

        $price = trim((string) ($cfg['price'] ?? ''));
        if ($price !== '') {
            $node['offers'] = [
                '@type'         => 'Offer',
                'price'         => $price,
                'priceCurrency' => trim((string) ($cfg['priceCurrency'] ?? '')) ?: 'CNY',
            ];
        }

        return $node;
    }

    protected function jsonLd(array $extra = []): string
    {
        $domain   = rtrim((string) request()->domain(), '/');
        $siteName = (string) $this->site->name;

        $org = [
            '@type' => 'Organization',
            '@id'   => $domain . '/#organization',
            'name'  => $siteName,
            'url'   => $domain . '/',
        ];

        $logo = (string) $this->site->logo;
        if ($logo !== '' && $this->isSafeAssetUrl($logo)) {
            // logo 可能是 OSS/CDN 的绝对地址，不能再拼一次域名（否则输出 http://hosthttps://...）
            $org['logo'] = $this->absoluteUrl($logo);
        }
        if ((string) $this->site->phone !== '') {
            $org['telephone'] = (string) $this->site->phone;
        }
        if ((string) $this->site->email !== '') {
            $org['email'] = (string) $this->site->email;
        }
        if ((string) $this->site->address !== '') {
            $org['address'] = [
                '@type'          => 'PostalAddress',
                'streetAddress'  => (string) $this->site->address,
                'addressCountry' => 'CN',
            ];
        }

        // sameAs：官网/社交主页互相指向，是 AI 判断"这是哪家公司"的实体锚点。
        // 数据从页脚菜单与 footer-links 区块里按社交域名白名单提取（见 socialProfiles）。
        $sameAs = $this->socialProfiles();
        if ($sameAs !== []) {
            $org['sameAs'] = array_values($sameAs);
        }

        $website = [
            '@type'     => 'WebSite',
            '@id'       => $domain . '/#website',
            'name'      => $siteName,
            'url'       => $domain . '/',
            'publisher' => ['@id' => $domain . '/#organization'],
        ];

        $graph = [$org, $website];

        // 产品/软件结构化数据：站点在 extra.software 配了才输出（见 softwareNode）
        $software = $this->softwareNode($domain, $siteName);
        if ($software !== null) {
            $graph[] = $software;
        }

        // FAQPage：让 AI 搜索直接抽取问答
        if ($this->faqItems !== []) {
            $questions = [];
            foreach ($this->faqItems as $item) {
                $q = trim((string) ($item['q'] ?? ''));
                $a = trim((string) ($item['a'] ?? ''));
                if ($q === '' || $a === '') {
                    continue;
                }
                $questions[] = [
                    '@type'          => 'Question',
                    'name'           => $q,
                    'acceptedAnswer' => ['@type' => 'Answer', 'text' => $a],
                ];
            }
            if ($questions !== []) {
                $graph[] = ['@type' => 'FAQPage', 'mainEntity' => $questions];
            }
        }

        foreach ($extra as $node) {
            if (is_array($node) && $node !== []) {
                $graph[] = $node;
            }
        }

        $json = (string) json_encode(
            ['@context' => 'https://schema.org', '@graph' => $graph],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );

        // 防 XSS：JSON-LD 内不允许出现 </script>
        return str_replace('</', '<\/', $json);
    }
}
