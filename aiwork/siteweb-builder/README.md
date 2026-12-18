# siteweb-builder v1.14.2 · 单站点建站与运维技能包

> 给 AI Agent（Claude Code / DSH / Cursor / 自研 agent）用的一套「说明书 + 流程 + 接口契约」，
> 让它能通过本站 API 完成：建站、改版、发内容、调样式、发布、巡检、回滚。
> **给你的 agent 读的就是这个目录。**

---

## v1.14.2 更新点（2026-12-18）

- 更新 WorkBuddy「试试这样问我」示例话术：从咖啡/烘焙演示场景改为接入选择、建站蓝图、改版发布三个真实使用场景；中英文同步。

## v1.14.1 更新点（2026-12-18）

- 包根目录新增 **Yigsite 图标 `icon.png`**（512×512 PNG，来自 `brand/yigsite-icon.png`），并写入 `manifest.json` 的 `icon` 字段；WorkBuddy 上架时可直接使用该图标（若平台要求单独上传，也使用同一个文件）。

## v1.14.0 更新点（2026-12-18）

- 新增根目录 **`START_HERE.md`**：3 分钟接入入口、三件事汇报、体验验收标准；站点来源默认推荐 **托管注册**（普通客户），本机安装标注为技术用户路径，gtsites 站群通过平台方开通。
- 凭据安全：新增 `scripts/siteapi.php connect`，客户在本机终端设置 `GT_API_USER`/`GT_API_PASS` 或 token 后连接，输出产品/权限/站点结果，不显示密码和 token；文档明确不要聊天里贴密码。
- 本机安装补全：PHP 8.3+、`php think run -p 9000`、默认演示账号 admin/demo123 首次登录改密、Ctrl+C 停止、Docker/nginx 选项。
- 托管注册闭环：提醒保存注册成功页的站点域名、后台初始密码、计费链接；免费/轻量版先到后台「套餐与续费」领取 7 天 API 试用或升级。
- `doctor` 输出收敛：站点只出现一次、最多显示 5 个（完整见 `--json`）；无 API 根时不再重复报 `API_UNREACHABLE`；CLI 固定 Asia/Shanghai 时区，消除时区误报。
- 产品身份分清：Yigsite 单站包以托管注册为默认推荐，本机安装备注技术用户；gtsites/AIwork 站群包默认向平台方索取站群 API。

## v1.13.0 更新点（2026-12-18）

- 新增 **接入方式引导**：没有 API 根/账号时，先给出 A 本机安装 Yigsite（`https://github.com/ufomail/Yigsite`，教程 `https://yigsite.cn/p/install`）、B 托管注册（MostUI `https://platform.mostui.com/signup` / 国内 `https://q0p.top/signup`）、C 已有站群三条路径；Agent 只发链接和步骤，等用户选定/完成后才连接。
- `SKILL.md` 新增 §0.2；`INSTALL.md` 新增 §0 与 §0.1；`prompts.md` 增加接入话术；`preflight-checklist.md` 增加「站点来源已确认」5 项连接与权限检查。
- `scripts/siteapi.php` 与 `tools/gt-api.*` 新增 `onboard` 命令；`doctor` 缺 API 根/账号时输出本机安装与托管注册链接；托管站免费/轻量版需先领取 API 试用或升级。

## v1.12.0 更新点（2026-12-18）

- 新增 **「每一步操作提示」**：连接产品 → 确认账号/站点/档位 → 写前预检 → 干跑确认 → 执行 → 发布 → 验收，每一步给固定话术与阻塞提示。
- 接入产品/权限发现：`GET /api/meta`、`GET /api/auth/me`（`product` / `is_super` / `tenant.api_enabled` / `sites[].level`）、`POST /api/auth/can`；OpenAPI 带 `x-action-key` / `x-required-site-level`。
- `scripts/siteapi.php` 与 `tools/gt-api.*` 的 `doctor` 会显示产品、权限、站点档位与下一步，并新增 `meta` / `can` 命令；排障表补统一 `code`。
- `prompts.md` 新增「0 连接与权限（先问这些）」；`preflight-checklist.md` 新增连接与权限四项；角色速查同步。

## v1.11.1 更新点（2026-12-17）

- **打包结构修正**：移除 `scripts/samples/` 子目录嵌套（Skill 平台仅支持「根目录 / 二级目录 / 文件」），
  演练载荷 `blueprint-demo.json`、`contents-demo.json` 移到 `scripts/` 根目录；
  `rehearsal.ps1` 默认路径与 `SKILL.md` §16 参考表同步。功能与接口不变。

## v1.11 更新点（2026-12-16）

- 同步 **`raw-3d` 自定义 3D 区块**（第 44 种区块）：`code` 必填、`height`（360/480/600/screen）、`css_class`；
  区块目录 / 蓝图 / 边界 / 仿站 / 主题结构 / 动效矩阵与演练服务契约一并更新，区块总数口径 43 → 44。
- 新增 **`references/css-icon-guide.md`**：站点前台默认不加载图标字体库时的零依赖图标方案
  （单字/符号、纯 CSS、内联 SVG、raw-html 内嵌 SVG）；需要时可用 `@font-face` / 完整图标库显式引入（含坑位与授权口径）。
- `SKILL.md`：§8.7 图标说明参考、任务路由与 §16 参考文件表登记。

## v1.8 更新点（2026-12-12）

- 新增 **`roles-quickstart.md`**：站点所有者 / 超级管理员 / 实施服务商**三类角色**各看哪一节、日常动作、常见话术与「角色 × 文档 × 命令」速查表。
- 新增 **`upgrade.md`**：升级前备份与契约指纹记录 → 整体替换 → 升级后三步自检 → 回滚 → 兼容策略。
- 新增 **`PUBLISH.md` + `manifest.json` + `_pack_marketplace.py`**：上架物料与流程；manifest 含版本、构建时间与每个文件的 SHA-256；一条命令可打出**插件市场形态** zip（`.claude-plugin/plugin.json` + `skills/siteweb-builder/**`），与 Skill 平台 zip 并存不混用。
- `SUPPORT.md` / `LICENSE` 的对外占位补齐默认值（支持邮箱与电话、响应级别参考值、授权参数），并注明「以合同 / 交付单为准」。

## v1.7 更新点（2026-12-12）

- 新增 **`INSTALL.md`**：装到 Claude Code / opencode / WorkBuddy / DSH / Cursor 的路径、如何确认技能被加载、装好后第一句话；配 **`SUPPORT.md`**（自助三步 + 报障渠道 + 必备信息模板）。
- 新增 **两份完整示例蓝图**：`examples/blueprint-company-5p.json`（企业 5 页 + 菜单 + CSS）与 `examples/blueprint-with-content.json`（频道路由 + 分类 + 内容导入 + 定时发布）。
- 新增 **`references/troubleshooting.md`**：信封规则（**HTTP 200 ≠ 成功**）、状态码总表、按模块「症状 → 判据命令 → 修法」、报障必收六样。
- 新增 **`references/boundaries.md`**：能力边界（不写服务端代码 / 不承诺收录与效果）与责任边界（内容授权、素材版权、Token 安全），含「与平台方的分工」问答。
- 新增 `prompts.md`（22 条示例话术 + 好说法对照）、`preflight-checklist.md`（发布前 19 项可勾选）、`handover.md`（交接与验收模板）、`LICENSE`（使用许可）。
- 工具升级：**`doctor`**（链路 + 授权 + openapi 契约指纹 + block_types）、**`check <blueprint.json>`**（本地强制 `dry_run=1`，只出计划）；Windows 脚本补齐 `upload`；配置样例改为 `config.example.env`（`GT_API_CONFIG` 自动加载，口令仍只走环境变量）。
- 结构调整：包级资产集中到构建源 `assets/`；README 只保留最近两版更新点（历史见 `CHANGELOG.md`）。


> 更早版本的更新点见 `CHANGELOG.md`。

## 0. 你会收到什么

| 项 | 说明 |
|---|---|
| API 根地址 | 形如 `https://your-domain/api`，下文记作 `$GT_API_BASE` |
| 前台地址 | 形如 `https://your-domain`，下文记作 `$FRONT` |
| 一个账号 | 已按「站点 × 档位」授权，只能操作授权给你的站点 |
| 本技能包 | 目录就是这个 |

---

## 1. 三分钟跑通

```bash
export GT_API_BASE="https://your-domain/api"
export GT_API_USER="你的账号"
export GT_API_PASS="你的口令"        # 只放在环境变量，别写进文件

bash tools/gt-api.sh smoke
```

`smoke` 依次做三件事，全绿就说明链路通了：

1. `GET /system/health`（公开）—— 服务、数据库、JWT、可写目录
2. `POST /auth/login` —— 拿 token，写到 `./.gt-api-token`
3. `GET /auth/me` —— 你的账号 + **被授权的站点列表**

Windows 用 `powershell -ExecutionPolicy Bypass -File tools\gt-api.ps1 smoke`。

> 两套脚本都已对真实环境跑通（健康检查 → 登录 → `GET /auth/me`）；
> `examples/blueprint-minimal.json` 也已在 `dry_run=1` 下校验通过（1 页 / 5 区块 / 1 组菜单）。
> `gt-api.ps1` 的注释与提示刻意用英文：Windows PowerShell 5.1 会把无 BOM 的 UTF-8 中文读成乱码，
> 而本包沿用「UTF-8 无 BOM」的编码约定，所以该文件保持纯 ASCII。

---

## 2. 认证规则（三条铁律）

1. **一个任务登录一次**。token 有效期 **2 小时**，一次建站/改站任务足够。
2. **不要调用 `POST /auth/refresh`**。它会立即作废当前 token——多进程共用一个 token 时，会互相把对方踢下线。
3. **每个 agent 各自登录、各拿各的 token**，不要跨进程共享同一个 token 文件。

> 常见报错：`status=101` 过期、`status=102` 失效或已注销 → 重新 `POST /auth/login` 即可。

---

## 3. 权限模型

**账号 × 站点 × 档位**：

| 档位 | 能做 |
|---|---|
| 只读 | 查站点/页面/内容/巡检 |
| 可写 | 在只读基础上增改页面、区块、内容、菜单、CSS/JS |
| 管理 | 在可写基础上发布、删站、改域名、授权他人 |

- 未授权的站点一律拒绝；新建站点只有管理员能做。
- 路径里的 `{site}` 可以传主键（`7`）或 `code`（`demo`）。
- 出争议时以**发布快照 + 操作记录**为准，所以重要变更前先 `publish` 留快照。

---

## 4. 第一个站点（推荐路径）

```bash
# 1) 干跑：只看计划，不落库
curl -sS -X POST "$GT_API_BASE/sites/apply" \
  -H "Authorization: Bearer $(cat .gt-api-token)" \
  -H 'Content-Type: application/json' \
  --data-binary @examples/blueprint-minimal.json

# 2) 把文件里的 "dry_run": 1 改成 0，再跑一次（幂等，可重复执行）

# 3) 发布 + 巡检
curl -sS -X POST "$GT_API_BASE/sites/example/publish" -H "Authorization: Bearer $(cat .gt-api-token)"
curl -sS "$GT_API_BASE/sites/example/health"     -H "Authorization: Bearer $(cat .gt-api-token)"
```

判据：`health` 的 `level != error` 且 `score >= 90`；前台首页返回 200。

完整流程见 `SKILL.md`（先看「任务档位」那张表，按档位读对应章节）。

---

## 5. 目录结构

```
siteweb-builder/
├── README.md / CHANGELOG.md / SKILL.md     # 接入说明 / 版本记录 / 主说明书
├── INSTALL.md / SUPPORT.md / upgrade.md / roles-quickstart.md
├── prompts.md / preflight-checklist.md / handover.md
├── config.example.env / manifest.json
├── references/                             # 13 份参考（api / block-catalog / theme / css-icon / de-ui / saas / …）
├── examples/                               # 三份蓝图样例
├── tools/                                  # gt-api.sh / gt-api.ps1（轻量 CLI）
└── scripts/                                # siteapi.php / serve-mock.php / rehearsal.ps1 / build-manifest.php / blueprint-demo.json / contents-demo.json
```

---

## 6. 契约与版本

- **接口契约以 `GET /system/openapi` 为准**（OpenAPI 3.1，机器可直接消费），本包文档是它的说明与用法。
- 本包版本 `v1.11.1`；口径变更记在 `CHANGELOG.md`，破坏性变更会提前一个版本标注弃用。
- 遇到文档与接口不一致：**以接口返回为准**，并把差异反馈给平台方。

---

## 7. 已知限制（agent 必读）

| 限制 | 影响 | 应对 |
|---|---|---|
| 逐条写接口（`POST /pages`、`POST /blocks` 等）**没有幂等键** | 超时重试可能创建重复对象 | 重试前先 `GET` 查一次；批量写优先用 `POST /sites/apply`（蓝图幂等） |
| token 2 小时过期 | 长任务中途失效 | 任务开始时登录，遇 `101/102` 重新登录后重试当前这一步 |
| 无按账号的 QPS 配额 | 死循环 agent 会打满接口 | 轮询/重试加退避（≥2s），批量任务串行或低并发 |
| 内容删除是软删 | 同 slug 重建会撞"已存在" | 先 `POST /recycle/restore` 还原，或换 slug |
| 页面/区块还原不恢复放置关系 | 还原后前台可能不显示 | 还原后必须 `PUT /pages/{id}/layout` 重排 |
