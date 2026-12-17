# 多租户（SaaS）模式

> 适用：一实例多租户部署（平台方运营多个客户企业），或集团多公司。
> 前提：业务表已有 `tenant_id` 列并声明归属，`php gtsys tenant doctor` 覆盖率 100%。

---

## 1. 两个开关，别合并

| 配置 | 取值 | 作用 |
|---|---|---|
| `TENANT_MODE` | `single` / `multi` | **运行期强制程度**。single = 不强制租户谓词（存量兼容）；multi = 恒加 `tenant_id` 条件，未绑租户 fail closed |
| `TENANT_PROFILE` | `saas` / `group` | **只影响文案**（平台/租户 或 集团/公司），不改任何 SQL |

写在 `.env` 的独立段里：

```ini
[TENANT]
MODE = multi
PROFILE = saas
```

`config/tenant.php` 里必须用**点号**读：

```php
'mode'    => env('tenant.mode', 'single'),
'profile' => env('tenant.profile', 'saas'),
```

> **坑（实测）**：写成 `env('TENANT_MODE')` 会**永远读不到 .env**，静默返回默认值 `single`。
> 因为 ThinkPHP 的 env 按「段名_键名」存储：`[DATABASE] HOSTNAME` 对应 `env('database.hostname')`。
>
> 判据：`php runtime/probe-env.php` 或直接看 `php gtsys tenant doctor` 的「模式」一行必须是 `multi`。

---

## 2. 开通一个租户 = 三张表三行

| 表 | 作用 | 关键字段 |
|---|---|---|
| `cd_tenant` | 租户（客户企业） | `tenant_id`(ULID)、`name`、`platform_id`、`status=1`、`sku_limit`、`plan_id`、`expire_date` |
| `cd_user` | 登录账号 | `user_id`、`user`、`pwd`(bcrypt)、`status=1` |
| `cd_tenant_member` | 成员绑定 | `member_id`、`tenant_id`、`user_id`、`member_role=owner`、`status=1` |

CLI 优先：

```bash
php gtsys tenant init --tenant-name="客户A" --platform-name="默认平台" --uid=admin
php gtsys tenant doctor          # 判据：租户数 +1、成员孤儿 0
```

手工造（测试用，注意 ULID 26 位、`platform_id` 必须指向真实平台）：

```sql
INSERT INTO cd_tenant (tenant_id, name, short_name, status, sku_limit, platform_id, create_time, update_time)
VALUES ('01XXXX...26位', '客户A', '客户A', 1, 3, '<platform_id>', UNIX_TIMESTAMP(), UNIX_TIMESTAMP());
INSERT INTO cd_tenant_member (member_id, tenant_id, user_id, member_role, status, create_time)
VALUES ('01YYYY...26位', '01XXXX...', '<user_id>', 'owner', 1, UNIX_TIMESTAMP());
```

**开通后必验**：该用户登录 → `GET /api/sites` 返回空列表（fail closed，未授权任何站），而不是报错、也不是看到别人的站。

---

## 3. 域名归属

- 域名记在 **`cd_site_domain`**（带 `tenant_id`），不是 `cd_site.domain` 字段。
- 前台 `siteBase()` 按 Host 查 `cd_site_domain` 判定「是否域名访问」；查不到就退回 `/siteweb` 调试前缀。
- 同一域名**不能跨租户复用**（唯一索引在 `domain` 上，软删行仍占位）。
- 泛解析 `*.example.com` 可以绑到某租户的站，但泛解析**不包含裸域**，裸域要单独加记录。

> **坑**：只改 `cd_site.domain` 字段不会生效，站点链接仍带 `/siteweb` 前缀。必须往 `cd_site_domain` 插一行。

---

## 4. 配额

`cd_tenant` 上三个字段决定商业边界：

| 字段 | 含义 | 0 值 |
|---|---|---|
| `sku_limit` | 可开站点数上限 | 0 = 不限 |
| `plan_id` | 套餐 ID | NULL = 未定 |
| `expire_date` | 到期时间戳 | 0 = 永不过期 |

配额校验要在**业务层**做（开站/开域名前查租户配额），不要指望数据库约束。

---

## 5. 隔离口径：写入与读取是两套机制

这是最容易理解错的地方：

| 环节 | 机制 | 说明 |
|---|---|---|
| **写入** | 显式注入 `tenant_id` | 列的默认值是「默认租户」，**忘填不报错**，新租户数据会静默归到默认租户 |
| **站群 API 读取** | **站点授权**（`grantedSiteIds`） | 非超管只看被授权的站；超管不限 |
| **后台 CRUD 读取** | `data_scope_where()` | 按 `tenant_id` / `owner_id` 行级过滤 |

所以排查「A 租户能看到 B 的站」时，**先查授权，不是查租户**：

```bash
# 看某用户被授权了哪些站
GET /api/sites          # 用它自己的 token
# 对照库里的归属
SELECT code, tenant_id FROM cd_site WHERE code IN (...);
```

`tenant_id` 在后者的角色是**数据归属标记**（统计、迁租、审计），隔离执行靠授权分配——这是个产品设计选择，不是缺陷。

### JWT 场景的租户取值

`current_tenant_id()` 读会话 `{app}.tenant_id` → 再按成员关系兜底。**API 是无状态的，会话里没有 uid**，所以 multi 模式下必须补一条「从 `request()->uid` 取」的分支，否则写进去的 `tenant_id` 是空串。

判据：非超管用户建站后，库里该行的 `tenant_id` 应等于它的租户 ID，不是空、也不是默认租户。

---

## 6. 技能里的命令差异

| 场景 | 多租户下的差异 |
|---|---|
| 建站 / 改站 / 发内容 | 命令不变（租户由登录态决定，不需要传 `tenant_id`） |
| 查站点列表 | 非超管只返回授权站；「看不到站点」先查授权，别先怀疑租户 |
| 绑域名 | 先确认域名没有归属其他租户，否则 1062 唯一冲突 |
| 批量迁移 | 改 `tenant_id` 属于数据搬迁，必须同时迁 `cd_site_domain` / `cd_site_*` 全部子表 |

---

## 7. 上线检查表

- [ ] `php gtsys tenant doctor` → 覆盖率 100%、模式 `multi`、无待补项
- [ ] 租户 A 建站 → 库里 `tenant_id` = A
- [ ] 租户 B 建站 → 库里 `tenant_id` = B，且 A ≠ B
- [ ] 非超管登录 → 看不到未授权的站（fail closed，返回空列表而非报错）
- [ ] 域名不跨租户（同一域名只能属于一个租户）
- [ ] 配额字段已填（`sku_limit` / `plan_id` / `expire_date`）
- [ ] 到期租户的账号被拒绝（若已实现校验）

---

## 8. 反例（都踩过）

| 反例 | 后果 |
|---|---|
| `env('TENANT_MODE')` | 永远 single，SaaS 开不起来且不报错 |
| 只改 `cd_site.domain` 不插 `cd_site_domain` | 站内链接全带 `/siteweb` 前缀，SEO 重复内容 |
| 依赖 `tenant_id` 列默认值 | 新租户数据静默归默认租户，事后很难查 |
| 用超管账号测隔离 | 超管不受授权限制，会误判「隔离失效」 |
| 给表单类（`table_type=form`）表加 `tenant_id` | 竖表数据在 `cd_form_value`，横表根本不存在，加了也没用 |
