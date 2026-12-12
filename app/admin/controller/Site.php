<?php  
namespace app\admin\controller;

//@gen:block useblock
use think\response\View;
use think\response\Json;
use think\response\Redirect;
use app\admin\service\SiteService;
//@gen:end useblock

/**
 * 站点管理
 * 
 * 
 */
class Site extends Admin
{
    //@gen:block index
    /**
     * 列表
     */
    public function index(): View|Json
    {
        // 非 AJAX 请求：展示列表视图
        if (!$this->request->isAjax()) {
            return view('index');
        }
        // 组装查询参数：分页、排序、搜索条件
        $params = [
            'page'  => input('post.page', 1, 'intval'),
            'limit' => input('post.limit', 20, 'intval'),
            'order' => input('post.sort') && input('post.order')
                ? input('post.sort') . ' ' . input('post.order')
                : 'sortid asc,id desc',
        ];
        
        
        if (input('post.name')) {
            $params['where'][] = ['name', 'like', '%' . input('post.name') . '%'];
        }
        if (input('post.code')) {
            $params['where'][] = ['code', 'like', '%' . input('post.code') . '%'];
        }
        if (input('post.f_keyword') !== '' && input('post.f_keyword') !== null) {
            $kw = addslashes((string) input('post.f_keyword'));
            $params['where'][] = raw("(name LIKE '%{$kw}%' OR code LIKE '%{$kw}%')");
        }
        if (input('post.owner_id') !== '' && input('post.owner_id') !== null) {
            $params['where']['owner_id'] = input('post.owner_id');
        }
        
                // 行级数据权限（归属列 owner_id）：按当前用户角色的 data_scope 过滤（超管/未登录不限，
        // 见 app/common.php::data_scope_where；范围在运行期判定，改角色即时生效）
        $scopeWhere = data_scope_where('owner_id');
        if ($scopeWhere !== null) {
            $params['where'][] = $scopeWhere;
        }

        // 调用服务层查询列表数据
        $data = SiteService::indexList($params);
        return json(['code' => 0, 'msg' => '', 'count' => $data['total'], 'data' => $data['rows']]);
    }
    //@gen:end index 

    //@gen:block add
    /**
        * 添加
        */
    public function add(): View|Json
    {
        // 非 POST 请求：展示新增表单
        if (!$this->request->isPost()) {
            $this->view->assign('info', [
    'id' => '',
    'name' => '',
    'code' => '',
    'domain' => '',
    'theme_code' => 'default',
    'layout_key' => 'default',
    'default_lang' => 'zh-cn',
    'logo' => '',
    'phone' => '',
    'email' => '',
    'address' => '',
    'icp' => '',
    'seo_title' => '',
    'seo_keywords' => '',
    'seo_description' => '',
    'status' => 1,
    'sortid' => 0,
    'create_time' => '',
    'update_time' => '',
    'delete_time' => '',
    'notify_webhook' => '',
    'notify_email' => '',
    'owner_id' => '',
    'expire_at' => '',
    'extra' => '',
]);
            // 图片显示模板（2026-12-08）：站点级默认，空 = 原图直出
            $this->view->assign('image_templates', $this->imageTemplateOptions());
            $this->view->assign('image_template', '');
            // 自动翻译（2026-12-08）：默认不启用
            $this->view->assign('translate_cfg', $this->translateDefaults());
            $this->view->assign('translate_locales', $this->translateLocaleOptions());
            return view('add');
        }
        // POST 请求：接收表单数据，过滤只保留已定义字段
        $data = array_intersect_key(input('post.'), array_flip([ 'name','code','theme_code','layout_key','default_lang','logo','phone','email','address','icp','seo_title','seo_keywords','seo_description','status','sortid','notify_webhook','notify_email','owner_id','expire_at','extra' ]));
        // 站点名称（name）为 普通文本（文本框）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('name', $data)) {
            $data['name'] = html_out((string) $data['name']);
        }

        // 站点标识（code）为 普通文本（文本框）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('code', $data)) {
            $data['code'] = html_out((string) $data['code']);
        }

        // 联系电话（phone）为 普通文本（文本框）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('phone', $data)) {
            $data['phone'] = html_out((string) $data['phone']);
        }

        // 邮箱（email）为 普通文本（文本框）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('email', $data)) {
            $data['email'] = html_out((string) $data['email']);
        }

        // 地址（address）为 普通文本（文本框）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('address', $data)) {
            $data['address'] = html_out((string) $data['address']);
        }

        // 备案号（icp）为 普通文本（文本框）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('icp', $data)) {
            $data['icp'] = html_out((string) $data['icp']);
        }

        // SEO标题（seo_title）为 普通文本（文本框）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('seo_title', $data)) {
            $data['seo_title'] = html_out((string) $data['seo_title']);
        }

        // SEO关键词（seo_keywords）为 普通文本（文本框）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('seo_keywords', $data)) {
            $data['seo_keywords'] = html_out((string) $data['seo_keywords']);
        }

        // SEO描述（seo_description）为 长文本（文本域）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('seo_description', $data)) {
            $data['seo_description'] = html_out((string) $data['seo_description']);
        }

        // 线索通知 Webhook（notify_webhook）为 普通文本（文本框）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('notify_webhook', $data)) {
            $data['notify_webhook'] = html_out((string) $data['notify_webhook']);
        }

        // 线索通知邮箱（notify_email）为 普通文本（文本框）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('notify_email', $data)) {
            $data['notify_email'] = html_out((string) $data['notify_email']);
        }

        // 扩展配置（extra）为 JSON 原文（JSON 编辑器）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('extra', $data)) {
            $data['extra'] = html_out((string) $data['extra']);
        }
        // 图片显示模板（2026-12-08）：下拉值并进 extra JSON（仅当表单带了这个控件）
        $data = $this->mergeImageTemplateIntoExtra($data);
        // 自动翻译（2026-12-08）：开关与语言配置并进 extra JSON
        $data = $this->mergeTranslateIntoExtra($data);
        // 验证器校验
        validate(\app\admin\validate\Site::class)->scene('add')->check($data);
        // 唯一性兜底：后端再次校验唯一字段（与前端 remote/checkUnique 语义一致：排除软删记录），
        // 防止绕过前端校验直接提交重复数据
        $uniqueFields = ['code'];
        foreach ($uniqueFields as $uf) {
            if (!isset($data[$uf]) || trim((string) $data[$uf]) === '') {
                continue;
            }
            $exists = \think\facade\Db::name('site')
                ->where($uf, trim((string) $data[$uf]))
                ->whereNull('delete_time')
                ->find();
            if ($exists) {
                return json(['status' => '01', 'msg' => '该字段值已存在，请更换']);
            }
        }
        // 调用服务层执行数据写入
        // 主键原生类型透传（2026-09-24）：**不得 `(int)`** —— ULID 主键会被截成 1，
        // 回执与 type27 集成同步（push 用 $pkId）都会拿到错误主键
        $pkId = SiteService::add($data);
        return $this->addResponse($pkId, $data);
    }
    //@gen:end add

    //@gen:block addResponse
    /**
     * 新增成功后的响应（**方法级二开钩子**，2026-09-19 引入）
     *
     * 为什么必须放在这里（而不是 add() 方法体内）：
     * `GenBlockMarker::extract()` **不处理嵌套** —— 扫到外层 `//@gen:block {方法}` 就跳到
     * 它的 `//@gen:end`，方法体内部的 `//@gen:keep` 永远提取不到 → 重生成必丢
     * （2026-09-19 实测：菜单管理控制器的「同表多菜单软提示」就是这样被 --force 砍掉的）。
     * 故把「可定制的成功响应」提升为**独立方法**：需要定制的菜单在类尾用
     * `//@gen:keep addResponse` 提供自己的实现，merge 会用 keep 版替换本 block 版。
     *
     * @param $pkId 新增记录主键（Service::add 的返回值）
     * @param array $data 已过滤并校验通过的表单数据（定制响应可据此拼文案）
     */
    protected function addResponse($pkId, array $data): View|Json
    {
        return json(['status' => '00', 'msg' => ui_lang('ui_msg_add_success', '添加成功')]);
    }
    //@gen:end addResponse


    //@gen:block update
    /**
        * 修改
        */
    public function update(): View|Json
    {
        // 行级数据权限（写 / 单条读侧，与列表同源）：用与列表**完全相同**的条件定位目标行，
        // 命中不到即拒绝 —— 不区分"不存在"与"不属于你"，避免被用来探测他人数据。
        // 判据来源 cd_table.data_scope_field；超管/未登录/全部范围不限（app/common.php::data_scope_where）。
        if (!$this->dataScopeAllowed((string) ($this->request->param('ids') ?: $this->request->param('id')))) {
            return json(['status' => '01', 'msg' => ui_lang('ui_msg_record_forbidden', '记录不存在或无权操作')]);
        }

        // 非 POST 请求：展示编辑表单，回填已有数据
        if (!$this->request->isPost()) {
            // 主键归一为 int：request->get() 返回 string，而数据层 info($id) 是强类型参数，
            // 非法/非数字 id 会直接抛 TypeError → 整页 500（2026-09-15 layadmin 实测）。
            // 归一后非法值变 0（假值），走下方兜底空数组，页面正常渲染空表单。
            $id = trim((string) $this->request->get('id'));   // 主键原生类型透传（ULID 不得 (int) 截断）
            // 先兜底空字段数组（与新增表单同构）：无 id 直达编辑页时，
            // 保证视图中 {if} 条件、默认值等对 $info 的引用不报未定义变量
            $this->view->assign('info', [
    'id' => '',
    'name' => '',
    'code' => '',
    'domain' => '',
    'theme_code' => 'default',
    'layout_key' => 'default',
    'default_lang' => 'zh-cn',
    'logo' => '',
    'phone' => '',
    'email' => '',
    'address' => '',
    'icp' => '',
    'seo_title' => '',
    'seo_keywords' => '',
    'seo_description' => '',
    'status' => 1,
    'sortid' => 0,
    'create_time' => '',
    'update_time' => '',
    'delete_time' => '',
    'notify_webhook' => '',
    'notify_email' => '',
    'owner_id' => '',
    'expire_at' => '',
    'extra' => '',
]);
            // 有 id 且记录存在时以数据库回填覆盖兜底值（TP assign 同键后者生效）；
            // info() 对无效 id/已软删返回 null → 跳过覆盖保持兜底，避免视图对 null 数组偏移报错
            $extraRaw = '';
            if ($id) {
                $info = SiteService::info($id);
                if ($info !== null) {
                    $this->view->assign('info', $info);
                    $extraRaw = (string) ($info['extra'] ?? '');
                }
            }
            // 图片显示模板（2026-12-08）：选项 + 当前值（存在 extra.image_template）
            $this->view->assign('image_templates', $this->imageTemplateOptions());
            $extraCfg = $extraRaw === '' ? [] : json_decode($extraRaw, true);
            $this->view->assign(
                'image_template',
                is_array($extraCfg) ? trim((string) ($extraCfg['image_template'] ?? '')) : ''
            );
            // 自动翻译（2026-12-08）：选项 + 当前配置（存在 extra.translate）
            $this->view->assign('translate_locales', $this->translateLocaleOptions());
            $this->view->assign('translate_cfg', array_merge(
                $this->translateDefaults(),
                (is_array($extraCfg) && is_array($extraCfg['translate'] ?? null)) ? $extraCfg['translate'] : []
            ));
            return view('update');
        }
        // POST 请求：接收表单数据，将通用 id（行内编辑）或真实主键名 id（表单 hidden）映射为真实主键，过滤只保留已定义字段
        $data = input('post.');
        $pk = $data['id'] ?? $data['id'] ?? 0;
        unset($data['id']);
        $data['id'] = $pk;
        // 白名单过滤：只保留已定义的 POST 可提交字段（声明为独立数组再展开，
        // 无 is_post=1 字段时白名单仅剩主键，避免生成 `[, 'pk']` 空数组元素语法错误）
        $postFields = [ 'name','code','theme_code','layout_key','default_lang','logo','phone','email','address','icp','seo_title','seo_keywords','seo_description','status','sortid','notify_webhook','notify_email','owner_id','expire_at','extra' ];
        $data = array_intersect_key($data, array_flip([...$postFields, 'id']));
        // 站点名称（name）为 普通文本（文本框）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('name', $data)) {
            $data['name'] = html_out((string) $data['name']);
        }

        // 站点标识（code）为 普通文本（文本框）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('code', $data)) {
            $data['code'] = html_out((string) $data['code']);
        }

        // 联系电话（phone）为 普通文本（文本框）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('phone', $data)) {
            $data['phone'] = html_out((string) $data['phone']);
        }

        // 邮箱（email）为 普通文本（文本框）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('email', $data)) {
            $data['email'] = html_out((string) $data['email']);
        }

        // 地址（address）为 普通文本（文本框）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('address', $data)) {
            $data['address'] = html_out((string) $data['address']);
        }

        // 备案号（icp）为 普通文本（文本框）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('icp', $data)) {
            $data['icp'] = html_out((string) $data['icp']);
        }

        // SEO标题（seo_title）为 普通文本（文本框）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('seo_title', $data)) {
            $data['seo_title'] = html_out((string) $data['seo_title']);
        }

        // SEO关键词（seo_keywords）为 普通文本（文本框）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('seo_keywords', $data)) {
            $data['seo_keywords'] = html_out((string) $data['seo_keywords']);
        }

        // SEO描述（seo_description）为 长文本（文本域）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('seo_description', $data)) {
            $data['seo_description'] = html_out((string) $data['seo_description']);
        }

        // 线索通知 Webhook（notify_webhook）为 普通文本（文本框）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('notify_webhook', $data)) {
            $data['notify_webhook'] = html_out((string) $data['notify_webhook']);
        }

        // 线索通知邮箱（notify_email）为 普通文本（文本框）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('notify_email', $data)) {
            $data['notify_email'] = html_out((string) $data['notify_email']);
        }

        // 扩展配置（extra）为 JSON 原文（JSON 编辑器）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('extra', $data)) {
            $data['extra'] = html_out((string) $data['extra']);
        }
        // 图片显示模板（2026-12-08）：下拉值并进 extra JSON（仅当表单带了这个控件）
        $data = $this->mergeImageTemplateIntoExtra($data);
        // 自动翻译（2026-12-08）：开关与语言配置并进 extra JSON
        $data = $this->mergeTranslateIntoExtra($data);
        // 验证器校验
        validate(\app\admin\validate\Site::class)->scene('edit')->check($data);
        // 唯一性兜底：后端再次校验唯一字段（与前端 remote/checkUnique 语义一致：排除软删、编辑排除自身）
        $uniqueFields = ['code'];
        foreach ($uniqueFields as $uf) {
            if (!isset($data[$uf]) || trim((string) $data[$uf]) === '') {
                continue;
            }
            $exists = \think\facade\Db::name('site')
                ->where($uf, trim((string) $data[$uf]))
                ->whereNull('delete_time');
            if (!empty($data['id'])) {
                $exists->where('id', '<>', $data['id']);
            }
            if ($exists->find()) {
                return json(['status' => '01', 'msg' => '该字段值已存在，请更换']);
            }
        }
        // 0 行保护（2026-10-05）：主键不存在 / 已被软删时**不得**回"修改成功"。
        // 为什么不能靠返回值判断：数据层 `update()` 返回的是**主键**（不是影响行数），
        // 而 `Model::save()` 在"0 行受影响"时同样返回 true —— 据此回成功就是假回执。
        // 故"到底改到了没有"必须自己先查一次，口径与 updateField、删除系方法对齐。
        if (SiteService::info($data['id']) === null) {
            return json(['status' => '01', 'msg' => ui_lang('ui_msg_no_row_matched', '未匹配到可修改的记录（记录可能已被删除）')]);
        }
        // 调用服务层执行数据更新
        SiteService::update($data);
        return json(['status' => '00', 'msg' => ui_lang('ui_update_success', '修改成功')]);
    }
    //@gen:end update

    /**
     * 图片模板下拉选项（2026-12-08）
     *
     * 只列启用且未删的模板；画布尺寸一并带回，运营能直接看出成品比例。
     *
     * @return array
     */
    private function imageTemplateOptions(): array
    {
        return \data\model\ImageTemplate::where('used', 1)
            ->whereNull('delete_time')
            ->order('sortid asc, id asc')
            ->field('code,name,width,height')
            ->select()
            ->toArray();
    }

    /**
     * 把「图片显示模板」并进 extra JSON（2026-12-08）
     *
     * 规矩：
     *   · 表单没带 image_template 控件（纯接口调用）→ extra 原样，不做任何改写；
     *   · 下拉为空 → 删除 extra.image_template（回落原图）；
     *   · extra 本身不是合法 JSON → 不动它，交给验证器报错。
     *
     * @param array $data 已按白名单过滤的表单数据
     * @return array
     */
    private function mergeImageTemplateIntoExtra(array $data): array
    {
        $post = input('post.');
        if (!is_array($post) || !array_key_exists('image_template', $post)) {
            return $data;
        }

        $extra = trim((string) ($data['extra'] ?? ''));
        // 表单没带 extra（接口式局部提交）时以库内现值为底，避免把 favicon 等其它键冲掉
        if (!array_key_exists('extra', $data) && !empty($data['id'])) {
            $cur   = SiteService::info((string) $data['id']);
            $extra = is_object($cur)
                ? trim((string) ($cur->extra ?? ''))
                : (is_array($cur) ? trim((string) ($cur['extra'] ?? '')) : '');
        }
        $obj   = $extra === '' ? [] : json_decode($extra, true);
        if (!is_array($obj)) {
            return $data;
        }

        $code = trim((string) ($post['image_template'] ?? ''));
        if ($code === '') {
            unset($obj['image_template']);
        } else {
            $obj['image_template'] = $code;
        }

        $data['extra'] = $obj === []
            ? ''
            : json_encode($obj, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $data;
    }

    /**
     * 自动翻译默认配置（2026-12-08）
     *
     * @return array
     */
    private function translateDefaults(): array
    {
        return [
            'enable'    => 0,
            'local'     => 'chinese_simplified',
            'languages' => 'chinese_simplified,english,japanese,korean,chinese_traditional',
            'auto'      => 0,
            'position'  => 'float',
            'show'      => 1,
            'script'    => 'https://res.wang.market/translate/translate.js',
        ];
    }

    /**
     * 自动翻译「当前网页语种」候选（常用语种；完整表见 translate.zvo.cn/support_language.html）
     *
     * @return array<string,string>
     */
    private function translateLocaleOptions(): array
    {
        return [
            'chinese_simplified'  => '简体中文',
            'chinese_traditional' => '繁体中文',
            'english'             => '英语',
            'japanese'            => '日语',
            'korean'              => '韩语',
            'deutsch'             => '德语',
            'french'              => '法语',
            'spanish'             => '西班牙语',
            'russian'             => '俄语',
            'portuguese'          => '葡萄牙语',
            'arabic'              => '阿拉伯语',
            'thai'                => '泰语',
            'vietnamese'          => '越南语',
            'italian'             => '意大利语',
            'dutch'               => '荷兰语',
            'turkish'             => '土耳其语',
            'malay'               => '马来语',
            'indonesian'          => '印尼语',
        ];
    }

    /**
     * 把「自动翻译」配置并进 extra.translate（2026-12-08）
     *
     * 规矩与图片显示模板一致：
     *   · 表单没带 translate_enable 控件（纯接口调用）→ extra 原样；
     *   · 关闭时删除 extra.translate；
     *   · extra 本身不是合法 JSON → 不动它，交给验证器报错。
     *
     * @param array $data 已按白名单过滤的表单数据
     * @return array
     */
    private function mergeTranslateIntoExtra(array $data): array
    {
        $post = input('post.');
        if (!is_array($post) || !array_key_exists('translate_enable', $post)) {
            return $data;
        }

        $extra = trim((string) ($data['extra'] ?? ''));
        // 表单没带 extra（接口式局部提交）时以库内现值为底，避免把 favicon 等其它键冲掉
        if (!array_key_exists('extra', $data) && !empty($data['id'])) {
            $cur   = SiteService::info((string) $data['id']);
            $extra = is_object($cur)
                ? trim((string) ($cur->extra ?? ''))
                : (is_array($cur) ? trim((string) ($cur['extra'] ?? '')) : '');
        }
        $obj   = $extra === '' ? [] : json_decode($extra, true);
        if (!is_array($obj)) {
            return $data;
        }

        if (empty($post['translate_enable'])) {
            unset($obj['translate']);
        } else {
            $langs = $post['translate_languages'] ?? '';
            if (is_array($langs)) {
                $langs = implode(',', $langs);
            }
            $obj['translate'] = [
                'enable'    => 1,
                'local'     => trim((string) ($post['translate_local'] ?? 'chinese_simplified')),
                'languages' => trim((string) $langs),
                'auto'      => empty($post['translate_auto']) ? 0 : 1,
                'position'  => trim((string) ($post['translate_position'] ?? 'float')),
                'show'      => empty($post['translate_show']) ? 0 : 1,
                'script'    => trim((string) ($post['translate_script'] ?? '')),
            ];
        }

        $data['extra'] = $obj === []
            ? ''
            : json_encode($obj, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $data;
    }

    //@gen:block visit
    /**
     * 访问网站
     */
    public function visit(): Redirect|\think\Response    {
        // 根据传入 URL 参数跳转到外部链接
        // 修正（2026-09-14）：原 `$this->redirect(...)` 是未定义方法——app\BaseController 与各应用控制器链
        // 均无该助手（全仓 `function redirect(` 无命中），生成后运行期必然 500；改用 TP 全局助手 redirect()。
        //
        // 补白名单（2026-10-11）：原先直接 `redirect(input('get.url'))` 等于对外暴露一个"跳转到任意地址"的
        // 端点（open redirect）——admin 段前端虽然从不请求它（`actionRedirect` 直接 window.open /
        // openMenuTab），但端点本身可达（手工打开、API 客户端、其它应用引用）。
        // 口径：**放行外链**（type10 的既有能力，如"跳转到金蝶云"），**只显式拒绝伪协议**
        // （javascript/data/vbscript/file/blob）；清单与前端 `gtsys-action.js` 的 safeUrl/denyUnsafeUrl
        // 同源，守卫 `UrlGuardTest::testFrontendAndBackendShareSameDenylist`。
        $url = \base\UrlGuard::allow(input('get.url'));
        if ($url === '') {
            // 缺参或伪协议 ⇒ 出可读提示（400）而不是跳到空地址/危险协议；不 500（与各类型"失败可读"同口径）
            return response(\base\UrlGuard::rejectHint(), 400);
        }
        return redirect($url);
    }
    //@gen:end visit

    //@gen:block view
    /**
     * 查看
     */
    public function view(): View
    {
        // 行级数据权限（写 / 单条读侧，与列表同源）：用与列表**完全相同**的条件定位目标行，
        // 命中不到即拒绝 —— 不区分"不存在"与"不属于你"，避免被用来探测他人数据。
        // 判据来源 cd_table.data_scope_field；超管/未登录/全部范围不限（app/common.php::data_scope_where）。
        if (!$this->dataScopeAllowed((string) ($this->request->param('ids') ?: $this->request->param('id')))) {
            return json(['status' => '01', 'msg' => ui_lang('ui_msg_record_forbidden', '记录不存在或无权操作')]);
        }

        // 先兜底字段级空值数组：无 id / 无效 id / 已软删时，视图引用 $info 不会发生 null 偏移或缺键告警
        $this->view->assign('info', [
    'id' => '',
    'name' => '',
    'code' => '',
    'domain' => '',
    'theme_code' => 'default',
    'layout_key' => 'default',
    'default_lang' => 'zh-cn',
    'logo' => '',
    'phone' => '',
    'email' => '',
    'address' => '',
    'icp' => '',
    'seo_title' => '',
    'seo_keywords' => '',
    'seo_description' => '',
    'status' => 1,
    'sortid' => 0,
    'create_time' => '',
    'update_time' => '',
    'delete_time' => '',
    'notify_webhook' => '',
    'notify_email' => '',
    'owner_id' => '',
    'expire_at' => '',
    'extra' => '',
]);
        // 有 id 且记录存在时以数据库回填覆盖兜底值（TP assign 同键后者生效）
        // 主键归一为 int：request->get() 返回 string，而数据层 info($id) 强类型，
        // 非数字 id 会抛 TypeError → 详情页整页 500（2026-09-15 与 edit 模板同批修复）
        $id = trim((string) $this->request->get('id'));   // 主键原生类型透传（ULID 不得 (int) 截断）
        if ($id) {
            $info = SiteService::info($id);
            if ($info !== null) {
                // 详情只读：把"日期语义"的零时分秒截到日（2026-11-18 第 38 轮终评）
                // 背景：`date` 字段在库里是 datetime，只填日期时后端补 `00:00:00`，
                //      详情页会显示 `2027-02-17 00:00:00`。模板层两次尝试（`|substr`、
                //      `{:substr($info.x)}`）都会让详情页编译报错 500，改在控制器侧统一处理：
                //      凡是 `Y-m-d 00:00:00` 形态的值一律截到日，真带时分的不动。
                $info = self::normalizeShowDates($info);
                $this->view->assign('info', $info);
            }
        }
        return view('view');
    }
    //@gen:end view

    //@gen:block delete
    /**
     * 删除
     */
    public function delete(): Json
    {
        // 行级数据权限（写 / 单条读侧，与列表同源）：用与列表**完全相同**的条件定位目标行，
        // 命中不到即拒绝 —— 不区分"不存在"与"不属于你"，避免被用来探测他人数据。
        // 判据来源 cd_table.data_scope_field；超管/未登录/全部范围不限（app/common.php::data_scope_where）。
        if (!$this->dataScopeAllowed((string) ($this->request->param('ids') ?: $this->request->param('id')))) {
            return json(['status' => '01', 'msg' => ui_lang('ui_msg_record_forbidden', '记录不存在或无权操作')]);
        }

        // 调用服务层执行软删除（记录移入回收站，未彻底删除）
        // 兼容单条 id 和批量 ids（前端批量删除时传 ids，行内单条删除时传 id）
        //
        // 2026-10-05 两处收口（原实现有两类硬伤）：
        //   ① **ids 归一化**：`ids[]=1` 时 `input()` 返回**数组**，直投 `delete(string $ids)`
        //      会 TypeError → 500（`buildBatchLimitGuard` 里已有同款写法，此处对齐）；
        //   ② **接住返回值**：服务层在"空 ids / 无匹配行"时 `return false`，旧写法丢弃返回值
        //      无条件回"删除成功"，用户以为删掉了其实 0 行（假成功回执）。
        $ids = input('post.ids') ?: input('post.id');
        $ids = is_array($ids) ? implode(',', $ids) : (string) $ids;
        try {
            $ok = SiteService::delete($ids);
        } catch (\RuntimeException $e) {
            // 业务规则失败（唯一冲突 / 密钥库未启用 / 端点配置错…）：原因可以直接告诉用户
            return json(['status' => '01', 'msg' => $e->getMessage()]);
        } catch (\Throwable $e) {
            // 系统级异常（SQL / 框架）：只回通用文案，细节进运行日志（避免把 SQL 片段回显到前端）
            \think\facade\Log::error('[{static::class}::delete] ' . get_class($e) . '：' . $e->getMessage());
            return json(['status' => '01', 'msg' => '操作失败，请联系管理员或查看运行日志']);
        }
        return $ok
            ? json(['status' => '00', 'msg' => '删除成功（已移至回收站）'])
            : json(['status' => '01', 'msg' => '未匹配到可删除的记录']);
    }
    //@gen:end delete

    //@gen:block updateField
    /**
     * 字段操作
     */
    public function updateField(): Json
    {
        // 行级数据权限（写 / 单条读侧，与列表同源）：用与列表**完全相同**的条件定位目标行，
        // 命中不到即拒绝 —— 不区分"不存在"与"不属于你"，避免被用来探测他人数据。
        // 判据来源 cd_table.data_scope_field；超管/未登录/全部范围不限（app/common.php::data_scope_where）。
        if (!$this->dataScopeAllowed((string) ($this->request->param('ids') ?: $this->request->param('id')))) {
            return json(['status' => '01', 'msg' => ui_lang('ui_msg_record_forbidden', '记录不存在或无权操作')]);
        }

        // 行内编辑：接收 id（前端通用主键参数名）或 id（表单 hidden 主键名）和待更新字段值
        $data = input('post.');
        // 将通用 id 或真实主键名 id 映射为真实主键字段名 id
        $pk = $data['id'] ?? $data['id'] ?? 0;
        unset($data['id']);
        $data['id'] = $pk;
        // 白名单过滤：只允许更新可编辑字段（仅 editable=1 的字段）
        // 声明为独立数组再展开：无任何 editable=1 字段时 $editableFields 为空数组，白名单仅剩主键，
        // 行内编辑接口实际拒绝业务字段更新（避免生成 `[, 'pk']` 空数组元素语法错误）
        $editableFields = [ 'status','sortid' ];
        $data = array_intersect_key($data, array_flip([...$editableFields, 'id']));
        // 数值字段 is_numeric 校验（2026-09-19）：行内编辑无前端 bootstrapValidator，
        // int/decimal 列提交非法值会落库异常或静默脏数据（严格模式报错/非严格转 0）——明确回执
        $numericFields = [ 'status','sortid' ];
        foreach ($numericFields as $nf) {
            if (isset($data[$nf]) && trim((string) $data[$nf]) !== '' && !is_numeric($data[$nf])) {
                return json(['status' => '01', 'msg' => '该字段必须为数字']);
            }
        }
        // 行内编辑同样要还原 html_in 的实体化（2026-10-20 修）：列表页 POST 会经全局输入过滤
        // （app/Request.php），JSON/自由文本字段的双引号与 & 会被转成实体；表单通道（add/edit）历来有
        // 这段还原，**行内编辑通道此前漏了** ⇒ 改一次 JSON 就存成 `{&quot;a&quot;:&quot;b&quot;}`。
        // 这里只覆盖 **editable=1** 的字段（行内编辑白名单口径），不影响表单通道产物。
        // ① 空提交保护（2026-09-16）：白名单过滤后只剩主键 → 没有任何可更新字段，别回"操作成功"
        // （前端行内编辑理论上只提交一个字段；直连接口或字段被改成 editable=0 时会走到这里）
        if (empty(array_intersect_key($data, array_flip($editableFields)))) {
            return json(['status' => '01', 'msg' => '未提交可修改的字段']);
        }
        // ② 0 行保护（2026-09-16）：主键不存在/已软删时**不落库且明确回执**。
        // 此前无条件回 `操作成功`，与 batchUpdate 的"0 行保护"（批量有、行内没有）口径不一致。
        $row = \think\facade\Db::name('site')
            ->where('id', $pk)
                ->whereNull('delete_time')
            ->find();
        if (!$row) {
            return json(['status' => '01', 'msg' => '未匹配到可修改的记录（记录可能已被删除）']);
        }
        // 唯一性兜底：行内编辑更新唯一字段时查重（与前端 remote/checkUnique 语义一致：排除软删、排除自身）
        $uniqueFields = ['code'];
        foreach ($uniqueFields as $uf) {
            if (!isset($data[$uf]) || trim((string) $data[$uf]) === '') {
                continue;
            }
            $exists = \think\facade\Db::name('site')
                ->where($uf, trim((string) $data[$uf]))
                ->whereNull('delete_time');
            if (!empty($data['id'])) {
                $exists->where('id', '<>', $data['id']);
            }
            if ($exists->find()) {
                return json(['status' => '01', 'msg' => '该字段值已存在，请更换']);
            }
        }
        SiteService::update($data);
        return json(['status' => '00', 'msg' => '操作成功']);
    }
    //@gen:end updateField


    //@gen:block recycle
    /**
     * 回收站
     */
    public function recycle(): View|Json
    {
        // 非 AJAX 请求：展示回收站视图
        if (!$this->request->isAjax()) {
            return view('recycle');
        }
        // 组装查询参数：分页、排序、搜索条件
        $params = [
            'page'  => input('post.page', 1, 'intval'),
            'limit' => input('post.limit', 20, 'intval'),
            'order' => input('post.sort') && input('post.order')
                ? input('post.sort') . ' ' . input('post.order')
                : 'sortid asc, id desc',
        ];
        
        
        if (input('post.name')) {
            $params['where'][] = ['name', 'like', '%' . input('post.name') . '%'];
        }
        if (input('post.code')) {
            $params['where'][] = ['code', 'like', '%' . input('post.code') . '%'];
        }
        if (input('post.f_keyword') !== '' && input('post.f_keyword') !== null) {
            $kw = addslashes((string) input('post.f_keyword'));
            $params['where'][] = raw("(name LIKE '%{$kw}%' OR code LIKE '%{$kw}%')");
        }
        if (input('post.owner_id') !== '' && input('post.owner_id') !== null) {
            $params['where']['owner_id'] = input('post.owner_id');
        }
        
                // 行级数据权限（归属列 owner_id）：按当前用户角色的 data_scope 过滤（超管/未登录不限，
        // 见 app/common.php::data_scope_where；范围在运行期判定，改角色即时生效）
        $scopeWhere = data_scope_where('owner_id');
        if ($scopeWhere !== null) {
            $params['where'][] = $scopeWhere;
        }

        // 调用服务层查询回收站列表数据
        $data = SiteService::recycleList($params);
        return json(['code' => 0, 'msg' => '', 'count' => $data['total'], 'data' => $data['rows']]);
    }
    //@gen:end recycle

    //@gen:block restore
    /**
     * 还原
     */
    public function restore(): Json
    {
        // 行级数据权限（写 / 单条读侧，与列表同源）：用与列表**完全相同**的条件定位目标行，
        // 命中不到即拒绝 —— 不区分"不存在"与"不属于你"，避免被用来探测他人数据。
        // 判据来源 cd_table.data_scope_field；超管/未登录/全部范围不限（app/common.php::data_scope_where）。
        if (!$this->dataScopeAllowed((string) ($this->request->param('ids') ?: $this->request->param('id')))) {
            return json(['status' => '01', 'msg' => ui_lang('ui_msg_record_forbidden', '记录不存在或无权操作')]);
        }

        // 调用服务层从回收站还原记录
        // 兼容单条 id 和批量 ids（前端批量还原时传 ids，行内单条还原时传 id）
        // 2026-10-05 两处收口：`ids` 数组归一化（`ids[]=1` 会 TypeError → 500）；
        // 接住服务层返回值（无匹配行时返回 false，旧写法无条件回"还原成功"＝假成功回执）。
        $ids = input('post.ids') ?: input('post.id');
        $ids = is_array($ids) ? implode(',', $ids) : (string) $ids;
        try {
            $ok = SiteService::restore($ids);
        } catch (\RuntimeException $e) {
            // 业务规则失败：原因可直接回显
            return json(['status' => '01', 'msg' => $e->getMessage()]);
        } catch (\Throwable $e) {
            \think\facade\Log::error('[{static::class}::restore] ' . get_class($e) . '：' . $e->getMessage());
            return json(['status' => '01', 'msg' => '操作失败，请联系管理员或查看运行日志']);
        }
        return $ok
            ? json(['status' => '00', 'msg' => '还原成功'])
            : json(['status' => '01', 'msg' => '未匹配到可还原的记录']);
    }
    //@gen:end restore

    //@gen:block forceDelete
    /**
     * 彻底删除
     */
    public function forceDelete(): Json
    {
        // 行级数据权限（写 / 单条读侧，与列表同源）：用与列表**完全相同**的条件定位目标行，
        // 命中不到即拒绝 —— 不区分"不存在"与"不属于你"，避免被用来探测他人数据。
        // 判据来源 cd_table.data_scope_field；超管/未登录/全部范围不限（app/common.php::data_scope_where）。
        if (!$this->dataScopeAllowed((string) ($this->request->param('ids') ?: $this->request->param('id')))) {
            return json(['status' => '01', 'msg' => ui_lang('ui_msg_record_forbidden', '记录不存在或无权操作')]);
        }

        // 调用服务层从回收站彻底删除（不可恢复）
        // 兼容单条 id 和批量 ids（前端批量删除时传 ids，行内单条删除时传 id）
        // 2026-10-05 两处收口：`ids` 数组归一化（`ids[]=1` 会 TypeError → 500）；
        // 接住服务层返回值 —— 彻底删除是**不可逆**操作，"没删掉却回成功"尤其危险。
        $ids = input('post.ids') ?: input('post.id');
        $ids = is_array($ids) ? implode(',', $ids) : (string) $ids;
        try {
            $ok = SiteService::forceDelete($ids);
        } catch (\RuntimeException $e) {
            // 业务规则失败：原因可直接回显
            return json(['status' => '01', 'msg' => $e->getMessage()]);
        } catch (\Throwable $e) {
            \think\facade\Log::error('[{static::class}::forceDelete] ' . get_class($e) . '：' . $e->getMessage());
            return json(['status' => '01', 'msg' => '操作失败，请联系管理员或查看运行日志']);
        }
        return $ok
            ? json(['status' => '00', 'msg' => '已彻底删除'])
            : json(['status' => '01', 'msg' => '未匹配到可彻底删除的记录']);
    }
    //@gen:end forceDelete



//@gen:block checkUnique
    /**
     * 唯一性校验（前端 remote validator 调用）
     * bootstrapValidator remote 以"字段名=字段值"形式提交全部表单字段，
     * 此处从白名单中识别本次校验的唯一字段；主键字段用于编辑场景排除自身。
     * 返回：{valid: true|false}，bootstrapValidator remote 约定格式
     */
    public function checkUnique(): Json
    {
        $data = input('post.');
        // 白名单：仅允许菜单配置的唯一字段，防止任意字段探测与 SQL 注入
        $uniqueFields = ['code'];
        $field = '';
        $value = '';
        foreach ($uniqueFields as $uf) {
            if (array_key_exists($uf, $data)) {
                $field = $uf;
                $value = trim((string) $data[$uf]);
                break;
            }
        }
        if ($field === '' || $value === '') {
            return json(['valid' => true]);
        }
        // 查询是否已存在：排除软删除记录（**按元数据出码**：非软删表不加该条件）；编辑场景排除当前记录自身
        $query = \think\facade\Db::name('site')->where($field, $value)
                ->whereNull('delete_time');
        $id = trim((string) ($data['id'] ?? ''));   // 主键原生类型透传（ULID 不得 (int) 截断）
        if ($id) {
            $query->where('id', '<>', $id);
        }
        return json(['valid' => !(bool) $query->find()]);
    }
    //@gen:end checkUnique


    //@gen:block data_scope_guard
    /**
     * 行级数据权限校验（写 / 单条读）：目标记录是否落在当前用户的角色数据范围内
     *
     * 与列表侧**同源** —— 都用 {@see data_scope_where()} 的角色范围判定，区别只是
     * "用于定位目标行"而非"用于过滤列表"。判据来源 cd_table.data_scope_field = owner_id。
     * 返回 false = 目标行不存在或不在范围内；调用方必须拒绝操作，且**不要区分两者**
     * （区分即可被用来探测他人数据是否存在）。
     *
     * @param string|int $ids 目标主键（支持逗号分隔的多个，批量操作用）
     */
    protected function dataScopeAllowed($ids): bool
    {
        $scope = data_scope_where('owner_id');
        if ($scope === null) {
            return true; // 未声明归属列 / 未登录 / 超管 / 全部范围：不限（同列表侧）
        }
        $ids = is_array($ids) ? $ids : explode(',', (string) $ids);
        // ⚠️ 不得 intval：ULID 主键下 intval 会把 id **全部变成 0**（2026-09-24）
        $ids = array_values(array_unique(array_filter(array_map('trim', $ids), static fn($v) => $v !== '')));
        if ($ids === []) {
            return true; // 无有效 id：交给下游入参校验报错，不在此误判
        }
        $query = \think\facade\Db::name('site')->whereIn('id', $ids);
        if (is_array($scope)) {
            $query->where($scope[0], $scope[1], $scope[2]);
        } else {
            $query->where($scope);
        }
        // 全部目标行都须在范围内：任一越界即整单拒绝（批量不做"部分成功"）
        return $query->count() === count($ids);
    }
    //@gen:end data_scope_guard
    //@gen:block custom_methods
    //@gen:end custom_methods

    //@gen:keep siteOptions
    /**
     * 站点简表（后台「左侧站点切换条」的数据源，2026-12-02）
     *
     * 为什么不复用 index()：index 是分页列表接口（要 page/limit，返回 count+rows），
     * 而站点条在**任何带 site_id 的列表页**都会调一次，需要轻量、无分页、字段极少。
     *
     * 权限口径：只要求已登录（Admin 基类已守住），不要求「站点管理」菜单权限 ——
     * 站点条是列表页的筛选器，能看列表的人就该能切站点；数据本身的可见范围仍由
     * 各列表的数据权限（data_scope）决定。
     *
     * 只返回启用且未软删的站点；`id` 取主键（ULID），`code` 供前台域名回链使用。
     *
     * @return Json {code:1,data:[{id,name,code,sortid}]}
     */
    public function siteOptions(): Json
    {
        $query = \data\model\Site::where('status', 1)
            ->whereNull('delete_time');

        // 行级数据权限（2026-12-02）：站点简表也要按 owner 收窄，
        // 否则客户账号的左侧站点条仍会列出别家站点名。
        $scope = data_scope_where('owner_id');
        if (is_array($scope)) {
            $query->where($scope[0], $scope[1], $scope[2]);
        } elseif ($scope !== null) {
            $query->whereRaw((string) $scope);
        }

        $rows = $query->field('id,name,code,sortid')
            ->order('sortid asc,id asc')
            ->select()
            ->toArray();

        return json(['code' => 1, 'data' => $rows]);
    }
    //@gen:end siteOptions
}