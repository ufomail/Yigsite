<?php

namespace base\sync;

use data\model\SyncField;
use data\model\SyncObject;

/**
 * 对象契约（`cd_sync_object` 的一行 + 其字段映射）
 *
 * 一条契约声明：**本地表 ↔ 外部对象** 的双向同步规则。本类是它的**只读视图 + 保存期校验**：
 *
 * | 要点 | 说明 |
 * |------|------|
 * | 幂等主键 `match_field` | **必填**（缺失即拒绝启用，见 §11.8 修正 9：Airbyte `append_dedup` 强制 primary_key） |
 * | 分页上限 | `page_size ≤ 100`、`max_pages ≤ 50`（对齐金蝶与业界小分页口径，防一轮拉爆） |
 * | 水位线 | `watermark_field`/`watermark_value` **只在整批落库成功后**由 Executor 推进 |
 * | 非幂等动作 | `unsafe_retry=0`（默认）时**不自动重试**，只允许人工重放 |
 *
 * 设计依据：`docs/superpowers/specs/2026-10-10-外部集成架构重规划-design.md` §4.1、§5。
 *
 * @author guangtui
 */
final class Contract
{
    /** 方向：仅拉取（外部 → 本地） */
    public const DIR_PULL = 1;
    /** 方向：仅推送（本地 → 外部） */
    public const DIR_PUSH = 2;
    /** 方向：双向 */
    public const DIR_BOTH = 3;

    /** 同步模式：全量（每轮拉全表，靠幂等 upsert 收敛；主数据默认） */
    public const MODE_FULL = 1;
    /** 同步模式：增量（按水位线取变更；需列表接口支持时间游标） */
    public const MODE_INCR = 2;

    /** 单页上限（金蝶列表接口 page_size 上限即 100，业界小分页口径一致） */
    public const MAX_PAGE_SIZE = 100;
    /** 单轮最多翻页数（防"接口给了个巨大的 total"把一轮跑成无限） */
    public const MAX_PAGES = 50;

    private array $row;
    private array $fields;

    private function __construct(array $row, array $fields)
    {
        $this->row    = $row;
        $this->fields = $fields;
    }

    /**
     * 按契约 code（或 ULID 主键）装载，并做保存期校验
     *
     * @throws SyncException 契约不存在 / 未启用 / 校验不过
     */
    public static function load(string $codeOrId): self
    {
        $codeOrId = trim($codeOrId);
        if ($codeOrId === '') {
            throw SyncException::config('契约标识不能为空');
        }

        $row = SyncObject::where('code', $codeOrId)->find();
        if ($row === null) {
            $row = SyncObject::find($codeOrId);
        }
        if ($row === null) {
            throw SyncException::config("契约「{$codeOrId}」不存在");
        }

        $c = self::fromRow($row->toArray());
        $c->validate();

        return $c;
    }

    /**
     * 由数组构造（**可选注入字段映射**：传入即不查库，供单测与"保存前预校验"复用）
     *
     * @param array      $row    契约行（cd_sync_object 的一行）
     * @param array|null $fields 字段映射行；null=按 object_id 查库
     */
    public static function fromRow(array $row, ?array $fields = null): self
    {
        if ($fields === null) {
            $objectId = (string) ($row['id'] ?? '');
            $fields   = $objectId === ''
                ? []
                : SyncField::where('object_id', $objectId)
                    ->where('status', 1)
                    ->order('sortid asc,id asc')
                    ->select()
                    ->toArray();
        }

        return new self($row, array_values($fields));
    }

    /**
     * 保存期校验（**fail-closed**：宁可拒绝，也不要跑起来才发现配置漏项）
     *
     * @throws SyncException
     */
    public function validate(): void
    {
        $code = $this->code();
        foreach (['local_table' => '本地表', 'local_pk' => '本地主键列'] as $k => $label) {
            if (trim((string) ($this->row[$k] ?? '')) === '') {
                throw SyncException::config("契约「{$code}」缺少{$label}（{$k}）");
            }
        }

        // ★ 幂等主键必填：没有它，"同一条外部记录同步两次"就会变成两条本地记录
        if ($this->matchField() === '') {
            throw SyncException::config(
                "契约「{$code}」未声明幂等主键 match_field —— 缺它无法保证重复拉取/重试不产生重复数据"
                    . "（外部主键字段名，如 number 或 id）"
            );
        }

        if (trim((string) ($this->row['local_model'] ?? '')) === '') {
            throw SyncException::config("契约「{$code}」缺少本地模型 local_model");
        }

        $dir = $this->direction();
        if (!in_array($dir, [self::DIR_PULL, self::DIR_PUSH, self::DIR_BOTH], true)) {
            throw SyncException::config("契约「{$code}」的 direction 非法：{$dir}（1 拉取 / 2 推送 / 3 双向）");
        }
        if ($this->canPull() && $this->apiList() === '') {
            throw SyncException::config("契约「{$code}」方向含拉取，但未配置列表接口 api_list");
        }
        if ($this->canPush() && $this->apiSave() === '') {
            throw SyncException::config("契约「{$code}」方向含推送，但未配置保存接口 api_save");
        }
        if ($this->syncMode() === self::MODE_INCR && $this->watermarkField() === '') {
            throw SyncException::config(
                "契约「{$code}」是增量模式（sync_mode=2），但未声明水位线字段 watermark_field"
                    . "（金蝶物料/客户的列表接口**不返回** modify_time，主数据请用 sync_mode=1 全量 + 幂等 upsert）"
            );
        }
        if ($this->fields() === []) {
            throw SyncException::config("契约「{$code}」还没有任何字段映射（cd_sync_field 为空）");
        }
    }

    // ── 标量访问器 ────────────────────────────────────────────────────────────

    public function id(): string
    {
        return (string) ($this->row['id'] ?? '');
    }

    public function code(): string
    {
        return (string) ($this->row['code'] ?? '');
    }

    public function name(): string
    {
        return (string) ($this->row['name'] ?? '');
    }

    public function localTable(): string
    {
        return (string) ($this->row['local_table'] ?? '');
    }

    /** 本地模型类名（引擎用**数据层模型**写业务表，避免依赖 app/ —— 交付物不得依赖应用层） */
    public function localModel(): string
    {
        return trim((string) ($this->row['local_model'] ?? ''));
    }

    public function localPk(): string
    {
        return (string) ($this->row['local_pk'] ?? 'id');
    }

    public function externalObject(): string
    {
        return (string) ($this->row['external_object'] ?? '');
    }

    public function direction(): int
    {
        return (int) ($this->row['direction'] ?? self::DIR_PULL);
    }

    public function canPull(): bool
    {
        return in_array($this->direction(), [self::DIR_PULL, self::DIR_BOTH], true);
    }

    public function canPush(): bool
    {
        return in_array($this->direction(), [self::DIR_PUSH, self::DIR_BOTH], true);
    }

    public function apiList(): string
    {
        return (string) ($this->row['api_list'] ?? '');
    }

    public function apiDetail(): string
    {
        return (string) ($this->row['api_detail'] ?? '');
    }

    public function apiSave(): string
    {
        return (string) ($this->row['api_save'] ?? '');
    }

    public function apiDelete(): string
    {
        return (string) ($this->row['api_delete'] ?? '');
    }

    /** ★ 幂等主键：外部记录里代表"这条是谁"的字段名 */
    public function matchField(): string
    {
        return trim((string) ($this->row['match_field'] ?? ''));
    }

    /**
     * 外部系统的"接口 ID 字段"（默认 `id`）
     *
     * 与 {@see matchField()} 是**两件事**，别混：
     *   · `match_field`（如金蝶 `number`）—— 业务唯一键，用来判"这条记录是不是同一条"；
     *   · `ext_id_field`（如金蝶 `id`）—— **调接口用的主键**（详情/保存/删除都认它）。
     * 金蝶的 `number` 是业务编码、`id` 是内部主键；拿 number 当 id 去保存，会被当成"新建"，
     * 于是要求全套必填字段（实测报"基本单位不允许为空…"）—— 2026-10-10 真机踩过。
     */
    public function extIdField(): string
    {
        $f = trim((string) ($this->row['ext_id_field'] ?? ''));

        return $f !== '' ? $f : 'id';
    }

    public function watermarkField(): string
    {
        return trim((string) ($this->row['watermark_field'] ?? ''));
    }

    public function watermarkValue(): string
    {
        return (string) ($this->row['watermark_value'] ?? '');
    }

    public function pageSize(): int
    {
        $n = (int) ($this->row['page_size'] ?? self::MAX_PAGE_SIZE);

        return max(1, min($n > 0 ? $n : self::MAX_PAGE_SIZE, self::MAX_PAGE_SIZE));
    }

    public function maxPages(): int
    {
        $n = (int) ($this->row['max_pages'] ?? self::MAX_PAGES);

        return max(1, min($n > 0 ? $n : self::MAX_PAGES, self::MAX_PAGES));
    }

    public function syncMode(): int
    {
        return (int) ($this->row['sync_mode'] ?? self::MODE_FULL);
    }

    public function triggerOnSave(): bool
    {
        return (int) ($this->row['trigger_on_save'] ?? 0) === 1;
    }

    public function triggerOnDelete(): bool
    {
        return (int) ($this->row['trigger_on_delete'] ?? 0) === 1;
    }

    /** 严格模式：行级错误是否让整批失败（默认否 —— 记台账继续，对齐 Airbyte `_airbyte_meta` 口径） */
    public function strictMode(): bool
    {
        return (int) ($this->row['strict_mode'] ?? 0) === 1;
    }

    /** ★ 非幂等动作是否允许自动重试（默认**不允许**） */
    public function unsafeRetry(): bool
    {
        return (int) ($this->row['unsafe_retry'] ?? 0) === 1;
    }

    /** 字段映射行（已按 sortid 排序、只含启用项） */
    public function fields(): array
    {
        return $this->fields;
    }

    /** 原始行（只读；给 CLI/doctor 展示用） */
    public function row(): array
    {
        return $this->row;
    }

    /**
     * 推进水位线 —— **只在整批落库成功后**调用（Executor 负责时机，本方法只管写）
     *
     * 语义（对齐 Airbyte "source 发出且 destination 确认回显才生效"）：
     * 数据没落库就推进水位线 = 永久丢数据；故这里刻意做成**显式调用**而非自动跟随。
     */
    public function saveWatermark(string $value): void
    {
        if ($this->watermarkField() === '') {
            return;
        }
        SyncObject::where('id', $this->id())->update([
            'watermark_value' => $value,
            'update_time'     => time(),
        ]);
        $this->row['watermark_value'] = $value;
    }
}
