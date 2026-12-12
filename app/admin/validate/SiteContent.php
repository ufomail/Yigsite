<?php
namespace app\admin\validate;

use think\Validate;

/**
 * SiteContent 验证器
 * 由代码生成器自动生成，字段规则可根据业务需求调整
 */
class SiteContent extends Validate
{
    /**
     * 验证规则
     */
    protected $rule = [
        
        'id' => 'number',
        'rating' => 'number',
        'client' => 'max:100',
        'result' => 'max:100',
        'source' => 'max:100',
        'author' => 'max:50',
        'category_id' => 'number',
        'site_id' => 'require|number',
        'type' => 'number',
        'title' => 'require|max:150',
        'slug' => 'require|max:100',
        'category' => 'max:50',
        'cover' => 'max:255',
        'summary' => 'max:255',
        'status' => 'number',
        'sortid' => 'number',
        'create_time' => 'number',
        'update_time' => 'number',
        'delete_time' => 'number',
        'attachment' => 'max:255',
    ];

    /**
     * 验证提示信息
     */
    protected $message = [
        
        'client.max' => '客户名称最长100个字符',
        'result.max' => '核心成果最长100个字符',
        'source.max' => '来源最长100个字符',
        'author.max' => '作者最长50个字符',
        'site_id.require' => '站点不能为空',
        'title.require' => '标题不能为空',
        'title.max' => '标题最长150个字符',
        'slug.require' => '路径标识不能为空',
        'slug.max' => '路径标识最长100个字符',
        'category.max' => '分类最长50个字符',
        'cover.max' => '封面最长255个字符',
        'summary.max' => '摘要最长255个字符',
        'attachment.max' => '附件最长255个字符',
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