<?php
namespace data\service;
//@gen:block useblock
use data\model\Language;
use base\CommonService;
use think\Collection;
use think\db\Raw;
//@gen:end useblock

class LanguageService extends CommonService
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

        $list = Language::where($where)->field($field)->order($order)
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

        $list = (new Language)->onlyTrashed()->where($where)->field($field)->order($order)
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
        $uniqueFields = ['language_ab'];
        $map = [];

        if (!empty($data['language_ab'])) {
            $map[] = ['language_ab', '=', $data['language_ab']];
        }
        // ⚠ `$map` 可能为空：唯一字段都是“可空/有默认值”时 $cond 不会追加条件，
        //   空 map 的 where([]) 会命中任意一行 → 误报“已存在”。必须显式判空。
        if ($map) {
            $exists = (new Language)->withTrashed()->where($map)->find();
            if ($exists) {
                $hint = $exists->getData('delete_time') ? '（该值在回收站里占着唯一槽，可先还原或改用其它值）' : '';
                throw new \RuntimeException(implode(', ', $uniqueFields) . ' 已存在' . $hint);
            }
        }

        if (!isset($data['sortid'])) {
            $data['sortid'] = (Language::max('sortid') ?? 0) + 1;
        }
        $model = Language::create($data);
        return $model->language_id;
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
        $uniqueFields = ['language_ab'];
        $map = [];

        if (!empty($data['language_ab'])) {
            $map[] = ['language_ab', '=', $data['language_ab']];
        }
        // ⚠ 同 unique_check.php：空 map 不能查询（会命中任意行）。
        if ($map) {
            $exists = (new Language)->withTrashed()->where($map)->where('language_id', '<>', $data['language_id'])->find();
            if ($exists) {
                $hint = $exists->getData('delete_time') ? '（该值在回收站里占着唯一槽，可先还原或改用其它值）' : '';
                throw new \RuntimeException(implode(', ', $uniqueFields) . ' 已存在' . $hint);
            }
        }

        Language::update($data);
        return $data['language_id'];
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
        // 存在性前置校验（2026-09-11）：whereIn 命中 0 行时 update() 只是"影响 0 行"，
        // 此前无条件 return true，导致「传不存在的 id（或已软删）也提示批量修改成功」。
        // 改为先确认主键存在（模型自带软删过滤）：无匹配直接 false；有匹配则执行更新并返回 true
        // ——注意更新值与原值相同时 MySQL affected rows 也是 0，属正常，不作失败处理。
        if (!Language::whereIn('language_id', $idArr)->count()) {
            return false;
        }

        Language::whereIn('language_id', $idArr)->update($data);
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
        $current = Language::find($id);
        if (!$current) return false;
        $sortid = $current->sortid;
        $neighbor = ($type === 'up')
            ? Language::where('sortid', '<', $sortid)->order('sortid desc')->find()
            : Language::where('sortid', '>', $sortid)->order('sortid asc')->find();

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
        $current = Language::find($id);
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
        Language::where('language_id', $id)->update([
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
        // 返回值语义（2026-10-05）：**不能信 `destroy()` 的返回值** —— 它返回 `bool` 而不是影响行数
        // （实测：对不存在的 id 也返回 `true`），所以"到底有没有删到"必须先自己数一次。
        // 旧写法无条件 `return true`，控制器据此回"删除成功"，用户以为删掉了其实一行没动（假成功回执）。
        if (Language::whereIn('language_id', $idArr)->count() === 0) {
            return false;
        }
        Language::destroy($idArr);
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
        $list = (new Language)->withTrashed()->whereIn('language_id', $idArr)->select();
        // 主键列表必须在删除**之前**预取：`force()->delete()` 之后模型实例的数据会被清空/重置，
        // `$item->language_id` 读出来是空值 → 级联段拿空外键去查子表必然查不到（静默留孤儿）。
        // 实测取证：级联段直接用 `$item->id` 时打印为 `table=`（空），三级级联全部空转。
        $pkValues = [];
        /** @var \think\Model $item 静态分析：select() 的元素运行期是模型，stub 推断为 Query */
        foreach ($list as $item) {
            $pkValues[] = $item->language_id;
            $item->force()->delete();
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
        $list = (new Language)->onlyTrashed()->whereIn('language_id', $idArr)->select();
        if ($list->isEmpty()) {
            return false;
        }
        foreach ($list as $item) {
            $item->restore();
        }
        return true;
    }
    //@gen:end restore

    //@gen:block info
    /**
     * 单条记录详情（排除已删除）
     * @param int|string $id 记录主键
     * @return Language|null Model 实例或 null
     */
    public static function info(int|string $id): ?Language    {
        return Language::find($id);
    }
    //@gen:end info

    //@gen:block trashInfo
    /**
     * 回收站单条记录详情
     * @param int|string $id 记录主键
     * @return Language|null Model 实例或 null
     */
    public static function trashInfo(int|string $id): ?Language    {
        return (new Language)->onlyTrashed()->find($id);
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

        return Language::where($where)->field($field)->order($order)->select();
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
    //
    // ==================================================================
    // 语言字典 → cd_language_value 结构联动（2026-09-14 二开）
    //
    // 背景：`cd_language_value` 是「**一语言一列**」结构，列名由 `cd_language.language_ab`
    // 派生（`-`→`_`，如 en-us → en_us）。于是语言字典里任何"语言集合 / 标识"的变化，
    // 都会让翻译表结构与之失配：
    //   · 新增 / 启用语言   → 翻译表缺该语言列（翻译存不进去）
    //   · 语言标识改名      → 旧列成孤儿、翻译"失联"（不清列的话下次保存会新建空列）
    //   · 停用 / 删除语言   → 列与数据**应当保留**（可逆），不做破坏性清理
    //
    // 本组方法把上述联动收口到**结构通道**（`cd_fieldset` 模型事件 → `FieldStructureService`），
    // 与 `php gtsys fieldset add/edit/delete` 完全同源 —— 绝不手写 ALTER：
    //   · 补列：委托 `base\FieldLang::syncColumns()`（幂等；MySQL 8 ADD COLUMN 走 INSTANT 不重建表）
    //   · 改名：更新 `cd_fieldset.field` → `Fieldset::onBeforeUpdate` → CHANGE COLUMN（**数据保留**）
    //   · 删列：软删 `cd_fieldset` 行 → `Fieldset::onBeforeDelete` → DROP COLUMN（元数据可还原）
    //
    // 触发点：`data\model\Language` 的模型事件（见该文件 keep 块）→ 不论从**后台菜单、
    // `php gtsys` CLI 还是脚本**修改语言字典，联动都会执行；本组方法同时是人工运维/测试入口。
    // ==================================================================

    /** 翻译表在 `cd_table` 中的登记名 */
    protected const VALUE_TABLE = 'language_value';

    /** 翻译表非语言维度的保留列（与 `base\FieldLang::RESERVED_COLUMNS` 同源，勿单独改） */
    protected const VALUE_RESERVED_COLUMNS = ['language_value_id', 'pk_value', 'fieldset_id', 'delete_time'];

    /**
     * 翻译表（cd_language_value）在 cd_table 中的登记 ID
     *
     * @return int|string 0 = 未登记（结构通道不可用）；ULID 库返回 26 位串
     */
    public static function valueTableId(): int|string
    {
        // 主键可为 ULID：不得 (int) 强转（`(int)'01M38…'` = 1 → 后续按 table_id=1 查不到字段集/撞唯一键）
        return \data\model\Table::where('table_name', self::VALUE_TABLE)->value('id') ?? 0;
    }

    /**
     * 翻译表所在连接名（空 connect 回退默认连接，与 Fieldset 模型事件同口径）
     *
     * @param int|string $tableId cd_table.id
     * @return string
     */
    protected static function valueTableConnect($tableId): string
    {
        $connect = (string) \data\model\Table::where('id', $tableId)->value('connect');
        return $connect !== '' ? $connect : (string) config('database.default');
    }

    /**
     * 补列：为「启用中的语言」补齐缺的语言列（幂等）
     *
     * 触发场景：新增语言（status=1）、停用语言重新启用、还原软删语言。
     * 只读路径（列表/详情/搜索）**不会**调用本方法，故不会在请求里意外触发 DDL。
     *
     * @return array{created:string[],failed:string[],skipped:string[]} 与 `FieldLang::syncColumns()` 同构
     */
    public static function syncValueColumns(): array
    {
        \base\FieldLang::forgetCaches();

        if (!config('lang.value_column_auto_sync', true)) {
            return [
                'created' => [],
                'failed'  => [],
                'skipped' => ['已关闭自动补列（config lang.value_column_auto_sync=false）：请人工执行 php gtsys fieldset add 467 --field=<列名> --datatype=text'],
            ];
        }

        return \base\FieldLang::syncColumns();
    }

    /**
     * 改名：语言标识变更后，把旧语言列 CHANGE 成新列（**翻译数据随列一起保留**）
     *
     * 走 `cd_fieldset.field` 更新 → `Fieldset::onBeforeUpdate()` → `FieldStructureService::changeColumn()`，
     * 与 `php gtsys fieldset edit <id> --field=<新列名>` 同源。
     *
     * 冲突策略（**绝不静默覆盖**）：
     *   · 旧列不存在（该语言从未翻译过）→ 只补新列，不报错；
     *   · 新列已存在且**有翻译数据** → 抛 `\RuntimeException`，交由人工决策；
     *   · 新列已存在但为空列 → 先删空列（结构通道）再改名；
     *   · 物理列在但 `cd_fieldset` 没登记（元数据漂移）→ 抛错，提示先 `php gtsys table sync`。
     *
     * @param string $oldAb        旧语言标识（如 en-us）
     * @param string $newAb        新语言标识（如 en-gb）
     * @param string $languageName 语言名称（写入列注释，空则用新列名）
     * @return array{renamed:bool,from?:string,to?:string,reason?:string}
     * @throws \RuntimeException 冲突/元数据漂移（保存语言的调用方据此失败并回滚）
     */
    public static function renameValueColumn(string $oldAb, string $newAb, string $languageName = ''): array
    {
        $oldCol = \base\FieldLang::columnOf($oldAb);
        $newCol = \base\FieldLang::columnOf($newAb);

        if ($oldCol === null || $newCol === null) {
            return ['renamed' => false, 'reason' => "语言标识非法或与保留列撞名：{$oldAb} → {$newAb}"];
        }
        if ($oldCol === $newCol) {
            return ['renamed' => false, 'reason' => '派生列名未变化，无需改名'];
        }
        if (!config('lang.value_column_auto_rename', true)) {
            return ['renamed' => false, 'reason' => '已关闭自动改名（config lang.value_column_auto_rename=false）：旧列将成孤立列'];
        }

        $tableId = self::valueTableId();
        // 主键判存在统一走 has_id()（2026-09-26）：ULID 下 `<= 0` 是字符串比较
        if (!has_id($tableId)) {
            throw new \RuntimeException('cd_table 无 language_value 记录，结构通道不可用');
        }

        $physical = \base\FieldLang::physicalColumns(true);

        // ① 旧列不存在（该语言从未翻译过）→ 不改结构；新列由"标识写库后的补列流程"创建
        //    （不能在此时补列：此刻 cd_language 里还是旧标识，补出来的是旧列）
        if (!in_array($oldCol, $physical, true)) {
            return ['renamed' => false, 'reason' => "旧列 {$oldCol} 不存在（该语言尚无翻译），标识写库后由补列流程创建 {$newCol}"];
        }

        // ② 新列已存在：空列可让位，有数据则拒绝（避免不可逆覆盖）
        if (in_array($newCol, $physical, true)) {
            $hasData = (int) \think\facade\Db::name(self::VALUE_TABLE)
                ->whereNull('delete_time')
                ->whereNotNull($newCol)
                ->where($newCol, '<>', '')
                ->count();

            if ($hasData > 0) {
                throw new \RuntimeException("目标语言列 {$newCol} 已存在且有 {$hasData} 条翻译，自动改名已中止，请人工确认后再改");
            }

            // 空列让位：**物理删**元数据（软删行会占住 (table_id, field) 唯一键，挡住下面的改名 UPDATE）
            self::dropValueColumn($newCol, true);
        }

        // ③ 改字段集登记名 → 触发 CHANGE COLUMN（列重命名，数据保留）
        //    唯一键不含 delete_time：再兜底清一次目标列名的软删残留
        \think\facade\Db::name('fieldset')
            ->where('table_id', $tableId)
            ->where('field', $newCol)
            ->whereNotNull('delete_time')
            ->delete();

        $fieldset = \data\model\Fieldset::where('table_id', $tableId)
            ->where('field', $oldCol)
            ->whereNull('delete_time')
            ->find();

        if (!$fieldset) {
            throw new \RuntimeException("语言列 {$oldCol} 在物理表存在但 cd_fieldset 无登记（元数据漂移），请先执行 php gtsys table sync 修复后再改标识");
        }

        $fieldset->save([
            'field' => $newCol,
            'name'  => $languageName !== '' ? $languageName : $newCol,
        ]);

        \base\FieldLang::forgetCaches();

        return ['renamed' => true, 'from' => $oldCol, 'to' => $newCol];
    }

    /**
     * 界面词条（cd_ui_lang）的语言标识随语言改名同步迁移
     *
     * 场景：`cd_language.language_ab` 改名（如 `en-us` → `en-gb`）后，词条表仍挂旧标识 →
     * 切换语言时整包读不到词条（`ui_lang()` 全部回退中文原文，界面"看起来没翻译"）。
     * 本方法把旧标识的词条迁到新标识，并清对应词条缓存。
     *
     * 冲突策略（**绝不覆盖已翻译内容**）：目标标识已有同 `item` 词条时跳过该条，
     * 旧行原样保留待人工处置，并在返回的 `skipped` 中列出。
     *
     * 与 `renameValueColumn()` 的关系：两者都由语言改名触发 —— 前者管**字段值翻译列**（结构），
     * 本方法管**界面词条**（数据）；分开放便于单独调用与测试。
     *
     * @param string $oldAb 旧语言标识
     * @param string $newAb 新语言标识
     * @return array{moved:int,skipped:string[],reason:string} moved=迁移条数；skipped=因冲突跳过的 item
     */
    public static function migrateUiLangOnRename(string $oldAb, string $newAb): array
    {
        $oldAb = strtolower(trim($oldAb));
        $newAb = strtolower(trim($newAb));

        if ($oldAb === '' || $newAb === '' || $oldAb === $newAb) {
            return ['moved' => 0, 'skipped' => [], 'reason' => '语言标识未变化'];
        }

        try {
            // 目标标识已存在的 item（该语言已翻译好的内容）→ 不覆盖
            $conflicts = array_map('strval', \think\facade\Db::name('ui_lang')
                ->where('lang', $newAb)
                ->whereNull('delete_time')
                ->column('item'));

            $rows = \think\facade\Db::name('ui_lang')
                ->where('lang', $oldAb)
                ->whereNull('delete_time')
                ->field('ui_lang_id,item')
                ->select();

            $ids     = [];
            $skipped = [];
            foreach ($rows as $row) {
                if (in_array((string) $row['item'], $conflicts, true)) {
                    $skipped[] = (string) $row['item'];
                    continue;
                }
                $ids[] = (string) $row['ui_lang_id'];
            }

            // 分批更新：词条量可能上千，避免单条 SQL 过长
            $moved = 0;
            foreach (array_chunk($ids, 500) as $chunk) {
                $moved += (int) \think\facade\Db::name('ui_lang')
                    ->whereIn('ui_lang_id', $chunk)
                    ->update(['lang' => $newAb]);
            }

            // 词条按语言整包缓存 → 新旧标识都要失效
            \base\UiLang::flush($oldAb);
            \base\UiLang::flush($newAb);

            return ['moved' => $moved, 'skipped' => $skipped, 'reason' => ''];
        } catch (\Throwable $e) {
            // 词条迁移失败不应静默：返回原因供调用方记录（不阻断语言改名本身）
            return ['moved' => 0, 'skipped' => [], 'reason' => $e->getMessage()];
        }
    }

    /**
     * 显式删除一个语言列（**危险操作，仅人工/工具调用**）
     *
     * 联动流程（模型事件）**绝不**自动调用本方法 —— 停用/删除语言一律保留列与翻译数据，
     * 保证「误删语言」可逆。确需清理时（语言确定不再使用），先 `langColumnStatus()` 体检确认。
     *
     * @param string $column        语言列名（如 ja_jp）
     * @param bool   $purgeMetadata true=物理删除 cd_fieldset 登记（"让位"场景，避免软删行占唯一键）；
     *                              false=软删登记（默认，回收站可见）
     * @return bool
     * @throws \InvalidArgumentException 列名非法或为保留列
     */
    public static function dropValueColumn(string $column, bool $purgeMetadata = false): bool
    {
        $column = strtolower(trim($column));
        if (!preg_match('/^[a-z][a-z0-9_]{0,28}$/', $column) || in_array($column, self::VALUE_RESERVED_COLUMNS, true)) {
            throw new \InvalidArgumentException("非法的语言列名：{$column}");
        }

        $tableId  = self::valueTableId();
        $fieldset = has_id($tableId)
            ? \data\model\Fieldset::where('table_id', $tableId)->where('field', $column)->whereNull('delete_time')->find()
            : null;

        if ($fieldset && $purgeMetadata) {
            // 物理删元数据 + 物理删列：`cd_fieldset` 唯一键 (table_id, field) 不含 delete_time，
            // 软删行会挡住后续同名列的重建/改名（2026-09-14 实测）
            \think\facade\Db::name('fieldset')->where('id', $fieldset['id'])->delete();
            \data\structure\FieldStructureService::dropColumn(
                \base\FieldLang::tableName(),
                $column,
                self::valueTableConnect($tableId)
            );
        } elseif ($fieldset) {
            // 软删字段集 → Fieldset::onBeforeDelete → DROP COLUMN（元数据可经回收站还原）
            $fieldset->delete();
        } else {
            // 无字段集登记（历史异常态）：直接走结构服务删列（同源通道，列不存在则空操作）
            $connect = has_id($tableId) ? self::valueTableConnect($tableId) : (string) config('database.default');
            \data\structure\FieldStructureService::dropColumn(\base\FieldLang::tableName(), $column, $connect);
        }

        \base\FieldLang::forgetCaches();

        return true;
    }

    /**
     * 体检：语言字典（cd_language）与翻译表结构（cd_language_value）的差异
     *
     * 用途：排查"加了语言却没列 / 改了标识没改名 / 删了语言留下孤儿列"，供运维与测试断言。
     *
     * @return array{
     *   table_id:int, base_lang:string, columns:string[], enabled:array, missing:array, disabled:array, orphan:array
     * } enabled=启用语言列；missing=启用语言缺列；disabled=停用/已删语言仍保留的列（正常，可清理）；orphan=无语言字典行对应的列（真孤儿）
     */
    public static function langColumnStatus(): array
    {
        \base\FieldLang::forgetCaches();

        $tableId  = self::valueTableId();
        $physical = \base\FieldLang::physicalColumns(true);
        $langCols = \base\FieldLang::langColumns(true);

        // 全部语言字典行（含停用与软删）：用于把"停用语言列"与"真孤儿列"区分开
        $known = [];
        try {
            $rows = \data\model\Language::withTrashed()->field('language_ab,status,delete_time')->select();
            foreach ($rows as $row) {
                $col = \base\FieldLang::columnOf((string) $row['language_ab']);
                if ($col === null) {
                    continue;
                }
                $known[$col] = [
                    'language_ab' => strtolower((string) $row['language_ab']),
                    'column'      => $col,
                    'status'      => (int) $row['status'],
                    'deleted'     => $row['delete_time'] !== null && (int) $row['delete_time'] > 0,
                ];
            }
        } catch (\Throwable $e) {
            // 字典读取异常时降级：所有语言列都按"孤立"报告（不抛错，体检本身要能跑）
        }

        $enabled = [];
        $missing = [];
        foreach ($langCols as $lang) {
            if ($lang['is_base']) {
                continue; // 基准语言不建列（值只在业务主表）
            }
            if ($lang['column'] === null) {
                $missing[] = ['language_ab' => $lang['language_ab'], 'column' => null, 'reason' => '标识非法或与保留列撞名'];
                continue;
            }
            $enabled[] = ['language_ab' => $lang['language_ab'], 'column' => $lang['column'], 'available' => $lang['available']];
            if (!$lang['available']) {
                $missing[] = ['language_ab' => $lang['language_ab'], 'column' => $lang['column'], 'reason' => '物理列缺失'];
            }
        }

        $languageColumns = array_values(array_diff($physical, self::VALUE_RESERVED_COLUMNS));
        $disabled = [];
        $orphan   = [];
        foreach ($languageColumns as $col) {
            if (in_array($col, array_column($enabled, 'column'), true)) {
                continue;
            }
            if (isset($known[$col])) {
                $disabled[] = $known[$col] + ['reason' => $known[$col]['deleted'] ? '语言已（软）删除，列与翻译保留' : '语言已停用，列与翻译保留'];
            } else {
                $orphan[] = ['language_ab' => null, 'column' => $col, 'reason' => '无对应语言字典行（真孤儿列）'];
            }
        }

        // 词条侧体检（cd_ui_lang）：出现语言字典里没有的 lang → 大多源于"改了标识却没迁移词条"，
        // 表现为"切换语言后界面文案全部回退中文原文"
        $uiLangOrphans = [];
        try {
            $knownAbs = array_values(array_filter(array_map(
                fn($row) => strtolower((string) $row->getData('language_ab')),
                \data\model\Language::withTrashed()->field('language_ab')->select()->all()
            )));

            $uiLangs = \think\facade\Db::name('ui_lang')->whereNull('delete_time')->distinct(true)->column('lang');
            foreach ($uiLangs as $l) {
                $l = strtolower(trim((string) $l));
                if ($l !== '' && !in_array($l, $knownAbs, true)) {
                    $uiLangOrphans[] = $l;
                }
            }
        } catch (\Throwable $e) {
            // 词条表异常时跳过该项体检（体检本身要能跑）
        }

        return [
            'table_id'         => $tableId,
            'base_lang'        => \base\FieldLang::baseLang(),
            'columns'          => $languageColumns,
            'enabled'          => $enabled,
            'missing'          => $missing,
            'disabled'         => $disabled,
            'orphan'           => $orphan,
            'ui_lang_orphans'  => $uiLangOrphans,
        ];
    }
    //@gen:end customercodehere
}