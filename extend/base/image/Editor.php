<?php
namespace base\image;

/**
 * 图像编辑原子操作：旋转 / 翻转 / 裁剪
 *
 * ## 为什么是独立一个类而不是塞进 `Gd`
 * `Gd` 的定位是"魔数校验 + 载入 + 画布 + 编码 + 等比缩放"这类**与业务无关的底座**；
 * 本类做的是"用户点了一个编辑按钮"对应的**操作语义**（角度、方向、矩形），
 * 且每条都要给出明确的失败口径。分开之后 `Editor` 可以独立单测，`Composer` 也不必再实现一遍。
 *
 * ## 三条统一口径（对齐本能力集的其它部分）
 *   · **一律输出 PNG**（保透明通道）—— 编辑过一遍就把 alpha 丢掉是这类工具最常见的暗伤；
 *   · **越界/非法一律抛**，不静默夹取 —— 静默夹取会让"裁错了"看起来像"裁对了"；
 *   · **像素数上限**（默认取 `config/image.php` 的 `max_pixels`）防把内存打满。
 */
final class Editor
{
    /** 翻转模式 */
    public const FLIP_H = 'h';   // 水平（左右镜像）
    public const FLIP_V = 'v';   // 垂直（上下镜像）
    public const FLIP_B = 'b';   // 两者都翻（等价旋转 180°，但无插值损失）

    /**
     * 旋转
     *
     * ⚠️ **GD 的 `imagerotate()` 角度是逆时针**（与"顺时针转 90°"的直觉相反）。
     * 本方法沿用 GD 的口径（正数 = 逆时针），**不在这一层做符号翻转** ——
     * 免得"上层再翻一次"变成两层约定互相抵消。调用方若要顺时针，传负数。
     *
     * 90 的倍数走"无插值"路径（逐像素搬运），非 90 倍数才用 `imagerotate`（会插值 + 扩画布）。
     *
     * @param float  $degrees    旋转角度（正数 = 逆时针，同 GD）
     * @param string $background 非 90 倍数旋转时四角的填充色（默认 `none` = 透明）
     * @throws \RuntimeException 入参不是图片 / 结果超像素上限
     */
    public static function rotate(string $bytes, float $degrees, string $background = 'none'): string
    {
        $maxPixels = (int) (config('image.max_pixels') ?: 0);
        Gd::info($bytes, $maxPixels);
        $src = Gd::load($bytes);

        $deg = fmod($degrees, 360.0);
        if ($deg < 0) {
            $deg += 360.0;
        }
        $isRightAngle = abs($deg - round($deg / 90) * 90) < 0.0001;

        if ($isRightAngle) {
            $turns = ((int) round($deg / 90)) % 4;
            $out   = $turns === 0 ? self::cloneImage($src) : self::rotateRightAngles($src, $turns);
        } else {
            [$r, $g, $b, $a] = Gd::parseColor($background);
            $fill = imagecolorallocatealpha($src, $r, $g, $b, $a);
            imagealphablending($src, false);
            imagesavealpha($src, true);
            $rotated = imagerotate($src, $deg, $fill);   // GD：逆时针
            if (!$rotated instanceof \GdImage) {
                imagedestroy($src);
                throw new \RuntimeException('旋转失败（imagerotate 返回非图像）');
            }
            $out = $rotated;
        }

        // 扩画布后可能超限（非 90 倍数旋转会长大），故在这里再判一次
        $w = imagesx($out);
        $h = imagesy($out);
        if ($maxPixels > 0 && $w * $h > $maxPixels) {
            imagedestroy($out);
            imagedestroy($src);
            throw new \RuntimeException("旋转后像素数超限：{$w}×{$h}（上限 {$maxPixels}）");
        }

        $png = Gd::encode($out, 'png');
        imagedestroy($out);
        if ($out !== $src) {
            imagedestroy($src);
        }
        return $png;
    }

    /**
     * 翻转（无损，逐像素搬运）
     *
     * @param string $mode `h` 左右 / `v` 上下 / `b` 两者（见 {@see FLIP_H} 等常量）
     * @throws \RuntimeException 入参不是图片 / 模式非法
     */
    public static function flip(string $bytes, string $mode): string
    {
        $mode = strtolower(trim($mode));
        if (!in_array($mode, [self::FLIP_H, self::FLIP_V, self::FLIP_B], true)) {
            throw new \RuntimeException("翻转模式非法：「{$mode}」（可用：h 左右 / v 上下 / b 两者）");
        }
        Gd::info($bytes, (int) (config('image.max_pixels') ?: 0));
        $src = Gd::load($bytes);
        $w   = imagesx($src);
        $h   = imagesy($src);

        $out = Gd::canvas($w, $h, 'none');
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $nx = $mode === self::FLIP_V ? $x : ($w - 1 - $x);
                $ny = $mode === self::FLIP_H ? $y : ($h - 1 - $y);
                imagesetpixel($out, $nx, $ny, imagecolorat($src, $x, $y));
            }
        }

        $png = Gd::encode($out, 'png');
        imagedestroy($src);
        imagedestroy($out);
        return $png;
    }

    /**
     * 裁剪
     *
     * **越界一律抛**（不夹取）：裁到画布外说明调用方的坐标算错了，
     * 夹取会把错误藏起来，用户只会看到"裁出来的图不对"却查不出原因。
     *
     * @throws \RuntimeException 入参不是图片 / 矩形非法或越界
     */
    public static function crop(string $bytes, int $x, int $y, int $w, int $h): string
    {
        $maxPixels = (int) (config('image.max_pixels') ?: 0);
        Gd::info($bytes, $maxPixels);
        if ($w <= 0 || $h <= 0) {
            throw new \RuntimeException("裁剪尺寸非法：{$w}×{$h}（必须为正）");
        }
        if ($x < 0 || $y < 0) {
            throw new \RuntimeException("裁剪起点非法：({$x},{$y})（不能为负）");
        }
        if ($maxPixels > 0 && $w * $h > $maxPixels) {
            throw new \RuntimeException("裁剪区域像素数超限：{$w}×{$h}（上限 {$maxPixels}）");
        }

        $src  = Gd::load($bytes);
        $sw   = imagesx($src);
        $sh   = imagesy($src);
        if ($x + $w > $sw || $y + $h > $sh) {
            $msg = "裁剪区域超出原图：({$x},{$y}) {$w}×{$h} 超出 {$sw}×{$sh}";
            imagedestroy($src);
            throw new \RuntimeException($msg);
        }

        $out = Gd::canvas($w, $h, 'none');
        imagecopy($out, $src, 0, 0, $x, $y, $w, $h);
        $png = Gd::encode($out, 'png');
        imagedestroy($src);
        imagedestroy($out);
        return $png;
    }

    /** 90 的倍数旋转：逐像素搬运，**无插值损失**（`imagerotate` 会重采样，边缘会糊） */
    private static function rotateRightAngles(\GdImage $src, int $turns): \GdImage
    {
        $w = imagesx($src);
        $h = imagesy($src);
        // $turns 为逆时针 90° 的个数（GD 口径）；奇数圈时长宽互换
        $swap = $turns % 2 === 1;
        $out  = Gd::canvas($swap ? $h : $w, $swap ? $w : $h, 'none');

        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $c = imagecolorat($src, $x, $y);
                switch ($turns) {
                    case 1:   // 逆时针 90°：(x,y) → (y, w-1-x)
                        $nx = $y;
                        $ny = $w - 1 - $x;
                        break;
                    case 2:   // 180°
                        $nx = $w - 1 - $x;
                        $ny = $h - 1 - $y;
                        break;
                    default:  // 3 → 逆时针 270°（= 顺时针 90°）：(x,y) → (h-1-y, x)
                        $nx = $h - 1 - $y;
                        $ny = $x;
                        break;
                }
                imagesetpixel($out, $nx, $ny, $c);
            }
        }
        return $out;
    }

    /** 复制一张图像（`$turns = 0` 时也要返回新资源，避免调用方误销毁入参） */
    private static function cloneImage(\GdImage $src): \GdImage
    {
        $out = Gd::canvas(imagesx($src), imagesy($src), 'none');
        imagecopy($out, $src, 0, 0, 0, 0, imagesx($src), imagesy($src));
        return $out;
    }
}
