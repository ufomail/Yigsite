# 升级与回滚（Upgrade）

> 技能包会持续迭代。这份文档说清：**升级前做什么、怎么升、升完怎么验、出问题怎么退回。**

---

## 1. 先看要不要升

| 情况 | 建议 |
|---|---|
| 你在用的版本 == 最新版 | 不动 |
| 差 1 个版本，且 `CHANGELOG.md` 里有你需要的能力 | 升 |
| 差多个版本 | 直接升到最新（版本间为增量兼容，见 §5） |
| 你本地改过包内文档，且改动重要 | **先备份改动**再升（见 §2） |

版本信息在两处：包根 `README.md` 顶部（本包版本）、`CHANGELOG.md`（每版变更与兼容策略）。
包内还有 `manifest.json`（版本、构建时间、每个文件的 SHA-256）—— 用来确认"我这份没被人改过"和"两边是不是同一版"。

---

## 2. 升级前（3 步）

1. **记录当前版本**：看 `README.md` 顶部与 `manifest.json` 的 `version`；
2. **备份本地改动**：如果你改过包内任何文档，先复制出来（升级是**整体替换**，会覆盖）：

   ```bash
   cp -r siteweb-builder /tmp/siteweb-builder-backup-$(date +%Y%m%d)
   ```
3. **确认环境**：`tools/gt-api.sh doctor` 跑一次，记下契约指纹（`openapi` 的 bytes）与 `block_types` 数量 ——
   升级后拿这两个数字对比，就知道**接口侧有没有一起变**。

---

## 3. 怎么升（整体替换）

```bash
# 1) 备份旧目录（同上）
# 2) 解压新版本，得到 siteweb-builder-vX.Y/
# 3) 用新目录整体替换旧目录（目录名按你 Agent 的约定）
#    Claude Code:  .claude/skills/siteweb-builder/
#    opencode:     .opencode/skills/siteweb-builder/
#    WorkBuddy:    .workbuddy/skills/siteweb-builder/
# 4) 重启 Agent（技能是启动时扫描的）
```

> **不要把新旧文件混合**：文档之间有交叉引用（如 `SKILL.md` 指向 `references/*.md` 的具体小节），
> 混版本会出现"指向不存在的小节"。整体替换最省事。

---

## 4. 升级后自检（3 步，2 分钟）

```bash
# ① 体检：链路 + 授权 + 契约指纹 + block_types
bash tools/gt-api.sh doctor          # Windows: tools\gt-api.ps1 doctor

# ② 拿包内示例做一次真实干跑（不落库）
bash tools/gt-api.sh check examples/blueprint-company-5p.json

# ③ 对比升级前后的契约指纹与 block_types 数量（见 §2 第 3 步）
```

| 结果 | 说明 |
|---|---|
| `doctor` 全绿、`check` 返回 `status=200` | 升级完成 |
| `doctor` 里 `block_types` 与升级前不同 | 平台方加了/去了区块类型 → 按最新 `references/block-catalog.md` 用 |
| `check` 报字段错误 | 契约变了 → 对照 `references/blueprint-schema.md` 改你的蓝图 |
| `openapi` bytes 变化很大 | 接口有较大变更 → 看 `CHANGELOG.md` 的弃用/破坏性说明 |

---

## 5. 兼容策略（升级不会突然坏）

- **新增可选字段** → 小版本号 +1，**不通知**，旧蓝图继续可用；
- **字段改名 / 语义变化 / 删除** → 视为破坏性变更，**提前一个版本标注弃用**，并给出替代写法；
- 文档与接口不一致时 → **以接口返回为准**（`GET /system/openapi`），并把差异反馈给平台方。

---

## 6. 回滚

升级出问题时：

1. 把备份目录恢复回去（§2 第 2 步的备份）；
2. 重启 Agent；
3. 跑一次 `doctor` 确认链路正常。

> **数据不受影响的说明**：技能包是"说明书 + 客户端脚本"，**升级/回滚只影响操作方式，不碰站点数据**。
> 站点内容与页面在平台侧，回滚技能包不会让站点回退 —— 要回退站点本身，用发布快照（见 `SKILL.md` §9.1）。

---

## 7. 常见问题

| 问题 | 处理 |
|---|---|
| 升级后 Agent 说找不到某小节 | 新旧文件混用了 → 按 §3 整体替换 |
| 升级后 `check` 报未知区块类型 | 你的蓝图用了旧类型 → 对照 `references/block-catalog.md` 换掉 |
| 想同时用两个版本对比 | 放到两个目录、用两个不同的工作区（不要在同一工作区放两份同名技能） |
| 忘了备份本地改动 | 从 `manifest.json` 看出哪些文件与你手里的不一致，再从备份/原始包取回 |
