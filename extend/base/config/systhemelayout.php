<?php
/**
 * 站群主题 · 版式预设（单一事实源，2026-12-01）
 * ============================================================================
 * 背景：此前「主题包」只覆盖 CSS 变量 —— 30 套主题**长得一样、只是配色不同**。
 * 本文件让主题同时决定**结构**：用哪个骨架、hero 怎么排、导航怎么贴、区块节奏、
 * 栏宽，以及**主页区块的排列顺序**。
 *
 * ## 三层概念（勿混）
 *
 * | 层 | 载体 | 谁决定 |
 * |---|---|---|
 * | 骨架 | `view/layout/{key}.html` | 页面/站点 `layout_key`；为 `default` 时**跟随主题** |
 * | 区块编排 | `cd_site_block`（区域 + 顺序） | 运营在后台配（内容，不是主题） |
 * | 区块内部排布 + **排列顺序** | 本文件 | **主题** |
 *
 * ## 骨架解析优先级（`Base::resolveLayout()`）
 *
 *   ① 页面 `layout_key`（非 default）
 *   ② 站点 `layout_key`（非 default）
 *   ③ **主题的 `skeleton`**（本文件）
 *   ④ `default`
 *
 * 即 `layout_key = default` 的语义是「**跟随主题**」。存量页面全是 `default`，
 * 所以换主题即换版式，无需逐页改。
 *
 * ## variants 白名单（改这里要同步 tokens.css 的变体段）
 *
 *   hero     center | split | overlay | minimal | banner
 *   nav      sticky | static | transparent
 *   sections normal | tight | airy
 *   width    normal | narrow | wide
 *
 * 落到骨架的 body class：`site-hero-{hero}` / `site-nav-{nav}` / `site-sections-{sections}` / `site-width-{width}`。
 *
 * ## 区块排列（`order`，2026-12-01 追加）
 *
 * `order` 可写 ① 预设名（见下方 `order_presets`）② 内联数组。
 *
 * 生效条件：**仅当页面与站点都「跟随主题」**时套用；运营显式选了某个骨架
 * ⇒ 尊重运营自己的排序（`sortid`），主题不插手。
 *
 * 排序规则：按预设下标升序；**未列入预设的区块排最后**（彼此保持原有 sortid 顺序）。
 * 只作用于 `main` 区域（header/footer 的导航与页脚不进主题排序）。
 * **数据库不动** —— 换主题即换排列，换回来即恢复。
 *
 * ## 维护约定
 *
 *   新增主题：① 主题 CSS（tools/gen-site-themes.js）② **本文件加一条声明**
 *             ③ `tests/Unit/Builder/SiteThemeGalleryTest.php` 的 EXPECTED 名单
 *   守卫：`SiteThemeLayoutTest` 校验「主题文件集合 == 本文件键集合」，
 *         并校验 variants 取值、order 预设名、预设覆盖全部种子类型。
 *
 * ⚠ 本文件会被多次 `require`，**不要在这里定义全局常量**（同进程重复定义会抛错）。
 *
 * @author guangtui
 */

return [

    /**
     * 区块排列预设（每个预设都覆盖全部区块模板，避免"没列到的掉到最后"的意外）
     *
     * ⚠ 覆盖范围以 `app/sys/template/sites/view/block/*.html` 为准（守卫 `SiteThemeLayoutTest`
     * 逐模板比对）：新增区块类型必须**同时补进全部 6 个预设**，否则那条守卫会红。
     *
     * 命名按叙事意图，不按行业：product=产品导向 / marketing=营销导向 /
     * editorial=内容导向 / enterprise=企业可信 / showcase=视觉冲击 / compact=信息密度
     */
    'order_presets' => [

        // 产品导向：先讲价值，再讲证据，最后要动作
        'product' => [
            'hero', 'logo-wall', 'stats', 'counter', 'feature-grid', 'module-tabs', 'bento',
            'image-text', 'before-after', 'steps', 'sticky-story', 'case-list', 'testimonials', 'testimonial-slider',
            'comparison-table', 'spec-table', 'pricing', 'pricing-toggle', 'download', 'video', 'gallery', 'carousel',
            'team', 'timeline', 'news-list', 'content-list', 'search', 'raw-html', 'toc',
            'faq', 'accordion', 'rich-text', 'quick-links', 'marquee-text', 'banner-bar', 'countdown',
            'cta', 'contact-form', 'map', 'float-contact', 'nav', 'footer-links', 'copyright',
        ],

        // 营销导向：首屏冲击 → 数字 → 案例 → 转化，弱化长文
        'marketing' => [
            'hero', 'banner-bar', 'stats', 'counter', 'case-list', 'testimonials', 'testimonial-slider', 'feature-grid',
            'gallery', 'carousel', 'before-after', 'video', 'pricing', 'pricing-toggle', 'comparison-table', 'spec-table',
            'cta', 'countdown', 'contact-form', 'map',
            'logo-wall', 'steps', 'sticky-story', 'module-tabs', 'bento', 'marquee-text', 'quick-links',
            'image-text', 'team', 'timeline', 'news-list', 'content-list', 'search', 'raw-html', 'download', 'faq',
            'accordion', 'rich-text', 'toc', 'float-contact', 'nav', 'footer-links', 'copyright',
        ],

        // 内容导向：叙事优先，长文与图集居中
        'editorial' => [
            'hero', 'rich-text', 'toc', 'image-text', 'before-after', 'news-list', 'content-list', 'search', 'raw-html',
            'case-list', 'gallery', 'carousel',
            'timeline', 'team', 'testimonials', 'testimonial-slider', 'accordion', 'faq', 'stats', 'counter',
            'feature-grid', 'steps', 'sticky-story', 'module-tabs', 'bento', 'download', 'video',
            'pricing', 'pricing-toggle', 'comparison-table', 'spec-table', 'logo-wall', 'quick-links', 'marquee-text',
            'banner-bar', 'cta', 'countdown', 'contact-form', 'map', 'float-contact', 'nav', 'footer-links', 'copyright',
        ],

        // 企业可信：资质/团队/历程靠前，产品在中段
        'enterprise' => [
            'hero', 'quick-links', 'logo-wall', 'stats', 'counter', 'feature-grid', 'steps', 'sticky-story',
            'timeline', 'team', 'case-list', 'testimonials', 'testimonial-slider', 'module-tabs', 'image-text', 'before-after',
            'download', 'bento', 'pricing', 'pricing-toggle', 'comparison-table', 'spec-table', 'gallery', 'carousel', 'video',
            'news-list', 'content-list', 'search', 'raw-html', 'faq', 'accordion', 'rich-text', 'toc', 'marquee-text', 'banner-bar',
            'cta', 'countdown', 'contact-form', 'map', 'float-contact', 'nav', 'footer-links', 'copyright',
        ],

        // 视觉冲击：大图与混排优先
        'showcase' => [
            'hero', 'gallery', 'carousel', 'before-after', 'bento', 'video', 'case-list', 'stats', 'counter', 'feature-grid',
            'testimonials', 'testimonial-slider', 'marquee-text', 'image-text', 'logo-wall', 'steps', 'sticky-story',
            'module-tabs', 'pricing', 'pricing-toggle', 'comparison-table', 'spec-table', 'team', 'timeline', 'download',
            'news-list', 'content-list', 'search', 'raw-html', 'faq', 'accordion', 'rich-text', 'toc', 'quick-links', 'banner-bar',
            'cta', 'countdown', 'contact-form', 'map', 'float-contact', 'nav', 'footer-links', 'copyright',
        ],

        // 信息密度：先把"是什么/多少钱/怎么联系"讲完
        'compact' => [
            'hero', 'stats', 'counter', 'pricing', 'pricing-toggle', 'feature-grid', 'comparison-table', 'before-after',
            'spec-table', 'steps', 'sticky-story',
            'case-list', 'faq', 'accordion', 'contact-form', 'map', 'cta', 'countdown', 'download',
            'logo-wall', 'testimonials', 'testimonial-slider', 'module-tabs', 'bento', 'image-text', 'gallery', 'carousel',
            'video', 'team', 'timeline', 'news-list', 'content-list', 'search', 'raw-html', 'rich-text', 'toc', 'quick-links',
            'marquee-text', 'banner-bar', 'float-contact', 'nav', 'footer-links', 'copyright',
        ],
    ],

    // 兜底：未登记的主题按此渲染（与改造前行为一致，零风险）
    '__default' => [
        'skeleton' => 'default',
        'variants' => ['hero' => 'center', 'nav' => 'sticky', 'sections' => 'normal', 'width' => 'normal'],
        // 不声明 order ⇒ 完全按运营配置的 sortid
        'order'    => null,
    ],

    // ── 历史主题（存量站点在用，版式与排列均保持原样）──────────────
    'expo' => [
        'skeleton' => 'default',
        'variants' => ['hero' => 'center', 'nav' => 'sticky', 'sections' => 'normal', 'width' => 'normal'],
        'order'    => null,
    ],
    'erporder' => [
        'skeleton' => 'default',
        'variants' => ['hero' => 'center', 'nav' => 'sticky', 'sections' => 'normal', 'width' => 'normal'],
        'order'    => null,
    ],

    // ══════════════════════════════════════════════════════════════════
    // 30 套展示主题：按行业语汇分配骨架 + 变体 + 排列预设
    // ══════════════════════════════════════════════════════════════════

    // ── SaaS / 现代产品：居中 hero + 粘性导航 + 产品叙事 ──
    'nova' => [
        'skeleton' => 'default',
        'variants' => ['hero' => 'center', 'nav' => 'sticky', 'sections' => 'airy', 'width' => 'normal'],
        'order'    => 'product',
        'demo'     => 'tech',
    ],
    'aurora' => [
        'skeleton' => 'default',
        'variants' => ['hero' => 'center', 'nav' => 'sticky', 'sections' => 'airy', 'width' => 'normal'],
        'order'    => 'product',
        'demo'     => 'tech',
    ],
    'azure' => [
        'skeleton' => 'default',
        'variants' => ['hero' => 'center', 'nav' => 'sticky', 'sections' => 'normal', 'width' => 'normal'],
        'order'    => 'product',
        'demo'     => 'tech',
    ],
    'violet' => [
        'skeleton' => 'default',
        'variants' => ['hero' => 'center', 'nav' => 'sticky', 'sections' => 'airy', 'width' => 'normal'],
        'order'    => 'product',
        'demo'     => 'tech',
    ],
    'glacier' => [
        'skeleton' => 'default',
        'variants' => ['hero' => 'split', 'nav' => 'sticky', 'sections' => 'normal', 'width' => 'normal'],
        'order'    => 'compact',
        'demo'     => 'enterprise',
    ],
    'lavender' => [
        'skeleton' => 'default',
        'variants' => ['hero' => 'center', 'nav' => 'sticky', 'sections' => 'normal', 'width' => 'normal'],
        'order'    => 'compact',
        'demo'     => 'tech',
    ],

    // ── 企业 / 权威：左栏固定 + 可信度叙事 ──
    'atlas' => [
        'skeleton' => 'split',
        'variants' => ['hero' => 'minimal', 'nav' => 'static', 'sections' => 'tight', 'width' => 'normal'],
        'order'    => 'enterprise',
        'demo'     => 'enterprise',
    ],
    'royal' => [
        'skeleton' => 'split',
        'variants' => ['hero' => 'minimal', 'nav' => 'static', 'sections' => 'tight', 'width' => 'normal'],
        'order'    => 'enterprise',
        'demo'     => 'enterprise',
    ],
    'slate' => [
        'skeleton' => 'split',
        'variants' => ['hero' => 'minimal', 'nav' => 'static', 'sections' => 'tight', 'width' => 'normal'],
        'order'    => 'enterprise',
        'demo'     => 'enterprise',
    ],
    'crimson' => [
        'skeleton' => 'split',
        'variants' => ['hero' => 'minimal', 'nav' => 'static', 'sections' => 'tight', 'width' => 'normal'],
        'order'    => 'enterprise',
        'demo'     => 'editorial',
    ],
    'graphite' => [
        'skeleton' => 'split',
        'variants' => ['hero' => 'minimal', 'nav' => 'static', 'sections' => 'tight', 'width' => 'normal'],
        'order'    => 'enterprise',
        'demo'     => 'mono',
    ],

    // ── 编辑 / 文化：居中窄栏 + 内容叙事 ──
    'paper' => [
        'skeleton' => 'magazine',
        'variants' => ['hero' => 'minimal', 'nav' => 'static', 'sections' => 'airy', 'width' => 'narrow'],
        'order'    => 'editorial',
        'demo'     => 'editorial',
    ],
    'copper' => [
        'skeleton' => 'magazine',
        'variants' => ['hero' => 'minimal', 'nav' => 'static', 'sections' => 'airy', 'width' => 'narrow'],
        'order'    => 'editorial',
        // 铜质主题配铜金调演示图
        'demo'     => 'luxury',
    ],
    'jade' => [
        'skeleton' => 'magazine',
        'variants' => ['hero' => 'minimal', 'nav' => 'static', 'sections' => 'airy', 'width' => 'narrow'],
        'order'    => 'editorial',
        'demo'     => 'nature',
    ],
    'rose' => [
        'skeleton' => 'magazine',
        'variants' => ['hero' => 'minimal', 'nav' => 'static', 'sections' => 'airy', 'width' => 'narrow'],
        'order'    => 'editorial',
        // 玫瑰金主题配铜金调演示图
        'demo'     => 'luxury',
    ],
    'studio' => [
        'skeleton' => 'magazine',
        'variants' => ['hero' => 'banner', 'nav' => 'static', 'sections' => 'airy', 'width' => 'narrow'],
        'order'    => 'editorial',
        'demo'     => 'mono',
    ],
    'mono' => [
        'skeleton' => 'magazine',
        'variants' => ['hero' => 'banner', 'nav' => 'static', 'sections' => 'tight', 'width' => 'narrow'],
        'order'    => 'editorial',
        // 黑白主题配灰阶演示图（否则预览里会出现彩色图，与主题调性冲突）
        'demo'     => 'mono',
    ],

    // ── 营销 / 活动：全出血首屏 + 转化叙事 ──
    'coral' => [
        'skeleton' => 'showcase',
        'variants' => ['hero' => 'overlay', 'nav' => 'transparent', 'sections' => 'normal', 'width' => 'wide'],
        'order'    => 'showcase',
        'demo'     => 'marketing',
    ],
    'sunset' => [
        'skeleton' => 'showcase',
        'variants' => ['hero' => 'overlay', 'nav' => 'transparent', 'sections' => 'normal', 'width' => 'wide'],
        'order'    => 'marketing',
        'demo'     => 'marketing',
    ],
    'forest' => [
        'skeleton' => 'showcase',
        'variants' => ['hero' => 'overlay', 'nav' => 'transparent', 'sections' => 'normal', 'width' => 'wide'],
        'order'    => 'marketing',
        'demo'     => 'nature',
    ],
    'ocean' => [
        'skeleton' => 'showcase',
        'variants' => ['hero' => 'split', 'nav' => 'sticky', 'sections' => 'normal', 'width' => 'normal'],
        'order'    => 'marketing',
        'demo'     => 'enterprise',
    ],
    'mint' => [
        'skeleton' => 'showcase',
        'variants' => ['hero' => 'split', 'nav' => 'sticky', 'sections' => 'normal', 'width' => 'normal'],
        'order'    => 'marketing',
        'demo'     => 'nature',
    ],
    'sand' => [
        'skeleton' => 'default',
        'variants' => ['hero' => 'banner', 'nav' => 'sticky', 'sections' => 'airy', 'width' => 'normal'],
        'order'    => 'marketing',
        'demo'     => 'luxury',
    ],
    'amber' => [
        'skeleton' => 'default',
        'variants' => ['hero' => 'banner', 'nav' => 'sticky', 'sections' => 'normal', 'width' => 'normal'],
        'order'    => 'marketing',
        'demo'     => 'luxury',
    ],

    // ── 暗色科技 / 潮流：全出血 + 视觉冲击叙事 ──
    'midnight' => [
        'skeleton' => 'showcase',
        'variants' => ['hero' => 'overlay', 'nav' => 'transparent', 'sections' => 'normal', 'width' => 'wide'],
        'order'    => 'showcase',
        'demo'     => 'dark',
    ],
    'carbon' => [
        'skeleton' => 'showcase',
        'variants' => ['hero' => 'overlay', 'nav' => 'transparent', 'sections' => 'tight', 'width' => 'wide'],
        'order'    => 'showcase',
        'demo'     => 'dark',
    ],
    'neon' => [
        'skeleton' => 'showcase',
        'variants' => ['hero' => 'overlay', 'nav' => 'transparent', 'sections' => 'tight', 'width' => 'wide'],
        'order'    => 'showcase',
        'demo'     => 'dark',
    ],
    'ember' => [
        'skeleton' => 'showcase',
        'variants' => ['hero' => 'overlay', 'nav' => 'transparent', 'sections' => 'tight', 'width' => 'wide'],
        'order'    => 'showcase',
        'demo'     => 'marketing',
    ],

    // ── 生活 / 消费：左右图文或横条首屏 + 产品叙事 ──
    'terracotta' => [
        'skeleton' => 'default',
        'variants' => ['hero' => 'split', 'nav' => 'sticky', 'sections' => 'airy', 'width' => 'normal'],
        'order'    => 'product',
        'demo'     => 'luxury',
    ],
    'blossom' => [
        'skeleton' => 'default',
        'variants' => ['hero' => 'split', 'nav' => 'sticky', 'sections' => 'airy', 'width' => 'normal'],
        'order'    => 'product',
        'demo'     => 'luxury',
    ],
];
