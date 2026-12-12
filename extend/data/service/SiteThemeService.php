<?php
/**
 * 主题文件版本管理（2026-12-11）
 * ============================================================================
 * 背景：主题编辑页从 2026-12-01 起「保存前备份」到 runtime/theme-backup/，但只有备份、
 * 没有列表与回滚 —— 运营改错一套主题（32 套共用同一批 tokens）只能靠人工找文件。
 *
 * 命名约定（新）：
 *   {Ymd-His}-v-{4位hex}-{文件名}.css      例：20261211143000-v-a1b2-azure.css
 * 兼容旧备份（2026-12-01 ~ 12-10 生成）：
 *   {Ymd-His}-{文件名}.css                 例：20261210171233-azure.css
 *
 * 安全边界：
 *   · 文件名必须过 `[a-z0-9][a-z0-9_-]*\.css` 白名单（防目录穿越）；
 *   · 备份名里解析出的文件名必须与请求的文件名一致，否则拒；
 *   · 回滚前**再备份一次当前文件**，所以回滚本身也可逆。
 *
 * @author guangtui
 */

namespace data\service;

final class SiteThemeService
{
    /** 主题文件名白名单 */
    public const FILE_PATTERN = '/^[a-z0-9][a-z0-9_-]*\.css$/i';

    /** 主题目录（public/static/site/theme） */
    public static function themeDir(?string $base = null): string
    {
        $root = $base ?? (string) app()->getRootPath();

        return rtrim($root, '/\\') . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'static'
            . DIRECTORY_SEPARATOR . 'site' . DIRECTORY_SEPARATOR . 'theme';
    }

    /** 备份目录（runtime/theme-backup） */
    public static function backupDir(?string $base = null): string
    {
        $root = $base ?? (string) app()->getRootPath();

        return rtrim($root, '/\\') . DIRECTORY_SEPARATOR . 'runtime' . DIRECTORY_SEPARATOR . 'theme-backup';
    }

    /** 文件名是否合法（只认 theme 目录下的 css） */
    public static function isSafeFile(string $file): bool
    {
        return preg_match(self::FILE_PATTERN, $file) === 1 && !str_contains($file, '..');
    }

    /**
     * 当前可编辑的主题文件（basename，自然排序）
     *
     * @param string|null $base
     * @return string[]
     */
    public static function files(?string $base = null): array
    {
        $names = [];
        foreach (glob(self::themeDir($base) . DIRECTORY_SEPARATOR . '*.css') ?: [] as $path) {
            $name = basename($path);
            if (self::isSafeFile($name)) {
                $names[] = $name;
            }
        }
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return $names;
    }

    /**
     * 备份当前文件
     *
     * @param string      $file
     * @param string|null $base 测试用：仓库根替换
     * @return string|null 备份文件名；文件不存在/目录不可写返回 null
     */
    public static function backup(string $file, ?string $base = null): ?string
    {
        if (!self::isSafeFile($file)) {
            return null;
        }
        $source = self::themeDir($base) . DIRECTORY_SEPARATOR . $file;
        if (!is_file($source)) {
            return null;
        }
        $dir = self::backupDir($base);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            return null;
        }

        $name = date('Ymd-His') . '-v-' . substr(md5(uniqid('', true)), 0, 4) . '-' . $file;
        if (!@copy($source, $dir . DIRECTORY_SEPARATOR . $name)) {
            return null;
        }

        return $name;
    }

    /**
     * 某文件的备份列表（新→旧）
     *
     * @param string      $file
     * @param string|null $base
     * @return array<int, array{name:string,time:string,size:int}>
     */
    public static function versions(string $file, ?string $base = null): array
    {
        $out = [];
        foreach (glob(self::backupDir($base) . DIRECTORY_SEPARATOR . '*.css') ?: [] as $path) {
            $name  = basename($path);
            $parsed = self::parseVersionName($name);
            if ($parsed === null || $parsed['file'] !== $file) {
                continue;
            }
            $out[] = [
                'name' => $name,
                'time' => $parsed['time'],
                'size' => (int) @filesize($path),
            ];
        }
        usort($out, static fn(array $a, array $b): int => strcmp($b['name'], $a['name']));

        return $out;
    }

    /**
     * 回滚到某个备份（回滚前先备份当前文件）
     *
     * @param string      $file
     * @param string      $version
     * @param string|null $base
     * @return array{ok:bool,msg:string,backup:string}
     */
    public static function restore(string $file, string $version, ?string $base = null): array
    {
        if (!self::isSafeFile($file)) {
            return ['ok' => false, 'msg' => '文件名不合法', 'backup' => ''];
        }
        $parsed = self::parseVersionName($version);
        if ($parsed === null || $parsed['file'] !== $file) {
            return ['ok' => false, 'msg' => '版本不存在或不属于该文件', 'backup' => ''];
        }
        $source = self::backupDir($base) . DIRECTORY_SEPARATOR . $version;
        if (!is_file($source)) {
            return ['ok' => false, 'msg' => '备份文件已不存在', 'backup' => ''];
        }

        $backup = self::backup($file, $base);
        if ($backup === null) {
            return ['ok' => false, 'msg' => '回滚前备份当前文件失败，已中止', 'backup' => ''];
        }

        $target = self::themeDir($base) . DIRECTORY_SEPARATOR . $file;
        if (!@copy($source, $target)) {
            return ['ok' => false, 'msg' => '写入主题文件失败，请检查目录权限', 'backup' => $backup];
        }

        return ['ok' => true, 'msg' => '已回滚到 ' . $parsed['time'] . ' 的版本', 'backup' => $backup];
    }

    /**
     * 解析备份名
     *
     * 新格式：Ymd-His-v-{4hex}-{file}
     * 旧格式：Ymd-His-{file}（2026-12-01 ~ 12-10）
     *
     * @param string $name
     * @return array{file:string,time:string}|null
     */
    public static function parseVersionName(string $name): ?array
    {
        if (preg_match('/^(\d{8})-(\d{6})-v-([a-f0-9]{4})-(.+\.css)$/i', $name, $m)) {
            $file = $m[4];
        } elseif (preg_match('/^(\d{8})-(\d{6})-(.+\.css)$/i', $name, $m)) {
            $file = $m[3];
        } else {
            return null;
        }
        if (!self::isSafeFile($file)) {
            return null;
        }
        $ts   = strtotime($m[1] . $m[2]);
        $time = $ts === false ? '' : date('Y-m-d H:i:s', $ts);

        return ['file' => $file, 'time' => $time];
    }
}
