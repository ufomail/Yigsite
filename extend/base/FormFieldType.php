<?php
namespace base;

/**
 * 通用表单 · 字段类型能力表（2026-10-11）
 *
 * 定位：**通用表单（cd_form_field）与配置型表单（sysconfig.php / 应用 Config）的控件类型单一事实源**。
 * 设计见 `docs/universal-form-design.md`。
 *
 * ## 为什么需要它
 *
 * 项目里"字段类型"的事实源是 `app/sys/config/sysfield.php`（45 种），但它**不随产品交付**
 * （`app/sys/` 不交付，知识库 §19 交付边界红线），而通用表单要在**业务应用运行期**消费类型能力
 * （取 `form_tpl` / `show_tpl` 决定用哪个字段模板）。故与 `config/field_type.php`（名称投影）
 * 同一范式：事实源优先、缺失回落交付物位置的投影 `config/form_field_type.php`。
 *
 * ## 支持子集（v1，20 种）
 *
 * 通用表单**不做全类型开放**：只放"运行期能自包含渲染"的类型。排除的类型与理由：
 *   · 16/17 选择录入：依赖选择页菜单落点（跨应用易 404）；
 *   · 13/15 多图上/多文件：运行期初始化复杂；29/30 下拉带搜索：chosen 初始化重；
 *   · 27/28 富文本 / Markdown：编辑器资源重；31 标签输入、35 之外的编辑器类；
 *   · 36~39、50~54：占位/接口取值/iframe/子表网格/图表看板（纯生成器语义，运行期无落点）；
 *   · 19/22/23/24/32/33/34/55：系统自动列，不手工录入。
 * 纳入新类型只需：① 加进 `SUPPORTED`；② 跑 `tests/Unit/Base/FieldRendererSmokeTest.php` 补一条冒烟；
 * ③ 若该类型的模板依赖生成期上下文（如 popup 依赖 `$ctx['menu']`），在 `FieldRenderer::CONTEXT_TYPES`
 * 登记并在填写页提供对应上下文。
 *
 * @package base
 */
final class FormFieldType
{
    /**
     * v1 支持的类型编号（**必须 ⊆ sysfield 注册集**，由 `SysfieldSupportedSubsetTest` 守卫）
     *
     * @var int[]
     */
    public const SUPPORTED = [
        1,  // 文本框
        2,  // 整数
        3,  // 小数
        4,  // 文本域
        5,  // 下拉框
        6,  // 单选框
        7,  // 多选框
        8,  // 开关按钮
        9,  // 日期框
        10, // 单图上传
        11, // 密码框
        12, // 颜色选择器
        14, // 单文件上传
        18, // 创建时间（自动）
        20, // 删除时间（自动）
        21, // 排序
        25, // 下拉快输
        35, // JSON 编辑器
        52, // 分割线
        53, // 纯文本
    ];

    /**
     * 自动字段：**不参与录入**（值由系统写，不在表单里让用户填）
     *
     * @var int[]
     */
    public const AUTO = [18, 20];

    /** 类型定义缓存（每进程一次） */
    private static ?array $defs = null;

    /**
     * 全部类型定义（按编号）：`[name, datatype, form_tpl, show_tpl, features]`
     *
     * 事实源 = `app/sys/config/sysfield.php`（开发环境）；
     * 该文件缺失（客户环境）→ 回落投影 `config/form_field_type.php`。
     * 两者一致性由 `tests/Unit/Base/FormFieldTypeProjectionTest.php` 守卫（漂移即红）。
     *
     * @return array<int,array{name:string,datatype:string,form_tpl:string,show_tpl:string,features:array}>
     */
    public static function definitions(): array
    {
        if (self::$defs !== null) {
            return self::$defs;
        }
        $file = app()->getRootPath() . 'app' . DIRECTORY_SEPARATOR . 'sys'
            . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'sysfield.php';
        if (is_file($file)) {
            return self::$defs = self::project((array) include $file);
        }
        // 客户环境：读交付物位置的投影（无投影时返回空 —— 调用方按"类型未注册"fail-closed）
        return self::$defs = self::project((array) config('form_field_type'));
    }

    /** 把 sysfield 原始定义裁成运行期需要的键（只留消费得到的，避免误用生成期专用键） */
    private static function project(array $raw): array
    {
        $out = [];
        foreach ($raw as $id => $cfg) {
            if (!is_array($cfg)) {
                continue;
            }
            $out[(int) $id] = [
                'name'      => (string) ($cfg['name'] ?? $id),
                'datatype'  => (string) ($cfg['datatype'] ?? ''),
                'form_tpl'  => (string) ($cfg['form_tpl'] ?? ''),
                'show_tpl'  => (string) ($cfg['show_tpl'] ?? ''),
                'features'  => array_values((array) ($cfg['features'] ?? [])),
            ];
        }
        return $out;
    }

    /** 单个类型定义；未注册返回空数组 */
    public static function definition(int $type): array
    {
        return self::definitions()[$type] ?? [];
    }

    /** 是否在 sysfield 注册集内 */
    public static function isRegistered(int $type): bool
    {
        return isset(self::definitions()[$type]);
    }

    /** 是否在通用表单支持子集内 */
    public static function isSupported(int $type): bool
    {
        return in_array($type, self::SUPPORTED, true);
    }

    /**
     * 保存期门禁：类型必须在**注册集 ∩ 支持子集**内（fail-closed）
     *
     * 为什么不静默降级成文本框：坏类型会得到"半残 UI 且全程静默"（sysfield 头注释同款结论），
     * 与 `BusinessContext::mergeFieldDefaults()` 的生成期门禁同口径 —— 早报错，别让用户
     * 面对一个"配了没反应"的字段。
     *
     * @throws \RuntimeException 类型未注册或不在支持子集内
     */
    public static function assertSupported(int $type): void
    {
        if (!self::isRegistered($type)) {
            throw new \RuntimeException(sprintf(
                '字段类型 %d 不在 sysfield 注册集内（可用编号见 `php gtsys schema field_type`）',
                $type
            ));
        }
        if (!self::isSupported($type)) {
            throw new \RuntimeException(sprintf(
                '字段类型 %d（%s）不在通用表单支持子集内，支持清单见 base\FormFieldType::SUPPORTED',
                $type,
                self::nameOf($type)
            ));
        }
    }

    /** 类型中文名（未注册回退 `类型 N`，不抛 —— 展示场景要能容错） */
    public static function nameOf(int $type): string
    {
        return self::definition($type)['name'] ?? ('类型 ' . $type);
    }

    /**
     * 取场景对应的字段模板名
     *
     * @param int    $type  类型编号
     * @param string $scene form|show
     * @return string 模板名（空串 = 该类型不支持该场景，调用方应跳过渲染）
     */
    public static function templateOf(int $type, string $scene = 'form'): string
    {
        $def = self::definition($type);
        if ($def === []) {
            return '';
        }
        return $scene === 'show' ? $def['show_tpl'] : $def['form_tpl'];
    }

    /** 是否自动字段（不参与录入） */
    public static function isAuto(int $type): bool
    {
        return in_array($type, self::AUTO, true);
    }

    /**
     * 值归一（**存库口径唯一入口**，供通用表单与配置型表单共用）
     *
     * 返回字符串：整数/小数去非法字符、开关收敛到两态值、自动字段恒空串，其余原样保留。
     * 归一失败不抛错 —— 取保守值（数值 0 / 开关关态），与 `ConfigFileService::normalize()`
     * 的"脏值取默认兜底"同口径。
     *
     * @param int   $type  类型编号
     * @param mixed $value 原始值（表单提交值或配置值）
     * @param array $field 字段定义（开关的两态值由 `config` 决定，需要它）
     * @return string 可入库的值
     */
    public static function normalize(int $type, $value, array $field = []): string
    {
        if (self::isAuto($type)) {
            return '';
        }
        $value = is_array($value) ? implode(',', $value) : (string) $value;
        switch ($type) {
            case 2:  // 整数
            case 21: // 排序
                return (string) (int) $value;
            case 3:  // 小数
                return is_numeric($value) ? (string) (float) $value : '0';
            case 8:  // 开关：收敛到 config 声明的两态值（缺配置时 1/0）
                $states = self::switchStates($field);
                return $value === $states[0] ? $states[0] : $states[1];
            default:
                return trim($value);
        }
    }

    /**
     * 开关类型的两态值 `[开态值, 关态值]`
     *
     * config 约定与 `switch.php` 模板一致：**每行一对「名称|值」（第一项开、第二项关）**；
     * 缺配置时按模板同款兜底「1 / 0」，绝不臆造业务语义。
     *
     * @return array{0:string,1:string}
     */
    public static function switchStates(array $field): array
    {
        $config = trim((string) ($field['config'] ?? ''));
        if ($config !== '') {
            $lines = function_exists('split_option_lines') ? split_option_lines($config) : preg_split('/\r\n|\r|\n/', $config);
            $states = [];
            foreach ((array) $lines as $line) {
                $parts = explode('|', (string) $line);
                if (isset($parts[1]) && trim($parts[1]) !== '') {
                    $states[] = trim($parts[1]);
                }
            }
            if (count($states) >= 2) {
                return [$states[0], $states[1]];
            }
        }
        return ['1', '0'];
    }
}
