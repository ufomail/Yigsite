<?php
// 整文件人工接管：本模型是手写产物（专用文档块 + ULID 主键钩子），生成器不得覆盖（--force 亦跳过）
//@gen:protected
namespace data\model;
//@gen:block useblock
use think\Model;
use think\model\concern\SoftDelete;
//@gen:end useblock

/**
 * API 客户端（第三方接入方；软删随项目惯例）
 * 物理表 cd_api_client；client_secret_hash 仅存 pwd_make bcrypt，明文创建时回显一次
 *
 * @author guangtui
 */
class ApiClient extends Model
{
    use SoftDelete;

    // 主键字段名
    protected $pk = 'id';
    // 物理表名
    protected $name = 'api_client';
    // 软删除时间字段（SoftDelete trait 使用）
    protected $deleteTime = 'delete_time';

    protected $connection = 'mysql';

    //@gen:block onBeforeInsert
    /**
     * ULID 主键自动生成（cd_table.pk_type=ulid：无 AUTO_INCREMENT，insert 前必须写好）
     * 口径与 ApprovalConnection::onBeforeInsert 同源；已显式赋值时尊重原值
     */
    public static function onBeforeInsert($model)
    {
        if (empty($model->getData('id'))) {
            $model->setAttr('id', \base\Ulid::generate());
        }
    }
    //@gen:end onBeforeInsert

    //@gen:keep customercodehere
    //二开保留区（keep）：重新生成不覆盖本块内容
    //@gen:end customercodehere
}
