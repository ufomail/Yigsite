<?php
namespace base;

use think\facade\Db;

/**
 * 平台表结构闸门（2026-10-19）
 *
 * 目的：`cd_table.is_sys=1` 的表（元数据 / 权限 / 台账 / 语言 / 导入导出 / 表单 / 偏好等）
 * 结构只由 gtsys 上游维护；派生项目（qipeima）默认禁止新增 / 修改 / 删除其字段集与字段。
 *
 * 通道：CLI `fieldset` / `field` 的 `--allow-sys` 置位 `$allowSys`；
 * 后台控制器与配方默认不放行，避免派生项目绕过。
 *
 * 为什么放在 Service 入口而不是模型事件：
 *  - 模型事件只能拦"经模型"的路径，且 `onAfterInsert` 在插入后才触发，拦下来会留下脏元数据；
 *  - Service 入口在 insert 前，且覆盖 Controller / CLI / Recipe 三条写路径。
 *
 * 交付边界：本类只依赖 `base` 与 `Db`，不引用 `app\sys\*`（runtime 档也带得走）。
 */
class PlatformTableGuard
{
    /** 平台维护通道：仅 CLI `--allow-sys` 置位；默认 false */
    public static bool $allowSys = false;

    /** 目标表是否平台表（`cd_table.is_sys=1`） */
    public static function isPlatformTable($tableId): bool
    {
        if ($tableId === null || $tableId === '') {
            return false;
        }
        return (int) Db::name('table')->where('id', (string) $tableId)->value('is_sys') === 1;
    }

    /**
     * 结构写闸门：平台表只允许上游维护
     *
     * @param mixed  $tableId 目标 `cd_table.id`
     * @param string $action  动作描述（拼进报错，如"新增字段""删除字段"）
     * @throws \Exception 命中平台表且未开 `--allow-sys` 时抛出
     */
    public static function assertMutable($tableId, string $action = '修改字段结构'): void
    {
        if (static::$allowSys || !static::isPlatformTable($tableId)) {
            return;
        }
        throw new \Exception(
            "平台表（cd_table.is_sys=1）的结构只由 gtsys 上游维护，禁止{$action}；"
            . '如确需维护，请使用 CLI 的 --allow-sys 通道'
        );
    }

    /** 按字段集 ID 批量校验 */
    public static function assertFieldsetsMutable(array $fieldsetIds, string $action = '修改字段结构'): void
    {
        foreach (static::tableIdsOfFieldsets($fieldsetIds) as $tableId) {
            static::assertMutable($tableId, $action);
        }
    }

    /** 按字段 ID 批量校验 */
    public static function assertFieldsMutable(array $fieldIds, string $action = '修改字段定义'): void
    {
        foreach (static::tableIdsOfFields($fieldIds) as $tableId) {
            static::assertMutable($tableId, $action);
        }
    }

    /** 字段数据 → 目标表 ID（`fieldset_id` 优先，其次 `menu_id`；解析不到返回空串=放行） */
    public static function tableIdOfField(array $data): string
    {
        if (!empty($data['fieldset_id'])) {
            $tid = Db::name('fieldset')->where('id', (string) $data['fieldset_id'])->value('table_id');
            if ($tid !== null && $tid !== '') {
                return (string) $tid;
            }
        }
        if (!empty($data['menu_id'])) {
            $tid = Db::name('menu')->where('menu_id', (string) $data['menu_id'])->value('table_id');
            if ($tid !== null && $tid !== '') {
                return (string) $tid;
            }
        }
        return '';
    }

    /** 批量：字段集 ID → 表 ID（去重） */
    public static function tableIdsOfFieldsets(array $fieldsetIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $fieldsetIds), 'strlen')));
        if (!$ids) {
            return [];
        }
        $tableIds = Db::name('fieldset')->whereIn('id', $ids)->column('table_id');
        return array_values(array_unique(array_filter(array_map('strval', $tableIds), 'strlen')));
    }

    /** 批量：字段 ID → 表 ID（去重） */
    public static function tableIdsOfFields(array $fieldIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $fieldIds), 'strlen')));
        if (!$ids) {
            return [];
        }
        $rows = Db::name('field')->whereIn('id', $ids)->field('menu_id,fieldset_id')->select()->toArray();
        $out  = [];
        foreach ($rows as $row) {
            $tid = static::tableIdOfField($row);
            if ($tid !== '') {
                $out[$tid] = true;
            }
        }
        return array_keys($out);
    }
}
