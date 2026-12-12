<?php
/**
 * 主题预览墙（2026-12-01 新增）
 * ============================================================================
 * 用途：一页看全部主题包的**真实渲染效果**，供运营/客户挑主题。
 *
 * 为什么用 iframe 而不是"一张大页面里塞 32 份主题 CSS"：
 *   主题包不只是覆盖 `:root` 变量，还含组件级规则（如深色主题覆盖 `.site-card` 底色）。
 *   32 份 CSS 同页加载会互相覆盖，看到的既不是 A 也不是 B。iframe 提供独立文档，
 *   每格看到的才是该主题的**真实效果**。
 *
 * 性能：缩略图为 `loading="lazy"`，只在滚动到视口时加载。
 *
 * 安全：`preview()` 只接受**磁盘上真实存在**的主题键（`^[a-z0-9][a-z0-9_-]*$`），
 *       不做路径拼接以外的任何解释，防止 `../` 之类的值穿出 theme 目录。
 *
 * @author guangtui
 */

namespace app\siteweb\controller;

use think\facade\View;

class ThemePreview extends Base
{
    /**
     * 主题包目录（相对 public）
     */
    private const THEME_REL_DIR = 'static/site/theme';

    /**
     * 预览墙：列出全部主题，每格一个懒加载 iframe
     *
     * @return string
     */
    public function index()
    {
        $this->guard();

        return View::fetch('page/theme-gallery', [
            'themes'     => $this->themeList(),
            'base'       => $this->siteBase(),
            'siteName'   => (string) ($this->site->name ?? '示例站点'),
            // 与区块总览互链用（2026-12-01）：本地调试时要把 ?site= 带过去，否则会跳回默认站
            'site_query' => app()->isDebug() && input('get.site')
                ? '?site=' . urlencode((string) input('get.site'))
                : '',
        ]);
    }

    /**
     * 访问闸门（2026-12-01）
     *
     * 预览墙会把**整站版式与全部主题**列出来，属于运维/售前页面，不该在公开站点上裸奔。
     * 放行条件（任一）：
     *   ① `APP_DEBUG=true`（本地/测试环境）；
     *   ② 环境变量 `SITE_THEME_PREVIEW=1`（生产临时开启给客户看）。
     * 其余一律 404 —— 用 404 而不是 403：不暴露"这里有个受保护页面"。
     *
     * 生产更稳妥的做法是在 nginx 层按来源 IP 限流/限源，本闸门是应用层兜底。
     */
    protected function guard(): void
    {
        if (app()->isDebug()) {
            return;
        }
        if ((string) env('SITE_THEME_PREVIEW', '') === '1') {
            return;
        }

        abort(404, '页面不存在');
    }

    /**
     * 单个主题的迷你样例页（被预览墙的 iframe 引用）
     *
     * @param string $code 主题键（default = 不加载主题文件）
     * @return string
     */
    public function preview(string $code = 'default')
    {
        $this->guard();

        $code = strtolower(trim($code));
        if ($code !== 'default' && !in_array($code, $this->themeKeys(), true)) {
            abort(404, '主题不存在：' . $code);
        }

        $layout = $this->themeLayoutOf($code);

        return View::fetch('page/theme-preview', [
            'theme_code'    => $code,
            'base'          => $this->siteBase(),
            'siteName'      => (string) ($this->site->name ?? '示例站点'),
            // 版式变体：让预览墙也体现「不同主题不同布局」，而不只是配色
            'theme_classes' => $this->variantClasses($layout['variants']),
            'theme_layout'  => $layout,
            // 演示图：按主题家族取对应配色的一整套（见 tools/gen-site-images.js）
            'demo'          => $this->demoImages($code),
        ]);
    }

    /**
     * 版式标签（供预览墙卡片显示，如「左侧栏 · 极简 hero · 紧凑」）
     *
     * 摘要三件最影响观感的：骨架 / hero 排布 / 区块节奏。栏宽只在非 normal 时才显示，
     * 避免标签过长。
     *
     * @param string $code 主题键
     * @return string
     */
    protected function layoutLabel(string $code): string
    {
        $layout = $this->themeLayoutOf($code);
        $skeletonText = [
            'default'    => '常规',
            'showcase'   => '全出血',
            'magazine'   => '编辑窄栏',
            'split'      => '左侧栏',
            'full-width' => '通栏',
            'landing'    => '落地页',
        ];
        $heroText = [
            'center'  => '居中 hero',
            'split'   => '左右图文',
            'overlay' => '全屏蒙层',
            'minimal' => '极简 hero',
            'banner'  => '横条 hero',
        ];
        $sectionsText = ['normal' => '常规节奏', 'tight' => '紧凑', 'airy' => '舒展'];
        $widthText = ['narrow' => '窄栏', 'wide' => '宽栏'];

        $v = $layout['variants'];
        $parts = [
            $skeletonText[$layout['skeleton']] ?? $layout['skeleton'],
            $heroText[(string) ($v['hero'] ?? '')] ?? '',
            $sectionsText[(string) ($v['sections'] ?? '')] ?? '',
        ];
        if (isset($widthText[(string) ($v['width'] ?? '')])) {
            $parts[] = $widthText[(string) $v['width']];
        }

        return implode(' · ', array_values(array_filter($parts)));
    }

    /**
     * 排列标签（如「产品叙事」，对应 `order_presets` 的键）
     *
     * @param string $code 主题键
     * @return string
     */
    protected function orderLabel(string $code): string
    {
        $all = \base\PlatformConfig::get('systhemelayout');
        $order = $all[$code]['order'] ?? null;

        if (!is_string($order) || $order === '') {
            return '按后台排序';
        }

        $text = [
            'product'    => '产品叙事',
            'marketing'  => '营销转化',
            'editorial'  => '内容叙事',
            'enterprise' => '企业可信',
            'showcase'   => '视觉冲击',
            'compact'    => '信息密度',
        ];

        return $text[$order] ?? $order;
    }

    /**
     * 该主题对应的演示图集合（`/static/site/img/demo/**`）
     *
     * 配色家族由主题的**排列预设**推出（product→tech / showcase→dark / …），
     * 这样新增主题时只要挂了 order 就有配套演示图，不需要再维护一张映射表。
     * 兜底：tech（默认家族）。
     *
     * @param string $code 主题键
     * @return array<string,string> 形如 ['hero'=>url, 'case1'=>url, …]
     */
    protected function demoImages(string $code): array
    {
        $presetToFamily = [
            'product'    => 'tech',
            'showcase'   => 'dark',
            'enterprise' => 'enterprise',
            'editorial'  => 'editorial',
            'marketing'  => 'marketing',
            'compact'    => 'nature',
        ];

        $all = \base\PlatformConfig::get('systhemelayout');
        $order = $all[$code]['order'] ?? null;
        // 主题可显式指定 `demo`（配色家族），优先级高于按排列预设推导
        $explicit = $all[$code]['demo'] ?? null;
        $family = is_string($explicit) && $explicit !== ''
            ? $explicit
            : (is_string($order) && isset($presetToFamily[$order]) ? $presetToFamily[$order] : 'tech');

        // 家族名必须落在真实存在的文件上，否则回落 tech（防配置漂移成 404）
        $dir = rtrim(str_replace('\\', '/', public_path()), '/') . '/static/site/img/demo/';
        if (!is_file($dir . 'hero/' . $family . '.svg')) {
            $family = 'tech';
        }

        $u = '/static/site/img/demo/';
        return [
            'family'   => $family,
            'hero'     => $u . 'hero/' . $family . '.svg',
            'case1'    => $u . 'case/' . $family . '-1.svg',
            'case2'    => $u . 'case/' . $family . '-2.svg',
            'product'  => $u . 'product/' . $family . '.svg',
            'scene'    => $u . 'scene/' . $family . '.svg',
            'avatar'   => $u . 'avatar/' . $family . '.svg',
            'logo'     => $u . 'logo/' . $family . '.svg',
        ];
    }

    /**
     * 读取主题的版式预设（`app/sys/config/systhemelayout.php`）
     *
     * @param string $code 主题键
     * @return array{skeleton:string,variants:array<string,string>}
     */
    protected function themeLayoutOf(string $code): array
    {
        $all = \base\PlatformConfig::get('systhemelayout');
        $def = $all[$code] ?? $all['__default'] ?? [];

        return [
            'skeleton' => (string) ($def['skeleton'] ?? 'default'),
            'variants' => array_merge(
                ['hero' => 'center', 'nav' => 'sticky', 'sections' => 'normal', 'width' => 'normal'],
                (array) ($def['variants'] ?? [])
            ),
        ];
    }

    /**
     * 版式变体 → body class（白名单过滤，防脏配置拼出任意 class）
     *
     * @param array<string,string> $variants
     * @return string
     */
    protected function variantClasses(array $variants): string
    {
        $allowed = [
            'hero'     => ['center', 'split', 'overlay', 'minimal', 'banner'],
            'nav'      => ['sticky', 'static', 'transparent'],
            'sections' => ['normal', 'tight', 'airy'],
            'width'    => ['normal', 'narrow', 'wide'],
        ];
        $out = [];
        foreach ($allowed as $dim => $vals) {
            $v = (string) ($variants[$dim] ?? '');
            if (in_array($v, $vals, true)) {
                $out[] = 'site-' . $dim . '-' . $v;
            }
        }
        return implode(' ', $out);
    }

    /**
     * 主题清单（键 = 文件名，名称 = 从 CSS 头注释里解析）
     *
     * @return array<int,array{key:string,name:string,note:string,bytes:int,legacy:bool}>
     */
    protected function themeList(): array
    {
        $dir = $this->themeDir();
        $files = glob($dir . DIRECTORY_SEPARATOR . '*.css') ?: [];
        sort($files);

        $out = [];
        foreach ($files as $file) {
            $key = basename($file, '.css');
            if (!preg_match('/^[a-z0-9][a-z0-9_-]*$/', $key)) {
                continue;
            }
            $head = (string) file_get_contents($file, false, null, 0, 900);

            // 头注释约定：`主题包：{中文名}（{key}）` / `设计参考：{说明}`
            $name = preg_match('/主题包：(.+?)（/u', $head, $m) ? trim($m[1]) : $key;
            $note = preg_match('/设计参考：(.+)/u', $head, $m) ? trim($m[1]) : '';

            $out[] = [
                'key'    => $key,
                'name'   => $name,
                'note'   => $note,
                // 历史主题（expo/erporder）标注一下，方便区分"老站点在用的"与"新画廊"
                'legacy' => in_array($key, ['expo', 'erporder'], true),
                'bytes'  => (int) filesize($file),
                // 版式与排列（2026-12-01）：让运营挑主题时能同时看到"结构差异"，不必逐个点开
                'layout' => $this->layoutLabel($key),
                'order'  => $this->orderLabel($key),
            ];
        }

        // default 排首位（不加载任何主题文件，作为基线对照）
        array_unshift($out, [
            'key'    => 'default',
            'name'   => '默认（不加载主题）',
            'note'   => '仅 tokens.css 基线值',
            'legacy' => false,
            'bytes'  => 0,
            // 基线也要有标签，否则卡片上那两项是空的（看起来像渲染缺件）
            'layout' => $this->layoutLabel('default'),
            'order'  => $this->orderLabel('default'),
        ]);

        return $out;
    }

    /**
     * 可用主题键清单（预览页的白名单）
     *
     * @return string[]
     */
    protected function themeKeys(): array
    {
        $keys = [];
        foreach (glob($this->themeDir() . DIRECTORY_SEPARATOR . '*.css') ?: [] as $file) {
            $key = basename($file, '.css');
            if (preg_match('/^[a-z0-9][a-z0-9_-]*$/', $key)) {
                $keys[] = $key;
            }
        }
        return $keys;
    }

    /**
     * 主题目录绝对路径（`public/static/site/theme`）
     */
    protected function themeDir(): string
    {
        return rtrim(str_replace('\\', '/', public_path()), '/') . '/' . self::THEME_REL_DIR;
    }
}
