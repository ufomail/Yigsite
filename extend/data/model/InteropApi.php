<?php
namespace data\model;
//@gen:block useblock
use think\Model;
use think\model\concern\SoftDelete;
//@gen:end useblock

/**
 * InteropApi 数据层模型
 * 对应物理表：interop_api（主键：id）
 * 自动生成代码，修改请谨慎（重新生成会覆盖）
 */
class InteropApi extends Model
{
    use SoftDelete;

    // 主键字段名
    protected $pk = 'id';
    // 物理表名
    protected $name = 'interop_api';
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
        $ulidFields = ['id'];
        // ⚠ 必须用**无参** getData() 取整个数组再判键：`getData($field)` 在字段不存在时会抛
        //   `InvalidArgumentException: property not exists`（think-orm 3.x / 4.x 均如此），
        //   而新建场景里主键/ULID 列本就还没进 data → ULID 表插入直接失败（2026-11-26 实测修复）。
        $present = $model->getData();
        foreach ($ulidFields as $field) {
            if (empty($present[$field])) {
                $model->setAttr($field, \base\Ulid::generate());
            }
        }
    }
    //@gen:end onBeforeInsert

    //@gen:block interopConnection    
    /**
    * belongsTo 关联 interop_connection  
    * 本表外键 connection_id -> 主表主键 id  
    * @return \think\model\relation\BelongsTo
    */
    public function interopConnection()
    {
        return $this->belongsTo('\data\model\InteropConnection', 'connection_id', 'id');
    }
    //@gen:end interopConnection
    //@gen:block interopAuth    
    /**
    * belongsTo 关联 interop_auth  
    * 本表外键 auth_id -> 主表主键 id  
    * @return \think\model\relation\BelongsTo
    */
    public function interopAuth()
    {
        return $this->belongsTo('\data\model\InteropAuth', 'auth_id', 'id');
    }
    //@gen:end interopAuth
    //@gen:block interopSigner    
    /**
    * belongsTo 关联 interop_signer  
    * 本表外键 signer_id -> 主表主键 id  
    * @return \think\model\relation\BelongsTo
    */
    public function interopSigner()
    {
        return $this->belongsTo('\data\model\InteropSigner', 'signer_id', 'id');
    }
    //@gen:end interopSigner
    //@gen:block interopMapping    
    /**
    * belongsTo 关联 interop_mapping  
    * 本表外键 mapping_id -> 主表主键 id  
    * @return \think\model\relation\BelongsTo
    */
    public function interopMapping()
    {
        return $this->belongsTo('\data\model\InteropMapping', 'mapping_id', 'id');
    }
    //@gen:end interopMapping

    //@gen:keep customercodehere
    //二开保留区（keep）：重新生成不覆盖本块内容
    //@gen:end customercodehere
}
