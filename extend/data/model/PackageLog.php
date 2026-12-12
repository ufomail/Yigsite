<?php
namespace data\model;
//@gen:block useblock
use think\Model;
use think\model\concern\SoftDelete;
//@gen:end useblock

/**
 * PackageLog 数据层模型
 * 对应物理表：package_log（主键：id）
 * 自动生成代码，修改请谨慎（重新生成会覆盖）
 */
class PackageLog extends Model
{
    use SoftDelete;

    // 主键字段名
    protected $pk = 'id';
    // 物理表名
    protected $name = 'package_log';
    // 软删除时间字段（SoftDelete trait 使用）
    protected $deleteTime = 'delete_time';

    //@gen:keep customercodehere
    //二开保留区（keep）：重新生成不覆盖本块内容
    //@gen:end customercodehere
}
