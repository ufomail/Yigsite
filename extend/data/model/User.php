<?php
namespace data\model;
//@gen:block useblock
use think\Model;
use think\model\concern\SoftDelete;
//@gen:end useblock

/**
 * User 数据层模型
 * 对应物理表：user（主键：user_id）
 * 自动生成代码，修改请谨慎（重新生成会覆盖）
 */
class User extends Model
{
    use SoftDelete;

    // 主键字段名
    protected $pk = 'user_id';
    // 物理表名
    protected $name = 'user';
    // 软删除时间字段（SoftDelete trait 使用）
    protected $deleteTime = 'delete_time';


    //@gen:block onBeforeInsert
    /**
     * ULID 列自动生成（对外标识 `public_id` / ULID 主键）
     *
     * **为什么生成点必须在 Model 事件，而不是控制器 `add`**：
     * 实测 `SubgridService`（主子表单网格，`:105/$rowModel->save()`、`:109/$modelClass::create()`）、
     * `SyncService`（外部集成，`:431/$row->save()`、`:438/$modelClass::create()`）、
     * `StagingWorker`（`:288/$model->save()`、`:294/$modelClass::create()`）**都直接用 Model 写入**，
     * 绕过数据层 Service。只在控制器生成会让这些路径的 public_id **静默为空**（不报错）。
     * 数据层 `Service::add`（控制器路径、`ImportService`）内部同样经 Model，
     * 故本钩子是**唯一全覆盖的单点**。
     *
     * **取值来源必须是 `\base\Ulid::generate()`**（48 位毫秒时间戳 + 80 位 CSPRNG）：
     * type33「随机数(自动)」的默认口径 `substr(md5(uniqid(mt_rand(),true)),0,16)`
     * 基于微秒时间与伪随机数，**不可预测性不成立**，不能用于对外标识。
     *
     * 已显式赋值时**尊重原值**：导入、外部对接、数据迁移可自带标识。
     * 唯一性兜底 = 物理列的 UNIQUE 索引（`cd_fieldset.indexdata='UNIQUE'`）；
     * 本钩子不做查重（应用层查重覆盖不到直连 Model 的路径）。
     */
    public static function onBeforeInsert($model)
    {
        // 需自动生成 ULID 的列（生成期快照）：
        //   ① 对外标识列 —— cd_field.type=33 且 config.mode=ulid；
        //   ② ULID 主键列 —— cd_table.pk_type=ulid（无 AUTO_INCREMENT，值必须在 insert 前写好）
        $ulidFields = ['user_id'];
        foreach ($ulidFields as $field) {
            if (empty($model->getData($field))) {
                $model->setAttr($field, \base\Ulid::generate());
            }
        }
    }
    //@gen:end onBeforeInsert

    //@gen:block role 
    /**
     * 多对多关联 role（中间表 user_role）
     * @return \think\model\relation\BelongsToMany
     */
    public function role()
    {
        return $this->belongsToMany(\data\model\Role::class, 'user_role', 'user_id', 'role_id');
    }
    //@gen:end role
    //@gen:block file   
    /**
     * hasMany 关联 file  
     * 本表主键 user_id -> 子表外键 user_id  
     * @return \think\model\relation\HasMany
     */
    public function file()
    {
        return $this->hasMany('\data\model\File', 'user_id', 'user_id');
    }
    //@gen:end file
    //@gen:keep customercodehere
    /**
     * 序列化追加属性（2026-09-19）
     *
     * 访问器属性**默认不进** `toArray()`/JSON 输出——而用户管理的列表列（`role_id` badge）、
     * 导出「所属角色」列（`user_role_ids`）都从 `toArray()` 结果取值，不追加就会静默空白
     * （实测：`POST /admin/User/index` 返回的每行无 role_id 字段）。
     */
    protected $append = ['role_id', 'user_role_ids'];

    /** 单实例角色 ID 缓存：同一次序列化内 role_id 与 user_role_ids 两个访问器只查一次中间表 */
    private ?array $roleIdCache = null;

    /**
     * 取（并缓存）本行角色 ID 列表——真源是中间表 cd_user_role
     * @return int[] 去重升序角色 ID
     */
    private function cachedRoleIds(): array
    {
        if ($this->roleIdCache === null) {
            $this->roleIdCache = user_role_ids($this->getData('user_id') ?? '');
        }
        return $this->roleIdCache;
    }

    /**
     * 多角色访问器：用户-角色关联以 cd_user_role 中间表为真源（cd_user.role_id 已迁移移除），
     * 统一经全局函数 user_role_ids() 查询（去重升序，见 app/common.php）。
     * 服务两处：① sys/admin 登录时汇总各角色权限节点；② 用户管理的多角色回显。
     * @param mixed $value 原始值（user_role_ids 非真实列，恒为 null）
     * @param array $data  当前行数据（取其中的 user_id 主键）
     * @return int[] 角色 ID 列表
     */
    public function getUserRoleIdsAttr($value, $data): array
    {
        return $this->cachedRoleIds();
    }

    /**
     * `role_id` 兼容访问器（2026-09-19 修复"用户-角色分配链路"）
     *
     * 背景：`cd_user.role_id` 物理列已移除，真源改为中间表 `cd_user_role`，但生成期的**视图与
     * 列表格式化器**仍按"逗号串物理列"渲染（`chosen` 多选回显判定 `strpos(','.$info.role_id.',',…)'`、
     * 列表 `role_id` 列走 badge + FMTMAP、回收站同款）。缺列会让 `$info.role_id` 恒为空
     * → 编辑页角色**一个都不勾选**（选择即被覆盖丢失）。
     *
     * 本访问器把中间表结果渲染成逗号串，使"存量产物零改动"即可正确回显；
     * 写入侧不依赖它（服务层 add/update 显式摘除 role_id 并同步中间表，见
     * `app/{app}/service/UserService.php` 的 role_id 处理）。
     *
     * @param mixed $value 原始值（role_id 非真实列，恒为 null）
     * @param array $data  当前行数据（取 user_id 主键）
     * @return string 形如 '1,3'；无角色返回空串
     */
    public function getRoleIdAttr($value, $data): string
    {
        return implode(',', $this->cachedRoleIds());
    }
    //@gen:end customercodehere
}
