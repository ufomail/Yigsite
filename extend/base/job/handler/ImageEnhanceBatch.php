<?php
namespace base\job\handler;

use base\image\LocalEngine;
use base\image\ViewerService;
use base\job\Handler;
use base\job\JobRunner;
use think\facade\Log;

/**
 * 图片批量增强（白底 `white` / 裁剪居中 `fit`）—— **队列版**（IT-20261113-05，2026-11-14）
 *
 * ## 它解决什么
 * IT-04 的「批量白底 / 批量裁剪居中」是**前端串行**：勾 100 张就占着浏览器跑 200 次往返，
 * 关页即中断。本处理器把同一批动作丢进**既有队列引擎**（`cd_job`），由 `tools/job-work.php`
 * （crontab / Windows 计划任务）驱动 —— 前端提交完即可关页。
 *
 * ## 载荷
 * ```php
 * [
 *   'items' => [
 *     ['src' => '/uploads/a.png', 'act' => 'white', 'params' => ['color' => 'FFFFFF']],
 *     ['src' => '/uploads/b.png', 'act' => 'fit',   'params' => ['w' => 800, 'h' => 800, 'mode' => 'contain']],
 *   ],
 *   // 以下两个键**只给测试/排障用**，常规提交不传：
 *   'ledger_dir' => 'runtime/job/image-enhance',  // 幂等台账目录（项目内相对路径）
 *   'force'      => false,                        // true = 忽略台账强制重做（人工排障用）
 * ]
 * ```
 * 动作用的是既有能力 {@see ViewerService::apply()}，本类**不碰像素**、不新增图像算法。
 *
 * ## 两个必须由处理器自己保证的约定（引擎不兜，见 {@see Handler}）
 *
 * ### 1）为什么幂等、幂等键怎么设计
 * 队列**不保证"只执行一次"**：失败重试、租约到期回收、人工重试都会让同一片再跑一遍。
 * 图片增强是"读源图 → 写产物"，重跑的直接代价是**重复产物 + 重复登记**（tmp 目录越堆越多、
 * 台账出现重复行）。所以每张图先算一个**内容键**：
 * ```
 * key = 'v1-' . md5(act | 规范化 params | src | 源文件指纹(size:mtime))
 * ```
 * 三重含义：
 *   · **动作 + 参数**进键 —— 同一张图白底(FFFFFF) 与白底(000000) 是两件不同的事，不能互相顶掉；
 *   · **src 进键** —— 换一张图就是一个新键；
 *   · **源文件指纹进键** —— 只对本站可定位的源图有效（远端/OSS 地址取不到），
 *     作用是"同名文件被覆盖后能重新处理"，避免出现"图改了、拿到的还是旧产物"这种最难查的错觉。
 * 命中台账即**跳过**（计入 `skipped`），**不推进产物、不重复登记**。
 *
 * 为什么用内容键而不是 `$job['idempotent_key']`：任务级幂等键只管"同一个任务只入队一条"，
 * 而同一张图完全可能出现在**两个不同任务**里（用户重新提交、或另一批里也勾了它）。
 * 内容键更强 —— 跨任务、跨重试都收敛到"这张图的这个动作只做一次"。
 *
 * 台账落 `runtime/job/image-enhance/<key>.json`（项目内相对路径，可被 `payload.ledger_dir` 改到
 * 临时目录供单测使用）。**刻意不落库**：图片增强的中间产物本身就是 `public/tmp/image/` 下的
 * 中间态，为它建表/写 `cd_*` 会让"点一下就用完的东西"长期占库；台账只是幂等凭证。
 *
 * ### 2）为什么必须回传 cursor
 * `batch_total > 1` 时引擎只让本片处理 `cursor` 起的 `batch_size` 张，**处理完必须把新游标带回**；
 * 不推进就被 {@see \base\job\JobService::finish()} 判"空转"并直接抛错（任务判失败）。
 * ⚠️ 注意 `JobRegistry::dispatch()` 会把返回值归一化成 `status/msg/data` 三键，
 * **顶层 `cursor` 会被丢掉**，所以游标只能放在 `data.cursor` 里 —— 与 `DemoBatch` 同口径。
 *
 * ## 失败语义（与"整批失败"分开对待）
 *   · **单张失败不中断**：记进 `data.failures`（同时追加一行 `failures.log` 供排障），继续下一张；
 *   · **整片全失败**（没有任何一张成功、也没有幂等跳过）→ 返回 `'01'` 可重试：这类原因（源图
 *     全不可达/参数全非法）多半是系统性的，交给引擎退避重试比"当成功跳过"更诚实；
 *   · **部分成功** → 返回 `'00'` 并**推进游标越过失败项**：失败项已逐条留证，不让一张坏图把
 *     整条任务卡在原地（要重跑就把它们重新提交一次，内容键会跳过已成功的）。
 *
 * ## 明确不做（避免与前台链路混淆）
 * 本处理器**只做编辑**，产物落 `public/tmp/image/`（中间态，由 `php gtsys image gc` 回收），
 * **不登记 `cd_file`**：登记需要登录用户与应用上下文，而任务是由 CLI/cron 在无会话环境执行的，
 * 硬写只会得到 `user_id` 空、`app_dir` 错位的脏记录。要入库的图，走前台「存入文件库」或另开一张卡。
 *
 * @author guangtui
 */
final class ImageEnhanceBatch implements Handler
{
    /** 任务类型（与 `config/job.php` 的 handlers 键一致） */
    public const TYPE = 'image.enhance';

    /** 单任务最多几张：防一条任务把载荷/内存打爆（超过请拆任务，提交侧也拦） */
    public const MAX_ITEMS = 5000;

    /**
     * 允许的动作：只放**本地、免费、无超时**的两个增强动作。
     * `matting` 要调付费引擎且分钟级，批量跑它得有专门的并发/计费闸门，不在本卡范围。
     */
    public const ACTIONS = ['white', 'fit'];

    /** 幂等台账默认目录（项目内相对路径；载荷可用 `ledger_dir` 覆盖，仅供测试/排障） */
    public const LEDGER_DIR = 'runtime/job/image-enhance';

    /** 回传清单最多列几条：`data` 不进库，但会把 msg 之外的体积带进内存/日志，截断防意外 */
    private const LIST_MAX = 30;

    /** 单条失败原因最多留多少字符 */
    private const MSG_MAX = 200;

    /**
     * 执行一片
     *
     * @param array $payload 见类注释（`items` 必需）
     * @param array $job     任务行快照（`cursor` / `batch_size` / `id` / `deadline` 等）
     * @return array{status:string,msg:string,data?:array}
     */
    public function handle(array $payload, array $job): array
    {
        $items = $payload['items'] ?? null;
        if (!is_array($items) || $items === []) {
            return [
                'status' => '01',
                'msg'    => '载荷 items 为空：没有可处理的图片（应传 [{src,act,params}, …]）',
            ];
        }
        $items = array_values($items);
        $count = count($items);
        if ($count > self::MAX_ITEMS) {
            return [
                'status' => '01',
                'msg'    => sprintf('载荷过大：%d 张，单任务上限 %d 张，请拆成多个任务', $count, self::MAX_ITEMS),
            ];
        }

        // ── 本片范围：只处理 cursor 起的 batch_size 张（断点续跑的全部依据） ──
        $cursor = max(0, (int) ($job['cursor'] ?? 0));
        $size   = max(1, (int) ($job['batch_size'] ?? 100));
        $end    = min($count, $cursor + $size);

        // 游标边界：cursor >= 总数 说明载荷被改小/被截断，或人工重试了一个本已跑完的任务。
        // 此时**不能原样回传 cursor**（引擎判"未推进"会把它打回失败并浪费重试次数），
        // 也不能假装成功；明确回 '01' 让任务中心能看见原因。
        if ($end <= $cursor) {
            return [
                'status' => '01',
                'msg'    => sprintf('游标越界：cursor=%d，载荷共 %d 张（载荷可能被改小，请重新提交任务）', $cursor, $count),
                'data'   => ['cursor' => $cursor, 'total_items' => $count],
            ];
        }

        $dir   = self::ledgerDir($payload);
        $force = (bool) ($payload['force'] ?? false);
        $jobId = (string) ($job['id'] ?? '');

        $ok = $fail = $skip = 0;
        $urls = $fails = [];
        $stopped = false;

        for ($i = $cursor; $i < $end; $i++) {
            // 协作式超时：把**已处理的部分**当作一片交付（游标推进），下一轮接着跑。
            // `$i > $cursor` 是硬条件 —— 一张都没处理就收尾会让游标原地不动，引擎会判失败。
            if ($i > $cursor && JobRunner::shouldStop($job)) {
                $end     = $i;
                $stopped = true;
                break;
            }

            $src = '';
            try {
                [$src, $act, $params] = self::normalizeItem($items[$i], $i);
                $key = self::itemKey($src, $act, $params);

                // 幂等：这条内容做过 → 跳过（不重复产物、不重复登记）
                if (!$force && self::ledgerRead($dir, $key) !== null) {
                    $skip++;
                    continue;
                }

                // 复用既有能力：参数白名单已在 normalizeItem 收敛，src 强制覆盖（防 params 里夹带 src）
                $res = ViewerService::apply($act, array_merge($params, ['src' => $src]));
                if ((int) ($res['code'] ?? 0) !== 1) {
                    throw new \RuntimeException((string) ($res['msg'] ?? '处理失败（未返回原因）'));
                }
                $url = (string) ($res['data']['url'] ?? '');
                if ($url === '') {
                    throw new \RuntimeException('处理完成但没有产物地址（data.url 为空）');
                }

                // 台账写失败**不算这张失败**：产物已经在盘上，最坏只是重试时再做一遍
                self::ledgerWrite($dir, $key, [
                    'key'   => $key,
                    'src'   => $src,
                    'act'   => $act,
                    'params' => $params,
                    'url'   => $url,
                    'w'     => (int) ($res['data']['w'] ?? 0),
                    'h'     => (int) ($res['data']['h'] ?? 0),
                    'bytes' => (int) ($res['data']['bytes'] ?? 0),
                    'ms'    => (int) ($res['data']['ms'] ?? 0),
                    'job'   => $jobId,
                    'time'  => time(),
                ]);

                $ok++;
                if (count($urls) < self::LIST_MAX) {
                    $urls[] = ['index' => $i, 'src' => $src, 'url' => $url];
                }
            } catch (\Throwable $e) {
                // 单张失败不中断：留证后继续下一张（详见类注释「失败语义」）
                $fail++;
                $msg = self::clip($e->getMessage(), self::MSG_MAX);
                if (count($fails) < self::LIST_MAX) {
                    $fails[] = ['index' => $i, 'src' => $src, 'msg' => $msg];
                }
                self::noteFailure($dir, $jobId, $i, $src, $msg);
            }
        }

        $processed = $ok + $fail;
        $msg = sprintf(
            '本片 %d 张（游标 %d→%d，共 %d 张）：成功 %d、失败 %d、幂等跳过 %d%s',
            $processed + $skip,
            $cursor,
            $end,
            $count,
            $ok,
            $fail,
            $skip,
            $stopped ? '（到点收尾，下一轮继续）' : ''
        );
        if ($fail > 0) {
            // 逐条已进 failures.log；这里再留一条汇总到框架日志，方便运维直接 grep 任务 id
            Log::warning(sprintf('[job] image.enhance #%s 本片失败 %d 张（明细见 %s/failures.log）', $jobId === '' ? '-' : $jobId, $fail, $dir));
        }

        $data = [
            // ⚠️ 游标必须放 data 里（顶层 cursor 会被 JobRegistry::dispatch 归一化时丢掉）
            'cursor'      => $end,
            'total_items' => $count,
            'batch'       => ['from' => $cursor, 'to' => $end],
            'processed'   => $processed,
            'succeeded'   => $ok,
            'failed'      => $fail,
            'skipped'     => $skip,
            'urls'        => $urls,
            'failures'    => $fails,
        ];

        // 整片全失败（连幂等跳过都没有）→ '01' 可重试：游标**不推进**，重试会重跑同一片。
        // 只要有一张成功或全部已做过，就按成功交付，避免一张坏图卡死整条任务。
        if ($processed > 0 && $ok === 0 && $skip === 0) {
            return [
                'status' => '01',
                'msg'    => $msg . '；整片全失败，按可重试失败返回（游标未推进）',
                'data'   => $data,
            ];
        }

        return ['status' => '00', 'msg' => $msg, 'data' => $data];
    }

    // ==================================================================
    // 载荷归一（白名单）
    // ==================================================================

    /**
     * 归一单条 item
     *
     * 严格白名单：只放行 `white` 的 `color` 与 `fit` 的 `w/h/mode`。
     * 为什么不把 `params` 原样透传：`ViewerService::apply()` 的 `$in` 还认 `src`/`template`/`engine`
     * 等键 —— 透传等于让载荷能改掉"处理哪张图 / 走哪个模板 / 调哪个引擎"，那是权限与计费问题。
     * 取值合法性（如颜色必须 6 位十六进制）**不在这里重复校验**：单一真相在 `Enhance::white()`
     * / `Enhance::fit()`，它们 fail-closed 抛出的原因正好可以逐条回执给用户。
     *
     * @param mixed $item 载荷里的一项
     * @param int   $index 0 基下标（错误信息用，方便用户对着清单找）
     * @return array{0:string,1:string,2:array} [src, act, params]
     * @throws \RuntimeException 该项结构性非法（会记成"这一张失败"，不中断整片）
     */
    private static function normalizeItem($item, int $index): array
    {
        if (!is_array($item)) {
            throw new \RuntimeException(sprintf('第 %d 项不是对象（应为 {src,act,params}）', $index));
        }

        $src = trim((string) ($item['src'] ?? ''));
        if ($src === '') {
            throw new \RuntimeException(sprintf('第 %d 项缺少 src', $index));
        }
        if (mb_strlen($src) > 2000) {
            throw new \RuntimeException(sprintf('第 %d 项的 src 过长（>2000 字符）', $index));
        }

        // 缺省动作取 white（与前台「批量白底」的默认直觉一致）；写错动作是明确的用户错误，直接报
        $act = strtolower(trim((string) ($item['act'] ?? 'white')));
        if (!in_array($act, self::ACTIONS, true)) {
            throw new \RuntimeException(sprintf(
                '第 %d 项的动作「%s」不在批量允许范围（只支持 %s）',
                $index,
                $act === '' ? '(空)' : $act,
                implode('/', self::ACTIONS)
            ));
        }

        $raw = is_array($item['params'] ?? null) ? $item['params'] : [];
        if ($act === 'white') {
            $color = strtoupper(trim((string) ($raw['color'] ?? 'FFFFFF')));
            // 空值按缺省白处理（动作就叫 white，"点一下什么都没变"是最难排查的结果）
            $params = ['color' => $color === '' ? 'FFFFFF' : $color];
        } else {
            $params = [
                'w'    => (int) ($raw['w'] ?? 800),
                'h'    => (int) ($raw['h'] ?? 800),
                'mode' => strtolower(trim((string) ($raw['mode'] ?? 'contain'))) === 'cover' ? 'cover' : 'contain',
            ];
        }

        return [$src, $act, $params];
    }

    // ==================================================================
    // 幂等台账（文件型，刻意不建表）
    // ==================================================================

    /**
     * 内容幂等键：动作 + 规范化参数 + 源地址 + 源文件指纹
     *
     * 见类注释「为什么幂等、幂等键怎么设计」。`v1-` 是**算法版本**前缀：
     * 以后若要调整键的构成或增强实现，换版本号即可让旧台账自然失效（无需写迁移脚本）。
     */
    public static function itemKey(string $src, string $act, array $params): string
    {
        ksort($params);   // 参数顺序不影响语义，规范化后再算，避免 [w,h] 与 [h,w] 算出两个键
        $json = json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $fp   = self::srcFingerprint($src);
        return 'v1-' . md5($act . '|' . ($json === false ? '' : $json) . '|' . $src . '|' . $fp);
    }

    /**
     * 源文件指纹（只对**本站可定位**的源图有效）
     *
     * `size:mtime` 两个廉价字段就够：内容变了基本必然伴随大小或修改时间变化。
     * 远端地址（OSS/CDN）与 data URI 拿不到本地路径 → 返回空串（键里不含指纹），
     * 此时"同名地址换了内容"无法被识别，属已知边界（见回报的风险段）。
     */
    private static function srcFingerprint(string $src): string
    {
        if (stripos($src, 'data:') === 0 || preg_match('#^https?://#i', $src) === 1) {
            return '';
        }
        try {
            $abs = LocalEngine::pathFromWebUrl($src);
            if (is_file($abs)) {
                return (int) filesize($abs) . ':' . (int) filemtime($abs);
            }
        } catch (\Throwable $e) {
            // 不是本站 public 路径：按"无指纹"处理，键仍然有效（只是少了内容变更感知）
        }
        return '';
    }

    /** 台账目录：默认 {@see LEDGER_DIR}，允许载荷覆盖但**只认项目内相对路径**（防写任意目录） */
    private static function ledgerDir(array $payload): string
    {
        $dir = str_replace('\\', '/', trim((string) ($payload['ledger_dir'] ?? '')));
        if ($dir === '' || str_contains($dir, '..') || preg_match('#^(?:[A-Za-z]:|/)#', $dir) === 1) {
            $dir = self::LEDGER_DIR;
        }
        return rtrim($dir, '/');
    }

    /** 台账文件绝对路径（按键前两位分子目录，避免单目录文件过多） */
    private static function ledgerFile(string $dir, string $key): string
    {
        return self::absPath($dir) . '/' . substr($key, 0, 2) . '/' . $key . '.json';
    }

    /** 读台账：不存在/读不出/坏 JSON 一律当作"没做过"（宁可重做一遍，也不能把坏文件当已完成） */
    private static function ledgerRead(string $dir, string $key): ?array
    {
        $file = self::ledgerFile($dir, $key);
        if (!is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        if ($raw === false || trim((string) $raw) === '') {
            return null;
        }
        $row = json_decode((string) $raw, true);
        return is_array($row) ? $row : null;
    }

    /**
     * 写台账（幂等凭证）
     *
     * 写失败**只记日志、不抛**：产物已经落盘，为一条凭证把"这张成功"翻成"失败"会让重试白做一遍活。
     * 内容寻址的产物不会因此翻倍，最坏结果只是下次重试多算一次像素。
     */
    private static function ledgerWrite(string $dir, string $key, array $row): void
    {
        try {
            $file = self::ledgerFile($dir, $key);
            $sub  = dirname($file);
            if (!is_dir($sub) && !@mkdir($sub, 0755, true) && !is_dir($sub)) {
                throw new \RuntimeException('幂等台账目录不可创建：' . $sub);
            }
            $json = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json === false) {
                throw new \RuntimeException('幂等台账 JSON 编码失败：' . json_last_error_msg());
            }
            if (@file_put_contents($file, $json, LOCK_EX) === false) {
                throw new \RuntimeException('幂等台账写入失败：' . $file);
            }
        } catch (\Throwable $e) {
            Log::warning('[job] image.enhance 幂等台账写入失败（产物不受影响，重试可能重做一次）：' . $e->getMessage());
        }
    }

    /** 失败留证：追加一行到 `<台账目录>/failures.log`（失败清单进不了库，这里保证可追溯） */
    private static function noteFailure(string $dir, string $jobId, int $index, string $src, string $msg): void
    {
        try {
            $base = self::absPath($dir);
            if (!is_dir($base) && !@mkdir($base, 0755, true) && !is_dir($base)) {
                return;
            }
            $line = sprintf(
                "[%s] job=%s index=%d src=%s msg=%s\n",
                date('Y-m-d H:i:s'),
                $jobId === '' ? '-' : $jobId,
                $index,
                str_replace(["\r", "\n"], ' ', $src),
                str_replace(["\r", "\n"], ' ', $msg)
            );
            @file_put_contents($base . '/failures.log', $line, FILE_APPEND | LOCK_EX);
        } catch (\Throwable $e) {
            // 留证失败不影响任务本身（明细同时已在返回值的 failures 里）
        }
    }

    /** 项目内相对路径 → 绝对路径（绝对路径原样返回，与 `LocalEngine::abs()` 同口径） */
    private static function absPath(string $path): string
    {
        if ($path !== '' && preg_match('#^(?:[A-Za-z]:[\\\\/]|/)#', $path) === 1) {
            return $path;
        }
        return rtrim(root_path(), '/\\') . '/' . ltrim($path, '/\\');
    }

    /** 截断（中文按字符数，不按字节，避免把一个汉字截成半个） */
    private static function clip(string $s, int $max): string
    {
        return mb_strlen($s) > $max ? mb_substr($s, 0, $max) . '…' : $s;
    }
}
