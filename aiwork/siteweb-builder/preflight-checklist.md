# 发布前清单（Preflight Checklist）

> 用途：`publish` 之前逐项过一遍。**每一项都要能给判据**（不是"我觉得没问题"）。
> 用法：复制成 `preflight-<site>-<日期>.md`，勾选并填判据；随交付物一起给客户。
> 与 `SKILL.md` §9.2 一致，这里是可勾选版，多了「机器可读」与「交付」两段。

---

## 零、连接与权限（5 项，不通过不进入结构与发布）

- [ ] **站点来源已确认**：本机安装（Yigsite，`localhost:9000/api`）/ 托管注册（MostUI / q0p）/ 已有站群，三者之一已由用户选定并连上
- [ ] **产品已识别**：`GET /meta` 返回 `product.code/name/edition`；旧版没有 `/meta` 时已在交付物注明
- [ ] **账号权限已确认**：`GET /auth/me` 返回当前账号与站点；本任务只操作列出的站点
- [ ] **站点档位足够**：目标站点 `level` 满足本任务所需（查看=1、内容写入=2、发布/站点设置/域名/删除=3）；写前 `/auth/can` 不返回 `allowed=false`
- [ ] **API 已开通**：SaaS 站点 `tenant.api_enabled=true`；若为 `false`，已提示用户到后台「套餐与续费」领取试用或升级，且没有把"已保存"写成"已上线"

## 一、结构与内容（10 项）

- [ ] **站点开关**：`status=1`（否则前台不可见）
- [ ] **首页存在**：有 `is_home=1` 的页面，且首页至少 3 个区块（判据：`GET /pages/{id}/layout`）
- [ ] **导航完整**：header 有 `nav` 区块；菜单项都能打开（判据：逐个点，或按 `menus` 对 `pages`）
- [ ] **页脚完整**：`footer-links` + `copyright`（含备案号，若有）
- [ ] **无死链**：菜单/正文里的站内链接都有对应页面（判据：巡检 `MENU_PAGE_MISSING` 为 0）
- [ ] **正文干净**：无占位文案（`lorem`、`示例`、`TODO`）、无本机地址、无 `?site=` 调试参数
- [ ] **数字有出处**：所有百分比/倍数/年限都能指出来源（不能指的删掉）
- [ ] **无绝对化用语**：最好/第一/唯一/国家级/保证/包过 等（判据：内容检查 C09）
- [ ] **案例与客户名**：未被授权的客户名一律匿名（「某行业企业」）
- [ ] **联系方式一致**：电话/邮箱/地址在页脚、联系页、site 配置里三处一致

## 二、样式与交互（5 项）

- [ ] **桌面端**：1440 宽截图，无横向滚动条、无错位
- [ ] **移动端**：390 宽截图，无横向滚动、输入框 ≥16px、导航可展开
- [ ] **CSS 生效**：`GET /sites/{site}/css/compiled?page=` 里能看到你的规则（不是只存了没生效）
- [ ] **JS 生效**：`GET /sites/{site}/js/compiled?page=` 同上；控制台无报错
- [ ] **动效兜底**：禁用 JS / 系统减动效偏好下，内容仍然完整可读（动效不能是显示前提）

## 三、机器可读（5 项，做 GEO 时必查）

- [ ] **`robots.txt`** 可访问（200），AI 爬虫策略符合预期
- [ ] **`llms.txt`** 可访问（200），标题/简介填过（不是默认一句）
- [ ] **`sitemap.xml`** 可访问，且能被 `robots.txt` 引用
- [ ] **`rss.xml`** 可访问（有内容频道时）
- [ ] **JSON-LD**：首页有 `Organization`+`WebSite`；FAQ 页有 `FAQPage`；详情页有 `Article`（判据：源码搜 `application/ld+json`）

## 四、发布与验收（5 项）

- [ ] **干跑通过**：蓝图 `dry_run=1` 无 error（warnings 已逐条判断）
- [ ] **发布成功**：`POST /sites/{site}/publish` 返回 `status=200`，拿到快照
- [ ] **巡检合格**：`GET /sites/{site}/health` → `level != error` 且 `score >= 90`
- [ ] **前台实测**：首页 + 1 个频道页 + 1 个详情页 + CSS + JS 全部 200（判据：`SKILL.md` §9.3 的 curl）
- [ ] **缓存已清**：改完到验收之间没有"看到旧内容"的误解（必要时带 `?r=` 复验）

## 五、交付（4 项）

- [ ] **交付物齐**：蓝图 / 内容 / CSS / JS / 素材清单 / `health` 原始响应（见 `SKILL.md` §14）
- [ ] **截图留档**：桌面 1440 + 移动 390，每个关键页各一张，存到约定目录
- [ ] **已知差异登记**：与设计稿/参考站的差异写进交接（不口头说）
- [ ] **交接单填写**：用 `handover.md` 模板，含账号、域名、发布方式、待办

---

## 判据速查（复制即用）

```bash
# 健康与巡检
curl -sS "$GT_API_BASE/sites/<site>/health"    -H "Authorization: Bearer $TOKEN"
# 发布
curl -sS -X POST "$GT_API_BASE/sites/<site>/publish" -H "Authorization: Bearer $TOKEN"
# 前台
curl -s -o /dev/null -w "%{http_code}\n" "https://<域名>/"
curl -s -o /dev/null -w "%{http_code}\n" "https://<域名>/robots.txt"
curl -s -o /dev/null -w "%{http_code}\n" "https://<域名>/llms.txt"
```

> 只勾"看起来没问题"而不跑命令，是发布事故的主要来源。
