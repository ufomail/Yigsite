# 主题、骨架与区块结构速查

> 用途：选主题、定页面骨架、给区块写样式时查「长什么样、类名是什么、样式改哪里」。
> 与 `block-catalog.md` 的分工：那边讲**有哪些区块、配什么参数**；本文件讲**结构、类名与样式层级**。
> 结构以当前版本为准；主题与骨架的完整清单以 `GET /api/system/catalog` 的 `themes` / `layouts` 为准。

---

## 1. 三层关系

| 层 | 载体 | 谁决定 | 影响什么 |
|---|---|---|---|
| 主题 | 主题包（`theme_code`） | 站点设置 | 配色 token、圆角、组件微调、**默认骨架与版式** |
| 骨架 | `layout_key`（页面/站点） | 页面设置；`default` 时跟随主题 | 页面外层 DOM（页头 / 布局 / 页脚 / 侧栏） |
| 区块 | 区块实例（站点配置） | 运营在后台配（区域 / 顺序 / 参数） | 内容区的结构与样式 |

**骨架解析优先级**：页面 `layout_key` → 站点 `layout_key` → 主题默认骨架 → `default`。
所以 `layout_key = default` 的语义是「跟随主题」，换主题即换版式。

**类名约定**：`site-{组件}` / `site-{组件}__{元素}` / `site-{组件}--{变体}`。
主题只覆盖设计变量，不改 HTML 结构。

---

## 2. 主题（32 套）

| code | 名称 | 风格 | 主色 | 默认骨架 | 适合 |
|---|---|---|---|---|---|
| `nova` | 新星蓝紫 | gradient | `#5b5bd6` | default | SaaS / 现代产品 |
| `atlas` | 环球企业 | soft | `#0b5394` | split | 企业 / 咨询（栏目多） |
| `studio` | 留白工作室 | sharp | `#111111` | magazine | 设计 / 出版 / 极简 |
| `aurora` | 极光渐变 | gradient | `#7c3aed` | default | 科技 / SaaS |
| `forest` | 森野自然 | soft | `#2f7d4f` | showcase | 环保 / 农业 |
| `sunset` | 落日暖橙 | gradient | `#f0652a` | showcase | 活动 / 营销 |
| `midnight` | 午夜科技 | dark | `#4d9bff` | showcase | 科技 / 开发者工具 |
| `sand` | 暖沙大地 | soft | `#a1742f` | default | 生活方式 / 家居 |
| `coral` | 珊瑚创意 | bold | `#ff5a5f` | showcase | 创意机构 / 设计工作室 |
| `slate` | 冷灰专业 | sharp | `#3b4a5f` | split | B2B / 专业服务 |
| `mint` | 薄荷健康 | soft | `#12a594` | showcase | 医疗 / 健康 |
| `royal` | 宝蓝金辉 | soft | `#1a3a6b` | split | 金融 / 高端服务 |
| `carbon` | 碳纤维 | dark | `#ff7a1a` | showcase | 工业 / 汽车零部件 |
| `blossom` | 樱花美妆 | soft | `#e8628c` | default | 美妆 / 女性消费 |
| `ocean` | 深海蓝调 | gradient | `#0a6ebd` | showcase | 物流 / 航运 |
| `ember` | 炭火运动 | bold + dark | `#e03c1f` | showcase | 汽车 / 运动 |
| `lavender` | 薰衣草学园 | soft | `#6f5bd4` | default | 教育 / 培训 |
| `copper` | 铜质建筑 | editorial | `#9a5b2b` | magazine | 建筑 / 室内设计 |
| `neon` | 霓虹赛博 | dark | `#00e5a0` | showcase | 游戏 / 电竞 |
| `paper` | 纸本文库 | editorial | `#8a3324` | magazine | 出版 / 文化 |
| `glacier` | 冰川科技 | soft | `#1e88c7` | default | 科技 / 数据 |
| `terracotta` | 陶土家居 | soft | `#b5603f` | default | 家居 / 软装 |
| `violet` | 紫罗兰 AI | gradient | `#8b5cf6` | default | AI / 创新科技 |
| `amber` | 琥珀食光 | soft | `#d98b1a` | default | 餐饮 / 食品 |
| `graphite` | 石墨极简 | sharp | `#4a4a4a` | split | 极简商务 / 高端制造 |
| `jade` | 青玉东方 | editorial | `#2c7a6b` | magazine | 东方美学 / 茶 |
| `rose` | 玫瑰金 | editorial | `#b76e79` | magazine | 珠宝 / 婚庆 |
| `azure` | 天青 SaaS | soft | `#2563eb` | default | SaaS / 云服务 |
| `crimson` | 深红权威 | sharp | `#8c1c28` | split | 法律 / 咨询 |
| `mono` | 黑白编辑 | bold | `#000000` | magazine | 杂志 / 强对比 |
| `expo` | 科技蓝（历史） | legacy | `#1f6feb` | default | 存量站点，勿新选 |
| `erporder` | 商务橙（历史） | legacy | `#e8590c` | default | 存量站点，勿新选 |

> 选主题看三件事：**行业调性**（风格）、**首屏形态**（默认骨架的 hero 排布）、**主色对比度**（深色主题要做白块检查）。
> 主题同时决定默认的区块排列顺序（按叙事预设：product / marketing / editorial / enterprise / showcase / compact）。

---

## 3. 主题变量：改配色只改这些

主题只覆盖下列变量（`--color-*` / `--radius-*`），不要直接覆盖组件规则：

| 变量 | 作用 |
|---|---|
| `--color-brand` | 品牌主色（链接、强调、图标） |
| `--color-brand-strong` | 主色深阶（hover、标题强调） |
| `--color-brand-soft` | 主色浅底（标签、卡片图标底） |
| `--color-text` / `--color-text-muted` | 正文 / 次要文字 |
| `--color-bg` / `--color-bg-soft` | 页面底色 / 区块浅底 |
| `--color-border` | 分割线与边框 |
| `--color-footer-bg` / `--color-footer-text` | 页脚底色 / 文字 |
| `--color-btn-bg` / `--color-btn-bg-strong` / `--color-btn-ink` | 主按钮的底/深阶/字色（生成期按对比度算好） |
| `--color-focus` | 键盘焦点环（与底色对比 ≥ 3:1） |
| `--radius-sm` / `--radius-md` / `--radius-lg` | 小/中/大圆角 |

**四条规则**：

1. **优先改 token，不改组件规则**：改 `--color-brand` 会连带按钮、链接、图标一起变，比逐个选择器覆盖稳。
2. **渐变主题的按钮必须用 `--color-btn-bg` → `--color-btn-bg-strong`**：直接写 `--color-brand` 会绕过对比度校验，白字在浅端可能只有 3.x:1。
3. **深色主题必须覆盖卡片/表单/表格的底色**：基础样式这些组件默认是白底，深色主题漏覆盖会出现白块。
4. **不要写 `outline: none`**：焦点环由 `--color-focus` 统一控制，要改就改变量。

---

## 4. 骨架（7 种）

| layout_key | 结构 | 适合 |
|---|---|---|
| `default` | 页头 + 布局（可带左右侧栏）+ 页脚 | 通用企业站 / 内容站 |
| `full-width` | 页头 + 全宽 main + 页脚（无容器约束） | 整屏营销页、图表可视化 |
| `fullpage` | 一屏一块（CSS scroll-snap），窄屏退化为普通排版 | 新品 / 活动一页式 |
| `landing` | 只有 main（无页头页脚） | 投放落地页、表单页 |
| `magazine` | 页头居中、正文窄栏（约 920px）、留白更大 | 出版 / 文化 / 律所 |
| `showcase` | 透明导航压在首屏上、首屏全出血 | 营销 / 活动 / 暗色科技 |
| `split` | 桌面左侧固定栏（约 280px）+ 右侧滚动；≤960px 回落顶部导航 | 企业 / 咨询（栏目多） |

**通用骨架结构**（`default`，其余骨架是在此基础上的变体）：

```html
<body class="site-body site-theme-{code} {版式变体类}">
  <header class="site-header">{页头区块：nav / banner-bar}</header>
  <div class="site-layout">
    <aside class="site-aside site-aside--left">{可选}</aside>
    <main class="site-main">{页面区块}</main>
    <aside class="site-aside site-aside--right">{可选}</aside>
  </div>
  <footer class="site-footer">{footer-links / copyright}</footer>
</body>
```

**版式变体**（由主题/骨架写到 `<body>`，CSS 用 `body.xxx` 消费）：

| 变体 | 取值 | 作用 |
|---|---|---|
| hero | `center` / `split` / `overlay` / `minimal` / `banner` | 首屏排布：居中 / 左文右图 / 全出血蒙层 / 极简 / 横条 |
| nav | `sticky` / `static` / `transparent` | 导航：吸顶 / 常规 / 浮在首屏上 |
| sections | `normal` / `tight` / `airy` | 区块上下留白 |
| width | `normal` / `narrow` / `wide` | 内容栏宽：1180 / 940 / 1360 |

> 变体类挂在 `<body>` 上，写自定义样式要带 `body` 前缀（如 `body.site-hero-split .site-hero`），
> 否则会命中 body 而不是区块。

---

## 5. 区块结构

### 5.1 通用外壳

```html
<section class="site-section">
  <div class="site-container">
    <p class="site-section__eyebrow">栏目</p>      <!-- 可选 -->
    <h2 class="site-section__title">标题</h2>      <!-- 可选 -->
    <p class="site-section__subtitle">描述</p>     <!-- 可选 -->
    <!-- 区块自己的内容 -->
  </div>
</section>
```

- `.site-container` 控制栏宽（随 `width` 变体 1180 / 940 / 1360）。
- `.site-section` 控制上下留白（随 `sections` 变体 normal / tight / airy）。
- 按钮统一 `.site-btn` + `.site-btn--primary` / `--secondary`；卡片统一 `.site-card`；网格统一 `.site-grid` + `.site-grid--{2~4}`。

### 5.2 各区块的根类（写样式时用）

| 分类 | 区块 → 根类 |
|---|---|
| 结构与导航 | `nav` → `.site-nav`（二级面板 `.site-nav__sub`，子项 `.site-nav__sub a`）；`banner-bar` → `.site-banner`；`footer-links` → `.site-footer__cols`；`copyright` → `.site-copyright`；`quick-links` → `.site-quicklinks`；`marquee-text` → `.site-marquee`；`float-contact` → `.site-float`；`toc` → `.site-toc` |
| 首屏与叙事 | `hero` → `.site-hero`；`image-text` → `.site-image-text`；`sticky-story` → `.site-story`；`timeline` → `.site-timeline`；`steps` → `.site-steps` |
| 能力与证据 | `feature-grid` / `module-tabs` / `team` / `testimonials` → `.site-grid` + `.site-card`；`bento` → `.site-bento`；`stats` → `.site-stats`；`counter` → `.site-counter`；`logo-wall` → `.site-logos`；`testimonial-slider` → `.site-carousel` |
| 产品与价格 | `spec-table` → `.site-spec`；`comparison-table` → `.site-table-wrap`；`pricing` → `.site-grid`；`pricing-toggle` → `.site-toggle`；`download` → `.site-downloads` |
| 内容与富文本 | `rich-text` → `.site-prose`；`case-list` / `news-list` / `content-list` → `.site-grid` + `.site-card`；`gallery` → `.site-gallery`；`carousel` → `.site-carousel`；`video` → `.site-video`；`before-after` → `.site-ba`；`faq` → `.site-faq`；`accordion` → `.site-accordion`；`search` → `.site-search` |
| 转化 | `cta` → `.site-cta`；`contact-form` → `.site-contact`；`map` → `.site-map`；`countdown` → `.site-countdown` |
| 自定义 | `raw-html` → `.site-raw-html`（内容原样输出，样式由站点 CSS 负责）；`raw-3d` → `.site-raw3d`（canvas 默认透明，高度由 `height` 选档，其余由代码/站点 CSS 决定） |

> 多个区块共用 `.site-grid` / `.site-card` 时，给根元素加自定义类（`css_class` 参数）再写样式，
> 例如 `css_class="case-grid"` → `.case-grid .site-card { … }`，避免影响同页其它区块。

---

## 6. 给区块加样式（三层，从上到下优先）

| 层级 | 载体 | 适用 |
|---|---|---|
| 1 设计变量 | 主题 token（`--color-*` / `--radius-*`） | 换主色、字号、圆角（**优先**） |
| 2 站点 / 页面 CSS | `POST /sites/{site}/css`（可带 `page_slug`） | 单站、单页微调 |
| 3 主题文件 | `GET/PUT /system/theme-files/{file}` | 紧急全局微调（保存自动备份，影响全站） |

**写法建议**：

- 选择器从区块根类往下写，如 `.site-hero .site-hero__title { … }`；不要用通配符影响全站。
- 不要用 `!important` 堆叠；优先改变量或提高选择器前缀（`body.site-body--showcase .site-hero`）。
- 不要覆盖 `position: sticky` 祖先的 `transform`（会让吸顶失效）。
- 整页背景图不要塞进 CSS，走区块的 `image` 参数。

---

## 7. 换主题 / 换骨架后的验收

1. **四个宽度**各看一眼：1440 / 1024 / 768 / 390，确认无横向滚动。
2. **深色主题查白块**：卡片、表单、表格、导航、下拉是否有残留白底。
3. **对比度**：主按钮文字 ≥ 4.5:1、正文 ≥ 4.5:1、次要文字 ≥ 3:1；键盘 Tab 走一遍看焦点环。
4. **首屏**：hero 的三种排布（center / split / overlay）在所选主题下是否都成立。
5. **导航**：吸顶 / 静态 / 透明三种姿态下，滚动后的背景与可读性；有二级菜单时按
   ① 点击（或真实鼠标路径）能打开 ② 面板实底 ③ 子项可点跳转 ④ 外点 / Esc 能关
   ⑤ 子项高度 36~48px ⑥ 子项文字与面板对比 ≥ 4.5:1 逐条过。
6. **发布后**：首页、频道页、详情页、CSS、JS 均 200；`sitemap.xml` 可访问。

---

## 8. 常见坑

1. **只换主题不换 `layout_key`**：页面是 `default` 时会跟随主题换骨架——这是预期；若要固定某页版式，显式选骨架。
2. **深色主题漏覆盖组件**：只看首屏正常就发布，内页表单/表格是白底。
3. **渐变按钮对比度**：自定义渐变时白字落在浅端不达标，用 `--color-btn-*`。
4. **变体选择器漏 `body`**：`.site-hero-split { … }` 命中 body，样式不生效。
5. **直接改主题文件**：会影响所有用该主题的站点；能走站点 CSS 就不要动主题文件。
6. **移动端**：分栏骨架（split）在窄屏会回落；改完一定看 390 宽。
7. **二级菜单子项被一级规则连带命中**：`.site-nav__links a { min-height:74px; padding:0 }` 这种后代选择器也会命中子项（实测面板 244px、每项 74px）。判据：子项 `height` > 56px 即异常；修法 `.site-nav__links .site-nav__sub a { min-height:0; padding:8px 10px; border-bottom:0 }`。
8. **面板底色挂到伪元素**：`.site-nav__sub::before` + 负 `z-index` 会让实机"文字在、底板透明"，首屏大字透出；底色必须落在 `.site-nav__sub` 本身。
9. **下拉浅底浅字**：面板背景写死白色、导航文字被站点 CSS 改成浅色，同特异性下后加载者胜出。判据：`backgroundColor` 与子项 `color` 对比 ≥ 4.5:1；面板底色跟 `var(--color-bg)`，子项规则加前缀提特异性。
10. **锚点菜单不自动高亮**：纯锚点 `#pricing` / `/#pricing` 不参与"当前页"判断（服务端拿不到浏览器 fragment），这是预期行为，不要在前端再补一套高亮逻辑。
