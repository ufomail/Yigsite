<?php
namespace base\image;

/**
 * 图片增强原子操作：**白底化**与**裁剪居中/统一尺寸**
 *
 * ## 为什么单独成类
 * `Gd` 只做"载入 / 建画布 / 编码 / 读元信息 / 解析颜色"这类底层原语，不表达业务语义；
 * `Composer` 负责"图层与版式"；本类只负责上传管道里新增的两步本地处理。
 * 三者边界清楚，才不会又长出一个 qipeima 式的 1901 行 `ImageService`。
 *
 * ## 纯函数契约（重要）
 * 所有方法**只吃字节、只吐字节**：不读写文件、不碰数据库、没有静态状态。
 * 落盘与失败回执交给 {@see UploadPipeline}（它才知道源图/派生物的存储策略）。
 *
 * ## 为什么"先白底、再裁剪"（管道顺序不可调）
 * `fit()` 的 contain 模式需要给不足目标框的部分**补边**，补边色固定为白 `#FFFFFF`。
 * 若先裁剪后白底，透明主体被补上白边后再白底化，透明区会变成"白底上的洞"；
 * 更常见的坑是补边色与白底不同（例如白底配黑边），成品出现一圈割裂的描边。
 * 故顺序固定为：抠图（透明底）→ 白底 → 裁剪 → 套版。补边色与白底同为白色，
 * 两者在视觉上连成一片，不会出现"白底 + 黑边"。
 *
 * ## Alpha 口径
 * 与 {@see Gd} 一致：GD alpha `0` = 不透明、`127` = 全透明。
 * 所有输出都是 PNG（JPEG 没有 alpha，会把透明区压成黑底）。
 */
final class Enhance
{
    /** `trim()` 默认颜色容差（RGB 与 alpha 每个通道各自比较） */
    public const TRIM_TOLERANCE = 8;

    /** contain 模式的补边色（与白底同色，避免白底 + 异色补边割裂） */
    public const PAD_COLOR = '#FFFFFF';

    /**
     * 单张图允许的最大像素数
     *
     * 纯函数没有调用方兜底，必须在载入前 fail-closed：GD 全图载入是 O(w×h) 内存，
     * 一张 3 万×3 万的图就能把 PHP 进程打爆（与 `Gd::info($maxPixels)` 的防线同一口径）。
     */
    private const MAX_PIXELS = 40000000;

    /**
     * 白底化：把图片的透明区填成指定颜色
     *
     * 实现方式是"先铺一层不透明底色，再把原图按 alpha 叠上去"：
     *   · 全透明像素 → 完全露出底色（得到纯色）；
     *   · 半透明像素 → 与底色按 alpha 混合（抠图边缘不会出现硬切的黑边）；
     *   · 不透明像素 → 原样保留。
     *
     * @param string $bytes 原始图片字节（PNG/JPEG/WebP/GIF 均可，可能含 alpha）
     * @param string $hex   6 位十六进制、**不带 `#`**（如 `FFFFFF`）；`none`/空串 = 不做处理，原样返回
     * @return string PNG 字节
     * @throws \RuntimeException 颜色非法 / 图片损坏 / 超出像素上限
     */
    public static function white(string $bytes, string $hex): string
    {
        $hex = strtoupper(trim($hex));
        if ($hex === '' || $hex === 'NONE') {
            // 管道侧已把 none 归一成"不启用"；这里再兜一次，保证直接调用也不会抛
            return $bytes;
        }
        // 白名单在这里**再校验一次**：parseOp 的忽略策略是"不让上传崩"，
        // 但直接调本类属于编程错误，应当 fail-closed 而不是静默出一张错色图。
        if (preg_match('/^[0-9A-F]{6}$/', $hex) !== 1) {
            throw new \RuntimeException('白底色必须是 6 位十六进制且不带 #（如 FFFFFF），收到：' . $hex);
        }

        $info = Gd::info($bytes, self::MAX_PIXELS);
        $src  = Gd::load($bytes);
        try {
            // `Gd::canvas()` 建的是不透明底色；末尾会把 alphablending 打开，供下面的叠图混色
            $dst = Gd::canvas($info['w'], $info['h'], '#' . $hex);
            try {
                // 1:1 用 imagecopy（不做插值）：白底化不应改变主体像素，
                // 也避免 imagecopyresampled 在边缘引入额外的半透明像素。
                imagecopy($dst, $src, 0, 0, 0, 0, $info['w'], $info['h']);
                return Gd::encode($dst, 'png');
            } finally {
                imagedestroy($dst);
            }
        } finally {
            imagedestroy($src);
        }
    }

    /**
     * 去纯色边 + 等比缩放 + 统一到目标尺寸
     *
     * 三步固定：
     *   ① {@see trim()} 找内容边界（去掉四周与四角同色的留白）；
     *   ② 按内容边界裁出来，再等比缩放到**不超过**目标框；
     *   ③ `contain` 居中补白边 / `cover` 居中裁切，输出恰为 `$w × $h` 的 PNG。
     *
     * 为什么必须先 trim：主体偏左上、四周大留白的图直接缩放，留白会跟着一起缩小，
     * 主体仍然偏，等于"统一了尺寸但没居中"。trim 后主体才是画面的全部内容。
     *
     * @param string $bytes 原始图片字节
     * @param int    $w     目标宽（1~9999）
     * @param int    $h     目标高（1~9999）
     * @param string $mode  `contain`（等比缩放后居中补边，缺省）/ `cover`（等比缩放后居中裁切）
     * @return string PNG 字节，尺寸恰为 `$w × $h`
     * @throws \RuntimeException 尺寸/模式非法 / 图片损坏 / 超出像素上限
     */
    public static function fit(string $bytes, int $w, int $h, string $mode = 'contain'): string
    {
        // 上限与 parseOp 的 `^[1-9][0-9]{1,3}x...$` 对齐：1~9999
        if ($w < 1 || $h < 1 || $w > 9999 || $h > 9999) {
            throw new \RuntimeException("目标尺寸非法：{$w}×{$h}（只接受 1~9999）");
        }
        $mode = strtolower(trim($mode));
        if (!in_array($mode, ['contain', 'cover'], true)) {
            throw new \RuntimeException("缩放模式非法：{$mode}（只接受 contain / cover）");
        }

        $info = Gd::info($bytes, self::MAX_PIXELS);
        $src  = Gd::load($bytes);
        try {
            $src = self::toTruecolor($src);   // 调色板图的 imagecolorat 返回的是**索引**，必须先转真彩色
            // ① 内容边界（容差 8；四角不同色则不裁，见 trimGd 注释）
            [$tx, $ty, $tw, $th] = self::trimGd($src, $info['w'], $info['h'], self::TRIM_TOLERANCE);

            // ② 裁出内容区。crop 用透明底 + 关闭混色做**逐像素搬运**，
            //    保证主体原有的 alpha 不被底色污染（后面 contain 才在目的画布上混白底）。
            $crop = imagecreatetruecolor($tw, $th);
            if (!$crop instanceof \GdImage) {
                throw new \RuntimeException("创建裁剪画布失败：{$tw}×{$th}，可能超出内存");
            }
            try {
                imagealphablending($crop, false);
                imagesavealpha($crop, true);
                imagefill($crop, 0, 0, imagecolorallocatealpha($crop, 0, 0, 0, 127));
                imagecopy($crop, $src, 0, 0, $tx, $ty, $tw, $th);

                // ③ 等比缩放到目标框
                $scale = $mode === 'cover'
                    ? max($w / $tw, $h / $th)      // 填满：取较大的比例，必然有溢出 → 裁
                    : min($w / $tw, $h / $th);     // 装下：取较小的比例，必然有不足 → 补
                $nw = max(1, (int) round($tw * $scale));
                $nh = max(1, (int) round($th * $scale));

                return $mode === 'cover'
                    ? self::cover($crop, $nw, $nh, $w, $h)
                    : self::contain($crop, $nw, $nh, $w, $h);
            } finally {
                imagedestroy($crop);
            }
        } finally {
            imagedestroy($src);
        }
    }

    /**
     * 求"内容边界"（去纯色留白后的 `[x, y, w, h]`）
     *
     * 判定规则（刻意保守，宁可不少裁也不误裁）：
     *   · **四角必须同色**（各通道差 ≤ `$tolerance`）才认为存在纯色边；
     *     四角不同色（照片、渐变背景、内容压到角上）一律不裁，返回整图；
     *   · 再按四角颜色逐像素找"不同色"的最小外接矩形；
     *   · 整张都是底色（找不到内容）→ 返回整图，避免产出 0×0 让后续缩放崩。
     *
     * @param string $bytes     图片字节
     * @param int    $tolerance 每通道允许的颜色差（0~255）
     * @return array{0:int,1:int,2:int,3:int} `[x, y, w, h]`
     * @throws \RuntimeException 图片损坏 / 超出像素上限
     */
    public static function trim(string $bytes, int $tolerance = self::TRIM_TOLERANCE): array
    {
        $tol  = max(0, min(255, $tolerance));
        $info = Gd::info($bytes, self::MAX_PIXELS);
        $im   = Gd::load($bytes);
        try {
            $im = self::toTruecolor($im);   // 调色板索引不是颜色值（见 toTruecolor 注释）
            return self::trimGd($im, $info['w'], $info['h'], $tol);
        } finally {
            imagedestroy($im);
        }
    }

    /**
     * 调色板图 → 真彩色图（原地转换，返回同一个对象）
     *
     * 为什么必须有：调色板 PNG/GIF 的 `imagecolorat()` 返回的是**调色板索引**（0~255），
     * 不是打包的 ARGB 颜色值；直接拿去做 `near()` 的位运算比较会得出随机结果，
     * 表现为 trim 永远判"四角不同色"而拒绝裁剪（上传的 GIF/简单 PNG 很多是调色板图）。
     * `imagepalettetotruecolor()` 会把透明索引一并转成 alpha（实测透明背景仍是 127）。
     */
    private static function toTruecolor(\GdImage $im): \GdImage
    {
        if (!imageistruecolor($im)) {
            imagepalettetotruecolor($im);
            imagealphablending($im, true);
            imagesavealpha($im, true);
        }
        return $im;
    }

    /**
     * 在已载入的 GD 图像上求内容边界（`trim()` / `fit()` 共用的内核）
     *
     * 单独抽出来是为了让 `fit()` **只载入一次**整图 —— 否则大图会被解析两遍。
     *
     * @return array{0:int,1:int,2:int,3:int}
     */
    private static function trimGd(\GdImage $im, int $w, int $h, int $tol): array
    {
        if ($w < 1 || $h < 1) {
            return [0, 0, $w, $h];
        }
        // 以左上角为底色基准；另外三角必须"同色"才承认这是纯色边
        $bg = imagecolorat($im, 0, 0);
        foreach ([[$w - 1, 0], [0, $h - 1], [$w - 1, $h - 1]] as [$x, $y]) {
            if (!self::near(imagecolorat($im, $x, $y), $bg, $tol)) {
                return [0, 0, $w, $h];
            }
        }

        $left = $w;
        $top  = $h;
        $right  = -1;
        $bottom = -1;
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                if (self::near(imagecolorat($im, $x, $y), $bg, $tol)) {
                    continue;
                }
                if ($x < $left) {
                    $left = $x;
                }
                if ($x > $right) {
                    $right = $x;
                }
                if ($y < $top) {
                    $top = $y;
                }
                if ($y > $bottom) {
                    $bottom = $y;
                }
            }
        }
        if ($right < $left || $bottom < $top) {
            return [0, 0, $w, $h];   // 整张都是底色：不裁，避免 0 尺寸
        }
        return [$left, $top, $right - $left + 1, $bottom - $top + 1];
    }

    /**
     * contain：居中贴到白色画布上（不足处补白边）
     *
     * 目的画布是**不透明白**，叠图时打开混色 —— 主体边缘的半透明像素会与白边融合，
     * 不会出现"主体边缘一圈黑/灰"的硬切。
     */
    private static function contain(\GdImage $crop, int $nw, int $nh, int $w, int $h): string
    {
        $dst = Gd::canvas($w, $h, self::PAD_COLOR);
        try {
            $ox = (int) floor(($w - $nw) / 2);
            $oy = (int) floor(($h - $nh) / 2);
            imagecopyresampled($dst, $crop, $ox, $oy, 0, 0, $nw, $nh, imagesx($crop), imagesy($crop));
            return Gd::encode($dst, 'png');
        } finally {
            imagedestroy($dst);
        }
    }

    /**
     * cover：居中裁切（缩放后超出目标框的部分从两侧等量切掉）
     *
     * 目的画布保持透明、关闭混色，按负偏移直接搬运缩放结果：
     * 越界部分由 GD 自动裁掉，源图的 alpha 原样保留（cover 不补边，没有底色可混）。
     */
    private static function cover(\GdImage $crop, int $nw, int $nh, int $w, int $h): string
    {
        $dst = Gd::canvas($w, $h, 'none');
        try {
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            $ox = (int) floor(($nw - $w) / 2);
            $oy = (int) floor(($nh - $h) / 2);
            imagecopyresampled($dst, $crop, -$ox, -$oy, 0, 0, $nw, $nh, imagesx($crop), imagesy($crop));
            return Gd::encode($dst, 'png');
        } finally {
            imagedestroy($dst);
        }
    }

    /**
     * 两个 GD 颜色值是否"同色"（RGB + alpha 每通道各自比较）
     *
     * 为什么连 alpha 一起比：透明背景的 RGB 通常是 0,0,0，若只看 RGB，
     * 纯黑主体会被误判成背景而被裁掉。alpha 不同 = 不是同一种底色。
     */
    private static function near(int $a, int $b, int $tol): bool
    {
        return abs((($a >> 16) & 0xFF) - (($b >> 16) & 0xFF)) <= $tol
            && abs((($a >> 8) & 0xFF) - (($b >> 8) & 0xFF)) <= $tol
            && abs(($a & 0xFF) - ($b & 0xFF)) <= $tol
            && abs((($a >> 24) & 0x7F) - (($b >> 24) & 0x7F)) <= $tol;
    }
}
