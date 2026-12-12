<?php
namespace base\interop\State;

use base\SecretBox;
use base\interop\Exception\InteropException;
use data\model\InteropState;
use think\facade\Log;

/**
 * 运行时状态存储（2026-10-08，Interop P1）—— 令牌与会话的**加密**落点
 *
 * ## 与旧体系的关键差异
 *
 * 旧 `cd_http_auth_code.access_token` 是**明文入库**，安全靠"不回显 + 不进日志"两条纪律收敛；
 * 本表 `value_enc` 是**密文**（AES-256-GCM，`SecretBox` 同源）：即便库被拖走，
 * 拿不到主密钥也解不出可用令牌。
 *
 * ## 唯一性口径（**刻意不建 DB 唯一索引**）
 *
 * 逻辑唯一键 = `(auth_id, scope, kind)`。不建唯一索引的原因见设计稿 §3.1.8：
 * 软删行会永久占住索引槽（P0 实测：`code` 带 unique 的表，软删后重建同名必撞 1062）。
 * 故唯一性由本类的 upsert 语义保证：命中活动行**就地更新**，无行才新建。
 *
 * ## 纪律
 *
 *   · 一切失败 **fail-closed**：值解不开 → 抛 `InteropException`（绝不当成"没有令牌"静默放过，
 *     否则会掩盖主密钥变更这类严重问题）；
 *   · 明文只在内存：不进日志、不进异常消息；
 *   · 本类在 `extend/base/`（交付物），不引用 `app\*`（红线 R5）。
 */
final class StateStore
{
    public const KIND_TOKEN = 'token';
    public const KIND_COOKIE = 'cookie';

    /** 进程内缓存：authId|scope|kind → ['value'=>string,'expires_at'=>int,'kind'=>string] */
    protected static array $cache = [];

    /**
     * 读一条状态（含进程内缓存）
     *
     * @param string $authId 认证行 id
     * @param string $scope  作用域（账号/账套串；空 = 默认）
     * @param string $kind   token | cookie
     * @return array{value:string,expires_at:int,kind:string}|null null = 无记录
     * @throws InteropException 密文解不开
     */
    public static function get(string $authId, string $scope = '', string $kind = self::KIND_TOKEN): ?array
    {
        $cacheKey = self::cacheKey($authId, $scope, $kind);
        if (array_key_exists($cacheKey, self::$cache)) {
            return self::$cache[$cacheKey];
        }

        $row = InteropState::where('auth_id', $authId)
            ->where('scope', $scope)
            ->where('kind', $kind)
            ->whereNull('delete_time')
            ->find();
        if (!$row) {
            return null;
        }

        $enc = trim((string) $row['value_enc']);
        $val = '';
        if ($enc !== '') {
            try {
                $val = SecretBox::decrypt($enc);
            } catch (\RuntimeException $e) {
                throw InteropException::config('状态解密失败（' . (string) $row['kind'] . '）：' . $e->getMessage(), $e);
            }
        }

        return self::$cache[$cacheKey] = [
            'value'      => $val,
            'expires_at' => (int) $row['expires_at'],
            'kind'       => (string) $row['kind'],
        ];
    }

    /**
     * 取**未过期**的明文值（过期或无记录 → null）
     *
     * @param int $refreshAhead 提前刷新秒数（剩余寿命不足它即视为不可用）
     */
    public static function value(
        string $authId,
        string $scope = '',
        string $kind = self::KIND_TOKEN,
        int $refreshAhead = 0
    ): ?string {
        $row = self::get($authId, $scope, $kind);
        if ($row === null || $row['value'] === '') {
            return null;
        }
        // expires_at = 0 表示"不适用过期"（如会话 Cookie 由站点侧决定寿命）
        if ($row['expires_at'] > 0 && $row['expires_at'] <= time() + max(0, $refreshAhead)) {
            return null;
        }
        return $row['value'];
    }

    /**
     * 写入（upsert：命中活动行就地更新，无行新建）
     *
     * @param string $value     明文（内部加密后落库）
     * @param int    $expiresAt 到期时间戳（0 = 不适用）
     */
    public static function put(
        string $authId,
        string $scope,
        string $kind,
        string $value,
        int $expiresAt = 0
    ): void {
        if ($authId === '') {
            throw InteropException::config('状态写入缺少 auth_id');
        }
        try {
            $enc = SecretBox::encrypt($value);
        } catch (\RuntimeException $e) {
            throw InteropException::config('状态加密失败：' . $e->getMessage(), $e);
        }

        $now = time();
        $row = InteropState::where('auth_id', $authId)
            ->where('scope', $scope)
            ->where('kind', $kind)
            ->whereNull('delete_time')
            ->find();

        if ($row) {
            InteropState::where('id', (string) $row['id'])->update([
                'value_enc'    => $enc,
                'expires_at'   => $expiresAt,
                'last_used_at' => $now,
                'update_time'  => $now,
            ]);
        } else {
            InteropState::create([
                'auth_id'      => $authId,
                'scope'        => $scope,
                'kind'         => $kind,
                'value_enc'    => $enc,
                'expires_at'   => $expiresAt,
                'last_used_at' => $now,
                'status'       => 1,
                'create_time'  => $now,
                'update_time'  => $now,
            ]);
        }

        unset(self::$cache[self::cacheKey($authId, $scope, $kind)]);
    }

    /**
     * 清除（值置空 + 到期归零；**不删行** —— 下次调用原地复用）
     *
     * @param string $kind 空串 = 清该 (auth_id, scope) 下的全部类型
     * @return int 影响行数
     */
    public static function clear(string $authId, string $scope = '', string $kind = ''): int
    {
        $q = InteropState::where('auth_id', $authId)->where('scope', $scope)->whereNull('delete_time');
        if ($kind !== '') {
            $q->where('kind', $kind);
        }
        $n = (int) $q->update(['value_enc' => '', 'expires_at' => 0, 'update_time' => time()]);

        foreach (array_keys(self::$cache) as $k) {
            if (str_starts_with($k, $authId . '|' . $scope . '|')) {
                unset(self::$cache[$k]);
            }
        }
        return $n;
    }

    /** 最近使用时间打点（采会话/令牌的活跃度，供清理与观测） */
    public static function touch(string $authId, string $scope = '', string $kind = self::KIND_TOKEN): void
    {
        try {
            InteropState::where('auth_id', $authId)->where('scope', $scope)->where('kind', $kind)
                ->whereNull('delete_time')->update(['last_used_at' => time()]);
        } catch (\Throwable $e) {
            // 打点失败不影响主流程
            Log::error('[interop] 状态打点失败：' . $e->getMessage());
        }
    }

    /** 清空进程内缓存（测试收尾 / 轮换后） */
    public static function flushCache(): void
    {
        self::$cache = [];
    }

    private static function cacheKey(string $authId, string $scope, string $kind): string
    {
        return $authId . '|' . $scope . '|' . $kind;
    }
}
