# 运维手册：发布、自动更新、巡检、备份与回滚

> 适用：站点上线后日常运维。所有命令以 `/api` 为入口；本地示例用 `?site=code`，生产用绑定域名。

---

## 1. 发布模型（先理解再操作）

```
内容/区块/页面保存
   ↓
前台整页缓存键 = md5(站点 + URL + 数据指纹)
   数据指纹 = MAX(site_content.update_time).MAX(site_block.update_time).MAX(site_page.update_time)
   ↓
保存即换键；旧缓存靠 60 秒 TTL 淘汰
   ↓
publish / schedule/run 额外清空 服务端页面缓存（publish 会自动失效）（立即生效）
```

结论：

- **不需要每次手动发布**：普通保存最多 60 秒自动可见；
- **需要立即生效**（活动上线、紧急改文案）→ `POST /sites/{site}/publish`；
- **定时内容**：`status=1` + `publish_at` 未来时间，到点自动可见；
- **清缓存不会重建**：下一次访问会重新渲染并写入新缓存。

---

## 2. 常规发布流程

1. `GET /sites/{site}/health` → 无 `error`，score ≥ 90；
2. `POST /sites/{site}/publish`；
3. 验证：
   ```bash
   curl -s -o /dev/null -w "%{http_code}\n" "$FRONT/?site=$CODE"
   curl -s "$FRONT/?site=$CODE" | grep -o "<title>[^<]*"
   curl -s -o /dev/null -w "%{http_code}\n" "$FRONT/p/about?site=$CODE"
   curl -s -o /dev/null -w "%{http_code}\n" "$FRONT/c/case-slug?site=$CODE"
   curl -s "$FRONT/sitemap.xml?site=$CODE" | head
   ```
4. 记录发布：`GET /sites/{site}/publish`（最近 20 条）。
5. 改了站点显示开关（`extra.translate` 自动翻译 / `extra.image_template` 图片模板）也要走一次 `publish` 清缓存；
   旧页面最多还会缓存 60 秒。

---

## 3. 定时发文（排期到点自动上线）

> 机制：`status=1` + **未来** `publish_at` = 到点自动可见（前台按 `publish_at <= now` 过滤）；
> 定时任务**不改数据**，只负责清整页缓存。完整 SOP 见仓库 `docs/site-scheduled-publishing-sop.md`。

### 3.1 排期（写 / 改）

- 新建：`POST /sites/{site}/contents` 带 `publish_at`（`Y-m-d H:i:s`，时区 `Asia/Shanghai`）；
- 批量：`POST /sites/{site}/contents/import`，每条 `items[]` 都带 `publish_at`；先 `dry_run=1`，`failed` 必须为 0；
- 改期：`POST /contents/{id}/publish` body `{"publish_at":"2026-12-20 09:00:00"}`（PATCH 语义，不动其它字段）；
- **`publish_at` 留空 = 立即可见**；不要写 `status=0` 再人工改（会变成"忘了改就不上线"）；
- 排期前先定内容日历：日期 / 站点 / 类型 / 标题 / slug / 发布时刻 / 责任人；时刻取整点（如 09:00、16:00）。

### 3.2 观测（看）

- `GET /sites/{site}/schedule` → `pending`（未来）/ `published`（已到点）/ `drafts` + `counts`；
- `GET /sites/{site}/contents?due=pending`（待发布）/ `due=published`（已到点）。

### 3.3 到点检查（触发，可选但推荐）

Linux crontab：

```cron
*/5 * * * * curl -s -X POST -H "Authorization: Bearer $TOKEN" "https://your-site/api/sites/demo/schedule/run" >/dev/null
```

Windows 计划任务：

```powershell
schtasks /Create /SC MINUTE /MO 5 /TN "siteapi-schedule-demo" /TR "powershell -NoProfile -Command \"Invoke-RestMethod -Method Post -Uri 'https://your-domain/api/sites/demo/schedule/run' -Headers @{Authorization='Bearer <token>'}\"" /F
```

- 该接口只做两件事：**清整页缓存** + 回执**近 1 小时**到点项（`due` / `due_count` / `cache_cleared`）；
- **不挂也只是晚 ≤60 秒**（整页缓存 TTL）——它是体验优化，不是上线前提；但对外承诺"整点上线"的站必须挂；
- 生产建议用固定服务账号 token，并设置较长 `jwt_expire`；token 过期前轮换（个人 2 小时 token 不适合挂 cron）。

### 3.4 到点验收

```bash
# ① 队列：pending 应归零（或只剩更晚的未来项）
curl -s -H "$AUTH" "$BASE/sites/demo/schedule" | jq '.data.counts'
# ② 前台（带 ?r= 绕过整页缓存）
curl -s "https://{域}/news?r=$(date +%s)" | grep -F "当天标题"
curl -s -o /dev/null -w "%{http_code}\n" "https://{域}/c/{slug}"
```

- 判据：`counts.pending` 归零 → 列表出现该条 → 详情 200 且正文含预期段落；
- 顺带抽查 `/sitemap.xml`、`/rss.xml`、`/llms.txt` 是否已含该条（GEO 一致性，见 `references/content-playbook.md` §4.1）。

### 3.5 健康检查与排障

- `GET /sites/{site}/schedule` 的 `pending` 不应无限增长；超过 30 天未上线的排期，人工确认是否取消；
- **到点未出现**：① `publish_at` 是否已过 ② 格式/时区 ③ `status` 是否 1 ④ 整页缓存 → 改时间 / `schedule/run` / 带 `?r=` 复验；
- **提前露出**：`publish_at` 被留空（空 = 立即可见）；
- **到点后 404**：slug 与频道不匹配，或站点/页面未发布 → 核对频道路径，`POST /sites/{site}/publish`；
- **`pending` 只增不减**：多数是只写了本地库没同步线上，或年份月份写错 → 对账内容日历。

---

## 4. 巡检

### 4.1 每周

```bash
curl -s -H "$AUTH" "$BASE/sites/demo/health" | jq '{level,score,errors:.stats.errors,warnings:.stats.warnings}'
```

### 4.2 巡检码处置

| code | 级别 | 处置 |
|---|---|---|
| `SITE_DISABLED` | error | `PUT /sites/{site}` `{"status":1}` |
| `NO_PAGE` / `NO_HOME` / `HOME_EMPTY` | error | 建首页并设 `is_home=1`；加区块 |
| `BLOCK_TYPE_UNKNOWN` | error | 改为 catalog 里的类型 |
| `BLOCK_CONFIG` | error | `PUT /blocks/{id}` 补必填 config |
| `REGION_INVALID` / `PLACEMENT_ORPHAN` | error/warning | 重新 `PUT /pages/{id}/layout` |
| `THEME_UNKNOWN` / `LAYOUT_UNKNOWN` | error/warning | 换 catalog 里的主题/骨架 |
| `CSS_PAGE_MISSING` / `CSS_SYNTAX` | error | 改 `page_slug` 或修 CSS |
| `JS_PAGE_MISSING` / `JS_SYNTAX` | error | 改 `page_slug` 或修 JS；`category/detail/search` 是允许的伪页面 |
| `NO_NAV` | warning | header 放 nav |
| `CONTENT_COVER` / `CONTENT_SUMMARY` | warning | 补封面/摘要 |
| `MENU_PAGE_MISSING` | warning | 修菜单链接或建页面 |
| `MENU_CONTENT_MISSING` | warning | 菜单指向不存在的内容 `/c/...`；改链接或补内容 |
| `CONTENT_SCHEDULED` | info | 正常，等到点 |

### 4.3 每月

- 导出内容备份：`GET /sites/{site}/contents/export`；
- 备份 `/uploads/site/{code}/` 与 `发布记录`；
- 抽查 3 个页面 + 1 个详情页 + CSS/JS；
- 对外信息核对：联系方式（座机/手机/邮箱/地址）与备案号，在站点字段、联系/页脚区块、页脚菜单三处一致（只改一处页脚仍显示旧值）；
- 检查 404（前台日志/`tools/site-404-report.php`，如有）。

---

## 5. 备份与迁移

| 对象 | 方法 | 频率 |
|---|---|---|
| 内容 | `GET /sites/{site}/contents/export` | 每月 + 大改前 |
| 结构 | `GET /sites/{site}/context` 或人工维护 blueprint | 大改前 |
| 媒体 | 打包 `public/uploads/site/{code}/` | 每月 |
| 发布记录 | `GET /sites/{site}/publish` | 随项目 |
| 数据库 | 现有备份体系（`data/*.sql` / RDS 快照） | 按运维规范 |

迁移到新环境：

1. 导入数据库与 `uploads/`；
2. `POST /auth/login` 拿 token；
3. `GET /sites/{site}/health` 确认依赖；
4. 绑定域名（`POST /sites/{site}/domains`）；
5. `POST /sites/{site}/publish`；
6. 按 §2 验证。

---

## 6. 回滚

| 场景 | 动作 |
|---|---|
| 刚改错内容 | `PUT /contents/{id}` 改回；或从 `contents/export` 备份恢复 |
| 刚删错页面/内容 | `POST /recycle/restore` `{"type":"page","id":33}` |
| 刚删错区块 | `POST /recycle/restore` `{"type":"block","id":12}`，再 `PUT /pages/{id}/layout` 重排 |
| 刚删错站点 | `POST /recycle/restore` `{"type":"site","id":7}`；站点级联还原页面/区块/内容/域名，**菜单/CSS/JS 需再按 type 各还原一次** |
| CSS 改坏 | `DELETE /css/{id}` 或改回；主题文件从 `主题文件自动备份（保存时生成）` 复制回 |
| JS 改坏 | `DELETE /js/{id}` 或改回；先 `POST /js/validate` 看括号/字符串/注释是否闭合 |
| 蓝图改坏整站 | 用备份 blueprint/`context` 重新 `apply`（`mode=merge` 只更新命中的对象，不会删没提交的内容） |

> 页面/区块还原**不恢复**原放置关系；还原后必须重新编排，否则前台不显示。

---

## 7. 安全与权限

- **站点级授权**：账号 × 站点 × 档位（只读 / 可写 / 管理）。未授权的站点一律拒绝；
  新建站点仅管理员可做；一个账号可授权多站，一个站可授权多账号。
- 建议：
  - 每个 agent / 每个环境用独立账号，便于单独吊销与追溯；
  - token 只放环境变量或本地凭据文件，不要写进代码、仓库、前端页面；
  - 人员离开或换 agent 时，先停账号、再换口令。
- 上传：只允许白名单扩展名（JPG/PNG/GIF/WebP）；图片重编码去 EXIF；文件落站点隔离目录。
- 出争议时以**发布快照 + 操作记录**为准，所以每次发布前先 `publish` 留快照。

---

## 8. 故障速查

| 症状 | 检查 | 处理 |
|---|---|---|
| 前台 404 | 站点 code/域名；页面 `status`；内容 `publish_at` | `GET /sites/{site}/context`；`publish` |
| 前台 500 | 未知区块类型；模板缺失；CSS 模型报错 | `GET /sites/{site}/health`；删/改问题区块 |
| 改了没生效 | 浏览器缓存；整页缓存；`publish_at` 未来 | 硬刷新；`POST /publish` |
| 图片 404 | URL 是否 `/uploads/site/{code}/...`；文件是否存在 | 重新上传；检查 `public/uploads` 权限 |
| CSS 不生效 | `page_slug` 是否匹配；`status`；是否被 `@scope` 限定 | `GET /sites/{site}/css/compiled?page=` |
| JS 不生效 | `page_slug` 是否匹配；`status`；浏览器是否缓存旧 `js_url` | `GET /sites/{site}/js/compiled?page=`；硬刷新 |
| 菜单不显示 | `site_menu` 是否为空；`status`；`position` | `PUT /sites/{site}/menus` |
| 发布接口 200 但页面旧 | 缓存目录权限；反向代理缓存 | 清 `服务端页面缓存（publish 会自动失效）`；查 Nginx/CDN |
| 定时内容不出现 | `publish_at` 时区；`status`；服务器时间 | `date` 校对；`schedule/run` |
| token 突然失效 | 过期 / 被注销 / 账号被停 | 重新登录；仍失败联系平台方 |

---

## 9. 变更记录模板

```markdown
## 2026-12-20 首页改版
- 变更：hero 文案 + 新增 testimonials
- 接口：POST /sites/demo/apply（blueprint-v2.json，dry_run 先过）
- 发布：POST /sites/demo/publish
- 巡检：score 96，0 error
- 回滚：blueprint-v1.json / 发布记录 GET /sites/{site}/publish
```
