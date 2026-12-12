<?php
/**
 * api 蓝图建站服务
 * ============================================================================
 * 一份蓝图 = 一个站点的**完整可重放定义**：
 *
 * ```json
 * {
 *   "site":       {"name":"…","code":"…","theme_code":"nova","layout_key":"default", …},
 *   "domains":    [{"domain":"www.example.com","is_primary":1}],
 *   "categories": [{"name":"制造业","slug":"manufacturing","content_type":1,
 *                   "children":[{"name":"汽车","slug":"auto"}]}],
 *   "pages": [
 *     {"title":"首页","slug":"home","is_home":1,"layout_key":"default",
 *      "blocks":[
 *        {"block_type":"nav","block_key":"nav-main","region":"header","config":{…}},
 *        {"block_type":"hero","block_key":"hero-home","region":"main","config":{…},
 *         "children":[{"block_type":"feature-grid","block_key":"feature-home","config":{…}}]}
 *      ]}
 *   ],
 *   "menus":      {"header":[{"title":"首页","url":"/"}],"footer":[…]},
 *   "contents":   [{"type":1,"title":"…","slug":"…","category_slug":"manufacturing", …}],
 *   "css":        [{"title":"品牌微调","page_slug":"","block_key":"","content":"…"}]
 * }
 * ```
 *
 * ## 幂等口径（`mode=merge`，默认）
 *
 *   · 站点按 `code` 命中 → 更新；未命中 → 新建；
 *   · 页面按 `(site_id, slug)` 命中 → 更新；未命中 → 新建；
 *   · 区块按 `(site_id, block_key)` 命中 → 更新；未命中 → 新建；
 *   · 内容按 `(site_id, slug)` 命中 → 更新；未命中 → 新建；
 *   · 分类按 `(site_id, slug)`；CSS 按 `(site_id, title)`；域名按 `domain`；
 *   · 菜单：**传了哪个位置就整体替换哪个位置**（与 `PUT /sites/{site}/menus` 同语义）。
 *
 * 因此同一份蓝图可以反复 apply：第二次起只做 update，不会重复建页/建块。
 * 需要"先校验再执行"时传 `dry_run=1`：只做结构与契约校验，不写库。
 *
 * ## 不做什么
 *
 *   · 不删除蓝图中没有的页面/区块/内容（避免一次 apply 误删人工补的内容）；
 *     需要严格覆盖时用 `prune_blocks=1` 清掉"本页本次未提交"的放置；
 *   · 不处理图片二进制：图片先用 `POST /upload/image` 上传，蓝图里写返回的 URL。
 *
 * @author guangtui
 */

namespace app\api\service;

use data\model\Site;
use data\model\SiteBlock;
use data\model\SiteBlockPlacement;
use data\model\SiteContent;
use data\model\SiteContentCategory;
use data\model\SiteCss;
use data\model\SiteDomain;
use data\model\SiteMenu;
use data\model\SitePage;
use data\service\SiteBlockService;
use data\service\SiteContentCategoryService;
use data\service\SiteContentService;
use data\service\SiteCssService;
use data\service\SiteDomainService;
use data\service\SiteMenuService;
use data\service\SitePageService;
use data\service\SiteService;
use think\exception\ValidateException;
use think\facade\Db;

class BlueprintService
{
    /** 布局容器允许的类型（与 admin 编排面板同源） */
    private const LAYOUT_TYPES = ['stack', 'grid', 'split', 'container', 'tabs', 'collapse'];

    /**
     * 应用蓝图
     *
     * @param array $bp      蓝图
     * @param array $options dry_run / mode / operator / prune_blocks
     * @return array
     */
    public static function apply(array $bp, array $options = []): array
    {
        $dryRun = !empty($options['dry_run']);
        $mode   = (string) ($options['mode'] ?? 'merge');
        if (!in_array($mode, ['merge', 'create'], true)) {
            throw new ValidateException('mode 只能是 merge / create');
        }

        $siteSpec = (array) ($bp['site'] ?? []);
        if ($siteSpec === []) {
            throw new ValidateException('blueprint.site 不能为空（至少要有 name 与 code）');
        }

        $existing = SiteApiService::findSite((string) ($siteSpec['code'] ?? ''));
        if ($existing !== null && $mode === 'create') {
            throw new ValidateException('站点已存在：' . $siteSpec['code'] . '（mode=create 不会覆盖）');
        }

        // 先做结构与契约校验：坏蓝图不进入事务，避免"建了一半再回滚"的黑盒体验
        $warnings = self::validate($bp, $existing);

        if ($dryRun) {
            return self::plan($bp, $existing, $mode, $warnings);
        }

        $summary = [
            'site'       => $existing ? 'updated' : 'created',
            'pages'      => ['created' => 0, 'updated' => 0],
            'blocks'     => ['created' => 0, 'updated' => 0],
            'placements' => ['created' => 0, 'updated' => 0],
            'contents'   => ['created' => 0, 'updated' => 0],
            'categories' => ['created' => 0, 'updated' => 0],
            'menus'      => 0,
            'css'        => ['created' => 0, 'updated' => 0],
            'domains'    => ['created' => 0, 'updated' => 0],
        ];

        $site = null;

        Db::transaction(function () use ($bp, $existing, &$site, &$summary, $options) {
            $site = self::upsertSite($bp['site'], $existing);

            self::upsertDomains($site, (array) ($bp['domains'] ?? []), $summary);

            $catMap = self::upsertCategories($site, (array) ($bp['categories'] ?? []), $summary);

            self::upsertPages($site, (array) ($bp['pages'] ?? []), $summary, !empty($options['prune_blocks']));

            $menus = (array) ($bp['menus'] ?? []);
            if ($menus !== []) {
                $summary['menus'] = self::replaceMenus($site, $menus);
            }

            self::upsertContents($site, (array) ($bp['contents'] ?? []), $catMap, $summary);

            self::upsertCss($site, (array) ($bp['css'] ?? []), $summary);

            // 事务内发布：清缓存 + 记录快照。失败不影响业务数据（发布记录是文件）
            SiteApiService::publish($site, (string) ($options['operator'] ?? ''));
        });

        return [
            'dry_run'  => false,
            'mode'     => $mode,
            'site'     => SiteApiService::siteSummary($site),
            'summary'  => $summary,
            'warnings' => $warnings,
        ];
    }

    // =====================================================================
    // 校验 / 计划
    // =====================================================================

    /**
     * 结构与契约校验
     *
     * @param array     $bp
     * @param Site|null $existing
     * @return array warnings
     */
    private static function validate(array $bp, ?Site $existing): array
    {
        $warnings = [];
        $siteSpec = (array) ($bp['site'] ?? []);

        $name = trim((string) ($siteSpec['name'] ?? ''));
        $code = trim((string) ($siteSpec['code'] ?? ''));
        if ($name === '') {
            throw new ValidateException('blueprint.site.name 不能为空');
        }
        if ($code === '' || !preg_match('/^[a-z][a-z0-9\-_]{1,31}$/', $code)) {
            throw new ValidateException('blueprint.site.code 必须是小写字母开头的 2~32 位字母/数字/连字符/下划线');
        }
        $theme = trim((string) ($siteSpec['theme_code'] ?? 'default')) ?: 'default';
        if ($theme !== 'default' && !isset(SiteApiService::themes()[$theme])) {
            throw new ValidateException('主题包不存在：' . $theme);
        }
        $layout = trim((string) ($siteSpec['layout_key'] ?? 'default')) ?: 'default';
        if (!isset(SiteApiService::layouts()[$layout])) {
            throw new ValidateException('骨架不存在：' . $layout);
        }

        $contracts = SiteApiService::blockContracts();
        $types     = SiteApiService::contentTypes();
        $pageSlugs = [];
        $blockKeys = [];

        $pages = $bp['pages'] ?? [];
        if (!is_array($pages)) {
            throw new ValidateException('blueprint.pages 必须是数组');
        }
        foreach ($pages as $pageIndex => $page) {
            if (!is_array($page)) {
                throw new ValidateException('pages[' . $pageIndex . '] 必须是对象');
            }
            $title = trim((string) ($page['title'] ?? ''));
            if ($title === '') {
                throw new ValidateException('pages[' . $pageIndex . '].title 不能为空');
            }
            $slug = SiteApiService::normalizeSlug((string) ($page['slug'] ?? ''));
            if (isset($pageSlugs[$slug])) {
                throw new ValidateException('页面 slug 重复：' . $slug);
            }
            $pageSlugs[$slug] = true;

            $pageLayout = trim((string) ($page['layout_key'] ?? 'default')) ?: 'default';
            if (!isset(SiteApiService::layouts()[$pageLayout])) {
                throw new ValidateException('页面 ' . $slug . ' 的骨架不存在：' . $pageLayout);
            }

            $blocks = self::flattenBlocks((array) ($page['blocks'] ?? []));
            if (!is_array($blocks)) {
                throw new ValidateException('页面 ' . $slug . ' 的 blocks 必须是数组');
            }
            self::validateBlockTree($blocks, '', $contracts, $blockKeys);
        }

        // 分类：递归校验 slug 唯一
        $catSlugs = [];
        self::validateCategoryTree((array) ($bp['categories'] ?? []), $catSlugs);

        // 内容
        $contents = $bp['contents'] ?? [];
        if (!is_array($contents)) {
            throw new ValidateException('blueprint.contents 必须是数组');
        }
        $contentSlugs = [];
        foreach ($contents as $index => $content) {
            if (!is_array($content)) {
                throw new ValidateException('contents[' . $index . '] 必须是对象');
            }
            $type = (int) ($content['type'] ?? 1);
            if (!isset($types[$type])) {
                throw new ValidateException('contents[' . $index . '].type 不存在：' . $type);
            }
            $title = trim((string) ($content['title'] ?? ''));
            if ($title === '') {
                throw new ValidateException('contents[' . $index . '].title 不能为空');
            }
            $slug = SiteApiService::normalizeSlug((string) ($content['slug'] ?? ''));
            if (isset($contentSlugs[$slug])) {
                throw new ValidateException('内容 slug 重复：' . $slug);
            }
            $contentSlugs[$slug] = true;
            if (!empty($content['category_slug'])) {
                $catSlug = SiteApiService::normalizeSlug((string) $content['category_slug']);
                if (!isset($catSlugs[$catSlug])) {
                    // 也可能引用数据库里已有的分类
                    $dbCat = $existing
                        ? SiteContentCategory::where('site_id', (int) $existing->id)->where('slug', $catSlug)->whereNull('delete_time')->find()
                        : null;
                    if (!$dbCat) {
                        throw new ValidateException('contents[' . $index . '].category_slug 不存在：' . $catSlug);
                    }
                }
            }
        }

        // 菜单
        $menus = $bp['menus'] ?? [];
        if ($menus !== [] && !is_array($menus)) {
            throw new ValidateException('blueprint.menus 必须是对象');
        }
        foreach (array_keys((array) $menus) as $position) {
            if (!in_array($position, ['header', 'footer'], true)) {
                throw new ValidateException('menus 只支持 header / footer，未知位置：' . $position);
            }
        }
        foreach (['header', 'footer'] as $position) {
            if (!isset($menus[$position])) {
                continue;
            }
            if (!is_array($menus[$position])) {
                throw new ValidateException('menus.' . $position . ' 必须是数组');
            }
            self::validateMenuTree($menus[$position], $position);
        }

        // CSS
        $cssRows = $bp['css'] ?? [];
        if (!is_array($cssRows)) {
            throw new ValidateException('blueprint.css 必须是数组');
        }
        foreach ($cssRows as $index => $row) {
            if (!is_array($row)) {
                throw new ValidateException('css[' . $index . '] 必须是对象');
            }
            if (trim((string) ($row['title'] ?? '')) === '') {
                throw new ValidateException('css[' . $index . '].title 不能为空');
            }
            $check = SiteApiService::validateCss((string) ($row['content'] ?? ''));
            if (!$check['ok']) {
                throw new ValidateException('css[' . $index . '] 语法异常：' . implode('；', $check['errors']));
            }
            $pageSlug = trim((string) ($row['page_slug'] ?? ''));
            if ($pageSlug !== '') {
                $pageSlug = SiteApiService::normalizeSlug($pageSlug);
                if (!isset($pageSlugs[$pageSlug])) {
                    $dbPage = $existing
                        ? SitePage::where('site_id', (int) $existing->id)->where('slug', $pageSlug)->whereNull('delete_time')->find()
                        : null;
                    if (!$dbPage) {
                        throw new ValidateException('css[' . $index . '].page_slug 指向不存在的页面：' . $pageSlug);
                    }
                }
                if (trim((string) ($row['block_key'] ?? '')) !== ''
                    && !isset($blockKeys[trim((string) $row['block_key'])])) {
                    $dbBlock = $existing
                        ? SiteBlock::where('site_id', (int) $existing->id)->where('block_key', trim((string) $row['block_key']))->whereNull('delete_time')->find()
                        : null;
                    if (!$dbBlock) {
                        throw new ValidateException('css[' . $index . '].block_key 不存在：' . $row['block_key']);
                    }
                }
            }
        }

        if ($existing && (int) $existing->status !== 1) {
            $warnings[] = '目标站点当前为停用状态，蓝图应用后仍不会对外展示';
        }

        return $warnings;
    }

    /**
     * 区块树校验（同时收集 block_key，供 CSS 引用检查）
     *
     * @param array  $blocks
     * @param string $parentRegion
     * @param array  $contracts
     * @param array  $blockKeys
     * @return void
     */
    private static function validateBlockTree(array $blocks, string $parentRegion, array $contracts, array &$blockKeys): void
    {
        foreach ($blocks as $index => $block) {
            if (!is_array($block)) {
                throw new ValidateException('blocks[' . $index . '] 必须是对象');
            }
            $nodeType = (string) ($block['node_type'] ?? 'block');
            $rawRegion = trim((string) ($block['region'] ?? ''));
            $region = $rawRegion !== '' ? $rawRegion : ($parentRegion !== '' ? $parentRegion : 'main');
            if (!in_array($region, SiteApiService::REGIONS, true)) {
                throw new ValidateException('blocks[' . $index . '].region 非法：' . $region);
            }
            if ($parentRegion !== '' && $region !== $parentRegion) {
                throw new ValidateException('blocks[' . $index . '] 与父级不在同一区域（父级 ' . $parentRegion . '，当前 ' . $region . '）');
            }

            $blockKey = trim((string) ($block['block_key'] ?? ''));
            if ($blockKey === '') {
                // 缺省自动生成，但要求蓝图里可预测 → 用类型 + 序号
                $blockKey = ($nodeType === 'layout' ? 'layout' : (string) ($block['block_type'] ?? 'block'))
                    . '-' . substr(md5(($block['title'] ?? '') . $index . $region), 0, 6);
            }
            if (isset($blockKeys[$blockKey])) {
                // 同一 block_key 允许多个页面复用（一对多放置），但定义必须一致；
                // 否则"第二页把第一页的区块参数悄悄改掉"，属于最难排查的漂移。
                $fingerprint = $nodeType . '|' . (string) ($block['block_type'] ?? '')
                    . '|' . ($block['layout_type'] ?? '') . '|'
                    . json_encode((array) ($block['config'] ?? []), JSON_UNESCAPED_UNICODE);
                if ($blockKeys[$blockKey] !== $fingerprint) {
                    throw new ValidateException(
                        '区块 block_key 重复且定义不一致：' . $blockKey
                        . '（同一 key 可跨页复用，但 block_type/config 必须一致）'
                    );
                }
            } else {
                $blockKeys[$blockKey] = $nodeType . '|' . (string) ($block['block_type'] ?? '')
                    . '|' . ($block['layout_type'] ?? '') . '|'
                    . json_encode((array) ($block['config'] ?? []), JSON_UNESCAPED_UNICODE);
            }

            if ($nodeType === 'layout') {
                $layoutType = (string) ($block['layout_type'] ?? 'grid');
                if (!in_array($layoutType, self::LAYOUT_TYPES, true)) {
                    throw new ValidateException('blocks[' . $index . '].layout_type 不存在：' . $layoutType);
                }
            } else {
                $type = (string) ($block['block_type'] ?? '');
                if (!isset($contracts[$type])) {
                    throw new ValidateException('blocks[' . $index . '].block_type 不存在：' . $type);
                }
                SiteApiService::validateBlockConfig($type, (array) ($block['config'] ?? []));
            }

            if (!empty($block['children']) && is_array($block['children'])) {
                self::validateBlockTree($block['children'], $region, $contracts, $blockKeys);
            }
        }
    }

    /**
     * 分类树校验
     *
     * @param array $cats
     * @param array $slugs
     * @return void
     */
    private static function validateCategoryTree(array $cats, array &$slugs): void
    {
        foreach ($cats as $index => $cat) {
            if (!is_array($cat)) {
                throw new ValidateException('categories[' . $index . '] 必须是对象');
            }
            if (trim((string) ($cat['name'] ?? '')) === '') {
                throw new ValidateException('categories[' . $index . '].name 不能为空');
            }
            $slug = SiteApiService::normalizeSlug((string) ($cat['slug'] ?? ''));
            if (isset($slugs[$slug])) {
                throw new ValidateException('分类 slug 重复：' . $slug);
            }
            $slugs[$slug] = true;
            if (!empty($cat['children']) && is_array($cat['children'])) {
                self::validateCategoryTree($cat['children'], $slugs);
            }
        }
    }

    /**
     * 菜单树校验
     *
     * @param array  $items
     * @param string $position
     * @return void
     */
    private static function validateMenuTree(array $items, string $position): void
    {
        foreach ($items as $index => $item) {
            if (!is_array($item)) {
                throw new ValidateException('menus.' . $position . '[' . $index . '] 必须是对象');
            }
            if (trim((string) ($item['title'] ?? '')) === '') {
                throw new ValidateException('menus.' . $position . '[' . $index . '].title 不能为空');
            }
            $url = trim((string) ($item['url'] ?? ''));
            if ($url === '') {
                throw new ValidateException('menus.' . $position . '[' . $index . '].url 不能为空');
            }
            if (preg_match('/^\s*(javascript|data|vbscript):/i', $url)) {
                throw new ValidateException('menus.' . $position . '[' . $index . '].url 协议非法');
            }
            if (!empty($item['children']) && is_array($item['children'])) {
                self::validateMenuTree($item['children'], $position);
            }
        }
    }

    /**
     * 干跑计划（不写库）
     *
     * @param array     $bp
     * @param Site|null $existing
     * @param string    $mode
     * @param array     $warnings
     * @return array
     */
    private static function plan(array $bp, ?Site $existing, string $mode, array $warnings): array
    {
        $counts = [
            'domains'    => count((array) ($bp['domains'] ?? [])),
            'pages'      => count((array) ($bp['pages'] ?? [])),
            'blocks'     => 0,
            'contents'   => count((array) ($bp['contents'] ?? [])),
            'categories' => 0,
            'menus'      => 0,
            'css'        => count((array) ($bp['css'] ?? [])),
        ];

        foreach ((array) ($bp['pages'] ?? []) as $page) {
            $counts['blocks'] += self::countBlocks((array) ($page['blocks'] ?? []));
        }
        $counts['categories'] = self::countCategories((array) ($bp['categories'] ?? []));
        foreach ((array) ($bp['menus'] ?? []) as $items) {
            $counts['menus'] += is_array($items) ? self::countMenus($items) : 0;
        }

        return [
            'dry_run'  => true,
            'mode'     => $mode,
            'site'     => [
                'code'   => (string) ($bp['site']['code'] ?? ''),
                'name'   => (string) ($bp['site']['name'] ?? ''),
                'action' => $existing ? 'update' : 'create',
            ],
            'counts'   => $counts,
            'warnings' => $warnings,
            'note'     => 'dry_run 只校验结构与契约；唯一性/写库冲突在正式 apply 时返回',
        ];
    }

    /** @param array $blocks */
    private static function countBlocks(array $blocks): int
    {
        $n = 0;
        foreach ($blocks as $block) {
            $n++;
            if (!empty($block['children']) && is_array($block['children'])) {
                $n += self::countBlocks($block['children']);
            }
        }

        return $n;
    }

    /** @param array $cats */
    private static function countCategories(array $cats): int
    {
        $n = 0;
        foreach ($cats as $cat) {
            $n++;
            if (!empty($cat['children']) && is_array($cat['children'])) {
                $n += self::countCategories($cat['children']);
            }
        }

        return $n;
    }

    /** @param array $items */
    private static function countMenus(array $items): int
    {
        $n = 0;
        foreach ($items as $item) {
            $n++;
            if (!empty($item['children']) && is_array($item['children'])) {
                $n += self::countMenus($item['children']);
            }
        }

        return $n;
    }

    // =====================================================================
    // 落库
    // =====================================================================

    /**
     * 站点 upsert
     *
     * @param array     $spec
     * @param Site|null $existing
     * @return Site
     */
    private static function upsertSite(array $spec, ?Site $existing): Site
    {
        $allowed = [
            'name', 'code', 'domain', 'theme_code', 'layout_key', 'default_lang',
            'logo', 'phone', 'email', 'address', 'icp',
            'seo_title', 'seo_keywords', 'seo_description', 'status', 'sortid',
        ];
        $defaults = [
            'name' => '', 'code' => '', 'domain' => '', 'theme_code' => 'default',
            'layout_key' => 'default', 'default_lang' => 'zh-cn', 'logo' => '',
            'phone' => '', 'email' => '', 'address' => '', 'icp' => '',
            'seo_title' => '', 'seo_keywords' => '', 'seo_description' => '',
            'status' => 1, 'sortid' => 0,
        ];

        // merge 语义：已有站点没在蓝图里写的字段保持原值，不重置为默认值
        $fields = [];
        if ($existing !== null) {
            $current = $existing->toArray();
            foreach ($allowed as $key) {
                $fields[$key] = $current[$key] ?? $defaults[$key];
            }
        }

        foreach ($allowed as $key) {
            if (!array_key_exists($key, $spec)) {
                if (!array_key_exists($key, $fields)) {
                    $fields[$key] = $defaults[$key];
                }
                continue;
            }
            $value = $spec[$key];
            if (in_array($key, ['status', 'sortid'], true)) {
                $fields[$key] = (int) $value;
            } else {
                $fields[$key] = trim((string) $value);
            }
        }
        $fields['theme_code'] = $fields['theme_code'] !== '' ? $fields['theme_code'] : 'default';
        $fields['layout_key'] = $fields['layout_key'] !== '' ? $fields['layout_key'] : 'default';
        $fields['default_lang'] = $fields['default_lang'] !== '' ? $fields['default_lang'] : 'zh-cn';

        if ($existing !== null) {
            $fields['id'] = (int) $existing->id;
            SiteService::update($fields);

            return Site::find((int) $existing->id);
        }

        $id = SiteService::add($fields);

        return Site::find($id);
    }

    /**
     * 域名 upsert
     *
     * @param Site  $site
     * @param array $domains
     * @param array $summary
     * @return void
     */
    private static function upsertDomains(Site $site, array $domains, array &$summary): void
    {
        foreach ($domains as $index => $item) {
            if (!is_array($item)) {
                throw new ValidateException('domains[' . $index . '] 必须是对象');
            }
            $domain = strtolower(trim((string) ($item['domain'] ?? '')));
            $domain = (string) preg_replace('#^https?://#', '', $domain);
            $domain = (string) preg_replace('#/.*$#', '', $domain);
            $domain = (string) preg_replace('#:\d+$#', '', $domain);
            if ($domain === '') {
                throw new ValidateException('domains[' . $index . '].domain 不能为空');
            }

            $row = SiteDomain::withTrashed()->where('domain', $domain)->find();
            $active = $row && empty($row->delete_time);
            if ($active && (int) $row->site_id !== (int) $site->id) {
                throw new ValidateException('域名已被其它站点占用：' . $domain);
            }

            // merge 语义：没写 is_primary/status 时保留原值（新建或回收站还原才用默认）
            $isPrimary = array_key_exists('is_primary', $item)
                ? !empty($item['is_primary'])
                : ($active ? (int) $row->is_primary === 1 : false);
            $status = array_key_exists('status', $item)
                ? ((int) $item['status'] ? 1 : 0)
                : ($active ? (int) $row->status : 1);

            if ($isPrimary) {
                SiteDomain::where('site_id', (int) $site->id)->update(['is_primary' => 0]);
            }

            if ($row) {
                // 唯一索引 `uq_site_domain_domain` 不含 delete_time：软删行仍占位。
                // 命中回收站里的同名域名时先还原再改归属，否则 INSERT 必撞 1062。
                if (!empty($row->delete_time)) {
                    $row->restore();
                }
                $row->save([
                    'site_id'    => (int) $site->id,
                    'is_primary' => $isPrimary ? 1 : 0,
                    'status'     => $status,
                ]);
                $summary['domains']['updated']++;
            } else {
                SiteDomain::create([
                    'site_id'    => (int) $site->id,
                    'domain'     => $domain,
                    'is_primary' => $isPrimary ? 1 : 0,
                    'status'     => isset($item['status']) ? ((int) $item['status'] ? 1 : 0) : 1,
                    'create_time' => time(),
                ]);
                $summary['domains']['created']++;
            }
        }
    }

    /**
     * 分类 upsert（递归）
     *
     * @param Site  $site
     * @param array $cats
     * @param array $summary
     * @param int   $parentId
     * @param array $map
     * @return array slug => id
     */
    private static function upsertCategories(Site $site, array $cats, array &$summary, int $parentId = 0, array $map = []): array
    {
        foreach ($cats as $index => $cat) {
            if (!is_array($cat)) {
                throw new ValidateException('categories[' . $index . '] 必须是对象');
            }
            $slug = SiteApiService::normalizeSlug((string) ($cat['slug'] ?? ''));
            $allowed = ['name', 'sortid', 'status', 'content_type', 'seo_title', 'seo_description'];
            $defaults = [
                'name' => '', 'sortid' => 0, 'status' => 1, 'content_type' => 0,
                'seo_title' => '', 'seo_description' => '',
            ];
            $existing = SiteContentCategory::where('site_id', (int) $site->id)
                ->where('slug', $slug)
                ->whereNull('delete_time')
                ->find();
            $data = [];
            if ($existing) {
                $current = $existing->toArray();
                foreach ($allowed as $key) {
                    $data[$key] = $current[$key] ?? $defaults[$key];
                }
            }
            foreach ($allowed as $key) {
                if (!array_key_exists($key, $cat)) {
                    if (!array_key_exists($key, $data)) {
                        $data[$key] = $defaults[$key];
                    }
                    continue;
                }
                $data[$key] = in_array($key, ['sortid', 'status', 'content_type'], true)
                    ? (int) $cat[$key]
                    : trim((string) $cat[$key]);
            }
            $data['site_id'] = (int) $site->id;
            $data['parent_id'] = $parentId;
            $data['slug'] = $slug;
            $data['name'] = trim((string) ($cat['name'] ?? ''));

            if ($existing) {
                $data['id'] = (int) $existing->id;
                SiteContentCategoryService::update($data);
                $map[$slug] = (int) $existing->id;
                $summary['categories']['updated']++;
                $catId = (int) $existing->id;
            } else {
                $catId = (int) SiteContentCategoryService::add($data);
                $map[$slug] = $catId;
                $summary['categories']['created']++;
            }

            if (!empty($cat['children']) && is_array($cat['children'])) {
                $map = self::upsertCategories($site, $cat['children'], $summary, $catId, $map);
            }
        }

        return $map;
    }

    /**
     * 页面 + 区块 + 放置
     *
     * @param Site  $site
     * @param array $pages
     * @param array $summary
     * @param bool  $pruneBlocks
     * @return void
     */
    private static function upsertPages(Site $site, array $pages, array &$summary, bool $pruneBlocks): void
    {
        foreach ($pages as $pageSpec) {
            $slug = SiteApiService::normalizeSlug((string) ($pageSpec['slug'] ?? ''));
            $existing = SitePage::where('site_id', (int) $site->id)
                ->where('slug', $slug)
                ->whereNull('delete_time')
                ->find();

            $allowed = [
                'title', 'slug', 'layout_key', 'is_home', 'default_scope', 'status', 'sortid',
                'seo_title', 'seo_keywords', 'seo_description',
            ];
            $defaults = [
                'title' => '', 'slug' => '', 'layout_key' => 'default', 'is_home' => 0, 'default_scope' => '',
                'status' => 1, 'sortid' => 0, 'seo_title' => '', 'seo_keywords' => '', 'seo_description' => '',
            ];
            $data = [];
            if ($existing) {
                $current = $existing->toArray();
                foreach ($allowed as $key) {
                    $data[$key] = $current[$key] ?? $defaults[$key];
                }
            }
            foreach ($allowed as $key) {
                if (!array_key_exists($key, $pageSpec)) {
                    if (!array_key_exists($key, $data)) {
                        $data[$key] = $defaults[$key];
                    }
                    continue;
                }
                $value = $pageSpec[$key];
                $data[$key] = in_array($key, ['is_home', 'status', 'sortid'], true)
                    ? (int) $value
                    : trim((string) $value);
            }
            $data['layout_key'] = $data['layout_key'] !== '' ? $data['layout_key'] : 'default';
            $data['site_id'] = (int) $site->id;
            $data['slug'] = $slug;
            // 默认用途只认登记过的枚举（2026-12-03 三层继承）
            $data['default_scope'] = trim((string) ($data['default_scope'] ?? ''));
            if ($data['default_scope'] !== '' && !isset(SiteApiService::DEFAULT_SCOPES[$data['default_scope']])) {
                throw new ValidateException(
                    '页面 ' . $slug . ' 的 default_scope 只能是：site / channel / detail / page（留空=普通页面）'
                );
            }

            if ($existing) {
                $data['id'] = (int) $existing->id;
                SitePageService::update($data);
                $pageId = (int) $existing->id;
                $summary['pages']['updated']++;
            } else {
                $pageId = (int) SitePageService::add($data);
                $summary['pages']['created']++;
            }

            if (!empty($data['is_home'])) {
                SitePage::where('site_id', (int) $site->id)->where('id', '<>', $pageId)->update(['is_home' => 0]);
            }
            // 同用途旧页的清理由数据模型 `SitePage::onAfterWrite()` 统一处理（2026-12-03）：
            // 蓝图里重复声明同一用途时，以最后应用的一页为准。

            $blocks = $pageSpec['blocks'] ?? [];
            if (!is_array($blocks)) {
                throw new ValidateException('页面 ' . $slug . ' 的 blocks 必须是数组');
            }
            $blocks = self::flattenBlocks($blocks);

            self::upsertBlockTree($site, $pageId, $blocks, 0, '', $summary);

            if ($pruneBlocks) {
                self::prunePlacements($pageId, $blocks);
            }
        }
    }

    /**
     * 把"按区域分组"的 blocks 展开成顺序数组
     *
     * 支持两种写法：
     *   · 顺序数组：[{block_type:...}, ...]（推荐，能表达 children 嵌套）
     *   · 区域分组：{"header":[{...}], "main":[{...}]}（扁平，不能嵌套容器）
     *
     * @param array $blocks
     * @return array
     */
    private static function flattenBlocks(array $blocks): array
    {
        if ($blocks === [] || array_intersect(array_keys($blocks), SiteApiService::REGIONS) === []) {
            return $blocks;
        }

        $flat = [];
        foreach ($blocks as $region => $items) {
            if (!in_array($region, SiteApiService::REGIONS, true) || !is_array($items)) {
                continue;
            }
            foreach ($items as $item) {
                if (is_array($item)) {
                    $item['region'] = $item['region'] ?? $region;
                    $flat[] = $item;
                }
            }
        }

        return $flat;
    }

    /**
     * 区块树 upsert + 放置
     *
     * @param Site   $site
     * @param int    $pageId
     * @param array  $blocks
     * @param int    $parentBlockId
     * @param string $parentRegion
     * @param array  $summary
     * @return void
     */
    private static function upsertBlockTree(
        Site $site,
        int $pageId,
        array $blocks,
        int $parentBlockId,
        string $parentRegion,
        array &$summary
    ): void {
        $sort = 10;
        foreach ($blocks as $index => $block) {
            if (!is_array($block)) {
                throw new ValidateException('block[' . $index . '] 必须是对象');
            }
            $nodeType = (string) ($block['node_type'] ?? 'block');
            $rawRegion = trim((string) ($block['region'] ?? ''));
            $region = $rawRegion !== '' ? $rawRegion : ($parentRegion !== '' ? $parentRegion : 'main');
            if (!in_array($region, SiteApiService::REGIONS, true)) {
                throw new ValidateException('block[' . $index . '] 的区域非法：' . $region);
            }
            $blockKey = trim((string) ($block['block_key'] ?? ''));
            if ($blockKey === '') {
                $blockKey = ($nodeType === 'layout' ? 'layout' : (string) ($block['block_type'] ?? 'block'))
                    . '-' . substr(md5(($block['title'] ?? '') . $index . $region), 0, 6);
            }

            $existing = SiteBlock::where('site_id', (int) $site->id)
                ->where('block_key', $blockKey)
                ->whereNull('delete_time')
                ->find();

            // merge 语义：蓝图没写的定义字段沿用已有区块，避免"只改区域/顺序"把
            // 标题、config、启停状态重置成默认值。
            if ($existing && !array_key_exists('node_type', $block)) {
                $nodeType = (string) $existing->node_type;
            }
            $type = array_key_exists('block_type', $block)
                ? (string) $block['block_type']
                : ($existing ? (string) $existing->block_type : '');

            $config = array_key_exists('config', $block)
                ? (array) $block['config']
                : ($existing ? SiteApiService::decodeConfig($existing->config) : []);

            $layoutType = '';
            if ($nodeType === 'layout') {
                $layoutType = (string) ($block['layout_type'] ?? ($existing ? (string) $existing->layout_type : 'grid'));
                $cols = array_key_exists('cols', $block)
                    ? (int) $block['cols']
                    : (int) ($config['cols'] ?? 2);
                if (!in_array($cols, [1, 2, 3, 4], true)) {
                    $cols = 2;
                }
                $config = ['cols' => $cols];
            } else {
                [$config] = SiteApiService::validateBlockConfig($type, $config);
            }

            $row = [
                'site_id'     => (int) $site->id,
                'page_id'     => $pageId,
                'parent_id'   => $parentBlockId,
                'region'      => $region,
                'node_type'   => $nodeType,
                'layout_type' => $layoutType,
                'block_type'  => $nodeType === 'layout' ? '' : $type,
                'block_key'   => $blockKey,
                'title'       => array_key_exists('title', $block)
                    ? trim((string) $block['title'])
                    : ($existing ? (string) $existing->title : ''),
                'config'      => SiteApiService::encodeConfig($config),
                'sortid'      => $sort,
                'status'      => array_key_exists('status', $block)
                    ? ((int) $block['status'] ? 1 : 0)
                    : ($existing ? (int) $existing->status : 1),
            ];

            if ($existing) {
                $row['id'] = (int) $existing->id;
                // 用数据层 update（不走 admin 的旧表单同步）：旧同步会在"区块换页"时
                // 软删该区块在其它页面的放置，破坏一对多复用。
                SiteBlockService::update($row);
                $blockId = (int) $existing->id;
                $summary['blocks']['updated']++;
            } else {
                $blockId = (int) SiteBlockService::add($row);
                $summary['blocks']['created']++;
            }

            // 放置：只动"本页 + 本区块"这一条，其它页面的复用不受影响
            $placement = SiteBlockPlacement::where('block_id', $blockId)
                ->where('page_id', $pageId)
                ->whereNull('delete_time')
                ->find();
            if ($placement) {
                $placement->save([
                    'region'    => $region,
                    'parent_id' => $parentBlockId,
                    'sortid'    => $sort,
                    'status'    => 1,
                ]);
                $summary['placements']['updated']++;
            } else {
                SiteBlockPlacement::create([
                    'block_id'  => $blockId,
                    'page_id'   => $pageId,
                    'region'    => $region,
                    'parent_id' => $parentBlockId,
                    'sortid'    => $sort,
                    'status'    => 1,
                ]);
                $summary['placements']['created']++;
            }

            if (!empty($block['children']) && is_array($block['children'])) {
                self::upsertBlockTree($site, $pageId, $block['children'], $blockId, $region, $summary);
            }

            $sort += 10;
        }
    }

    /**
     * 严格覆盖：清掉本页本次未提交的放置（只软删放置，不删区块）
     *
     * @param int   $pageId
     * @param array $blocks
     * @return void
     */
    private static function prunePlacements(int $pageId, array $blocks): void
    {
        $keep = [];
        $hasAutoKey = false;
        $walk = static function (array $items) use (&$walk, &$keep, &$hasAutoKey): void {
            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $key = trim((string) ($item['block_key'] ?? ''));
                if ($key !== '') {
                    $keep[$key] = true;
                } else {
                    // 蓝图里没写 block_key 的条目会在落库时自动生成，prune 无法对齐 → 整体跳过，
                    // 避免把"本次新建但未写 key"的区块误判成"未提交"而移除。
                    $hasAutoKey = true;
                }
                if (!empty($item['children']) && is_array($item['children'])) {
                    $walk($item['children']);
                }
            }
        };
        $walk($blocks);

        if ($keep === [] || $hasAutoKey) {
            return;
        }

        $rows = SiteBlockPlacement::where('page_id', $pageId)->whereNull('delete_time')->select()->toArray();
        $blockIds = array_map(static fn ($r) => (int) $r['block_id'], $rows);
        $keys = $blockIds === [] ? [] : SiteBlock::whereIn('id', $blockIds)->column('block_key', 'id');

        foreach ($rows as $row) {
            $key = (string) ($keys[(int) $row['block_id']] ?? '');
            if ($key !== '' && !isset($keep[$key])) {
                SiteBlockPlacement::where('id', (int) $row['id'])->update(['delete_time' => time()]);
            }
        }
    }

    /**
     * 整组替换菜单
     *
     * @param Site  $site
     * @param array $menus header/footer
     * @return int 写入条数
     */
    private static function replaceMenus(Site $site, array $menus): int
    {
        $count = 0;
        foreach (['header', 'footer'] as $position) {
            if (!isset($menus[$position])) {
                continue;
            }
            SiteMenu::where('site_id', (int) $site->id)
                ->where('position', $position)
                ->whereNull('delete_time')
                ->update(['delete_time' => time()]);

            $count += self::insertMenuTree($site, $position, (array) $menus[$position], 0);
        }

        return $count;
    }

    /**
     * 递归插入菜单
     *
     * @param Site   $site
     * @param string $position
     * @param array  $items
     * @param int    $parentId
     * @return int
     */
    private static function insertMenuTree(Site $site, string $position, array $items, int $parentId): int
    {
        $count = 0;
        $sort  = 10;
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $id = SiteMenuService::add([
                'site_id'   => (int) $site->id,
                'parent_id' => $parentId,
                'title'     => trim((string) ($item['title'] ?? '')),
                'url'       => trim((string) ($item['url'] ?? '')),
                'target'    => trim((string) ($item['target'] ?? '_self')) ?: '_self',
                'position'  => $position,
                'sortid'    => !empty($item['sortid']) ? (int) $item['sortid'] : $sort,
                'status'    => isset($item['status']) ? ((int) $item['status'] ? 1 : 0) : 1,
            ]);
            $count++;
            if (!empty($item['children']) && is_array($item['children'])) {
                $count += self::insertMenuTree($site, $position, $item['children'], (int) $id);
            }
            $sort += 10;
        }

        return $count;
    }

    /**
     * 内容 upsert
     *
     * @param Site  $site
     * @param array $contents
     * @param array $catMap
     * @param array $summary
     * @return void
     */
    private static function upsertContents(Site $site, array $contents, array $catMap, array &$summary): void
    {
        $types = SiteApiService::contentTypes();

        foreach ($contents as $index => $spec) {
            if (!is_array($spec)) {
                throw new ValidateException('contents[' . $index . '] 必须是对象');
            }

            $slug = SiteApiService::normalizeSlug((string) ($spec['slug'] ?? ''));
            $existing = SiteContent::where('site_id', (int) $site->id)
                ->where('slug', $slug)
                ->whereNull('delete_time')
                ->find();

            $type = array_key_exists('type', $spec)
                ? (int) $spec['type']
                : ($existing ? (int) $existing->type : 1);
            $title = array_key_exists('title', $spec)
                ? trim((string) $spec['title'])
                : ($existing ? (string) $existing->title : '');
            if (!isset($types[$type])) {
                throw new ValidateException('内容类型不存在：' . $type);
            }
            if ($title === '') {
                throw new ValidateException('contents[' . $index . '].title 不能为空');
            }

            $categoryId = array_key_exists('category_id', $spec)
                ? (int) $spec['category_id']
                : ($existing ? (int) $existing->category_id : 0);
            if (!empty($spec['category_slug'])) {
                $catSlug = SiteApiService::normalizeSlug((string) $spec['category_slug']);
                if (!isset($catMap[$catSlug])) {
                    $dbCat = SiteContentCategory::where('site_id', (int) $site->id)->where('slug', $catSlug)->whereNull('delete_time')->find();
                    if (!$dbCat) {
                        throw new ValidateException('内容 ' . $slug . ' 的分类不存在：' . $catSlug);
                    }
                    $categoryId = (int) $dbCat->id;
                } else {
                    $categoryId = (int) $catMap[$catSlug];
                }
            }

            $allowed = ['category', 'cover', 'summary', 'status', 'sortid', 'rating', 'client', 'result', 'source', 'author'];
            $defaults = [
                'category' => '', 'cover' => '', 'summary' => '', 'status' => 1, 'sortid' => 0,
                'rating' => 5, 'client' => '', 'result' => '', 'source' => '', 'author' => '',
            ];
            $data = [];
            if ($existing) {
                $current = $existing->toArray();
                foreach ($allowed as $key) {
                    $data[$key] = $current[$key] ?? $defaults[$key];
                }
            }
            foreach ($allowed as $key) {
                if (!array_key_exists($key, $spec)) {
                    if (!array_key_exists($key, $data)) {
                        $data[$key] = $defaults[$key];
                    }
                    continue;
                }
                $value = $spec[$key];
                $data[$key] = in_array($key, ['status', 'sortid', 'rating'], true)
                    ? (int) $value
                    : trim((string) $value);
            }
            $data['rating'] = max(1, min(5, (int) $data['rating']));
            $data['status'] = (int) $data['status'] ? 1 : 0;
            $data['site_id'] = (int) $site->id;
            $data['type'] = $type;
            $data['title'] = $title;
            $data['slug'] = $slug;
            $data['category_id'] = $categoryId;

            if (array_key_exists('body', $spec)) {
                $data['body'] = purify_html((string) $spec['body']);
            }
            if (array_key_exists('publish_at', $spec)) {
                $data['publish_at'] = self::normalizePublishAt($spec['publish_at']);
            }

            if ($existing) {
                $data['id'] = (int) $existing->id;
                SiteContentService::update($data);
                $summary['contents']['updated']++;
            } else {
                SiteContentService::add($data);
                $summary['contents']['created']++;
            }
        }
    }

    /**
     * CSS 片段 upsert
     *
     * @param Site  $site
     * @param array $rows
     * @param array $summary
     * @return void
     */
    private static function upsertCss(Site $site, array $rows, array &$summary): void
    {
        foreach ($rows as $index => $spec) {
            if (!is_array($spec)) {
                throw new ValidateException('css[' . $index . '] 必须是对象');
            }
            $title = trim((string) ($spec['title'] ?? ''));
            if ($title === '') {
                throw new ValidateException('css[' . $index . '].title 不能为空');
            }

            $existing = SiteCss::where('site_id', (int) $site->id)
                ->where('title', $title)
                ->whereNull('delete_time')
                ->find();

            $allowed = ['content', 'page_slug', 'block_key', 'status', 'sortid'];
            $defaults = ['content' => '', 'page_slug' => '', 'block_key' => '', 'status' => 1, 'sortid' => 0];
            $data = [];
            if ($existing) {
                $current = $existing->toArray();
                foreach ($allowed as $key) {
                    $data[$key] = $current[$key] ?? $defaults[$key];
                }
            }
            foreach ($allowed as $key) {
                if (!array_key_exists($key, $spec)) {
                    if (!array_key_exists($key, $data)) {
                        $data[$key] = $defaults[$key];
                    }
                    continue;
                }
                $data[$key] = in_array($key, ['status', 'sortid'], true)
                    ? (int) $spec[$key]
                    : trim((string) $spec[$key]);
            }
            $data['page_slug'] = $data['page_slug'] !== '' ? SiteApiService::normalizeSlug((string) $data['page_slug']) : '';
            $data['site_id'] = (int) $site->id;
            $data['title'] = $title;

            if ($existing) {
                $data['id'] = (int) $existing->id;
                SiteCssService::update($data);
                $summary['css']['updated']++;
            } else {
                SiteCssService::add($data);
                $summary['css']['created']++;
            }
        }
    }

    /**
     * 发布时间归一化
     *
     * @param mixed $value
     * @return string|null
     */
    private static function normalizePublishAt($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_numeric($value)) {
            return date('Y-m-d H:i:s', (int) $value);
        }
        $time = strtotime((string) $value);
        if ($time === false) {
            throw new ValidateException('publish_at 格式不正确：用 Y-m-d H:i:s 或 Y-m-d');
        }

        return date('Y-m-d H:i:s', $time);
    }
}
