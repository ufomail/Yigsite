<?php
/**
 * base\FileReclaimer —— 上传对象的回收器（题目 I5：可回收，且不误删仍被引用的对象）
 *
 * 解决的是 I2 里“进程被杀/记账失败”唯一无法在进程内补偿的分支：
 * 文件已经落盘，但没有任何一行 cd_file 认领它 —— 只能由 TTL + 对账回收。
 *
 * 三条安全边界（写死）：
 *   1. **只碰上传写入口的形态**（`/uploads/<YYYYMM>/<name>`）：`card-promote/`、`image/matting/`
 *      等目录是别的链路的产物，误删就是事故；
 *   2. **任何 cd_file 行认领过的文件都不删**（含软删行）：软删只是回收站语义，不代表对象可丢；
 *   3. **同名保护**：脏路径（`/uploads/6af736ba463af.png`，实际在月份目录下）归一后对不上键，
 *      因此额外按 basename 保护 —— 宁可少回收，不可错删。
 *
 * 默认只“算”不“删”（`scan()`），删除必须显式走 `purge()`，由工具层要求 `--force`。
 *
 * 作者：guangtui
 */

namespace base;

use think\facade\Db;

final class FileReclaimer
{
    /** 默认可回收年龄：7 天（与“定时清理”类任务的既有口径一致） */
    public const DEFAULT_TTL = 604800;

    /**
     * 扫描可回收对象（只读）
     *
     * @param int    $ttlSeconds 文件 mtime 早于 now-ttl 才可回收
     * @param string $uploadsRel 相对 public/ 的上传根目录
     * @return array{scanned:int,managed:int,referenced:int,too_new:int,candidates:array,protected_basenames:int}
     */
    public static function scan(int $ttlSeconds = self::DEFAULT_TTL, string $uploadsRel = 'uploads'): array
    {
        $base = rtrim(public_path(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . trim($uploadsRel, '/\\') . DIRECTORY_SEPARATOR;
        $out  = ['scanned' => 0, 'managed' => 0, 'referenced' => 0, 'too_new' => 0,
                 'candidates' => [], 'protected_basenames' => 0];
        if (!is_dir($base)) {
            return $out;
        }

        // ① 账本里被认领的键与 basename（含软删行；裸查询不走 SoftDelete 作用域）
        $referenced = [];
        $refBase    = [];
        foreach ((array) Db::name('file')->column('filepath') as $p) {
            $n = UploadPath::normalize((string) $p);
            if ($n['kind'] !== 'local' || $n['key'] === '') {
                continue;
            }
            $referenced[$n['key']] = true;
            $refBase[basename($n['key'])] = true;
        }
        $out['protected_basenames'] = count($refBase);

        // ② 磁盘真实文件
        $cutoff = time() - max(0, $ttlSeconds);
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $f) {
            if (!$f->isFile()) {
                continue;
            }
            $out['scanned']++;
            $abs = str_replace('\\', '/', $f->getPathname());
            $key = '/' . ltrim(substr($abs, strlen(str_replace('\\', '/', public_path()))), '/');
            if (!UploadPath::isManaged($key)) {
                continue;   // 非上传链路产物，直接不看
            }
            $out['managed']++;
            if (isset($referenced[$key]) || isset($refBase[basename($key)])) {
                $out['referenced']++;
                continue;
            }
            $mtime = (int) $f->getMTime();
            if ($mtime > $cutoff) {
                $out['too_new']++;
                continue;
            }
            $out['candidates'][] = [
                'filepath'    => $key,
                'size'        => (int) $f->getSize(),
                'mtime'       => $mtime,
                'age_seconds' => time() - $mtime,
            ];
        }

        usort($out['candidates'], static fn($a, $b) => $a['mtime'] <=> $b['mtime']);
        return $out;
    }

    /**
     * 删除候选对象（调用方必须先跑 scan 并确认）
     *
     * @param array $candidates scan() 返回的 candidates
     * @return array{deleted:array,failed:array,bytes:int}
     */
    public static function purge(array $candidates): array
    {
        $uploadsReal = realpath(rtrim(public_path(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'uploads');
        $res = ['deleted' => [], 'failed' => [], 'bytes' => 0];
        foreach ($candidates as $c) {
            $key = (string) ($c['filepath'] ?? '');
            if (!UploadPath::isManaged($key)) {
                $res['failed'][] = ['filepath' => $key, 'why' => '非上传链路形态，拒绝删除'];
                continue;
            }
            $abs = public_path() . ltrim($key, '/');
            $dir = realpath(dirname($abs));
            // 目录逃逸保护：真实路径必须仍在 uploads 之下
            if ($uploadsReal === false || $dir === false || strpos($dir, $uploadsReal) !== 0) {
                $res['failed'][] = ['filepath' => $key, 'why' => '路径不在 uploads 之下，拒绝删除'];
                continue;
            }
            if (!is_file($abs)) {
                $res['failed'][] = ['filepath' => $key, 'why' => '文件已不存在'];
                continue;
            }
            $size = (int) @filesize($abs);
            if (@unlink($abs)) {
                $res['deleted'][] = $key;
                $res['bytes'] += $size;
            } else {
                $res['failed'][] = ['filepath' => $key, 'why' => 'unlink 失败（权限？）'];
            }
        }
        return $res;
    }
}
