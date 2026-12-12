<?php

namespace base\sync;

use data\model\SyncMap;

/**
 * 幂等对照表（`cd_sync_map`）：**外部 ID ↔ 本地主键** 的唯一事实来源
 *
 * 为什么必须有它（而不是在业务表上加个 `ext_id` 列）：
 *   1. **幂等 upsert 的依据** —— 拉取时先按 `(object_id, ext_id)` 查对照，命中即 update、未命中才 insert；
 *      唯一索引 `uq_sync_map_object_id_ext_id_delete_time` 是这条保证的**物理基础**（DB 层兜底，防并发重复导入）。
 *   2. **推送需要外部 ID** —— 本地改一条记录要推给外部，得知道它对应外部哪条（`ext_id` 反查）。
 *   3. **业务表不用被污染** —— 外部 ID 属于"集成层元数据"，不该混进业务列（旧栈在业务表塞 `kingdee_id`
 *      的做法，正是"一个对象只能接一个外部系统"的根因）。
 *
 * 软删语义：对照行软删后**可以还原**（同一外部 ID 再次出现时把旧行恢复并改绑本地主键），
 * 避免"删了又建"产生两行对照导致后续 update 打到已删记录上。
 *
 * @author guangtui
 */
final class KeyMap
{
    /**
     * 按外部 ID 查对照（**含软删行**）
     *
     * @return array{id:string,local_table:string,local_pk:string,delete_time:int|null}|null
     */
    public static function find(string $objectId, string $extId): ?array
    {
        if ($objectId === '' || $extId === '') {
            return null;
        }
        $row = SyncMap::withTrashed()
            ->where('object_id', $objectId)
            ->where('ext_id', $extId)
            ->order('id desc')
            ->find();

        return $row === null ? null : $row->toArray();
    }

    /** 外部 ID → 本地主键值（只认未软删的对照行） */
    public static function localPkOf(string $objectId, string $extId): ?string
    {
        $row = self::find($objectId, $extId);
        if ($row === null || !empty($row['delete_time'])) {
            return null;
        }

        return (string) $row['local_pk'];
    }

    /**
     * 绑定/更新对照（幂等）
     *
     * 命中（含软删恢复）→ 更新本地主键与末次同步时间；未命中 → 新建。
     *
     * @return string 对照行 id
     */
    public static function bind(string $objectId, string $extId, string $localTable, string $localPk, string $extVersion = ''): string
    {
        if ($objectId === '' || $extId === '') {
            throw SyncException::config('绑定幂等对照需要 object_id 与 ext_id');
        }

        $now = time();
        $row = self::find($objectId, $extId);

        if ($row !== null) {
            $data = [
                'local_table'    => $localTable,
                'local_pk'       => $localPk,
                'ext_version'    => $extVersion,
                'last_sync_time' => $now,
                'update_time'    => $now,
                'delete_time'    => null,   // 软删还原（显式置 NULL，SoftDelete trait 认这个列）
            ];
            SyncMap::withTrashed()->where('id', $row['id'])->update($data);

            return (string) $row['id'];
        }

        $m = new SyncMap();
        $m->save([
            'object_id'      => $objectId,
            'ext_id'         => $extId,
            'local_table'    => $localTable,
            'local_pk'       => $localPk,
            'ext_version'    => $extVersion,
            'last_sync_time' => $now,
            'create_time'    => $now,
            'update_time'    => $now,
        ]);

        return (string) $m->getKey();
    }

    /** 解除对照（本地记录被推送删除后调用；物理删，避免残留软删行挡住重新绑定） */
    public static function unbind(string $objectId, string $extId): void
    {
        SyncMap::withTrashed()
            ->where('object_id', $objectId)
            ->where('ext_id', $extId)
            ->delete(true);
    }

    /** 契约下的对照行数（doctor / 台账核对用） */
    public static function count(string $objectId): int
    {
        return (int) SyncMap::where('object_id', $objectId)->count();
    }
}
