<?php
namespace app\admin\validate;

use think\Validate;

/**
 * SiteBlock 验证器
 * 由代码生成器自动生成，字段规则可根据业务需求调整
 */
class SiteBlock extends Validate
{
    /**
     * 验证规则
     */
    protected $rule = [
        
        'id' => 'number',
        'site_id' => 'require|number',
        'page_id' => 'require|number',
        'parent_id' => 'number',
        'region' => 'require|max:20',
        'node_type' => 'require|max:10',
        'layout_type' => 'max:20',
        'block_type' => 'require|max:30',
        'block_key' => 'require|max:64',
        'title' => 'max:100',
        'config' => 'json',
        'sortid' => 'number',
        'status' => 'number',
        'delete_time' => 'number',
    ];

    /**
     * 验证提示信息
     */
    protected $message = [
        
        'site_id.require' => '站点不能为空',
        'page_id.require' => '页面不能为空',
        'region.require' => '区域不能为空',
        'region.max' => '区域最长20个字符',
        'node_type.require' => '节点类型不能为空',
        'node_type.max' => '节点类型最长10个字符',
        'layout_type.max' => '布局类型最长20个字符',
        'block_type.require' => '区块类型不能为空',
        'block_type.max' => '区块类型最长30个字符',
        'block_key.require' => '节点标识不能为空',
        'block_key.max' => '节点标识最长64个字符',
        'title.max' => '标题最长100个字符',
        'config.json' => '参数必须是合法 JSON',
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