<?php

namespace base;

use think\facade\Db;
use think\Model;

/**
 * master-detail 主子表单子表对账服务（2026-09-16）
 *
 * 前端 gtsys-subgrid 收集的行数组（数据契约 spec §6.1）与本服务逐行对账落库：
 *
 *   POST 主表字段 + "<子表别名>": [ {行数据...}, ... ]
 *
 * 对账语义（spec §6.2，与数据层级联 cascade_* 模板**不同**）：
 *
 *   | 行状态                    | 后端动作                       |
 *   |---------------------------|--------------------------------|
 *   | 无主键 + 非删除            | insert（注入外键）             |
 *   | 有主键 + 非删除            | update 该行（不改主键）        |
 *   | 有主键 + _deleted=1        | 物理删（软删表走软删 delete_time）|
 *   | 有主键 + _deleted=1 且记录不存在 | 忽略（幂等）              |
 *   | 无主键 + _deleted=1        | 忽略                           |
 *   | DB 有但提交未出现的行      | **不处理**（保持）             |
 *
 * 事务：本服务**不**开启事务——由调用方（控制器保存方法）用 Db::transaction(fn) 包裹
 * 主表 + 全部子表，任一异常整体回滚（spec §6.3）。
 *
 * 说明：与数据层级联的区别——数据层 cascade_update 是全量对账（$keepIds whereNotIn
 * 删除未提交行），与主子表单「DB 有但未提交 → 保持」契约冲突，故不复用。
 */
class SubgridService
{
    /** 前端契约保留键（不落库）：_deleted 删除标记 / _row_sn 前端行序辅助 */
    private const CONTRACT_KEYS = ['_deleted', '_row_sn'];

    /**
     * 逐行对账保存子表数据
     *
     * @param string  $modelClass 子表数据模型类（data\model\Xxx），禁止 db() 直查
     * @param string  $pk         子表主键字段名
     * @param bool    $hasDt      子表是否有软删除字段（delete_time）：true → 软删；false → 物理删
     * @param int|string $masterPk 主表主键值（注入子表外键；int 自增或 ULID 字符串均可）
     * @param string  $fk         子表外键字段名（cd_table_relation.sub_key）
     * @param array   $rows       前端提交的子表行数组（含 _deleted/_row_sn 契约键）
     * @throws \Throwable 任一行落库异常向上抛（由调用方事务回滚）
     */
    public static function reconcile(
        string $modelClass,
        string $pk,
        bool $hasDt,
        int|string $masterPk,
        string $fk,
        array $rows
    ): void {
        if ($rows === []) {
            return; // 无行 → 零操作
        }
        if (!class_exists($modelClass)) {
            // 显式抛错而非静默跳过：从表数据模型缺失（忘了 gen data）时，静默会让"整组子表行
            // 凭空消失"——事务照样提交成功、主表落库，最难排查的一类假成功（2026-09-16 实测）。
            throw new \RuntimeException(
                "子表数据模型不存在：{$modelClass}（请先执行 `php gtsys gen data <从表 table_id>` 生成数据层）"
            );
        }
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $deleted = !empty($row['_deleted']);
            // 行主键保留原类型（int 自增 / ULID 字符串）：勿 (int) 强转，ULID 会被截断成数字前缀
            $rowPk    = $row[$pk] ?? '';
            $hasRowPk = !($rowPk === null || $rowPk === '' || $rowPk === 0 || $rowPk === '0');
            foreach (self::CONTRACT_KEYS as $key) {
                unset($row[$key]);
            }
            $row[$fk] = $masterPk; // 行归属主表：外键统一注入

            // —— 删除分支 ——
            if ($deleted) {
                if (!$hasRowPk) {
                    continue; // 无主键 + 删除标记 → 忽略（前端可能没拿到主键）
                }
                // 有主键 + 删除：先判存在（不存在 → 幂等忽略）
                $exists = $modelClass::where($pk, $rowPk)->find();
                if (!$exists) {
                    continue;
                }
                if ($hasDt) {
                    $exists->delete(); // 软删表 → 模型 SoftDelete 写 delete_time
                } elseif (method_exists($exists, 'force')) {
                    $exists->force()->delete(); // 无软删列：模型仍带 SoftDelete trait 时强删（防写不存在的列）
                } else {
                    $exists->delete(); // 无 SoftDelete trait：delete() 即物理删
                }
                continue;
            }

            // —— 非删除分支 ——
            unset($row[$pk]); // 主键不参与字段写入（新增无主键；更新按主键定位）
            if ($hasRowPk) {
                // 有主键 + 非删除 → update 该行（按主键定位，不改主键）
                // 用**模型实例 save()** 而非查询构造器 update()：前者触发自动时间戳
                // （update_time）与模型事件，且天然排除已软删行；后者只发裸 SQL。
                $rowModel = $modelClass::where($pk, $rowPk)->find();
                if ($rowModel) {
                    $rowModel->save($row);
                }
            } else {
                // 无主键 + 非删除 → insert（模型 create：自动时间戳 + 软删字段默认值）
                // 租户归属自动填充（2026-10-22）：从表声明了 data_scope_field 且本行该列为空时
                // 写入当前登录租户 —— 否则经主子表单录入的子表行会落成"公共"，其他租户可见
                $row = self::fillDataScopeOwner($modelClass, $row);
                $modelClass::create($row);
            }
        }
    }

    /**
     * 子表行租户归属自动填充
     *
     * 判据：从表 cd_table.data_scope_field 非空、当前登录用户绑定了租户、
     * 且本行该列为空/0（未显式传值）。显式传了值的行不覆盖（支持平台侧录入）。
     *
     * @param string $modelClass 子表数据模型类
     * @param array  $row        待写入的行数据
     * @return array 补过归属的行数据
     */
    private static function fillDataScopeOwner(string $modelClass, array $row): array
    {
        $tenantId = function_exists('current_tenant_id') ? (string) current_tenant_id() : '';
        if ($tenantId === '') {
            return $row; // 超管 / CLI / 未绑定租户：保持原值
        }
        try {
            $tableName = (new $modelClass())->getTable();
            // 物理表名（cd_xxx）→ 元数据逻辑名（xxx）
            $logical = (string) preg_replace('/^cd_/', '', $tableName);
            $field = (string) \think\facade\Db::name('table')
                ->where('table_name', $logical)
                ->whereNull('delete_time')
                ->value('data_scope_field');
            if ($field === '') {
                return $row;
            }
            // 未显式给值（缺键 / 空串 / 0）才补，避免覆盖平台侧手工指定的归属
            if (!array_key_exists($field, $row) || $row[$field] === '' || $row[$field] === '0' || $row[$field] === 0) {
                $row[$field] = $tenantId;
            }
        } catch (\Throwable $e) {
            // 元数据不可用（如独立表/视图）时不阻断写入
        }
        return $row;
    }

    /**
     * 回填子表行（编辑/详情页）：按主表外键查询未删除行
     *
     * @param string $modelClass 子表数据模型类
     * @param string $fk         子表外键字段名
     * @param int|string $masterPk 主表主键值（int 自增 / ULID 字符串）
     * @param string $order      排序列（空 → 按主键正序）：子表有 sort 列时传它，
     *                           与前端提交的行序（DOM 顺序 → sort 1..N）一致
     * @return array 子表行数组（供 {$子表数组} 回填协议，含主键）
     */
    public static function rowsByFk(string $modelClass, string $fk, int|string $masterPk, string $order = ''): array
    {
        // 显式枚举「无主键」：ULID 主键下 `<= 0` 已无意义（非数字串与 int 比较会退化）
        if ($masterPk === null || $masterPk === '' || $masterPk === 0 || $masterPk === '0') {
            return []; // 无主键值（新增页/非法 id）→ 无行可回填
        }
        if (!class_exists($modelClass)) {
            // 同 reconcile：模型缺失是配置/生成缺口，静默返回空数组会让"编辑页看不到子表行"
            // 变成难查的哑故障，显式抛错暴露
            throw new \RuntimeException(
                "子表数据模型不存在：{$modelClass}（请先执行 `php gtsys gen data <从表 table_id>` 生成数据层）"
            );
        }
        // 排序列白名单：仅接受标识符（拼进 order 前闸门，防拼接注入）
        $orderCol = preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $order) ? $order : '';
        if ($orderCol === '') {
            // 未指定顺序 → 默认按「从表模型主键」升序（2026-10-27 修）
            // 旧实现硬编码 'id asc'：从表主键不叫 id 时（如 cd_tenant_member.member_id）
            // MySQL 直接报 Unknown column 'id' in 'order clause'，详情/编辑页整页 500。
            $orderCol = (string) (new $modelClass())->getPk();
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $orderCol) !== 1) {
                $orderCol = 'id'; // 极端兜底：模型未声明主键时保持历史行为
            }
        }
        return $modelClass::where($fk, $masterPk)
            ->order($orderCol . ' asc')
            ->select()
            ->toArray();
    }
}