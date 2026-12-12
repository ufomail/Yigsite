<?php
//@gen:protected
namespace app\admin\controller\Picker;

// 2026-12-03 站点隔离：选择页已人工接管（@gen:protected）——只列当前站点（或本人可见站点）的图。
// 若将来恢复生成，先摘掉本标记，并同步 app/admin/view/Picker/image/select.html 的 <!--@gen:protected-->。

//@gen:block useblock
use think\response\View;
use think\response\Json;
use think\response\Redirect;
use app\admin\service\FileService;
//@gen:end useblock

use app\admin\controller\Admin;
/**
 * 图片选择
 * 
 * 
 */
class Image extends Admin
{
    //@gen:block select
    /**
     * 选图
     */
    public function select(): View|Json
    {
        // 非 AJAX 请求：展示列表视图
        if (!$this->request->isAjax()) {
            return view('select');
        }
        // 组装查询参数：分页、排序、搜索条件
        $params = [
            'page'  => input('post.page', 1, 'intval'),
            'limit' => input('post.limit', 20, 'intval'),
            'order' => input('post.sort') && input('post.order')
                ? input('post.sort') . ' ' . input('post.order')
                : 'create_time desc',
        ];
        
        
        if (input('post.file_name')) {
            $params['where'][] = ['file_name', 'like', '%' . input('post.file_name') . '%'];
        }
                // 选择页「已选值预查」（picker_value）：调用方（gtsys.openPopup）把父表单当前已选主键带来，
        // 仅**首次**请求携带（选择页骨架交给表格引擎做一次性参数，之后自动清空）→ 把该记录先查出来，
        // 便于确认；用户搜索/重置后自动回到全量列表，改选不受阻
        if (input('param.picker_value') !== '' && input('param.picker_value') !== null) {
            $params['where']['id'] = input('param.picker_value');
        }

        
        // 数据源（2026-12-03）：由虚拟查询（media_image_picker）改为**控制器直查 cd_file** ——
        // 少一层 SQL 数据源间接（虚拟查询要与表结构手工同步列，漏扩列就是 1054），
        // 且与媒体库共用同一套 FileService 与可见性口径。
        // 口径：只列图片（file_type = 1）且已启用（status = 1）；站点由 base\FileSite 收窄。
        $params['where'][] = ['file_type', '=', 1];
        $params['where'][] = ['status', '=', 1];
        $params['where'] = \base\FileSite::whereForSql($params['where'], \base\FileSite::pickerSiteId());

        // 调用服务层查询列表数据（indexList 自带 delete_time is null）
        $data = FileService::indexList($params);
        return json(['code' => 0, 'msg' => '', 'count' => $data['total'], 'data' => $data['rows']]);
    }
    //@gen:end select 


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
        $scope = data_scope_where('user_id');
        if ($scope === null) {
            return true; // 未声明归属列 / 未登录 / 超管 / 全部范围：不限（同列表侧）
        }
        $ids = is_array($ids) ? $ids : explode(',', (string) $ids);
        // ⚠️ 不得 intval：ULID 主键下 intval 会把 id **全部变成 0**（2026-09-24）
        $ids = array_values(array_unique(array_filter(array_map('trim', $ids), static fn($v) => $v !== '')));
        if ($ids === []) {
            return true; // 无有效 id：交给下游入参校验报错，不在此误判
        }
        $query = \think\facade\Db::name('file')->whereIn('id', $ids);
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