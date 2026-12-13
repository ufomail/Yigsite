<?php
namespace data\service;
//@gen:block useblock
use data\model\User;
use base\CommonService;
use think\Collection;
use think\db\Raw;
//@gen:end useblock

class UserService extends CommonService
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
        $order = $params['order'] ?? 'user_id desc';
        $limit = $params['limit'] ?? 20;
        $page  = $params['page'] ?? 1;

        $list = User::where($where)->field($field)->order($order)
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
        $order = $params['order'] ?? 'user_id desc';
        $limit = $params['limit'] ?? 20;
        $page  = $params['page'] ?? 1;

        $list = (new User)->onlyTrashed()->where($where)->field($field)->order($order)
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
        if (empty($data['create_time'])) {
            $data['create_time'] = time();
        }
        if (empty($data['user_id'])) {
            $data['user_id'] = session('user_id');
        }
        // 口令哈希（2026-12-11 修复）：生成器此前按 `stripos($name,'password')` 判口令列，
        // 而本表列名是 `pwd`（不含 "password"）⇒ 哈希钩子从未生成，明文直接入库：
        // 既泄密，又因 pwd_verify() 不认明文导致新账号永远登录不了（实测确认）。
        // 生成器侧判定已修（ServiceGenerator::isPasswordColumn），此处按同一口径显式兜底，
        // 保证不为重新生成也安全。encryptPwd() 对已是 md5/bcrypt 的值原样放行，可重复调用。
        // 空口令一律 unset：新增时等于"不设口令"，也避免把列写成空串。
        if (array_key_exists('pwd', $data) && trim((string) $data['pwd']) === '') {
            unset($data['pwd']);
        }
        $data = self::encryptPwd($data);
        // 用户-角色：先摘出虚拟字段 role_id（未提交时返回 null，不清空既有角色）
        $roleIds = self::pullRoleIds($data);
        $model = User::create($data);
        // 级联新增子表 file 
        if ($cascade && !empty($data['file'])) {
            foreach ($data['file'] as $subRow) {
                $subRow['user_id'] = $model->user_id;
                \data\service\FileService::add($subRow);
            }
        }
        // 主键落库后再同步中间表（add 的 $data 已摘除 role_id）
        if ($roleIds !== null) {
            self::syncRoles($model->user_id, $roleIds);
        }

        return $model->user_id;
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
        $roleIds = self::pullRoleIds($data);
        // 级联更新子表 file：已有 id 更新 / 缺 id 新增 / 显式声明的删除
        if ($cascade && isset($data['file'])) {
            $keepIds = [];   // 本次提交保留的行（更新 + 新增落库后）
            $delIds  = [];   // 本次提交显式标记删除的行
            foreach ($data['file'] as $subRow) {
                $subRow['user_id'] = $data['user_id'];
                // 行级删除标记：只收主键（其余字段无意义）
                if (!empty($subRow['_deleted'])) {
                    if (!empty($subRow['id'])) {
                        $delIds[] = $subRow['id'];
                    }
                    continue;
                }
                if (!empty($subRow['id'])) {
                    \data\service\FileService::update($subRow);
                    $keepIds[] = $subRow['id'];
                } else {
                    \data\service\FileService::add($subRow);
                }
            }
            $syncAll = !empty($data['file_sync']);
            if ($syncAll || $delIds) {
                $query = \data\model\File::where('user_id', $data['user_id']);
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
                    \data\service\FileService::delete(implode(',', $rowIds));
                }
            }
        }

        // 口令哈希（2026-12-11 修复）：同 add() —— 本表列名 `pwd` 不匹配旧判定规则。
        // 修改时留空 = 不改口令：必须先 unset，否则 User::update 会把原哈希覆盖成空串（账号失联）。
        // 这与生成器口令钩子的 else 分支（unset）口径一致。
        if (array_key_exists('pwd', $data) && trim((string) $data['pwd']) === '') {
            unset($data['pwd']);
        }
        $data = self::encryptPwd($data);
        User::update($data);
        // 主表落库后同步中间表（role_id 已在入口摘除）
        if ($roleIds !== null) {
            self::syncRoles($data['user_id'], $roleIds);
        }
        return $data['user_id'];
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
        if (!User::whereIn('user_id', $idArr)->count()) {
            return false;
        }

        User::whereIn('user_id', $idArr)->update($data);
        return true;
    }
    //@gen:end batchUpdate

    //@gen:block moveSort
    // 本表无 sortid 字段，未生成移动排序方法（2026-09-14 生成器按 hasSortid 条件输出）
    // 原因：moveSort 内部按 sortid 交换相邻行，无该列时必然 SQL 报错（1054 Unknown column 'sortid'）。
    // 如需上移/下移排序，请先经 CLI（php gtsys fieldset add）为字段集补 sortid，再重新生成本文件。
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
        $current = User::find($id);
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
        User::where('user_id', $id)->update([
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
        if (!$idArr) return false;        // 级联软删子表 file  
        if ($cascade) {
            $list = User::whereIn('user_id', $idArr)->select();
            foreach ($list as $item) {
                $subIds = \data\model\File::where('user_id', $item->user_id)
                    ->whereNull('delete_time')
                    ->column('id');
                if ($subIds) {
                    \data\service\FileService::delete(implode(',', $subIds));
                }
            }
        }

        // 返回值语义（2026-10-05）：**不能信 `destroy()` 的返回值** —— 它返回 `bool` 而不是影响行数
        // （实测：对不存在的 id 也返回 `true`），所以"到底有没有删到"必须先自己数一次。
        // 旧写法无条件 `return true`，控制器据此回"删除成功"，用户以为删掉了其实一行没动（假成功回执）。
        if (User::whereIn('user_id', $idArr)->count() === 0) {
            return false;
        }
        User::destroy($idArr);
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
        $list = (new User)->withTrashed()->whereIn('user_id', $idArr)->select();
        // 主键列表必须在删除**之前**预取：`force()->delete()` 之后模型实例的数据会被清空/重置，
        // `$item->user_id` 读出来是空值 → 级联段拿空外键去查子表必然查不到（静默留孤儿）。
        // 实测取证：级联段直接用 `$item->id` 时打印为 `table=`（空），三级级联全部空转。
        $pkValues = [];
        /** @var \think\Model $item 静态分析：select() 的元素运行期是模型，stub 推断为 Query */
        foreach ($list as $item) {
            $pkValues[] = $item->user_id;
            $item->force()->delete();
        }
        // 级联失败隔离（2026-11-01）：走到这里**主表行已经删掉了**，级联再抛异常只会让控制器回
        // "操作失败"——用户以为没删、反复点（实测 tou 品牌/产品：数据没了，回执是失败）。
        // 故把级联异常降级为运行日志，回执如实反映"主表已删"。
        // 为什么不改成包事务：元数据表的 forceDelete 会触发模型事件里的 DDL（dropTableSafe 改表名），
        // MySQL 遇 DDL 隐式提交，事务只会给出假的全有或全无，反而更危险。
        try {
 
        // 级联物理删子表 file  
        // 注意两点（2026-09-18 修正）：
        //   ① **不限软删状态** —— forceDelete 可从任意状态调用（UI 虽从回收站进入，
        //      但服务层是公开 API）；主表未软删时子表行同样必须清干净，否则成为孤儿。
        //      2026-09-11 实测：角色未软删时彻底删除，其 cd_access 授权行残留（旧实现限 whereNotNull(delete_time)）。
        //   ② **只用 `$pkValues`（删除前预取的主键数组），禁止读 `$item->user_id` 或重查主表** ——
        //      本段位于主表 `force()->delete()` **之后**：模型实例数据已被清空（读主键得空值），
        //      且 `withTrashed()->whereIn(pk, $idArr)` 也返回空集合。两种写法都会让本段 foreach 空转，
        //      子表（字段集/关联/菜单）一个都删不掉、静默留孤儿。
        if ($cascade) {
            foreach ($pkValues as $mainPk) {
                $subIds = (new \data\model\File)->withTrashed()->where('user_id', $mainPk)
                    ->column('id');
                if ($subIds) {
                    \data\service\FileService::forceDelete(implode(',', $subIds));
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
        $list = (new User)->onlyTrashed()->whereIn('user_id', $idArr)->select();
        if ($list->isEmpty()) {
            return false;
        }
        foreach ($list as $item) {
            $item->restore();            // 级联还原子表 file  
            if ($cascade) {
                $subIds = (new \data\model\File)->onlyTrashed()->where('user_id', $item->user_id)
                    ->whereNotNull('delete_time')
                    ->column('id');
                if ($subIds) {
                    \data\service\FileService::restore(implode(',', $subIds));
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
     * @return User|null Model 实例或 null
     */
    public static function info(int|string $id): ?User    {
        return User::find($id);
    }
    //@gen:end info

    //@gen:block trashInfo
    /**
     * 回收站单条记录详情
     * @param int|string $id 记录主键
     * @return User|null Model 实例或 null
     */
    public static function trashInfo(int|string $id): ?User    {
        return (new User)->onlyTrashed()->find($id);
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
        $order = $params['order'] ?? 'user_id desc';

        return User::where($where)->field($field)->order($order)->select();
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

    //@gen:keep userform
    /**
     * 口令字段名（取应用登录配置的 `login_pwd_field`，缺省 `pwd`）
     *
     * 数据层公共实现（2026-10-01）：原先只有 `app/admin/service/UserService.php` 业务层自带一份
     * （硬编码传 'admin'），layadmin 等其它应用没有 → 它们的用户表单既不加密口令、也不同步角色。
     * 这里按**当前 HTTP 应用**取配置，并允许显式传应用目录（CLI/队列等非 HTTP 上下文用）。
     *
     * @param string|null $appDir 应用目录；缺省取当前 HTTP 应用
     */
    protected static function pwdField(?string $appDir = null): string
    {
        try {
            $dir   = $appDir ?: (string) app('http')->getName();
            $field = (string) (app_login_cfg($dir)['login_pwd_field'] ?? '');
        } catch (\Throwable $e) {
            $field = '';
        }
        return $field !== '' ? $field : 'pwd';
    }

    /**
     * 明文口令加密（2026-09-14 B 档口径：新口令一律 bcrypt/`pwd_make()`）
     *
     * 已是哈希形态的值原样放行（兼容导入的历史 md5 与已 bcrypt 值，避免二次加密）；
     * 历史 md5 存量值无需迁移 —— 登录时由 Login 的透明升级路径替换为 bcrypt。
     *
     * @param array       $data   表单数据
     * @param string|null $appDir 应用目录（见 pwdField）
     */
    protected static function encryptPwd(array $data, ?string $appDir = null): array
    {
        $field = self::pwdField($appDir);
        if (!isset($data[$field]) || trim((string) $data[$field]) === '') {
            return $data;
        }
        $val = (string) $data[$field];
        // md5 32 位十六进制 / bcrypt `$2` 前缀 —— 视为已是密文，原样放行
        if (!preg_match('/^[0-9a-f]{32}$/i', $val) && !str_starts_with($val, '$2')) {
            $data[$field] = pwd_make($val);
        }
        return $data;
    }

    /**
     * 从提交数据中摘出角色多选值（**按引用**：`role_id` 键会被摘除）
     *
     * 背景：`cd_user.role_id` 物理列已移除，用户-角色真源是中间表 `cd_user_role`
     * （`data\model\User` 的 belongsToMany + 本类 `syncRoles()`），但元数据里 `role_id`
     * 仍是 `is_field=0` 的**虚拟字段**（不产物理列）—— 生成器据此把它排除在控制器白名单之外，
     * 于是 `$data` 里通常没有它。故取值走两条通道（`$data` 优先，回落原始 POST）：
     *   ① 元数据标 `is_field=1`（物理列）→ 控制器白名单收录，值来自表单（前端把多选 join 成逗号串）；
     *   ② 元数据标 `is_field=0`（虚拟字段，**本项目现行**）→ 白名单不收录，必须回落读原始 POST。
     * 两条通道都**把 role_id 从主表数据中摘除**，保证落库不碰不存在的物理列（否则 1054）。
     *
     * 「提交了空值」与「未提交」语义不同：前者=清空该用户全部角色（返回 `[]`），
     * 后者=本次不涉及角色（返回 `null`，如行内编辑单字段、重置口令），不得误清空。
     *
     * @param array $data 主表数据（按引用，role_id 键被摘除）
     * @return array|null 待同步的角色 ID 列表；null = 本次不涉及角色
     */
    protected static function pullRoleIds(array &$data): ?array
    {
        $present = array_key_exists('role_id', $data);
        $raw     = $present ? $data['role_id'] : null;
        unset($data['role_id']);

        if (!$present) {
            try {
                $request = request();
                if ($request->has('role_id', 'post')) {   // 键存在（哪怕空串）＝ 本次提交了角色
                    $present = true;
                    $raw     = $request->post('role_id');
                }
            } catch (\Throwable $e) {
                // 非 HTTP 上下文（CLI/队列）无请求对象：按"未提交"处理
            }
        }
        if (!$present) {
            return null;
        }
        $ids = is_array($raw) ? $raw : explode(',', (string) $raw);
        // 主键原生类型透传：`intval` 会把 26 位 ULID 角色 id 压成 1 → 授权串到别的角色
        return array_values(array_unique(array_filter(
            array_map(static fn($v) => is_int($v) ? $v : trim((string) $v), $ids),
            static fn($v) => $v !== 0 && $v !== '0' && $v !== '' && $v !== null
        )));
    }
    //@gen:end userform

    //@gen:keep syncroles
    /**
     * 同步用户角色（user_role 中间表全量覆盖：先清空后重建）
     * 二开：角色多选以 cd_user_role 中间表为真源，cd_user 已无 role_id 物理列
     *
     * 注意：本方法在 @gen:keep 块内（重新生成保留），引用中间表模型**必须用全限定类名**——
     * 生成器只按关系/字段收集 use 语句，不会为 keep 块内的引用补 use
     * （2026-09-11 实测：User 的关系改为 ManyToMany 后 useblock 不再输出 use data\model\UserRole，
     *  此处若用短名会 Class not found，新建用户直接 500）
     *
     * @param int|string $userId 用户主键（int 自增 或 26 位 ULID 串）
     * @param int[]      $roleIds 待分配角色 ID 数组
     */
    public static function syncRoles(int|string $userId, array $roleIds): void
    {
        // 主键原生类型透传：`int $userId` 在 PHP 8 下收到 ULID 串会**抛 TypeError**（弱类型模式亦然），
        // 而调用侧若先 `(int)` 截断则更糟 —— 会把角色静默写到"用户 1"上（2026-09-24 实测复现）。
        // 存在性判定改为显式空判定（`<= 0` 对 ULID 恒 false，语义不明）。
        if ($userId === 0 || $userId === '0' || $userId === '' || $userId === null) {
            return;
        }
        // 全量覆盖：旧绑定必物删，否则残留软删行会与新建行撞 uk_user_role(user_id, role_id) 唯一索引
        foreach (\data\model\UserRole::where('user_id', $userId)->select() as $row) {
            $row->force()->delete();
        }
        // 主键原生类型透传（int 自增 / ULID 串）：`array_map('intval')` 会把 ULID 角色全压成 1
        // → 保存用户角色时授权写错角色（2026-09-24 实测）
        $roleIds = array_values(array_unique(array_filter(
            array_map(static fn($v) => is_int($v) ? $v : trim((string) $v), (array) $roleIds),
            static fn($v) => $v !== 0 && $v !== '' && $v !== null
        )));
        foreach ($roleIds as $roleId) {
            \data\model\UserRole::create(['user_id' => $userId, 'role_id' => $roleId, 'create_time' => time()]);
        }
    }
    //@gen:end syncroles
}