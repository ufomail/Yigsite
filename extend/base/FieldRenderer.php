<?php
namespace base;

use think\facade\View;

/**
 * 通用表单 · 运行期字段渲染器（2026-10-11）
 *
 * 定位：**让 `cd_form_field` / `sysconfig.php` / 应用 `Config::FIELDS` 这类"运行期定义的字段"
 * 复用生成型业务表单的同一批字段模板**（`view/field/*.php`），从而做到"新增控件类型只改
 * `sysfield.php` 一处"。设计见 `docs/universal-form-design.md`。
 *
 * ## 为什么是"两阶段"渲染（P0 实测结论，勿改成一步）
 *
 * 字段模板是**原生 PHP + 模板标签混写**：
 *   ```php
 *   $fv = $isAdd ? $field['default_value'] : '{$info.' . $field['field'] . '|default=\'\'}';
 *   <input value="<?= $fv ?>">
 *   ```
 *   ① 阶段1（`include` 模板源码）：执行其中的 PHP —— 此时输出里 `{$info.f_x|default=''}` 是
 *      **字面量**（模板刻意为运行期留的占位）；
 *   ② 阶段2（模板引擎编译求值）：`{$info…}` / `{label}` / `{sql}` / `{metaOptions}` 等标签在此求值，
 *      其中 FragmentTag 标签（`config/view.php` 注册）本身就是**运行期**读元数据/查库的。
 * 直接 `View::display(模板源码)` 会让阶段2 的编译器先去展开阶段1 该产出的字面量
 * （PHP 字符串里的 `{$info.…}` 被当标签）→ 编译产物语法错误。P0 首跑实测即此法（ParseError）。
 *
 * ## 编译缓存代价（已知，可接受）
 *
 * 阶段2 的编译缓存键是 `md5(内容)`，而阶段1 内容**含字段数据**（label/字段名已实体内插）
 * → 每个字段产生一个编译产物（`runtime/temp/*.php`，首次渲染写一次后复用）。
 * 量级 = 表单数 × 字段数，与"每页面一个编译产物"同族；若将来字段量级上千，再考虑
 * "阶段1 产物数据占位符化"以复用编译结果。
 *
 * ## 交付边界（知识库 §19）
 *
 * 本类是**交付物**（`extend/base/`），业务应用运行期可调；模板走"事实源优先、投影回落"：
 *   开发环境 `app/sys/template/gen/{主题}/view/field/*.php`（不交付）
 *   客户环境 `extend/base/fieldtpl/{主题}/*.php`（投影，`php gtsys form sync-tpl` 生成）
 *
 * @package base
 */
final class FieldRenderer
{
    /**
     * 需要在 `$ctx` 里带额外上下文的类型（生成期模板里读 `$ctx['menu']` / `$ctx['table']`）
     *
     * 实测（2026-10-11）：全部字段模板中仅 `popup.php` 读 `$ctx`；v1 支持子集不含 popup，
     * 故此表为空。纳入读 `$ctx` 的新类型时在此登记，并由调用方（填写页）提供对应键。
     *
     * @var int[]
     */
    public const CONTEXT_TYPES = [];

    /**
     * 渲染单个字段
     *
     * @param array  $field 字段定义（`cd_form_field` 行 / sysconfig 字段声明；至少含 `field`、`type`）
     * @param mixed  $value 当前值（null = 空值；新增场景可由 `default_value` 兜底）
     * @param string $scene 场景：form（录入）/ show（只读展示）
     * @param array  $ctx   模板上下文（多数类型不需要；见 CONTEXT_TYPES）
     * @param array  $opts  选项：isAdd（是否新增场景，true 时用 default_value 回填）
     * @return string HTML 片段（该场景无模板时返回空串 —— 与生成器同口径，不产出半残 UI）
     */
    public static function render(array $field, $value = null, string $scene = 'form', array $ctx = [], array $opts = []): string
    {
        $prepared = self::prepare($field, $value, $scene, $opts);
        if ($prepared === null) {
            return '';
        }
        $vars = [
            'ctx'      => $ctx,
            'field'    => $prepared['field'],
            'scene'    => $scene,
            'readonly' => $prepared['readonly'],
            'isAdd'    => $prepared['isAdd'],
            'isBatch'  => false,
            'info'     => $prepared['info'],
        ];
        return self::compile(self::stage1($prepared['file'], $vars), $vars);
    }

    /**
     * 渲染整张表单（按传入顺序；停用字段自动跳过）
     *
     * @param array $fields 字段定义数组（调用方按 sortid 排好序）
     * @param array $values 值映射 `[字段标识 => 值]`
     * @param array $ctx    模板上下文
     * @param array $opts   选项：scene / isAdd
     * @return string 拼接后的 HTML
     */
    public static function renderForm(array $fields, array $values = [], array $ctx = [], array $opts = []): string
    {
        $scene = (string) ($opts['scene'] ?? 'form');
        $html  = '';
        foreach ($fields as $f) {
            if (!is_array($f)) {
                continue;
            }
            // 停用字段跳过（`status` 缺省视为启用，兼容 sysconfig 那种没有 status 的声明）
            if (array_key_exists('status', $f) && (int) $f['status'] !== 1) {
                continue;
            }
            $name = (string) ($f['field'] ?? '');
            if ($name === '') {
                continue;
            }
            $html .= self::render($f, $values[$name] ?? null, $scene, $ctx, $opts);
        }
        return $html;
    }

    /**
     * 字段准备：把"字段定义 + 值"转成模板契约所需的 `$field` / `$info` / 场景标志
     *
     * 与生成期的 `BusinessContext::mergeFieldDefaults()` + `ViewFormTrait::renderField()`
     * **同口径但不求全等**（生成期侧还管多语言词条、data_rule 前端规则、图表卡契约等生成专用语义）。
     * 本方法保证的是：模板读到的键**都存在**（缺键会让模板产生 notice 或空控件）。
     *
     * @return array{file:string,field:array,info:array,readonly:bool,isAdd:bool}|null
     *         null = 该类型/场景不渲染（未注册、不支持该场景、自动字段的录入场景）
     */
    public static function prepare(array $field, $value, string $scene, array $opts = []): ?array
    {
        $type = (int) ($field['type'] ?? 0);
        $name = (string) ($field['field'] ?? '');
        if ($name === '') {
            return null;
        }
        // 类型门禁：只渲染**支持子集**内的类型
        // 子集外的类型（富文本/Markdown/选择录入/下拉带搜索…）虽然也有模板文件，但其模板依赖
        // 页面级的 JS 初始化（编辑器资源、chosen、选择页弹窗…），运行期单独渲染会产出"看着有控件、
        // 点了没反应"的半残 UI —— 宁可不渲染（与生成器"该场景无模板就不输出"同口径）。
        if (!FormFieldType::isSupported($type)) {
            return null;
        }
        // 自动字段（创建时间/删除时间）不参与录入；展示场景仍可渲染
        if ($scene !== 'show' && FormFieldType::isAuto($type)) {
            return null;
        }
        $tpl = FormFieldType::templateOf($type, $scene);
        if ($tpl === '') {
            return null; // sysfield 声明该场景无模板（如上传类无 show_tpl）→ 不渲染
        }
        $theme = self::theme();
        $file  = self::templatePath($theme, $tpl);
        // 详情模板缺失 → 回退 form_tpl 渲染其 show 分支（与生成器 `ViewFormTrait::resolveShowTemplate()`
        // 同口径）。实测（2026-10-11）：子集里 `muitext`（type4 文本域详情）与 `pwdtext`（type11 密码框详情）
        // 在 admin 段**根本没有模板文件**，生成器正是靠这条回退出图的 —— 缺它会得到"详情页少字段"。
        if ($file === '' && $scene === 'show') {
            $tpl  = FormFieldType::templateOf($type, 'form');
            $file = $tpl === '' ? '' : self::templatePath($theme, $tpl);
        }
        if ($file === '') {
            return null; // 模板文件确实缺失（未投影 / 未移植）→ 不渲染
        }

        $def    = FormFieldType::definition($type);
        $isAdd  = (bool) ($opts['isAdd'] ?? false);
        $ro     = !empty($field['readonly']);
        $label  = (string) ($field['name'] ?? $field['label'] ?? $name);
        $config = (string) ($field['config'] ?? '');

        // 模板契约的 `$field`（键名沿用生成期产物的键，模板直接按这些键读）
        $merged = array_merge($def, $field, [
            'field'         => $name,
            'name'          => $label,
            // label/note/placeholder 是用户自由文本，且**阶段2 还要过一次模板编译** →
            // 必须与生成器同款"模板安全化"（实体化花括号，见 ViewGenerator::templateSafeText），
            // 否则 `{a,b}` 会被当函数调用 → 整页 500（项目历史事故）
            'label'         => self::templateSafeText($label),
            'note'          => self::templateSafeText((string) ($field['note'] ?? '')),
            'placeholder'   => self::templateSafeText((string) ($field['placeholder'] ?? '')),
            'width'         => (int) ($field['width'] ?? 1) ?: 1,
            'config'        => $config,
            'sql'           => (string) ($field['sql'] ?? ''),
            'default_value' => (string) ($field['default_value'] ?? ''),
            // 表单必填标识：与生成期同款（判据同源：not_empty / required）
            'requiredMark'  => self::requiredMark($field, $scene, $ro),
            // 多语言内容按钮：运行期通用表单 v1 不接（界面词条走 ui_lang 体系，二期）
            'langBtn'       => '',
            // 前端校验规则：v1 由填写页统一处理，字段级 data-rule 留空
            'data_rule'     => '',
            // 开关模板读 `isBatch` 之外还读 `edit_optional`（密码框"留空=不修改"）→ 直传类型声明
            'edit_optional' => !empty($def['features']) ? (bool) ($field['edit_optional'] ?? false) : false,
        ]);
        // metaKey：`config=@meta:<key>` 时模板走 {metaOptions}/{metaLabel}（运行期读元配置源）
        $_raw = trim($config);
        $merged['metaKey'] = strpos($_raw, '@meta:') === 0
            && preg_match('/^[A-Za-z0-9_]+$/', substr($_raw, 6)) === 1
            ? substr($_raw, 6) : null;

        // 值：模板按 `{$info.<字段标识>}` 读；归一入库口径与取值口径同源
        $raw = $value === null && $isAdd ? ($field['default_value'] ?? '') : $value;
        $info = [$name => FormFieldType::normalize($type, $raw ?? '', $field)];

        return [
            'file'     => $file,
            'field'    => $merged,
            'info'     => $info,
            'readonly' => $ro,
            'isAdd'    => $isAdd,
        ];
    }

    /**
     * 当前主题段：`layadmin`（app_type=3）或 `admin`
     *
     * @param int|null $appType 显式指定应用类型；null = 按当前应用目录反查 cd_application
     */
    public static function theme(?int $appType = null): string
    {
        if ($appType === null) {
            $appType = self::currentAppType();
        }
        return $appType === 3 ? 'layadmin' : 'admin';
    }

    /** 当前应用类型（CLI / 无 HTTP 上下文时回落 1=admin 段） */
    private static function currentAppType(): int
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        $cached = 1;
        try {
            $dir = (string) app('http')->getName();
            if ($dir !== '') {
                $type = \data\model\Application::where('app_dir', $dir)
                    ->whereNull('delete_time')
                    ->value('app_type');
                if ($type !== null) {
                    $cached = (int) $type;
                }
            }
        } catch (\Throwable $e) {
            // CLI / 单测环境没有 http 服务 → 用默认段（admin），不抛
        }
        return $cached;
    }

    /**
     * 模板文件定位：**事实源优先、投影回落**（与 `metaOptionsData('field_type')` 同口径）
     *
     * 事实源优先的理由：开发环境改了模板立即生效，不必先跑同步命令（避免"改了不生效"的迷惑）；
     * 客户环境没有 `app/sys/`，自然回落到投影 —— 投影的逐字节一致性由守卫测试钉住。
     *
     * @return string 绝对路径；不存在返回空串
     */
    public static function templatePath(string $theme, string $tpl): string
    {
        if ($tpl === '' || !preg_match('/^[a-z0-9_\-]+$/i', $tpl)) {
            return ''; // 模板名白名单字符集：防目录穿越（模板名来自 sysfield 声明，仍 fail-closed 一道）
        }
        $root = app()->getRootPath();
        $src  = $root . 'app' . DIRECTORY_SEPARATOR . 'sys' . DIRECTORY_SEPARATOR . 'template'
            . DIRECTORY_SEPARATOR . 'gen' . DIRECTORY_SEPARATOR . $theme . DIRECTORY_SEPARATOR
            . 'view' . DIRECTORY_SEPARATOR . 'field' . DIRECTORY_SEPARATOR . $tpl . '.php';
        if (is_file($src)) {
            return $src;
        }
        $proj = $root . 'extend' . DIRECTORY_SEPARATOR . 'base' . DIRECTORY_SEPARATOR . 'fieldtpl'
            . DIRECTORY_SEPARATOR . $theme . DIRECTORY_SEPARATOR . $tpl . '.php';
        return is_file($proj) ? $proj : '';
    }

    /**
     * 阶段1：执行模板中的原生 PHP（用 extract 注入变量 + 输出缓冲捕获）
     *
     * 与 `BaseGenerator::render()` 同语义（生成器在生成期就是这么做内联的）；
     * 此处自行实现是为了不反向依赖 `app\sys\`（交付边界 R5）。
     */
    private static function stage1(string $template, array $vars): string
    {
        // 变量名固定为模板契约里的 7 个；EXTR_SKIP 防 $vars/$template 自身被覆盖
        extract($vars, EXTR_SKIP);
        ob_start();
        try {
            include $template;
        } finally {
            $html = ob_get_clean();
        }
        return (string) $html;
    }

    /**
     * 阶段2：模板标签求值（`{$info.x}` / `{label}` / `{sql}` / `{metaOptions}` …）
     *
     * ⚠ `View::display()` 内部只捕 `\Exception`，而编译错误是 `\Error` → 异常路径下
     * 其输出缓冲不会自收，故这里按缓冲层级兜底还原（否则污染后续渲染与响应）。
     */
    private static function compile(string $content, array $vars): string
    {
        $level = ob_get_level();
        try {
            return View::display($content, $vars);
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }

    /**
     * 必填标识（与生成期 `ViewGenerator::buildRequiredMark()` 同形态、同判据）
     *
     * 判据：必填开关（`required` / `not_empty`）且为录入场景且非只读。
     */
    private static function requiredMark(array $field, string $scene, bool $readonly): string
    {
        if ($readonly || $scene !== 'form') {
            return '';
        }
        if (empty($field['required']) && empty($field['not_empty'])) {
            return '';
        }
        return '<span class="gtsys-required" title="必填">*</span>';
    }

    /**
     * 模板安全化：自由文本进模板前实体化花括号（**勿删**）
     *
     * 同 `ViewGenerator::templateSafeText()`：`{`/`}` 会被阶段2 当变量/标签/函数解析，
     * 实测 `type16 config {url,title}` 曾把表单页编译成 `url("","",true,false)` → 整页 500。
     */
    public static function templateSafeText(string $text): string
    {
        if ($text === '') {
            return '';
        }
        return strtr(htmlspecialchars($text, ENT_QUOTES, 'UTF-8'), [
            '{' => '&#123;',
            '}' => '&#125;',
        ]);
    }
}
