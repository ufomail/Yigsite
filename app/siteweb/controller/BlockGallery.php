<?php
/**
 * 区块总览（2026-12-01 新增）
 * ============================================================================
 * 一页看全 43 种站点区块：**参数契约 + 示例 JSON + 真实渲染**。
 *
 * ## 为什么需要
 *
 * 区块参数（`cd_site_block.config`）是"按键解释的 JSON"——43 种类型各有各的键。
 * 此前只有两条途径知道该怎么写：① 后台表单（只给字段名，不给完整示例）；
 * ② 翻模板源码（`view/block/{type}.html`）。开发调试时只能反复试错。
 *
 * 本页把三件事放在一起：
 *   · **字段契约** —— 直接读 `app/sys/config/syssiteblock.php`（后台联动表单的同一份）；
 *   · **示例 JSON** —— 可整段复制到后台「区块管理 → 区块参数」；
 *   · **真实渲染** —— 用同一套 `view/block/{type}.html` 渲染，看效果即知配对不对。
 *
 * ## 与 `/themes`（主题预览墙）的分工
 *
 *   · `/themes` —— 同一份内容 × N 套主题，回答"换主题长什么样"；
 *   · `/blocks` —— 同一套主题 × N 种区块，回答"这个区块怎么配"。
 *
 * ## 顺带产出：契约漂移检查
 *
 * 每块同时列出「契约声明的键」与「模板实际读取的键」，不一致时标红。
 * 这不是洁癖：契约有、模板不读 ⇒ 后台填了页面不显示；模板读、契约没有 ⇒ 后台根本填不了。
 * 两种都会让运营以为"保存成功了"，但页面没变。
 *
 * ## 示例数据的两个来源
 *
 *   ① 手工示例（`demoOverride()`）：43 种里绝大多数，内容贴近真实站点文案；
 *   ② 自动示例（`autoProps()`）：未手工覆盖的类型，按契约字段类型生成占位值。
 * 新增区块类型时**不需要改本文件**——自动示例保证它先能渲染出来，再看是否需要调优。
 *
 * ## 访问闸门
 *
 * 与 `/themes` 同口径：仅 `APP_DEBUG=true` 或环境变量 `SITE_BLOCK_GALLERY=1`。
 * 其余一律 404——用 404 而不是 403，不暴露"这里有个工具页"。
 *
 * ## 动效演示（2026-12-08）
 *
 * 本页新增「动效」专区：预设清单读 `app/sys/config/sysblockmotion.php`，
 * 现场可以把任意预设套到**真实渲染的区块**上重播（只在本页生效，不写库）；
 * 每块右侧预览也各带一条动效条，选完即看——用来回答"这个动效装在这块上是什么感觉"。
 *
 * @author guangtui
 */

namespace app\siteweb\controller;

use data\model\SitePage;
use think\facade\View;

class BlockGallery extends Base
{
    /** 演示图根路径（静态资源走 public 根，不拼应用前缀） */
    private const DEMO_IMG = '/static/site/img/demo/';

    /**
     * 契约键 → 模板键的已知别名（与 `Base::normalizeBlockProps()` 同源）
     *
     * 归一化在渲染期把扁平键转成嵌套结构，但漂移检测比的是"契约声明的键"与
     * "模板源码里出现的键"。不映射的话，归一化生效了页面还会报假漂移。
     */
    private const PROP_ALIAS = [
        'hero'         => ['desc' => 'subtitle', 'button' => 'ctas', 'button2' => 'ctas'],
        'footer-links' => ['brand_name' => 'brand', 'brand_desc' => 'brand', 'items' => 'columns'],
        // 2026-12-01 契约对齐：后台用 reverse(0/1)，模板读 side(left/right)
        'image-text'   => ['reverse' => 'side'],
    ];

    /**
     * 控制器消费、模板不出现的键
     *
     * 列表类区块的取数参数（取几类/几条/哪个分类）由 `Base::renderNodes()` 读取后查库，
     * 模板只负责渲染拿到手的 `items` —— 这些键不出现在模板里是**正常**的，
     * 不排除会误报成"契约有、模板不读"。
     */
    private const CONTROLLER_KEYS = ['type', 'limit', 'category', 'reveal'];

    /**
     * 运行时派生、模板会读、但不该进后台表单的键
     *
     * `hero.reveal=words` 时由 `Base::normalizeBlockProps()` 把 `title` 拆成 `title_words`，
     * 模板读它、契约不声明（后台不该手填）。不排除会被误报成"模板读取、契约没声明"。
     */
    private const DERIVED_KEYS = ['title_words'];

    /**
     * 预览框内表现受限的区块（2026-12-01）
     *
     * `.bg-block` / `.bg-preview` 都是 `overflow: hidden` 的圆角容器，会让 `position: sticky`
     * 以它们为滚动参照（等于钉不住）。这是工具页的固有限制，不是区块缺陷——
     * 在预览条上直说，免得每次都有人以为 sticky 写坏了。
     */
    private const PREVIEW_NOTES = [
        'sticky-story' => '预览框是 overflow:hidden 容器，sticky 在框内不生效；真实页面里左侧文案会正常钉住（已实测 aside 稳定在 top:96px）。',
    ];

    /**
     * 区块分组（仅用于总览页展示）
     *
     * 分法不按代码结构，而按**"放上去解决什么问题"**——来这一页的人是
     * "想加一块内容但不知道用哪个"，不是来查源码的：
     *   ① 首屏与叙事：讲清是什么、为什么选你；
     *   ② 内容与展示：拉数据、摆证据；
     *   ③ 对比与问答：帮客户比较、查规格、解疑；
     *   ④ 转化与联系：引导留资或联系；
     *   ⑤ 全站骨架：每页复用的导航/页脚/版权。
     *
     * 为什么放这里而不是 `syssiteblock.php`：分组只服务本页展示，后台联动表单不需要它。
     * 代价是新增区块要来登记一行——漏了会落到「未分类」组，页面上直接看得见。
     */
    private const GROUPS = [
        '首屏与叙事' => [
            'hero', 'rich-text', 'image-text', 'feature-grid', 'module-tabs', 'stats', 'steps', 'sticky-story', 'timeline',
        ],
        '内容与展示' => [
            'logo-wall', 'case-list', 'news-list', 'content-list', 'team', 'testimonials',
            'gallery', 'carousel', 'bento', 'video', 'download', 'search',
        ],
        '对比与问答' => [
            'comparison-table', 'spec-table', 'faq', 'accordion', 'pricing',
        ],
        '转化与联系' => [
            'cta', 'contact-form', 'float-contact', 'banner-bar', 'quick-links', 'map',
        ],
        '全站骨架' => [
            'nav', 'footer-links', 'copyright', 'marquee-text',
            // 2026-12-03：自定义 HTML（仿站逐屏复刻的逃生舱）与"骨架/结构类"放同组
            'raw-html',
        ],
        // 2026-12-02（P3）交互区块单列一组：它们的验收点是「无 JS 可读 + 有 JS 增强」，
        // 与纯展示区块不同，集中一组便于做交互回归。
        '交互' => [
            'countdown', 'pricing-toggle', 'testimonial-slider', 'counter', 'before-after', 'toc',
        ],
    ];

    /**
     * 总览页：按契约顺序列出全部区块
     *
     * @return string
     */
    public function index()
    {
        $this->guard();

        $types     = (array) ($this->contract()['block_types'] ?? []);
        $overrides = $this->demoOverride();

        // 列表类区块取的是本站真实内容：站点没有该类型内容时，渲染出来是空的
        // （看起来像坏页），故提前探一次并给提示。
        $hasCase = $this->contents(1, 1) !== [];
        $hasNews = $this->contents(2, 1) !== [];

        $blocks     = [];
        $driftCount = 0;

        foreach ($types as $type => $def) {
            $props = $overrides[$type] ?? $this->autoProps((array) $def);

            $declared = $this->declaredKeys((array) $def);
            $actual   = $this->templateKeys((string) $type);

            // 条目键（items / plans）在模板里是集合，不参与"字段级"漂移比较
            $itemsKey   = (string) ($def['items_key'] ?? 'items');

            // 契约键 → 模板键的已知别名（归一化在渲染期完成，检测时按别名比）；
            // 必须先映射再排除集合键：footer-links 的 `items` 归一化后正是模板读的 `columns`。
            $contractSide = array_map(
                static fn (string $k): string => self::PROP_ALIAS[$type][$k] ?? $k,
                $declared
            );
            $contractSide = array_values(array_diff(
                $contractSide,
                array_merge([$itemsKey], self::CONTROLLER_KEYS)
            ));
            // 模板可能同时读「别名源键」（image-text 既读归一化后的 side，也兼容存量手写的 reverse），
            // 这些键在契约侧已被映射掉，模板侧不排除会报**假漂移**（2026-12-11 修）。
            $templateSide = array_values(array_diff(
                $actual,
                array_merge([$itemsKey], self::DERIVED_KEYS, array_keys((array) (self::PROP_ALIAS[$type] ?? [])))
            ));

            $contractOnly = array_values(array_diff($contractSide, $templateSide));
            $templateOnly = array_values(array_diff($templateSide, $contractSide));

            if ($contractOnly !== [] || $templateOnly !== []) {
                $driftCount++;
            }

            $blocks[] = [
                'type'         => (string) $type,
                'label'        => (string) ($def['label'] ?? $type),
                'anchor'       => 'b-' . $type,
                'fields'       => $this->fieldRows((array) $def),
                'handmade'     => isset($overrides[$type]),
                'json'         => htmlspecialchars($this->prettyJson($props), ENT_QUOTES, 'UTF-8'),
                'html'         => $this->renderBlock((string) $type, $props),
                'hint'         => $this->emptyHint((string) $type, $hasCase, $hasNews),
                'contract_only' => $contractOnly,
                'template_only' => $templateOnly,
                // 供前端搜索：类型名 + 中文名 + 全部键名，一处命中即可
                'search'       => $type . ' ' . ($def['label'] ?? '') . ' '
                    . implode(' ', array_merge($declared, $actual)),
            ];
        }

        $groups = $this->groupBlocks($blocks);

        // 动效演示（2026-12-08）：预设清单读契约，演示区块复用本页已渲染的真实 HTML
        $motion = $this->motionContract();
        $demoHtml = '';
        foreach ($blocks as $block) {
            if ($block['type'] === 'feature-grid') {
                $demoHtml = (string) $block['html'];
                break;
            }
        }

        return View::fetch('page/block-gallery', [
            'groups'      => $groups,
            'blocks'      => $blocks,
            'layouts'     => $this->layoutContracts(),
            'block_count' => count($blocks),
            'group_count' => count($groups),
            'drift_count' => $driftCount,
            'siteName'    => (string) ($this->site->name ?? '示例站点'),
            'themeCode'   => (string) ($this->site->theme_code ?? 'default'),
            'base'        => $this->siteBase(),
            'site_query'  => $this->debugQuery(),
            // —— 动效专区 ——
            'motion_groups'   => $this->motionGroups($motion),
            'motion_triggers' => $this->motionOptions((array) ($motion['triggers'] ?? []), false),
            'motion_easings'  => $this->motionOptions((array) ($motion['easings'] ?? []), true),
            'motion_durations' => (array) ($motion['durations'] ?? []),
            'motion_defaults' => (array) ($motion['defaults'] ?? []),
            'motion_total'    => count((array) ($motion['presets'] ?? [])),
            'motion_json'     => htmlspecialchars($this->motionSample($motion), ENT_QUOTES, 'UTF-8'),
            'motion_demo'     => $demoHtml,
            // 前端脚本要用的同一份契约（JSON 平铺，避免模板里再拼一遍）
            'motion_config'   => (string) json_encode(
                [
                    'presets'   => (array) ($motion['presets'] ?? []),
                    'triggers'  => (array) ($motion['triggers'] ?? []),
                    'easings'   => (array) ($motion['easings'] ?? []),
                    'durations' => (array) ($motion['durations'] ?? []),
                    'defaults'  => (array) ($motion['defaults'] ?? []),
                    'limits'    => (array) ($motion['limits'] ?? []),
                ],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            ),
        ]);
    }

    /**
     * 读取动效契约（`app/sys/config/sysblockmotion.php`）
     *
     * 与区块契约同款：直接读文件，避免本页在裸 App 上下文里拿不到 config()。
     *
     * @return array
     */
    protected function motionContract(): array
    {
        return \base\PlatformConfig::get('sysblockmotion');
    }

    /**
     * 按 `group` 分组预设（保持契约里的定义顺序）
     *
     * 模板只消费这个结构：演示墙与「每块动效条」都按组排（基础/强调/群体/持续），
     * 不按内部实现顺序——来这一页的人是"想给这块加个动效"，不是来读源码的。
     *
     * @param array $contract 动效契约
     * @return array<int,array{name:string,presets:array<int,array{key:string,label:string,note:string,loop:bool,defaults:array}>}>
     */
    protected function motionGroups(array $contract): array
    {
        $presets = (array) ($contract['presets'] ?? []);
        $groups  = [];

        foreach ($presets as $key => $def) {
            $name = (string) ($def['group'] ?? '其他');
            $groups[$name][] = [
                'key'      => (string) $key,
                'label'    => (string) ($def['label'] ?? $key),
                'note'     => (string) ($def['note'] ?? ''),
                'loop'     => !empty($def['loop']),
                'defaults' => (array) ($def['defaults'] ?? []),
            ];
        }

        $out = [];
        foreach ($groups as $name => $items) {
            $out[] = ['name' => (string) $name, 'presets' => $items];
        }

        return $out;
    }

    /**
     * 把「键值映射」转成模板好用的列表（触发方式 / 缓动）
     *
     * 为什么不直接在模板里 `volist` 关联数组：ThinkPHP 的 `key` 属性给的是**循环序号**
     * （1、2、3…），不是数组键；本页要同时输出 `value="scroll"` 与中文名，
     * 在控制器里先摊平最省事（2026-12-08 实测踩过：下拉 value 变成 1/2/3/4）。
     *
     * @param array $map      形如 ['scroll' => '进入视口', ...] 或 ['expo' => ['label'=>..,'css'=>..]]
     * @param bool  $hasLabel 值本身是数组（取其 label）还是字符串
     * @return array<int,array{key:string,label:string}>
     */
    protected function motionOptions(array $map, bool $hasLabel): array
    {
        $out = [];
        foreach ($map as $key => $value) {
            $out[] = [
                'key'   => (string) $key,
                'label' => $hasLabel
                    ? (string) ($value['label'] ?? $key)
                    : (string) $value,
            ];
        }

        return $out;
    }

    /**
     * 演示用 JSON（可整段复制到后台「区块参数」）
     *
     * 取契约默认值 + `fade-up`（默认预设），保证示例与默认行为一致；
     * 运营复制后只改 preset 即可。
     *
     * @param array $contract
     * @return string
     */
    protected function motionSample(array $contract): string
    {
        $defaults = (array) ($contract['defaults'] ?? []);
        $sample   = [
            'preset'   => 'fade-up',
            'trigger'  => (string) ($defaults['trigger'] ?? 'scroll'),
            'duration' => (int) ($defaults['duration'] ?? 700),
            'delay'    => (int) ($defaults['delay'] ?? 0),
            'easing'   => (string) ($defaults['easing'] ?? 'expo'),
            'distance' => (int) ($defaults['distance'] ?? 24),
            'stagger'  => (int) ($defaults['stagger'] ?? 80),
            'once'     => 1,
        ];

        return $this->prettyJson(['motion' => $sample]);
    }

    /**
     * 骨架（layout）清单：读 `app/sys/config/syslayout.php`
     *
     * 与区块契约同理——面板/工具页不解析模板，读同一份静态能力表；
     * 改骨架模板必须同步该配置（`SiteLayoutRegionTest` 守着）。
     *
     * @return array<int,array{key:string,label:string,note:string,regions:string[],has_header:bool,has_main:bool,has_aside:bool,has_footer:bool,aside_count:int}>
     */
    protected function layoutContracts(): array
    {
        $all = \base\PlatformConfig::get('syslayout');

        $out = [];
        foreach ($all as $key => $def) {
            $regions = array_values(array_map('strval', (array) ($def['regions'] ?? [])));
            $out[] = [
                'key'         => (string) $key,
                'label'       => (string) ($def['label'] ?? $key),
                'note'        => (string) ($def['note'] ?? ''),
                'regions'     => $regions,
                'has_header'  => in_array('header', $regions, true),
                'has_main'    => in_array('main', $regions, true),
                'has_aside'   => in_array('aside', $regions, true),
                'has_footer'  => in_array('footer', $regions, true),
            ];
        }

        return $out;
    }

    /**
     * 单套骨架的真实渲染（被「骨架展示」的「看真实渲染 →」链接引用）
     *
     * 做法：取本站首页，克隆一份把 `layout_key` 强制成目标骨架，
     * 再走 `renderPage()` —— 与真实访问同一条渲染链，只是换了骨架，
     * 所以看到的就是"这套骨架套上本站内容"的样子（而不是另画的示意图）。
     *
     * @param string $key 骨架键（必须是 syslayout.php 里登记过的）
     * @return string
     */
    public function layout(string $key = 'default')
    {
        $this->guard();

        $key = strtolower(trim($key));
        $contracts = $this->layoutContracts();
        $known = array_column($contracts, 'key');
        if (!in_array($key, $known, true)) {
            abort(404, '骨架不存在：' . $key);
        }

        $page = \data\model\SitePage::where('site_id', $this->site->id)
            ->where('is_home', 1)
            ->where('status', 1)
            ->whereNull('delete_time')
            ->find();

        if (!$page) {
            abort(404, '本站没有首页，无法渲染骨架预览');
        }

        // 只在内存里改 layout_key（不 save）：resolveLayout() 里页面级值优先，正好能覆盖站点/主题预设。
        // 注意：不要 clone 模型再赋值——TP 模型克隆后赋值会抛 InvalidArgumentException（实测 500）。
        $page->layout_key = $key;

        return $this->renderPage($page);
    }

    /**
     * 按「放上去解决什么问题」分组
     *
     * 未在 `GROUPS` 里登记的新类型落到「未分类」组——不报错，而是让遗漏**可见**：
     * 页面上多出一个「未分类」分组，比悄悄混进某一组更容易被发现。
     *
     * @param array $blocks 已构建好的区块数据（每个含 type）
     * @return array<int,array{name:string,blocks:array}>
     */
    protected function groupBlocks(array $blocks): array
    {
        $byType = [];
        foreach ($blocks as $block) {
            $byType[(string) $block['type']] = $block;
        }

        $groups = [];
        foreach (self::GROUPS as $name => $types) {
            $items = [];
            foreach ($types as $type) {
                if (isset($byType[$type])) {
                    $items[] = $byType[$type];
                    unset($byType[$type]);
                }
            }
            if ($items !== []) {
                $groups[] = ['name' => $name, 'blocks' => $items];
            }
        }

        if ($byType !== []) {
            $groups[] = ['name' => '未分类（新增区块请登记分组）', 'blocks' => array_values($byType)];
        }

        return $groups;
    }

    /**
     * 访问闸门（与 ThemePreview::guard 同口径）
     *
     * 本页会列出全部区块的参数结构与真实渲染，属于开发/售前工具，不该在公开站点裸奔。
     * 用 404 而不是 403：不暴露页面存在。
     */
    protected function guard(): void
    {
        if (app()->isDebug()) {
            return;
        }
        if ((string) env('SITE_BLOCK_GALLERY', '') === '1') {
            return;
        }

        abort(404, '页面不存在');
    }

    /**
     * 读取区块参数契约（`app/sys/config/syssiteblock.php`）
     *
     * 直接读文件而不走 `config()`：本页可能在裸 App 引导的上下文里执行（同
     * `SchemaService::appTypeKey()` 的理由），那种上下文里 `app/sys/config/*` 未加载。
     *
     * @return array
     */
    protected function contract(): array
    {
        return \base\PlatformConfig::get('syssiteblock');
    }

    /**
     * 手工示例：能真正体现区块形态的一组参数
     *
     * 键一律按**模板实际读取的键**写（不是契约字段名）——本页要的是"渲染出来"，
     * 契约与模板不一致的地方由漂移提示单独暴露，不在这里替它们兜底。
     *
     * @return array<string,array>
     */
    protected function demoOverride(): array
    {
        $img = self::DEMO_IMG;

        return [
            'hero' => [
                'eyebrow'  => 'DEMO',
                'title'    => '一屏说清价值，三秒抓住客户',
                'subtitle' => '主视觉是首页第一屏：标题 + 双按钮 + 数据指标 + 右侧主图。',
                // 2026-12-01：标题逐词上浮示例（中文按字、英文按词，纯 CSS 交错）
                'reveal'   => 'words',
                'ctas'     => [
                    ['text' => '预约演示', 'url' => '/p/contact', 'style' => 'primary'],
                    ['text' => '查看案例', 'url' => '/cases', 'style' => 'secondary'],
                ],
                'stats'    => [
                    ['value' => '120+', 'label' => '服务客户'],
                    ['value' => '40%', 'label' => '成交提升'],
                    ['value' => '8 年', 'label' => '行业经验'],
                ],
                'image'    => $img . 'hero/tech.svg',
            ],

            'rich-text' => [
                'title' => '富文本',
                'html'  => '<p>富文本用于<strong>长文说明</strong>：关于我们、服务条款、活动细则。</p>'
                    . '<ul><li>直接粘贴 HTML；空内容时区块不输出</li><li>样式交给 <code>.site-prose</code></li></ul>',
            ],

            'image-text' => [
                'side'  => 'right',
                'title' => '图文（图右文左）',
                'html'  => '<p>用于产品能力、架构说明、服务流程的分段介绍。文案与图左右互换只需改 <code>side</code>。</p>',
                'image' => $img . 'product/tech.svg',
            ],

            'feature-grid' => [
                'eyebrow'  => '核心能力',
                'title'    => '功能网格',
                'subtitle' => '2~4 列自适应卡片，卡片内可放图标或配图。',
                'columns'  => '3',
                'items'    => [
                    ['icon' => '◎', 'title' => '能力一', 'desc' => '一句话说清这项能力解决什么问题。', 'link' => '/p/contact'],
                    ['icon' => '◈', 'title' => '能力二', 'desc' => '卡片支持配图，与图标二选一。', 'link' => ''],
                    ['icon' => '▲', 'title' => '能力三', 'desc' => '链接可留空，留空即不可点击。', 'link' => ''],
                ],
            ],

            'module-tabs' => [
                'title'   => '模块页签',
                'columns' => '3',
                'tabs'    => [
                    ['title' => '模块 A', 'items' => ['要点一', '要点二', '要点三']],
                    ['title' => '模块 B', 'items' => ['要点一', '要点二']],
                    ['title' => '模块 C', 'items' => ['要点一', '要点二', '要点三', '要点四']],
                ],
            ],

            'stats' => [
                'title'    => '数据指标',
                'subtitle' => '数字要短（120+ / 40% / 8 年），说明不超过 8 个字。',
                'items'    => [
                    ['value' => '120+', 'label' => '服务客户'],
                    ['value' => '40%', 'label' => '成交提升'],
                    ['value' => '8 年', 'label' => '行业经验'],
                    ['value' => '99.9%', 'label' => '服务可用'],
                ],
            ],

            'logo-wall' => [
                'title'  => '客户 logo 墙',
                'images' => [
                    $img . 'logo/tech.svg',
                    $img . 'logo/dark.svg',
                    $img . 'logo/enterprise.svg',
                    $img . 'logo/editorial.svg',
                ],
            ],

            'faq' => [
                'title' => '常见问题',
                'items' => [
                    ['q' => 'FAQ 与折叠面板有什么区别？', 'a' => 'FAQ 用于 SEO 问答（会输出 FAQPage 结构化数据），折叠面板用于纯排版折叠。'],
                    ['q' => '问答条数有上限吗？', 'a' => '建议 4~8 条；过多会让首屏被问答占满。'],
                    ['q' => '回答可以放 HTML 吗？', 'a' => '可以，但建议只放纯文本与强调标签。'],
                ],
            ],

            'accordion' => [
                'title' => '折叠面板',
                'items' => [
                    ['q' => '适用场景', 'a' => '服务条款、技术细节等"不看不影响决策、要看能查"的内容。'],
                    ['q' => '与 FAQ 的区别', 'a' => '折叠面板不参与结构化数据，纯排版用途。'],
                ],
            ],

            'comparison-table' => [
                'title'    => '方案对比表',
                'subtitle' => '第一列为行标题，其余为各方案取值；列数由表头决定。',
                'columns'  => ['能力', '标准版', '专业版', '旗舰版'],
                'rows'     => [
                    ['站点数量', '1', '3', '不限'],
                    ['自定义 CSS', '—', '✓', '✓'],
                    ['专属主题', '—', '—', '✓'],
                    ['技术支持', '工单', '工单 + 电话', '专属顾问'],
                ],
            ],

            'pricing' => [
                'eyebrow'  => '定价',
                'title'    => '价格方案',
                'subtitle' => '建议 3 档；强调档只设一个，否则等于没有强调。',
                'columns'  => '3',
                'plans'    => [
                    [
                        'name' => '标准版', 'price' => '¥ 3,980', 'badge' => '',
                        'highlight' => '0',
                        'features' => ['单站点', '基础模板', '工单支持'],
                    ],
                    [
                        'name' => '专业版', 'price' => '¥ 9,800', 'badge' => '最常选择',
                        'highlight' => '1',
                        'features' => ['3 个站点', '自定义 CSS', '工单 + 电话'],
                    ],
                    [
                        'name' => '旗舰版', 'price' => '面议', 'badge' => '',
                        'highlight' => '0',
                        'features' => ['站点不限', '专属主题', '专属顾问'],
                    ],
                ],
            ],

            'cta' => [
                'title'  => '准备好开始了吗？',
                'html'   => '留下联系方式，顾问会在 1 个工作日内与你联系。',
                'button' => ['text' => '立即咨询', 'url' => '/p/contact', 'style' => 'secondary'],
            ],

            'contact-form' => [
                'title'    => '预约演示',
                'subtitle' => '本表单为演示，页面内已禁用提交；真实页面会写入 site_form_entry。',
                'form_key' => 'demo',
                'button'   => '提交预约',
                'info'     => [
                    ['label' => '电话', 'value' => '400-000-0000'],
                    ['label' => '邮箱', 'value' => 'hello@example.com'],
                ],
            ],

            'nav' => [
                'cta_text' => '预约演示',
            ],

            'footer-links' => [
                // 真实站点若配置了「页脚菜单」，模板优先用菜单；本页显式传空以演示扁平参数的兜底结构。
                // 契约是扁平的（brand_name/brand_desc + items[{title,text,url}]），
                // 渲染期由 Base::normalizeBlockProps() 折成 brand{}/columns[]（同列标题自动归列）。
                'brand_name' => '站点品牌',
                'brand_desc' => '一句话品牌简介，控制在 40 字内。',
                'items'      => [
                    ['title' => '产品', 'text' => '功能总览', 'url' => '/p/about'],
                    ['title' => '产品', 'text' => '价格方案', 'url' => '/p/contact'],
                    ['title' => '公司', 'text' => '关于我们', 'url' => '/p/about'],
                    ['title' => '公司', 'text' => '联系方式', 'url' => '/p/contact'],
                ],
            ],

            'copyright' => [
                'text' => '© 2026 站点品牌 保留所有权利',
                'icp'  => '京ICP备00000000号',
                'link' => '/p/about',
            ],

            'steps' => [
                'title' => '合作流程',
                'items' => [
                    ['step' => '01', 'title' => '需求沟通', 'desc' => '确认站点数量、栏目与内容来源。'],
                    ['step' => '02', 'title' => '方案报价', 'desc' => '给出栏目结构、主题与工期。'],
                    ['step' => '03', 'title' => '搭建上线', 'desc' => '内容迁移、域名解析、正式发布。'],
                ],
            ],

            // 2026-12-01 新增：滚动叙事（左侧文案钉住，右侧节点随滚动点亮）
            'sticky-story' => [
                'eyebrow'  => '交付过程',
                'title'    => '从签约到上线，每一步都看得见',
                'subtitle' => '左侧文案在滚动时保持不动，右侧节点进入视口中部时点亮——用来讲有节奏的过程，而不是一次列完。',
                'side'     => 'left',
                'cta'      => ['text' => '了解实施方式', 'url' => '/p/about', 'style' => 'secondary'],
                'items'    => [
                    ['step' => '01', 'title' => '栏目与内容梳理', 'desc' => '把现有站点、画册、公众号内容对齐到同一套栏目结构。'],
                    ['step' => '02', 'title' => '主题与版式', 'desc' => '先定主题包与骨架，再逐屏校对视效与信息密度。'],
                    ['step' => '03', 'title' => '内容迁入', 'desc' => '案例、新闻、产品批量导入，图片统一走站点素材目录。'],
                    ['step' => '04', 'title' => '上线与交接', 'desc' => '域名解析、备案信息、表单通知与后台账号一次性交付。'],
                ],
            ],

            'team' => [
                'title'   => '核心团队',
                'columns' => '4',
                'items'   => [
                    ['avatar' => $img . 'avatar/tech.svg', 'name' => '张工', 'role' => '技术负责人', 'desc' => '负责架构与交付。'],
                    ['avatar' => $img . 'avatar/dark.svg', 'name' => '李工', 'role' => '设计负责人', 'desc' => '负责视觉与体验。'],
                    ['avatar' => $img . 'avatar/enterprise.svg', 'name' => '王工', 'role' => '客户成功', 'desc' => '负责上线与培训。'],
                ],
            ],

            'testimonials' => [
                'title'   => '客户评价',
                'columns' => '3',
                'items'   => [
                    ['quote' => '上线两周询盘量翻了一倍，后台改内容不用再找技术。', 'name' => '陈经理', 'company' => '某制造企业', 'rating' => '5'],
                    ['quote' => '从旧站迁移只用了三天，文案和图片全部保留。', 'name' => '赵总监', 'company' => '某咨询公司', 'rating' => '5'],
                    ['quote' => '主题一换整个站的气质就变了，比改版便宜太多。', 'name' => '刘总', 'company' => '某贸易公司', 'rating' => '4'],
                ],
            ],

            'timeline' => [
                'title' => '发展历程',
                'items' => [
                    ['date' => '2018', 'title' => '成立', 'desc' => '三人团队，从建站外包起步。'],
                    ['date' => '2021', 'title' => '产品化', 'desc' => '沉淀出站点域与区块体系。'],
                    ['date' => '2026', 'title' => '站点上线', 'desc' => '一套后台管理 N 个站点。'],
                ],
            ],

            'gallery' => [
                'title'   => '图片墙（横向滚动）',
                'columns' => '3',
                // 2026-12-01：横向滚动示例（scroll-snap，纯 CSS）
                'axis'    => 'horizontal',
                'items'   => [
                    ['image' => $img . 'scene/tech.svg', 'title' => '场景一'],
                    ['image' => $img . 'case/tech-1.svg', 'title' => '场景二'],
                    ['image' => $img . 'case/tech-2.svg', 'title' => '场景三'],
                    ['image' => $img . 'scene/dark.svg', 'title' => '场景四'],
                ],
            ],

            // 2026-12-01 新增：轮播示例（自动播放 + 指示点 + 悬停暂停）
            'carousel' => [
                'title'    => '现场与案例',
                'subtitle' => '一次看一张、自动前进；悬停或聚焦时暂停，也可以手动切换。',
                'ratio'    => 'wide',
                'autoplay' => '1',
                'interval' => '5',
                'arrows'   => '1',
                'dots'     => '1',
                'items'    => [
                    ['image' => $img . 'case/tech-1.svg', 'title' => '展会现场', 'desc' => '三天接待 120+ 位客户。', 'link' => '/cases'],
                    ['image' => $img . 'case/tech-2.svg', 'title' => '系统演示', 'desc' => '现场跑通下单到同步 ERP。', 'link' => '/cases'],
                    ['image' => $img . 'scene/tech.svg', 'title' => '交付现场', 'desc' => '两周完成迁移与培训。', 'link' => '/cases'],
                ],
            ],

            'bento' => [
                'title' => '能力全景（便当盒 · 活体）',                // 2026-12-01：活体模式，格子依次浮起
                'live'  => '1',
                'items' => [
                    ['icon' => '◎', 'title' => '大格', 'desc' => 'size=big 占 2×2，用来放最重要的能力。', 'link' => '', 'size' => 'big'],
                    ['icon' => '◈', 'title' => '横向', 'desc' => 'size=wide 占 2×1。', 'link' => '', 'size' => 'wide'],
                    ['icon' => '▲', 'title' => '纵向', 'desc' => 'size=tall 占 1×2。', 'link' => '', 'size' => 'tall'],
                    ['icon' => '●', 'title' => '常规', 'desc' => 'size 留空即 1×1。', 'link' => '', 'size' => ''],
                ],
            ],

            'video' => [
                'title' => '产品演示视频',
                // 不填 embed：避免本页加载第三方播放器；真实站点填 B 站/腾讯视频播放器地址
                'cover' => $img . 'scene/dark.svg',
                'url'   => '/p/about',
                'desc'  => '留空 embed 时为「封面图 + 跳转链接」；填了 embed 才用 iframe 播放。',
            ],

            'download' => [
                'title' => '资料下载',
                'items' => [
                    ['title' => '产品白皮书', 'desc' => 'PDF', 'size' => '2.4 MB', 'url' => '/p/about'],
                    ['title' => '实施方案', 'desc' => 'PDF', 'size' => '1.1 MB', 'url' => '/p/about'],
                ],
            ],

            'banner-bar' => [
                'text'   => '限时活动：新站点首年 8 折',
                'tag'    => '活动',
                'tone'   => 'soft',
                'button' => ['text' => '了解详情', 'url' => '/p/contact', 'style' => 'primary'],
            ],

            'quick-links' => [
                'title'   => '快捷入口',
                'columns' => '4',
                'items'   => [
                    ['icon' => '▦', 'title' => '案例库', 'desc' => '按行业筛选', 'link' => '/cases'],
                    ['icon' => '✉', 'title' => '联系我们', 'desc' => '1 个工作日内回复', 'link' => '/p/contact'],
                    ['icon' => '▤', 'title' => '资料下载', 'desc' => '白皮书与方案', 'link' => '/p/about'],
                ],
            ],

            'marquee-text' => [
                'items' => [
                    ['text' => '展会营销'],
                    ['text' => '订货系统'],
                    ['text' => '官网站点'],
                    ['text' => '内容运营'],
                ],
            ],

            'case-list' => [
                'eyebrow'  => '客户案例',
                'title'    => '案例列表',
                'subtitle' => '自动读取本站点的内容（type=1），按 sortid 与发布时间排序。',
                'columns'  => '3',
                'limit'    => 3,
                'category' => '',
            ],

            'news-list' => [
                'eyebrow'  => '新闻',
                'title'    => '新闻列表',
                'subtitle' => '与案例列表同构，区别是取 type=2 的内容。',
                'columns'  => '3',
                'limit'    => 3,
                'category' => '',
            ],

            // 2026-12-01 新增：产品/方案的纵向规格表（与对比表互补）
            'spec-table' => [
                'eyebrow'  => '产品参数',
                'title'    => '规格参数表',
                'subtitle' => '纵向「参数名 / 参数值」，适合产品规格、服务范围、交付清单。',
                'layout'   => '2',
                'items'    => [
                    ['label' => '型号', 'value' => 'GT-2000', 'note' => '标准版'],
                    ['label' => '部署方式', 'value' => 'SaaS / 私有化'],
                    ['label' => '并发用户', 'value' => '不限', 'note' => '按账号计费'],
                    ['label' => '数据存储', 'value' => '国内多可用区'],
                ],
                'note'     => '以上为示例参数，实际以产品说明为准。',
            ],

            // 2026-12-01 新增：联系页的地图/到访（有坐标走地图内嵌，无坐标回退截图）
            'map' => [
                'title'    => '到访我们',
                'provider' => 'amap',
                'address'  => '广州市花都区风神商业中心',
                'lng'      => '113.2201',
                'lat'      => '23.4037',
                'traffic'  => "地铁 9 号线 · 花都广场站 B 口 600m\n楼下有访客车位，前台登记即可",
            ],

            // 2026-12-01 新增：全站悬浮联系条（fixed 常驻右下角，滚动一屏后淡入）
            'float-contact' => [
                'phone'       => '020-36966036',
                'wechat_qr'   => $img . 'scene/tech.svg',
                'wechat_text' => '微信扫码咨询',
                'message'     => '/p/contact',
                'position'    => 'right',
                'back_top'    => '1',
            ],

            // ── 2026-12-11 补：8 种后补区块的手工示例 ──────────────────────
            // 这批区块是 2026-12-02/03 陆续加的，此前只有 autoProps() 的占位 JSON
            // （页面上标「自动生成」），示例不体现真实形态。这里按**模板实际读取的键**补齐。
            'countdown' => [
                'eyebrow'    => '限时',
                'title'      => '距活动结束还有',
                'target'     => '2026-12-31 23:59',
                'ended_text' => '活动已结束',
                'tone'       => 'dark',
                'button'     => ['text' => '预约名额', 'url' => '/p/contact', 'style' => 'primary'],
            ],

            'pricing-toggle' => [
                'title'         => '按月还是按年？',
                'subtitle'      => '同一套方案两种计费周期，切换即换价；默认展示月付。',
                'monthly_label' => '按月付费',
                'annual_label'  => '按年付费',
                'annual_note'   => '年付省 20%',
                'items'         => [
                    [
                        'name' => '标准版', 'desc' => '单站点起步', 'monthly' => '¥ 399', 'annual' => '¥ 3,830',
                        'unit' => '/月', 'features' => ['单站点', '基础模板', '工单支持'],
                        'highlight' => '0',
                        'button' => ['text' => '选择标准版', 'url' => '/p/contact', 'style' => 'secondary'],
                    ],
                    [
                        'name' => '专业版', 'desc' => '多站点与自定义样式', 'monthly' => '¥ 980', 'annual' => '¥ 9,400',
                        'unit' => '/月', 'features' => ['3 个站点', '自定义 CSS', '工单 + 电话'],
                        'highlight' => '1',
                        'button' => ['text' => '选择专业版', 'url' => '/p/contact', 'style' => 'primary'],
                    ],
                ],
            ],

            'testimonial-slider' => [
                'eyebrow'  => '客户声音',
                'title'    => '评价轮播',
                'subtitle' => '一次显示一条、自动前进；悬停暂停，也可手动切换。',
                'autoplay' => '1',
                'interval' => '6',
                'items'    => [
                    ['quote' => '上线两周询盘量翻了一倍，后台改内容不用再找技术。', 'name' => '陈经理', 'company' => '某制造企业', 'avatar' => $img . 'avatar/tech.svg', 'rating' => '5'],
                    ['quote' => '从旧站迁移只用了三天，文案和图片全部保留。', 'name' => '赵总监', 'company' => '某咨询公司', 'avatar' => $img . 'avatar/dark.svg', 'rating' => '5'],
                    ['quote' => '主题一换整个站的气质就变了，比改版便宜太多。', 'name' => '刘总', 'company' => '某贸易公司', 'avatar' => $img . 'avatar/enterprise.svg', 'rating' => '4'],
                ],
            ],

            'counter' => [
                'eyebrow'  => '交付数据',
                'title'    => '数字滚动',
                'subtitle' => '进入视口时从 0 滚到目标值；无 JS 时直接显示终值。',
                'columns'  => '3',
                'items'    => [
                    ['value' => '120', 'label' => '服务客户', 'prefix' => '', 'suffix' => '+'],
                    ['value' => '98.5', 'label' => '按期交付率', 'prefix' => '', 'suffix' => '%'],
                    ['value' => '8', 'label' => '行业经验', 'prefix' => '', 'suffix' => ' 年'],
                ],
            ],

            'before-after' => [
                'eyebrow'      => '效果对比',
                'title'        => '前后对比',
                'subtitle'     => '拖动中间滑块看改造前后；两侧图片按同一比例裁切。',
                'before_image' => $img . 'case/tech-1.svg',
                'after_image'  => $img . 'case/tech-2.svg',
                'before_label' => '改造前',
                'after_label'  => '改造后',
                'ratio'        => 'wide',
            ],

            'toc' => [
                'title'    => '本页目录',
                'sticky'   => '1',
                'position' => 'inline',
            ],

            'search' => [
                'title'       => '先搜一下',
                'subtitle'    => '把搜索框做成可放置区块：任意页面、任意区域都能放，提交到 /search。',
                'placeholder' => '输入关键词，搜索站内内容…',
                'button_text' => '搜索',
            ],

            // 逃生舱示例：整屏视觉稿 / 绝对定位装饰用它 1:1 复刻，样式走「页面编排 → CSS 管理」
            'raw-html' => [
                'css_class' => 'demo-raw-html',
                'html'      => '<div style="padding:28px;border-radius:12px;background:linear-gradient(135deg,#eef2ff,#f8fafc);">'
                    . '<h3 style="margin:0 0 8px;">自定义 HTML 区块</h3>'
                    . '<p style="margin:0;color:#475569;">原样输出 HTML，可含 div、图片与内联样式 —— 用于语义区块表达不了的整屏视觉稿。</p></div>',
            ],
        ];
    }

    /**
     * 自动示例：未手工覆盖的区块按契约字段类型生成占位值
     *
     * 目的不是"好看"，而是**保证新增区块类型在这里先能渲染出来**——
     * 否则新增类型只能靠人记得来本文件补一条，迟早漏。
     *
     * @param array $def 单个区块的契约定义
     * @return array
     */
    protected function autoProps(array $def): array
    {
        $props = [];
        foreach ((array) ($def['fields'] ?? []) as $field) {
            $props[(string) $field['key']] = $this->fieldValue($field, 0, false);
        }

        if (!empty($def['items']['fields'])) {
            $key = (string) ($def['items_key'] ?? 'items');
            $props[$key] = [];
            for ($i = 0; $i < 3; $i++) {
                $row = [];
                foreach ($def['items']['fields'] as $field) {
                    $row[(string) $field['key']] = $this->fieldValue($field, $i, true);
                }
                $props[$key][] = $row;
            }
        }

        return $props;
    }

    /**
     * 单字段占位值（按控件类型 + 键名给语义化示例）
     *
     * @param array $field   字段声明
     * @param int   $index   条目下标（标量字段恒 0）
     * @param bool  $inItems 是否在条目列表里（决定标题是否带序号）
     * @return mixed
     */
    protected function fieldValue(array $field, int $index, bool $inItems)
    {
        $key  = (string) ($field['key'] ?? '');
        $type = (string) ($field['type'] ?? 'text');

        // 显式默认值优先（如 columns=3、limit=6）
        if (array_key_exists('default', $field)) {
            return $field['default'];
        }

        switch ($type) {
            case 'image':
                return self::DEMO_IMG . 'scene/tech.svg';

            case 'url':
                return '/p/contact';

            case 'select':
                $options = array_keys((array) ($field['options'] ?? []));
                return (string) ($options[0] ?? '');

            case 'number':
                return 6;

            case 'button':
                return ['text' => '立即咨询', 'url' => '/p/contact', 'style' => 'primary'];

            case 'textarea':
                return '示例内容（第 ' . ($index + 1) . ' 条）：说明这里的取值规则。';

            default:
                return $this->textValue($key, $index, $inItems);
        }
    }

    /**
     * 文本类占位值：按常见键名给"像那么回事"的取值
     *
     * @param string $key     字段键
     * @param int    $index   条目下标
     * @param bool   $inItems 是否在条目里
     * @return string
     */
    protected function textValue(string $key, int $index, bool $inItems): string
    {
        $seq = (string) ($index + 1);

        $map = [
            'title'   => $inItems ? '示例标题 ' . $seq : '示例标题',
            'eyebrow' => '眉标',
            'subtitle' => '一句话副标题，说明这一屏解决什么问题。',
            'desc'    => '示例说明文字。',
            'html'    => '<p>示例正文段落。</p>',
            'name'    => '示例名称 ' . $seq,
            'value'   => ['120+', '40%', '99%'][$index % 3],
            'label'   => '说明 ' . $seq,
            'icon'    => ['◎', '◈', '▲'][$index % 3],
            'q'       => '示例问题 ' . $seq,
            'a'       => '示例回答。',
            'text'    => '示例文字 ' . $seq,
            'date'    => '202' . (6 + $index % 2),
            'step'    => '0' . $seq,
            'role'    => '职位',
            'company' => '示例公司',
            'rating'  => '5',
            'size'    => '',
            'tone'    => '',
        ];

        return $map[$key] ?? ('示例' . $key);
    }

    /**
     * 契约声明的顶层键（字段键 + 条目集合键）
     *
     * @param array $def
     * @return string[]
     */
    protected function declaredKeys(array $def): array
    {
        $keys = [];
        foreach ((array) ($def['fields'] ?? []) as $field) {
            if (!empty($field['key'])) {
                $keys[] = (string) $field['key'];
            }
        }
        if (!empty($def['items']['fields'])) {
            $keys[] = (string) ($def['items_key'] ?? 'items');
        }

        return array_values(array_unique($keys));
    }

    /**
     * 模板实际读取的 props 键（扫 `view/block/{type}.html`）
     *
     * 两种写法都要认：`$props['key']` 与 `$props.key`；`volist name="props.items"` 走第二种。
     *
     * @param string $type block_type
     * @return string[]
     */
    protected function templateKeys(string $type): array
    {
        if (!preg_match('/^[a-z0-9][a-z0-9-]*$/', $type)) {
            return [];
        }

        $file = $this->viewBasePath() . 'block' . DIRECTORY_SEPARATOR . $type . '.html';
        if (!is_file($file)) {
            return [];
        }

        $src = (string) file_get_contents($file);
        // 先剥掉模板注释：注释里提到键名（如"类型由 props.type 决定"）不应算作"模板读取"
        $src = (string) preg_replace('/\{\/\*.*?\*\/\}/s', '', $src);
        preg_match_all('/props(?:\s*\[\s*[\'"]([a-z0-9_]+)[\'"]\s*\]|\.([a-z0-9_]+))/i', $src, $m);

        $keys = array_merge($m[1] ?? [], $m[2] ?? []);

        return array_values(array_unique(array_filter($keys)));
    }

    /**
     * 参数表行（标量字段 + 条目字段，标 scope 便于区分）
     *
     * @param array $def
     * @return array<int,array{key:string,label:string,type:string,required:bool,note:string,scope:string}>
     */
    protected function fieldRows(array $def): array
    {
        $rows = [];
        foreach ((array) ($def['fields'] ?? []) as $field) {
            $rows[] = $this->fieldRow($field, '字段');
        }
        foreach ((array) ($def['items']['fields'] ?? []) as $field) {
            $rows[] = $this->fieldRow($field, (string) ($def['items']['label'] ?? '条目'));
        }

        return $rows;
    }

    /**
     * 单行参数说明
     *
     * @param array  $field
     * @param string $scope
     * @return array
     */
    protected function fieldRow(array $field, string $scope): array
    {
        // 条目标签可能带括号说明（如「方案（注意：模板读 plans，见下）」）：
        // 徽标只取主名，否则在键旁边挤成一团
        $short = trim((string) preg_split('/[（(]/u', $scope)[0]);

        return [
            'key'      => (string) ($field['key'] ?? ''),
            'label'    => (string) ($field['label'] ?? ''),
            'type'     => (string) ($field['type'] ?? ''),
            'required' => !empty($field['required']),
            'note'     => (string) ($field['note'] ?? ''),
            'scope'    => $short !== '' ? $short : '条目',
        ];
    }

    /**
     * 列表类区块"当前站点没有内容"时的提示
     *
     * 空列表本身是正确行为（真实站点没内容也这样），但在总览页看起来像渲染坏了，
     * 故明确告诉看的人"是没数据，不是没渲染"。
     *
     * @param string $type
     * @param bool   $hasCase 本站是否有案例内容
     * @param bool   $hasNews 本站是否有新闻内容
     * @return string
     */
    protected function emptyHint(string $type, bool $hasCase, bool $hasNews): string
    {
        // 预览框是 overflow:hidden 容器，依赖视口定位的效果在框内必然失真——先说明，别当成 bug
        if (isset(self::PREVIEW_NOTES[$type])) {
            return self::PREVIEW_NOTES[$type];
        }
        if ($type === 'case-list' && !$hasCase) {
            return '当前站点没有案例内容（site_content type=1），列表为空——是没数据，不是没渲染。';
        }
        if ($type === 'news-list' && !$hasNews) {
            return '当前站点没有新闻内容（site_content type=2），列表为空——是没数据，不是没渲染。';
        }

        return '';
    }

    /**
     * 用真实区块模板渲染一份示例
     *
     * 数据装配与 `Base::renderNodes()` 保持同源（site / page / block / props / base / site_query，
     * 列表类补 items、导航补 menus/pages、页脚补 footerMenus）——否则出现"总览页能显示、
     * 真实页面不显示"的假象。
     *
     * @param string $type
     * @param array  $props
     * @return string
     */
    protected function renderBlock(string $type, array $props): string
    {
        $node = [
            'id'         => 0,
            'block_type' => $type,
            'block_key'  => 'demo-' . $type,
            'config'     => json_encode($props, JSON_UNESCAPED_UNICODE),
        ];

        // 站内绝对路径补应用前缀与调试参数（与真实渲染一致）
        $props = $this->prefixPropsUrls($props);
        // 与前台渲染同源：契约的一层字段 → 模板读的嵌套结构（2026-12-01）
        $props = $this->normalizeBlockProps($type, $props);

        if ($type === 'video') {
            $props = $this->sanitizeVideoProps($props);
        }

        $data = [
            'site'       => $this->site,
            'page'       => null,
            'block'      => $node,
            'props'      => $props,
            'base'       => $this->siteBase(),
            'site_query' => $this->debugQuery(),
        ];

        // 列表类：取本站真实内容，否则演示页是空列表，看不出效果
        if ($type === 'case-list' || $type === 'news-list') {
            $data['items'] = $this->contents(
                $type === 'case-list' ? 1 : 2,
                (int) ($props['limit'] ?? 3),
                (string) ($props['category'] ?? '')
            );
        }

        // 导航：优先真实站点菜单（与真实页面同源）
        if ($type === 'nav') {
            $data['menus'] = $this->navigation('header');
            $data['pages'] = SitePage::where('site_id', $this->site->id)
                ->where('status', 1)
                ->whereNull('delete_time')
                ->order('sortid asc, id asc')
                ->select()
                ->toArray();
        }

        // 页脚：显式传空，让 props.columns 的兜底结构可见（真实站点有菜单时优先菜单）
        if ($type === 'footer-links') {
            $data['footerMenus'] = [];
        }

        $html = View::fetch('block/' . $type, $data);

        // nav 与页脚类区块的**背景**来自骨架的 header/footer 容器：
        // 单独渲染时不补外层，`.site-footer__brand` 的白字会落在浅底上（看不见）。
        $wrappers = [
            'nav'          => ['header', 'site-header'],
            'footer-links' => ['footer', 'site-footer'],
            'copyright'    => ['footer', 'site-footer'],
        ];
        if (isset($wrappers[$type])) {
            [$tag, $class] = $wrappers[$type];
            $html = '<' . $tag . ' class="' . $class . '">' . $html . '</' . $tag . '>';
        }

        return $html;
    }

    /**
     * 调试用的 `?site=code` 后缀（生产为空串）
     *
     * @return string
     */
    protected function debugQuery(): string
    {
        return app()->isDebug() && input('get.site')
            ? '?site=' . urlencode((string) input('get.site'))
            : '';
    }

    /**
     * 格式化 JSON（中文与斜杠不转义，便于直接复制到后台）
     *
     * @param array $data
     * @return string
     */
    protected function prettyJson(array $data): string
    {
        return (string) json_encode(
            $data,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
        );
    }
}
