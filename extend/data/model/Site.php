<?php
namespace data\model;
//@gen:block useblock
use think\Model;
use think\model\concern\SoftDelete;
//@gen:end useblock

/**
 * Site 数据层模型
 * 对应物理表：site（主键：id）
 * 自动生成代码，修改请谨慎（重新生成会覆盖）
 */
class Site extends Model
{
    use SoftDelete;

    // 主键字段名
    protected $pk = 'id';
    // 物理表名
    protected $name = 'site';
    // 软删除时间字段（SoftDelete trait 使用）
    protected $deleteTime = 'delete_time';


    //@gen:block sitePage   
    /**
     * hasMany 关联 site_page  
     * 本表主键 id -> 子表外键 site_id  
     * @return \think\model\relation\HasMany
     */
    public function sitePage()
    {
        return $this->hasMany('\data\model\SitePage', 'site_id', 'id');
    }
    //@gen:end sitePage
    //@gen:block siteBlock   
    /**
     * hasMany 关联 site_block  
     * 本表主键 id -> 子表外键 site_id  
     * @return \think\model\relation\HasMany
     */
    public function siteBlock()
    {
        return $this->hasMany('\data\model\SiteBlock', 'site_id', 'id');
    }
    //@gen:end siteBlock
    //@gen:block siteContent   
    /**
     * hasMany 关联 site_content  
     * 本表主键 id -> 子表外键 site_id  
     * @return \think\model\relation\HasMany
     */
    public function siteContent()
    {
        return $this->hasMany('\data\model\SiteContent', 'site_id', 'id');
    }
    //@gen:end siteContent
    //@gen:block siteDomain   
    /**
     * hasMany 关联 site_domain  
     * 本表主键 id -> 子表外键 site_id  
     * @return \think\model\relation\HasMany
     */
    public function siteDomain()
    {
        return $this->hasMany('\data\model\SiteDomain', 'site_id', 'id');
    }
    //@gen:end siteDomain

    //@gen:keep customercodehere
    use \data\model\traits\SiteOwned;
    //@gen:end customercodehere
}
