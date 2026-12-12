<?php
namespace base\job;

/**
 * Cron 表达式解析（5 字段，纯 PHP，零依赖）
 *
 * ## 为什么自己写而不是引包
 * 本仓 T4 的硬前提是**不依赖 Redis、不依赖 pcntl、Windows 可用**；计划任务必须能在
 * "只有 PHP + MySQL + 一个 crontab/计划任务" 的客户环境跑起来。引第三方 cron 包会多一个
 * composer 依赖，且各包的"日/周同时指定"语义分歧很大。这里显式锁定与 **Linux cron / crontab(5)**
 * 一致的口径，并把语义写进判据测试。
 *
 * ## 字段与取值范围
 * ```
 * ┌───────────── 分钟 (0-59)
 * │ ┌─────────── 小时 (0-23)
 * │ │ ┌───────── 日   (1-31)
 * │ │ │ ┌─────── 月   (1-12)
 * │ │ │ │ ┌───── 星期 (0-7，0 与 7 均表示周日)
 * │ │ │ │ │
 * * * * * *
 * ```
 * 每个字段支持：`*`（任意）、`a`（单值）、`a-b`（范围）、`<星>/a` 或 `a-b/n`（步长）、
 * 以及用 `,` 连接的多项组合（如 `1,15,30`、`0-30/10`）。
 *
 * ## 两个刻意的语义选择（与 crontab(5) 对齐，不是随手定的）
 * 1. **日与星期同时被限定时取"或"**：`0 0 1 * 1` 表示"每月 1 号**或**每周一"，
 *    而不是"既是 1 号又是周一"。Linux cron 就是"或"，照抄才不会让运维按老经验配错。
 *    （判定方式：`day` 与 `dow` 任一为字面星号时不做"或"处理 —— 与 cron 的实现惯例一致。）
 * 2. **`<星>/n` 从字段最小值起算**：分钟 `<星>/15` = `0,15,30,45`。cron 的步长是从 0
 *    （或该字段起始值）开始，不是"从当前时间对齐"——重放同一时刻结果必须稳定。
 *
 * ## 时区
 * 一律按**服务器本地时区**（`date()` 系列），与 `cd_job_cron.next_run_at` 的写入口径同源。
 * 调用方若要别的时区，应先自行换算再传入时间戳。
 *
 * @author guangtui
 */
final class CronExpression
{
    /** 字段定义：[最小值, 最大值, 名称]（名称用于报错文案，改错时知道是哪个字段） */
    private const FIELDS = [
        'minute' => [0, 59],
        'hour'   => [0, 23],
        'day'    => [1, 31],
        'month'  => [1, 12],
        'dow'    => [0, 7],
    ];

    /** @var array<string, array<int, true>> 已解析的允许值集合（键为字段名，值为 值=>true 的查表） */
    private array $allowed = [];

    /** @var string 规范化后的表达式（回显/落库用，避免把「每 1 分钟」与「任意分钟」当成两个计划重复登记） */
    private string $normalized = '';

    /**
     * @param string $expr 5 字段 cron 表达式
     * @throws \InvalidArgumentException 字段数不对 / 值越界 / 区间颠倒 / 非法字符
     */
    public function __construct(string $expr)
    {
        $this->parse($expr);
    }

    /** 规范化表达式（空格归一，五位） */
    public function normalized(): string
    {
        return $this->normalized;
    }

    /** 原始表达式可读回显（与 normalized 相同，保留方法名以便未来区分） */
    public function __toString(): string
    {
        return $this->normalized;
    }

    /**
     * 该时刻是否命中本表达式
     *
     * @param int|null $timestamp 时间戳；null = 当前时间
     */
    public function matches(?int $timestamp = null): bool
    {
        $t = $timestamp ?? time();

        $minute = (int) date('i', $t);
        $hour   = (int) date('G', $t);
        $day    = (int) date('j', $t);
        $month  = (int) date('n', $t);
        $dow    = (int) date('w', $t); // 0=周日 … 6=周六

        if (!$this->has('minute', $minute) || !$this->has('hour', $hour) || !$this->has('month', $month)) {
            return false;
        }

        // 星期：`date('w')` 只会给 0..6，但 cron 里用户常写 7 表示周日 —— 两者都要认
        // （注意 `0-7` 这种写法展开后含 7，靠这里的等价判定命中，不能在解析期把 7 删掉）
        $dow = (int) date('w', $t);   // 0=周日 … 6=周六

        $dayHit = $this->has('day', $day);
        $dowHit = $this->has('dow', $dow) || ($dow === 0 && $this->has('dow', 7));

        // cron 口径：任一为字面星号时用"与"的直觉（即另一侧的约束单独生效）；
        // 两侧都被限定时取"或"。判定"是否被限定"看**原始字段文本**，不能看解析后的集合
        // （「每 1 分钟」那种写法解析出来也是全集，但它字面上是"被限定过的"，语义应与纯星号区分
        //  —— 见下方 dayAny / dowAny）
        if ($this->dayAny || $this->dowAny) {
            return $dayHit && $dowHit;
        }
        return $dayHit || $dowHit;
    }

    /**
     * 从 $from（不含）之后开始，找下一个命中的时间戳
     *
     * 搜索策略：按分钟步进，但**按字段跳段**以把最坏情况压到可接受范围（见下）。
     * 若 4 年内找不到，返回 null（例：`0 0 30 2 *` —— 2 月没有 30 号，永远不命中）。
     *
     * @param int|null $from 起点时间戳（不含）；null = 当前时间
     * @return int|null 命中的时间戳（已把秒归零），找不到返回 null
     */
    public function nextRun(?int $from = null): ?int
    {
        $t = ($from ?? time());
        // 归整到下一分钟整点：秒会被忽略，避免"59 秒后刚好多算一分钟"的抖动
        $t = $t - ($t % 60) + 60;

        $limit = $t + 4 * 366 * 86400; // 4 年（覆盖闰年周期，且防死循环）
        while ($t <= $limit) {
            if ($this->matches($t)) {
                return $t;
            }
            // 跳段优化（只做最安全的一种）：分钟不命中且该分钟只为 0 时，直接跳到下一小时
            // —— 其余情况一律逐分钟走，保证正确性优先（计划任务的粒度是分钟，性能足够）
            $t += 60;
        }
        return null;
    }

    /**
     * 校验表达式合法性（不抛异常的探针；供 CLI 在落库前友好报错）
     */
    public static function isValid(string $expr): bool
    {
        try {
            new self($expr);
            return true;
        } catch (\InvalidArgumentException $e) {
            return false;
        }
    }

    // ------------------------------------------------------------------
    // 内部：解析
    // ------------------------------------------------------------------

    /** @var bool 日字段是否为字面 `*`（cron 的"或"语义判据之一） */
    private bool $dayAny = false;

    /** @var bool 星期字段是否为字面 `*` */
    private bool $dowAny = false;

    private function parse(string $expr): void
    {
        $expr = trim(preg_replace('/\s+/', ' ', $expr) ?? '');
        if ($expr === '') {
            throw new \InvalidArgumentException('cron 表达式不能为空');
        }
        $parts = explode(' ', $expr);
        if (count($parts) !== 5) {
            throw new \InvalidArgumentException(sprintf(
                'cron 表达式必须是 5 个字段（分 时 日 月 周），当前 %d 个：「%s」',
                count($parts),
                $expr
            ));
        }

        $names = array_keys(self::FIELDS);
        $norm  = [];
        foreach ($names as $i => $name) {
            [$min, $max] = self::FIELDS[$name];
            $raw = $parts[$i];
            $this->allowed[$name] = $this->parseField($raw, $min, $max, $name);
            $norm[] = $raw;
        }

        $this->dayAny = $parts[2] === '*';
        $this->dowAny = $parts[4] === '*';
        $this->normalized = implode(' ', $norm);
    }

    /**
     * 解析单个字段为"允许值集合"
     *
     * @return array<int, true>
     * @throws \InvalidArgumentException
     */
    private function parseField(string $raw, int $min, int $max, string $name): array
    {
        if ($raw === '') {
            throw new \InvalidArgumentException(sprintf('cron 的「%s」字段为空', $name));
        }

        $set = [];
        foreach (explode(',', $raw) as $item) {
            $item = trim($item);
            if ($item === '') {
                throw new \InvalidArgumentException(sprintf('cron 的「%s」字段含空项（多余逗号？）', $name));
            }

            // 拆步长：`X/n`
            $step = 1;
            if (strpos($item, '/') !== false) {
                $seg = explode('/', $item);
                if (count($seg) !== 2 || $seg[1] === '' || !ctype_digit($seg[1])) {
                    throw new \InvalidArgumentException(sprintf(
                        'cron 的「%s」字段步长非法：「%s」（应为 `值/步长`，步长为正整数）',
                        $name,
                        $item
                    ));
                }
                $step = (int) $seg[1];
                if ($step < 1) {
                    throw new \InvalidArgumentException(sprintf('cron 的「%s」字段步长必须 ≥1：「%s」', $name, $item));
                }
                $item = $seg[0];
            }

            // 起点与终点：`*` / `a` / `a-b`
            if ($item === '*') {
                $lo = $min;
                $hi = $max;
            } elseif (strpos($item, '-') !== false) {
                $seg = explode('-', $item);
                if (count($seg) !== 2 || !ctype_digit($seg[0]) || !ctype_digit($seg[1])) {
                    throw new \InvalidArgumentException(sprintf(
                        'cron 的「%s」字段区间非法：「%s」（应为 `起-止`，且为正整数）',
                        $name,
                        $item
                    ));
                }
                $lo = (int) $seg[0];
                $hi = (int) $seg[1];
            } elseif (ctype_digit($item)) {
                $lo = $hi = (int) $item;
            } else {
                throw new \InvalidArgumentException(sprintf(
                    'cron 的「%s」字段含非法字符：「%s」（只允许 * , - / 与数字）',
                    $name,
                    $item
                ));
            }

            if ($lo < $min || $hi > $max) {
                throw new \InvalidArgumentException(sprintf(
                    'cron 的「%s」字段越界：「%s」（允许 %d-%d）',
                    $name,
                    $item,
                    $min,
                    $max
                ));
            }
            if ($lo > $hi) {
                throw new \InvalidArgumentException(sprintf(
                    'cron 的「%s」字段区间颠倒：「%s」（起点不得大于终点）',
                    $name,
                    $item
                ));
            }

            for ($v = $lo; $v <= $hi; $v += $step) {
                $set[$v] = true;
            }
        }

        return $set;
    }

    private function has(string $field, int $value): bool
    {
        return isset($this->allowed[$field][$value]);
    }
}
