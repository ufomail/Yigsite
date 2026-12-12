<?php
/**
 * 二维码服务（两套契约并存，2026-11-20 合并）
 * ============================================================================
 * ## 契约 A：type32 `qrcode` 动作的服务端实现（2026-11-14 新增）
 *
 * 标签码 / 分享链接码 / 设备码是高频需求，此前只能靠前端 JS 或第三方接口生成。
 * `render()` 用 `bacon/bacon-qr-code` 出码，返回 **dataUrl**（不落盘、不占存储），
 * 前端可直接 `<img src>` 或打进打印件。
 *
 * 契约：`render(string $content, array $opt)` → [
 *   format  => 'png'|'svg',
 *   dataUrl => 'data:image/...;base64,...',
 *   content => 原文,
 *   modules => 二维码矩阵边长（模块数）,
 *   pixels  => PNG 实际像素（SVG 无此键，按 size 缩放）
 * ]
 *   · 内容为空 / 超长（>1000 字符）→ InvalidArgumentException（可读中文）
 *   · PNG 需要 GD；无 GD 时抛 RuntimeException，调用方应引导用 format=svg
 *
 * ## 契约 B：通用服务层（base64 / dataURI / 落盘 URL / 下载 / 批量 / 中心 logo）
 *
 *   `base\image\QrCode` 是**渲染层**（纯函数，只把内容编成 PNG 二进制）；
 *   本类在渲染结果之上给出交付形态，并做中心 logo 图层加工。
 *   默认落 `public/uploads/<subdir>/`（该目录已被 `.gitignore` 忽略且带 `.htaccess` 执行防护）。
 *
 * ⚠ **2026-11-20 修复真回归**：2026-11-14 的 type32 批次把本类**整体替换**成只有 `render()`，
 *    删掉了 `makeBase64/makeDataUri/save/makeBatch/saveBatch/qrUrl/download` 七个方法，
 *    但各后台登录页（`app/{应用}/controller/Login.php` 的扫码分支）与
 *    `extend/data/service/MaterialTestService.php` 仍在调用 `makeDataUri()/save()`
 *    ⇒ 一进该分支就是 `Call to undefined method` → HTTP 500。
 *    此处从 6c6567bf 取回旧实现合并：旧 `render()` 更名 `renderPng()`（返回 PNG 二进制、
 *    支持 logo 叠加），与新 `render()`（返回结构数组、支持 SVG）并存，两套契约互不覆盖。
 *
 * 落点依据：易错点知识库 §19「公共能力落 extend/，禁落 app/sys/」。
 *
 * 作者 guangtui
 */

namespace base;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use base\image\Gd;
use base\image\QrCode;

final class QrCodeService
{
    /** 纠错级白名单（契约 A） */
    private const ECC_LEVELS = ['L', 'M', 'Q', 'H'];

    /** 参与落盘缓存键与渲染的选项键（契约 B） */
    private const RENDER_KEYS = ['size', 'margin', 'fg', 'bg', 'level'];

    /** 落盘子目录允许的字符：字母数字与 - _ /（拒绝 ..、冒号、空字节） */
    private const SUBDIR_PATTERN = '#^[A-Za-z0-9_\-/]+$#';

    /**
     * 生成二维码（契约 A：返回结构数组，供 API 直接回给前端）
     *
     * @param string $content 二维码内容（URL/文本/JSON 均可）
     * @param array{size?:int,margin?:int,ecc?:string,format?:string} $opt
     * @return array{format:string,dataUrl:string,content:string,modules:int,pixels?:int}
     */
    public static function render(string $content, array $opt = []): array
    {
        $content = trim($content);
        if ($content === '') {
            throw new \InvalidArgumentException('二维码内容不能为空');
        }
        if (mb_strlen($content) > 1000) {
            throw new \InvalidArgumentException('二维码内容过长（上限 1000 字符）');
        }

        $size   = max(64, min(2048, (int) ($opt['size'] ?? 300)));
        $margin = max(0, min(16, (int) ($opt['margin'] ?? 4)));
        $ecc    = strtoupper((string) ($opt['ecc'] ?? 'M'));
        if (!in_array($ecc, self::ECC_LEVELS, true)) {
            $ecc = 'M';
        }
        $format = strtolower((string) ($opt['format'] ?? 'png'));
        if (!in_array($format, ['png', 'svg'], true)) {
            $format = 'png';
        }

        $level  = $ecc === 'L' ? ErrorCorrectionLevel::L()
            : ($ecc === 'Q' ? ErrorCorrectionLevel::Q()
            : ($ecc === 'H' ? ErrorCorrectionLevel::H() : ErrorCorrectionLevel::M()));
        // 不写 ECI 前缀：中文按 UTF-8 字节编码，主流扫码器可直接解出
        $matrix = Encoder::encode($content, $level, 'UTF-8', null, false)->getMatrix();
        $width  = $matrix->getWidth();
        $height = $matrix->getHeight();
        $total  = $width + $margin * 2;

        if ($format === 'svg') {
            $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $total . ' ' . $total . '"'
                . ' width="' . $size . '" height="' . $size . '" shape-rendering="crispEdges">'
                . '<rect width="100%" height="100%" fill="#ffffff"/>';
            for ($y = 0; $y < $height; $y++) {
                for ($x = 0; $x < $width; $x++) {
                    if ($matrix->get($x, $y) === 1) {
                        $svg .= '<rect x="' . ($x + $margin) . '" y="' . ($y + $margin) . '" width="1" height="1" fill="#000000"/>';
                    }
                }
            }
            $svg .= '</svg>';
            return [
                'format'  => 'svg',
                'dataUrl' => 'data:image/svg+xml;base64,' . base64_encode($svg),
                'content' => $content,
                'modules' => $width,
            ];
        }

        if (!function_exists('imagecreatetruecolor')) {
            throw new \RuntimeException('服务器未启用 GD，无法生成 PNG（可改用 format=svg）');
        }

        $scale = max(1, (int) floor($size / $total));
        $px    = $total * $scale;
        $img   = imagecreatetruecolor($px, $px);
        $white = imagecolorallocate($img, 255, 255, 255);
        $black = imagecolorallocate($img, 0, 0, 0);
        imagefilledrectangle($img, 0, 0, $px - 1, $px - 1, $white);
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                if ($matrix->get($x, $y) === 1) {
                    $left = ($x + $margin) * $scale;
                    $top  = ($y + $margin) * $scale;
                    imagefilledrectangle($img, $left, $top, $left + $scale - 1, $top + $scale - 1, $black);
                }
            }
        }
        ob_start();
        imagepng($img);
        $binary = (string) ob_get_clean();
        imagedestroy($img);

        return [
            'format'  => 'png',
            'dataUrl' => 'data:image/png;base64,' . base64_encode($binary),
            'content' => $content,
            'modules' => $width,
            'pixels'  => $px,
        ];
    }

    /**
     * 二维码 PNG 的 base64（不含 data: 前缀）
     *
     * @param string $data 内容（URL / 文本，UTF-8）
     * @param array  $opt  渲染键 size/margin/fg/bg/level + 服务键 logo/logo_size/subdir/root
     * @throws \RuntimeException 内容为空 / 库不可用 / 生成失败
     */
    public static function makeBase64(string $data, array $opt = []): string
    {
        return base64_encode(self::renderPng($data, $opt));
    }

    /**
     * 可直接塞进 `<img src>` 的 data URI
     *
     * @throws \RuntimeException 内容为空 / 库不可用 / 生成失败
     */
    public static function makeDataUri(string $data, array $opt = []): string
    {
        return 'data:image/png;base64,' . self::makeBase64($data, $opt);
    }

    /**
     * 落盘并返回可直接访问的静态 URL（同内容 + 同参数 + 同 logo → 复用，幂等）
     *
     * @param string $data 内容
     * @param array  $opt  渲染键 + `logo`/`logo_size` + `subdir`（落盘子目录，默认 qrcode）
     *                     + `root`（落盘根覆盖，默认 public_path('uploads')；仅供测试隔离）
     * @return string `/uploads/<subdir>/<sha1>.png`；`root` 覆盖到 public 之外时返回 `/<subdir>/<name>`
     * @throws \RuntimeException 内容为空 / 目录非法 / 落盘失败
     */
    public static function save(string $data, array $opt = []): string
    {
        $subdir = self::safeSubdir((string) ($opt['subdir'] ?? 'qrcode'));
        $root   = rtrim((string) ($opt['root'] ?? public_path('uploads')), '/\\');
        $name   = self::cacheName($data, $opt) . '.png';
        $abs    = $root . DIRECTORY_SEPARATOR . $subdir . DIRECTORY_SEPARATOR . $name;

        // 幂等：命中即复用，不重写（同内容 + 同参数 + 同 logo 才会算出同一个名字）
        if (is_file($abs)) {
            return self::urlFor($root, $subdir, $name);
        }
        $dir = $root . DIRECTORY_SEPARATOR . $subdir;
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException("二维码落盘失败：目录创建不了 {$dir}（检查落盘根的可写权限）");
        }
        if (@file_put_contents($abs, self::renderPng($data, $opt)) === false) {
            throw new \RuntimeException("二维码落盘失败：写入不了 {$abs}（检查落盘根的可写权限）");
        }
        return self::urlFor($root, $subdir, $name);
    }

    /**
     * 相对 public 的访问 URL；root 被覆盖到 public 之外（测试场景）时退回 `/<subdir>/<name>`
     */
    private static function urlFor(string $root, string $subdir, string $name): string
    {
        // 先归一化分隔符再比前缀：public_path() 在 Windows 下给的是 `\`
        $norm = static fn (string $p): string => rtrim(str_replace('\\', '/', $p), '/');
        $pub  = $norm(public_path());
        $root = $norm($root);
        // 必须带目录边界比（只 str_starts_with 会让 `<root>/publicX` 误判成 public 之下）
        if ($root === $pub || str_starts_with($root, $pub . '/')) {
            $rel = ltrim(substr($root, strlen($pub)), '/');
            return '/' . ($rel === '' ? '' : $rel . '/') . $subdir . '/' . $name;
        }
        return '/' . $subdir . '/' . $name;
    }

    /**
     * 落盘目录白名单：拒 `..` / 绝对路径 / 盘符 / 空字节 / 白名单外字符（防路径穿越）
     *
     * @throws \RuntimeException
     */
    private static function safeSubdir(string $subdir): string
    {
        $subdir = trim($subdir, "/\\");
        if ($subdir === '' || str_contains($subdir, '..') || str_contains($subdir, "\0")) {
            throw new \RuntimeException("二维码落盘目录非法：{$subdir}（只允许落盘根下的相对子目录，不得含 .. 或空字节）");
        }
        if (preg_match('#^[A-Za-z]:#', $subdir) || !preg_match(self::SUBDIR_PATTERN, $subdir)) {
            throw new \RuntimeException("二维码落盘目录非法：{$subdir}（只允许字母数字与 - _ /）");
        }
        return $subdir;
    }

    /**
     * 落盘缓存名：内容 + 渲染参数 + logo 字节 + logo 比例，任一变化即换文件
     */
    private static function cacheName(string $data, array $opt): string
    {
        return sha1(
            $data
            . '|' . json_encode(self::renderOpt($opt), JSON_UNESCAPED_UNICODE)
            . '|' . sha1(self::logoBytes($opt))
            . '|' . (string) (float) ($opt['logo_size'] ?? 0.2)
        );
    }

    /**
     * 渲染 PNG 二进制（+ 可选 logo 叠加）并自校验（契约 B）
     *
     * 与 `render()`（契约 A）的区别：本方法返回**裸 PNG 字节**、支持 logo 叠加，
     * 但只出 PNG；`render()` 返回结构数组、可选 SVG、不支持 logo。
     *
     * @throws \RuntimeException
     */
    private static function renderPng(string $data, array $opt): string
    {
        $png  = QrCode::png($data, self::renderOpt($opt));
        $logo = self::logoBytes($opt);
        if ($logo !== '') {
            $png = self::overlayLogo($png, $logo, (float) ($opt['logo_size'] ?? 0.2));
        }
        // 自校验：坏字节绝不外泄（与 QrCode::png 同口径）
        Gd::info($png);
        return $png;
    }

    /** 只把渲染键交给 QrCode::png（服务键 logo/subdir/root 它不认，留着会进缓存键） */
    private static function renderOpt(array $opt): array
    {
        return array_intersect_key($opt, array_flip(self::RENDER_KEYS));
    }

    /**
     * 取 logo 字节：可读文件路径 → 读字节；否则原样当字节（含"路径不存在"，交给 isImage 挡）
     */
    private static function logoBytes(array $opt): string
    {
        $logo = $opt['logo'] ?? '';
        if (!is_string($logo) || $logo === '') {
            return '';
        }
        return is_file($logo) ? (string) @file_get_contents($logo) : $logo;
    }

    /**
     * 居中叠加 logo：缩放至二维码边长的比例（默认 20%）、白底留边遮住下方模块
     *
     * **非图片字节直接返回原图**（logo 属装饰，不该让整张码失败）。
     */
    private static function overlayLogo(string $png, string $logoBytes, float $ratio): string
    {
        if (!Gd::isImage($logoBytes)) {
            return $png;
        }
        $base = Gd::load($png);
        $logo = Gd::load($logoBytes);
        $w = imagesx($base);
        $h = imagesy($base);
        // 比例钳制 [0.05, 0.4]：过大必盖掉纠错模块，过小看不清
        $ratio = max(0.05, min(0.4, $ratio));
        $side  = max(8, (int) round(min($w, $h) * $ratio));
        $pad   = max(2, (int) round($side * 0.12));
        $block = $side + $pad * 2;
        $x = (int) (($w - $block) / 2);
        $y = (int) (($h - $block) / 2);

        // 白底垫层（QR 本身不透明，铺白块即可遮住下方模块）
        $white = imagecolorallocate($base, 255, 255, 255);
        imagefilledrectangle($base, $x, $y, $x + $block - 1, $y + $block - 1, $white);
        imagecopyresampled(
            $base, $logo,
            $x + $pad, $y + $pad, 0, 0,
            $side, $side, imagesx($logo), imagesy($logo)
        );
        $out = Gd::encode($base, 'png');
        imagedestroy($logo);
        imagedestroy($base);
        return $out;
    }

    /**
     * 批量出 base64 + dataURI（下标与入参对齐）
     *
     * @param array $items 内容列表
     * @param array $opt   与单个方法同一套选项，对整批生效
     * @return array<int, array{data: string, data_uri: string}>
     * @throws \RuntimeException 任一项内容为空即整批失败（不留半截产物）
     */
    public static function makeBatch(array $items, array $opt = []): array
    {
        $out = [];
        foreach (array_values($items) as $i => $item) {
            $text     = (string) $item;
            $out[$i]  = [
                'data'     => self::makeBase64($text, $opt),
                'data_uri' => self::makeDataUri($text, $opt),
            ];
        }
        return $out;
    }

    /**
     * 批量落盘，返回与入参下标对齐的 URL 列表
     *
     * @return array<int, string>
     * @throws \RuntimeException
     */
    public static function saveBatch(array $items, array $opt = []): array
    {
        $out = [];
        foreach (array_values($items) as $i => $item) {
            $out[$i] = self::save((string) $item, $opt);
        }
        return $out;
    }

    /**
     * 「给某个地址生成二维码」的语义糖 —— 等价 save()
     *
     * @throws \RuntimeException
     */
    public static function qrUrl(string $url, array $opt = []): string
    {
        return self::save($url, $opt);
    }

    /**
     * 直接把 PNG 作为下载响应吐给浏览器并终止脚本
     *
     * ⚠ 会 `exit`：调用后本请求不再返回任何 JSON，故 **不要在 type19/type16 的服务方法里调**
     * （那两者的模板在服务返回后还要 `return json(...)`）。留给真正需要直接下载的 HTTP 出口用。
     *
     * @param string $data     内容
     * @param string $filename 下载文件名（**不得含路径分隔符**）
     * @throws \RuntimeException 内容为空 / 文件名非法 / 生成失败
     */
    public static function download(string $data, string $filename = 'qrcode.png', array $opt = []): void
    {
        if ($filename === '' || preg_match('#[/\\\\]#', $filename) || str_contains($filename, '..')) {
            throw new \RuntimeException("下载文件名非法：{$filename}（不得含路径分隔符或 ..）");
        }
        $png = self::renderPng($data, $opt);
        header('Content-Type: image/png');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($png));
        echo $png;
        exit;
    }
}
