<?php
/**
 * base\UploadGuard —— 上传内容的类型闸门（题目 I3：内容可信）
 *
 * 现状问题：上传校验只看**后缀**（`Validate::fileExt` + 允许列表），改名即可绕过：
 *   · `evil.html` 改名 `evil.png` → 进图片类，回显时就是存储型 XSS；
 *   · SVG 在 `image/*` 展开里被当图片（`UploadService::normalizeAccept`）；
 *   · 超大像素图（解压炸弹）能过大小限制，之后任何 GD 解码都会吃满内存。
 *
 * 本类只做一件可验证的事：**对图片类扩展名，要求内容（finfo MIME）与后缀一致**，
 * 并按 `image.max_pixels` 拒绝像素炸弹。非图片（pdf/docx/zip）不在此判定 ——
 * docx/xlsx 本质是 zip，按魔数判类型只会误伤，留待单独口径。
 *
 * 为什么抛 `InvalidArgumentException` 而不是 ValidateException：
 * 三个调用方（admin 控制器 / UploadService / api 控制器）各有自己的错误信封，
 * 统一用“可读中文 + 调用方翻译”，避免把 500 抛给用户。
 *
 * 作者：guangtui
 */

namespace base;

final class UploadGuard
{
    /** 图片扩展名 → 允许的 finfo MIME（bmp 在部分系统识别为 x-ms-bmp） */
    private const IMAGE_MIME = [
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
        'gif'  => ['image/gif'],
        'webp' => ['image/webp'],
        'bmp'  => ['image/bmp', 'image/x-ms-bmp'],
    ];

    public static function isImageExt(string $ext): bool
    {
        return isset(self::IMAGE_MIME[strtolower($ext)]);
    }

    /**
     * 图片内容闸门
     *
     * @param string $absPath   上传临时文件的绝对路径
     * @param string $ext       用户提供的扩展名（决定“应该是什么”）
     * @param int    $maxPixels 像素上限；<=0 表示不限制
     * @return array{mime:string,width:int,height:int}
     * @throws \InvalidArgumentException 后缀与内容不符 / 无法解析 / 像素过大
     */
    public static function assertImage(string $absPath, string $ext, int $maxPixels = 0): array
    {
        $ext = strtolower($ext);
        if (!isset(self::IMAGE_MIME[$ext])) {
            throw new \InvalidArgumentException('不是图片扩展名：' . ($ext === '' ? '(空)' : $ext));
        }
        if (!is_file($absPath)) {
            throw new \InvalidArgumentException('上传的临时文件不存在');
        }

        // ① 魔数/MIME：只认 finfo 的判定，不信后缀、也不信浏览器给的 Content-Type
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($absPath);
        if (!in_array($mime, self::IMAGE_MIME[$ext], true)) {
            throw new \InvalidArgumentException(sprintf(
                '文件内容与扩展名不符：.%-4s 实际是 %s（改后缀不能改内容）',
                $ext,
                $mime === '' ? '未知类型' : $mime
            ));
        }

        // ② 尺寸：只读图片头，不解码像素 —— 解压炸弹在这里就挡住，不等到 GD 分配内存
        $info = @getimagesize($absPath);
        if (!is_array($info) || empty($info[0]) || empty($info[1])) {
            throw new \InvalidArgumentException('图片无法解析（文件损坏或头部伪造）');
        }
        $w = (int) $info[0];
        $h = (int) $info[1];
        if ($maxPixels > 0 && $w * $h > $maxPixels) {
            throw new \InvalidArgumentException(sprintf(
                '图片像素过大：%d×%d = %d 像素，超过上限 %d',
                $w,
                $h,
                $w * $h,
                $maxPixels
            ));
        }

        return ['mime' => $mime, 'width' => $w, 'height' => $h];
    }

    /** 取配置里的像素上限（缺省 4000 万，与 config/image.php 的 max_pixels 同口径） */
    public static function maxPixels(): int
    {
        $n = (int) (config('image.max_pixels') ?: 0);
        return $n > 0 ? $n : 40000000;
    }
}
