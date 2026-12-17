# 蓝图（blueprint）schema 与建站示例

> 接口：`POST /api/sites/apply`
> 用途：把"一个站点的完整定义"一次写入；可反复执行（幂等）。
> 推荐流程：`dry_run=1` 校验 → 改 `dry_run=0` 落库 → `publish` → `health`。

---

## 1. 顶层结构

```json
{
  "dry_run": 1,
  "mode": "merge",
  "prune_blocks": 0,
  "blueprint": {
    "site": {},
    "domains": [],
    "categories": [],
    "pages": [],
    "menus": {},
    "contents": [],
    "css": []
  }
}
```

| 字段 | 必填 | 说明 |
|---|---|---|
| `dry_run` | 否 | `1` 只校验不写库；默认 `0` |
| `mode` | 否 | `merge`（默认，按 code/slug/key 命中更新）或 `create`（已存在则报错） |
| `prune_blocks` | 否 | `1` 时清掉"本页本次未提交"的放置（只删放置，不删区块）；默认 `0` |
| `blueprint` | 是 | 也可把 `site/pages/...` 直接放顶层（少一层嵌套） |

`blueprint` 内部字段：

| 字段 | 必填 | 说明 |
|---|---|---|
| `site` | 是 | 站点主体（`name`、`code` 必填） |
| `domains` | 否 | 域名绑定 |
| `categories` | 否 | 内容分类（可嵌套 `children`） |
| `pages` | 否 | 页面 + 区块树 |
| `menus` | 否 | `header`/`footer` 菜单树（传了哪个位置替换哪个） |
| `contents` | 否 | 内容列表（可引用 `category_slug`） |
| `css` | 否 | 站点/页面/区块 CSS 片段 |

---

## 2. `site`

```json
{
  "name": "示例展会营销系统",
  "code": "expo",
  "theme_code": "expo",
  "layout_key": "default",
  "default_lang": "zh-cn",
  "logo": "/uploads/site/expo/202612/logo.png",
  "phone": "400-123-4567",
  "email": "hi@example.com",
  "address": "广州市…",
  "icp": "粤ICP备…",
  "seo_title": "…",
  "seo_keywords": "…",
  "seo_description": "…",
  "status": 1,
  "sortid": 0
}
```

- `code`：小写字母开头，2~32 位 `[a-z0-9_-]`；用于 `?site=code` 与图片目录。
- `theme_code`：必须是 `GET /system/catalog` 的 `themes[].key`，或 `default`。
- `layout_key`：必须是 `layouts[].key`，或 `default`（跟随主题）。
- 幂等：按 `code` 命中；命中则更新，未命中则新建。

---

## 3. `domains`

```json
[
  {"domain": "www.example.com", "is_primary": 1, "status": 1},
  {"domain": "example.com", "is_primary": 0, "status": 1}
]
```

- 只填主机名（不要 `https://`、路径、端口）；服务端会剥掉这些。
- `is_primary=1` 会先把本站其它域名置 0。
- 域名全局唯一；已被其它站点占用会报错。

---

## 4. `categories`

```json
[
  {
    "name": "制造业",
    "slug": "manufacturing",
    "content_type": 1,
    "sortid": 10,
    "seo_title": "制造业案例",
    "seo_description": "…",
    "children": [
      {"name": "汽车零部件", "slug": "auto-parts"}
    ]
  }
]
```

- `content_type`：`0`=全部类型可用，`1`=案例，`2`=新闻……（与 `site_content.type` 对齐）。
- 幂等：按 `(site_id, slug)` 命中。
- 内容通过 `category_slug` 引用；分类不存在会报错。

---

## 5. `pages` 与区块树

```json
[
  {
    "title": "首页",
    "slug": "home",
    "is_home": 1,
    "layout_key": "default",
    "status": 1,
    "sortid": 0,
    "seo_title": "…",
    "seo_keywords": "…",
    "seo_description": "…",
    "blocks": [
      {
        "block_type": "nav",
        "block_key": "nav-main",
        "title": "主导航",
        "region": "header",
        "config": {"cta_text": "预约演示", "cta_url": "/p/contact"}
      },
      {
        "block_type": "hero",
        "block_key": "hero-home",
        "title": "首屏",
        "region": "main",
        "config": {
          "eyebrow": "展会营销",
          "title": "让每一次展会都留下线索",
          "subtitle": "展前邀约、展中识别、展后跟进",
          "image": "/uploads/site/expo/202612/hero.jpg",
          "ctas": [
            {"text": "预约演示", "url": "/p/contact", "style": "primary"}
          ]
        },
        "children": [
          {
            "block_type": "feature-grid",
            "block_key": "feature-home",
            "region": "main",
            "config": {
              "title": "三件事",
              "items": [
                {"title": "展前邀约", "desc": "…"},
                {"title": "展中识别", "desc": "…"},
                {"title": "展后跟进", "desc": "…"}
              ]
            }
          }
        ]
      }
    ]
  }
]
```

### 5.1 页面字段

| 字段 | 必填 | 说明 |
|---|---|---|
| `title` | 是 | 页面标题 |
| `slug` | 是 | 小写 `[a-z0-9_-]`；首页建议 `home`；频道页外壳用频道名（`cases`/`news`/`products`…） |
| `is_home` | 否 | `1` 设为首页；会取消其它页面的首页标记 |
| `default_scope` | 否 | 三层继承的默认来源用途：`site`（站点默认）/ `channel`（频道列表默认）/ `detail`（详情页默认）/ `page`（普通页面默认）；留空=普通页面。每站每种用途只保留一页，设置新的会自动解除旧的（2026-12-03） |
| `layout_key` | 否 | 骨架；默认 `default` |
| `status` | 否 | `1` 发布 / `0` 草稿；默认 `1` |
| `blocks` | 否 | 区块数组，或按区域分组（见 5.3） |

> **默认继承**：`header`/`banner`/`footer` 在某页没配时，按「本页用途默认页 → 站点默认页（未设=首页）」继承；
> 单页可 `PUT /pages/{id}` 传 `inherit_off` 缺省不开放（后台编排面板维护），要"该页不继承"用面板开关或直接
> 放一个区块覆盖。`main`/`aside-*` 不参与继承。

### 5.2 区块字段

| 字段 | 必填 | 说明 |
|---|---|---|
| `block_type` | 是* | 44 种类型之一；布局容器不填 |
| `block_key` | 建议 | 同站点唯一；用于 CSS 作用域与幂等匹配。不填会自动生成，但 `prune_blocks=1` 时会跳过清理 |
| `title` | 否 | 后台显示名 |
| `region` | 否 | `header/banner/main/aside-left/aside-right/footer`；子区块默认继承父级。`banner` = 主区之上的通栏横幅（频道/列表页替代自动标题条） |
| `config` | 否 | 按区块契约；必填项缺失会报错。可选附加动效键 `motion`（见 `api-reference.md` §5.1） |
| `status` | 否 | `1`/`0` |
| `node_type` | 否 | `block`（默认）或 `layout` |
| `layout_type` | 布局必填 | `stack/grid/split/container/tabs/collapse` |
| `cols` | 否 | 布局列数 1~4 |
| `children` | 否 | 子区块（父子必须同区域） |

> **跨页复用**：同一个 `block_key` 可以出现在多个页面的 `blocks` 里，表示"同一个区块放在多页"。
> 复用要求 `block_type` + `config` 完全一致；不一致会报"block_key 重复且定义不一致"。
> 放置关系按 `(block_id, page_id)` 分别建立，互不影响。
>
> **动效**：区块可选 `config.motion`（简写 `"fade-up"` 或完整对象，15 个预设）；
> 跨页复用时 `config` 必须完全一致，`motion` 也算在内。清单见 `api-reference.md` §5.1。

\* `node_type=layout` 时 `block_type` 留空。

### 5.3 两种 `blocks` 写法

顺序数组（推荐，能用 `children` 表达嵌套）：

```json
"blocks": [
  {"block_type": "nav", "region": "header", ...},
  {"block_type": "hero", "region": "main", ...}
]
```

按区域分组（扁平，不能嵌套容器）：

```json
"blocks": {
  "header": [{"block_type": "nav", ...}],
  "main": [{"block_type": "hero", ...}],
  "footer": [{"block_type": "copyright", ...}]
}
```

### 5.4 布局容器

```json
{
  "block_id": 0,
  "temp_id": "grid1",
  "node_type": "layout",
  "layout_type": "grid",
  "cols": 2,
  "region": "main",
  "parent_id": 0,
  "title": "两栏",
  "children": [
    {"block_type": "image-text", "block_key": "it-1", "region": "main", "config": {…}}
  ]
}
```

> 蓝图里不需要 `temp_id`/`block_id`；这是 `PUT /pages/{id}/layout` 的写法。蓝图只写 `node_type/layout_type/cols/children`。

---

## 6. `menus`

```json
{
  "header": [
    {"title": "首页", "url": "/"},
    {"title": "产品", "url": "/products"},
    {"title": "案例", "url": "/cases"},
    {"title": "关于", "url": "/p/about"},
    {"title": "联系", "url": "/p/contact"}
  ],
  "footer": [
    {"title": "关于", "url": "/p/about"},
    {"title": "备案", "url": "https://beian.miit.gov.cn/", "target": "_blank"}
  ]
}
```

- 传了哪个位置就**整体替换**哪个位置；没传的位置保持不动。
- 二级菜单用 `children`；`url` 可写 `#` 作为父项占位。
- 禁止 `javascript:`/`data:`/`vbscript:`。

---

## 7. `contents`

```json
[
  {
    "type": 1,
    "title": "某汽车零部件企业：交付周期缩短 40%",
    "slug": "auto-parts-delivery-40",
    "summary": "…",
    "body": "<p>…</p>",
    "cover": "/uploads/site/expo/202612/case-01.jpg",
    "category_slug": "auto-parts",
    "client": "某汽车零部件企业",
    "result": "交付周期缩短 40%",
    "rating": 5,
    "status": 1,
    "publish_at": "2026-12-20 10:00:00",
    "sortid": 10
  }
]
```

- 幂等：按 `(site_id, slug)` 命中更新。
- `category_slug` 必须在 `categories` 或数据库已有分类中。
- `body` 会经 `purify_html`（剥 script/iframe/事件属性）。
- `publish_at` 未来时间 = 到点自动可见。

---

## 8. `css`

```json
[
  {
    "title": "首页品牌微调",
    "page_slug": "",
    "block_key": "",
    "content": ":root{--color-brand:#0f766e;}",
    "status": 1,
    "sortid": 10
  },
  {
    "title": "关于页留白",
    "page_slug": "about",
    "content": ".site-main{padding-top:32px;}"
  }
]
```

- `page_slug` 空 = 全站；非空 = 仅该页。
- `block_key` 非空时必须同时给 `page_slug`，且该区块在本页有放置。
- 幂等：按 `(site_id, title)` 命中更新。

---

## 9. 完整最小示例（新建一个站）

```json
{
  "dry_run": 0,
  "mode": "merge",
  "blueprint": {
    "site": {
      "name": "示例科技",
      "code": "example-tech",
      "theme_code": "nova",
      "layout_key": "default",
      "seo_title": "示例科技 · 官网",
      "seo_description": "用一句话说清业务"
    },
    "pages": [
      {
        "title": "首页",
        "slug": "home",
        "is_home": 1,
        "blocks": [
          {"block_type": "nav", "block_key": "nav-main", "region": "header", "config": {"cta_text": "联系我们", "cta_url": "/p/contact"}},
          {"block_type": "hero", "block_key": "hero-home", "region": "main", "config": {"title": "示例科技", "subtitle": "一句话价值主张", "ctas": [{"text": "预约演示", "url": "/p/contact", "style": "primary"}]}},
          {"block_type": "copyright", "block_key": "copyright-main", "region": "footer", "config": {}}
        ]
      },
      {
        "title": "关于我们",
        "slug": "about",
        "blocks": [
          {"block_type": "rich-text", "block_key": "about-intro", "region": "main", "config": {"title": "关于我们", "html": "<p>公司简介。</p>"}}
        ]
      }
    ],
    "menus": {
      "header": [
        {"title": "首页", "url": "/"},
        {"title": "关于", "url": "/p/about"}
      ]
    }
  }
}
```

---

## 10. 幂等与冲突

| 对象 | 命中键 | 重复 apply 的行为 |
|---|---|---|
| 站点 | `site.code` | 更新 |
| 页面 | `(site_id, slug)` | 更新标题/骨架/SEO/状态 |
| 区块 | `(site_id, block_key)` | 更新类型/参数/区域/状态 |
| 放置 | `(block_id, page_id)` | 更新区域/父级/排序 |
| 分类 | `(site_id, slug)` | 更新 |
| 内容 | `(site_id, slug)` | 更新 |
| CSS | `(site_id, title)` | 更新 |
| 域名 | `domain` | 更新归属/主域名/状态 |

冲突处理：

- 页面/内容/分类 slug 重复（含回收站占位）→ `201`，提示"已存在（该值在回收站里占着唯一槽…）"。
- 域名被其它站点占用 → `201`。
- 区块 `block_key` 重复（同一站点）→ `201`。
- `mode=create` 且站点已存在 → `201`，不会覆盖。

---

## 11. 干跑与错误

`dry_run=1` 返回：

```json
{"status":"200","msg":"蓝图校验通过（未写库）","data":{
  "dry_run":true,"mode":"merge",
  "site":{"code":"example-tech","action":"create"},
  "counts":{"pages":2,"blocks":3,"contents":0,"categories":0,"menus":2,"css":0,"domains":0},
  "warnings":[]
}}
```

正式 apply 返回：

```json
{"status":"200","msg":"蓝图已应用","data":{
  "dry_run":false,
  "site":{...},
  "summary":{
    "site":"created",
    "pages":{"created":2,"updated":0},
    "blocks":{"created":3,"updated":0},
    "placements":{"created":3,"updated":0},
    "contents":{"created":0,"updated":0},
    "categories":{"created":0,"updated":0},
    "menus":2,
    "css":{"created":0,"updated":0},
    "domains":{"created":0,"updated":0}
  },
  "warnings":[]
}}
```

常见错误：

| 消息 | 原因 |
|---|---|
| `blueprint.site.code 必须是小写字母开头…` | code 格式不对 |
| `主题包不存在` / `骨架不存在` | 不在 catalog 里 |
| `页面 slug 重复` | 同批 pages 里重复 |
| `区块 block_key 重复` | 同批 blocks 里重复 |
| `blocks[i].block_type 不存在` | 类型拼错 |
| `区块 hero 缺少必填参数：title` | config 缺必填 |
| `categories[i].slug 重复` | 分类重复 |
| `contents[i].category_slug 不存在` | 分类没声明 |
| `css[i] 语法异常` | 花括号/引号未闭合 |
