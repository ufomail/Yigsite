<?php
/**
 * base\UploadPath —— 上传路径的归一化口径（唯一实现）
 *
 * 为什么单独一层：`cd_file.filepath` 历史上存在三种形态，任何对账/回收脚本只要各写一份
 * 解析，数字就永远对不上：
 *   ① `/uploads/202611/abc.png`（本地，标准形态）；
 *   ② `https://<bucket>.oss-....aliyuncs.com/202611/abc.png`（OSS，标准形态）；
 *   ③ `/uploads/6af736ba463af.png`（少一层日期目录的脏路径，存量真实存在）。
 *
 * 归一口径：
 *   · 本地统一键 = `/uploads/<YYYYMM>/<name>`（相对 public/，带前导斜杠）；
 *   · OSS 键 = URL 的 path 部分（`/202611/abc.png`），用于对云端对象；
 *   · 认不出形态 → `unknown`，调用方必须把它当缺陷报出来，而不是猜。
 *
 * 作者：guangtui
 */

namespace base;

final class UploadPath
{
    /** 上传写入口真实产出的形态（`OssService::setFilepath()` 的 Ym 目录 + 文件名） */
    private const MANAGED = '#^/uploads/\d{6}/[^/]+$#';

    /**
     * @return array{kind:string,key:string} kind = empty|oss|local|unknown
     */
    public static function normalize(string $path): array
    {
        $path = trim($path);
        if ($path === '') {
            return ['kind' => 'empty', 'key' => ''];
        }
        if (preg_match('#^https?://#i', $path) === 1) {
            return ['kind' => 'oss', 'key' => (string) (parse_url($path, PHP_URL_PATH) ?: '')];
        }
        $path = str_replace('\\', '/', $path);
        $pos  = strpos($path, '/uploads/');
        if ($pos !== false) {
            return ['kind' => 'local', 'key' => substr($path, $pos)];
        }
        if (strpos($path, 'uploads/') === 0) {
            return ['kind' => 'local', 'key' => '/' . $path];
        }
        return ['kind' => 'unknown', 'key' => $path];
    }

    /** 是否上传写入口能产出的形态（回收脚本只处理这一类，避免误删出图/模板目录） */
    public static function isManaged(string $key): bool
    {
        return preg_match(self::MANAGED, $key) === 1;
    }
}
