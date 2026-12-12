<?php
namespace data\model;
//@gen:block useblock
use think\Model;
use think\model\concern\SoftDelete;
//@gen:end useblock

/**
 * SiteBlock 数据层模型
 * 对应物理表：site_block（主键：id）
 * 自动生成代码，修改请谨慎（重新生成会覆盖）
 */
class SiteBlock extends Model
{
    use SoftDelete;

    // 主键字段名
    protected $pk = 'id';
    // 物理表名
    protected $name = 'site_block';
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
    //@gen:block sitePage    
    /**
    * belongsTo 关联 site_page  
    * 本表外键 page_id -> 主表主键 id  
    * @return \think\model\relation\BelongsTo
    */
    public function sitePage()
    {
        return $this->belongsTo('\data\model\SitePage', 'page_id', 'id');
    }
    //@gen:end sitePage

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
    use \data\model\traits\SiteOwned;

    /**
     * 物理删除后清理放置记录（2026-12-11 补）
     *
     * 为什么必须补：`cd_site_block_placement` 没在元数据里声明成子表关系，生成器
     * `forceDelete()` 的级联段够不到它 ⇒ 彻底删除区块后放置行**永久残留**。
     * 实测：一台开发库静默累积 **23 条孤儿放置**（22 条来自同一次删页面：
     * block_id 1663~1707 / page_id=377），直到把站点模块 18 组引用补进
     * `tools/check-orphan-refs.php`（24 组 → 42 组）才被抓到。
     *
     * 为什么放 Model 事件而不是 `Service::forceDelete()`：
     *   ① 覆盖所有删除路径 —— 不只 Service，任何 `$model->force()->delete()` 都清得掉；
     *   ② 放在 `@gen:keep` 区，`gen data --force` 重新生成**不会冲掉**本段
     *      （写进 Service 的 `@gen:block forceDelete` 就会被冲掉）。
     *
     * 只清「物理删除」：软删时行仍在库（`delete_time` 非空），**放置必须保留**，
     * 否则回收站还原出来的区块会丢掉所有位置。判据用"行是否还在库中"，
     * 不依赖调用方走的是 `destroy()` 还是 `force()->delete()`。
     *
     * ⚠️ 清理必须「取出实例 → `force()->delete()`」：放置模型是**软删模型**，
     * `SiteBlockPlacement::where(...)->delete()` 生成的 SQL 是**空串**、删 0 行（静默失败，
     * 详见易错点知识库 §63）；`destroy(闭包)` 则只做软删。二者都不满足"真删"。
     *
     * @param \think\Model $model 刚被删除的模型实例
     */
    public static function onAfterDelete($model)
    {
        // 软删：行仍在库 → 保留放置，还原时原位恢复
        if ((new self())->withTrashed()->where('id', $model->id)->count() > 0) {
            return;
        }
        // 物理删除：区块不可恢复，连同放置记录一起真删
        $placements = \data\model\SiteBlockPlacement::where('block_id', $model->id)->select();
        foreach ($placements as $placement) {
            $placement->force()->delete();
        }
    }
    //@gen:end customercodehere
}
