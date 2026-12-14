---
name: siteweb-builder
version: "1.8.0"
display_name: "艺个站 · AI 建站与装修"
display_name_en: "Yigsite · AI Site Builder"
description: 用站点 API（/api）完成单站点官网从需求确认、页面布局、区块编排、内容上传、CSS 设计、动效配置到发布与巡检的全流程。触发词：建站、做官网、改官网、装修网站、站点管理、页面布局、区块、加动效、上传内容、网站菜单、CSS 设计、发布网站、站点巡检、截图改站、按图改站、页面截图、设计稿还原、照图修改、仿站、siteweb、AI 建站。
description_zh: "用站点 API 完成单站点官网从需求确认、页面布局、内容上传、CSS 设计到发布与巡检的全流程，支持仿站、截图改站与动效配置。触发词：建站、做官网、改官网、站点管理、页面布局、上传内容、发布网站、站点巡检、截图改站、按图改站、仿站、siteweb、AI 建站。"
description_en: "Build and maintain a single-site website through the Siteweb API: requirement intake, navigation, page layout, content upload, CSS/JS design, motion, publishing, and ongoing QA. Supports site cloning and screenshot-driven edits."
author: "Yigsite"
examples_zh:
  - "帮我把首页首屏标题改成「每周三烘一次，周四送到你家」，副标题缩短一点"
  - "给功能网格加淡入上浮的动效，时长 900，子项错峰 120"
  - "写一篇烘焙笔记，下周一早上 9 点自动发布"
examples_en:
  - "Change the homepage hero title and shorten the subtitle"
  - "Add a fade-up motion to the feature grid, 900ms, 120ms stagger"
  - "Write a roasting note and schedule it for next Monday 9am"
user-invocable: true
---

# 艺个站 AI 建站与装修（站点 API 技能说明书）

> 适用对象：AI Agent / 建站实施人员。
> 本技能面向**单站点部署**（开源版 Yigsite）；接口路径与多站点结构一致，只是只管一个站。
> 目标：把"客户资料"变成"可上线、可维护、可巡检"的站点，而不是只生成几个页面。
> 唯一写入口：`/api`（JWT）；唯一事实源：`GET /api/system/catalog` 与站点上下文 `GET /sites/{site}/context`。

---

## 0. 先判断任务档位

| 档位 | 典型请求 | 先读 | 主要动作 |
|---|---|---|---|
| A 新建站 | "给 XX 公司做个官网" | 本文 §2~§9 + `references/blueprint-schema.md` | brief → 蓝图 → apply → 发布 |
| B 改造站 | "首页不好看 / 加一个产品频道" | `GET /sites/{site}/context` + §6 | 改布局 / 补区块 / 补内容 |
| C 内容更新 | "发一篇新闻 / 换案例图" | §7 | 上传 → 内容 CRUD / 导入 → 发布 |
| D 只改样式 | "主色改成绿色 / 页面太挤" | §8 + `GET /system/design-tokens` | CSS 片段 / 主题 |
| E 运维排障 | "页面没更新 / 打不开" | §9~§13 | 巡检 → 缓存 → 定时 → 回滚 |
| F 仿站 | "照这个链接做全站" | 本文 §17 + `references/clone-playbook.md` | 审计 → 主题匹配 → 导航定稿 → 并行复刻（10 条采样）→ 全量 → 301 |

**不要跳档**：新建站不要直接从"写页面"开始；改造站不要先改 CSS 再找结构问题。

### 0.1 任务路由（先看这一行）

| 你要做什么 | 直接去 | 不要先做 |
|---|---|---|
| 新建/重做整站 | §2 → §3 → §4 → §5 → §6 → §7 → §8 → §9 | 不要先写 CSS/JS |
| 只改一个页面/区块 | `GET /pages/{id}/layout` + §6.5/§6.6 | 不要重建整站 |
| 客户发截图要求改页面 | §18 + `references/screenshot-to-change-sop.md` | 不要先改 CSS |
| 只改主色/间距/字体 | §8 + `GET /system/design-tokens` | 不要改主题文件 |
| 加 tab/轮播/滚动/埋点 | §8.4 + `/sites/{site}/js` | 不要把整段第三方库塞进来 |
| 只是内容更新 | §7 + `contents/import` | 不要动页面结构 |
| 给区块加/改动效 | §6.8 + `references/api-reference.md` §5.1 | 不要写自定义 CSS 动画 |
| 定时发文 / 排期到点上线 | §7.5 + `references/operations-runbook.md` §3 | 不要用 `status=0` 再人工改 |
| GEO（让 AI 搜索能引用本站） | `references/content-playbook.md` §4.1 | 不要写无出处的数字 |
| 看不到建站接口 | §1 菜单导入命令 | 不要以为接口没写 |
| 仿站/照链接做 | §17 + `references/clone-playbook.md` | 不要先抓全量 |
| 页面打不开/没更新 | §10 巡检 + §13 排障 | 不要先删缓存了事 |

**读法**：新建站按顺序读；改造/运维只读对应段；仿站先读 `clone-playbook.md`，再回本文查接口。
**开工前先确认边界**：做不到什么、谁负责什么，见 `references/boundaries.md` —— 能省掉大量预期偏差。

---

## 1. 硬前提（每次开工先确认）

| 项 | 值 |
|---|---|
| API 根 | 由平台方提供，形如 `https://your-domain/api`；本文写作 `$GT_API_BASE` |
| 登录 | `POST /auth/login`，body `{"username","password"}`（账号由平台方开通） |
| 令牌 | 响应 `data.token`；请求头 `Authorization: Bearer <token>`。**有效期 2 小时，每个任务登录一次即可；不要调 `POST /auth/refresh`** —— 它会立即作废当前 token，多进程共用一个 token 会互相踢下线 |
| 信封 | `{"status":"200","msg":"…","data":…}`；**成功看 `status==="200"`**，业务失败是 `201` |
| 令牌错误 | `101` 过期 / `102` 失效或已注销；重新登录 |
| 站点定位 | 路径里的 `{site}` 可传主键（`7`）或 `code`（`demo`） |
| 主键 | 页面/区块/内容/分类/菜单/CSS/JS 的 `id` 都是数字自增 |
| slug | 只允许 `[a-z0-9][a-z0-9_-]*`；中文标题要先转拼音/英文，**不能**直接当 slug |
| 分页 | `page` 从 1 开始，`limit` 最大 100 |
| 时区 | `Asia/Shanghai`；`publish_at` 用 `Y-m-d H:i:s` 或 `Y-m-d` |

**三条开工纪律**：

1. **先读后写**：先 `GET /system/health` → `GET /system/catalog` → `GET /sites/{site}/context`，再动任何写接口。
2. **先干跑后落库**：蓝图 `dry_run=1`、导入 `dry_run=1`、布局先在响应里核对，再正式提交。
3. **一次只改一个站**：所有写接口都带 `{site}` 或资源 `id`，不要跨站拼数据。

> **接口清单以 `GET /system/openapi` 为准**（OpenAPI 3.1，可直接被工具消费）；
> 人类可读的端点表见 `references/api-reference.md`。

---

## 2. 阶段 A：需求确认（G0）

目标：把"客户想要一个官网"变成**可验收的建站任务书**。客户答不上来的，用默认值并标注"待确认"，不要编。

### 2.1 必问的 13 个问题

| # | 问题 | 用途 | 客户不答时的默认 |
|---|---|---|---|
| 1 | 业务一句话是什么？ | 首页首屏与 SEO | 用客户文档里的公司简介首段 |
| 2 | 目标客户是谁？ | 语气、案例选择 | 按行业通用画像 |
| 3 | 希望访客做什么？ | CTA / 表单 / 电话 | 留资 + 电话 |
| 4 | 现有域名与备案？ | `site_domain`、`icp` | 暂不绑定，上线前补 |
| 5 | 有没有 Logo / 品牌色 / 字体？ | 主题与 tokens | 用主题默认 + 中性色 |
| 6 | 有哪些产品/服务？ | 产品页与菜单 | 从文档抽取，缺的标待补 |
| 7 | 有哪些案例/客户？ | 案例页与信任背书 | 只放有授权的，宁缺毋滥 |
| 8 | 有没有新闻/活动/资料？ | 频道页 | 先建空频道，后续补 |
| 9 | 联系方式、地址、地图？ | 联系页/页脚 | 用文档里的，缺的标待补 |
| 10 | 需要几种语言？ | 主语言 + 是否另建站点 | 只做 `zh-cn`；其它语言另建 `{code}-en` 站点；只要访客切换展示可开 `extra.translate`（见 §8.5） |
| 11 | 有没有合规/行业限制？ | 文案与资质 | 医疗/金融/教育必须人工复核 |
| 12 | 什么时候上线？ | 分批策略 | 先上核心 5 页，其余迭代 |
| 13 | 有哪些交互/动效要复刻？ | JS 片段清单 | 先做导航/表单/滚动显隐，复杂动效后补；**区块级动效**用预设绑定，见 §6.8 |

### 2.2 输出 `site-brief.json`

```json
{
  "client": {"name": "…", "industry": "…", "one_liner": "…"},
  "goals": ["获客", "展示案例"],
  "audience": ["…"],
  "conversion": {"primary": "表单", "secondary": "电话"},
  "domain": {"primary": "", "icp": ""},
  "brand": {"logo": "", "colors": [], "tone": "专业/克制"},
  "languages": ["zh-cn"],
  "interactions": ["移动端导航", "表单校验", "滚动显隐"],
  "deadline": "2026-12-20",
  "must_have": ["首页", "产品", "案例", "关于", "联系"],
  "nice_to_have": ["新闻", "资料下载"],
  "open_questions": ["案例客户名是否可公开"]
}
```

**G0 通过条件**：`must_have` 页面清单、转化目标、域名状态、素材缺口四项明确；`open_questions` 不超过 5 条且不阻塞首页。

---

## 3. 阶段 B：客户文档分析

输入可能是：公司介绍 PPT、产品手册 PDF、旧网站、微信聊天记录、Excel 产品表、案例图片。

### 3.1 只抽"可引用的事实"

每条事实都要带**来源**与**置信度**：

```json
{
  "fact": "公司成立于 2012 年，服务 300+ 制造业客户",
  "source": "公司介绍.pdf 第 3 页",
  "confidence": 0.9,
  "usable_in": ["about", "home-stats"]
}
```

| 类别 | 抽取内容 | 去向 |
|---|---|---|
| 品牌 | 名称、slogan、Logo、主色、语气 | `site` + 主题 + 首页 hero |
| 业务 | 产品/服务、卖点、适用场景、价格 | 产品/服务页 + feature-grid |
| 证据 | 客户数、年限、资质、专利、奖项 | stats / logo-wall / about |
| 案例 | 客户、行业、问题、方案、结果 | `site_content type=1` |
| 新闻 | 时间、标题、来源、正文 | `type=2` |
| 团队 | 姓名、职位、照片、简介 | `type=9` 或 team 区块 |
| 联系 | 电话、邮箱、地址、地图坐标 | `site` + contact-form/map |
| 交互 | tab、轮播、滚动显隐、表单校验、埋点 | 站点 JS 片段（§8.4） |
| 合规 | 备案、隐私政策、授权书 | `icp` + 单页 |

### 3.2 事实分级

- **A 级（可直接上线）**：文档原文 + 有出处 + 不夸大。
- **B 级（可改写但要标注）**：文档有但表述夸张，改成可验证的说法。
- **C 级（不能上线）**：无出处、客户名未授权、绝对化用语（"第一/唯一/100%"）、医疗功效承诺。

**红线**：不要为了让页面"看起来丰满"而编造客户名、案例数字、资质、奖项。缺就留空或标"待补"。

### 3.3 缺口清单

输出 `gaps.md`：缺 Logo、缺案例图、缺团队照片、缺备案号、缺产品价格……每项写"影响哪个页面 / 谁补 / 截止时间"。

---

## 4. 阶段 C：资料分拆

把事实拆成五张清单，**先清单后 API**。

### 4.1 页面清单（`pages`）

核心 5 页（没有特殊理由必须建）：

| 页面 | slug | 作用 | 必备区块 |
|---|---|---|---|
| 首页 | `home` | 3 秒说清"你是谁/能做什么/为什么信你" | nav + hero + 证据 + 能力 + 案例 + CTA |
| 产品/服务 | `products` 或 `services` | 按场景分产品 | 频道页外壳 + 产品内容 |
| 案例 | `cases` | 信任背书 | 频道页外壳 + 案例内容 |
| 关于 | `about` | 公司/团队/历程 | rich-text + stats + timeline/team |
| 联系 | `contact` | 转化 | contact-form + map + 联系方式 |

可选频道：`news`、`events`、`downloads`、`jobs`、`team`、`notices`（类型编号见 catalog 的 `content_types`）。

### 4.2 内容清单（`contents`）

| 类型 | `type` | 频道 | 必备字段 |
|---|---|---|---|
| 案例 | 1 | `/cases` | title/slug/summary/cover/client/result/body |
| 新闻 | 2 | `/news` | title/slug/summary/cover/source/author/publish_at/body |
| 单页 | 3 | 无 | title/slug/body |
| 产品 | 4 | `/products` | title/slug/summary/cover/body |
| 服务 | 5 | `/services` | 同上 |
| 活动 | 6 | `/events` | 同上 + publish_at |
| 资料 | 7 | `/downloads` | 同上 + 下载链接 |
| 招聘 | 8 | `/jobs` | 同上 |
| 团队 | 9 | `/team` | 同上 |
| 公告 | 10 | `/notices` | 同上 |

### 4.3 媒体清单（`media`）

- 命名：`{页面}-{区块}-{序号}.{ext}`，例如 `home-hero-01.jpg`。
- 尺寸：首屏 ≥ 1600×900；卡片 800×600；Logo 透明 PNG/SVG；团队 600×600。
- 先 `POST /upload/image?site={code}` 上传，拿回 `/uploads/site/{code}/...`，再把 URL 写进蓝图/内容。
- 不要外链客户没授权的图片；不要用带水印的竞品图。

### 4.4 菜单清单（`menus`）

见 §5。

### 4.5 品牌 / CSS / JS 清单（`css` / `js`）

- CSS：主色、辅色、背景色、文字色、圆角、间距、字体；先映射 `tokens.css` 变量（`GET /system/design-tokens`），再决定是否写站点级 CSS。
- JS：每条写清 `title`、`page_slug`（空=全站；或 category/detail/search）、`block_key`、触发时机（DOMContentLoaded / click / scroll）、依赖库；先列交互清单，不先写代码。
- 不把参考站整段第三方库/统计脚本直接搬进来；先确认授权、体积、隐私合规。

---

## 5. 阶段 D：网站菜单

### 5.1 结构原则

- 一级菜单 **5±2** 项；超过 7 项合并为二级或移到页脚。
- 首页永远第一项；"联系"放最后或右上 CTA。
- 页脚放：关于/隐私/备案/联系方式，不重复主航全部项。
- 频道页（`/cases`、`/news`、`/products`）可直接作为一级项；详情页 `/c/{slug}` 不进导航。
- 二级菜单最多一层；父项可以用 `#` 占位（前台不跳转，仅展开）。
- 内容页要有独立 URL：FAQ 全量放 `/p/faq`（首页只留 3 问 +「查看全部」），没有获授权案例的站做 `/scenes` 场景页，没有更新排期就不建空 `/news`。
- 新增导航项先读实际 `sortid`（现网常是 `0..N`），别按 55 猜——会排到最末。
- **有二级菜单就是必检项**：上线前按 §5.5 逐条过，不是"看一眼截图"。

### 5.2 菜单 JSON

```json
{
  "header": [
    {"title": "首页", "url": "/"},
    {"title": "产品", "url": "/products", "children": [
      {"title": "按行业", "url": "/products?category=industry"}
    ]},
    {"title": "案例", "url": "/cases"},
    {"title": "关于", "url": "/p/about"},
    {"title": "联系", "url": "/p/contact"}
  ],
  "footer": [
    {"title": "关于", "url": "/p/about"},
    {"title": "案例", "url": "/cases"},
    {"title": "备案", "url": "https://beian.miit.gov.cn/", "target": "_blank"}
  ]
}
```

写入：`PUT /sites/{site}/menus`。语义是**传了哪个位置就整体替换哪个位置**；只传 `header` 时 `footer` 不动。

### 5.3 链接写法

| 写法 | 用途 |
|---|---|
| `/` | 首页 |
| `/p/about` | 普通页面 |
| `/cases`、`/news`、`/products` | 频道页 |
| `/c/{slug}` | 内容详情 |
| `/#pricing` | 回首页锚点（仅首页命中） |
| `https://…` | 外链 |
| `mailto:` / `tel:` | 邮件/电话 |
| `#` | 二级父项占位（不跳转） |

**禁止**：`javascript:`、`data:`、`vbscript:`；空 `url`；指向不存在页面的 `/p/xxx`（巡检会报 `MENU_PAGE_MISSING`）。

### 5.4 频道页外壳

频道页（`/events`、`/products`…）是虚拟路由，没有页面记录。想给它配自己的页头/页脚/侧栏：
在「页面管理」建一个 **slug 等于频道名** 的页面（如 `events`），用布局接口给它配 header/footer；`/events` 会用它。
详情页按所属频道取外壳（案例→`cases` 页、新闻→`news` 页）。

**频道页顶部横幅（Banner）**（2026-12-03）：同一个 slug 页面的 `banner` 区才是频道 Banner 的入口 ——
把 `hero`（或任意区块）放到 `banner` 区，`/events` 顶部就用它**替代系统自动生成的频道标题条**；
没放区块时仍是自动标题条（文案来自 `站点频道配置` 的频道标题）。
详情页复用所属频道的 `banner` 区块，渲染在文章标题区**之上**（不替代标题与发布时间）。
⚠ 只想改横幅文案/配图时不要动 `main` 区：频道页的 `main` 是内容列表片段，放的区块不会显示在列表页顶部。

**全站/分类通用横幅**（2026-12-03 三层继承）：不必给每个频道建外壳页。把某一页的 `default_scope`
设为 `site`（全站默认）或 `channel`（所有频道列表页默认），在该页 `banner` 区放一次，
所有没自己配 banner 的页面自动继承；详情页可另设 `detail` 默认页，普通页面可设 `page` 默认页。
某页不要继承时在它的 `inherit_off` 里加 `banner`（后台编排面板点「不继承上级」）。

### 5.5 二级菜单上线必检（有则必做）

只要导航存在二级菜单，上线前必须走一遍"真实鼠标路径"，不能只看 DOM 里有没有、也不能只截一张打开状态的图。

| # | 检查 | 通过判据 |
|---|---|---|
| 1 | 打开 | 点击一级项（设计为 hover 的先 hover 再点）后面板出现，`display` 不是 `none` |
| 2 | 实底 | 面板 `getComputedStyle().backgroundColor` alpha = 1；首屏标题/按钮不透出；底色不能挂在 `::before` 的负 `z-index` 上 |
| 3 | 真实路径 | 用 `page.mouse.move` 分 10+ 步从一级项走到第一个子项，每步查一次 `display`，全程保持展开（`locator.click()` 会自动命中，掩盖 hover 断链） |
| 4 | 子项可点 | 点第一个子项，URL 变为目标页且 HTTP 200 |
| 5 | 关闭 | 再点一级项 / 点面板外 / 按 Esc 都能关；Tab 能进子项，Esc 后不残留 |
| 6 | 移动端 | 390 宽打开汉堡，点二级项可见、可点、能跳转 |
| 7 | 排序与宽度 | 1440/1280/1024 下按预期顺序、不换行、不溢出 |
| 8 | 子项高度与配色 | 子项 `height` 36~48px（不是一级菜单的 74px）；文字与面板对比 ≥ 4.5:1 |

**常见根因**：一级项窄、面板与它有间隙，鼠标斜穿先离开 `li`，`:hover` 当帧断开 → 改"点击展开"（`li.is-open`，外点 / Esc / 焦点移出关闭），或在 `li` 自身加透明桥接。
站点 CSS 的 `.site-nav__links a { min-height:74px }` 会连带命中 `.site-nav__sub a`，用 `.site-nav__links .site-nav__sub a { min-height:0; padding:8px 10px }` 复位。

---

## 6. 阶段 E：页面布局

### 6.1 先选主题与骨架

- 主题决定：配色、骨架默认值、hero/nav/sections/width 变体、main 区块排序预设。
- 骨架决定：渲染哪些区域。`layout_key=default` = **跟随主题**。
- 可选项：`GET /system/catalog` 的 `themes[].key` 与 `layouts[].key`。
- 新建站建议：`theme_code` 选一个与行业气质接近的（SaaS→nova/azure；制造→atlas/graphite；文化→paper/sand），`layout_key` 先用 `default`。
- **仿站**：先按 `references/clone-playbook.md` 做 3~5 个主题候选打分；要保留参考站区块顺序时，`layout_key` 用 `full-width` 等显式骨架，避免主题 order 重排。

### 6.2 六个区域

| 区域 | 放什么 | 不该放什么 |
|---|---|---|
| `header` | nav、banner-bar | 大段正文、轮播 |
| `banner` | 频道/列表页顶部横幅（hero 等），替代自动标题条；普通页面渲染在主区之前 | 列表本体（频道页 main 才是列表） |
| `main` | hero、feature-grid、案例、价格、FAQ、CTA | nav、copyright |
| `aside-left` / `aside-right` | 目录（toc）、快捷入口、联系卡片 | 首屏 hero |
| `footer` | footer-links、copyright、float-contact | 主内容 |

骨架不渲染的区域（如 `landing` 只有 main）放了区块不会显示，但会保留；巡检/面板会提示。
`banner` 跟随 `main` 的骨架能力（能渲染主区就渲染 banner），不需要单独换骨架。

**默认继承（2026-12-03）**：`header` / `banner` / `footer` 在页面没配时，自动继承
「本页用途默认页 → 站点默认页」（站点默认未设 = 首页）。做"全站统一横幅/页脚"时**不要逐页复制**：
把某一页的 `default_scope` 设为 `site`（全站）/ `channel`（频道列表）/ `detail`（详情页）/ `page`（普通页面），
它没空区域的设置就会成为对应页面的默认。个别页面要不同：直接在该页放区块（页面级优先），
或在该页 `inherit_off` 里列出区域（如 `["banner"]`）显式关闭继承。每站每种用途只设一页。

### 6.3 区块选择矩阵（按目标，不按喜好）

| 页面目标 | 首选区块 | 备选 |
|---|---|---|
| 3 秒说清价值 | `hero` | `banner-bar` + `rich-text` |
| 建立信任 | `stats`、`logo-wall`、`testimonials` | `case-list` |
| 解释能力 | `feature-grid`、`bento`、`image-text`、`module-tabs` | `steps` |
| 讲清产品 | `spec-table`、`comparison-table`、`pricing`、`pricing-toggle` | `download` |
| 展示案例 | `case-list`、`gallery`、`carousel`、`before-after` | `content-list` |
| 促转化 | `cta`、`contact-form`、`float-contact`、`map` | `banner-bar` |
| 内容/SEO | `rich-text`、`faq`、`accordion`、`toc`、`news-list` | `content-list` |
| 叙事/活动 | `sticky-story`、`timeline`、`countdown`、`marquee-text` | `carousel` |

完整 43 种区块的字段见 `references/block-catalog.md`；不确定时先 `POST /blocks/validate` 干跑。

### 6.4 推荐首页序列（可直接抄）

```json
[
  {"block_type":"nav","region":"header","config":{"cta_text":"预约演示","cta_url":"/p/contact"}},
  {"block_type":"hero","region":"main","config":{"eyebrow":"…","title":"…","subtitle":"…","image":"/uploads/…","ctas":[{"text":"预约演示","url":"/p/contact","style":"primary"}]}},
  {"block_type":"logo-wall","region":"main","config":{"title":"服务过的客户"}},
  {"block_type":"stats","region":"main","config":{"items":[{"value":"300+","label":"服务客户"},{"value":"12年","label":"行业经验"}]}},
  {"block_type":"feature-grid","region":"main","config":{"title":"我们能做什么","items":[…]}},
  {"block_type":"case-list","region":"main","config":{"title":"客户案例","limit":3}},
  {"block_type":"testimonials","region":"main","config":{"title":"客户怎么说","items":[…]}},
  {"block_type":"cta","region":"main","config":{"title":"准备好开始了吗？","button":{"text":"联系我们","url":"/p/contact"}}},
  {"block_type":"footer-links","region":"footer","config":{…}},
  {"block_type":"copyright","region":"footer","config":{}}
]
```

### 6.5 两种写法

**推荐：整站蓝图** `POST /sites/apply`（一次建站/改站，幂等）。见 `references/blueprint-schema.md`。

**局部：页面布局** `PUT /pages/{id}/layout`：

```json
{
  "items": [
    {"block_id": 12, "region": "main", "parent_id": 0},
    {"block_id": 0, "temp_id": "grid1", "node_type": "layout", "layout_type": "grid", "cols": 2, "region": "main", "parent_id": 0, "title": "两栏"},
    {"block_id": 13, "region": "main", "parent_id": "new:grid1"}
  ],
  "removed": []
}
```

规则：
- `items` 是**页面上的前序**；服务端按 `(region, parent_id)` 重排 `sortid=10,20,30…`。
- 未出现在 `items`/`removed` 的放置原样保留（切骨架不会清空）。
- 新建布局容器用 `block_id=0 + temp_id`，子节点用 `parent_id="new:{temp_id}"`。
- 子节点必须与父节点同 `region`；不能把容器拖进自己的子树。
- 空容器前台不输出，允许"先插布局再放内容"。

### 6.6 新增单个区块

`POST /pages/{id}/blocks`：

```json
{"block_type":"feature-grid","block_key":"feature-home","title":"能力","region":"main",
 "config":{"title":"我们能做什么","items":[{"title":"交付快","desc":"两周上线"}]}}
```

- `block_key` 同一站点唯一（CSS 区块作用域依赖它）；不传会自动生成，但**建议显式写**。
- `sortid` 不传自动追加到本区域末尾。
- `config` 会按区块契约校验必填项；未知键保留但返回 `warnings`。
- 需要动效时在 `config` 里加 `motion`（如 `"motion":"fade-up"`），见 §6.8。

### 6.7 布局常见错误

| 现象 | 原因 | 处理 |
|---|---|---|
| 区块保存了但前台不显示 | 区域不在骨架能力内 / 未放置到页面 / `status=0` | `GET /pages/{id}/layout` 看 `hidden_regions`；换骨架或换区域 |
| 报"父子区块必须位于同一区域" | 子节点 region 与父不同 | 改子节点 region |
| 报"不支持的区块区域" | region 不在这 6 个值 | 用 `header/banner/main/aside-left/aside-right/footer` |
| 报"未知区块类型" | `block_type` 拼错 | `GET /system/catalog` 查 `block_types` |
| 页面整页 500 | 蓝图写了不存在的模板类型（正常会被 fail-closed 跳过） | 巡检 `BLOCK_TYPE_UNKNOWN` |

### 6.8 区块动效（可选绑定，2026-12-08）

给区块加入场/循环动效：写在区块 `config.motion` —— 简写 `"motion": "fade-up"`，或完整对象
`{"motion":{"preset":"fade-up","trigger":"scroll","duration":700}}`。

- 15 个预设分 4 组（基础 5 / 强调 6 / 群体 2 / 持续 2），清单与参数见
  `references/api-reference.md` §5.1，接口读 `GET /system/catalog` 的 `block_motions`；
- 常用搭配：首屏 hero → `fade-up` + `trigger=load`；卡片墙/步骤/图集 → `stagger-up`；
  通栏大图/视频 → `clip-up`（不改透明度）；只有一个主按钮或活动标签 → `pulse`；
- **一页最多 2~3 块有动效**，同一块不要再叠 `hero.reveal`，否则两套入场互相抢戏；
- 动效只是表现：不加动效、禁用 JS、`prefers-reduced-motion: reduce` 时内容都完整可读；
- 后台对应「区块管理 → 区块参数 → 动效」面板；**未知 preset 只会"不动"，不报错**，
  所以写完要验前台源码里的 `data-motion="…"`（验收见 `references/api-reference.md` §5.1）。

---

## 7. 阶段 F：内容上传

### 7.1 顺序

1. `POST /upload/image?site={code}` 上传封面/图集，拿 URL；
2. 需要分类先 `POST /sites/{site}/categories`；
3. 单条 `POST /sites/{site}/contents`，或批量 `POST /sites/{site}/contents/import`；
4. `POST /sites/{site}/publish`；
5. `GET /sites/{site}/health` 抽查（封面/摘要缺失会报 warning）。

> **仿站先采样**：每个频道先导 10 条，确认标题/摘要/封面/分类/正文都正确，再全量；不要一上来抓 300 条。

### 7.2 单条内容字段

```json
{
  "type": 1,
  "title": "某汽车零部件企业：交付周期缩短 40%",
  "slug": "auto-parts-delivery-40",
  "summary": "用一条可配置的订货链路，把报价到交付从 15 天压到 9 天。",
  "body": "<p>…</p>",
  "cover": "/uploads/site/demo/202612/xxx.jpg",
  "category_id": 12,
  "client": "某汽车零部件企业",
  "result": "交付周期缩短 40%",
  "rating": 5,
  "status": 1,
  "publish_at": "2026-12-20 10:00:00"
}
```

质量要求：
- `title` ≤ 150 字；`summary` ≤ 255 字，写"给谁/解决什么/结果"；
- `slug` 英文短横线，全站唯一（同站点内）；
- `body` 允许 HTML，但会被 `purify_html` 剥掉 script/iframe/事件属性；
- 案例必须有 `client` + `result`；新闻建议有 `source` + `author`；
- 没有封面就留空，巡检会报 `CONTENT_COVER`（warning，不阻断）。

### 7.3 批量导入（材料分拆后的主入口）

`POST /sites/{site}/contents/import`：

```json
{
  "dry_run": 1,
  "mode": "upsert",
  "categories": [
    {"name": "制造业", "slug": "manufacturing", "content_type": 1,
     "children": [{"name": "汽车", "slug": "auto"}]}
  ],
  "items": [
    {"type": 1, "title": "…", "slug": "…", "summary": "…", "body": "…",
     "category_slug": "auto", "cover": "/uploads/…", "client": "…", "result": "…"}
  ]
}
```

- `dry_run=1` 先看 `summary.created/updated/failed` 与每条 `results`；`failed` 必须为 0 再正式跑。
- `mode=upsert`：同 `slug` 更新；`mode=create`：已存在则跳过。
- 分类按 `slug` 命中，不存在则创建；内容用 `category_slug` 引用。
- 单条失败不影响其它条；看 `results[].msg` 定位。
- 导入不会删除"本次没提交"的旧内容。

### 7.4 内容列表与筛选

`GET /sites/{site}/contents?type=1&category_id=12&status=1&keyword=汽车&page=1&limit=20`
`due=pending` 看待发布，`due=published` 看已到点。

### 7.5 定时发文（排期到点自动上线）

- `status=1` + **未来** `publish_at` = 到点自动可见（前台按 `publish_at <= now` 过滤，**不需要**定时任务改状态）。
- **写**：新建/导入直接带 `publish_at`；改期用 `POST /contents/{id}/publish` body `{"publish_at":"2026-12-20 09:00:00"}`（PATCH 语义）。
- **看**：`GET /sites/{site}/schedule` → `pending`（未来）/ `published`（已到点）/ `drafts`；`GET /sites/{site}/contents?due=pending`。
- **触发**：`POST /sites/{site}/schedule/run` 只做「清整页缓存 + 回执近 1 小时到点项」，建议 cron 每 5 分钟；不挂也只是晚 ≤60 秒。
- **排期前先定内容日历**：日期 / 站点 / 类型 / 标题 / slug / 发布时刻 / 责任人；时刻取整点（如 09:00、16:00）。
- **到点验收**：`counts.pending` 归零 → 前台带 `?r=` 能看到 → `/c/{slug}` 200 → sitemap / RSS / llms.txt 同步含该条（GEO 一致性）。
- **不要**用 `status=0` 再人工改实现定时；`publish_at` **留空 = 立即可见**（不是"不定时"）。
- 完整 SOP（含批量工具链与排障表）：`references/operations-runbook.md` §3；GEO 侧配合见 `references/content-playbook.md` §4.1。

---

## 8. 阶段 G：CSS 与 JS 设计

### 8.1 四层，从下往上改

| 层 | 位置 | 什么时候改 |
|---|---|---|
| 1 设计变量 | `tokens.css` | 换主色/字号/圆角（**优先**） |
| 2 主题包 | `theme/{code}.css` | 整套换肤（只覆盖变量） |
| 3 站点/页面/区块 CSS | 站点 CSS 片段 | 单站/单页/单区块微调 |
| 4 区块内联变体 | 区块 `config` | 只用品语义变体，不写裸颜色 |

JS 不在 CSS 层级里：站点 JS 片段 按 `page_slug` 单独输出 `/Js/site`，用于交互补丁，见 §8.4。

### 8.2 推荐流程

1. `GET /system/design-tokens` 看现有变量（`--color-brand`、`--color-text`、`--space-*` 等）；
2. 能改变量就不写选择器；能写站点级就不改主题文件；
3. `POST /sites/{site}/css` 新建片段：
   - `page_slug` 空 = 全站；`page_slug=about` = 仅关于页；
   - `block_key` 非空 = 仅该区块（需同时给 `page_slug`，且区块在该页有放置）；
4. `POST /css/validate` 先验语法；
5. `GET /sites/{site}/css/compiled?page=about` 看拼出来的 CSS；
6. 保存后 `POST /sites/{site}/publish` 清缓存。

### 8.3 设计底线

- 正文对比度 ≥ 4.5:1；大标题 ≥ 3:1。
- 移动端 360px 不横向滚动；点击目标 ≥ 44×44。
- 不覆盖 `position: sticky` 祖先的 `transform`（会让吸顶失效）。
- 不写 `!important` 堆叠；优先改变量。
- 不把整页背景图塞进 CSS（走区块 `image`）。
- 主题文件编辑只用于紧急微调：`GET/PUT /system/theme-files/{file}`，保存前自动备份到 `主题文件自动备份（保存时生成）`。

### 8.4 JS 交互脚本（`site_js`）

CSS 负责“看起来像”，JS 负责“交互像”。站点的 JS 片段走 站点 JS 片段，与 CSS 同构：

| 动作 | 接口 |
|---|---|
| 列表 | `GET /sites/{site}/js?page_slug=&status=` |
| 新建 | `POST /sites/{site}/js` |
| 详情/修改/删除 | `GET/PUT/DELETE /js/{id}` |
| 编译预览 | `GET /sites/{site}/js/compiled?page=` |
| 结构校验 | `POST /js/validate`（只检查括号/字符串/注释，不执行） |

字段：`title`、`content`、`page_slug`（空=全站；也允许 `category`/`detail`/`search`）、`block_key`（只写进注释做定位，**不是** CSS `@scope` 那种隔离）、`status`、`sortid`。

- 前台地址：`/Js/site?page={slug}`，按 `sortid` 拼接，`application/javascript`；
- 保存后清缓存，`jsUrl()` 版本号随 `max(id)` 变化，浏览器不会用旧脚本；
- 适合复刻：tab、手风琴、滚动显隐、轮播补丁、埋点、表单增强；
- 不适合：把参考站整段第三方库/统计脚本原样搬进来；先确认授权与隐私合规；
- `validate` 会给 `document.write` / `eval` / `new Function` / `innerHTML=` / `localStorage`  warning，但不替代浏览器实测。

### 8.5 多语言显示（自动翻译）

客户只要“访客能切换语言看”，不要求各语种独立 URL / 被搜索引擎按语种收录时，用站点级 `extra.translate`：
前台引入 translate.js（translate.zvo.cn）整页翻译，**不改库、不改内容**。要求 SEO 独立语种时仍按 §5/仿站规则另建 `{code}-en` 站点。

```bash
# 开启（extra 传字符串；PUT 是 PATCH 语义，不会动其它字段）
curl -X PUT "$GT_API_BASE/sites/{site}" -H "$AUTH" -H "Content-Type: application/json" -d '{
  "extra": "{\"translate\":{\"enable\":1,\"local\":\"chinese_simplified\",\"languages\":\"chinese_simplified,english,japanese,korean,chinese_traditional\",\"auto\":1,\"position\":\"nav\",\"show\":1,\"script\":\"\"}}"
}'
```

| 键 | 说明 |
|---|---|
| `enable` | 1=开启；不配或 0 时前台零注入 |
| `local` | 原文语种 code（如 `chinese_simplified`） |
| `languages` | 切换器可选语种，逗号分隔；**必须包含原文语种**，否则切走回不来 |
| `auto` | 1=按访客浏览器语言自动切换 |
| `position` | `nav`（导航栏）或 `float`（右下角悬浮） |
| `show` | 0=不显示切换器，只保留 `?language=english` 参数切换 |
| `script` | 留空用官方 CDN；生产建议把 translate.js 放本站 `/static` 后填站内路径 |

- 语种 code 见 `https://translate.zvo.cn/support_language.html`（`english` / `japanese` / `korean` / `deutsch` / `french` …）；
- `position=nav` 依赖系统 `nav` 区块的挂载点；**自定义 `raw-html` 页头**要自己放一个 `<div id="translate"></div>`，
  否则切换器会落到页面底部；挂载点不要复用会被通用 CSS 在窄屏隐藏的类；
- 纯前端翻译：搜索引擎收录的仍是原文；页面文本会发往 translate.zvo.cn（`client.edge`，无需 Key，有免费额度）；
- 改了配置后 `POST /sites/{site}/publish`（或清缓存），旧页面最多缓存 60 秒；
- 旧站如果已有自建词典翻译（页头 EN 按钮 / 自写 JS），上线前先删干净，两套并存会互相打架。

### 8.6 图片显示模板

站点上传的图片可以统一走图片出图接口套模板显示（原图仍存库）：

| 级别 | 位置 | 语义 |
|---|---|---|
| 站点 | `extra.image_template`（模板 code） | 整站默认；空=原图 |
| 区块 | 区块 `config.image_template` | 覆盖站点默认；空=跟随 |

- 只处理**本站上传**（`/uploads/site/{code}/…`、OSS 同前缀）；logo、二维码、正文 `<img>` 不套；
- 依赖 `GET /api/pic/show?src=…&template=…`；每张图一次请求（有 ETag/304），图墙多时只给首屏/关键区块开；
- 可用模板见后台「页面编排 → 图片模板」或 `GET /system/catalog`；模板不存在/停用会自动回落原图。

---

## 9. 阶段 H：发布与自动更新

### 9.1 发布动作

| 动作 | 接口 | 说明 |
|---|---|---|
| 发布整站 | `POST /sites/{site}/publish` | 清整页缓存 + 写发布快照（`GET /sites/{site}/publish`） |
| 只清缓存 | `POST /sites/{site}/cache/purge` | 不写快照 |
| 发布页面 | `POST /pages/{id}/publish` | `status=1` + 清缓存 |
| 发布内容 | `POST /contents/{id}/publish` | 可带 `publish_at` 定时 |
| 到点检查 | `POST /sites/{site}/schedule/run` | 清缓存 + 回执最近到点条目 |

**自动更新机制**（不要重复造轮子）：
1. 前台整页缓存键含 `site_content/site_block/site_page` 的 `MAX(update_time)` 指纹，保存即换键；
2. TTL 60 秒兜底；
3. `publish_at` 到点由前台 SQL 条件自动放行；
4. `publish/schedule/run` 负责"立即失效"，让发布后马上能看到。

### 9.2 发布前检查（必须全过）

- [ ] `GET /sites/{site}/health`：`level != error`，`score >= 90`（新站可先 ≥ 80）
- [ ] 首页存在且 `status=1`、`is_home=1`
- [ ] 首页 `main` 至少 3 个区块，`header` 有 `nav`
- [ ] 所有页面 slug 唯一、可访问
- [ ] 所有已发布内容有 `title/slug/summary`；案例有 `client/result`
- [ ] 菜单无死链；外链有 `https://`
- [ ] CSS/JS 无语法错误；对比度抽检；`POST /js/validate` 无 error
- [ ] 配了动效的区块：前台源码有 `data-motion`，且无动效时内容同样完整可读
- [ ] 有二级菜单的站已按 §5.5 逐条过（真实鼠标路径能走到并点击子项）
- [ ] 联系方式三处一致：站点字段 / 联系或页脚区块 / 页脚菜单
- [ ] 白版 logo 的站配了 `extra.favicon`（方形深色图标）
- [ ] 移动端 360px 首页/详情页不横向滚动

### 9.3 发布后验证

```bash
curl -s -o /dev/null -w "%{http_code}" "https://{域名}/"
curl -s "https://{域名}/" | grep -o "<title>[^<]*"
curl -s "https://{域名}/p/{slug}" | grep -o "<title>[^<]*"
curl -s "https://{域名}/c/{content_slug}" | grep -o "<title>[^<]*"
curl -s "https://{域名}/Css/site"
curl -s "https://{域名}/Js/site?page=home"
```

生产环境把 `?site={code}` 换成绑定域名（Host 解析）。

---

## 10. 阶段 I：运维与自动更新

### 10.1 每周巡检

1. `GET /sites/{site}/health`，看 `issues[]`；
2. `GET /sites/{site}/schedule`，看 `pending` 是否积压；
3. `GET /sites/{site}/contents?due=pending`，确认定时内容；
4. 检查发布记录 `GET /sites/{site}/publish`；
5. 抽查 3 个页面 + 1 个详情页 + CSS/JS。

### 10.2 巡检码处置

| code | 级别 | 含义 | 处置 |
|---|---|---|---|
| `SITE_DISABLED` | error | 站点停用 | `PUT /sites/{site}` `{"status":1}` |
| `NO_PAGE` / `NO_HOME` | error | 没页面/没首页 | 建首页并设 `is_home=1` |
| `HOME_EMPTY` | error | 首页无区块 | 加区块/布局 |
| `BLOCK_TYPE_UNKNOWN` | error | 区块类型不存在 | 改成 catalog 里的类型 |
| `BLOCK_CONFIG` | error | 参数缺必填 | `PUT /blocks/{id}` 修 config |
| `CSS_PAGE_MISSING` / `CSS_SYNTAX` | error | CSS 指向不存在页面/语法错 | 改 `page_slug` 或修 CSS |
| `JS_PAGE_MISSING` / `JS_SYNTAX` | error | JS 指向不存在页面/结构异常 | 改 `page_slug` 或修 JS；`category/detail/search` 是允许的伪页面 |
| `THEME_UNKNOWN` | error | 主题不存在 | 换 catalog 里的主题 |
| `NO_NAV` | warning | 首页没 nav | header 放 nav |
| `CONTENT_COVER` / `CONTENT_SUMMARY` | warning | 缺封面/摘要 | 补内容字段 |
| `MENU_PAGE_MISSING` | warning | 菜单死链 | 改菜单或建页面 |
| `MENU_CONTENT_MISSING` | warning | 菜单指向不存在的内容 | 改链接或补内容 |
| `CONTENT_SCHEDULED` | info | 到点未到 | 正常，等时间 |

### 10.3 备份 / 迁移

- 内容：`GET /sites/{site}/contents/export`（最多 1000 条，`truncated` 提示）。
- 结构：`GET /sites/{site}/context` 取全量；或导出蓝图（人工按 `references/blueprint-schema.md` 组装）。
- 媒体：`/uploads/site/{code}/` 整目录备份。
- 发布记录：`GET /sites/{site}/publish`。

### 10.4 误删还原

`POST /recycle/restore`：

```json
{"type": "page", "id": 33}
```

`type` 支持 `site/page/block/content/category/menu/css/js/domain`。
注意：页面/区块还原**不恢复**原放置关系，还原后用 `PUT /pages/{id}/layout` 重排。

### 10.5 站点删除

`DELETE /sites/{site}?confirm={code}`，必须显式确认；级联软删页面/区块/内容/域名/菜单/CSS/JS。
删除后前台 404；回收站可还原（`type=site`）。

---

## 11. 质量门（G0~G4）

| 门 | 判据 | 证据 |
|---|---|---|
| G0 需求 | `site-brief.json` 的 must_have/目标/域名/素材缺口明确 | brief 文件 |
| G1 蓝图 | `POST /sites/apply` `dry_run=1` 返回 `status=200`，无异常 | 干跑响应 |
| G2 落库 | 正式 apply 后 `pages/blocks/contents/js` 计数符合预期；前台首页 200 | `context` + curl |
| G2.5 采样 | 每个频道先导 10 条，`failed=0`，列表/详情 200，封面可加载 | `sample-10.json` + 截图 |
| G3 质量 | `health` 无 error，score ≥ 90；核心页 200；CSS/JS 无语法错；移动端不横滚 | audit + 截图 |
| G4 发布 | `publish` 成功；首页/内页/详情/CSS/JS 均 200；`sitemap.xml` 可访问 | 发布响应 + curl |

---

## 12. 常用命令（可直接抄）

登录并保存 token（bash）：

```bash
BASE="$GT_API_BASE"
TOKEN=$(curl -s -X POST "$BASE/auth/login" -H 'Content-Type: application/json' \
  -d "{\"username\":\"$GT_API_USER\",\"password\":\"$GT_API_PASS\"}" | jq -r '.data.token')
AUTH="Authorization: Bearer $TOKEN"
```

> 一个任务登录一次即可（token 2 小时）；**不要用 `/auth/refresh`**，它会作废当前 token。

读目录与上下文：

```bash
curl -s "$BASE/system/catalog" | jq '.data.content_types, .data.layouts, .data.themes'
curl -s -H "$AUTH" "$BASE/sites/demo/context" | jq '.data.pages'
```

蓝图干跑 + 落库：

```bash
curl -s -X POST "$BASE/sites/apply" -H "$AUTH" -H 'Content-Type: application/json' \
  --data-binary @blueprint.json
# 先把 blueprint.json 里的 dry_run 改成 1；确认后改 0 再跑
```

上传图片：

```bash
curl -s -X POST "$BASE/upload/image?site=demo" -H "$AUTH" -F "file=@cover.jpg"
```

导入内容：

```bash
curl -s -X POST "$BASE/sites/demo/contents/import" -H "$AUTH" \
  -H 'Content-Type: application/json' --data-binary @contents.json
```

页面布局：

```bash
curl -s -X PUT "$BASE/pages/33/layout" -H "$AUTH" -H 'Content-Type: application/json' \
  -d '{"items":[{"block_id":12,"region":"main","parent_id":0}],"removed":[]}'
```

CSS/JS 片段：

```bash
# CSS 片段
curl -s -X POST "$BASE/sites/demo/css" -H "$AUTH" -H 'Content-Type: application/json' \
  -d '{"title":"品牌色","page_slug":"","content":":root{--color-brand:#0f766e;}"}'

# JS 片段（page_slug 可为 home/about/category/detail/search）
curl -s -X POST "$BASE/sites/demo/js" -H "$AUTH" -H 'Content-Type: application/json' \
  -d '{"title":"移动端导航","page_slug":"home","block_key":"nav-main","content":"document.addEventListener(\"DOMContentLoaded\",function(){/* ... */});"}'

# 只校验结构，不执行
curl -s -X POST "$BASE/js/validate" -H "$AUTH" -H 'Content-Type: application/json' \
  -d '{"content":"function(){ if (true) { console.log(1); } }"}'

# 编译预览
curl -s "$BASE/sites/demo/js/compiled?page=home" -H "$AUTH"
```

发布与巡检：

```bash
curl -s -X POST "$BASE/sites/demo/publish" -H "$AUTH"
curl -s -H "$AUTH" "$BASE/sites/demo/health" | jq '.data.level, .data.score, .data.issues'
```

> Windows PowerShell 传中文 JSON 时，用 `[Text.Encoding]::UTF8.GetBytes($json)` 作为 `-Body`，避免 5.1 默认编码把中文写成 `?`。

---

## 13. 故障排查

> 下面是高频症状速查；**完整版**（信封规则 / 状态码总表 / 按模块的症状表 / 报障必收六样）见
> `references/troubleshooting.md`。

| 症状 | 先查 | 处理 |
|---|---|---|
| `status=201 token不能为空` | 请求头 | 加 `Authorization: Bearer <token>` |
| `status=101/102` | token 过期/注销 | 重新 `POST /auth/login` |
| `404` 路由 | 路径拼写/前缀 | 确认 `/api` + 资源路径；用 `GET /system/openapi` 对照 |
| 站点不存在 | `{site}` 是 id 还是 code | `GET /sites` 查 code |
| 蓝图 dry-run 报"分类不存在" | 分类未在 `categories` 声明 | 先声明分类或先建分类 |
| 蓝图 apply 报"页面 slug 重复" | 同批 pages 里重复 | 改 slug |
| 区块保存了不显示 | 区域/骨架/状态/放置 | `GET /pages/{id}/layout` 看 `hidden_regions` |
| 内容创建报 slug 已存在 | 同站点同名（含回收站占位） | 换 slug 或还原旧记录 |
| 上传失败 | 扩展名/大小/真实图片 | 看 `msg`；图片必须 JPG/PNG/GIF/WebP |
| CSS 保存报"页面标识不存在" | `page_slug` 拼错 | 用页面 slug，不是标题 |
| CSS 保存报"区块标识不存在" | 区块不在该页 | 先放置区块或改用全站/页面级 |
| JS 保存报"页面标识不存在" | `page_slug` 拼错 | 用真实页面 slug，或 `category/detail/search` 伪页面 |
| JS 保存报"区块标识不存在" | 区块不在该页 | 先放置区块；伪页面的 `block_key` 只做注释，不校验 |
| JS 不生效 | `page_slug`/`status`；浏览器缓存旧 `jsUrl` | `GET /sites/{site}/js/compiled?page=`；硬刷新 |
| 发布后没变化 | 浏览器/整页缓存 | `POST /publish` 或 `cache/purge`；硬刷新 |
| 首页 500 | 未知区块类型/模板缺失 | `GET /sites/{site}/health` 看 `BLOCK_*` |
| 只有某一页 500，其它页正常 | 该页区块的 `config` 格式 | 最常见：`comparison-table` 的 `rows` 写成 `[{cells:[...]}]`；必须是二维数组 `[["a","b"]]`，列数对齐 `columns` |
| 标题出现「A - B - B」 | 页面 `seo_title` 带了品牌后缀 | 布局会拼 `{页面} - {站点}`；页面只写主张，品牌只留在站点 `seo_title` |
| 蓝图删了区块，页面还有 | 放置关系没删 | `DELETE /blocks/{id}/placement?page_id=`；同时删蓝图里的定义，否则下次 apply 又放回 |
| 改了 CSS 桌面端没变化 | 规则是否落在 `@media` 里 | 遍历 `document.styleSheets` 看落点；桌面规则放顶层，媒体查询只写覆盖值（写成 `!important` 也没用） |
| 白底首屏第二个按钮看不见 | 用了 `style:"ghost"` | ghost 是白字半透明底（为深色背景设计）；浅色首屏改白底 + 品牌色描边 |
| 案例/新闻副标题还是默认话术 | 代码配置 `站点频道配置` | 改完清 `本地工作目录cache/*`；**重新部署会被覆盖**，写进部署清单 |
| 移动端点输入框页面放大 | 输入框字号 < 16px | `@media(max-width:768px)` 下输入框 16px、最小高 44px |

---

## 14. 交付物清单

| 文件 | 内容 |
|---|---|
| `site-brief.json` | 需求确认结果（§2） |
| `facts.md` | 客户事实卡 + 来源 + 置信度（§3） |
| `gaps.md` | 素材/信息缺口（§3.3） |
| `blueprint.json` | 可重放建站蓝图（§6 + references） |
| `contents.json` | 批量导入内容（§7.3） |
| `css.json` | CSS 片段（§8；按 page_slug/block_key 分组） |
| `js.json` | JS 交互片段（§8.4；按 page_slug/block_key 分组） |
| `media-manifest.json` | 文件名 → 上传 URL → 用在哪 |
| `site-audit.json` | `GET /sites/{site}/health` 原始响应 |
| `handover.md` | 账号/域名/发布方式/待办 |

**仿站额外交付物**（按 `references/clone-playbook.md`）：

| 文件 | 内容 |
|---|---|
| `clone-brief.json` | 授权范围、主语言、URL 策略、fidelity、sample_size |
| `reference-audit.json` | URL 模式统计、模板、导航、语言入口、素材 |
| `theme-fit.md` | 3~5 个主题候选打分 + 首页试装截图结论 |
| `nav.json` | 主导航定稿（后续页面/菜单/URL 的公共契约） |
| `url-map.csv` | 旧 URL → 新 URL/301 |
| `redirects.conf` | Nginx 301 map |
| `qa.md` | 全站 200、移动端、health、截图证据 |

---

## 15. 红线（违反即返工）

1. **不编事实**：客户名、案例数字、资质、奖项、绝对化用语，没有出处不上线。
2. **不直连数据库**：所有写操作走 `/api`，不改 平台数据库 表。
3. **不跳过干跑**：蓝图/导入先 `dry_run=1`。
4. **不误删**：站点删除必须 `confirm={code}`；页面/内容删除是软删，但仍要确认 id。
5. **不写危险链接**：`javascript:` / `data:` / `vbscript:` 一律拒绝。
6. **不用中文 slug**：先转拼音/英文，否则前台路由 404。
7. **不泄露密钥**：文档、蓝图、日志里不放 `jwt_secret`、密码、微信密钥。
8. **不改主题文件除非必要**：优先 tokens / `site_css` / `site_js`；改主题文件会写备份，但仍影响全站。
9. **不批量删内容**：内容没有 purge 接口（站点缓存有 `cache/purge`）；删除是逐条软删，批量操作要人工确认清单。
10. **不把"能存进去"当"能显示"**：每次写完用 `GET /sites/{site}/health` + 前台 200 验收。
11. **仿站不越权**：先确认授权与主语言；不抓非主语言内容、不复制对方 CSS/JS、不长期 hotlink 参考站 CDN。

---

## 16. 参考文件

| 文件 | 用途 |
|---|---|
| `references/api-reference.md` | 全端点表（方法/路径/参数/返回） |
| `references/blueprint-schema.md` | 蓝图完整 schema + 示例 + 幂等规则 |
| `references/block-catalog.md` | 43 种区块的用途与关键参数 |
| `references/theme-layout-guide.md` | 主题（32 套）/ 骨架（7 种）/ 区块结构速查：配色变量、类名、样式层级 |
| `references/content-playbook.md` | 文档分析、内容写作、SEO、素材规范 |
| `references/operations-runbook.md` | 发布/定时/巡检/备份/还原/故障处置 |
| `references/clone-playbook.md` | 仿站复刻：主题匹配、导航定稿、并行分包、10 条采样、多语言、301 |
| `references/screenshot-to-change-sop.md` | 截图改站：判图、定位、变更卡、小步执行、同尺寸截图验收、回滚 |
| `references/troubleshooting.md` | 排障总表：信封规则、状态码、按模块「症状 → 判据命令 → 修法」、报障清单 |
| `references/boundaries.md` | 能力边界与责任边界：做不到什么、谁负责什么、与平台方的分工 |
| `tools/gt-api.sh` / `tools/gt-api.ps1` | 可选 CLI 客户端（登录、请求、冒烟） |

---

## 17. 仿站模式（Reference Replication）

客户给参考 URL、要求“照这个站做”时，不要直接进入“抓全量 + 拼首页”。完整流程见 `references/clone-playbook.md`，最少按下面六步走：

1. **R0 授权/范围**：结构/文案/图片/商标分别是否可用；主语言、是否保留旧 URL、是否全量。
2. **R1 参考站审计**：sitemap/导航/每个模板各 1 个样本；按 URL 模式统计；产出 `reference-audit.json` + `url-map.csv`。
3. **R2 主题匹配**：从现有主题选 3~5 个候选，按行业/主色/hero/nav/密度/移动端打分，只试装首页四段，截图对比后定 `theme-fit.md`。
4. **R3 主导航定稿**：一级 5±2、二级 ≤1 层；产品三级树用 `/category/{slug}`，不塞 nav；导航未确认不进入页面复刻。
5. **R4 并行复刻**：按首页/产品/案例新闻/内页/全局 CSS/JS 拆子代理；每包先做 1 个代表页，`block_key` 前缀隔离；每个频道先采 **10 条**内容，确认后再全量。
6. **R5/R6 多语言与上线**：一个 site 只放主语言，其它语言另建 `{code}-en` 站点；旧 `.html` 用 `url-map.csv` 生成 301；图片镜像、关 debug、CSS/JS 版本生效、`health` ≥90。

### 三条硬规则

- **主题先匹配，再动手**：不凭感觉选主题；`layout_key=default` 会跟随主题 order 重排区块，仿站要保顺序时用显式骨架。
- **导航确认后，才并行**：导航是页面/菜单/URL 的公共契约；内容先 10 条采样，确认后再全量。
- **多语言只复刻主语言**：其它语言另建站点，不混在同一站的内容/菜单里。

### 两个最容易翻车的点

- `layout_key=default` 下前台按主题预设重排根区块，hero 可能被排到后面；仿站保顺序用 `full-width` 等显式骨架。
- 整页缓存会把 `/Css/site`、`/Js/site` 也按 HTML 缓存，命中后浏览器拒绝解析；缓存必须跳过这些路由，URL 要带版本号。

---

## 18. 截图改站（Screenshot → Change）

客户发一张截图说“改成这样 / 这里不对”时，**不要直接改 CSS**。完整流程见 `references/screenshot-to-change-sop.md`，最少五步：

1. **判图 + 问清**：设计稿 / 现状截图 / 标注图 / 竞品参考；确认站点、页面、桌面或移动（宽度）、只改视觉还是也改结构、验收标准。
2. **定位**：`GET /sites/{site}/context` → `GET /sites/{site}/pages` → `GET /pages/{id}/layout`；建“截图区域 ↔ 页面 ↔ region/block”映射。区域是 `header` / `banner` / `main` / `aside-left` / `aside-right` / `footer`（频道页顶部横幅在 `banner` 区）。
3. **拆图取事实**：颜色、字号、字重、行高、间距、圆角、图片比例、文案逐项记录；看不清标“待确认”，不要编内容。
4. **分级改**：L1 内容（`PUT /blocks/{id}` / `PUT /contents/{id}` / 上传）→ L2 CSS（`/sites/{site}/css`）→ L3 结构（`PUT /pages/{id}/layout` / `POST /pages/{id}/blocks`）→ L4 主题/版式（`PUT /sites/{site}`）→ L5 新页面。能低不高，不直接改主题文件/生成代码。
5. **变更卡 → 小步执行 → 同尺寸重截 → 逐项验收 → 发布留回滚**：桌面 1440×900、移动 390×844；不能只看接口返回。

**四条硬规则**：

- 没确认站点/页面/断点，不动手；
- 截图坐标 ≠ DOM 坐标，不要按像素硬定位；
- 只改截图要求的区域，不顺手重做整站；
- 改完必须重新截图对比，并记录旧值/发布快照，保证可回滚。
