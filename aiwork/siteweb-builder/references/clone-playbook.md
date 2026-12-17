# 仿站复刻 Playbook（reference replication）

> 适用：客户给一个参考 URL，要求“照这个站做”，最终用 `/api` + `siteweb` 落地。
> 核心：参考站只提供 **信息架构 + 视觉意图 + 内容素材**；最终必须落到 44 种区块 + 主题 + `site_css`，不复制对方的 HTML/CSS/JS。
>
> **默认落点（2026-12-10 用户定调）**：说「复刻这个网站 / 仿这个站」而没加其它限制时，**默认就在 siteweb 建站**
> （主题 + 骨架 + 区块 + 站点 CSS，产物是 站点表 里的一个站点），**不要另写一套静态前端**。
> 只有用户明确要「静态 HTML / 单文件 / 不能进 CMS / 只做一个组件」时才例外。细则见仓库 `docs/site-clone-playbook.md` §0。

---

## 0. 三条硬规则（2026-12-02 复盘定稿）

1. **主题先匹配，再动手**：从现有主题里做 3~5 个候选打分，用“首页 hero + nav + 3 段”试装截图对比，不凭感觉选。
2. **主导航确认后，才并行复刻**：导航是页面/菜单/URL 的公共契约；确认后拆子代理并行做页面包。内容先采 **10 条/频道**，确认后再全量。
3. **多语言只复刻主语言**：一个 site 只承载一种语言；其它语言另建 `{code}-en` / `{code}-jp` 站点，独立域名或路径、独立内容与菜单，不做同站混排。

---

## 1. R0：授权与范围

先确认，再抓取：

- 结构、文案、图片、Logo、商标分别是否可用；
- 只做“结构参考”还是“视觉接近/像素级”；
- 主语言是哪一个；其它语言是否本期做；
- 是否保留旧 URL；是否要求 301；
- 产品/案例/新闻是否全量，还是先样板上线；
- 上线时间与分批策略。

输出 `clone-brief.json`：

```json
{
  "reference_url": "https://example.com/",
  "authorized": {"structure": true, "copy": true, "images": true, "trademark": true},
  "primary_lang": "zh-cn",
  "other_langs": [],
  "fidelity": "structure+visual",
  "url_policy": "301-old-html",
  "sample_size": 10,
  "must_have": ["首页", "产品", "案例", "关于", "联系"],
  "open_questions": []
}
```

---

## 2. R1：参考站审计

不要一上来抓全量。先回答“它由哪些模板组成”。

### 2.1 抓什么

- `sitemap.xml` / `robots.txt`；
- 主导航、页脚、语言切换；
- 首页 + 每个模板各 1 个代表页（桌面 1440 / 移动 390 截图）；
- 列表页、详情页各 1 个，记录字段：标题、摘要、封面、正文、分类、日期、作者/来源；
- 资源：Logo、首屏、关键卡片、二维码、字体。

### 2.2 按 URL 模式统计

```text
/product-item-*   307   产品详情
/product-*         65   产品分类
/case-item-*       10   案例详情
/article-item-*     2   新闻详情
/p-*                8   普通页面
```

产出 `reference-audit.json`：

```json
{
  "url_patterns": {"product_item": 307, "product_category": 65},
  "templates": ["home", "product-list", "product-detail", "case-list", "case-detail", "article-detail", "page"],
  "nav": [{"title": "首页", "url": "/", "children": []}],
  "languages": [{"code": "zh-cn", "url": "/"}, {"code": "en", "url": "/en/"}],
  "assets": [{"role": "logo", "url": "…"}, {"role": "hero", "url": "…"}]
}
```

同时生成 `url-map.csv`（旧 URL → 新 URL/301），不要等上线前才补。

### 2.3 语言判定

- 只保留 `primary_lang` 的页面树进入本期；
- 其它语言只记录入口与量级，标记“另建站点”，**不抓内容、不建菜单、不混入主站**。

---

## 3. R2：主题匹配（规则 1）

### 3.1 候选与打分

从 `GET /system/catalog` 的 `themes` 取 3~5 个，按 1~5 分打分：

| 维度 | 看什么 |
|---|---|
| 行业气质 | 制造/科技/文化/消费，是否接近 |
| 主色接近度 | 参考站主色与主题 `--color-brand` 的距离 |
| hero 变体 | `split` / `center` / `overlay` / `banner` 哪个更像 |
| nav 密度 | 一级 5±2 项是否放得下 |
| 区块密度 | `sections` 是 normal / airy / compact |
| 字体/圆角 | 衬线/无衬线、直角/大圆角 |
| 移动端 | 导航折叠、卡片单列是否自然 |
| 区块覆盖 | 参考站 section 能否用现有 44 种覆盖；纯 WebGL/3D 段落用 `raw-3d`（手写 three.js），整屏视觉稿用 `raw-html` |

### 3.2 只试装首页

每个候选只做：

- `nav` + `hero` + `image-text`/`feature-grid` + `case-list` 四段；
- 统一用参考站同一批图，排除素材干扰；
- 截图对比，记录在 `theme-fit.md`：

```markdown
| 主题 | 行业 | 主色 | hero | 密度 | 总分 | 结论 |
|---|---|---:|---:|---:|---:|---|
| glacier | 5 | 4 | split | normal | 18 | 选用 |
| ocean | 4 | 3 | split | normal | 15 | 备选 |
| atlas | 3 | 2 | center | compact | 11 | 放弃 |
```

### 3.3 关键坑：主题会重排区块

`layout_key=default` 表示**跟随主题**，前台会按主题的 `order` 重排根区块。仿站要保留参考站顺序时：

- 站点或页面用显式骨架（如 `full-width`），或在蓝图里设置 `layout_key` 非 `default`；
- 否则 hero/carousel 可能被主题排到页面后面，出现“首屏不见了”。

### 3.4 主题只做 70%

主题覆盖 tokens + 少量组件；参考站的特殊间距、卡片比例、页脚列数用 `site_css` 补。不要复制对方 CSS 文件。

---

## 4. R3：主导航定稿（并行前置门）

先出 `nav.json`，再动页面：

- 一级 5±2 项；首页第一；联系最后或右上 CTA；
- 二级最多一层；父项 `#` 占位；
- 频道页 `/products` `/cases` `/news` 可作为一级；
- 详情页 `/c/{slug}` 不进导航；
- 多级产品树：导航只放一级/二级，三级用 `/category/{slug}` 的侧栏/筛选，不塞进 nav；
- 页脚分组：客户类型/产品/新闻/案例/联系。
- **内容页要有独立 URL**：FAQ 全量放 `/p/faq`（首页只留 3 问 +「查看全部 N 个问题」），并加 `FAQPage` 结构化数据；
  没有获授权客户案例的站，做 `/scenes` 使用场景页或 `/sample` 示例页，页面写明"场景示例"，不编客户名与数字；
  没有更新排期就不要建空 `/news`。
- **新增导航项先读实际 `sortid`**：现网常是 `0..N`，按 55 写会排到最后；先读相邻项，再重排。

确认项：一级顺序、CTA、语言入口、页脚分组、旧 URL 映射、内容页 URL。**导航未确认，不进入页面复刻**。

---

## 5. R4：并行复刻（规则 2）

### 5.1 拆包

| 包 | 负责 | 典型产物 |
|---|---|---|
| A 首页 | hero、证据、能力、案例、新闻、CTA | `home.json` + 首页截图 |
| B 产品 | 产品频道、分类页、产品详情模板 | `products.json` + 列表/详情截图 |
| C 案例/新闻 | 两个频道 + 详情模板 | `cases-news.json` + 截图 |
| D 内页 | 关于、联系、客户类型、解决方案 | `pages.json` + 截图 |
| E 全局 | nav/footer/CSS/移动端 | `global.css` + 全站截图 |

### 5.2 约束

- 每个子代理先做 **1 个代表页**，合并确认后再铺量；
- `block_key` 用前缀分包：`home-*`、`prod-*`、`case-*`、`page-*`，避免跨包冲突；
- 页面 slug、菜单、URL 由主代理统一分配，子代理不自行改导航；
- 子代理只输出 JSON + 截图 + 问题清单，不直接改库；主代理用蓝图统一合并；
- 合并顺序：导航 → 首页 → 频道/模板 → 内页 → CSS；
- 每包完成即跑 `health` + 前台 200 + 截图，不等到最后。

### 5.3 内容采样门（10 条）

每个频道先采 10 条：

- 字段：title/slug/summary/cover/body/category/date；
- `contents/import` 导入 10 条，检查封面可加载、摘要 ≤255、分类正确、列表/详情 200；
- 客户/主代理确认后，再全量抓取；
- 全量分批 20 条/批，逐批 `failed=0`；最后核对总数与 sitemap 模式计数。

采样能提前暴露 80% 的解析问题：标题后缀、摘要超长、封面为空、分类层级、正文标签。

---

## 6. R5：多语言（规则 3）

- 一个 `站点` 只承载一个主语言；
- `default_lang` 只是默认标记，不代表同站多语言内容；
- 其它语言另建站点：`{code}-en`、`{code}-jp`，独立 domain 或 path；
- 内容、菜单、SEO、域名独立；媒体可复制，但不要共用同一批内容记录；
- 语言切换器只链接到对应站点，不在同站切内容；
- 先交付主语言，其它语言按“新站”重新走 R0~R5，不把主语言内容当翻译直接复制。
- **例外（2026-12-08）**：客户只要求访客能切换语言看、不要求各语种被收录时，可开站点 `extra.translate`
  （translate.js 前端整页翻译，详见 SKILL §8.5）；它不改库、不产生独立语种 URL，搜索引擎仍收录原文，
  所以**不能替代**上面的独立语种站点方案。

---

## 7. R6：上线

1. **301**：用 `url-map.csv` 生成 Nginx `map`；旧 `.html` → 新 `/p`、`/c`、`/category`、`/products`。
2. **镜像图片**：封面/首屏/关键图先下载再 `upload`，正文图逐步替换；不要长期 hotlink 参考站 CDN。
3. **关 debug**：生产关闭 ThinkPHP trace。
4. **缓存**：`PageCache` 必须跳过 `css/`、`js/`、feed、sitemap；CSS/JS URL 带版本号。
5. **验收**：移动端 360/390、核心页 200、sitemap/rss 200、`health` ≥90。
6. **交付**：`clone-brief.json`、`reference-audit.json`、`theme-fit.md`、`nav.json`、`url-map.csv`、`blueprint.json`、`contents.json`、`redirects.conf`、`qa.md`。

---

## 8. 本次踩坑总结

1. **先定模板再抓全量**：产品/案例/新闻详情各 1 个样本，确认解析器，再批量。
2. **分类是树**：列表/区块按 `category_id` 过滤时必须含后代，否则顶级分类空。
3. **主题会重排区块**：`layout_key=default` 跟随主题 order；仿站保顺序用显式骨架。
4. **页面缓存会缓存 CSS/JS**：非 HTML 路由必须跳过，否则浏览器拒绝解析。
5. **PNG/WebP 不要强制转 JPEG**：透明 Logo/图标/二维码会白底。
6. **参考站 CDN 会防盗链/改版**：封面和关键图必须镜像。
7. **旧 URL 是交付物**：先出 `url-map.csv`，不要等上线前集中返工。
8. **自建单进程服务**：并发抓取/截图会超时；验收低并发，生产上 Nginx（或常驻 worker）。
9. **采样 10 条**能提前发现标题后缀、摘要超长、封面空、分类错、正文标签问题。
10. **子代理并行要分包 + 前缀**：不要多个代理同时改同一页/同一 `block_key`。
11. **二级菜单"看得到、点不到"**：一级项窄、面板与它有间距时，鼠标斜穿会先离开 `li`，`:hover` 当帧断开、面板消失。判据不是"面板能打开"，而是"真实鼠标路径能走到子项并点击跳转"（`locator.click()` 会自动命中，掩盖断链；要 `page.mouse.move` 分多步走过去）。修法二选一：**推荐点击展开**（`li.is-open` 控制显隐，外点 / Esc / 焦点移出关闭）；保留 hover 就在 `li` 自身加透明桥接（不要加在子菜单上）。
12. **面板底板透明**：把背景放到 `.site-nav__sub::before` 并给负 `z-index`，实机只剩文字、首屏大字透出来。底色必须落在 `.site-nav__sub` 本身，判据是 `backgroundColor` 不透明（alpha = 1）。
13. **二级菜单子项被一级样式撑高**：站点 CSS 写 `.site-nav__links a { min-height:74px; padding:0 }` 会连带命中 `.site-nav__sub a`，实测面板 244px、每项 74px。判据：子项 `height` > 56px 即异常；修法 `.site-nav__links .site-nav__sub a { min-height:0; padding:8px 10px; border-bottom:0 }`（实测 244→144px、74→41px）。
14. **下拉浅底浅字**：主题把面板背景写死白色、站点又把导航链接文字设成浅色，同特异性下站点 CSS 后加载胜出，变成浅底浅字。判据：面板 `backgroundColor` 与子项 `color` 对比 ≥ 4.5:1；面板底色跟 `var(--color-bg)`，子项规则加 `.site-nav__links` 前缀提高特异性。
15. **联系方式只改一处页脚仍旧**：站点字段（Meta/JSON-LD 用）、`contact-form`/`footer-links` 区块、页脚菜单（`footer` 位置）三处都会显示联系方式。改电话/邮箱/地址必须三处同改，改完逐站抓页面复核座机/手机/邮箱/地址四项齐全。
16. **首页 FAQ 与独立 FAQ 页互相抢词**：不要把全量问答复制到首页再建 `/p/faq`；首页留 3 个高频问题 +「查看全部 N 个问题」，全量放独立页，`FAQPage` 只标独立页上那几条问答。

---

## 9. 仿站验收清单

- [ ] `clone-brief.json` 授权/主语言/URL 策略明确
- [ ] `reference-audit.json` 模板与 URL 模式统计完成
- [ ] `theme-fit.md` 有 3~5 个候选打分与截图
- [ ] `nav.json` 已确认，一级 5±2、二级 ≤1 层
- [ ] 每个频道 10 条采样通过
- [ ] 页面/区块/内容数量与 sitemap 模式对得上
- [ ] 全站 200，`health` ≥90
- [ ] 移动端 360/390 不横向滚动
- [ ] 旧 URL 301 映射完整
- [ ] 图片已镜像，debug 已关
- [ ] 有二级菜单的站：真实鼠标路径能打开、走进子项、点击跳转；面板实底；子项高度 36~48px；文字对比 ≥ 4.5:1
- [ ] 联系方式三处（站点字段 / 区块 / 页脚菜单）一致，页面抓取四项齐全
- [ ] FAQ / 场景页有独立 URL；结构化数据只标本页问答，不标首页摘要
