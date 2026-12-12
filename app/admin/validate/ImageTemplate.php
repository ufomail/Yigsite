<?php
namespace app\admin\validate;

use think\Validate;

/**
 * ImageTemplate 验证器
 * 由代码生成器自动生成，字段规则可根据业务需求调整
 */
class ImageTemplate extends Validate
{
    /**
     * 验证规则
     */
    protected $rule = [
        
        'id' => 'max:32',
        'code' => 'require|max:255',
        'name' => 'require|max:255',
        'width' => 'number',
        'height' => 'number',
        'background' => 'max:255',
        'layout' => 'require|json',
        'used' => 'number',
        'create_time' => 'number',
        'update_time' => 'number',
        'delete_time' => 'number',
    ];

    /**
     * 验证提示信息
     */
    protected $message = [
        
        'id.max' => '编号最长32个字符',
        'code.require' => '模板标识不能为空',
        'code.max' => '模板标识最长255个字符',
        'name.require' => '模板名称不能为空',
        'name.max' => '模板名称最长255个字符',
        'background.max' => '背景色最长255个字符',
        'layout.require' => '版式图层不能为空',
        'layout.json' => '版式图层必须是合法 JSON',
    ];
    /**
     * 自定义验证：JSON 语法校验（TP think-validate 无内置 json 规则，
     * 裸 'json' 会被当正则永远失败，故定义此方法兜底；空串放行、非空须可解析）
     */
    public function json($value, $rule = '')
    {
        if ($value === '' || $value === null) {
            return true;
        }
        json_decode((string) $value);
        return json_last_error() === JSON_ERROR_NONE;
    }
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