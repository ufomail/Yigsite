<?php
namespace data\model;
//@gen:block useblock
use think\Model;
use think\model\concern\SoftDelete;
//@gen:end useblock

/**
 * Menu 数据层模型
 * 对应物理表：menu（主键：menu_id）
 * 自动生成代码，修改请谨慎（重新生成会覆盖）
 */
class Menu extends Model
{
    use SoftDelete;

    // 主键字段名
    protected $pk = 'menu_id';
    // 物理表名
    protected $name = 'menu';
    // 软删除时间字段（SoftDelete trait 使用）
    protected $deleteTime = 'delete_time';

    // 系统记录豁免字段：生成期快照（所属菜单 editable=1）∪ sortid；空数组=等效全锁
    protected static $sysProtectAllowFields = ['status','sortid'];
    //@gen:keep allowFields
    //@gen:end allowFields

    //@gen:block onBeforeUpdate
    /**
     * is_sys 系统保护（字段级豁免）：系统内置记录仅允许修改豁免字段
     * 实例路径兜底：origin 为空（静态 Model::update 不装载原值）时不拦截，判定交给 Service 主闸
     */
    public static function onBeforeUpdate($model)
    {
        $pk = (new static)->getPk();
        $allow = static::$sysProtectAllowFields ?? [];
        $origin = $model->getOrigin();
        if (empty($origin) || empty($origin['is_sys'])) {
            return;
        }
        $changed = $model->getChangedData();
        foreach ($changed as $field => $value) {
            if ($field === $pk || in_array($field, $allow, true)) {
                continue;
            }
            $old = $origin[$field] ?? null;
            if ($value === $old) {
                continue;
            }
            // 空值宽容：新值/原值任一为空串或 null 且另一值为空串、null 或 0 时跳过
            if (in_array($value, ['', null], true) && in_array($old, ['', null, 0], true)) {
                continue;
            }
            throw new \Exception('系统记录不可修改字段：' . $field);
        }
    }
    //@gen:end onBeforeUpdate

    //@gen:block onBeforeDelete
    /**
     * is_sys 系统保护：系统内置记录禁止删除
     */
    public static function onBeforeDelete($model)
    {
        if (!empty($model->getData('is_sys'))) {
            throw new \Exception('系统记录不可删除');
        }
    }
    //@gen:end onBeforeDelete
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
        $ulidFields = ['menu_id'];
        foreach ($ulidFields as $field) {
            if (empty($model->getData($field))) {
                $model->setAttr($field, \base\Ulid::generate());
            }
        }
    }
    //@gen:end onBeforeInsert

    //@gen:block application    
    /**
    * belongsTo 关联 application  
    * 本表外键 app_id -> 主表主键 app_id  
    * @return \think\model\relation\BelongsTo
    */
    public function application()
    {
        return $this->belongsTo('\data\model\Application', 'app_id', 'app_id');
    }
    //@gen:end application
    //@gen:block field   
    /**
     * hasMany 关联 field  
     * 本表主键 menu_id -> 子表外键 menu_id  
     * @return \think\model\relation\HasMany
     */
    public function field()
    {
        return $this->hasMany('\data\model\Field', 'menu_id', 'menu_id');
    }
    //@gen:end field
    //@gen:block table    
    /**
    * belongsTo 关联 table  
    * 本表外键 table_id -> 主表主键 id  
    * @return \think\model\relation\BelongsTo
    */
    public function table()
    {
        return $this->belongsTo('\data\model\Table', 'table_id', 'id');
    }
    //@gen:end table
    //@gen:block action   
    /**
     * hasMany 关联 action  
     * 本表主键 menu_id -> 子表外键 menu_id  
     * @return \think\model\relation\HasMany
     */
    public function action()
    {
        return $this->hasMany('\data\model\Action', 'menu_id', 'menu_id');
    }
    //@gen:end action

    //@gen:block children
    /**
     * 自引用 hasMany：获取子节点列表（pid → menu_id）
     * @return \think\model\relation\HasMany
     */
    public function children()
    {
        return $this->hasMany(__CLASS__, 'pid', 'menu_id');
    }
    //@gen:end children
    //@gen:block parent    
    /**
     * 自引用 belongsTo：获取父节点（pid → menu_id）
     * @return \think\model\relation\BelongsTo
     */
    public function parent()
    {
        return $this->belongsTo(__CLASS__, 'pid', 'menu_id');
    }
    //@gen:end parent
    //@gen:keep customercodehere
    //二开保留区（keep）：重新生成不覆盖本块内容
    //@gen:end customercodehere
}
