<?php
namespace base\job;

use base\PkGen;
use think\facade\Db;
use think\facade\Log;

/**
 * 计划任务调度器（cron 语义）
 *
 * ## 形态：不常驻的"到点扫描"
 * 由外部 **crontab / Windows 计划任务**每分钟调一次 `tools/job-work.php --schedule`（或
 * `php gtsys job schedule`）。与 {@see JobService} 同一运维哲学：**仓库不提供常驻进程**
 * （Windows 无 pcntl、客户环境也不该被要求跑 supervisor），"有人在跑"由运维保证。
 *
 * ## 防重复触发（多 worker 同时扫描时的核心问题）
 * 不能"读出来判断到点 → 提交 → 更新 next_run_at"（三个 worker 会各提交一次）。
 * 用**带条件的原子 UPDATE 抢占这一次触发权**：
 * ```
 * UPDATE cd_job_cron
 *    SET last_run_at=<本次计划点>, next_run_at=<下一次计划点>, update_time=now
 *  WHERE id=? AND status=1 AND next_run_at=<我刚读到的那个值>
 * ```
 * 只有把 `next_run_at` 从"旧值"改成"新值"的那一个进程拿到 `affected=1`，其余为 0 → 只有它提交任务。
 * 这是"乐观锁 + 单条语句原子"，不依赖事务隔离级别，也不依赖 `GET_LOCK`。
 *
 * ## 错过怎么办（机器关机 / worker 停了一天）
 * 默认**不补跑历史**：`next_run_at` 一律取"从当前时刻起的下一个命中"，而不是"从上次计划点
 * 起逐次加一"。理由：一条「每 5 分钟」的计划停机一天，补跑就是瞬间 288 条任务 —— 绝大多数
 * 业务（同步 / 汇总）不需要这种雪崩。确需覆盖错过区间的对账类任务，正确写法是"一条任务扫一个
 * 时间区间"，而不是让调度器补历史。
 *
 * @author guangtui
 */
final class Scheduler
{
    /** 一次扫描最多触发多少条计划（防"补跑风暴"把一轮扫描拖成几分钟） */
    public const MAX_FIRE_PER_SCAN = 50;

    /**
     * 扫描并触发所有到点的计划任务
     *
     * @param int|null $now 参照时间（单测注入用）
     * @return array{fired:int,skipped:int,errors:array<int,string>} `errors` 为 id => 原因
     */
    public static function run(?int $now = null): array
    {
        $now   = $now ?? time();
        $rows  = Db::name('job_cron')
            ->where('status', 1)
            ->where('next_run_at', '>', 0)
            ->where('next_run_at', '<=', $now)
            ->limit(self::MAX_FIRE_PER_SCAN)
            ->select()
            ->toArray();

        $fired = 0;
        $skipped = 0;
        $errors = [];

        foreach ($rows as $row) {
            $id = $row['id'];
            try {
                $expr = new CronExpression((string) $row['cron']);
            } catch (\InvalidArgumentException $e) {
                // 表达式坏了：不反复报错，把 next_run_at 推到明天再看（并留一条日志）
                $errors[$id] = 'cron 表达式非法：' . $e->getMessage();
                Db::name('job_cron')->where('id', $id)->update([
                    'next_run_at' => $now + 86400,
                    'last_result' => mb_substr($errors[$id], 0, 500),
                    'update_time' => $now,
                ]);
                Log::error(sprintf('job_cron %s 表达式非法，已顺延一天：%s', (string) $id, $e->getMessage()));
                continue;
            }

            // 本次要触发的"计划点"与下一次
            $planned = (int) $row['next_run_at'];
            $next    = $expr->nextRun($now);
            if ($next === null) {
                // 永远不再命中（如 2 月 30 日）：停用，别占着扫描
                Db::name('job_cron')->where('id', $id)->update([
                    'status'      => 0,
                    'next_run_at' => 0,
                    'last_result' => '表达式在未来 4 年内无命中时刻，已自动停用',
                    'update_time' => $now,
                ]);
                $errors[$id] = '表达式无未来命中时刻，已停用';
                continue;
            }

            // **抢占这一次触发权**（乐观锁：只有把 next_run_at 从旧值改掉的那个进程 affected=1）
            $affected = Db::name('job_cron')
                ->where('id', $id)
                ->where('status', 1)
                ->where('next_run_at', $planned)
                ->update([
                    'last_run_at' => $planned,
                    'next_run_at' => $next,
                    'update_time' => $now,
                ]);

            if ($affected <= 0) {
                $skipped++;   // 别的 worker 已经触发过了
                continue;
            }

            // 抢占成功才提交任务
            try {
                $res = JobService::submit(
                    (string) $row['type'],
                    self::payloadOf($row),
                    [
                        'name'           => (string) ($row['name'] ?: $row['type']),
                        'source'         => 'cron',
                        'max_retry'      => (int) ($row['max_retry'] ?? 3),
                        'idempotent_key' => self::idempotentKey($row, $planned),
                        'batch_total'    => (int) ($row['batch_total'] ?? 0),
                        'batch_size'     => (int) ($row['batch_size'] ?? 100),
                    ]
                );
                Db::name('job_cron')->where('id', $id)->update([
                    'last_job_id' => $res['id'],
                    'last_result' => $res['created'] ? '已提交' : '命中幂等键（同一计划点已提交过）',
                    'fire_count'  => (int) $row['fire_count'] + 1,
                ]);
                $fired++;
            } catch (\Throwable $e) {
                // 提交失败（如类型未注册）：**不回滚 next_run_at** —— 这次计划点算"已用过"，
                // 否则会每轮扫描都重试同一条坏配置，日志被刷爆。原因记进 last_result。
                Db::name('job_cron')->where('id', $id)->update([
                    'last_result' => '提交失败：' . mb_substr($e->getMessage(), 0, 500),
                    'update_time' => $now,
                ]);
                $errors[$id] = '提交失败：' . $e->getMessage();
            }
        }

        return ['fired' => $fired, 'skipped' => $skipped, 'errors' => $errors];
    }

    /**
     * 新建一条计划任务
     *
     * @param array $opt 必填 `type`/`cron`；可选 `name`/`payload`(数组)/`status`/`max_retry`/
     *                   `batch_total`/`batch_size`/`note`
     * @return int|string 新计划 id
     */
    public static function add(array $opt): int|string
    {
        $type = strtolower(trim((string) ($opt['type'] ?? '')));
        $cron = trim((string) ($opt['cron'] ?? ''));
        if ($type === '') {
            throw new \InvalidArgumentException('计划任务的 type 不能为空');
        }
        $expr = new CronExpression($cron);   // 非法即抛（保存期 fail-closed，别等到扫描期）

        $now  = time();
        $next = $expr->nextRun($now);
        if ($next === null) {
            throw new \InvalidArgumentException(sprintf('cron「%s」在未来 4 年内没有任何命中时刻', $cron));
        }

        return PkGen::insert('job_cron', [
            'name'        => mb_substr((string) ($opt['name'] ?? $type), 0, 200),
            'type'        => $type,
            'cron'        => $expr->normalized(),
            'payload'     => json_encode((array) ($opt['payload'] ?? []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
            'status'      => (int) ($opt['status'] ?? 1),
            'max_retry'   => max(0, (int) ($opt['max_retry'] ?? 3)),
            'batch_total' => max(0, (int) ($opt['batch_total'] ?? 0)),
            'batch_size'  => max(1, (int) ($opt['batch_size'] ?? 100)),
            'next_run_at' => $next,
            'last_run_at' => 0,
            'fire_count'  => 0,
            'last_result' => '',
            'note'        => mb_substr((string) ($opt['note'] ?? ''), 0, 500),
            'create_time' => $now,
            'update_time' => $now,
        ]);
    }

    /** 改一条计划（改 cron / 启停 / 载荷后**必须重算 next_run_at**，否则新表达式要等旧时间点才生效） */
    public static function update(int|string $id, array $opt): bool
    {
        $row = Db::name('job_cron')->where('id', $id)->find();
        if (!$row) {
            throw new \InvalidArgumentException('计划任务不存在');
        }
        $now = time();
        $upd = ['update_time' => $now];

        if (array_key_exists('cron', $opt)) {
            $expr = new CronExpression((string) $opt['cron']);
            $next = $expr->nextRun($now);
            if ($next === null) {
                throw new \InvalidArgumentException(sprintf('cron「%s」在未来 4 年内没有任何命中时刻', (string) $opt['cron']));
            }
            $upd['cron']        = $expr->normalized();
            $upd['next_run_at'] = $next;
        }
        foreach (['name', 'type', 'note', 'last_result'] as $k) {
            if (array_key_exists($k, $opt)) {
                $upd[$k] = (string) $opt[$k];
            }
        }
        foreach (['status', 'max_retry', 'batch_total', 'batch_size'] as $k) {
            if (array_key_exists($k, $opt)) {
                $upd[$k] = (int) $opt[$k];
            }
        }
        if (array_key_exists('payload', $opt)) {
            $upd['payload'] = json_encode((array) $opt['payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        }
        // 停用即清 next_run_at：否则停用期间"到点"会在重新启用时被当成待触发
        if (array_key_exists('status', $upd) && (int) $upd['status'] === 0) {
            $upd['next_run_at'] = 0;
        } elseif (array_key_exists('status', $upd) && (int) $upd['status'] === 1 && (int) $row['next_run_at'] === 0) {
            $upd['next_run_at'] = (new CronExpression((string) ($upd['cron'] ?? $row['cron'])))->nextRun($now) ?? 0;
        }

        return Db::name('job_cron')->where('id', $id)->update($upd) >= 0;
    }

    /**
     * 人读的"下次执行"预览（界面与 CLI 共用；表达式非法返回错误文案而不是抛）
     *
     * @return array{ok:bool,next_run_at:int,next_run_text:string,msg:string}
     */
    public static function previewNext(string $cron, ?int $from = null): array
    {
        try {
            $expr = new CronExpression($cron);
        } catch (\InvalidArgumentException $e) {
            return ['ok' => false, 'next_run_at' => 0, 'next_run_text' => '', 'msg' => $e->getMessage()];
        }
        $next = $expr->nextRun($from);
        if ($next === null) {
            return ['ok' => false, 'next_run_at' => 0, 'next_run_text' => '', 'msg' => '该表达式在未来 4 年内无命中时刻'];
        }
        return [
            'ok'           => true,
            'next_run_at'  => $next,
            'next_run_text' => date('Y-m-d H:i:s', $next),
            'msg'          => '（' . self::humanDiff($next - ($from ?? time())) . '后）',
        ];
    }

    /** 常用表达式速查（界面下拉/文档用；键=表达式，值=中文说明） */
    public static function presets(): array
    {
        return [
            '*/1 * * * *' => '每分钟',
            '*/5 * * * *' => '每 5 分钟',
            '*/10 * * * *' => '每 10 分钟',
            '*/30 * * * *' => '每 30 分钟',
            '0 * * * *'  => '每小时整点',
            '0 2 * * *'  => '每天 02:00',
            '0 3 * * 1'  => '每周一 03:00',
            '0 4 1 * *'  => '每月 1 日 04:00',
            '30 1 * * 1-5' => '工作日 01:30',
        ];
    }

    // ------------------------------------------------------------------

    /**
     * 本次触发用的幂等键：`计划id@计划点`
     *
     * **这是防重复触发的第二道闸门**（第一道是乐观锁）：即便两个 worker 都抢到了（例如
     * 管理员手工把 next_run_at 改回过去），`cd_job.idempotent_key` 的唯一索引也只会让
     * **同一个计划点**产生一条任务。
     */
    private static function idempotentKey(array $row, int $planned): string
    {
        return 'cron:' . (string) $row['id'] . '@' . $planned;
    }

    private static function payloadOf(array $row): array
    {
        $raw = trim((string) ($row['payload'] ?? ''));
        if ($raw === '' || $raw === '{}') {
            return [];
        }
        $out = json_decode($raw, true);
        return is_array($out) ? $out : [];
    }

    private static function humanDiff(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds . ' 秒';
        }
        if ($seconds < 3600) {
            return round($seconds / 60) . ' 分钟';
        }
        if ($seconds < 86400) {
            return round($seconds / 3600, 1) . ' 小时';
        }
        return round($seconds / 86400, 1) . ' 天';
    }
}
