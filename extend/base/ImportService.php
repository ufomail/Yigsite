<?php

namespace base;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use think\facade\Cache;
use think\facade\Db;
use data\model\Field as MetaField;
use data\model\Menu as MetaMenu;
use data\model\Table as MetaTable;
use data\model\ImportTemplate;
use data\model\ImportLog;

/**
 * gtsys 通用 Excel 批量导入引擎（模板驱动，P0：mode1 仅新增）
 *
 * 设计文档：docs/excel-batch-import-design.md（2026-09-09 六问已拍板）。
 * 与 qipeima 的差异要点：
 *   - 表头/字段自动映射：以目标菜单 cd_field 元数据（白名单列）为基准，表头行取
 *     "与白名单 name 命中数最高且 >=2" 的一行，杜绝跨主体串模板（menu_id+hash 双过滤）；
 *   - 写库：逐行转换后调用目标菜单数据层 Service::add（复用校验/自动字段/is_sys/软删语义），
 *     不落中间临时表——解析行分片存 cache，executePage 分批消费，错误行回执；
 *   - mode1 = 仅新增；mode2（按 update_key 查重后新增或更新）留 P1；
 *   - onMissingRef：按名称自动建字典/外键引用行（P0 实现，默认关，见 resolveRefId）。
 *
 * 红线：本引擎只经数据模型/数据层 Service 访问数据；禁止 db() 直查业务表；
 * 引擎自身运行表（cd_import_template/cd_import_log）经 data\model\ImportTemplate/ImportLog。
 */
class ImportService
{
    /** 可导入列排除的类型（sysfield 类型号）：主键/密码/图片文件族/系统自动维护 */
    private const EXCLUDE_TYPES = [22, 11, 10, 13, 14, 15, 18, 19, 20, 23, 24];

    /** 表头定位扫描最大行数（表头上方杂讯容忍上限） */
    private const HEADER_SCAN_LIMIT = 30;

    /** 回退启发式（非空列数）定位表头的最低列数：低于此列数不可能是数据表头 */
    private const FALLBACK_MIN_COLS = 3;

    /** 单页执行行数 */
    public const PAGE_SIZE = 50;

    /** 任务缓存过期秒数（默认 1 小时） */
    public const CACHE_TTL = 3600;

    /** 单文件大小上限（字节）：超过直接拒，避免解析期吃满内存 */
    private const MAX_FILE_BYTES = 20971520; // 20MB
    /** xlsx 压缩包条目数上限（正常 xlsx 通常 < 50） */
    private const MAX_ZIP_ENTRIES = 2000;
    /** xlsx 解压后总字节上限 */
    private const MAX_ZIP_UNCOMPRESSED = 209715200; // 200MB

    // ============================================================
    // 1. 元数据：可导入白名单列
    // ============================================================

    /**
     * 目标菜单可导入字段白名单（引擎推导，不改 cd_field）：
     *   is_field=1（主定义物理列）、is_post=1（表单可录入 → 允许业务层写入）、
     *   type 不在排除集（主键/密码/图片文件/系统自动维护）。
     * @param $menuId 目标菜单 menu_id
     * @return array<int,array> 白名单字段行（含 id/field/name/type/datatype/config/rule/unique/not_empty…）
     */
    public static function whitelistFields($menuId): array
    {
        $fields = MetaField::where('menu_id', $menuId)
            ->where('delete_time', 'exp', Db::raw('is null'))
            ->order('sortid asc, id asc')
            ->select()
            ->toArray();

        $out = [];
        foreach ($fields as $f) {
            if (empty($f['is_field']) || empty($f['is_post'])) {
                continue;
            }
            $type = (int) ($f['type'] ?? 0);
            if (in_array($type, self::EXCLUDE_TYPES, true)) {
                continue;
            }
            $f['field'] = (string) ($f['field'] ?? '');
            if ($f['field'] === '') {
                continue;
            }
            // 字段级引用声明：cd_field.config 为 JSON 且含 import_ref 键
            // （P1 试点：外键存 id 列声明 Excel 名称列对应的来源表，见 docs/excel-batch-import-design.md §4.4）
            // 例：{"import_ref":{"table_id":41,"name_field":"name","pk_field":"id","create":false}}
            $cfgRaw = trim((string) ($f['config'] ?? ''));
            if ($cfgRaw !== '' && ($cfgRaw[0] === '{' || $cfgRaw[0] === '[')) {
                $cfgJson = json_decode($cfgRaw, true);
                if (is_array($cfgJson) && isset($cfgJson['import_ref']) && is_array($cfgJson['import_ref'])) {
                    $f['import_ref'] = $cfgJson['import_ref'];
                }
            }
            $out[] = $f;
        }
        return $out;
    }

    // ============================================================
    // 2. Excel 解析 / 表头定位 / hash
    // ============================================================

    /**
     * 解析上传文件为**语义规范化后**的文本网格
     *
     * 2026-11-25 保真改造。原实现 `toArray(null, true, false, false)` 取的是原始值，
     * 于是：日期格式单元格 → Excel 序列号（45292）、百分比 → 0.155、长数字 → 1.23E+17，
     * 这些值原样穿过 transformValue 落库 ⇒ 静默错数据（MySQL 侧实测：'45292' 存成
     * 0000-00-00 00:00:00）。现改为逐格按「单元格类型 + 数字格式」语义化：
     *
     *   - 日期格式单元格 → `Y-m-d H:i:s`（按工作簿 1900/1904 日历换算）
     *   - 百分比单元格   → 显示值（0.155 存 15.5，契约：按用户看到的数落库）
     *   - 数字           → 文本化且**禁用科学计数**（长整型揭示精度已丢，交由 transformValue 判定）
     *   - 合并单元格     → 按左上值向整片区域展开（Excel 只在左上格存值）
     *   - 多工作表       → 自动选"非空行最多"的一张（说明页在前也能取到数据页）
     *   - CSV            → 编码探测（BOM/UTF-8/GB18030），不再假定 UTF-8
     *   - 全角/不换行空格 → 半角后再 trim
     *
     * @param string $filePath 服务器临时/已存文件路径
     * @param string $ext      扩展名（xlsx/xls/csv，小写）
     * @return array<int,array<int,string>> 0 基二维：行 → 列 → 文本
     * @throws \InvalidArgumentException 扩展名不支持/读取失败/超行数上限
     */
    public static function readGrid(string $filePath, string $ext): array
    {
        return self::readWorkbook($filePath, $ext)['grid'];
    }

    /**
     * 读工作簿并语义化，额外返回选中表名、原始网格与编码（供溯源/独立读器对照）
     *
     * @return array{sheet:string,sheet_index:int,sheet_count:int,encoding:string,grid:array,raw_grid:array}
     */
    public static function readWorkbook(string $filePath, string $ext): array
    {
        $ext = strtolower($ext);
        if (!in_array($ext, ['xlsx', 'xls', 'csv'], true)) {
            throw new \InvalidArgumentException(ui_lang('ui_impmsg_file_type', '仅支持 .xlsx/.xls/.csv 文件'));
        }
        $encoding = '';
        // 压缩炸弹/超大文件预检（2026-11-25）：必须在 IOFactory 解压**之前**拦住，
        // 否则一个 10MB 的 xlsx 能把内存吃干（zip 解压比可达 1000:1）。
        self::guardFileSize($filePath, $ext);
        try {
            $reader = IOFactory::createReaderForFile($filePath);
            // 2026-11-25：**不能** setReadDataOnly(true)。该模式会丢弃单元格样式，
            // 于是日期格式与百分比格式全部读不到（getNumberFormat 只剩 General），
            // 日期退化成序列号 45292、百分比退化成 0.155 —— 正是要修的静默错数据。
            // 代价是解析更慢/内存更高，但 5000 行上限内可接受。
            if ($ext === 'csv') {
                // 2026-11-25：原来硬编码 UTF-8，中文 Windows 版 Excel 另存的 CSV 默认 GBK ⇒ 整表乱码。
                // 改为按字节探测：BOM / 合法 UTF-8 / 否则按 GB18030（GBK 超集）解码。
                $encoding = self::detectCsvEncoding($filePath);
                if (method_exists($reader, 'setInputEncoding')) {
                    $reader->setInputEncoding($encoding);
                }
            }
            $book = $reader->load($filePath);
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException(ui_lang('ui_impmsg_parse_failed', 'Excel 解析失败：') . $e->getMessage());
        }

        $sheetCount = $book->getSheetCount();
        $sheetIndex = self::pickDataSheetIndex($book);
        $ws = $book->getSheet($sheetIndex);
        $sheetName = (string) $ws->getTitle();

        $raw = $ws->toArray(null, true, false, false);
        if (count($raw) > 5000) {
            throw new \InvalidArgumentException(ui_lang('ui_impmsg_row_limit', '行数超过 5000 上限'));
        }

        // 合并单元格：Excel 只在左上格存值，其余为 null。按左上值展开到整片区域，
        // 否则"分类"竖合并的后续行会静默丢值（实测 x05：3 行只剩 1 行有分类）。
        $mergeFill = self::buildMergeFill($ws);

        $grid = [];
        $rawGrid = [];
        foreach ($raw as $r => $cells) {
            $row = [];
            $rawRow = [];
            $notEmpty = false;
            foreach ((array) $cells as $c => $cell) {
                $rawRow[] = $cell === null ? '' : (string) $cell;
                $key = $r . ':' . $c;
                if (isset($mergeFill[$key])) {
                    $v = $mergeFill[$key];
                } elseif ($cell === null || $cell === '') {
                    $v = '';
                } elseif (is_int($cell) || is_float($cell)) {
                    // 只有**真正的数字单元格**才走格式判定：toArray(formatData=false) 对数字返回
                    // int/float，对文本返回 string。若用 is_numeric() 判断，文本单元格 "1.23E+17"
                    // 会被误当数字转成 123000000000000000 —— 那是把用户的文本改坏了。
                    $v = self::numericCellToText($ws, $r, $c, $cell);
                } else {
                    $v = self::normalizeText((string) $cell);
                }
                if ($v !== '') {
                    $notEmpty = true;
                }
                $row[] = $v;
            }
            if ($notEmpty) {
                $grid[] = $row;
                $rawGrid[] = $rawRow;
            }
        }

        return [
            'sheet' => $sheetName,
            'sheet_index' => $sheetIndex,
            'sheet_count' => $sheetCount,
            'encoding' => $encoding,
            'grid' => $grid,
            'raw_grid' => $rawGrid,
        ];
    }

    /**
     * 原始网格（不做任何语义化），仅供独立读器逐格对照（A2 验收）
     *
     * @return array<int,array<int,string>>
     */
    public static function readGridRaw(string $filePath, string $ext): array
    {
        return self::readWorkbook($filePath, $ext)['raw_grid'];
    }

    /** 选"非空行最多"的工作表：说明页/汇总页通常行少，数据页行多 */
    private static function pickDataSheetIndex(Spreadsheet $book): int
    {
        $best = 0;
        $bestRows = -1;
        foreach ($book->getAllSheets() as $i => $ws) {
            $n = 0;
            foreach ($ws->toArray(null, true, false, false) as $r) {
                foreach ((array) $r as $cell) {
                    if ($cell !== null && trim((string) $cell) !== '') {
                        $n++;
                        break;
                    }
                }
            }
            if ($n > $bestRows) {
                $bestRows = $n;
                $best = $i;
            }
        }
        return $best;
    }

    /**
     * 合并区域展开表：返回 "行下标:列下标"(0 基) → 左上格文本
     *
     * @return array<string,string>
     */
    private static function buildMergeFill($ws): array
    {
        $fill = [];
        $ranges = method_exists($ws, 'getMergeCells') ? $ws->getMergeCells() : [];
        foreach ($ranges as $range) {
            $parts = explode(':', (string) $range);
            $start = $parts[0];
            $end = $parts[1] ?? $parts[0];
            try {
                [$sc, $sr] = Coordinate::coordinateFromString($start);
                [$ec, $er] = Coordinate::coordinateFromString($end);
            } catch (\Throwable $e) {
                continue;
            }
            $top = self::normalizeText((string) $ws->getCell($start)->getValue());
            $scI = Coordinate::columnIndexFromString($sc) - 1;
            $ecI = Coordinate::columnIndexFromString($ec) - 1;
            for ($r = (int) $sr - 1; $r <= (int) $er - 1; $r++) {
                for ($c = $scI; $c <= $ecI; $c++) {
                    if ($r === (int) $sr - 1 && $c === $scI) {
                        continue; // 左上格本身按正常逻辑取值
                    }
                    $fill[$r . ':' . $c] = $top;
                }
            }
        }
        return $fill;
    }

    /**
     * 数字单元格 → 文本：先看数字格式，是日期就换算、是百分比就 ×100，其余禁用科学计数
     */
    private static function numericCellToText($ws, int $r, int $c, $value): string
    {
        $code = '';
        try {
            $ref = Coordinate::stringFromColumnIndex($c + 1) . ($r + 1);
            $code = (string) $ws->getCell($ref)->getStyle()->getNumberFormat()->getFormatCode();
        } catch (\Throwable $e) {
            $code = '';
        }
        if ($code !== '' && self::isDateFormatCode($code)) {
            try {
                // 1904 日历不用手工补 1462 天：PhpSpreadsheet 的 Xlsx/Xls 读取器已按
                // workbookPr@date1904 换算过（实测 43830 → 2024-01-01；再加 1462 会变成 2028）。
                // 2026-11-25 实测纠正，原注释"1904 不支持"是错的。
                $dt = ExcelDate::excelToDateTimeObject((float) $value);
                return $dt->format('Y-m-d H:i:s');
            } catch (\Throwable $e) {
                return self::numToText($value);
            }
        }
        if ($code !== '' && strpos($code, '%') !== false) {
            // 百分比：Excel 存 0.155、显示 15.50% —— 按显示值落库（契约 §2.3）
            return self::numToText((float) $value * 100);
        }
        return self::numToText($value);
    }

    /** 数字 → 文本，禁止科学计数（长整型仍会暴露精度丢失，由 transformValue 判定拒收） */
    private static function numToText($v): string
    {
        if (is_int($v)) {
            return (string) $v;
        }
        $f = (float) $v;
        if (abs($f) >= 1e15) {
            return sprintf('%.0F', $f);
        }
        $s = rtrim(rtrim(sprintf('%.10F', $f), '0'), '.');
        return $s === '-0' ? '0' : $s;
    }

    /** 数字格式代码是否日期/时间格式（去引号字面量与方括号段后看占位符） */
    private static function isDateFormatCode(string $code): bool
    {
        $c = preg_replace('/"[^"]*"/', '', $code);
        $c = preg_replace('/\[[^\]]*\]/', '', (string) $c);
        return (bool) preg_match('/[ymdhs]/i', (string) $c);
    }

    /** 文本规范化：全角空格/不换行空格 → 半角，去首尾空白 */
    public static function normalizeText(string $v): string
    {
        $v = str_replace(["\u{00A0}", "\u{3000}"], ' ', $v);
        return trim($v);
    }

    /** CSV 编码探测：BOM → UTF-8；合法 UTF-8 → UTF-8；否则 GB18030（GBK 超集） */
    private static function detectCsvEncoding(string $path): string
    {
        $bytes = (string) file_get_contents($path);
        if (substr($bytes, 0, 3) === "\xEF\xBB\xBF") {
            return 'UTF-8';
        }
        if ($bytes !== '' && !mb_check_encoding($bytes, 'UTF-8')) {
            return 'GB18030';
        }
        return 'UTF-8';
    }

    /**
     * 文件安全预检（2026-11-25）：大小上限 + zip 条目数 + 解压后总量
     *
     * 为什么必须在 IOFactory 之前：xlsx 是 zip，压缩比可到 1000:1，一个几百 KB 的包能把
     * PHP 内存吃干。这里只读中央目录（statIndex），不解压内容，代价可忽略。
     */
    private static function guardFileSize(string $path, string $ext): void
    {
        $size = @filesize($path);
        if ($size !== false && $size > self::MAX_FILE_BYTES) {
            throw new ImportCellException(
                ImportCellException::E_FILE_UNSAFE,
                '文件超过 ' . (self::MAX_FILE_BYTES / 1048576) . 'MB 上限，已拒绝解析；请拆分后再导入。'
            );
        }
        if (strtolower($ext) !== 'xlsx') {
            return;
        }
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return; // 打不开就交给 IOFactory 报"解析失败"，不在这里抢错误信息
        }
        $entries = (int) $zip->numFiles;
        $total = 0;
        for ($i = 0; $i < $entries; $i++) {
            $stat = $zip->statIndex($i);
            $total += (int) ($stat['size'] ?? 0);
            if ($total > self::MAX_ZIP_UNCOMPRESSED) {
                break;
            }
        }
        $zip->close();
        if ($entries > self::MAX_ZIP_ENTRIES) {
            throw new ImportCellException(
                ImportCellException::E_FILE_UNSAFE,
                "压缩包条目过多（{$entries} 个，上限 " . self::MAX_ZIP_ENTRIES . '），疑似压缩炸弹，已拒绝解析。'
            );
        }
        if ($total > self::MAX_ZIP_UNCOMPRESSED) {
            throw new ImportCellException(
                ImportCellException::E_FILE_UNSAFE,
                '解压后超过 ' . (self::MAX_ZIP_UNCOMPRESSED / 1048576) . 'MB，疑似压缩炸弹，已拒绝解析。'
            );
        }
    }

    /** 页脚/合计行判定：首个非空单元格命中合计词表（仅用于数据区末行） */    public static function isFooterRow(array $row): bool
    {
        $words = ['合计', '总计', '小计', '总合计', '共计', 'total', 'subtotal', 'sum'];
        foreach ((array) $row as $cell) {
            $v = self::normalizeText((string) $cell);
            if ($v === '') {
                continue;
            }
            return in_array(mb_strtolower($v), $words, true);
        }
        return false;
    }


    /**
     * 表头行定位 + hash + 数据起始行（两段式）
     *
     * 第一段（白名单命中，推荐）：前 HEADER_SCAN_LIMIT 行中取"与可导入字段 name/field 命中数
     * 最高且 >=2"的一行作表头——语义准确，抗标题行/合并表头等杂讯。
     * 第二段（非空列数启发式兜底，qipeima 思路）：第一段无命中时，说明表头与字段元数据不对应
     * （自由格式/未按字段名命名），退而取扫描窗内"非空单元格数最多且 >= FALLBACK_MIN_COLS"的行
     * 作表头（表头行通常列数最全；标题行/说明行列少）。此模式自动映射全不命中，需用户在向导
     * 手动逐列选择目标字段（映射确认步已支持下拉）。
     * 两段共用：数据起始行 = 表头行之后第一个非空行（start_line 真正生效）；hash 去空 join(',') md5。
     *
     * @return array{headerRow:int,header:array<int,string>,startLine:int,hash:string,mode:string}|null
     *         mode = whitelist（白名单命中）| fallback（列数启发式兜底）；均失败返回 null
     */
    public static function detectHeader(array $grid, array $whitelist): ?array
    {
        $names = [];
        foreach ($whitelist as $f) {
            $n = trim((string) ($f['name'] ?? ''));
            if ($n !== '') {
                $names[$n] = true;
            }
            // 别名：字段标识也参与命中（便于表头用英文/拼音字段名）
            $field = trim((string) ($f['field'] ?? ''));
            if ($field !== '') {
                $names[$field] = true;
            }
        }
        $limit = min(self::HEADER_SCAN_LIMIT, count($grid));

        // —— 第一段：白名单命中 ——
        $best = null;   // {row, hits, cells}
        for ($i = 0; $i < $limit; $i++) {
            $row = $grid[$i];
            $hits = 0;
            foreach ($row as $cell) {
                $c = trim((string) $cell);
                if ($c === '' || !isset($names[$c])) {
                    continue;
                }
                $hits++;
            }
            if ($hits >= 2 && ($best === null || $hits > $best['hits'])) {
                $best = ['row' => $i, 'hits' => $hits, 'cells' => $row];
            }
        }
        $mode = 'whitelist';

        // —— 第二段：白名单未命中 → 非空列数启发式兜底（qipeima 思路：首个非空列数达下限的行即表头） ——
        if ($best === null) {
            $best = null;
            for ($i = 0; $i < $limit; $i++) {
                $cols = 0;
                foreach ($grid[$i] as $cell) {
                    if (trim((string) $cell) !== '') {
                        $cols++;
                    }
                }
                if ($cols >= self::FALLBACK_MIN_COLS) {
                    // 首个"宽度足够"的行即表头（表头先于数据出现；合并标题行通常只有 1 个非空列，
                    // 列数不足被跳过）；其后是否有数据由下方 startLine 检测兜底
                    $best = ['row' => $i, 'hits' => 0, 'cells' => $grid[$i]];
                    break;
                }
            }
            if ($best === null) {
                return null; // 扫描窗内无非空列数达下限的行，不可能是数据表
            }
            $mode = 'fallback';
        }

        // 表头文本列：whitelist 模式遇空即止（连续列惯例）；fallback 模式保留到最后一个非空列
        // （自由表头可能中间有空列占位，截断会丢列）
        $header = [];
        $foundEmpty = false;
        foreach ($best['cells'] as $cell) {
            $c = trim((string) $cell);
            if ($mode === 'whitelist' && $c === '') {
                break;
            }
            if ($c !== '') {
                $foundEmpty = false;
            } elseif ($mode === 'fallback') {
                $foundEmpty = true; // fallback：中间空列也保留占位（title ''），仅修剪行尾空列
            }
            $header[] = $c;
        }
        if ($mode === 'fallback' && $foundEmpty) {
            // 去掉行尾连续空列占位
            while ($header && end($header) === '') {
                array_pop($header);
            }
        }
        if (count($header) === 0) {
            return null;
        }
        // hash：与 qipeima 一致（trim+去空 join(',')）；menu_id+hash 双过滤防串模板
        $hash = md5(implode(',', $header));
        // 数据起始行：表头行后第一个非空行（Excel 1 基行号 = 数组下标 + 1）
        $startLine = null;
        for ($i = $best['row'] + 1; $i < count($grid); $i++) {
            foreach ($grid[$i] as $cell) {
                if (trim((string) $cell) !== '') {
                    $startLine = $i + 1;
                    break 2;
                }
            }
        }
        if ($startLine === null) {
            return null; // 表头下无数据
        }
        return [
            'headerRow' => $best['row'] + 1,
            'header'    => $header,
            'startLine' => $startLine,
            'hash'      => $hash,
            'mode'      => $mode,
        ];
    }

    /**
     * 「表头能识别、但没有数据行」判定（2026-11-25）
     *
     * 为什么单独一个方法：detectHeader 在"表头下无数据"时返回 null，与"根本没有表头"同码，
     * 于是用户只填了表头就来上传时，看到的是"未识别到表头"——完全误导。上传入口据此给准确提示。
     */
    public static function headerOnlyNoData(array $grid, array $whitelist): bool
    {
        if (!$grid) {
            return false;
        }
        $names = [];
        foreach ($whitelist as $f) {
            foreach ([$f['name'] ?? '', $f['field'] ?? ''] as $n) {
                $n = trim((string) $n);
                if ($n !== '') {
                    $names[$n] = true;
                }
            }
        }
        $limit = min(self::HEADER_SCAN_LIMIT, count($grid));
        $bestRow = null;
        $bestHits = 0;
        for ($i = 0; $i < $limit; $i++) {
            $hits = 0;
            foreach ($grid[$i] as $cell) {
                $c = trim((string) $cell);
                if ($c !== '' && isset($names[$c])) {
                    $hits++;
                }
            }
            if ($hits >= 2 && $hits > $bestHits) {
                $bestHits = $hits;
                $bestRow = $i;
            }
        }
        if ($bestRow === null) {
            // 兜底：宽度足够但不命中字段名
            for ($i = 0; $i < $limit; $i++) {
                $cols = 0;
                foreach ($grid[$i] as $cell) {
                    if (trim((string) $cell) !== '') {
                        $cols++;
                    }
                }
                if ($cols >= self::FALLBACK_MIN_COLS) {
                    $bestRow = $i;
                    break;
                }
            }
        }
        if ($bestRow === null) {
            return false;
        }
        for ($i = $bestRow + 1; $i < count($grid); $i++) {
            foreach ($grid[$i] as $cell) {
                if (trim((string) $cell) !== '') {
                    return false; // 下面有数据
                }
            }
        }
        return true;
    }

    // ============================================================
    // 3. 自动映射（列序数组）
    // ============================================================

    /**
     * 表头列 → 白名单字段自动映射（列序数组，引擎唯一消费格式）
     * 打分：精确 name / field 命中 > 模糊包含；无匹配列 field=null（导入时忽略该列）。
     * @param array<int,string> $header    表头文本
     * @param array<int,array>  $whitelist 白名单字段
     * @return array<int,array{col:int,title:string,field:?string,name:?string}>
     */
    public static function buildMapping(array $header, array $whitelist): array
    {
        $map = [];
        foreach ($header as $col => $title) {
            $hit = null; // {f, score}
            foreach ($whitelist as $f) {
                $score = 0;
                if (trim((string) ($f['name'] ?? '')) === $title) {
                    $score = 3;
                } elseif (trim((string) ($f['field'] ?? '')) === $title) {
                    $score = 3;
                } else {
                    $fn = trim((string) ($f['name'] ?? ''));
                    if ($fn !== '' && strpos($fn, $title) !== false) {
                        $score = 1; // 表头是字段名的子串（含去空格等近似由用户纠正）
                    }
                }
                if ($score > 0 && ($hit === null || $score > $hit['score'])) {
                    $hit = ['f' => $f, 'score' => $score];
                }
            }
            if ($hit !== null) {
                $item = [
                    'col'   => $col,
                    'title' => $title,
                    'field' => $hit['f']['field'],
                    'name'  => $hit['f']['name'],
                ];
                // 命中字段带 import_ref（config JSON 声明）→ 随映射输出，执行时按"名称→id"转换
                if (!empty($hit['f']['import_ref'])) {
                    $item['ref'] = $hit['f']['import_ref'];
                }
                $map[] = $item;
            } else {
                $map[] = ['col' => $col, 'title' => $title, 'field' => null, 'name' => null];
            }
        }

        // 重名列检测（2026-11-25）：两列都叫「文本框」时，两列会映射到同一字段，
        // 执行时后者覆盖前者 —— 静默丢一列数据。宁可拒收并让用户改名。
        $seen = [];
        $dups = [];
        foreach ($map as $m) {
            if ($m['field'] === null) {
                continue;
            }
            if (isset($seen[$m['field']])) {
                $dups[] = '第 ' . ($seen[$m['field']] + 1) . ' 列与第 ' . ($m['col'] + 1) . ' 列都映射到「' . (string) $m['name'] . '」';
            } else {
                $seen[$m['field']] = (int) $m['col'];
            }
        }
        if ($dups) {
            throw new ImportCellException(
                ImportCellException::E_HEADER_DUPLICATE,
                '表头有重复列：' . implode('；', $dups) . '。请把其中一列改名后再上传（否则一列数据会被另一列覆盖）。',
                ['raw' => implode(',', array_column($map, 'title')), 'expected' => '每列对应不同字段']
            );
        }
        return $map;
    }

    /**
     * 把一列行数据按映射转成"目标字段 => 原始文本"（未转换，供向导预览/模板展示）
     */
    public static function rowsToAssoc(array $rows, array $map): array
    {
        $out = [];
        foreach ($rows as $r) {
            $item = [];
            foreach ($map as $m) {
                if ($m['field'] === null) {
                    continue;
                }
                $item[$m['field']] = (string) ($r[$m['col']] ?? '');
            }
            $out[] = $item;
        }
        return $out;
    }

    // ============================================================
    // 4. 模板存取（cd_import_template：menu_id+hash 唯一，双重过滤）
    // ============================================================

    /**
     * 命中模板：menu_id + hash + status=1（软删自动过滤）
     * @return array|null 模板行（含映射 json/start_line/mode 等），无命中返回 null
     */
    public static function matchTemplate($menuId, string $hash): ?array
    {
        $row = ImportTemplate::where('menu_id', $menuId)
            ->where('hash', $hash)
            ->where('status', 1)
            ->find();
        return $row ? $row->toArray() : null;
    }

    /**
     * 保存/更新模板（upsert：menu_id+hash 唯一）
     * @param $menuId   归属菜单
     * @param string         $hash     表头指纹
     * @param array          $map      列序映射
     * @param array          $header   表头文本快照
     * @param int            $startLine 数据起始行（Excel 1 基）
     * @param array          $extra    附加字段（name/mode/path/update_key/remark 等）
     * @return int 模板 id
     */
    public static function saveTemplate($menuId, string $hash, array $map, array $header, int $startLine, array $extra = []): int|string
    {
        $mode = (int) ($extra['mode'] ?? 1);
        $updateKey = trim((string) ($extra['update_key'] ?? ''));
        if ($mode === 2) {
            if ($updateKey === '') {
                throw new \InvalidArgumentException(ui_lang('ui_impmsg_mode2_key', '保存 mode2 模板需指定匹配键 update_key'));
            }
            self::ensureMode2KeyValid($menuId, $updateKey);
        }
        $data = [
            'menu_id'      => $menuId,
            'hash'         => $hash,
            'name'         => (string) ($extra['name'] ?? mb_substr(implode('_', array_slice($header, 0, 3)), 0, 100)),
            'mode'         => $mode,
            'status'       => (int) ($extra['status'] ?? 1),
            'path'         => (string) ($extra['path'] ?? ''),
            'header'       => json_encode($header, JSON_UNESCAPED_UNICODE),
            'start_line'   => $startLine,
            'mapping_json' => json_encode($map, JSON_UNESCAPED_UNICODE),
            'update_key'   => $updateKey,
            'remark'       => (string) ($extra['remark'] ?? ''),
            'create_time'  => time(),
            'update_time'  => time(),
        ];
        // upsert：命中 (menu_id,hash) 则更新（保留 id），否则新增
        $exist = ImportTemplate::where('menu_id', $menuId)->where('hash', $hash)->find();
        if ($exist) {
            unset($data['create_time']);
            $exist->save($data);
            return $exist->id;
        }
        return ImportTemplate::create($data)->id;
    }

    // ============================================================
    // 5. 值转换（按目标 cd_field.type 分派；写库前完成，失败进回执）
    // ============================================================

    /**
     * 单个值按目标字段转换（保真契约 §2 的落点）
     *
     * 2026-11-25 由「宽松强转」改为「要么正确、要么拒收」：
     *   旧：`(int)'12.7'` = 12、`(int)'约500'` = 0、日期原样返回 → 全靠 MySQL 隐式转换，
     *       非严格模式下静默吞掉（实测存成 0 / 0000-00-00）。
     *   新：整数必须字面是整数、小数必须字面是数字、日期必须可解析；不满足抛
     *       ImportCellException（带错误码），由 executePage 记入回执，该行不入库。
     *
     * @param array  $f    白名单字段行
     * @param string $raw  语义化后的单元格文本（readWorkbook 产出）
     * @return mixed 转换后存储值；拒收抛 ImportCellException
     * @throws ImportCellException 值不满足契约
     */
    public static function transformValue(array $f, string $raw): mixed
    {
        $raw = self::normalizeText($raw);
        $type = (int) ($f['type'] ?? 0);
        $name = (string) ($f['name'] ?? '');
        $field = (string) ($f['field'] ?? '');
        $config = (string) ($f['config'] ?? '');

        if ($raw === '') {
            // 空值语义：可空字段留 null（非空由 Service 校验兜底）
            return null;
        }
        // 占位符只对数值/日期列视为空；文本列里的 "-" 是真实内容，不能吞
        if (in_array($type, [2, 3, 9], true) && self::isNullPlaceholder($raw)) {
            return null;
        }

        // 静态选项族（开关/单选/复选/下拉静态 config）：Excel 中文名 → 存储值反查
        if (in_array($type, [8, 6, 7, 5], true) && $config !== '') {
            $val = self::staticOptionReverse($config, $raw);
            if ($val === null) {
                throw new ImportCellException(
                    ImportCellException::E_OPTION_NOT_FOUND,
                    ui_lang('ui_impmsg_opt_pre', '选项「') . $raw . ui_lang('ui_impmsg_opt_mid', '」不在配置内（字段：') . $name . ui_lang('ui_impmsg_paren', '）'),
                    ['field' => $field, 'raw' => $raw, 'expected' => $config]
                );
            }
            return $val;
        }

        if ($type === 2) {
            return self::toInteger($name, $field, $raw);
        }
        if ($type === 3) {
            return self::toDecimal($name, $field, $raw);
        }
        if ($type === 9) {
            return self::toDateTime($name, $field, $raw);
        }

        // 文本族：≥16 位纯数字说明该格曾是数字单元格，Excel 已按双精度存过 —— 精度不可恢复，
        // 与其把 123456789012345678 写成 123456789012345680，不如拒收并让用户把列设为文本
        if (preg_match('/^\d{16,}$/', $raw)) {
            throw new ImportCellException(
                ImportCellException::E_NUMBER_PRECISION_RISK,
                ui_lang('ui_impmsg_precision_risk', '该列是文本，但这个值有 16 位以上数字，已被 Excel 当作数字截断精度；请把该列设为「文本」格式后重新导出（字段：') . $name . ui_lang('ui_impmsg_paren', '）'),
                ['field' => $field, 'raw' => $raw, 'expected' => '原样文本']
            );
        }

        // 其余文本/长文本/其它类型：原样文本（is_post=1 的类型已保证可写）
        return $raw;
    }

    /** 数值/日期列的"空"占位符（文本列不适用） */
    public static function isNullPlaceholder(string $raw): bool
    {
        static $set = null;
        if ($set === null) {
            $set = ['-', '--', '—', '——', '–', '/', '\\', '无', '空', 'n/a', 'na', 'null', 'nil', 'none'];
        }
        return in_array(mb_strtolower($raw), $set, true);
    }

    /** 整数：必须字面是整数（允许千分位/空格），否则拒收 */
    private static function toInteger(string $name, string $field, string $raw): int
    {
        $s = str_replace([',', '，', ' '], '', $raw);
        if (!preg_match('/^-?\d+$/', $s)) {
            throw new ImportCellException(
                ImportCellException::E_INT_NOT_INTEGER,
                ui_lang('ui_impmsg_int_bad', '该列是整数，但填的是「') . $raw . ui_lang('ui_impmsg_int_bad_suf', '」，无法无损转换（字段：') . $name . ui_lang('ui_impmsg_paren', '）'),
                ['field' => $field, 'raw' => $raw, 'expected' => '整数']
            );
        }
        return (int) $s;
    }

    /** 小数：允许千分位与货币符号/单位，其他字符拒收 */
    private static function toDecimal(string $name, string $field, string $raw): float
    {
        $s = str_replace([',', '，', ' ', '¥', '￥', '$'], '', $raw);
        $s = (string) preg_replace('/(元|圆|CNY|RMB)$/iu', '', $s);
        if ($s === '' || !is_numeric($s)) {
            throw new ImportCellException(
                ImportCellException::E_DECIMAL_NOT_NUMBER,
                ui_lang('ui_impmsg_dec_bad', '该列是数字，但填的是「') . $raw . ui_lang('ui_impmsg_dec_bad_suf', '」，无法无损转换（字段：') . $name . ui_lang('ui_impmsg_paren', '）'),
                ['field' => $field, 'raw' => $raw, 'expected' => '数字']
            );
        }
        return (float) $s;
    }

    /** 日期：接受 Y-m-d / Y/m/d / 带时分秒 / 中文年月日；纯数字视为歧义（可能是序列号）拒收 */
    private static function toDateTime(string $name, string $field, string $raw): string
    {
        $s = str_replace(['/', '年', '月'], '-', $raw);
        $s = str_replace(['日'], '', $s);
        if (preg_match('/^\d{4}-\d{1,2}-\d{1,2}([ T]\d{1,2}:\d{1,2}(:\d{1,2})?)?$/', $s)) {
            $ts = strtotime($s);
            if ($ts !== false) {
                return date('Y-m-d H:i:s', $ts);
            }
        }
        if (is_numeric($raw)) {
            throw new ImportCellException(
                ImportCellException::E_DATE_AMBIGUOUS_NUMBER,
                ui_lang('ui_impmsg_date_num', '该列是日期，但填的是纯数字「') . $raw . ui_lang('ui_impmsg_date_num_suf', '」（可能是 Excel 序列号），语义无法判定；请把单元格设为日期格式（字段：') . $name . ui_lang('ui_impmsg_paren', '）'),
                ['field' => $field, 'raw' => $raw, 'expected' => '日期']
            );
        }
        throw new ImportCellException(
            ImportCellException::E_DATE_UNRECOGNIZED,
            ui_lang('ui_impmsg_date_bad', '该列是日期，但填的是「') . $raw . ui_lang('ui_impmsg_date_bad_suf', '」，无法识别（字段：') . $name . ui_lang('ui_impmsg_paren', '）'),
            ['field' => $field, 'raw' => $raw, 'expected' => '日期']
        );
    }

    /**
     * config 两段制「名|值」反向查表：Excel 中文名 → 存储值（每行一对，分项走 split_option_lines）
     * @return string|null 未命中返回 null
     */
    public static function staticOptionReverse(string $config, string $name): ?string
    {
        $name = trim($name);
        foreach (split_option_lines($config) as $pair) {
            $pair = trim($pair);
            if ($pair === '') {
                continue;
            }
            $parts = explode('|', $pair);
            if (count($parts) >= 2 && trim($parts[0]) === $name) {
                return trim($parts[1]);
            }
        }
        return null;
    }

    // ============================================================
    // 6. 引用解析 + onMissingRef 自动建行（默认关）
    // ============================================================

    /**
     * 解析引用值（外键存 id 场景）：按名称查来源表 id；缺失且开启自动建行（onMissingRef）
     * 时自动新增来源行并回填 id（P0 已拍板实现，默认关）。
     *
     * ref 配置（模板映射项 / 动作 config 传入）：
     *   [
     *     'table_id'   => 来源 cd_table.id（必需；须已 gen data，名称列建议唯一），
     *     'name_field' => 来源名称列（默认 'name'），
     *     'pk_field'   => 来源主键（默认 'id'），
     *     'create'     => bool 缺失时是否自动建行（onMissingRef 开关，默认 false）
     *   ]
     * 安全口径：自动建仅当来源"按名称列查询为空"时执行，INSERT 唯一冲突（并发/重名已存在）
     * 时捕获后重查回填，仍失败则报错进回执——不静默插脏值；自动建行明细由调用方记入回执。
     *
     * @param string        $name     名称文本
     * @param array         $cfg      ref 配置（见上）
     * @param callable|null $resolver 注入用解析器 (string $refName, array $cfg) => int（测试用）
     * @return array{id:int,created:bool} 引用 id 与是否自动新建
     * @throws \InvalidArgumentException 配置缺 table_id / 未命中且不允许自动建 / 自动建失败
     */
    public static function resolveRefId(string $name, array $cfg, ?callable $resolver = null): array
    {
        $name = trim($name);
        if ($name === '') {
            throw new \InvalidArgumentException(ui_lang('ui_impmsg_ref_name_empty', '引用名称为空'));
        }
        $autoCreate = !empty($cfg['create']);

        if ($resolver) {
            // 主键原生类型透传（int 自增 / ULID 串）：强转 int 会把 ULID 截成 1 → 引用指向错误记录
            $id = $resolver($name, $cfg);
            return ['id' => $id, 'created' => false];
        }
        // —— 默认真实解析器：数据模型查询 + 可选自动建 ——
        $tableId = (string) ($cfg['table_id'] ?? '');
        $nameField = (string) ($cfg['name_field'] ?? 'name');
        $pkField = (string) ($cfg['pk_field'] ?? 'id');
        if ($tableId === '' || $tableId === '0') {
            throw new \InvalidArgumentException(ui_lang('ui_impmsg_ref_no_table', '引用配置缺少 table_id'));
        }
        $modelClass = self::modelClassOfTable($tableId);
        $serviceClass = self::serviceClassOfTable($tableId);

        $find = function () use ($modelClass, $nameField, $pkField, $name) {
            $row = $modelClass::where($nameField, $name)->find();
            // 主键原生类型透传（ULID 强转会截成 1）
            return $row ? $row->{$pkField} : null;
        };

        $id = $find();
        if ($id !== null) {
            return ['id' => $id, 'created' => false];
        }
        if (!$autoCreate) {
            throw new \InvalidArgumentException(ui_lang('ui_impmsg_ref_pre', '引用「') . $name . ui_lang('ui_impmsg_ref_suf', '」不存在且未开启自动建行'));
        }
        // onMissingRef 自动建行：INSERT 冲突（并发/重名）捕获后重查回填
        try {
            $serviceClass::add([$nameField => $name]);
        } catch (\Throwable $e) {
            $id = $find(); // 唯一冲突 → 行已被并发写入
            if ($id === null) {
                throw new \InvalidArgumentException(ui_lang('ui_impmsg_autocreate_failed', '自动建行失败：') . self::errText($e));
            }
            return ['id' => $id, 'created' => false];
        }
        $id = $find();
        if ($id === null) {
            throw new \InvalidArgumentException(ui_lang('ui_impmsg_autocreate_no_id', '自动建行后未能解析引用 id'));
        }
        return ['id' => $id, 'created' => true];
    }

    // ============================================================
    // 7. 目标菜单解析与执行（mode1）
    // ============================================================

    /**
     * 解析目标菜单的写库数据服务类名（cd_menu → cd_table → data\service\XxxService）
     * 仅 single 单表可导入；virtual/joins 拒绝。
     * @return string 数据服务类名（如 data\service\TFieldService）
     * @throws \InvalidArgumentException 菜单无表/非单表/无服务
     */
    public static function targetServiceClass($menuId): string
    {
        $menu = MetaMenu::where('menu_id', $menuId)->where('delete_time', 'exp', Db::raw('is null'))->find();
        if (!$menu) {
            throw new \InvalidArgumentException(ui_lang('ui_impmsg_menu_missing_pre', '菜单不存在（menu_id=') . $menuId . ui_lang('ui_impmsg_paren', '）'));
        }
        $tableId = (string) ($menu['table_id'] ?? '');
        // 主键判存在统一走 has_id()（2026-09-26）：ULID 下 `<= 0` 是字符串比较
        if (!has_id($tableId)) {
            throw new \InvalidArgumentException(ui_lang('ui_impmsg_menu_no_table', '菜单未关联数据表，不可导入'));
        }
        return self::serviceClassOfTable($tableId);
    }

    /**
     * 由 cd_table.id 解析数据服务类名（生成器命名规范：`data\service\{表类名}Service`）
     *
     * 表类名走 `base\TableNaming::className()`（2026-10-05 多库收口）：**非默认连接带连接前缀**
     * （如 picpim 的 `test` → `PicpimTestService`）。原先用本地 `studly()` 且不含连接 →
     * 非默认连接的表会推导出默认库同名服务的类名，导入时报"数据服务不存在"（或命中错库的服务）。
     */
    public static function serviceClassOfTable($tableId): string
    {
        $table = MetaTable::find($tableId);
        if (!$table) {
            throw new \InvalidArgumentException(ui_lang('ui_impmsg_table_missing_pre', '数据表不存在（table_id=') . $tableId . ui_lang('ui_impmsg_paren', '）'));
        }
        $full = \base\TableNaming::serviceClass(
            (string) $table['table_name'],
            (string) ($table['connect'] ?? '')
        );
        if (!class_exists($full)) {
            throw new \InvalidArgumentException(ui_lang('ui_impmsg_service_missing_pre', '数据服务不存在：') . $full . ui_lang('ui_impmsg_service_missing_suf', '（请先 gen data）'));
        }
        return $full;
    }

    /** 由 cd_table.id 解析数据模型类名（非默认连接带连接前缀，口径同 serviceClassOfTable） */
    public static function modelClassOfTable($tableId): string
    {
        $table = MetaTable::find($tableId);
        if (!$table) {
            throw new \InvalidArgumentException(ui_lang('ui_impmsg_table_missing_pre', '数据表不存在（table_id=') . $tableId . ui_lang('ui_impmsg_paren', '）'));
        }

        return \base\TableNaming::modelClass(
            (string) $table['table_name'],
            (string) ($table['connect'] ?? '')
        );
    }

    /**
     * mode2 匹配键候选：目标菜单单表的**单字段**唯一键（cd_table.unique_index 单字段且
     * 在导入白名单内；多字段复合唯一不支持单键查重 → 不列入）。供向导"新增或更新"模式下拉。
     */
    public static function uniqueKeyCandidates($menuId): array
    {
        $menu = MetaMenu::where('menu_id', $menuId)->where('delete_time', 'exp', Db::raw('is null'))->find();
        if (!$menu || (string) ($menu['table_id'] ?? '') <= 0) {
            return [];
        }
        $table = MetaTable::find((string) $menu['table_id']);
        if (!$table) {
            return [];
        }
        $uniq = trim((string) ($table['unique_index'] ?? ''));
        if ($uniq === '') {
            return [];
        }
        $parts = array_values(array_filter(array_map('trim', explode('|', $uniq))));
        if (count($parts) !== 1) {
            return []; // 复合唯一（多字段）不能作单键查重
        }
        $whitelist = array_column(self::whitelistFields($menuId), 'field');
        return in_array($parts[0], $whitelist, true) ? [$parts[0]] : [];
    }

    /**
     * mode2 匹配键合法性校验：update_key 须在唯一键候选内，否则拒绝建任务/存模板
     * @throws \InvalidArgumentException
     */
    public static function ensureMode2KeyValid($menuId, string $updateKey): void
    {
        $updateKey = trim($updateKey);
        if ($updateKey === '') {
            throw new \InvalidArgumentException(ui_lang('ui_impmsg_update_key_required', '新增或更新模式需指定匹配键（update_key）'));
        }
        if (!in_array($updateKey, self::uniqueKeyCandidates($menuId), true)) {
            throw new \InvalidArgumentException(ui_lang('ui_impmsg_key_pre', '匹配键「') . $updateKey . ui_lang('ui_impmsg_key_mid', '」不是该表唯一键（候选：')
                . implode('/', self::uniqueKeyCandidates($menuId)) . ui_lang('ui_impmsg_paren', '）'));
        }
    }

    /**
     * 建任务：解析行分片入 cache + 写 cd_import_log（status=0 进行中）
     * @param $menuId    目标菜单
     * @param array<int,array>    $rows      规范化数据行（原始二维，仅数据区）
     * @param array               $map       列序映射
     * @param int|null            $templateId 命中模板 id（可空）
     * @param string              $fileName  原文件名
     * @param int|null            $userId    操作人
     * @param int|null            $startLine Excel 数据起始行（1 基；错误回执行号推算）
     * @param int                 $mode      导入模式：1=仅新增（默认） 2=按 update_key 查重后新增或更新
     * @param string              $updateKey mode=2 的匹配键字段（须为目标表唯一键，ensureMode2KeyValid 通过）
     * @param array               $extra     溯源信息：file_hash/sheet_name/client_ip/skip_rows
     * @return string task_key
     */
    public static function createTask($menuId, array $rows, array $map, $templateId, string $fileName, $userId = null, ?int $startLine = null, int $mode = 1, string $updateKey = '', array $extra = []): string
    {
        if ($mode === 2) {
            self::ensureMode2KeyValid($menuId, $updateKey);
        }
        // 跳过**整行空白**（2026-09-30）：① 下载的模板会给数据区预留空白行（带边框/格式），
        // ② 用户从别处导出的文件常在尾部带空行 —— 这两类空行过去会被当成数据行去写库，
        // 结果必填校验全失败，用户看到"我只填了 10 行，怎么报了 200 个错"。
        // 过滤的同时把每行的**原始 Excel 行号**随行携带（字符串键 `__line`，不影响整数列索引），
        // 这样错误回执里的行号仍是用户在自己文件里看到的行号（executePage 优先读它）。
        $startLineNo = $startLine ?: 1;
        $kept = [];
        $blankSkipped = 0;
        foreach ($rows as $idx => $r) {
            $blank = true;
            foreach ((array) $r as $cell) {
                if (trim((string) $cell) !== '') { $blank = false; break; }
            }
            if ($blank) { $blankSkipped++; continue; }
            // 重试任务传入的行已带原始 `__line`，保留它（否则重试回执的行号会偏移）
            if (is_array($r) && !isset($r['__line'])) { $r['__line'] = $startLineNo + (int) $idx; }
            $kept[] = $r;
        }
        // 页脚/合计行（2026-11-25）：财务报表末尾常有"合计 | 30"，过去被当成业务数据入库。
        // 只剥**尾部的连续页脚行**，不碰中间行（业务里真有商品叫"合计"）。
        $footerSkipped = 0;
        $skippedRows = [];
        while ($kept && self::isFooterRow((array) end($kept))) {
            $last = array_pop($kept);
            $footerSkipped++;
            // 跳过也要给证据：回执里要能看到"第 7 行是合计行，已跳过"
            $skippedRows[] = [
                'row' => (int) ($last['__line'] ?? 0),
                'code' => ImportCellException::E_ROW_TOTAL_OR_FOOTER,
                'reason' => '数据区末尾的合计/页脚行，已跳过（未入库）',
            ];
        }
        $rows = $kept;
        // 目标表定位（mode2 执行需 modelClass/主键；mode1 亦存以便统一）
        $tableId = 0;
        $menu = MetaMenu::where('menu_id', $menuId)->where('delete_time', 'exp', Db::raw('is null'))->find();
        if ($menu) {
            $tableId = (string) ($menu['table_id'] ?? '');
        }
        $key = self::taskKey();
        // 分片写入 cache（每片 200 行，PAGE_SIZE 消费子集）
        $shardSize = 200;
        $total = count($rows);
        $shards = (int) ceil($total / $shardSize);
        $shardKeys = [];
        for ($s = 0; $s < $shards; $s++) {
            $shardKeys[] = $s;
            Cache::set("import.task.{$key}.{$s}", array_slice($rows, $s * $shardSize, $shardSize), self::CACHE_TTL);
        }
        Cache::set("import.task.{$key}.shards", $shardKeys, self::CACHE_TTL);
        // 行级账本：每行写入"新增/更新 + 主键 + 更新前快照"，供对账（reconcile）与撤销（undo）
        $ledgerPath = self::ledgerPath($key);
        ImportLog::create([
            'task_key'    => $key,
            'menu_id'     => $menuId,
            'template_id' => $templateId ?: null,
            'user_id'     => $userId ?: 0,
            'file_name'   => $fileName,
            'total_rows'  => $total,
            'status'      => 0,
            'create_time' => time(),
            'update_time' => time(),
            // 溯源（2026-11-25）：文件指纹做幂等、sheet 名做定位、映射快照供复盘、
            // 账本路径供对账/撤销、跳过行数让"总数 = 成功 + 失败 + 跳过"守恒
            'file_hash'   => (string) ($extra['file_hash'] ?? ''),
            'sheet_name'  => (string) ($extra['sheet_name'] ?? ''),
            'map_json'    => json_encode($map, JSON_UNESCAPED_UNICODE),
            'ledger_path' => $ledgerPath,
            'skip_rows'   => $blankSkipped + $footerSkipped,
            'import_mode' => $mode,
            'client_ip'   => (string) ($extra['client_ip'] ?? ''),
        ]);
        @touch($ledgerPath);
        Cache::set("import.task.{$key}.map", $map, self::CACHE_TTL);
        Cache::set("import.task.{$key}.meta", [
            'menu_id' => $menuId, 'template_id' => $templateId, 'total' => $total,
            'page' => 0, 'done' => 0, 'success' => 0, 'fail' => [], 'finished' => false,
            'start_line' => $startLine ?: 1,
            'mode' => $mode, 'update_key' => $updateKey, 'table_id' => $tableId,
            'ledger_path' => $ledgerPath,
            'sheet_name' => (string) ($extra['sheet_name'] ?? ''),
            'file_hash' => (string) ($extra['file_hash'] ?? ''),
            'skip_rows' => $blankSkipped + $footerSkipped,
            'skipped' => $skippedRows,
        ], self::CACHE_TTL);
        return $key;
    }

    /**
     * 同文件幂等查询（D6）：同一菜单 + 同一 sha256 + 已成功（status=1）→ 返回该批次
     *
     * 口径："同文件"按**内容指纹**判定，不看文件名（用户常把同一个文件另存成多个名字）。
     * 控制器在 confirm 阶段调用；返回非空即拒绝建新任务，保证二次导入 0 变更。
     *
     * @return array|null 命中的 cd_import_log 行
     */
    public static function findDuplicate($menuId, string $fileHash): ?array
    {
        if ($fileHash === '') {
            return null;
        }
        $row = ImportLog::where('menu_id', $menuId)
            ->where('file_hash', $fileHash)
            ->where('status', 1)
            ->where('delete_time', 'exp', Db::raw('is null'))
            ->order('id', 'desc')
            ->find();
        return $row ? $row->toArray() : null;
    }

    /**
     * 行级账本文件路径：runtime/import/<task_key>.jsonl（JSON Lines，逐页追加）
     * 用文件而不是新表：题目限定"只允许 cd_import_log 增列"，账本体积不受列宽限制。
     */
    public static function ledgerPath(string $taskKey): string
    {
        $dir = runtime_path() . 'import';
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        return $dir . DIRECTORY_SEPARATOR . $taskKey . '.jsonl';
    }

    /** 追加账本条目（JSONL；页提交后写，崩溃时最多丢最后一页的账，对账脚本能发现） */
    private static function appendLedger(array $meta, array $entries): void
    {
        if (!$entries) {
            return;
        }
        $path = (string) ($meta['ledger_path'] ?? '');
        if ($path === '') {
            return;
        }
        $buf = '';
        foreach ($entries as $e) {
            $buf .= json_encode($e, JSON_UNESCAPED_UNICODE) . "\n";
        }
        @file_put_contents($path, $buf, FILE_APPEND | LOCK_EX);
    }

    /**
     * 执行一页（从 cache 分片读 PAGE_SIZE 行 → 逐行转换 → 目标 Service::add）
     * @param string $taskKey 任务键
     * @param int    $page    页号（从 0 开始；调用方维护进度）
     * @return array{page:int,rows:int,success:int,fail:int,errors:array<int,array>,finished:bool,status:int}
     */
    public static function executePage(string $taskKey, int $page, int $pageSize = self::PAGE_SIZE): array
    {
        $map = Cache::get("import.task.{$taskKey}.map", []);
        $meta = Cache::get("import.task.{$taskKey}.meta", []);
        $menuId = (string) ($meta['menu_id'] ?? '');
        $total = (int) ($meta['total'] ?? 0);
        $whitelist = has_id($menuId) ? self::whitelistFields($menuId) : [];
        $service = null;
        if (has_id($menuId)) {
            $service = self::targetServiceClass($menuId); // 目标解析失败在此抛错（全任务中止信号）
        }
        // 字段名 → 字段行
        $byField = [];
        foreach ($whitelist as $f) {
            $byField[$f['field']] = $f;
        }

        $start = $page * $pageSize;
        $rows = self::readTaskRows($taskKey, $start, $pageSize);
        $success = 0;
        $fail = 0;
        $created = 0;
        $updated = 0;
        $errors = [];
        $startLine = (int) ($meta['start_line'] ?? 1);
        // mode2 执行元：匹配键/目标模型（createTask 已校验 update_key 唯一源）
        $mode = (int) ($meta['mode'] ?? 1);
        $updateKey = (string) ($meta['update_key'] ?? '');
        $tableId = (string) ($meta['table_id'] ?? '');
        $modelClass = null;
        $pkField = 'id';
        if ($mode === 2 && has_id($tableId) && $updateKey !== '') {
            $modelClass = self::modelClassOfTable($tableId);
            $pkField = (new $modelClass())->getPk();
        }
        $sheetName = (string) ($meta['sheet_name'] ?? '');
        $colOfField = [];
        foreach ($map as $m) {
            if ($m['field'] !== null) {
                $colOfField[$m['field']] = (int) $m['col'];
            }
        }
        /** 统一错误结构（D7）：错误码 + 表/行/列/原值/期望值，机器可聚合 */
        $mkError = function (string $code, string $field, $raw, string $reason, string $expected = '', int $col = -1) use (&$excelLine, &$row, $sheetName) {
            return [
                'code' => $code, 'sheet' => $sheetName, 'row' => $excelLine, 'col' => $col,
                'field' => $field, 'raw' => (string) $raw, 'expected' => $expected,
                'reason' => $reason, 'row_data' => $row,
            ];
        };

        $ledger = [];
        // 页级事务 + 行级 savepoint（D4，2026-11-25）：
        //   · 页级异常（如目标服务解析失败）→ 整页回滚，不留半批；
        //   · 单行失败（校验/转换）→ ROLLBACK TO SAVEPOINT，只回滚该行，不影响同页其它行。
        // 旧实现两者都没有：既可能留下半批数据，也可能在 Service 内部已写部分关联后无法回退。
        Db::startTrans();
        try {
            foreach ($rows as $i => $row) {
                // 错误回执 Excel 行号：优先用建任务时随行携带的**原始行号**（`__line`，已跳过空行），
                // 老任务（cache 里没有该键）回退"数据起始行 + 数据序号"
                $excelLine = (int) ($row['__line'] ?? ($startLine + $start + $i));
                $data = [];
                $skip = false;
                $sp = 'imp_row_' . $i;
                Db::execute("SAVEPOINT {$sp}");
                foreach ($map as $m) {
                    if ($m['field'] === null) {
                        continue;
                    }
                    $f = $byField[$m['field']] ?? null;
                    $raw = (string) ($row[$m['col']] ?? '');
                    // 引用列（映射项带 ref，来源=字段 config import_ref 声明）：Excel 名称 → 来源 id，
                    // 缺失时按 ref.create 自动建行（onMissingRef）；空值跳过（可空）
                    if (!empty($m['ref'])) {
                        if ($raw !== '') {
                            try {
                                $rr = self::resolveRefId($raw, $m['ref']);
                                $data[$m['field']] = $rr['id'];
                                if ($rr['created']) {
                                    $created++;
                                }
                            } catch (\InvalidArgumentException $e) {
                                $errors[] = $mkError(ImportCellException::E_REF_NOT_FOUND, $m['field'], $raw, $e->getMessage(), '来源表已有行', $colOfField[$m['field']] ?? -1);
                                $fail++;
                                $skip = true;
                                break;
                            }
                        }
                        continue;
                    }
                    if (!$f) {
                        continue;
                    }
                    try {
                        $v = self::transformValue($f, $raw);
                        if ($v !== null) {
                            $data[$m['field']] = $v;
                        }
                    } catch (ImportCellException $e) {
                        $errors[] = $mkError($e->getErrorCode(), $m['field'], $raw, $e->getMessage(), (string) ($e->getContext()['expected'] ?? ''), $colOfField[$m['field']] ?? -1);
                        $fail++;
                        $skip = true;
                        break;
                    } catch (\InvalidArgumentException $e) {
                        $errors[] = $mkError(ImportCellException::E_OPTION_NOT_FOUND, $m['field'], $raw, $e->getMessage(), '', $colOfField[$m['field']] ?? -1);
                        $fail++;
                        $skip = true;
                        break;
                    }
                }
                if ($skip) {
                    Db::execute("ROLLBACK TO SAVEPOINT {$sp}");
                    continue;
                }
                // 非表单通道补输入过滤（2026-10-05）：Excel 单元格不经 app/Request 的 html_in 过滤，
                // 原文落库会让详情页原样输出 → 存储型 XSS。口径与控制器表单通道同源，见 normalizeForWrite()
                $data = self::normalizeForWrite($data, $byField);
                // 补"系统自动字段"（type 23/24/32/33/34）：这些字段 is_post=0、不在白名单里，
                // 控制器通道会生成它们而导入通道此前不会 ⇒ 审计字段与业务编号缺失。见 fillAutoFields()
                $data = self::fillAutoFields($data, $menuId);
                try {
                    // 写库：mode2 按 update_key 查重——存在走 Service::update（幂等更新），不存在走新增
                    if ($service) {
                        if ($mode === 2 && $modelClass && $updateKey !== '' && array_key_exists($updateKey, $data) && $data[$updateKey] !== null && $data[$updateKey] !== '') {
                            $exist = $modelClass::where($updateKey, $data[$updateKey])->find();
                            if ($exist) {
                                $data[$pkField] = $exist->{$pkField};
                                // 更新前快照：撤销时要还原这些字段
                                $before = [];
                                foreach (array_keys($data) as $k) {
                                    $before[$k] = $exist->{$k} ?? null;
                                }
                                $service::update($data);
                                $updated++;
                                $ledger[] = ['line' => $excelLine, 'action' => 'update', 'pk' => (string) $data[$pkField], 'before' => $before];
                            } else {
                                $pk = $service::add($data);
                                $success++;
                                $ledger[] = ['line' => $excelLine, 'action' => 'insert', 'pk' => (string) $pk];
                            }
                        } else {
                            // mode1（或 mode2 键缺失/为空 → 按新增语义，唯一冲突由 Service 校验抛错回执）
                            $pk = $service::add($data);
                            $success++;
                            $ledger[] = ['line' => $excelLine, 'action' => 'insert', 'pk' => (string) $pk];
                        }
                    } else {
                        $success++;
                    }
                    Db::execute("RELEASE SAVEPOINT {$sp}");
                } catch (\Throwable $e) {
                    Db::execute("ROLLBACK TO SAVEPOINT {$sp}");
                    $errors[] = $mkError('E_SERVICE_REJECT', '', '', self::errText($e), '通过目标服务校验');
                    $fail++;
                }
            }
            Db::commit();
        } catch (\Throwable $pageErr) {
            // 页级失败：整页回滚（不留半批），异常继续上抛让控制器报错
            Db::rollback();
            throw $pageErr;
        }
        // 账本在提交后落盘：崩溃点若在 commit 与写账本之间，reconcile 会发现"库里有、账上没有"
        self::appendLedger($meta, $ledger);

        $done = min($total, $start + count($rows));
        $meta['page'] = $page;
        $meta['done'] = $done;
        $meta['success'] = (int) ($meta['success'] ?? 0) + $success;
        $meta['created'] = (int) ($meta['created'] ?? 0) + $created;
        $meta['updated'] = (int) ($meta['updated'] ?? 0) + $updated;
        $meta['fail'] = array_merge((array) ($meta['fail'] ?? []), $errors);
        $meta['finished'] = $done >= $total;
        $meta['status'] = $meta['finished'] ? 1 : 0; // 完成=1（有失败亦部分成功）
        Cache::set("import.task.{$taskKey}.meta", $meta, self::CACHE_TTL);

        return [
            'page' => $page, 'rows' => count($rows), 'success' => $success, 'fail' => $fail,
            'created' => $created, 'updated' => $updated, 'errors' => $errors,
            'finished' => $meta['finished'], 'status' => $meta['status'],
        ];
    }

    /**
     * 入库前规范化：补上「控制器表单通道」等价的输入过滤（2026-10-05）
     *
     * 背景：`app/Request.php` 的全局 `html_in` 只作用于 **HTTP 请求参数**；导入（Excel 单元格原文）、
     * CLI、集成同步等**直调 Service** 的通道不过该过滤 ⇒ 文本字段以原文落库，而详情页是
     * `{$info.f}` 原样输出 ⇒ **存储型 XSS**（2026-10-05 浏览器实测：`<script>` 触发 alert）。
     *
     * 口径与生成器 `ControllerFormTrait::generateHtmlRestoreSnippet()` **同源**（同一份类型清单，
     * 该段由生成器按 `type ∈ {1,4,25,26,27,28,31,35} 且 is_post/is_field` 自动生成到控制器，
     * 2026-10-10 起把自由文本族 1/4/31 也纳入，防 `&` 等实体逐次累积）：
     *   · type 1/4/25/26/28/31/35（文本框 / 文本域 / 承载 JSON / 长文本 / Markdown / 标签 / JSON 原文）
     *     → 界面通道是「html_in 后 html_out 还原」，此处保持原值；
     *     对原文而言是恒等 ⇒ 此处**保持原值**；
     *   · type 27（富文本 HTML 原文）→ 界面通道另做 `purify_html` 净化 ⇒ 此处同样净化；
     *   · 其余字段 → `html_in`（与界面提交一致的输入过滤）。
     *
     * ⚠ 为何不放在数据层 Service：控制器通道已对上述类型做过 html_out 还原，若在服务层再还原一次，
     * 会把"界面提交的原文"二次解码（易错知识库：**还原勿放服务层——CLI/服务层直调不经 html_in**）。
     * 故本规范化只加在**非表单通道**的写库入口（当前唯一入口 = 本类的 executePage）。
     *
     * @param array $data    待写库数据（field => value）
     * @param array $byField 字段名 => cd_field 行（含 type）
     * @return array 规范化后的数据
     */
    private static function normalizeForWrite(array $data, array $byField): array
    {
        foreach ($data as $field => $value) {
            if (!is_string($value) || $value === '') {
                continue; // 非字符串/空值不处理（NULL、数字原样）
            }
            $type = (int) ($byField[$field]['type'] ?? 0);
            // 原文承载族：界面通道最终也是落原文，此处保持原值避免二次解码。
            // 2026-10-10（修 D12「转义逐次累积」）**扩围到自由文本类型 1 文本框 / 4 文本域 / 31 标签输入**：
            //   这三类在界面通道已由 `generateJsonRestoreSnippet` 的还原段 `html_out` 落原文，
            //   而导入侧原先对它们调 `html_in($value)` **直接落库**（无还原）⇒ 导入的行会把
            //   `&` `<` `>` `"` `'` 存成实体，与界面通道**不一致**，且再次导入/编辑会逐次累积。
            //   与生成器清单必须**逐字同源**（守卫 `ImportInputFilterTest::testTypeListMatchesGeneratorSnippet`）。
            if (in_array($type, [1, 4, 25, 26, 28, 31, 35], true)) {
                continue;
            }
            $data[$field] = ($type === 27)
                ? purify_html($value)   // 富文本：剥危险标签（与控制器同口径）
                : html_in($value);      // 其余：与界面提交同口径的输入过滤
        }
        return $data;
    }

    /**
     * 填充"系统自动字段"（type 23/24/32/33/34）—— 与控制器生成代码**同源**（2026-10-05）
     *
     * 背景：这些字段由控制器在 add/update 时赋值（`ControllerFormTrait::generateAutoFieldAssigns()`
     * 写进产物的代码），而导入直调 `Service::add` ⇒ 导入的行这些列**全为 NULL**
     * （实测：界面提交的记录有 `f_ip`/`f_uid`/`f_order_no`/`f_random`，界面导入的记录皆空）
     * ⇒ 审计/追溯断链（缺来源 IP 与操作人）、业务编号缺失。
     *
     * 规则与控制器的生成逻辑**逐条对齐**（默认值、边界钳制、ulid 模式跳过；改动时两处须同步，
     * 守卫 `tests/Unit/Import/ImportAutoFieldTest` 锁住默认值与边界）：
     *   · 23 IP(自动)     → `request()->ip()`
     *   · 24 用户ID(自动) → `session('user_id') ?: 0`
     *   · 32 订单号(自动) → `[prefix] . date(date) . str_pad(mt_rand(0,10^rand-1), rand, '0', LEFT)`
     *                      （prefix 默认 ''；date 默认 'YmdHis'；rand 默认 6，钳 0~12；三段全空则 ''）
     *   · 33 随机数(自动) → 前缀 + 随机段（mode 仅认 num/alnum，其余回退 hex；len 钳制 num 1~16 /
     *                      alnum 1~64 / hex 1~32；**ulid 模式必须跳过** —— 它由数据层 Model 钩子
     *                      `public_id` 统一生成，此处先赋值会让钩子见"已有值"而跳过）
     *   · 34 session值    → `session(cd_field.default_value) ?: ''`（default_value 承载键名；未配则跳过）
     *
     * 与控制器的一处**有意差异**：仅在该字段"当前无值"时填充（Excel 显式提供了值则保留）。
     * 控制器侧这些字段 is_post=0、不可能来自表单，故其实现为无条件覆盖。
     *
     * ⚠ 这些字段 is_post=0，**不在 whitelistFields() 的返回里**，故此处按 menu_id 单独查。
     *
     * @param array  $data   待写库数据（field => value）
     * @param string $menuId 归属菜单
     * @return array 填充后的数据
     */
    private static function fillAutoFields(array $data, string $menuId): array
    {
        if (!has_id($menuId)) {
            return $data;
        }
        $autoFields = MetaField::where('menu_id', $menuId)
            ->whereIn('type', [23, 24, 32, 33, 34])
            ->where('delete_time', 'exp', Db::raw('is null'))
            ->select()
            ->toArray();

        foreach ($autoFields as $f) {
            if (empty($f['is_field'])) {
                continue;
            }
            $field = (string) ($f['field'] ?? '');
            if ($field === '') {
                continue;
            }
            // Excel 显式提供了该列的值 → 保留（见方法注释的"有意差异"）
            if (isset($data[$field]) && $data[$field] !== null && $data[$field] !== '') {
                continue;
            }
            $type = (int) ($f['type'] ?? 0);
            $cfg  = [];
            $rawCfg = trim((string) ($f['config'] ?? ''));
            if ($rawCfg !== '') {
                $dec = json_decode($rawCfg, true);
                if (is_array($dec)) {
                    $cfg = $dec;
                }
            }
            // type33 的 ulid 模式跳过（生成点唯一在 Model 钩子，见方法注释）
            if ($type === 33 && strtolower((string) ($cfg['mode'] ?? '')) === 'ulid') {
                continue;
            }

            switch ($type) {
                case 23:
                    $data[$field] = request()->ip();
                    break;
                case 24:
                    $data[$field] = session('user_id') ?: 0;
                    break;
                case 32:
                    $prefix  = (string) ($cfg['prefix'] ?? '');
                    $dateFmt = (string) ($cfg['date'] ?? 'YmdHis');
                    $rand    = max(0, min(12, (int) ($cfg['rand'] ?? 6)));
                    $val = $prefix;
                    if ($dateFmt !== '') {
                        $val .= date($dateFmt);
                    }
                    if ($rand > 0) {
                        $val .= str_pad((string) mt_rand(0, (int) pow(10, $rand) - 1), $rand, '0', STR_PAD_LEFT);
                    }
                    $data[$field] = $val;
                    break;
                case 33:
                    $prefix = (string) ($cfg['prefix'] ?? '');
                    $mode   = (string) ($cfg['mode'] ?? 'hex');
                    $mode   = ($mode === 'num' || $mode === 'alnum') ? $mode : 'hex';
                    $len    = (int) ($cfg['len'] ?? ($mode === 'num' ? 8 : 16));
                    if ($mode === 'num') {
                        $len = max(1, min(16, $len));
                        $seg = str_pad((string) mt_rand(0, (int) pow(10, $len) - 1), $len, '0', STR_PAD_LEFT);
                    } elseif ($mode === 'alnum') {
                        $len = max(1, min(64, $len));
                        // 与生成端同款：N = ceil(len*1.5)+2 保证去掉 +/ 后仍有 len 位
                        $n   = (int) (ceil($len * 1.5) + 2);
                        $seg = substr(preg_replace('/[^A-Za-z0-9]/', '', base64_encode(random_bytes($n))), 0, $len);
                    } else {
                        $len = max(1, min(32, $len));
                        $seg = substr(md5(uniqid((string) mt_rand(), true)), 0, $len);
                    }
                    $data[$field] = $prefix . $seg;
                    break;
                case 34:
                    $key = trim((string) ($f['default_value'] ?? ''));
                    if ($key === '') {
                        continue 2; // 未配 session 键名 → 跳过不赋值（与控制器一致）
                    }
                    $data[$field] = session($key) ?: '';
                    break;
                default:
                    continue 2;
            }
        }
        return $data;
    }

    /**
     * 任务收尾：落 cd_import_log 汇总、清理 cache 分片
     * @return array{success:int,fail:int,errors:array,finished:bool}
     */
    public static function finish(string $taskKey): array
    {
        $meta = Cache::get("import.task.{$taskKey}.meta", []);
        $map  = (array) Cache::get("import.task.{$taskKey}.map", []);
        $log = ImportLog::where('task_key', $taskKey)->find();
        $success = (int) ($meta['success'] ?? 0);
        $created = (int) ($meta['created'] ?? 0);
        $updated = (int) ($meta['updated'] ?? 0);
        $errors = (array) ($meta['fail'] ?? []);
        $fail = count($errors);

        // D4（2026-11-13）：把失败行的**原始数据**一起存进回执，供“只重试失败项”重建小任务。
        // 同一个 Excel 行可能因多列各报一次错 —— 按 `__line` 去重，避免重试时重复导入。
        $retryRows = [];
        $seenLine  = [];
        foreach ($errors as $e) {
            $rd = $e['row_data'] ?? null;
            if (!is_array($rd)) { continue; }
            $line = (string) ($rd['__line'] ?? '');
            if ($line !== '' && isset($seenLine[$line])) { continue; }
            if ($line !== '') { $seenLine[$line] = 1; }
            $retryRows[] = $rd;
        }
        $retryMeta = [
            'map'        => $map,
            'rows'       => array_slice($retryRows, 0, 500),
            'mode'       => (int) ($meta['mode'] ?? 1),
            'update_key' => (string) ($meta['update_key'] ?? ''),
            'start_line' => (int) ($meta['start_line'] ?? 1),
        ];
        if ($log) {
            $log->save([
                // 成功行数 = 新增 + 更新（2026-11-25 口径修正）：mode2 下"更新"也是成功处理，
                // 旧口径只记 add，导致 total ≠ success + fail，账本守恒式永远不成立。
                'success_rows' => $success + $updated,
                'fail_rows'    => $fail,
                'status'       => 1,
                // 结构：{errors:[…], retry:{map,rows,mode,update_key,start_line}}
                // 兼容：errorFile 读 errors；老数据仍是纯 errors 数组
                'error_json'   => json_encode([
                    'errors' => array_slice($errors, 0, 500),
                    'skipped' => array_slice((array) ($meta['skipped'] ?? []), 0, 500),
                    'retry'  => $retryMeta,
                ], JSON_UNESCAPED_UNICODE),
                'update_time'  => time(),
            ]);
        }
        // 清理分片（尽力而为）
        foreach ((array) Cache::get("import.task.{$taskKey}.shards", []) as $s) {
            Cache::delete("import.task.{$taskKey}.{$s}");
        }
        Cache::delete("import.task.{$taskKey}.shards");
        Cache::delete("import.task.{$taskKey}.map");
        Cache::delete("import.task.{$taskKey}.meta");
        return [
            'success' => $success, 'fail' => $fail, 'created' => $created, 'updated' => $updated,
            'errors' => $errors, 'retry_total' => count($retryRows), 'finished' => true,
            // 跳过行（空行/页脚合计行）也要回执：用户要能对上"我文件里有 6 行，为什么只导了 5 行"
            'skipped' => array_slice((array) ($meta['skipped'] ?? []), 0, 500),
            'skip_rows' => (int) ($meta['skip_rows'] ?? 0),
        ];
    }

    /**
     * 只重试失败项（D4，2026-11-13）
     *
     * 从上次回执的 `retry.rows` 重建一个**只含失败行**的小任务（沿用原 map/mode/update_key），
     * 后续仍走 `executePage()` + `finish()`，不另写一套写库逻辑。
     *
     * @param string     $taskKey 原任务键
     * @param string|int $userId  操作人（空则沿用原任务）
     * @return array{task_key:string,total:int}
     * @throws \InvalidArgumentException 任务不存在 / 无可重试行 / 映射缺失
     */
    public static function retryTask(string $taskKey, $userId = null): array
    {
        $log = ImportLog::where('task_key', $taskKey)->find();
        if (!$log) {
            throw new \InvalidArgumentException(ui_lang('ui_impmsg_task_missing', '导入任务不存在或已过期'));
        }
        $raw = json_decode((string) ($log['error_json'] ?? ''), true);
        $retry = is_array($raw) && isset($raw['retry']) && is_array($raw['retry']) ? $raw['retry'] : null;
        if (!is_array($retry) || empty($retry['rows']) || empty($retry['map'])) {
            throw new \InvalidArgumentException(ui_lang('ui_impmsg_retry_empty', '没有可重试的失败行（任务可能已成功或回执不完整）'));
        }
        $rows = array_values(array_filter((array) $retry['rows'], 'is_array'));
        if ($rows === []) {
            throw new \InvalidArgumentException(ui_lang('ui_impmsg_retry_empty', '没有可重试的失败行（任务可能已成功或回执不完整）'));
        }
        $newKey = self::createTask(
            (string) $log['menu_id'],
            $rows,
            (array) $retry['map'],
            $log['template_id'] ?: null,
            (string) $log['file_name'] . '（失败重试）',
            $userId ?: ((string) $log['user_id'] !== '' ? $log['user_id'] : null),
            (int) ($retry['start_line'] ?? 1),
            (int) ($retry['mode'] ?? 1),
            (string) ($retry['update_key'] ?? '')
        );
        return ['task_key' => $newKey, 'total' => count($rows)];
    }

    /** 生成任务键（UUID 风格） */
    public static function taskKey(): string
    {
        return str_replace('-', '', substr(md5(uniqid('', true)), 0, 20));
    }

    /**
     * 从 cache 分片读任务行的 [from, from+len)
     */
    private static function readTaskRows(string $taskKey, int $from, int $len): array
    {
        $out = [];
        $shardSize = 200;
        $shard = intdiv($from, $shardSize);
        $offsetInShard = $from % $shardSize;
        $need = $len;
        while ($need > 0) {
            $chunk = Cache::get("import.task.{$taskKey}.{$shard}", []);
            if (empty($chunk)) {
                break;
            }
            $slice = array_slice($chunk, $offsetInShard, $need);
            foreach ($slice as $r) {
                $out[] = $r;
            }
            $need -= count($slice);
            if ($need > 0) {
                $shard++;
                $offsetInShard = 0;
            }
        }
        return $out;
    }

    /** 异常文本安全截断（错误回执用） */
    private static function errText(\Throwable $e): string
    {
        $msg = $e->getMessage();
        return mb_strlen($msg) > 200 ? mb_substr($msg, 0, 200) . '…' : $msg;
    }

    /**
     * snake_case 表名 → Studly 类名（import_template → ImportTemplate）
     *
     * ⚠️ **已无生产调用者**（2026-10-05 多库收口）：表名→类名改走 `base\TableNaming`
     * （`modelClassOfTable` / `serviceClassOfTable`），带 `connect` 前缀以修掉"非默认连接表
     * 命中默认库同名类 → 静默读写错库"。本方法保留以兼容可能的外部调用；**新代码请用 `TableNaming`**。
     */
    public static function studly(string $name): string
    {
        return str_replace(' ', '', ucwords(str_replace(['_', '-'], ' ', $name)));
    }

    // ============================================================
    // 8. 下载空表头模板（xlsx 导出，P0 决策 q6）
    // ============================================================

    /**
     * 按白名单列生成一张**可直接填写**的空表头 .xlsx，返回临时文件绝对路径（调用方负责输出/清理）
     *
     * 美化与"控件"（2026-09-30，元数据驱动：全部信息来自 cd_field 行）：
     *   · 表头：加粗白字 + 深蓝底 + 居中 + 细边框 + 行高 26；冻结首行 + 自动筛选；
     *   · 列宽按字段名长度估算（中文按 2 字宽），数据区预留行边框，方便直接往里填；
     *   · 每个表头单元格带**批注**：字段名（field）/ 控件类型 / 必填 / 唯一 / 说明（cd_field.note）；
     *   · 按控件类型给"能自动化的控件"：
     *       - 下拉框/单选框/开关（type 5/6/8）且 `config` 是 `显示文本|值` 逐行 → **Excel 数据验证下拉**
     *         （写**显示文本**：导入时 `staticOptionReverse()` 是按名称反查值的）；
     *       - 整数/小数（type 2/3）→ 数字格式；日期框（type 4）→ 日期格式；
     *   · 第二个工作表「填写说明」逐列列出：控件类型 / 必填 / 唯一 / 取值格式 / 字段说明。
     *
     * ⚠ **表头单元格文本必须严格等于 `cd_field.name`**：表头文本是匹配依据
     *   （表头指纹 `hash = md5(表头文本)`，且 `detectHeader()` 按文本匹配字段）。
     *   往表头里加 `*`／类型后缀之类"顺手美化"，会让用户填完上传时匹配不上（甚至退化成兜底表头）。
     *   要标注必填/类型，只能用**样式 + 批注 + 说明表**——本方法即是这么做的。
     *
     * @return string 临时文件绝对路径
     */
    /**
     * 按**模板名**取表头快照（动作级模板绑定 `config.import_template` 的解析入口，2026-10-11）
     *
     * 与导出侧 `ExportService::templateIdByName()` 同一套理由与口径：
     *   · 用**名**不用 id —— 模板主键是 ULID，跨库不可移植（配方重放/迁库后指向别的模板或不存在，
     *     表现是"下载到的模板表头不对"却无报错）；
     *   · `cd_import_template` 的唯一索引是 **(menu_id, hash)**，**name 不唯一** ⇒ 命中 0 条或 >1 条
     *     都 fail-closed，绝不"随便挑一条"。
     *
     * @param mixed  $menuId 归属菜单
     * @param string $name   模板名（trim 后比较）
     * @return array 表头文本快照（模板里存的 header 数组）
     * @throws \InvalidArgumentException 模板不存在 / 同名多条 / header 损坏
     */
    public static function templateHeaderByName($menuId, string $name): array
    {
        $rows = ImportTemplate::where('menu_id', $menuId)
            ->where('name', trim($name))
            ->where('delete_time', 'exp', Db::raw('is null'))
            ->field('id,header')
            ->select()
            ->toArray();
        if (count($rows) === 0) {
            throw new \InvalidArgumentException(
                ui_lang('ui_impmsg_tpl_name_missing', '导入模板不存在（或已删除）：') . trim($name)
            );
        }
        if (count($rows) > 1) {
            throw new \InvalidArgumentException(
                ui_lang('ui_impmsg_tpl_name_dup', '导入模板名在本菜单下不唯一，请先改名去重：') . trim($name)
                . '（' . implode('、', array_column($rows, 'id')) . '）'
            );
        }
        $header = json_decode((string) ($rows[0]['header'] ?? ''), true);
        if (!is_array($header) || $header === []) {
            throw new \InvalidArgumentException(
                ui_lang('ui_impmsg_tpl_header_bad', '导入模板的表头快照为空或损坏：') . trim($name)
            );
        }
        return array_values($header);
    }

    /**
     * 生成"空表头模板"xlsx（供用户下载后填数）
     *
     * @param mixed $menuId 目标菜单（白名单字段来源）
     * @param array|null $headerOverride 动作级模板绑定（`config.import_template`）指定的**表头快照**：
     *        非 null 时按**这份表头的顺序与文本**出表（能按名匹配到菜单字段的，保留其必填底色与说明；
     *        匹配不到的照原样输出纯表头），使"下载模板"拿到的是**该绑定模板实际用的表头** ——
     *        用户照它填数即可被 `matchTemplate()` 的 hash 命中、免人工映射导入。
     *        null = 历史行为（按菜单白名单字段全量出表）。
     */
    public static function buildTemplateXlsx($menuId, ?array $headerOverride = null): string
    {
        $whitelist = self::whitelistFields($menuId);
        if ($headerOverride !== null && $headerOverride !== []) {
            // 按模板表头重排：匹配得到的字段带着元信息（类型/必填/说明），匹配不到的退化成纯文本表头
            $byName = [];
            foreach ($whitelist as $f) {
                $byName[trim((string) ($f['name'] ?? ''))] = $f;
            }
            $ordered = [];
            foreach ($headerOverride as $h) {
                $h = trim((string) $h);
                if ($h === '') {
                    continue;
                }
                $ordered[] = $byName[$h] ?? [
                    'name' => $h, 'field' => '', 'type' => 0, 'not_empty' => 0, 'unique' => 0, 'note' => '',
                ];
            }
            if ($ordered !== []) {
                $whitelist = $ordered;
            }
        }
        $typeNames = metaOptionsData('field_type');
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('数据填写');

        $headStyle = [
            'font'      => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 11],
            'fill'      => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => '4472C4']],
            'alignment' => ['horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER, 'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER, 'wrapText' => true],
            'borders'   => ['allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, 'color' => ['rgb' => '8EA9DB']]],
        ];
        // 必填列用更深的底色区分（**仍然只改样式**，不碰文本）
        $headStyleRequired = $headStyle;
        $headStyleRequired['fill']['startColor']['rgb'] = '2F5597';

        $col = 0;
        $info = [];   // 说明表的行
        foreach ($whitelist as $f) {
            $col++;
            $letter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col);
            $name   = (string) ($f['name'] ?? '');
            $field  = (string) ($f['field'] ?? '');
            $type   = (int) ($f['type'] ?? 0);
            $typeCn = $typeNames[$type] ?? ('类型 ' . $type);
            $required = !empty($f['not_empty']);
            $unique   = !empty($f['unique']);
            $note     = trim((string) ($f['note'] ?? ''));

            // ① 表头：文本严格 = 字段中文名（见方法注释的匹配依据说明）
            $sheet->setCellValue($letter . '1', $name);
            $sheet->getStyle($letter . '1')->applyFromArray($required ? $headStyleRequired : $headStyle);

            // ② 列宽：按名称长度估算（中文按 2 字宽），12~40
            $width = 0;
            foreach (preg_split('//u', $name, -1, PREG_SPLIT_NO_EMPTY) as $ch) {
                $width += (strlen($ch) > 1) ? 2 : 1;
            }
            $sheet->getColumnDimension($letter)->setWidth(max(12, min(40, $width + 6)));

            // ③ 批注：字段/控件/必填/唯一/说明（鼠标悬停即见，不污染表头文本）
            $tip = '字段：' . $name . '（' . $field . "）\n控件：" . $typeCn;
            if ($required) { $tip .= "\n必填：是"; }
            if ($unique) { $tip .= "\n唯一：是（重复值会被拒绝）"; }
            if ($note !== '') { $tip .= "\n说明：" . str_replace(["\r\n", "\r"], "\n", $note); }
            $comment = $sheet->getComment($letter . '1');
            $comment->setAuthor('gtsys');
            $comment->setWidth('220pt')->setHeight('90pt');
            // createTextRun 支持 \n（多行批注）
            $comment->getText()->createTextRun($tip);

            // ④ 控件：静态选项 → 下拉验证；数字/日期 → 单元格格式；数据区预留 200 行
            $spec = self::templateControlSpec($f);
            if ($spec['options'] !== []) {
                // Excel 列表验证：公式里若含逗号/引号会破式，故有风险字符时跳过（说明表里仍给出取值）
                $safe = true;
                foreach ($spec['options'] as $o) {
                    if (strpbrk($o, ',"') !== false) { $safe = false; break; }
                }
                if ($safe) {
                    $v = $sheet->getCell($letter . '2')->getDataValidation();
                    $v->setType(\PhpOffice\PhpSpreadsheet\Cell\DataValidation::TYPE_LIST)
                        ->setErrorStyle(\PhpOffice\PhpSpreadsheet\Cell\DataValidation::STYLE_STOP)
                        ->setAllowBlank(true)
                        ->setShowDropDown(true)
                        ->setShowErrorMessage(true)
                        ->setErrorTitle('取值不在列表内')
                        ->setError('请从下拉列表中选择（' . implode(' / ', array_slice($spec['options'], 0, 8)) . '）')
                        ->setFormula1('"' . implode(',', $spec['options']) . '"');
                    $sheet->setDataValidation($letter . '2:' . $letter . '201', $v);
                }
            }
            if ($spec['format'] !== '') {
                $sheet->getStyle($letter . '2:' . $letter . '201')->getNumberFormat()->setFormatCode($spec['format']);
            }
            $sheet->getStyle($letter . '2:' . $letter . '201')->applyFromArray([
                'borders' => ['allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_HAIR, 'color' => ['rgb' => 'D9D9D9']]],
            ]);

            $info[] = [$col, $name, $field, $typeCn, $required ? '是' : '', $unique ? '是' : '', $spec['hint'], str_replace(["\r\n", "\r"], ' ', $note)];
        }
        $lastLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(max(1, $col));
        $sheet->getRowDimension(1)->setRowHeight(26);
        $sheet->freezePane('A2');                       // 冻结首行：滚到后面也知道每列是什么
        $sheet->setAutoFilter('A1:' . $lastLetter . '1');
        $sheet->setSelectedCell('A2');

        // ⑤ 第二张表「填写说明」：逐列列出控件/必填/唯一/取值（模板自带说明书）
        $doc = $spreadsheet->createSheet();
        $doc->setTitle('填写说明');
        $headers = ['#', '表头（请勿改动）', '字段名', '控件类型', '必填', '唯一', '取值 / 格式', '说明'];
        foreach ($headers as $i => $h) {
            $L = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1);
            $doc->setCellValue($L . '1', $h);
        }
        $doc->getStyle('A1:H1')->applyFromArray($headStyle);
        $doc->getRowDimension(1)->setRowHeight(24);
        $r = 2;
        foreach ($info as $row) {
            foreach ($row as $i => $val) {
                $L = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1);
                $doc->setCellValueExplicit($L . $r, (string) $val, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            }
            $r++;
        }
        foreach ([6, 26, 18, 14, 6, 6, 34, 46] as $i => $w) {
            $doc->getColumnDimension(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1))->setWidth($w);
        }
        $doc->getStyle('A2:H' . max(2, $r - 1))->getAlignment()->setVertical(\PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_TOP)->setWrapText(true);
        $doc->getStyle('A2:H' . max(2, $r - 1))->applyFromArray([
            'borders' => ['allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_HAIR, 'color' => ['rgb' => 'D9D9D9']]],
        ]);
        $doc->freezePane('A2');
        // 末行提示：数据区预留的空白行不会被当成数据（引擎建任务时会跳过整行空白）
        $tipRow = $r + 1;
        $doc->setCellValueExplicit('A' . $tipRow, '提示', \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        $doc->setCellValueExplicit('B' . $tipRow,
            '表头行请勿改动（表头文本是模板匹配依据）；数据区预留的空白行、以及文件尾部的空行都会被自动忽略，无需删除。',
            \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        $doc->getStyle('A' . $tipRow . ':B' . $tipRow)->getFont()->getColor()->setRGB('C00000');

        $spreadsheet->setActiveSheetIndex(0);
        $writer = new XlsxWriter($spreadsheet);
        $tmp = tempnam(sys_get_temp_dir(), 'imp');
        $path = $tmp . '.xlsx';
        @unlink($tmp);
        $writer->save($path);
        $spreadsheet->disconnectWorksheets();
        return $path;
    }

    /**
     * 模板"控件"规格：按字段控件类型决定给什么（下拉 / 单元格格式 / 填写提示）
     *
     * 集中一处便于维护与对照 —— 类型编号一律以 `php gtsys schema field_type --json` 为准，
     * **不要凭印象猜**：本方法首版就把"日期框"猜成 4（实际 4=文本域、9=日期框），
     * 结果给文本域列套了日期格式（2026-09-30 实测踩到，已按 schema 修正）。
     *
     * 规则：
     *   · 单选型控件（5 下拉框 / 6 单选框 / 8 开关 / 25 下拉快输 / 29 下拉带搜索）且有**静态选项**
     *     → Excel 数据验证下拉；无静态选项（SQL/接口源）→ 只给提示（生成模板时不执行查询）
     *   · 多值型（7 多选框 / 30 下拉多选 / 31 标签输入）→ 提示"多个值用英文逗号分隔"
     *   · 数字（2 整数 / 3 小数 / 21 排序）与日期（9 日期框）→ 单元格格式 + 提示
     *   · 其余（长文本 / JSON / 颜色 / 弹窗选择 / 接口取值）→ 只给填写提示
     *
     * @return array{options:array<int,string>,format:string,hint:string}
     */
    private static function templateControlSpec(array $f): array
    {
        $type = (int) ($f['type'] ?? 0);
        $opts = self::staticOptions($f);
        $spec = ['options' => [], 'format' => '', 'hint' => ''];

        $single = [5, 6, 8, 25, 29];      // 单选型控件
        $multi  = [7, 30, 31];            // 多值型控件
        if (in_array($type, $single, true) && $opts !== []) {
            $spec['options'] = $opts;
            $spec['hint'] = implode(' / ', array_slice($opts, 0, 12)) . (count($opts) > 12 ? ' …' : '');
        } elseif (in_array($type, $single, true)) {
            $spec['hint'] = '填写选项名称（该列下拉源为 SQL/接口，按界面上显示的名称填）';
        } elseif (in_array($type, $multi, true)) {
            $spec['hint'] = '多个值用英文逗号分隔'
                . ($opts !== [] ? '：' . implode(' / ', array_slice($opts, 0, 8)) : '');
        } elseif ($type === 2) {
            $spec['format'] = '0';
            $spec['hint'] = '整数';
        } elseif ($type === 3) {
            $spec['format'] = '0.00';
            $spec['hint'] = '小数';
        } elseif ($type === 21) {
            $spec['format'] = '0';
            $spec['hint'] = '整数（排序值，越小越靠前）';
        } elseif ($type === 9) {
            $spec['format'] = 'yyyy-mm-dd';
            $spec['hint'] = '日期（含时间可填 yyyy-mm-dd hh:mm:ss）';
        } elseif ($type === 12) {
            $spec['hint'] = '颜色值，如 #FF0000';
        } elseif ($type === 27 || $type === 28) {
            $spec['hint'] = '长文本（可多行）';
        } elseif ($type === 35) {
            $spec['hint'] = 'JSON 文本';
        } elseif (in_array($type, [16, 17, 37], true)) {
            $spec['hint'] = '填写名称（系统按名称自动匹配主键）';
        } elseif ($type === 39) {
            $spec['hint'] = '接口取值列：填写名称';
        }
        if (!empty($f['import_ref']) && $spec['hint'] === '') {
            $spec['hint'] = '填写名称（系统按名称自动匹配，不存在时按配置决定是否自动创建）';
        }
        return $spec;
    }

    /**
     * 字段的**静态**选项列表（`cd_field.config` 形如 `显示文本|值` 逐行）→ 只取显示文本
     *
     * 为什么取文本：导入时靠 `staticOptionReverse()` 用**名称**反查存储值。
     * 下拉框若配的是 SQL/接口源（`sql` 列或 `config` 里带 source），这里**不执行查询**
     * （生成模板时跑任意 SQL 既慢又危险）→ 返回空数组，由说明表提示"填写名称，系统自动匹配"。
     *
     * @return array<int,string> 选项显示文本（无静态选项时为空数组）
     */
    private static function staticOptions(array $f): array
    {
        $cfg = trim((string) ($f['config'] ?? ''));
        if ($cfg === '' || $cfg[0] === '{' || $cfg[0] === '[') {
            return [];   // JSON 形态属于其它配置（含 SQL/接口源声明），不作静态选项
        }
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', $cfg) as $line) {
            $line = trim($line);
            if ($line === '') { continue; }
            $parts = explode('|', $line, 2);
            $text = trim($parts[0]);
            if ($text !== '') { $out[] = $text; }
        }
        return $out;
    }

    /**
     * 生成失败清单 .xlsx（错误回执可下载，供对照原文件修正后重导）
     *
     * 2026-11-25（D7）：列从「行号|字段|原因」扩到「行号|工作表|字段|错误码|列|原值|期望值|原因」。
     * 与回执页同源——两边都读同一份 errors 结构，不再出现"页面能看、下载看不到"。
     *
     * @param array<int,array{row:int|string,sheet?:string,field?:string,code?:string,col?:int,raw?:string,expected?:string,reason?:string}> $errors
     * @return string|null 临时文件绝对路径（调用方负责输出/清理）
     */
    public static function buildErrorXlsx(array $errors): ?string
    {
        if (empty($errors)) {
            return null;
        }
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $headers = ['Excel 行号', '工作表', '字段', '错误码', '列', '原值', '期望值', '失败原因'];
        $lastCol = Coordinate::stringFromColumnIndex(count($headers));
        foreach ($headers as $i => $title) {
            $sheet->setCellValueExplicit(
                Coordinate::stringFromColumnIndex($i + 1) . '1',
                $title,
                \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING
            );
        }
        $sheet->getStyle('A1:' . $lastCol . '1')->getFont()->setBold(true);
        $r = 2;
        foreach ($errors as $e) {
            $col = $e['col'] ?? -1;
            $cells = [
                (string) ($e['row'] ?? ''),
                (string) ($e['sheet'] ?? ''),
                (string) ($e['field'] ?? ''),
                (string) ($e['code'] ?? ''),
                (is_int($col) || ctype_digit((string) $col)) ? (string) ((int) $col + 1) : '',
                (string) ($e['raw'] ?? ''),
                (string) ($e['expected'] ?? ''),
                (string) ($e['reason'] ?? ''),
            ];
            foreach ($cells as $i => $val) {
                $sheet->setCellValueExplicit(
                    Coordinate::stringFromColumnIndex($i + 1) . $r,
                    $val,
                    \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING
                );
            }
            $r++;
        }
        // 列宽（中文估算：原因列最宽）
        foreach (['A' => 12, 'B' => 12, 'C' => 18, 'D' => 26, 'E' => 6, 'F' => 26, 'G' => 14, 'H' => 60] as $c => $w) {
            $sheet->getColumnDimension($c)->setWidth($w);
        }
        $writer = new XlsxWriter($spreadsheet);
        $tmp = tempnam(sys_get_temp_dir(), 'impe');
        $path = $tmp . '.xlsx';
        @unlink($tmp);
        $writer->save($path);
        $spreadsheet->disconnectWorksheets();
        return $path;
    }
}
