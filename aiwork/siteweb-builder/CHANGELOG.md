# 变更日志

## v1.14.2 — 2026-12-18

更新 WorkBuddy 技能示例话术（`examples_zh` / `examples_en`），去掉烘焙演示文案，改为覆盖接入、建站、改版发布三个场景。

变更：

- 示例 1：我还没有站点，先告诉我托管注册和本机安装怎么选，给我链接。
- 示例 2：帮我做一个 5 页公司官网，先出蓝图和页面清单给我确认。
- 示例 3：把首页首屏标题改短一点，先给方案，确认后再发布并检查前台是否正常。
- 同步英文版本，版本号升至 1.14.2。

## v1.14.1 — 2026-12-18

在包根目录加入 Yigsite 图标，便于 WorkBuddy 技能展示。

新增：

- `icon.png`：512×512 PNG（`brand/yigsite-icon.png`），随包分发。
- `manifest.json` 增加 `icon: "icon.png"` 字段（`scripts/build-manifest.php` 自动写入）。

## v1.14.0 — 2026-12-18

按产品经理评审优化首次接入体验：默认路径更清晰、凭据不在聊天中传递、doctor 输出收敛；接口与字段不变。

新增/变更：

- 新增 `START_HERE.md`（3 分钟入口、Agent 三件事汇报、体验验收标准）。
- `SKILL.md` §0.2 按产品类型重写：Yigsite 单站默认推荐托管注册；本机安装标注技术用户；gtsites/AIwork 站群走平台开通。
- `INSTALL.md` 重写站点来源与连接步骤；补本机 PHP 8.3+/初始账号/停止方式，托管注册成功页与 API 试用说明。
- `scripts/siteapi.php` 新增 `connect`（本机环境变量/口令登录，token 落本地文件，不显示密码/token）；`doctor` 去重、站点限显 5 个、固定 Asia/Shanghai 时区。
- `prompts.md`、`preflight-checklist.md`、`roles-quickstart.md` 同步接入话术、站点来源检查与安全提示；`tools/gt-api.*` 增 `onboard`。

## v1.13.0 — 2026-12-18

补齐「没有站点时怎么接入」的本机安装/托管注册/已有站群三条路径引导；接口与字段不变。

新增：

- `SKILL.md` §0.2「还没有 API 根或账号？先选站点来源」：Yigsite 本机安装、MostUI/q0p 托管注册、已有站群三条路径的链接、连接方式与固定话术。
- `INSTALL.md` §0「先选站点来源」（本机安装 `http://localhost:9000/api` / 托管注册 `https://<站点域名>/api`）与 §0.1 连接准备。
- `prompts.md` 增加本机安装、托管注册并连接的话术；`preflight-checklist.md` 增加「站点来源已确认」。
- `scripts/siteapi.php`、`tools/gt-api.*` 新增 `onboard`；`doctor` 在缺 API 根/账号时输出本机安装与托管注册链接。
- 托管站免费/轻量版默认未开放 API：技能提示登录后台「套餐与续费」领取 7 天试用或升级后再连接。

## v1.12.0 — 2026-12-18

补齐 API 能力发现与「每一步操作先给用户明确提示」；接口路径与既有字段保持兼容。

新增：

- `SKILL.md` §1.2「每一步操作提示」与 §1.3「权限错误码 → 直接对用户说」。
- 能力发现：`GET /api/meta`、`GET /api/auth/me`（`product` / `is_super` / `tenant.api_enabled` / `sites[].level`）、`POST /api/auth/can`；OpenAPI `x-action-key` / `x-required-site-level`。
- `references/api-reference.md`、`references/troubleshooting.md` 补权限/套餐错误码与站点档位；`scripts/siteapi.php`、`tools/gt-api.*` 的 `doctor` 输出产品/权限/站点档位，并新增 `meta` / `can` 命令。
- `prompts.md` 新增「0 连接与权限（先问这些）」；`preflight-checklist.md` 新增连接与权限四项；`roles-quickstart.md` 同步。

兼容性：新增接口/字段为可选扩展；旧版服务端缺少 `/meta`、`/auth/can` 或站点档位时给出降级提示并继续按原接口工作。

## v1.11.1 — 2026-12-17

修复 Skill 平台目录层级超限；接口、字段与功能不变。

变更：

- 移除 `scripts/samples/` 子目录嵌套（平台仅支持「根目录 / 二级目录 / 文件」两级目录结构）：
  演练载荷 `blueprint-demo.json`、`contents-demo.json` 移到 `scripts/` 根目录；
  `scripts/rehearsal.ps1` 的默认载荷路径与 `SKILL.md` §16 参考文件表同步更新。
- `README.md` 目录树同步；版本号升至 1.11.1。

## v1.11 — 2026-12-16

同步自定义 3D 区块与 CSS 图标参考；接口与路径不变。

新增：

- `references/css-icon-guide.md`：站点前台默认不加载图标字体库时的四种零依赖图标方案
  （单字/符号、纯 CSS 绘制、内联 SVG data URI、raw-html 内嵌 SVG）与 BMP 符号表、尺寸/对比度基线、常见坑、验收；
  同时说明需要时如何显式引入图标库（`@font-face` 复用后台 Font Awesome 4.7 / 引入完整图标库 + 基础类 `fa`），
  以及 `@import` 在片段拼接中可能被忽略、外链 CDN 风险与授权口径。
- `raw-3d` 自定义 3D 区块（第 44 种）：只给画布 + 本地 three.js 运行时 + 手写 `code`（必填）、
  `height`（360/480/600/screen）、`css_class`；不读任何产品字段。

修订：

- `references/block-catalog.md`、`blueprint-schema.md`、`boundaries.md`、`clone-playbook.md`、
  `api-reference.md`、`theme-layout-guide.md`：区块总数口径 43 → 44，补 `raw-3d` 用法、边界、仿站与样式类 `.site-raw3d`。
- `SKILL.md`：§8.7 图标说明参考与 §16 参考文件表登记；区块口径 43 → 44，补 `raw-3d` / `raw-html` 逃生舱分工。
- `scripts/serve-mock.php`：mock catalog 补 `raw-3d` 契约（code / height / css_class）。
- 任务路由补「图标不显示 / 给站点加图标」。

## v1.10 — 2026-12-16

新增多租户（SaaS）模式说明；接口与路径不变。

新增：

- `references/saas-mode.md`：一实例多租户的完整口径。
  - **两个开关**：`TENANT_MODE`（single/multi，运行期强制）与 `TENANT_PROFILE`（saas/group，只改文案）；
  - **开通租户三行**：`cd_tenant` + `cd_user` + `cd_tenant_member`，含 CLI `tenant init` 与手工 SQL 两种；
  - **域名归属**：域名记在 `cd_site_domain`（不是 `cd_site.domain`），同一域名不能跨租户；
  - **配额**：`sku_limit` / `plan_id` / `expire_date` 三个字段的语义与校验位置；
  - **隔离口径**：写入靠显式 `tenant_id`、站群读取靠站点授权（`grantedSiteIds`）、后台 CRUD 靠 `data_scope_where`；
  - 上线检查表 + 五条反例（都来自实测）。

修订：

- `SKILL.md`：任务路由新增「部署成 SaaS / 一实例多租户」；§16 参考文件表登记新文档。

## v1.9 — 2026-12-16

新增「去 UI 味」方法论；接口与路径不变。

新增：

- `references/de-ui-playbook.md`：客户说"像模板 / 有 UI 味 / 不像我们行业"时的完整打法。
  - 六条判据帮你指出味道从哪来（紫色主色、胶囊、大圆角+投影、大留白、居中巨标题、图库摆拍图）；
  - **令牌级换肤**：覆盖 `--color-brand*` / `--color-border` / `--radius-*` / `--shadow-*`，
    一次干掉全站紫色与胶囊，比逐组件覆盖省 80% 工作量；
  - 五个高频动作的可复制 CSS：全宽 banner（含负 margin 出血与遮罩）、标题左对齐（含 flex 换行陷阱）、
    圆角/阴影归零（图片圆角常挂在父容器）、压留白（要压过 `sections-airy` 变体）、深色顶栏页脚；
  - **换图优先于调色**：握手、纸飞机、山顶张臂这类图库图是"假"的最强信号，
    给候选图拼 contact sheet 一次挑完，上传站内不 hotlink；
  - 各页面清单（首页/内页/列表/详情/表单）+ 可用性边界 + 验收判据。
- `scripts/build-manifest.php`：重建 `manifest.json`（版本 + 构建时间 + 每个文件的字节数与 SHA-256）。
  版本默认从 CHANGELOG 第一行解析，也可 `--version=` 指定。

修订：

- `SKILL.md`：任务路由新增一行「客户说像模板/有 UI 味」→ 指向 `de-ui-playbook.md`；§16 参考文件表同步登记。
- `manifest.json`：改为脚本生成，修正 v1.8 清单与磁盘实际文件不一致的问题（清单里列了已删除的 `PUBLISH.md`）。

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
