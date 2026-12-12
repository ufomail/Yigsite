<?php

namespace base;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use think\facade\Db;
use think\Response;
use data\model\Field as MetaField;
use data\model\ExportTemplate;

/**
 * gtsys 通用导出引擎（模板驱动，对照导入引擎 ImportService 同构设计）
 *
 * 设计要点：
 *   - 模板归属 menu_id（菜单级），存列快照（columns_json）+ 导出格式（csv/xlsx）；
 *     无模板时回退"默认列"——cd_field.export_show=1（与生成器 generateExportColumns 同语义，
 *     老数据无 export_show 键时回退 is_field=1），格式恒 csv，行为与历史产物一致（零回归）。
 *   - 取数复用目标菜单数据服务 allList()（全量、过滤软删），where 由控制器/生成器组装
 *     （选中行 ids + 当前列表搜索条件），引擎不重复造规则。
 *   - 输出：csv（UTF-8 BOM，防 Excel 中文乱码）/ xlsx（PhpSpreadsheet）。
 *
 * 红线：本引擎只经数据模型/数据服务访问数据；模板表 cd_export_template 经
 * data\model\ExportTemplate。
 */
class ExportService
{
    /** 支持的导出格式 */
    private const FORMATS = ['csv', 'xlsx'];

    // ============================================================
    // 1. 默认导出列（无模板时的列定义，语义与生成器 generateExportColumns 对齐）
    // ============================================================

    /**
     * 默认导出列：field => 表头名
     *   - 优先 export_show=1 的字段（含主键）；
     *   - 仅当整表从未配置 export_show（老数据无键）→ 回退 is_field=1 全部字段；
     *   - 显式全部关闭（export_show 全 0）→ 空数组（调用方回退主键，宁缺勿猜）。
     * @return array<string,string>
     */
    public static function defaultColumns($menuId): array
    {
        $fields = MetaField::where('menu_id', $menuId)
            ->where('delete_time', 'exp', Db::raw('is null'))
            ->order('sortid asc, id asc')
            ->select()
            ->toArray();

        $cols = [];
        $hasExportFlag = false;
        foreach ($fields as $f) {
            $exportShow = $f['export_show'] ?? null;
            if ($exportShow !== null) {
                $hasExportFlag = true;
                if ((int) $exportShow === 1) {
                    $cols[(string) $f['field']] = (string) ($f['name'] ?: $f['field']);
                }
            }
        }
        if (!$hasExportFlag) {
            $cols = [];
            foreach ($fields as $f) {
                if (!empty($f['is_field'])) {
                    $cols[(string) $f['field']] = (string) ($f['name'] ?: $f['field']);
                }
            }
        }
        return $cols;
    }

    // ============================================================
    // 2. 模板 CRUD（cd_export_template，菜单级）
    // ============================================================

    /**
     * 指定菜单的启用模板列表（供导出面板下拉，status=1）
     * @return array<int,array{id:int,name:string,format:string,columns_json:string}>
     */
    public static function listTemplates($menuId): array
    {
        return ExportTemplate::where('menu_id', $menuId)
            ->where('status', 1)
            ->where('delete_time', 'exp', Db::raw('is null'))
            ->order('id asc')
            ->select()
            ->toArray();
    }

    /**
     * 取模板（校验归属 menu_id，防止跨菜单串用）
     * @throws \InvalidArgumentException 模板不存在/不属于该菜单
     */
    public static function getTemplate($menuId, $templateId): array
    {
        $tpl = ExportTemplate::where('id', $templateId)
            ->where('delete_time', 'exp', Db::raw('is null'))
            ->find();
        if (!$tpl) {
            throw new \InvalidArgumentException(ui_lang('ui_expmsg_tpl_missing', '导出模板不存在'));
        }
        // 两侧统一转字符串比较：主键可能是自增 int，也可能是 ULID 字符串（char(26)）。
        // 只转一侧会让 `!==` 恒真 → 永远误报「不属于当前菜单」。
        if ((string) $tpl['menu_id'] !== (string) $menuId) {
            throw new \InvalidArgumentException(ui_lang('ui_expmsg_tpl_other_menu', '导出模板不属于当前菜单'));
        }
        return $tpl->toArray();
    }

    /**
     * 按**模板名**解析模板 id（动作级模板绑定 `config.export_template` 的解析入口，2026-10-11）
     *
     * 为什么按名、不按 id：模板主键是 **ULID**（跨库不可移植）—— 配方重放/迁库后，同一个 id 可能指向
     * 别的模板、或根本不存在，而**表现为"导出了别的列"且全程无报错**。模板名是业务可读键，与
     * `import_templates[]` 配方段"用标题做可移植引用"的既有惯例同源。
     *
     * ⚠ 数据层**没有 (menu_id, name) 唯一索引**（2026-10-11 实测 `cd_export_template` 只有 PRIMARY）
     * ⇒ 命中 0 条或 **>1 条都 fail-closed**，绝不"随便挑一条"。重名属元数据事故，点名 id 让用户去重。
     *
     * 口径与 `getTemplate()` 保持同源：只过滤软删、**不看 status**（停用模板若已被动作引用，仍按引用执行，
     * 与"运行期传 template_id 也不校验 status"的既有行为一致）。
     *
     * @param mixed  $menuId 归属菜单（ULID/自增均可）
     * @param string $name   模板名（去除首尾空白后比较）
     * @return string 模板 id
     * @throws \InvalidArgumentException 模板不存在 / 同名多条
     */
    public static function templateIdByName($menuId, string $name): string
    {
        $rows = ExportTemplate::where('menu_id', $menuId)
            ->where('name', trim($name))
            ->where('delete_time', 'exp', Db::raw('is null'))
            ->field('id')
            ->select()
            ->toArray();
        if (count($rows) === 0) {
            throw new \InvalidArgumentException(
                ui_lang('ui_expmsg_tpl_name_missing', '导出模板不存在（或已删除）：') . trim($name)
            );
        }
        if (count($rows) > 1) {
            throw new \InvalidArgumentException(
                ui_lang('ui_expmsg_tpl_name_dup', '导出模板名在本菜单下不唯一，请先改名去重：') . trim($name)
                . '（' . implode('、', array_column($rows, 'id')) . '）'
            );
        }
        return (string) $rows[0]['id'];
    }

    /**
     * 保存/新建模板（menu_id 归属校验由调用方保证）
     * @param $menuId  归属菜单
     * @param string $name    模板名
     * @param array  $columns 列定义（field => 表头名，保持定义顺序）
     * @param string $format  导出格式 csv/xlsx
     * @param string $remark  备注
     * @param int    $status  启用状态 1/0
     * @param $id      模板 id（>0 时更新，否则新增）
     * @param array  $extra   附加字段（file 型：template_type/template_file/template_meta）
     * @return int 模板 id
     */
    public static function saveTemplate($menuId, string $name, array $columns, string $format = 'csv', string $remark = '', int $status = 1, $id = 0, array $extra = []): int|string
    {
        $name = trim($name);
        if ($name === '') {
            throw new \InvalidArgumentException(ui_lang('ui_glmsg_name_empty', '模板名不能为空'));
        }
        $format = strtolower($format);
        if (!in_array($format, self::FORMATS, true)) {
            throw new \InvalidArgumentException(ui_lang('ui_expmsg_bad_format', '不支持的导出格式：') . $format);
        }
        if (empty($columns) && empty($extra['template_file'])) {
            throw new \InvalidArgumentException(ui_lang('ui_msg_pick_column', '请至少选择一列导出'));
        }
        $data = [
            'menu_id'      => $menuId,
            'name'         => $name,
            'status'       => $status ? 1 : 0,
            'format'       => $format,
            'columns_json' => json_encode($columns, JSON_UNESCAPED_UNICODE),
            'remark'       => $remark,
        ];
        foreach ($extra as $k => $v) {
            $data[$k] = $v;
        }
        if (!($id === null || $id === '' || $id === 0 || $id === '0')) {
            $data['id'] = $id;
            ExportTemplate::update($data);
            return $id;
        }
        return ExportTemplate::create($data)->id;
    }

    /** 删除模板（软删；归属校验由调用方保证） */
    public static function deleteTemplate($templateId): void
    {
        ExportTemplate::destroy($templateId);
    }

    // ============================================================
    // 3. 导出执行
    // ============================================================

    /**
     * 解析导出方案：列定义 + 格式（模板优先，无模板回退默认列 csv）
     * @param $menuId     目标菜单
     * @param $templateId 模板 id（<=0 用默认列）
     * @param string $pkField    主键列名（列定义空时回退）
     * @return array{columns:array<string,string>, format:string}
     * @throws \InvalidArgumentException 模板归属不符
     */
    public static function resolveExport($menuId, $templateId, string $pkField = 'id'): array
    {
        $columns = self::defaultColumns($menuId);
        $format  = 'csv';
        if (!($templateId === null || $templateId === '' || $templateId === 0 || $templateId === '0')) {
            $tpl = self::getTemplate($menuId, $templateId);
            $tplCols = json_decode((string) ($tpl['columns_json'] ?? ''), true);
            if (is_array($tplCols) && !empty($tplCols)) {
                $columns = $tplCols;
            }
            $format = in_array(strtolower((string) ($tpl['format'] ?? '')), self::FORMATS, true)
                ? strtolower((string) $tpl['format'])
                : 'csv';
        }
        if (empty($columns)) {
            $columns = [$pkField => $pkField];
        }
        return ['columns' => $columns, 'format' => $format];
    }

    /**
     * 执行导出：解析列（模板列 或 默认列）+ 取数 + 按格式输出
     * 控制器薄壳需在 $params 中按列表搜索条件组装 where（选中行 ids 等），
     * 并自行处理多语言字段值覆写（FieldLang），引擎不重复造规则。
     * 模板为 file 型（上传样例 Excel）时走 exportFromFile（打开模板填值输出）。
     * @param $menuId     目标菜单
     * @param $templateId 模板 id（<=0 时用默认列 csv，向后兼容）
     * @param array  $params     取数参数（where/order，控制器按列表搜索条件组装）
     * @param string $pkField    主键列名（列定义空时回退）
     * @param array|null $rows   已取数的数据行（薄壳已取数时传入，避免重复查询；null 则引擎取数）
     * @param string|null $templateName 动作级绑定的模板名（`config.export_template`，2026-10-11）：
     *        **null = 未配置**（用 `$templateId`，历史行为）；**非空 = 固定该模板**（按名解析，fail-closed）；
     *        **空串 = 强制默认列**（即使菜单有模板也不用，用于"这个按钮就是导全部列"）。
     *        非 null 时**优先于** `$templateId`（前端仍可传 `template_name` 覆盖 config 默认值）。
     * @return Response 文件流响应
     * @throws \InvalidArgumentException 菜单无服务/模板归属不符/绑定的模板名不存在或重名
     */
    public static function export($menuId, $templateId, array $params = [], string $pkField = 'id', ?array $rows = null, ?string $templateName = null): Response
    {
        // 动作级模板绑定优先（config.export_template 生成期落进薄壳，作为运行期默认值）
        if ($templateName !== null) {
            $templateId = $templateName === '' ? 0 : self::templateIdByName($menuId, $templateName);
        }
        $service = ImportService::targetServiceClass($menuId);
        // file 型模板：不解析列，取数后直接按模板文件填值
        if (!($templateId === null || $templateId === '' || $templateId === 0 || $templateId === '0')) {
            $tpl = self::getTemplate($menuId, $templateId);
            if ((string) ($tpl['template_type'] ?? '') === 'file') {
                $rows = $rows ?? $service::allList($params)->toArray();
                return self::exportFromFile($tpl, $rows);
            }
        }
        $resolved = self::resolveExport($menuId, $templateId, $pkField);
        $rows = $rows ?? $service::allList($params)->toArray();

        // 2026-11-18 第 13 轮评审（经理 P1-4）：导出文件里的外键与枚举此前是**原值**，
        // CSV 里"所属墓区=11 / 墓位状态=3"，园里拿去做台账要人工二次翻译。
        // 与打印共用 base\FieldTranslator（同一份 cd_field 字典口径）。
        $rows = \base\FieldTranslator::rows((string) $menuId, $rows);

        return $resolved['format'] === 'xlsx'
            ? self::buildXlsxResponse($resolved['columns'], $rows)
            : self::buildCsvResponse($resolved['columns'], $rows);
    }

    /**
     * 导出结果超上限的友好提示（2026-10-21）
     *
     * 背景：大表（parts 的 tou 库 92 万~651 万行）点「导出」且不加筛选时，控制器会把整表
     * `allList()` 读进内存 —— 128M 直接 OOM，浏览器只看到 500/空页（实测 5 个菜单全中）。
     * 所以生成器在取数**之前**先数一遍行数，超 `base.export_max_rows` 就走到这里。
     *
     * 为什么返回 HTML 而不是 JSON：导出是浏览器直接打开的下载入口（`window.open`），
     * 用户需要一句看得懂的话；用 JSON 只会显示成一串文本。
     *
     * @param int $total 当前筛选结果行数
     * @param int $max   单次上限（config('base.export_max_rows')）
     */
    public static function tooMany(int $total, int $max): Response
    {
        $html = '<!DOCTYPE html><html lang="zh-cn"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
            . '<title>导出数据量超出上限</title>'
            . '<style>body{font-family:system-ui,-apple-system,"Microsoft YaHei",sans-serif;'
            . 'background:#f5f7fa;margin:0;padding:40px 16px;color:#333}'
            . '.box{max-width:720px;margin:0 auto;background:#fff;border:1px solid #e5e7eb;'
            . 'border-radius:10px;padding:28px 32px;box-shadow:0 2px 8px rgba(0,0,0,.04)}'
            . 'h1{font-size:18px;margin:0 0 14px;color:#c0392b}'
            . 'p{line-height:1.9;margin:8px 0;font-size:14px}'
            . '.num{color:#c0392b;font-weight:600}'
            . '.tip{color:#8a94a6;font-size:13px;margin-top:16px}</style></head><body><div class="box">'
            . '<h1>导出数据量超出单次上限</h1>'
            . '<p>当前筛选结果 <span class="num">' . number_format($total) . '</span> 行，'
            . '超过单次导出上限 <span class="num">' . number_format($max) . '</span> 行。</p>'
            . '<p>请先用搜索条件缩小范围，或勾选需要导出的行后再导出。</p>'
            . '<p class="tip">全量导出（流式）方案尚未提供；当前上限可在系统配置键 '
            . '<code>base.export_max_rows</code> 调整。</p>'
            . '</div></body></html>';

        return response($html)->header(['Content-Type' => 'text/html; charset=utf-8']);
    }

    /**
     * 拼 CSV 内容字符串：UTF-8 BOM + 表头 + 数据行（与历史产物一致）
     * @param array $columns field => 表头名
     * @return string CSV 文本（含 BOM）
     */
    public static function buildCsvContent(array $columns, array $rows): string
    {
        $csv = "\xEF\xBB\xBF";
        $fp = fopen('php://temp', 'r+');
        fwrite($fp, $csv);
        fputcsv($fp, array_values($columns), ',', '"', '\\');
        foreach ($rows as $row) {
            $line = [];
            foreach (array_keys($columns) as $field) {
                $line[] = $row[$field] ?? '';
            }
            fputcsv($fp, $line, ',', '"', '\\');
        }
        rewind($fp);
        $csv = stream_get_contents($fp);
        fclose($fp);
        return $csv;
    }

    /**
     * 拼 CSV 下载响应（薄壳，内容经 buildCsvContent）
     * @param array $columns field => 表头名
     */
    public static function buildCsvResponse(array $columns, array $rows): Response
    {
        $csv = self::buildCsvContent($columns, $rows);
        return response($csv)->header([
            'Content-Type'        => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="export_' . date('YmdHis') . '.csv"',
        ]);
    }

    /**
     * 生成 XLSX 临时文件，返回绝对路径（调用方负责输出/清理）
     * @param array $columns field => 表头名
     * @return string 临时文件绝对路径
     */
    public static function buildXlsxPath(array $columns, array $rows): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        // 表头
        $colIdx = 1;
        foreach (array_values($columns) as $name) {
            $sheet->setCellValueExplicit(
                $sheet->getCellByColumnAndRow($colIdx, 1)->getCoordinate(),
                (string) $name,
                \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING
            );
            $colIdx++;
        }
        // 数据行
        $r = 2;
        foreach ($rows as $row) {
            $c = 1;
            foreach (array_keys($columns) as $field) {
                $sheet->setCellValueExplicit(
                    $sheet->getCellByColumnAndRow($c, $r)->getCoordinate(),
                    (string) ($row[$field] ?? ''),
                    \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING
                );
                $c++;
            }
            $r++;
        }
        // 表头加粗 + 列宽自适应
        $sheet->getStyle($sheet->getCellByColumnAndRow(1, 1)->getCoordinate()
            . ':' . $sheet->getCellByColumnAndRow(count($columns), 1)->getCoordinate())
            ->getFont()->setBold(true);
        $colIdx = 1;
        foreach (array_keys($columns) as $field) {
            $sheet->getColumnDimensionByColumn($colIdx)->setAutoSize(true);
            $colIdx++;
        }

        $writer = new XlsxWriter($spreadsheet);
        $tmp = tempnam(sys_get_temp_dir(), 'exp');
        $path = $tmp . '.xlsx';
        @unlink($tmp);
        $writer->save($path);
        $spreadsheet->disconnectWorksheets();
        return $path;
    }

    /**
     * 拼 XLSX 下载响应（薄壳，文件经 buildXlsxPath；输出后自动清理）
     * @param array $columns field => 表头名
     */
    public static function buildXlsxResponse(array $columns, array $rows): Response
    {
        $path = self::buildXlsxPath($columns, $rows);
        $response = download($path, 'export_' . date('YmdHis') . '.xlsx');
        register_shutdown_function(function () use ($path) {
            if (is_file($path)) {
                @unlink($path);
            }
        });
        return $response;
    }

    // ============================================================
    // 4. 文件式导出模板（上传带格式的 Excel，按占位符填值输出）
    // ============================================================

    /** 单条占位符正则：{字段标识}（含列表循环标记 {#rows} / {/rows}） */
    private const PH_REGEX = '/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/';

    /** 列表循环区起始标记单元格文本（含其后的列占位符行） */
    private const ROWS_OPEN = '{#rows}';
    private const ROWS_CLOSE = '{/rows}';

    /**
     * 解析上传的模板 Excel：扫描占位符与循环区，生成净化版模板文件 + 位置表
     *
     * 规则：
     *   - `{字段}`：单条占位符（表单/单据式），记录坐标 [sheetIdx, cell, field]；
     *   - `{#rows}` 行 / `{/rows}` 行：列表循环区边界，两行之间（不含边界）的每一行都是
     *     列占位符行，按行复制填多行数据（首行样式为基准）。
     *   - 未知字段标识抛错（防静默失效）。
     *
     * @param string $srcPath 上传的原始模板文件路径（.xlsx）
     * @param $menuId  目标菜单（校验占位符字段属于该菜单）
     * @return array{file:string, meta:array} 净化版文件路径 + 位置表（可 json 存 template_meta）
     * @throws \InvalidArgumentException 无占位符/字段不合法
     */
    public static function parseTemplateFile(string $srcPath, $menuId): array
    {
        $reader = new XlsxReader();
        $reader->setReadDataOnly(false); // 保留样式，生成净化版
        $spreadsheet = $reader->load($srcPath);

        $fields = MetaField::where('menu_id', $menuId)
            ->where('delete_time', 'exp', Db::raw('is null'))
            ->column('field');

        $meta = ['placeholders' => [], 'loops' => []];
        $found = false;
        $sheets = $spreadsheet->getSheetNames();
        foreach ($sheets as $si => $sheetName) {
            $sheet = $spreadsheet->getSheet($si);
            $highestRow = $sheet->getHighestDataRow();
            $highestCol = $sheet->getHighestDataColumn();
            $colCount = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($highestCol);

            // 行级扫描：收集单条占位符 + 定位循环区
            $row = 1;
            while ($row <= $highestRow) {
                $cellTexts = [];
                for ($c = 1; $c <= $colCount; $c++) {
                    $cellTexts[$c] = (string) $sheet->getCellByColumnAndRow($c, $row)->getValue();
                }
                $line = implode('|', $cellTexts);

                // 循环区起始：{#rows} 单独在单元格里
                if (strpos($line, self::ROWS_OPEN) !== false) {
                    $loopStartRow = $row + 1; // 数据起始行（边界下一行）
                    $loopCols = [];           // 数据行每列占位符字段
                    $closeRow = 0;
                    $r = $loopStartRow;
                    while ($r <= $highestRow) {
                        $rCellTexts = [];
                        for ($c = 1; $c <= $colCount; $c++) {
                            $rCellTexts[$c] = (string) $sheet->getCellByColumnAndRow($c, $r)->getValue();
                        }
                        $rLine = implode('|', $rCellTexts);
                        if (strpos($rLine, self::ROWS_CLOSE) !== false) {
                            $closeRow = $r;
                            break;
                        }
                        // 该行含列占位符 → 记录列 → 字段映射
                        foreach ($rCellTexts as $c => $v) {
                            if (preg_match(self::PH_REGEX, $v, $m)) {
                                $field = $m[1];
                                self::assertFieldInMenu($field, $fields, $menuId);
                                $loopCols[$c] = $field;
                                $found = true;
                            }
                        }
                        $r++;
                    }
                    if ($closeRow === 0) {
                        throw new \InvalidArgumentException(ui_lang('ui_expmsg_loop_no_end', '模板循环区缺少 {/rows} 结束标记'));
                    }
                    $meta['loops'][] = [
                        'sheet' => $si,
                        'sheet_name' => $sheetName,
                        'start_row' => $loopStartRow,
                        'end_row' => $closeRow - 1, // 数据占位符行
                        'cols' => $loopCols,        // col => field
                    ];
                    $row = $closeRow + 1;
                    continue;
                }

                // 单条占位符
                foreach ($cellTexts as $c => $v) {
                    if (preg_match(self::PH_REGEX, $v, $m)) {
                        $field = $m[1];
                        self::assertFieldInMenu($field, $fields, $menuId);
                        $meta['placeholders'][] = [
                            'sheet' => $si,
                            'sheet_name' => $sheetName,
                            'cell' => \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c) . $row,
                            'col' => $c,
                            'row' => $row,
                            'field' => $field,
                        ];
                        $found = true;
                    }
                }
                $row++;
            }
        }

        if (!$found) {
            $spreadsheet->disconnectWorksheets();
            throw new \InvalidArgumentException(ui_lang('ui_expmsg_no_placeholder', '模板文件中未识别到占位符（形如 {name} / {price}，列表循环用 {#rows}...{/rows}）'));
        }

        // 生成净化版：占位符文本清空（保留样式/布局/合并），写临时文件
        // 单条占位符**不清空**（保留"编号 {code}"等原文本，导出时内插替换值）；
        // 循环区占位符列清空（导出时整格填值），循环区边界标记清除。
        foreach ($sheets as $si => $sheetName) {
            $sheet = $spreadsheet->getSheet($si);
            foreach ($meta['loops'] as $lp) {
                if ((int) $lp['sheet'] === $si) {
                    // 循环区：清空起始/结束标记所在单元格 + 数据占位符行单元格
                    $sheet->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(1) . ($lp['start_row'] - 1), '');
                    $sheet->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(1) . ($lp['end_row'] + 1), '');
                    for ($r = $lp['start_row']; $r <= $lp['end_row']; $r++) {
                        foreach ($lp['cols'] as $c => $f) {
                            $sheet->setCellValue(
                                \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c) . $r,
                                ''
                            );
                        }
                    }
                }
            }
        }

        $dir = runtime_path() . 'export-template';
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $tmp = tempnam(sys_get_temp_dir(), 'exptpl');
        $outPath = $tmp . '.xlsx';
        @unlink($tmp);
        $writer = new XlsxWriter($spreadsheet);
        $writer->save($outPath);
        $spreadsheet->disconnectWorksheets();

        return ['file' => $outPath, 'meta' => $meta];
    }

    /**
     * 按文件式模板导出：打开净化版模板，填值输出
     * @param array $tpl 模板记录（含 template_file/template_meta）
     * @param array $rows 数据行
     * @return Response 文件流响应
     */
    public static function exportFromFile(array $tpl, array $rows): Response
    {
        $outPath = self::fillTemplateFile($tpl, $rows);
        $response = download($outPath, 'export_' . date('YmdHis') . '.xlsx');
        register_shutdown_function(function () use ($outPath) {
            if (is_file($outPath)) {
                @unlink($outPath);
            }
        });
        return $response;
    }

    /**
     * 打开净化版模板，按 meta 位置表填值，输出临时文件路径
     * @return string 填值后的临时 xlsx 路径（调用方负责输出/清理）
     */
    public static function fillTemplateFile(array $tpl, array $rows): string
    {
        $tplPath = (string) ($tpl['template_file'] ?? '');
        if ($tplPath === '' || !is_file($tplPath)) {
            throw new \InvalidArgumentException(ui_lang('ui_expmsg_file_missing', '模板文件缺失，请重新上传模板'));
        }
        $meta = json_decode((string) ($tpl['template_meta'] ?? ''), true);
        if (!is_array($meta)) {
            throw new \InvalidArgumentException(ui_lang('ui_expmsg_meta_missing', '模板元数据缺失，请重新上传模板'));
        }

        $reader = new XlsxReader();
        $reader->setReadDataOnly(false);
        $spreadsheet = $reader->load($tplPath);

        // 单条占位符填值（首行数据）：内插替换，保留单元格其他文本/样式
        $singleRow = $rows[0] ?? [];
        foreach ($meta['placeholders'] ?? [] as $ph) {
            $sheet = $spreadsheet->getSheet((int) $ph['sheet']);
            $cellValue = (string) $sheet->getCell($ph['cell'])->getValue();
            // 该单元格里所有 {field} 占位符 → 值（支持一个单元格多个占位符）
            $replaced = preg_replace_callback(self::PH_REGEX, function ($m) use ($singleRow) {
                return (string) ($singleRow[$m[1]] ?? '');
            }, $cellValue);
            $sheet->setCellValue($ph['cell'], $replaced);
        }

        // 列表循环区：首行样式为基准，复制行 + 逐行填值
        foreach ($meta['loops'] ?? [] as $lp) {
            $sheet = $spreadsheet->getSheet((int) $lp['sheet']);
            $startRow = (int) $lp['start_row'];
            $endRow = (int) $lp['end_row'];
            $cols = (array) $lp['cols'];
            $dataRows = array_values($rows);

            // 数据区行数 = 循环占位符行数（模板预画的行），逐行填；数据超出则复制最后一行样式
            $tplDataRows = $endRow - $startRow + 1;
            for ($i = 0; $i < count($dataRows); $i++) {
                $targetRow = $startRow + $i;
                if ($targetRow > $endRow) {
                    // 超出预画行数：复制最后一行的样式再填
                    $srcRow = $endRow;
                    $sheet->insertNewRowBefore($targetRow, 1);
                    self::copyRowStyle($sheet, $srcRow, $targetRow, $cols);
                    $endRow++;
                }
                foreach ($cols as $c => $field) {
                    $sheet->setCellValue(
                        \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c) . $targetRow,
                        (string) ($dataRows[$i][$field] ?? '')
                    );
                }
            }
        }

        $tmp = tempnam(sys_get_temp_dir(), 'expf');
        $outPath = $tmp . '.xlsx';
        @unlink($tmp);
        $writer = new XlsxWriter($spreadsheet);
        $writer->save($outPath);
        $spreadsheet->disconnectWorksheets();
        return $outPath;
    }

    /** 校验占位符字段属于目标菜单（防模板字段失效静默） */
    private static function assertFieldInMenu(string $field, array $fields, $menuId): void
    {
        if (!in_array($field, $fields, true)) {
            throw new \InvalidArgumentException(
                "模板占位符字段「{$field}」不属于该菜单（menu_id={$menuId}）的可导出字段"
            );
        }
    }

    /**
     * 复制一行的样式到另一行（循环区超行时基准样式延续）
     * @param \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet
     */
    private static function copyRowStyle($sheet, int $srcRow, int $dstRow, array $cols): void
    {
        foreach ($cols as $c => $field) {
            $srcStyle = $sheet->getCellByColumnAndRow($c, $srcRow)->getStyle();
            $dstStyle = $sheet->getCellByColumnAndRow($c, $dstRow)->getStyle();
            // 复制字体/对齐/边框/填充（保留数字格式）
            $dstStyle->getFont()->setName((string) $srcStyle->getFont()->getName());
            $dstStyle->getFont()->setSize($srcStyle->getFont()->getSize());
            $dstStyle->getFont()->setBold($srcStyle->getFont()->getBold());
            $dstStyle->getFont()->setItalic($srcStyle->getFont()->getItalic());
            $dstStyle->getFont()->setColor($srcStyle->getFont()->getColor());
            $dstStyle->getAlignment()->setHorizontal($srcStyle->getAlignment()->getHorizontal());
            $dstStyle->getAlignment()->setVertical($srcStyle->getAlignment()->getVertical());
            $dstStyle->getAlignment()->setWrapText($srcStyle->getAlignment()->getWrapText());
            // 复制四周边框样式
            foreach (['left', 'right', 'top', 'bottom'] as $side) {
                $srcBorder = $srcStyle->getBorders()->{'get' . ucfirst($side)}();
                $dstBorder = $dstStyle->getBorders()->{'get' . ucfirst($side)}();
                $dstBorder->setBorderStyle($srcBorder->getBorderStyle());
                $dstBorder->getColor()->setARGB((string) $srcBorder->getColor()->getARGB());
            }
            $dstStyle->getFill()->setFillType($srcStyle->getFill()->getFillType());
            if ($srcStyle->getFill()->getFillType() === \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID) {
                $dstStyle->getFill()->getStartColor()->setARGB((string) $srcStyle->getFill()->getStartColor()->getARGB());
            }
            $dstStyle->getNumberFormat()->setFormatCode((string) $srcStyle->getNumberFormat()->getFormatCode());
            // 复制行高（若源行有显式行高）
            $dim = $sheet->getRowDimension($srcRow);
            if ($dim->getRowHeight() > 0) {
                $sheet->getRowDimension($dstRow)->setRowHeight($dim->getRowHeight());
            }
        }
    }
}