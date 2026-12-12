<?php
namespace app\admin\validate\Picker;

use think\Validate;

/**
 * Image 验证器
 * 由代码生成器自动生成，字段规则可根据业务需求调整
 */
class Image extends Validate
{
    /**
     * 验证规则
     */
    protected $rule = [
        
        'id' => 'max:32',
        'filepath' => 'max:255',
        'file_name' => 'max:255',
        'file_size' => 'number',
        'create_time' => 'number',
        'file_type' => 'number',
        'hash' => 'max:255',
        'user_id' => 'max:255',
        'status' => 'number',
        'delete_time' => 'number',
        'file_source_path' => 'max:255',
        'app_dir' => 'max:255',
    ];

    /**
     * 验证提示信息
     */
    protected $message = [
        
        'id.max' => 'id最长32个字符',
        'filepath.max' => '图片最长255个字符',
        'file_name.max' => '原始文件名最长255个字符',
        'hash.max' => '文件hash值最长255个字符',
        'user_id.max' => '上传者最长255个字符',
        'file_source_path.max' => '原始存放路径最长255个字符',
        'app_dir.max' => '来源应用最长255个字符',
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