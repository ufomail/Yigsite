# 安装与加载（INSTALL）

> 这个包有两种用法：**① 装到 Agent 里当技能**（推荐，Agent 会自动按需加载）；**② 只当文档读**（把目录给 Agent 或自己查）。
> 装好后的验证只要一步：跑 `tools/gt-api.sh doctor`（Windows 用 `tools\gt-api.ps1 doctor`）。

---

## 0. 先选站点来源（还没有 API 根 / 账号时先看）

**本包用于 Yigsite 单站；如果你要的是 gtsites 多站点站群/AIwork，请走 C（向平台方索取站群 API），不要拿本包直接管站群。** 不要先去猜接口或账号；先把三条路径和可点击链接发给用户，等用户选定/完成后再进入 §0.1 连接。

| 方式 | 适合 | 入口与步骤 | 连上之后的 API 根 |
|---|---|---|---|
| **A. 托管站注册（推荐普通客户）** | 不想装环境、不想运维，马上开站 | 海外免备案：<https://platform.mostui.com/signup>；国内备案：<https://q0p.top/signup>。注册成功页会显示站点域名、后台 admin 初始密码和计费链接，请先保存 | `https://<站点域名>/api`（后台：`https://<站点域名>/admin/Login/index`） |
| **B. 本机安装（Yigsite 开源单站，技术用户）** | 想自己掌控数据、有 PHP 8.3+ | 下载/克隆：<https://github.com/ufomail/Yigsite>；安装教程：<https://yigsite.cn/p/install>。进入目录执行 `php think run -p 9000`（Windows 同样命令；也可按教程用 Docker / nginx），Ctrl+C 停止；默认演示账号 `admin` / `demo123`，首次登录强制改密 | `http://localhost:9000/api`（后台：`http://localhost:9000/admin/Login/index`） |
| **C. 已有站点/站群（API 根+账号）** | 平台方已开通或已有 gtsites 站群/AIwork | 向平台方索取 API 根与账号 | 平台方给的 `https://<域名>/api` |

> **A 托管单站**：免费版/轻量版默认 **未开放 API**；登录后台「套餐与续费」领取 7 天 API 免费试用（每站一次）或升级套餐，再继续连接。注册后若 `api_enabled=false`，不要反复重试登录。
> **B 本机单站**：需要 PHP 8.3+（仓库自带依赖，不用 `composer install`）；首次登录后台按提示改密；正式上线请配域名 + HTTPS。不要用 Yigsite 单站去冒充 gtsites 站群。
> **C 已有站点/站群**：站群环境、站点授权和 API 账号由平台方开通；拿到 API 根/账号后跳到 §0.1。
> **只想先看效果**：打开在线演示 <https://demo.yigsite.cn>（数据每天重置，仅体验，不要用于正式交付）。
> **提示与安全**：Agent 把入口以可点击链接发给用户，问清"选 A 托管注册、B 本机安装、还是 C 已有站点"；**不要让用户在聊天里贴密码**——让用户在本机终端设置 `GT_API_USER`/`GT_API_PASS`（或 `GT_API_TOKEN`）后运行 `scripts/siteapi.php connect`，Agent 只读取连接结果。

---

## 0.1 已有站点：先准备三样东西

| 项 | 形态 | 说明 |
|---|---|---|
| API 根 | `https://your-domain/api` | 由平台方提供，下文记作 `$GT_API_BASE` |
| 账号 / 口令 | 平台方开通 | 权限按「站点 × 档位」授权；口令只放环境变量 |
| 本包目录 | 解压后的 `siteweb-builder-vX.Y/` | 目录本身就是技能体 |

```bash
export GT_API_BASE="https://your-domain/api"
export GT_API_USER="你的账号"
export GT_API_PASS="你的口令"      # 只放环境变量，别写进文件/文档
```

> 也可以用配置文件：把 `config.example.env` 复制成 `config.env` 填好，再 `export GT_API_CONFIG=./config.env`（两个脚本都会自动加载）。
> 口令**不要**写进这个文件。

> 不知道 API 根和账号怎么来？回到 §0 选择本机安装或托管注册；没有站点时先不要执行写操作。

---

## 1. 装到 Agent（按你用的工具选一行）

把**整个包目录**（含 `SKILL.md` 与 `references/`）放到下面任一位置，目录名保持 `siteweb-builder`：

| Agent | 放置路径 | 加载方式 |
|---|---|---|
| **Claude Code** | 项目级 `.claude/skills/siteweb-builder/`；或用户级 `~/.claude/skills/siteweb-builder/` | 启动后自动发现技能列表 |
| **opencode** | 项目级 `.opencode/skills/siteweb-builder/` | 自动扫描 |
| **WorkBuddy** | 项目级 `.workbuddy/skills/siteweb-builder/` | 技能面板出现即可用 |
| **DSH（DeepSeek Harness）** | 与 opencode 同构：`.<你的工作区>/.opencode/skills/siteweb-builder/` | 按 `SKILL.md` 的 frontmatter 匹配 |
| **Cursor / 其他** | 任意位置（如 `./skills/siteweb-builder/`） | 手动把 `SKILL.md` 加进上下文，或让 Agent 先读它 |
| **纯命令行** | 不需要安装 | 直接用 `tools/gt-api.sh`（见 §3） |

**Skill 平台**：若你是从平台安装，直接上传本包的 zip（第一层就是 `SKILL.md`），平台会自行解压到对应技能目录。

---

## 2. 确认技能被加载

| Agent | 判据 |
|---|---|
| Claude Code | `/skills`（或技能列表）里能看到 `siteweb-builder` |
| opencode | 输入 `/` 或技能面板出现 `siteweb-builder` |
| WorkBuddy | 技能面板列出 `siteweb-builder`（没出现就重启 WorkBuddy） |
| Cursor / 手动 | Agent 能复述 `SKILL.md` 的「任务档位」表（A~F 六个档位） |

没出现时的排查顺序：

1. 目录名是否是 `siteweb-builder`？（别把带版本号的目录名（如 `siteweb-builder-v1.7`）直接当技能目录）
2. `SKILL.md` 是否在该目录**根层**（不是套了一层 `siteweb-builder/siteweb-builder/`）？
3. 工作区是否搞混了（同时把两个含同名技能的目录当工作区，会冲突）→ 只保留一个。
4. 重启 Agent（多数技能是启动时扫描）。

---

## 3. 装好后：三分钟跑通

```bash
# 1) 连接（推荐：在本机终端设置环境变量；不要把密码发到聊天）
#    export GT_API_BASE=...  GT_API_USER=...  GT_API_PASS=...  然后：
php scripts/siteapi.php connect

# 2) 体检（链路 + 账号 + 契约 + 区块契约）
bash tools/gt-api.sh doctor          # Windows: powershell -ExecutionPolicy Bypass -File tools\gt-api.ps1 doctor

# 3) 用最小蓝图看一个真实计划（不落库）
bash tools/gt-api.sh check examples/blueprint-minimal.json

# 4) 正式建站（把蓝图里 dry_run 改成 0，或去掉该字段）
#    然后让 Agent 执行，或自己调 POST /sites/apply
```

`connect` 只输出产品、API 开通状态、可用站点与下一步，不显示密码和 token；token 保存在本地凭据文件（已被 `.gitignore` 忽略）。
`doctor` 的判据：能看到产品、健康检查、账号与站点档位、`openapi` 指纹、`block_types` 数量 → 接入正常。
有 `!` 开头的警告项：多半是**账号没有站点授权**或**套餐未开放 API**，按提示找平台方开通或去后台「套餐与续费」。

---

## 4. 装好后：第一句话怎么说

直接把目标说清楚，Agent 会按 `SKILL.md` 的档位路由：

- 新建：「照 `examples/blueprint-company-5p.json` 的结构，给我们公司做一个 5 页官网，先出蓝图干跑给我看」
- 改造：「首页首屏太挤，参考这张截图改成……（附图）」
- 内容：「把这 3 篇新闻导入，其中两篇 12 月 20 日 9 点发布」
- 样式：「主色换成深蓝，圆角 8px，不要动结构」

更多说法见 `prompts.md`（20 条示例话术）。

---

## 5. 常见安装问题

| 症状 | 原因 | 处理 |
|---|---|---|
| 技能列表里没有 | 目录层级/命名不对 | 见 §2 的四步排查 |
| 技能在，但一调用就报 401 | 环境变量没设或 token 过期 | 重跑 `doctor`；`101/102` 就是过期，重新登录 |
| 能读不能写 | 账号档位是「只读」 | 找平台方升到「可写」（发布/删站要「管理」） |
| 脚本报 `GT_API_BASE is not set` | 环境变量没导出 | `export GT_API_BASE=…`（Windows：`$env:GT_API_BASE="…"`） |
| PowerShell 脚本中文乱码 | PS 5.1 读无 BOM 的 UTF-8 | 本包的 `.ps1` 刻意保持纯 ASCII；中文提示只看 `.sh` 或文档 |
