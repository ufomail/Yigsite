<?php
/**
 * 站群前台公共函数（app/siteweb）
 * ============================================================================
 * 这里只放**模板里要用的纯函数**（`{:fn()}` 直调）。
 *
 * ⚠ 本文件曾被清空过（0 字节），导致所有调用 `site_date()` 的页面 500。
 * 改动前先确认它有内容；新增函数请一并登记到 `app/sys/template/sites/common.php`。
 *
 * @author guangtui
 */

/**
 * 发布时间格式化：兼容 `datetime` 字符串与旧 int 时间戳
 *
 * 2026-11-30 `cd_site_content.publish_at` 从 int 迁移为 datetime，
 * 存量数据可能两种都有，故统一从这里格式化，模板不再各写各的。
 *
 * @param mixed  $value  datetime 字符串 / 时间戳 / null
 * @param string $format 输出格式
 * @return string
 */
function site_date($value, string $format = 'Y-m-d'): string
{
    if ($value === null || $value === '') {
        return '';
    }

    // 旧数据：int 时间戳
    if (is_numeric($value)) {
        $ts = (int) $value;
    } else {
        $ts = (int) strtotime((string) $value);
    }

    // 0000-00-00 / 非法值
    if ($ts <= 0) {
        return '';
    }

    return date($format, $ts);
}

/**
 * 静态资源带版本号（2026-12-01）
 *
 * 生产给 `/static/**` 配了长缓存（expires 1y），换文件后必须换 URL，
 * 否则用户会一直看到旧样式。版本取文件 mtime，改文件即变。
 *
 * @param string $path 以 `/` 开头的 public 内路径
 * @return string 原路径 + `?v=mtime`
 */
function site_asset(string $path): string
{
    $file = rtrim(str_replace('\\', '/', public_path()), '/') . '/' . ltrim($path, '/');
    $ver  = is_file($file) ? (int) filemtime($file) : 0;

    return $path . ($ver > 0 ? '?v=' . $ver : '');
}

/**
 * 站点图片标签（2026-12-10）：有 WebP 兄弟文件时输出 <picture>，否则退回 <img>
 *
 * 为什么不用模板里手写 <img>：43 个区块 + 星球文章正文都各自写 img，
 * 让每处自己判断 WebP 不现实。统一走这里：
 *   · WebP 存在（上传时已生成）→ <picture><source type="image/webp"><img …></picture>
 *   · 没有 → 只有 <img>，行为与旧版一致；
 *   · 属性由调用方给（class/attrs），默认补 loading=lazy + decoding=async。
 *
 * @param string $src   图片地址（原图）
 * @param string $alt   替代文本
 * @param string $class img 的 class（原样输出，调用方负责合法）
 * @param string $attrs 额外属性串（如 `fetchpriority="high"`；含 loading 时不再补 lazy）
 * @return string
 */
function site_picture(string $src, string $alt = '', string $class = '', string $attrs = ''): string
{
    $src = trim($src);
    if ($src === '') {
        return '';
    }

    $attr = ' src="' . htmlspecialchars($src, ENT_QUOTES) . '"'
        . ' alt="' . htmlspecialchars($alt, ENT_QUOTES) . '"';
    if ($class !== '') {
        $attr .= ' class="' . htmlspecialchars($class, ENT_QUOTES) . '"';
    }
    if ($attrs !== '') {
        $attr .= ' ' . $attrs;
    }
    if (stripos($attr, 'loading=') === false && stripos($attr, 'fetchpriority=') === false) {
        $attr .= ' loading="lazy"';
    }
    if (stripos($attr, 'decoding=') === false) {
        $attr .= ' decoding="async"';
    }

    $webp = '';
    if (class_exists(\base\image\ImageOptimizer::class)) {
        $webp = \base\image\ImageOptimizer::webpUrlFor($src);
    }
    if ($webp === '') {
        return '<img' . $attr . '>';
    }

    return '<picture><source type="image/webp" srcset="' . htmlspecialchars($webp, ENT_QUOTES) . '">'
        . '<img' . $attr . '></picture>';
}
