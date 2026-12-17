# 排障总表（Troubleshooting）

> 适用：用本技能包建站/改站/发内容时的报错与"看起来没生效"。
> 用法：**连不上/没账号先看 §0**；能连通再看 §1 信封规则，到 §2 查状态码，最后按 §3 的症状表定位。
> 每一条都给「判据命令 → 修法」；照着跑，不要凭感觉改。

---

## 0. 连不上 / 没账号：先看这节

> 这一节判的是"环境到底能不能用"，不是"接口写错了没"。判据只有一条命令：
> `php scripts/siteapi.php doctor --json --out=env-doctor.json`（退出码 0=E0/E1、3=E2、4=E3）。

| 症状 | 判据 | 处理 |
|---|---|---|
| 所有请求 `Failed to connect` / 超时 | doctor 的 `probes[]` 全部 `reachable=false` | 按 `SKILL.md` §1.1 逐级自举：要 API 根 → 本机站群 → 自带演练服务；仍不通按 §19.5 出 `blocked-report.json` |
| 能连通但 `status=201 token不能为空` / `HTTP 401` | 有没有登录、token 是否过期 | 重新 `POST /auth/login`；别手工拼 token |
| 能连通但 `HTTP 404` | API 根少了 `/api`、多了斜杠、或站点 code 写错 | 先 `GET {API根}/system/health` 验根，再 `GET /sites` 验 code |
| 不知道是什么产品/账号有什么权限 | `GET /api/meta`、`GET /api/auth/me` | 看 `product`、`sites[].level`、`is_super`、`tenant.api_enabled`；旧版没有这些字段时按登录响应和 OpenAPI 人工确认 |
| health 返回 `data.mock=true` | 打到了演练服务（E2） | 这是演练环境，**不是生产**：产物只能标 `evidence_level=mock`，禁止对外说"已上线" |
| 没有账号（`blockers` 含 `NO_CREDENTIAL`） | doctor 的 `auth.ok=false` 且无 token | 向平台方索取；先要跑通链路可用演练服务（任意非空账号即可登录） |
| 有诊断结论但没有响应原文 | `evidence/` 目录是空的 | 视为未执行；按 §19.2 补原文，或改写成 `not_run` |

**三条不要**：不要手写"看起来像响应"的 JSON；不要把 `failed=0`/`pending=4`/`score≥90` 当默认值填；不要在没有任何响应时勾选发布前检查清单。

---

## 1. 先看信封：HTTP 200 不等于成功

所有接口都返回同一个信封：

```json
{"status":"200","msg":"…","data":…}
```

- **成功判据是 `status == "200"`**（字符串），不是 HTTP 状态码；
- 业务失败返回 `status=201`（**HTTP 仍然是 200**）—— 这是最常见的误判来源：
  「curl 明明 200，为什么什么都没变？」→ 去看 `status` 和 `msg`。

```bash
# 一眼看结果（不要只 -o /dev/null 看 HTTP 码）
curl -sS -X POST "$GT_API_BASE/sites/apply" -H "Authorization: Bearer $TOKEN" \
  -H 'Content-Type: application/json' --data-binary @blueprint.json \
  | sed -n 's/.*"status":"\([^"]*\)".*"msg":"\([^"]*\)".*/status=\1 msg=\2/p'
```

---

## 2. 状态码与 HTTP 码

| 码 | 含义 | 处置 |
|---|---|---|
| `status=200` | 成功 | — |
| `status=201` | **业务失败**（HTTP 200） | 读 `msg`：多数是参数/契约/状态冲突，按提示改 |
| `status=101` | token 过期（2 小时） | `POST /auth/login` 重新登录，重试当前这一步 |
| `status=102` | token 失效或已注销 | 同上；若刚调过 `/auth/refresh`，那就是它作废了旧 token |
| `code=AUTH_REQUIRED` | 未带 token | 登录后重试当前步骤 |
| `code=TOKEN_INVALID` | token 无效/过期/注销 | 重新登录；不要调 `/auth/refresh` |
| `code=ACCOUNT_UNAVAILABLE` | 账号不存在/已停用/已删除 | 联系平台方 |
| `code=SITE_FORBIDDEN` | 站点不存在或账号无站点权限 | 用 `GET /auth/me` 核对站点 code；需要就找平台方授权 |
| `code=SITE_LEVEL_REQUIRED` | 站点档位不足 | 看响应 `data.required_level` / `current_level`；只读/可写/管理档对应不同操作 |
| `code=SUPER_ONLY` | 仅平台管理员可做（新建站点/主题文件等） | 联系平台方，不要换路径重试 |
| `code=NODE_FORBIDDEN` | 角色节点权限不足 | 平台方调整角色 |
| `code=ACTION_UNKNOWN` | 动作名未在服务端登记 | 用 OpenAPI 的 `x-action-key` 核对/升级技能包 |
| `code=FEATURE_NOT_ENABLED` 或 `api_trial_*` / `api_not_enabled` | SaaS 套餐未开放 API | 到站点后台「套餐与续费」领取试用或升级；不要反复登录重试 |
| `HTTP 401` | 未带/带错 Authorization 头 | 检查 `Bearer <token>` 拼写与是否为空 |
| `HTTP 404` | 路径或站点 code 写错 | `GET /system/catalog` 对路径；`GET /auth/me` 对站点 |
| `HTTP 422` | 参数与契约不符 | 回 `references/api-reference.md` 对字段；用 `POST /blocks/validate` 干跑 |
| `HTTP 429` | 限流 | 退避重试（≥2s 起，指数退避）；批量任务串行或低并发 |
| `HTTP 5xx` | 服务端异常 | 记录**请求路径 + 请求体 + 响应原文 + 时间**，报平台方 |

> **不要调 `POST /auth/refresh`**：它立即作废当前 token，多进程共用会互相踢下线（见 README 认证三铁律）。

---

## 3. 按症状定位

### 3.1 建站 / 蓝图

| 症状 | 判据 | 修法 |
|---|---|---|
| `apply` 返回 `status=201` 说缺必填 | 看 `msg` 点名的字段 | 按 `references/blueprint-schema.md` 补；先 `dry_run=1` |
| 区块报「未知区块类型」 | `GET /system/catalog` 的 `block_types` 有没有该 type | 换成 catalog 里的类型（类型名区分连字符） |
| 复用 `block_key` 报「定义不一致」 | 同一 `block_key` 在多页出现时 `block_type` + `config` 必须完全一致 | 要么改成一致的配置，要么换 `block_key` |
| 蓝图删了区块，页面还有 | `GET /pages/{id}/layout` | 放置关系是独立的：`DELETE /blocks/{id}/placement?page_id=`；同时从蓝图里删定义，否则下次 `apply` 又放回 |
| `dry_run` 报了 `warnings` | `warnings[]` 内容 | 未知键/提示项，逐条判断"改"还是"确认无误后忽略" |
| 首页重复渲染了全站区块 | 页面没显式写 `page`/放置，落到了 home | 显式声明目标页；按后缀（`-home`/`-product`）严格匹配 |

### 3.2 内容

| 症状 | 判据 | 修法 |
|---|---|---|
| 到点不出现 | ① `publish_at` 是否已过 ② 格式/时区 ③ `status` ④ 整页缓存 | 改 `publish_at`；`status` 保持 1；`POST /sites/{site}/schedule/run` 清缓存后带 `?r=` 复验 |
| **提前露出** | `publish_at` 是否留空 | **留空 = 立即可见**；要排期就写未来时间 |
| 同 slug 重建报「已存在」 | 内容删除是**软删** | 先 `POST /recycle/restore` 还原，或换 slug |
| 导入时 `failed` 不为 0 | `results[].msg` 逐条看 | 单条失败不影响其它条；按 msg 修该条后重跑（幂等） |
| 列表页缺封面/摘要 | `GET /sites/{site}/contents?type=…` | 补 `cover`（站内或 https）与 `summary`（30~80 字） |
| 正文里出现本机地址/调试参数 | 内容检查规则 C13 | 改成正式域名或相对路径（会被 AI 与搜索引擎当正式 URL） |

### 3.3 样式与脚本（CSS / JS）

| 症状 | 判据 | 修法 |
|---|---|---|
| 改了 CSS 前台没变 | `GET /sites/{site}/css/compiled?page=` 看编译结果 | 确认 `page_slug`/`status`；`publish` 或 `cache/purge` 清缓存；浏览器硬刷新 |
| 桌面端整段样式失效 | 规则是否误写进 `@media` | 桌面规则放顶层，媒体查询里只写覆盖值（写在 `@media` 内即使 `!important` 也不参与） |
| JS 不生效 | `GET /sites/{site}/js/compiled?page=` | 检查 `page_slug`（`category`/`detail`/`search` 是允许的伪页面）与 `status`；`POST /js/validate` 先过结构校验 |
| 改主题文件没生效 | 主题是只读层 | 站点级覆盖优先：`tokens.css` 变量 → 主题包 → 站点/页面/区块 CSS |
| 区块样式串了别的区块 | `block_key` 是否唯一 | 同站唯一；CSS 片段可挂 `block_key` 限定作用域（需同时给 `page_slug`） |

### 3.4 发布与缓存

| 症状 | 判据 | 修法 |
|---|---|---|
| 发布后前台没变化 | 是否被整页缓存（TTL 60 秒） | `publish` 已会失效；急看加 `?r=<时间戳>` |
| 图片换了还是旧图 | 同名文件 30 天强缓存 | **改文件名**（或 `?v=YYYYMMDD`），不要原地覆盖 |
| 发布报错/超时 | 响应原文 | 记录并报平台方；发布是幂等的，可重试 |
| 想回退到上一版 | `GET /sites/{site}/publish` 看快照 | 用最近快照回滚；重要变更前先 `publish` 留快照 |

### 3.5 权限与站点范围

| 症状 | 判据 | 修法 |
|---|---|---|
| 站点不存在/被拒（`code=SITE_FORBIDDEN`） | `GET /auth/me` 的站点列表 | 账号只被授权部分站点；要新站点找平台方，不要用别的 code 试 |
| 能读不能写（`code=SITE_LEVEL_REQUIRED`） | 站点档位（只读/可写/管理）与响应 required/current | 写操作需「可写」，发布/删站/改域名需「管理」；动作所需档位看 OpenAPI `x-required-site-level` |
| 新建站点被拒（`code=SUPER_ONLY`） | 是否列表/主题文件等平台级动作 | 只有平台管理员能做；普通账号不要重试 |
| 账号没权限但不知差什么 | `POST /auth/can` `{site,action}` | 按 `allowed=false` 的 `code` 与 `current_level/required_level` 给用户下一步 |
| 当前套餐未开放 API | `/auth/me` 的 `tenant.api_enabled=false`；`code=api_trial_*` | 到站点后台「套餐与续费」领取试用或升级；不要反复重试登录 |
| 图片上传 403 | `POST /upload/image?site={code}` | 站点不在授权范围，或文件类型/大小不符 |

### 3.6 结构化数据与 GEO（可选能力）

| 症状 | 判据 | 修法 |
|---|---|---|
| 页面没有 JSON-LD | 源码搜 `application/ld+json` | 独立模板必须各自输出（列表/详情页易漏）；FAQ 结构化数据必须用 `faq` 区块 |
| `sameAs` 为空 | JSON-LD 的 `Organization` | 社交主页要放在**页脚菜单或 footer-links 区块**（正文里不会被提取） |
| `llms.txt` 内容少 | `GET /{域名}/llms.txt` | 它取站点 `seo_description` + 页面/频道/最新内容（≤30 条），把标题与简介写清即可 |

---

## 4. 报障前先收集这 6 样

1. 站点 `code`（或 id）；
2. 请求方法与完整路径（含查询串）；
3. 请求体（**去掉口令与 token**）；
4. 响应原文（`status` + `msg` + `data` 的相关片段）；
5. 发生时间（含时区）；
6. 你期望的结果与实际结果。

> 有这 6 样，绝大多数问题一次就能定位；只发一句"不行/报错了"会来回好几轮。
