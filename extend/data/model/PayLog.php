<?php
// 整文件人工接管：本模型是手写产物（专用文档块 + ULID 主键钩子），生成器不得覆盖（--force 亦跳过）
//@gen:protected
namespace data\model;
//@gen:block useblock
use think\Model;
//@gen:end useblock

/**
 * 支付流水（**只增不删**：无 delete_time/update_time，不挂 SoftDelete，流水永不改写）
 * 物理表 cd_pay_log
 * digest = 回调体 sha256 摘要（截断落库），**禁落凭据/敏感原文**（同 cd_integration_log 红线）
 *
 * @author guangtui
 */
class PayLog extends Model
{
    // 主键字段名
    protected $pk = 'id';
    // 物理表名
    protected $name = 'pay_log';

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
