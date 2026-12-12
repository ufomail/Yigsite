<?php
namespace base\interop\Support;

use base\interop\Exception\InteropException;

/**
 * 并发闸门（2026-10-08，Interop P4）
 *
 * ## 解决什么问题
 *
 * "限速"管的是**请求间隔**（每秒几次），管不住**同时在途的请求数**。采集/对接跑在多进程或
 * 队列里时，同一站点可能同时挨十几个请求 —— 对方看到的是瞬时压力，轻则超时、重则封号。
 * 闸门把"同一连接的并发数"钳在 `cd_interop_connection.concurrency` 以内。
 *
 * ## 为什么用文件锁而不是进程内计数
 *
 * PHP 是"每请求一进程"的模型：进程内计数只能管住自己，**多进程/队列场景完全失效**。
 * `flock` 是**内核级**的，跨进程有效；且进程异常退出时锁会被操作系统自动释放 ——
 * 这点比"用数据库记在途数"可靠得多（后者一旦进程被杀就留下永久占用的槽位）。
 *
 * ## 语义
 *
 *   · `acquire($key, $limit, $waitMs)`：拿一个槽位。拿不到时**等到超时**再抛（不是静默放行）；
 *   · `release()`：归还槽位（`HttpDriver` 用 `finally` 保证一定归还）；
 *   · 槽位文件放在 `runtime/interop_gate/`（已被 gitignore）。
 *
 * ## 与限速的分工
 *
 * ```
 * 限速 throttle()        ：两次请求之间至少隔 N 毫秒（管"频率"）
 * 闸门 ConcurrencyGate   ：同时在途的请求不超过 N 个（管"并发"）
 * ```
 */
final class ConcurrencyGate
{
    /** 槽位文件目录 */
    public const DIR = 'runtime/interop_gate';

    /** 默认等待上限（毫秒）：0 = 不等待，拿不到立刻抛 */
    public const DEFAULT_WAIT_MS = 0;

    /** @var array<string,array{0:resource,1:string}> 已持有的槽位：key → [句柄, 槽位路径] */
    private static array $held = [];

    /**
     * 获取一个槽位
     *
     * @param string $key    闸门键（一般用 connection id；同键共享配额）
     * @param int    $limit  并发上限（≤0 视为不限，直接返回空槽位）
     * @param int    $waitMs 等待上限（毫秒）
     * @return string 槽位标识（release 时原样传回）；`''` 表示不限并发（无需归还）
     * @throws InteropException 等待超时（**拒绝而不是静默放行**：放行等于闸门形同虚设）
     */
    public static function acquire(string $key, int $limit, int $waitMs = self::DEFAULT_WAIT_MS): string
    {
        if ($limit <= 0 || trim($key) === '') {
            return '';   // 未配并发上限：不限
        }

        // 同一进程内重复获取同一 key 时，先看是否已有空闲槽（避免自己把自己锁死）
        self::ensureDir();

        $deadline = microtime(true) + max(0, $waitMs) / 1000;
        do {
            for ($i = 0; $i < $limit; $i++) {
                $slotPath = self::slotPath($key, $i);
                $fp = @fopen($slotPath, 'c+');
                if ($fp === false) {
                    continue;   // 文件打不开（权限等）：跳过该槽，别把整条链路拖死
                }
                if (@flock($fp, LOCK_EX | LOCK_NB)) {
                    self::$held[$key . '#' . $i] = [$fp, $slotPath];
                    return $key . '#' . $i;
                }
                fclose($fp);   // 该槽被别的进程占着
            }

            if ($waitMs <= 0) {
                break;
            }
            usleep(20000);   // 20ms 后重试
        } while (microtime(true) < $deadline);

        throw InteropException::business(
            "连接并发已达上限（{$limit}），等待 " . max(0, $waitMs) . "ms 仍无空闲槽位"
        );
    }

    /**
     * 归还槽位（重复归还是安全的：无槽位或已归还时直接返回）
     *
     * @param string $slot `acquire()` 的返回值
     */
    public static function release(string $key, string $slot): void
    {
        if ($slot === '') {
            return;   // 不限并发，无需归还
        }
        $k = $slot;   // 槽位标识即 $key#$i
        if (!isset(self::$held[$k])) {
            return;
        }
        [$fp] = self::$held[$k];
        if (is_resource($fp)) {
            @flock($fp, LOCK_UN);
            @fclose($fp);
        }
        unset(self::$held[$k]);
    }

    /**
     * 当前在途数（观测用：尝试性地数一遍被占用的槽位）
     *
     * ⚠ 只做参考：这个数字在返回的瞬间就可能过期（别的进程随时会释放）。
     */
    public static function inFlight(string $key, int $limit): int
    {
        if ($limit <= 0) {
            return 0;
        }
        $busy = 0;
        for ($i = 0; $i < $limit; $i++) {
            $fp = @fopen(self::slotPath($key, $i), 'c+');
            if ($fp === false) {
                continue;
            }
            // 能拿到独占锁 → 该槽空闲（立刻放掉）；拿不到 → 有进程在用
            if (@flock($fp, LOCK_EX | LOCK_NB)) {
                @flock($fp, LOCK_UN);
            } else {
                $busy++;
            }
            fclose($fp);
        }
        return $busy;
    }

    /** 清空本进程持有的全部槽位（**仅供测试收尾**：正常路径靠 finally 归还） */
    public static function releaseAll(): void
    {
        foreach (array_keys(self::$held) as $k) {
            [$fp] = self::$held[$k];
            if (is_resource($fp)) {
                @flock($fp, LOCK_UN);
                @fclose($fp);
            }
            unset(self::$held[$k]);
        }
    }

    /** 槽位文件路径 */
    private static function slotPath(string $key, int $i): string
    {
        return root_path() . self::DIR . DIRECTORY_SEPARATOR . md5($key) . '_' . $i . '.lock';
    }

    /** 目录不存在则建（首次使用；权限不足时由 fopen 的失败兜底） */
    private static function ensureDir(): void
    {
        $dir = root_path() . self::DIR;
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
    }
}
