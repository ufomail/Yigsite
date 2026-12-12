<?php
namespace app\admin\service;
//@gen:block use_block
use data\service\SiteBlockService as BaseSiteBlockService;
use think\Collection;
//@gen:end use_block

/**
 * SiteBlockService 业务层服务
 * 继承数据层 SiteBlockService，可在本类中添加业务逻辑或覆盖基类行为
 */
class SiteBlockService extends BaseSiteBlockService
{
    //@gen:keep customer_code_here
    /**
     * 区块区域白名单（顺序 = 「区块编排」面板里分区的展示顺序）
     *
     * 与前台渲染基类 `app/siteweb/controller/Base` 对齐，但**不是同一个常量**：
     *   · `header/main/aside-left/aside-right/footer` 五个骨架区域由 `Base::REGIONS` 定；
     *   · `banner`（2026-12-03）是"主区之上的通栏区"：前台由 `renderPage()` 拼在 main 之前、
     *     频道/列表/详情页由 `Page.php` 取外壳页的 banner 区，**不进 `Base::REGIONS`**（骨架无独立占位）。
     *
     * 加新值前先确认前台有对应渲染入口 —— 否则就是"存得进去、前台不渲染"。
     */
    public const REGIONS = ['header', 'banner', 'main', 'aside-left', 'aside-right', 'footer'];

    /** 区域中文名（面板分组标题） */
    public const REGION_LABELS = [
        'header'      => '页头',
        'banner'      => 'Banner 区',
        'main'        => '主区',
        'aside-left'  => '左栏',
        'aside-right' => '右栏',
        'footer'      => '页脚',
    ];

    /** 区域说明（面板里的小字：告诉运营"这一区在页面的哪个位置"） */
    public const REGION_HINTS = [
        'header'      => '页面顶部，通常只有导航。',
        'banner'      => '主区之上的通栏横幅：频道/列表页会用它替代自动生成的标题条，普通页面渲染在主区之前。',
        'main'        => '页面主体，从上到下依次渲染。',
        'aside-left'  => '主区左侧，与主区并排。',
        'aside-right' => '主区右侧，与主区并排。',
        'footer'      => '页面底部，通常放页脚链接与版权。',
    ];

    /**
     * 可新建的布局节点类型（与 `Base::wrapLayout()` 的分支一一对应）
     *
     * 2026-12-02：编排面板支持"新建布局容器"，把区块拖进容器就能做非等分/混排版式。
     */
    public const LAYOUT_TYPES = ['stack', 'grid', 'split', 'container', 'tabs', 'collapse'];

    /** 布局类型 → 中文名（新建时的默认标题） */
    public const LAYOUT_LABELS = [
        'stack'     => '纵向堆叠',
        'grid'      => '栅格',
        'split'     => '分栏',
        'container' => '容器',
        'tabs'      => '页签',
        'collapse'  => '折叠',
    ];

    /** 布局类型 → 默认列数（grid 用 cols；split 用 ratio，这里给 grid 的默认值） */
    public const LAYOUT_DEFAULT_COLS = [
        'stack'     => 1,
        'grid'      => 2,
        'split'     => 2,
        'container' => 1,
        'tabs'      => 1,
        'collapse'  => 1,
    ];

    /**
     * 区域 → 骨架能力键
     *
     * 前台把左/右栏合并渲染进同一个 `$region_aside`（见 `layout/*.html`），
     * 所以"骨架是否支持侧栏"只有一个答案，用 `aside` 表达。
     *
     * Banner 区（2026-12-03）跟随主区能力：它渲染在主区之前、没有独立骨架占位，
     * 骨架能渲染主区就一定能渲染 Banner 区；`landing` 等精简骨架也不必单列。
     *
     * @param string $region 区域键
     * @return string header / main / aside / footer（未知区域原样返回）
     */
    public static function capabilityOf(string $region): string
    {
        if ($region === 'banner') {
            return 'main';
        }

        return in_array($region, ['aside-left', 'aside-right'], true) ? 'aside' : $region;
    }

    /**
     * 骨架能力表（`app/sys/config/syslayout.php`，事实源在 `extend/base/config/`）
     *
     * 经 `base\PlatformConfig` 读取而不走 `config()`：与 `Base::contentTypes()` 同口径 ——
     * 在 CLI/裸引导下 `app/sys/config/*` 未必加载，交付产物则没有 `app/sys`。
     *
     * @return array<string, array{regions: string[], label: string, note: string}>
     */
    public static function layoutCapabilities(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $all = \base\PlatformConfig::get('syslayout');

        $cache = [];
        foreach ($all as $key => $def) {
            $cache[(string) $key] = [
                'regions' => array_values(array_map('strval', (array) ($def['regions'] ?? []))),
                'label'   => (string) ($def['label'] ?? $key),
                'note'    => (string) ($def['note'] ?? ''),
            ];
        }

        return $cache;
    }

    /**
     * 解析某页最终用哪个骨架（与 `siteweb/Base::resolveLayout()` 同一优先级）
     *
     * 优先级：页面 `layout_key`（非 default）> 站点 `layout_key`（非 default）> 主题 skeleton > default。
     *
     * @param string $pageLayout 页面 layout_key
     * @param string $siteLayout 站点 layout_key
     * @param string $themeCode  站点 theme_code
     * @return string 骨架键
     */
    public static function resolveLayoutKey(string $pageLayout, string $siteLayout, string $themeCode): string
    {
        $pick = static fn (string $v): string => (trim($v) !== '' && trim($v) !== 'default') ? trim($v) : '';

        $key = $pick($pageLayout);
        if ($key === '') {
            $key = $pick($siteLayout);
        }
        if ($key === '') {
            $all = \base\PlatformConfig::get('systhemelayout');
            $def = $all[strtolower(trim($themeCode))] ?? $all['__default'] ?? [];
            $key = (string) ($def['skeleton'] ?? 'default');
        }
        if ($key === '' || !isset(self::layoutCapabilities()[$key])) {
            return 'default';
        }

        return $key;
    }

    // =====================================================================
    // 三层继承：本页设置 → 用途默认页 → 站点默认页（2026-12-03）
    // =====================================================================

    /**
     * 可继承上级默认的区域（与 siteweb `Base::INHERIT_REGIONS` 同源，改一处必须改另一处）
     *
     * 只有页头 / Banner / 页脚：它们是"页面框架"，全站统一是常态；
     * main 是页面自有内容、aside 属于页面内容性质，都不继承。
     */
    public const INHERIT_REGIONS = ['header', 'banner', 'footer'];

    /** 页面「默认用途」枚举（与 `cd_field default_scope` 选项、siteweb Base 同源） */
    public const DEFAULT_SCOPES = [
        'site'    => '站点默认',
        'channel' => '频道列表默认',
        'detail'  => '详情页默认',
        'page'    => '普通页面默认',
    ];

    /**
     * 按「默认用途」取站点内的来源页（同用途多页时按 sortid/id 取第一条）
     *
     * @param int    $siteId 站点主键
     * @param string $scope  用途键
     * @return array|null 页面行
     */
    public static function defaultPageByScope(int $siteId, string $scope): ?array
    {
        if ($scope === '' || !isset(self::DEFAULT_SCOPES[$scope])) {
            return null;
        }
        $page = \data\model\SitePage::where('site_id', $siteId)
            ->where('default_scope', $scope)
            ->where('status', 1)
            ->whereNull('delete_time')
            ->order('sortid asc, id asc')
            ->find();

        return $page ? $page->toArray() : null;
    }

    /**
     * 站点首页（站点默认页未设时的兜底，与前台 `Base::siteDefaultPageId()` 一致）
     *
     * @param int $siteId 站点主键
     * @return array|null 页面行
     */
    public static function homePageOf(int $siteId): ?array
    {
        $page = \data\model\SitePage::where('site_id', $siteId)
            ->where('is_home', 1)
            ->where('status', 1)
            ->whereNull('delete_time')
            ->order('sortid asc, id asc')
            ->find();

        return $page ? $page->toArray() : null;
    }

    /**
     * 页面的类型作用域（与前台 `Base::pageTypeScope()` 判定一致）
     *
     * 页面 slug 与内容频道同名（如 `news`）视为「频道」用途，让 `/p/news` 与 `/news`
     * 的继承来源一致；首页不套类型默认。
     *
     * @param array $page 页面行
     * @return string '' / channel / page
     */
    public static function pageTypeScopeOf(array $page): string
    {
        if ((int) ($page['is_home'] ?? 0) === 1) {
            return '';
        }
        $slug = trim((string) ($page['slug'] ?? ''));
        if ($slug === '') {
            return 'page';
        }
        $file = root_path() . 'app' . DIRECTORY_SEPARATOR . 'sys' . DIRECTORY_SEPARATOR . 'config'
            . DIRECTORY_SEPARATOR . 'sitecontent.php';
        $cfg = is_file($file) ? (array) require $file : [];
        $channels = (array) ($cfg['channels'] ?? []);

        return isset($channels[$slug]) ? 'channel' : 'page';
    }

    /**
     * 多页 × 多区域的「有可渲染内容 / 放置条数」一次性取回（面板用，避免 N+1）
     *
     * 一次继承面板要判断 3 个来源页 × 3 个可继承区域 = 9 组"有没有内容"，
     * 逐组查就是 ~20 条 SQL；这里合并成「放置 1 条 + 启用区块 1 条」，口径与前台
     * `placedBlocks()` 一致（放置 status=1 且区块 status=1 才算有内容）。
     *
     * @param int[]    $pageIds 页面主键集合
     * @param string[] $regions 区域键集合
     * @return array<int,array<string,array{has:bool,count:int}>>
     */
    public static function regionContentMatrix(array $pageIds, array $regions): array
    {
        $pageIds = array_values(array_unique(array_filter(
            array_map('intval', $pageIds),
            static fn (int $id): bool => $id > 0
        )));
        $regions = array_values(array_unique(array_filter(array_map('strval', $regions))));

        $matrix = [];
        foreach ($pageIds as $pageId) {
            foreach ($regions as $region) {
                $matrix[$pageId][$region] = ['has' => false, 'count' => 0];
            }
        }
        if ($pageIds === [] || $regions === []) {
            return $matrix;
        }

        $placements = \data\model\SiteBlockPlacement::whereIn('page_id', $pageIds)
            ->whereIn('region', $regions)
            ->where('status', 1)
            ->whereNull('delete_time')
            ->field('page_id, region, block_id')
            ->select()
            ->toArray();
        if ($placements === []) {
            return $matrix;
        }

        $blockIds = array_values(array_unique(array_map(
            static fn (array $p): int => (int) ($p['block_id'] ?? 0),
            $placements
        )));
        $enabled = [];
        if ($blockIds !== []) {
            $ids = \data\model\SiteBlock::whereIn('id', $blockIds)
                ->where('status', 1)
                ->whereNull('delete_time')
                ->column('id');
            $enabled = array_flip(array_map('intval', (array) $ids));
        }

        foreach ($placements as $placement) {
            $pageId = (int) ($placement['page_id'] ?? 0);
            $region = (string) ($placement['region'] ?? '');
            if (!isset($matrix[$pageId][$region])) {
                continue;
            }
            $matrix[$pageId][$region]['count']++;
            if (isset($enabled[(int) ($placement['block_id'] ?? 0)])) {
                $matrix[$pageId][$region]['has'] = true;
            }
        }

        return $matrix;
    }

    /**
     * 本页显式关闭继承的区域（`cd_site_page.inherit_off` JSON 数组）
     *
     * @param string $raw 原始字段值
     * @return string[] 只返回合法区域键
     */
    public static function decodeInheritOff(string $raw): array
    {
        $raw = trim($raw);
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
     * 面板用的继承信息（每个可继承区域的来源链 + 生效来源 + 告警）
     *
     * @param array $page   页面行
     * @param int   $pageId 页面主键
     * @param int   $siteId 站点主键
     * @return array
     */
    public static function inheritanceInfo(array $page, int $pageId, int $siteId): array
    {
        $scope       = self::pageTypeScopeOf($page);
        $typeDefault = $scope !== '' ? self::defaultPageByScope($siteId, $scope) : null;
        $siteScopePage = self::defaultPageByScope($siteId, 'site');
        $siteDefault = $siteScopePage ?? self::homePageOf($siteId);
        $offRegions  = self::decodeInheritOff((string) ($page['inherit_off'] ?? ''));

        // 一次取回"本页 + 类型默认 + 站点默认"三个来源在三个可继承区域的内容情况（避免逐条查的 N+1）
        $matrix = self::regionContentMatrix(
            array_filter([
                $pageId,
                $typeDefault === null ? 0 : (int) $typeDefault['id'],
                $siteDefault === null ? 0 : (int) $siteDefault['id'],
            ]),
            self::INHERIT_REGIONS
        );
        $hasContent = static fn (int $pid, string $region): bool => (bool) ($matrix[$pid][$region]['has'] ?? false);
        $countOf    = static fn (int $pid, string $region): int => (int) ($matrix[$pid][$region]['count'] ?? 0);

        $regions = [];
        foreach (self::INHERIT_REGIONS as $region) {
            $chain = [];
            if ($typeDefault !== null) {
                $chain[] = [
                    'page_id'    => (int) $typeDefault['id'],
                    'title'      => (string) $typeDefault['title'],
                    'role'       => $scope,
                    'role_label' => self::DEFAULT_SCOPES[$scope] ?? $scope,
                    'has_items'  => $hasContent((int) $typeDefault['id'], $region),
                ];
            }
            if ($siteDefault !== null) {
                $chain[] = [
                    'page_id'    => (int) $siteDefault['id'],
                    'title'      => (string) $siteDefault['title'],
                    'role'       => 'site',
                    'role_label' => self::DEFAULT_SCOPES['site'],
                    'has_items'  => $hasContent((int) $siteDefault['id'], $region),
                ];
            }

            $off    = in_array($region, $offRegions, true);
            $source = null;
            if (!$off) {
                foreach ($chain as $candidate) {
                    if ($candidate['has_items']) {
                        $source = $candidate;
                        break;
                    }
                }
            }
            $regions[$region] = [
                'key'           => $region,
                'label'         => self::REGION_LABELS[$region] ?? $region,
                'off'           => $off,
                'off_int'       => $off ? 1 : 0,
                'self_has_items' => $hasContent($pageId, $region),
                'self_count'    => $countOf($pageId, $region),
                'chain'         => $chain,
                'source'        => $source,
                'source_label'  => $source === null
                    ? ''
                    : $source['title'] . '（' . $source['role_label'] . '）',
            ];
        }

        // —— 告警：同用途重复 / 缺站点默认 ——
        $warnings = [];
        $dupes = \data\model\SitePage::where('site_id', $siteId)
            ->where('default_scope', '<>', '')
            ->whereNotNull('default_scope')
            ->where('status', 1)
            ->whereNull('delete_time')
            ->field('default_scope, COUNT(*) AS c')
            ->group('default_scope')
            ->select()
            ->toArray();
        foreach ($dupes as $row) {
            if ((int) $row['c'] > 1) {
                $scopeKey = (string) $row['default_scope'];
                $warnings[] = '站点内有 ' . (int) $row['c'] . ' 个「' . (self::DEFAULT_SCOPES[$scopeKey] ?? $scopeKey)
                    . '」页面，按排序取第一条生效，建议只保留一个';
            }
        }
        if ($siteDefault === null) {
            $warnings[] = '本站点没有「站点默认」页，也没有首页：页头/页脚/Banner 无处继承';
        } elseif ($siteScopePage === null) {
            $warnings[] = '未设「站点默认」页，当前按首页「' . (string) $siteDefault['title'] . '」兜底（与旧行为一致）';
        }

        // 本页自己的用途提示（被别的页面继承时，运营要知道"改这里会影响别人"）
        $pageScope = trim((string) ($page['default_scope'] ?? ''));
        // 类型展示名（"首页 / 频道列表页 / 详情页 / 普通页面"，注意与"角色名"区分：
        // 角色名是 DEFAULT_SCOPES 里的「频道列表默认」，展示"本页类型"时不该带"默认"两字）
        $typeLabels = ['' => '首页', 'channel' => '频道列表页', 'detail' => '详情页', 'page' => '普通页面'];

        return [
            'type_scope'   => $scope,
            'type_label'   => $typeLabels[$scope] ?? $scope,
            'page_scope'   => $pageScope,
            'page_scope_label' => self::DEFAULT_SCOPES[$pageScope] ?? '',
            'type_default' => $typeDefault === null ? null : [
                'page_id' => (int) $typeDefault['id'],
                'title'   => (string) $typeDefault['title'],
                'role_label' => self::DEFAULT_SCOPES[$scope] ?? $scope,
            ],
            'site_default' => $siteDefault === null ? null : [
                'page_id' => (int) $siteDefault['id'],
                'title'   => (string) $siteDefault['title'],
                'is_fallback_home' => $siteScopePage === null,
            ],
            'regions'  => $regions,
            'warnings' => $warnings,
        ];
    }

    /**
     * 「区块排序」面板快照（放置关系驱动，2026-12-01）
     *
     * 返回五块内容：
     *   · `panels`  —— 该骨架**会渲染**的区域（每条带 items，根节点 + subs 子树）；
     *   · `hidden`  —— 该骨架**不渲染**、但当前页确实放着区块的区域（只读提示，别让运营以为丢了）；
     *   · `pool`    —— 本站点**还没放到本页**的区块（可拖入复用）；
     *   · `layout`  —— 骨架键/名称/说明，供面板标题与提示；
     *   · `inherit` —— 三层继承信息（2026-12-03）：每个可继承区域的来源链与生效来源。
     *
     * @param int $pageId 页面主键
     * @param int $siteId 站点主键
     * @return array
     */
    public static function placementSnapshot(int $pageId, int $siteId): array
    {
        $page = \data\model\SitePage::find($pageId);
        $site = \data\model\Site::find($siteId);

        $layoutKey   = self::resolveLayoutKey(
            (string) ($page->layout_key ?? ''),
            (string) ($site->layout_key ?? ''),
            (string) ($site->theme_code ?? '')
        );
        $capability  = self::layoutCapabilities()[$layoutKey] ?? ['regions' => self::REGIONS, 'label' => $layoutKey, 'note' => ''];
        $supported   = $capability['regions'];
        // 骨架若把 aside 整个省掉，aside-left/aside-right 两个区域一起判定为"不支持"
        $isSupported = static fn (string $region): bool => in_array(self::capabilityOf($region), $supported, true);

        // —— 本页的放置关系 ——
        $placements = \data\model\SiteBlockPlacement::where('page_id', $pageId)
            ->whereNull('delete_time')
            ->order('sortid asc, id asc')
            ->select()
            ->toArray();

        $blockIds = array_values(array_unique(array_map(
            static fn (array $p): int => (int) ($p['block_id'] ?? 0),
            $placements
        )));
        $blocks = $blockIds === [] ? [] : \data\model\SiteBlock::whereIn('id', $blockIds)
            ->whereNull('delete_time')
            ->select()
            ->toArray();
        $blockMap = [];
        foreach ($blocks as $block) {
            $block['display_name'] = self::displayName($block);
            $blockMap[(int) $block['id']] = $block;
        }

        // 组树（parent_id 指向父**区块** id）
        $children = [];
        $roots    = [];
        foreach ($placements as $p) {
            $bid = (int) ($p['block_id'] ?? 0);
            if (!isset($blockMap[$bid])) {
                continue;   // 区块已删：放置行留着也不显示
            }
            $row = $blockMap[$bid];
            $row['placement_id'] = (int) $p['id'];
            $row['region']       = (string) $p['region'];
            $row['parent_id']    = (int) $p['parent_id'];
            $row['sortid']       = (int) $p['sortid'];
            $row['place_status'] = (int) $p['status'];
            // 布局节点把栅格列数放在 config.cols（前台 wrapLayout() 读它），面板要显示出来
            $row['layout_cols']  = 0;
            if (($row['node_type'] ?? 'block') === 'layout') {
                $cfg = json_decode((string) ($row['config'] ?? ''), true);
                $row['layout_cols'] = (int) (is_array($cfg) ? ($cfg['cols'] ?? 0) : 0);
            }

            $pid = (int) $row['parent_id'];
            if ($pid > 0 && isset($blockMap[$pid])) {
                $children[$pid][] = $row;
            } else {
                $roots[] = $row;
            }
        }

        // 2026-12-02：改成**完整树**（children 递归），不再展平 subs ——
        // 编排面板要支持把区块拖进布局容器（grid/split/…），展平后前端拿不到层级。
        $attach = function (array $row, int $depth) use (&$attach, $children): array {
            $row['depth']    = $depth;
            $row['children'] = [];
            foreach ($children[(int) $row['id']] ?? [] as $child) {
                $row['children'][] = $attach($child, $depth + 1);
            }

            return $row;
        };
        $roots = array_map(static fn (array $row): array => $attach($row, 0), $roots);

        // —— 按区域分组 ——
        $byRegion  = [];
        foreach (self::REGIONS as $key) {
            $byRegion[$key] = [];
        }
        foreach ($roots as $row) {
            $region = (string) ($row['region'] ?? '');
            if (!isset($byRegion[$region])) {
                $byRegion[$region] = [];
            }
            $byRegion[$region][] = $row;
        }

        $panels = [];
        $hidden = [];
        foreach (self::REGIONS as $key) {
            $items = $byRegion[$key] ?? [];
            if ($isSupported($key)) {
                $panels[] = [
                    'key'   => $key,
                    'label' => self::REGION_LABELS[$key] ?? $key,
                    'hint'  => self::REGION_HINTS[$key] ?? '',
                    'items' => $items,
                ];
            } elseif ($items !== []) {
                // 骨架不显示、但确实放着区块：单独列出（只读），换骨架后自动回到面板
                $hidden[] = [
                    'key'   => $key,
                    'label' => self::REGION_LABELS[$key] ?? $key,
                    'items' => $items,
                ];
            }
        }

        // —— 区块池：本站点还没放到本页的区块 ——
        $placedIds = array_values(array_filter($blockIds));
        $poolQuery = \data\model\SiteBlock::where('site_id', $siteId)
            ->whereNull('delete_time')
            ->order('id desc');
        if ($placedIds !== []) {
            $poolQuery->whereNotIn('id', $placedIds);
        }
        $poolRows = $poolQuery->select()->toArray();

        // 每个池内区块"已被几个页面用着"（帮助判断是否在复用）
        $poolIds   = array_map(static fn (array $r): int => (int) $r['id'], $poolRows);
        $usageMap  = [];
        if ($poolIds !== []) {
            $usage = \data\model\SiteBlockPlacement::whereIn('block_id', $poolIds)
                ->whereNull('delete_time')
                ->field('block_id, COUNT(*) AS c')
                ->group('block_id')
                ->select()
                ->toArray();
            foreach ($usage as $u) {
                $usageMap[(int) $u['block_id']] = (int) $u['c'];
            }
        }
        $pool = [];
        foreach ($poolRows as $row) {
            $row['display_name'] = self::displayName($row);
            $row['used_pages']   = $usageMap[(int) $row['id']] ?? 0;
            // 池里的区块**不属于本页**：把旧列（cd_site_block.region/parent_id/sortid）清掉，
            // 否则面板会显示它在"别的页面"的区域与 sortid，误导用户（2026-12-01 实测：
            // 池里出现 data-region="footer"，前端据此以为它已在本页页脚）
            $row['region']    = '';
            $row['parent_id'] = 0;
            $row['sortid']    = 0;
            $pool[] = $row;
        }

        return [
            'layout' => [
                'key'   => $layoutKey,
                'label' => $capability['label'],
                'note'  => $capability['note'],
                'regions' => $supported,
            ],
            'panels' => $panels,
            'hidden' => $hidden,
            'pool'   => $pool,
            'total'  => count($placements),
            // 三层继承信息（2026-12-03）：面板据此显示"本区未设置时继承自谁 / 已关闭继承"
            'inherit' => self::inheritanceInfo(
                $page ? $page->toArray() : [],
                $pageId,
                $siteId
            ),
        ];
    }

    /**
     * 保存「放置关系」（拖入 / 拖出 / 排序 / 换区域）
     *
     * ## 契约
     *
     * `$items`   = 面板上**可见区域**里的区块，按显示顺序：`[{block_id, region, parent_id}]`；
     * `$removed` = 被拖出页面的区块 id（解除本页放置，但**不删区块**，它会回到区块池）；
     * 未出现在两者中的放置**原样保留** —— 这点很关键：骨架不显示的区域（如通栏骨架下的左栏）
     * 不会出现在 `$items` 里，若按"未提交即删除"处理，切一次骨架就会把区块全清掉。
     *
     * ## 落库
     *
     * 服务端按 `(region, parent_id)` 分组重排 `sortid = 10,20,30…`；新增的放置写 `status=1`。
     *
     * @param int   $pageId 页面主键
     * @param int   $siteId 站点主键（越权兜底：区块必须属于本站）
     * @param array $items  放置数据（顺序即目标顺序）
     * @param array $removed 要解除放置的区块 id
     * @return array{added:int, updated:int, removed:int}
     * @throws \RuntimeException 校验不通过（消息可直接展示给用户）
     */
    public static function savePlacement(int $pageId, int $siteId, array $items, array $removed = []): array
    {
        $page = \data\model\SitePage::find($pageId);
        if (!$page) {
            throw new \RuntimeException('页面不存在或已被删除，请刷新列表后重试');
        }

        // 本站点全部区块（判断归属 + 拿 display_name 之类的兜底不需要，这里只要 id 集合）
        $siteBlocks = \data\model\SiteBlock::where('site_id', $siteId)
            ->whereNull('delete_time')
            ->column('id');
        $siteBlockIds = array_flip(array_map('intval', $siteBlocks));

        $existed = [];
        foreach (\data\model\SiteBlockPlacement::where('page_id', $pageId)->whereNull('delete_time')->select()->toArray() as $p) {
            $existed[(int) $p['block_id']] = $p;
        }

        // —— 第一遍：校验 + 建目标状态 ——
        //
        // 2026-12-02 支持**新建布局节点**：前端拖拽时可以在任意区域插入一个 grid/split/… 容器，
        // 把它作为 `block_id=0 + temp_id` 提交；服务端按提交顺序创建（前序保证父在前），
        // 拿到真实 id 后再落放置关系。这样"取消编辑"不会留下空容器（全在这一次事务里）。
        $plan = [];   // key => ['block_id','temp_id','region','parent_key','sortid','layout']
        $seen = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new \RuntimeException('排序数据格式不正确');
            }
            $blockId   = (int) ($item['block_id'] ?? 0);
            $tempId    = trim((string) ($item['temp_id'] ?? ''));
            $region    = (string) ($item['region'] ?? '');
            $parentKey = self::parentKeyOf($item['parent_id'] ?? 0);

            if (!in_array($region, self::REGIONS, true)) {
                throw new \RuntimeException('不支持的区块区域：' . $region);
            }

            if ($blockId > 0) {
                if (!isset($siteBlockIds[$blockId])) {
                    throw new \RuntimeException('区块 #' . $blockId . ' 不属于当前站点（可能已被删除），请关闭弹窗重开');
                }
                $key = 'b' . $blockId;
                if (isset($seen[$key])) {
                    throw new \RuntimeException('区块 #' . $blockId . ' 在提交数据里出现了两次，请关闭弹窗重开');
                }
                $seen[$key] = true;
                $plan[$key] = [
                    'block_id'   => $blockId,
                    'temp_id'    => '',
                    'region'     => $region,
                    'parent_key' => $parentKey,
                    'sortid'     => 0,
                    'layout'     => null,
                ];
                continue;
            }

            // —— 新建布局节点 ——
            if ($tempId === '') {
                throw new \RuntimeException('新建节点缺少临时标识（temp_id）');
            }
            if ((string) ($item['node_type'] ?? '') !== 'layout') {
                throw new \RuntimeException('只能新建「布局」节点；内容区块请从区块池拖入');
            }
            $layoutType = (string) ($item['layout_type'] ?? '');
            if (!in_array($layoutType, self::LAYOUT_TYPES, true)) {
                throw new \RuntimeException('不支持的布局类型：' . $layoutType
                    . '（可选：' . implode(' / ', self::LAYOUT_TYPES) . '）');
            }
            $cols = (int) ($item['cols'] ?? 0);
            if (!in_array($cols, [1, 2, 3, 4], true)) {
                $cols = self::LAYOUT_DEFAULT_COLS[$layoutType] ?? 2;
            }
            $key = 't' . $tempId;
            if (isset($seen[$key])) {
                throw new \RuntimeException('新建节点 ' . $tempId . ' 出现了两次，请关闭弹窗重开');
            }
            $seen[$key] = true;
            $title = trim((string) ($item['title'] ?? ''));
            $plan[$key] = [
                'block_id'   => 0,
                'temp_id'    => $tempId,
                'region'     => $region,
                'parent_key' => $parentKey,
                'sortid'     => 0,
                'layout'     => [
                    'type'  => $layoutType,
                    'cols'  => $cols,
                    'title' => $title !== '' ? $title : (self::LAYOUT_LABELS[$layoutType] ?? '布局'),
                ],
            ];
        }

        // 父子必须同区域 + 防环
        foreach ($plan as $key => $node) {
            $pkey = $node['parent_key'];
            if ($pkey === '0') {
                continue;
            }
            $parentRegion = null;
            if (isset($plan[$pkey])) {
                $parentRegion = $plan[$pkey]['region'];
            } else {
                $pbid = self::keyToBlockId($pkey);
                if ($pbid > 0 && isset($existed[$pbid])) {
                    $parentRegion = (string) ($existed[$pbid]['region'] ?? '');
                }
            }
            if ($parentRegion === null) {
                throw new \RuntimeException('父级节点 ' . $pkey . ' 不在本次提交里，也不在当前页面');
            }
            if ($parentRegion !== $node['region']) {
                throw new \RuntimeException('区域不一致：' . $key . ' 必须与它的父节点在同一区域');
            }
        }
        foreach ($plan as $key => $node) {
            $cursor = $node['parent_key'];
            $hops   = 0;
            $max    = count($plan) + count($existed) + 1;
            while ($cursor !== '0' && $hops <= $max) {
                if ($cursor === $key) {
                    throw new \RuntimeException('层级异常：节点 ' . $key . ' 的父级链出现循环');
                }
                if (isset($plan[$cursor])) {
                    $cursor = $plan[$cursor]['parent_key'];
                } else {
                    $pbid   = self::keyToBlockId($cursor);
                    $cursor = ($pbid > 0 && isset($existed[$pbid]))
                        ? self::parentKeyOf($existed[$pbid]['parent_id'] ?? 0)
                        : '0';
                }
                $hops++;
            }
        }

        // —— 落库（一次事务） ——
        $added = $updated = $removedCount = $created = 0;
        $removedIds = array_values(array_unique(array_map('intval', $removed)));

        \think\facade\Db::transaction(static function () use (
            $pageId, $siteId, $plan, $existed, $removedIds, &$added, &$updated, &$removedCount, &$created
        ): void {
            // 1) 创建新布局节点（按提交顺序；前序保证父在前，父亲建好才建子）
            $idMap = [];   // plan key => 真实 block_id
            foreach ($plan as $key => $node) {
                if ($node['block_id'] > 0) {
                    $idMap[$key] = $node['block_id'];
                    continue;
                }
                $parentKey     = $node['parent_key'];
                $parentBlockId = 0;
                if ($parentKey !== '0') {
                    $parentBlockId = $idMap[$parentKey] ?? self::keyToBlockId($parentKey);
                }
                $block = \data\model\SiteBlock::create([
                    'site_id'     => $siteId,
                    'page_id'     => $pageId,
                    'parent_id'   => $parentBlockId,
                    'region'      => $node['region'],
                    'node_type'   => 'layout',
                    'layout_type' => $node['layout']['type'],
                    'block_type'  => '',
                    'block_key'   => 'layout-' . $node['layout']['type'] . '-' . substr(md5(uniqid('', true)), 0, 6),
                    'title'       => $node['layout']['title'],
                    'config'      => json_encode(['cols' => (int) $node['layout']['cols']], JSON_UNESCAPED_UNICODE),
                    'sortid'      => 0,
                    'status'      => 1,
                ]);
                $idMap[$key] = (int) $block->id;
                $created++;
            }

            // 2) 把所有父级 key 解析成真实 block_id，再按 (region, parent) 分组重排 sortid
            $groups = [];
            $seqMap = [];
            foreach ($plan as $key => $node) {
                $parentKey = $node['parent_key'];
                $parentId  = $parentKey === '0' ? 0 : ($idMap[$parentKey] ?? self::keyToBlockId($parentKey));
                $seen2     = $node['region'] . '|' . $parentId;
                $seqMap[$seen2] = ($seqMap[$seen2] ?? 0) + 10;
                $groups[$key]   = ['block_id' => $idMap[$key], 'region' => $node['region'],
                    'parent_id' => $parentId, 'sortid' => $seqMap[$seen2]];
            }

            // 3) 解除放置（软删，保留痕迹：换骨架/误拖可恢复）
            foreach ($removedIds as $bid) {
                if (!isset($existed[$bid])) {
                    continue;
                }
                \data\model\SiteBlockPlacement::where('id', (int) $existed[$bid]['id'])
                    ->update(['delete_time' => time()]);
                unset($existed[$bid]);
                $removedCount++;
            }

            // 4) 新增 / 更新放置
            foreach ($groups as $row) {
                $bid = $row['block_id'];
                if (isset($existed[$bid])) {
                    $old = $existed[$bid];
                    if ((string) $old['region'] === $row['region']
                        && (int) $old['parent_id'] === $row['parent_id']
                        && (int) $old['sortid'] === $row['sortid']) {
                        continue;
                    }
                    \data\model\SiteBlockPlacement::where('id', (int) $old['id'])->update([
                        'region'    => $row['region'],
                        'parent_id' => $row['parent_id'],
                        'sortid'    => $row['sortid'],
                    ]);
                    $updated++;
                    continue;
                }
                \data\model\SiteBlockPlacement::create([
                    'block_id'  => $bid,
                    'page_id'   => $pageId,
                    'region'    => $row['region'],
                    'parent_id' => $row['parent_id'],
                    'sortid'    => $row['sortid'],
                    'status'    => 1,
                ]);
                $added++;
            }
        });

        return ['added' => $added, 'updated' => $updated, 'removed' => $removedCount, 'created' => $created];
    }

    /**
     * 把提交里的 `parent_id` 归一成内部 key
     *
     * 支持三种写法：`0`（根）、数字区块 id（`12`）、前端临时标识（`new:1` / `tnew:1`）。
     *
     * @param mixed $parentId
     * @return string `0` / `b12` / `tnew:1`
     */
    private static function parentKeyOf($parentId): string
    {
        if (is_int($parentId) || is_numeric($parentId)) {
            $id = (int) $parentId;

            return $id > 0 ? 'b' . $id : '0';
        }
        $raw = trim((string) $parentId);
        if ($raw === '' || $raw === '0') {
            return '0';
        }

        return 't' . $raw;
    }

    /**
     * 内部 key → 已存在区块 id（新建节点的临时 key 返回 0）
     */
    private static function keyToBlockId(string $key): int
    {
        return str_starts_with($key, 'b') ? (int) substr($key, 1) : 0;
    }

    /**
     * 后台「区块管理」新增/修改时同步放置关系（旧表单与新模型的桥）
     *
     * 为什么需要：`cd_site_block` 的 `page_id/region/parent_id/sortid` 四个旧列仍在表单里
     * （运营习惯"建区块时就选页面"），但前台渲染已改为读 `cd_site_block_placement`。
     * 若不同步，后台新建的区块**存得进去、前台不显示** —— 这是最难察觉的一类故障。
     *
     * 同步规则（保守，只在表单给了页面时动）：
     *   · `page_id>0` 且该区块在该页还没有放置 → 新增一条放置；
     *   · 已有放置但页面变了 → 旧放置软删、按新页新增；
     *   · 页面/区域都没提交 → 不动（避免"只改标题"把放置关系清掉）。
     *
     * @param int   $blockId 区块主键
     * @param array $data    表单数据（已白名单过滤）
     * @param bool  $isUpdate 是否修改场景
     * @return void
     */
    private static function syncPlacementFromLegacyForm(int $blockId, array $data, bool $isUpdate = false): void
    {
        if ($blockId <= 0) {
            return;
        }
        if ($isUpdate && !array_key_exists('page_id', $data) && !array_key_exists('region', $data)) {
            return;
        }

        $pageId = (int) ($data['page_id'] ?? 0);
        $region = (string) ($data['region'] ?? '');
        $region = in_array($region, self::REGIONS, true) ? $region : 'main';

        $current = \data\model\SiteBlockPlacement::where('block_id', $blockId)
            ->whereNull('delete_time')
            ->select()
            ->toArray();

        if ($pageId <= 0) {
            // 表单把页面清空 = "先不放到任何页面"，但已有放置保持不动（避免误清）
            return;
        }

        foreach ($current as $p) {
            if ((int) $p['page_id'] === $pageId) {
                // 同页已放置：只同步区域/父级/排序
                \data\model\SiteBlockPlacement::where('id', (int) $p['id'])->update([
                    'region'    => $region,
                    'parent_id' => (int) ($data['parent_id'] ?? 0),
                    'sortid'    => (int) ($data['sortid'] ?? 0),
                ]);
                return;
            }
        }

        // 页变了：旧放置软删，按新页新增（一对多场景下"搬家"比"再加一处"更符合表单语义）
        foreach ($current as $p) {
            \data\model\SiteBlockPlacement::where('id', (int) $p['id'])->update(['delete_time' => time()]);
        }
        \data\model\SiteBlockPlacement::create([
            'block_id'  => $blockId,
            'page_id'   => $pageId,
            'region'    => $region,
            'parent_id' => (int) ($data['parent_id'] ?? 0),
            'sortid'    => (int) ($data['sortid'] ?? 0),
            'status'    => 1,
        ]);
    }

    /**
     * 新增区块（覆盖基类）：写库后同步放置关系
     *
     * @param array $data     表单数据
     * @param bool  $cascade  是否级联（基类语义）
     * @return int|string 主键
     */
    public static function add(array $data, bool $cascade = true): int|string
    {
        $pk = parent::add($data, $cascade);
        self::syncPlacementFromLegacyForm((int) $pk, $data, false);

        return $pk;
    }

    /**
     * 修改区块（覆盖基类）：写库后同步放置关系
     *
     * @param array $data     表单数据
     * @param bool  $cascade  是否级联（基类语义）
     * @return int|string 主键
     */
    public static function update(array $data, bool $cascade = true): int|string
    {
        $pk = parent::update($data, $cascade);
        self::syncPlacementFromLegacyForm((int) $pk, $data, true);

        return $pk;
    }

    /**
     * 区块在面板上的显示名：标题优先，空则退回块标识/类型（避免出现一排空白行）
     *
     * @param array $row cd_site_block 行
     * @return string
     */
    private static function displayName(array $row): string
    {
        $title = trim((string) ($row['title'] ?? ''));
        if ($title !== '') {
            return $title;
        }
        foreach (['block_key', 'block_type', 'layout_type'] as $key) {
            $v = trim((string) ($row[$key] ?? ''));
            if ($v !== '') {
                return $v;
            }
        }

        return '区块 #' . (string) ($row['id'] ?? '');
    }
    //@gen:end customer_code_here
}