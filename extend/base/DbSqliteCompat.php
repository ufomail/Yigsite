<?php
declare(strict_types=1);

namespace base;

use PDO;
use think\db\PDOConnection;
use think\facade\Db;
use think\Service;

/**
 * SQLite 的 MySQL 兼容函数**启动期注册**服务（2026-10-18）
 *
 * ## 解决什么问题
 *
 * 视图模板里的 `{sql connect="…" query="…"}` 片段与字段的 `sql="…"` 属性大量使用 MySQL 专有函数，例如
 * `cd_data_source` 下拉：
 *
 *   SELECT IF(is_default = 1, '__default__', code) AS id,
 *          IF(is_default = 1, CONCAT(code, '（默认）'), code) AS name
 *     FROM cd_data_source WHERE status = 1 AND delete_time IS NULL
 *
 * `extend/taglib/FragmentTag.php` 对这类 SQL 是**原样执行**的，纯 SQLite 部署会抛
 * `SQLSTATE[HY000]: General error: 1 no such function: IF`；而异常发生在**视图渲染期**，
 * 页面表现为「HTTP 200 + 空响应」（2026-10-18 容器实测：27 个模板 / 32 处，
 * 含 `/sys/Table/*`、`/sys/Sqlquery/*`、`/sys/Action/*`、`/admin/JobCron|JobLog/*`）。
 *
 * ## 为什么在连接层补函数，而不是改模板
 *
 * · 改 SQL 要逐个模板改，且 `CONCAT` 在 MySQL / SQLite 没有通用写法（`||` 在 MySQL 默认是逻辑或），
 *   必然牺牲「（默认）」这类拼串展示；
 * · 模板还各有 `app/sys/template/` 蓝图副本，改一处要同步两处，漂移风险高；
 * · 在连接对象上注册同名函数是**一次性**的，且 `{sql}` 片段本来就是"跑在某个连接上的任意 SQL"，
 *   补函数比逐条改 SQL 更贴近它的语义。
 *
 * ## 与自定义 SQLite 连接器的关系（2026-10-20 起）
 *
 * SQLite 连接现在使用 `base\db\SqliteConnector`（只把 `INTEGER PRIMARY KEY` 标 autoinc，
 * 修 think-orm 把 TEXT/ULID 主键当自增、`create()` 返回 rowid 的缺陷）；`config/database.php`
 * 显式指定 `builder`，`base\DataSource::driver()` 按连接器继承关系还原 `sqlite`。
 * 本服务仍只负责在 PDO 上补 `IF`/`CONCAT`，与连接器互补：README/守卫不再要求"type 必须是
 * 字面量 sqlite"，只要求"driver() 返回 sqlite"。
 *
 * ## 时机与代价
 *
 * 放 `boot()`（与 `base\DataSourceBootstrap` 同口径：全局初始化之后、任何查询之前）。
 * · **MySQL 部署零开销**：`database.default !== 'sqlite'` 直接 return，连占位用的
 *   `database/crm.db` 都不会去打开（避免凭空创建/触碰库文件）；
 * · SQLite 部署每请求多一次连接（PDO 句柄会被连接对象缓存复用，后续查询不再新建）；
 * · 失败降级：连不上/库文件不存在时**不阻断启动**，交给真正查询时报原始错误 ——
 *   避免把 `php think clear` 这类不需要库的命令一起搞挂。
 *
 * ## 注册范围
 *
 * 只补真正缺的（`IFNULL` 之类 SQLite 原生自带，不重复注册）：
 *   · `IF(cond, a, b)` —— 真取 a、假取 b（NULL / 0 / '' 都算假）
 *   · `CONCAT(…)`      —— 任一实参为 NULL 则整体 NULL（MySQL 语义，与 SQLite 的 `||` 不同）
 *
 * 将来 `{sql}` 若用到 `DATE_FORMAT` / `GROUP_CONCAT` 之类，在这里继续补（或把 SQL 改成两边通用的写法）。
 *
 * 作者 guangtui
 */
class DbSqliteCompat extends Service
{
    public function boot(): void
    {
        $this->installForConfiguredConnections();
    }

    /**
     * 给"已配置且库文件存在"的 SQLite 连接补注册函数
     *
     * 逐个连接做（而不是只认默认连接）：`connect="mysql"` 的 `{sql}` 片段走的是被
     * "别名"到同一个 SQLite 文件的那条连接（`driver = sqlite`），它和 `sqlite` 连接是**两个**连接对象，
     * 各自有独立 PDO 句柄，漏一个就会在渲染期报 no such function。
     *
     * @return string[] 实际安装成功的连接名（便于自检/测试）
     */
    public function installForConfiguredConnections(): array
    {
        // 只有 SQLite 部署才需要；MySQL 部署直接跳过（零开销，也不碰占位库文件）
        if (strtolower(trim((string) config('database.default', 'mysql'))) !== 'sqlite') {
            return [];
        }

        $installed = [];

        foreach ((array) config('database.connections') as $name => $cfg) {
            if (strtolower(\base\DataSource::driver((string) $name)) !== 'sqlite') {
                continue;
            }

            $file = (string) ($cfg['database'] ?? '');
            // 只给**已存在**的库文件装：不存在说明还没初始化，交给真正用到时报原始错误
            if ($file === '' || ($file !== ':memory:' && !is_file($file))) {
                continue;
            }

            try {
                $conn = Db::connect($name);
                if (!$conn instanceof PDOConnection) {
                    continue;
                }
                $pdo = $conn->connect();
                if ($pdo instanceof PDO) {
                    self::installOn($pdo);
                    $installed[] = (string) $name;
                }
            } catch (\Throwable $e) {
                // 故意吞掉：启动期连不上不该让整个应用起不来（详情见类注释「失败降级」）
            }
        }

        return $installed;
    }

    /**
     * 在指定 PDO 上注册兼容函数（幂等：重复注册只是覆盖同名实现）
     *
     * @param PDO $pdo 必须是由 SQLite 驱动的连接
     * @return void
     */
    public static function installOn(PDO $pdo): void
    {
        // IF(cond, a, b)：固定 3 个形参（模板里只写三元形态，形参数量固定能更早暴露误用）
        $pdo->sqliteCreateFunction('if', static function ($cond, $then = null, $else = null) {
            return $cond ? $then : $else;
        }, 3);

        // CONCAT(...)：任一实参为 NULL 时结果必须是 NULL（MySQL 语义），
        // 否则 NULL 会被拼成空串，下游判空逻辑会静默走错分支。
        $pdo->sqliteCreateFunction('concat', static function (...$args) {
            foreach ($args as $arg) {
                if ($arg === null) {
                    return null;
                }
            }

            return implode('', array_map(static function ($v): string {
                return is_scalar($v) ? (string) $v : '';
            }, $args));
        }, -1);

        // FROM_UNIXTIME(ts[, fmt])：秒级时间戳 → 日期串；带 fmt 时按 DATE_FORMAT 规则。
        // 2026-12-01 用 demo 的「采购趋势」实测踩到：虚拟表 SQL 写
        //   DATE_FORMAT(FROM_UNIXTIME(create_time), '%Y-%m')
        // SQLite 无此函数 → 图表接口 500（no such function: FROM_UNIXTIME）。
        $pdo->sqliteCreateFunction('from_unixtime', static function ($ts, $fmt = null) {
            if ($ts === null || $ts === '') {
                return null;
            }
            $time = (int) $ts;
            if ($fmt === null) {
                return date('Y-m-d H:i:s', $time);
            }

            return self::mysqlDateFormat(date('Y-m-d H:i:s', $time), (string) $fmt);
        }, -1);

        // DATE_FORMAT(date, fmt)：MySQL 的 %Y/%m/%d… 占位符 → PHP date() 占位符
        $pdo->sqliteCreateFunction('date_format', static function ($date, $fmt) {
            if ($date === null || $date === '') {
                return null;
            }

            return self::mysqlDateFormat((string) $date, (string) $fmt);
        }, 2);
    }

    /**
     * 把 MySQL 的 DATE_FORMAT 占位符翻译成 PHP date() 占位符后格式化
     *
     * 只覆盖 `{sql}` 片段里实际会用到的子集；未知占位符原样保留（宁可输出原串也不猜）。
     *
     * @param string $date 日期串（Y-m-d H:i:s 等可被 strtotime 解析的形态）
     * @param string $fmt  MySQL 格式串（如 %Y-%m）
     * @return string
     */
    public static function mysqlDateFormat(string $date, string $fmt): string
    {
        $ts = strtotime($date);
        if ($ts === false) {
            return '';
        }

        $map = [
            '%Y' => 'Y', '%y' => 'y', '%m' => 'm', '%c' => 'n', '%d' => 'd', '%e' => 'j',
            '%H' => 'H', '%k' => 'G', '%h' => 'h', '%I' => 'h', '%l' => 'g',
            '%i' => 'i', '%s' => 's', '%S' => 's', '%p' => 'A',
            '%M' => 'F', '%b' => 'M', '%W' => 'l', '%a' => 'D',
            '%j' => 'z', '%w' => 'w', '%T' => 'H:i:s', '%r' => 'h:i:s A',
            '%%' => '\\%',
        ];

        return date(strtr($fmt, $map), $ts);
    }
}
