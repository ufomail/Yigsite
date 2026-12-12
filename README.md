# 艺个站 Yigsite

> 一个后台管一个网站：PHP + SQLite，下载解压 `php think run` 就能用；数据是本地一个文件，
> 不依赖 MySQL / Redis / 外部服务。后台、接口、前台三端同仓。

- 版本：`v0.1.0`　构建日期：`2026-12-13`
- 体积：57.8 MB / 6118 个文件
- 许可证：MIT（见 `LICENSE`）

---

## 1. 三条命令跑起来

**方式 A：Docker（推荐，免装 PHP 扩展）**

```bash
docker compose up -d --build
# 打开 http://localhost:8080
```

**方式 B：本机 PHP 8.1+**

```bash
php think run -p 9000
# 前台 http://127.0.0.1:9000/
# 后台 http://127.0.0.1:9000/admin/Login/index
```

**演示账号**

| 项 | 值 |
|---|---|
| 账号 | `admin` |
| 口令 | `demo123` |
| 说明 | 首次登录会**强制修改密码**（这是产品行为，不是 bug） |

> 演示站点是虚构的「晨光咖啡」：品牌、产品、新闻、联系方式、ICP 全部为示例数据，
> 不对应任何真实企业。它的存在是为了让你打开就能看到完整站点，而不是一个空后台。

---

## 2. 你会看到什么

| 入口 | 路径 | 说明 |
|---|---|---|
| 前台 | `/` | 演示站点（首页 / 产品 / 关于 / 联系） |
| 后台 | `/admin/Login/index` | 站点 / 页面 / 区块 / 内容 / 菜单 / 媒体 / 账号角色 |
| 接口 | `/api/Login/index` | REST + JWT，供程序与 AI 助手读写 |
| 命令行 | `php think list` | 业务命令（如 `php think cli:user help`） |

后台能改的东西：页面与区块（拖放排序）、内容与分类、导航菜单、站点级 CSS/JS、媒体库、账号与权限。

## 3. 数据在哪

```
database/yigsite.db      # 唯一的数据文件（SQLite）：站点/页面/区块/内容/账号全在这里
public/uploads/          # 上传的图片（默认空）
```

备份 = 复制 `database/` 目录；迁移 = 整包拷贝。没有外部依赖，也没有云服务锁定。

## 4. 目录速览

```
app/admin/      站群管理后台（PHP 控制器 + 视图）
app/api/        接口应用
app/siteweb/    前台渲染（按站点出页面）
app/cli/        命令行
extend/         运行时基座（数据模型 / 服务 / 配置）
public/         入口与静态资源（含后台皮肤 public/admin/css/yig.css）
database/       SQLite 库
```

## 5. 已知边界（如实说明）

- 这是**单站版**：一个库管一个站点。多站点矩阵与代码生成器属于另一条产品线，不在本包内。
- 后台皮肤是原创的 `yig` 皮肤（MIT）；仓库不含任何商业主题文件。
- 部分页面题目引用了未随包的「工具台」能力，运行到那些分支会提示不可用，属预期。

## 6. 许可与声明

- 代码以 **MIT** 发布，见 `LICENSE`。
- 演示数据（站点名、产品、文章、联系方式、ICP 号）均为虚构，仅用于展示。
- 第三方组件（ThinkPHP、Bootstrap、Font Awesome、bootstrap-table、layui、jQuery 等）各自遵循其许可证，
  清单见 `THIRD-PARTY-NOTICES.md`。

---

## English

**Yigsite** is a single-site CMS built on PHP + SQLite. Download, run `php think run`, done —
no MySQL, no Redis, no external services. One admin panel, one public site, one REST API,
and all your data in a single local SQLite file.

```bash
docker compose up -d --build   # http://localhost:8080
# or: php think run -p 9000
```

Demo login: `admin` / `demo123` — you will be asked to change it on first sign-in.

The bundled demo site ("Morninglight Coffee") is entirely fictional: brand, products, articles
and contact details are placeholders. It exists so the package opens to a complete site
instead of an empty admin panel.

Licensed under MIT. Third-party notices are in `THIRD-PARTY-NOTICES.md`.
