<?php
namespace base\image;

/**
 * 抠图引擎工厂：按名字从 `config/image.php` 的 `engines` 注册表造引擎
 *
 * 存在意义：**把"换引擎"变成改配置，而不是改代码**。
 * qipeima 的引擎表硬编码在方法体里（`ImageService.php:1834-1863`），
 * 连"暂时停服"都是靠把判据改成常量 `['state'=>410]` 再发一次版（`git a5e6b94d`）。
 *
 * 用法：
 * ```php
 * $engine = EngineFactory::make('default');           // 走注册表
 * $png    = $engine->matting($rawBytes);              // 进二进制、出二进制
 * ```
 *
 * 单测可注入传输替身（不打真网）：
 * ```php
 * $engine = EngineFactory::make('default', fn($id, $p, $b) => ['data' => ['image' => base64_encode($png)]]);
 * ```
 */
final class EngineFactory
{
    /** 已注册的驱动：标识 => 工厂闭包 `fn(array $cfg, ?callable $transport): Engine` */
    private static array $drivers = [];

    /**
     * 解析"用哪个引擎"：显式名 → `config('image.default_engine')` → 注册表键 `default`
     *
     * ## 为什么需要它（2026-10-05 实测暴露的缺陷）
     * 原本各处把缺省写死成注册表键 `'default'`，而 `engines.default` 是 **http 驱动的占位条目、
     * 端点为空** —— 于是"配好了 `engines.tukeli` 却怎么都抠不动"，报的还是"未配置端点"，
     * 指向的是那个你根本没打算用的引擎名。**"叫 default 的那个不一定能用"** 本身就该被修掉。
     *
     * 现在缺省由 `config/image.php` 的 `default_engine` 决定（填一个**真能用的**引擎名），
     * CLI / 查看器 / 上传后处理 / 模板的 `matting` 图层全都自动受益，不必各自记着传引擎名。
     *
     * @param string|null $name 显式引擎名（null/空 = 用缺省）
     */
    public static function resolveName(?string $name): string
    {
        $name = trim((string) $name);
        if ($name !== '') {
            return $name;
        }
        $cfg = trim((string) config('image.default_engine'));
        return $cfg !== '' ? $cfg : 'default';
    }

    /**
     * 造一个引擎
     *
     * @param string|null   $name      注册表键（缺省见 {@see resolveName()}）
     * @param callable|null $transport HTTP/multipart 引擎的传输替身（单测用；local 驱动忽略）
     * @throws \RuntimeException 引擎未注册 / 驱动未知
     */
    public static function make(?string $name = null, ?callable $transport = null): Engine
    {
        $name = self::resolveName($name);
        $cfg  = config('image.engines.' . $name);
        if (!is_array($cfg)) {
            $known = array_keys((array) (config('image.engines') ?: []));
            throw new \RuntimeException(sprintf(
                '抠图引擎「%s」未注册（config/image.php 的 engines 里只有：%s）',
                $name, $known === [] ? '（空）' : implode('、', $known)
            ));
        }

        $driver = strtolower(trim((string) ($cfg['driver'] ?? 'http')));
        $makers = self::drivers();
        if (!isset($makers[$driver])) {
            throw new \RuntimeException(sprintf(
                '未知的引擎驱动「%s」（可用：%s）；自定义驱动用 EngineFactory::register() 注册',
                $driver, implode('、', array_keys($makers))
            ));
        }
        return $makers[$driver]($cfg, $transport);
    }

    /** 注册表里有哪些引擎名（CLI/界面列出可选引擎用） */
    public static function names(): array
    {
        return array_keys((array) (config('image.engines') ?: []));
    }

    /**
     * 注册自定义驱动（扩展点：接自家模型服务时不必改本文件）
     *
     * @param string   $driver 驱动标识（写进配置的 `driver` 字段）
     * @param callable $maker  `fn(array $cfg, ?callable $transport): Engine`
     */
    public static function register(string $driver, callable $maker): void
    {
        self::$drivers[strtolower(trim($driver))] = $maker;
    }

    /** 清空自定义驱动（单测隔离用） */
    public static function resetDrivers(): void
    {
        self::$drivers = [];
    }

    /** 内置驱动表 */
    private static function drivers(): array
    {
        return self::$drivers + [
            'http'      => static fn(array $cfg, ?callable $t): Engine => new HttpEngine($cfg, $t),
            'multipart' => static fn(array $cfg, ?callable $t): Engine => new MultipartEngine($cfg, $t),
            'local'     => static fn(array $cfg, ?callable $t): Engine => new LocalEngine($cfg),
        ];
    }
}
