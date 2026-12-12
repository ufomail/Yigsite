<?php
namespace base\job;

use think\facade\Log;

/**
 * 任务执行器（把"抢到的行"跑成"落定的状态"）
 *
 * {@see JobService} 只管状态机，本类管**执行**：心跳续租、异常收口、耗时统计、分批收尾。
 * 拆开是因为状态机要能被单测直接驱动（不起 handler），而执行器要能被 CLI / tools / 单测三种
 * 入口复用。
 *
 * ## 超时怎么算（如实说明边界）
 * PHP 请求模型里**没有可靠的线程级超时**：`set_time_limit` 不限制 SQL/IO 阻塞，进程也可能被
 * `max_execution_time` 以外的东西卡住。所以分两层：
 * 1. **协作式**：把 `timeout` 交给 handler（`$job['timeout']`），handler 在长循环里自查
 *    {@see shouldStop()} 并主动收尾 —— 这是唯一"干净"的超时；
 * 2. **兜底式**：handler 若完全不配合，只能靠 **租约到期 + {@see JobService::reclaim()}**
 *    把任务打回队列（默认 300 秒租约）。**代价是那个进程仍卡着**，会白占一个 worker。
 *
 * 结论：长任务（>1 分钟）**必须**在 handler 里用 `shouldStop()`，别指望引擎强杀。
 *
 * @author guangtui
 */
final class JobRunner
{
    /** @var array<int|string, float> 当前正在执行的任务的截止时间（供 shouldStop 查） */
    private static array $deadlines = [];

    /** @var array<int|string, float> 开始时间（算耗时） */
    private static array $started = [];

    /**
     * 跑一批（抢占 + 执行 + 收尾），返回本轮的统计
     *
     * @param int         $limit 一次最多跑几条
     * @param string|null $type  只跑某个类型（null = 全部）
     * @param callable|null $onEach 每条执行完的回调 `fn(array $row, array $outcome)`
     * @return array{claimed:int,done:int,retried:int,failed:int,rows:array}
     */
    public static function work(int $limit = 10, ?string $type = null, ?callable $onEach = null): array
    {
        $rows = JobService::claim($limit, $type);

        $stat = ['claimed' => count($rows), 'done' => 0, 'retried' => 0, 'failed' => 0, 'rows' => []];
        foreach ($rows as $row) {
            $outcome = self::runOne($row);
            $stat['rows'][] = $outcome;
            if (($outcome['state'] ?? '') === 'done') {
                $stat['done']++;
            } elseif (($outcome['state'] ?? '') === 'retried') {
                $stat['retried']++;
            } else {
                $stat['failed']++;
            }
            if ($onEach !== null) {
                $onEach($row, $outcome);
            }
        }

        return $stat;
    }

    /**
     * 跑一条**已经抢到**的任务行（也可用于"绕过队列直接试跑"的诊断场景）
     *
     * @param array $row 任务行（须含 id/type/payload_decoded/stage/batch_total/...）
     * @return array{id:mixed,type:string,state:string,status:int,msg:string,duration:int}
     */
    public static function runOne(array $row): array
    {
        $id     = $row['id'];
        $type   = (string) ($row['type'] ?? '');
        $start  = microtime(true);
        $now    = time();
        $timeout = max(1, (int) ($row['timeout'] ?? 300));

        self::$started[$id]   = $start;
        self::$deadlines[$id] = $start + $timeout;

        // 把"到点"信息塞进快照，handler 可用 shouldStop($job) 自查
        $row['deadline']     = self::$deadlines[$id];
        $row['duration']     = 0;
        $row['worker']       = JobService::token();

        try {
            $result = JobRegistry::dispatch($type, (array) ($row['payload_decoded'] ?? []), $row);

            if (($result['status'] ?? '01') === '00') {
                self::heartbeatIfSlow($id, $start);
                $f = JobService::finish($row, $result);
                return self::outcome($id, $type, $f['finished'] ? 'done' : 'advanced', $f['status'], (string) ($result['msg'] ?? ''), $start);
            }

            $f = JobService::fail($row, (string) ($result['msg'] ?? '处理器返回失败'), '');
            return self::outcome($id, $type, $f['retried'] ? 'retried' : 'failed', $f['status'], (string) ($result['msg'] ?? ''), $start);
        } catch (\Throwable $e) {
            // **异常也走失败路径**，绝不让任务崩在"执行中"（否则只能等租约回收，白等 5 分钟）
            $trace = self::clipTrace($e);
            Log::error(sprintf('job %s（%s）执行异常：%s', (string) $id, $type, $e->getMessage()));
            try {
                $f = JobService::fail($row, $e->getMessage(), $trace);
                return self::outcome($id, $type, $f['retried'] ? 'retried' : 'failed', $f['status'], $e->getMessage(), $start);
            } catch (\Throwable $e2) {
                // 连"记失败"都失败（库断了）：如实返回，让调用方看到
                return self::outcome($id, $type, 'error', (int) ($row['status'] ?? 0), '记失败也失败了：' . $e2->getMessage(), $start);
            }
        } finally {
            unset(self::$deadlines[$id], self::$started[$id]);
        }
    }

    /**
     * handler 用：本任务是否已超过 `timeout`（长循环里周期性调用，到点就主动收尾）
     *
     * ```php
     * foreach ($ids as $i => $id) {
     *     if (JobRunner::shouldStop($job)) { return ['status'=>'00','msg'=>"到点，处理到第 $i 条", 'data'=>['cursor'=>$i]]; }
     *     ...
     * }
     * ```
     *
     * 为什么"到点"返回**成功**而不是失败：把已处理的部分当作一个批次交付掉（游标推进），
     * 下一轮接着跑 —— 这比"整批判失败重来"更省、也更符合断点续跑的语义。
     */
    public static function shouldStop(array $job): bool
    {
        $id = $job['id'] ?? null;
        if ($id === null || !isset(self::$deadlines[$id])) {
            // 不在执行器上下文里（如单测直接调 handler）—— 交给 handler 自己按 $job['timeout'] 判断
            return false;
        }
        return microtime(true) >= self::$deadlines[$id];
    }

    /** 已执行秒数（handler 可用来做"还剩多少时间"的日志） */
    public static function elapsed(array $job): float
    {
        $id = $job['id'] ?? null;
        return ($id !== null && isset(self::$started[$id])) ? microtime(true) - self::$started[$id] : 0.0;
    }

    private static function outcome(int|string $id, string $type, string $state, int $status, string $msg, float $start): array
    {
        return [
            'id'       => $id,
            'type'     => $type,
            'state'    => $state,
            'status'   => $status,
            'msg'      => $msg,
            'duration' => (int) round((microtime(true) - $start) * 1000),
        ];
    }

    /** 执行超过 60 秒就续一次租（避免大任务被自己的租约判成僵尸） */
    private static function heartbeatIfSlow(int|string $id, float $start): void
    {
        if (microtime(true) - $start >= 60) {
            JobService::heartbeat($id);
        }
    }

    private static function clipTrace(\Throwable $e): string
    {
        $lines = explode("\n", $e->getTraceAsString());
        return mb_substr(implode("\n", array_slice($lines, 0, 8)), 0, 2000);
    }
}
