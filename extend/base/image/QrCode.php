<?php
namespace base\image;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Renderer\Color\Rgb;
use BaconQrCode\Renderer\GDLibRenderer;
use BaconQrCode\Renderer\RendererStyle\Fill;
use BaconQrCode\Writer;

/**
 * 二维码渲染（本地生成，PNG 二进制）
 *
 * ## 为什么本地生成
 *   ① 作品图是**批量出图**的热路径，每张都发一次外网请求会引入额外故障点与配额；
 *   ② 与 {@see Composer} 的图层渲染同进程完成，不必落临时文件再读回。
 *
 * ## 为什么直接用 `bacon/bacon-qr-code` 而不是 `endroid/qr-code`
 *   实测 `endroid/qr-code` 5.0.0 / 5.1.0 在 **PHP 8.4** 下加载即触发
 *   `Implicitly marking parameter $logo as nullable is deprecated` —— 而本项目的错误处理器
 *   把 E_DEPRECATED 升级为 `ErrorException`（`app/sys/...` 的全局错误钩子），于是**一调用就 500**。
 *   endroid 只是 bacon 的一层包装，直接用底层既躲开这个坑，又少一层依赖、PHP 下限仍留在 ^8.1。
 *   依赖：`bacon/bacon-qr-code ^3.0`（BSD-2，纯 GD，无外部服务）。
 *
 * ## 与 qipeima 的对照
 *   qipeima 的二维码是**整段被注释**的死代码（`ImageService.php:954-980`），
 *   而 `cd_image_config` 里 `qrcode_width/x/y` 三列照旧存在、后台照样能配——典型的"配了不生效"。
 *   本类让"模板里的二维码图层"真的有实现，并且**可单测**。
 */
final class QrCode
{
    /**
     * 生成二维码 PNG
     *
     * @param string $data 内容（URL / 文本，UTF-8；`{{占位符}}` 由调用方先替换）
     * @param array  $opt  size 像素边长 / margin 静区模块数 / fg 前景色 / bg 背景色 / level 纠错档(l|m|q|h)
     * @return string PNG 二进制
     * @throws \RuntimeException 内容为空 / 库不可用 / 生成失败
     */
    public static function png(string $data, array $opt = []): string
    {
        if (trim($data) === '') {
            throw new \RuntimeException('二维码内容为空（模板里的 data 占位符没解析出值？）');
        }
        if (!class_exists(Writer::class)) {
            throw new \RuntimeException('缺少二维码库：请执行 composer require bacon/bacon-qr-code:^3.0');
        }
        $size   = max(16, min(2000, (int) ($opt['size'] ?? 200)));
        $margin = max(0, min(100, (int) ($opt['margin'] ?? 4)));
        $level  = match (strtolower((string) ($opt['level'] ?? 'm'))) {
            'l'     => ErrorCorrectionLevel::L(),
            'q'     => ErrorCorrectionLevel::Q(),
            'h'     => ErrorCorrectionLevel::H(),
            default => ErrorCorrectionLevel::M(),
        };
        [$fr, $fg, $fb] = Gd::parseColor((string) ($opt['fg'] ?? '#000000'));
        [$br, $bg, $bb] = Gd::parseColor((string) ($opt['bg'] ?? '#ffffff'));

        $renderer = new GDLibRenderer(
            size: $size,
            margin: $margin,
            imageFormat: 'png',
            compressionQuality: 9,
            fill: Fill::uniformColor(new Rgb($br, $bg, $bb), new Rgb($fr, $fg, $fb)),
        );
        try {
            // 第二个参数显式给 UTF-8：bacon 的默认字节模式编码是 ISO-8859-1，
            // 中文/emoji 内容不显式声明会编出乱码
            $png = (new Writer($renderer))->writeString($data, 'UTF-8', $level);
        } catch (\Throwable $e) {
            throw new \RuntimeException('二维码生成失败：' . $e->getMessage(), 0, $e);
        }

        // 自校验：库换版本/参数异常时宁可报错，也不要把坏字节贴进作品图
        Gd::info($png);
        return $png;
    }
}
