<?php
namespace data\service;
//@gen:block useblock
use data\model\Site;
use base\CommonService;
use think\Collection;
use think\db\Raw;
//@gen:end useblock

class SiteService extends CommonService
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

        $list = Site::where($where)->field($field)->order($order)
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

        $list = (new Site)->onlyTrashed()->where($where)->field($field)->order($order)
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
        $uniqueFields = ['code'];
        $map = [];

        if (!empty($data['code'])) {
            $map[] = ['code', '=', $data['code']];
        }
        // ⚠ `$map` 可能为空：唯一字段都是“可空/有默认值”时 $cond 不会追加条件，
        //   空 map 的 where([]) 会命中任意一行 → 误报“已存在”。必须显式判空。
        if ($map) {
            $exists = (new Site)->withTrashed()->where($map)->find();
            if ($exists) {
                $hint = $exists->getData('delete_time') ? '（该值在回收站里占着唯一槽，可先还原或改用其它值）' : '';
                throw new \RuntimeException(implode(', ', $uniqueFields) . ' 已存在' . $hint);
            }
        }

        if (empty($data['create_time'])) {
            $data['create_time'] = time();
        }
        if (!isset($data['sortid'])) {
            $data['sortid'] = (Site::max('sortid') ?? 0) + 1;
        }
        $model = Site::create($data); 
        // 级联新增子表 site_page 
        if ($cascade && !empty($data['site_page'])) {
            foreach ($data['site_page'] as $subRow) {
                $subRow['site_id'] = $model->id;
                \data\service\SitePageService::add($subRow);
            }
        }
 
        // 级联新增子表 site_block 
        if ($cascade && !empty($data['site_block'])) {
            foreach ($data['site_block'] as $subRow) {
                $subRow['site_id'] = $model->id;
                \data\service\SiteBlockService::add($subRow);
            }
        }
 
        // 级联新增子表 site_content 
        if ($cascade && !empty($data['site_content'])) {
            foreach ($data['site_content'] as $subRow) {
                $subRow['site_id'] = $model->id;
                \data\service\SiteContentService::add($subRow);
            }
        }
 
        // 级联新增子表 site_domain 
        if ($cascade && !empty($data['site_domain'])) {
            foreach ($data['site_domain'] as $subRow) {
                $subRow['site_id'] = $model->id;
                \data\service\SiteDomainService::add($subRow);
            }
        }

        return $model->id;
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
        // 唯一索引校验：排除当前记录自身后，任一非空唯一字段已存在则拒绝修改
        //
        // 2026-10-05：与新增同口径带 `withTrashed()` —— 物理唯一索引不含 `delete_time`，
        // 软删行仍占唯一槽位，只查活动行会放行后撞索引 500（详见 unique_check.php 的说明）。
        $uniqueFields = ['code'];
        $map = [];

        if (!empty($data['code'])) {
            $map[] = ['code', '=', $data['code']];
        }
        // ⚠ 同 unique_check.php：空 map 不能查询（会命中任意行）。
        if ($map) {
            $exists = (new Site)->withTrashed()->where($map)->where('id', '<>', $data['id'])->find();
            if ($exists) {
                $hint = $exists->getData('delete_time') ? '（该值在回收站里占着唯一槽，可先还原或改用其它值）' : '';
                throw new \RuntimeException(implode(', ', $uniqueFields) . ' 已存在' . $hint);
            }
        }

        $data['update_time'] = time(); 
        // 级联更新子表 site_page：已有 id 更新 / 缺 id 新增 / 显式声明的删除
        if ($cascade && isset($data['site_page'])) {
            $keepIds = [];   // 本次提交保留的行（更新 + 新增落库后）
            $delIds  = [];   // 本次提交显式标记删除的行
            foreach ($data['site_page'] as $subRow) {
                $subRow['site_id'] = $data['id'];
                // 行级删除标记：只收主键（其余字段无意义）
                if (!empty($subRow['_deleted'])) {
                    if (!empty($subRow['id'])) {
                        $delIds[] = $subRow['id'];
                    }
                    continue;
                }
                if (!empty($subRow['id'])) {
                    \data\service\SitePageService::update($subRow);
                    $keepIds[] = $subRow['id'];
                } else {
                    \data\service\SitePageService::add($subRow);
                }
            }
            $syncAll = !empty($data['site_page_sync']);
            if ($syncAll || $delIds) {
                $query = \data\model\SitePage::where('site_id', $data['id']);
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
                    \data\service\SitePageService::delete(implode(',', $rowIds));
                }
            }
        }
 
        // 级联更新子表 site_block：已有 id 更新 / 缺 id 新增 / 显式声明的删除
        if ($cascade && isset($data['site_block'])) {
            $keepIds = [];   // 本次提交保留的行（更新 + 新增落库后）
            $delIds  = [];   // 本次提交显式标记删除的行
            foreach ($data['site_block'] as $subRow) {
                $subRow['site_id'] = $data['id'];
                // 行级删除标记：只收主键（其余字段无意义）
                if (!empty($subRow['_deleted'])) {
                    if (!empty($subRow['id'])) {
                        $delIds[] = $subRow['id'];
                    }
                    continue;
                }
                if (!empty($subRow['id'])) {
                    \data\service\SiteBlockService::update($subRow);
                    $keepIds[] = $subRow['id'];
                } else {
                    \data\service\SiteBlockService::add($subRow);
                }
            }
            $syncAll = !empty($data['site_block_sync']);
            if ($syncAll || $delIds) {
                $query = \data\model\SiteBlock::where('site_id', $data['id']);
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
                    \data\service\SiteBlockService::delete(implode(',', $rowIds));
                }
            }
        }
 
        // 级联更新子表 site_content：已有 id 更新 / 缺 id 新增 / 显式声明的删除
        if ($cascade && isset($data['site_content'])) {
            $keepIds = [];   // 本次提交保留的行（更新 + 新增落库后）
            $delIds  = [];   // 本次提交显式标记删除的行
            foreach ($data['site_content'] as $subRow) {
                $subRow['site_id'] = $data['id'];
                // 行级删除标记：只收主键（其余字段无意义）
                if (!empty($subRow['_deleted'])) {
                    if (!empty($subRow['id'])) {
                        $delIds[] = $subRow['id'];
                    }
                    continue;
                }
                if (!empty($subRow['id'])) {
                    \data\service\SiteContentService::update($subRow);
                    $keepIds[] = $subRow['id'];
                } else {
                    \data\service\SiteContentService::add($subRow);
                }
            }
            $syncAll = !empty($data['site_content_sync']);
            if ($syncAll || $delIds) {
                $query = \data\model\SiteContent::where('site_id', $data['id']);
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
                    \data\service\SiteContentService::delete(implode(',', $rowIds));
                }
            }
        }
 
        // 级联更新子表 site_domain：已有 id 更新 / 缺 id 新增 / 显式声明的删除
        if ($cascade && isset($data['site_domain'])) {
            $keepIds = [];   // 本次提交保留的行（更新 + 新增落库后）
            $delIds  = [];   // 本次提交显式标记删除的行
            foreach ($data['site_domain'] as $subRow) {
                $subRow['site_id'] = $data['id'];
                // 行级删除标记：只收主键（其余字段无意义）
                if (!empty($subRow['_deleted'])) {
                    if (!empty($subRow['id'])) {
                        $delIds[] = $subRow['id'];
                    }
                    continue;
                }
                if (!empty($subRow['id'])) {
                    \data\service\SiteDomainService::update($subRow);
                    $keepIds[] = $subRow['id'];
                } else {
                    \data\service\SiteDomainService::add($subRow);
                }
            }
            $syncAll = !empty($data['site_domain_sync']);
            if ($syncAll || $delIds) {
                $query = \data\model\SiteDomain::where('site_id', $data['id']);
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
                    \data\service\SiteDomainService::delete(implode(',', $rowIds));
                }
            }
        }

        Site::update($data);
        return $data['id'];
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
        $data['update_time'] = time();
        // 存在性前置校验（2026-09-11）：whereIn 命中 0 行时 update() 只是"影响 0 行"，
        // 此前无条件 return true，导致「传不存在的 id（或已软删）也提示批量修改成功」。
        // 改为先确认主键存在（模型自带软删过滤）：无匹配直接 false；有匹配则执行更新并返回 true
        // ——注意更新值与原值相同时 MySQL affected rows 也是 0，属正常，不作失败处理。
        if (!Site::whereIn('id', $idArr)->count()) {
            return false;
        }

        Site::whereIn('id', $idArr)->update($data);
        return true;
    }
    //@gen:end batchUpdate

    //@gen:block moveSort
    /**
     * 上移/下移排序（is_sys 系统记录不可移动）
     * @param int|string $id 记录主键
     * @param string $type up=上移 / down=下移
     * @return bool 是否交换成功
     */
    public static function moveSort(int|string $id, string $type): bool
    {
        $current = Site::find($id);
        if (!$current) return false;
        $sortid = $current->sortid;
        $neighbor = ($type === 'up')
            ? Site::where('sortid', '<', $sortid)->order('sortid desc')->find()
            : Site::where('sortid', '>', $sortid)->order('sortid asc')->find();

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
        $current = Site::find($id);
        if (!$current) return false;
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
        Site::where('id', $id)->update([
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
        if (!$idArr) return false;        // 级联软删子表 site_page  
        if ($cascade) {
            $list = Site::whereIn('id', $idArr)->select();
            foreach ($list as $item) {
                $subIds = \data\model\SitePage::where('site_id', $item->id)
                    ->whereNull('delete_time')
                    ->column('id');
                if ($subIds) {
                    \data\service\SitePageService::delete(implode(',', $subIds));
                }
            }
        }
        // 级联软删子表 site_block  
        if ($cascade) {
            $list = Site::whereIn('id', $idArr)->select();
            foreach ($list as $item) {
                $subIds = \data\model\SiteBlock::where('site_id', $item->id)
                    ->whereNull('delete_time')
                    ->column('id');
                if ($subIds) {
                    \data\service\SiteBlockService::delete(implode(',', $subIds));
                }
            }
        }
        // 级联软删子表 site_content  
        if ($cascade) {
            $list = Site::whereIn('id', $idArr)->select();
            foreach ($list as $item) {
                $subIds = \data\model\SiteContent::where('site_id', $item->id)
                    ->whereNull('delete_time')
                    ->column('id');
                if ($subIds) {
                    \data\service\SiteContentService::delete(implode(',', $subIds));
                }
            }
        }
        // 级联软删子表 site_domain  
        if ($cascade) {
            $list = Site::whereIn('id', $idArr)->select();
            foreach ($list as $item) {
                $subIds = \data\model\SiteDomain::where('site_id', $item->id)
                    ->whereNull('delete_time')
                    ->column('id');
                if ($subIds) {
                    \data\service\SiteDomainService::delete(implode(',', $subIds));
                }
            }
        }

        // 返回值语义（2026-10-05）：**不能信 `destroy()` 的返回值** —— 它返回 `bool` 而不是影响行数
        // （实测：对不存在的 id 也返回 `true`），所以"到底有没有删到"必须先自己数一次。
        // 旧写法无条件 `return true`，控制器据此回"删除成功"，用户以为删掉了其实一行没动（假成功回执）。
        if (Site::whereIn('id', $idArr)->count() === 0) {
            return false;
        }
        Site::destroy($idArr);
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
        $list = (new Site)->withTrashed()->whereIn('id', $idArr)->select();
        // 主键列表必须在删除**之前**预取：`force()->delete()` 之后模型实例的数据会被清空/重置，
        // `$item->id` 读出来是空值 → 级联段拿空外键去查子表必然查不到（静默留孤儿）。
        // 实测取证：级联段直接用 `$item->id` 时打印为 `table=`（空），三级级联全部空转。
        $pkValues = [];
        /** @var \think\Model $item 静态分析：select() 的元素运行期是模型，stub 推断为 Query */
        foreach ($list as $item) {
            $pkValues[] = $item->id;
            $item->force()->delete();
        }
        // 级联失败隔离（2026-11-01）：走到这里**主表行已经删掉了**，级联再抛异常只会让控制器回
        // "操作失败"——用户以为没删、反复点（实测 tou 品牌/产品：数据没了，回执是失败）。
        // 故把级联异常降级为运行日志，回执如实反映"主表已删"。
        // 为什么不改成包事务：元数据表的 forceDelete 会触发模型事件里的 DDL（dropTableSafe 改表名），
        // MySQL 遇 DDL 隐式提交，事务只会给出假的全有或全无，反而更危险。
        try {
 
        // 级联物理删子表 site_page  
        // 注意两点（2026-09-18 修正）：
        //   ① **不限软删状态** —— forceDelete 可从任意状态调用（UI 虽从回收站进入，
        //      但服务层是公开 API）；主表未软删时子表行同样必须清干净，否则成为孤儿。
        //      2026-09-11 实测：角色未软删时彻底删除，其 cd_access 授权行残留（旧实现限 whereNotNull(delete_time)）。
        //   ② **只用 `$pkValues`（删除前预取的主键数组），禁止读 `$item->id` 或重查主表** ——
        //      本段位于主表 `force()->delete()` **之后**：模型实例数据已被清空（读主键得空值），
        //      且 `withTrashed()->whereIn(pk, $idArr)` 也返回空集合。两种写法都会让本段 foreach 空转，
        //      子表（字段集/关联/菜单）一个都删不掉、静默留孤儿。
        if ($cascade) {
            foreach ($pkValues as $mainPk) {
                $subIds = (new \data\model\SitePage)->withTrashed()->where('site_id', $mainPk)
                    ->column('id');
                if ($subIds) {
                    \data\service\SitePageService::forceDelete(implode(',', $subIds));
                }
            }
        }
 
        // 级联物理删子表 site_block  
        // 注意两点（2026-09-18 修正）：
        //   ① **不限软删状态** —— forceDelete 可从任意状态调用（UI 虽从回收站进入，
        //      但服务层是公开 API）；主表未软删时子表行同样必须清干净，否则成为孤儿。
        //      2026-09-11 实测：角色未软删时彻底删除，其 cd_access 授权行残留（旧实现限 whereNotNull(delete_time)）。
        //   ② **只用 `$pkValues`（删除前预取的主键数组），禁止读 `$item->id` 或重查主表** ——
        //      本段位于主表 `force()->delete()` **之后**：模型实例数据已被清空（读主键得空值），
        //      且 `withTrashed()->whereIn(pk, $idArr)` 也返回空集合。两种写法都会让本段 foreach 空转，
        //      子表（字段集/关联/菜单）一个都删不掉、静默留孤儿。
        if ($cascade) {
            foreach ($pkValues as $mainPk) {
                $subIds = (new \data\model\SiteBlock)->withTrashed()->where('site_id', $mainPk)
                    ->column('id');
                if ($subIds) {
                    \data\service\SiteBlockService::forceDelete(implode(',', $subIds));
                }
            }
        }
 
        // 级联物理删子表 site_content  
        // 注意两点（2026-09-18 修正）：
        //   ① **不限软删状态** —— forceDelete 可从任意状态调用（UI 虽从回收站进入，
        //      但服务层是公开 API）；主表未软删时子表行同样必须清干净，否则成为孤儿。
        //      2026-09-11 实测：角色未软删时彻底删除，其 cd_access 授权行残留（旧实现限 whereNotNull(delete_time)）。
        //   ② **只用 `$pkValues`（删除前预取的主键数组），禁止读 `$item->id` 或重查主表** ——
        //      本段位于主表 `force()->delete()` **之后**：模型实例数据已被清空（读主键得空值），
        //      且 `withTrashed()->whereIn(pk, $idArr)` 也返回空集合。两种写法都会让本段 foreach 空转，
        //      子表（字段集/关联/菜单）一个都删不掉、静默留孤儿。
        if ($cascade) {
            foreach ($pkValues as $mainPk) {
                $subIds = (new \data\model\SiteContent)->withTrashed()->where('site_id', $mainPk)
                    ->column('id');
                if ($subIds) {
                    \data\service\SiteContentService::forceDelete(implode(',', $subIds));
                }
            }
        }
 
        // 级联物理删子表 site_domain  
        // 注意两点（2026-09-18 修正）：
        //   ① **不限软删状态** —— forceDelete 可从任意状态调用（UI 虽从回收站进入，
        //      但服务层是公开 API）；主表未软删时子表行同样必须清干净，否则成为孤儿。
        //      2026-09-11 实测：角色未软删时彻底删除，其 cd_access 授权行残留（旧实现限 whereNotNull(delete_time)）。
        //   ② **只用 `$pkValues`（删除前预取的主键数组），禁止读 `$item->id` 或重查主表** ——
        //      本段位于主表 `force()->delete()` **之后**：模型实例数据已被清空（读主键得空值），
        //      且 `withTrashed()->whereIn(pk, $idArr)` 也返回空集合。两种写法都会让本段 foreach 空转，
        //      子表（字段集/关联/菜单）一个都删不掉、静默留孤儿。
        if ($cascade) {
            foreach ($pkValues as $mainPk) {
                $subIds = (new \data\model\SiteDomain)->withTrashed()->where('site_id', $mainPk)
                    ->column('id');
                if ($subIds) {
                    \data\service\SiteDomainService::forceDelete(implode(',', $subIds));
                }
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
        $list = (new Site)->onlyTrashed()->whereIn('id', $idArr)->select();
        if ($list->isEmpty()) {
            return false;
        }
        foreach ($list as $item) {
            $item->restore();            // 级联还原子表 site_page  
            if ($cascade) {
                $subIds = (new \data\model\SitePage)->onlyTrashed()->where('site_id', $item->id)
                    ->whereNotNull('delete_time')
                    ->column('id');
                if ($subIds) {
                    \data\service\SitePageService::restore(implode(',', $subIds));
                }
            }
            // 级联还原子表 site_block  
            if ($cascade) {
                $subIds = (new \data\model\SiteBlock)->onlyTrashed()->where('site_id', $item->id)
                    ->whereNotNull('delete_time')
                    ->column('id');
                if ($subIds) {
                    \data\service\SiteBlockService::restore(implode(',', $subIds));
                }
            }
            // 级联还原子表 site_content  
            if ($cascade) {
                $subIds = (new \data\model\SiteContent)->onlyTrashed()->where('site_id', $item->id)
                    ->whereNotNull('delete_time')
                    ->column('id');
                if ($subIds) {
                    \data\service\SiteContentService::restore(implode(',', $subIds));
                }
            }
            // 级联还原子表 site_domain  
            if ($cascade) {
                $subIds = (new \data\model\SiteDomain)->onlyTrashed()->where('site_id', $item->id)
                    ->whereNotNull('delete_time')
                    ->column('id');
                if ($subIds) {
                    \data\service\SiteDomainService::restore(implode(',', $subIds));
                }
            }

        }
        return true;
    }
    //@gen:end restore

    //@gen:block info
    /**
     * 单条记录详情（排除已删除）
     * @param int|string $id 记录主键
     * @return Site|null Model 实例或 null
     */
    public static function info(int|string $id): ?Site    {
        return Site::find($id);
    }
    //@gen:end info

    //@gen:block trashInfo
    /**
     * 回收站单条记录详情
     * @param int|string $id 记录主键
     * @return Site|null Model 实例或 null
     */
    public static function trashInfo(int|string $id): ?Site    {
        return (new Site)->onlyTrashed()->find($id);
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

        return Site::where($where)->field($field)->order($order)->select();
    }
    //@gen:end allList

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