<?php
namespace base\image;

/**
 * 图片合成器：把「模板图层数组 + 上下文变量」渲染成一张成品图（纯 GD，无副作用）
 *
 * ## 图层模型（对 qipeima「水印函数兼职合成器」的正面替代）
 *
 * qipeima 的图层原语是 `uwater` / `pdwater` / `logowater` / `pwater`
 * （`ImageService.php:1395-1605`），三个致命缺陷：
 *   · **`$alpha` 参数收了但在函数体内从不读取** → 模板里的半透明无处可配；
 *   · `uwater` 在 `height==0` 时**偷偷把 y 再下移 (cwidth-cheight)/2**，`product_y` 变成"方框顶边"；
 *   · `pwater` 干脆丢掉宽高，只做居中贴原图。
 * 本类改为显式图层：每个属性都在代码里被真正消费，且**层数/顺序由 `z` 决定**，不写死。
 *
 * ## 支持的图层类型
 *
 * | type | 作用 | 关键属性 |
 * |---|---|---|
 * | `rect`    | 纯色/半透明矩形（色块、遮罩、分隔条） | x y w h color radius |
 * | `image`   | 贴图（背景/前景/Logo/水印都是它） | src x y w h fit alpha rotate align |
 * | `matting` | **先抠图再贴**（透明底产品图的正路） | src x y w h fit alpha engine |
 * | `text`    | 文字（标题/副标题/自由文案，支持 `{{变量}}`） | text x y w size color font align line_height stroke rotate |
 * | `qrcode`  | 二维码（本地生成） | data x y size margin fg bg alpha |
 *
 * 通用属性：`x`/`y`（左上角像素）、`w`/`h`、`alpha`（0-100 不透明度）、`rotate`（度，逆时针）、
 * `z`（渲染序，小在前）、`align`（left/center/right，按 `w` 或画布宽度对齐）。
 *
 * ## 与业务解耦
 *   数据来源一律是调用方注入的 `$context` + `{{path.to.value}}` 占位符（见 {@see TemplateRepo::render}）。
 *   本类**不认识任何业务表** —— 这正是 qipeima 的反面：它把 `cd_product.oe/product_name/vehicle_name`
 *   硬编码进渲染函数，而那三列在表里根本不存在，导致产品文字层永远是空的。
 */
final class Composer
{
    /** 支持的图层类型（也是 {@see TemplateRepo::parseLayout} 的校验白名单，唯一事实源） */
    public const LAYER_TYPES = ['rect', 'image', 'matting', 'text', 'qrcode'];

    /**
     * 渲染成品图
     *
     * @param array $tpl     模板行（含 `layout_arr`；缺省则现场解析 `layout`）
     * @param array $context 变量上下文（`{{a.b}}` 从这里取）
     * @param array $opt     canvas_w/canvas_h 覆盖画布 / engine 抠图引擎名 / transport 传输替身（单测）/
     *                       max_pixels 像素上限
     * @return array{png:string,w:int,h:int,layers:int,ms:int,skipped:array}
     * @throws \RuntimeException 画布非法 / 版式非法 / 图层渲染失败
     */
    public static function compose(array $tpl, array $context = [], array $opt = []): array
    {
        $start = microtime(true);
        $layout = $tpl['layout_arr'] ?? TemplateRepo::parseLayout((string) ($tpl['layout'] ?? ''));
        $canvas = array_merge((array) ($layout['canvas'] ?? []), []);
        $layers = (array) ($layout['layers'] ?? []);

        $w = (int) ($opt['canvas_w'] ?? $canvas['w'] ?? $tpl['width'] ?? 0);
        $h = (int) ($opt['canvas_h'] ?? $canvas['h'] ?? $tpl['height'] ?? 0);
        if ($w < 1 || $h < 1) {
            throw new \RuntimeException("画布尺寸非法：{$w}×{$h}（请在模板里填 width/height）");
        }
        $maxPixels = max(0, (int) ($opt['max_pixels'] ?? config('image.max_pixels') ?? 0));
        if ($maxPixels > 0 && $w * $h > $maxPixels) {
            throw new \RuntimeException("画布像素数超限：{$w}×{$h} > {$maxPixels}");
        }
        $bg = (string) ($opt['background'] ?? $canvas['background'] ?? $tpl['background'] ?? '');

        $im = Gd::canvas($w, $h, $bg);
        $skipped = [];
        $drawn   = 0;

        foreach ($layers as $layer) {
            $type = (string) $layer['type'];
            try {
                switch ($type) {
                    case 'rect':
                        self::drawRect($im, $layer, $context);
                        break;
                    case 'image':
                        self::drawImage($im, $layer, $context);
                        break;
                    case 'matting':
                        self::drawMatting($im, $layer, $context, $opt);
                        break;
                    case 'text':
                        self::drawText($im, $layer, $context);
                        break;
                    case 'qrcode':
                        self::drawQrCode($im, $layer, $context);
                        break;
                    default:
                        throw new \RuntimeException('未知图层类型：' . $type);
                }
                $drawn++;
            } catch (\Throwable $e) {
                // 单层失败不炸整张图：记入 skipped（调用方可据此排障/告警）。
                // 取舍说明：qipeima 是"任何一处失败 → 整页 500 且无占位图"；出图是展示链路，
                // 一层坏了丢掉那层、其余照出，比整张白屏更可接受。
                $skipped[] = ['type' => $type, 'z' => $layer['z'] ?? null, 'error' => $e->getMessage()];
            }
        }

        $png = Gd::encode($im, 'png');
        imagedestroy($im);

        return [
            'png'     => $png,
            'w'       => $w,
            'h'       => $h,
            'layers'  => $drawn,
            'ms'      => (int) round((microtime(true) - $start) * 1000),
            'skipped' => $skipped,
        ];
    }

    /** 按模板 code 渲染（模板不存在/停用/版式非法都抛异常） */
    public static function composeByCode(string $code, array $context = [], array $opt = []): array
    {
        return self::compose(TemplateRepo::get($code), $context, $opt);
    }

    /**
     * 成品图的内容寻址相对路径：`<out_dir>/compose/<模板code>/<h0>/<h1>/<md5>.png`
     *
     * 路径里带**模板 code**（而不是只按内容哈希）：同一张图用不同模板渲染会得到不同 hash，
     * 本来就不会撞；带上 code 是为了让运维在目录里一眼看出"这批图是哪个模板出的"。
     */
    public static function relPath(string $code, string $hash): string
    {
        $dir  = trim((string) (config('image.out_dir') ?: 'public/uploads/image'), '/\\');
        $safe = preg_replace('/[^0-9A-Za-z_-]+/', '_', $code) ?: 'template';
        return $dir . '/compose/' . $safe . '/' . substr($hash, 0, 1) . '/' . substr($hash, 1, 1) . '/' . $hash . '.png';
    }

    // ───────────────────────── 图层渲染器 ─────────────────────────

    /** 矩形（可带圆角与半透明） */
    private static function drawRect(\GdImage $im, array $L, array $ctx): void
    {
        [$w, $h] = self::canvasSize($im);
        [$x, $y] = self::pos($L, $w, $h);
        $lw = (int) ($L['w'] ?? 0);
        $lh = (int) ($L['h'] ?? 0);
        if ($lw <= 0 || $lh <= 0) {
            throw new \RuntimeException('rect 图层必须给 w 与 h');
        }
        [$r, $g, $b, $a] = Gd::parseColor(TemplateRepo::render((string) ($L['color'] ?? '#000000'), $ctx));
        $a   = self::mergeAlpha($a, (int) ($L['alpha'] ?? 100));
        $col = imagecolorallocatealpha($im, $r, $g, $b, $a);
        $radius = max(0, (int) ($L['radius'] ?? 0));

        // 先把矩形画到独立图层（保留 alpha），再整体贴回 —— 直接画到已开启 alphablending 的画布上会混色
        $tmp = imagecreatetruecolor($lw, $lh);
        imagealphablending($tmp, false);
        imagesavealpha($tmp, true);
        imagefill($tmp, 0, 0, imagecolorallocatealpha($tmp, 0, 0, 0, 127));
        imagealphablending($tmp, true);
        if ($radius > 0) {
            self::roundedRect($tmp, 0, 0, $lw - 1, $lh - 1, $radius, $col);
        } else {
            imagefilledrectangle($tmp, 0, 0, $lw - 1, $lh - 1, $col);
        }
        self::paste($im, $tmp, $x, $y, $lw, $lh, (int) ($L['rotate'] ?? 0));
        imagedestroy($tmp);
    }

    /** 贴图（背景 / 前景 / Logo / 水印统一走这里） */
    private static function drawImage(\GdImage $im, array $L, array $ctx): void
    {
        $src = self::loadSource($L, $ctx);
        [$w, $h] = self::canvasSize($im);
        [$x, $y] = self::pos($L, $w, $h);
        self::pasteWithFit($im, $src, $L, $x, $y, $w, $h);
        imagedestroy($src);
    }

    /** 先抠图再贴（自动去背景的正路） */
    private static function drawMatting(\GdImage $im, array $L, array $ctx, array $opt): void
    {
        $bytes = self::sourceBytes($L, $ctx);
        $res   = Matting::runBytes($bytes, [
            'engine'    => $L['engine'] ?? ($opt['engine'] ?? 'default'),
            'transport' => $opt['transport'] ?? null,
            'force'     => !empty($L['force']),
        ]);
        $src = Gd::load((string) file_get_contents($res['path']));
        [$w, $h] = self::canvasSize($im);
        [$x, $y] = self::pos($L, $w, $h);
        self::pasteWithFit($im, $src, $L, $x, $y, $w, $h);
        imagedestroy($src);
    }

    /** 文字（真按字宽换行 + 基线对齐 + 可选描边） */
    private static function drawText(\GdImage $im, array $L, array $ctx): void
    {
        $text = TemplateRepo::render((string) ($L['text'] ?? ''), $ctx);
        if (trim($text) === '') {
            return;   // 文本为空是常态（可选字段没值），不算失败
        }
        [$cw, $ch] = self::canvasSize($im);
        // ⚠️ 文字层**不能**在这里消费 align：align 对文字是"行在盒子里怎么对齐"，
        // 由下面每行的 $lx 计算负责。若这里也按 align 挪一次 x，就会**二次居中**、
        // 整块文字右移溢出画布（2026-10-05 实测：x=40/w=520/align=center 的段落被推到 x≈300）。
        [$x, $y]   = self::pos($L, $cw, $ch, false);

        $size   = max(6, min(400, (int) ($L['size'] ?? 24)));
        $font   = TemplateRepo::fontPath((string) ($L['font'] ?? '') ?: TemplateRepo::defaultFont());
        $color  = TemplateRepo::render((string) ($L['color'] ?? '#000000'), $ctx);
        [$r, $g, $b, $a] = Gd::parseColor($color);
        $a      = self::mergeAlpha($a, (int) ($L['alpha'] ?? 100));
        $col    = imagecolorallocatealpha($im, $r, $g, $b, $a);

        // 盒子宽度：显式 w 优先，否则用画布宽减去左右边距
        $boxW = (int) ($L['w'] ?? 0);
        if ($boxW <= 0) {
            $boxW = max(1, $cw - 2 * max(0, $x));
        }
        $lineH  = (int) round($size * (float) ($L['line_height'] ?? 1.4));
        $align  = strtolower((string) ($L['align'] ?? 'left'));
        $wrap   = $L['wrap'] ?? true;

        $lines = $wrap ? self::wrap($text, $font, $size, $boxW) : explode("\n", $text);

        // 基线：y 视为文本块顶边 → 首行基线 = y + 上升高度
        $bbox   = imagettfbbox($size, 0, $font, 'Mg');
        $ascent = abs((int) ($bbox[7] ?? 0));
        $baseline = $y + $ascent;

        $strokeW = max(0, (int) ($L['stroke_width'] ?? 0));
        $strokeCol = null;
        if ($strokeW > 0) {
            [$sr, $sg, $sb, $sa] = Gd::parseColor((string) ($L['stroke_color'] ?? '#ffffff'));
            $strokeCol = imagecolorallocatealpha($im, $sr, $sg, $sb, self::mergeAlpha($sa, (int) ($L['alpha'] ?? 100)));
        }

        foreach ($lines as $i => $line) {
            $lw  = self::textWidth($font, $size, $line);
            $lx  = match ($align) {
                'center' => $x + (int) round(($boxW - $lw) / 2),
                'right'  => $x + $boxW - $lw,
                default  => $x,
            };
            $ly = $baseline + $i * $lineH;

            if ($strokeCol !== null) {
                for ($dx = -$strokeW; $dx <= $strokeW; $dx++) {
                    for ($dy = -$strokeW; $dy <= $strokeW; $dy++) {
                        if ($dx === 0 && $dy === 0) {
                            continue;
                        }
                        imagettftext($im, $size, 0, $lx + $dx, $ly + $dy, $strokeCol, $font, $line);
                    }
                }
            }
            imagettftext($im, $size, 0, $lx, $ly, $col, $font, $line);
        }
    }

    /** 二维码 */
    private static function drawQrCode(\GdImage $im, array $L, array $ctx): void
    {
        $data = TemplateRepo::render((string) ($L['data'] ?? ''), $ctx);
        $size = max(16, min(2000, (int) ($L['size'] ?? 200)));
        $png  = QrCode::png($data, [
            'size'   => $size,
            'margin' => (int) ($L['margin'] ?? 8),
            'fg'     => (string) ($L['fg'] ?? '#000000'),
            'bg'     => (string) ($L['bg'] ?? '#ffffff'),
            'level'  => (string) ($L['level'] ?? 'm'),
        ]);
        $src = Gd::load($png);
        [$cw, $ch] = self::canvasSize($im);
        [$x, $y]   = self::pos($L, $cw, $ch);
        // 二维码默认按给定边长贴，不参与 fit 语义
        $L['w'] = $L['w'] ?? $size;
        $L['h'] = $L['h'] ?? $size;
        $L['fit'] = $L['fit'] ?? 'stretch';
        self::pasteWithFit($im, $src, $L, $x, $y, $cw, $ch);
        imagedestroy($src);
    }

    // ───────────────────────── 贴图原语 ─────────────────────────

    /**
     * 按 `fit` 语义把源图贴到画布（**alpha 与 rotate 都真正生效**）
     *
     * fit：`contain` 等比缩放到框内（默认）/ `cover` 等比铺满并居中裁 / `stretch` 拉伸 / `none` 原尺寸
     */
    private static function pasteWithFit(\GdImage $im, \GdImage $src, array $L, int $x, int $y, int $cw, int $ch): void
    {
        $sw = imagesx($src);
        $sh = imagesy($src);
        $fit = strtolower((string) ($L['fit'] ?? 'contain'));

        $bw = (int) ($L['w'] ?? 0);
        $bh = (int) ($L['h'] ?? 0);
        // 未给宽高 → 原尺寸（给了一个维度则等比推另一个）
        if ($bw <= 0 && $bh <= 0) {
            $bw = $sw;
            $bh = $sh;
        } elseif ($bw <= 0) {
            $bw = (int) round($sw * $bh / $sh);
        } elseif ($bh <= 0) {
            $bh = (int) round($sh * $bw / $sw);
        }

        [$dx, $dy, $dw, $dh, $sx, $sy, $sW, $sH] = match ($fit) {
            'stretch' => [0, 0, $bw, $bh, 0, 0, $sw, $sh],
            'none'    => [0, 0, $sw, $sh, 0, 0, $sw, $sh],
            'cover'   => self::fitCover($sw, $sh, $bw, $bh),
            default   => self::fitContain($sw, $sh, $bw, $bh),
        };

        $layerW = $fit === 'none' ? $sw : $bw;
        $layerH = $fit === 'none' ? $sh : $bh;

        $tmp = imagecreatetruecolor($layerW, $layerH);
        imagealphablending($tmp, false);
        imagesavealpha($tmp, true);
        imagefill($tmp, 0, 0, imagecolorallocatealpha($tmp, 0, 0, 0, 127));
        imagealphablending($tmp, true);
        imagecopyresampled($tmp, $src, $dx, $dy, $sx, $sy, $dw, $dh, $sW, $sH);

        self::paste($im, $tmp, $x, $y, $layerW, $layerH, (int) ($L['rotate'] ?? 0), (int) ($L['alpha'] ?? 100));
        imagedestroy($tmp);
    }

    /** contain：等比放进框内并居中 */
    private static function fitContain(int $sw, int $sh, int $bw, int $bh): array
    {
        $scale = min($bw / $sw, $bh / $sh);
        $dw = max(1, (int) round($sw * $scale));
        $dh = max(1, (int) round($sh * $scale));
        return [(int) round(($bw - $dw) / 2), (int) round(($bh - $dh) / 2), $dw, $dh, 0, 0, $sw, $sh];
    }

    /** cover：等比铺满并居中裁 */
    private static function fitCover(int $sw, int $sh, int $bw, int $bh): array
    {
        $scale = max($bw / $sw, $bh / $sh);
        // 源图上裁出的区域
        $cropW = max(1, (int) round($bw / $scale));
        $cropH = max(1, (int) round($bh / $scale));
        $sx = max(0, (int) round(($sw - $cropW) / 2));
        $sy = max(0, (int) round(($sh - $cropH) / 2));
        return [0, 0, $bw, $bh, $sx, $sy, min($cropW, $sw), min($cropH, $sh)];
    }

    /** 把图层贴到画布（alpha 真正生效 + 可选旋转） */
    private static function paste(\GdImage $im, \GdImage $tmp, int $x, int $y, int $w, int $h, int $rotate = 0, int $alpha = 100): void
    {
        if ($rotate !== 0) {
            $bg = imagecolorallocatealpha($tmp, 0, 0, 0, 127);
            $rotated = imagerotate($tmp, (float) $rotate, $bg);
            if ($rotated instanceof \GdImage) {
                // 旋转后尺寸变了：中心保持不变，重算左上角
                $rw = imagesx($rotated);
                $rh = imagesy($rotated);
                $x -= (int) round(($rw - $w) / 2);
                $y -= (int) round(($rh - $h) / 2);
                $tmp = $rotated;
                $w = $rw;
                $h = $rh;
            }
        }
        if ($alpha < 100) {
            self::applyAlpha($tmp, $alpha);
        }
        imagecopy($im, $tmp, $x, $y, 0, 0, $w, $h);
    }

    /** 按百分比缩放整层的 alpha（0-100） */
    private static function applyAlpha(\GdImage $im, int $percent): void
    {
        $percent = max(0, min(100, $percent));
        $w = imagesx($im);
        $h = imagesy($im);
        imagealphablending($im, false);
        imagesavealpha($im, true);
        for ($py = 0; $py < $h; $py++) {
            for ($px = 0; $px < $w; $px++) {
                $rgba = imagecolorat($im, $px, $py);
                $a = ($rgba >> 24) & 0x7F;
                // 越透明越"透"：新 alpha = 127 - (127-旧a) * percent
                $na = 127 - (int) round((127 - $a) * $percent / 100);
                imagesetpixel($im, $px, $py, ($na << 24) | ($rgba & 0xFFFFFF));
            }
        }
        imagealphablending($im, true);
    }

    /** 圆角矩形（先画填充再挖四角） */
    private static function roundedRect(\GdImage $im, int $x1, int $y1, int $x2, int $y2, int $r, int $col): void
    {
        $r = min($r, (int) floor(min($x2 - $x1, $y2 - $y1) / 2));
        imagefilledrectangle($im, $x1 + $r, $y1, $x2 - $r, $y2, $col);
        imagefilledrectangle($im, $x1, $y1 + $r, $x2, $y2 - $r, $col);
        foreach ([[$x1 + $r, $y1 + $r], [$x2 - $r, $y1 + $r], [$x1 + $r, $y2 - $r], [$x2 - $r, $y2 - $r]] as [$cx, $cy]) {
            imagefilledellipse($im, $cx, $cy, $r * 2, $r * 2, $col);
        }
    }

    // ───────────────────────── 几何与文本工具 ─────────────────────────

    /**
     * 图层左上角坐标
     *
     * @param bool $useAlign 是否消费 `align`。**文字层必须传 false**（align 归行内对齐用，见 drawText）
     */
    private static function pos(array $L, int $cw, int $ch, bool $useAlign = true): array
    {
        $x = (int) ($L['x'] ?? 0);
        $y = (int) ($L['y'] ?? 0);
        $align = $useAlign ? strtolower((string) ($L['align'] ?? '')) : '';
        if ($align === '') {
            return [$x, $y];
        }
        $boxW = (int) ($L['w'] ?? 0) ?: $cw;
        $lw   = (int) ($L['w'] ?? 0);
        $x = match ($align) {
            'center' => (int) round(($cw - ($lw ?: $boxW)) / 2) + $x,
            'right'  => $cw - ($lw ?: $boxW) - abs($x),
            default  => $x,
        };
        return [$x, $y];
    }

    private static function canvasSize(\GdImage $im): array
    {
        return [imagesx($im), imagesy($im)];
    }

    /** 图层 alpha（0-100）与颜色自带 alpha 合并：都往"更透明"取 */
    private static function mergeAlpha(int $gdAlpha, int $percent): int
    {
        $percent = max(0, min(100, $percent));
        return 127 - (int) round((127 - $gdAlpha) * $percent / 100);
    }

    /** 文本像素宽（用真实字体度量，不按字符数猜） */
    private static function textWidth(string $font, int $size, string $text): int
    {
        if ($text === '') {
            return 0;
        }
        $bbox = imagettfbbox($size, 0, $font, $text);
        return abs((int) $bbox[2] - (int) $bbox[0]);
    }

    /**
     * 按**真实字宽**换行（qipeima 是按"等字数"硬切，中英混排必溢出，见 `ImageService.php:621-635`）
     *
     * 算法：贪心逐字符累加、每加一个就量一次宽度；超宽则断开。
     * 文本超长（>4000 字符）直接拒绝，避免 O(n²) 度量把请求拖死。
     *
     * @return string[] 行数组
     */
    public static function wrap(string $text, string $font, int $size, int $boxW): array
    {
        if (mb_strlen($text) > 4000) {
            throw new \RuntimeException('文本过长（>4000 字符），请拆分后再渲染');
        }
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $para) {
            if ($para === '') {
                $out[] = '';
                continue;
            }
            $line = '';
            $len  = mb_strlen($para, 'UTF-8');
            for ($i = 0; $i < $len; $i++) {
                $ch  = mb_substr($para, $i, 1, 'UTF-8');
                $try = $line . $ch;
                if ($line !== '' && self::textWidth($font, $size, $try) > $boxW) {
                    // 断行时裁掉行尾空白：否则空格会占掉盒子宽度，把下一行整体右推
                    $out[] = rtrim($line);
                    $line  = ltrim($ch);   // 新行不以空白开头
                } else {
                    $line = $try;
                }
            }
            $out[] = rtrim($line);
        }
        return $out;
    }

    /** 从图层声明解析出源图二进制（`src` 支持 变量占位符 / 站内相对路径 / 绝对路径 / http(s) URL） */
    private static function sourceBytes(array $L, array $ctx): string
    {
        $src = trim(TemplateRepo::render((string) ($L['src'] ?? ''), $ctx));
        if ($src === '') {
            throw new \RuntimeException('图层缺少可用的 src（占位符没解析出值？）');
        }
        if (preg_match('#^https?://#i', $src) === 1) {
            return HttpEngine::fetch($src);
        }
        $abs = LocalEngine::abs($src);
        if (!is_file($abs)) {
            throw new \RuntimeException('源图文件不存在：' . $abs);
        }
        return (string) file_get_contents($abs);
    }

    /** 源图 → GD 图像 */
    private static function loadSource(array $L, array $ctx): \GdImage
    {
        return Gd::load(self::sourceBytes($L, $ctx));
    }
}
