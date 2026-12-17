# 站点 API 接口速查表

> 前缀统一为 `/api`。除标注「公开」外均需 `Authorization: Bearer <token>`。
> 统一信封：`{"status":"200","msg":"…","data":…}`；业务失败 `status=201`（HTTP 仍 200）。
> **例外**：`GET /system/openapi` 直接返回 OpenAPI 文档本身（无信封），便于工具直接消费。
> 列表分页统一返回 `data:{rows,total,page,limit,pages}`。
>
> **写操作兼容 POST 别名**：不支持 PUT/DELETE 的客户端可用
> `POST /sites/{site}`、`POST /pages/{id}`、`POST /blocks/{id}`、`POST /contents/{id}`、
> `POST /menus/{id}`、`POST /css/{id}`、`POST /js/{id}`、`POST /categories/{id}`、`POST /domains/{id}`，
> 以及对应的 `POST .../{id}/delete`。别名与规范方法共用同一个 `x-action-key` 与权限档位，OpenAPI 已一并列出。

---

## 0. 先看能力发现与权限（新版服务端）

| 方法 | 路径 | 说明 | 鉴权 |
|---|---|---|---|
| GET | `/meta` | 产品身份、features、权限档位模型、入口与错误码 | 公开 |
| POST | `/auth/can` | 操作权限预检：body `{site,action}`；返回 `allowed` 与原因 | JWT |
| GET | `/auth/me` | 当前账号：`product`、`is_super`、`tenant`、`sites[]`（含 `level/level_name/capabilities`） | JWT |

**权限判定三步**：

1. `GET /meta` 确认产品（`product.code`/`edition`/`deployment`）与能力；
2. 登录后 `GET /auth/me` 看当前账号站点与档位（`1=只读`、`2=可写`、`3=管理`）、`is_super`、SaaS 套餐 `tenant.api_enabled`；
3. 写前 `POST /auth/can` `{site,action}`；`allowed=false` 时根据 `code` 给用户下一步（见下表）。

**OpenAPI 权限标记**：`GET /system/openapi` 每个操作带 `x-action-key`（如 `page/update`）与 `x-required-site-level`（`read`/`write`/`admin`/`super`）。

**权限/能力错误码**（响应体 `code` 字段；旧 `status/msg` 仍保留兼容）：

| code | 含义 | 处置 |
|---|---|---|
| `AUTH_REQUIRED` | 未带 token | 登录后重试 |
| `TOKEN_INVALID` | token 无效、过期或已注销 | 重新登录；不要调 `/auth/refresh` |
| `ACCOUNT_UNAVAILABLE` | 账号不存在/已停用/已删除 | 联系平台方 |
| `SITE_FORBIDDEN` | 站点不存在或账号无该站点权限 | 核对 `/auth/me` 站点列表；需要就找平台方授权 |
| `SITE_LEVEL_REQUIRED` | 站点档位不足；`data` 带 required/current level | 换有权限账号或请平台方调整授权 |
| `NODE_FORBIDDEN` | 角色节点权限不足 | 平台方调整角色 |
| `SUPER_ONLY` | 仅平台管理员可做（如新建站点/主题文件） | 联系平台方 |
| `ACTION_UNKNOWN` | 动作未登记授权等级 | 用 OpenAPI 的 `x-action-key` 核对动作名/升级技能包 |
| `FEATURE_NOT_ENABLED` | 当前产品/套餐未开放 API | 看 `/auth/me` 的 `tenant.api_enabled` |
| `api_trial_expired` / `api_trial_available` / `api_not_enabled` | API 试用/套餐状态 | 到站点后台「套餐与续费」领取试用或升级 |

---

## 1. 认证

| 方法 | 路径 | 说明 | 关键参数 |
|---|---|---|---|
| POST | `/auth/login` | 登录，签发 JWT（公开） | `username`、`password`；可选 `captcha`（应用 config 开启时） |
| GET | `/auth/me` | 当前用户 + 产品 + 权限 + 站点（含档位） | — |
| POST | `/auth/can` | 动作权限预检 | `site`、`action`（`page/update` 或 `page.update`） |
| POST | `/auth/logout` | 当前 token 进黑名单 | — |
| POST | `/auth/refresh` | 换新 token，旧 token 立即失效 | — |

登录响应：

```json
{"status":"200","msg":"登录成功","token":"eyJ…","data":{
  "token":"eyJ…","token_type":"raw","expires_in":7200,
  "user":{"user_id":"…","user":"your-account","name":"你的名字"},
  "product":{"code":"…","name":"…","edition":"…","version":"…","deployment":{"mode":"…"}},
  "is_super":false,
  "tenant":{"code":"…","plan":"…","api_enabled":true},
  "sites":[{"id":7,"code":"demo","name":"…","urls":{…},"level":3,"level_name":"管理","capabilities":["read","write","publish"]}]
}}
```

> token 在 `data.token` 与顶层 `token` 各一份（顶层不会被响应字段裁剪误删）；两者同值。

---

## 2. 系统与元数据

| 方法 | 路径 | 说明 | 鉴权 |
|---|---|---|---|
| GET | `/` | 根路径，等价 `/system/catalog` | 公开 |
| GET | `/meta` | 产品身份、特性、权限档位模型、入口、错误码 | 公开 |
| GET | `/system/health` | 数据库/JWT/可写目录检查 | 公开 |
| GET | `/system/catalog` | 内容类型、区块契约、区块动效预设、骨架、主题、区域 | 公开 |
| GET | `/system/openapi` | OpenAPI 3.1 文档 | 公开 |
| GET | `/system/block-types` | 区块参数契约扁平列表 | JWT |
| GET | `/system/themes` | 主题包清单（skeleton/variants/order） | JWT |
| GET | `/system/design-tokens` | `tokens.css` 的 CSS 变量 | JWT |
| GET | `/system/theme-files` | 主题 CSS 文件清单 | JWT |
| GET | `/system/theme-files/{file}` | 读取主题 CSS | JWT |
| PUT | `/system/theme-files/{file}` | 保存主题 CSS（自动备份） | JWT |

`catalog` 是"写之前先看有什么"的唯一入口；`block_types` 的每种类型含 `fields[]`、`items`、`items_key`。

---

## 3. 站点

| 方法 | 路径 | 说明 |
|---|---|---|
| GET | `/sites` | 站点列表（`status`/`keyword`/`page`/`limit`） |
| POST | `/sites` | 新建站点（`name`/`code` 必填，可选 `with_defaults=1`） |
| POST | `/sites/apply` | 按蓝图建站/改站（推荐；`dry_run`/`mode`/`blueprint`） |
| GET | `/sites/{site}` | 站点详情 |
| PUT | `/sites/{site}` | 修改站点（PATCH 语义） |
| DELETE | `/sites/{site}` | 软删除（必须 `confirm={code}`） |
| GET | `/sites/{site}/context` | 全量上下文（页面/区块/菜单/分类/内容/CSS/JS/catalog） |
| GET | `/sites/{site}/health` | 巡检评分 + issues |
| POST | `/sites/{site}/publish` | 发布（清缓存 + 写发布快照） |
| GET | `/sites/{site}/publish` | 最近一次发布记录（快照） |
| POST | `/sites/{site}/cache/purge` | 只清缓存 |
| GET | `/sites/{site}/schedule` | 定时发布队列 |
| POST | `/sites/{site}/schedule/run` | 触发到点检查 + 清缓存 |
| GET | `/sites/{site}/domains` | 域名列表 |
| POST | `/sites/{site}/domains` | 新增域名（`domain`/`is_primary`/`status`） |
| PUT | `/domains/{id}` | 修改域名 |
| DELETE | `/domains/{id}` | 删除域名 |

站点字段：`name`、`code`、`domain`、`theme_code`、`layout_key`、`default_lang`、`logo`、`phone`、`email`、`address`、`icp`、`seo_title`、`seo_keywords`、`seo_description`、`status`、`sortid`、`extra`。

> **`extra` 是 JSON 文本列**：`PUT /sites/{site}` 里传**字符串**（不是对象），如
> `{"extra":"{\"favicon\":\"https://your-cdn/icon.png\"}"}`；服务端会校验合法性，非法 JSON 直接 422。
>
> - `extra.favicon`：站点图标，优先于 `logo`，都没有才用平台内置图标。白版 logo 直接当 favicon 在浅色标签页几乎看不见，建议单独配一张方形深色图标。
> - `extra.image_template`：站点**图片显示模板** code。开启后本站上传图（`/uploads/site/{code}/…` 或 OSS 同前缀）
>   在前台经 `GET /api/pic/show?src=…&template=…` 套模板显示，**原图仍存库**；logo / 二维码 / 正文内 `<img>` 不套。
>   区块可在 `config.image_template` 单独覆盖（空 = 跟随站点；无效 code 回落站点）。
> - `extra.translate`：**自动翻译**（translate.js）配置，对象。示例：
>   `{"enable":1,"local":"chinese_simplified","languages":"chinese_simplified,english,japanese,korean,chinese_traditional","auto":1,"position":"nav","show":1,"script":""}`。
>   `local` 是原文语种；`languages` **必须包含原文语种**，否则切走回不来；`auto=1` 按访客浏览器语言自动切换；
>   `position` 取 `nav`（导航栏）或 `float`（右下角悬浮）；`show=0` 只保留 `?language=` 参数切换；
>   `script` 留空用官方 CDN，生产建议把 translate.js 放本站 `/static` 再填站内路径。
>   纯前端翻译：不改库、不改内容，搜索引擎仍收录原文；页面文本会发往 translate.zvo.cn（`client.edge`，无需 Key，有免费额度）。
>   语种 code 见 `https://translate.zvo.cn/support_language.html`。
> - 其它自定义键会原样输出到前台模板，可放统计 ID 之类；**不要放密钥、账号、内部地址**。

---

## 4. 页面与布局

| 方法 | 路径 | 说明 |
|---|---|---|
| GET | `/sites/{site}/pages` | 页面列表（`status`/`is_home`/`keyword`） |
| POST | `/sites/{site}/pages` | 新建页面 |
| GET | `/pages/{id}` | 页面详情（含 `layout` 放置树） |
| PUT | `/pages/{id}` | 修改页面 |
| DELETE | `/pages/{id}` | 软删除（首页需 `force=1`） |
| POST | `/pages/{id}/publish` | 发布 |
| POST | `/pages/{id}/unpublish` | 下线（首页拒绝） |
| GET | `/pages/{id}/layout` | 区域树 + 隐藏区域 + 区块池 |
| PUT | `/pages/{id}/layout` | 整组保存布局（`items`/`removed`） |
| POST | `/pages/{id}/blocks` | 新建区块并放到本页 |
| POST | `/pages/{id}/duplicate` | 复制页面（只复制放置，区块共享） |

> **页面默认用途**（2026-12-03 三层继承）：`POST /sites/{site}/pages` 与 `PUT /pages/{id}` 支持
> `default_scope`（`site`/`channel`/`detail`/`page`，留空=普通页面）。某页设为 `site` 后，
> 其它页面没配的 `header`/`banner`/`footer` 自动继承它（`main`/`aside-*` 不继承）；
> 同一个站点每种用途只保留一页，设置新的会自动解除旧的。`GET /pages/{id}/layout` 返回 `inherit` 详情
> （每个可继承区域的来源链与生效来源）。

页面字段：`title`、`slug`、`layout_key`、`is_home`、`status`、`sortid`、`seo_title`、`seo_keywords`、`seo_description`。

布局 `items`：

```json
[
  {"block_id":12,"region":"main","parent_id":0},
  {"block_id":0,"temp_id":"g1","node_type":"layout","layout_type":"grid","cols":2,"region":"main","parent_id":0,"title":"两栏"},
  {"block_id":13,"region":"main","parent_id":"new:g1"}
]
```

`removed`：要解除放置的区块 id 数组。未提交的放置保持不动。

---

## 5. 区块与放置

| 方法 | 路径 | 说明 |
|---|---|---|
| GET | `/sites/{site}/blocks` | 区块列表（`block_type`/`region`/`keyword`） |
| POST | `/sites/{site}/blocks` | 新建区块（可带 `page_id` 一步放置） |
| GET | `/blocks/{id}` | 详情 + 放置位置 |
| PUT | `/blocks/{id}` | 修改 |
| DELETE | `/blocks/{id}` | 软删除（布局容器有子节点时拒绝） |
| POST | `/blocks/{id}/placement` | 放到某页（幂等） |
| DELETE | `/blocks/{id}/placement?page_id=` | 从某页移除（区块保留） |
| POST | `/blocks/validate` | 只校验 config（`block_type`+`config` 或 `id`+`config`） |

区块字段：`block_type`、`block_key`、`title`、`region`、`node_type`、`layout_type`、`parent_id`、`page_id`、`config`、`sortid`、`status`。
`config` 里的 `image_template` 是该区块的图片显示模板覆盖值（空 = 跟随站点 `extra.image_template`）；
`config.motion` 是该区块的动效绑定（可选，见 5.1）。

- `block_key` 同站点唯一，CSS 区块作用域依赖它。
- 布局容器：`node_type=layout`，`layout_type ∈ stack/grid/split/container/tabs/collapse`，`config={"cols":2}`。
- 父子必须同 `region`。

### 5.1 区块动效 `config.motion`（可选，2026-12-08）

动效是**区块的附加配置**，不新增表/列：写在区块 `config.motion`，跟着区块走
（`POST /pages/{id}/blocks`、`PUT /blocks/{id}`、`POST /sites/apply` 蓝图都走同一个 `config`）。

```json
{"motion": {"preset": "fade-up", "trigger": "scroll", "duration": 700, "delay": 0, "easing": "expo", "distance": 24, "stagger": 80, "once": 1}}
```

也支持字符串简写（其余全取默认值）：

```json
{"motion": "fade-up"}
```

预设清单以 `GET /system/catalog` 的 `block_motions.presets` 为准（当前 15 个，分 4 组）：

| 分组 | `preset` | 名称 | 适合 |
|---|---|---|---|
| 基础 | `fade` | 淡入 | 大图、背景层、纯文案段 |
| 基础 | `fade-up` | 上浮淡入 | 最通用，默认预设 |
| 基础 | `fade-down` | 下沉淡入 | 导航下方第一块内容 |
| 基础 | `fade-left` | 左滑淡入 | 横向排布、左文右图 |
| 基础 | `fade-right` | 右滑淡入 | 与左滑交替使用做左右呼应 |
| 强调 | `zoom-in` | 放大淡入 | 主视觉、价格卡 |
| 强调 | `zoom-out` | 缩小淡入 | 大图、图集（镜头对焦感） |
| 强调 | `blur-in` | 模糊淡入 | 摄影图、品牌大图（文字块慎用） |
| 强调 | `flip-up` | 翻转入场 | 卡片墙、案例列表 |
| 强调 | `rotate-in` | 旋入 | 图标、便当盒等小体量元素 |
| 强调 | `clip-up` | 遮罩上推 | 通栏大图/视频（不改透明度） |
| 群体 | `stagger-up` | 子项依次上浮 | 卡片/格子/步骤，比整块平移有节奏 |
| 群体 | `stagger-zoom` | 子项依次放大 | 图标墙、能力矩阵 |
| 持续 | `pulse` | 呼吸 | 主按钮、活动标签（循环，忽略 `once`） |
| 持续 | `float` | 漂浮 | 插画、图标、装饰元素（循环） |

参数（`preset` 之外都可省）：

| 键 | 取值 | 默认 | 说明 |
|---|---|---|---|
| `preset` | 见上表 | 空（不动效） | **未知值 = 不动效**，不报错 |
| `trigger` | `scroll` / `load` / `hover` / `click` | `scroll` | 进视口 / 页面加载 / 悬停 / 点击 |
| `duration` | 200~4000 ms | 按预设（600~900） | 播放时长 |
| `delay` | 0~3000 ms | 0 | 开始前等待 |
| `easing` | `expo` / `soft` / `in-out` / `back` / `linear` | `expo` | 缓动曲线 |
| `distance` | 0~120 px | 24 | 位移类预设的移动距离 |
| `stagger` | 0~400 ms | 80 | 「子项依次…」的相邻子项间隔 |
| `once` | `1` / `0` | `1` | 只播一次 / 每次进入都播（循环预设忽略） |

> - 越界或非数字由服务端收敛（`99999`→`4000`、`"abc"`→默认值），接口层不必替运营兜底；
> - 「子项依次…」作用于 `.site-grid` / `.site-bento` / `.site-steps` / `.site-gallery` 等容器的直接子项；
> - `hero` 自带的 `reveal`（`fade` / `words` / `none`）是区块自身行为，**不是** `motion`；同一块建议只留一个"主角"；
> - 安全底线：内容不靠动效显示（没有"默认 `opacity: 0`"），禁用 JS、动画不支持、
>   `prefers-reduced-motion: reduce` 时正文完整可读。
>
> 生效判据：前台源码出现 `class="site-block-scope site-motion"` 与 `data-motion="…"`；
> 没配动效的区块不输出 `site-motion`（惰性，不影响现有观感）。

#### 5.1.1 选择速查（写之前先看这条）

`stagger-up` / `stagger-zoom` **只对 15 个容器类的直接子项生效**：
`.site-grid`、`.site-bento`、`.site-stats`、`.site-steps`、`.site-timeline`、`.site-gallery`、`.site-logos`、
`.site-quicklinks`、`.site-downloads`、`.site-faq`、`.site-accordion`、`.site-spec`、`.site-list`、`.site-story`、
`.site-carousel__track`。
44 个区块里 **24 个含这些容器**（`feature-grid`、`bento`、`stats`、`counter`、`logo-wall`、`testimonials`、
`testimonial-slider`、`team`、`spec-table`、`pricing`、`pricing-toggle`、`download`、`steps`、`timeline`、
`gallery`、`carousel`、`faq`、`accordion`、`quick-links`、`module-tabs`、`sticky-story`、`case-list`、`news-list`、
`content-list`）；**其余区块配 stagger 会完全不播**（不报错，页面静止）。

| 场景 | 用 | 不要用 |
|---|---|---|
| 首屏（大图/视频 + 标题） | `fade-up` + `trigger=load`，或 `clip-up`（通栏大图） | `blur-in`（文字块）、`pulse`、与 `hero.reveal` 叠加 |
| 卡片墙 / 步骤 / 图集 / 价格 / 评价 | `stagger-up`（图标型 `stagger-zoom`） | 整块 `fade-up`（浪费容器）、`flip-up`（卡片多会晕） |
| 数据条 / Logo 墙 | `stagger-up`（`stagger` 60~80ms） | `pulse`、`distance` > 24 |
| 长正文 / 表格 / 表单 / 地图 | `fade` 或 `fade-up` | 位移 > 24、`zoom-*`、`blur-in` |
| 视频 / 通栏大图 | `clip-up`（不改透明度） | `zoom-*`、`blur-in` |
| 轮播 / 评价轮播 / 钉住叙事 | 不配，或只 `fade` | `stagger-*`（track 与滚动归 JS 管） |
| 唯一主按钮 / 活动标签 | `pulse`（全页 ≤1，可 `trigger=hover`） | 多处 `pulse`/`float` |
| 页脚 / 导航 / 悬浮联系 | 不配，或 `fade` | 任何位移 |

**页级配额**：一页 2~3 块有动效；`load` ≤1；`hover` ≤1；`click` ≤1；循环预设全页 ≤1；相邻块不同方向。
长列表 >12 个子项时错峰延迟会封顶（编号上限 12），改大 `stagger` 或换整块动效。

---

## 6. 内容与分类

| 方法 | 路径 | 说明 |
|---|---|---|
| GET | `/sites/{site}/contents` | 列表（`type`/`category_id`/`status`/`keyword`/`due`/分页） |
| POST | `/sites/{site}/contents` | 新建 |
| GET | `/contents/{id}` | 详情 |
| PUT | `/contents/{id}` | 修改（PATCH 语义） |
| DELETE | `/contents/{id}` | 软删除 |
| POST | `/contents/{id}/publish` | 发布（可带 `publish_at`） |
| POST | `/contents/{id}/unpublish` | 下线 |
| POST | `/sites/{site}/contents/batch` | 批量 `create/update/publish/unpublish/delete` |
| POST | `/sites/{site}/contents/import` | 批量导入（`dry_run`/`mode`/`categories`/`items`） |
| GET | `/sites/{site}/contents/export` | 导出（最多 1000 条） |
| GET | `/sites/{site}/categories` | 分类树 |
| POST | `/sites/{site}/categories` | 新建分类 |
| PUT | `/categories/{id}` | 修改分类 |
| DELETE | `/categories/{id}` | 删除分类（有子分类拒绝；内容引用置 0） |

内容字段：`type`、`title`、`slug`、`category_id`、`category`（旧文本）、`cover`、`summary`、`body`、`status`、`publish_at`、`sortid`、`rating`、`client`、`result`、`source`、`author`。

`type` 取值以 `GET /system/catalog` 的 `content_types` 为准（当前 1~10）。

---

## 7. 菜单

| 方法 | 路径 | 说明 |
|---|---|---|
| GET | `/sites/{site}/menus` | 树（header/footer） |
| PUT | `/sites/{site}/menus` | 整组替换（传哪个位置替换哪个） |
| POST | `/sites/{site}/menus/item` | 新增单条 |
| PUT | `/menus/{id}` | 修改单条 |
| DELETE | `/menus/{id}` | 删除（级联子项） |

菜单字段：`parent_id`、`title`、`url`、`target`（`_self`/`_blank`）、`position`（`header`/`footer`）、`sortid`、`status`。

---

## 8. CSS

| 方法 | 路径 | 说明 |
|---|---|---|
| GET | `/sites/{site}/css` | 片段列表（`page_slug`/`status`） |
| POST | `/sites/{site}/css` | 新建片段 |
| GET | `/sites/{site}/css/compiled?page=` | 编译结果（与前台同口径） |
| GET | `/css/{id}` | 详情 |
| PUT | `/css/{id}` | 修改 |
| DELETE | `/css/{id}` | 软删除 |
| POST | `/css/validate` | 只校验语法 |

CSS 字段：`title`、`content`、`page_slug`（空=全站）、`block_key`（需同时给 page_slug）、`status`、`sortid`。

---

## 9. JS

| 方法 | 路径 | 说明 |
|---|---|---|
| GET | `/sites/{site}/js` | 片段列表（`page_slug`/`status`） |
| POST | `/sites/{site}/js` | 新建片段 |
| GET | `/sites/{site}/js/compiled?page=` | 编译结果（与前台 `/Js/site` 同口径） |
| GET | `/js/{id}` | 详情 |
| PUT | `/js/{id}` | 修改 |
| DELETE | `/js/{id}` | 软删除 |
| POST | `/js/validate` | 只校验结构，不执行代码 |

JS 字段：`title`、`content`、`page_slug`（空=全站；也允许 `category`/`detail`/`search` 伪页面）、`block_key`（只写进编译注释，不做 CSS 式作用域）、`status`、`sortid`。

`POST /js/validate` 返回 `{ok,errors,warnings,bytes,lines}`；检查括号/字符串/注释闭合，并对 `document.write`、`eval`、`new Function`、`innerHTML=`、`localStorage` 给 warning。不是完整 parser，复杂脚本仍要浏览器实测。

前台：`GET /siteweb/Js/site?site={code}&page={slug}`，`application/javascript`，保存后 URL 版本号变化。

---

## 10. 上传

| 方法 | 路径 | 说明 |
|---|---|---|
| POST | `/upload/image?site={code}` | 图片上传（multipart，字段 `file`） |
| POST | `/upload/file?site={code}` | 普通文件上传 |
| GET | `/upload/files?site={code}` | 已上传文件列表 |

图片会按 `ImageSanitizer` 校验并按配置重编码为 JPG；文件落 `public/uploads/site/{code}/{Ym}/`，返回 `/uploads/site/{code}/…`。

---

## 11. 回收站

| 方法 | 路径 | 说明 |
|---|---|---|
| GET | `/recycle/list?type=page&site=` | 回收站列表 |
| POST | `/recycle/restore` | 还原一条（`type`/`id`） |

`type`：`site` / `page` / `block` / `content` / `category` / `menu` / `css` / `js` / `domain`。

---

## 12. 常见响应

成功：

```json
{"status":"200","msg":"操作成功","data":{...}}
```

业务失败：

```json
{"status":"201","msg":"页面不存在或已删除：99"}
```

列表：

```json
{"status":"200","msg":"操作成功","data":{"rows":[],"total":0,"page":1,"limit":20,"pages":0}}
```
