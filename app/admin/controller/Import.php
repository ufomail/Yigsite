<?php

namespace app\admin\controller;

use app\admin\controller\Admin;
use think\facade\Db;
use think\response\Json;
use base\ImportService;
use data\model\ImportLog;

/**
 * sys 应用 · Excel 批量导入公共控制器（P1 试点，向导 API 宿主）
 *
 * 设计：docs/excel-batch-import-design.md。type7「导入」按钮 → iframe 向导（视图
 * base/importData.html，四步面板）→ 本控制器提供 upload/confirm/execute/finish/template。
 * 所有数据访问经 base\ImportService（引擎）与数据模型；本控制器仅薄壳收参数/鉴权/转交。
 * 蓝图：app/sys/template/admin/controller/Import.php（模板同步约定，业务应用克隆）。
 */
class Import extends Admin
{
    /** 上传文件暂存目录（runtime/import） */
    private function stashDir(): string
    {
        $dir = runtime_path() . 'import';
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        return $dir;
    }

    /**
     * 校验目标菜单归属与可导入性（sys 应用内试点的菜单须属于 sys；业务克隆后各自校验）
     */
    private function assertMenuImportable($menuId): void
    {
        $menu = \data\model\Menu::where('menu_id', $menuId)
            ->where('delete_time', 'exp', Db::raw('is null'))
            ->find();
        if (!$menu) {
            throw new \InvalidArgumentException('菜单不存在');
        }
        // 目标解析（single 单表 + 数据服务存在）——不可导入在此抛错
        ImportService::targetServiceClass($menuId);
    }

    /** 向导第 2 步数据源：目标菜单可导入白名单（下拉选项池，含 import_ref 声明） */
    public function whitelist(): Json
    {
        try {
            $menuId = input('get.src_menu_id');
            if (empty($menuId)) {
                return json(['status' => '01', 'msg' => '缺少菜单参数']);
            }
            $this->assertMenuImportable($menuId);
            $fields = ImportService::whitelistFields($menuId);
            // 精简输出：仅向导下拉所需（field/name/import_ref）
            $out = array_map(function ($f) {
                $item = ['field' => $f['field'], 'name' => $f['name']];
                if (!empty($f['import_ref'])) {
                    $item['import_ref'] = $f['import_ref'];
                }
                return $item;
            }, $fields);
            return json(['status' => '00', 'data' => [
                'fields' => $out,
                // mode2（按匹配键新增或更新）唯一键候选（向导"更新"模式下拉；空=不支持更新模式）
                'unique_keys' => ImportService::uniqueKeyCandidates($menuId),
            ]]);
        } catch (\Throwable $e) {
            return json(['status' => '01', 'msg' => $e->getMessage()]);
        }
    }

    /**
     * 第 1 步：上传并解析（返回表头/映射建议/模板命中/文件暂存键）
     */
    public function upload(): Json
    {
        try {
            $menuId = input('post.menu_id');
            if (empty($menuId)) {
                return json(['status' => '01', 'msg' => '缺少菜单参数']);
            }
            $this->assertMenuImportable($menuId);
            $file = $this->request->file('import_file');
            if (!$file) {
                return json(['status' => '01', 'msg' => '请选择要导入的 Excel 文件']);
            }
            $ext = strtolower(pathinfo($file->getOriginalName(), PATHINFO_EXTENSION));
            // 本地暂存（不入 filesystem 盘，向导临时态；任务执行后再清理）
            $key = ImportService::taskKey();
            $stash = $this->stashDir() . '/' . $key . '.' . $ext;
            $file->move(dirname($stash), basename($stash));

            $grid = ImportService::readGrid($stash, $ext);
            $whitelist = ImportService::whitelistFields($menuId);
            $det = ImportService::detectHeader($grid, $whitelist);
            if ($det === null) {
                @unlink($stash);
                $msg = ImportService::headerOnlyNoData($grid, $whitelist)
                    ? '表头能识别，但表头下面没有数据行：请至少填一行再上传'
                    : '未识别到表头：请确保首行使用与字段名匹配的列名（至少 2 列命中）';
                return json(['status' => '01', 'msg' => $msg]);
            }
            // 映射级校验（重名列等）提前到上传阶段：否则用户要走到"映射确认"才被拒，白填一遍
            try {
                ImportService::buildMapping($det['header'], $whitelist);
            } catch (\base\ImportCellException $e) {
                @unlink($stash);
                return json(['status' => '01', 'msg' => $e->getMessage()]);
            }
            // 模板命中（menu_id+hash）：命中后免映射确认，数据区行直接可用
            $template = ImportService::matchTemplate($menuId, $det['hash']);
            // 数据区行（startLine 起，数组下标 startLine-1 起）
            $rows = array_slice($grid, $det['startLine'] - 1);
            $preview = array_slice($rows, 0, 5);

            return json([
                'status'  => '00',
                'data'    => [
                    'menu_id'    => $menuId,
                    'stash'      => $key,
                    'ext'        => $ext,
                    'file_name'  => $file->getOriginalName(),
                    'hash'       => $det['hash'],
                    'header_mode' => $det['mode'] ?? 'whitelist',
                    'header'     => $det['header'],
                    'start_line' => $det['startLine'],
                    'total_rows' => count($rows),
                    'preview'    => $preview,
                    'template'   => $template ? [
                        'id'    => $template['id'],
                        'name'  => (string) $template['name'],
                        'map'   => json_decode((string) ($template['mapping_json'] ?? '[]'), true) ?: [],
                        'mode'  => (int) ($template['mode'] ?? 1),
                    ] : null,
                ],
            ]);
        } catch (\Throwable $e) {
            return json(['status' => '01', 'msg' => '解析失败：' . $e->getMessage()]);
        }
    }

    /**
     * 第 2 步：确认映射并建任务（人工纠正 overrides + 可选存模板；onMissingRef create 勾选落地）
     * POST: menu_id/hash/stash/ext/file_name/start_line/map_json(人工终稿，含 ref.create)/save_template(0|1)/mode
     */
    public function confirm(): Json
    {
        try {
            $menuId = input('post.menu_id');
            $stashKey = (string) input('post.stash');
            $ext = (string) input('post.ext');
            // map_json 为 JSON 文本：raw 读取（null 过滤器），避免任何默认过滤破坏引号
            $mapJson = (string) $this->request->post('map_json', '', null);
            $startLine = (int) input('post.start_line');
            $hash = (string) input('post.hash');
            $fileName = (string) input('post.file_name');
            $saveTemplate = (int) input('post.save_template', 0);
            $map = json_decode($mapJson, true);
            if (!is_array($map)) {
                return json(['status' => '01', 'msg' => '映射数据格式错误（' . mb_substr($mapJson, 0, 120) . '…）']);
            }
            $stash = $this->stashDir() . '/' . $stashKey . '.' . $ext;
            if (!is_file($stash)) {
                return json(['status' => '01', 'msg' => '文件已过期，请重新上传']);
            }
            $wb = ImportService::readWorkbook($stash, $ext);
            $grid = $wb['grid'];
            $rows = array_slice($grid, $startLine - 1);
            $sheetName = (string) $wb['sheet'];

            // 幂等（D6，2026-11-25）：同文件（sha256）对同一菜单已成功导入过 → 拒绝，保证二次导入 0 变更。
            // 指纹在后端从暂存文件重算，不信任前端；force=1 可越过（不给 UI 入口）。
            $fileHash = (string) hash_file('sha256', $stash);
            if ($fileHash !== '' && !(int) input('post.force', 0)) {
                $dup = \data\model\ImportLog::where('menu_id', $menuId)
                    ->where('file_hash', $fileHash)->where('status', 1)
                    ->where('delete_time', 'exp', \think\facade\Db::raw('is null'))
                    ->order('id', 'desc')->find();
                if ($dup) {
                    @unlink($stash);
                    return json(['status' => '01', 'data' => ['duplicate' => true, 'log_id' => $dup['id']],
                        'msg' => '该文件已于 ' . date('Y-m-d H:i', (int) $dup['create_time'])
                            . ' 导入过（批次 #' . $dup['id'] . '，成功 ' . (int) $dup['success_rows']
                            . ' 行），本次未做任何变更。如确需重导，请使用「忽略重复检测」。']);
                }
            }

            // 模板存取（可选保存，供二次上传 0 配置极速通道；mode2 需 update_key 唯一键）
            $templateId = null;
            $mode = (int) input('post.mode', 1);
            $updateKey = (string) input('post.update_key', '');
            if ($saveTemplate) {
                $templateId = ImportService::saveTemplate(
                    $menuId, $hash, $map, array_column($map, 'title'), $startLine,
                    ['mode' => $mode, 'update_key' => $updateKey, 'path' => $fileName, 'remark' => '导入向导保存']
                );
            }
            $taskKey = ImportService::createTask(
                $menuId, $rows, $map, $templateId, $fileName, (session('sys.user_id') ?: 0), $startLine,
                $mode, $updateKey,
                ['file_hash' => $fileHash, 'sheet_name' => $sheetName, 'client_ip' => (string) $this->request->ip()]
            );
            @unlink($stash); // 建任务后暂存文件使命完成

            return json(['status' => '00', 'data' => [
                'task_key' => $taskKey, 'total_rows' => count($rows),
                'mode' => $mode, 'update_key' => $updateKey,
            ]]);
        } catch (\Throwable $e) {
            return json(['status' => '01', 'msg' => '确认失败：' . $e->getMessage()]);
        }
    }

    /** 第 3 步：执行一页（前端轮询 page 0..N-1，finished=true 即完成） */
    public function execute(): Json
    {
        try {
            $taskKey = (string) input('post.task_key');
            $page = max(0, (int) input('post.page', 0));
            $r = ImportService::executePage($taskKey, $page);
            return json(['status' => '00', 'data' => $r]);
        } catch (\Throwable $e) {
            return json(['status' => '01', 'msg' => '执行失败：' . $e->getMessage()]);
        }
    }

    /** 第 4 步：收尾汇总（落 cd_import_log；返回成功/失败/自动建计数与错误明细） */
    public function finish(): Json
    {
        try {
            $taskKey = (string) input('post.task_key');
            $r = ImportService::finish($taskKey);
            return json(['status' => '00', 'data' => $r]);
        } catch (\Throwable $e) {
            return json(['status' => '01', 'msg' => '收尾失败：' . $e->getMessage()]);
        }
    }

    /** 下载空表头模板（按白名单列生成 xlsx；decision q6） */
    public function template()
    {
        try {
            $menuId = input('get.src_menu_id');
            $this->assertMenuImportable($menuId);
            // 动作级模板绑定（`config.import_template`，2026-10-11）：入口控制器把绑定值透传到向导页，
            // 向导页下载时带 `&template=<名>` ⇒ 这里按名取该模板的表头快照出表（不存在/重名 fail-closed）。
            $tplName = trim((string) input('get.template', ''));
            $headerOverride = $tplName === '' ? null : ImportService::templateHeaderByName($menuId, $tplName);
            $path = ImportService::buildTemplateXlsx($menuId, $headerOverride);
            $name = '导入模板_' . $menuId . '.xlsx';
            $response = download($path, $name);
            // 下载后清理临时文件
            register_shutdown_function(function () use ($path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            });
            return $response;
        } catch (\Throwable $e) {
            return json(['status' => '01', 'msg' => '模板生成失败：' . $e->getMessage()]);
        }
    }

    /** 下载失败行清单（P3：读 cd_import_log.error_json 生成 xlsx，供对照原文件修正后重导） */
    public function errorFile()
    {
        try {
            $taskKey = (string) input('get.task_key');
            $log = ImportLog::where('task_key', $taskKey)->find();
            if (!$log) {
                throw new \InvalidArgumentException('导入批次不存在（可能已清理）');
            }
            $errors = json_decode((string) ($log['error_json'] ?? ''), true) ?: [];
            if (isset($errors['errors']) && is_array($errors['errors'])) {
                $silent = $errors;
                $errors = $silent['errors'];
                if (!empty($silent['skipped']) && is_array($silent['skipped'])) {
                    $errors = array_merge($errors, $silent['skipped']);
                }
            }
            if (empty($errors)) {
                throw new \InvalidArgumentException('该批次无失败行记录');
            }
            $path = ImportService::buildErrorXlsx($errors);
            $name = '导入失败清单_' . $taskKey . '.xlsx';
            $response = download($path, $name);
            register_shutdown_function(function () use ($path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            });
            return $response;
        } catch (\Throwable $e) {
            return json(['status' => '01', 'msg' => $e->getMessage()]);
        }
    }
}
