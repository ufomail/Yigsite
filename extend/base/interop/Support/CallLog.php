<?php
namespace base\interop\Support;

use data\model\InteropLog;
use think\facade\Log;

/**
 * 调用流水（2026-10-08，Interop P0）
 *
 * ## 三条纪律（与旧体系同源，但落表换成 cd_interop_log）
 *
 *   · **不落 payload、不落凭据/令牌**：只记阶段、方法、脱敏 URL、状态码、耗时、成败、原因；
 *   · **写流水失败绝不影响主流程**：自身 try/catch 吞掉，只 `Log::error` 留痕；
 *   · **可整体关闭**：`config('my.interop_log') === false`。
 *
 * ## 分级保留（T7，2026-10-08 用户定）
 *
 * `api`/`token` 阶段 7 天（排障够用）；`collect`/`captcha` 阶段 **30 天** ——
 * 打码按次计费，流水要能对上服务商的月度账单，7 天会把凭证清掉。
 */
final class CallLog
{
    /** 保留天数：短周期阶段 */
    public const KEEP_DAYS_DEFAULT = 7;

    /** 保留天数：需要与外部对账的阶段（采集、打码） */
    public const KEEP_DAYS_LONG = 30;

    /** 需要长保留的阶段 */
    public const LONG_STAGES = ['collect', 'captcha'];

    /**
     * 写一行流水
     *
     * @param array $row 允许的键：connection_id/api_id/site_id/flow_id/stage/step/method/url
     *                   /http_code/ms/ok/error/captcha_id
     */
    public static function write(array $row): void
    {
        if (config('my.interop_log') === false) {
            return;
        }
        try {
            $now = time();
            $data = array_merge([
                'connection_id' => '',
                'api_id'        => '',
                'site_id'       => '',
                'flow_id'       => '',
                'stage'         => 'api',
                'step'          => '',
                'method'        => '',
                'url'           => '',
                'http_code'     => 0,
                'ms'            => 0,
                'ok'            => 0,
                'error'         => '',
                'captcha_id'    => '',
                'create_time'   => $now,
                // ⚠ 不写 delete_time：本库软删口径是 **NULL = 未删**（`whereNull('delete_time')`），
                // 写成 0 会让刚落的流水立刻查不到（2026-10-08 实测踩过）
            ], $row);

            if (isset($data['url'])) {
                $data['url'] = self::sanitizeUrl((string) $data['url']);
            }
            if (isset($data['error'])) {
                $data['error'] = mb_substr((string) $data['error'], 0, 900);
            }

            InteropLog::create($data);
        } catch (\Throwable $e) {
            // 流水不是主流程的一部分：失败只留痕
            Log::error('[interop] 流水写入失败：' . $e->getMessage());
        }
    }

    /**
     * 当日某阶段的调用条数（打码日限额判定的依据）
     *
     * 直接数流水行，**不额外建计数表** —— 好处：与"账单核对"用的是同一份数据，
     * 不会出现"统计说用了 90 次、账单说 120 次"这种对不上的情况。
     */
    public static function countToday(string $stage): int
    {
        try {
            return (int) InteropLog::where('stage', $stage)
                ->where('create_time', '>=', strtotime('today'))
                ->count();
        } catch (\Throwable $e) {
            Log::error('[interop] 用量统计失败：' . $e->getMessage());
            return 0;
        }
    }

    /**
     * URL 脱敏（query 的值一律掩码，保留键名便于排障）
     *
     * 为什么连值一起掩：query 里常见 `?token=...&appkey=...`，而流水是**被人看**的
     * （界面/导出/日志），值一旦落库就等于凭据落库。
     */
    public static function sanitizeUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        $pos = strpos($url, '?');
        if ($pos === false) {
            return mb_substr($url, 0, 900);
        }
        $base  = substr($url, 0, $pos);
        $query = substr($url, $pos + 1);
        parse_str($query, $params);
        $masked = [];
        foreach ($params as $k => $v) {
            $masked[$k] = '***';
        }
        return mb_substr($base . '?' . http_build_query($masked), 0, 900);
    }

    /**
     * 按分级策略清理过期流水
     *
     * @return int 删除行数
     */
    public static function purge(): int
    {
        if (config('my.interop_log') === false) {
            return 0;
        }
        $shortDays = (int) (config('my.interop_log_days') ?? self::KEEP_DAYS_DEFAULT);
        $longDays  = (int) (config('my.interop_log_days_collect') ?? self::KEEP_DAYS_LONG);
        $deleted   = 0;

        try {
            // ⚠ 软删表要用 `Model::destroy($ids, true)` 才**真删**（Query 层的 delete() 在软删表上语义易混，
            //   2026-10-08 实测：用 `->delete(true)` 时清理静默不生效）。
            //   同时加批量上限，避免一次删太多把库拖住。
            $batch = max(1, (int) (config('my.interop_log_purge_batch') ?? 5000));

            if ($shortDays > 0) {
                $ids = InteropLog::whereNotIn('stage', self::LONG_STAGES)
                    ->where('create_time', '<', time() - $shortDays * 86400)
                    ->limit($batch)->column('id');
                if ($ids) {
                    $deleted += (int) InteropLog::destroy($ids, true);
                }
            }
            if ($longDays > 0) {
                $ids = InteropLog::whereIn('stage', self::LONG_STAGES)
                    ->where('create_time', '<', time() - $longDays * 86400)
                    ->limit($batch)->column('id');
                if ($ids) {
                    $deleted += (int) InteropLog::destroy($ids, true);
                }
            }

            // 总行数上限（防某天被打爆）：按时间升序删最老的那批
            $keep = (int) (config('my.interop_log_keep') ?? 50000);
            if ($keep > 0) {
                $total = (int) InteropLog::count();
                if ($total > $keep) {
                    $ids = InteropLog::order('create_time', 'asc')
                        ->limit(min($batch, $total - $keep))->column('id');
                    if ($ids) {
                        $deleted += (int) InteropLog::destroy($ids, true);
                    }
                }
            }
        } catch (\Throwable $e) {
            // 清理是**运维动作**：失败不能让调用方以为"清干净了" —— 留痕并上抛
            Log::error('[interop] 流水清理失败：' . $e->getMessage());
            throw new \RuntimeException('流水清理失败：' . $e->getMessage(), 0, $e);
        }

        return $deleted;
    }
}
