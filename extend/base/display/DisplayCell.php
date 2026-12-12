<?php

namespace base\display;

/**
 * 字段「显示模板」的 HTML 片段工厂（2026-11-23）
 *
 * 背景：`money` / `link` / `colorshow` / `progress` / `qrcode` / `code` / `avatar` / `copy`
 * 这些是**显示模板**而不是字段类型（用户口径）——不新增 `cd_field.type`，录入仍走字段类型
 * 自己的控件，只把列表/详情的展示形态换掉，经 `cd_field.tpl_config` 逐字段选用。
 *
 * 为什么集中在这里：同一种展示在 admin / layadmin 两段模板、以及 show / row / value 多个
 * 分支都要出现；属性转义、协议白名单（防 `javascript:`）、CSS 颜色白名单、数值夹逼这些
 * **安全口径必须一处实现**，否则两段必然分叉（历史上 `upload_items()` 就踩过这个坑）。
 *
 * 与前端的分工：列表列（`row_tpl`）在 admin 段走 `public/admin/js/gtsys-format.js` 的
 * 同名 formatter（JS 侧实现同口径的品牌逻辑，见各 formatter 注释）；本类只服务
 * **详情/只读**（`show` 场景）与模板 row 分支兜底。两端口径改动必须同步。
 *
 * 作者：guangtui
 */
class DisplayCell
{
    /**
     * HTML 属性/文本转义（统一 ENT_QUOTES + ENT_SUBSTITUTE）
     *
     * @param mixed $value 任意标量/数组（数组按空串处理，避免 "Array" 落页面）
     * @return string
     */
    public static function esc($value): string
    {
        if (is_array($value) || is_object($value)) {
            return '';
        }
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * 金额：`¥1,880.00`（千分位 + 两位小数），空值 `—`，非数值原样按文本输出
     *
     * 与 `gtsys.formatter.money`（列表）同口径；本方法补详情/打印侧的缺位。
     *
     * @param mixed $value 金额值
     * @return string
     */
    public static function money($value): string
    {
        $raw = is_scalar($value) ? trim((string) $value) : '';
        if ($raw === '') {
            return '<span class="text-muted">—</span>';
        }
        if (!is_numeric($raw)) {
            return self::esc($raw);   // 字段配错（金额列存了文本）时不该整页 500，原样显示
        }
        return '¥' . number_format((float) $raw, 2, '.', ',');
    }

    /**
     * 链接/联系方式：完整 URL、`www.` 省略协议、邮箱、电话、站内 `/` 相对路径
     *
     * 只对**可识别形态**生成 `<a>`，其余按文本输出；协议走白名单而不是黑名单，
     * 从根上排除 `javascript:` / `data:` 注入。URL 一律 `target="_blank" rel="noopener"`；
     * 邮箱/电话不加 target（交给系统默认处理器）。
     *
     * @param mixed $value 字段值
     * @return string
     */
    public static function link($value): string
    {
        $raw = is_scalar($value) ? trim((string) $value) : '';
        if ($raw === '') {
            return '<span class="text-muted">—</span>';
        }
        $info = self::hrefOf($raw);
        if ($info['href'] === '') {
            return self::esc($raw);
        }
        // 超长 URL 在详情里会撑破容器：显示截断 + title 全量；联系方式不截断
        $shown = ($info['type'] === 'url' && mb_strlen($raw) > 120)
            ? mb_substr($raw, 0, 120) . '…'
            : $raw;
        $target = $info['type'] === 'url' ? ' target="_blank" rel="noopener"' : '';
        return '<a href="' . self::esc($info['href']) . '"' . $target
            . ' title="' . self::esc($raw) . '">' . self::esc($shown) . '</a>';
    }

    /**
     * 颜色：色块 + 原值（`#FF5722` / `rgb(...)` / `hsl(...)`）
     *
     * **只接受白名单形态**的颜色值（十六进制 / rgb(a) / hsl(a)），避免把任意字符串塞进
     * `style="background:…"`（`red;background:url(javascript:…)` 一类注入）；不合法时
     * 只输出文本、不输出色块。
     *
     * @param mixed $value 颜色值
     * @return string
     */
    public static function color($value): string
    {
        $raw = is_scalar($value) ? trim((string) $value) : '';
        if ($raw === '') {
            return '<span class="text-muted">—</span>';
        }
        $safe = self::safeColor($raw);
        $swatch = $safe === '' ? ''
            : '<i style="display:inline-block;width:14px;height:14px;border:1px solid #ddd;'
                . 'border-radius:2px;vertical-align:middle;margin-right:6px;background:'
                . self::esc($safe) . ';"></i>';
        return '<span class="gtsys-color">' . $swatch . self::esc($raw) . '</span>';
    }

    /**
     * 进度条：数值按 0~100 百分比渲染（>100 夹到 100、<0 夹到 0）
     *
     * `$opt['max']` 可覆盖分母（默认 100，保留给将来从列契约下发）；非数值原样按文本输出。
     * 颜色固定主色蓝，不按阈值变色 —— 阈值语义因业务而异，不做全局猜测。
     *
     * @param mixed $value 当前值
     * @param array{max?:int|float} $opt 选项
     * @return string
     */
    public static function progress($value, array $opt = []): string
    {
        $raw = is_scalar($value) ? trim((string) $value) : '';
        if ($raw === '') {
            return '<span class="text-muted">—</span>';
        }
        if (!is_numeric($raw)) {
            return self::esc($raw);
        }
        $max = (float) ($opt['max'] ?? 100);
        if ($max <= 0) {
            $max = 100.0;
        }
        $val = (float) $raw;
        $pct = max(0.0, min(100.0, $val / $max * 100));
        $pctText = self::trimNumber($pct, 1);
        $label = $max === 100.0
            ? $pctText . '%'
            : self::trimNumber($val, 2) . ' / ' . self::trimNumber($max, 2);
        return '<span class="gtsys-progress" style="display:inline-block;min-width:120px;max-width:220px;vertical-align:middle;">'
            . '<span style="display:block;height:6px;background:#ececec;border-radius:3px;overflow:hidden;">'
            . '<span style="display:block;height:100%;width:' . self::esc($pctText) . '%;background:#1e9fff;border-radius:3px;"></span>'
            . '</span>'
            . '<span style="display:block;font-size:12px;line-height:16px;color:#666;">' . self::esc($label) . '</span>'
            . '</span>';
    }

    /**
     * 二维码：内容 → SVG data URI 的 `<img>`（详情/只读场景）
     *
     * 用 `format=svg`：不依赖 GD，任何环境都能出码；内容超长（>1000）或生成失败时
     * **退回纯文本**，绝不让展示层抛异常把详情页打成 500。
     * 列表不提供同名 formatter（逐行出码是性能陷阱），故 `row_tpl=qrcode` 会被
     * `tpl_config` 的 fail-closed 校验直接拒绝（见 field-template-dev-guide §5.2）。
     *
     * @param mixed $value 二维码内容
     * @param array{size?:int} $opt 选项（size 64~2048，默认 160）
     * @return string
     */
    public static function qrcode($value, array $opt = []): string
    {
        $raw = is_scalar($value) ? trim((string) $value) : '';
        if ($raw === '') {
            return '<span class="text-muted">—</span>';
        }
        if (mb_strlen($raw) > 1000) {
            return self::esc($raw);
        }
        $size = max(64, min(2048, (int) ($opt['size'] ?? 160)));
        try {
            $qr = \base\QrCodeService::render($raw, ['format' => 'svg', 'size' => $size]);
            return '<img class="gtsys-qrcode" src="' . self::esc($qr['dataUrl']) . '" alt="二维码"'
                . ' style="width:' . $size . 'px;height:' . $size . 'px;background:#fff;">';
        } catch (\Throwable $e) {
            return self::esc($raw);
        }
    }

    /**
     * 代码/JSON：`<pre><code>` 等宽展示；内容为合法 JSON 时自动美化
     *
     * `$opt['pretty'] = false` 可关闭 JSON 美化（保留原文缩进）。内容一律 HTML 转义，
     * 防止 JSON 里夹带 `<script>` 被执行。
     *
     * @param mixed $value 代码/JSON 文本
     * @param array{pretty?:bool} $opt 选项
     * @return string
     */
    public static function code($value, array $opt = []): string
    {
        $raw = is_scalar($value) ? (string) $value : '';
        if (trim($raw) === '') {
            return '<span class="text-muted">—</span>';
        }
        if (($opt['pretty'] ?? true) !== false) {
            $decoded = json_decode($raw, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $pretty = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if (is_string($pretty)) {
                    $raw = $pretty;
                }
            }
        }
        return '<pre class="gtsys-code" style="white-space:pre-wrap;word-break:break-word;background:#f8f8f8;'
            . 'border:1px solid #eee;border-radius:3px;padding:8px 10px;max-height:360px;overflow:auto;margin:0;">'
            . '<code>' . self::esc($raw) . '</code></pre>';
    }

    /**
     * 头像：圆形图片；空值出灰底占位图标（不拼姓名首字 —— 那要跨字段取值，单字段模板做不到）
     *
     * @param mixed $value 图片地址
     * @param array{size?:int} $opt 选项（24~160，默认 96）
     * @return string
     */
    public static function avatar($value, array $opt = []): string
    {
        $size = max(24, min(160, (int) ($opt['size'] ?? 96)));
        $raw = is_scalar($value) ? trim((string) $value) : '';
        if ($raw === '') {
            return '<span class="gtsys-avatar gtsys-avatar-empty" style="display:inline-flex;align-items:center;'
                . 'justify-content:center;width:' . $size . 'px;height:' . $size . 'px;border-radius:50%;'
                . 'background:#f2f2f2;color:#b0b0b0;"><i class="fa fa-user"></i></span>';
        }
        return '<img class="gtsys-avatar" src="' . self::esc($raw) . '" alt=""'
            . ' style="width:' . $size . 'px;height:' . $size . 'px;border-radius:50%;object-fit:cover;'
            . 'background:#f2f2f2;vertical-align:middle;">';
    }

    /**
     * 图片：经统一出图端点 `/api/pic/show` 展示（**显示时合成**，2026-11-24）
     *
     * 与「上传后处理」是两回事，别混：
     *   · 上传后处理（`cd_field.config` 的 `template`/`matting`）把产物**写回字段值**，存的是成品；
     *   · 本方法只影响**展示**：同一份原图在列表/详情按不同模板现场合成，不落库。
     * 故参数键名刻意用 `show_template`（消费方读字段 config 后传进来），不与上传键同名。
     *
     * 为什么给了 template 才拼接口：`/api/pic/show` 的参数契约是
     * 「`template` 与 `matting` 至少给一个」（`PicRenderService::parse()`），
     * 什么都不给会 **HTTP 400** —— 在 `<img>` 上就是裂图。故无参数时**原样输出地址**，
     * 与原图直出零差异（也是"不配置就零成本"的保证）。
     *
     * 抠图的额外限制：免验端点的 `matting` **只认 32 位 md5 源图**（防付费引擎被匿名刷），
     * 而字段值通常是 `/uploads/...` 路径 —— 传了也会 400。故这里做**静默降级**：
     * 值不是 32 位 hex 时忽略 matting（要抠图请在上传后处理里做）。
     *
     * @param mixed $value 图片地址（本站路径 / http(s) URL / data URI / 32 位 hash）
     * @param array{template?:string,matting?:string,width?:int,height?:int,alt?:string} $opt
     *        template=图片模板 code（`cd_image_template.code`）；width/height 是 `<img>` 的**显示上限**，不传给接口
     * @return string
     */
    public static function pic($value, array $opt = []): string
    {
        $raw = is_scalar($value) ? trim((string) $value) : '';
        if ($raw === '') {
            return '<span class="text-muted">—</span>';
        }
        // 多值字段（type 13）的值是 `a.png|b.png` / `a.png,b.png`（见 `upload_items()` 的分隔约定）。
        // 整串进接口必然 404（那不是一条地址），回退后仍是一张裂图 —— 故**只取首图**
        // （列表缩略的直觉就是第一张）。单值不含这两种分隔符，行为不变。
        if (strpbrk($raw, '|,') !== false) {
            foreach (preg_split('/[|,]/', $raw) ?: [] as $seg) {
                $seg = trim($seg);
                if ($seg !== '') {
                    $raw = $seg;
                    break;
                }
            }
        }
        // 协议白名单：本站相对路径 / http(s) / data:image。其余（javascript:/vbscript: 等）按纯文本输出，
        // 与 link() 的口径一致 —— 不从黑名单剔，只允许已知安全形态。
        $isSafe = str_starts_with($raw, '/')
            || preg_match('#^https?://\S+$#i', $raw) === 1
            || preg_match('#^data:image/(png|jpe?g|gif|webp);base64,#i', $raw) === 1
            || preg_match('/^[0-9a-f]{32}$/i', $raw) === 1;
        if (!$isSafe) {
            return '<span class="text-muted">' . self::esc($raw) . '</span>';
        }

        $tpl     = trim((string) ($opt['template'] ?? ''));
        $matting = trim((string) ($opt['matting'] ?? ''));
        // 免验端点只接受 hash 源图做抠图；路径/URL 传 matting 必 400，故仅 hash 才带
        if ($matting !== '' && preg_match('/^[0-9a-f]{32}$/i', $raw) !== 1) {
            $matting = '';
        }

        $src = $raw;
        if ($tpl !== '' || $matting !== '') {
            // 与 public/admin/js/gtsys-core.js 的 gtsys.imageUrl() **同口径**
            // （同样的键顺序 + encodeURIComponent）；两处不一致会让同一张图出两种缓存键。
            $params = ['src=' . rawurlencode($raw)];
            if ($tpl !== '') {
                $params[] = 'template=' . rawurlencode($tpl);
            }
            if ($matting !== '') {
                $params[] = 'matting=' . rawurlencode($matting);
            }
            $src = '/api/pic/show?' . implode('&', $params);
        }

        $w = max(0, min(1200, (int) ($opt['width'] ?? 0)));
        $h = max(0, min(1200, (int) ($opt['height'] ?? 0)));
        $style = 'max-width:' . ($w > 0 ? $w . 'px' : '100%') . ';'
            . 'max-height:' . ($h > 0 ? $h . 'px' : 'none') . ';'
            . 'vertical-align:middle;border-radius:3px;';
        $alt = (string) ($opt['alt'] ?? '');

        // 合成失败**回退原图**（2026-11-24）：接口对以下几类会 4xx ——
        // 值的主机不在 SSRF 白名单、模板被删、版式损坏 —— 此时若只给合成地址，
        // 单元格就是一张裂图，值班看到的是"图没了"而不是"合成失败"。
        // 回退顺序：合成地址 → 原值；原值也加载失败则止（onerror 置空防死循环）。
        // 展示层选择 fail-open（上传链是 fail-closed，两者不同：展示失败不该阻断业务）。
        $fallback = ($src === $raw) ? ''
            : ' data-pic-fallback="' . self::esc($raw) . '"'
              . ' onerror="if(this.dataset.picFallback){this.onerror=null;this.src=this.dataset.picFallback;}"';

        // 「点击查看」要看到的是**当前展示效果**（合成图），不是原图 —— 否则"点开放大"和列表里的
        // 东西不是一张图，用户第一反应是"点错了"。故点击直接预览 `$src`（= `/api/pic/show?…`）：
        //   · `data-no-viewer`：全局钩子 `gtsys-imageviewer.js` 永不接管（它拿 src 去开工作台，
        //     而工作台会把 `/api/pic/show?…` 当站内文件路径读，必然失败）；
        //   · `onclick`：有灯箱就用灯箱（admin 段 `gtsys-preview.js`），没有就新标签打开原地址
        //     （layadmin 段未加载该文件）。不写成裸调用，避免 JS 报错打断点击。
        $viewer = ($src === $raw) ? ''
            : ' data-no-viewer'
              . ' onclick="window.gtsys&amp;&amp;gtsys.previewImage?gtsys.previewImage(this.src):window.open(this.src,\'_blank\')"'
              . ' title="点击查看大图"';

        return '<img src="' . self::esc($src) . '" alt="' . self::esc($alt) . '"'
            . ' loading="lazy" style="' . $style . '"' . $fallback . $viewer . '>';
    }

    /**
     * 可复制文本：显示（可截断）+ 复制按钮
     *
     * 复制动作在 admin 段走 `gtsys.copyEl(this)`、layadmin 段走 `gtCopyEl(this)`（由调用方
     * 经 `$opt['handler']` 传入）；完整值写 `data-copy`，显示值只做截断。
     *
     * @param mixed $value 原值
     * @param array{max?:int,handler?:string} $opt 选项
     * @return string
     */
    public static function copy($value, array $opt = []): string
    {
        $text = is_scalar($value) ? trim((string) $value) : '';
        if ($text === '') {
            return '<span class="text-muted">—</span>';
        }
        $max = max(8, (int) ($opt['max'] ?? 40));
        $shown = mb_strlen($text) > $max ? mb_substr($text, 0, $max) . '…' : $text;
        $handler = (string) ($opt['handler'] ?? 'gtsys.copyEl(this)');
        return '<span class="gtsys-copy" style="white-space:nowrap;">'
            . '<span title="' . self::esc($text) . '">' . self::esc($shown) . '</span>'
            . '<a href="javascript:void(0);" data-copy="' . self::esc($text) . '" title="复制"'
            . ' style="margin-left:6px;" onclick="return ' . self::esc($handler) . '">'
            . '<i class="fa fa-copy"></i></a></span>';
    }

    /**
     * 识别链接形态（白名单）
     *
     * @param string $raw 去空白后的原值
     * @return array{type:string,href:string} type=url|email|tel|text
     */
    private static function hrefOf(string $raw): array
    {
        // 完整 URL（http/https）与协议相对地址（//host/…）
        if (preg_match('#^https?://\S+$#i', $raw) === 1 || preg_match('#^//[^\s/]+\S*$#', $raw) === 1) {
            return ['type' => 'url', 'href' => $raw];
        }
        // 省略协议的 www.
        if (preg_match('#^www\.[^\s]+$#i', $raw) === 1) {
            return ['type' => 'url', 'href' => 'https://' . $raw];
        }
        // 显式 mailto: / tel:
        if (preg_match('#^mailto:\S+$#i', $raw) === 1) {
            return ['type' => 'email', 'href' => $raw];
        }
        if (preg_match('#^tel:[+0-9()\-\s]+$#i', $raw) === 1) {
            return ['type' => 'tel', 'href' => 'tel:' . self::telDigits(substr($raw, 4))];
        }
        // 邮箱
        if (filter_var($raw, FILTER_VALIDATE_EMAIL) !== false) {
            return ['type' => 'email', 'href' => 'mailto:' . $raw];
        }
        // 电话：6~20 个数字，允许 + 与分隔符；纯数字短串（编号/年份）不认，避免误判
        if (preg_match('/^\+?[0-9][0-9()\-\s]{4,19}$/', $raw) === 1) {
            $digits = preg_replace('/\D/', '', $raw);
            if (is_string($digits) && strlen($digits) >= 6) {
                return ['type' => 'tel', 'href' => 'tel:' . self::telDigits($raw)];
            }
        }
        // 站内相对路径：必须以 / 开头且不含空白（`/sys/Menu/index`）
        if (preg_match('#^/[^\s]*$#', $raw) === 1) {
            return ['type' => 'url', 'href' => $raw];
        }
        return ['type' => 'text', 'href' => ''];
    }

    /** 电话号归一：保留首位 +，其余只留数字 */
    private static function telDigits(string $raw): string
    {
        $plus = str_starts_with(trim($raw), '+') ? '+' : '';
        $digits = preg_replace('/\D/', '', $raw);
        return $plus . (is_string($digits) ? $digits : '');
    }

    /**
     * CSS 颜色白名单：十六进制 / rgb(a) / hsl(a)
     *
     * 其它写法（命名色、`var()`、包含 `;`/`url(` 的串）一律返回空串 → 调用方不输出 style。
     *
     * @param string $raw 颜色值
     * @return string 合法时返回原值，不合法返回空串
     */
    private static function safeColor(string $raw): string
    {
        if (preg_match('/^#(?:[0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/i', $raw) === 1) {
            return $raw;
        }
        $num = '[+-]?(?:\d+\.?\d*|\.\d+)%?';
        if (preg_match('/^rgba?\(\s*' . $num . '\s*,\s*' . $num . '\s*,\s*' . $num . '\s*(?:,\s*' . $num . '\s*)?\)$/i', $raw) === 1) {
            return $raw;
        }
        if (preg_match('/^hsla?\(\s*' . $num . '\s*,\s*' . $num . '\s*,\s*' . $num . '\s*(?:,\s*' . $num . '\s*)?\)$/i', $raw) === 1) {
            return $raw;
        }
        return '';
    }

    /**
     * 数值裁尾：`85.0` → `85`、`85.50` → `85.5`（最多保留 $decimals 位）
     *
     * @param float|int $value    数值
     * @param int       $decimals 小数位上限
     * @return string
     */
    private static function trimNumber($value, int $decimals): string
    {
        $text = number_format((float) $value, max(0, $decimals), '.', '');
        $text = rtrim($text, '0');
        return rtrim($text, '.') ?: '0';
    }
}
