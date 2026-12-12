<?php
namespace data\model;
//@gen:block useblock
use think\Model;
use think\model\concern\SoftDelete;
//@gen:end useblock

/**
 * SitePage 数据层模型
 * 对应物理表：site_page（主键：id）
 * 自动生成代码，修改请谨慎（重新生成会覆盖）
 */
class SitePage extends Model
{
    use SoftDelete;

    // 主键字段名
    protected $pk = 'id';
    // 物理表名
    protected $name = 'site_page';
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
    //@gen:block siteBlock   
    /**
     * hasMany 关联 site_block  
     * 本表主键 id -> 子表外键 page_id  
     * @return \think\model\relation\HasMany
     */
    public function siteBlock()
    {
        return $this->hasMany('\data\model\SiteBlock', 'page_id', 'id');
    }
    //@gen:end siteBlock

    //@gen:keep customercodehere
    use \data\model\traits\SiteOwned;

    /**
     * 写入后归一「默认用途」唯一性（2026-12-03 三层继承）
     *
     * 同一个站点、同一个用途（site/channel/detail/page）只保留一页：把新页设为某用途时，
     * 自动把旧页的 `default_scope` 清空。这样「后台页面管理、站点接口、蓝图应用」三条写入
     * 链路都不用各写一遍去重（此前只有 API 做了，后台表单会留下两页同用途，解析时按排序取第一条）。
     *
     * 为什么放模型事件而不是控制器：`SitePageService::add/update` 已统一走 `Model::create()/update()`，
     * 事件是三处共用的收口点；`default_scope` 没变的保存（如编排面板只存 inherit_off）直接跳过。
     * 注意：查询构造器 `Model::where()->update()` 不触发模型事件，这里不会递归。
     *
     * @param SitePage $model 当前写入的模型（TP8 模型事件签名）
     * @return void
     */
    protected static function onAfterWrite($model): void
    {
        $changed = $model->getChangedData();
        if (!array_key_exists('default_scope', $changed)) {
            return;
        }
        $scope  = trim((string) $changed['default_scope']);
        $siteId = (int) ($model->site_id ?? 0);
        $pageId = (int) ($model->id ?? 0);
        if ($scope === '' || $siteId <= 0 || $pageId <= 0) {
            return;
        }

        self::where('site_id', $siteId)
            ->where('id', '<>', $pageId)
            ->where('default_scope', $scope)
            ->whereNull('delete_time')
            ->update(['default_scope' => '']);
    }
    //@gen:end customercodehere
}
