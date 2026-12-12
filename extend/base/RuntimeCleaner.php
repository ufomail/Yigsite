<?php
namespace base;

use data\model\Application;

/**
 * runtime 运行缓存清理（admin / sys / layadmin 共用）
 *
 * 只清缓存与临时目录，**不整目录删除 runtime**：
 *   runtime/cache、runtime/temp、runtime/apidbg、runtime/{当前应用}、第三方应用（app_type=3）runtime。
 * 保留：runtime/log、runtime/gen-backup、runtime/backup 与各类手工备份目录。
 *
 * 2026-10-20 统一：admin 新增 clearData 时发现 sys/layadmin 各自复制了
 * 「deldir(runtime) + 第三方应用」的旧实现；三端改为共用本类，避免行为漂移与误删备份。
 */
class RuntimeCleaner
{
    /**
     * @param string|null $appName 当前应用目录；HTTP 场景缺省取 app('http')->getName()
     * @return string[] 实际清理的目录清单（便于测试/审计）
     */
    public static function clear(?string $appName = null): array
    {
        $root = app()->getRootPath();
        if ($appName === null || $appName === '') {
            try {
                $appName = (string) app('http')->getName();
            } catch (\Throwable $e) {
                $appName = '';
            }
        }

        $dirs = [
            $root . 'runtime/cache',
            $root . 'runtime/temp',
            $root . 'runtime/apidbg',
        ];
        if ($appName !== '') {
            $dirs[] = $root . 'runtime/' . $appName;
        }

        // 第三方应用（app_type=3，如 layadmin）运行时目录，沿用旧 clearData 语义
        $thirdParty = (string) Application::where('app_type', 3)->value('app_dir');
        if ($thirdParty !== '') {
            $dirs[] = $root . 'runtime/' . $thirdParty;
        }

        $cleared = [];
        foreach (array_unique($dirs) as $dir) {
            if ($dir !== '' && is_dir($dir)) {
                deldir($dir);
                $cleared[] = $dir;
            }
        }
        return $cleared;
    }
}
