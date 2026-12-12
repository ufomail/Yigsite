<?php
namespace data\model;
//@gen:block useblock
use think\Model;
use think\model\concern\SoftDelete;
//@gen:end useblock

/**
 * SiteBlockPlacement 数据层模型
 * 对应物理表：site_block_placement（主键：id）
 * 自动生成代码，修改请谨慎（重新生成会覆盖）
 */
class SiteBlockPlacement extends Model
{
    use SoftDelete;

    // 主键字段名
    protected $pk = 'id';
    // 物理表名
    protected $name = 'site_block_placement';
    // 软删除时间字段（SoftDelete trait 使用）
    protected $deleteTime = 'delete_time';


    //@gen:block children
    /**
     * 自引用 hasMany：获取子节点列表（parent_id → id）
     * @return \think\model\relation\HasMany
     */
    public function children()
    {
        return $this->hasMany(__CLASS__, 'parent_id', 'id');
    }
    //@gen:end children
    //@gen:block parent    
    /**
     * 自引用 belongsTo：获取父节点（parent_id → id）
     * @return \think\model\relation\BelongsTo
     */
    public function parent()
    {
        return $this->belongsTo(__CLASS__, 'parent_id', 'id');
    }
    //@gen:end parent
    //@gen:keep customercodehere
    //二开保留区（keep）：重新生成不覆盖本块内容
    //@gen:end customercodehere
}
