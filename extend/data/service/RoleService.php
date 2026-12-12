<?php
namespace data\service;
//@gen:block useblock
use data\model\Role;
use base\CommonService;
use think\Collection;
use think\db\Raw;
//@gen:end useblock

class RoleService extends CommonService
{
    //@gen:block indexList
    /**
     * 分页列表（仅查未删除记录）
     * @param array $params 查询参数：where 条件 / field 字段 / order 排序 / limit 每页数 / page 页码
     * @return array ['rows' => 数据列表, 'total' => 记录总数]
     */
    public static function indexList(array $params): array
    {
        $where = $params['where'] ?? [];
        $where[] = ['delete_time', 'exp', Raw('is null')];
        $field = $params['field'] ?? '*';
        $order = $params['order'] ?? 'sortid asc';
        $limit = $params['limit'] ?? 20;
        $page  = $params['page'] ?? 1;

        $list = Role::where($where)->field($field)->order($order)
            ->paginate(['page' => $page, 'list_rows' => $limit]);

        return ['rows' => $list->items(), 'total' => $list->total()];
    }
    //@gen:end indexList

    //@gen:block recycleList
    /**
     * 回收站分页列表（仅查已软删除记录）
     * @param array $params 查询参数：同 indexList
     * @return array ['rows' => 数据列表, 'total' => 记录总数]
     */
    public static function recycleList(array $params): array
    {
        $where = $params['where'] ?? [];
        $where[] = ['delete_time', 'exp', Raw('is not null')];
        $field = $params['field'] ?? '*';
        $order = $params['order'] ?? 'sortid asc';
        $limit = $params['limit'] ?? 20;
        $page  = $params['page'] ?? 1;

        $list = (new Role)->onlyTrashed()->where($where)->field($field)->order($order)
            ->paginate(['page' => $page, 'list_rows' => $limit]);

        return ['rows' => $list->items(), 'total' => $list->total()];
    }
    //@gen:end recycleList

    //@gen:block add
    /**
     * 新增记录
     * @param array $data 记录数据（存在子表关联时，可携带子表数组字段触发级联新增）
     * @param bool $cascade 是否级联操作子表，默认 true；传 false 仅操作主表
     * @return int|string 新增记录主键
     */
    public static function add(array $data, bool $cascade = true): int|string
    { 
        // 唯一索引校验：任一非空唯一字段已存在则拒绝新增
        //
        // 2026-10-05：**必须带 `withTrashed()`** —— 物理唯一索引（`uq_*`）**不含 `delete_time`**，
        // 软删行仍占着唯一槽位。只查活动行会放行，随后撞物理索引抛 PDOException →
        // 用户拿到 500 而不是"code 已存在"的友好回执（"删除→回收站→用同名新建"这条常规操作必踩）。
        // 同类"软删占位"口径可参照对接中心的凭据/接口 code（`cd_interop_*`，唯一索引含软删行）。
        $uniqueFields = ['app_id', 'name', 'delete_time'];
        $map = [];

        $map[] = ['app_id', '=', $data['app_id'] ?? null];
        $map[] = ['name', '=', $data['name'] ?? null];
        $map[] = ['delete_time', '=', $data['delete_time'] ?? null];
        // ⚠ `$map` 可能为空：唯一字段都是“可空/有默认值”时 $cond 不会追加条件，
        //   空 map 的 where([]) 会命中任意一行 → 误报“已存在”。必须显式判空。
        if ($map) {
            $exists = (new Role)->withTrashed()->where($map)->find();
            if ($exists) {
                $hint = $exists->getData('delete_time') ? '（该值在回收站里占着唯一槽，可先还原或改用其它值）' : '';
                throw new \RuntimeException(implode(', ', $uniqueFields) . ' 已存在' . $hint);
            }
        }

        if (empty($data['create_time'])) {
            $data['create_time'] = time();
        }
        if (!isset($data['sortid'])) {
            $data['sortid'] = (Role::max('sortid') ?? 0) + 1;
        }
        $model = Role::create($data); 
        // 级联新增子表 access 
        if ($cascade && !empty($data['access'])) {
            foreach ($data['access'] as $subRow) {
                $subRow['role_id'] = $model->role_id;
                \data\service\AccessService::add($subRow);
            }
        }
 
        // 级联新增子表 user 绑定（中间表 user_role：只建绑定，绝不创建子表记录）
        if ($cascade && !empty($data['user'])) {
            foreach ($data['user'] as $subRow) {
                if (empty($subRow['user_id'])) {
                    continue;
                }
                // 已绑定过（含软删残留）直接跳过：唯一索引不认软删，重复 create 会撞唯一键
                $exists = (new \data\model\UserRole)->withTrashed()
                    ->where('role_id', $model->role_id)
                    ->where('user_id', $subRow['user_id'])
                    ->find();
                if ($exists) {
                    continue;
                }
                \data\model\UserRole::create([
                    'role_id' => $model->role_id,
                    'user_id'  => $subRow['user_id'],
                    'create_time'          => time(),
                ]);
            }
        }

        return $model->role_id;
    }
    //@gen:end add

    //@gen:block update
    /**
     * 修改记录
     * @param array $data 记录数据（含子表数组字段时增量同步：已有 id 更新、缺 id 新增、
     *                    显式声明范围才删除——`<子表>_sync` 全量同步或行级 `_deleted` 标记）
     * @param bool $cascade 是否级联操作子表，默认 true；传 false 仅操作主表
     * @return int|string 主键
     */
    // ⚠️ 末行的 `."\n"` 不可省：PHP 的**结束标记**会吞掉紧随其后的一个换行，
    //    只写裸结束标记形态会让下一行的 `{` 并到签名行（存量产物已被并过一次）。
    //    注意：模板里任何注释都**不得**出现结束标记字面量——注释会被原样写进产物，
    //    而产物里的结束标记会提前终止 PHP 模式 → 语法错误（2026-09-24 实测踩过）。
    public static function update(array $data, bool $cascade = true): int|string
    {
        self::assertSysLockFields(Role::class, $data['role_id'], $data, '修改'); 
        // 唯一索引校验：排除当前记录自身后，任一非空唯一字段已存在则拒绝修改
        //
        // 2026-10-05：与新增同口径带 `withTrashed()` —— 物理唯一索引不含 `delete_time`，
        // 软删行仍占唯一槽位，只查活动行会放行后撞索引 500（详见 unique_check.php 的说明）。
        $uniqueFields = ['app_id', 'name', 'delete_time'];
        $map = [];

        $map[] = ['app_id', '=', $data['app_id'] ?? null];
        $map[] = ['name', '=', $data['name'] ?? null];
        $map[] = ['delete_time', '=', $data['delete_time'] ?? null];
        // ⚠ 同 unique_check.php：空 map 不能查询（会命中任意行）。
        if ($map) {
            $exists = (new Role)->withTrashed()->where($map)->where('role_id', '<>', $data['role_id'])->find();
            if ($exists) {
                $hint = $exists->getData('delete_time') ? '（该值在回收站里占着唯一槽，可先还原或改用其它值）' : '';
                throw new \RuntimeException(implode(', ', $uniqueFields) . ' 已存在' . $hint);
            }
        }

        $data['update_time'] = time(); 
        // 级联更新子表 access：已有 id 更新 / 缺 id 新增 / 显式声明的删除
        if ($cascade && isset($data['access'])) {
            $keepIds = [];   // 本次提交保留的行（更新 + 新增落库后）
            $delIds  = [];   // 本次提交显式标记删除的行
            foreach ($data['access'] as $subRow) {
                $subRow['role_id'] = $data['role_id'];
                // 行级删除标记：只收主键（其余字段无意义）
                if (!empty($subRow['_deleted'])) {
                    if (!empty($subRow['id'])) {
                        $delIds[] = $subRow['id'];
                    }
                    continue;
                }
                if (!empty($subRow['id'])) {
                    \data\service\AccessService::update($subRow);
                    $keepIds[] = $subRow['id'];
                } else {
                    \data\service\AccessService::add($subRow);
                }
            }
            $syncAll = !empty($data['access_sync']);
            if ($syncAll || $delIds) {
                $query = \data\model\Access::where('role_id', $data['role_id']);
                $query->whereNull('delete_time');
                if ($syncAll) {
                    // 全量同步：未提交的行视为已移除（原终态语义，需提交方显式声明）
                    if ($keepIds) {
                        $query->whereNotIn('id', $keepIds);
                    }
                } else {
                    // 仅行级删除标记：删除清单 = 本次标记的行
                    $query->whereIn('id', $delIds);
                }
                $rowIds = $query->column('id');
                if ($rowIds) {
                    \data\service\AccessService::delete(implode(',', $rowIds));
                }
            }
        }
 
        // 级联更新子表 user 绑定（中间表 user_role）：显式声明范围时才解绑
        if ($cascade && isset($data['user'])) {
            $keepSubIds = [];   // 本次提交保留的绑定
            $dropSubIds = [];   // 本次提交显式标记解绑的行
            foreach ($data['user'] as $subRow) {
                if (empty($subRow['user_id'])) {
                    continue;
                }
                if (!empty($subRow['_deleted'])) {
                    $dropSubIds[] = $subRow['user_id'];
                    continue;
                }
                $keepSubIds[] = $subRow['user_id'];
                $exists = (new \data\model\UserRole)->withTrashed()
                    ->where('role_id', $data['role_id'])
                    ->where('user_id', $subRow['user_id'])
                    ->find();
                if ($exists) {
                    // 软删残留还原：否则唯一索引挡住新绑定，会出现"取消后又加不回来"
                    if ($exists->delete_time) {
                        $exists->restore();
                    }
                    continue;
                }
                \data\model\UserRole::create([
                    'role_id' => $data['role_id'],
                    'user_id'  => $subRow['user_id'],
                    'create_time'          => time(),
                ]);
            }
            // 解绑：全量同步（user_sync）或行级 _deleted 标记；两者皆无则不动绑定
            $syncAll = !empty($data['user_sync']);
            if ($syncAll || $dropSubIds) {
                $query = \data\model\UserRole::where('role_id', $data['role_id']);
                $query->whereNull('delete_time');
                if ($syncAll) {
                    if ($keepSubIds) {
                        $query->whereNotIn('user_id', $keepSubIds);
                    }
                } else {
                    $query->whereIn('user_id', $dropSubIds);
                }
                $query->select()->each(function ($r) {
                    $r->delete();
                });
            }
        }

        Role::update($data);
        return $data['role_id'];
    }
    //@gen:end update

    //@gen:block batchUpdate
    /**
     * 批量修改（is_sys 系统记录受保护）
     * @param string $ids 主键（逗号分隔）
     * @param array $data 统一更新的字段数据
     * @return bool 是否匹配到可修改的记录（无匹配返回 false，供控制器回执 01）
     */
    public static function batchUpdate(string $ids, array $data): bool
    {
        // 空值防护：去除 ID 间空白与空串片段，防止 whereIn 查询异常
        $idArr = preg_split('/\s*,\s*/', $ids, -1, PREG_SPLIT_NO_EMPTY);
        if (!$idArr) return false;
        // 批量修改前校验系统记录（is_sys=1 禁止批量修改）
        self::checkBatchSysLock(Role::class, $idArr, '批量修改');
        $data['update_time'] = time();
        // 存在性前置校验（2026-09-11）：whereIn 命中 0 行时 update() 只是"影响 0 行"，
        // 此前无条件 return true，导致「传不存在的 id（或已软删）也提示批量修改成功」。
        // 改为先确认主键存在（模型自带软删过滤）：无匹配直接 false；有匹配则执行更新并返回 true
        // ——注意更新值与原值相同时 MySQL affected rows 也是 0，属正常，不作失败处理。
        if (!Role::whereIn('role_id', $idArr)->count()) {
            return false;
        }

        Role::whereIn('role_id', $idArr)->update($data);
        return true;
    }
    //@gen:end batchUpdate

    //@gen:block moveSort
    /**
     * 上移/下移排序（is_sys 系统记录不可移动）
     * @param int|string $id 记录主键
     * @param string $type up=上移 / down=下移
     * @param mixed $pid 父节点主键（树形列表前端上传：null 表示请求未传父节点按全表相邻；根级行上传 null/''/0 亦参与同父分组。**不得限定 int** —— 2026-09-24 起主键可为 ULID）
     * @return bool 是否交换成功
     */
    public static function moveSort(int|string $id, string $type, $pid = null): bool
    {
        $current = Role::find($id);
        if (!$current) return false;
        // 系统记录禁止移动排序
        if (isset($current->is_sys) && $current->is_sys == 1) {
            throw new \Exception('系统记录不可修改');
        }
        $sortid = $current->sortid;
        // 树形列表按同父分组找相邻行（父节点 pid 是否入参由请求决定）；
        // 未传 pid（普通非树形列表）回退按全表相邻，与旧行为一致
        $neighbor = ($type === 'up')
            ? Role::when($pid !== null, fn($q) => $q->where('pid', $pid))
                ->where('sortid', '<', $sortid)->order('sortid desc')->find()
            : Role::when($pid !== null, fn($q) => $q->where('pid', $pid))
                ->where('sortid', '>', $sortid)->order('sortid asc')->find();

        if (!$neighbor) return false;

        $current->sortid = $neighbor->sortid;
        $neighbor->sortid = $sortid;
        $current->save();
        $neighbor->save();
        return true;
    }
    //@gen:end moveSort

    //@gen:block updateInc
    /**
     * 数值字段相对增减（原子自增；is_sys 系统记录受保护）
     * 供动作类型 21（inc_dec 数值增减）的控制器方法调用，见 action-system-design.md §8 type21
     * @param int|string $id 记录主键
     * @param string $field 数值字段名（须为本表真实字段，模板调用方由动作 config.field 生成期落码）
     * @param int $step 增减量（正=加、负=减）
     * @return bool 是否调整成功
     * @throws \InvalidArgumentException 数值字段不存在
     */
    public static function updateInc(int|string $id, string $field, int $step): bool
    {
        $current = Role::find($id);
        if (!$current) return false;
        // 系统记录禁止数值调整
        if (isset($current->is_sys) && $current->is_sys == 1) {
            throw new \Exception('系统记录不可修改');
        }
        // 数值字段存在性校验：取当前记录已加载数据列比对（不额外查 schema），防误配字段静默失败
        if (!array_key_exists($field, $current->getData())) {
            throw new \InvalidArgumentException("数值字段不存在: {$field}");
        }
        // 列名标识符白名单：$field 进入 Raw 表达式前二次收口（生成期已由动作 config.field 校验过）
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $field)) {
            throw new \InvalidArgumentException("数值字段名非法: {$field}");
        }
        // 原子自增：SQL 层 field = IFNULL(field, 0) + step，避免读-改-写并发覆盖。
        // 必须 IFNULL 兜底：MySQL 中 NULL + n = NULL，未赋值（新建列）的记录用 inc() 会
        // "返回成功但数值不变"（2026-09-11 由 menu93 数值增减动作实测发现）
        Role::where('role_id', $id)->update([
            $field => new Raw('IFNULL(`' . $field . '`, 0) + ' . $step),
        ]);
        return true;
    }
    //@gen:end updateInc

    //@gen:block delete
    /**
     * 软删除（is_sys 系统记录受保护；存在子表关联时级联软删子表）
     * @param string $ids 主键（逗号分隔）
     * @param bool $cascade 是否级联操作子表，默认 true
     * @return bool
     */
    public static function delete(string $ids, bool $cascade = true): bool
    {
        // 空值防护：去除 ID 间空白与空串片段，防止 whereIn 查询异常
        $idArr = preg_split('/\s*,\s*/', $ids, -1, PREG_SPLIT_NO_EMPTY);
        if (!$idArr) return false;
        // 删除前校验系统记录（is_sys=1 禁止删除）
        self::checkBatchSysLock(Role::class, $idArr, '删除');        // 级联软删子表 access  
        if ($cascade) {
            $list = Role::whereIn('role_id', $idArr)->select();
            foreach ($list as $item) {
                $subIds = \data\model\Access::where('role_id', $item->role_id)
                    ->whereNull('delete_time')
                    ->column('id');
                if ($subIds) {
                    \data\service\AccessService::delete(implode(',', $subIds));
                }
            }
        }
 
        // 级联软删子表 user 绑定（中间表 user_role）：只软删绑定行，子表数据保留
        if ($cascade) {
            $list = Role::whereIn('role_id', $idArr)->select();
            foreach ($list as $item) {
                \data\model\UserRole::where('role_id', $item->role_id)
                    ->whereNull('delete_time')
                    ->select()->each(function ($r) {
                        $r->delete();
                    });
            }
        }

        // 返回值语义（2026-10-05）：**不能信 `destroy()` 的返回值** —— 它返回 `bool` 而不是影响行数
        // （实测：对不存在的 id 也返回 `true`），所以"到底有没有删到"必须先自己数一次。
        // 旧写法无条件 `return true`，控制器据此回"删除成功"，用户以为删掉了其实一行没动（假成功回执）。
        if (Role::whereIn('role_id', $idArr)->count() === 0) {
            return false;
        }
        Role::destroy($idArr);
        return true;
    }
    //@gen:end delete

    //@gen:block forceDelete
    /**
     * 物理删除（is_sys 系统记录受保护；存在子表关联时级联物理删子表）
     * @param string $ids 主键（逗号分隔）
     * @param bool $cascade 是否级联操作子表，默认 true
     * @return bool
     */
    public static function forceDelete(string $ids, bool $cascade = true): bool
    {
        // 空值防护：去除 ID 间空白与空串片段，防止 whereIn 查询异常
        $idArr = preg_split('/\s*,\s*/', $ids, -1, PREG_SPLIT_NO_EMPTY);
        if (!$idArr) return false;
        // **先取列表、再删主表**（2026-09-18 修正，两级顺序都关键）：
        //   ① 列表必须在删除**之前**取：删除后 `withTrashed()->whereIn(pk, $idArr)` 返回空集合，
        //      级联段拿到的 `$list` 为空 → 整段空转（字段集/关联/菜单一个都删不掉，静默留孤儿）。
        //      实测取证：数据层产物用"删后再查"的写法，forceDelete 后菜单/字段集全部残留。
        //   ② 主表要先于子表删：由其模型事件把物理表安全改名（dropTableSafe），之后删子表行时，
        //      子表事件（如 Fieldset 的 onBeforeDelete 会 ALTER TABLE DROP COLUMN）因查不到物理表
        //      而自动跳过；旧顺序会让字段集被逐个 DROP COLUMN，删到最后一列触发 MySQL 1090
        //      （You can't delete all columns with ALTER TABLE），物理表反而残留。
        // 物理删除前校验系统记录（is_sys=1 禁止删除）
        self::checkBatchSysLock(Role::class, $idArr, '删除');
        $list = (new Role)->withTrashed()->whereIn('role_id', $idArr)->select();
        // 主键列表必须在删除**之前**预取：`force()->delete()` 之后模型实例的数据会被清空/重置，
        // `$item->role_id` 读出来是空值 → 级联段拿空外键去查子表必然查不到（静默留孤儿）。
        // 实测取证：级联段直接用 `$item->id` 时打印为 `table=`（空），三级级联全部空转。
        $pkValues = [];
        /** @var \think\Model $item 静态分析：select() 的元素运行期是模型，stub 推断为 Query */
        foreach ($list as $item) {
            $pkValues[] = $item->role_id;
            $item->force()->delete();
        }
        // 级联失败隔离（2026-11-01）：走到这里**主表行已经删掉了**，级联再抛异常只会让控制器回
        // "操作失败"——用户以为没删、反复点（实测 tou 品牌/产品：数据没了，回执是失败）。
        // 故把级联异常降级为运行日志，回执如实反映"主表已删"。
        // 为什么不改成包事务：元数据表的 forceDelete 会触发模型事件里的 DDL（dropTableSafe 改表名），
        // MySQL 遇 DDL 隐式提交，事务只会给出假的全有或全无，反而更危险。
        try {
 
        // 级联物理删子表 access  
        // 注意两点（2026-09-18 修正）：
        //   ① **不限软删状态** —— forceDelete 可从任意状态调用（UI 虽从回收站进入，
        //      但服务层是公开 API）；主表未软删时子表行同样必须清干净，否则成为孤儿。
        //      2026-09-11 实测：角色未软删时彻底删除，其 cd_access 授权行残留（旧实现限 whereNotNull(delete_time)）。
        //   ② **只用 `$pkValues`（删除前预取的主键数组），禁止读 `$item->role_id` 或重查主表** ——
        //      本段位于主表 `force()->delete()` **之后**：模型实例数据已被清空（读主键得空值），
        //      且 `withTrashed()->whereIn(pk, $idArr)` 也返回空集合。两种写法都会让本段 foreach 空转，
        //      子表（字段集/关联/菜单）一个都删不掉、静默留孤儿。
        if ($cascade) {
            foreach ($pkValues as $mainPk) {
                $subIds = (new \data\model\Access)->withTrashed()->where('role_id', $mainPk)
                    ->column('id');
                if ($subIds) {
                    \data\service\AccessService::forceDelete(implode(',', $subIds));
                }
            }
        }
 
        // 级联物理删子表 user 绑定（中间表 user_role）：物理删绑定行，子表数据保留
        if ($cascade) {
            // ⚠ 必须用主体**预取的 `$pkValues`**，不得重查主表（2026-10-02 修正）：
            //    本段位于 `$item->force()->delete()` **之后**，此刻 `withTrashed()->whereIn(pk, $idArr)`
            //    返回**空集合** ⇒ 整段空转、中间表绑定永远清不掉。
            //    实测：M2M 删 role 后 `user_role` 绑定残留（既没物理删也没软删，成为孤儿）。
            //    hasMany 段早已改用 `$pkValues`（见 service.single.php 的"先取列表再删主表"注释），
            //    M2M 段当时漏跟 —— 现与 hasMany 对齐同口径。
            foreach ($pkValues as $pkValue) {
                (new \data\model\UserRole)->withTrashed()
                    ->where('role_id', $pkValue)
                    ->select()->each(function ($r) {
                        $r->force()->delete();
                    });
            }
        }
        } catch (\Throwable $e) {
            \think\facade\Log::error('[forceDelete 级联失败] ' . static::class . ' ids=' . $ids . '：' . $e->getMessage());
        }

        // 返回值语义（2026-10-05）：`$pkValues` 为空即"一行都没删到"（传了不存在的 id），
        // 旧写法恒 `return true` 会让控制器回"已彻底删除" —— 对**不可逆**操作尤其危险。
        return $pkValues !== [];
    }
    //@gen:end forceDelete

    //@gen:block restore
    /**
     * 还原软删除记录（存在子表关联时级联还原子表）
     * @param string $ids 主键（逗号分隔）
     * @param bool $cascade 是否级联操作子表，默认 true
     * @return bool 是否存在待还原记录
     */
    public static function restore(string $ids, bool $cascade = true): bool
    {
        // 空值防护：去除 ID 间空白与空串片段，防止 whereIn 查询异常
        $idArr = preg_split('/\s*,\s*/', $ids, -1, PREG_SPLIT_NO_EMPTY);
        $list = (new Role)->onlyTrashed()->whereIn('role_id', $idArr)->select();
        if ($list->isEmpty()) {
            return false;
        }
        foreach ($list as $item) {
            $item->restore();            // 级联还原子表 access  
            if ($cascade) {
                $subIds = (new \data\model\Access)->onlyTrashed()->where('role_id', $item->role_id)
                    ->whereNotNull('delete_time')
                    ->column('id');
                if ($subIds) {
                    \data\service\AccessService::restore(implode(',', $subIds));
                }
            }
            // 级联还原子表 user 绑定（中间表 user_role）：还原绑定行，子表数据不受影响
            if ($cascade) {
                (new \data\model\UserRole)->onlyTrashed()
                    ->where('role_id', $item->role_id)
                    ->select()->each(function ($r) {
                        $r->restore();
                    });
            }

        }
        return true;
    }
    //@gen:end restore

    //@gen:block info
    /**
     * 单条记录详情（排除已删除）
     * @param int|string $id 记录主键
     * @return Role|null Model 实例或 null
     */
    public static function info(int|string $id): ?Role    {
        return Role::find($id);
    }
    //@gen:end info

    //@gen:block trashInfo
    /**
     * 回收站单条记录详情
     * @param int|string $id 记录主键
     * @return Role|null Model 实例或 null
     */
    public static function trashInfo(int|string $id): ?Role    {
        return (new Role)->onlyTrashed()->find($id);
    }
    //@gen:end trashInfo

    //@gen:block allList
    /**
     * 全量列表（无分页，仅未删除）
     * @param array $params 查询参数：where 条件 / field 字段 / order 排序
     * @return Collection 模型数据集
     */
    public static function allList(array $params): Collection
    {
        $where = $params['where'] ?? [];
        $where[] = ['delete_time', 'exp', Raw('is null')];
        $field = $params['field'] ?? '*';
        $order = $params['order'] ?? 'sortid asc';

        return Role::where($where)->field($field)->order($order)->select();
    }
    //@gen:end allList

 
    //@gen:block getTree
    /**
     * 获取树形铺平列表（递归遍历子节点，标注 level 层级深度）
     *
     * ⚠️ 根节点判定必须**同时兼容两种主键时代**（2026-09-24）：
     *   int 自增主键 → 根节点 `pid = 0`；
     *   CHAR(26) ULID → 根节点 `pid IS NULL`（ULID 没有 `0` 这个哨兵值）。
     * 原实现写死 `int $pid = 0` + `where('pid', 0)`，
     * 在 ULID 表上**永远查不到根节点 → 整棵树返回空**。
     *
     * @param mixed $pid 父级 pid；缺省 / null / '' / 0 均表示"根节点"
     * @param int $level 起始层级深度，默认 0
     * @return array 带 level 字段的铺平列表
     */
    public static function getTree($pid = null, int $level = 0): array
    {
        $list = Role::where(function ($q) use ($pid) {
            $field = 'pid';
            if ($pid === null || $pid === '' || $pid === 0 || $pid === '0') {
                // 根：NULL(ULID) 或 0(int)
                $q->whereNull($field)->whereOr($field, 0);
            } else {
                $q->where($field, $pid);
            }
        })
            ->whereNull('delete_time')
            ->order('sortid asc')
            ->select();
        $result = [];
        foreach ($list as $item) {
            $item['level'] = $level;
            $result[] = $item;
            $children = self::getTree($item['role_id'], $level + 1);
            $result = array_merge($result, $children);
        }
        return $result;
    }
    //@gen:end getTree

    //@gen:block getChildren
    /**
     * 递归获取所有子节点的主键 ID 列表
     * @param mixed $id 父级主键（int 或 ULID 字符串，2026-09-24 起不再限定 int）
     * @return array 子节点主键 ID 数组
     */
    public static function getChildren($id): array
    {
        $ids = [];
        $children = Role::where('pid', $id)
            ->whereNull('delete_time')
            ->column('role_id');
        foreach ($children as $childId) {
            $ids[] = $childId;
            $subIds = self::getChildren($childId);
            $ids = array_merge($ids, $subIds);
        }
        return $ids;
    }
    //@gen:end getChildren
    //@gen:block approval_methods
    /**
     * 行内「提交审批」：把本表单据推送到外部 OA（钉钉）的审批流
     *
     * 真实实现在 `base\CommonService::submitApproval()`（所有数据层服务都继承它），此处**必须保留显式声明**：
     * 生成期的「服务方法链对账」（`ServiceCallLinkCheck`）**不解析继承链**，只认本服务文件与
     * 本模板固有的方法名；若这里不写，配了 `service_method=submitApproval` 的 type16 动作
     * 会被判成死链并**拒发本次生成**（宁可不判也不误报是它的既定口径）。
     *
     * 接法（纯元数据，业务表零二开）：
     *   `php gtsys action add --type=16 --action_name=submitApproval --row_button=1`
     *   `--config={"service_method":"submitApproval","approval_flow_code":"<流程编码>"}`
     *   `--input_schema={"params":[{"field":"id","required":1}]}` → `gen view <menu_id> --force`
     *
     * ⚠ **参数顺序是契约**：type16 生成产物按 `input_schema.params` 声明顺序**位置传参**，
     * 行内按钮只会传一个"本行 id"，故**第一位必须是 $bizId**（流程编码来自动作 config）。
     *
     * @param string $bizId    业务记录主键值（行内按钮的既有传参契约，恒在第一位）
     * @param string $flowCode 审批流程编码；空则取动作 config 的 approval_flow_code
     */
    public static function submitApproval(string $bizId = '', string $flowCode = ''): array
    {
        return parent::submitApproval($bizId, $flowCode);
    }

    /**
     * 行内「查看审批进度」：按本表单据取审批实例状态与免登录快照链接
     *
     * 同 `submitApproval`：实现在 `base\CommonService`，此处显式声明是为了过生成期对账。
     * 参数顺序同样以 $bizId 打头。
     *
     * @param string $bizId    业务记录主键值；空则取 POST 的 id / ids
     * @param string $flowCode 审批流程编码；空则按本表自动匹配流程定义
     */
    public static function approvalProgress(string $bizId = '', string $flowCode = ''): array
    {
        return parent::approvalProgress($bizId, $flowCode);
    }
    //@gen:end approval_methods

    //@gen:keep customercodehere
    //二开保留区（keep）：重新生成不覆盖本块内容
    //@gen:end customercodehere
}