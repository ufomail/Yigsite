# 艺个站 Yigsite

[![Release](https://img.shields.io/github/v/release/ufomail/Yigsite?color=4f46e5)](https://github.com/ufomail/Yigsite/releases)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/PHP-8.3%2B-777bb4)](https://github.com/ufomail/Yigsite)
[![Database](https://img.shields.io/badge/DB-SQLite-003b57)](https://github.com/ufomail/Yigsite)
[![CI](https://github.com/ufomail/Yigsite/actions/workflows/ci.yml/badge.svg)](https://github.com/ufomail/Yigsite/actions/workflows/ci.yml)

> AI 能直接操作的后台。PHP + SQLite 的单站点建站后台，43 种区块有参数契约，
> 整站结构可以一份蓝图写入——数据是本地一个文件，不需要 MySQL、Redis，也不需要 `composer install`。

[English](README.en.md) ｜ 简体中文

> **在线演示**（免安装，数据每天重置）→ <https://demo.yigsite.cn>
> **项目主页** → <https://yigsite.cn>　｜　**仓库** → <https://github.com/ufomail/Yigsite>

- 版本：`v0.1.1`
- 形态：**社区版**，独立演进（与商业版的关系见 [`UPSTREAM.md`](UPSTREAM.md)）
- 环境：PHP 8.3+（CI 跑 8.3 / 8.4；vendor 按 8.3 锁定，低于 8.3 起不来）
- 依赖：仓库已带 `vendor/`，开箱可跑
- 许可：MIT
- 参与：见 [`CONTRIBUTING.md`](CONTRIBUTING.md)

## 长什么样

<img src="public/static/site/shots/demo-light-hero.jpg" alt="前台：演示站首屏（主题 paper）" width="720">

前台。演示站「晨光咖啡」——页面、区块、内容都是通过接口写进去的，不是后台手点的。

<table>
<tr>
<td width="52%"><img src="public/static/site/shots/admin-blocks.png" alt="后台：页面区块编排"></td>
<td width="48%"><img src="public/static/site/shots/admin-content.png" alt="后台：内容管理"></td>
</tr>
<tr>
<td>后台 · 区块编排（43 种区块，可调顺序、参数、动效）</td>
<td>后台 · 内容管理（10 种类型，分类 / SEO / 定时发布）</td>
</tr>
</table>

---

## 1. 这是什么

一个可以自己托管的**单站点建站后台**：在后台改内容，前台自动出页面；同时提供 REST 接口，
让程序或 AI 助手也能操作同一个站点。

为「一个人维护一个官网」而做——不装 MySQL、不配 Redis、不用 npm build。

**为什么不用 WordPress**：如果你只是要一个自己的官网、又不想维护一整套 LAMP 环境，
这个仓库 clone 下来就能跑。代价要说清：它没有 WordPress 的插件与模板生态。

**不是什么**：不是多站点矩阵，不是给建站服务商的中台，不带 SaaS 计费、多租户、审批流。

## 2. 三分钟跑起来

```bash
git clone https://github.com/ufomail/Yigsite.git
cd Yigsite
php think run -p 9000
```

- 前台：<http://127.0.0.1:9000/>
- 后台：<http://127.0.0.1:9000/admin/Login/index>
- 接口：<http://127.0.0.1:9000/api/Login/index>

演示账号 **`admin` / `demo123`**，首次登录会强制修改密码（产品行为，不是 bug）。

用 Docker 也行：

```bash
docker compose up -d --build     # → http://localhost:8080
```

## 3. 目录结构

```
app/
  admin/       后台（控制器 + 视图），站点/页面/区块/内容/菜单/媒体/账号
  api/         接口应用（REST + JWT + 蓝图导入）
  siteweb/     前台渲染（按站点数据出页面）
  cli/         命令行（php think cli:user / cli:role）
  sys/config/  跨应用共用的配置枚举（无控制器与视图）
extend/        运行时基座：模型、服务、配置、中间件监听
public/        入口与静态资源（后台皮肤在 public/admin/css/yig.css）
database/      唯一的数据文件 yigsite.db（演示站数据已入库）
vendor/        依赖已提交，不用 composer install
aiwork/        AI 建站技能包（给 Claude Code / WorkBuddy 等用）
check.php      零依赖自检：php check.php
```

## 4. 演示站里有什么

虚构品牌「晨光咖啡」，数据全部为示例，不对应任何真实企业：

- **3 个页面**：首页 / 关于我们 / 联系我们
- **13 个区块**：导航、首屏、三个承诺、数据展示、在售产品、行动号召、页脚…
- **5 条内容**：3 款咖啡豆（产品）+ 2 篇烘焙日记（新闻）
- **3 个分类**：单品豆 / 拼配豆 / 烘焙日记
- **9 条前台导航**（含页脚）

主题 `paper`，布局 `full-width`。站点级设计层以 `ops/demo-site.css` 为唯一源，改完跑
`php ops/sync-demo-site-css.php` 写回数据文件（只同步主题与站点 CSS 行，不动页面和内容）。
想换成自己的站：后台「站点管理」改站名，再逐页改区块。

## 5. 数据在哪、怎么备份

```
database/yigsite.db      # 唯一数据文件（SQLite，40 张表）
public/uploads/          # 上传的图片（默认空）
```

- **备份**：复制 `database/` 与 `public/uploads/`（WAL 模式下请连 `*.db-wal`、`*.db-shm` 一起复制，或先停站）
- **迁移**：整包拷贝，不依赖外部数据库
- 没有安装器：删掉 `.db` 无法自举，请先备份

### 生产部署建议：把数据库放到 git 之外

默认库里带的是**演示种子数据**（`admin` / `demo123`）。如果你用 git 部署、并且每次发布都
`git reset --hard`，种子库会把线上账号覆盖掉。做法是把活库挪出去，在 `.env` 里改一行：

```ini
[DATABASE]
sqlite_path = /www/data/yigsite-main/yigsite.db   # 绝对路径，git 之外
database    = /www/data/yigsite-main/yigsite.db
```

然后从种子库复制一份过去：

```bash
mkdir -p /www/data/yigsite-main
sqlite3 database/yigsite.db ".backup '/www/data/yigsite-main/yigsite.db'"
```

这样发布只动代码，账号与用户数据不受影响。演示站则相反——它本来就该每次重置。

> 换 `sqlite_path` 后记得让该目录对 PHP-FPM 用户可写（`chown www:www`）。

### 内容与样式分离

站点内容（页面 / 区块 / 菜单 / 内容）与样式（站点 CSS）的更新方式不同：

- **内容**：由活库管理。后台、REST 接口、Agent 改的都是它，**发布时不要再 apply 蓝图**——
  `ops/apply-marketing.php` 是「从种子重建站点」的一次性初始化/重置工具，日常发布跑它会把
  后台改过的页面与区块覆盖回蓝图版本。
- **样式**：以 `ops/site.css` 为唯一源，发布时用 `php ops/sync-site-css.php` 只同步这一行 CSS，
  不碰内容。

主站就是这么跑的：发布脚本只拉代码 + 同步 CSS，页面与区块都留在活库里。

## 6. 文件存储：默认本地，可切对象存储

默认落 `public/uploads`（`config/filesystem.php` 的 `public` 盘，URL 前缀 `/uploads`）：

- 目录：`public/uploads/site/{站点code}/{年月}/文件名`
- 元数据：每次上传在 `cd_file` 记一行（路径/哈希/上传者/站点），用于秒传与素材库

切阿里云 OSS 改 5 处：

1. `.env` 的 `[APP]` 段填 `ALI_OSS_ACCESS_KEY_ID` / `ALI_OSS_ACCESS_KEY_SECRET`（**密钥不进仓库**）
2. `config/my.php`：`oss_status=true`、`oss_upload_type=server`、`oss_default_type=ali`、`ali_oss_endpoint`、`ali_oss_bucket`
3. 桶设为「公共读」（访问地址由 `https://{bucket}.{endpoint}/{key}` 拼出）
4. 对象键与本地同构：`site/{站点code}/{年月}/xxx.png`
5. 验证：后台上传一张图 → 看返回 URL 与 `cd_file` 最新行

**两个边界**：阿里云分支没有独立「访问域名」配置（上 CDN 要改 `extend/utils/oss/OssService.php`）；
切换只影响新上传，历史文件不迁移。

## 7. 用 AI 建站

`aiwork/siteweb-builder/` 是给 Agent 用的技能包：把它装进 Claude Code / WorkBuddy / OpenCode，
Agent 读它就能通过 `/api` 建站、改版、发内容。

```bash
# 配置（口令只放环境变量）
GT_API_BASE=http://127.0.0.1:9000/api
GT_API_USER=admin
GT_API_PASS=demo123

# 自检
php aiwork/siteweb-builder/tools/gt-api.ps1 doctor     # Windows
bash aiwork/siteweb-builder/tools/gt-api.sh doctor     # macOS / Linux
```

详细见 `aiwork/siteweb-builder/INSTALL.md`。

## 8. 开发与测试

```bash
php check.php      # 零依赖自检：运行壳 / .env / 库 / 应用目录 / autoload
```

CI 会跑三件事（`.github/workflows/ci.yml`）：PHP 8.1/8.2/8.3 的全量 `php -l`、`check.php`、
起服务打 `/`、`/products`、`/admin/Login/index`。

改代码前建议知道的两点：

- 后台皮肤是 `public/admin/css/yig.css`，`.env` 的 `ADMIN_SKIN` 决定用哪套
- 视图是 ThinkPHP 模板，`{extend}` 布局在**编译期**展开——改了 `_container.html` 要清 `runtime/temp/`

## 9. 常见问题

**能换 MySQL 吗？** 不建议。整个设计围绕"单文件、零运维"，换库要改连接与大量假设。

**能管多个站点吗？** 不能，这是单站点版。多站点是另一个产品线，不在本仓库范围。

**有插件市场 / 多套主题吗？** 没有。区块与 CSS 是开放的，可以自己做，但目前不提供生态。

**适合放生产环境吗？** 适合小流量官网（单机 SQLite）。高并发/多写请先评估，或换 PostgreSQL 方案。

**数据备份怎么做？** 复制 `database/` 和 `public/uploads/`，也可以定时 `sqlite3 .backup`。

## 10. 参与贡献

欢迎 Issue 与 PR，先看 [`CONTRIBUTING.md`](CONTRIBUTING.md)（有一份"受欢迎 / 会被婉拒"的清单）。
安全问题请不要开公开 Issue。

## 11. 已知边界（如实写）

- **单站点**：一个库管一个站点
- **没有安装器**：演示库已入库，删库无法自举
- **仅简体中文**：`cd_language` / `cd_ui_lang` 已裁剪为 `zh-cn`
- **Docker 镜像未在 CI 实测**（只验 `docker compose config`）
- 后台部分页面引用了未随仓库的「工具台」能力，运行到那些分支会提示不可用，属预期

## 12. 许可

MIT，见 [`LICENSE`](LICENSE)。演示数据全部虚构。
第三方组件遵循各自许可证，清单见 [`THIRD-PARTY-NOTICES.md`](THIRD-PARTY-NOTICES.md)。
