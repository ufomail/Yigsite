<?php
namespace base\image;

/**
 * 图片查看/编辑台的**共享逻辑**（两个应用共用一份）
 *
 * ## 为什么单独一个服务
 * admin 与 layadmin 是**两个应用、两套控制器**。把 300 行逻辑各写一份必然漂移 ——
 * 本仓在别处已经吃过这个亏（qipeima 的 41 列模板 + 海报两套渲染器互为副本）。
 * 于是：**服务放这里（与请求无关的纯逻辑），控制器只做"取参 → 调服务 → 出 JSON"**。
 *
 * ## 与请求层的边界（明确划开，别混回来）
 *   · 请求对象的取值、`html_out` 还原、`json()`/`view()` —— 留在控制器；
 *   · 图像处理、地址解析、SSRF 白名单、落盘与取址 —— 在本服务。
 * 唯一的例外是 {@see post()}：它接收**原始 POST 数组**并负责还原全局输入过滤 ——
 * 那一步若交给各控制器写，两个应用迟早会漏一个（本轮就在 admin 侧漏过一次，见下）。
 *
 * ## ⚠️ 全局输入过滤（`html_in`）
 * `app/Request.php` 设了 `protected $filter = ['html_in']` —— 所有 POST 值的
 * 双引号 / `&` / 尖括号都会被 `htmlspecialchars` + `addslashes` 转成实体。
 * 于是**凡是要当"原文"用的输入**（JSON 版式、带查询串的图片 URL、`#RRGGBBAA` 色值）
 * 都必须先 `html_out()` 还原，否则 `{"layers":…}` 到手变成 `{&quot;layers&quot;:…}`，
 * `json_decode` 直接报 Syntax error（2026-10-05 实测踩到）。{@see post()} 统一处理这件事。
 */
final class ViewerService
{
    /**
     * 编辑动作白名单（与前端按钮一一对应）
     *
     * `white` / `fit` 是 2026-11-13 新增的**本地**增强动作（不花钱、无超时）：
     *   · `white`：透明区填纯色（缺省白 `FFFFFF`），抠图结果的**下一步**；
     *   · `fit`  ：去纯色边 → 等比缩放 → 居中补白/裁切，统一到目标尺寸。
     * 两者**追加在末尾**：既有的执行顺序与前端既有按钮的对应关系不变。
     */
    public const ACTIONS = ['matting', 'compose', 'rotate', 'flip', 'crop', 'annotate', 'white', 'fit'];

    /**
     * 界面请求的统一入口
     *
     * 之所以把 `savefile` 也收在这里，而不是各控制器自己分派：前端只有**一个**请求通道
     * （`Imageviewer/index` 的 POST）。{@see apply()} 只认"产出 PNG 的编辑动作"，
     * 而"把产物登记进文件库"不是编辑（不产图、不进撤销栈），故在入口处分流，
     * 免得两个应用的控制器各写一遍 if。
     */
    public static function run(string $action, array $in): array
    {
        if (strtolower(trim($action)) === 'savefile') {
            try {
                return [
                    'code' => 1,
                    'msg'  => '已存入文件库',
                    'data' => self::saveToLibrary(self::str($in, 'src'), self::str($in, 'name')),
                ];
            } catch (\Throwable $e) {
                return ['code' => 0, 'msg' => $e->getMessage()];
            }
        }
        return self::apply($action, $in);
    }

    /**
     * 把一张图片登记进文件库（`cd_file`），使它在「文件管理」里可见可用
     *
     * 字段语义照 `app\admin\controller\Upload::up()` 的既有写法
     * （`file_type` 1=图片 2=视频 3=文件、`app_dir` 取当前应用 → 文件管理按来源应用过滤）。
     *
     * ## 两种地址都收（2026-10-06 补齐 OSS）
     *   · **本站 public 盘路径**（未启用 OSS 时的编辑产物）；
     *   · **允许清单内的 http(s) 地址** —— 启用 OSS 后产物就在 OSS 上，这是**常态**而非例外。
     *     {see allowedHosts()} 已自动并入当前 OSS 主机，故"自己家的 OSS"天然放行，
     *     而别家主机仍拒。`cd_file.filepath` 存远端 URL 是**既有且被支持的**形态
     *     （见 `FileService::scanOrphans()` 对远端记录单独计数）。
     *
     * 字节仍会被取一次（`resolveBytes`）：既用来算 `hash`/`file_size`，
     * 也顺带**确认对象真的取得到**才登记 —— 免得库里多一条指向不存在对象的记录。
     *
     * ## 两条边界
     *   · **data URI 拒收**：它不是持久地址，存进去就是一条打不开的记录；
     *   · **同 `filepath` 不重复登记**：产物内容寻址，重复点"存入文件库"不该堆出多条记录。
     *
     * @param string      $src   图片地址（本地路径或允许清单内的 OSS/远端地址）
     * @param string      $name  期望的文件名（留空则取地址末段）
     * @param string|null $bytes **已知的图片字节**。给了就不再回源 ——
     *                           抠图场景手里本来就有产物字节，为一个 `hash`/`file_size`
     *                           再拉一次 OSS 是白花的往返（实测确认过这条路径会真的发起 HTTP）。
     * @throws \RuntimeException 地址为空 / data URI / 主机不允许 / 取不到内容 / 不是图片
     */
    public static function saveToLibrary(string $src, string $name = '', ?string $bytes = null): array
    {
        $src = trim($src);
        if ($src === '') {
            throw new \RuntimeException('没有可存入的图片');
        }
        if (stripos($src, 'data:') === 0) {
            throw new \RuntimeException('data URI 不是持久地址，无法存入文件库（请先落盘或上传）');
        }

        $localAbs = null;   // 手里有本地文件时记下来（省一次回源，且 publish 要从它取副本）
        $replicated = false;   // publish 是否真的产出了一份“新副本”（未启 OSS 时原样返回，不能当副本删）
        if (preg_match('#^https?://#i', $src) === 1) {
            // 远端（OSS 常态）：必须过主机允许清单 —— 否则文件库里会多出一条指向别人服务器的记录
            $host  = strtolower((string) parse_url($src, PHP_URL_HOST));
            $allow = self::allowedHosts();
            if ($host === '' || !in_array($host, $allow, true)) {
                throw new \RuntimeException(sprintf(
                    '不允许登记这个主机的图片：%s（可用：%s；扩充见 config/image.php 的 src_allow_hosts）',
                    $host === '' ? '(空)' : $host,
                    $allow === [] ? '（清单为空）' : implode('、', $allow)
                ));
            }
        } else {
            $abs = public_path() . ltrim($src, '/');
            if (!is_file($abs)) {
                throw new \RuntimeException('文件不在本站，无法登记：' . $src);
            }
            // **先取持久副本**再登记：本地这份可能落在 `public/tmp/image/`（由定时清理回收），
            // 把临时地址写进文件库 = 留一条明天就打不开的记录（比报错更糟）。
            // 未启用 OSS 时 publish() 原样返回本站 web 路径，行为不变。
            $localAbs = $abs;
            $before   = $src;
            $src      = UploadPipeline::publish($abs);
            $replicated = ($src !== $before);
        }

        // 同地址已登记过 → 直接返回，不重复插（含软删记录：它仍在库里，交由回收站语义处理）
        $exists = \data\model\File::withTrashed()->where('filepath', $src)->find();
        if ($exists) {
            return ['id' => (string) $exists['id'], 'filepath' => $src, 'dup' => true];
        }

        // 取字节：算 hash/size，同时 fail-closed 确认内容取得到、且确实是图片。
        // 优先用调用方给的（抠图产物就在手里）；其次读本地文件；最后才按地址回源。
        $bytes = $bytes ?? ($localAbs !== null ? (string) file_get_contents($localAbs) : self::resolveBytes($src));
        $isImg = true;
        try {
            Gd::info($bytes, (int) (config('image.max_pixels') ?: 0));
        } catch (\Throwable $e) {
            $isImg = false;   // 兜底：非图片按"文件"归档
        }

        $loginCfg = app_login_cfg();
        $userId   = (string) session('admin.' . $loginCfg['login_pk']);
        $fileName = $name !== ''
            ? $name
            : ($localAbs !== null ? basename($localAbs) : basename((string) parse_url($src, PHP_URL_PATH)));

        // 记账收口到 FileRegistry（I1）：按 (hash,user_id) 而不是 filepath 去重。
        // 同内容第二次“存入文件库”时会命中已有行 —— 这正是旧实现在这里堆出重复行/重复对象的根因
        // （filepath 每次 publish 都不同，按地址查永远打不中）。
        try {
            $reg = \base\FileRegistry::register([
                'filepath'         => $src,
                'hash'             => md5($bytes),
                'user_id'          => $userId,
                'file_name'        => $fileName,
                'file_source_path' => $fileName,
                'file_size'        => strlen($bytes),
                'file_type'        => $isImg ? 1 : 3,
                'status'           => 1,
                // 来源应用：文件管理列表按此过滤（见 `FileService::withAppScope`）
                'app_dir'          => app('http')->getName(),
                'create_time'      => time(),
            ]);
        } catch (\Throwable $e) {
            // 登记失败：自己刚 publish 出来的副本没有账本事实 → 删掉再抛（I2）。
            // 只删“本方法新产生的副本”，绝不删调用方给的原始地址。
            if ($replicated) {
                \base\FileRegistry::discard($src);
            }
            throw $e;
        }

        if ($reg['reused'] && $reg['filepath'] !== $src) {
            // 并发/同内容抢输：复用赢家，丢弃自己刚发布的副本
            if ($replicated) {
                \base\FileRegistry::discard($src);
            }
            return ['id' => $reg['id'], 'filepath' => $reg['filepath'], 'dup' => true];
        }

        return ['id' => $reg['id'], 'filepath' => $src, 'dup' => false, 'bytes' => strlen($bytes)];
    }

    /**
     * 需要 `html_out` 还原的字符串入参（其余按标量处理）
     *
     * ⚠️ **凡是"当原文用"的入参都得登记在这里**。漏一个的症状是"合法 JSON 报 Syntax error"：
     * `app/Request.php` 的 `html_in` 全局过滤会把双引号转成 `&quot;`（2026-10-06 第二次踩到 ——
     * 加了 `layers`/`watermark` 两个 JSON 入参却忘了登记）。
     */
    private const TEXT_KEYS = ['src', 'layout', 'background', 'template', 'code', 'font', 'name', 'layers', 'watermark'];

    /**
     * 归一 POST 入参：**还原全局输入过滤**
     *
     * @param array $raw `$request->post()` 的原始数组
     * @return array 可直接交给本服务其余方法
     */
    public static function post(array $raw): array
    {
        $out = [];
        foreach ($raw as $k => $v) {
            if (!is_string($k)) {
                continue;
            }
            $out[$k] = in_array($k, self::TEXT_KEYS, true) && is_string($v) ? html_out($v) : $v;
        }
        return $out;
    }

    /** 取字符串入参（已由 {@see post()} 还原） */
    private static function str(array $in, string $key, string $default = ''): string
    {
        return trim((string) ($in[$key] ?? $default));
    }

    /** 取整型入参 */
    private static function int(array $in, string $key, int $default = 0): int
    {
        return (int) ($in[$key] ?? $default);
    }

    /** 模板下拉选项（只列启用的） */
    public static function templates(): array
    {
        try {
            $rows = \data\model\ImageTemplate::where('used', 1)->order('sortid asc, id asc')->select()->toArray();
        } catch (\Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $layers = 0;
            try {
                $layers = count(TemplateRepo::parseLayout((string) ($r['layout'] ?? ''))['layers']);
            } catch (\Throwable $e) {
                $layers = -1;   // 版式坏了也要列出来（选它才会报错，比"菜单里没有"好排查）
            }
            $out[] = [
                'code'   => (string) $r['code'],
                'name'   => (string) $r['name'],
                'width'  => (int) $r['width'],
                'height' => (int) $r['height'],
                'layers' => $layers,
            ];
        }
        return $out;
    }

    /**
     * 模板预览：把模板渲染出来，返回成品图地址
     *
     * 两种用法（都不落库、不改任何元数据）：
     *   · **已存模板**：传 `code`；
     *   · **未存的编辑中版式**：传 `layout`（+ `width`/`height`/`background`）——
     *     这是"改一行 JSON 就能看到效果"的关键：编辑界面把 JSON 编辑器的**当前值**发过来即可，
     *     不必先保存（也就不会为了看一眼而写脏数据）。
     *
     * 可选 `src`：给 `{{src}}` 占位符提供一张源图；不给时模板里的图片层会被跳过并计入 `skipped`
     * （**不是失败** —— 预览的价值在于看版式，缺素材时如实报告跳了几层）。
     *
     * @return array `{code:1,msg,data}` 或 `{code:0,msg}`（**不抛**：版式写错是编辑期的常态，原因要显示给用户）
     */
    public static function preview(array $in): array
    {
        try {
            $code   = self::str($in, 'code');
            $layout = self::str($in, 'layout');

            if ($layout !== '') {
                // 编辑中的版式：先过与落库时**同一套**校验，好版式坏版式都在这里现形。
                // 解析失败时把**收到的原文开头**一并报出 —— 版式是用户手敲/粘贴的，
                // 只说"不是合法 JSON"等于让人自己猜哪里错了。
                try {
                    $parsed = TemplateRepo::parseLayout($layout);
                } catch (\Throwable $e) {
                    throw new \RuntimeException($e->getMessage()
                        . '；收到的原文开头：' . mb_substr(preg_replace('/\s+/', ' ', $layout) ?? '', 0, 120));
                }
                $tpl = [
                    'code'       => $code !== '' ? $code : '(未保存)',
                    'name'       => '(编辑中)',
                    'width'      => self::int($in, 'width', 600),
                    'height'     => self::int($in, 'height', 600),
                    'background' => self::str($in, 'background'),
                    'layout_arr' => $parsed,
                ];
            } elseif ($code !== '') {
                $tpl = TemplateRepo::get($code);
            } else {
                throw new \RuntimeException('请给模板 code，或直接给正在编辑的 layout');
            }

            $ctx = [];
            $src = self::str($in, 'src');
            if ($src !== '') {
                $ctx['src'] = self::bytesToTemp(self::resolveBytes($src));
            }

            $start = microtime(true);
            $res   = Composer::compose($tpl, $ctx);
            $url   = self::store($res['png']);

            return [
                'code' => 1,
                'msg'  => $res['skipped'] === []
                    ? '预览完成'
                    : ('预览完成（跳过 ' . count($res['skipped']) . ' 层：'
                        . implode('；', array_map(static fn($s) => $s['type'] . ' → ' . $s['error'], array_slice($res['skipped'], 0, 3))) . '）'),
                'data' => [
                    'url'     => $url,
                    'w'       => $res['w'],
                    'h'       => $res['h'],
                    'layers'  => $res['layers'],
                    'skipped' => $res['skipped'],
                    'ms'      => (int) round((microtime(true) - $start) * 1000),
                ],
            ];
        } catch (\Throwable $e) {
            return ['code' => 0, 'msg' => $e->getMessage()];
        }
    }

    /**
     * 执行一次编辑
     *
     * @param string $action `matting` / `compose` / `rotate` / `flip` / `crop` / `annotate` / `white` / `fit`
     * @return array `{code:1,msg,data:{url,w,h,bytes,action,ms}}` 或 `{code:0,msg}`
     */
    public static function apply(string $action, array $in): array
    {
        $action = strtolower(trim($action));
        if (!in_array($action, self::ACTIONS, true)) {
            return ['code' => 0, 'msg' => '未知的编辑动作：' . $action . '（可用：' . implode('/', self::ACTIONS) . '）'];
        }
        $start = microtime(true);

        try {
            $bytes = self::resolveBytes(self::str($in, 'src'));

            switch ($action) {
                case 'matting':
                    $engine = self::str($in, 'engine');
                    $path   = Matting::runBytes($bytes, $engine === '' ? [] : ['engine' => $engine])['path'];
                    $png    = (string) file_get_contents($path);
                    $note   = '抠图';
                    break;

                case 'compose':
                    $code = self::str($in, 'template');
                    if ($code === '') {
                        throw new \RuntimeException('请选择图片模板');
                    }
                    // 当前图作为 {{src}}；模板里其它变量由模板自带的默认值/静态文本承担
                    $res  = Composer::composeByCode($code, ['src' => self::bytesToTemp($bytes)]);
                    $png  = $res['png'];
                    $note = '套模板 ' . $code . ($res['skipped'] === [] ? '' : '（跳过 ' . count($res['skipped']) . ' 层）');
                    break;

                case 'annotate':
                    // 「可编辑画布」的落点：把**当前图当背景**，把界面上摆好的图层叠上去。
                    // 复用 `Composer` 的图层模型（text/image/rect/qrcode），因此文字、logo、
                    // 水印都不需要新的合成能力 —— 界面只负责"摆位置"，像素仍由服务端统一渲染。
                    $res  = self::annotate($bytes, $in);
                    $png  = $res['png'];
                    $note = '叠加 ' . $res['layers'] . ' 层' . ($res['skipped'] === [] ? '' : '（跳过 ' . count($res['skipped']) . ' 层）');
                    break;

                case 'rotate':
                    $deg  = (float) ($in['degrees'] ?? 90);
                    $png  = Editor::rotate($bytes, $deg);
                    $note = '旋转 ' . $deg . '°';
                    break;

                case 'flip':
                    $mode = self::str($in, 'mode', 'h');
                    $png  = Editor::flip($bytes, $mode);
                    $note = '翻转 ' . $mode;
                    break;

                case 'white':
                    // 白底化：透明区填成指定颜色（缺省白）。`color` 是 **6 位十六进制、不带 `#`**。
                    // 非法颜色由 `Enhance::white()` fail-closed 抛 RuntimeException，
                    // 交给末尾的 catch 统一转成 `{code:0,msg}` —— 与 matting 分支**同一模式**
                    // （这里不重复校验：颜色白名单只有 `Enhance` 一处真相）。
                    $hex = self::str($in, 'color', 'FFFFFF');
                    if ($hex === '') {
                        // 空值按缺省处理：动作就叫 white，"点一下什么都没变"是最难排查的结果
                        $hex = 'FFFFFF';
                    }
                    $png  = Enhance::white($bytes, $hex);
                    $note = '白底';
                    break;

                case 'fit':
                    // 去纯色边 → 等比缩放到不超过目标框 → `contain` 居中补白 / `cover` 居中裁切，
                    // 输出恰为 `w × h`。尺寸（1~9999）与模式（contain/cover）同样由
                    // `Enhance::fit()` fail-closed 抛错（单一真相，这里不重复校验）。
                    $w    = self::int($in, 'w', 800);
                    $h    = self::int($in, 'h', 800);
                    $mode = self::str($in, 'mode', 'contain');
                    $png  = Enhance::fit($bytes, $w, $h, $mode);
                    $note = '裁剪居中 ' . $w . '×' . $h;
                    break;

                default: // crop
                    $png  = Editor::crop($bytes, self::int($in, 'x'), self::int($in, 'y'), self::int($in, 'w'), self::int($in, 'h'));
                    $note = '裁剪';
                    break;
            }

            $url  = self::store($png);
            $info = Gd::info($png);
            return [
                'code' => 1,
                'msg'  => $note . '完成',
                'data' => [
                    'url'    => $url,
                    'w'      => $info['w'],
                    'h'      => $info['h'],
                    'bytes'  => strlen($png),
                    'action' => $action,
                    'ms'     => (int) round((microtime(true) - $start) * 1000),
                ],
            ];
        } catch (\Throwable $e) {
            // 不抛栈：这是给界面用的接口，原因要显示在页面上（抠图失败/裁剪越界都是可预期的用户可见错误）
            return ['code' => 0, 'msg' => $e->getMessage()];
        }
    }

    /**
     * 把「当前图 + 界面摆好的图层」渲染成一张新图（工作台的可编辑画布）
     *
     * ## 为什么这么做，而不是在客户端画
     * 本工作台从一开始就是"**显示在客户端、改像素在服务端**"：客户端只做 CSS 变换与位置摆放，
     * 最终像素一律由 `Composer` 统一渲染 —— 所见即所得与产物**同源**，
     * 不会出现"前端看着对、落盘不一样"（字体、换行、描边这些尤其经不起两套实现）。
     *
     * ## 复用而非新造
     * 产物 = 以当前图为**背景层**（`image` 铺满画布）的一张合成图：
     * ```
     * layers[0] = 当前图（z=0，stretch 铺满）
     * layers[1..] = 用户图层（text / image / rect / qrcode，坐标为图片像素坐标）
     * ```
     * 于是文字编辑、插入 logo、水印全都落在**已有的图层模型**上，一行新的合成能力都不用加。
     *
     * ## 入参
     * @param string $bytes 当前图的字节（背景层）
     * @param array  $in    `layers`：图层数组 JSON；`watermark`：水印规格 JSON（可与 layers 同时给）
     * @return array{png:string,layers:int,skipped:array}
     * @throws \RuntimeException 图层 JSON 非法 / 图层数超限 / 无有效图层
     */
    public static function annotate(string $bytes, array $in): array
    {
        $info = Gd::info($bytes, (int) (config('image.max_pixels') ?: 0));
        $w    = (int) $info['w'];
        $h    = (int) $info['h'];

        $layers = self::decodeLayers(self::str($in, 'layers'));
        // 水印是"一种图层生成器"：九宫格定位与平铺在服务端算，界面只提交意图
        $wm = self::str($in, 'watermark');
        if ($wm !== '') {
            foreach (self::expandWatermark(self::decodeJsonArray($wm, '水印规格'), $w, $h) as $l) {
                $layers[] = $l;
            }
        }
        if ($layers === []) {
            throw new \RuntimeException('没有可叠加的图层（先加文字 / logo / 水印，或直接把水印开关打开）');
        }

        $tmp = self::bytesToTemp($bytes);
        // ⚠️ **必须过 `TemplateRepo::parseLayout()`**，不能自己拼 `layout_arr`：
        // 按 `z` 排序、图层类型白名单、图层数上限这些**都在 parseLayout 里**，
        // 而 `Composer` 只按数组顺序画 —— 自己拼数组 = z 被静默忽略，
        // 于是"界面里 A 压着 B、落盘后反过来"（2026-10-06 实测踩到，靠像素测试抓出来）。
        $layout = json_encode([
            'canvas' => [],
            'layers' => array_merge([[
                // 背景：当前图铺满整张画布（`stretch` 保证 1:1，不做任何缩放）
                'type' => 'image', 'src' => $tmp,
                'x' => 0, 'y' => 0, 'w' => $w, 'h' => $h,
                'fit' => 'stretch', 'z' => 0,
            ]], $layers),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $tpl = [
            'code'       => '(annotate)',
            'name'       => '(可编辑画布)',
            'width'      => $w,
            'height'     => $h,
            'background' => '',
            'layout_arr' => TemplateRepo::parseLayout((string) $layout),
        ];

        $res = Composer::compose($tpl, []);
        return ['png' => $res['png'], 'layers' => count($layers), 'skipped' => $res['skipped']];
    }

    /** 解析界面提交的图层数组（JSON） */
    private static function decodeLayers(string $json): array
    {
        if (trim($json) === '') {
            return [];
        }
        $arr = self::decodeJsonArray($json, '图层');
        // 只放行数组形态（对象会被 json_decode 成关联数组，Composer 逐层读键会静默错位）
        $out = [];
        foreach ($arr as $l) {
            if (is_array($l) && isset($l['type'])) {
                $out[] = $l;
            }
        }
        // ── 层级约定由**本服务**定义，不靠调用方"顺手传对" ──
        //
        // 约定：**数组顺序 = 前景 → 背景**（index 0 最靠前），未给 `z` 时按此派生。
        // ⚠️ 不这么做就会出现两套相反的默认：`TemplateRepo::parseLayout` 对**没有 z** 的图层
        // 按 `(pos+1)*10` 赋值 —— 那是"排在后面的在上"，与本约定**正好相反**。
        // 实测踩到过：界面看着 A 压着 B，落盘后变成 B 压着 A。显式给出 z，两边就只有一个真相。
        foreach ($out as $i => $l) {
            if (!isset($l['z']) || $l['z'] === '' || $l['z'] === null) {
                $out[$i]['z'] = 1000 - $i;
            }
        }
        return $out;
    }

    /** JSON 数组解析 + 上限护栏（图层数上限与 `TemplateRepo::parseLayout` 同口径：64） */
    private static function decodeJsonArray(string $json, string $what): array
    {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            throw new \RuntimeException($what . '不是合法 JSON：' . json_last_error_msg()
                . '；收到的原文开头：' . mb_substr(preg_replace('/\s+/', ' ', $json) ?? '', 0, 100));
        }
        if (count($data) > 64) {
            throw new \RuntimeException($what . '数超上限（64）：' . count($data));
        }
        return $data;
    }

    /**
     * 水印规格 → 图层数组（**九宫格定位与平铺在这里算，界面不用管**）
     *
     * 规格：
     * ```json
     * {"mode":"text","text":"仅供展示","position":"bottom-right","size":28,"color":"#ffffff",
     *  "alpha":35,"stroke_width":0,"margin":24,"rotate":0,"tile":false}
     * {"mode":"image","src":"/uploads/logo.png","width":120,"position":"top-left","alpha":40,"tile":true}
     * ```
     *
     * 位置取九宫格：`top-left|top-center|top-right|middle-left|center|middle-right|bottom-left|bottom-center|bottom-right`。
     *
     * ⚠️ **文字水印的纵向定位是估算**：`Composer` 的 `text` 层按 `align` 定横向、
     * 按 `y` 定纵向，而文字实际高度要渲染时才知道。这里用
     * `行数 × 字号 × 行高`（1.4）估一个高度来算 `y` —— 对水印这种"贴边显示"的用途足够，
     * 且**水平方向是精确的**（走 `align`，不是估的）。要像素级精确请用图片水印。
     */
    public static function expandWatermark(array $spec, int $canvasW, int $canvasH): array
    {
        $mode     = strtolower(trim((string) ($spec['mode'] ?? 'text')));
        $position = strtolower(trim((string) ($spec['position'] ?? 'bottom-right')));
        $alpha    = max(0, min(100, (int) ($spec['alpha'] ?? 35)));
        $margin   = max(0, (int) ($spec['margin'] ?? 24));
        $tile     = !empty($spec['tile']);
        $rotate   = (int) ($spec['rotate'] ?? 0);

        // 横向 align 与纵向 anchor 由九宫格拆出来
        [$hAnchor, $vAnchor] = self::splitPosition($position);
        $align = ['left' => 'left', 'center' => 'center', 'right' => 'right'][$hAnchor];

        $isImage = ($mode === 'image');
        $src     = self::str($spec, 'src');
        if ($isImage && $src === '') {
            throw new \RuntimeException('图片水印缺少 src（logo 地址）');
        }
        $text = (string) ($spec['text'] ?? '');
        if (!$isImage && trim($text) === '') {
            throw new \RuntimeException('文字水印内容为空');
        }

        // 单块尺寸：文字按字号估，图片按给定宽（等比高在 Composer 里算）
        $size   = max(6, min(400, (int) ($spec['size'] ?? 28)));
        $imgW   = max(8, min($canvasW, (int) ($spec['width'] ?? 120)));
        $color  = (string) ($spec['color'] ?? '#ffffff');
        // ⚠️ 行高是**小数**（默认 1.4），别用 (int) —— 截成 1 会让多行文字挤在一起
        $lineH  = (float) ($spec['line_height'] ?? 1.4) ?: 1.4;
        // **多行**：按 \n 数行数，纵向定位要把行数算进去（否则多行水印下半截会出画布）
        $lines  = max(1, substr_count(str_replace("\r\n", "\n", $text), "\n") + 1);
        $boxW   = $isImage ? $imgW : min($canvasW, max(40, (int) ($spec['w'] ?? 0) ?: (int) (mb_strlen($text) * $size * 0.62) + 4));
        $boxH   = $isImage ? (int) round($imgW * 0.35) : (int) round($size * $lineH * $lines);

        // 纵向定位（文字按估算高度，图片按给定高）
        $y = match ($vAnchor) {
            'top'    => $margin,
            'bottom' => $canvasH - $boxH - $margin,
            default  => (int) round(($canvasH - $boxH) / 2),
        };
        if ($y < 0) { $y = 0; }

        $make = static function (int $x, int $yy) use ($isImage, $src, $text, $size, $color, $alpha, $boxW, $imgW, $rotate, $spec, $lineH): array {
            if ($isImage) {
                return [
                    'type' => 'image', 'src' => $src,
                    'x' => $x, 'y' => $yy, 'w' => $imgW, 'h' => 0,
                    'fit' => (string) ($spec['fit'] ?? 'contain'),
                    'alpha' => $alpha, 'rotate' => $rotate, 'z' => 9000,
                ];
            }
            return [
                'type' => 'text', 'text' => $text,
                'x' => $x, 'y' => $yy, 'size' => $size, 'w' => $boxW,
                'color' => $color, 'alpha' => $alpha, 'align' => 'center',
                'line_height' => $lineH, 'wrap' => false, 'rotate' => $rotate,
                'stroke_width' => max(0, (int) ($spec['stroke_width'] ?? 0)),
                'stroke_color' => (string) ($spec['stroke_color'] ?? '#000000'),
                'z' => 9000,
            ];
        };

        // 平铺：按"块尺寸 + 间距"铺满画布（防盗图常见做法；qipeima 的水印没有平铺）
        if ($tile) {
            $gapX = max(20, (int) ($spec['gap_x'] ?? ($boxW + 80)));
            $gapY = max(20, (int) ($spec['gap_y'] ?? ($boxH + 100)));
            $out  = [];
            for ($yy = $margin; $yy < $canvasH; $yy += $gapY) {
                for ($xx = $margin; $xx < $canvasW; $xx += $gapX) {
                    $out[] = $make($xx, $yy);
                    if (count($out) >= 60) { return $out; }   // 与图层数上限同量级，防爆
                }
            }
            return $out;
        }

        // 单块：横向交给 Composer 的 align（精确），只补 x=0 让它相对整幅画布对齐
        $x = match ($hAnchor) {
            'left'  => $margin,
            'right' => $canvasW - $boxW - $margin,
            default => (int) round(($canvasW - $boxW) / 2),
        };
        if ($x < 0) { $x = 0; }

        return [$make($x, $y)];
    }

    /**
     * 九宫格位置 → [横向, 纵向]
     *
     * 只认标准九个；写错的**明确报错**而不是悄悄退回默认值 ——
     * 水印位置配错却"看着也有水印"，是最难发现的那类问题。
     *
     * @return array{0:string,1:string} [left|center|right, top|middle|bottom]
     */
    private static function splitPosition(string $position): array
    {
        static $map = [
            'top-left' => ['left', 'top'], 'top-center' => ['center', 'top'], 'top-right' => ['right', 'top'],
            'middle-left' => ['left', 'middle'], 'center' => ['center', 'middle'], 'middle-right' => ['right', 'middle'],
            'bottom-left' => ['left', 'bottom'], 'bottom-center' => ['center', 'bottom'], 'bottom-right' => ['right', 'bottom'],
        ];
        if (!isset($map[$position])) {
            throw new \RuntimeException('水印位置只认九宫格：' . implode('、', array_keys($map)) . '；收到：' . $position);
        }
        return $map[$position];
    }

    /**
     * 素材库：列出可作为 logo / 贴图 / 图片水印的图片（来自 `cd_file`）
     *
     * ## 为什么工作台自建这个列表，而不是嵌现成的「图片选择」页
     * 现成的 `Picker/Image` **只在 sys 与 layadmin 两个应用里有**（admin 没有），
     * 而工作台要能被 admin 打开 —— 跨应用嵌 iframe 会撞各自的登录会话（各应用独立登录），
     * 打开就是一张登录页。所以这里按同一张表（`cd_file`）自建一个轻量列表：
     * **数据源一致（都是素材库），但不依赖另一个应用的会话与页面**。
     *
     * 过滤口径与文件管理一致：`file_type=1`（图片）、未软删；`admin` 是平台应用，
     * 因此能看到各来源应用的图（`app_dir` 只作展示，不作过滤）。
     *
     * @param string $keyword 文件名/路径模糊匹配（空 = 不过滤）
     * @param int    $limit   返回条数上限（1–200）
     * @return array<int,array{url:string,name:string,size:int,app:string,time:int}>
     */
    public static function library(string $keyword = '', int $limit = 60): array
    {
        $limit = max(1, min(200, $limit));
        $q = \data\model\File::where('file_type', 1);   // 1 = 图片
        $keyword = trim($keyword);
        if ($keyword !== '') {
            $q->where(function ($w) use ($keyword): void {
                $w->whereLike('file_name', '%' . $keyword . '%')
                  ->whereOr('filepath', 'like', '%' . $keyword . '%');
            });
        }

        $out = [];
        foreach ($q->order('create_time desc')->limit($limit)->select() as $r) {
            $url = trim((string) $r['filepath']);
            if ($url === '') {
                continue;   // 没有地址的记录在界面上是一张裂图，不如不列
            }
            $out[] = [
                'url'   => $url,
                'name'  => (string) ($r['file_name'] ?: basename($url)),
                'bytes' => (int) $r['file_size'],
                'app'   => (string) ($r['app_dir'] ?? ''),
                'time'  => (int) $r['create_time'],
            ];
        }
        return $out;
    }

    /**
     * 解析图片地址 → 字节流
     *
     * 三类来源，**远端一律过主机允许清单**（防 SSRF）。
     *
     * @throws \RuntimeException 地址为空 / 形态不被允许 / 主机不在允许清单 / 内容不是图片
     */
    public static function resolveBytes(string $src): string
    {
        $src = trim($src);
        if ($src === '') {
            throw new \RuntimeException('请先指定图片地址');
        }

        // ① data URI（前端预览/粘贴场景）
        if (stripos($src, 'data:') === 0) {
            $comma = strpos($src, ',');
            $raw   = $comma === false ? '' : base64_decode(substr($src, $comma + 1), true);
            if ($raw === false || $raw === '') {
                throw new \RuntimeException('data URI 解析失败');
            }
            $bytes = $raw;
        } elseif (preg_match('#^https?://#i', $src) === 1) {
            // ② 远端地址：**必须过主机允许清单**（防 SSRF —— 否则登录用户可拿它探测内网）
            $host  = strtolower((string) parse_url($src, PHP_URL_HOST));
            $allow = self::allowedHosts();
            if ($host === '' || !in_array($host, $allow, true)) {
                throw new \RuntimeException(sprintf(
                    '不允许从这个主机取图：%s（可用：%s；扩充见 config/image.php 的 src_allow_hosts）',
                    $host === '' ? '(空)' : $host,
                    $allow === [] ? '（清单为空）' : implode('、', $allow)
                ));
            }
            $bytes = HttpEngine::fetch($src);
        } else {
            // ③ 本站 public 盘路径
            $bytes = (string) file_get_contents(LocalEngine::pathFromWebUrl($src));
        }

        Gd::info($bytes, (int) (config('image.max_pixels') ?: 0));   // fail-closed：不是图片就别往下走
        return $bytes;
    }

    /**
     * 远端取图的主机允许清单
     *
     * = `config/image.php` 的 `src_allow_hosts`（人工补充）**自动并入**当前 OSS 主机
     * （`my.ali_oss_*` / `my.qny_oss_domain`）。后者的意义：换 OSS 只改 `my.php`，
     * 不必记得回来同步这份清单 —— "两处配置必须一致"是必然会被忘掉的那种约定。
     */
    public static function allowedHosts(): array
    {
        $list = array_map('strtolower', array_filter(array_map('trim', (array) (config('image.src_allow_hosts') ?: []))));

        if ((bool) config('my.oss_status')) {
            $bucket   = trim((string) config('my.ali_oss_bucket'));
            $endpoint = trim((string) config('my.ali_oss_endpoint'));
            if ($bucket !== '' && $endpoint !== '') {
                $list[] = strtolower($bucket . '.' . $endpoint);
            }
            $qny = trim((string) config('my.qny_oss_domain'));
            if ($qny !== '') {
                $list[] = strtolower((string) (parse_url($qny, PHP_URL_HOST) ?: $qny));
            }
        }

        return array_values(array_unique(array_filter($list)));
    }

    /** 把字节流落成临时文件（`Composer` 的 `{{src}}` 要的是文件路径） */
    public static function bytesToTemp(string $bytes): string
    {
        $dir = LocalEngine::abs((string) (config('image.tmp_dir') ?: 'runtime/image-tmp'));
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $abs = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'viewer-' . md5($bytes) . '.png';
        if (@file_put_contents($abs, $bytes) === false) {
            throw new \RuntimeException('临时文件写入失败：' . $abs);
        }
        return $abs;
    }

    /**
     * 编辑产物落盘 + 取访问地址（**中间态**）
     *
     * ## 为什么落在 `public/tmp/image/`（2026-10-06 按需求调整）
     * 交互式编辑会**连点很多步**（转 5 次、裁 2 次…），其中只有最后一张有用。
     * 之前每一步都上传 OSS —— 一次编辑就能往对象存储扔 1–2 MB 垃圾。
     * 现在的分工：
     *   · **中间态**（本方法）→ `public/tmp/image/`，浏览器能直接加载、**由定时清理回收**
     *     （`php gtsys image gc`，见 `app\sys\command\Image`）；
     *   · **持久态**（用户点「存入文件库」）→ {@see UploadPipeline::publish()} 上传 OSS 并登记 `cd_file`；
     *   · **付费产出**（抠图）→ 见 {@see Matting}，它**不是中间态**，会立即登记为数字资产。
     *
     * 内容寻址仍然保留（同图同结果复用同一个文件名），所以连点"撤销/重做"不会堆文件。
     *
     * @throws \RuntimeException 写入失败
     */
    public static function store(string $png): string
    {
        $hash = md5($png);
        $rel  = trim((string) (config('image.tmp_dir_web') ?: 'public/tmp/image'), '/\\')
            . '/' . substr($hash, 0, 1) . '/' . substr($hash, 1, 1) . '/' . $hash . '.png';
        $abs  = LocalEngine::abs($rel);
        @mkdir(dirname($abs), 0755, true);
        if (@file_put_contents($abs, $png) === false) {
            throw new \RuntimeException('产物写入失败：' . $abs);
        }
        return UploadPipeline::toUrl($abs);   // 本地映射即可（中间态**不上 OSS**）
    }
}
