<?php
namespace app\admin\validate;

use think\Validate;

/**
 * SiteCss 验证器
 * 由代码生成器自动生成，字段规则可根据业务需求调整
 */
class SiteCss extends Validate
{
    /**
     * 验证规则
     */
    protected $rule = [
        
        'id' => 'number',
        'site_id' => 'require|number',
        'title' => 'require|max:100',
        'content' => 'require',
        'page_slug' => 'max:100',
        'status' => 'number',
        'block_key' => 'max:64',
        'sortid' => 'number',
        'create_time' => 'number',
        'update_time' => 'number',
        'delete_time' => 'number',
    ];

    /**
     * 验证提示信息
     */
    protected $message = [
        
        'site_id.require' => '站点不能为空',
        'title.require' => '样式名称不能为空',
        'title.max' => '样式名称最长100个字符',
        'content.require' => '样式代码不能为空',
        'page_slug.max' => '页面标识最长100个字符',
        'block_key.max' => '区块标识最长64个字符',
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