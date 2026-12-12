<?php
/**
 * 通用上传服务（API 应用动作类型 upload 的服务端实现）
 * ============================================================================
 * 背景（IDE-20261113-12，2026-11-13）：api 应用一直靠手写 `Base::upload()` 复制上传逻辑，
 * 各应用（api/mp/minidemo）各写一份，校验口径与去重口径容易漂移。本类把「校验 → 存储 →
 * 去重 → 落 cd_file」收口成一处，供生成动作 `type28 upload` 复用；手写控制器也可直接调用。
 *
 * 契约：
 *   handle($file, $opt) 返回 ['url','name','size','ext','reused']；
 *   校验失败抛 \InvalidArgumentException（可读中文），由调用方转成业务错误码，**不 500**。
 *
 * 口径（与 `app/api/controller/Base::upload()` 对齐）：
 *   · 存储：`oss_status=true` 走 OssService，否则本地 public 盘（`OssService::setFilepath()` 目录）；
 *   · 去重：`upload_hash_status` 默认开；键 = hash(md5) + user_id（不同用户各自保留）；
 *     本地模式还需物理文件存在才复用（防 hash 命中但文件已被删）；
 *   · 记录：写 `cd_file`（filepath/hash/user_id/file_name/file_size/file_type/status/app_dir/create_time）。
 *
 * 作者 guangtui
 */

namespace base;

use think\facade\Filesystem;
use utils\oss\OssService;

final class UploadService
{
    /** 扩展名 → cd_file.file_type（1 图片 / 2 视频 / 3 文件）
     *  svg 不归图片：它可内联脚本，按图片回显就是存储型 XSS（I3），一律按文件归档 */
    private const TYPE_MAP = [
        'jpg' => 1, 'jpeg' => 1, 'png' => 1, 'gif' => 1, 'webp' => 1, 'bmp' => 1,
        'mp4' => 2, 'mov' => 2, 'avi' => 2, 'webm' => 2, 'm4v' => 2,
    ];

    /**
     * 处理一次上传
     *
     * @param mixed $file think\File（TP 上传对象）
     * @param array{accept?:string,max_size?:string,uid?:string,app_dir?:string,hash_status?:bool,oss_status?:bool} $opt
     * @return array{url:string,name:string,size:int,ext:string,reused:bool}
     * @throws \InvalidArgumentException 校验失败（可读原因）
     */
    public static function handle($file, array $opt = []): array
    {
        if (!is_object($file) || !method_exists($file, 'getPathname')) {
            throw new \InvalidArgumentException('请选择要上传的文件');
        }

        $ext  = strtolower((string) $file->extension());
        $size = (int) $file->getSize();
        // 上传对象（UploadedFile）有原始文件名；构造出来的 \think\File 没有 → 回退当前文件名
        $name = method_exists($file, 'getOriginalName')
            ? (string) $file->getOriginalName()
            : (string) $file->getFilename();

        // ① 类型白名单：支持 "jpg,png" / ["jpg","png"] / "image/*"；空 = 不限制
        $accept = self::normalizeAccept($opt['accept'] ?? '');
        if ($accept !== [] && !self::accepts($ext, $accept)) {
            throw new \InvalidArgumentException('不支持的文件类型：' . ($ext === '' ? '未知' : $ext));
        }

        // ② 大小上限：支持 1048576 / "10M" / "2MB"；空 = 不限制
        $max = self::parseSize((string) ($opt['max_size'] ?? ''));
        if ($max > 0 && $size > $max) {
            throw new \InvalidArgumentException('文件超过大小上限（' . self::humanSize($max) . '）');
        }

        // ②.5 内容闸门（I3）：图片类扩展名必须“内容=后缀”，并按像素上限拒绝解压炸弹。
        // 异常类型沿用本类契约（InvalidArgumentException），由调用方转业务错误码。
        if (UploadGuard::isImageExt($ext)) {
            UploadGuard::assertImage($file->getPathname(), $ext, UploadGuard::maxPixels());
            // 图片优化（2026-12-10）：在算 hash / 落盘之前就地压缩（hash 与文件字节保持一致）；
            // 失败静默跳过，优化不是上传前提。
            \base\image\ImageOptimizer::optimize($file->getPathname(), $ext);
            // 压缩后字节变了：后续记账必须用真实大小，不能沿用上传瞬间的 $size
            clearstatcache(true, $file->getPathname());
            $size = (int) @filesize($file->getPathname()) ?: $size;
        }

        $uid    = (string) ($opt['uid'] ?? '');
        $appDir = (string) ($opt['app_dir'] ?? '');
        $oss    = $opt['oss_status'] ?? (bool) config('my.oss_status');
        $hashOn = $opt['hash_status'] ?? (bool) (config('my.upload_hash_status') ?? true);

        // ③ 去重：hash + 上传者（同用户重复上传才复用）
        //    查询走 FileRegistry：`user_id` 归一为字符串（NULL 与 '' 同义），
        //    历史 NULL 行也能命中，避免“看起来没传过”而重复落盘
        $hash   = (string) $file->hash('md5');
        $reused = false;
        $url    = '';
        if ($hashOn) {
            $hit = FileRegistry::lookup($hash, $uid);
            if ($hit !== null) {
                $url = (string) $hit['filepath'];
                // 本地模式：hash 命中但物理文件没了 → 不能复用，重新落盘
                $reused = $oss || ($url !== '' && file_exists(public_path() . $url));
            }
        }

        // ④ 落盘（OSS 或本地 public 盘）
        if (!$reused) {
            try {
                if ($oss) {
                    $url = (string) OssService::OssUpload([
                        'tmp_name'  => $file->getPathname(),
                        'extension' => $ext,
                    ]);
                } else {
                    // putFile 返回“盘内相对路径”（含日期子目录，如 202611/abc.png）；
                    // 必须整段拼进 URL，`basename()` 会丢掉子目录 → URL 指向不存在的文件（实测 404）
                    $info = (string) Filesystem::disk('public')->putFile(OssService::setFilepath(), $file, 'uniqid');
                    $url  = (string) OssService::getApiFileName($info);
                }
            } catch (\Throwable $e) {
                throw new \InvalidArgumentException('文件保存失败：' . $e->getMessage());
            }

            // WebP 兄弟文件（2026-12-10）：本地存储时生成 `同名.webp`，前台 `<picture>` 用它；
            // OSS 模式由对象存储/CDN 侧处理，这里不猜对象键。
            if (!$oss && UploadGuard::isImageExt($ext)) {
                $abs = rtrim(str_replace('\\', '/', public_path()), '/') . '/' . ltrim($url, '/');
                if (is_file($abs)) {
                    \base\image\ImageOptimizer::webpFor($abs);
                }
            }

            // ⑤ 记账：数据库唯一索引 (hash,user_id) 是最终裁决。
            //    并发下可能“查重时没有、写入时已被别人抢先”——此时复用赢家，并丢弃自己刚落的文件，
            //    否则账本 1 行、对象却 2 份（I2 的“有文件无行”就是这么来的）。
            if ($hashOn) {
                try {
                    $reg = FileRegistry::register([
                        'filepath'         => $url,
                        'hash'             => $hash,
                        'user_id'          => $uid,
                        'file_name'        => $name,
                        'file_source_path' => $name,
                        'file_size'        => $size,
                        'file_type'        => self::TYPE_MAP[$ext] ?? 3,
                        'status'           => 1,
                        'app_dir'          => $appDir,
                        'create_time'      => time(),
                    ]);
                } catch (\Throwable $e) {
                    // 记账失败：刚落的文件没有账本事实 → 补偿删除后原样抛出（I2）
                    FileRegistry::discard($url);
                    throw $e;
                }
                if ($reg['reused'] && $reg['filepath'] !== $url) {
                    FileRegistry::discard($url);   // 抢输：不留下没有账本事实的对象
                    $url = $reg['filepath'];
                }
            }
        }

        return ['url' => $url, 'name' => $name, 'size' => $size, 'ext' => $ext, 'reused' => $reused];
    }

    /** 白名单归一：逗号串/数组；`image/*` 展开为图片扩展名集合 */
    private static function normalizeAccept($accept): array
    {
        if (is_array($accept)) {
            $list = $accept;
        } else {
            $list = preg_split('/\s*,\s*/', (string) $accept, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
        $out = [];
        foreach ($list as $one) {
            $one = strtolower(trim((string) $one));
            if ($one === '') {
                continue;
            }
            if ($one === 'image/*') {
                // svg 不在内：可内联脚本，不能当图片回显（I3）
                $out = array_merge($out, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp']);
                continue;
            }
            $out[] = ltrim($one, '.');
        }
        return array_values(array_unique($out));
    }

    private static function accepts(string $ext, array $accept): bool
    {
        if ($ext === '') {
            return false;
        }
        // jpg/jpeg 视为同族
        $family = ['jpg' => 'jpeg', 'jpeg' => 'jpg'];
        foreach ($accept as $one) {
            if ($one === $ext || ($family[$ext] ?? '') === $one) {
                return true;
            }
        }
        return false;
    }

    /** "10M" / "512KB" / 裸字节数 → 字节；无法解析返回 0（不限制） */
    private static function parseSize(string $v): int
    {
        $v = strtoupper(trim($v));
        if ($v === '') {
            return 0;
        }
        if (preg_match('/^(\d+(?:\.\d+)?)\s*(B|KB|MB|GB)?$/', $v, $m) !== 1) {
            return 0;
        }
        $n = (float) $m[1];
        $u = $m[2] ?? 'B';
        $mul = ['B' => 1, 'KB' => 1024, 'MB' => 1048576, 'GB' => 1073741824][$u] ?? 1;
        return (int) ($n * $mul);
    }

    private static function humanSize(int $bytes): string
    {
        if ($bytes >= 1073741824) {
            return round($bytes / 1073741824, 1) . 'GB';
        }
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 1) . 'MB';
        }
        if ($bytes >= 1024) {
            return round($bytes / 1024, 1) . 'KB';
        }
        return $bytes . 'B';
    }
}
