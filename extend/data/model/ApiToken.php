<?php
// 整文件人工接管：本模型是手写产物（专用文档块 + ULID 主键钩子），生成器不得覆盖（--force 亦跳过）
//@gen:protected
namespace data\model;
//@gen:block useblock
use think\Model;
//@gen:end useblock

/**
 * API 令牌（第三方 client_credentials 令牌；**不软删**，吊销 = 置 revoked=1）
 * 物理表 cd_api_token（无 delete_time 列）
 * access_hash = sha256(JWT 原文)、refresh_hash = sha256(随机串)，唯一索引仅 access_hash（uq_api_token_access_hash，防同秒轮转哈希撞行），库里不存明文令牌
 *
 * @author guangtui
 */
class ApiToken extends Model
{
    // 主键字段名
    protected $pk = 'id';
    // 物理表名
    protected $name = 'api_token';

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
