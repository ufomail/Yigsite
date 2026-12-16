# 更新日志

## 未发布

### 演示站改版（去模板味）

- 内置演示站「晨光咖啡」主题由 `nova` 换成 `paper`：暖纸色底、砖红主色、衬线标题、零圆角，
  去掉蓝紫渐变、胶囊按钮、大圆角卡片与居中三件套。
- 新增站点级设计层 `ops/demo-site.css`（文本唯一源）与同步脚本 `ops/sync-demo-site-css.php`：
  细线分节、左对齐标题组、竖排页边注、报纸三栏编号、衬线数字、非对称图文、方图编号图集、
  深墨 CTA；频道页渐变页头与胶囊筛选、详情页与表单统一到同一套语言；适配深色偏好与移动端。
- `database/yigsite.db` 里演示站的 `theme_code` 与 `cd_site_css` 全站行已同步为该版本；
  README / README.en 的主题说明与首屏截图一并更新。
- 纯视觉改动，没有改任何演示文案、区块或内容。

### 修复（后台 yig 皮肤）

- **主题设置抽屉**：补齐右侧「主题设置」在 yig 皮肤下的样式（标题/开关/皮肤选项/当前项高亮），
  皮肤选择现在会真正切换外壳与内页配色；抽屉改为从顶栏下方展开，打开后不再盖住开关按钮；
  内页 iframe 也会跟随切换皮肤；隐藏 yig 下无对应行为的「固定顶部 / 固定宽度」开关。
- **退出登录点不到**：顶部用户下拉改为在整个 `li.dropdown`（含菜单本身）上维持悬停，
  鼠标移向「安全退出」时不再 200ms 后自动收起。
- **后台首页点不动**：修复 `yig-shell.js` 的 `highLightMenuItem` 调用 jQuery 3 才有的
  `$.escapeSelector` 抛错，导致切回「后台首页」等无左侧菜单对应的标签时中断切换的问题。

---

## v0.1.1（2026-12-14）

**首个真正能跑起来的版本。** v0.1.0 的 vendor 被锁在 PHP 8.4，用 8.0～8.3 部署会在启动时
报 `Composer detected issues in your platform` —— 请直接用这一版。

### 修复

- **PHP 门槛修正**：vendor 此前是在 PHP 8.4 下安装的，symfony/finder 与 symfony/var-dumper
  的 v8.1 要求 `php >= 8.4.1`，导致 8.3 及以下一律起不来。现在 composer.json 用
  `config.platform.php = 8.3.0` 锁定依赖，两个包降到 v7.4，**最低支持版本变成 PHP 8.3**。
- README / composer.json / Dockerfile / CI 五处版本声明统一为 8.3。
- Dockerfile 基础镜像 `php:8.2-cli` → `php:8.3-cli`（原来镜像一启动就崩）。
- 新增 `.gitattributes`：文本统一 LF、Windows 脚本 CRLF、二进制不转换。

### 为什么最低是 8.3 而不是 8.0

依赖链里 maennchen/zipstream-php 3.x 要求 `php-64bit ^8.3`（phpoffice/phpspreadsheet 的依赖）。
降到 8.2 需连带降级 phpspreadsheet，风险大于收益，所以如实标到 8.3。

### CI

- 修好一直全红的 GitHub Actions。冒烟步骤原用 `set -e`，curl 连不上时整步直接退出（exit 7），
  真实原因被掩盖；现在会打印 server.log 并输出成 annotation。
- 矩阵从 8.1/8.2/8.3 调整为 **8.3 / 8.4**，语法检查 + 自检 + 冒烟全部通过。

---
## v0.1.0（2026-12-13）

首个可运行版本。

### 包含

- **四端同仓**：站点管理后台（`/admin`）、接口（`/api`）、前台（`/siteweb`）、命令行（`cli`）。
- **单文件数据**：站点/页面/区块/内容/账号全部存于 `database/yigsite.db`（SQLite），
  不依赖 MySQL / Redis / 外部服务；库内只保留演示真正用得到的表。
- **原创后台皮肤（yig）**：自研 MIT 皮肤，含侧栏外壳、卡片、表格、表单与登录页；
  不含 H+、layuiAdmin 等商业主题文件。
- **内置虚构演示站「晨光咖啡」**：3 个页面、13 个区块、5 条内容、3 个分类、9 条前台导航；
  品牌/产品/联系方式/ICP 均为虚构示例。
- **AI 建站技能包**：`aiwork/siteweb-builder/`，给 WorkBuddy / Claude Code / OpenCode 等 Agent 用，
  读它即可通过 `/api` 建站、改版、发内容（同 MIT 许可）。
- **演示账号**：`admin`，首登强制修改密码。
- **Docker**：`docker compose up -d --build` 一条命令启动。

### 已知边界

- 单站点版：一个库管理一个站点，没有多站点矩阵与代码生成器。
- 没有安装器：包内已带演示库，删库无法自举；新建站点在后台「站点管理」里建。
- 仅保留简体中文（`cd_language` / `cd_ui_lang` 已裁剪为 `zh-cn`）。
- 包内 `app/sys/config/` 只是配置枚举（无控制器与视图），供各应用共用类型定义。
- Docker 镜像未在构建环境实测（只验到 `docker compose config` 通过）。
- 后台部分页面引用了未随包的「工具台」能力，运行到那些分支会提示不可用，属预期。

### 关于本仓库

本仓库是**社区版**，自 v0.1.0 起独立演进：代码、文档、演示数据都在这里维护，接受 Issue 与 PR。
它与商业版（多站点矩阵）已分道，只继承 v0.1.0 这一个起点；分叉点与回流策略见 [`UPSTREAM.md`](UPSTREAM.md)。
