<?php
/**
 * 图片优化器（压缩 + WebP 兄弟文件）
 * ============================================================================
 * 为什么需要：上传的真实照片没有压缩链路，单张 3~8 MB 的相机原图会直接拖垮 LCP；
 * 站群前台 `image` 字段/区块都按原图输出。这里做两件事：
 *
 *   ① optimize()  就地压缩：超过阈值或超过最大边长时，等比缩到 1920 内并重编码
 *                 （JPEG q82 / PNG level 9 / WebP q80）；不放大、不动 GIF（保留动图）。
 *   ② webpFor()   生成同名 `.webp` 兄弟文件（`a.jpg` → `a.webp`），供前台
 *                 `<picture><source type="image/webp">` 使用；已存在且不比原图旧则复用。
 *
 * 边界（明确不做）：
 *   · 不处理 EXIF 方向（拍照竖图请在上传前转正；旋转会改变像素，静默做更危险）；
 *   · 不处理动画 GIF / SVG（前者 GD 会丢帧，后者是矢量且可能含脚本）；
 *   · OSS 模式只优化**上行字节**，兄弟 WebP 暂不上传（对象键由调用方决定）。
 *
 * 依赖：GD（本项目 PHP 已启用；缺 GD 时所有方法安全降级为"不处理"）。
 *
 * @author guangtui
 */

namespace base\image;

final class ImageOptimizer
{
    /** 超过这个字节数才考虑重编码（小图重编码可能反而变大） */
    public const THRESHOLD_BYTES = 307200;   // 300 KB

    /** 最大边长（宽或高超过即等比缩小） */
    public const MAX_EDGE = 1920;

    /** 重编码质量 */
    public const JPEG_QUALITY = 82;
    public const PNG_LEVEL    = 9;
    public const WEBP_QUALITY = 80;

    /** 可安全重编码的扩展名 */
    private const SUPPORTED = ['jpg', 'jpeg', 'png', 'webp'];

    /**
     * 就地压缩一张图
     *
     * @param string $absPath 绝对路径
     * @param string $ext     扩展名（调用方已知，避免再猜）
     * @return array{optimized:bool,before:int,after:int,width:int,height:int,reason:string}
     */
    public static function optimize(string $absPath, string $ext): array
    {
        $ext   = strtolower(ltrim($ext, '.'));
        $fail  = static fn(string $reason) => ['optimized' => false, 'before' => 0, 'after' => 0, 'width' => 0, 'height' => 0, 'reason' => $reason];

        if (!function_exists('imagecreatefromstring')) {
            return $fail('GD 未启用');
        }
        if (!in_array($ext, self::SUPPORTED, true)) {
            return $fail('不支持的扩展名：' . $ext);
        }
        if (!is_file($absPath)) {
            return $fail('文件不存在');
        }

        $before = (int) filesize($absPath);
        $info   = @getimagesize($absPath);
        if ($info === false) {
            return $fail('无法读取图片尺寸');
        }
        [$w, $h] = [(int) $info[0], (int) $info[1]];
        if ($w <= 0 || $h <= 0) {
            return $fail('图片尺寸非法');
        }

        $needResize = $w > self::MAX_EDGE || $h > self::MAX_EDGE;
        if (!$needResize && $before <= self::THRESHOLD_BYTES) {
            return ['optimized' => false, 'before' => $before, 'after' => $before, 'width' => $w, 'height' => $h, 'reason' => '未超过阈值'];
        }

        $raw = @file_get_contents($absPath);
        if ($raw === false) {
            return $fail('读取文件失败');
        }
        $img = @imagecreatefromstring($raw);
        if ($img === false) {
            return $fail('GD 解码失败');
        }
        // 调色板 PNG（索引色）不能直接 imagewebp；统一转真彩，透明通道另行保留
        if (!imageistruecolor($img)) {
            imagepalettetotruecolor($img);
        }

        // 等比缩放（不放大）
        if ($needResize) {
            $ratio = min(self::MAX_EDGE / $w, self::MAX_EDGE / $h, 1.0);
            $nw    = max(1, (int) round($w * $ratio));
            $nh    = max(1, (int) round($h * $ratio));
            $dst   = imagecreatetruecolor($nw, $nh);
            // PNG/WebP 透明通道必须显式保留，否则透明区域变黑
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            imagecopyresampled($dst, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
            imagedestroy($img);
            $img = $dst;
            $w   = $nw;
            $h   = $nh;
        }

        // 先写临时文件，成功且更小才替换：重编码后变大的图保持原样
        $tmp = $absPath . '.opt.tmp';
        $ok  = match ($ext) {
            'jpg', 'jpeg' => imagejpeg($img, $tmp, self::JPEG_QUALITY),
            'png'         => imagepng($img, $tmp, self::PNG_LEVEL),
            'webp'        => imagewebp($img, $tmp, self::WEBP_QUALITY),
            default       => false,
        };
        imagedestroy($img);

        $after = $ok ? (int) @filesize($tmp) : 0;
        if (!$ok || $after <= 0 || $after >= $before) {
            @unlink($tmp);
            clearstatcache(true, $absPath);

            return ['optimized' => false, 'before' => $before, 'after' => $before, 'width' => $w, 'height' => $h, 'reason' => $ok ? '重编码未变小' : '重编码失败'];
        }

        if (!@rename($tmp, $absPath)) {
            @unlink($tmp);

            return $fail('替换原文件失败');
        }
        clearstatcache(true, $absPath);

        return ['optimized' => true, 'before' => $before, 'after' => $after, 'width' => $w, 'height' => $h, 'reason' => '已压缩'];
    }

    /**
     * 生成（或复用）同名 WebP 兄弟文件
     *
     * @param string $absPath 原图绝对路径
     * @return string|null WebP 绝对路径；无法生成返回 null
     */
    public static function webpFor(string $absPath): ?string
    {
        $ext = strtolower((string) pathinfo($absPath, PATHINFO_EXTENSION));
        if (!function_exists('imagewebp') || !in_array($ext, ['jpg', 'jpeg', 'png'], true) || !is_file($absPath)) {
            return null;
        }

        $webp = self::webpSiblingPath($absPath);
        if (is_file($webp) && filemtime($webp) >= filemtime($absPath)) {
            return $webp;
        }

        $raw = @file_get_contents($absPath);
        if ($raw === false) {
            return null;
        }
        $img = @imagecreatefromstring($raw);
        if ($img === false) {
            return null;
        }
        // 调色板 PNG 直接 imagewebp 会抛 "Palette image not supported by webp"
        if (!imageistruecolor($img)) {
            imagepalettetotruecolor($img);
        }
        imagealphablending($img, false);
        imagesavealpha($img, true);

        $tmp = $webp . '.tmp';
        $ok  = @imagewebp($img, $tmp, self::WEBP_QUALITY);
        imagedestroy($img);
        if (!$ok || !@rename($tmp, $webp)) {
            @unlink($tmp);

            return null;
        }

        return $webp;
    }

    /**
     * 由 URL 推断 WebP 地址（只在本地文件存在时返回，OSS/外链一律空串）
     *
     * @param string $url 形如 `/uploads/site/demo/a.jpg?v=1`
     * @return string 形如 `/uploads/site/demo/a.webp`；没有则空串
     */
    public static function webpUrlFor(string $url): string
    {
        if ($url === '' || !str_starts_with($url, '/')) {
            return '';
        }
        // 去掉缓存参数/锚点；只处理本站 public 下的文件
        $path = (string) preg_split('/[?#]/', $url, 2)[0];
        $abs  = rtrim(str_replace('\\', '/', public_path()), '/') . $path;
        if (!is_file($abs)) {
            return '';
        }
        $webp = self::webpSiblingPath($abs);
        if (!is_file($webp)) {
            return '';
        }

        return (string) preg_replace('/\.[A-Za-z0-9]+$/', '.webp', $path);
    }

    /** `a/b/c.jpg` → `a/b/c.webp`（只换最后一段扩展名） */
    public static function webpSiblingPath(string $absPath): string
    {
        return (string) preg_replace('/\.[A-Za-z0-9]+$/', '.webp', $absPath);
    }
}
