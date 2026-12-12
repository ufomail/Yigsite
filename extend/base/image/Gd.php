<?php
namespace base\image;

/**
 * GD 底层助手（纯函数，无状态、无副作用）
 *
 * 为什么单独成类：qipeima 把这些能力散落在 1901 行的 `ImageService` 里，且**一半是坏的**——
 *   · `hex2rgba()`（`app/common.php:1100-1119`）**丢弃 alpha**，`'a'=>0` 硬编码，
 *     所以 `#00000076` 那种带透明度的颜色到了 GD 手里变成不透明；
 *   · `gettextinfo()` 只做 `imagettfbbox` 归一化，负 `minx` 不补偿（`:1078-1084`）；
 *   · 图层原语（`uwater`/`pdwater`/`logowater`）**收了 `$alpha` 参数却在函数体内从不读取**。
 * 本类只提供"正确且可单测"的原子操作，图层语义交给 {@see Composer} 显式表达。
 *
 * ## GD 透明度口径（本类统一约定，勿混）
 *   · CSS/十六进制：alpha **255 = 不透明**，0 = 全透明；
 *   · GD：alpha **0 = 不透明**，127 = 全透明；
 *   · 转换：`gd = 127 - round(css / 255 * 127)`。
 */
final class Gd
{
    /** 支持的图片魔数（用于"产物必须真是图片"的 fail-closed 校验） */
    private const MAGIC = [
        "\x89PNG\r\n\x1a\n" => 'png',
        "\xFF\xD8\xFF"      => 'jpeg',
        'GIF87a'            => 'gif',
        'GIF89a'            => 'gif',
        'BM'                => 'bmp',
    ];

    /**
     * 是否是一张真图片（魔数判定）
     *
     * **这是本项目相对 qipeima 的关键防线**：那边用 `if ($picstr === 0)` 判失败，而 `$picstr` 是
     * Guzzle 的 Stream 对象，`=== 0` **永不为真**（`ImageService.php:1806` vs `:1875`）——
     * 上游返回错误文本/JSON 时会被当图片写进 OSS、写库、**并扣费**。
     *
     * @param string $bytes 二进制内容
     */
    public static function isImage(string $bytes): bool
    {
        if ($bytes === '') {
            return false;
        }
        foreach (self::MAGIC as $magic => $_) {
            if (str_starts_with($bytes, $magic)) {
                return true;
            }
        }
        // WEBP / AVIF 是容器格式：RIFF....WEBP / ....ftypavif
        if (str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
            return true;
        }
        if (strlen($bytes) > 12 && substr($bytes, 4, 4) === 'ftyp') {
            return true;
        }
        return false;
    }

    /**
     * 读取图片元信息；**不是合法图片即抛异常**（fail-closed，不返回 false 让调用方漏判）
     *
     * @return array{w:int,h:int,type:int,mime:string}
     * @throws \RuntimeException 非图片 / 元信息读不出 / 超出像素上限
     */
    public static function info(string $bytes, int $maxPixels = 0): array
    {
        if (!self::isImage($bytes)) {
            throw new \RuntimeException('不是合法的图片内容（魔数校验不过，前 8 字节：'
                . bin2hex(substr($bytes, 0, 8)) . '）');
        }
        $info = @getimagesizefromstring($bytes);
        if ($info === false || empty($info[0]) || empty($info[1])) {
            throw new \RuntimeException('图片元信息读取失败（可能已损坏或格式不受支持）');
        }
        [$w, $h] = [(int) $info[0], (int) $info[1]];
        if ($maxPixels > 0 && $w * $h > $maxPixels) {
            throw new \RuntimeException(sprintf(
                '图片像素数超限：%d×%d=%d > 上限 %d（防 GD 全图载入打爆内存）',
                $w, $h, $w * $h, $maxPixels
            ));
        }
        return [
            'w'    => $w,
            'h'    => $h,
            'type' => (int) ($info[2] ?? 0),
            'mime' => (string) ($info['mime'] ?? ''),
        ];
    }

    /**
     * 从二进制载入 GD 图像（保留 alpha 通道）
     *
     * @throws \RuntimeException 载入失败
     */
    public static function load(string $bytes): \GdImage
    {
        $im = @imagecreatefromstring($bytes);
        if (!$im instanceof \GdImage) {
            throw new \RuntimeException('GD 载入图片失败（格式不受支持或内容损坏）');
        }
        // 统一打开 alpha 保存：PNG/WebP 的透明通道必须显式保留，否则输出会变黑底
        imagealphablending($im, true);
        imagesavealpha($im, true);
        return $im;
    }

    /**
     * 建一张带透明底的画布并填充背景色
     *
     * @param string $background `#RGB` / `#RRGGBB` / `#RRGGBBAA`；空串或 `none`/`transparent` = 全透明
     */
    public static function canvas(int $w, int $h, string $background = ''): \GdImage
    {
        if ($w < 1 || $h < 1) {
            throw new \RuntimeException("画布尺寸非法：{$w}×{$h}");
        }
        $im = imagecreatetruecolor($w, $h);
        if (!$im instanceof \GdImage) {
            throw new \RuntimeException("创建画布失败（{$w}×{$h}，可能超出内存）");
        }
        imagealphablending($im, false);
        imagesavealpha($im, true);
        [$r, $g, $b, $a] = self::parseColor($background === '' ? 'none' : $background);
        $color = imagecolorallocatealpha($im, $r, $g, $b, $a);
        imagefilledrectangle($im, 0, 0, $w, $h, $color);
        imagealphablending($im, true);   // 后续贴图需要混色
        return $im;
    }

    /** 把 GD 图像编码为二进制（png 保透明；jpg/webp 可选） */
    public static function encode(\GdImage $im, string $format = 'png', int $quality = 90): string
    {
        ob_start();
        switch (strtolower($format)) {
            case 'jpg':
            case 'jpeg':
                imagejpeg($im, null, $quality);
                break;
            case 'webp':
                imagewebp($im, null, $quality);
                break;
            case 'png':
            default:
                imagepng($im);
                break;
        }
        return (string) ob_get_clean();
    }

    /**
     * 等比缩放到"最长边不超过 $maxEdge"，**始终以 PNG 输出**（保留透明通道）
     *
     * 这是相对 qipeima 的又一处修正：那边把前置缩放交给 OSS 的
     * `?x-oss-process=image/resize,w_2000/quality,q_80/format,jpg`（`ImageService.php:1843/1855`），
     * 既绑死了阿里云，又用 `format,jpg` **丢掉了透明通道、`q_80` 有损**，直接影响抠图边缘质量。
     *
     * @param string $bytes    原始图片
     * @param int    $maxEdge  最长边上限（0 或负数 = 不缩放，原样返回）
     * @param int    $maxPixels 像素数上限（0 = 不校验）
     * @return string 缩放后的 PNG 二进制（未缩放时也重编码为 PNG，保证下游拿到统一格式）
     */
    public static function fit(string $bytes, int $maxEdge = 0, int $maxPixels = 0): string
    {
        $info = self::info($bytes, $maxPixels);
        $w    = $info['w'];
        $h    = $info['h'];

        if ($maxEdge <= 0 || max($w, $h) <= $maxEdge) {
            // 尺寸已达标：PNG 原样返回（不重编码，避免无谓的有损/耗时）
            return $info['mime'] === 'image/png' ? $bytes : self::reencodePng($bytes);
        }
        $scale = $maxEdge / max($w, $h);
        $nw    = max(1, (int) round($w * $scale));
        $nh    = max(1, (int) round($h * $scale));

        $src = self::load($bytes);
        $dst = imagecreatetruecolor($nw, $nh);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
        imagealphablending($dst, true);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);

        $out = self::encode($dst, 'png');
        imagedestroy($src);
        imagedestroy($dst);
        return $out;
    }

    /** 把任意受支持格式重编码为 PNG（保 alpha） */
    private static function reencodePng(string $bytes): string
    {
        $im = self::load($bytes);
        $out = self::encode($im, 'png');
        imagedestroy($im);
        return $out;
    }

    /**
     * 解析颜色为 GD 可直接用的 `[r,g,b,gdAlpha]`
     *
     * 支持：`#RGB` / `#RRGGBB` / `#RRGGBBAA` / `none` / `transparent`；
     * 非法字面量**抛异常**（qipeima 是 `hexdec('re')=0` 静默变黑，见方案 §3.4 D10）。
     *
     * @return array{0:int,1:int,2:int,3:int} r,g,b ∈ 0-255；a 为 **GD alpha**（0 不透明、127 全透明）
     * @throws \RuntimeException 颜色非法
     */
    public static function parseColor(string $spec): array
    {
        $s = strtolower(trim($spec));
        if ($s === '' || $s === 'none' || $s === 'transparent') {
            return [0, 0, 0, 127];
        }
        if ($s[0] !== '#') {
            throw new \RuntimeException("颜色必须形如 #RRGGBB / #RRGGBBAA，收到：" . $spec);
        }
        $hex = substr($s, 1);
        $len = strlen($hex);
        if (!ctype_xdigit($hex) || !in_array($len, [3, 4, 6, 8], true)) {
            throw new \RuntimeException("颜色非法（只接受 3/4/6/8 位十六进制）：" . $spec);
        }
        if ($len === 3 || $len === 4) {
            $hex = implode('', array_map(static fn($c) => $c . $c, str_split($hex)));
            $len *= 2;
        }
        $r = hexdec(substr($hex, 0, 2));
        $g = hexdec(substr($hex, 2, 2));
        $b = hexdec(substr($hex, 4, 2));
        $cssAlpha = $len === 8 ? hexdec(substr($hex, 6, 2)) : 255;   // 缺省不透明
        return [$r, $g, $b, self::cssAlphaToGd((int) $cssAlpha)];
    }

    /** CSS alpha（0-255，255=不透明）→ GD alpha（0-127，0=不透明） */
    public static function cssAlphaToGd(int $cssAlpha): int
    {
        $cssAlpha = max(0, min(255, $cssAlpha));
        return 127 - (int) round($cssAlpha / 255 * 127);
    }

    /** GD alpha（0-127）→ CSS alpha（0-255） */
    public static function gdAlphaToCss(int $gdAlpha): int
    {
        $gdAlpha = max(0, min(127, $gdAlpha));
        return (int) round((127 - $gdAlpha) / 127 * 255);
    }
}
