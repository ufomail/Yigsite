# siteweb-builder v1.8 · 站群建站与运维技能包

> 给 AI Agent（Claude Code / DSH / Cursor / 自研 agent）用的一套「说明书 + 流程 + 接口契约」，
> 让它能通过本站群 API 完成：建站、改版、发内容、调样式、发布、巡检、回滚。
> **给你的 agent 读的就是这个目录。**

---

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
siteweb-builder-v1.8/
├── README.md                 # 本文件：接入、认证、权限、五分钟上手
├── CHANGELOG.md              # 版本、兼容策略、已知限制
├── SKILL.md                  # 主说明书（10 个阶段 + 质量门 + 红线）
├── config.example.json       # 配置样例（不含口令）
├── references/
│   ├── api-reference.md      # 全端点表
│   ├── blueprint-schema.md   # 蓝图 schema + 示例 + 幂等规则
│   ├── block-catalog.md      # 43 种区块的用途与关键参数
│   ├── content-playbook.md   # 文档分析、写作、SEO、素材规范
│   ├── operations-runbook.md # 发布/定时/巡检/备份/回滚/排障
│   ├── clone-playbook.md     # 仿站复刻
│   ├── theme-layout-guide.md # 主题 / 骨架 / 区块结构速查（v1.1 新增）
│   └── screenshot-to-change-sop.md  # 发截图改页面
├── examples/
│   └── blueprint-minimal.json  # 最小可用蓝图（5 个区块 + 首页）
└── tools/
    ├── gt-api.sh             # 登录/请求/冒烟（bash）
    └── gt-api.ps1            # 同上（Windows）
```

---

## 6. 契约与版本

- **接口契约以 `GET /system/openapi` 为准**（OpenAPI 3.1，机器可直接消费），本包文档是它的说明与用法。
- 本包版本 `v1.8`；口径变更记在 `CHANGELOG.md`，破坏性变更会提前一个版本标注弃用。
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
