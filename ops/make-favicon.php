<?php
/**
 * 生成 public/favicon.ico
 *
 * 现状：站点用 <link rel="icon"> 指向 OSS 的 logo，但 /favicon.ico 是 404 ——
 * 现代浏览器优先用 link，可一旦有人直接请求这个经典路径就拿到 404 页面。
 * 这里生成一个真正的 ICO（PNG 内嵌），画的是品牌色方块 + 白色 Y。
 */
declare(strict_types=1);

$out = 'D:/www/yigsite/public/favicon.ico';
$size = 64;

// 画 PNG（GD 已在项目依赖里）
$im = imagecreatetruecolor($size, $size);
imagealphablending($im, false);
imagesavealpha($im, true);
$transparent = imagecolorallocatealpha($im, 0, 0, 0, 127);
imagefilledrectangle($im, 0, 0, $size, $size, $transparent);
imagealphablending($im, true);

// 品牌蓝 → 强调青的竖向渐变底（圆角用圆角矩形近似：先画满，再四角挖圆）
$top = [59, 111, 224];    // #3b6fe0
$bottom = [14, 159, 216]; // #0e9fd8
for ($y = 0; $y < $size; $y++) {
    $t = $y / ($size - 1);
    $r = (int) round($top[0] + ($bottom[0] - $top[0]) * $t);
    $g = (int) round($top[1] + ($bottom[1] - $top[1]) * $t);
    $b = (int) round($top[2] + ($bottom[2] - $top[2]) * $t);
    $c = imagecolorallocate($im, $r, $g, $b);
    imageline($im, 0, $y, $size - 1, $y, $c);
}

// 圆角：把四个角重新挖成透明
$rad = 14;
for ($y = 0; $y < $rad; $y++) {
    for ($x = 0; $x < $rad; $x++) {
        $dx = $rad - $x - 0.5;
        $dy = $rad - $y - 0.5;
        if (sqrt($dx * $dx + $dy * $dy) > $rad) {
            imagesetpixel($im, $x, $y, $transparent);
            imagesetpixel($im, $size - 1 - $x, $y, $transparent);
            imagesetpixel($im, $x, $size - 1 - $y, $transparent);
            imagesetpixel($im, $size - 1 - $x, $size - 1 - $y, $transparent);
        }
    }
}

// 白色 Y：两条斜线 + 一条竖线
$white = imagecolorallocate($im, 255, 255, 255);
imagesetthickness($im, 7);
imageline($im, 20, 18, 32, 34, $white);
imageline($im, 44, 18, 32, 34, $white);
imageline($im, 32, 34, 32, 48, $white);

$pngTmp = tempnam(sys_get_temp_dir(), 'fav') . '.png';
imagepng($im, $pngTmp);
imagedestroy($im);

$png = (string) file_get_contents($pngTmp);
unlink($pngTmp);

// 组装 ICO：ICONDIR(6) + ICONDIRENTRY(16) + PNG 数据
$ico = pack('vvv', 0, 1, 1);                                    // reserved, type=1(icon), count=1
$ico .= pack('CCCCvvVV', $size, $size, 0, 0, 1, 32, strlen($png), 22); // 22 = 6+16
$ico .= $png;

file_put_contents($out, $ico);
printf("favicon.ico 已生成：%d 字节（%dx%d，PNG 内嵌 ICO）\n", filesize($out), $size, $size);
