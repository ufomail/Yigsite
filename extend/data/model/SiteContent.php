<?php
namespace data\model;
//@gen:block useblock
use think\Model;
use think\model\concern\SoftDelete;
//@gen:end useblock

/**
 * SiteContent 数据层模型
 * 对应物理表：site_content（主键：id）
 * 自动生成代码，修改请谨慎（重新生成会覆盖）
 */
class SiteContent extends Model
{
    use SoftDelete;

    // 主键字段名
    protected $pk = 'id';
    // 物理表名
    protected $name = 'site_content';
    // 软删除时间字段（SoftDelete trait 使用）
    protected $deleteTime = 'delete_time';


    //@gen:block site    
    /**
    * belongsTo 关联 site  
    * 本表外键 site_id -> 主表主键 id  
    * @return \think\model\relation\BelongsTo
    */
    public function site()
    {
        return $this->belongsTo('\data\model\Site', 'site_id', 'id');
    }
    //@gen:end site

    //@gen:keep customercodehere
    use \data\model\traits\SiteOwned;
    //@gen:end customercodehere
}
