<?php
namespace base\image;

use think\facade\Log;

/**
 * 上传后处理管道：把刚上传的图片按配置做**抠图**与/或**套模板合成**
 *
 * ## 与 qipeima 的对照（这一层正是它最混乱的地方）
 *
 * | 课题 | qipeima | 本类 |
 * |---|---|---|
 * | 触发点 | 混在**读图**入口 `ImageService::show()` 里 —— 一次 GET 就产生副作用（抠图 + 上传 OSS + 扣费），破坏 GET 幂等 | **只挂在上传写入口**，只处理"刚刚传上来的这一张" |
 * | 失败 | 静默返回原图，且**照样扣费**（`return $path`） | 返回 `derived=false` + **可读的 reason**，并 `Log::error`；不静默 |
 * | 扣费 | 写进图像服务、返回值不校验 | **本类不涉及任何计费**（计费是调用方的策略） |
 * | 顺序 | 固定层序写死在渲染函数里 | 明确两步：**先抠图（得到透明底）→ 再合成（把透明底当 src）** |
 *
 * ## 为什么不抛异常
 * 上传本身已经成功（文件已落盘），后处理失败**不该让整次上传失败** ——
 * 那会让用户丢掉刚传的文件。故契约是"尽力而为 + 显式回执"：
 * `derived=false` 且 `reason` 非空，调用方据此给用户提示或记告警。
 * （注意与"静默降级"的区别：这里**有明确回执**，不是假装成功。）
 */
final class UploadPipeline
{
    /** 上传 URL / 配置里承载后处理指令的参数名（单值、无 `&`，见 parseOp 注释） */
    public const OP_PARAM = 'imgop';

    /**
     * 解析后处理指令串
     *
     * 形态：`matting:<引擎>;white:<RRGGBB>;fit:<WxH>;template:<模板code>`
     * （分号分段、冒号分键值，**段内不得含 `&`**）。
     *
     * **为什么不用 `?matting=x&template=y` 两个 query 参数**：`public/admin/js/upload.js:190`
     * 有一句 `var urlarr = uploadUrl.split('&')` —— 上传地址是 `本地上传&OSS取令牌&域名` 的
     * 组合串。多一个 `&` 会让 `urlarr[1]` 变成 `template=y`（真值），前端误判为 OSS 模式而去
     * 请求一个不存在的令牌接口。故指令必须是**不带 `&` 的单个参数**。
     *
     * 取值一律走**严格字符白名单**：非法片段直接忽略（配置写错不该让上传崩）。
     *   · `matting` / `template`：`[A-Za-z0-9_-]{1,64}`；
     *   · `white`：`^[0-9A-Fa-f]{6}$`（6 位十六进制、**不带 `#`**）或 `none`；
     *   · `fit` / `fitc`：`^[1-9][0-9]{1,3}x[1-9][0-9]{1,3}$`（小写 `x`，宽高各 2~4 位）。
     *
     * **返回结构是"按需附加"**：空串或只含 `matting`/`template` 时，返回结构与历史**逐键一致**
     * （不会凭空多出 `white`/`fit` 空键，既有调用方与精确断言零漂移）；只有指令串里真的出现
     * `white`/`fit`/`fitc` 段时，才附加对应键：
     * ```php
     * ['matting'=>'', 'template'=>'', 'white'=>'FFFFFF',
     *  'fit'=>['w'=>800,'h'=>800,'mode'=>'contain'], 'fitc'=>false]
     * ```
     * `fit`/`fitc` 同时出现时**后出现的段生效**（`fitc` = cover、`fit` = contain）。
     *
     * @return array{matting:string,template:string,white?:string,fit?:array{w:int,h:int,mode:string},fitc?:bool}
     *         空串 = 该项不启用
     */
    public static function parseOp(string $op): array
    {
        // 兼容优先：先按历史两键起手，新键只在指令串真的出现时才附加（见方法注释）
        $out = ['matting' => '', 'template' => ''];
        foreach (explode(';', trim($op)) as $seg) {
            $seg = trim($seg);
            if ($seg === '' || !str_contains($seg, ':')) {
                continue;
            }
            [$k, $v] = explode(':', $seg, 2);
            $k = strtolower(trim($k));
            $v = trim($v);

            // 白底：6 位十六进制（不带 #）；`none` 表示显式关闭（保留键，便于"请求覆盖全局配置"）
            if ($k === 'white') {
                if (strcasecmp($v, 'none') === 0) {
                    $out['white'] = '';
                } elseif (preg_match('/^[0-9A-Fa-f]{6}$/', $v) === 1) {
                    $out['white'] = strtoupper($v);
                } else {
                    continue;   // 非法（如带了 #）→ 忽略该段
                }
                continue;
            }

            // 裁剪/统一尺寸：`fitc` = cover、`fit` = contain
            if ($k === 'fit' || $k === 'fitc') {
                if (preg_match('/^([1-9][0-9]{1,3})x([1-9][0-9]{1,3})$/', $v, $m) !== 1) {
                    continue;
                }
                $out['fit']  = ['w' => (int) $m[1], 'h' => (int) $m[2], 'mode' => $k === 'fitc' ? 'cover' : 'contain'];
                $out['fitc'] = $k === 'fitc';
                continue;
            }

            // 历史两键：沿用既有白名单，行为不变
            if (!isset($out[$k]) || preg_match('/^[A-Za-z0-9_-]{1,64}$/', $v) !== 1) {
                continue;
            }
            $out[$k] = $v;
        }
        return $out;
    }

    /**
     * 执行后处理
     *
     * 顺序**固定**（不可调）：`matting`（透明底）→ `white`（白底化）→ `fit`/`fitc`（去边+缩放居中）
     * → `template`（套版，吃处理后的主体）。为什么白底必须在裁剪前：`fit` 的 contain 补边色是白
     * `#FFFFFF`，与白底同色才能连成一片，避免"白底 + 异色边"的割裂。
     *
     * 失败语义（与成功路径分开对待，别一刀切）：
     *   · `matting` / `template` 失败：链断了（前者后面没有透明底可用，后者是最终产物），
     *     按既有逻辑立即返回 `derived=false`；
     *   · `white` / `fit` 失败：**不中断整链** —— 记 reason、回退到上一步产物，继续后面的步骤。
     *     白底失败不该把已经抠好的主体一起丢掉；裁剪失败也不该丢掉白底结果。
     *     全部步骤都失败时仍返回原图（`derived=false`）。
     *
     * @param string $originUrl 上传返回的**访问地址**（本地模式形如 `/uploads/202610/x.jpg`；OSS 模式是完整 URL）
     * @param array  $opt       `matting` 引擎名 / `template` 模板 code / `context` 合成变量（可选）/
     *                          `white` 6 位十六进制（不带 #）/ `fit` 目标尺寸（`['w'=>..,'h'=>..,'mode'=>..]`
     *                          或 `"800x800"`）/ `fitc` true=cover /
     *                          `local_path` **刚上传文件的本地绝对路径**（服务端上传模式下由调用方传入；
     *                          这是 OSS 模式唯一能拿到源图字节的途径）
     * @return array{url:string,origin:string,derived:bool,op:string,reason:string,ms:int}
     *         `url` 是最终应写进字段的值；`derived=false` 时它与 `origin` 相同
     */
    public static function apply(string $originUrl, array $opt = []): array
    {
        $start    = microtime(true);
        $matting  = trim((string) ($opt['matting'] ?? ''));
        $template = trim((string) ($opt['template'] ?? ''));

        // 白底：非法值/`none` 一律视为不启用（parseOp 已忽略非法段，这里兜住直接调用）
        $white = trim((string) ($opt['white'] ?? ''));
        if ($white !== '' && (strcasecmp($white, 'none') === 0
            || preg_match('/^[0-9A-Fa-f]{6}$/', $white) !== 1)) {
            $white = '';
        } elseif ($white !== '') {
            $white = strtoupper($white);
        }

        // 裁剪：兼容 `parseOp()` 的 `fit` 数组与直接传 `"800x800"` 两种形态；模式非法回落 contain
        $fitW    = 0;
        $fitH    = 0;
        $fitMode = 'contain';
        $fitSpec = $opt['fit'] ?? null;
        if (is_array($fitSpec)) {
            $fitW    = (int) ($fitSpec['w'] ?? 0);
            $fitH    = (int) ($fitSpec['h'] ?? 0);
            $fitMode = strtolower((string) ($fitSpec['mode'] ?? 'contain')) === 'cover' ? 'cover' : 'contain';
        } elseif (is_string($fitSpec)
            && preg_match('/^([1-9][0-9]{1,3})x([1-9][0-9]{1,3})$/', trim($fitSpec), $m) === 1) {
            $fitW = (int) $m[1];
            $fitH = (int) $m[2];
        }
        if (!empty($opt['fitc'])) {
            $fitMode = 'cover';   // `fitc` 是显式的 cover 意图，优先于 fit.mode
        }
        if ($fitW < 1 || $fitH < 1 || $fitW > 9999 || $fitH > 9999) {
            $fitW = $fitH = 0;   // 尺寸非法 → 整段忽略
        }
        $hasFit = $fitW > 0;

        $base = [
            'url'     => $originUrl,
            'origin'  => $originUrl,
            'derived' => false,
            'op'      => 'none',
            'reason'  => '',
            'ms'      => 0,
        ];
        if ($matting === '' && $template === '' && $white === '' && !$hasFit) {
            return $base;
        }
        // 本层要做事了，先把 op 标上（失败回执里也有个"想做的是什么"）
        $labels = [];
        if ($matting !== '') {
            $labels[] = Matting::OP;
        }
        if ($white !== '') {
            $labels[] = 'white';
        }
        if ($hasFit) {
            $labels[] = $fitMode === 'cover' ? 'fitc' : 'fit';
        }
        if ($template !== '') {
            $labels[] = 'compose';
        }
        $base['op'] = implode('+', $labels);

        // ── 源图定位：本地临时文件优先，其次从访问地址反解 ──
        $srcAbs = '';
        $local  = trim((string) ($opt['local_path'] ?? ''));
        if ($local !== '' && is_file($local)) {
            $srcAbs = $local;
        } else {
            try {
                $srcAbs = LocalEngine::pathFromWebUrl($originUrl);
            } catch (\Throwable $e) {
                $base['reason'] = '后处理需要服务端持有源图，但既没拿到本地临时文件、也无法从访问地址反解：'
                    . $e->getMessage() . '（客户端直传 OSS 时文件不经过服务端，无法后处理）';
                Log::warning('[image] 上传后处理跳过：' . $base['reason']);
                return $base;
            }
        }
        if (!is_file($srcAbs)) {
            $base['reason'] = '源图在本地找不到：' . $srcAbs;
            Log::error('[image] 上传后处理跳过：' . $base['reason']);
            return $base;
        }

        /**
         * 白底/裁剪产物落盘（内容寻址，与 Matting/Composer 的路径风格一致）
         *
         * 为什么落在 `image.out_dir` 而不是 `runtime/` 或 `public/tmp/`：
         * 字段里要存的是**长期可访问**的地址，临时目录会被清理（`toUrl()` 也会把它当中间态）。
         * 内容寻址（md5）顺带获得去重：同一张图同一组参数重复处理不会堆文件。
         */
        $persist = static function (string $png): string {
            $hash = md5($png);
            $dir  = trim((string) (config('image.out_dir') ?: 'public/uploads/image'), '/\\');
            $rel  = $dir . '/enhance/' . substr($hash, 0, 1) . '/' . substr($hash, 1, 1) . '/' . $hash . '.png';
            $dst  = LocalEngine::abs($rel);
            @mkdir(dirname($dst), 0755, true);
            if (@file_put_contents($dst, $png) === false) {
                throw new \RuntimeException('白底/裁剪产物写入失败：' . $dst);
            }
            return $dst;
        };

        $current = $srcAbs;
        $ops     = [];
        $reasons = [];
        $pending = null;    // white/fit 产物先在内存里传递，最后统一落盘（避免中间态文件）
        $derived = false;

        // ① 抠图（透明底）
        if ($matting !== '') {
            try {
                $res     = Matting::runFile($current, ['engine' => $matting]);
                $current = $res['path'];
                $ops[]   = 'matting:' . $matting . ($res['cached'] ? '(cached)' : '');
                $derived = true;
            } catch (\Throwable $e) {
                $base['reason'] = '抠图失败：' . $e->getMessage();
                Log::error('[image] 上传后处理·抠图失败：' . $base['reason']);
                return $base;
            }
        }

        // ② 白底化（透明区填色）。失败**不中断**：记 reason，继续用上一步产物
        if ($white !== '') {
            try {
                $bytes = $pending;
                if ($bytes === null) {
                    $bytes = @file_get_contents($current);
                    if ($bytes === false) {
                        throw new \RuntimeException('读取上一步产物失败：' . $current);
                    }
                }
                $pending = Enhance::white($bytes, $white);
                $ops[]   = 'white:' . $white;
                $derived = true;
            } catch (\Throwable $e) {
                $reasons[] = '白底失败：' . $e->getMessage() . '（已回退到上一步产物）';
                Log::warning('[image] 上传后处理·白底失败（继续后续步骤）：' . $e->getMessage());
            }
        }

        // ③ 裁剪居中/统一尺寸。同样失败**不中断**：退回上一步产物，模板仍可用
        if ($hasFit) {
            try {
                $bytes = $pending;
                if ($bytes === null) {
                    $bytes = @file_get_contents($current);
                    if ($bytes === false) {
                        throw new \RuntimeException('读取上一步产物失败：' . $current);
                    }
                }
                $pending = Enhance::fit($bytes, $fitW, $fitH, $fitMode);
                $ops[]   = ($fitMode === 'cover' ? 'fitc' : 'fit') . ':' . $fitW . 'x' . $fitH;
                $derived = true;
            } catch (\Throwable $e) {
                $reasons[] = '裁剪失败：' . $e->getMessage() . '（已回退到上一步产物）';
                Log::warning('[image] 上传后处理·裁剪失败（继续后续步骤）：' . $e->getMessage());
            }
        }

        // ④ 合成（把上一步的产物当 src）。模板要吃文件路径 → 先把内存里的 enhance 产物落盘
        if ($template !== '') {
            try {
                if ($pending !== null) {
                    $current = $persist($pending);
                    $pending = null;
                }
                $tpl = TemplateRepo::get($template);
                $ctx = (array) ($opt['context'] ?? []);
                $ctx['src'] = $current;                 // 约定：模板里的 {{src}} = 当前图（处理后的主体）
                $cmp = Composer::compose($tpl, $ctx);
                $hash = md5($cmp['png']);
                $rel  = Composer::relPath($template, $hash);
                $dst  = LocalEngine::abs($rel);
                @mkdir(dirname($dst), 0755, true);
                if (@file_put_contents($dst, $cmp['png']) === false) {
                    throw new \RuntimeException('成品写入失败：' . $dst);
                }
                $current = $dst;
                $ops[]   = 'compose:' . $template . (($cmp['skipped'] ?? []) === []
                    ? '' : '(' . count($cmp['skipped']) . ' 层跳过)');
                $derived = true;
                if (!empty($cmp['skipped'])) {
                    Log::warning('[image] 合成有跳过图层：' . json_encode($cmp['skipped'], JSON_UNESCAPED_UNICODE));
                }
            } catch (\Throwable $e) {
                $base['reason'] = '合成失败：' . $e->getMessage();
                Log::error('[image] 上传后处理·合成失败：' . $base['reason']);
                return $base;
            }
        }

        // 没有模板时，enhance 产物是最终结果 → 在此落盘
        if ($pending !== null) {
            try {
                $current = $persist($pending);
                $pending = null;
            } catch (\Throwable $e) {
                $base['reason'] = '派生产物写入失败：' . $e->getMessage();
                Log::error('[image] 上传后处理：' . $base['reason']);
                return $base;
            }
        }

        // 全部步骤都失败 → 老老实实返回原图（derived=false + 可读 reason）
        if (!$derived) {
            $base['reason'] = implode('；', $reasons);
            Log::warning('[image] 上传后处理未产生任何产物：' . $base['reason']);
            return $base;
        }

        // ── 派生物 → 访问地址：在 public 盘内就直接映射，否则按当前存储策略上传 ──
        try {
            $url = self::toUrl($current);
        } catch (\Throwable $e) {
            $base['reason'] = '派生物拿不到访问地址：' . $e->getMessage();
            Log::error('[image] 上传后处理：' . $base['reason']);
            return $base;
        }

        return [
            'url'     => $url,
            'origin'  => $originUrl,
            'derived' => true,
            'op'      => implode('>', $ops),
            // 部分成功（如白底失败但裁剪成功）也要把失败原因回执出去，不能假装全绿
            'reason'  => implode('；', $reasons),
            'ms'      => (int) round((microtime(true) - $start) * 1000),
        ];
    }

    /**
     * OSS 上传器（**替身注入点**）
     *
     * 为什么需要：`toUrl()` / `publish()` 在启用 OSS 时会真调 `OssService::OssUpload()` ——
     * 单元测试一旦走到那条分支，就会**往真实 bucket 写对象**（2026-10-06 实测：
     * `ImageUploadPipelineTest` 跑一次传 3 个 PNG 到生产 bucket）。
     * 测试本不该有外部副作用，更不该往生产对象存储写东西。
     *
     * 用法（测试里）：
     * ```php
     * UploadPipeline::setOssUploader(fn(array $a) => 'https://oss.test/' . basename($a['tmp_name']));
     * // tearDown 里还原
     * UploadPipeline::setOssUploader(null);
     * ```
     * 与 `EngineFactory` 的 transport 注入同一手法（本仓既有约定）。
     */
    protected static ?\Closure $ossUploader = null;

    /** 注入 OSS 上传替身（null = 还原为真实 `OssService::OssUpload`） */
    public static function setOssUploader(?callable $fn): void
    {
        self::$ossUploader = $fn === null ? null : \Closure::fromCallable($fn);
    }

    /** 走 OSS 上传（有替身用替身，否则真上传） */
    protected static function ossUpload(string $absPath): string
    {
        if (self::$ossUploader !== null) {
            return (string) (self::$ossUploader)([
                'tmp_name'  => $absPath,
                'extension' => (string) pathinfo($absPath, PATHINFO_EXTENSION),
            ]);
        }
        return \utils\oss\OssService::OssUpload([
            'tmp_name'  => $absPath,
            'extension' => (string) pathinfo($absPath, PATHINFO_EXTENSION),
        ]);
    }

    /**
     * 本地文件 → 访问地址
     *
     * 两条路（**与项目当前的存储策略保持一致**，而不是二选一写死）：
     *   · 文件已落在 public 盘内 → {@see LocalEngine::webUrl()} 直接映射（本地模式）；
     *   · 否则若启用 OSS（`my.oss_status`）→ 走 `OssService::OssUpload()` 上传后取 URL（服务端上传模式）。
     * 两条都不通 → 抛（**不返回本地路径**：字段里存一个浏览器打不开的路径 = 裂图，比报错更糟）。
     *
     * 公开给"编辑产物落盘"复用（图像查看/编辑器），**不要在别处再写一份** ——
     * 存储策略一旦改（本地↔OSS），散落的实现会各错一半。
     *
     * @throws \RuntimeException 无法得到可访问地址
     */
    public static function toUrl(string $absPath): string
    {
        try {
            return LocalEngine::webUrl($absPath);
        } catch (\Throwable $e) {
            // 不在 public **盘根**内 → 先看是不是编辑中间态（`public/tmp/image`：
            // 在 web 根 `public/` 下、但不在盘根 `public/uploads` 内）。
            // **必须放在 OSS 分支之前**：中间态绝不该上传对象存储（那是花钱的地方，
            // 而中间态 90% 是点了就废的过渡图）。
            $tmp = LocalEngine::tmpWebUrl($absPath);
            if ($tmp !== '') {
                return $tmp;
            }
        }
        if ((bool) config('my.oss_status')) {
            $url = self::ossUpload($absPath);
            if (!is_string($url) || $url === '') {
                throw new \RuntimeException('OSS 上传返回空地址');
            }
            return $url;
        }
        throw new \RuntimeException('产物不在 public 盘内，且未启用 OSS，拿不到访问地址：' . $absPath);
    }

    /**
     * 取一份**持久副本**的地址（与 {@see toUrl()} 的语义**不同**，别混用）
     *
     * | 方法 | 语义 |
     * |---|---|
     * | `toUrl()` | "这个文件**现在**怎么访问" —— 先试本地映射，在 public 盘内就返回本地路径（**可能指向临时目录**） |
     * | `publish()` | "**明确要一份长期保存的副本**" —— 启用 OSS 就上传并返回 OSS 地址，否则返回本站 web 路径 |
     *
     * 为什么必须分开：编辑产物现在落 `public/tmp/image/`（会被定时清理），
     * 若"存入文件库"时用 `toUrl()`，登记进去的就是一个**明天会被清掉的临时地址** ——
     * 库里留一条打不开的记录，比报错更糟。
     *
     * @throws \RuntimeException 文件不存在 / OSS 上传返回空
     */
    public static function publish(string $absPath): string
    {
        if (!is_file($absPath)) {
            throw new \RuntimeException('文件不存在，无法取得持久副本：' . $absPath);
        }
        if ((bool) config('my.oss_status')) {
            $url = self::ossUpload($absPath);
            if (!is_string($url) || $url === '') {
                throw new \RuntimeException('OSS 上传返回空地址');
            }
            return $url;
        }
        return LocalEngine::webUrl($absPath);
    }

    /**
     * 从**字段配置**派生指令串（生成器与字段模板的**唯一口径**）
     *
     * 输入是 `cd_field.config` 的原文（JSON 分支），形态：
     * ```json
     * {"type":"image","matting":"default","white":"FFFFFF","fit":"800x800","template":"demo_product"}
     * ```
     * 输出形如 `matting:default;white:FFFFFF;fit:800x800;template:demo_product`（无配置则空串）。
     *
     * **段序固定为 管道执行序**：`matting` → `white` → `fit`/`fitc` → `template`。
     * 指令串本身不驱动执行（`apply()` 里顺序写死），但让产物可读、也方便排障时一眼看出"白底在裁剪前"。
     *
     * ⚠️ **单源约定**：取值口径只在此处实现一份 —— `ViewScriptTrait::uploadUrlExpr()`（上传初始化）
     * 与 `view/field/image.php`（选完素材重建上传控件）都必须调它，避免两处各写一份后漂移。
     *
     * 三条边界：非 JSON 形态（`''`/`file`/`image`）→ 空串；`"type":"file"` → 空串（只有图片才有此语义）；
     * 值不过**严格字符白名单** → 忽略该片段（配置写错不该让页面崩或让生成中止）。
     *
     * 新键口径（与设计定稿一致）：
     *   · `white`：`^[0-9A-Fa-f]{6}$`，**不带 `#`**（`#` 会被白名单判非法而静默丢弃）；空/none = 不白底；
     *   · `fit`：`WxH`（小写 x，宽高各 2~4 位）= contain；`fitc` 同形 = cover。
     *     两者同时配置时 **`fitc` 优先**（cover 是更强的显式意图）。
     *
     * @param mixed $config cd_field.config 原文
     * @return string 指令串（空串 = 不启用）
     */
    public static function opFromFieldConfig($config): string
    {
        $raw = trim((string) $config);
        if ($raw === '' || $raw[0] !== '{') {
            return '';
        }
        $cfg = json_decode($raw, true);
        if (!is_array($cfg)) {
            return '';   // 坏 JSON 由写入期闸门拦（FieldService::assertConfigShape）
        }
        if (strtolower(trim((string) ($cfg['type'] ?? ''))) === 'file') {
            return '';
        }
        $op = [];

        // ① 抠图（历史键，取值白名单保持原样）
        $matting = trim((string) ($cfg['matting'] ?? ''));
        if ($matting !== '' && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $matting) === 1) {
            $op[] = 'matting:' . $matting;
        }

        // ② 白底（新增）：值不带 #；空或 none 视为不启用
        $white = trim((string) ($cfg['white'] ?? ''));
        if ($white !== '' && strcasecmp($white, 'none') !== 0
            && preg_match('/^[0-9A-Fa-f]{6}$/', $white) === 1) {
            $op[] = 'white:' . strtoupper($white);
        }

        // ③ 裁剪/统一尺寸（新增）：fitc 优先于 fit；形状非法就整段忽略
        foreach (['fitc', 'fit'] as $key) {
            $fit = trim((string) ($cfg[$key] ?? ''));
            if (preg_match('/^[1-9][0-9]{1,3}x[1-9][0-9]{1,3}$/', $fit) === 1) {
                $op[] = $key . ':' . $fit;
                break;
            }
        }

        // ④ 套模板（历史键，固定最后：模板要吃处理后的主体）
        $template = trim((string) ($cfg['template'] ?? ''));
        if ($template !== '' && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $template) === 1) {
            $op[] = 'template:' . $template;
        }

        return implode(';', $op);
    }

    /**
     * 由**字段配置**派生上传地址表达式（生成器侧的唯一入口）
     *
     * 返回可直接写进 `fragment/uploader_row.php` 的值：
     * · 未配置 → `{:getUploadServerUrl()}`（**与接线前逐字节一致**，存量视图零漂移）；
     * · 已配置 → `{:getUploadServerUrl()}?imgop=matting:x;template:y`。
     *
     * `{:getUploadServerUrl()}` 是 TP 模板的"执行函数"语法，在**视图渲染期**求值，
     * 因此这里必须原样带上它，不能提前展开成具体地址（OSS/本地分支由它自己判）。
     *
     * @param mixed $config cd_field.config 原文
     */
    public static function uploadUrlExpr($config): string
    {
        $default = '{:getUploadServerUrl()}';
        $op = self::opFromFieldConfig($config);
        return $op === '' ? $default : $default . '?imgop=' . $op;
    }

    /**
     * 取本次上传应使用的后处理指令：**请求参数优先，其次全局配置**
     *
     * 全局配置（`config/image.php` 的 `upload`）是"给所有上传图片统一开一道处理"的开关；
     * 请求参数（字段控件带的 `?imgop=`）用于单字段覆盖。两者都空 → 不处理（默认行为不变）。
     *
     * ⚠️ 这里必须认得**全部四种段**（matting / template / white / fit·fitc）：
     * 控制器只把本方法的返回值传给 `apply()`，若只认前两者，字段里配的 white/fit 会在
     * "请求 → apply"这一步被整个丢掉（表现为"配了但不生效"，最难查）。
     * 判断"请求是否给了指令"用 `array_key_exists` 而不是值非空 —— `white:none` 是
     * **显式关闭**，也要能覆盖全局配置里的白底。
     *
     * @param string $requestOp 请求里 `imgop` 的原始值（空=未指定）
     */
    public static function resolveOp(string $requestOp): array
    {
        $fromReq = self::parseOp($requestOp);
        // I6：付费第三方操作（目前只有 matting）不允许由请求参数“新增”。
        // 任何登录用户改一下上传 URL 就能让服务端替他调付费抠图 —— 这是成本滥用面，不是功能。
        // 默认只认服务端全局配置（config/image.php 的 upload.matting）；
        // 确需字段级触发时，显式打开 image.upload.allow_paid_from_request 并接受该风险。
        // 白底 / 裁剪 是本地 GD 计算，不收费，不受本开关限制。
        if ($fromReq['matting'] !== '' && !config('image.upload.allow_paid_from_request', false)) {
            Log::warning('[image] 请求 imgop 携带 matting 已被忽略（image.upload.allow_paid_from_request=false）');
            $fromReq['matting'] = '';
        }
        if ($fromReq['matting'] !== '' || $fromReq['template'] !== ''
            || array_key_exists('white', $fromReq) || array_key_exists('fit', $fromReq)) {
            return $fromReq;
        }
        $cfg = (array) (config('image.upload') ?: []);

        // 历史两键：取值口径保持原样（trim、不做白名单），避免改变既有全局配置行为
        $out = [
            'matting'  => trim((string) ($cfg['matting'] ?? '')),
            'template' => trim((string) ($cfg['template'] ?? '')),
        ];

        // 白底：与 opFromFieldConfig 同口径（6 位十六进制、不带 #；空/none = 不启用）
        $white = trim((string) ($cfg['white'] ?? ''));
        if ($white !== '' && strcasecmp($white, 'none') !== 0
            && preg_match('/^[0-9A-Fa-f]{6}$/', $white) === 1) {
            $out['white'] = strtoupper($white);
        }

        // 裁剪：fitc 优先于 fit（与字段配置派生同一口径）
        foreach (['fitc', 'fit'] as $key) {
            $fit = trim((string) ($cfg[$key] ?? ''));
            if (preg_match('/^([1-9][0-9]{1,3})x([1-9][0-9]{1,3})$/', $fit, $m) === 1) {
                $out['fit']  = ['w' => (int) $m[1], 'h' => (int) $m[2], 'mode' => $key === 'fitc' ? 'cover' : 'contain'];
                $out['fitc'] = $key === 'fitc';
                break;
            }
        }
        return $out;
    }
}
