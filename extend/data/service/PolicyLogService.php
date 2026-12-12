<?php

namespace data\service;

use think\facade\Db;

/**
 * 授权决策日志（`cd_policy_log`，2026-11-24 · 可解释性）
 *
 * ============================================================================
 * ## 为什么需要它
 *
 * ABAC 落地最常见的翻车不是算错，是**说不清**：
 * 用户说"我看不到这条数据"，页面上只会显示 0 条或 411，查不出是"策略拒绝"、
 * "档位限制"还是"租户没绑"。
 *
 * ## 写入口径（三条硬约定）
 *
 * 1. **默认只记 deny**（含 fail-closed）。allow 记了只会淹没真正的拒绝；
 *    需要临时排查时用 `policy log --effect=allow` 查历史（若打开 debug 开关）。
 * 2. **写入失败吞掉**：日志是旁路，不是闸门。表不存在（派生项目未升级）时
 *    静态标记后不再重试，避免每次 deny 都触发一次异常。
 * 3. **同请求去重**：同一 `(uid, scope, node/owner_field, policy_code)` 一个请求只记一次——
 *    视图里 340 处 `has_node()` 会对同一节点重复判定，不去重会瞬间刷满日志。
 *
 * @see \base\PolicyGate
 * @author guangtui
 */
class PolicyLogService
{
    /** `cd_policy_log` 表不存在：本进程内不再尝试写入 */
    private static bool $tableMissing = false;

    /** 同请求去重（key => true） */
    private static array $logged = [];

    /**
     * 记一条决策（旁路，失败静默）
     *
     * @param array{uid?:mixed,node?:string,scope?:string,effect?:string,policy_code?:string,
     *              policy_id?:string,owner_field?:string,reason?:string,channel?:string,app_dir?:string} $entry
     */
    public static function record(array $entry): void
    {
        if (self::$tableMissing) {
            return;
        }

        $scope = (string) ($entry['scope'] ?? 'node');
        $key   = implode('|', [
            (string) ($entry['uid'] ?? ''),
            $scope,
            (string) ($entry['node'] ?? ''),
            (string) ($entry['owner_field'] ?? ''),
            (string) ($entry['policy_code'] ?? ''),
            (string) ($entry['effect'] ?? 'deny'),
        ]);
        if (isset(self::$logged[$key])) {
            return;
        }
        self::$logged[$key] = true;

        try {
            Db::name('policy_log')->insert([
                'id'          => \base\Ulid::generate(),
                'uid'         => (string) ($entry['uid'] ?? ''),
                'node'        => mb_substr((string) ($entry['node'] ?? ''), 0, 255),
                'scope'       => mb_substr($scope, 0, 16),
                'effect'      => mb_substr((string) ($entry['effect'] ?? 'deny'), 0, 16),
                'policy_code' => mb_substr((string) ($entry['policy_code'] ?? ''), 0, 64),
                'policy_id'   => (string) ($entry['policy_id'] ?? ''),
                'owner_field' => mb_substr((string) ($entry['owner_field'] ?? ''), 0, 64),
                'reason'      => mb_substr((string) ($entry['reason'] ?? ''), 0, 255),
                'channel'     => mb_substr((string) ($entry['channel'] ?? self::channel()), 0, 16),
                'app_dir'     => mb_substr((string) ($entry['app_dir'] ?? ''), 0, 32),
                'ip'          => mb_substr(self::ip(), 0, 45),
                'create_time' => time(),
            ]);
        } catch (\Throwable $e) {
            // 表不存在 / 写失败：旁路失败不影响判定，且本进程内不再重试
            self::$tableMissing = true;
        }
    }

    /**
     * 查询决策日志（CLI `policy log`）
     *
     * @param array{uid?:string,effect?:string,scope?:string,policy_code?:string,since?:int,limit?:int} $filter
     * @return array<int,array<string,mixed>>
     */
    public static function list(array $filter = []): array
    {
        $limit = max(1, min(1000, (int) ($filter['limit'] ?? 100)));

        $q = Db::name('policy_log');
        if ((string) ($filter['uid'] ?? '') !== '') {
            $q->where('uid', (string) $filter['uid']);
        }
        if ((string) ($filter['effect'] ?? '') !== '') {
            $q->where('effect', (string) $filter['effect']);
        }
        if ((string) ($filter['scope'] ?? '') !== '') {
            $q->where('scope', (string) $filter['scope']);
        }
        if ((string) ($filter['policy_code'] ?? '') !== '') {
            $q->where('policy_code', (string) $filter['policy_code']);
        }
        if (!empty($filter['since'])) {
            $q->where('create_time', '>=', (int) $filter['since']);
        }

        return $q->order('create_time desc, id desc')->limit($limit)->select()->toArray();
    }

    /**
     * 清理旧日志（按天）
     *
     * @param int $days 保留天数（≤0 视为 30）
     * @return int 删除行数
     */
    public static function prune(int $days): int
    {
        $days = $days > 0 ? $days : 30;
        $before = time() - $days * 86400;
        return (int) Db::name('policy_log')->where('create_time', '<', $before)->delete();
    }

    /** 日志总数（CLI / doctor 用） */
    public static function count(): int
    {
        try {
            return (int) Db::name('policy_log')->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** 重置本进程状态（测试用） */
    public static function reset(): void
    {
        self::$tableMissing = false;
        self::$logged = [];
    }

    private static function channel(): string
    {
        try {
            return !empty(\request()->uid) ? 'api' : 'web';
        } catch (\Throwable $e) {
            return 'cli';
        }
    }

    private static function ip(): string
    {
        try {
            return (string) \request()->ip();
        } catch (\Throwable $e) {
            return '';
        }
    }
}
