# 变更日志

## v1.8 — 2026-12-12

补齐「上架就绪」物料与角色视角；接口与路径不变。

新增：

- `roles-quickstart.md`：三类角色速览（站点所有者 / 超级管理员 / 实施服务商）+ 速查表。
- `upgrade.md`：升级前准备、整体替换、升级后自检（doctor + check + 契约指纹对比）、回滚、兼容策略、常见问题。
- `PUBLISH.md`：两种分发形态（Skill 平台 / 插件市场）、上架前 10 项检查、发新版 4 步流程、平台字段建议。
- `manifest.json`：版本、构建时间、文件数、每个文件的 SHA-256 与字节数（构建时自动生成）。
- `_pack_marketplace.py`：生成插件市场形态 zip（元数据 `plugin.json` 的版本由脚本写入）。

修订：

- `SUPPORT.md`：填上默认支持渠道（邮箱 / 电话）与响应级别参考值，并注明以合同与交付单为准。
- `LICENSE`：补授权参数默认值（授权主体、站点数与期限口径）。
- `INSTALL.md`：安装排查不再硬编码版本号。

## v1.7 — 2026-12-12

补齐「拿到包 → 装起来 → 建起来 → 出问题 → 谈边界」这条链路上缺的文档与工具；接口与路径不变。

新增：

- `INSTALL.md`：各 Agent 安装路径与加载判据、三分钟跑通、首句话术、常见安装问题。
- `SUPPORT.md`：自助三步、报障渠道（交付方填写）、报障必备信息模板、响应级别占位、非本包职责范围。
- `LICENSE`：授权范围（内部使用 / 交付给你的客户 / 受控分发）、限制（转售、去声明）、免责（效果不承诺、内容与素材由客户负责）。
- `prompts.md`：A~F 六档 22 条示例话术 + 「好说法 vs 易返工说法」对照。
- `preflight-checklist.md`：发布前五段 19 项可勾选（结构内容 / 样式交互 / 机器可读 / 发布验收 / 交付）。
- `handover.md`：交接单模板（访问地址、账号权限、页面清单、排期、发布回滚、已知差异、验收确认）。
- `references/troubleshooting.md`：信封规则、状态码与 HTTP 码对照、按模块症状表（建站/内容/样式/发布/权限/GEO）、报障六样。
- `references/boundaries.md`：能力清单、明确的做不到（服务端代码、任意第三方库、存储归属、并发、效果承诺）、责任边界、与平台方分工。
- `examples/blueprint-company-5p.json`、`examples/blueprint-with-content.json`：可直接改的企业 5 页站与内容站。

工具：

- `tools/gt-api.sh`：新增 `doctor`（health + `/auth/me` 授权 + openapi 契约指纹 + `block-types` 数量 + 可选站点体检）与 `check <blueprint.json>`（本地强制 `dry_run=1`）；支持 `GT_API_CONFIG`。
- `tools/gt-api.ps1`：补齐 `upload`，新增 `doctor` / `check`，与 bash 版能力对齐；同样支持 `GT_API_CONFIG`。

变更：

- 配置样例由 `config.example.json` 改为 `config.example.env`（原 JSON 无人消费，两个脚本都只读环境变量）。
- README 只保留最近两版更新点，更早版本见本文件。
- 构建：包级资产集中到 `aiwork/交付包/assets/`，发版从资产源取（不再依赖复制上一版）。

## v1.6 — 2026-12-11

在 v1.5 基础上补充「内容运营 + 机器可读 + 动效选型」三块（新增说明与文档修订，接口与路径不变）。

新增：

- 定时发文口径：`status=1` + 未来 `publish_at` = 到点自动可见；`GET /sites/{site}/schedule` 看 pending/published/drafts；`POST /sites/{site}/schedule/run` 只清整页缓存并回执近 1 小时到点项；`publish_at` 留空 = 立即可见；不要用 `status=0` 再人工改。
- GEO（生成式引擎优化）：`robots.txt` 的 AI 爬虫策略（允许 OAI-SearchBot / ChatGPT-User / Claude-* / PerplexityBot，禁止 GPTBot / ClaudeBot / Google-Extended / CCBot / Bytespider）、`llms.txt` 结构（`# 站点名` + 简介 + 页面/频道/最新内容，≤30 条）、JSON-LD 节点（Organization + WebSite；FAQ 区块 → FAQPage；列表 → CollectionPage/ItemList；详情 → Article/BreadcrumbList）。
- 动效选择速查：stagger 容器硬约束（15 类容器、24/43 区块可用、子项编号上限 12）、8 行场景选型、页级配额。

修订：

- `SKILL.md`：§7.5 扩写为「定时发文（排期到点自动上线）」；§0.1 任务路由新增「定时发文」「GEO」两行。
- `references/operations-runbook.md`：§3 由「自动更新」（3 小节）扩为定时发文五小节（排期 / 观测 / 触发 / 验收 / 排障）。
- `references/content-playbook.md`：新增 §4.1「GEO：让 AI 搜索能引用你」（四个动作 + 判据 + 发布前后各 3 项）。
- `references/api-reference.md`：新增 §5.1.1「选择速查」。
- `references/block-catalog.md`：头部补 stagger 约束与速查指针。

兼容性：接口、路径与既有字段与 v1.5 相同；本版全部为新增说明与文档修订（无行为变更）。按本包兼容策略，本次为小版本号 +1。

## v1.5 — 2026-12-11

在 v1.4 基础上补充区块动效能力（新增可选字段，不改变既有接口与路径）。

新增：

- 区块 `config.motion`：15 个预设（`fade` / `fade-up` / `fade-down` / `fade-left` / `fade-right` / `zoom-in` / `zoom-out` / `blur-in` / `flip-up` / `rotate-in` / `clip-up` / `stagger-up` / `stagger-zoom` / `pulse` / `float`）；4 种触发（`scroll` / `load` / `hover` / `click`）；参数 `duration`(200~4000ms) / `delay`(0~3000ms) / `easing`(expo|soft|in-out|back|linear) / `distance`(0~120px) / `stagger`(0~400ms) / `once`；支持字符串简写。
- `GET /system/catalog` 新增 `block_motions` 字段：预设（含 label/group/note/loop/defaults）、触发、缓动、时长档位、默认值与参数范围，并附三条注意事项。

修订：

- `SKILL.md`：新增 §6.8「区块动效」；§0.1 任务路由、§2.1 第 13 问、§6.6 新增区块、§9.2 发布前检查各补一条。
- `references/api-reference.md`：新增 §5.1；`catalog` 与区块字段说明同步。
- `references/block-catalog.md`：头部声明「所有区块支持 `config.motion`」与坑位 8。
- `references/blueprint-schema.md`：§5.2 `config` 行与跨页复用说明（`motion` 参与一致性比对）。

兼容性：接口、路径与既有字段与 v1.4 相同；动效是区块 `config` 的**新增可选键**，不配置则行为完全不变（前台不输出 `site-motion`，页面源码与观感与 v1.4 一致）。按本包兼容策略，本次为小版本号 +1。

## v1.4 — 2026-12-10

- 新增：行业站（财税/服务类）内容结构与验收口径（服务清单 / 流程 / 材料周期 / FAQ，含措辞红线）。
- 新增：双业务站 CTA 分层规则（主业占首屏与页尾，增值退二级页）。
- 新增：素材处理经验（视频抽帧、名片照裁切、AI 配图裁切、本地视频内嵌、地图替换）。
- `SKILL.md` §13 故障排查新增 8 条判据。

## v1.3 — 2026-12-08

在 v1.2 基础上补齐站点级显示能力，不改变接口契约（新增 `extra` 字段说明与文档修订）。

新增：

- 站点自动翻译（translate.js）：`extra.translate` 七项配置（enable/local/languages/auto/position/show/script）、导航或悬浮两种切换器位置、客户端翻译边界（不改库、不产生语种 URL）。
- 站点图片显示模板：`extra.image_template` 站点默认 + 区块 `config.image_template` 覆盖，仅本站上传图走 `GET /api/pic/show`。

修订：

- `SKILL.md`：新增 §8.5 / §8.6；§2.1 第 10 问补「展示层翻译」选项。
- `references/api-reference.md`：`extra` 三个键与区块 `config.image_template` 说明。
- `references/clone-playbook.md`：多语言规则补展示层例外。
- `references/operations-runbook.md`：发布流程补显示开关清缓存。

兼容性：接口、字段、路径与 v1.2 相同；两个开关都走站点 `extra` 与区块 `config`，无需新端点。按本包兼容策略，本次为小版本号 +1。

## v1.2 — 2026-12-08

在 v1.1 基础上补充 2026-12-06 ~ 12-07 的实战经验，不改变接口契约（新增字段说明与文档修订）。

新增：

- `SKILL.md` §5.5「二级菜单上线必检」：打开 / 实底 / 真实路径 / 子项可点 / 关闭 / 移动端 / 排序与宽度 / 子项高度与配色共 8 项判据。

修订：

- `references/clone-playbook.md`：新增坑位 11~16（二级菜单断链、面板底板透明、子项被一级样式撑高、下拉浅底浅字、联系方式三处、FAQ 与首页争词）；验收清单 +3 条；区块数口径 41 → 43。
- `references/content-playbook.md`：案例模板改为七段结构；新增范文级判据 F1~F6 与复述测试；新增案例配图规则（图型 × 落点、figure/figcaption、尺寸与格式）；媒体规范与质量门同步。
- `references/api-reference.md`：站点字段补 `extra`（JSON 文本，`PUT` 传字符串）；说明 `extra.favicon` 优先于 `logo`。
- `references/theme-layout-guide.md`：导航二级面板类名（`.site-nav__sub`）、子项样式复位写法、锚点菜单不高亮的说明。
- 区块数口径统一为 43 种（`SKILL.md`、`references/blueprint-schema.md`、`references/clone-playbook.md` 三处旧口径 41 → 43）。
- `references/operations-runbook.md`：月度巡检补对外信息（联系方式/备案）三处一致核对。

兼容性：接口、字段、路径与 v1.1 相同；`extra.favicon` 是服务端 2026-12-05 起已支持的能力，本版补文档。按本包兼容策略，本次为小版本号 +1。

## v1.1 — 2026-12-06

在 v1.0 基础上升级，不改变接口契约（全部为向后兼容的新增与文档修订）。

新增：

- `references/theme-layout-guide.md`：主题 / 骨架 / 区块的结构速查（32 套主题、7 种骨架、43 种区块）。

修订：

- `references/block-catalog.md`：41 → 43 种区块，新增 `raw-html`（自定义 HTML 区块）；
- `references/operations-runbook.md`：站点级授权与账号口径、发布记录查法、上传白名单说明；
- `SKILL.md`：硬前提改为平台方提供地址与账号；接口契约以 `GET /system/openapi` 为准；
- `references/clone-playbook.md`、`references/screenshot-to-change-sop.md`：同步多语言与改站执行口径。

修正：

- v1.0 变更日志提到 `tools/check-clean.ps1`，该脚本实际未随包提供；本版不再声称包含，交付前自检由平台方在打包时执行。

兼容性：所有接口、字段、路径与 v1.0 相同；按本包「兼容策略」，本次为小版本号 +1。

## v1.0 — 2026-12-03

首个对外版本。能力范围：

- 建站：`POST /sites/apply` 蓝图一次落地（幂等，支持 `dry_run`）
- 改站：页面/区块/布局、主题与骨架、站点级 CSS/JS 片段
- 内容：单条 CRUD、批量导入（`dry_run` + `upsert`）、定时发布
- 发布与运维：发布快照、清缓存、巡检评分、回收站还原
- 仿站与截图改站：两套 SOP（`references/clone-playbook.md`、`references/screenshot-to-change-sop.md`）

本版附带：

- 三分钟冒烟脚本（`tools/gt-api.sh smoke` / `gt-api.ps1 smoke`）
- 最小可用蓝图样例（`examples/blueprint-minimal.json`）
- 交付前自检脚本（`tools/check-clean.ps1`）

### 已知限制（不是 bug，是当前版本没有的能力）

1. **没有长期 API Key**：只能用账号口令换 2 小时 JWT；无人值守场景请每任务重新登录，不要用 `/auth/refresh`（会作废当前 token）。
2. **逐条写接口没有幂等键**：重试前先查询；批量写优先走蓝图。
3. **没有按账号的 QPS / 日配额**：调用方需自行退避与限流。
4. **站点删除是软删**：可还原，但级联对象需按 type 分别还原（菜单/CSS/JS 不随站点一起回来）。

## 兼容策略

| 变更类型 | 处理 |
|---|---|
| 新增接口 / 新增可选字段 | 小版本号 +1，不通知 |
| 字段语义变化、默认值变化 | 小版本号 +1，`CHANGELOG` 标注，提前一个版本给弃用提示 |
| 删接口、改路径、改必填 | 大版本号 +1，至少提前 30 天在 `CHANGELOG` 标注弃用 |
| 紧急安全修复 | 立即发布，`CHANGELOG` 说明影响面 |

**权威契约始终是 `GET /system/openapi`**；本包文档若与它冲突，以接口为准并反馈给平台方。
