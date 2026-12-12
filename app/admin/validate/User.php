<?php
namespace app\admin\validate;

use think\Validate;

/**
 * User 验证器
 * 由代码生成器自动生成，字段规则可根据业务需求调整
 */
class User extends Validate
{
    /**
     * 验证规则
     */
    protected $rule = [
        
        'user_id' => 'max:26',
        'name' => 'max:250',
        'user' => 'max:250',
        'pwd' => 'max:250',
        'note' => 'max:250',
        'status' => 'number',
        'create_time' => 'number',
        'delete_time' => 'number',
        'pwd_reset' => 'number',
        'role_id' => 'max:255',
    ];

    /**
     * 验证提示信息
     */
    protected $message = [
        
        'user_id.max' => '编号最长26个字符',
        'name.max' => '真实姓名最长250个字符',
        'user.max' => '用户名最长250个字符',
        'pwd.max' => '密码最长250个字符',
        'note.max' => '备注最长250个字符',
        'role_id.max' => 'role_id最长255个字符',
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
        'edit' => [
            'user_id',
            'name',
            'user',
            'note',
            'status',
            'create_time',
            'delete_time',
            'role_id',
        ],
    ];
    
    //@gen:block customer_code_here
    //二开代码可以放这里 block 改为 keep
    //@gen:end customer_code_here
}