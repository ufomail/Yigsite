<?php
namespace base\job;

use base\PkGen;
use think\facade\Db;
use think\facade\Log;

/**
 * 队列与任务引擎（**MySQL 队列**，不依赖 Redis / pcntl）
 *
 * ## 一、为什么不用 think-queue / Redis
 * 本仓 T4 的硬前提是**"无 Redis 环境自动降级且功能不报错"**，而交付形态里既有 Windows 本机
 * 开发（无 pcntl、无法常驻多进程），也有只装了 PHP + MySQL 的客户环境。故队列直接**落在
 * 元数据库自己身上**，用「一行一任务 + 原子 UPDATE 抢占」实现，进程由**外部 crontab / Windows
 * 计划任务**驱动（与既有的 `tools/integration-work.php` 同款运维形态：仓库刻意不做常驻 worker）。
 *
 * 代价（如实说明，别当没有）：MySQL 队列的吞吐远低于 Redis，只适合"分钟~小时级、每轮几十到
 * 几千条"的任务；真要百万级吞吐才需要引入 Redis 驱动 —— 那时本接口可加适配层，**不必现在付成本**。
 *
 * ## 二、并发防重的机制（这是队列最容易写错的地方）
 * **不用事务、不用 `SELECT … FOR UPDATE`**（后者在自动提交下锁立刻释放，是经典错误写法）。
 * 用"**原子 UPDATE + 独占令牌**"两步：
 * ```
 * ① UPDATE cd_job SET status=1, locked_by=<唯一令牌>, lease_until=now+TTL
 *      WHERE status=0 AND run_at<=now ORDER BY run_at LIMIT n        ← 单条语句原子
 * ② SELECT * FROM cd_job WHERE locked_by=<同一令牌> AND status=1       ← 只取自己抢到的
 * ```
 * 每个 worker/每次调用持有**唯一令牌**（`host:pid:uniqid`），因此并发调用之间**不可能拿到同一行**。
 * 不用 `LIMIT` 抢"最新 n 行"的写法（要靠 id 回传，容易漏/重），也不靠 `GET_LOCK`（连接级、
 * 断连即失效，且不同驱动行为不一致）。
 *
 * ## 三、僵尸任务与租约
 * worker 崩了不会自己说 —— 靠 `lease_until` 租约超时：`reclaim()` 把"在跑但租约已过"的行
 * 按 **剩余重试次数** 决定退回待执行（带退避）还是判失败。`claim()` 每次会**先自动回收一轮**，
 * 所以运维只要保证"有人在跑 worker"，卡死任务会自愈。
 *
 * ## 四、分批断点续跑（5000 条那条判据的实现）
 * 三类进度**分开记**，这是刻意的：
 * | 列 | 语义 | 谁推进 |
 * |----|------|--------|
 * | `stage` | 批次进度（第几片） | **成功**推进 |
 * | `attempt` | 失败计数（同一片重试了几次） | **失败**才 +1，成功清零 |
 * | `cursor` | 业务游标（处理到第几条） | handler 通过返回值带回 |
 * 分开记的直接后果：**跑完的片不会因为后面的片失败而重跑**。
 *
 * ## 五、幂等
 * `idempotent_key` 唯一索引 + `submit()` 的"存在即返回原任务"：同一业务事件重复提交**只会有一条任务**。
 * **注意边界**：引擎保证"同一时刻只有一个 worker 在跑这一行"，**不保证"只执行一次"**
 * （重试/回收都会再跑）—— 处理器仍需按业务键幂等，见 {@see Handler} 的约定。
 *
 * @author guangtui
 */
final class JobService
{
    // ---- 任务状态（cd_job.status）--------------------------------------
    /** 待执行 */
    public const STATUS_PENDING = 0;
    /** 执行中（已抢到、租约有效） */
    public const STATUS_RUNNING = 1;
    /** 已完成（终态） */
    public const STATUS_DONE = 2;
    /** 已失败（终态，不再自动重试） */
    public const STATUS_FAILED = 3;
    /** 已取消（终态，人工操作） */
    public const STATUS_CANCELLED = 4;

    /** 终态集合 */
    public const TERMINAL = [self::STATUS_DONE, self::STATUS_FAILED, self::STATUS_CANCELLED];

    /** 状态名（界面/日志文案唯一来源，禁止各处手写中文） */
    public const STATUS_TEXT = [
        self::STATUS_PENDING   => '待执行',
        self::STATUS_RUNNING   => '执行中',
        self::STATUS_DONE      => '已完成',
        self::STATUS_FAILED    => '已失败',
        self::STATUS_CANCELLED => '已取消',
    ];

    /** 默认租约时长（秒）：worker 每轮心跳续租，超时即视为僵尸 */
    public const DEFAULT_LEASE = 300;

    /** 单次最多抢多少条（防"一次点击把内存打满"） */
    public const MAX_CLAIM = 200;

    /** 退避基数（秒）：第 n 次失败后等 base * 2^(n-1)，并钳到 max */
    public const BACKOFF_BASE = 30;

    /** 退避上限（秒）—— 1 小时。任务不会无限后推，运维有稳定预期 */
    public const BACKOFF_MAX = 3600;

    /** 单次执行最多记多少字符的错误信息（防超长异常撑爆列） */
    private const MAX_MSG = 2000;

    /** 本次调用持有的抢占令牌（进程内唯一；同进程多次 claim 复用同一个） */
    private static ?string $token = null;

    /**
     * 本次调用（worker 身份）的抢占令牌
     *
     * 形如 `hostname:pid:a1b2c3d4`。**进程内唯一、跨进程不重复**是并发防重的全部依据，
     * 因此不能用随机数以外的"可能碰撞"的构造（如纯时间戳）。
     */
    public static function token(): string
    {
        if (self::$token === null) {
            self::$token = sprintf(
                '%s:%d:%s',
                self::hostname(),
                (int) getmypid(),
                bin2hex(random_bytes(4))
            );
        }
        return self::$token;
    }

    /** 重置令牌（单测隔离用；也用于"长驻循环里换了身份"的极端场景） */
    public static function resetToken(): void
    {
        self::$token = null;
    }

    // ==================================================================
    // 提交
    // ==================================================================

    /**
     * 提交一个任务
     *
     * @param string     $type    任务类型（须已在 {@see JobRegistry} 注册，否则提交即拒 —— 见下）
     * @param array      $payload 业务载荷（会 JSON 编码落库）
     * @param array      $opt     可选键：
     *                            `name` 任务名（人读，缺省用类型）
     *                            `run_at` 计划执行时间戳（缺省=立即）
     *                            `max_retry` 最大重试次数（缺省 3）
     *                            `timeout` 单次执行超时秒数（缺省 300）
     *                            `idempotent_key` 幂等键（给了就唯一，重复提交返回原任务 id）
     *                            `batch_total` 分批总片数（>1 时启用分批）
     *                            `batch_size` 每片处理多少条（缺省 100）
     *                            `total` 业务总条数（进度展示用）
     *                            `source` 来源标记（如 `web`/`cli`/`cron`）
     * @param bool       $checkType 是否校验类型已注册（**缺省 true**；只有"先建任务、后补配置"的
     *                              特殊场景才传 false）
     * @return array{id:int|string,created:bool} `created=false` 表示命中幂等键、返回的是既有任务
     * @throws \InvalidArgumentException 类型未注册（fail-closed）/ 参数非法
     */
    public static function submit(string $type, array $payload = [], array $opt = [], bool $checkType = true): array
    {
        $type = strtolower(trim($type));
        if ($type === '') {
            throw new \InvalidArgumentException('任务类型不能为空');
        }
        // **提交期就 fail-closed**：类型没注册就落库，只会在几小时后 worker 报"未注册处理器"，
        // 那时人早就忘了是谁提交的。宁可当场拒。
        if ($checkType && !JobRegistry::has($type)) {
            $known = JobRegistry::types();
            throw new \InvalidArgumentException(sprintf(
                '任务类型「%s」未注册处理器，拒绝提交；已注册：%s（配置见 config/job.php 的 handlers）',
                $type,
                $known ? implode('、', $known) : '（无）'
            ));
        }

        $now = time();

        $row = [
            'type'           => $type,
            'name'           => self::clip((string) ($opt['name'] ?? $type), 200),
            'payload'        => self::encodePayload($payload),
            'status'         => self::STATUS_PENDING,
            'stage'          => 0,
            'attempt'        => 0,
            'max_retry'      => max(0, (int) ($opt['max_retry'] ?? 3)),
            'timeout'        => max(1, (int) ($opt['timeout'] ?? 300)),
            'run_at'         => (int) ($opt['run_at'] ?? $now),
            'cursor'         => 0,
            'total'          => max(0, (int) ($opt['total'] ?? 0)),
            'batch_total'    => max(0, (int) ($opt['batch_total'] ?? 0)),
            'batch_size'     => max(1, (int) ($opt['batch_size'] ?? 100)),
            // **没有幂等键时存 NULL，不存空串**：`idempotent_key` 上有唯一索引，而空串在
            // MySQL 里是"一个确定的值" ⇒ 第二条无键任务会撞 `Duplicate entry ''`。
            // NULL 在唯一索引下可以无限重复，正是"没声明幂等就不去重"的正确表达。
            'idempotent_key' => (string) ($opt['idempotent_key'] ?? '') !== '' ? (string) $opt['idempotent_key'] : null,
            'source'         => self::clip((string) ($opt['source'] ?? ''), 50),
            'result_msg'     => '',
            'create_time'    => $now,
            'update_time'    => $now,
        ];

        // F5（2026-11-13）：记录**提交人**，任务终态时给他发站内通知。
        // 只在 Web 会话里记（CLI/cron 无会话，不产生通知）；`__notify` 是保留键，
        // 处理函数只读自己关心的键，不会受影响。记不到用户时静默跳过，不影响提交。
        try {
            $appDir = function_exists('login_app_dir') ? (string) login_app_dir() : '';
            $sess   = $appDir !== '' ? session($appDir) : null;
            $uid    = is_array($sess) ? trim((string) ($sess['user_id'] ?? '')) : '';
            if ($uid === '') { $uid = trim((string) session('user_id')); }
            if ($uid !== '') {
                $payload['__notify'] = ['user' => $uid, 'app' => $appDir];
                $row['payload'] = self::encodePayload($payload);
            }
        } catch (\Throwable $e) {
            // 无 HTTP 会话（CLI/单测）或 session 不可用：不记录通知对象
        }

        // 幂等：先查后插。并发下"两个请求同时查不到"仍有唯一索引兜底（见下方 catch）
        $key = (string) ($row['idempotent_key'] ?? '');
        if ($key !== '') {
            $exist = self::findByIdempotentKey($key);
            if ($exist !== null) {
                return ['id' => $exist, 'created' => false];
            }
        }

        try {
            $id = PkGen::insert('job', $row);
        } catch (\Throwable $e) {
            // 唯一索引冲突 = 另一个进程刚插进去 → 回读返回既有的（幂等收敛，不是错误）
            if ($key !== '' && self::isDuplicateError($e)) {
                $exist = self::findByIdempotentKey($key);
                if ($exist !== null) {
                    return ['id' => $exist, 'created' => false];
                }
            }
            throw $e;
        }

        return ['id' => $id, 'created' => true];
    }

    // ==================================================================
    // 抢占 / 续租 / 回收
    // ==================================================================

    /**
     * 抢占一批待执行任务
     *
     * @param int $limit 最多抢几条（1..MAX_CLAIM）
     * @return array<int, array> 抢到的任务行（**已是"我的"**，可直接执行）
     */
    public static function claim(int $limit = 10, ?string $type = null): array
    {
        $limit = max(1, min($limit, self::MAX_CLAIM));
        $token = self::token();
        $now   = time();

        // 每次抢占前顺手回收一轮僵尸：不依赖外部定时器，worker 活着就能自愈
        self::reclaim();

        $where = "`status` = ? AND `run_at` <= ?";
        $bind  = [self::STATUS_PENDING, $now];
        if ($type !== null && trim($type) !== '') {
            $where .= " AND `type` = ?";
            $bind[] = strtolower(trim($type));
        }

        // ① 原子抢占：一条语句把"待执行"改成"我的执行中"
        $affected = Db::name('job')
            ->whereRaw($where, $bind)
            ->order('run_at', 'asc')
            ->limit($limit)
            ->update([
                'status'      => self::STATUS_RUNNING,
                'locked_by'   => $token,
                'locked_at'   => $now,
                'lease_until' => $now + self::DEFAULT_LEASE,
                'update_time' => $now,
            ]);

        if ($affected <= 0) {
            return [];
        }

        // ② 回读"我的"那些行（令牌唯一 ⇒ 不会拿到别人的）
        $rows = Db::name('job')
            ->whereRaw('`locked_by` = ? AND `status` = ?', [$token, self::STATUS_RUNNING])
            ->order('run_at', 'asc')
            ->limit($limit)
            ->select()
            ->toArray();

        foreach ($rows as &$r) {
            $r['payload_decoded'] = self::decodePayload((string) ($r['payload'] ?? ''));
        }
        unset($r);

        return $rows;
    }

    /**
     * 续租（长任务在执行途中调用；失败不抛 —— 续租失败意味着租约可能已被回收，由 finish 兜底）
     *
     * @return bool 是否续上（false = 这行已不在我手里，调用方应尽快收尾）
     */
    public static function heartbeat(int|string $id, int $lease = self::DEFAULT_LEASE): bool
    {
        $now = time();
        $n = Db::name('job')
            ->where('id', $id)
            ->where('locked_by', self::token())
            ->where('status', self::STATUS_RUNNING)
            ->update(['lease_until' => $now + $lease, 'update_time' => $now]);

        return $n > 0;
    }

    /**
     * 回收僵尸任务（在跑但租约已过）
     *
     * 处置分两路：还有重试次数 → 退回待执行（带退避）；用完了 → 判失败。
     * 返回 `[回收条数, 判失败条数]`。
     *
     * @param int|null $now 参照时间（单测注入用）
     * @return array{0:int,1:int}
     */
    public static function reclaim(?int $now = null): array
    {
        $now = $now ?? time();
        $rows = Db::name('job')
            ->where('status', self::STATUS_RUNNING)
            ->where('lease_until', '<', $now)
            ->field('id,attempt,max_retry,type')
            ->limit(self::MAX_CLAIM)
            ->select()
            ->toArray();

        $requeued = 0;
        $failed   = 0;
        foreach ($rows as $r) {
            $attempt = (int) $r['attempt'] + 1;
            if ($attempt <= (int) $r['max_retry']) {
                $ok = Db::name('job')->where('id', $r['id'])->where('status', self::STATUS_RUNNING)
                    ->where('lease_until', '<', $now)
                    ->update([
                        'status'      => self::STATUS_PENDING,
                        'attempt'     => $attempt,
                        'run_at'      => $now + self::backoff($attempt),
                        'locked_by'   => '',
                        'lease_until' => 0,
                        'result_msg'  => self::clip('执行超时（租约到期被回收），已重新排队', self::MAX_MSG),
                        'update_time' => $now,
                    ]);
                $requeued += $ok > 0 ? 1 : 0;
                if ($ok > 0) {
                    self::log($r['id'], 3, sprintf('租约到期被回收，第 %d 次重试已排队', $attempt), 0, $now);
                }
            } else {
                $ok = Db::name('job')->where('id', $r['id'])->where('status', self::STATUS_RUNNING)
                    ->where('lease_until', '<', $now)
                    ->update([
                        'status'      => self::STATUS_FAILED,
                        'attempt'     => $attempt,
                        'locked_by'   => '',
                        'lease_until' => 0,
                        'finish_time' => $now,
                        'result_msg'  => self::clip('执行超时且重试次数已用尽', self::MAX_MSG),
                        'update_time' => $now,
                    ]);
                $failed += $ok > 0 ? 1 : 0;
                if ($ok > 0) {
                    self::log($r['id'], 4, '租约到期且重试次数已用尽，判失败', 0, $now);
                }
            }
        }

        return [$requeued, $failed];
    }

    // ==================================================================
    // 完成 / 失败
    // ==================================================================

    /**
     * 标记任务成功结束（含分批推进）
     *
     * @param array $job    任务行（须含 id / stage / batch_total / batch_size）
     * @param array $result `{status,msg,data}`；分批任务可从 `data.cursor` 带回业务游标
     * @return array{status:int,stage:int,cursor:int,finished:bool} 收尾后的形态
     * @throws \RuntimeException 分批任务未推进游标（防"空转把任务跑成完成"）
     */
    public static function finish(array $job, array $result): array
    {
        $now   = time();
        $id    = $job['id'];
        $stage = (int) ($job['stage'] ?? 0) + 1;
        $batch = (int) ($job['batch_total'] ?? 0);

        // 业务游标：handler 通过 data.cursor 带回；没带则按"片号 × 片大小"推进（默认口径）
        $cursor = array_key_exists('cursor', $result) && $result['cursor'] !== null
            ? (int) $result['cursor']
            : (isset($result['data']['cursor']) ? (int) $result['data']['cursor'] : null);
        if ($cursor === null) {
            $cursor = $batch > 1 ? $stage * max(1, (int) ($job['batch_size'] ?? 100)) : (int) ($job['cursor'] ?? 0);
        }

        $prevCursor = (int) ($job['cursor'] ?? 0);
        if ($batch > 1 && $cursor <= $prevCursor) {
            throw new \RuntimeException(sprintf(
                '分批任务未推进游标（上一片 cursor=%d，本片仍为 %d）—— handler 必须返回推进后的 data.cursor',
                $prevCursor,
                $cursor
            ));
        }

        $finished = $batch <= 1 || $stage >= $batch;

        $upd = [
            'stage'       => $stage,
            'cursor'      => $cursor,
            'attempt'     => 0,               // 成功即清零：失败计数只属于"当前这一片"
            'locked_by'   => '',
            'lease_until' => 0,
            'result_msg'  => self::clip((string) ($result['msg'] ?? ''), self::MAX_MSG),
            'update_time' => $now,
        ];
        if ($finished) {
            $upd['status']      = self::STATUS_DONE;
            $upd['finish_time'] = $now;
        } else {
            // 还有下一片：退回待执行、立即可抢（同一次 work 循环里会接着被抢到）
            $upd['status'] = self::STATUS_PENDING;
            $upd['run_at'] = $now;
        }

        Db::name('job')->where('id', $id)->update($upd);
        self::log($id, 1, (string) ($result['msg'] ?? '执行成功'), (int) ($job['duration'] ?? 0), $now);
        if ($finished) {
            self::notifyFinal($job, true, (string) ($result['msg'] ?? '执行成功'));
        }

        return ['status' => $finished ? self::STATUS_DONE : self::STATUS_PENDING, 'stage' => $stage, 'cursor' => $cursor, 'finished' => $finished];
    }

    /**
     * 标记任务失败（按剩余重试次数决定"退回待执行"还是"判失败"）
     *
     * @param array  $job 任务行
     * @param string $msg 失败原因
     * @param string $trace 异常栈（只截前若干行；没有就传空串）
     * @return array{status:int,attempt:int,next_run_at:int,retried:bool}
     */
    public static function fail(array $job, string $msg, string $trace = ''): array
    {
        $now     = time();
        $id      = $job['id'];
        $attempt = (int) ($job['attempt'] ?? 0) + 1;
        $max     = (int) ($job['max_retry'] ?? 0);
        $retried = $attempt <= $max;

        $upd = [
            'attempt'     => $attempt,
            'locked_by'   => '',
            'lease_until' => 0,
            'result_msg'  => self::clip($msg, self::MAX_MSG),
            'update_time' => $now,
        ];
        if ($retried) {
            $upd['status'] = self::STATUS_PENDING;
            $upd['run_at'] = $now + self::backoff($attempt);
        } else {
            $upd['status']      = self::STATUS_FAILED;
            $upd['finish_time'] = $now;
        }

        Db::name('job')->where('id', $id)->update($upd);
        self::log($id, 2, $msg, 0, $now, $trace);
        if (!$retried) {
            self::notifyFinal($job, false, $msg);
        }

        return [
            'status'      => $retried ? self::STATUS_PENDING : self::STATUS_FAILED,
            'attempt'     => $attempt,
            'next_run_at' => $retried ? (int) $upd['run_at'] : 0,
            'retried'     => $retried,
        ];
    }

    /**
     * 终态通知（F5，2026-11-13）：给任务的提交人发一条站内通知
     *
     * 只在「有人提交」的任务上生效（submit 时写进 payload 的 `__notify`）；CLI/cron 任务没有
     * 提交人，静默跳过。通知失败**绝不影响**任务状态：JobService 已经把终态落库，
     * 这里只是尽力而为（Notifier 内部也是“落库为准、推送尽力”）。
     *
     * @param array  $job 任务行（payload 可能已解码，也可能还是原文）
     * @param bool   $ok  成功/失败
     * @param string $msg 结果说明（进通知正文，截断到 200 字）
     */
    private static function notifyFinal(array $job, bool $ok, string $msg): void
    {
        try {
            $payload = $job['payload_decoded'] ?? null;
            if (!is_array($payload)) {
                $payload = self::decodePayload((string) ($job['payload'] ?? ''));
            }
            $to = $payload['__notify'] ?? null;
            if (!is_array($to) || trim((string) ($to['user'] ?? '')) === '') {
                return;
            }
            $appDir = (string) ($to['app'] ?? '');
            $name   = trim((string) ($job['name'] ?? ''));
            if ($name === '') { $name = (string) ($job['type'] ?? '任务'); }
            $link = $appDir !== '' ? ('/' . $appDir . '/Job/index') : '';
            \base\push\Notifier::send([(string) $to['user']], [
                'type'  => 'job',
                'title' => ($ok ? '任务完成：' : '任务失败：') . $name,
                'body'  => mb_substr($msg, 0, 200),
                'link'  => $link,
            ], $appDir);
        } catch (\Throwable $e) {
            // 通知是旁路能力：失败只记日志，不改任务终态
            if (function_exists('log_write')) {
                try { log_write('job notify failed: ' . $e->getMessage()); } catch (\Throwable $e2) {}
            }
        }
    }

    // ==================================================================
    // 人工操作
    // ==================================================================

    /** 人工重试：把终态任务打回待执行（执行中的不允许，先取消） */
    public static function retry(int|string $id): bool
    {
        $job = self::get($id);
        if ($job === null) {
            throw new \InvalidArgumentException('任务不存在');
        }
        if ((int) $job['status'] === self::STATUS_RUNNING) {
            throw new \InvalidArgumentException('任务正在执行中，请先取消或等它结束');
        }
        $now = time();
        $n = Db::name('job')->where('id', $id)->update([
            'status'      => self::STATUS_PENDING,
            'attempt'     => 0,
            'run_at'      => $now,
            'locked_by'   => '',
            'lease_until' => 0,
            'finish_time' => 0,
            'result_msg'  => '',
            'update_time' => $now,
        ]);
        if ($n > 0) {
            self::log($id, 5, '人工重试：已重新排队', 0, $now);
        }
        return $n > 0;
    }

    /** 取消：待执行/执行中 → 已取消（执行中的只是"标记"，正在跑的那次不会被强杀） */
    public static function cancel(int|string $id): bool
    {
        $now = time();
        $n = Db::name('job')->where('id', $id)
            ->whereIn('status', [self::STATUS_PENDING, self::STATUS_RUNNING])
            ->update([
                'status'      => self::STATUS_CANCELLED,
                'locked_by'   => '',
                'lease_until' => 0,
                'finish_time' => $now,
                'result_msg'  => '人工取消',
                'update_time' => $now,
            ]);
        if ($n > 0) {
            self::log($id, 6, '人工取消', 0, $now);
        }
        return $n > 0;
    }

    /**
     * 清理终态任务（物理删 + 连带日志）
     *
     * @param int  $keepDays 保留天数（终态且 finish_time 早于 now-keepDays 才清）
     * @param bool $dryRun   只统计不删
     * @return array{jobs:int,logs:int}
     */
    public static function purge(int $keepDays = 30, bool $dryRun = false): array
    {
        $before = time() - max(0, $keepDays) * 86400;
        $q = Db::name('job')
            ->whereIn('status', self::TERMINAL)
            ->where('finish_time', '>', 0)
            ->where('finish_time', '<', $before);

        $ids = $q->column('id');
        if (!$ids) {
            return ['jobs' => 0, 'logs' => 0];
        }
        $logCount = (int) Db::name('job_log')->whereIn('job_id', $ids)->count();
        if ($dryRun) {
            return ['jobs' => count($ids), 'logs' => $logCount];
        }
        Db::name('job_log')->whereIn('job_id', $ids)->delete();
        Db::name('job')->whereIn('id', $ids)->delete();
        return ['jobs' => count($ids), 'logs' => $logCount];
    }

    // ==================================================================
    // 查询与工具
    // ==================================================================

    /** 取单个任务（不存在返回 null；payload 已解码进 `payload_decoded`） */
    public static function get(int|string $id): ?array
    {
        $row = Db::name('job')->where('id', $id)->find();
        if (!$row) {
            return null;
        }
        $row['payload_decoded'] = self::decodePayload((string) ($row['payload'] ?? ''));
        return $row;
    }

    /**
     * 进度快照（"进度可查"那条判据的实现；界面与 CLI 共用同一份口径）
     *
     * @param array $where 额外筛选（如 `['type' => 'sync.orders']`）
     * @return array 各状态计数 + 分批进度
     */
    public static function progress(array $where = []): array
    {
        $base = Db::name('job');
        foreach ($where as $k => $v) {
            $base->where($k, $v);
        }
        $counts = [];
        foreach (array_keys(self::STATUS_TEXT) as $s) {
            $counts[$s] = (int) Db::name('job')->where($where)->where('status', $s)->count();
        }

        // 分批任务的推进度：stage/batch_total 的合计（只在"在跑 + 待执行"的批次上算）
        // ⚠ `cursor` 是 **MySQL 保留字**，聚合时必须反引号包起来，否则 1064
        $batchRow = Db::name('job')->where($where)
            ->whereIn('status', [self::STATUS_PENDING, self::STATUS_RUNNING])
            ->where('batch_total', '>', 1)
            ->field('COUNT(*) AS jobs, SUM(stage) AS stage_done, SUM(batch_total) AS stage_total, SUM(`cursor`) AS cursor_now, SUM(total) AS rows_total')
            ->find() ?: [];

        return [
            'pending'     => $counts[self::STATUS_PENDING],
            'running'     => $counts[self::STATUS_RUNNING],
            'done'        => $counts[self::STATUS_DONE],
            'failed'      => $counts[self::STATUS_FAILED],
            'cancelled'   => $counts[self::STATUS_CANCELLED],
            'batch_jobs'  => (int) ($batchRow['jobs'] ?? 0),
            'stage_done'  => (int) ($batchRow['stage_done'] ?? 0),
            'stage_total' => (int) ($batchRow['stage_total'] ?? 0),
            // 对外键名保持 `cursor`（调用方不必知道 SQL 保留字这回事）
            'cursor'      => (int) ($batchRow['cursor_now'] ?? 0),
            'rows_total'  => (int) ($batchRow['rows_total'] ?? 0),
        ];
    }

    /** 退避秒数：base * 2^(n-1)，钳到 [base, BACKOFF_MAX] */
    public static function backoff(int $attempt): int
    {
        $attempt = max(1, $attempt);
        $base = max(1, (int) (config('job.backoff_base') ?? self::BACKOFF_BASE));
        $max  = max($base, (int) (config('job.backoff_max') ?? self::BACKOFF_MAX));
        // 位移前先钳指数，避免 2^63 溢出成负数
        $exp = min($attempt - 1, 20);
        return (int) min($max, $base * (2 ** $exp));
    }

    /** 状态文案（唯一来源） */
    public static function statusText(int $status): string
    {
        return self::STATUS_TEXT[$status] ?? ('未知(' . $status . ')');
    }

    // ==================================================================
    // 内部
    // ==================================================================

    /** 写一条执行日志（**永不抛**：日志失败不能把任务结果带崩） */
    public static function log(int|string $jobId, int $event, string $msg, int $duration = 0, ?int $now = null, string $trace = ''): void
    {
        try {
            Db::name('job_log')->insert(PkGen::fill('job_log', [
                'job_id'      => $jobId,
                'event'       => $event,
                'worker'      => self::token(),
                'msg'         => self::clip($msg, self::MAX_MSG),
                'trace'       => $trace === '' ? '' : self::clip($trace, self::MAX_MSG),
                'duration'    => max(0, $duration),
                'create_time' => $now ?? time(),
            ]));
        } catch (\Throwable $e) {
            // 刻意吞掉：日志是旁路，不能让它把"任务执行成功"翻成失败
            Log::error('job_log 写入失败：' . $e->getMessage());
        }
    }

    private static function findByIdempotentKey(string $key): int|string|null
    {
        $row = Db::name('job')->where('idempotent_key', $key)->field('id')->find();
        return $row ? $row['id'] : null;
    }

    /** 唯一索引冲突判定（MySQL 1062 / SQLite 19），避免把"并发插入"误报成真错误 */
    private static function isDuplicateError(\Throwable $e): bool
    {
        $msg = $e->getMessage();
        return stripos($msg, 'Duplicate entry') !== false
            || strpos($msg, '1062') !== false
            || stripos($msg, 'UNIQUE constraint failed') !== false;
    }

    private static function encodePayload(array $payload): string
    {
        if ($payload === []) {
            return '{}';
        }
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new \InvalidArgumentException('任务载荷无法 JSON 编码（含非法 UTF-8 或资源类型？）');
        }
        return $json;
    }

    private static function decodePayload(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '' || $raw === '{}') {
            return [];
        }
        $out = json_decode($raw, true);
        return is_array($out) ? $out : ['_raw' => $raw];   // 脏数据不吞：原样交给 handler 判断
    }

    private static function clip(string $s, int $max): string
    {
        return mb_strlen($s) > $max ? mb_substr($s, 0, $max) . '…' : $s;
    }

    private static function hostname(): string
    {
        $h = @gethostname();
        return is_string($h) && $h !== '' ? $h : 'unknown-host';
    }
}
