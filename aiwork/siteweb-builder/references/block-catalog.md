# 区块目录（44 种）

> 单一事实源：`GET /api/system/block-types`；接口读取：`GET /api/system/catalog` 的 `block_types`，或 `GET /api/system/block-types`。
> 下表列"用途 + 最常用参数"；**完整字段/下拉选项/必填项以接口返回为准**。
> 写之前先 `POST /api/blocks/validate`（`block_type` + `config`）干跑一次。
> 所有区块都支持附加动效 `config.motion`（可选，15 个预设）；清单与参数见 `api-reference.md` §5.1。
> `stagger-up` / `stagger-zoom` 只对含 `.site-grid` / `.site-bento` 等 **15 类容器**的区块生效（44 个区块里 24 个含容器）；
> 其余区块配 stagger 会**静默不播** —— 选择速查见 `api-reference.md` §5.1.1。

---

## 1. 结构与页面骨架

| 区块 | 中文 | 用途 | 关键参数 | 放哪 |
|---|---|---|---|---|
| `nav` | 导航 | 页头导航 + 右侧 CTA | `cta_text`、`cta_url`；导航项在 `site_menu` 维护 | header |
| `banner-bar` | 通告条 | 活动/公告细条 | `text`、`tag`、`tone`（soft/dark）、`button` | header/main 顶部 |
| `footer-links` | 页脚链接 | 页脚品牌 + 多列链接 | `brand_name`、`brand_desc`、`items[{title,text,url}]` | footer |
| `copyright` | 版权 | 版权 + 备案 | `text`、`icp`、`link` | footer |
| `quick-links` | 快捷入口 | 首页分流入口 | `items[{icon,title,desc,link}]`、`columns` | main |
| `marquee-text` | 滚动文字 | 关键词横幅 | `items[{text}]` | main |
| `float-contact` | 悬浮联系 | 长页常驻转化 | `phone`、`wechat_qr`、`qq`、`email`、`message`、`position`、`back_top` | 每页各配一条 |
| `toc` | 页内目录 | 长文/文档目录 | `title`、`sticky`、`position` | aside 或 main 顶部 |
| `raw-html` | 自定义 HTML | 整屏视觉稿 / 绝对定位装饰的逃生舱（原样输出 HTML） | `html`（必填）、`css_class`（外层 class，供页面 CSS 定位） | main |
| `raw-3d` | 自定义 3D | WebGL 画布 + 手写 three.js 代码的逃生舱（无产品 JSON） | `code`（必填，整段 JS）、`height`（360/480/600/screen）、`css_class` | main |

---

## 2. 首屏与叙事

| 区块 | 中文 | 用途 | 关键参数 |
|---|---|---|---|
| `hero` | 主视觉 | 首屏价值主张 | `eyebrow`、`title`（必填）、`subtitle`、`align`、`reveal`（fade/words/none）、`image`、`video`、`stats`（每行「值\|说明」）、`ctas[{text,url,style}]` |
| `image-text` | 图文 | 一图一文交替 | `eyebrow`、`title`、`subtitle`、`image`、`side`（left/right）、`reverse`、`ratio`（balanced/wide-media/wide-text）、`button` |
| `steps` | 流程步骤 | 一屏看完的流程条 | `eyebrow`、`title`、`subtitle`、`items[{step,title,desc}]`（`step` 留空自动编号） |
| `sticky-story` | 滚动叙事 | 左文钉住、右节点推进 | `items[{title,desc}]`（至少 2 项） |
| `timeline` | 时间线 | 发展历程/里程碑 | `items[{date,title,desc}]` |

---

## 3. 能力与证据

| 区块 | 中文 | 用途 | 关键参数 |
|---|---|---|---|
| `feature-grid` | 功能网格 | 3~4 个能力卡 | `title`、`subtitle`、`items[{icon,title,desc,image,link,link_text}]`（`link_text` 留空用默认「了解更多」）、`columns`、`layout`（equal/mosaic/wide） |
| `bento` | 便当盒网格 | 大小格混排能力全景 | `items[{icon,title,desc,link,size}]`（size=wide/tall/big）、`live` |
| `module-tabs` | 模块页签 | 多模块切换 | `tabs[{title,items}]`（items 为一行一条）、`title` |
| `stats` | 数据指标 | 关键数字条 | `items[{value,label}]`、`subtitle` |
| `counter` | 数字滚动 | 进入视口数字增长 | `items[{value,label,prefix,suffix}]`、`columns` |
| `logo-wall` | Logo 墙 | 客户/合作伙伴 | `items[{image,title,url}]`、`subtitle` |
| `testimonials` | 客户评价 | 评价卡网格 | `items[{quote,name,company,rating,avatar}]`、`columns` |
| `testimonial-slider` | 评价轮播 | 评价自动轮播 | `items[{quote,name,company,avatar,rating}]`、`autoplay`、`interval` |
| `team` | 团队成员 | 核心团队 | `items[{avatar,name,role,desc}]`、`columns` |

---

## 4. 产品、价格与对比

| 区块 | 中文 | 用途 | 关键参数 |
|---|---|---|---|
| `spec-table` | 规格参数表 | 纵向 key-value 规格 | `items[{label,value,note}]`、`layout`（2 栏/1 栏）、`note` |
| `comparison-table` | 对比表 | 横向多方案对比 | `columns`（一行一个列名）、`rows`/`items[{cells[]}]` |
| `pricing` | 价格方案 | 2~4 个套餐 | `plans[{name,price,unit,desc,features,badge,button}]` |
| `pricing-toggle` | 价格切换 | 月付/年付切换 | `monthly_label`、`annual_label`、`annual_note`、`items[{name,monthly,annual,unit,features,highlight}]` |
| `download` | 资料下载 | 白皮书/手册 | `items[{title,desc,size,url}]` |

---

## 5. 内容列表与富文本

| 区块 | 中文 | 用途 | 关键参数 |
|---|---|---|---|
| `rich-text` | 富文本 | 自由排版正文 | `title`、`html` |
| `case-list` | 案例列表 | 拉 `type=1` | `title`、`subtitle`、`eyebrow`、`columns`、`limit` |
| `news-list` | 新闻列表 | 拉 `type=2` | 同上 |
| `content-list` | 通用内容列表 | 拉任意有频道的类型 | `type`（下拉来自 content_types）、`title`、`subtitle`、`limit`、`columns` |
| `search` | 站内搜索 | 把搜索框做成可放置区块（任意页面/区域） | `title`、`subtitle`、`placeholder`、`button_text` |
| `gallery` | 图片墙 | 网格/横向图集 | `items[{image,title}]`、`columns`、`axis`（grid/horizontal） |
| `carousel` | 轮播 | 一次一张、自动前进 | `items[{image,title,desc,link}]`、`ratio`、`autoplay`、`interval`、`arrows`、`dots` |
| `video` | 视频 | 产品演示 | `embed`（白名单平台 iframe）、`cover`、`url`、`desc`、`subtitle` |
| `before-after` | 前后对比 | 改造前后/效果对比 | `before_image`（必填）、`after_image`（必填）、`before_label`、`after_label`、`ratio` |
| `faq` | FAQ | 结构化问答 | `title`、`subtitle`、`items[{q,a}]` |
| `accordion` | 折叠面板 | 通用折叠 | `items[{q,a}]` 或 `[{title,desc}]` |

---

## 6. 转化

| 区块 | 中文 | 用途 | 关键参数 |
|---|---|---|---|
| `cta` | 行动号召 | 页尾转化区 | `title`、`subtitle`、`button{text,url,style}` |
| `contact-form` | 询价表单 | 留资 | `title`、`subtitle`、`submit_text`、`info[{label,value}]`、`qr`、`qr_text` |
| `map` | 地图/到访 | 地址 + 导航 | `address`（必填）、`provider`（amap/tencent/baidu）、`lng`、`lat`、`cover`、`traffic` |
| `countdown` | 倒计时 | 活动截止 | `title`、`target`（必填，如 `2026-12-31 23:59`）、`ended_text`、`tone` |

---

## 7. 选择建议（按页面）

| 页面 | 推荐顺序 |
|---|---|
| 首页 | nav → hero → logo-wall → stats → feature-grid → case-list → testimonials → cta → footer-links → copyright |
| 产品页 | nav → hero（小）→ spec-table → feature-grid → comparison-table → pricing → faq → cta |
| 案例页 | nav → 频道页头 → case-list → logo-wall → cta |
| 关于页 | nav → hero（小）→ rich-text → stats → timeline → team → cta |
| 联系页 | nav → contact-form → map → float-contact |
| 活动页 | nav → hero → countdown → steps → gallery → cta |
| 资料页 | nav → download → faq → cta |

---

## 8. 契约字段速查（必填/列表）

| 区块 | 中文 | 必填 | 列表键（min） |
|---|---|---|---|
| `hero` | 主视觉 | `title` | `ctas`（0） |
| `rich-text` | 富文本 | — | — |
| `image-text` | 图文 | — | — |
| `feature-grid` | 功能网格 | — | `items`（1） |
| `module-tabs` | 模块页签 | — | `tabs`（1） |
| `stats` | 数据指标 | — | `items`（1） |
| `logo-wall` | logo 墙 | — | `items`（1） |
| `case-list` | 案例列表 | — | — |
| `news-list` | 新闻列表 | — | — |
| `content-list` | 内容列表（通用） | — | — |
| `faq` | FAQ | — | `items`（1） |
| `comparison-table` | 对比表 | — | `rows`（1） |
| `spec-table` | 规格参数表 | — | `items`（1） |
| `pricing` | 价格方案 | — | `plans`（1） |
| `cta` | 行动号召 | — | — |
| `contact-form` | 询价表单 | — | `info`（0） |
| `map` | 地图/到访 | `address` | — |
| `float-contact` | 悬浮联系 | — | — |
| `nav` | 导航 | — | — |
| `footer-links` | 页脚链接 | — | `items`（0） |
| `copyright` | 版权 | — | — |
| `steps` | 流程步骤 | — | `items`（1） |
| `sticky-story` | 滚动叙事 | — | `items`（2） |
| `carousel` | 轮播 | — | `items`（2） |
| `team` | 团队成员 | — | `items`（1） |
| `testimonials` | 客户评价 | — | `items`（1） |
| `timeline` | 时间线 | — | `items`（1） |
| `gallery` | 图片墙 | — | `items`（1） |
| `bento` | 便当盒网格 | — | `items`（1） |
| `video` | 视频 | — | — |
| `download` | 资料下载 | — | `items`（1） |
| `banner-bar` | 通告条 | `text` | — |
| `quick-links` | 快捷入口 | — | `items`（1） |
| `marquee-text` | 滚动文字 | — | `items`（1） |
| `accordion` | 折叠面板 | — | `items`（1） |
| `countdown` | 倒计时 | `target` | — |
| `pricing-toggle` | 价格切换 | — | `items`（1） |
| `testimonial-slider` | 评价轮播 | — | `items`（1） |
| `counter` | 数字滚动 | — | `items`（1） |
| `before-after` | 前后对比 | `before_image`、`after_image` | — |
| `toc` | 页内目录 | — | — |
| `search` | 站内搜索 | — | — |
| `raw-html` | 自定义 HTML | `html`（必填）、`css_class` | — |
| `raw-3d` | 自定义 3D | `code`（必填） | — |

---

## 9. 常见配置坑

1. **`items` 是数组，不是 JSON 字符串**：API 接受对象/数组；不要传 `"[{\"title\":...}]"` 这种二次编码。
2. **`features`/`stats`/`tabs[].items` 在后台是"一行一条"的 textarea**：API 可直接传数组；渲染期会归一化。
3. **`video.embed` 只允许白名单平台**（bilibili/腾讯/优酷/YouTube/Vimeo…）；不在白名单会丢弃 embed，退化为封面+链接。
4. **`comparison-table` 的列名用 `columns`（一行一个），行数据用 `rows`/`items[].cells`**；不要按模板键写 `columns` 当数据。
5. **`case-list`/`news-list` 的 `limit` 是条数**；`content-list` 必须给 `type`。
6. **`toc` 找不到 h2 时整块不输出**；`sticky-story` 至少 2 个节点才有滚动区间。
7. 未知键不会报错但会返回 `warnings`，且模板可能不读；以 catalog 契约键为准。
8. **动效写在 `config.motion`**（`{"motion":"fade-up"}`）：未知 `preset` 静默不动效、不报错，
   写完看前台源码有没有 `data-motion`；没配动效的区块不输出 `site-motion`。
9. **`raw-3d` 不读任何产品字段**：只提供画布 + three.js 运行时，`code` 必填；画面/灯光/相机/交互
   全部写在代码里（`const { THREE, scene, camera, canvas } = ctx;`，返回 `{update,resize,dispose}`
   或一个 update 函数）。不要自己建 renderer、不要自己开 `requestAnimationFrame`；宿主已提供
   本地 three、尺寸、离屏暂停、减动效与错误降级。需要任意 HTML/CSS 用 `raw-html`，两者同层。
