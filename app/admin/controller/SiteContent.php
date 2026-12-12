<?php  
namespace app\admin\controller;

//@gen:block useblock
use think\response\View;
use think\response\Json;
use think\response\Redirect;
use app\admin\service\SiteContentService;
//@gen:end useblock

/**
 * 内容管理
 * 
 * 
 */
class SiteContent extends Admin
{
    //@gen:block index
    /**
     * 列表
     */
    public function index(): View|Json
    {
        // 非 AJAX 请求：展示列表视图
        if (!$this->request->isAjax()) {
            // 筛选用的分类清单：带站点归属（data-site），供前端按站点联动过滤（2026-12-10）
            $filterCategories = \data\model\SiteContentCategory::whereNull('delete_time')
                ->order('sortid asc, id asc')
                ->field('id,name,site_id')
                ->select()
                ->toArray();
            $this->view->assign('filter_categories', $filterCategories);
            return view('index');
        }
        // 组装查询参数：分页、排序、搜索条件
        $params = [
            'page'  => input('post.page', 1, 'intval'),
            'limit' => input('post.limit', 20, 'intval'),
            'order' => input('post.sort') && input('post.order')
                ? input('post.sort') . ' ' . input('post.order')
                : 'sortid asc,publish_at desc,id desc',
        ];
        
        
        if (input('post.category_id') !== '' && input('post.category_id') !== null) {
            $params['where']['category_id'] = (int) input('post.category_id');
        }
        if (input('post.site_id') !== '' && input('post.site_id') !== null) {
            $params['where']['site_id'] = (int) input('post.site_id');
        }
        if (input('post.type') !== '' && input('post.type') !== null) {
            $params['where']['type'] = (int) input('post.type');
        }
        if (input('post.title')) {
            $params['where'][] = ['title', 'like', '%' . input('post.title') . '%'];
        }
        if (input('post.status') !== '' && input('post.status') !== null) {
            $params['where']['status'] = (int) input('post.status');
        }
        $begin = input('post.publish_at_start');
        $end   = input('post.publish_at_end');
        if ($begin !== '' && $begin !== null && strtotime((string) $begin) !== false) {
            $params['where'][] = ['publish_at', '>=', $begin];
        }
        if ($end !== '' && $end !== null && strtotime((string) $end) !== false) {
            $params['where'][] = ['publish_at', '<', date('Y-m-d', strtotime($end . ' +1 day'))];
        }
        
                // 行级数据权限（归属列 owner_id）：按当前用户角色的 data_scope 过滤（超管/未登录不限，
        // 见 app/common.php::data_scope_where；范围在运行期判定，改角色即时生效）
        $scopeWhere = data_scope_where('owner_id');
        if ($scopeWhere !== null) {
            $params['where'][] = $scopeWhere;
        }

        // 调用服务层查询列表数据
        $data = SiteContentService::indexList($params);
        return json(['code' => 0, 'msg' => '', 'count' => $data['total'], 'data' => $data['rows']]);
    }
    //@gen:end index 
    //@gen:keep preview
    /**
     * 内容预览（2026-12-02）
     *
     * 内容列表的「预览」行按钮（cd_action type=9 弹窗）打到这里：
     * 生成签名链接后 302 到前台，弹窗 iframe 里直接看到页面效果。
     *
     * 为什么走 302 而不是返回 JSON：预览要的是"看到页面"，弹窗里加载前台最直接；
     * 运营想全屏时右键"在新标签页打开"即可。
     *
     * 签名算法与前台校验同源（`utils\site\SitePreview`），草稿与未到发布时间的内容都能看。
     */
    public function preview()
    {
        $id = (int) input('get.id');
        $content = \data\model\SiteContent::where('id', $id)
            ->whereNull('delete_time')
            ->find();

        if (!$content) {
            return response('内容不存在或已删除', 404);
        }

        $site = \data\model\Site::find((int) $content->site_id);
        if (!$site) {
            return response('内容所属站点不存在', 404);
        }

        $token = \utils\site\SitePreview::token((int) $site->id, (int) $content->id);
        $path  = \utils\site\SitePreview::path((string) $content->slug, $token);

        // 前台地址：优先站点主域名；没绑域名时用 siteweb 前缀（本地调试可用）
        $domain = \data\model\SiteDomain::where('site_id', (int) $site->id)
            ->where('status', 1)
            ->whereNull('delete_time')
            ->order('is_primary desc, id asc')
            ->find();

        $base = $domain
            ? 'https://' . $domain->domain
            : rtrim((string) request()->domain(), '/') . '/siteweb';

        return redirect($base . $path);
    }
    //@gen:end preview
    //@gen:block add
    /**
        * 添加
        */
    /**
     * 分类下拉选项：按站点过滤（2026-12-10 修复「下拉混站」）
     *
     * 背景：模板内联 SQL 取 cd_site_content_category 全表，kesui 建内容时能看到别的站的分类
     * （汽配 / 幕墙 EN / 门 / 窗户…），误选会把内容挂到别站分类。
     * 约定：$siteId > 0 时只列该站分类；0 表示无站点上下文 → 保持全量。
     *
     * @param int $siteId 站点 id
     * @return array<int,string> 分类 id => 名称
     */
    private function categoryOptions(int $siteId = 0): array
    {
        $query = \data\model\SiteContentCategory::whereNull('delete_time');
        if ($siteId > 0) {
            $query->where('site_id', $siteId);
        }
        return $query->order('sortid asc, id asc')->column('name', 'id');
    }

    public function add(): View|Json
    {
        // 非 POST 请求：展示新增表单
        if (!$this->request->isPost()) {
            $this->view->assign('info', [
    'id' => '',
    'rating' => 5,
    'client' => '',
    'result' => '',
    'source' => '',
    'author' => '',
    'category_id' => 0,
    'site_id' => '',
    'type' => 1,
    'title' => '',
    'slug' => '',
    'category' => '',
    'cover' => '',
    'summary' => '',
    'body' => '',
    'status' => 1,
    'publish_at' => '',
    'sortid' => 0,
    'create_time' => '',
    'update_time' => '',
    'delete_time' => '',
    'attachment' => '',
]);
            // 分类下拉按站点过滤（2026-12-10）：新增页若带 site_id（列表页跳转而来）则只列该站分类
            $this->view->assign('category_options', $this->categoryOptions((int) input('get.site_id', 0)));
            return view('add');
        }
        // POST 请求：接收表单数据，过滤只保留已定义字段
        $data = array_intersect_key(input('post.'), array_flip([ 'rating','client','result','source','author','category_id','site_id','type','title','slug','cover','summary','body','status','publish_at','sortid','attachment' ]));
        // 客户名称（client）为 普通文本（文本框）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('client', $data)) {
            $data['client'] = html_out((string) $data['client']);
        }

        // 核心成果（result）为 普通文本（文本框）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('result', $data)) {
            $data['result'] = html_out((string) $data['result']);
        }

        // 来源（source）为 普通文本（文本框）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('source', $data)) {
            $data['source'] = html_out((string) $data['source']);
        }

        // 作者（author）为 普通文本（文本框）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('author', $data)) {
            $data['author'] = html_out((string) $data['author']);
        }

        // 标题（title）为 普通文本（文本框）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('title', $data)) {
            $data['title'] = html_out((string) $data['title']);
        }

        // 路径标识（slug）为 普通文本（文本框）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('slug', $data)) {
            $data['slug'] = html_out((string) $data['slug']);
        }

        // 摘要（summary）为 长文本（文本域）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('summary', $data)) {
            $data['summary'] = html_out((string) $data['summary']);
        }

        // 正文（body）为 HTML 原文（富文本编辑器）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）；type27 富文本另做 purify_html XSS 净化（剥 script/iframe/事件属性，HTMLPurifier）
        if (array_key_exists('body', $data)) {
            $data['body'] = html_out((string) $data['body']);
            $data['body'] = purify_html((string) $data['body']); // 富文本 XSS 收口（须在还原之后，见上方顺序说明）
        }
        // 验证器校验
        validate(\app\admin\validate\SiteContent::class)->scene('add')->check($data);
        // 唯一性兜底：后端再次校验唯一字段（与前端 remote/checkUnique 语义一致：排除软删记录），
        // 防止绕过前端校验直接提交重复数据
        $uniqueFields = [];
        foreach ($uniqueFields as $uf) {
            if (!isset($data[$uf]) || trim((string) $data[$uf]) === '') {
                continue;
            }
            $exists = \think\facade\Db::name('site_content')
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
        $pkId = SiteContentService::add($data);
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
    'rating' => 5,
    'client' => '',
    'result' => '',
    'source' => '',
    'author' => '',
    'category_id' => 0,
    'site_id' => '',
    'type' => 1,
    'title' => '',
    'slug' => '',
    'category' => '',
    'cover' => '',
    'summary' => '',
    'body' => '',
    'status' => 1,
    'publish_at' => '',
    'sortid' => 0,
    'create_time' => '',
    'update_time' => '',
    'delete_time' => '',
    'attachment' => '',
]);
        // 有 id 且记录存在时以数据库回填覆盖兜底值（TP assign 同键后者生效）
        // 主键归一为 int：request->get() 返回 string，而数据层 info($id) 强类型，
        // 非数字 id 会抛 TypeError → 详情页整页 500（2026-09-15 与 edit 模板同批修复）
        $id = trim((string) $this->request->get('id'));   // 主键原生类型透传（ULID 不得 (int) 截断）
        if ($id) {
            $info = SiteContentService::info($id);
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
        // 分类下拉按站点过滤（2026-12-10）：只列该内容所属站点的分类
        $this->view->assign('category_options', $this->categoryOptions(isset($info) ? (int) ($info['site_id'] ?? 0) : 0));
        return view('view');
    }
    //@gen:end view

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
    'rating' => 5,
    'client' => '',
    'result' => '',
    'source' => '',
    'author' => '',
    'category_id' => 0,
    'site_id' => '',
    'type' => 1,
    'title' => '',
    'slug' => '',
    'category' => '',
    'cover' => '',
    'summary' => '',
    'body' => '',
    'status' => 1,
    'publish_at' => '',
    'sortid' => 0,
    'create_time' => '',
    'update_time' => '',
    'delete_time' => '',
    'attachment' => '',
]);
            // 有 id 且记录存在时以数据库回填覆盖兜底值（TP assign 同键后者生效）；
            // info() 对无效 id/已软删返回 null → 跳过覆盖保持兜底，避免视图对 null 数组偏移报错
            if ($id) {
                $info = SiteContentService::info($id);
                if ($info !== null) {
                    $this->view->assign('info', $info);
                }
            }
            // 分类下拉按站点过滤（2026-12-10）：只列该内容所属站点的分类
            $this->view->assign('category_options', $this->categoryOptions(isset($info) ? (int) ($info['site_id'] ?? 0) : 0));
            return view('update');
        }
        // POST 请求：接收表单数据，将通用 id（行内编辑）或真实主键名 id（表单 hidden）映射为真实主键，过滤只保留已定义字段
        $data = input('post.');
        $pk = $data['id'] ?? $data['id'] ?? 0;
        unset($data['id']);
        $data['id'] = $pk;
        // 白名单过滤：只保留已定义的 POST 可提交字段（声明为独立数组再展开，
        // 无 is_post=1 字段时白名单仅剩主键，避免生成 `[, 'pk']` 空数组元素语法错误）
        $postFields = [ 'rating','client','result','source','author','category_id','site_id','type','title','slug','cover','summary','body','status','publish_at','sortid','attachment' ];
        $data = array_intersect_key($data, array_flip([...$postFields, 'id']));
        // 客户名称（client）为 普通文本（文本框）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('client', $data)) {
            $data['client'] = html_out((string) $data['client']);
        }

        // 核心成果（result）为 普通文本（文本框）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('result', $data)) {
            $data['result'] = html_out((string) $data['result']);
        }

        // 来源（source）为 普通文本（文本框）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('source', $data)) {
            $data['source'] = html_out((string) $data['source']);
        }

        // 作者（author）为 普通文本（文本框）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('author', $data)) {
            $data['author'] = html_out((string) $data['author']);
        }

        // 标题（title）为 普通文本（文本框）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('title', $data)) {
            $data['title'] = html_out((string) $data['title']);
        }

        // 路径标识（slug）为 普通文本（文本框）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('slug', $data)) {
            $data['slug'] = html_out((string) $data['slug']);
        }

        // 摘要（summary）为 长文本（文本域）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）
        if (array_key_exists('summary', $data)) {
            $data['summary'] = html_out((string) $data['summary']);
        }

        // 正文（body）为 HTML 原文（富文本编辑器）：全局输入过滤 html_in（app/Request.php）会把双引号/&/HTML 特殊字符转成实体，
        // 落库前用 html_out 还原原文（type1/4/25/26/27/28/31/35 字段通用还原，2026-09-10 起自动生成、2026-10-10 扩围）；type27 富文本另做 purify_html XSS 净化（剥 script/iframe/事件属性，HTMLPurifier）
        if (array_key_exists('body', $data)) {
            $data['body'] = html_out((string) $data['body']);
            $data['body'] = purify_html((string) $data['body']); // 富文本 XSS 收口（须在还原之后，见上方顺序说明）
        }
        // 验证器校验
        validate(\app\admin\validate\SiteContent::class)->scene('edit')->check($data);
        // 唯一性兜底：后端再次校验唯一字段（与前端 remote/checkUnique 语义一致：排除软删、编辑排除自身）
        $uniqueFields = [];
        foreach ($uniqueFields as $uf) {
            if (!isset($data[$uf]) || trim((string) $data[$uf]) === '') {
                continue;
            }
            $exists = \think\facade\Db::name('site_content')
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
        if (SiteContentService::info($data['id']) === null) {
            return json(['status' => '01', 'msg' => ui_lang('ui_msg_no_row_matched', '未匹配到可修改的记录（记录可能已被删除）')]);
        }
        // 调用服务层执行数据更新
        SiteContentService::update($data);
        return json(['status' => '00', 'msg' => ui_lang('ui_update_success', '修改成功')]);
    }
    //@gen:end update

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
            $ok = SiteContentService::delete($ids);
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
        $row = \think\facade\Db::name('site_content')
            ->where('id', $pk)
                ->whereNull('delete_time')
            ->find();
        if (!$row) {
            return json(['status' => '01', 'msg' => '未匹配到可修改的记录（记录可能已被删除）']);
        }
        // 唯一性兜底：行内编辑更新唯一字段时查重（与前端 remote/checkUnique 语义一致：排除软删、排除自身）
        $uniqueFields = [];
        foreach ($uniqueFields as $uf) {
            if (!isset($data[$uf]) || trim((string) $data[$uf]) === '') {
                continue;
            }
            $exists = \think\facade\Db::name('site_content')
                ->where($uf, trim((string) $data[$uf]))
                ->whereNull('delete_time');
            if (!empty($data['id'])) {
                $exists->where('id', '<>', $data['id']);
            }
            if ($exists->find()) {
                return json(['status' => '01', 'msg' => '该字段值已存在，请更换']);
            }
        }
        SiteContentService::update($data);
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
        
        
        if (input('post.category_id') !== '' && input('post.category_id') !== null) {
            $params['where']['category_id'] = (int) input('post.category_id');
        }
        if (input('post.site_id') !== '' && input('post.site_id') !== null) {
            $params['where']['site_id'] = (int) input('post.site_id');
        }
        if (input('post.type') !== '' && input('post.type') !== null) {
            $params['where']['type'] = (int) input('post.type');
        }
        if (input('post.title')) {
            $params['where'][] = ['title', 'like', '%' . input('post.title') . '%'];
        }
        if (input('post.status') !== '' && input('post.status') !== null) {
            $params['where']['status'] = (int) input('post.status');
        }
        $begin = input('post.publish_at_start');
        $end   = input('post.publish_at_end');
        if ($begin !== '' && $begin !== null && strtotime((string) $begin) !== false) {
            $params['where'][] = ['publish_at', '>=', $begin];
        }
        if ($end !== '' && $end !== null && strtotime((string) $end) !== false) {
            $params['where'][] = ['publish_at', '<', date('Y-m-d', strtotime($end . ' +1 day'))];
        }
        
                // 行级数据权限（归属列 owner_id）：按当前用户角色的 data_scope 过滤（超管/未登录不限，
        // 见 app/common.php::data_scope_where；范围在运行期判定，改角色即时生效）
        $scopeWhere = data_scope_where('owner_id');
        if ($scopeWhere !== null) {
            $params['where'][] = $scopeWhere;
        }

        // 调用服务层查询回收站列表数据
        $data = SiteContentService::recycleList($params);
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
            $ok = SiteContentService::restore($ids);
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
            $ok = SiteContentService::forceDelete($ids);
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
        $query = \think\facade\Db::name('site_content')->whereIn('id', $ids);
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
}