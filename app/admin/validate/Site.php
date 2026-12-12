<?php
namespace app\admin\validate;

use think\Validate;

/**
 * Site 验证器
 * 由代码生成器自动生成，字段规则可根据业务需求调整
 */
class Site extends Validate
{
    /**
     * 验证规则
     */
    protected $rule = [
        
        'id' => 'number',
        'name' => 'require|max:100',
        'code' => 'require|max:32',
        'domain' => 'max:150',
        'theme_code' => 'max:32',
        'layout_key' => 'max:32',
        'default_lang' => 'max:20',
        'logo' => 'max:255',
        'phone' => 'max:32',
        'email' => 'max:100',
        'address' => 'max:255',
        'icp' => 'max:64',
        'seo_title' => 'max:150',
        'seo_keywords' => 'max:255',
        'seo_description' => 'max:255',
        'status' => 'number',
        'sortid' => 'number',
        'create_time' => 'number',
        'update_time' => 'number',
        'delete_time' => 'number',
        'notify_webhook' => 'max:255',
        'notify_email' => 'max:255',
        'owner_id' => 'max:26',
        'extra' => 'json',
    ];

    /**
     * 验证提示信息
     */
    protected $message = [
        
        'name.require' => '站点名称不能为空',
        'name.max' => '站点名称最长100个字符',
        'code.require' => '站点标识不能为空',
        'code.max' => '站点标识最长32个字符',
        'domain.max' => '主域名最长150个字符',
        'theme_code.max' => '主题包最长32个字符',
        'layout_key.max' => '默认版式最长32个字符',
        'default_lang.max' => '默认语言最长20个字符',
        'logo.max' => 'Logo最长255个字符',
        'phone.max' => '联系电话最长32个字符',
        'email.max' => '邮箱最长100个字符',
        'address.max' => '地址最长255个字符',
        'icp.max' => '备案号最长64个字符',
        'seo_title.max' => 'SEO标题最长150个字符',
        'seo_keywords.max' => 'SEO关键词最长255个字符',
        'seo_description.max' => 'SEO描述最长255个字符',
        'notify_webhook.max' => '线索通知 Webhook最长255个字符',
        'notify_email.max' => '线索通知邮箱最长255个字符',
        'owner_id.max' => '站点负责人最长26个字符',
        'extra.json' => '扩展配置必须是合法 JSON',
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