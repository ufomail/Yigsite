# 艺个站 Yigsite

[![Release](https://img.shields.io/github/v/release/ufomail/Yigsite?color=4f46e5)](https://github.com/ufomail/Yigsite/releases)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/PHP-8.0%2B-777bb4)](https://github.com/ufomail/Yigsite)
[![Database](https://img.shields.io/badge/DB-SQLite-003b57)](https://github.com/ufomail/Yigsite)
[![Docker](https://img.shields.io/badge/Docker-ready-2496ed)](https://github.com/ufomail/Yigsite/blob/main/Dockerfile)

> 一个人，一个网站。PHP + SQLite，下载解压 `php think run` 就能用。
> 数据是本地一个文件，不需要 MySQL、Redis 或任何外部服务。

[English](README.en.md) ｜ 简体中文

- 版本：`v0.1.0`
- 环境：PHP 8.0+（CI 跑 8.1 / 8.2 / 8.3，本地在 8.4 上验证）
- 依赖：仓库已带 `vendor/`，**不需要 composer install**
- 许可证：MIT（见 `LICENSE`）
- 形态：**社区版**，独立演进；与商业版的关系见 [`UPSTREAM.md`](UPSTREAM.md)
- 想参与：见 [`CONTRIBUTING.md`](CONTRIBUTING.md)

---

## 1. 这是什么

一个可自托管的**单站点建站后台**：后台改内容、前台自动出页面、接口给程序（或 AI 助手）调用。
为「一个人维护一个官网」而做——不用装 MySQL，不用配 Redis，不用 npm build。

**为什么不用 WordPress**：如果你只是要一个自己的官网、又不想维护一整套 LAMP 环境，
这个包解压就能跑；坏处照实说——它没有 WordPress 的插件与模板生态。

**不是什么**：不是多站点矩阵，不是建站服务商的中台，不带 SaaS 计费、多租户、审批流。

## 2. 两种方式跑起来

**A. Docker**

```bash
docker compose up -d --build
# 打开 http://localhost:8080
```

**B. 本机 PHP**

```bash
php think run -p 9000
# 前台 http://127.0.0.1:9000/
# 后台 http://127.0.0.1:9000/admin/Login/index
```

## 3. 演示账号

| 项 | 值 |
|---|---|
| 账号 | `admin` |
| 口令 | `demo123` |
| 行为 | 首次登录**强制改密**（产品设计，不是 bug） |

改完密码后进后台；后台侧栏按「站点与域名 / 内容与线索 / 系统管理」分组。

## 4. 入口一览

| 入口 | 地址 | 说明 |
|---|---|---|
| 前台首页 | `/` | 演示站点首页 |
| 内容列表 | `/products` | 按内容类型聚合的列表页 |
| 单页 | `/p/{slug}` | 如 `/p/about`、`/p/contact` |
| 后台 | `/admin/Login/index` | 站点 / 页面 / 区块 / 内容 / 菜单 / 媒体 / 账号角色 |
| 接口 | `/api/Login/index` | REST，JWT 鉴权 |
| 命令行 | `php think list` | 本包提供 `cli:user`、`cli:role` |

## 5. 演示站里有什么

虚构品牌「晨光咖啡」（咖啡豆电商 + 烘焙日记），数据均为示例，不对应任何真实企业：

- **3 个页面**：首页 / 关于我们 / 联系我们
- **13 个区块**：导航、首屏、三个承诺、数据展示、在售产品、行动号召、页脚等
- **5 条内容**：3 款咖啡豆（产品）+ 2 篇烘焙日记（新闻）
- **3 个分类**：单品豆 / 拼配豆 / 烘焙日记
- **9 条前台导航**（含页脚导航）

主题 `nova`，布局 `full-width`。想换成自己的站：后台「站点管理」改站名与配置，再逐页改区块内容。

## 6. 数据在哪、怎么备份

```
database/yigsite.db      # 唯一的数据文件（SQLite，40 张表）：站点/页面/区块/内容/账号全在这里
public/uploads/          # 上传的图片（默认空）
```

- **备份**：复制 `database/` 与 `public/uploads/` 两个目录即可
- **迁移**：整包拷贝，不依赖外部数据库
- **重置演示**：删掉 `database/yigsite.db` 后本包无法自举（没有安装器），请先备份

## 7. 文件存储：默认本地，可切对象存储

**默认（本包当前状态）：本地磁盘**

- 落盘根目录：`public/uploads`（`config/filesystem.php` 的 `public` 盘，URL 前缀 `/uploads`）
- 目录规则：`public/uploads/site/{站点code}/{年月}/文件名`；无站点归属时是 `public/uploads/{年月}/`
- 元数据：每次上传在 `cd_file` 记一行（路径 / 哈希 / 上传者 / 站点），用于秒传去重与素材库

**存到阿里云 OSS：改 5 处**

1. `.env` 的 `[APP]` 段填密钥（**不要写进 `config/my.php`**，那个文件会被提交）：

```ini
[APP]
ALI_OSS_ACCESS_KEY_ID = 你的AccessKeyId
ALI_OSS_ACCESS_KEY_SECRET = 你的AccessKeySecret
```

2. `config/my.php` 打开开关并填桶：

```php
'oss_status'             => true,                              // 总开关
'oss_upload_type'        => 'server',                          // server = 服务端上传；client = 浏览器直传
'oss_default_type'       => 'ali',                             // ali | qiniuyun
'ali_oss_endpoint'       => 'oss-cn-shenzhen.aliyuncs.com',    // 地域节点
'ali_oss_bucket'         => '你的桶名',
```

3. **桶设为「公共读」**：访问地址由 `https://{bucket}.{endpoint}/{objectKey}` 拼出，私有桶会 403。
4. 对象键与本地同构：`site/{站点code}/{年月}/xxx.png`。
5. 验证：后台上传一张图 → 返回 URL 应是 `https://桶名.节点/...` → `cd_file` 最新行 `filepath` 一致。

**七牛云**：`oss_default_type` 改 `qiniuyun`，填 `qny_oss_accessKey` / `qny_oss_secretKey`，
外加 **`qny_oss_domain`**（七牛必须有自有访问域名）。

**两个边界**

- **不支持 CDN / 自定义域名**：阿里云分支没有独立「访问域名」配置，URL 由 `bucket + endpoint` 硬拼。
- **切换不迁移**：`oss_status` 打开只影响新上传，`public/uploads` 里的历史文件仍走原 URL。

## 8. 用 AI 建站（可选，随包附带）

`aiwork/siteweb-builder/` 是一套**给 AI Agent 用的技能包**：把建站/改版/发内容/调样式的流程写成文档，
连同接口参考、区块目录、蓝图 schema 一起给 Agent 读，它就能直接调本包的 `/api` 操作站点。

两者分工：**本包提供接口**（JWT 鉴权 + 蓝图接口），**技能包教 Agent 怎么用这些接口**。

装到哪里：WorkBuddy、Claude Code、OpenCode 等支持「技能/插件目录」的 Agent —— 把
`aiwork/siteweb-builder/` 整个目录放进去即可；不想装，也能当文档直接读。

三步开始：

1. 配 API 根与账号（**口令只放环境变量**，别写进文件）：

```ini
GT_API_BASE = http://127.0.0.1:9000/api
GT_API_USER = admin
GT_API_PASS = 你的口令
```

2. 自检连通性：`tools/gt-api.ps1 doctor`（Windows）/ `tools/gt-api.sh doctor`（macOS·Linux）
3. 让 Agent 读 `SKILL.md`，用一句话说需求即可开工

完整说明见 `aiwork/siteweb-builder/INSTALL.md`；它发的是**同一份 MIT**，
不含任何商业许可与内部上架文档。

## 9. 常用改动

| 想做什么 | 改哪里 |
|---|---|
| 换站名 / 站点配置 | 后台「站点管理」→ 选中站点 → 编辑 |
| 换后台皮肤 | `.env` 的 `ADMIN_SKIN`（`yig` 本站皮肤；`hplus` 为历史皮肤，本包已剔除相关文件） |
| 换端口 | `php think run -p <端口>`；Docker 改 `docker-compose.yml` 的端口映射 |
| 绑域名 | 后台「域名绑定」加域名；反向代理指到本服务即可 |
| 改上传大小限制 | `config/base.php` 的 `file_size`（单位 MB，默认 20）；接口另有 `config/my.php` 的 `api_upload_max` |

## 10. 已知边界（如实说明）

- **单站点**：一个库管一个站点，没有多站点矩阵与代码生成器（那是另一条产品线）。
- **没有安装器**：包内已带演示库，删库无法自举；新建站点在后台「站点管理」里建。
- **只保留简体中文**：`cd_language` / `cd_ui_lang` 已裁剪为 `zh-cn`。
- **包内 `app/sys/config/` 只是配置枚举**（22 个文件，无控制器与视图），供各应用共用类型定义。
- **Docker 镜像未在本机构建验证**（构建环境未运行 Docker 守护进程），只验证了 `docker compose config` 通过。
- 后台部分页面引用了未随包的「工具台」能力，运行到那些分支会提示不可用，属预期。

## 11. 许可与声明

- 代码以 **MIT** 发布，见 `LICENSE`。
- 演示数据（站点名、产品、文章、联系方式、ICP 号）全部虚构，仅用于展示。
- 第三方组件（ThinkPHP、Bootstrap、Font Awesome、bootstrap-table、layui、jQuery 等）遵循各自许可证，
  清单见 `THIRD-PARTY-NOTICES.md`。
