<?php
namespace base\job;

/**
 * 任务处理器注册表（**引擎与业务解耦的唯一接口**）
 *
 * ## 为什么要注册表而不是"直接在引擎里 if/else"
 * 引擎住在 `extend/`（**交付物**），而"具体要跑什么"永远是业务侧的事（生成名片、发布站点、
 * 推送金蝶、导数据…）。R5 交付边界要求 `extend/` 不得引用 `app/{应用}/`，所以引擎**只认
 * "任务类型 → 处理器"的映射**，映射由配置声明（`config/job.php`）。
 *
 * ## 处理器契约
 * ```php
 * // 形态一：类（推荐）—— 配置里写类名，引擎实例化后调 handle()
 * final class SyncOrders implements Handler {
 *     public function handle(array $payload, array $job): array {
 *         // $job = 当前任务行（至少含 id / attempt / batch_index / batch_total / cursor）
 *         return ['status' => '00', 'msg' => '同步 12 条'];
 *     }
 * }
 *
 * // 形态二：闭包 —— 引擎内部与单测用（不落配置）
 * JobRegistry::register('demo.echo', fn(array $p, array $j) => ['status' => '00', 'msg' => 'ok']);
 * ```
 *
 * **返回值约定**（与全仓 `{status:'00'/'01'}` 同源）：
 * - `status === '00'` → 本次执行成功（**失败即抛异常或返回 '01'**，没有第三种口径）；
 * - `status === '01'` → 业务性失败：**可重试**（退回待执行并按退避排期），`msg` 进执行日志；
 * - 抛异常 → 与 `'01'` 同路，但 `msg` 取异常消息、`trace` 另记（`cd_job_log.trace`）。
 *
 * ## 为什么 handler 收 `$job` 而不是只收 payload
 * 批次断点续跑需要"我现在该处理第几片"，幂等键需要"我是哪个任务"，日志需要"我是第几次尝试"——
 * 这些都不该由业务自己再查一次库。引擎把当前任务行的**只读快照**交给 handler，业务只管干活。
 *
 * ## 找不到处理器怎么办：**fail-closed**
 * 类型没注册时**不静默成功**（那会让任务"跑完了什么也没干"），而是按业务失败处理并给出
 * 可用类型清单——这是本仓对"静默半成功"的一贯立场。
 *
 * @author guangtui
 */
final class JobRegistry
{
    /** @var array<string, callable|class-string> 任务类型 → 处理器（注册顺序即覆盖顺序，后注册者胜） */
    private static array $handlers = [];

    /** @var bool 是否已从配置装载过（避免每次 resolve 都读 config） */
    private static bool $loaded = false;

    /**
     * 注册一个任务类型
     *
     * @param string                $type    任务类型（`cd_job.type`，约定小写点分：`image.matting`）
     * @param callable|class-string $handler 闭包，或实现了 `handle(array,array):array` 的类名
     */
    public static function register(string $type, $handler): void
    {
        $type = self::normalizeType($type);
        if ($type === '') {
            throw new \InvalidArgumentException('任务类型不能为空');
        }
        self::$handlers[$type] = $handler;
    }

    /** 批量注册（配置装载用） */
    public static function registerMany(array $map): void
    {
        foreach ($map as $type => $handler) {
            self::register((string) $type, $handler);
        }
    }

    /**
     * 从 `config('job.handlers')` 装载（幂等；每个进程只做一次）
     *
     * 配置形态：`['sync.orders' => \app\admin\job\SyncOrders::class, ...]`
     * 配置本身不存在（客户环境没这个文件）**不算错** —— 只是没有可用任务类型。
     */
    public static function loadFromConfig(): void
    {
        if (self::$loaded) {
            return;
        }
        self::$loaded = true;

        $map = config('job.handlers');
        if (is_array($map)) {
            self::registerMany($map);
        }
    }

    /** 强制重新装载（长驻循环里配置热更新/测试用） */
    public static function reload(): void
    {
        self::$loaded = false;
        self::loadFromConfig();
    }

    /** 已注册的任务类型清单（排序稳定，供 CLI 报错文案与 `job list-types` 用） */
    public static function types(): array
    {
        self::loadFromConfig();
        $types = array_keys(self::$handlers);
        sort($types);
        return $types;
    }

    /** 某类型是否已注册 */
    public static function has(string $type): bool
    {
        self::loadFromConfig();
        return isset(self::$handlers[self::normalizeType($type)]);
    }

    /**
     * 执行一个任务
     *
     * @param string $type    任务类型
     * @param array  $payload 业务载荷（`cd_job.payload` 解码结果）
     * @param array  $job     当前任务行快照（只读；含 id、attempt、batch_total、cursor）
     * @return array{status:string,msg:string,data:mixed} 归一化结果
     * @throws \RuntimeException 类型未注册（fail-closed，消息含可用清单）
     */
    public static function dispatch(string $type, array $payload, array $job): array
    {
        self::loadFromConfig();

        $type = self::normalizeType($type);
        if (!isset(self::$handlers[$type])) {
            $known = self::types();
            throw new \RuntimeException(sprintf(
                '任务类型「%s」未注册处理器；已注册：%s。请在 config/job.php 的 handlers 里登记（键=类型，值=类名）。',
                $type,
                $known ? implode('、', $known) : '（无）'
            ));
        }

        $handler = self::$handlers[$type];

        // 闭包/可调用：直接调
        if (is_callable($handler) && !is_string($handler)) {
            $raw = $handler($payload, $job);
        } elseif (is_string($handler) && class_exists($handler)) {
            $obj = new $handler();
            if (!method_exists($obj, 'handle')) {
                throw new \RuntimeException(sprintf('任务处理器 %s 缺少 handle(array $payload, array $job): array 方法', $handler));
            }
            $raw = $obj->handle($payload, $job);
        } else {
            throw new \RuntimeException(sprintf('任务类型「%s」的处理器不可调用（配置项既不是闭包也不是已存在的类）', $type));
        }

        return self::normalizeResult($raw, $type);
    }

    /**
     * 归一化处理器返回值
     *
     * 宽松接受三种写法（`true` / `'ok'` / `['status'=>…]`），但**语义只有两种**：成功或失败。
     * 写不清的（`null`/`false`/无 status 的数组）一律按**失败**处理 —— 宁可能重试，不可静默通过。
     */
    private static function normalizeResult($raw, string $type): array
    {
        if ($raw === true) {
            return ['status' => '00', 'msg' => '', 'data' => null];
        }
        if (is_array($raw)) {
            $status = isset($raw['status']) ? (string) $raw['status'] : '';
            if ($status === '00' || $status === '01') {
                return [
                    'status' => $status,
                    'msg'    => (string) ($raw['msg'] ?? ''),
                    'data'   => $raw['data'] ?? null,
                ];
            }
            return [
                'status' => '01',
                'msg'    => sprintf('任务类型「%s」的处理器返回了无 status 的数组（无法判定成功失败，按失败处理）', $type),
                'data'   => $raw,
            ];
        }
        if ($raw === null || $raw === false) {
            return [
                'status' => '01',
                'msg'    => sprintf('任务类型「%s」的处理器未返回结果（按失败处理）', $type),
                'data'   => null,
            ];
        }
        return ['status' => '01', 'msg' => sprintf('处理器返回了非法类型：%s', gettype($raw)), 'data' => $raw];
    }

    /** 类型归一：小写、去首尾空白（大小写不敏感，避免 `Sync.Orders` 与 `sync.orders` 被当成两个类型） */
    private static function normalizeType(string $type): string
    {
        return strtolower(trim($type));
    }

    /** 清空注册表（单测隔离用） */
    public static function flush(): void
    {
        self::$handlers = [];
        self::$loaded = false;
    }
}
