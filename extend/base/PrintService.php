<?php
declare(strict_types=1);

namespace base;

use data\model\Action;
use data\model\Field as MetaField;
use data\model\PrintTemplate;
use think\Response;
use think\facade\Db;

/**
 * gtsys 通用打印引擎（模板驱动，对照 ExportService / ImportService 同构设计）
 *
 * 设计要点：
 *   - 模板归属 menu_id（菜单级），存 **HTML 模板内容**（content，text）；
 *     无模板 → 回退「默认打印」：按 export_show=1 的列渲染表格（与导出同源口径，零配置可用）；
 *     有模板 → 按 template_id 渲染，并可选纸张 / 方向（落到 @page）。
 *   - 打印动作在**浏览器侧**完成：服务端只产出"可打印 HTML 文档"（内联样式 + 自动 window.print()），
 *     **不依赖任何客户端控件**。参考项目 qipeima 走的是 LODOP（需装插件 + 商业授权、限 Windows/IE），
 *     本项目不采用该路线，改为「服务端渲染 HTML → 浏览器打印预览」（可选打印机/份数/纸张，跨平台零安装）。
 *   - 占位符用**双花括号**（单花括号会与模板里的 CSS/JS 花括号冲突，实测会被误替换）：
 *       {{字段名}}       该字段值（HTML 转义）
 *       {{__index__}}    行序号（从 1 起）
 *       {{__total__}}    本次打印总行数
 *       {{__date__}}     打印时间
 *       {{__table__}}    默认表格整体（模板中出现它 → 按"整表一次"渲染，不再逐行分页）
 *
 * 红线：本引擎只经数据模型访问数据（cd_print_template 经 data\model\PrintTemplate，
 *       cd_field 经 MetaField），不做 db() 直查。
 */
class PrintService
{
    /** 纸张白名单（'' = 跟随打印机/浏览器默认；值直接进 @page size） */
    private const PAPERS = ['', 'A4', 'A5', 'A3', 'B5', 'Letter'];

    /** 方向白名单 */
    private const ORIENTATIONS = ['', 'portrait', 'landscape'];

    /**
     * 默认纸张页边距（@page margin）
     *
     * 2026-09-20 实测修复：原实现只产出 `size`、从不产出 `margin`，而 `@media print` 又把屏幕态的
     * `body{padding:10px}` 显式归零 ⇒ **项目侧留白恒为 0**，纸张边距整层交给浏览器打印对话框；
     * 用户在对话框里把页边距设为"无"（或驱动本身无边距）时内容直接贴纸边（P-008 现场）。
     * 这里给一个稳定的默认留白，浏览器打印/打印预览与 PDF 输出都会按它内缩。
     */
    private const DEFAULT_PAGE_MARGIN = '10mm';

    /** 占位符识别（双花括号 + 标识符/中文安全字符） */
    private const TPL_TOKEN = '/\{\{\s*([A-Za-z_][A-Za-z0-9_]*|__[a-z]+__)\s*\}\}/u';

    /**
     * 主键「有无」判定（int 自增 / ULID 字符串双兼容的单一出口）
     *
     * 主键可能是自增 int，也可能是 ULID（char(26) 字符串）。
     * 一律用 `> 0` / `<= 0` 判定会踩两个坑：
     *   ① ULID 是非数字串，与 int 比较时 PHP 8 退化为字符串比较，语义不再直观；
     *   ② `(int) '01M38J24…'` 会截断成数字前缀（如 1），等于把不同主键认成同一个。
     * 故此处显式列出「无主键」的四种表示：null / '' / 0 / '0'。
     */
    private static function hasId($id): bool
    {
        return !($id === null || $id === '' || $id === 0 || $id === '0');
    }

    // ============================================================
    // 1. 默认打印列（无模板时的列定义，与导出同源）
    // ============================================================

    /**
     * 默认打印列：field => 表头名
     * 直接复用 ExportService 的口径（export_show=1，老数据回退 is_field=1），
     * 保证「同一菜单的默认打印」与「默认导出」列一致，用户无需二次配置。
     *
     * @return array<string,string>
     */
    public static function defaultColumns($menuId): array
    {
        return ExportService::defaultColumns($menuId);
    }

    // ============================================================
    // 2. 模板 CRUD（cd_print_template，菜单级）
    // ============================================================

    /**
     * 指定菜单的启用模板列表（供打印面板下拉，status=1）
     * @return array<int,array<string,mixed>>
     */
    public static function listTemplates($menuId): array
    {
        return PrintTemplate::where('menu_id', $menuId)
            ->where('status', 1)
            ->where('delete_time', 'exp', Db::raw('is null'))
            ->order('id asc')
            ->select()
            ->toArray();
    }

    /**
     * 全部模板（含停用；**管理页专用**）
     *
     * 与 listTemplates() 的唯一差异是不过滤 status：
     *   - 打印下拉只要启用的（listTemplates）；
     *   - 管理页必须能看到停用模板，否则「停用」= 从管理页消失、再也改不回来。
     * 2026-11-24 修复：此前管理页错误复用了 listTemplates，停用模板不可见。
     */
    public static function allTemplates($menuId): array
    {
        return PrintTemplate::where('menu_id', $menuId)
            ->where('delete_time', 'exp', Db::raw('is null'))
            ->order('id asc')
            ->select()
            ->toArray();
    }

    /**
     * 回收站模板（管理页「回收站」用，按删除时间倒序）
     */
    public static function trashTemplates($menuId): array
    {
        return PrintTemplate::onlyTrashed()
            ->where('menu_id', $menuId)
            ->order('delete_time desc')
            ->select()
            ->toArray();
    }

    /**
     * 从回收站恢复模板（校验归属 + 同名冲突）
     *
     * 为什么查同名：模板名是本菜单内的事实业务键（动作绑定按名解析），
     * 删除后又建了同名模板的，直接恢复会让规则出现两条同名——fail-closed 更安全。
     *
     * @throws \InvalidArgumentException
     */
    public static function restoreTemplate($menuId, $templateId): void
    {
        $tpl = PrintTemplate::onlyTrashed()->where('id', $templateId)->find();
        if (!$tpl) {
            throw new \InvalidArgumentException('回收站中没有该模板');
        }
        if ((string) $tpl['menu_id'] !== (string) $menuId) {
            throw new \InvalidArgumentException('模板不属于当前菜单');
        }
        if (self::templateNameExists($menuId, (string) $tpl['name'])) {
            throw new \InvalidArgumentException('同名模板已存在，请先改名或删除后再恢复');
        }
        $tpl->restore();
    }

    /**
     * 彻底删除回收站模板（物理删除）
     *
     * 只允许删**已软删**的模板：活模板走 deleteTemplate（进回收站），
     * 这里再给一次确认，避免管理页误把在用的模板直接抹掉。
     *
     * @throws \InvalidArgumentException 回收站没有该模板 / 不属于当前菜单
     */
    public static function purgeTemplate($menuId, $templateId): void
    {
        $tpl = PrintTemplate::onlyTrashed()->where('id', $templateId)->find();
        if (!$tpl) {
            throw new \InvalidArgumentException('回收站中没有该模板');
        }
        if ((string) $tpl['menu_id'] !== (string) $menuId) {
            throw new \InvalidArgumentException('模板不属于当前菜单');
        }
        PrintTemplate::destroy($templateId, true);
    }

    /**
     * 取模板（校验归属 menu_id，防跨菜单串用）
     * @throws \InvalidArgumentException 模板不存在 / 不属于该菜单
     */
    public static function getTemplate($menuId, $templateId): array
    {
        $tpl = PrintTemplate::where('id', $templateId)
            ->where('delete_time', 'exp', Db::raw('is null'))
            ->find();
        if (!$tpl) {
            throw new \InvalidArgumentException(ui_lang('ui_prtmsg_tpl_missing', '打印模板不存在'));
        }
        // 两侧统一转字符串比较：主键可能是自增 int，也可能是 ULID 字符串（char(26)）。
        // 只转一侧会让 `!==` 恒真 → 永远误报「不属于当前菜单」。
        if ((string) $tpl['menu_id'] !== (string) $menuId) {
            throw new \InvalidArgumentException(ui_lang('ui_prtmsg_tpl_other_menu', '打印模板不属于当前菜单'));
        }
        return $tpl->toArray();
    }

    /**
     * 按**模板名**解析打印模板 id（动作级模板绑定 `config.print_template` 的解析入口，2026-10-11）
     *
     * 与 `ExportService::templateIdByName()` / `ImportService::templateHeaderByName()` 同一套理由与口径：
     *   · 用**名**不用 id —— 模板主键是 ULID，跨库不可移植（配方重放/迁库后指向别的模板或不存在，
     *     表现是"打出来的是别的样式"却无报错）；
     *   · `cd_print_template` **只有 PRIMARY 唯一索引**（2026-10-11 实测，无 `(menu_id,name)`）
     *     ⇒ 命中 0 条或 >1 条都 fail-closed，绝不"随便挑一条"。
     *
     * 口径与 `getTemplate()` 同源：只过滤软删、**不看 status**（停用模板若已被动作引用仍按引用执行，
     * 与"运行期传 template_id 也不校验 status"的既有行为一致）。
     *
     * @param mixed  $menuId 归属菜单
     * @param string $name   模板名（trim 后比较）
     * @return string 模板 id
     * @throws \InvalidArgumentException 模板不存在 / 同名多条
     */
    public static function templateIdByName($menuId, string $name): string
    {
        $rows = PrintTemplate::where('menu_id', $menuId)
            ->where('name', trim($name))
            ->where('delete_time', 'exp', Db::raw('is null'))
            ->field('id')
            ->select()
            ->toArray();
        if (count($rows) === 0) {
            throw new \InvalidArgumentException(
                ui_lang('ui_prtmsg_tpl_name_missing', '打印模板不存在（或已删除）：') . trim($name)
            );
        }
        if (count($rows) > 1) {
            throw new \InvalidArgumentException(
                ui_lang('ui_prtmsg_tpl_name_dup', '打印模板名在本菜单下不唯一，请先改名去重：') . trim($name)
                . '（' . implode('、', array_column($rows, 'id')) . '）'
            );
        }
        return (string) $rows[0]['id'];
    }

    /**
     * 保存/新建模板（menu_id 归属由调用方校验）
     *
     * @param $menuId      归属菜单
     * @param string $name        模板名
     * @param string $content     HTML 模板内容（含 {{字段}} 占位符；空 = 存纯默认表格模板）
     * @param string $paper       纸张（白名单外一律回落空串）
     * @param string $orientation 方向 portrait|landscape（白名单外回落空串）
     * @param string $remark      备注
     * @param int    $status      启用状态 1/0
     * @param $id          模板 id（>0 更新，否则新增）
     * @return int 模板 id
     */
    public static function saveTemplate(
        $menuId,
        string $name,
        string $content,
        string $paper = '',
        string $orientation = '',
        string $remark = '',
        int $status = 1,
        $id = 0
    ): int|string {
        $name = trim($name);
        if ($name === '') {
            throw new \InvalidArgumentException(ui_lang('ui_glmsg_name_empty', '模板名不能为空'));
        }
        // 更新请求先校验归属（2026-11-23 遗留体检）：`id` 由请求方提供、可被伪造 ——
        // 不校验就能把别家菜单的模板改成自己的（menu_id 一并被改写 = 数据穿越），
        // 或在模板已删除后静默 update 无效果。归属口径复用 getTemplate（软删/归属一次校验）。
        if (self::hasId($id)) {
            self::getTemplate($menuId, $id);
        }
        // 同菜单重名拒绝（2026-11-22）：动作级模板绑定按**模板名**解析，重名会让打印时
        // fail-closed（提示"模板名不唯一"）—— 与其让作者到打印页才发现，不如保存时就拦住。
        if (self::templateNameExists($menuId, $name, $id)) {
            throw new \InvalidArgumentException(
                ui_lang('ui_prtmsg_tpl_dup_name', '本菜单下已有同名打印模板，请换一个名字：') . $name
            );
        }
        $paper = trim($paper);
        if (!in_array($paper, self::PAPERS, true)) {
            $paper = '';
        }
        $orientation = strtolower(trim($orientation));
        if (!in_array($orientation, self::ORIENTATIONS, true)) {
            $orientation = '';
        }
        $data = [
            'menu_id'     => $menuId,
            'name'        => $name,
            'status'      => $status ? 1 : 0,
            'content'     => (string) $content,
            'paper'       => $paper,
            'orientation' => $orientation,
            'remark'      => $remark,
        ];
        if (self::hasId($id)) {
            $data['id'] = $id;
            PrintTemplate::update($data);
            return $id;
        }
        // 勿再加 (int)：ULID 主键下 (int) 会截断成数字前缀
        return PrintTemplate::create($data)->id;
    }

    /** 删除模板（软删；归属校验由调用方保证） */
    public static function deleteTemplate($templateId): void
    {
        PrintTemplate::destroy($templateId);
    }

    // ============================================================
    // 3. 解析打印方案
    // ============================================================

    /**
     * 解析打印方案（模板优先，无模板回退「默认打印」）
     *
     * @param $menuId     目标菜单
     * @param $templateId 模板 id（空 / '0' / 0 = 默认打印；int 自增或 ULID 字符串均可）
     * @param string $pkField    主键列名（列定义为空时回退）
     * @return array{columns:array<string,string>,content:string,paper:string,orientation:string,
     *               is_default:bool,template_id:int|string,template_name:string}
     * @throws \InvalidArgumentException 模板归属不符
     */
    public static function resolvePrint($menuId, $templateId, string $pkField = 'id'): array
    {
        $columns = self::defaultColumns($menuId);
        if (empty($columns)) {
            // 整表未配置展示列 → 宁缺勿猜：至少给主键一列，保证打印不空白
            $columns = [$pkField => $pkField];
        }
        $out = [
            'columns'       => $columns,
            'content'       => '',
            'paper'         => '',
            'orientation'   => '',
            'is_default'    => true,
            'template_id'   => 0,
            'template_name' => '',
            // 供 renderDocument 做行值翻译（外键/枚举 → 名称，2026-11-18 第 12 轮评审）
            'menu_id'       => (string) $menuId,
        ];
        if (self::hasId($templateId)) {
            $tpl = self::getTemplate($menuId, $templateId);
            $out['content']       = (string) ($tpl['content'] ?? '');
            $out['paper']         = (string) ($tpl['paper'] ?? '');
            $out['orientation']   = (string) ($tpl['orientation'] ?? '');
            $out['is_default']    = false;
            // 保持库中原类型：int 库为 int、ULID 库为 26 位字符串；勿强转（强转会在 ULID 下截断）
            $out['template_id']   = $tpl['id'];
            $out['template_name'] = (string) ($tpl['name'] ?? '');
        }
        return $out;
    }

    // ============================================================
    // 4. 渲染
    // ============================================================

    /**
     * 渲染可打印 HTML 文档（含打印样式 + 自动 window.print()）
     *
     * @param string $title  文档标题（一般传菜单名）
     * @param array  $rows   数据行（已由控制器按选中行/搜索条件取好）
     * @param array  $plan   resolvePrint() 结果
     * @param bool   $auto   是否自动唤起打印预览（默认 true）
     * @param string $switcher 打印页内的模板切换器 HTML（buildSwitcher 产出；空则不显示）
     * @param bool   $chrome  是否输出页面外壳（工具栏/标题/打印时间/脚本）。
     *                         管理页草稿预览传 false：只渲染模板正文，避免预览里出现"打印/关闭/共 N 条"；
     *                         正式打印保持 true（默认，不改变既有行为）。
     */
    public static function renderDocument(string $title, array $rows, array $plan, bool $auto = true, string $switcher = '', bool $chrome = true): string
    {
        $columns = $plan['columns'];
        $content = (string) ($plan['content'] ?? '');
        // 2026-11-18 第 12 轮评审（经理 P1-4）：打印件里的外键与枚举此前是**原值**，
        // 单据打出来写着"墓位 15 / 逝者 9 / 收款方式 2"，客户看不懂、也没法当凭证。
        // 这里按本菜单字段元数据把值翻成名称（字典规则见 base\FieldTranslator，导出侧共用）。
        if (!empty($plan['menu_id'])) {
            $rows = \base\FieldTranslator::rows((string) $plan['menu_id'], $rows);
        }

        // 模板里出现 {{__table__}} → 整表一次渲染；否则逐行套模板（每行一块，打印时自动分页）
        if ($content !== '' && preg_match('/\{\{\s*__table__\s*\}\}/u', $content) === 1) {
            $body = str_replace(
                ['{{__table__}}', '{{__total__}}', '{{__date__}}'],
                [self::renderRows($columns, $rows), (string) count($rows), date('Y-m-d H:i:s')],
                $content
            );
        } elseif ($content !== '') {
            $body = self::renderTemplateRows($content, $columns, $rows);
        } else {
            $body = self::renderRows($columns, $rows);
        }

        $page = self::pageRule($plan['paper'] ?? '', $plan['orientation'] ?? '');
        $escTitle = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
        $autoJs = $auto
            ? "\n    // 自动唤起打印预览（用户可在预览里选打印机/份数/纸张）\n"
              . "    window.addEventListener('load', function () { setTimeout(function () { window.print(); }, 300); });"
            : '';
        // 页面外壳（工具栏/标题/时间/脚本）与正文分离：管理页草稿预览只要正文
        $toolbar = $chrome
            ? '<div class="gp-toolbar gp-no-print">
    <button type="button" class="gp-primary" onclick="window.print()">打印</button>
    <button type="button" onclick="window.close()">关闭</button>
    ' . $switcher . '
    <span style="color:#64748b">共 ' . count($rows) . ' 条' . ($plan['is_default'] ? '（默认打印：未选模板）' : '（模板：' . htmlspecialchars((string) $plan['template_name'], ENT_QUOTES, 'UTF-8') . '）') . '</span>
</div>
<h1 class="gp-title">' . $escTitle . '</h1>
<div class="gp-meta">打印时间：' . date('Y-m-d H:i:s') . '</div>
'
            : '';
        $script = $chrome
            ? '<script>' . ($switcher !== ''
                ? "\n    // 模板切换：保留当前查询条件（选中行 ids / 搜索条件），只改 template_id 后重新加载\n"
                  . "    // 2026-11-22：切换模板只重渲染版式，加 preview=1 不再自动弹打印对话框（选模板时误出纸）\n"
                  . "    function gpSwitchTemplate(v) {\n"
                  . "        var u = new URL(location.href);\n"
                  . "        // 显式传 0（而不是删除参数）：动作级绑定在\"未传 template_id\"时会按模板名回流，\n"
                  . "        // 删除参数会让用户选「默认打印」后又被绑定值拉回模板（切换器被锁死）\n"
                  . "        u.searchParams.set('template_id', (v && v !== '0') ? v : '0');\n"
                  . "        u.searchParams.set('preview', '1');\n"
                  . "        location.href = u.toString();\n"
                  . "    }"
                : '') . $autoJs . '
</script>'
            : '';

        return '<!DOCTYPE html>
<html lang="zh-cn">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>' . $escTitle . '</title>
<style>
    /* 打印纸张/方向：@page 依模板配置（空值则跟随浏览器默认）；页边距恒由本引擎给出默认留白 */
    @page { ' . $page . '}
    * { box-sizing: border-box; }
    body { margin: 0; padding: 10px; color: #1f2937; background: #fff;
           font-family: "Microsoft YaHei", "PingFang SC", Arial, sans-serif; font-size: 12px; }
    .gp-toolbar { margin-bottom: 10px; padding: 8px 12px; background: #f5f7fa;
                  border: 1px solid #e2e8f0; border-radius: 4px; }
    .gp-toolbar button { margin-right: 8px; padding: 5px 14px; cursor: pointer;
                         border: 1px solid #cbd5e1; border-radius: 3px; background: #fff; }
    .gp-toolbar button.gp-primary { background: #1e9fff; border-color: #1e9fff; color: #fff; }
    .gp-switch { margin-right: 10px; color: #475569; }
    .gp-switch select { padding: 4px 8px; border: 1px solid #cbd5e1; border-radius: 3px; background: #fff; }
    .gp-title { margin: 0 0 8px; font-size: 16px; font-weight: 700; text-align: center; }
    .gp-meta { margin: 0 0 8px; color: #64748b; font-size: 11px; text-align: right; }
    table.gp-table { width: 100%; border-collapse: collapse; }
    table.gp-table th, table.gp-table td { border: 1px solid #94a3b8; padding: 4px 6px;
                                           text-align: left; vertical-align: top; word-break: break-all; }
    table.gp-table th { background: #f1f5f9; font-weight: 700; }
    .gp-row { page-break-inside: avoid; }
    .gp-row + .gp-row { page-break-before: always; margin-top: 0; }
    @media print {
        .gp-no-print { display: none !important; }
        body { padding: 0; }
    }
</style>
</head>
<body>
' . $toolbar . $body . '
' . $script . '
</body>
</html>';
    }

    /** 默认表格（无模板时的打印内容） */
    public static function renderRows(array $columns, array $rows): string
    {
        $head = '<tr>';
        $head .= '<th style="width:48px">序号</th>';
        foreach ($columns as $name) {
            $head .= '<th>' . htmlspecialchars((string) $name, ENT_QUOTES, 'UTF-8') . '</th>';
        }
        $head .= '</tr>';

        $body = '';
        $i = 0;
        foreach ($rows as $row) {
            $i++;
            $body .= '<tr><td>' . $i . '</td>';
            foreach (array_keys($columns) as $field) {
                $body .= '<td>' . self::cell($row, $field, (string) ($columns[$field] ?? '')) . '</td>';
            }
            $body .= '</tr>';
        }
        if ($body === '') {
            $body = '<tr><td colspan="' . (count($columns) + 1) . '" style="text-align:center;color:#94a3b8">（无数据）</td></tr>';
        }

        // 合计行（2026-11-18 第 17 轮评审）：打印件此前没有合计，一张收费清单打出来
        // 还得拿计算器加一遍。这里对"金额语义"的列求和（列名含 金额/费/价/合计），
        // 其余列留空；单行也照样给（单据类只有一行时合计=该行金额）。
        $sumCols = [];
        foreach ($columns as $field => $name) {
            if (preg_match('/(金额|费用|合计|单价|售价)/u', (string) $name) === 1) {
                $sumCols[$field] = 0.0;
            }
        }
        $tfoot = '';
        if ($sumCols !== [] && $rows) {
            foreach ($rows as $row) {
                foreach (array_keys($sumCols) as $field) {
                    $v = $row[$field] ?? 0;
                    if (is_numeric($v)) {
                        $sumCols[$field] += (float) $v;
                    }
                }
            }
            $tfoot = '<tfoot><tr><td style="text-align:center;background:#f1f5f9">合计</td>';
            foreach (array_keys($columns) as $field) {
                if (array_key_exists($field, $sumCols)) {
                    $tfoot .= '<td class="text-right" style="background:#f1f5f9">¥'
                        . number_format($sumCols[$field], 2) . '</td>';
                } else {
                    $tfoot .= '<td style="background:#f1f5f9"></td>';
                }
            }
            $tfoot .= '</tr></tfoot>';
        }

        return "\n" . '<table class="gp-table"><thead>' . $head . '</thead><tbody>' . $body . '</tbody>'
            . $tfoot . '</table>' . "\n";
    }

    /**
     * 逐行套用模板：每行渲染一次（打印时行与行之间自动分页）
     * 适用于"一物一码/标签/单据"这类一行一页的模板。
     */
    public static function renderTemplateRows(string $content, array $columns, array $rows): string
    {
        if (!$rows) {
            return "\n" . '<div class="gp-row">' . self::replaceTokens($content, [], $columns, 0, 0) . '</div>' . "\n";
        }
        $total = count($rows);
        $html = '';
        $i = 0;
        foreach ($rows as $row) {
            $i++;
            $html .= '<div class="gp-row">' . self::replaceTokens($content, $row, $columns, $i, $total) . '</div>' . "\n";
        }
        return "\n" . $html;
    }

    /**
     * 占位符替换：{{字段名}} → 字段值；{{__index__}}/{{__total__}}/{{__date__}} → 内置变量
     * 未命中的占位符**原样保留**（便于模板作者发现自己写错了字段名，而不是静默变空白）。
     */
    private static function replaceTokens(string $tpl, array $row, array $columns, int $index, int $total): string
    {
        return (string) preg_replace_callback(self::TPL_TOKEN, function (array $m) use ($row, $columns, $index, $total) {
            $key = $m[1];
            switch ($key) {
                case '__index__':
                    return (string) $index;
                case '__total__':
                    return (string) $total;
                case '__date__':
                    return date('Y-m-d H:i:s');
            }
            if (array_key_exists($key, $row)) {
                // 模板正文常自带 `¥{{amount}}`，这里不再补币符（否则 `¥¥1,200.00`）
                return self::cell($row, $key, (string) ($columns[$key] ?? ''), false);
            }
            return $m[0]; // 未定义字段：保留原样，暴露模板笔误
        }, $tpl);
    }

    /** 单元格取值（标量直出；数组/对象转 JSON；一律 HTML 转义） */
    private static function cell(array $row, string $field, string $label = '', bool $withCurrency = true): string
    {
        $v = $row[$field] ?? '';
        if (is_array($v) || is_object($v)) {
            $v = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        // 金额列统一 `¥1,200.00`（2026-11-18 第 22 轮评审 P2-3）：
        // 列表已是这个写法，打印件却是 `1200.00`，同一张纸两种金额格式。
        // ⚠ `$withCurrency=false` 用于**模板渲染**：模板正文里常自带 `¥{{amount}}`，
        //   再补一个币符就成了 `¥¥1,200.00`（2026-11-18 第 7 轮复核实测）。
        if ($label !== '' && is_numeric($v) && preg_match('/(金额|费用|合计|单价|售价|应收|实收)/u', $label) === 1) {
            return ($withCurrency ? '¥' : '') . number_format((float) $v, 2);
        }
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }

    /**
     * @page 规则片段（纸张/方向都为空白时不产出 size，跟随浏览器默认）
     *
     * `margin` **恒产出**（默认 {@see self::DEFAULT_PAGE_MARGIN}）：这是项目侧唯一的纸张留白来源，
     * 见常量注释（2026-09-20 P-008）。`size` 仍按模板配置产出，空值不写。
     */
    private static function pageRule(string $paper, string $orientation): string
    {
        $parts = [];
        if ($paper !== '') {
            $parts[] = $paper;
        }
        if ($orientation !== '') {
            $parts[] = $orientation;
        }
        $size = $parts === [] ? '' : ('size: ' . implode(' ', $parts) . '; ');
        return $size . 'margin: ' . self::DEFAULT_PAGE_MARGIN . '; ';
    }

    /**
     * 打印页内的模板切换器（跨端同源：admin 走按钮下拉面板，layadmin 直接打开本页后在这里切换）
     *
     * 恒含「默认打印（不套模板）」选项 —— 即使用户建了模板，也能一键切回默认样式；
     * 切换由页面内 gpSwitchTemplate 处理：保留当前查询串（选中行 ids / 搜索条件），只改 template_id。
     */
    public static function buildSwitcher($menuId, $currentTemplateId): string
    {
        $list = self::listTemplates($menuId);
        // 主键 int / ULID 双兼容：统一转字符串判断，空串与 '0'、0 都视为「不套模板」
        $currentId  = (string) $currentTemplateId;
        $noTemplate = !self::hasId($currentTemplateId);
        $opts = ['<option value="0"' . ($noTemplate ? ' selected' : '') . '>默认打印（不套模板）</option>'];
        foreach ($list as $t) {
            $id = (string) $t['id'];
            $opts[] = '<option value="' . $id . '"' . ($currentId === $id ? ' selected' : '') . '>'
                . htmlspecialchars((string) $t['name'], ENT_QUOTES, 'UTF-8') . '</option>';
        }
        return '<span class="gp-switch">模板：<select id="gpTplSwitch" onchange="gpSwitchTemplate(this.value)">'
            . implode('', $opts) . '</select></span>';
    }

    /**
     * 参数缺失 / 配置错误时的**提示页**（替代两种坏行为）
     *
     * 背景（2026-09-16 实测）：直接访问打印方法而不带 `menu_id` 时，引擎会退化成
     * 「标题=数据打印 + 只有主键一列」的**静默空打印件**（用户看不出哪里错了）；
     * 而 `template_id` 指向不存在/别家菜单的模板时，`resolvePrint` 抛异常会变成 **500**。
     * 两者都由本方法转成一张可读的提示页 —— 打印动作的失败路径同样**不 500**（与 type23/24 一致）。
     */
    public static function hintDocument(string $message, string $title = '打印无法进行'): string
    {
        $escMsg   = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
        $escTitle = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
        return '<!DOCTYPE html>
<html lang="zh-cn">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>' . $escTitle . '</title>
<style>
    body { margin: 0; padding: 40px 20px; color: #1f2937; background: #f8fafc;
           font-family: "Microsoft YaHei", "PingFang SC", Arial, sans-serif; font-size: 14px; }
    .gp-hint { max-width: 560px; margin: 0 auto; padding: 20px 24px; background: #fff;
               border: 1px solid #e2e8f0; border-left: 4px solid #f59e0b; border-radius: 4px; }
    .gp-hint h1 { margin: 0 0 10px; font-size: 16px; }
    .gp-hint p { margin: 6px 0; line-height: 1.7; color: #475569; }
    .gp-hint code { padding: 1px 5px; background: #f1f5f9; border-radius: 3px; }
    .gp-hint ul { margin: 8px 0 0; padding-left: 20px; color: #475569; line-height: 1.9; }
    .gp-hint button { margin-top: 14px; padding: 6px 16px; cursor: pointer;
                      border: 1px solid #cbd5e1; border-radius: 3px; background: #fff; }
</style>
</head>
<body>
<div class="gp-hint">
    <h1>⚠ ' . $escTitle . '</h1>
    <p>' . $escMsg . '</p>
    <p>正确入口：回到列表页点击「<code>打印</code>」按钮 —— 按钮 URL 会由生成器自动携带 <code>menu_id</code>，
       选中行时还会带上 <code>ids</code>。</p>
    <button type="button" onclick="window.close()">关闭本页</button>
</div>
</body>
</html>';
    }

    /** 可打印 HTML 响应（直接 return 给浏览器，不下载） */
    public static function buildPrintResponse(string $html): Response
    {
        return response($html)->header(['Content-Type' => 'text/html; charset=utf-8']);
    }

    /** 模板占位符说明（管理页/文档共用，保证口径单一） */
    public static function tokenHelp(): array
    {
        return [
            '{{字段名}}'     => '该字段的值（按菜单字段标识，如 {{t_text}}）',
            '{{__index__}}'  => '行序号（从 1 起）',
            '{{__total__}}'  => '本次打印的总行数',
            '{{__date__}}'   => '打印时间（Y-m-d H:i:s）',
            '{{__table__}}'  => '默认表格整体：模板里写它就按"整表一次"打印（不分页）；不写则逐行套模板、行间自动分页',
        ];
    }

    // ============================================================
    // 5. 模板设计辅助（字段池 / 预览数据 / 草稿预览 / 复制）
    // ============================================================
    //
    // 背景（2026-11-22 打印功能优化）：模板管理页此前只有"名称 + 纸张 + 一个大文本框"，
    // 作者得背字段标识、看不到版式、只能保存后去列表页点打印验证；模板多了也没法复用。
    // 本节把"设计模板需要的能力"收进引擎，管理页只做展示与交互，口径仍单一。

    /**
     * 字段池：本菜单**全部登记字段**（含未勾选"导出显示"的字段）
     *
     * 为什么不止 export_show=1：默认打印列取导出列，是为了"零配置也能打"；
     * 但模板作者经常要用明细字段（备注/规格/经办人）而不想把它加进导出列。
     * 占位符替换只看数据行里有没有这个键（allList 返回整行），
     * 故这里把全部业务字段都给出，并保留 export_show 供前端分组提示。
     *
     * @return array<int,array{field:string,name:string,type:int,export_show:int,in_default:int}>
     */
    public static function allFields($menuId): array
    {
        $out = [];
        // 「是否在默认打印列」以 defaultColumns() 的实际结果为准（2026-11-23 遗留体检）：
        // 此前前端按 export_show 推断，把历史无键（-1）的字段也当成默认列 —— 一旦同表另有
        // export_show=1 的字段，defaultColumns 只取 =1，这些 -1 字段其实**不在**默认列，分组会误导。
        $defaultKeys = array_fill_keys(array_keys(self::defaultColumns($menuId)), true);
        try {
            $fields = MetaField::where('menu_id', $menuId)
                ->where('delete_time', 'exp', Db::raw('is null'))
                ->order('sortid asc, id asc')
                ->select()
                ->toArray();
        } catch (\Throwable $e) {
            return $out;
        }
        foreach ($fields as $f) {
            $field = (string) ($f['field'] ?? '');
            if ($field === '') {
                continue;
            }
            $name = (string) ($f['name'] ?? '');
            $out[] = [
                'field'       => $field,
                'name'        => $name !== '' ? $name : $field,
                'type'        => (int) ($f['type'] ?? 0),
                // 三态：1=在默认导出/打印列里，0=明确排除，-1 历史无键（老数据）
                'export_show' => isset($f['export_show']) ? (int) $f['export_show'] : -1,
                // 1 = 真正出现在默认打印列（与 defaultColumns 同源，前端分组以此为准）
                'in_default'  => isset($defaultKeys[$field]) ? 1 : 0,
            ];
        }
        // 主键一般不在业务字段里，但模板里常要打单号（如「单据号：{{id}}」）
        if ($out !== [] && !in_array('id', array_column($out, 'field'), true)) {
            array_unshift($out, [
                'field'       => 'id',
                'name'        => 'ID',
                'type'        => 0,
                'export_show' => 0,
                'in_default'  => isset($defaultKeys['id']) ? 1 : 0,
            ]);
        }
        return $out;
    }

    /**
     * 预览数据：优先取本菜单真实首条记录；无记录（或菜单无单表服务）时按字段造样例
     *
     * 为什么不用空数组：模板里的 `{{字段}}` 未命中会**原样保留**（这是刻意设计的笔误暴露），
     * 用空数据预览会满屏 `{{t_text}}`，看不出表格宽度与排版 —— 反而像模板坏了。
     *
     * @param array $columns 兜底列（字段池为空时至少保证有东西可渲染）
     * @return array{rows:array,source:string} source: data=真实数据 / sample=样例 / empty=没有任何字段
     */
    public static function previewRows($menuId, array $columns = [], int $limit = 3): array
    {
        $limit = max(1, $limit);
        // ① 优先「数据模型 + LIMIT」（2026-11-23 遗留体检）：真实大表上万行时，
        //    allList() 全量取回再截首条会把预览拖到几秒。modelClass 查询失败返回 null。
        $rows = self::queryRowsLimited($menuId, $limit);
        if ($rows !== null && $rows !== []) {
            return ['rows' => $rows, 'source' => 'data'];
        }
        // ② 模型路径不可用（虚拟表 / 无软删列 / 无表）→ 回退 allList 全量截首条（历史行为）
        if ($rows === null) {
            try {
                $svc = ImportService::targetServiceClass($menuId);
                $all = $svc::allList([])->toArray();
                if ($all !== []) {
                    return ['rows' => array_slice($all, 0, $limit), 'source' => 'data'];
                }
            } catch (\Throwable $e) {
                // 菜单无单表数据服务（虚拟表 / 组装菜单 / 无表）→ 退回样例数据
            }
        }
        // ③ 无数据 / 无可用模型 → 按字段造样例
        $fields = self::allFields($menuId);
        if ($fields === []) {
            $sample = [];
            foreach ($columns as $field => $name) {
                $sample[(string) $field] = '示例' . $name;
            }
            return ['rows' => $sample === [] ? [] : [$sample], 'source' => $sample === [] ? 'empty' : 'sample'];
        }
        $row = [];
        foreach ($fields as $f) {
            $row[$f['field']] = self::sampleValue($f);
        }
        return ['rows' => [$row], 'source' => 'sample'];
    }

    /**
     * 用数据模型取前 N 行（2026-11-23 新增）
     *
     * 为什么不用 allList()：它没有 limit 入口（322 个数据服务的签名统一为 array $params，
     * 只认 where/field/order）—— 预览只要 1~3 行却把整表取回，大表下明显卡顿。
     * 这里经菜单 → cd_table → 数据模型（`data\model\{表类名}`）直接 limit 查询，
     * 与数据服务同一模型、同一软删口径；**任何一步不可用都返回 null 交给调用方回退**。
     *
     * @return array|null null = 模型路径不可用（调用方回退 allList）
     */
    private static function queryRowsLimited($menuId, int $limit): ?array
    {
        try {
            $menu = \data\model\Menu::where('menu_id', $menuId)
                ->where('delete_time', 'exp', Db::raw('is null'))
                ->find();
            $tableId = $menu ? (string) ($menu['table_id'] ?? '') : '';
            if ($tableId === '' || (function_exists('has_id') && !has_id($tableId))) {
                return null;
            }
            $modelClass = ImportService::modelClassOfTable($tableId);
            if (!class_exists($modelClass)) {
                return null;
            }
            $model = new $modelClass();
            $pk = (string) $model->getPk();
            if ($pk === '') {
                return null;
            }
            return $modelClass::where('delete_time', 'exp', Db::raw('is null'))
                ->order($pk, 'desc')
                ->limit($limit)
                ->select()
                ->toArray();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * 按字段元数据造一个像样的样例值（只为看版式，不是业务数据）
     *
     * 日期/金额/数量给真实形态：模板里 `{{__date__}}` 和 `¥{{amount}}` 的宽度、
     * 换行位置都能提前暴露 —— 全填"示例文字"反而看不出数字列是否够宽。
     */
    private static function sampleValue(array $f): string
    {
        $name = (string) ($f['name'] ?? '');
        $type = (int) ($f['type'] ?? 0);
        if ($type === 9) {
            return date('Y-m-d');
        }
        if (preg_match('/(金额|费用|价格|单价|合计|应收|实收|余额)/u', $name) === 1) {
            return '1280.00';
        }
        if (preg_match('/(数量|个数|份数|次数)/u', $name) === 1) {
            return '2';
        }
        if ($type === 10 || preg_match('/(图片|照片|附件)/u', $name) === 1) {
            return '（图片）';
        }
        return '示例' . ($name !== '' ? $name : '值');
    }

    /**
     * 草稿预览：按**当前编辑器内容**渲染一张可打印 HTML（不自动唤起打印）
     *
     * 与真实打印页的唯一差别：数据可能来自样例（source=sample），模板名固定为"（未保存的草稿）"。
     * 纸张/方向、逐行分页、金额合计、字段翻译都与正式打印完全同源 —— 预览看到什么，打出来就是什么。
     *
     * @return array{html:string,source:string,rows:int}
     */
    public static function renderDraft($menuId, string $content, string $paper = '', string $orientation = '', float $zoom = 0.75): array
    {
        $columns = self::defaultColumns($menuId);
        if ($columns === []) {
            // 菜单未配导出列时，用字段池兜底（比只有主键一列更有参考价值）
            foreach (self::allFields($menuId) as $f) {
                $columns[$f['field']] = $f['name'];
            }
        }
        if ($columns === []) {
            $columns = ['id' => 'ID'];
        }
        $preview = self::previewRows($menuId, $columns);
        $plan = [
            'columns'       => $columns,
            'content'       => $content,
            'paper'         => $paper,
            'orientation'   => $orientation,
            'is_default'    => false,
            'template_id'   => 0,
            'template_name' => '（未保存的草稿）',
            'menu_id'       => (string) $menuId,
        ];
        // chrome=false：预览只出模板正文（不带工具栏/标题/脚本），iframe sandbox 下也不会有脚本报错
        $html = self::renderDocument('模板预览', $preview['rows'], $plan, false, '', false);
        // 草稿预览按 A4 正文宽度（约 760px）渲染：字段多的宽表在 500px 窄 iframe 里会被压成
        // 每列几个字的竖排（2026-11-22 实测），看不出列宽与换行。窄容器改为横向滚动 + 可调缩放；
        // zoom 由管理页预览头部下拉传入（0.4~1.5，默认 0.75），超宽模板可拉到 50% 一屏看全。
        $zoom = max(0.4, min(1.5, $zoom));
        $html = str_replace(
            '</style>',
            "\n    /* 草稿预览：按 A4 正文宽度渲染，窄容器横向滚动（避免宽表被压成竖排） */\n"
            . "    body { width: 760px; min-width: 760px; zoom: " . $zoom . "; }\n</style>",
            $html,
            $replaced
        );
        return [
            'html'   => $html,
            'source' => $preview['source'],
            'rows'   => count($preview['rows']),
        ];
    }

    /**
     * 复制模板（同菜单内克隆，默认停用候选名「原名（副本）」）
     *
     * 为什么需要：单据类模板往往只差抬头/落款几行，此前只能整段复制粘贴重填。
     * 副本沿用原状态（启用/停用）与纸张方向，方便"先克隆再改"。
     *
     * @return int|string 新模板主键
     */
    public static function duplicateTemplate($menuId, $templateId)
    {
        $tpl  = self::getTemplate($menuId, $templateId);
        $base = (string) $tpl['name'] . '（副本）';
        $name = $base;
        $i    = 2;
        while (self::templateNameExists($menuId, $name)) {
            $name = $base . $i;
            $i++;
            if ($i > 99) {
                break;
            }
        }
        return self::saveTemplate(
            $menuId,
            $name,
            (string) ($tpl['content'] ?? ''),
            (string) ($tpl['paper'] ?? ''),
            (string) ($tpl['orientation'] ?? ''),
            (string) ($tpl['remark'] ?? ''),
            (int) ($tpl['status'] ?? 1)
        );
    }

    /**
     * 模板 → 动作绑定（写 `cd_action.config.print_template`）
     *
     * 管理页的「绑定到动作」用它：勾选本菜单的打印动作后，这些按钮的
     * `config.print_template` 指向本模板名；取消勾选只清「原本就绑本模板」的动作，
     * 不碰绑到其它模板的动作。返回实际改动的动作数。
     *
     * 设计取舍：只按**模板名**写 config（与读取侧 `templateIdByName()` 同口径），
     * 不写 id —— 模板删除重建后按名解析会 fail-closed，而不是静默打到旧模板。
     *
     * @param string $menuId     菜单（模板归属）
     * @param string $templateId 模板主键
     * @param array  $actionIds  要绑定的动作 id 列表（空 = 全部解绑本模板）
     * @return int 实际写入的动作数
     */
    public static function bindToActions(string $menuId, string $templateId, array $actionIds): int
    {
        $tpl  = self::getTemplate($menuId, $templateId);
        $name = (string) ($tpl['name'] ?? '');
        if ($name === '') {
            throw new \InvalidArgumentException('模板名称为空，无法绑定');
        }
        $wanted = [];
        foreach ($actionIds as $id) {
            $id = trim((string) $id);
            if ($id !== '') {
                $wanted[$id] = true;
            }
        }
        $changed = 0;
        foreach (Action::where('menu_id', $menuId)->where('type', 25)->select() as $action) {
            $cfg     = json_decode((string) ($action['config'] ?? ''), true);
            $cfg     = is_array($cfg) ? $cfg : [];
            $current = (string) ($cfg['print_template'] ?? '');
            $bind    = isset($wanted[(string) $action['id']]);
            if ($bind && $current === $name) {
                continue; // 已绑本模板，不重复写
            }
            if (!$bind && $current !== $name) {
                continue; // 只解绑本模板，不动绑到其它模板的动作
            }
            if ($bind) {
                $cfg['print_template'] = $name;
            } else {
                unset($cfg['print_template']);
            }
            $action->config = $cfg === [] ? '' : json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $action->save();
            $changed++;
        }
        return $changed;
    }

    /**
     * 同菜单下是否已有同名模板（软删的不算；$excludeId 用于"改自己"时排除自身）
     *
     * 为什么要拦：动作级模板绑定（`config.print_template`）按**模板名**解析，
     * 重名会让解析 fail-closed（打印报"模板名不唯一"）。与其让作者在打印时才发现，
     * 不如保存时就拒绝 —— 模板名在本菜单内就是事实上的业务键。
     */
    public static function templateNameExists($menuId, string $name, $excludeId = 0): bool
    {
        $q = PrintTemplate::where('menu_id', $menuId)
            ->where('name', trim($name))
            ->where('delete_time', 'exp', Db::raw('is null'));
        if (self::hasId($excludeId)) {
            $q->where('id', '<>', $excludeId);
        }
        return $q->count() > 0;
    }
}
