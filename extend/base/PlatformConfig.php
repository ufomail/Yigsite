<?php
declare(strict_types=1);

namespace base;

/**
 * 平台运行期配置读取器（sys 配置下沉后的统一入口）
 *
 * 背景：`app/sys/config/*.php` 里有一批**业务应用运行期也要读**的配置
 * （动作类型语义、骨架能力、主题版式、内容类型、区块参数、动效契约）。
 * 交付产物不含 `app/sys`，业务代码按根路径直接 include 会静默返回空数组，
 * 导致权限树动作节点、站群骨架/内容类型/动效等能力**退化但不报错**。
 *
 * 读取优先级（单一事实源 = `extend/base/config/`，sys 侧同名文件只做转发）：
 *   1. `app/sys/config/{name}.php`（开发环境；内容转发到 2）
 *   2. `extend/base/config/{name}.php`（随 extend 进入交付产物）
 *
 * 用法：`PlatformConfig::get('syslayout')`，返回数组；缺失返回 []。
 */
final class PlatformConfig
{
    /** @var array<string, array> 请求内缓存 */
    private static array $cache = [];

    /**
     * 读取一份平台配置（缺失返回空数组，绝不抛错）
     */
    public static function get(string $name): array
    {
        if (array_key_exists($name, self::$cache)) {
            return self::$cache[$name];
        }

        // root_path() 在裸引导/CLI 下也可能不存在，兜底按类文件位置推项目根
        $base = function_exists('root_path')
            ? rtrim(str_replace('\\', '/', root_path()), '/') . '/'
            : rtrim(str_replace('\\', '/', dirname(__DIR__, 2)), '/') . '/';

        $candidates = [
            $base . 'app/sys/config/' . $name . '.php',
            $base . 'extend/base/config/' . $name . '.php',
        ];

        foreach ($candidates as $file) {
            if (!is_file($file)) {
                continue;
            }

            $data = require $file;

            return self::$cache[$name] = is_array($data) ? $data : [];
        }

        return self::$cache[$name] = [];
    }

    /**
     * 清空缓存（测试或配置热更新时用）
     */
    public static function flush(): void
    {
        self::$cache = [];
    }
}
