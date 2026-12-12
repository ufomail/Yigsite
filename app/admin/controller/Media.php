<?php
//@gen:protected
namespace app\admin\controller;

// 2026-12-03 站点隔离：本控制器已人工接管（@gen:protected）——媒体库/回收站/写守卫统一改为
// "只按站点判可见"（base\FileSite），不再叠加 uploader(user_id)。重生成不会覆盖本文件；
// 若将来要恢复生成，先摘掉本标记，并同步视图目录下的 <!--@gen:protected-->。

//@gen:block useblock
use think\response\View;
use think\response\Json;
use think\response\Redirect;
use app\admin\service\FileService;
//@gen:end useblock

/**
 * 媒体库
 * 
 * 
 */
class Media extends Admin
{
    //@gen:block index
    /**
     * 首页数据列表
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
                : 'id desc',
        ];
        
        
        if (input('post.file_name')) {
            $params['where'][] = ['file_name', 'like', '%' . input('post.file_name') . '%'];
        }
        
        // 可见性口径（2026-12-03 站点隔离）：媒体库**只按站点**判可见，不再叠加"上传人"。
        // 原因：素材是站点的资产 —— 运营代客户上传的图，客户必须看得到。旧实现按 uploader(user_id)
        // 过滤，导致客户在自己的媒体库里一张图都看不到（登记为遗留 H2）。
        // 规则见 base\FileSite：超管 = 不限（可按站点作用域收窄）；非超管 = 其可见站点；
        // site_id = 0 的通用素材仅超管可见。
        $params['where'] = \base\FileSite::whereForSql($params['where'] ?? [], (int) input('post.site_id', 0));

        // 调用服务层查询列表数据
        $data = FileService::indexList($params);
        return json(['code' => 0, 'msg' => '', 'count' => $data['total'], 'data' => $data['rows']]);
    }
    //@gen:end index 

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
    'filepath' => '',
    'file_name' => '',
    'file_size' => '',
    'file_type' => '',
    'create_time' => '',
    'hash' => '',
    'user_id' => '',
    'delete_time' => '',
    'status' => '',
    'file_source_path' => '',
    'app_dir' => '',
]);
        // 有 id 且记录存在时以数据库回填覆盖兜底值（TP assign 同键后者生效）
        // 主键归一为 int：request->get() 返回 string，而数据层 info($id) 强类型，
        // 非数字 id 会抛 TypeError → 详情页整页 500（2026-09-15 与 edit 模板同批修复）
        $id = trim((string) $this->request->get('id'));   // 主键原生类型透传（ULID 不得 (int) 截断）
        if ($id) {
            $info = FileService::info($id);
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
            $ok = FileService::delete($ids);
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
                : 'id desc',
        ];
        
        
        if (input('post.file_name')) {
            $params['where'][] = ['file_name', 'like', '%' . input('post.file_name') . '%'];
        }
        
        // 可见性口径同列表（2026-12-03）：回收站也只按站点判可见（与 index 同源）
        $params['where'] = \base\FileSite::whereForSql($params['where'] ?? [], (int) input('post.site_id', 0));

        // 调用服务层查询回收站列表数据
        $data = FileService::recycleList($params);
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
            $ok = FileService::restore($ids);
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


    //@gen:block data_scope_guard
    /**
     * 行级数据权限校验（写 / 单条读）：目标记录是否落在当前用户的角色数据范围内
     *
     * 与列表侧**同源** —— 都用 {@see data_scope_where()} 的角色范围判定，区别只是
     * "用于定位目标行"而非"用于过滤列表"。判据来源 cd_table.data_scope_field = user_id。
     * 返回 false = 目标行不存在或不在范围内；调用方必须拒绝操作，且**不要区分两者**
     * （区分即可被用来探测他人数据是否存在）。
     *
     * @param string|int $ids 目标主键（支持逗号分隔的多个，批量操作用）
     */
    protected function dataScopeAllowed($ids): bool
    {
        $ids = is_array($ids) ? $ids : explode(',', (string) $ids);
        // ⚠️ 不得 intval：ULID 主键下 intval 会把 id **全部变成 0**（2026-09-24）
        $ids = array_values(array_unique(array_filter(array_map('trim', $ids), static fn($v) => $v !== '')));
        if ($ids === []) {
            return true; // 无有效 id：交给下游入参校验报错，不在此误判
        }
        // 可见性口径（2026-12-03 站点隔离）：与列表**同源** —— 只按站点判，
        // 不再叠加"上传人"（客户要能管自己站点里运营代传的素材）。
        // 全部目标行都须在范围内：任一越界即整单拒绝（批量不做"部分成功"）。
        $query = \think\facade\Db::name('file')->whereIn('id', $ids);
        $query = \base\FileSite::apply($query, (int) input('post.site_id', 0));

        return $query->count() === count($ids);
    }
    //@gen:end data_scope_guard
    //@gen:block custom_methods
    //@gen:end custom_methods
}