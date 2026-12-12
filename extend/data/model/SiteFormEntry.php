<?php
namespace data\model;
//@gen:block useblock
use think\Model;
use think\model\concern\SoftDelete;
//@gen:end useblock

/**
 * SiteFormEntry 数据层模型
 * 对应物理表：site_form_entry（主键：id）
 * 自动生成代码，修改请谨慎（重新生成会覆盖）
 */
class SiteFormEntry extends Model
{
    use SoftDelete;

    // 主键字段名
    protected $pk = 'id';
    // 物理表名
    protected $name = 'site_form_entry';
    // 软删除时间字段（SoftDelete trait 使用）
    protected $deleteTime = 'delete_time';

    //@gen:keep customercodehere
    use \data\model\traits\SiteOwned;
    //@gen:end customercodehere
}
