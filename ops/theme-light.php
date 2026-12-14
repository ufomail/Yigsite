<?php
/**
 * 整站改浅色方案
 *
 * 做法：
 *   ① 把 site.css 里「暗色科技风」那一整块（文件尾部）换成浅色块；
 *      —— 原来的 prefers-color-scheme 深色块也一并作废（新块在最后，同特异性下胜出），
 *         即：无论系统深浅，主站都是浅色。
 *   ② 替换蓝图里 raw-html 组件的硬编码暗色。
 *
 * 保留不动的：
 *   · 代码块（#12141a / #0a101b 深底 + 浅字）—— 浅色页面上深色代码块对比更好，也是常见做法
 *   · 墨色 #15171c（CTA 实底、表头）—— 这是原浅色方案就有的编辑式对比，不是暗色残留
 *   · #4c8dff / #38bdf8 主色与强调色
 */
declare(strict_types=1);

$cssFile = 'D:/www/yigsite/ops/site.css';
$css = (string) file_get_contents($cssFile);
$marker = '/* ==========================================================================
   主站视觉改造：暗色科技风';
$pos = strpos($css, $marker);
if ($pos === false) {
    // 兼容无注释头的旧版本：按「暗色科技风」关键词截断
    $pos = strpos($css, '暗色科技风');
    if ($pos === false) {
        exit("找不到暗色块起点\n");
    }
    $pos = max(0, (int) strrpos(substr($css, 0, $pos), '/*'));
}
$head = rtrim(substr($css, 0, $pos));

$light = <<<'CSS'

/* ==========================================================================
   主站视觉方案：浅色（2026-12-14 第二轮改色）
   结构沿用参考站的「pill 按钮 / 16px 大圆角 / 1px 分区线 / 左右分栏」，
   只把配色从暗色换成浅色。本块位于文件末尾，覆盖上面的基础规则与深色媒体查询：
   即无论系统深浅，主站呈现浅色。
   ========================================================================== */

:root{
  --paper:#f7f8fb;
  --surface:#ffffff;
  --ink:#0f1218;
  --muted:#5b6170;
  --line:#e3e6ee;
  --accent:#3b6fe0;
  --accent-2:#0e9fd8;
  --accent-strong:#2f5fcc;
}

/* 主题变量：raw-html 组件（色卡墙 / Agent 会话 / 安装框 / 能力对照）读的是这些 */
:root{
  --color-bg:#ffffff;
  --color-bg-soft:#f4f6fa;
  --color-text:#0f1218;
  --color-text-muted:#5b6170;
  --color-border:#e3e6ee;
  --color-brand:#3b6fe0;
  --color-brand-strong:#2f5fcc;
  --color-brand-soft:#eef3ff;
  --color-footer-bg:#f7f8fb;
  --color-footer-text:#5b6170;
  --color-btn-bg:#3b6fe0;
  --color-btn-bg-strong:#2f5fcc;
  --color-btn-ink:#ffffff;
}

html{ color-scheme:light; }

body,
body.site-theme-nova{
  background:#f7f8fb !important;
  color:#0f1218 !important;
}

/* 标题与正文 */
body.site-theme-nova h1{
  font-size:clamp(32px,4vw,52px) !important;
  line-height:1.12 !important;
  letter-spacing:-0.02em !important;
  color:#0f1218 !important;
}
body.site-theme-nova h2{
  font-size:clamp(24px,2.6vw,30px) !important;
  letter-spacing:-0.01em !important;
  color:#0f1218 !important;
}
body.site-theme-nova h3{ color:#0f1218 !important; }
body.site-theme-nova p,
body.site-theme-nova li,
body.site-theme-nova .site-section__subtitle,
body.site-theme-nova .site-hero__desc{ color:#5b6170 !important; }

/* 首屏 */
body.site-theme-nova .site-hero{
  background:#f7f8fb !important;
  border-bottom:1px solid #e3e6ee !important;
  padding-top:64px !important;
  padding-bottom:64px !important;
}

/* 区块节奏：1px 线分区 */
body.site-theme-nova .site-section{
  padding-top:76px !important;
  padding-bottom:76px !important;
  background:#ffffff !important;
}
body.site-theme-nova .site-section + .site-section{
  border-top:1px solid #e3e6ee !important;
}

/* 卡片类：白底 + 淡边 + 16px 圆角 + 极轻投影（浅色下需要一点层次） */
body.site-theme-nova .site-card,
body.site-theme-nova .site-step,
body.site-theme-nova .site-faq__item,
body.site-theme-nova .site-stat,
body.site-theme-nova .site-figure,
body.site-theme-nova .site-table-wrap,
body.site-theme-nova .site-image-text__media,
body.site-theme-nova .site-download,
body.site-theme-nova .site-price{
  background:#ffffff !important;
  border:1px solid #e3e6ee !important;
  border-radius:16px !important;
  box-shadow:0 1px 2px rgba(15,18,24,.04) !important;
  color:#0f1218 !important;
}

/* 指标数字用主色 */
body.site-theme-nova .site-stat__value,
body.site-theme-nova .site-counter__value,
body.site-theme-nova .site-step__num,
body.site-theme-nova .site-step__index{
  color:#3b6fe0 !important;
}

/* 按钮：pill / 主按钮实蓝 / 次按钮白底淡边 */
body.site-theme-nova .site-btn{
  border-radius:999px !important;
  font-weight:600 !important;
  font-size:13.5px !important;
  padding:11px 22px !important;
}
body.site-theme-nova .site-btn--primary{
  background:#3b6fe0 !important;
  border-color:#3b6fe0 !important;
  color:#ffffff !important;
  box-shadow:none !important;
}
body.site-theme-nova .site-btn--primary:hover{
  background:#2f5fcc !important;
  border-color:#2f5fcc !important;
  color:#ffffff !important;
}
body.site-theme-nova .site-btn--ghost,
body.site-theme-nova .site-btn--secondary{
  background:#ffffff !important;
  border:1px solid #d9dde8 !important;
  color:#0f1218 !important;
  box-shadow:none !important;
}
body.site-theme-nova .site-btn--ghost:hover,
body.site-theme-nova .site-btn--secondary:hover{
  background:#f4f6fa !important;
  border-color:#3b6fe0 !important;
  color:#3b6fe0 !important;
}
body:not(.site-hero-overlay) .site-hero:not(.site-hero--video) .site-btn--ghost{
  background:#ffffff !important;
  border:1px solid #d9dde8 !important;
  color:#0f1218 !important;
}

/* 表格 */
body.site-theme-nova .site-section table thead th{
  background:#0f1218 !important;
  color:#ffffff !important;
  border-color:#0f1218 !important;
}
body.site-theme-nova .site-section table td{
  border-color:#e8ebf2 !important;
  color:#0f1218 !important;
}
body.site-theme-nova .site-section table tbody tr:nth-child(even){
  background:#fafbfd !important;
}

/* 代码：保持深底（浅色页面上对比更好） */
body.site-theme-nova pre{
  background:#12141a !important;
  border:1px solid #262a35 !important;
  color:#e9eaf0 !important;
  border-radius:12px !important;
}
body.site-theme-nova :not(pre) > code{
  background:#eef1f7 !important;
  border:1px solid #e0e4ee !important;
  color:#2a3242 !important;
}

/* 结尾 CTA：主色到强调色渐变，白字 */
body.site-theme-nova .site-cta{
  background:linear-gradient(140deg,#3b6fe0,#0e9fd8) !important;
  border-radius:20px !important;
}
body.site-theme-nova .site-cta h2,
body.site-theme-nova .site-cta p{ color:#ffffff !important; }
body.site-theme-nova .site-cta .site-btn--primary,
body.site-theme-nova .site-cta .site-btn--secondary{
  background:#ffffff !important;
  border-color:#ffffff !important;
  color:#1b2a4a !important;
}

/* 页脚 */
body.site-theme-nova .site-footer{
  background:#ffffff !important;
  border-top:1px solid #e3e6ee !important;
}
body.site-theme-nova .site-footer__desc{ color:#5b6170 !important; }
body.site-theme-nova .site-footer a{ color:#5b6170 !important; }
body.site-theme-nova .site-footer a:hover{ color:#3b6fe0 !important; }

/* 导航 */
body.site-theme-nova .site-header{
  background:rgba(255,255,255,.9) !important;
  border-bottom:1px solid #e3e6ee !important;
  backdrop-filter:blur(10px);
}
body.site-theme-nova .site-nav__brand,
body.site-theme-nova .site-nav__list a{ color:#0f1218 !important; }
body.site-theme-nova .site-nav__list a:hover{ color:#3b6fe0 !important; }

/* 图片：浅底上给一圈细边，避免白底图糊在一起 */
body.site-theme-nova .site-section img{
  border:1px solid #e3e6ee !important;
  border-radius:12px !important;
}

body.site-theme-nova ::selection{ background:#d8e4ff; color:#0f1218; }

/* raw-html 区块内边距（它用 section.site-raw-html，不是 .site-section） */
body.site-theme-nova .site-raw-html{
  padding-top:76px;
  padding-bottom:76px;
  background:#ffffff;
}
@media (max-width:768px){
  body.site-theme-nova .site-raw-html{ padding-top:44px; padding-bottom:44px; }
}
CSS;

file_put_contents($cssFile, $head . $light . "\n");
printf("site.css：截断暗色块（保留 %d 字节基础），追加浅色块，现 %d 字节\n", strlen($head), filesize($cssFile));

/* ---------------- 蓝图 raw-html 的硬编码暗色 ---------------- */
$bpFile = 'D:/www/yigsite/ops/marketing-blueprint.json';
$bag = json_decode((string) file_get_contents($bpFile), true);
if (!is_array($bag)) {
    exit("蓝图解析失败\n");
}

// 只替换「暗色语义」的颜色；代码块深底、墨色 CTA、主色一律保留
$map = [
    '#131c2e' => '#ffffff',   // 暗卡片 → 白卡
    '#0e1522' => '#f4f6fa',   // 压暗卡片 → 淡灰卡
    '#243149' => '#e3e6ee',   // 暗边框 → 淡边
    '#eef3fb' => '#0f1218',   // 亮文字 → 深文字
    '#9fb0c9' => '#5b6170',   // 次要文字
    '#7c8aa3' => '#8a90a0',   // 更淡的次要
    '#b9c4d6' => '#3a4152',   // 「没有」列的标题字
    '#8fb6ff' => '#2f5fcc',   // 徽标亮蓝 → 深蓝
    '#9aa7bd' => '#6b7280',
    '#6f7b91' => '#8a90a0',
    'rgba(76,141,255,.14)' => 'rgba(59,111,224,.12)',
    'rgba(124,138,163,.14)' => 'rgba(90,100,120,.10)',
    'rgba(124,138,163,.12)' => 'rgba(90,100,120,.10)',
];

$htmlHits = 0;
foreach ($bag['blueprint']['pages'] as &$page) {
    foreach ($page['blocks'] as &$b) {
        if (($b['block_type'] ?? '') !== 'raw-html' || !isset($b['config']['html'])) {
            continue;
        }
        $html = (string) $b['config']['html'];
        $before = $html;
        foreach ($map as $from => $to) {
            $html = str_replace($from, $to, $html);
        }
        // 深色代码框的边框在浅色方案里保留深边（不要被上面的 #243149 替换误伤）
        $html = str_replace(
            ['background:#0a101b;border:1px solid #e3e6ee', 'background:#0a101b; border:1px solid #e3e6ee'],
            ['background:#12141a;border:1px solid #262a35', 'background:#12141a; border:1px solid #262a35'],
            $html
        );
        if ($html !== $before) {
            $b['config']['html'] = $html;
            $htmlHits++;
        }
    }
    unset($b);
}
unset($page);

file_put_contents($bpFile, json_encode($bag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
echo "蓝图：{$htmlHits} 个 raw-html 区块的颜色已替换\n";

// 蓝图里的 css[0] 由 apply 自动注入，此处清空以免残留旧暗色 CSS
foreach ($bag['blueprint']['css'] as &$c) {
    if (isset($c['content'])) {
        $c['content'] = '';
    }
}
unset($c);
file_put_contents($bpFile, json_encode($bag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
echo "蓝图 css[0] 已清空（apply 时会重新注入浅色 site.css）\n";
