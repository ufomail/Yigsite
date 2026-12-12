<?php

namespace base;

/**
 * 上传图片校验与重编码（2026-10-22 小程序上传硬化）
 *
 * 目标：不信任客户端扩展名/MIME，只认真实图片内容；重编码为 JPEG 90，
 * 顺带剥掉 EXIF（含 GPS/设备信息）与尾随 payload，避免"图片马"和隐私泄露。
 *
 * 边界：用 GD（本项目已启用），不引入 Imagick；动图只保留首帧（业务上传的是商品图，
 * 不接受动画）；超大图先按像素上限拒绝，避免 GD 内存打爆。
 *
 * @author guangtui
 */
class ImageSanitizer
{
    /** 允许的真实图片类型（getimagesize 的 IMAGETYPE_*） */
    private const ALLOWED = [
        IMAGETYPE_JPEG => 'image/jpeg',
        IMAGETYPE_PNG  => 'image/png',
        IMAGETYPE_GIF  => 'image/gif',
        IMAGETYPE_WEBP => 'image/webp',
    ];

    /**
     * 校验真实图片并返回元信息
     *
     * @return array{width:int,height:int,type:int,mime:string}
     * @throws \RuntimeException 非图片 / 类型不支持 / 尺寸或像素超限 / 读文件失败
     */
    public static function sanitize(string $path, int $maxDim = 6000, int $maxPixels = 24000000): array
    {
        if ($path === '' || !is_file($path)) {
            throw new \RuntimeException('上传文件不存在');
        }
        $info = @getimagesize($path);
        if (!is_array($info) || empty($info[0]) || empty($info[1]) || empty($info[2])) {
            throw new \RuntimeException('仅支持 JPG/PNG/GIF/WebP 图片');
        }
        [$w, $h, $type] = [(int) $info[0], (int) $info[1], (int) $info[2]];
        if (!isset(self::ALLOWED[$type])) {
            throw new \RuntimeException('仅支持 JPG/PNG/GIF/WebP 图片');
        }
        if ($maxDim > 0 && ($w > $maxDim || $h > $maxDim)) {
            throw new \RuntimeException("图片尺寸超过上限（{$maxDim}px）");
        }
        if ($maxPixels > 0 && ($w * $h) > $maxPixels) {
            throw new \RuntimeException('图片像素超过上限');
        }
        return ['width' => $w, 'height' => $h, 'type' => $type, 'mime' => self::ALLOWED[$type]];
    }

    /**
     * 重编码为 JPEG（去 EXIF / 归一化），返回临时文件路径
     *
     * 调用方负责在请求结束后删除返回的临时文件。
     *
     * @param array{width:int,height:int,type:int,mime:string} $info sanitize() 的返回值
     * @throws \RuntimeException GD 不可用 / 解码或编码失败
     */
    public static function reencode(string $path, array $info): string
    {
        if (!function_exists('imagecreatefromstring')) {
            throw new \RuntimeException('服务器未启用 GD，无法处理图片');
        }
        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '') {
            throw new \RuntimeException('读取图片失败');
        }
        $src = @imagecreatefromstring($raw);
        if (!$src) {
            throw new \RuntimeException('图片解码失败');
        }

        $w = (int) $info['width'];
        $h = (int) $info['height'];
        $dst = imagecreatetruecolor($w, $h);
        if (!$dst) {
            imagedestroy($src);
            throw new \RuntimeException('图片处理失败');
        }
        // JPEG 不支持透明：先铺白底，避免 PNG/WebP 透明区域变黑
        $white = imagecolorallocate($dst, 255, 255, 255);
        imagefilledrectangle($dst, 0, 0, $w, $h, $white);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $w, $h, $w, $h);
        imagedestroy($src);

        $out = tempnam(sys_get_temp_dir(), 'gtimg_');
        if ($out === false) {
            imagedestroy($dst);
            throw new \RuntimeException('图片临时文件创建失败');
        }
        $jpeg = $out . '.jpg';
        $ok = imagejpeg($dst, $jpeg, 90);
        imagedestroy($dst);
        @unlink($out);
        if (!$ok || !is_file($jpeg) || filesize($jpeg) <= 0) {
            @unlink($jpeg);
            throw new \RuntimeException('图片重编码失败');
        }
        return $jpeg;
    }
}
