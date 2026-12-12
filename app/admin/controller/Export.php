<?php

namespace app\admin\controller;

use app\admin\controller\Admin;
use think\facade\Db;
use think\response\Json;
use think\response\View;
use base\ExportService;
use base\ImportService;

/**
 * sys 应用 · 导出模板公共控制器（模板下拉数据源 + 模板管理页）
 *
 * 设计：导出为模板驱动（cd_export_template，菜单级）。type6「导出」按钮 → 前端弹下拉
 * 面板选模板（数据源本控制器的 templates 方法）→ 带 template_id GET 提交 → 生成器
 * export() 薄壳按模板列/格式导出；无模板回退默认列 csv（与历史产物一致）。
 * 模板管理页（manage，菜单级，?menu_id= 定位目标菜单）：列表 + 新增/编辑（勾选列 +
 * 格式选择）+ 删除。所有数据访问经 base\ExportService（引擎）与数据模型。
 * 蓝图：app/sys/template/admin/controller/Export.php（模板同步约定，业务应用克隆）。
 */
class Export extends Admin
{
    /** 校验目标菜单归属与可导出性（须有数据服务，与 ImportService 同源判定） */
    private function assertMenuExportable($menuId): void
    {
        $menu = \data\model\Menu::where('menu_id', $menuId)
            ->where('delete_time', 'exp', Db::raw('is null'))
            ->find();
        if (!$menu) {
            throw new \InvalidArgumentException('菜单不存在');
        }
        ImportService::targetServiceClass($menuId);
    }

    /**
     * 可导出菜单列表（独立管理页"选择目标菜单"下拉数据源）
     * 口径：启用（status=1）且注册了 type6 export 动作（delete_time 过滤）且数据服务可解析。
     */
    public function menus(): Json
    {
        try {
            $menus = \data\model\Menu::where('status', 1)
                ->where('delete_time', 'exp', Db::raw('is null'))
                ->order('sortid asc, menu_id asc')
                ->select()
                ->toArray();
            $out = [];
            foreach ($menus as $m) {
                $menuId = $m['menu_id'];
                // 快速路径：菜单未注册 export 动作则跳过（省去数据服务解析）
                $hasExport = \data\model\Action::where('menu_id', $menuId)
                    ->where('type', 6)
                    ->where('delete_time', 'exp', Db::raw('is null'))
                    ->count() > 0;
                if (!$hasExport) {
                    continue;
                }
                try {
                    ImportService::targetServiceClass($menuId);
                } catch (\Throwable $e) {
                    continue; // 无数据服务（如虚拟表缺服务）的菜单不列为可导出
                }
                $out[] = ['menu_id' => $menuId, 'title' => (string) $m['title']];
            }
            return json(['status' => '00', 'data' => $out]);
        } catch (\Throwable $e) {
            return json(['status' => '01', 'msg' => $e->getMessage()]);
        }
    }

    /** 目标菜单启用模板列表（导出面板下拉 + 管理页共用：id/name/format/status/remark/columns） */
    public function templates(): Json
    {
        try {
            $menuId = input('get.src_menu_id');
            if (empty($menuId)) {
                return json(['status' => '01', 'msg' => '缺少菜单参数']);
            }
            $this->assertMenuExportable($menuId);
            $out = array_map(function ($t) {
                $cols = json_decode((string) ($t['columns_json'] ?? ''), true);
                if (!is_array($cols)) {
                    $cols = [];
                }
                $meta = json_decode((string) ($t['template_meta'] ?? ''), true);
                if (!is_array($meta)) {
                    $meta = [];
                }
                return [
                    'id'            => $t['id'],
                    'name'          => (string) $t['name'],
                    'format'        => (string) ($t['format'] ?? 'csv'),
                    'status'        => (int) ($t['status'] ?? 1),
                    'remark'        => (string) ($t['remark'] ?? ''),
                    'column_count'  => count($cols),
                    'columns'       => $cols,
                    'template_type' => (string) ($t['template_type'] ?? 'config'),
                    'placeholder_count' => count($meta['placeholders'] ?? []) + count($meta['loops'] ?? []),
                ];
            }, ExportService::listTemplates($menuId));
            return json(['status' => '00', 'data' => $out]);
        } catch (\Throwable $e) {
            return json(['status' => '01', 'msg' => $e->getMessage()]);
        }
    }

    /** 目标菜单可导出字段池（管理页勾选列用；与默认列同语义 export_show=1） */
    public function fields(): Json
    {
        try {
            $menuId = input('get.src_menu_id');
            if (empty($menuId)) {
                return json(['status' => '01', 'msg' => '缺少菜单参数']);
            }
            $this->assertMenuExportable($menuId);
            $cols = ExportService::defaultColumns($menuId);
            $out = [];
            foreach ($cols as $field => $name) {
                $out[] = ['field' => $field, 'name' => $name];
            }
            return json(['status' => '00', 'data' => $out]);
        } catch (\Throwable $e) {
            return json(['status' => '01', 'msg' => $e->getMessage()]);
        }
    }

    /** 菜单入口：重定向到模板管理页（独立菜单无 menu_id 时前端选目标菜单） */
    public function index(): View
    {
        return $this->manage();
    }

    /** 模板管理页（iframe 弹窗，?src_menu_id= 定位目标菜单；无该参数时前端先选目标菜单） */
    public function manage(): View
    {
        // ULID 主键不能用整数默认值：0 传到前端会渲染成 '0'（JS 里是 truthy，判空失效）。
        // 统一用空串表示"未指定"（知识库 §64 变体④「> 0 判主键」/⑤「前端 parseInt」）。
        $menuId = (string) input('get.src_menu_id', '');
        $this->view->assign('exportMenuId', $menuId);
        $this->view->assign('exportMenuPick', empty($menuId) ? 1 : 0);
        return view('base/exportTemplate');
    }

    /**
     * 保存/新建模板（POST：menu_id/name/format/status/id 可选；template_type 区分）
     * config 型：columns(JSON) 勾选列；file 型：template_file/template_meta（parseFile 结果）
     */
    public function save(): Json
    {
        try {
            $menuId = input('post.menu_id');
            if (empty($menuId)) {
                return json(['status' => '01', 'msg' => '缺少菜单参数']);
            }
            $this->assertMenuExportable($menuId);
            $templateType = (string) input('post.template_type', 'config');
            $name = (string) input('post.name', '');
            $format = (string) input('post.format', 'csv');
            $remark = (string) input('post.remark', '');
            $status = (int) input('post.status', 1);
            $id = input('post.id', 0);

            if ($templateType === 'file') {
                $tplFile = (string) input('post.template_file', '');
                $tplMeta = (string) $this->request->post('template_meta', '', null);
                if ($tplFile === '' || $tplMeta === '') {
                    return json(['status' => '01', 'msg' => '请先上传并解析模板文件']);
                }
                // 校验解析结果 JSON 合法 + 模板文件存在
                $metaArr = json_decode($tplMeta, true);
                if (!is_array($metaArr)) {
                    return json(['status' => '01', 'msg' => '模板解析数据格式错误']);
                }
                if (!is_file($tplFile)) {
                    return json(['status' => '01', 'msg' => '模板文件不存在（可能已过期），请重新上传']);
                }
                $id = ExportService::saveTemplate(
                    $menuId, $name, [], $format, $remark, $status, $id,
                    ['template_type' => 'file', 'template_file' => $tplFile, 'template_meta' => $tplMeta]
                );
                return json(['status' => '00', 'msg' => '保存成功', 'data' => ['id' => $id]]);
            }

            $columnsRaw = (string) $this->request->post('columns', '', null);
            $columns = json_decode($columnsRaw, true);
            if (!is_array($columns) || empty($columns)) {
                return json(['status' => '01', 'msg' => '请至少选择一列导出']);
            }
            $id = ExportService::saveTemplate(
                $menuId, $name, $columns, $format, $remark, $status, $id
            );
            return json(['status' => '00', 'msg' => '保存成功', 'data' => ['id' => $id]]);
        } catch (\Throwable $e) {
            return json(['status' => '01', 'msg' => $e->getMessage()]);
        }
    }

    /**
     * 上传并解析模板文件（file 型模板）：POST file + menu_id
     * 返回净化版模板文件路径 + 位置表（placeholders/loops），供管理页预览后随 save 提交。
     */
    public function parseFile(): Json
    {
        try {
            $menuId = input('post.menu_id');
            if (empty($menuId)) {
                return json(['status' => '01', 'msg' => '缺少菜单参数']);
            }
            $this->assertMenuExportable($menuId);
            $file = $this->request->file('template_file');
            if (!$file) {
                return json(['status' => '01', 'msg' => '请选择模板文件']);
            }
            $ext = strtolower(pathinfo($file->getOriginalName(), PATHINFO_EXTENSION));
            if ($ext !== 'xlsx') {
                return json(['status' => '01', 'msg' => '模板文件仅支持 .xlsx 格式']);
            }
            // 本地暂存后解析（不落 filesystem 盘）
            $stashDir = runtime_path() . 'import';
            if (!is_dir($stashDir)) {
                mkdir($stashDir, 0755, true);
            }
            $stash = $stashDir . '/exp_tpl_' . md5(uniqid('', true)) . '.xlsx';
            $file->move(dirname($stash), basename($stash));

            $r = ExportService::parseTemplateFile($stash, $menuId);
            @unlink($stash); // 原始上传文件使命完成，净化版由引擎生成

            return json(['status' => '00', 'data' => [
                'template_file' => $r['file'],
                'template_meta' => json_encode($r['meta'], JSON_UNESCAPED_UNICODE),
                'meta'          => $r['meta'],
                'placeholder_count' => count($r['meta']['placeholders'] ?? []) + count($r['meta']['loops'] ?? []),
                'loop_count'    => count($r['meta']['loops'] ?? []),
            ]]);
        } catch (\Throwable $e) {
            return json(['status' => '01', 'msg' => '解析失败：' . $e->getMessage()]);
        }
    }

    /** 删除模板（POST：id） */
    public function delete(): Json
    {
        try {
            $id = input('post.id');
            if ($id <= 0) {
                return json(['status' => '01', 'msg' => '缺少模板 id']);
            }
            ExportService::deleteTemplate($id);
            return json(['status' => '00', 'msg' => '删除成功']);
        } catch (\Throwable $e) {
            return json(['status' => '01', 'msg' => $e->getMessage()]);
        }
    }
}