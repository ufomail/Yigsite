# 参与贡献（CONTRIBUTING）

先谢谢你看这份文档。下面是最短路径，别被篇幅吓到。

## 最快上手

```bash
git clone https://github.com/ufomail/Yigsite.git
cd Yigsite
php think run -p 9000        # 前台 :9000/  后台 :9000/admin/Login/index
```

演示账号 `admin` / `demo123`（首登会要求改密）。
依赖已在 `vendor/` 里，**不需要 composer install**；数据在 `database/yigsite.db`。

自检：

```bash
php check.php          # 运行壳 / .env / 库 / 应用目录 / autoload
```

## 提 PR 之前

1. **先开 Issue 说场景**（除非是错字/一行修复）。我们要先确认"该不该做"，再谈"怎么做"。
2. **一个 PR 只做一件事**。顺手重构、改格式、换依赖会让人没法评审。
3. **不要提交**：`runtime/` 下的缓存、`public/uploads/` 里的图片、`database/*.db` 的改动
   （演示库是刻意入库的，除非你的 PR 就是在改演示数据）。

## 代码风格

- PHP 8 语法，4 空格缩进，文件 UTF-8 **无 BOM**
- 控制器不要直接 `db()` 查业务表，走模型/服务
- 关键分支写中文注释，说明**为什么**这么写（不是复述代码）
- 视图改动请同时在桌面与手机宽度看一眼

## 哪些 PR 受欢迎

- 文档纠错、部署踩坑补充（尤其 Nginx / 宝塔 / 1Panel）
- 区块类型、编辑器体验、移动端适配
- 性能与安全问题（SQLite 并发、上传校验、XSS）
- 演示站内容打磨（**必须虚构**，不能出现真实公司/联系方式）

## 哪些 PR 会被婉拒

- 引入商业授权皮肤或其素材（H+、layuiAdmin 等）
- 多站点矩阵 / 批量发布 / 代运营相关能力（那是商业版的范围，见 `UPSTREAM.md`）
- 引入新的重量级依赖（本项目卖点之一是"下载即跑"，能不装就不装）
- 把数据库换成 MySQL/PostgreSQL 的重构

## 提交信息

```
fix(admin): 修复区块排序在空列表时报错
feat(block): 新增「价格表」区块
docs: 补充宝塔部署步骤
```

## 安全

发现安全问题**不要**开公开 Issue，直接邮件联系维护者（见 README 的联系方式），
我们会在修复并发布后一起公开说明。
