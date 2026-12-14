---
name: 艺个站 Yigsite
description: AI 能直接操作的单站点建站后台 —— 主站（营销页）设计系统
colors:
  ink: "#15171c"
  muted: "#5b6170"
  line: "#e6e7ee"
  accent: "#4f46e5"
  accent-strong: "#4338ca"
  accent-soft: "#eeeeff"
  paper: "#fcfcfd"
  surface: "#ffffff"
  ink-inverse: "#ffffff"
  muted-inverse: "#c8cad4"
  dark-paper: "#12141a"
  dark-surface: "#181b24"
  dark-ink: "#e8e9f2"
  dark-muted: "#a2a7bb"
  dark-line: "#2a2e3c"
  dark-accent: "#8b8bf5"
  code-bg: "#12141a"
  code-ink: "#e9eaf0"
  ok: "#12a150"
typography:
  display:
    fontFamily: "system-ui, -apple-system, 'Segoe UI', 'PingFang SC', 'Microsoft YaHei', sans-serif"
    fontSize: "clamp(40px, 4.6vw, 64px)"
    fontWeight: 700
    lineHeight: 1.12
    letterSpacing: "-0.022em"
  heading:
    fontFamily: "system-ui, -apple-system, 'Segoe UI', 'PingFang SC', 'Microsoft YaHei', sans-serif"
    fontSize: "clamp(26px, 2.5vw, 34px)"
    fontWeight: 700
    lineHeight: 1.18
    letterSpacing: "-0.018em"
  subheading:
    fontFamily: "system-ui, -apple-system, 'Segoe UI', 'PingFang SC', 'Microsoft YaHei', sans-serif"
    fontSize: "19px"
    fontWeight: 600
    lineHeight: 1.3
    letterSpacing: "-0.01em"
  body:
    fontFamily: "system-ui, -apple-system, 'Segoe UI', 'PingFang SC', 'Microsoft YaHei', sans-serif"
    fontSize: "16px"
    fontWeight: 400
    lineHeight: 1.75
    letterSpacing: "0em"
  lead:
    fontFamily: "system-ui, -apple-system, 'Segoe UI', 'PingFang SC', 'Microsoft YaHei', sans-serif"
    fontSize: "19px"
    fontWeight: 400
    lineHeight: 1.7
    letterSpacing: "0em"
  mono:
    fontFamily: "ui-monospace, SFMono-Regular, Menlo, Consolas, 'Liberation Mono', monospace"
    fontSize: "13.5px"
    fontWeight: 400
    lineHeight: 1.7
    letterSpacing: "0em"
rounded:
  sm: "6px"
  md: "10px"
  lg: "12px"
  xl: "16px"
  pill: "999px"
spacing:
  xs: "6px"
  sm: "14px"
  md: "24px"
  lg: "48px"
  section: "64px"
  section-mobile: "44px"
components:
  button-primary:
    backgroundColor: "{colors.accent}"
    textColor: "{colors.ink-inverse}"
    rounded: "{rounded.md}"
    padding: "12px 20px"
  button-primary-hover:
    backgroundColor: "{colors.accent-strong}"
    textColor: "{colors.ink-inverse}"
  button-ghost:
    backgroundColor: "transparent"
    textColor: "{colors.ink}"
    rounded: "{rounded.md}"
    padding: "12px 20px"
  card:
    backgroundColor: "{colors.surface}"
    textColor: "{colors.ink}"
    rounded: "{rounded.lg}"
    padding: "22px 18px"
  code-block:
    backgroundColor: "{colors.code-bg}"
    textColor: "{colors.code-ink}"
    rounded: "{rounded.lg}"
    padding: "18px 20px"
  agent-call-row:
    backgroundColor: "{colors.surface}"
    textColor: "{colors.ink}"
    rounded: "{rounded.md}"
    padding: "9px 12px"
---

## Overview

本文件只描述**主站（yigsite.cn 营销页）**的设计系统。产品侧的 32 套站点主题
（`public/static/site/theme/*.css`）是另一套体系，不在此文件范围。

主站走的是一条「编辑式」脊柱：所有标题、段落、卡片、表格共用一条左基线（容器左 154px / 1132px 宽），
不用居中排版。视觉层级靠字号与字重建立，不靠阴影、渐变、边框装饰。整个页面只有一次强对比：
结尾的墨色 CTA 块。

页面由产品的区块系统拼成（`nav / hero / image-text / feature-grid / steps / timeline /
comparison-table / faq / cta / raw-html`），所以设计约束必须落在**站点级 CSS**（`ops/site.css`）
与主题层（`nova.css`）上，而不是改模板。

## Colors

三组语义，互为镜像：

- **纸面组**：`paper` 作底色、`ink` 作正文、`muted` 作次要信息、`line` 作分隔与描边。
- **墨色组**：`ink` 反用作实底块（结尾 CTA、表头），`ink-inverse` 作其上的文字。
- **强调组**：`accent` 只留给「可点」的东西（主按钮、链接、当前状态），不用于装饰。
  `accent-soft` 只用于选中态底色。

深色组（`dark-*`）跟随 `prefers-color-scheme`，与上述三组一一对应：
纸面换成 `dark-paper`、卡片换 `dark-surface`、`accent` 提亮为 `dark-accent`。

规则：
- 正文与占位文字对比度 ≥ 4.5:1，大字 ≥ 3:1。
- 胜负关系不用颜色表达，用字重与字号。
- 不在浅底上用灰字表达次要信息（用 `muted`，它是带蓝味的灰，不是纯灰）。

## Typography

- 标题字距为负（`-0.018em` ~ `-0.022em`），行高 1.12–1.18；正文不提字距。
- 中文优先用系统中文字体栈，**不加载 Web Font**：这个站的首要承诺是「没有隐藏依赖」。
- 正文行宽 65–75ch（`.site-prose` 内段落自限 74ch），首屏副标题 54em。
- 标题两行时用 `text-wrap: balance`，副标题用 `text-wrap: pretty`，避免中文词被拆开
  （曾出现「一次写 / 入」「能直 / 接操作」）。
- 等宽字体**只**用于代码、接口路径、状态码、技术标识，不做「技术感」装饰。
- 数字一律 `font-variant-numeric: tabular-nums`（表格、统计、时间线）。

## Layout

- 容器：`max-width: 1180px`，左右各 `24px` 内边距；内容实际可用宽 1132px。
- 区块垂直节奏：`64px`（桌面）/ `44px`（≤768px）；首屏 72px/64px。
- 区块之间用发丝线（`line`）分隔，不用背景色块切分。
- **富文本必须与标题对齐**：主题默认给 `.site-prose` 加了 `margin-left: 156px` +
  `max-width: 820px`，会把正文推到标题右下方半个身位、并把代码块卡在 820px 内换行。
  站点 CSS 已归零并放开宽度，段落自身限 74ch。
- 图文区块列宽 `1fr / 1.1fr`，间距 48px，`align-items: center`；≤900px 堆叠。
- 表格可横向滚动（`.site-table-wrap`），小屏字号降到 12.5px。

## Elevation & Depth

- **不用阴影做层级**。卡片、表格、图文媒体只有 1px 边框，`box-shadow: none`。
- 唯一的深度语言是「墨色实底块」：结尾 CTA 用 `ink` 作背景，与纸面形成一次强反差。
- 投影只出现在可交互元素上，且是中性色（`rgba(21,23,28,.14)`），不是彩色光晕
  ——主题自带的品牌色 glow 已在站点层覆盖掉。

## Shapes

- 圆角四级：`6 / 10 / 12 / 16px`；按钮 10px，卡片 12px，窗口/容器 16px，标签用 pill。
- 形状语言是「直边 + 小圆角」，不使用大圆角气泡、不用药丸形主按钮（除标签）。
- 边框统一 1px；卡片左侧不用彩色竖条（深度靠对齐与留白）。

## Components

- **button-primary**：`accent` 实底 + 白字，hover 转 `accent-strong`，`translateY(-1px)`。
  焦点用 2px `accent` outline + 3px offset，不能用默认 outline。
- **button-ghost**：透明底 + `line` 边框；深色模式下边框转 `#3a3f52`、文字转亮色。
  注意主题有一条高权重规则会把首屏 ghost 钉成白底白框，深色下必须用同等权重覆盖。
- **card / step / faq-item**：白底 + 1px `line` + 12px 圆角，无阴影；内部标题 15–18px 加粗。
- **code-block**：`code-bg` 深底 + `code-ink` 浅字 + 12px 圆角 + 18/20px 内边距；
  行内 code 用浅底 chip（`#f0f1f6` + 1px 边框），深色下换 `#1d212c`。
- **table**：表头 `ink` 实底白字，行分隔 1px `line`，偶行 `rgba(255,255,255,.02)`（深色）。
- **agent-call-row**：接口演示用，等宽路径 + 绿色状态码 + 灰色说明，1px 边框 6px 圆角。
- 浏览器自带面同样属于设计：`::selection` 用淡靛蓝、滚动条 10px 细条、链接下划线 1px/offset 3px。

## Do's and Don'ts

**Do**
- 先看渲染结果再改：量 `getBoundingClientRect()` 与计算样式，别猜。
- 改站点样式一律写进 `ops/site.css`（唯一源），跑 `php ops/apply-marketing.php ops/marketing-blueprint.json` 会自动注入蓝图。
- 深色模式的覆盖写在**主题层** `nova.css`（它在 `tokens.css` 之后加载，写前面会被 `:root` 覆盖回去）。
- 新增截图先滚动一遍再截：`loading="lazy"` 的图不进视口不加载，截出来是空框。

**Don't**
- 不要用 `eyebrow`（标题上方的小标签）——这是明确禁止项。
- 不要用「大数字 + 小标签 + 装饰」的首屏指标三连。
- 不要用同规格卡片堆成整页结构；卡片只能是段落里的一种容器。
- 不要用渐变文字、玻璃拟态、彩色光晕、零偏移的彩色 halo。
- 不要在 `raw-html` 里用 Markdown 语法（`**加粗**` 会原样显示），那里只认 HTML。
- 不要用「整段替换」改 `raw-html` 的文案：会连同整块 HTML 一起覆盖掉，要精确替换子串。
