<?php
/**
 * api 站点域服务
 * ============================================================================
 * 定位：把「admin 后台的站点域」包装成**面向程序的读写模型**，供 api 控制器消费。
 *
 * 三条纪律：
 *   1. **不直查业务表**：全部走 `data\model\Site*` / `data\service\Site*Service`
 *      （区块放置复用 `app\admin\service\SiteBlockService`，它是放置关系的唯一写入口）；
 *   2. **契约单一事实源**：内容类型读 `app/sys/config/sitecontent.php`，
 *      区块参数读 `app/sys/config/syssiteblock.php`，骨架读 `syslayout.php`，主题读 `systhemelayout.php`；
 *      本服务不复制这些清单，只做"读出来 → 转成 API 形状"。
 *   3. **读接口绝不写库**；写接口一律做归属校验（site_id 必须匹配）。
 *
 * @author guangtui
 */

namespace app\api\service;

use app\admin\service\SiteBlockService as AdminBlockService;
use data\model\Site;
use data\model\SiteBlock;
use data\model\SiteBlockPlacement;
use data\model\SiteContent;
use data\model\SiteContentCategory;
use data\model\SiteCss;
use data\model\SiteDomain;
use data\model\SiteFormEntry;
use data\model\SiteJs;
use data\model\SiteMenu;
use data\model\SitePage;

class SiteApiService
{
    /**
     * 前台渲染认的区域（与 `admin/service/SiteBlockService::REGIONS`、siteweb 渲染对齐）
     *
     * 2026-12-03 新增 `banner`：主区之上的通栏横幅，频道/列表页用它替代自动标题条；
     * 它不占骨架独立占位，跟随 main 能力（`SiteBlockService::capabilityOf()`）。
     */
    public const REGIONS = ['header', 'banner', 'main', 'aside-left', 'aside-right', 'footer'];

    /** 区域中文名 */
    public const REGION_LABELS = [
        'header'      => '页头',
        'banner'      => 'Banner 区',
        'main'        => '主区',
        'aside-left'  => '左栏',
        'aside-right' => '右栏',
        'footer'      => '页脚',
    ];

    /** 内容状态：0 草稿 / 1 已发布（前台还会按 publish_at 判"到点未到点"） */
    public const CONTENT_STATUS = [0 => '草稿', 1 => '已发布'];

    /**
     * 页面「默认用途」（2026-12-03 三层继承）
     *
     * 与 `admin/service/SiteBlockService::DEFAULT_SCOPES`、siteweb `Base::DEFAULT_SCOPES` 同源：
     * 页头 / Banner / 页脚 在页面没配时，按「页面用途默认页 → 站点默认页」继承。
     * 每站每种用途只保留一页（设置新的会自动解除旧的）。
     */
    public const DEFAULT_SCOPES = [
        'site'    => '站点默认',
        'channel' => '频道列表默认',
        'detail'  => '详情页默认',
        'page'    => '普通页面默认',
    ];

    // =====================================================================
    // 一、只读：配置清单（单一事实源）
    // =====================================================================

    /**
     * 内容类型清单（`app/sys/config/sitecontent.php`）
     *
     * @return array<int, array> 键 = type 值
     */
    public static function contentTypes(): array
    {
        $cfg = \base\PlatformConfig::get('sitecontent');

        return (array) ($cfg['types'] ?? []);
    }

    /**
     * 区块参数契约（`app/sys/config/syssiteblock.php`）
     *
     * @return array<string, array>
     */
    public static function blockContracts(): array
    {
        $cfg = \base\PlatformConfig::get('syssiteblock');

        return (array) ($cfg['block_types'] ?? []);
    }

    /**
     * 骨架能力表（`app/sys/config/syslayout.php`）
     *
     * @return array<string, array>
     */
    public static function layouts(): array
    {
        return \base\PlatformConfig::get('syslayout');
    }

    /**
     * 主题版式预设（`app/sys/config/systhemelayout.php`）
     *
     * @return array<string, array>
     */
    public static function themes(): array
    {
        $cfg = \base\PlatformConfig::get('systhemelayout');

        // `order_presets` / `__default` 是元数据，不是主题包；调用方通常只要主题键
        unset($cfg['order_presets'], $cfg['__default']);

        return $cfg;
    }

    /**
     * 区块动效契约（`app/sys/config/sysblockmotion.php`，真实内容在 `extend/base/config/`）
     *
     * 动效是区块 `config.motion` 的**可选附加配置**（2026-12-08 上线）：预设、触发方式、
     * 缓动与参数范围都在契约里，这里只做"读出来 → 转成 API 形状"，不复制清单。
     *
     * 为什么要暴露：渲染期对**未知预设是静默不动效**（`Base::resolveMotion()` 直接返回 []），
     * 调用方猜 key 不会得到任何报错，只会"配了没反应"。所以建站前必须能查到合法清单。
     *
     * @return array
     */
    public static function blockMotions(): array
    {
        $contract = \base\PlatformConfig::get('sysblockmotion');

        // 预设：对象转有序列表（键序 = 契约顺序 = 后台面板顺序）
        $presets = [];
        foreach ((array) ($contract['presets'] ?? []) as $key => $def) {
            $def = (array) $def;
            $presets[] = [
                'key'      => (string) $key,
                'label'    => (string) ($def['label'] ?? $key),
                'group'    => (string) ($def['group'] ?? ''),
                'note'     => (string) ($def['note'] ?? ''),
                'loop'     => !empty($def['loop']),
                'defaults' => (array) ($def['defaults'] ?? []),
            ];
        }

        // 触发方式 / 缓动：契约里是 {key: 说明} 与 {key: {label, css}}，统一摊平成 {key: label}
        $triggers = [];
        foreach ((array) ($contract['triggers'] ?? []) as $key => $label) {
            $triggers[(string) $key] = (string) $label;
        }
        $easings = [];
        foreach ((array) ($contract['easings'] ?? []) as $key => $def) {
            $easings[(string) $key] = (string) (is_array($def) ? ($def['label'] ?? $key) : $def);
        }

        return [
            'where'     => '区块 config.motion（POST /pages/{id}/blocks、PUT /blocks/{id}、POST /sites/apply 蓝图同一条 config）',
            'shorthand' => '"motion": "fade-up"（其余取默认值）',
            'presets'   => $presets,
            'triggers'  => $triggers,
            'easings'   => $easings,
            'durations' => array_values((array) ($contract['durations'] ?? [])),
            'defaults'  => (array) ($contract['defaults'] ?? []),
            'limits'    => (array) ($contract['limits'] ?? []),
            'notes'     => [
                '未知 preset = 不动效（不报错），写完请看前台源码有没有 data-motion',
                '无默认隐藏态：禁用 JS / prefers-reduced-motion: reduce 时内容完整可读',
                'hero 自带的 reveal 是区块行为、不是 motion；同一块建议只留一个主角',
            ],
        ];
    }

    /**
     * 设计变量（tokens.css 里的 `--name: value;`）
     *
     * @return array{file:string, groups:array<string,array<string,string>>, flat:array<string,string>}
     */
    public static function designTokens(): array
    {
        $file = root_path() . 'public' . DIRECTORY_SEPARATOR . 'static' . DIRECTORY_SEPARATOR . 'site'
            . DIRECTORY_SEPARATOR . 'css' . DIRECTORY_SEPARATOR . 'tokens.css';
        $css = is_file($file) ? (string) file_get_contents($file) : '';

        $groups = [];
        $flat   = [];

        // 逐段扫：`选择器 { ... }`，收集块内的自定义属性。注释先剥掉，避免把示例值当成真值。
        $clean = (string) preg_replace('#/\*.*?\*/#s', '', $css);
        if (preg_match_all('/([^{}]+)\{([^{}]*)\}/s', $clean, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $selector = trim((string) preg_replace('/\s+/', ' ', $m[1]));
                if (!preg_match_all('/--([a-zA-Z0-9\-_]+)\s*:\s*([^;]+);/', $m[2], $vars, PREG_SET_ORDER)) {
                    continue;
                }
                foreach ($vars as $v) {
                    $name  = '--' . $v[1];
                    $value = trim($v[2]);
                    $groups[$selector][$name] = $value;
                    // `:root` 是全局默认值；同名变量以后出现的覆盖（与 CSS 层叠方向一致）
                    $flat[$name] = $value;
                }
            }
        }

        return [
            'file'   => 'public/static/site/css/tokens.css',
            'groups' => $groups,
            'flat'   => $flat,
        ];
    }

    // =====================================================================
    // 二、站点
    // =====================================================================

    /**
     * 按 id / code / 主域名解析站点
     *
     * @param string $key        站点主键、code 或已绑定的域名
     * @param bool   $onlyActive 是否只允许 status=1
     * @return Site|null
     */
    public static function findSite(string $key, bool $onlyActive = false): ?Site
    {
        $key = trim($key);
        if ($key === '') {
            return null;
        }

        $site = null;
        if (ctype_digit($key)) {
            $site = Site::where('id', (int) $key)->whereNull('delete_time')->find();
        }
        if ($site === null) {
            $site = Site::where('code', $key)->whereNull('delete_time')->find();
        }
        if ($site === null) {
            // 域名兜底：域名唯一索引本身即白名单（与 siteweb/SiteResolver 同口径）
            $siteId = SiteDomain::where('domain', $key)->whereNull('delete_time')->value('site_id');
            if ($siteId) {
                $site = Site::where('id', (int) $siteId)->whereNull('delete_time')->find();
            }
        }

        if ($site !== null && $onlyActive && (int) $site->status !== 1) {
            return null;
        }

        return $site;
    }

    /**
     * 站点对外地址（生产用绑定域名；本地调试用 siteweb 单入口）
     *
     * @param Site $site
     * @return array
     */
    public static function siteUrls(Site $site): array
    {
        // 应用级覆盖优先：部署到独立域名/独立前台时，运维只改配置不改代码
        $raw = trim((string) app_cfg(null, 'front_base_url', ''));
        if ($raw === '') {
            $raw = trim((string) \app\admin\service\SiteService::visitUrl($site));
        }

        if ($raw === '') {
            // 生产未绑定域名且非调试态：没有可信前台地址，返回空串让调用方自己拼
            return ['front_base' => '', 'home' => '', 'sitemap' => '', 'rss' => '', 'css' => '', 'js' => ''];
        }

        // 调试态 visitUrl 返回 `/siteweb/?site=code`：query 必须保留在路径**后面**，
        // 不能拼成 `/siteweb/?site=code/`（否则 site 的值变成 `code/`，前台解析不到站点）。
        $query = '';
        if (str_contains($raw, '?')) {
            [$raw, $query] = explode('?', $raw, 2);
        }
        $raw    = rtrim($raw, '/');
        $suffix = $query !== '' ? '?' . $query : '';
        $home   = $raw . '/' . $suffix;
        $join   = static fn (string $path): string => $raw . $path . $suffix;

        return [
            'front_base' => $home,
            'home'       => $home,
            'sitemap'    => $join('/sitemap.xml'),
            'rss'        => $join('/rss.xml'),
            'css'        => $join('/Css/site'),
            'js'         => $join('/Js/site'),
        ];
    }

    /**
     * 站点域名列表
     *
     * @param int $siteId
     * @return array
     */
    public static function domains(int $siteId): array
    {
        return SiteDomain::where('site_id', $siteId)
            ->whereNull('delete_time')
            ->order('is_primary desc, id asc')
            ->select()
            ->toArray();
    }

    /**
     * 站点摘要（列表行 / 详情共用）
     *
     * @param Site $site
     * @return array
     */
    public static function siteSummary(Site $site): array
    {
        $siteId = (int) $site->id;

        $counts = [
            'pages'    => SitePage::where('site_id', $siteId)->count(),
            'blocks'   => SiteBlock::where('site_id', $siteId)->count(),
            'contents' => SiteContent::where('site_id', $siteId)->count(),
            'menus'    => SiteMenu::where('site_id', $siteId)->count(),
            'css'      => SiteCss::where('site_id', $siteId)->count(),
            'js'       => SiteJs::where('site_id', $siteId)->count(),
            'leads'    => SiteFormEntry::where('site_id', $siteId)->count(),
        ];

        $row = $site->toArray();
        $row['domains']   = self::domains($siteId);
        $row['counts']    = $counts;
        $row['urls']      = self::siteUrls($site);
        $row['theme']     = (string) ($site->theme_code ?: 'default');
        $row['layout']    = (string) ($site->layout_key ?: 'default');
        $row['updated_at'] = self::asDateTime($row['update_time'] ?? null);

        return $row;
    }

    /**
     * 时间字段归一为 `Y-m-d H:i:s`
     *
     * 数据层可能返回 int 时间戳，也可能被模型格式化过（本项目的 Site 模型会返回
     * `2026-12-01 19:12:37` 这种字符串）；直接 `date(..., (int)$value)` 会得到 1970。
     *
     * @param mixed $value
     * @return string|null
     */
    public static function asDateTime($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_numeric($value)) {
            return date('Y-m-d H:i:s', (int) $value);
        }

        return (string) $value;
    }

    /**
     * 站点全量上下文（AI Agent 建站/改站前的"一次性读全"）
     *
     * 内容较多但结构稳定：site / last_publish / pages（含区块计数）/ blocks / menus / categories /
     * contents（最近 10 条，全类型合计）/ css / urls / catalog。
     *
     * @param Site $site
     * @return array
     */
    public static function siteContext(Site $site): array
    {
        $siteId = (int) $site->id;

        $pages = SitePage::where('site_id', $siteId)
            ->whereNull('delete_time')
            ->order('is_home desc, sortid asc, id asc')
            ->select()
            ->toArray();

        $placements = SiteBlockPlacement::whereIn('page_id', array_map(static fn ($p) => (int) $p['id'], $pages) ?: [0])
            ->whereNull('delete_time')
            ->select()
            ->toArray();
        $placementCount = [];
        foreach ($placements as $p) {
            $placementCount[(int) $p['page_id']] = ($placementCount[(int) $p['page_id']] ?? 0) + 1;
        }
        foreach ($pages as &$page) {
            $page['block_count'] = $placementCount[(int) $page['id']] ?? 0;
            $page['url']         = '/p/' . $page['slug'];
        }
        unset($page);

        $blocks = SiteBlock::where('site_id', $siteId)
            ->whereNull('delete_time')
            ->order('region asc, sortid asc, id asc')
            ->select()
            ->toArray();
        foreach ($blocks as &$block) {
            $block['config'] = self::decodeConfig($block['config'] ?? '');
        }
        unset($block);

        $menus = self::menuTree($siteId);

        $categories = self::categoryTree($siteId);

        $contents = SiteContent::where('site_id', $siteId)
            ->whereNull('delete_time')
            ->order('type asc, sortid asc, publish_at desc, id desc')
            ->limit(10)
            ->select()
            ->toArray();

        return [
            'site'       => self::siteSummary($site),
            'last_publish' => self::lastPublish($siteId),
            'pages'      => $pages,
            'blocks'     => $blocks,
            'menus'      => $menus,
            'categories' => $categories,
            'contents'   => $contents,
            'css'        => self::cssList($siteId),
            'js'         => self::jsList($siteId),
            'catalog'    => [
                'content_types' => self::contentTypes(),
                'regions'       => self::REGIONS,
                'layouts'       => array_keys(self::layouts()),
                'themes'        => array_keys(self::themes()),
            ],
        ];
    }

    // =====================================================================
    // 三、页面与布局
    // =====================================================================

    /**
     * 页面列表
     *
     * @param int   $siteId
     * @param array $filters status / is_home / keyword
     * @return array
     */
    public static function pageList(int $siteId, array $filters = []): array
    {
        $query = SitePage::where('site_id', $siteId)->whereNull('delete_time');

        if (isset($filters['status']) && $filters['status'] !== '' && $filters['status'] !== null) {
            $query->where('status', (int) $filters['status']);
        }
        if (isset($filters['is_home']) && $filters['is_home'] !== '' && $filters['is_home'] !== null) {
            $query->where('is_home', (int) $filters['is_home']);
        }
        if (!empty($filters['keyword'])) {
            $kw = (string) $filters['keyword'];
            $query->where(function ($q) use ($kw) {
                $q->whereLike('title', '%' . $kw . '%')->whereOr('slug', 'like', '%' . $kw . '%');
            });
        }

        return $query->order('is_home desc, sortid asc, id asc')->select()->toArray();
    }

    /**
     * 页面详情（含放置树）
     *
     * @param SitePage $page
     * @return array
     */
    public static function pageDetail(SitePage $page): array
    {
        $row = $page->toArray();
        $row['url']    = '/p/' . $page->slug;
        $row['layout'] = AdminBlockService::placementSnapshot((int) $page->id, (int) $page->site_id);

        return $row;
    }

    /**
     * 页面区域树（前台最终渲染顺序）
     *
     * @param int $pageId
     * @param int $siteId
     * @return array
     */
    public static function pageLayout(int $pageId, int $siteId): array
    {
        $snapshot = AdminBlockService::placementSnapshot($pageId, $siteId);

        $regions = [];
        foreach (self::REGIONS as $key) {
            $regions[$key] = [
                'key'   => $key,
                'label' => self::REGION_LABELS[$key],
                'items' => [],
            ];
        }
        foreach ($snapshot['panels'] as $panel) {
            $regions[$panel['key']] = [
                'key'   => $panel['key'],
                'label' => $panel['label'],
                'hint'  => $panel['hint'] ?? '',
                'items' => $panel['items'],
            ];
        }

        return [
            'layout'         => $snapshot['layout'],
            'regions'        => $regions,
            'hidden_regions' => $snapshot['hidden'],
            'pool'           => $snapshot['pool'],
            'total'          => $snapshot['total'],
            // 三层继承（2026-12-03）：每个可继承区域的来源链与生效来源
            'inherit'        => $snapshot['inherit'] ?? [],
        ];
    }

    /**
     * 保存页面布局（拖入 / 拖出 / 排序 / 换区域 / 新建布局容器）
     *
     * 直接复用后台「区块编排」的写入口，保证与人工在后台保存的结果完全一致。
     *
     * @param int   $pageId
     * @param int   $siteId
     * @param array $items   [{block_id, temp_id, region, parent_id, node_type, layout_type, cols, title}]
     * @param array $removed 被移出本页的区块 id
     * @return array
     */
    public static function saveLayout(int $pageId, int $siteId, array $items, array $removed = []): array
    {
        return AdminBlockService::savePlacement($pageId, $siteId, $items, $removed);
    }

    // =====================================================================
    // 四、区块
    // =====================================================================

    /**
     * 站点区块列表（带"被几个页面使用"）
     *
     * @param int   $siteId
     * @param array $filters block_type / region / keyword
     * @return array
     */
    public static function blockList(int $siteId, array $filters = []): array
    {
        $query = SiteBlock::where('site_id', $siteId)->whereNull('delete_time');

        if (!empty($filters['block_type'])) {
            $query->where('block_type', (string) $filters['block_type']);
        }
        if (!empty($filters['region'])) {
            $query->where('region', (string) $filters['region']);
        }
        if (!empty($filters['keyword'])) {
            $kw = (string) $filters['keyword'];
            $query->where(function ($q) use ($kw) {
                $q->whereLike('title', '%' . $kw . '%')->whereOr('block_key', 'like', '%' . $kw . '%');
            });
        }

        $rows = $query->order('id desc')->select()->toArray();

        $ids = array_map(static fn ($r) => (int) $r['id'], $rows);
        $usage = [];
        if ($ids !== []) {
            $placements = SiteBlockPlacement::whereIn('block_id', $ids)
                ->whereNull('delete_time')
                ->field('block_id, page_id')
                ->select()
                ->toArray();
            foreach ($placements as $p) {
                $usage[(int) $p['block_id']][(int) $p['page_id']] = true;
            }
        }

        foreach ($rows as &$row) {
            $row['config']        = self::decodeConfig($row['config'] ?? '');
            $row['used_pages']    = count($usage[(int) $row['id']] ?? []);
            $row['display_name']  = self::blockDisplayName($row);
        }
        unset($row);

        return $rows;
    }

    /**
     * 区块详情 + 放置位置
     *
     * @param SiteBlock $block
     * @return array
     */
    public static function blockDetail(SiteBlock $block): array
    {
        $row = $block->toArray();
        $row['config']       = self::decodeConfig($row['config'] ?? '');
        $row['display_name'] = self::blockDisplayName($row);
        $row['placements']   = SiteBlockPlacement::where('block_id', (int) $block->id)
            ->whereNull('delete_time')
            ->order('page_id asc, sortid asc')
            ->select()
            ->toArray();

        return $row;
    }

    /**
     * 按区块契约校验并归一化 config
     *
     * 只做"能明确判定为坏"的检查：类型不存在、必填缺失、items 少于下限、字段值是错误结构。
     * 未知键**保留**（专家手写参数是允许的），但会进 `warnings`。
     *
     * @param string $type   区块类型（node_type=layout 时传空）
     * @param array  $config 参数
     * @return array{0:array,1:array} [归一化后的 config, warnings]
     * @throws \RuntimeException 类型不存在 / 必填缺失
     */
    public static function validateBlockConfig(string $type, array $config): array
    {
        $warnings = [];

        if ($type === '') {
            return [$config, $warnings];
        }

        $contracts = self::blockContracts();
        if (!isset($contracts[$type])) {
            throw new \RuntimeException('未知区块类型：' . $type . '（可用类型见 GET /system/catalog 的 block_types）');
        }

        $contract = $contracts[$type];
        $fields   = (array) ($contract['fields'] ?? []);
        $known    = [];
        foreach ($fields as $field) {
            $key = (string) ($field['key'] ?? '');
            if ($key === '') {
                continue;
            }
            $known[$key] = $field;
            $required    = !empty($field['required']);
            if ($required && (!array_key_exists($key, $config) || $config[$key] === '' || $config[$key] === null)) {
                throw new \RuntimeException('区块 ' . $type . ' 缺少必填参数：' . $key
                    . '（' . (string) ($field['label'] ?? $key) . '）');
            }
        }

        // 列表字段：契约里声明 items 的，检查下限并逐项校验是数组
        $itemsKey = (string) ($contract['items_key'] ?? 'items');
        $itemsDef = (array) ($contract['items'] ?? []);
        if ($itemsDef !== []) {
            $known[$itemsKey] = $itemsDef;
            $items = $config[$itemsKey] ?? [];
            if ($items !== [] && !is_array($items)) {
                throw new \RuntimeException('区块 ' . $type . ' 的 ' . $itemsKey . ' 必须是数组');
            }
            $items = is_array($items) ? $items : [];
            $min   = (int) ($itemsDef['min'] ?? 0);
            if ($min > 0 && count($items) < $min) {
                throw new \RuntimeException('区块 ' . $type . ' 的 ' . $itemsKey . ' 至少需要 ' . $min . ' 项');
            }
            foreach ($items as $index => $item) {
                if (!is_array($item)) {
                    throw new \RuntimeException('区块 ' . $type . ' 的 ' . $itemsKey . '[' . $index . '] 必须是对象');
                }
                foreach ((array) ($itemsDef['fields'] ?? []) as $field) {
                    $key = (string) ($field['key'] ?? '');
                    if ($key !== '' && !empty($field['required'])
                        && (!array_key_exists($key, $item) || $item[$key] === '' || $item[$key] === null)) {
                        throw new \RuntimeException('区块 ' . $type . ' 的 ' . $itemsKey . '[' . $index . '] 缺少必填字段：' . $key);
                    }
                }
            }
        }

        // 未知键只提示，不拒绝：契约允许专家补参数，模板也会读一些运行时派生键
        foreach (array_keys($config) as $key) {
            if (!isset($known[$key])) {
                $warnings[] = '参数 ' . $key . ' 不在区块 ' . $type . ' 的契约里（可能不被模板读取，请核对）';
            }
        }

        return [$config, $warnings];
    }

    // =====================================================================
    // 五、内容与分类
    // =====================================================================

    /**
     * 内容列表（分页）
     *
     * @param int   $siteId
     * @param array $filters type / category_id / status / keyword / due
     * @param int   $page
     * @param int   $limit
     * @return array{rows:array,total:int}
     */
    public static function contentList(int $siteId, array $filters, int $page, int $limit): array
    {
        $query = SiteContent::where('site_id', $siteId)->whereNull('delete_time');

        if (isset($filters['type']) && $filters['type'] !== '' && $filters['type'] !== null) {
            $query->where('type', (int) $filters['type']);
        }
        if (isset($filters['category_id']) && $filters['category_id'] !== '' && $filters['category_id'] !== null) {
            $query->where('category_id', (int) $filters['category_id']);
        }
        if (isset($filters['status']) && $filters['status'] !== '' && $filters['status'] !== null) {
            $query->where('status', (int) $filters['status']);
        }
        if (!empty($filters['keyword'])) {
            $kw = (string) $filters['keyword'];
            $query->where(function ($q) use ($kw) {
                $q->whereLike('title', '%' . $kw . '%')->whereOr('slug', 'like', '%' . $kw . '%');
            });
        }
        if (!empty($filters['due'])) {
            // 草稿态但已到发布时间 / 已发布但未来时间，运维巡检用
            $now = date('Y-m-d H:i:s');
            if ($filters['due'] === 'pending') {
                $query->where('status', 1)->where('publish_at', '>', $now);
            } elseif ($filters['due'] === 'published') {
                $query->where('status', 1)->where(function ($q) use ($now) {
                    $q->whereNull('publish_at')->whereOr('publish_at', '<=', $now);
                });
            }
        }

        $total = (clone $query)->count();
        $rows  = $query->order('sortid asc, publish_at desc, id desc')
            ->page($page, $limit)
            ->select()
            ->toArray();

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * 分类树（站点级，parent_id 自引用）
     *
     * @param int $siteId
     * @return array
     */
    public static function categoryTree(int $siteId): array
    {
        $rows = SiteContentCategory::where('site_id', $siteId)
            ->whereNull('delete_time')
            ->order('sortid asc, id asc')
            ->select()
            ->toArray();

        $byParent = [];
        foreach ($rows as $row) {
            $byParent[(int) $row['parent_id']][] = $row;
        }

        $build = static function (int $parentId) use (&$build, $byParent): array {
            $out = [];
            foreach ($byParent[$parentId] ?? [] as $row) {
                $row['children'] = $build((int) $row['id']);
                $out[] = $row;
            }

            return $out;
        };

        return $build(0);
    }

    // =====================================================================
    // 六、菜单
    // =====================================================================

    /**
     * 菜单树（header / footer 分开）
     *
     * @param int $siteId
     * @return array{header:array,footer:array}
     */
    public static function menuTree(int $siteId): array
    {
        $rows = SiteMenu::where('site_id', $siteId)
            ->whereNull('delete_time')
            ->order('position asc, sortid asc, id asc')
            ->select()
            ->toArray();

        $byPosition = ['header' => [], 'footer' => []];
        foreach ($rows as $row) {
            $position = (string) ($row['position'] ?? 'header');
            $byPosition[$position] = $byPosition[$position] ?? [];
            $byPosition[$position][] = $row;
        }

        $out = [];
        foreach ($byPosition as $position => $items) {
            $byParent = [];
            foreach ($items as $row) {
                $byParent[(int) $row['parent_id']][] = $row;
            }
            $build = static function (int $parentId) use (&$build, $byParent): array {
                $list = [];
                foreach ($byParent[$parentId] ?? [] as $row) {
                    $row['children'] = $build((int) $row['id']);
                    $list[] = $row;
                }

                return $list;
            };
            $out[$position] = $build(0);
        }

        // 固定两个位置，避免调用方对空数组做额外判断
        $out['header'] = $out['header'] ?? [];
        $out['footer'] = $out['footer'] ?? [];

        return $out;
    }

    // =====================================================================
    // 七、CSS
    // =====================================================================

    /**
     * CSS 片段列表
     *
     * @param int $siteId
     * @return array
     */
    public static function cssList(int $siteId): array
    {
        return SiteCss::where('site_id', $siteId)
            ->whereNull('delete_time')
            ->order('sortid asc, id asc')
            ->select()
            ->toArray();
    }

    /**
     * 编译站点 CSS（与 siteweb/Css::site 同一拼接口径）
     *
     * @param int    $siteId
     * @param string $pageSlug 为空=只拼全站片段
     * @return array{page_slug:string,rows:int,css:string}
     */
    public static function compileCss(int $siteId, string $pageSlug = ''): array
    {
        $rows = SiteCss::where('site_id', $siteId)
            ->where('status', 1)
            ->whereNull('delete_time')
            ->where(function ($query) use ($pageSlug) {
                $query->whereNull('page_slug')->whereOr('page_slug', '');
                if ($pageSlug !== '') {
                    $query->whereOr('page_slug', $pageSlug);
                }
            })
            ->order('sortid asc, id asc')
            ->select()
            ->toArray();

        $blocks = [];
        foreach ($rows as $row) {
            $title = str_replace(['*/', "\r", "\n"], ['* /', ' ', ' '], (string) $row['title']);
            $css   = trim((string) $row['content']);
            if ($css === '') {
                continue;
            }

            $blockKey = trim((string) ($row['block_key'] ?? ''));
            if ($blockKey !== '' && $pageSlug !== '') {
                $selector = '@scope ([data-block-key="'
                    . str_replace(['\\', '"'], ['\\\\', '\\"'], $blockKey)
                    . '"])';
                $blocks[] = '/* ' . $title . ' [block:' . $blockKey . "] */\n"
                    . $selector . " {\n" . $css . "\n}";
                continue;
            }

            $blocks[] = '/* ' . $title . " */\n" . $css;
        }

        return [
            'page_slug' => $pageSlug,
            'rows'      => count($rows),
            'css'       => implode("\n\n", $blocks),
        ];
    }

    /**
     * CSS 基础语法检查（与 `data\model\SiteCss` 的模型事件同一口径）
     *
     * 为什么不直接调模型事件：事件是 protected static，且必须落库才会触发；
     * 校验接口需要"只检查不写库"。这里保留同一套判定，**改规则时两处一起改**。
     *
     * @param string $css
     * @return array{ok:bool,errors:string[]}
     */
    public static function validateCss(string $css): array
    {
        $errors = [];

        if (strlen($css) > 200000) {
            $errors[] = 'CSS 片段过长（上限 200000 字节）';

            return ['ok' => false, 'errors' => $errors];
        }
        if (preg_match('/<\?php|<script\b|<\/style/i', $css)) {
            $errors[] = 'CSS 中不能包含 PHP/HTML 片段';

            return ['ok' => false, 'errors' => $errors];
        }

        $brace = 0;
        $inComment = false;
        $quote = null;
        $escape = false;
        $len = strlen($css);

        for ($i = 0; $i < $len; $i++) {
            $ch = $css[$i];

            if ($inComment) {
                if ($ch === '*' && ($css[$i + 1] ?? '') === '/') {
                    $inComment = false;
                    $i++;
                }
                continue;
            }

            if ($quote !== null) {
                if ($escape) {
                    $escape = false;
                    continue;
                }
                if ($ch === '\\') {
                    $escape = true;
                    continue;
                }
                if ($ch === $quote) {
                    $quote = null;
                }
                continue;
            }

            if ($ch === '/' && ($css[$i + 1] ?? '') === '*') {
                $inComment = true;
                $i++;
                continue;
            }
            if ($ch === '"' || $ch === "'") {
                $quote = $ch;
                continue;
            }
            if ($ch === '{') {
                $brace++;
            } elseif ($ch === '}') {
                $brace--;
                if ($brace < 0) {
                    $errors[] = 'CSS 花括号未闭合：出现多余的 }';
                    break;
                }
            }
        }

        if ($inComment) {
            $errors[] = 'CSS 注释未闭合：缺少 */';
        }
        if ($quote !== null) {
            $errors[] = 'CSS 引号未闭合';
        }
        if ($brace > 0) {
            $errors[] = 'CSS 花括号未闭合：缺少 }';
        }

        return ['ok' => $errors === [], 'errors' => $errors];
    }

    /**
     * 站点 JS 片段列表
     *
     * @param int $siteId
     * @return array
     */
    public static function jsList(int $siteId): array
    {
        return SiteJs::where('site_id', $siteId)
            ->whereNull('delete_time')
            ->order('sortid asc, id asc')
            ->select()
            ->toArray();
    }

    /**
     * 编译站点 JS（与 siteweb/Js::site 同一拼接口径）
     *
     * @param int    $siteId
     * @param string $pageSlug 为空=只拼全站片段
     * @return array{page_slug:string,rows:int,js:string}
     */
    public static function compileJs(int $siteId, string $pageSlug = ''): array
    {
        $rows = SiteJs::where('site_id', $siteId)
            ->where('status', 1)
            ->whereNull('delete_time')
            ->where(function ($query) use ($pageSlug) {
                $query->whereNull('page_slug')->whereOr('page_slug', '');
                if ($pageSlug !== '') {
                    $query->whereOr('page_slug', $pageSlug);
                }
            })
            ->order('sortid asc, id asc')
            ->select()
            ->toArray();

        $blocks = [];
        foreach ($rows as $row) {
            $title = str_replace(['*/', "\r", "\n"], ['* /', ' ', ' '], (string) $row['title']);
            $js    = trim((string) $row['content']);
            if ($js === '') {
                continue;
            }

            $blockKey = trim((string) ($row['block_key'] ?? ''));
            $where    = $blockKey !== '' ? ' [block:' . $blockKey . ']' : '';
            $blocks[] = '/* ' . $title . $where . " */\n" . $js;
        }

        return [
            'page_slug' => $pageSlug,
            'rows'      => count($rows),
            'js'        => implode("\n\n", $blocks),
        ];
    }

    /**
     * JS 结构检查（不执行代码）
     *
     * 只做“括号/字符串/注释是否闭合”的静态扫描，外加几个高风险用法的 warning；
     * 不是完整的 ECMAScript parser，也不会执行用户脚本。
     *
     * @param string $js
     * @return array{ok:bool,errors:string[],warnings:string[],bytes:int,lines:int}
     */
    public static function validateJs(string $js): array
    {
        $errors   = [];
        $warnings = [];
        $bytes    = strlen($js);
        $lines    = $bytes === 0 ? 0 : (substr_count($js, "\n") + 1);

        if ($bytes > 200000) {
            return [
                'ok' => false,
                'errors' => ['JS 片段过长（上限 200000 字节）'],
                'warnings' => [],
                'bytes' => $bytes,
                'lines' => $lines,
            ];
        }
        if (trim($js) === '') {
            return [
                'ok' => false,
                'errors' => ['JS 代码不能为空'],
                'warnings' => [],
                'bytes' => $bytes,
                'lines' => $lines,
            ];
        }
        if (preg_match('/<\?php|\?>/i', $js)) {
            return [
                'ok' => false,
                'errors' => ['JS 中不能包含 PHP 代码'],
                'warnings' => [],
                'bytes' => $bytes,
                'lines' => $lines,
            ];
        }

        $stack = [];
        $pairs = [')' => '(', ']' => '[', '}' => '{'];
        $quote = null;
        $escape = false;
        $lineComment = false;
        $blockComment = false;
        $last = '';
        $len = $bytes;

        for ($i = 0; $i < $len; $i++) {
            $ch = $js[$i];
            $next = $i + 1 < $len ? $js[$i + 1] : '';

            if ($lineComment) {
                if ($ch === "\n") {
                    $lineComment = false;
                }
                continue;
            }
            if ($blockComment) {
                if ($ch === '*' && $next === '/') {
                    $blockComment = false;
                    $i++;
                }
                continue;
            }
            if ($quote !== null) {
                if ($escape) {
                    $escape = false;
                    continue;
                }
                if ($ch === '\\') {
                    $escape = true;
                    continue;
                }
                if ($ch === $quote) {
                    $quote = null;
                    $last = $ch;
                }
                continue;
            }

            if ($ch === '/' && $next === '/') {
                $lineComment = true;
                $i++;
                continue;
            }
            if ($ch === '/' && $next === '*') {
                $blockComment = true;
                $i++;
                continue;
            }
            if ($ch === '"' || $ch === "'" || $ch === '`') {
                $quote = $ch;
                $last = $ch;
                continue;
            }

            // 正则字面量：仅在上一个有意义字符像“表达式起点”时跳过，避免把 / 当除号
            if ($ch === '/' && ($last === '' || str_contains('=(:,[!&|?{};', $last))) {
                $j = $i + 1;
                $inClass = false;
                $closed = false;
                while ($j < $len) {
                    $c = $js[$j];
                    if ($c === '\\') {
                        $j += 2;
                        continue;
                    }
                    if ($c === '[') {
                        $inClass = true;
                    } elseif ($c === ']') {
                        $inClass = false;
                    } elseif ($c === '/' && !$inClass) {
                        $closed = true;
                        break;
                    } elseif ($c === "\n") {
                        break;
                    }
                    $j++;
                }
                if ($closed) {
                    $i = $j;
                    $last = 'regex';
                    continue;
                }
            }

            if ($ch === '(' || $ch === '[' || $ch === '{') {
                $stack[] = $ch;
                $last = $ch;
                continue;
            }
            if (isset($pairs[$ch])) {
                $open = array_pop($stack);
                if ($open !== $pairs[$ch]) {
                    $errors[] = '括号不匹配：第 ' . ($i + 1) . ' 个字符附近出现多余的 ' . $ch;
                    break;
                }
                $last = $ch;
                continue;
            }
            if (!ctype_space($ch)) {
                $last = $ch;
            }
        }

        if ($blockComment) {
            $errors[] = '块注释未闭合：缺少 */';
        }
        if ($quote !== null) {
            $errors[] = '字符串/模板字符串未闭合';
        }
        if ($stack !== []) {
            $errors[] = '括号未闭合：缺少 ' . implode('', array_reverse($stack));
        }

        if (preg_match('/document\.write\s*\(/', $js)) {
            $warnings[] = '使用了 document.write，可能被浏览器拦截或破坏页面结构';
        }
        if (preg_match('/\beval\s*\(/', $js)) {
            $warnings[] = '使用了 eval，存在安全与性能风险';
        }
        if (preg_match('/new\s+Function\s*\(/', $js)) {
            $warnings[] = '使用了 new Function，存在安全风险';
        }
        if (preg_match('/\.innerHTML\s*=/', $js)) {
            $warnings[] = '直接写 innerHTML，注意 XSS 与事件绑定丢失';
        }
        if (preg_match('/\blocalStorage\b|\bsessionStorage\b/', $js)) {
            $warnings[] = '使用了浏览器存储，注意隐私与清理策略';
        }

        return [
            'ok'       => $errors === [],
            'errors'   => $errors,
            'warnings' => $warnings,
            'bytes'    => $bytes,
            'lines'    => $lines,
        ];
    }

    // =====================================================================
    // 八、发布 / 缓存 / 巡检
    // =====================================================================

    /**
     * 新建站点时的最小可用种子：首页 + 导航 + 首屏 + 页脚
     *
     * 只建"没有就补"的四类结构，不写任何客户内容；内容与版式由蓝图或后续接口补齐。
     *
     * @param Site $site
     * @return void
     */
    public static function seedStarter(Site $site): void
    {
        $siteId = (int) $site->id;
        $home = SitePage::where('site_id', $siteId)->where('is_home', 1)->whereNull('delete_time')->find();
        if (!$home) {
            $pageId = (int) \data\service\SitePageService::add([
                'site_id'         => $siteId,
                'title'           => '首页',
                'slug'            => 'home',
                'layout_key'      => 'default',
                'is_home'         => 1,
                'status'          => 1,
                'sortid'          => 0,
                'seo_title'       => (string) $site->seo_title,
                'seo_keywords'    => (string) $site->seo_keywords,
                'seo_description' => (string) $site->seo_description,
            ]);
            $home = SitePage::find($pageId);
        }

        $pageId = (int) $home->id;

        $seed = [
            [
                'block_type' => 'nav',
                'block_key'  => 'nav-main',
                'title'      => '主导航',
                'region'     => 'header',
                'sortid'     => 10,
                'config'     => ['cta_text' => '看看案例', 'cta_url' => '/cases'],
            ],
            [
                'block_type' => 'hero',
                'block_key'  => 'hero-home',
                'title'      => '首屏',
                'region'     => 'main',
                'sortid'     => 10,
                'config'     => [
                    'title'    => (string) ($site->seo_title ?: $site->name),
                    'subtitle' => (string) $site->seo_description,
                    'align'    => 'center',
                    'ctas'     => [
                        ['text' => '看看案例', 'url' => '/cases', 'style' => 'primary'],
                    ],
                ],
            ],
            [
                'block_type' => 'footer-links',
                'block_key'  => 'footer-main',
                'title'      => '页脚',
                'region'     => 'footer',
                'sortid'     => 10,
                'config'     => [
                    'brand_name' => (string) $site->name,
                    'brand_desc' => (string) $site->seo_description,
                    'items'      => [
                        ['title' => '快速入口', 'text' => '首页', 'url' => '/'],
                        ['title' => '快速入口', 'text' => '案例', 'url' => '/cases'],
                    ],
                ],
            ],
            [
                'block_type' => 'copyright',
                'block_key'  => 'copyright-main',
                'title'      => '版权',
                'region'     => 'footer',
                'sortid'     => 20,
                'config'     => ['text' => '', 'icp' => (string) $site->icp],
            ],
        ];

        foreach ($seed as $row) {
            if (SiteBlock::where('site_id', $siteId)->where('block_key', $row['block_key'])->whereNull('delete_time')->find()) {
                continue;
            }
            $blockId = (int) \data\service\SiteBlockService::add([
                'site_id'    => $siteId,
                'page_id'    => $pageId,
                'parent_id'  => 0,
                'region'     => $row['region'],
                'node_type'  => 'block',
                'block_type' => $row['block_type'],
                'block_key'  => $row['block_key'],
                'title'      => $row['title'],
                'config'     => self::encodeConfig($row['config']),
                'sortid'     => $row['sortid'],
                'status'     => 1,
            ]);
            SiteBlockPlacement::create([
                'block_id'  => $blockId,
                'page_id'   => $pageId,
                'region'    => $row['region'],
                'parent_id' => 0,
                'sortid'    => $row['sortid'],
                'status'    => 1,
            ]);
        }

        // 导航数据源是 site_menu；只补首页与案例两个通用入口，避免指向不存在的页面
        if (SiteMenu::where('site_id', $siteId)->where('position', 'header')->whereNull('delete_time')->count() === 0) {
            foreach ([['首页', '/'], ['案例', '/cases']] as $i => $item) {
                \data\service\SiteMenuService::add([
                    'site_id'   => $siteId,
                    'parent_id' => 0,
                    'title'     => $item[0],
                    'url'       => $item[1],
                    'target'    => '_self',
                    'position'  => 'header',
                    'sortid'    => ($i + 1) * 10,
                    'status'    => 1,
                ]);
            }
        }
    }

    /**
     * 清理站点整页缓存（本地 + 可选边缘节点）
     *
     * 缓存目录与 siteweb/PageCache 同源：`runtime/cache/site/{siteId}/`。
     * 2026-12-02 起改为 `utils\site\SiteCache`：**先换版本号、再删文件**——
     * 换版本让旧文件立即不可命中（不依赖删除成功），删除只是回收磁盘。
     *
     * 本方法是 api **所有写接口的统一失效点**（37 处调用），
     * 所以边缘缓存的 purge 也挂在这里：保存/发布后 CDN 同步失效，不用每个接口各写一遍。
     *
     * @param int $siteId
     * @return int 清理的文件数
     */
    public static function purgeCache(int $siteId): int
    {
        // 本地清理 + 边缘刷新一次做完：边缘逻辑已下沉到 SiteCache，
        // admin 的中间件走同一实现，后台改完也能同步刷新 CDN（2026-12-02）
        return \utils\site\SiteCache::purge($siteId);
    }

    /**
     * 发布站点：清缓存 + 记录发布快照
     *
     * 真正的"更新生效"由前台的 60 秒缓存指纹 + TTL 兜底完成；本接口负责**立即失效**，
     * 并留下可追溯的发布记录（谁在什么时候发了什么）。
     *
     * @param Site   $site
     * @param string $operator 操作者（user_id 或 agent 标识）
     * @return array
     */
    public static function publish(Site $site, string $operator = ''): array
    {
        $siteId = (int) $site->id;

        $cleared = self::purgeCache($siteId);

        $site->save(['update_time' => time()]);

        $record = [
            'site_id'    => $siteId,
            'site_code'  => (string) $site->code,
            'operator'   => $operator,
            'published_at' => date('Y-m-d H:i:s'),
            'cache_cleared' => $cleared,
            'counts'     => [
                'pages'    => SitePage::where('site_id', $siteId)->count(),
                'blocks'   => SiteBlock::where('site_id', $siteId)->count(),
                'contents' => SiteContent::where('site_id', $siteId)->count(),
                'css'      => SiteCss::where('site_id', $siteId)->count(),
            'js'       => SiteJs::where('site_id', $siteId)->count(),
            ],
            'urls'       => self::siteUrls($site),
        ];

        self::writePublishRecord($siteId, $record);

        // 发布即快照（2026-12-02）：回滚功能的数据来源。
        // 快照失败不影响发布本身（缓存已清、内容已生效），只记一条日志。
        try {
            \data\service\SiteReleaseService::snapshot($site, $operator, '发布快照');
        } catch (\Throwable $e) {
            @file_put_contents(
                rtrim(str_replace('\\', '/', root_path()), '/') . '/runtime/log/site-release.log',
                json_encode(['t' => date('c'), 'site_id' => $siteId, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE) . "\n",
                FILE_APPEND | LOCK_EX
            );
        }

        return $record;
    }

    /**
     * 读最近一次发布记录
     *
     * @param int $siteId
     * @return array|null
     */
    public static function lastPublish(int $siteId): ?array
    {
        $file = self::publishRecordFile($siteId);
        if (!is_file($file)) {
            return null;
        }
        $rows = json_decode((string) file_get_contents($file), true);

        return is_array($rows) && $rows !== [] ? end($rows) : null;
    }

    /**
     * 写发布记录（文件审计，不建表：这是运维事实，不进业务元数据）
     *
     * @param int   $siteId
     * @param array $record
     * @return void
     */
    private static function writePublishRecord(int $siteId, array $record): void
    {
        $file = self::publishRecordFile($siteId);
        $dir  = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $rows = [];
        if (is_file($file)) {
            $decoded = json_decode((string) file_get_contents($file), true);
            $rows = is_array($decoded) ? $decoded : [];
        }
        $rows[] = $record;
        // 只留最近 20 条：发布记录用于排障，不做长期归档
        $rows = array_slice($rows, -20);

        @file_put_contents($file, json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), LOCK_EX);
    }

    /**
     * 发布记录文件路径
     *
     * @param int $siteId
     * @return string
     */
    private static function publishRecordFile(int $siteId): string
    {
        return rtrim(str_replace('\\', '/', root_path()), '/')
            . '/runtime/api/publish/' . $siteId . '.json';
    }

    /**
     * 站点巡检：把"上线前该看的"变成可执行判据
     *
     * 不查外部 HTTP，只看数据与契约，因此可离线/在 CI 里跑。
     *
     * @param Site $site
     * @return array{score:int,level:string,issues:array,stats:array}
     */
    public static function audit(Site $site): array
    {
        $siteId = (int) $site->id;
        $issues = [];

        $add = static function (string $level, string $code, string $message, string $target = '', string $fix = '') use (&$issues, $siteId): void {
            $issues[] = [
                'level'   => $level,
                'code'    => $code,
                'message' => $message,
                'target'  => $target,
                'fix'     => $fix,
                // 后台修复入口（2026-12-10）：巡检结果要能"点一下就修"，不能只给 API 命令
                'fix_admin' => self::adminFixUrl($target, $siteId),
            ];
        };

        // ── 站点自身 ────────────────────────────────────────────────
        if ((int) $site->status !== 1) {
            $add('error', 'SITE_DISABLED', '站点处于停用状态，前台不会展示', 'site:' . $siteId, 'PUT /sites/' . $site->code . ' {"status":1}');
        }
        if (trim((string) $site->seo_title) === '') {
            $add('warning', 'SITE_SEO_TITLE', '站点缺少 SEO 标题', 'site:' . $siteId, '补 seo_title');
        }
        if (trim((string) $site->seo_description) === '') {
            $add('warning', 'SITE_SEO_DESC', '站点缺少 SEO 描述', 'site:' . $siteId, '补 seo_description');
        }

        // 主题/骨架必须存在
        $theme = (string) ($site->theme_code ?: 'default');
        if ($theme !== 'default' && !isset(self::themes()[$theme])) {
            $add('error', 'THEME_UNKNOWN', '主题包不存在：' . $theme, 'site:' . $siteId, '改用 GET /system/catalog 里的主题键');
        }
        $layout = (string) ($site->layout_key ?: 'default');
        if ($layout !== 'default' && !isset(self::layouts()[$layout])) {
            $add('warning', 'LAYOUT_UNKNOWN', '默认骨架不存在：' . $layout . '，前台会回落到 default', 'site:' . $siteId, '改用 default 或 catalog 里的骨架');
        }

        // ── 页面 ────────────────────────────────────────────────────
        $pages = SitePage::where('site_id', $siteId)->whereNull('delete_time')->select()->toArray();
        $home  = null;
        foreach ($pages as $page) {
            if ((int) $page['is_home'] === 1) {
                $home = $page;
                break;
            }
        }
        if ($pages === []) {
            $add('error', 'NO_PAGE', '站点还没有任何页面', 'site:' . $siteId, 'POST /sites/{site}/pages 建首页');
        } elseif ($home === null) {
            $add('error', 'NO_HOME', '没有标记 is_home=1 的首页，前台 / 无内容', 'site:' . $siteId, '把某个页面的 is_home 设为 1');
        } else {
            if ((int) $home['status'] !== 1) {
                $add('error', 'HOME_DRAFT', '首页未发布', 'page:' . $home['id'], 'POST /pages/{id}/publish');
            }
            $homeBlocks = SiteBlockPlacement::where('page_id', (int) $home['id'])->whereNull('delete_time')->count();
            if ($homeBlocks === 0) {
                $add('error', 'HOME_EMPTY', '首页没有放置任何区块', 'page:' . $home['id'], 'PUT /pages/{id}/layout 或 POST /pages/{id}/blocks');
            }
        }

        foreach ($pages as $page) {
            $pageLayout = (string) ($page['layout_key'] ?: 'default');
            if ($pageLayout !== 'default' && !isset(self::layouts()[$pageLayout])) {
                $add('warning', 'PAGE_LAYOUT_UNKNOWN', '页面骨架不存在：' . $pageLayout . '（页面 ' . $page['slug'] . '）', 'page:' . $page['id']);
            }
            if (trim((string) $page['seo_title']) === '' && (int) ($page['is_home'] ?? 0) === 1) {
                $add('warning', 'PAGE_SEO_TITLE', '首页缺少页面级 SEO 标题', 'page:' . $page['id']);
            }
        }

        // ── 区块 ────────────────────────────────────────────────────
        $blocks = SiteBlock::where('site_id', $siteId)->whereNull('delete_time')->select()->toArray();
        $contracts = self::blockContracts();
        $blockMap = [];
        foreach ($blocks as $block) {
            $blockMap[(int) $block['id']] = $block;
            $type = (string) $block['block_type'];
            if ((string) $block['node_type'] === 'layout') {
                continue;
            }
            if ($type === '' || !isset($contracts[$type])) {
                $add('error', 'BLOCK_TYPE_UNKNOWN', '未知区块类型：' . $type, 'block:' . $block['id'], '删除或改成 catalog 里的类型');
                continue;
            }
            $config = self::decodeConfig($block['config'] ?? '');
            try {
                self::validateBlockConfig($type, $config);
            } catch (\RuntimeException $e) {
                $add('error', 'BLOCK_CONFIG', '区块 ' . $block['id'] . '（' . $type . '）：' . $e->getMessage(), 'block:' . $block['id'], 'PUT /blocks/{id} 修正 config');
            }

            // 本地图片存在性（2026-12-10）：OSS/外链不查（离线不可判定），只查本站 public 下的相对路径。
            // 缺图的后果是前台 404 空白，但接口/页面都仍 200 —— 只能靠巡检发现。
            foreach (self::imagePathsInConfig($config) as $img) {
                if (!str_starts_with($img, '/uploads/') && !str_starts_with($img, '/static/site/img/')) {
                    continue;
                }
                // 去掉缓存参数/锚点再判文件（`?v=20261206` 这类很常见，不去会误报缺图）
                $path = (string) preg_split('/[?#]/', $img, 2)[0];
                if (!is_file(public_path() . ltrim($path, '/'))) {
                    $add('warning', 'BLOCK_IMAGE_MISSING', '区块 ' . $block['id'] . '（' . $type . '）引用的图片不存在：' . $img, 'block:' . $block['id'], '重新上传或改 config 里的图片地址');
                }
            }
        }

        // 放置引用了已删区块 / 区块区域非法
        $placements = SiteBlockPlacement::whereIn('page_id', array_map(static fn ($p) => (int) $p['id'], $pages) ?: [0])
            ->whereNull('delete_time')
            ->select()
            ->toArray();
        foreach ($placements as $placement) {
            if (!isset($blockMap[(int) $placement['block_id']])) {
                $add('warning', 'PLACEMENT_ORPHAN', '放置关系引用了不存在的区块 #' . $placement['block_id'], 'placement:' . $placement['id'], '重新编排该页');
            }
            if (!in_array((string) $placement['region'], self::REGIONS, true)) {
                $add('error', 'REGION_INVALID', '非法区域：' . $placement['region'], 'placement:' . $placement['id']);
            }
        }

        // 导航：首页页头要么有 nav 区块，要么有一个**自带 `<nav>` 的自定义页头**。
        //
        // 2026-12-12 放开后半个条件：marketing-site-build-sop 允许整页用 raw-html 拼，
        // 首页页头写成 `header` 区的 raw-html 区块是合法设计。实测 6/17 站这样写
        // （gtsites / wms / pingpai / brilliance / hifiline / paiyapai），它们的页头里
        // 都**确实含 `<nav>`**，却被"只认 nav 区块"的旧判定统一扣分（96 分）——
        // 系统性假阳性，会让真正的"没有导航"淹没在噪声里。
        if ($home !== null) {
            $homePlacements = SiteBlockPlacement::where('page_id', (int) $home['id'])->whereNull('delete_time')->select()->toArray();
            $hasNav = false;
            foreach ($homePlacements as $placement) {
                $block = $blockMap[(int) $placement['block_id']] ?? null;
                if ($block === null) {
                    continue;
                }
                $type = (string) $block['block_type'];
                if ($type === 'nav') {
                    $hasNav = true;
                    break;
                }
                // 自定义页头：只在 header 区、且 HTML 里真有 <nav> 才算（不认"随便一个 raw-html"）
                if ($type === 'raw-html' && (string) $placement['region'] === 'header') {
                    $cfg  = self::decodeConfig($block['config'] ?? '');
                    $html = (string) ($cfg['html'] ?? '');
                    if (str_contains($html, '<nav')) {
                        $hasNav = true;
                        break;
                    }
                }
            }
            if (!$hasNav) {
                $add('warning', 'NO_NAV', '首页页头没有 nav 区块，前台可能没有主导航', 'page:' . $home['id'], '在 header 区域放一个 nav 区块（或自带 <nav> 的自定义页头）');
            }
        }

        // 有询价表单却没有任何联系方式：线索落库了也没人跟进（2026-12-10 补）
        $hasContactForm = false;
        foreach ($blocks as $block) {
            if ((string) $block['block_type'] === 'contact-form') {
                $hasContactForm = true;
                break;
            }
        }
        if ($hasContactForm && trim((string) $site->phone) === '' && trim((string) $site->email) === '') {
            $add('warning', 'CONTACT_NO_CHANNEL', '站点有询价表单，但电话与邮箱都为空', 'site:' . $siteId, '补 phone 或 email');
        }

        // ── 内容（内容 + SEO，2026-12-10 扩展）────────────────────────
        $contents   = SiteContent::where('site_id', $siteId)->whereNull('delete_time')->select()->toArray();
        $categories = SiteContentCategory::where('site_id', $siteId)->whereNull('delete_time')->select()->toArray();
        $catIds = $catSlugs = [];
        foreach ($categories as $cat) {
            $catIds[(int) $cat['id']] = true;
            $catSlugs[(string) $cat['slug']] = true;
        }
        $titleCount = [];
        foreach ($contents as $content) {
            $title = trim((string) $content['title']);
            $type  = (int) $content['type'];
            if (trim((string) $content['summary']) === '') {
                $add('warning', 'CONTENT_SUMMARY', '内容缺少摘要：' . $title, 'content:' . $content['id']);
            }
            if (trim((string) $content['cover']) === '') {
                $add('warning', 'CONTENT_COVER', '内容缺少封面：' . $title, 'content:' . $content['id']);
            }
            if ((int) $content['status'] === 1 && !empty($content['publish_at'])
                && strtotime((string) $content['publish_at']) > time()) {
                $add('info', 'CONTENT_SCHEDULED', '内容已发布但到点时间在未来：' . $title, 'content:' . $content['id']);
            }
            // 已发布的详情页正文为空 = 详情页只有标题（case/news/detail 都会踩）
            if ((int) $content['status'] === 1 && in_array($type, [1, 2, 3], true)
                && trim(strip_tags((string) $content['body'])) === '') {
                $add('warning', 'CONTENT_BODY', '已发布内容正文为空：' . $title, 'content:' . $content['id'], '补 body（详情页正文）');
            }
            // 分类悬空：category_id 指向已删/别站的分类 → 前台分类页与筛选都会错
            $catId = (int) ($content['category_id'] ?? 0);
            if ($catId > 0 && !isset($catIds[$catId])) {
                $add('error', 'CONTENT_CATEGORY_MISSING', '内容分类不存在：' . $title . '（category_id=' . $catId . '）', 'content:' . $content['id'], '重新选择分类');
            }
            // 同站同类型标题重复 = SEO 重复内容，且运营自己也分不清哪篇是哪篇
            $titleKey = $type . '|' . $title;
            if ($title !== '' && $type !== 3) {
                $titleCount[$titleKey] = ($titleCount[$titleKey] ?? 0) + 1;
            }
        }
        foreach ($titleCount as $key => $count) {
            if ($count > 1) {
                [$type, $title] = explode('|', (string) $key, 2);
                $add('warning', 'CONTENT_TITLE_DUP', '同类型内容标题重复（' . $count . ' 篇）：' . $title, 'content:0', '改成不同标题，避免重复收录');
            }
        }

        // 空站：sitemap 只有首页 —— 不是错误，但"能收录的页面太少"要让人知道
        $publishedContents = count(array_filter($contents, static fn ($c) => (int) $c['status'] === 1));
        if ($publishedContents + count($pages) < 3) {
            $add('info', 'SITEMAP_THIN', '可收录页面偏少（页面 ' . count($pages) . ' + 已发布内容 ' . $publishedContents . '），sitemap 可能只有首页', 'site:' . $siteId, '补页面或内容后再发布');
        }

        // ── CSS ─────────────────────────────────────────────────────
        $cssRows = SiteCss::where('site_id', $siteId)->whereNull('delete_time')->select()->toArray();
        $pageSlugs = array_flip(array_map(static fn ($p) => (string) $p['slug'], $pages));
        foreach ($cssRows as $row) {
            $slug = trim((string) ($row['page_slug'] ?? ''));
            if ($slug !== '' && !isset($pageSlugs[$slug])) {
                $add('error', 'CSS_PAGE_MISSING', 'CSS「' . $row['title'] . '」指向不存在的页面：' . $slug, 'css:' . $row['id'], '改 page_slug 或删掉该片段');
            }
            $check = self::validateCss((string) $row['content']);
            if (!$check['ok']) {
                $add('error', 'CSS_SYNTAX', 'CSS「' . $row['title'] . '」语法异常：' . implode('；', $check['errors']), 'css:' . $row['id']);
            }
        }

        // ── JS ──────────────────────────────────────────────────────
        $jsRows = SiteJs::where('site_id', $siteId)->whereNull('delete_time')->select()->toArray();
        foreach ($jsRows as $row) {
            $slug = trim((string) ($row['page_slug'] ?? ''));
            // JS 允许 category/detail/search 这类没有 site_page 的伪页面
            if ($slug !== '' && !in_array($slug, ['category', 'detail', 'search'], true) && !isset($pageSlugs[$slug])) {
                $add('error', 'JS_PAGE_MISSING', 'JS「' . $row['title'] . '」指向不存在的页面：' . $slug, 'js:' . $row['id'], '改 page_slug 或删掉该片段');
            }
            $check = self::validateJs((string) $row['content']);
            if (!$check['ok']) {
                $add('error', 'JS_SYNTAX', 'JS「' . $row['title'] . '」结构异常：' . implode('；', $check['errors']), 'js:' . $row['id']);
            }
        }

        // ── 菜单 ────────────────────────────────────────────────────
        $menus = SiteMenu::where('site_id', $siteId)->whereNull('delete_time')->select()->toArray();
        foreach ($menus as $menu) {
            $url = trim((string) $menu['url']);
            if ($url === '' || $url === '#' || preg_match('#^https?://#i', $url)
                || str_starts_with($url, 'mailto:') || str_starts_with($url, 'tel:')) {
                continue;
            }
            if (str_starts_with($url, '/p/')) {
                $slug = substr($url, 3);
                if (!isset($pageSlugs[$slug])) {
                    $add('warning', 'MENU_PAGE_MISSING', '菜单「' . $menu['title'] . '」指向不存在的页面：' . $url, 'menu:' . $menu['id']);
                }
            } elseif (str_starts_with($url, '/c/')) {
                $slug = substr($url, 3);
                $exists = SiteContent::where('site_id', $siteId)->where('slug', $slug)->whereNull('delete_time')->find();
                if (!$exists) {
                    $add('warning', 'MENU_CONTENT_MISSING', '菜单「' . $menu['title'] . '」指向不存在的内容：' . $url, 'menu:' . $menu['id']);
                }
            } elseif (str_starts_with($url, '/category/')) {
                // 分类页死链（2026-12-10 补）：/category/{slug} 必须有对应分类，否则前台 404
                $slug = substr($url, 10);
                if (!isset($catSlugs[$slug])) {
                    $add('warning', 'MENU_CATEGORY_MISSING', '菜单「' . $menu['title'] . '」指向不存在的分类：' . $url, 'menu:' . $menu['id']);
                }
            }
        }

        // ── 评分 ────────────────────────────────────────────────────
        // error 重罚、warning 轻罚且**封顶 20 分**：大站动辄几十条缺封面/缺摘要，
        // 不封顶会让"内容很多但都合格"的站点也恒为 0 分，评分就失去指导意义。
        $errorPenalty   = 0;
        $warningPenalty = 0;
        foreach ($issues as $issue) {
            if ($issue['level'] === 'error') {
                $errorPenalty += 12;
            } elseif ($issue['level'] === 'warning') {
                $warningPenalty += 4;
            }
        }
        $score = max(0, min(100, 100 - $errorPenalty - min(20, $warningPenalty)));
        $level = 'ok';
        foreach ($issues as $issue) {
            if ($issue['level'] === 'error') {
                $level = 'error';
                break;
            }
            if ($issue['level'] === 'warning') {
                $level = 'warning';
            }
        }

        $stats = [
            'pages'    => count($pages),
            'blocks'   => count($blocks),
            'contents' => count($contents),
            'css'      => count($cssRows),
            'js'       => count($jsRows),
            'menus'    => count($menus),
            'placements' => count($placements),
            'errors'   => count(array_filter($issues, static fn ($i) => $i['level'] === 'error')),
            'warnings' => count(array_filter($issues, static fn ($i) => $i['level'] === 'warning')),
        ];

        return [
            'site_id' => $siteId,
            'level'   => $level,
            'score'   => $score,
            'issues'  => $issues,
            'stats'   => $stats,
            'checked_at' => date('Y-m-d H:i:s'),
        ];
    }

    // =====================================================================
    // 九、内部工具
    // =====================================================================

    /**
     * 巡检问题的后台修复入口（2026-12-10）
     *
     * target 形如 `content:12` / `block:5` / `site:3`，映射到后台对应列表页并带上站点作用域。
     * 认不出的 target 返回空串（前端不渲染按钮），不猜。
     *
     * @param string $target
     * @param int    $siteId
     * @return string
     */
    private static function adminFixUrl(string $target, int $siteId): string
    {
        $map = [
            'site'    => '/admin/site/index',
            'page'    => '/admin/site_page/index',
            'content' => '/admin/site_content/index',
            'block'   => '/admin/site_block/index',
            'menu'    => '/admin/site_menu/index',
            'css'     => '/admin/site_css/index',
            'js'      => '/admin/site_js/index',
        ];
        $prefix = explode(':', $target, 2)[0];

        return isset($map[$prefix]) ? $map[$prefix] . '?site_id=' . $siteId : '';
    }

    /**
     * 递归收集 config 里的本地资源路径（只认 /uploads/ 与 /static/site/img/ 前缀）
     *
     * @param array $config
     * @return string[]
     */
    private static function imagePathsInConfig(array $config): array
    {
        $out = [];
        array_walk_recursive($config, static function ($value) use (&$out): void {
            if (!is_string($value)) {
                return;
            }
            $value = trim($value);
            if (str_starts_with($value, '/uploads/') || str_starts_with($value, '/static/site/img/')) {
                $out[$value] = true;
            }
        });

        return array_keys($out);
    }

    /**
     * config 解码（模型可能返回字符串，也可能被上层换成数组）
     *
     * @param mixed $config
     * @return array
     */
    public static function decodeConfig($config): array
    {
        if (is_array($config)) {
            return $config;
        }
        if (!is_string($config) || trim($config) === '') {
            return [];
        }
        $decoded = json_decode($config, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * config 编码（空数组落 `{}`，避免 null 与空串两种"空"形态）
     *
     * @param array $config
     * @return string
     */
    public static function encodeConfig(array $config): string
    {
        if ($config === []) {
            return '{}';
        }

        return (string) json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * 区块显示名（标题 > node 标识 > 类型 > id）
     *
     * @param array $row
     * @return string
     */
    public static function blockDisplayName(array $row): string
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

    /**
     * 页面 slug 归一化（前台路由只认 `[A-Za-z0-9\-_]+`）
     *
     * @param string $slug
     * @return string
     * @throws \RuntimeException 归一化后为空
     */
    public static function normalizeSlug(string $slug): string
    {
        $slug = strtolower(trim($slug));
        $slug = (string) preg_replace('/[^a-z0-9\-_]+/', '-', $slug);
        $slug = trim((string) preg_replace('/-+/', '-', $slug), '-');

        if ($slug === '') {
            throw new \RuntimeException('路径标识不能为空：请使用英文字母、数字、连字符或下划线（中文请先转拼音）');
        }

        return $slug;
    }
}
