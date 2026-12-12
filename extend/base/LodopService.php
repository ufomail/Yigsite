<?php
declare(strict_types=1);

namespace base;

use data\model\Action;
use data\model\LodopTemplate;
use think\Response;
use think\facade\Db;

/**
 * gtsys LODOP 打印引擎（客户端控件驱动，对照 PrintService / ExportService 同构设计）
 *
 * 与 type25（print，浏览器 window.print）的分工：
 *   - type25：服务端产可打印 HTML → 浏览器打印对话框；跨平台零安装，但无法免预览直打、无法精确定位。
 *   - type28（本引擎）：服务端产「LODOP 打印页」→ 客户端控件（C-Lodop / LODOP）驱动打印机；
 *     支持指定打印机、份数、免预览直打、打印维护（设计器微调）、一物一码/标签逐张分页。
 *   **两者模板实体互相独立**：本引擎只读 cd_lodop_template，不碰 cd_print_template。
 *
 * 模板实体 `cd_lodop_template`（菜单级，归属 menu_id），一个模板由三段组成：
 *   - content   打印内容 HTML 模板（`{{字段}}` 占位符；含 `{{__table__}}` = 整表一次用 ADD_PRINT_TABLE）
 *   - setup_code 设置代码（LODOP 指令模板，可含 `{{字段}}`；打印设计器导出的 ADD_PRINT_* 语句粘这里）
 *   - print_css  打印样式（随内容一起注入，LODOP 不继承页面样式，故必须随片段下发）
 * 打印方式 print_mode：preview（预览，默认）/ print（免预览直打）/ setup（打印维护）。
 *
 * 占位符（与 type25 同源口径，双花括号；单花括号会吃掉模板里的 CSS/JS）：
 *   {{字段名}}      字段值：content 里 HTML 转义；setup_code 里按 JS 字符串字面量内容转义
 *   {{__index__}}   行序号（从 1 起）
 *   {{__total__}}   本次打印总行数
 *   {{__date__}}    打印时间
 *   {{__table__}}   默认表格整体（仅 content 有意义；出现即「整表一次」，否则逐行、行间自动分页）
 *
 * 安全边界（与 type25 一致）：content / setup_code 属**管理员录入的受信内容**
 *   （打印模板管理页是后台受权限保护的入口）；setup_code 在前端以 `new Function` 执行，
 *   故**不得**把普通业务用户的输入直接拼进模板。
 *
 * 红线：本引擎只经数据模型访问数据（cd_lodop_template 经 data\model\LodopTemplate，
 *       cd_menu 经 data\model\Menu），不做 db() 直查。
 */
class LodopService
{
    /** 纸张白名单（'' = 跟随打印机默认；其余直接进 LODOP SET_PRINT_PAGESIZE 的纸张名） */
    private const PAPERS = ['', 'A4', 'A5', 'A3', 'B5', 'Letter'];

    /** 方向白名单（'' = 纵向默认） */
    private const ORIENTATIONS = ['', 'portrait', 'landscape'];

    /** 打印方式白名单（'' 等同 preview） */
    private const MODES = ['', 'preview', 'print', 'setup'];

    /** 占位符识别（双花括号 + 标识符/中文安全字符） */
    private const TPL_TOKEN = '/\{\{\s*([A-Za-z_][A-Za-z0-9_]*|__[a-z]+__)\s*\}\}/u';

    /**
     * 主键「有无」判定（int 自增 / ULID 字符串双兼容的单一出口）
     *
     * 与 PrintService::hasId 同源：ULID 是非数字串，`(int)` 会截断成数字前缀，
     * 故「无主键」显式列出四种表示：null / '' / 0 / '0'。
     */
    private static function hasId($id): bool
    {
        return !($id === null || $id === '' || $id === 0 || $id === '0');
    }

    /** 静态资源根（gtsys-lodop.js 与 lodop/LodopFuncs.js 所在目录，可由 config/lodop.php 覆盖） */
    public static function assetBase(): string
    {
        $base = (string) config('lodop.assets', '/admin/js');
        return rtrim($base === '' ? '/admin/js' : $base, '/');
    }

    /** LODOP 客户端控件脚本 URL（默认随项目提供 public/admin/js/lodop/LodopFuncs.js） */
    public static function lodopJs(): string
    {
        $js = (string) config('lodop.js', '');
        return $js !== '' ? $js : self::assetBase() . '/lodop/LodopFuncs.js';
    }

    /** 商业授权号（不内置任何第三方授权号；留空 = 未授权，前端不调用 SET_LICENSES） */
    public static function certNo(): string
    {
        return trim((string) config('lodop.certno', ''));
    }

    // ============================================================
    // 1. 默认打印列（无模板时的列定义，与导出/type25 打印同源）
    // ============================================================

    /**
     * 默认打印列：field => 表头名
     * 复用 ExportService 的口径（export_show=1，老数据回退 is_field=1），
     * 保证「同一菜单的默认导出 / type25 默认打印 / LODOP 默认打印」三处列完全一致。
     *
     * @return array<string,string>
     */
    public static function defaultColumns($menuId): array
    {
        return ExportService::defaultColumns($menuId);
    }

    // ============================================================
    // 2. 模板 CRUD（cd_lodop_template，菜单级）
    // ============================================================

    /**
     * 指定菜单的启用模板列表（供打印面板下拉 / 管理页，status=1）
     * @return array<int,array<string,mixed>>
     */
    public static function listTemplates($menuId): array
    {
        return LodopTemplate::where('menu_id', $menuId)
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
        return LodopTemplate::where('menu_id', $menuId)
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
        return LodopTemplate::onlyTrashed()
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
        $tpl = LodopTemplate::onlyTrashed()->where('id', $templateId)->find();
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
        $tpl = LodopTemplate::onlyTrashed()->where('id', $templateId)->find();
        if (!$tpl) {
            throw new \InvalidArgumentException('回收站中没有该模板');
        }
        if ((string) $tpl['menu_id'] !== (string) $menuId) {
            throw new \InvalidArgumentException('模板不属于当前菜单');
        }
        LodopTemplate::destroy($templateId, true);
    }

    /**
     * 取模板（校验归属 menu_id，防跨菜单串用）
     * @throws \InvalidArgumentException 模板不存在 / 不属于该菜单
     */
    public static function getTemplate($menuId, $templateId): array
    {
        $tpl = LodopTemplate::where('id', $templateId)
            ->where('delete_time', 'exp', Db::raw('is null'))
            ->find();
        if (!$tpl) {
            throw new \InvalidArgumentException(ui_lang('ui_glmsg_tpl_missing', 'LODOP 打印模板不存在'));
        }
        // 两侧统一转字符串比较：主键可能是自增 int，也可能是 ULID 字符串（char(26)）。
        // 只转一侧会让 `!==` 恒真 → 永远误报「不属于当前菜单」。
        if ((string) $tpl['menu_id'] !== (string) $menuId) {
            throw new \InvalidArgumentException(ui_lang('ui_glmsg_tpl_other_menu', 'LODOP 打印模板不属于当前菜单'));
        }
        return $tpl->toArray();
    }

    /**
     * 按**模板名**解析 LODOP 打印模板 id（动作级模板绑定 `config.lodop_template` 的解析入口，2026-10-11）
     *
     * 与 `PrintService::templateIdByName()`（type25）、`ExportService::templateIdByName()`（type6）同一套
     * 理由与口径：用**名**不用 id（模板主键是 ULID、跨库不可移植）；`cd_lodop_template` **只有 PRIMARY
     * 唯一索引**（2026-10-11 实测，无 `(menu_id,name)`）⇒ 命中 0 条或 >1 条都 fail-closed。
     * 只过滤软删、不看 status，与 `getTemplate()` 同源。
     *
     * @param mixed  $menuId 归属菜单
     * @param string $name   模板名（trim 后比较）
     * @return string 模板 id
     * @throws \InvalidArgumentException 模板不存在 / 同名多条
     */
    public static function templateIdByName($menuId, string $name): string
    {
        $rows = LodopTemplate::where('menu_id', $menuId)
            ->where('name', trim($name))
            ->where('delete_time', 'exp', Db::raw('is null'))
            ->field('id')
            ->select()
            ->toArray();
        if (count($rows) === 0) {
            throw new \InvalidArgumentException(
                ui_lang('ui_glmsg_tpl_name_missing', 'LODOP 打印模板不存在（或已删除）：') . trim($name)
            );
        }
        if (count($rows) > 1) {
            throw new \InvalidArgumentException(
                ui_lang('ui_glmsg_tpl_name_dup', 'LODOP 打印模板名在本菜单下不唯一，请先改名去重：') . trim($name)
                . '（' . implode('、', array_column($rows, 'id')) . '）'
            );
        }
        return (string) $rows[0]['id'];
    }

    /**
     * 保存/新建模板（$data['menu_id'] 归属由调用方校验）
     *
     * 入参 $data 支持的键（其余忽略）：
     *   id / name / content / setup_code / print_css / paper / orientation
     *   / printer / copies / print_mode / remark / status
     * 纸张、方向、打印方式一律**白名单回落**（非法值静默归 ''），
     * 份数回落为 1（<=0 或非数字）。
     *
     * @return int|string 模板主键（保持库中原类型：ULID 库为 26 位字符串）
     * @throws \InvalidArgumentException 模板名为空
     */
    public static function saveTemplate($menuId, array $data)
    {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw new \InvalidArgumentException(ui_lang('ui_glmsg_name_empty', '模板名不能为空'));
        }
        // 更新请求先校验归属（2026-11-23 遗留体检）：id 由请求方提供、可被伪造 ——
        // 不校验就能把别家菜单的模板改成自己的（数据穿越），或对已删除 id 静默 update。
        if (self::hasId($data['id'] ?? 0)) {
            self::getTemplate($menuId, $data['id']);
        }
        // 同菜单重名拒绝（2026-11-22）：动作级绑定 `config.lodop_template` 按模板名解析，
        // 重名会让打印时 fail-closed（"模板名不唯一"）—— 保存时就拦住，别留到出纸现场。
        if (self::templateNameExists($menuId, $name, $data['id'] ?? 0)) {
            throw new \InvalidArgumentException(
                ui_lang('ui_glmsg_tpl_dup_name', '本菜单下已有同名 LODOP 打印模板，请换一个名字：') . $name
            );
        }
        $paper = trim((string) ($data['paper'] ?? ''));
        if (!in_array($paper, self::PAPERS, true)) {
            $paper = '';
        }
        $orientation = strtolower(trim((string) ($data['orientation'] ?? '')));
        if (!in_array($orientation, self::ORIENTATIONS, true)) {
            $orientation = '';
        }
        $mode = strtolower(trim((string) ($data['print_mode'] ?? '')));
        if (!in_array($mode, self::MODES, true)) {
            $mode = '';
        }
        $copies = (int) ($data['copies'] ?? 1);
        if ($copies <= 0) {
            $copies = 1;
        }
        $row = [
            'menu_id'     => $menuId,
            'name'        => $name,
            // 未显式传 status（接口直调/单测）→ 默认启用（与 PrintService::saveTemplate 的 $status=1 同口径）；
            // 显式传 0 才停用（管理页取消勾选即传 0）
            'status'      => array_key_exists('status', $data) ? (!empty($data['status']) ? 1 : 0) : 1,
            'content'     => (string) ($data['content'] ?? ''),
            'setup_code'  => (string) ($data['setup_code'] ?? ''),
            'print_css'   => (string) ($data['print_css'] ?? ''),
            'paper'       => $paper,
            'orientation' => $orientation,
            'printer'     => trim((string) ($data['printer'] ?? '')),
            'copies'      => $copies,
            'print_mode'  => $mode,
            'remark'      => (string) ($data['remark'] ?? ''),
        ];
        $id = $data['id'] ?? 0;
        if (self::hasId($id)) {
            $row['id'] = $id;
            LodopTemplate::update($row);
            return $id;
        }
        // 勿再加 (int)：ULID 主键下 (int) 会截断成数字前缀
        return LodopTemplate::create($row)->id;
    }

    /** 删除模板（软删；归属校验由调用方保证） */
    public static function deleteTemplate($templateId): void
    {
        LodopTemplate::destroy($templateId);
    }

    // ============================================================
    // 3. 解析打印方案
    // ============================================================

    /**
     * 解析打印方案（模板优先，无模板回退「默认打印」：export_show 列成表）
     *
     * @param $menuId     目标菜单
     * @param $templateId 模板 id（空 / '0' / 0 = 默认打印；int 自增或 ULID 字符串均可）
     * @param string $pkField 主键列名（列定义为空时回退）
     * @return array{columns:array<string,string>,content:string,setup_code:string,print_css:string,
     *               paper:string,orientation:string,printer:string,copies:int,mode:string,
     *               is_default:bool,template_id:int|string,template_name:string}
     * @throws \InvalidArgumentException 模板归属不符
     */
    public static function resolvePlan($menuId, $templateId, string $pkField = 'id'): array
    {
        $columns = self::defaultColumns($menuId);
        if (empty($columns)) {
            // 整表未配置展示列 → 宁缺勿猜：至少给主键一列，保证打印不空白
            $columns = [$pkField => $pkField];
        }
        $out = [
            'columns'       => $columns,
            'content'       => '',
            'setup_code'    => '',
            'print_css'     => '',
            'paper'         => '',
            'orientation'   => '',
            'printer'       => '',
            'copies'        => 1,
            'mode'          => 'preview',
            'is_default'    => true,
            'template_id'   => 0,
            'template_name' => '',
            // 供 renderDocument 做行值翻译（外键/枚举 → 名称，与 type25 打印同口径）
            'menu_id'       => (string) $menuId,
        ];
        if (self::hasId($templateId)) {
            $tpl = self::getTemplate($menuId, $templateId);
            $out['content']       = (string) ($tpl['content'] ?? '');
            $out['setup_code']    = (string) ($tpl['setup_code'] ?? '');
            $out['print_css']     = (string) ($tpl['print_css'] ?? '');
            $out['paper']         = (string) ($tpl['paper'] ?? '');
            $out['orientation']   = (string) ($tpl['orientation'] ?? '');
            $out['printer']       = (string) ($tpl['printer'] ?? '');
            $out['copies']        = max(1, (int) ($tpl['copies'] ?? 1));
            $mode                 = (string) ($tpl['print_mode'] ?? '');
            $out['mode']          = $mode === '' ? 'preview' : $mode;
            $out['is_default']    = false;
            // 保持库中原类型：int 库为 int、ULID 库为 26 位字符串；勿强转（强转会在 ULID 下截断）
            $out['template_id']   = $tpl['id'];
            $out['template_name'] = (string) ($tpl['name'] ?? '');
        }
        return $out;
    }

    // ============================================================
    // 4. 渲染打印页
    // ============================================================

    /** 基础打印样式（LODOP 不继承页面样式，故随每段片段一起下发） */
    private static function basePrintCss(): string
    {
        return 'body{margin:0;color:#1f2937;background:#fff;'
            . 'font-family:"Microsoft YaHei","PingFang SC",Arial,sans-serif;font-size:12px;}'
            . 'table.gp-table{width:100%;border-collapse:collapse;}'
            . 'table.gp-table th,table.gp-table td{border:1px solid #94a3b8;padding:4px 6px;'
            . 'text-align:left;vertical-align:top;word-break:break-all;}'
            . 'table.gp-table th{background:#f1f5f9;font-weight:700;}'
            . '.gl-title{margin:0 0 8px;font-size:16px;font-weight:700;text-align:center;}'
            . '.gl-meta{margin:0 0 8px;color:#64748b;font-size:11px;text-align:right;}';
    }

    /**
     * 渲染 LODOP 打印页（数据 + 指令 + 样式 + 打印机/份数控制条）
     *
     * @param string $title    文档标题（一般传菜单名）
     * @param array  $rows     数据行（已由控制器按选中行/搜索条件取好）
     * @param array  $plan     resolvePlan() 结果
     * @param string $switcher 模板切换器 HTML（buildSwitcher 产出；空则不显示）
     * @param bool   $auto     是否按模板 print_mode 自动执行一次（默认 true）。
     *                         模板切换（URL 带 preview=1）时传 false：只重渲染版式，不重复出纸。
     */
    public static function renderDocument(string $title, array $rows, array $plan, string $switcher = '', bool $auto = true): string
    {
        $columns   = $plan['columns'];
        $content   = (string) ($plan['content'] ?? '');
        $setupCode = trim((string) ($plan['setup_code'] ?? ''));
        $printCss  = (string) ($plan['print_css'] ?? '');
        // 2026-11-22 打印功能优化：与 type25 打印同口径做"值 → 名称"翻译。
        // 此前 LODOP 单据直接打外键/枚举原值（"墓位 15 / 收款方式 2"），
        // 与同菜单的普通打印件（已翻译）不一致，客户拿去做凭证看不懂。字典规则见 FieldTranslator。
        if (!empty($plan['menu_id'])) {
            $rows = FieldTranslator::rows((string) $plan['menu_id'], $rows);
        }
        // 模板里出现 {{__table__}} → 整表一次（ADD_PRINT_TABLE，自动跨页）；
        // 否则逐行套模板（每行一块，打印时行间自动分页：标签/单据场景）
        $tableMode = $content !== '' && preg_match('/\{\{\s*__table__\s*\}\}/u', $content) === 1;

        $fragments = [];
        if ($tableMode) {
            // 整表一次：{{__table__}} 就地换成默认表格整体（与 export/type25 同源列），
            // 其余内置变量（__total__/__date__）按「本次打印总行数」替换（整表只有一段，index 恒 0）
            $tableHtml = PrintService::renderRows($columns, $rows);
            $fragments[] = [
                'data'  => [],
                'html'  => self::replaceTokensHtml(
                    str_replace('{{__table__}}', $tableHtml, $content),
                    [],
                    $columns,
                    0,
                    count($rows)
                ),
                'setup' => $setupCode === '' ? '' : self::replaceTokensJs($setupCode, [], $columns, 0, count($rows)),
            ];
        } elseif ($content !== '' || $setupCode !== '') {
            $total = count($rows);
            $i = 0;
            foreach ($rows as $row) {
                $i++;
                $fragments[] = [
                    // 原始行数据（setup_code 里可写 row.字段 取值）；数组/对象原样透传
                    'data'  => $row,
                    'html'  => $content === '' ? '' : self::replaceTokensHtml($content, $row, $columns, $i, $total),
                    'setup' => $setupCode === '' ? '' : self::replaceTokensJs($setupCode, $row, $columns, $i, $total),
                ];
            }
            if ($fragments === []) {
                // 无数据：仍渲染一次空模板，便于核对版式（与 type25 同口径）
                $fragments[] = [
                    'data'  => [],
                    'html'  => $content === '' ? '' : self::replaceTokensHtml($content, [], $columns, 0, 0),
                    'setup' => $setupCode === '' ? '' : self::replaceTokensJs($setupCode, [], $columns, 0, 0),
                ];
            }
        } else {
            // 无模板默认打印：整表一次（与默认导出的列同源）
            $fragments[] = [
                'data'  => [],
                'html'  => PrintService::renderRows($columns, $rows),
                'setup' => '',
            ];
            $tableMode = true;
        }

        $payload = [
            'task'      => $title,
            'paper'     => (string) ($plan['paper'] ?? ''),
            'landscape' => (string) ($plan['orientation'] ?? '') === 'landscape',
            'printer'   => (string) ($plan['printer'] ?? ''),
            'copies'    => max(1, (int) ($plan['copies'] ?? 1)),
            'mode'      => (string) ($plan['mode'] ?? 'preview'),
            'auto'      => $auto,
            'certno'    => self::certNo(),
            'tableMode' => $tableMode,
            'css'       => self::basePrintCss() . $printCss,
            'rows'      => $fragments,
        ];

        $escTitle  = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
        $lodopJs   = htmlspecialchars(self::lodopJs(), ENT_QUOTES, 'UTF-8');
        $driverJs  = htmlspecialchars(self::assetBase() . '/gtsys-lodop.js', ENT_QUOTES, 'UTF-8');
        $json      = json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );
        $metaDesc  = $plan['is_default']
            ? '默认打印（未选模板）'
            : '模板：' . htmlspecialchars((string) $plan['template_name'], ENT_QUOTES, 'UTF-8');

        // 页面自身样式（预览区）。打印内容样式走 payload.css，随片段下发。
        // 模板 CSS 先注入（预览区才看得到版式），工具栏样式随后覆盖同名选择器。
        $pageCss = self::basePrintCss() . $printCss;

        return '<!DOCTYPE html>
<html lang="zh-cn">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>' . $escTitle . '</title>
<style>
    ' . $pageCss . '
    .gl-toolbar { margin-bottom: 10px; padding: 8px 12px; background: #f5f7fa;
                  border: 1px solid #e2e8f0; border-radius: 4px; font-size: 12px; }
    .gl-toolbar button { margin-right: 8px; padding: 5px 14px; cursor: pointer;
                         border: 1px solid #cbd5e1; border-radius: 3px; background: #fff; }
    .gl-toolbar button.gl-primary { background: #1e9fff; border-color: #1e9fff; color: #fff; }
    .gl-toolbar select, .gl-toolbar input { padding: 4px 6px; border: 1px solid #cbd5e1;
                                            border-radius: 3px; background: #fff; }
    .gl-toolbar .gl-field { margin-right: 12px; color: #475569; }
    .gl-msg { margin-left: 6px; color: #b45309; }
    .gl-msg.gl-ok { color: #15803d; }
    .gl-rows { padding: 4px 0; }
    .gl-row { margin-bottom: 10px; padding: 8px; border: 1px dashed #cbd5e1; background: #fff; }
    @media print { .gl-no-print { display: none !important; } }
</style>
</head>
<body>
<div class="gl-toolbar gl-no-print">
    <button type="button" class="gl-primary" id="glPreview">打印预览</button>
    <button type="button" id="glPrint">直接打印</button>
    <button type="button" id="glSetup">打印维护</button>
    <span class="gl-field">打印机：<select id="glPrinter"><option value="">默认打印机</option></select></span>
    <span class="gl-field">份数：<input type="number" id="glCopies" min="1" step="1" style="width:64px" value="' . max(1, (int) ($plan['copies'] ?? 1)) . '"></span>
    ' . $switcher . '
    <span class="gl-msg" id="glMsg"></span>
    <span style="float:right;color:#64748b">共 ' . count($rows) . ' 条 · ' . $metaDesc . '</span>
</div>
<div class="gl-rows" id="glRows">'
    . self::renderPreviewRows($fragments)
    . '</div>
<script>
/* 2026-11-23 打印遗留：官方 LodopFuncs.js 在控件未装/未就绪时会 window.alert(...)，
   原生对话框会打断页面且无法被 try/catch 捕获（实测打开打印页即弹「C-Lodop没准备好」）。
   这里先把原生 alert 记录到 __GL_ALERTS__，由 gtsys-lodop.js 统一转成页内提示。 */
window.__GL_ALERTS__ = [];
window.alert = function (m) { window.__GL_ALERTS__.push(String(m || "")); };
</script>
<script src="' . $lodopJs . '"></script>
<script>window.__GL_LODOP__ = ' . $json . ';</script>
<script src="' . $driverJs . '"></script>
</body>
</html>';
    }

    /** 预览区（行片段）：让管理员在打印前核对版式；LODOP 直接从这些节点取 HTML */
    private static function renderPreviewRows(array $fragments): string
    {
        $html = '';
        foreach ($fragments as $i => $f) {
            $body = (string) ($f['html'] ?? '');
            if ($body === '') {
                $body = '<div style="color:#94a3b8">（本行由设置代码绘制，无 HTML 内容）</div>';
            }
            $html .= "\n" . '<div class="gl-row" data-index="' . ($i + 1) . '">' . $body . '</div>';
        }
        // 预览区样式（模板 CSS 只作用于预览容器，不污染工具栏/控制条）
        return $html . "\n";
    }

    /**
     * content 的占位符替换（HTML 转义）
     * 未命中的占位符**原样保留**（便于模板作者发现自己写错了字段名，而不是静默变空白）。
     */
    private static function replaceTokensHtml(string $tpl, array $row, array $columns, int $index, int $total): string
    {
        return (string) preg_replace_callback(self::TPL_TOKEN, function (array $m) use ($row, $index, $total) {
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
                return self::escapeHtml($row[$key]);
            }
            return $m[0]; // 未定义字段：保留原样，暴露模板笔误
        }, $tpl);
    }

    /**
     * setup_code 的占位符替换（JS 字符串字面量**内容**转义）
     *
     * 模板作者写法：`LODOP.ADD_PRINT_TEXT(0,0,100,20,"{{name}}")` —— 引号由模板自带，
     * 替换进来的值必须是「已转义的字符串内容」（含引号会破坏语句、含换行会断行）。
     * 用 json_encode 后剥掉首尾引号即得该形态（`</script>` 之类标签由 payload 的 JSON_HEX_TAG 兜底）。
     */
    private static function replaceTokensJs(string $tpl, array $row, array $columns, int $index, int $total): string
    {
        return (string) preg_replace_callback(self::TPL_TOKEN, function (array $m) use ($row, $index, $total) {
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
                return self::escapeJs((string) self::scalarize($row[$key]));
            }
            return $m[0];
        }, $tpl);
    }

    /** 标量取值（数组/对象转 JSON；与 PrintService::cell 同口径） */
    private static function scalarize($v): string
    {
        if (is_array($v) || is_object($v)) {
            return (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        return (string) $v;
    }

    private static function escapeHtml($v): string
    {
        return htmlspecialchars(self::scalarize($v), ENT_QUOTES, 'UTF-8');
    }

    /** JS 字符串字面量内容转义（剥掉 json_encode 的外层双引号） */
    private static function escapeJs(string $v): string
    {
        $json = (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return substr($json, 1, -1);
    }

    /**
     * 打印页内的模板切换器（与 type25 打印页同构：切换保留当前查询串）
     * 恒含「默认打印（不套模板）」选项。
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
            $opts[] = '<option value="' . htmlspecialchars($id, ENT_QUOTES, 'UTF-8') . '"'
                . ($currentId === $id ? ' selected' : '') . '>'
                . htmlspecialchars((string) $t['name'], ENT_QUOTES, 'UTF-8') . '</option>';
        }
        return '<span class="gl-field">模板：<select id="glTplSwitch" onchange="glSwitchTemplate(this.value)">'
            . implode('', $opts) . '</select></span>';
    }

    /**
     * 参数缺失 / 配置错误时的**提示页**（替代"退化打印件"与 500）
     *
     * 与 type25 同口径：缺 menu_id 时给可读提示；模板不属于本菜单时把异常转成提示页。
     */
    public static function hintDocument(string $message, string $title = 'LODOP 打印无法进行'): string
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
    .gl-hint { max-width: 620px; margin: 0 auto; padding: 20px 24px; background: #fff;
               border: 1px solid #e2e8f0; border-left: 4px solid #f59e0b; border-radius: 4px; }
    .gl-hint h1 { margin: 0 0 10px; font-size: 16px; }
    .gl-hint p { margin: 6px 0; line-height: 1.7; color: #475569; }
    .gl-hint code { padding: 1px 5px; background: #f1f5f9; border-radius: 3px; }
    .gl-hint ul { margin: 8px 0 0; padding-left: 20px; color: #475569; line-height: 1.9; }
    .gl-hint button { margin-top: 14px; padding: 6px 16px; cursor: pointer;
                      border: 1px solid #cbd5e1; border-radius: 3px; background: #fff; }
</style>
</head>
<body>
<div class="gl-hint">
    <h1>⚠ ' . $escTitle . '</h1>
    <p>' . $escMsg . '</p>
    <p>正确入口：回到列表页点击 LODOP 打印按钮 —— 按钮 URL 会由生成器自动携带 <code>menu_id</code>，
       选中行时还会带上 <code>ids</code>。</p>
    <p>若打印终端尚未安装控件，请先安装 <code>C-Lodop</code>（打印控件），再打开本页。</p>
    <button type="button" onclick="window.close()">关闭本页</button>
</div>
</body>
</html>';
    }

    /** 打印页响应（直接 return 给浏览器，不下载） */
    public static function buildResponse(string $html): Response
    {
        return response($html)->header(['Content-Type' => 'text/html; charset=utf-8']);
    }

    /** 模板占位符说明（管理页/文档共用，保证口径单一） */
    public static function tokenHelp(): array
    {
        return [
            '{{字段名}}'    => '该字段的值（按菜单字段标识，如 {{t_text}}）；在「设置代码」里按 JS 字符串转义',
            '{{__index__}}' => '行序号（从 1 起）',
            '{{__total__}}' => '本次打印的总行数',
            '{{__date__}}'  => '打印时间（Y-m-d H:i:s）',
            '{{__table__}}' => '默认表格整体（仅「打印内容」有意义）：写它 = 整表一次打印（自动跨页）；不写 = 逐行套模板、行间自动分页（标签/单据）',
        ];
    }

    /** 打印方式说明（管理页下拉提示与文档共用） */
    public static function modeHelp(): array
    {
        return [
            'preview' => '预览：先弹 LODOP 预览窗（可核对版式、选打印机），确认后再出纸',
            'print'   => '直接打印：按指定打印机与份数直接出纸（标签机/流水打印用）',
            'setup'   => '打印维护：进入 LODOP 设计器微调版式（仅本次生效，供调试模板）',
        ];
    }

    // ============================================================
    // 5. 模板设计辅助（字段池 / 预览数据 / 草稿版式 / 复制）
    // ============================================================
    //
    // 与 type25 打印共用同一套"字段池 / 预览数据"口径（直接转发 PrintService），
    // 避免两套模板的作者看到不同的可用字段。草稿版式则只渲染 content 的 HTML 片段：
    // LODOP 指令（setup_code）必须由客户端控件执行，管理页不跑控件，故只提示行数。

    /** 字段池（含未勾选"导出显示"的字段），与 type25 打印同源 */
    public static function allFields($menuId): array
    {
        return PrintService::allFields($menuId);
    }

    /** 预览数据（真实首条 / 按字段造样例），与 type25 打印同源 */
    public static function previewRows($menuId, array $columns = [], int $limit = 3): array
    {
        return PrintService::previewRows($menuId, $columns, $limit);
    }

    /**
     * 草稿版式预览（LODOP 模板管理页 iframe 用）
     *
     * 渲染范围 = 「打印内容」那一段（含模板样式）；设置代码**不执行**（它要客户端控件），
     * 只显示行数并提示去打印页核对。这样管理员至少能确认：内容有没有串行、表格宽度、
     * 逐行分页（每行一块）是否合理 —— 这些正是模板写错时最直观的症状。
     *
     * @return array{html:string,source:string,rows:int}
     */
    public static function renderDraftHtml($menuId, string $content, string $setupCode = '', string $printCss = ''): array
    {
        $columns = self::defaultColumns($menuId);
        if ($columns === []) {
            foreach (self::allFields($menuId) as $f) {
                $columns[$f['field']] = $f['name'];
            }
        }
        if ($columns === []) {
            $columns = ['id' => 'ID'];
        }
        $preview = self::previewRows($menuId, $columns);
        $rows    = $preview['rows'];
        // 2026-11-23：与正式打印同口径做外键/枚举翻译 —— 此前预览显示"墓位 15"、
        // 正式 LODOP 打印显示名称（renderDocument 已翻译），同一模板两种值。规则见 FieldTranslator。
        $rows    = FieldTranslator::rows((string) $menuId, $rows);
        $total   = count($rows);

        $tableMode = $content !== '' && preg_match('/\{\{\s*__table__\s*\}\}/u', $content) === 1;
        $body = '';
        if ($tableMode) {
            // 整表一次：{{__table__}} 就地换成默认表格整体（与打印页完全同源）
            $tableHtml = PrintService::renderRows($columns, $rows);
            $body = '<div class="gl-row">'
                . self::replaceTokensHtml(str_replace('{{__table__}}', $tableHtml, $content), [], $columns, 0, $total)
                . '</div>';
        } elseif ($content !== '') {
            // 逐行套模板：每行一块（打印时行间自动分页）
            $i = 0;
            foreach ($rows as $row) {
                $i++;
                $body .= '<div class="gl-row">' . self::replaceTokensHtml($content, $row, $columns, $i, $total) . '</div>';
            }
            if ($body === '') {
                $body = '<div class="gl-row">' . self::replaceTokensHtml($content, [], $columns, 0, 0) . '</div>';
            }
        } elseif ($setupCode !== '') {
            $lines = count(preg_split('/\R/u', trim($setupCode)) ?: []);
            $body  = '<div class="gl-code-only">本模板的版式由「设置代码」绘制（共 ' . $lines
                . ' 行），此处不执行 LODOP 指令；请用「保存并预览」在打印页核对最终效果。</div>';
        } else {
            $body = '<div class="gl-row">' . PrintService::renderRows($columns, $rows) . '</div>';
        }

        $html = '<!DOCTYPE html><html lang="zh-cn"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1"><style>'
            . self::basePrintCss()
            . '.gl-row{padding:8px;margin:0 0 10px;border:1px dashed #cbd5e1;background:#fff;}'
            . '.gl-code-only{padding:16px;color:#64748b;background:#f8fafc;border:1px dashed #cbd5e1;line-height:1.7;}'
            . $printCss
            . '</style></head><body style="margin:0;padding:8px;background:#f8fafc">'
            . $body . '</body></html>';

        return ['html' => $html, 'source' => $preview['source'], 'rows' => $total];
    }

    /**
     * 复制模板（同菜单内克隆；名称自动避让「原名（副本）N」）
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
        return self::saveTemplate($menuId, [
            'name'        => $name,
            'content'     => (string) ($tpl['content'] ?? ''),
            'setup_code'  => (string) ($tpl['setup_code'] ?? ''),
            'print_css'   => (string) ($tpl['print_css'] ?? ''),
            'paper'       => (string) ($tpl['paper'] ?? ''),
            'orientation' => (string) ($tpl['orientation'] ?? ''),
            'printer'     => (string) ($tpl['printer'] ?? ''),
            'copies'      => (int) ($tpl['copies'] ?? 1),
            'print_mode'  => (string) ($tpl['print_mode'] ?? ''),
            'remark'      => (string) ($tpl['remark'] ?? ''),
            'status'      => (int) ($tpl['status'] ?? 1),
        ]);
    }

    /**
     * 模板 → 动作绑定（写 `cd_action.config.lodop_template`）
     *
     * 管理页的「绑定到动作」用它：勾选本菜单的 LODOP 打印动作后，这些按钮的
     * `config.lodop_template` 指向本模板名；取消勾选只清「原本就绑本模板」的动作，
     * 不碰绑到其它模板的动作。返回实际改动的动作数。
     *
     * 设计取舍：只按**模板名**写 config（与读取侧 `templateIdByName()` 同口径），
     * 不写 id —— 模板删除重建后按 names 解析会 fail-closed，而不是静默打到旧模板。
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
        foreach (Action::where('menu_id', $menuId)->where('type', 28)->select() as $action) {
            $cfg     = json_decode((string) ($action['config'] ?? ''), true);
            $cfg     = is_array($cfg) ? $cfg : [];
            $current = (string) ($cfg['lodop_template'] ?? '');
            $bind    = isset($wanted[(string) $action['id']]);
            if ($bind && $current === $name) {
                continue; // 已绑本模板，不重复写
            }
            if (!$bind && $current !== $name) {
                continue; // 只解绑本模板，不动绑到其它模板的动作
            }
            if ($bind) {
                $cfg['lodop_template'] = $name;
            } else {
                unset($cfg['lodop_template']);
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
     * 与 `PrintService::templateNameExists` 同一理由：动作级绑定按模板名解析，
     * 重名会让打印时 fail-closed。模板名在本菜单内就是事实上的业务键。
     */
    public static function templateNameExists($menuId, string $name, $excludeId = 0): bool
    {
        $q = LodopTemplate::where('menu_id', $menuId)
            ->where('name', trim($name))
            ->where('delete_time', 'exp', Db::raw('is null'));
        if (self::hasId($excludeId)) {
            $q->where('id', '<>', $excludeId);
        }
        return $q->count() > 0;
    }
}
