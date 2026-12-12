<?php
namespace base\image;

use data\model\ImageAsset;
use think\facade\Log;

/**
 * 抠图编排（缓存 / 去重 / 状态机 / 失败留痕）
 *
 * ## 与 qipeima 的四条正面对撞（每条都是它踩过的坑）
 *
 * | 课题 | qipeima 的做法 | 本类 |
 * |---|---|---|
 * | 去重键 | `cd_pic_png.pic_id`（**按记录 id**，同图多行各抠一次、各扣一次费） | `dedup_key = md5(源图指纹 + 操作 + 引擎指纹 + 模板指纹)`，**按内容**，且有唯一索引 |
 * | 并发 | `INSERT IGNORE` 占位 + 后到者 `sleep(3)` 再重抠一次 → 付费引擎被 **N 倍放大** | 唯一键 + 四态状态机；后到者**立刻拿到"处理中"异常**，不睡不重抠 |
 * | 失败 | `if ($picstr === 0)`（恒不为真）→ 错误体当图片存库并扣费；中毒行**永不清理** | 显式 `status=failed` + `error` 留痕；再次调用**快速失败**（不重复烧钱），`force=true` 才重试 |
 * | 可观测 | 无任何日志，失败只能 `var_dump` | 每次调用记 `engine/耗时/字节/cached`，失败落 `Log::error` |
 *
 * ## 不做的事（刻意）
 *   · **不扣费**：qipeima 把 `CompanyService::op_money()` 写进图像服务并跨层 `use app\admin\...`
 *     （`ImageService.php:1826`）。计费是业务策略，应放在**调用方**；本类只回执事实（字节数/耗时/是否命中缓存）。
 *   · **不阻塞等待**：没有 `sleep()`。需要异步时由调用方投递队列（`think-worker` 已在依赖里）。
 */
final class Matting
{
    /** 操作标识（写进 `cd_image_asset.op`，也是 dedup_key 的组成） */
    public const OP = 'matting';

    /** 状态机：0 待处理 / 1 处理中 / 2 完成 / 3 失败 */
    public const STATUS_PENDING  = 0;
    public const STATUS_RUNNING  = 1;
    public const STATUS_DONE     = 2;
    public const STATUS_FAILED   = 3;

    /** @var callable|null 计量回调（见 {@see meter()}） */
    private static $meter = null;

    /**
     * 注册**计量回调** —— 计费的**唯一挂载点**（本服务不实现任何计费策略）
     *
     * ## 为什么计费不能写在这里
     * 来源项目把 `CompanyService::op_money()` 直接写进图像服务（`ImageService.php:1826`），
     * 结果有两重病：① 图像服务跨层依赖业务；② **扣费点不看返回值** ——
     * 请求失败、错误体被当图片存库时**照扣不误**，等于终身逃费/乱扣费。
     *
     * ## 本回调的结构性保证
     * · **只在真的调用了引擎、且产物已落盘成功后触发** —— 缓存命中不触发（不重复计费）、
     *   抛异常不触发（**失败必然不计费**，无需调用方自己判）；
     * · 回调拿到的 `$usage` 里 `cached=false` 恒成立，`ms`/`bytes`/`engine` 都是**事实值**；
     * · 回调抛出的异常会被本类**吞掉并记日志** —— 计量失败不该让用户丢图
     *   （反向：绝不能像来源项目那样让"计费异常"掩盖"处理失败"）。
     *
     * 用法（调用方，例如业务控制器）：
     * ```php
     * Matting::meter(function (array $usage): void {
     *     // 这里才做扣费/配额；$usage 只在**成功**时可拿到
     *     CompanyService::op_money($companyId, $usage['bytes'], '抠图 ' . $usage['engine']);
     * });
     * ```
     *
     * @param callable|null $fn `fn(array $usage): void`；传 null 清除
     */
    public static function meter(?callable $fn): void
    {
        self::$meter = $fn;
    }

    /** 触发计量回调（异常一律吞掉 + 记日志，见 {@see meter()}） */
    private static function fireMeter(array $usage): void
    {
        if (self::$meter === null) {
            return;
        }
        try {
            (self::$meter)($usage);
        } catch (\Throwable $e) {
            Log::error('[image] 计量回调失败（不影响已完成的抠图）：' . $e->getMessage());
        }
    }

    /**
     * 抠图（字节入口）
     *
     * @param string $bytes 原图二进制
     * @param array  $opt   engine 引擎名 / force 忽略失败与缓存重做 / transport 传输替身（单测）/
     *                      engine_opt 传给引擎的覆盖项 / max_pixels 兜底上限
     * @return array{path:string,rel:string,hash:string,bytes:int,w:int,h:int,cached:bool,engine:string,ms:int}
     * @throws \RuntimeException 引擎不可用 / 正在处理 / 此前失败 / 上游失败
     */
    public static function runBytes(string $bytes, array $opt = []): array
    {
        $maxPixels = max(0, (int) ($opt['max_pixels'] ?? config('image.max_pixels') ?? 0));
        $info      = Gd::info($bytes, $maxPixels);   // 入参先 fail-closed

        $engineName = EngineFactory::resolveName(isset($opt['engine']) ? (string) $opt['engine'] : null);
        $engine     = EngineFactory::make($engineName, $opt['transport'] ?? null);
        $engineOpt  = (array) ($opt['engine_opt'] ?? []);
        $force      = !empty($opt['force']);

        $sourceHash = md5($bytes);
        $paramsHash = md5($engine->fingerprint() . '|' . json_encode($engineOpt, JSON_UNESCAPED_UNICODE));
        $dedupKey   = self::dedupKey($sourceHash, self::OP, $paramsHash);

        // ── ① 命中检查 ─────────────────────────────────────────────
        // 按**组合业务列**查（走 `uq_image_asset_source_hash_op_params_hash_template_fp`），
        // 不再按 `dedup_key` 这个 md5 查（2026-10-06 结构升级）：唯一约束现在由业务列承担，
        // 查同一组列才既用到索引、又能一眼看懂"命中是怎么判出来的"。
        $row = self::findRow($sourceHash, $paramsHash);
        if ($row && !$force) {
            $status = (int) $row['status'];
            if ($status === self::STATUS_DONE) {
                $abs = LocalEngine::abs((string) $row['path']);
                if (is_file($abs)) {
                    // 记一次复用：`used_count` 是"这张资产到底有没有人在用"的唯一依据，
                    // 也是将来清理策略的判据（付费产物永不自动清，但得知道谁在被用）
                    self::touchUsed($row);
                    return self::result($row, true, $engineName);
                }
                // 产物文件丢了：不能返回坏路径（qipeima 直接拼 OSS URL 就返回了），落到重做
                Log::warning('[image] 抠图产物文件缺失，将重做：' . $abs);
            } elseif ($status === self::STATUS_FAILED) {
                // 快速失败：不重复烧付费额度（qipeima 的中毒行会每次都重试）
                throw new \RuntimeException(
                    '该图此前抠图失败，已记录原因不再自动重试：' . (string) $row['error']
                    . '（确认已修复后传 force=true 重试）'
                );
            } else {
                throw new \RuntimeException('该图正在抠图处理中（status=' . $status . '），请稍后再取');
            }
        }

        // ── ② 抢占：唯一键保证只有一个请求能插入成功 ───────────────────
        $id = null;
        if (!$row) {
            try {
                $asset = ImageAsset::create([
                    'dedup_key'   => $dedupKey,
                    'source_hash' => $sourceHash,
                    'op'          => self::OP,
                    'params_hash' => $paramsHash,
                    'template_fp' => '',
                    // 数字资产元信息（2026-10-06 升级）：从建行起就写全，
                    // 免得"跑完了才发现不知道当时用的哪个引擎、什么参数"
                    'engine'      => $engineName,
                    'params_json' => self::paramsJson($engineName, $engineOpt),
                    'source_ref'  => mb_substr((string) ($opt['source_ref'] ?? ''), 0, 255),
                    'status'      => self::STATUS_RUNNING,
                    'create_time' => time(),
                    'update_time' => time(),
                ]);
                $id = $asset->id;
            } catch (\Throwable $e) {
                if (self::isDuplicate($e)) {
                    // 另一个请求抢到了：立刻返回"处理中"，**不 sleep 等待**（qipeima 在这里 sleep(3) 并重抠）
                    throw new \RuntimeException('该图正在抠图处理中（并发抢占），请稍后再取', 0, $e);
                }
                throw $e;
            }
        } else {
            ImageAsset::where('id', $row['id'])->update([
                'status'      => self::STATUS_RUNNING,
                'error'       => '',
                'update_time' => time(),
            ]);
            $id = $row['id'];
        }

        // ── ③ 调引擎 ───────────────────────────────────────────────
        $start = microtime(true);
        try {
            $png = $engine->matting($bytes, $engineOpt + ['max_pixels' => $maxPixels]);
            $out = Gd::info($png, $maxPixels);      // 二次自校验（引擎实现也应自校验，这里再兜一层）
        } catch (\Throwable $e) {
            // 失败留痕：把原因写回行，下次快速失败（qipeima 失败不回写 → 永久中毒行）
            ImageAsset::where('id', $id)->update([
                'status'      => self::STATUS_FAILED,
                'error'       => mb_substr($e->getMessage(), 0, 500),
                'update_time' => time(),
            ]);
            Log::error('[image] 抠图失败（engine=' . $engineName . '，源图=' . $sourceHash . '）：' . $e->getMessage());
            throw $e;
        }
        $ms = (int) round((microtime(true) - $start) * 1000);

        // ── ④ 落盘 + 回写 ──────────────────────────────────────────
        $hash = md5($png);
        $rel  = self::relPath($hash);
        $abs  = LocalEngine::abs($rel);
        $dir  = dirname($abs);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            self::markFailed($id, '产物目录不可创建：' . $dir);
            throw new \RuntimeException('抠图产物目录不可创建：' . $dir);
        }
        if (@file_put_contents($abs, $png) === false) {
            self::markFailed($id, '产物写入失败：' . $abs);
            throw new \RuntimeException('抠图产物写入失败：' . $abs);
        }

        // ── ④′ 登记为数字资产 ────────────────────────────────────────
        // 这是**花过钱**的产物（抠图按次计费），所以不能只当"可重算的缓存"：
        // 落一份到文件库（启用 OSS 时即 OSS 地址），于是它在界面上可见、可被挑选复用，
        // 本地这份则是快取（丢了也不会再花钱，见 ① 的缺失分支与下面的自愈）。
        // 登记失败**不影响本次抠图结果**：钱已经花了，不能因为记账失败就把图丢掉。
        $fileId     = '';
        $durableUrl = '';
        $costLogId  = $engine instanceof CallLogAware ? $engine->lastCallLogId() : '';
        // 批量/脚本场景可显式要求"只出图、不登记"（`--no-register`）：
        // 此时跳过"取持久副本 + 写文件库"，产物仍在本地快取里，仍可按内容寻址路径取用。
        $register   = !array_key_exists('register', $opt) || $opt['register'];
        if ($register) {
            try {
                $durableUrl = self::publish($abs);   // 取"持久地址"：启用 OSS 即上传，否则本站 web 路径
                // 产物字节就在手里（$png），直接给它 —— 免得为一个 hash/file_size 再回源拉一次
                $saved      = ViewerService::saveToLibrary($durableUrl, 'cutout-' . substr($hash, 0, 12) . '.png', $png);
                $fileId     = (string) ($saved['id'] ?? '');
            } catch (\Throwable $e) {
                Log::warning('[image] 抠图产物的文件库登记未成功（不影响本次结果）：' . $e->getMessage());
            }
        }

        ImageAsset::where('id', $id)->update([
            'path'          => $rel,
            'hash'          => $hash,
            'width'         => $out['w'],
            'height'        => $out['h'],
            'bytes'         => strlen($png),
            'status'        => self::STATUS_DONE,
            'error'         => '',
            // —— 数字资产元信息：花掉的钱、对得上的台账、落到哪个文件库记录 ——
            'file_id'       => $fileId,
            'cost_amount'   => self::costOf($engineName),
            'cost_log_id'   => $costLogId,
            'update_time'   => time(),
        ]);

        $res = [
            'path'   => $abs,
            'rel'    => $rel,
            'hash'   => $hash,
            'bytes'  => strlen($png),
            'w'      => $out['w'],
            'h'      => $out['h'],
            'cached' => false,
            'engine' => $engineName,
            'ms'     => $ms,
            // 资产侧信息（调用方可直接展示/复用它，不必再查库）
            'asset_id'    => (string) $id,
            'file_id'     => $fileId,
            'durable_url' => $durableUrl,
            'cost_amount' => self::costOf($engineName),
            'cost_log_id' => $costLogId,
        ];

        // ── ⑤ 计量回调（**计费不写在本服务里**，见 fireMeter 注释）──
        self::fireMeter($res + ['source_hash' => $sourceHash, 'params_hash' => $paramsHash, 'asset_id' => (string) $id]);

        return $res;
    }

    /**
     * 抠图（文件入口）
     *
     * @param string $path 绝对路径或项目根相对路径
     * @throws \RuntimeException 文件不存在/不可读
     */
    public static function runFile(string $path, array $opt = []): array
    {
        $abs = LocalEngine::abs($path);
        if (!is_file($abs) || !is_readable($abs)) {
            throw new \RuntimeException('源图文件不存在或不可读：' . $abs);
        }
        $bytes = (string) file_get_contents($abs);
        return self::runBytes($bytes, $opt);
    }

    /**
     * 去重键（**纯函数**，可单测）
     *
     * 四段拼一起再取 md5：源图指纹 + 操作 + 参数指纹 + 模板指纹。
     * 任一变化都会换键 —— 这直接修掉 qipeima 的两处缓存污染：
     *   · 换引擎/换参数后仍命中旧产物（它以 `pic_id` 为键）；
     *   · 改模板后旧成品继续命中（它以 `(pic_id, style)` 为键，没有版本维度）。
     */
    public static function dedupKey(string $sourceHash, string $op, string $paramsHash, string $templateFp = ''): string
    {
        return md5(implode('|', [$sourceHash, $op, $paramsHash, $templateFp]));
    }

    /**
     * 按**组合业务列**查资产行（走 `uq_image_asset_source_hash_op_params_hash_template_fp`）
     *
     * 2026-10-06 结构升级后，唯一约束由这四列承担（原先是一个 `dedup_key` md5），
     * 于是命中检查也照这组列查 —— 用得到索引，且判据本身就是可读的业务语义。
     */
    private static function findRow(string $sourceHash, string $paramsHash): ?array
    {
        $row = ImageAsset::where('source_hash', $sourceHash)
            ->where('op', self::OP)
            ->where('params_hash', $paramsHash)
            ->where('template_fp', '')
            ->find();
        return $row ? $row->toArray() : null;
    }

    /**
     * 记一次复用（命中缓存时调用）
     *
     * **为什么要写这一下**：付费产物永不自动清理，但"哪些资产真有人用、哪些是垃圾"
     * 只能靠这两个计数看出来 —— 没有它，将来任何清理策略都是拍脑袋。
     * 按主键 UPDATE 一行，代价可忽略。
     */
    private static function touchUsed(array $row): void
    {
        try {
            ImageAsset::where('id', $row['id'])->update([
                'used_count'     => (int) ($row['used_count'] ?? 0) + 1,
                'last_used_time' => time(),
            ]);
        } catch (\Throwable $e) {
            // 统计写失败绝不影响取图
            Log::warning('[image] 复用计数写入失败：' . $e->getMessage());
        }
    }

    /**
     * 参数**原文**（不是哈希）
     *
     * 此前只存 `params_hash`，出问题时**无法复现**"当时到底用什么参数抠的"。
     * 这里把引擎名与选项原样记下来，一年后还看得懂。
     */
    private static function paramsJson(string $engineName, array $engineOpt): string
    {
        $json = json_encode(
            ['engine' => $engineName, 'opt' => $engineOpt],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        return $json === false ? '' : $json;
    }

    /**
     * 单次调用成本（**分**）
     *
     * 取自 `config/image.php` 的 `engines.<名>.cost_per_call`（服务商单价）。
     * **默认 0 = 未配置**：宁可报 0 也不编一个假数字 —— 真实账单以服务商为准，
     * 这里只做"能对个大概"的量级参考，明细由 `cost_log_id` 指向的调用台账兜底。
     */
    private static function costOf(string $engineName): int
    {
        return max(0, (int) config('image.engines.' . $engineName . '.cost_per_call', 0));
    }

    /**
     * 取产物的**持久地址**
     *
     * 与"缓存文件"是两件事：缓存留在本地（快、可丢），持久地址是要长期保存的那份。
     * 具体取舍见 {@see UploadPipeline::publish()} —— 那份语义只有一处实现，本方法只是转发。
     */
    private static function publish(string $abs): string
    {
        return UploadPipeline::publish($abs);
    }

    /** 内容寻址的相对路径：`image/matting/<h0>/<h1>/<md5>.png` */
    public static function relPath(string $hash, string $op = self::OP): string
    {
        $dir = trim((string) (config('image.out_dir') ?: 'public/uploads/image'), '/\\');
        return $dir . '/' . $op . '/' . substr($hash, 0, 1) . '/' . substr($hash, 1, 1) . '/' . $hash . '.png';
    }

    /** 按去重键查已完成的产物（只读，不触发抠图） */
    public static function find(string $dedupKey): ?array
    {
        $row = ImageAsset::where('dedup_key', $dedupKey)->where('status', self::STATUS_DONE)->find();
        if (!$row) {
            return null;
        }
        $abs = LocalEngine::abs((string) $row['path']);
        return is_file($abs) ? self::result($row, true) : null;
    }

    /**
     * 统一回执形状（缓存命中与新建**同形**，调用方无需分支）
     *
     * `engine` 一律回**本次请求指定的引擎名**（缓存行里不存引擎名，
     * 回空串会让调用方以为"没走引擎"与"用了哪个引擎"分不清）。
     */
    private static function result($row, bool $cached, string $engineName = ''): array
    {
        return [
            'path'   => LocalEngine::abs((string) $row['path']),
            'rel'    => (string) $row['path'],
            'hash'   => (string) $row['hash'],
            'bytes'  => (int) $row['bytes'],
            'w'      => (int) $row['width'],
            'h'      => (int) $row['height'],
            'cached' => $cached,
            'engine' => $engineName,
            'ms'     => 0,
        ];
    }

    /** 标记失败并落日志（落盘阶段的失败路径） */
    private static function markFailed(int|string $id, string $msg): void
    {
        ImageAsset::where('id', $id)->update([
            'status'      => self::STATUS_FAILED,
            'error'       => mb_substr($msg, 0, 500),
            'update_time' => time(),
        ]);
        Log::error('[image] 抠图落盘失败：' . $msg);
    }

    /** 是否唯一键冲突（抢占失败的判据） */
    private static function isDuplicate(\Throwable $e): bool
    {
        $msg = $e->getMessage();
        return str_contains($msg, 'Duplicate entry')
            || str_contains($msg, '1062')
            || str_contains($msg, '23000');
    }
}
