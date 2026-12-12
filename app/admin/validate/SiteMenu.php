<?php
namespace app\admin\validate;

use think\Validate;

/**
 * SiteMenu 验证器
 * 由代码生成器自动生成，字段规则可根据业务需求调整
 */
class SiteMenu extends Validate
{
    /**
     * 验证规则
     */
    protected $rule = [
        
        'id' => 'number',
        'site_id' => 'require|number',
        'parent_id' => 'number',
        'title' => 'require|max:50',
        'url' => 'require|max:255',
        'target' => 'max:10',
        'position' => 'max:20',
        'sortid' => 'number',
        'status' => 'number',
        'create_time' => 'number',
        'update_time' => 'number',
        'delete_time' => 'number',
    ];

    /**
     * 验证提示信息
     */
    protected $message = [
        
        'site_id.require' => '站点不能为空',
        'title.require' => '名称不能为空',
        'title.max' => '名称最长50个字符',
        'url.require' => '链接不能为空',
        'url.max' => '链接最长255个字符',
        'target.max' => '打开方式最长10个字符',
        'position.max' => '位置最长20个字符',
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