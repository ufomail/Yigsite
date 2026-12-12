<?php
namespace base;

/**
 * 多连接下的**产物命名规则**（2026-10-05 下沉，A 类纳管异构库）
 *
 * ## 为什么要有这个类（而不是继续在 app 层）
 *
 * 命名规则原本收敛在 `app\sys\builder\DataContext::classNameFor()`（2026-09-21 G4），
 * 但 `extend/` 层**不得引用 `app\sys\`**（交付边界 R5：`extend/` 是可交付的运行时底座）。
 * 于是 `extend/base/integration/FieldMapper`、`extend/base/ImportService`、
 * `extend/base/PackageService` 各自**实现了第 2、3、4 份命名规则**，全部不含 `connect`：
 *   · 集成取值 / 导入：非默认连接的表推导出**默认库同名模型的类名** → `class_exists()` 命中
 *     默认库模型 → **静默读写错库**（多库下最难发现的一类缺陷）；
 *   · 打包：按裸表名拼产物路径 → 非默认连接表的产物**静默漏出包**。
 *
 * 本类把规则**下沉到 `extend/base`**，`DataContext::classNameFor()` 与本层三处一并委托过来 ——
 * 从此全仓只有**一份**命名实现，且两侧都不违反分层。
 *
 * ## 命名规则（与 G4 定稿逐字一致，默认连接零 churn）
 *
 * | 连接 | 类名 |
 * |------|------|
 * | 默认连接（`''` / 默认连接名） | `Pascal(表名)` —— **不加前缀**，存量产物零变化 |
 * | 非默认连接（如 `picpim`） | `Pascal(连接名) + Pascal(表名)` |
 *
 * @package base
 */
final class TableNaming
{
    /**
     * PHP 保留字（**不能用作类名**，带命名空间也不行）
     *
     * ## 为什么需要这份清单（2026-11-02 实测事故）
     *
     * 生成器把表名/控制器名末段直接拼成 `class X`：

     *   · `cd_sync_object` → 验证器 `class Object`；
     *   · `class Object` 在 PHP 8 是**编译期致命错误**（"Cannot use 'Object' as class name
     *     as it is reserved"），文件一被 include 就整站 500 —— 不是运行时才暴露的业务错误。
     * 实测存量：`app/sys/validate/Sync/Object.php` 是这种产物（`php -l` 直接失败），
     * 只是因为对应菜单已被删、无人 include 才没炸。
     *
     * ## 清单口径
     *
     * 2026-11-02 在 **PHP 8.4.14** 上逐个 `php -r "namespace X; class <名> {}"` 实测得出：
     * 以「命名空间内声明也被拒」为准（产物都在 `app\*` / `data\*` 命名空间下）。
     * **不包含**内置类名（`Exception` / `Generator` / `Error` / `Closure`）——它们在命名空间内
     * 可以重新声明，不构成缺陷；也不包含 `enum`（PHP 8.1 起是上下文关键字，`class Enum` 合法）。
     * 复跑判据：把本清单逐条喂给上面那条 `php -r`，应全部非 0 退出。
     *
     * @var string[] 全部小写（PHP 关键字大小写不敏感）
     */
    private const RESERVED_CLASS_NAMES = [
        '__halt_compiler', 'abstract', 'and', 'array', 'as', 'break', 'callable', 'case', 'catch',
        'class', 'clone', 'const', 'continue', 'declare', 'default', 'die', 'do', 'echo', 'else',
        'elseif', 'empty', 'enddeclare', 'endfor', 'endforeach', 'endif', 'endswitch', 'endwhile',
        'eval', 'exit', 'extends', 'false', 'final', 'finally', 'float', 'fn', 'for', 'foreach',
        'function', 'global', 'goto', 'if', 'implements', 'include', 'include_once', 'instanceof',
        'insteadof', 'int', 'interface', 'isset', 'iterable', 'list', 'match', 'mixed', 'namespace',
        'never', 'new', 'null', 'object', 'or', 'parent', 'print', 'private', 'protected', 'public',
        'readonly', 'require', 'require_once', 'return', 'self', 'static', 'string', 'switch',
        'throw', 'trait', 'true', 'try', 'unset', 'use', 'var', 'void', 'while', 'xor', 'yield',
    ];

    /**
     * 判断一个类名是否落在 PHP 保留字里
     *
     * @param string $className 拟用的类名（末段，如 `Object`）
     * @return string|null 命中返回中文原因；可用返回 null
     */
    public static function reservedClassReason(string $className): ?string
    {
        $className = trim($className);
        if ($className === '') {
            return null;
        }
        // PHP 关键字大小写不敏感：`Object` / `OBJECT` / `object` 一律不可用
        if (!in_array(strtolower($className), self::RESERVED_CLASS_NAMES, true)) {
            return null;
        }

        return "「{$className}」是 PHP 保留字，不能用作类名（编译期会直接致命错误，文件一加载就 500）";
    }

    /**
     * 生成期闸门：类名不可用时抛错（fail-closed，绝不落一份无法解析的 PHP 产物）
     *
     * 为什么必须在**生成前**拦、而不是生成后再 `php -l`：
     * 产物是"整份文件写盘"，坏文件会覆盖掉原本可用的旧产物，且错误发生在运行期（页面 500），
     * 离生成现场很远；在拼类名的入口抛错，能把问题定位到具体菜单/表/控制器名。
     *
     * @param string $className 拟用的类名
     * @param string $source    来源说明（菜单/表/控制器名），用于错误定位
     * @throws \RuntimeException 类名为 PHP 保留字
     */
    public static function assertClassUsable(string $className, string $source = ''): void
    {
        $reason = self::reservedClassReason($className);
        if ($reason === null) {
            return;
        }
        $prefix = $source !== '' ? $source . '：' : '';

        throw new \RuntimeException(
            $prefix . $reason . '。请改用带业务前缀/后缀的名字（如 ObjectItem、SyncObject）后重试；'
        );
    }

    /**
     * 蛇形 → 大驼峰（`snake_case` → `PascalCase`）
     *
     * 与 `app\sys\builder\DataContext::toPascal()` 逐字一致（后者已委托到本方法）。
     */
    public static function pascal(string $name): string
    {
        return str_replace(' ', '', ucwords(str_replace('_', ' ', $name)));
    }

    /**
     * 由「连接 + 表名」推导数据层/业务层类名（**全仓唯一入口**）
     *
     * 连接名先经 `DataSource::normalize()` 归一：`''`、`null`、默认连接名（如 `mysql`）
     * 都表示"默认连接" → 不加前缀；非法连接名会抛（与 `DataSource` 的 fail-closed 口径一致）。
     */
    public static function className(string $tableName, $connect = ''): string
    {
        $base   = self::pascal($tableName);
        $normal = DataSource::normalize($connect);

        return $normal === '' ? $base : self::pascal($normal) . $base;
    }

    /**
     * 数据层**模型**类名（`partner` → `data\model\Partner`；`picpim` 连接的 `test` → `data\model\PicpimTest`）
     *
     * 额外容忍带物理前缀的表名（`cd_partner` → `Partner`）：集成/导入链路拿到的可能是物理表名，
     * 而 `DataSource::prefix()` 的前缀可配，故只剥 `cd_` 这一历史默认前缀（与原实现口径一致）。
     */
    public static function modelClass(string $tableName, $connect = ''): string
    {
        $name = preg_replace('/^cd_/', '', trim($tableName)) ?? trim($tableName);

        return 'data\\model\\' . self::className((string) $name, $connect);
    }

    /**
     * 数据层**服务**类名（`partner` → `data\service\PartnerService`）
     */
    public static function serviceClass(string $tableName, $connect = ''): string
    {
        $name = preg_replace('/^cd_/', '', trim($tableName)) ?? trim($tableName);

        return 'data\\service\\' . self::className((string) $name, $connect) . 'Service';
    }
}
