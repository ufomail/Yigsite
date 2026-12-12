<?php
namespace app\admin\validate;

use think\Validate;

/**
 * SiteFormEntry 验证器
 * 由代码生成器自动生成，字段规则可根据业务需求调整
 */
class SiteFormEntry extends Validate
{
    /**
     * 验证规则
     */
    protected $rule = [
        
        'id' => 'number',
        'site_id' => 'require|number',
        'form_key' => 'max:32',
        'name' => 'max:50',
        'phone' => 'max:32',
        'email' => 'max:100',
        'status' => 'number',
        'create_time' => 'number',
        'delete_time' => 'number',
        'source_url' => 'max:255',
        'referrer' => 'max:255',
        'utm_source' => 'max:100',
        'utm_medium' => 'max:100',
        'utm_campaign' => 'max:150',
        'ip' => 'max:45',
        'owner_id' => 'max:26',
    ];

    /**
     * 验证提示信息
     */
    protected $message = [
        
        'site_id.require' => '站点不能为空',
        'form_key.max' => '表单来源最长32个字符',
        'name.max' => '姓名最长50个字符',
        'phone.max' => '联系电话最长32个字符',
        'email.max' => '邮箱最长100个字符',
        'source_url.max' => '来源页面最长255个字符',
        'referrer.max' => '来源站点最长255个字符',
        'utm_source.max' => 'UTM 来源最长100个字符',
        'utm_medium.max' => 'UTM 媒介最长100个字符',
        'utm_campaign.max' => 'UTM 活动最长150个字符',
        'ip.max' => '来源 IP最长45个字符',
        'owner_id.max' => '跟进人最长26个字符',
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