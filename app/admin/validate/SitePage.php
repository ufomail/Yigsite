<?php
namespace app\admin\validate;

use think\Validate;

/**
 * SitePage 验证器
 * 由代码生成器自动生成，字段规则可根据业务需求调整
 */
class SitePage extends Validate
{
    /**
     * 验证规则
     */
    protected $rule = [
        
        'id' => 'number',
        'site_id' => 'require|number',
        'title' => 'require|max:100',
        'slug' => 'require|max:100',
        'layout_key' => 'max:32',
        'is_home' => 'number',
        'status' => 'number',
        'sortid' => 'number',
        'seo_title' => 'max:150',
        'seo_keywords' => 'max:255',
        'seo_description' => 'max:255',
        'create_time' => 'number',
        'update_time' => 'number',
        'delete_time' => 'number',
        'default_scope' => 'max:255',
    ];

    /**
     * 验证提示信息
     */
    protected $message = [
        
        'site_id.require' => '站点不能为空',
        'title.require' => '页面标题不能为空',
        'title.max' => '页面标题最长100个字符',
        'slug.require' => '路径标识不能为空',
        'slug.max' => '路径标识最长100个字符',
        'layout_key.max' => '版式最长32个字符',
        'seo_title.max' => 'SEO标题最长150个字符',
        'seo_keywords.max' => 'SEO关键词最长255个字符',
        'seo_description.max' => 'SEO描述最长255个字符',
        'default_scope.max' => '默认用途最长255个字符',
    ];
    /**
     * 验证场景
     *
     * edit 为**校验字段白名单**：`sysfield.edit_optional`（如密码框「编辑留空=不修改」）的字段
     * 由生成器在此排除。注意 TP 的 `$scene` 为空数组时**不是**"不校验"而是**全量校验**
     * （`getScene()` 把 only 设为 []，check 里 `!empty($this->only)` 为假），故必须显式列出白名单
     * 才能真正跳过这些字段的 require（2026-09-15）。
     */
    protected $scene = [
        'add'  => [],
        'edit' => [],
    ];
    
    //@gen:block customer_code_here
    //二开代码可以放这里 block 改为 keep
    //@gen:end customer_code_here
}