<?php

namespace base;

use think\facade\Db;
use think\Service;

/**
 * SQL 日志脱敏（2026-10-05，HTTP 端点 P0 修复）
 *
 * ## 解决什么
 *
 * `config/database.php` 的 `trigger_sql = true` 会把**执行过的完整 SQL**（参数已就地展开）写进
 * `runtime/log/`。于是旧「授权码」台账那条
 * `INSERT INTO cd_http_auth_code SET … access_token = '<明文>' …` 会把**令牌明文**落进日志文件
 * （实测取证：`runtime/log/202610/*.log`）。日志文件常被打包、外发、长期留存，泄露面比数据库更大。
 *
 * > **2026-10-09 现状**：旧令牌台账已随旧「API接口管理」下线，令牌改由对接中心
 * > `cd_interop_state.value_enc` **加密**存储 —— 主路径的明文来源已从源头消除。
 * > 本服务仍保留：任何业务表里叫 `pwd` / `secret` / `access_token` 的列一旦被写入明文，
 * > 日志出口这一层仍会掩掉（**纵深防御**，成本近零）。
 *
 * ## 为什么用 `Db::listen()` 接管（而不是关 trigger_sql / 调日志级别）
 *
 *   · 关掉 `trigger_sql`、或把 `sql` 从 `config/log.php` 的 level 里摘掉 → **全局失去 SQL 日志**，
 *     开发期最常用的排障手段一起消失（代价过大，等于用"看不见"换"不泄露"）；
 *   · think-orm 的 `Connection::trigger()` 口径是「**有 listen 回调就用回调，没有才用内置默认**」
 *     （`vendor/topthink/think-orm/src/db/Connection.php:229-264`），而 `DbManager::listen()` 是框架
 *     公开 API —— 因此"接管日志出口、只把敏感值掩码"是唯一能**既保留 SQL 日志、又不泄露**的落点。
 *
 * ## 口径（非敏感 SQL 零 churn）
 *
 * 非敏感 SQL 的日志行与框架默认实现**逐字节一致**：CONNECT 分支原样、`master|`/`slave|` 标签、
 * 末尾 ` [ RunTime:0.000123s ]` 全部复刻（见本类 `register()` 内回调），只把命中敏感列名的
 * **字符串字面量**替换为 `***`。
 *
 * ## 边界（明确不做）
 *
 *   · 只脱敏 `列 = '值'` 形态。ThinkPHP 的新增/修改都拼成 `SET col = 'v'` 形态（实测日志原文即是），
 *     覆盖面足够；`INSERT … VALUES (…)` 那种"列名与值分离"的写法不在覆盖内（本项目未使用该形态）；
 *   · 数值/时间列（如 `token_expires_at`）本就不敏感，不处理；
 *   · **不改变 SQL 的执行**，只改**写进日志的那份副本**；
 *   · 不改 vendor，不依赖 `config/log.php` 里那个框架并未消费的 `processor` 键。
 */
class DbLogSanitizer extends Service
{
    /**
     * 需要脱敏的列名（小写比较）
     *
     * 命中即把 `col = '...'` 的值换成 `***`。清单按"凭据 / 口令 / 令牌 / 密钥"取，**宁多勿少**：
     * 多掩一个不值钱的值不致命，漏掩一个明文就可能随日志进交付包。
     */
    public const SENSITIVE_COLUMNS = [
        'access_token',
        'refresh_token',
        'token',
        'token_params',
        'client_secret',
        'app_secret',
        'appsecret',
        'secret',
        'secret_key',
        'access_key_secret',
        'api_key',
        'apikey',
        'private_key',
        'password',
        'passwd',
        'pwd',
    ];

    /** 掩码串（与 HTTP 端点侧的 `maskToken()` 不同：这里不保留首尾，日志里只需知道"有值、被掩了"） */
    public const MASK = '***';

    /** 幂等标记：`Db::listen()` 是**追加**语义，重复注册会让每条 SQL 记多行 */
    protected static bool $registered = false;

    /**
     * 服务注册入口（think\Service 约定；**在 `register()` 而非 `boot()` 阶段挂载**）
     *
     * 为什么选 register：本类只往 `Db::listen()` 追加一个回调，**不查库、不依赖任何运行时状态**，
     * 越早挂上越好 —— 放在 `boot()` 会漏掉"更早的服务在启动期发出的查询"（如
     * `base\DataSourceBootstrap::boot()` 的那条预热 SELECT）。
     */
    public function register(): void
    {
        static::attach();
    }

    /**
     * 挂载 SQL 日志脱敏回调（幂等；单测与 Service 注册共用同一入口）
     */
    public static function attach(): void
    {
        if (static::$registered) {
            return;
        }
        static::$registered = true;

        Db::listen(function (string $sql, $time = null, $master = null): void {
            // ① CONNECT 行：框架默认实现不追加 RunTime 后缀，此处逐字节复刻
            if (str_starts_with($sql, 'CONNECT:')) {
                Db::log($sql);
                return;
            }

            // ② 主从标签：仅在分布式（deploy=1）时 $master 才是 bool，否则为 null → 空串
            $tag = is_bool($master) ? ($master ? 'master|' : 'slave|') : '';

            // ③ 唯一与框架默认实现不同之处：SQL 先过脱敏
            Db::log(static::sanitize($sql) . ' [ ' . $tag . 'RunTime:' . $time . 's ]');
        });
    }

    /**
     * 把 SQL 里敏感列的字面量值替换为掩码（**纯函数**，供单测直接断言）
     *
     * 覆盖形态：`` `access_token` = 'abc' `` / `access_token='abc'`（大小写不敏感）；
     * 值内含转义单引号（`\'`）或 MySQL 的 `''` 写法都能整段吃掉，不会"只掩一半"。
     *
     * @param string $sql 原始 SQL（参数已展开）
     * @return string 脱敏后的 SQL；正则异常时**原样返回**（宁可少掩也不破坏日志）
     */
    public static function sanitize(string $sql): string
    {
        if ($sql === '' || !str_contains($sql, '=')) {
            return $sql;
        }

        $cols = implode('|', array_map(
            static fn (string $c): string => preg_quote($c, '/'),
            self::SENSITIVE_COLUMNS
        ));

        // `col` = 'value'（反引号可有可无）；值体允许：非引号非反斜杠 / 反斜杠转义对 / SQL 的 '' 转义
        // ⚠ 正则写在 PHP 单引号串里：`\'` 是单引号、`\\\\` 是正则的反斜杠对、`\'\'` 是 SQL 的 '' 转义
        $pattern = '/(`?(?:' . $cols . ')`?\s*=\s*)\'(?:[^\'\\\\]|\\\\.|\'\')*\'/i';

        $out = preg_replace($pattern, '$1\'' . self::MASK . '\'', $sql);

        return $out === null ? $sql : $out;
    }

    /** 仅供单测复位幂等标记（生产路径不调用） */
    public static function resetForTest(): void
    {
        static::$registered = false;
    }
}
