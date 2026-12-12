<?php
namespace app\admin\validate;

use think\Validate;

/**
 * Role 验证器
 * 由代码生成器自动生成，字段规则可根据业务需求调整
 */
class Role extends Validate
{
    /**
     * 验证规则
     */
    protected $rule = [
        
        'role_id' => 'max:26',
        'name' => 'max:36',
        'status' => 'number',
        'pid' => 'max:26',
        'app_id' => 'max:26',
        'delete_time' => 'number',
        'is_sys' => 'number',
        'sortid' => 'number',
        'create_time' => 'number',
        'update_time' => 'number',
        'data_scope' => 'number',
    ];

    /**
     * 验证提示信息
     */
    protected $message = [
        
        'role_id.max' => '编号最长26个字符',
        'name.max' => '分组名称最长36个字符',
        'pid.max' => '所属父类最长26个字符',
        'app_id.max' => '应用ID最长26个字符',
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