# CSS 图标参考（站点 CSS / 区块 icon 可用的图标）

> 适用：写 `cd_site_css`（`POST /sites/{site}/css`）、配区块 `icon` 字段、或做 `raw-html` 视觉稿时。
> **先记结论：站点前台默认不加载任何图标字体库** —— `layout/css.html` 只引 `tokens.css`、`motion.css`、主题 CSS 与站点 CSS，
> **这不是"全仓没有"**：后台管理端自带 Font Awesome 4.7、Bootstrap Glyphicons 与 Layui 的 iconfont（`layui-icon`），
> 站点也可以在站点 CSS 里用 `@font-face` / 引入图标库后使用（见 §0）。默认不引入时：
>
> - `<i class="fa fa-xxx"></i>`、`fa-*`、`bi-*` 等类名**不会显示图标**（只是空标签；要先用 §0 引入对应 CSS 与字体）；
> - `font-family: "Font Awesome"` 默认没有字体可落（引入了字体才有）；
> - **私有区码位**（U+E000–U+F8FF，如 `\f0c0`）是图标字体码位：**有匹配的 `@font-face` 字体才显示**，
>   没有对应字体会显示空白/豆腐块 —— 历史蓝图里有这类字符时，先确认站点 CSS 是否已加载对应字体，没有就换 §1 符号或 SVG；
> - **emoji（4 字节，U+10000 以上）存不进库**：`cd_site_*` 表是 `utf8`（3 字节），写入会被截成 `?`
>   （`docs/site-module-design.md` §7.6）。

---

## 0. 可以引用图标库吗？

**可以**，只是站点前台默认没加载，需要站点 CSS 显式引入。两种做法：

1. **只引字体、不用它的 CSS 类**（最省事，已有站点这么做）：

   ```css
   @font-face {
     font-family: 'FontAwesome';
     src: url('/admin/fonts/fontawesome-webfont.woff2?v=4.7.0b') format('woff2');
     font-display: swap;
   }
   .site-card__icon {
     font-family: 'FontAwesome', 'Segoe UI', sans-serif;
     font-style: normal;
     font-weight: 400;
   }
   ```

   之后区块 `icon` 字段直接填 Font Awesome 4.7 的私有区字符（U+Fxxx，BMP 内 3 字节，能存进库）；
   或保留 `icon` 为普通单字，在 CSS 里用伪元素：`.site-card__icon::before { content: "\f0c0"; font-family: 'FontAwesome'; }`。
   后台的 `/admin/fonts/fontawesome-webfont.woff2` 与 `/admin/css/font-awesome.css` 线上可直接访问（实测 200），
   但属于**耦合后台静态资源**：后台改版/精简时可能断链，长期建议把字体自托管到站点自己的静态目录或 OSS，并确认跨域 CORS。
2. **引入完整图标库**：把图标库 CSS 自托管或外链（`<link>` 放在 `raw-html` 区块，或站点 CSS `@import`），
   然后写 `<i class="fa fa-xxx"></i>`（Font Awesome 4 必须带基础类 `fa`）。注意：

   - `@import` 只在 `/Css/site` 编译结果的**最前面**才生效；站点 CSS 片段按 `sortid` 拼接，
     不是第一个片段时 `@import` 会被浏览器忽略 —— 优先用 `@font-face`，或把 `<link>` 放进 `raw-html`；
   - 外链 CDN 有境内可用性、隐私与第三方变更风险，优先自托管；授权按所用图标库的许可证执行
     （Font Awesome 4.7 字体 SIL OFL 1.1 / CSS MIT；FA6 免费版图标 CC BY 4.0 需署名、Pro 需付费；
     Bootstrap Icons MIT；Material Icons Apache 2.0；Glyphicons 随 Bootstrap 3，以其授权为准）；
   - 引入后记得给图标元素设置对应 `font-family` / 基础类，否则仍是空框。

---

## 1. 四种可用方案

| 方案 | 落点 | 变色方式 | 依赖 | 适用 |
|---|---|---|---|---|
| A 符号 / 单字 | 区块 `icon` 字段，或 CSS `content` | `color` | 系统字体 | 卡片图标、快捷入口（**首选**） |
| B 纯 CSS 绘制 | 伪元素 + 边框 / 渐变 / 旋转 | `currentColor` 或 token | 无 | 箭头、圆点、勾选、角标、序号底圆 |
| C 内联 SVG（data URI） | CSS `background-image` / `mask` | `mask` 版可随 `currentColor` | 无（数据内嵌） | 需要精确造型的线性图标 |
| D HTML 内嵌 SVG / 图片 | `raw-html` 区块的 `html`，或 `feature-grid` 的 `items[].image` | `currentColor` / 图片自身色 | 无 | 整屏装饰、插画式图标、复杂多色 |

### A. 符号 / 单字（首选）

区块里自带 `icon` 字段的只有 3 个（以接口契约 `GET /system/catalog` 为准）：

| 区块 | 字段 | 前台类 | 备注 |
|---|---|---|---|
| `quick-links` | `items[].icon` | `.site-quicklink__icon`（22px） | 条目有标题，图标是辅助 |
| `feature-grid` | `items[].icon` | `.site-card__icon`（48×48 方底、22px） | **配了 `image` 就不显示 `icon`** |
| `bento` | `items[].icon` | `.site-card__icon`（48×48 方底、22px） | 大小格共用 |

`icon` 是**纯文本**：直接写字符，如 `"icon":"◈"`、`"icon":"链"`、`"icon":"01"`。
它不是 class 名、不是图片路径、也不是 emoji。模板默认**不转义**（`config/view.php` 的 `default_filter` 为空），
所以也不要写 `<`、`>`、`&`、引号这些 HTML 元字符。

填写建议：

- **中文单字**（链 / 卡 / 码 / 安 / 协 / 移 / 云 / 数 / 智 / 服）语义最稳，跨系统字形一致；
- **几何符号**（`◇ ◈ ◎ ● ◐ ▣ ✦ ✓ →`）适合现代 / 科技风格；
- **数字编号**（`01` `02` `03`）适合步骤 / 优势列表；
- 不要用 emoji（存不进）；私有区字符只有在已加载匹配图标字体时才有意义（否则显示方框）；
  带变体选择符的复合 emoji（如 `☎️`，超出 3 字节）也不要用；
- 不确定字符是否在 BMP 内？用 `\uXXXX` 看码位：`U+FFFF` 以内（不含 `U+10000` 以上）才行，汉字 / 几何符号 / 箭头都在内。

#### 可直接复制的符号表（均在 BMP，UTF-8 三字节以内）

| 类别 | 符号 |
|---|---|
| 方向 / 箭头 | `← → ↑ ↓ ↔ ⇄ ↻ ↺ ↗ ↘ ↖ ↙ ⇧ ⇩` |
| 状态 / 勾选 | `✓ ✔ ✕ ✖ ＋ − ± ∞` |
| 几何 | `◇ ◆ ◈ ◎ ● ○ ◐ ◑ ▲ △ ▼ ▽ ■ □ ▣ ▤ ▦ ❖ ✦ ✧ ★ ☆` |
| 装饰 | `· • ‣ ▸ ▹ ◂ ◃ ※ ⌘ ⌂ ☰ ⌕` |
| 联系 | `☎ ✉ ✆`（部分平台会渲染成彩色 emoji，见 §3） |
| 数字 | `01 02 03`、`1 2 3`、`A B C` |
| 汉字单字 | `链 卡 码 安 协 移 云 数 智 服 保 测 修 学 赢` |

> 需要强制文本样式时可在字符后拼 `\FE0E`（文本变体选择符），CSS 写法 `"\26A0\FE0E "`；
> 但跨平台并不保证，优先选几何符号 / 单字。

#### 直接放进 CSS（伪元素）

```css
/* 按钮前加右箭头（不使用任何图标库） */
.site-cta .site-btn--primary::before {
  content: "\2192 ";
  margin-right: .35em;
}
/* 列表前加菱形 */
.site-prose li::before {
  content: "\25C8 ";
  color: var(--color-brand);
  margin-right: .35em;
}
```

- `content` 用**反斜杠 + 4 位码位**（如 `\2713`），纯 ASCII，天然不受库字符集限制；后面留一个空格 / 结束转义；
- 也可以直接写字符 `content: "✓ "`（3 字节内可存），但转义写法更不易被编码问题破坏；
- **蓝图 JSON 中反斜杠要双写**：`"content": "content: \"\\2192 \";"`，落库后 CSS 才是 `\2192`；
- emoji 的 `\1F680` 写法虽能存（ASCII），但渲染结果仍是 emoji、风格不可控，不推荐；
- 后台校验 `POST /css/validate` 只查括号 / 引号 / 注释，但**禁用** `<script`、`<?php`、`</style` 字符串，片段上限 200000 字节。

### B. 纯 CSS 绘制

不需要任何字符，颜色随 token 变：

```css
/* 卡片右上角箭头：两条边旋转成 chevron（父容器需 position: relative） */
.site-card--arrow { position: relative; }
.site-card--arrow::after {
  content: "";
  position: absolute;
  right: 16px;
  top: 16px;
  width: 8px;
  height: 8px;
  border-top: 2px solid var(--color-brand);
  border-right: 2px solid var(--color-brand);
  transform: rotate(45deg);
}
/* 列表圆点（用 ::marker，不额外占位） */
.site-prose li::marker { color: var(--color-brand); }
```

适合：箭头、勾选色块、圆点、分隔线、角标、序号底圆。复杂造型交给 SVG。

### C. 内联 SVG（data URI；`mask` 版可随 `currentColor`）

```css
.site-cta .site-btn--primary::before {
  content: "";
  display: inline-block;
  width: 1em;
  height: 1em;
  margin-right: .4em;
  vertical-align: -.12em;
  background-color: currentColor;
  -webkit-mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Cpath d='M5 12h14M13 6l6 6-6 6' fill='none' stroke='black' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E") center / contain no-repeat;
  mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Cpath d='M5 12h14M13 6l6 6-6 6' fill='none' stroke='black' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E") center / contain no-repeat;
}
```

- `mask` 的图形是"挡板"：SVG 里实色线条在 mask 中代表不透明，最终颜色由 `background-color: currentColor` 决定，
  所以能跟随文字颜色（hover / 主题切换都对）；换成 `background-image` 版颜色写死，要换色得再写一条；
- 同时写 `-webkit-mask` 和 `mask`（Safari 仍需前缀）；`mask` 版要给 `display: inline-block` 或让它成为 flex 子项，否则宽高不生效；
- **编码规则**：`#` → `%23`；`<` `>` 建议 → `%3C` `%3E`；SVG 内属性用**单引号**、外层 `url("…")` 用双引号，避免引号打架；
  SVG 里不能出现 `</style`、`<script`（校验器直接拒）。`data:` 内容走站内 CSS，不产生外链请求；
- 不要把外站图标库 / 字体 CDN 直接 `@import` 进站点 CSS：多一跳阻塞渲染、依赖第三方可用性，授权与后续维护不可控；
  要用就自托管 SVG / 字体到本站 OSS 或静态目录。

### D. HTML 内嵌 SVG / image 字段

- `raw-html` 区块的 `html` 原样输出（`|raw`），可以直接写
  `<svg viewBox="0 0 24 24" aria-hidden="true"><path .../></svg>`，颜色用 `currentColor`，大小用 `width="1em" height="1em"`，
  能跟文字、主题色走；不要把 `<script>` 或事件属性（`on*`）带进来；
- `feature-grid` 的 `items[].image` 是**图片优先**：配了 `image`，`icon` 不输出。图标类图片建议方形、透明底、SVG 或 2x PNG（48~96px），
  上传后走接口返回的 URL（不要外链）；
- 需要按区块隔离样式：给区块加 `css_class`，选择器从 `.你的类 .site-card__icon` 写起，避免全局影响。

---

## 2. 样式与尺寸基线

| 位置 | 现有类 | 尺寸 / 字号 |
|---|---|---|
| 能力卡 / 便当盒图标 | `.site-card__icon` | 48×48、圆角 12px、22px 字号、品牌浅色渐变底 |
| 快捷入口图标 | `.site-quicklink__icon` | 22px、行高 1 |
| 下载项图标 | `.site-download__icon` | 22px、行高 1 |

- 颜色优先用 token：`var(--color-brand)` / `var(--color-brand-soft)` / `currentColor`，别写死 `#1f6feb`；
- 图标作为 UI 元素，对比度至少 3:1（正文文字 4.5:1）；
- 图标尺寸固定（`width/height` 或 `1em`），不要用大字号撑布局，防止移动端 360px 横向溢出与 CLS；
- 图标是辅助信息，不要做成唯一的信息载体（同时有文字标题 / `aria-label`）；
- 深色主题、首屏透明导航等语境用 token 自动适配，避免写死白底或深色描边。

---

## 3. 常见坑

1. **`fa fa-*` 不显示**：站点没有加载 Font Awesome 等库时，模板里 `<i class="fa …">` 只是空标签；先按 §0 引入对应字体 / CSS。
2. **私有区字符（U+E000–U+F8FF）显示方框**：那是图标字体的码位（如 `\uf0c0`），只有站点 CSS 已加载匹配 `@font-face` 时才渲染；
   没有匹配字体就换成 §1 的符号或 SVG，或按 §0 引入字体。
3. **emoji 落库变 `?`**：`cd_site_*` 为 utf8（3 字节），4 字节 emoji 会被 MySQL 截断；区块 `icon` 与 CSS 片段都不要写 emoji。
4. **`content` 转义后没空格**：`content: "\2713A"` 会被当成 `U+2713A` 解析；用 `"\2713 "` 或在结尾放引号。
5. **CSS 转义写进 JSON 忘了双反斜杠**：蓝图里 `\2713` 会变成控制字符，落库的不是 `\2713`。
6. **data URI 里 `#` 没编码**：`fill="#111"` 会把 `#` 当 URL fragment，后半段丢失；写 `%23111` 或用 `currentColor` + mask。
7. **改完发布没清缓存**：保存后 `POST /sites/{site}/publish`，再看 `/Css/site` 或前台源码里的图标是否生效。
8. **换了主题图标颜色不对**：检查是否用了 `--color-*` token；深色 / 浅色首屏的对比度要实际量。

---

## 4. 验收

- `POST /css/validate` 通过；`GET /sites/{site}/css/compiled?page={slug}` 能看到片段；
- 前台实际打开（至少桌面 1440 + 移动 390）看图标是否渲染、位置对齐、无豆腐块 / 空框；
- 深色主题 / 首屏透明导航等语境下检查对比度；
- 带 `icon` 的区块：字段有值且 `image` 为空（或按预期显示图片）；`health` ≥ 90 后发布。
