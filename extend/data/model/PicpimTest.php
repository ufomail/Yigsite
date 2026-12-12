<?php
namespace data\model;
//@gen:block useblock
use think\Model;
//@gen:end useblock

/**
 * PicpimTest 数据层模型
 * 对应物理表：test（主键：test_id）
 * 自动生成代码，修改请谨慎（重新生成会覆盖）
 */
class PicpimTest extends Model
{
    // 主键字段名
    protected $pk = 'test_id';
    // 物理表名
    protected $name = 'test';
    // 本表未定义 delete_time 列（非软删表）：不引 SoftDelete trait，查询不加软删条件

    protected $connection = 'picpim';

    //@gen:keep customercodehere
    //二开保留区（keep）：重新生成不覆盖本块内容
    //@gen:end customercodehere
}
