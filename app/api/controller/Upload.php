<?php
/**
 * api 媒体上传接口
 * ============================================================================
 * 与通用 api 应用的区别：文件按**站点隔离**存放，键/路径恒为 `site/{site_code}/{Ym}/`，
 * 便于按站点备份、迁移和清理（站点删除时不会误伤别站素材）。
 *
 * 两种存储（2026-12-02 起双分支）：
 *   · **OSS**（`my.oss_status` 开且密钥齐全）：URL 为 `https://<bucket>.<endpoint>/site/{code}/...`；
 *     响应带 `storage=oss`。站点素材是带宽大头，上云后不再吃单机出口。
 *   · **本地**（未启用 OSS / 云端失败降级）：落 `public/uploads/site/{code}/{Ym}/`，
 *     URL 为 `/uploads/site/{code}/...`，响应带 `storage=local` + 可选 `warning`。
 *   · 存量内容里的 `/uploads/...` 相对地址继续由 Nginx 直出，不需要迁移。
 *
 * 安全闸门（与后台/API 同口径）：
 *   · 扩展名白名单；
 *   · 图片必须"内容=图片"（`base\UploadGuard` / `ImageSanitizer`），可按配置重编码去 EXIF；
 *   · 大小上限取 `base.file_size`（MB）与 `my.api_upload_max` 的较小值；
 *   · 落盘后经 `base\FileRegistry` 记账，命中 (hash,user) 复用时删掉本次多落的副本。
 *
 * 路由总览（前缀 /api）：
 *   POST /upload/image       图片上传（multipart，字段名 file）
 *   POST /upload/file        普通文件上传
 *   GET  /upload/files       已上传文件列表（?site=code&page=1&limit=20）
 *
 * @author guangtui
 */

namespace app\api\controller;

use base\FileRegistry;
use base\ImageSanitizer;
use data\model\File as FileModel;
use think\exception\ValidateException;

class Upload extends Api
{
    /** 图片扩展名 */
    private const IMAGE_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    /**
     * 图片上传
     *
     * POST /api/upload/image
     * multipart: file=@cover.jpg&site=expo
     *
     * @return \think\response\Json
     */
    public function image()
    {
        return $this->run(function () {
            return $this->store(true);
        });
    }

    /**
     * 普通文件上传
     *
     * POST /api/upload/file
     *
     * @return \think\response\Json
     */
    public function file()
    {
        return $this->run(function () {
            return $this->store(false);
        });
    }

    /**
     * 已上传文件列表
     *
     * GET /api/upload/files?site=expo&page=1&limit=20&keyword=logo
     *
     * @return \think\response\Json
     */
    public function index()
    {
        return $this->run(function () {
            $site = $this->siteOrFail($this->str('site'));
            [$page, $limit] = $this->pageParams();

            // 前缀两种形态都要认：本地 `/uploads/site/{code}/`、OSS 绝对 URL 中的 `/site/{code}/`
            $localPrefix = '/uploads/site/' . $site->code . '/';
            $ossPrefix   = '/site/' . $site->code . '/';
            $query  = FileModel::where('app_dir', 'api')
                ->whereNull('delete_time')
                ->where(function ($q) use ($localPrefix, $ossPrefix) {
                    $q->whereLike('filepath', $localPrefix . '%')
                        ->whereOr('filepath', 'like', '%' . $ossPrefix . '%');
                });

            $keyword = $this->str('keyword');
            if ($keyword !== '') {
                $query->where(function ($q) use ($keyword) {
                    $q->whereLike('file_name', '%' . $keyword . '%')
                        ->whereOr('filepath', 'like', '%' . $keyword . '%');
                });
            }

            $total = (clone $query)->count();
            $rows  = $query->order('create_time desc')->page($page, $limit)->select()->toArray();

            foreach ($rows as &$row) {
                $row['url'] = (string) $row['filepath'];
                $row['size_human'] = $this->humanSize((int) $row['file_size']);
                $row['created_at'] = \app\api\service\SiteApiService::asDateTime($row['create_time'] ?? null);
            }
            unset($row);

            return $this->paginate($rows, $total, $page, $limit);
        });
    }

    // =====================================================================
    // 内部
    // =====================================================================

    /**
     * 落盘主流程
     *
     * @param bool $imageOnly 是否只接受图片
     * @return \think\response\Json
     */
    private function store(bool $imageOnly)
    {
        $site = $this->siteOrFail($this->str('site'));

        $file = $this->request->file('file');
        if ($file === null) {
            // 兼容前端自定义字段名（取 $_FILES 的第一个键，与骨架 Base::upload 同口径）
            $key = array_key_first($_FILES ?: []);
            $file = $key !== null ? $this->request->file($key) : null;
        }
        if ($file === null) {
            throw new ValidateException('未接收到文件（multipart 字段名建议用 file）');
        }

        $ext = strtolower((string) $file->extension());
        $allowed = $imageOnly ? self::IMAGE_EXT : array_map('trim', explode(',', (string) config('base.file_type')));
        if (!in_array($ext, $allowed, true)) {
            throw new ValidateException('不支持的文件类型：' . $ext . '（允许：' . implode(',', $allowed) . '）');
        }

        $maxBytes = min(
            (int) config('base.file_size') * 1024 * 1024,
            (int) config('my.api_upload_max')
        );
        if ($maxBytes > 0 && (int) $file->getSize() > $maxBytes) {
            throw new ValidateException('文件超过大小上限：' . $this->humanSize($maxBytes));
        }

        $tmpPath = (string) $file->getPathname();
        $saveName = strtolower((string) $file->getOriginalName());
        $mime     = (string) $file->getMime();

        // 图片：内容闸门 + 可选重编码（去 EXIF / 归一化，顺带避免图片马）
        $reencoded = '';
        if (in_array($ext, self::IMAGE_EXT, true)) {
            $info = ImageSanitizer::sanitize(
                $tmpPath,
                (int) app_cfg(null, 'api_upload_image_max', 6000),
                (int) app_cfg(null, 'api_upload_image_pixels', 24000000)
            );
            // 只对 JPEG 重编码：PNG/WebP/GIF 的透明通道是 logo/图标/二维码的刚需，
            // 统一转 JPEG 会铺白底，视觉上“抠图失败”。非 JPEG 仍过 sanitize 内容校验。
            if ((int) app_cfg(null, 'api_upload_reencode', 1) === 1
                && in_array($ext, ['jpg', 'jpeg'], true)) {
                $reencoded = ImageSanitizer::reencode($tmpPath, $info);
                $tmpPath   = $reencoded;
                $ext       = 'jpg';
                $saveName  = pathinfo($saveName, PATHINFO_FILENAME) . '.jpg';
                $mime      = 'image/jpeg';
            }
            $saveName = $this->safeName($saveName, $ext);
        }

        $storedName = date('His') . '-' . substr(md5(uniqid('', true)), 0, 8) . '.' . $ext;

        // ---- 存储位置（2026-12-02）----
        // OSS 可用时优先上云：站点素材是**带宽大头**（图片/视频），留在本机会吃掉单机出口，
        // 多机部署时还会出现"这台有图、那台没有"。键保持 `site/{code}/{Ym}/` 前缀，
        // 按站点备份/迁移/清理的既有约定不变。
        // 云端失败**不抛 500**：降级本地并在响应里带 warning，让问题可见但不阻断建站。
        $storage = 'local';
        $warning = '';
        $absFile = '';
        $url     = '';
        $hash    = '';
        $size    = 0;

        if (\utils\oss\OssService::ready()) {
            $ossKey = 'site/' . $site->code . '/' . date('Ym') . '/' . $storedName;
            try {
                $url     = \utils\oss\OssService::putFile($ossKey, $tmpPath, $mime);
                $storage = 'oss';
                $hash    = (string) md5_file($tmpPath);
                $size    = (int) filesize($tmpPath);
            } catch (\Throwable $e) {
                $warning = 'OSS 上传失败，已回落本地：' . $e->getMessage();
                error_log('[api.upload] ' . $warning);
            }
        }

        // 本地落盘（未启用 OSS，或云端失败降级）
        if ($storage === 'local') {
            // 目录：public/uploads/site/{code}/{Ym}/
            $relativeDir = 'site/' . $site->code . '/' . date('Ym');
            $absDir      = rtrim((string) public_path(), '/\\') . DIRECTORY_SEPARATOR . 'uploads'
                . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativeDir);
            if (!is_dir($absDir) && !@mkdir($absDir, 0755, true) && !is_dir($absDir)) {
                throw new \RuntimeException('上传目录创建失败：' . $relativeDir);
            }

            $absFile = $absDir . DIRECTORY_SEPARATOR . $storedName;
            $url     = '/uploads/' . $relativeDir . '/' . $storedName;

            if ($reencoded !== '') {
                if (!@copy($reencoded, $absFile)) {
                    @unlink($reencoded);
                    throw new \RuntimeException('文件保存失败');
                }
            } elseif (!@move_uploaded_file($tmpPath, $absFile)) {
                // 非 HTTP 上传场景（CLI/测试）退化为 copy
                if (!@copy($tmpPath, $absFile)) {
                    throw new \RuntimeException('文件保存失败');
                }
            }

            $hash = (string) md5_file($absFile);
            $size = (int) filesize($absFile);
        }

        // 重编码产生的中转文件：两条存储路径都已用完，必须删掉
        if ($reencoded !== '') {
            @unlink($reencoded);
        }

        // 记账：唯一索引 (hash,user_id,site_id) 是最终裁决；复用时删掉本次多落的副本
        try {
            $reg = FileRegistry::register([
                'filepath'    => $url,
                'hash'        => $hash,
                'user_id'     => $this->userId(),
                'site_id'     => (int) $site->id,   // 站点归属：API 上传一律归路径里的 {site}（2026-12-03）
                'file_name'   => $saveName,
                'file_source_path' => $saveName,
                'file_size'   => $size,
                'file_type'   => $this->fileType($ext),
                'status'      => 1,
                'app_dir'     => 'api',
                'create_time' => time(),
            ]);
            if ($reg['reused'] && $reg['filepath'] !== $url) {
                // 复用命中：本次多传的副本要删掉——本地删文件，云端删对象
                if ($storage === 'oss') {
                    \utils\oss\OssService::OssDelete($url);
                } else {
                    @unlink($absFile);
                }
                $url  = (string) $reg['filepath'];
                $size = (int) ($reg['file_size'] ?? $size);
            }
        } catch (\Throwable $e) {
            // 记账失败不能留下孤儿文件：本地删、云端删对象
            if ($storage === 'oss') {
                try {
                    \utils\oss\OssService::OssDelete($url);
                } catch (\Throwable $ignored) {
                    // 清理失败不掩盖原始异常
                }
            } else {
                @unlink($absFile);
            }
            throw $e;
        }

        return $this->ok([
            'url'      => $url,
            'storage'  => $storage,
            'warning'  => $warning,
            'name'     => $saveName,
            'size'     => $size,
            'size_human' => $this->humanSize($size),
            'mime'     => $mime,
            'site_id'  => (int) $site->id,
            'site_code' => (string) $site->code,
        ], '上传成功');
    }

    /**
     * 安全文件名（只保留字母数字与 ._-，避免中文/空格进入 URL）
     *
     * @param string $name
     * @param string $ext
     * @return string
     */
    private function safeName(string $name, string $ext): string
    {
        $base = pathinfo($name, PATHINFO_FILENAME);
        $base = (string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $base);
        $base = trim($base, '-_.');
        if ($base === '') {
            $base = 'file';
        }

        return mb_substr($base, 0, 80) . '.' . $ext;
    }

    /**
     * 扩展名 → cd_file.file_type（1 图片 / 2 视频 / 3 文件）
     *
     * @param string $ext
     * @return int
     */
    private function fileType(string $ext): int
    {
        $ext = strtolower($ext);
        if (in_array($ext, self::IMAGE_EXT, true)) {
            return 1;
        }
        if (in_array($ext, ['mp4', 'mkv', 'avi', 'mov', 'wmv', 'flv', 'webm', 'rmvb'], true)) {
            return 2;
        }

        return 3;
    }

    /**
     * 人类可读大小
     *
     * @param int $bytes
     * @return string
     */
    private function humanSize(int $bytes): string
    {
        if ($bytes >= 1024 * 1024) {
            return round($bytes / 1024 / 1024, 2) . ' MB';
        }
        if ($bytes >= 1024) {
            return round($bytes / 1024, 1) . ' KB';
        }

        return $bytes . ' B';
    }
}
