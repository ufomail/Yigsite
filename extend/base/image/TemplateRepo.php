<?php
namespace base\image;

use data\model\ImageTemplate;

/**
 * 图片模板仓储（读 `cd_image_template` + 版式 JSON 校验 + 占位符解析 + 字体安全解析）
 *
 * ## 相对 qipeima 的三条结构性修正
 *
 * 1. **版式从 41 个扁平列 → `layout` 图层数组**。
 *    qipeima 的 `cd_image_config` 用 40+ 列描述 9 种固定图层，加一种/加一个实例都要改表+控制器+渲染代码
 *    （`design/qpm_tables_structure.md:1016-1059`）。这里只有 `width/height/background` 三个画布列，
 *    其余全在 `layout` 里，可表达**任意数量、任意顺序**的图层。
 *
 * 2. **变量用显式占位符 `{{a.b}}`，不再"JSON 键名 = 数据库列名"**。
 *    qipeima 的 `font_json` 靠 `$pd[$kk]` 从 `cd_product` 取列（`ImageService.php:1096`），
 *    而它取的 `oe`/`product_name`/`vehicle_name` **在这张表里根本不存在** → 产品文字层永远是空的。
 *    显式占位符把"数据来源"交给调用方注入的 `$context`，与业务表解耦。
 *
 * 3. **字体只允许 `basename` + 扩展名白名单**。
 *    qipeima 直接 `root_path().'/font/'.$font`（`ImageService.php:328`），`../` 可穿越目录。
 */
final class TemplateRepo
{
    /** 进程内模板缓存：code => 行数组 */
    private static array $cache = [];

    /**
     * 取模板（按 `code`；只取启用的）
     *
     * @return array 模板行（含 `layout` 已解析为数组的 `layout_arr`）
     * @throws \RuntimeException 模板不存在 / 已停用 / 版式非法
     */
    public static function get(string $code): array
    {
        $code = trim($code);
        if ($code === '') {
            throw new \RuntimeException('模板标识（code）不能为空');
        }
        if (isset(self::$cache[$code])) {
            return self::$cache[$code];
        }
        $row = ImageTemplate::where('code', $code)->find();
        if (!$row) {
            // qipeima 在这里直接抛异常 → 列表页 `<img>` 全挂（`ImageService.php:777-780`）；
            // 本类保留异常，但**降级到占位图**由调用方（Composer 的上层）决定
            throw new \RuntimeException('图片模板不存在或已删除：' . $code);
        }
        $tpl = $row->toArray();
        if ((int) ($tpl['used'] ?? 1) === 0) {
            throw new \RuntimeException('图片模板已停用：' . $code);
        }
        $tpl['layout_arr'] = self::parseLayout((string) ($tpl['layout'] ?? ''));
        return self::$cache[$code] = $tpl;
    }

    /** 清进程内缓存（单测与"改完模板立刻生效"用） */
    public static function flush(): void
    {
        self::$cache = [];
    }

    /**
     * 解析并校验 `layout` JSON
     *
     * **fail-closed**：JSON 非法、不是数组、图层缺 `type`、图层数超上限，一律抛异常。
     * qipeima 的 `font_json` 是 `json_decode(...)` 后直接 `foreach(null)`（`ImageService.php:1078`），
     * 写错一个字符就是"静默无图 + 警告日志刷屏"。
     *
     * @return array{canvas:array,layers:array}
     */
    public static function parseLayout(string $json): array
    {
        $json = trim($json);
        if ($json === '') {
            return ['canvas' => [], 'layers' => []];
        }
        $data = json_decode($json, true);
        if (!is_array($data)) {
            throw new \RuntimeException('模板版式不是合法 JSON：' . json_last_error_msg());
        }
        // 允许两种写法：`{"canvas":{...},"layers":[...]}` 或直接 `[...]`
        $canvas = [];
        $layers = $data;
        if (isset($data['layers']) && is_array($data['layers'])) {
            $layers = $data['layers'];
            $canvas = is_array($data['canvas'] ?? null) ? $data['canvas'] : [];
        }
        if (!is_array($layers)) {
            throw new \RuntimeException('模板版式的 layers 必须是数组');
        }
        if (count($layers) > 64) {
            throw new \RuntimeException('模板图层数超上限（64）：' . count($layers));
        }

        $clean = [];
        $pos   = 0;   // **位置序号**（从 0 起）：报错文案一律用它，不用数组键 ——
                      // 键可以是字符串（JSON 对象写法 `{"名字":{…}}` 会传进来），
                      // 直接插进"第 X 个图层"会串成"第 名字 个图层"（2026-10-05 实测）。
        foreach ($layers as $i => $layer) {
            if (!is_array($layer)) {
                throw new \RuntimeException("第 {$pos} 个图层不是对象");
            }
            $type = strtolower(trim((string) ($layer['type'] ?? '')));
            if ($type === '') {
                throw new \RuntimeException("第 {$pos} 个图层缺少 type 字段");
            }
            if (!in_array($type, Composer::LAYER_TYPES, true)) {
                throw new \RuntimeException(sprintf(
                    '第 %d 个图层类型不支持：%s（可用：%s）', $pos, $type, implode('、', Composer::LAYER_TYPES)
                ));
            }
            $layer['type'] = $type;
            $layer['z']    = (int) ($layer['z'] ?? ($pos + 1) * 10);
            $layer['_i']   = $i;   // 稳定排序用（相同 z 保持书写顺序）
            $clean[] = $layer;
            $pos++;
        }
        // 稳定排序：z 升序，相同 z 保持原书写顺序
        usort($clean, static fn($a, $b) => $a['z'] <=> $b['z'] ?: $a['_i'] <=> $b['_i']);

        return ['canvas' => $canvas, 'layers' => $clean];
    }

    /**
     * 模板内容指纹（进 `cd_image_asset.dedup_key`）
     *
     * **只取影响渲染的字段**：画布三件套 + 版式。改一个字就换指纹 → 缓存自动失效。
     * qipeima 的成品缓存键是 `(pic_id, style)`，**没有版本维度** → 改模板后旧图继续命中最长 5 天。
     */
    public static function fingerprint(array $tpl): string
    {
        $payload = [
            'w'    => (int) ($tpl['width'] ?? 0),
            'h'    => (int) ($tpl['height'] ?? 0),
            'bg'   => (string) ($tpl['background'] ?? ''),
            'lays' => $tpl['layout_arr']['layers'] ?? $tpl['layout'] ?? [],
            'canv' => $tpl['layout_arr']['canvas'] ?? [],
        ];
        return md5(json_encode($payload, JSON_UNESCAPED_UNICODE));
    }

    /**
     * 占位符替换：`{{a.b}}` → `$context['a']['b']`
     *
     * 规则（刻意简单、可预测）：
     *   · 路径按点号逐层下钻；取不到 → 替换为空串（**不抛异常**，模板里少个可选字段不该让整张图失败）；
     *   · 值不是标量（数组/对象）→ 视为取不到；
     *   · 支持 `{{a.b|默认值}}` 语法给缺省；
     *   · 未闭合的 `{{` 原样保留（不吞字符，便于排障）。
     */
    public static function render(string $text, array $context): string
    {
        if ($text === '' || !str_contains($text, '{{')) {
            return $text;
        }
        return (string) preg_replace_callback(
            '/\{\{\s*([a-zA-Z0-9_.]+)\s*(?:\|\s*([^}]*))?\}\}/',
            static function (array $m) use ($context): string {
                $val = self::pick($context, $m[1]);
                if ($val === null || !is_scalar($val)) {
                    return isset($m[2]) ? trim($m[2]) : '';
                }
                return (string) $val;
            },
            $text
        );
    }

    /** 按点号路径取上下文值（取不到返回 null） */
    public static function pick(array $context, string $path)
    {
        $cur = $context;
        foreach (explode('.', $path) as $seg) {
            if (!is_array($cur) || !array_key_exists($seg, $cur)) {
                return null;
            }
            $cur = $cur[$seg];
        }
        return $cur;
    }

    /**
     * 字体安全解析：`simhei.ttf` → 绝对路径
     *
     * 安全口径（修 qipeima 的路径穿越）：
     *   · 只取 `basename`（`../../etc/passwd` 会被削成 `passwd`）；
     *   · 扩展名必须在 `config/image.php` 的 `font_ext` 白名单里；
     *   · 文件必须真在 `font_dir` 内；否则抛异常（不静默回落，避免"选了字体没变"）
     *
     * @throws \RuntimeException 字体不合法/不存在
     */
    public static function fontPath(string $font): string
    {
        $font = trim($font);
        if ($font === '') {
            throw new \RuntimeException('未指定字体文件名');
        }
        $base = basename(str_replace('\\', '/', $font));
        $ext  = strtolower((string) pathinfo($base, PATHINFO_EXTENSION));
        $allow = array_map('strtolower', (array) (config('image.font_ext') ?: ['ttf', 'otf']));
        if (!in_array($ext, $allow, true)) {
            throw new \RuntimeException("字体扩展名不被允许：{$ext}（可用：" . implode('/', $allow) . '）');
        }
        $dir = LocalEngine::abs((string) (config('image.font_dir') ?: 'public/static/fonts'));
        $abs = $dir . DIRECTORY_SEPARATOR . $base;
        if (!is_file($abs)) {
            // 兜底目录（默认指向 composer 依赖自带的中文字体，开箱可用；生产请留空）
            $fb = trim((string) config('image.font_fallback_dir'));
            if ($fb !== '') {
                $abs2 = LocalEngine::abs($fb) . DIRECTORY_SEPARATOR . $base;
                if (is_file($abs2)) {
                    return $abs2;
                }
            }
            throw new \RuntimeException("字体文件不存在：{$base}（应放在 {$dir}）");
        }
        return $abs;
    }

    /** 可用字体列表（界面下拉/CLI 列出用；主目录在前、兜底目录在后，同名去重） */
    public static function fonts(): array
    {
        $out = [];
        foreach ([config('image.font_dir'), config('image.font_fallback_dir')] as $rel) {
            $rel = trim((string) $rel);
            if ($rel === '') {
                continue;
            }
            $dir = LocalEngine::abs($rel);
            if (!is_dir($dir)) {
                continue;
            }
            foreach (scandir($dir) ?: [] as $f) {
                $ext = strtolower((string) pathinfo($f, PATHINFO_EXTENSION));
                if (in_array($ext, array_map('strtolower', (array) config('image.font_ext')), true)) {
                    $out[$f] = true;
                }
            }
        }
        $names = array_keys($out);
        sort($names);
        return $names;
    }

    /** 字体所在目录（自检/界面提示用） */
    public static function fontDir(): string
    {
        return LocalEngine::abs((string) (config('image.font_dir') ?: 'public/static/fonts'));
    }

    /**
     * 默认字体：模板文字层没写 `font` 时用它
     *
     * 取值顺序：`config/image.php` 的 `default_font` → 可用字体列表的第一个。
     * 一个都没有则抛异常（**不静默回落**：qipeima 是找不到就偷偷用 simhei，
     * 表现为"选了字体没变化"，极难排障）。
     */
    public static function defaultFont(): string
    {
        $cfg = trim((string) config('image.default_font'));
        if ($cfg !== '') {
            return $cfg;
        }
        $list = self::fonts();
        if ($list === []) {
            throw new \RuntimeException(
                '没有任何可用字体：请把 .ttf/.otf 放进 ' . self::fontDir()
                . '（或在 config/image.php 里配置 font_fallback_dir）'
            );
        }
        return $list[0];
    }
}
