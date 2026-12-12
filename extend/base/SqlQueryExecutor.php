<?php
namespace base;

use data\model\SqlQuery;
use think\Collection;
use think\facade\Db;

/**
 * 数据查询（`cd_sql_query`）**运行期共享执行器**（2026-09-21）
 *
 * 取代原先"每条查询生成一个 `data\service\Sqlq{Code}Service`"的做法：全部查询共用一个类，
 * 运行期按 `code` 读元数据取数。方法与旧产物**逐条等价**：
 *
 *   | 场景 | 入口 | 旧 data 层服务方法 |
 *   |------|------|--------------------|
 *   | 列表 | `indexList($code, $params)` | 分页 + 总数（`page/limit/where/order`） |
 *   | 详情 | `info($code, $id)` | 按 `pk_field` 单条 |
 *   | 导出 | `allList($code, $params)` | 全量（返回 `think\Collection`） |
 *
 * ## 与旧产物的差异（有意为之）
 *
 * - **不再编译期落码**：SQL / 参数默认值 / 列白名单都在运行期从元数据读 → 改 SQL **即时生效**，
 *   无需 `sql build`；元数据在**进程内静态缓存**（一次请求读一次，不跨请求缓存）。
 * - **运行期复跑只读闸门**：元数据被绕过 CLI 直改时仍会 fail-closed，绝不执行非 SELECT。
 * - `data_scope_field` 旧产物本就未消费 → 保持 parity（本类不新增行为）。
 * - **2026-09-22 起取消行数硬顶**：`cd_sql_query.row_limit` 已从录入界面/CLI 下线，
 *   本类不再读取它 —— `indexList` 的页大小完全由调用方 `limit` 决定，`allList` 取回全部行。
 */
final class SqlQueryExecutor
{
    /** 进程内元数据缓存：code => ['row'=>array,'params'=>array,'cols'=>string[]] */
    private static array $cache = [];

    /**
     * 分页取数
     *
     * @param array $params page 页码 / limit 每页数 / where 过滤（等值或 [列, 'LIKE', 值]）/ order 排序（'列 方向'）
     * @return array{rows:array,total:int}
     * @throws \RuntimeException 查询不存在/未启用/闸门不过/无列清单
     */
    public static function indexList(string $code, array $params): array
    {
        $meta    = self::load($code);
        $row     = $meta['row'];
        $sql     = (string) $row['sql_text'];
        $connect = (string) ($row['connect'] ?? '');
        $bind    = self::bindValues($meta['params'], $sql);

        $page  = max(1, (int) ($params['page'] ?? 1));
        $limit = (int) ($params['limit'] ?? 20);
        if ($limit <= 0) {
            $limit = 20;
        }

        [$whereSql, $whereBind] = self::buildWhere($params['where'] ?? []);
        $orderSql = self::buildOrder((string) ($params['order'] ?? ''), $meta['cols']);
        // 绑定顺序：内层（SQL 自带占位符）在前，外层（本方法拼的 WHERE）在后
        $allBind = array_merge($bind, $whereBind);

        $countSql = 'SELECT COUNT(*) AS total FROM (' . $sql . ') __v' . $whereSql;
        $conn     = self::pdo($connect);
        $total    = $conn->query($countSql, $allBind)[0]['total'] ?? 0;

        $listSql = 'SELECT * FROM (' . $sql . ') __v' . $whereSql . $orderSql
            . ' LIMIT ' . (($page - 1) * $limit) . ',' . $limit;
        $rows = $conn->query($listSql, $allBind);

        return ['rows' => $rows, 'total' => (int) $total];
    }

    /**
     * 详情（按行标识列过滤）
     *
     * @throws \RuntimeException 未配置行标识列（`cd_sql_query.pk_field` 为空）
     */
    public static function info(string $code, $id): ?array
    {
        $meta    = self::load($code);
        $row     = $meta['row'];
        $pk      = trim((string) ($row['pk_field'] ?? ''));
        if ($pk === '') {
            throw new \RuntimeException('该数据查询未配置行标识列（pk_field），无法按主键取详情：' . $code);
        }
        $sql     = (string) $row['sql_text'];
        $connect = (string) ($row['connect'] ?? '');
        $bind    = self::bindValues($meta['params'], $sql);
        $r = self::pdo($connect)->query(
            'SELECT * FROM (' . $sql . ') __v WHERE __v.`' . $pk . '` = ? LIMIT 1',
            array_merge($bind, [$id])
        );
        return $r[0] ?? null;
    }

    /**
     * 全量（取回全部结果行；2026-09-22 起不再有行数硬顶；返回 `think\Collection`，供导出模板 `->toArray()`）
     */
    public static function allList(string $code, array $params): Collection
    {
        $meta    = self::load($code);
        $row     = $meta['row'];
        $sql     = (string) $row['sql_text'];
        $connect = (string) ($row['connect'] ?? '');
        $bind    = self::bindValues($meta['params'], $sql);
        return collect(self::pdo($connect)->query('SELECT * FROM (' . $sql . ') __v', $bind));
    }

    /**
     * 聚合取数（页面组合 metric 专用）
     *
     * 只允许 count/sum/avg/max/min；字段必须在该 SQL 查询的列白名单内。
     * 参数非法在读取元数据**之前**拒绝，避免测试/调用方被脏数据带偏。
     *
     * @return array{value: mixed}
     */
    public static function aggregate(string $code, string $aggregate, string $field = ''): array
    {
        $agg = strtolower(trim($aggregate));
        if (!in_array($agg, ['count', 'sum', 'avg', 'max', 'min'], true)) {
            throw new \RuntimeException('不支持的聚合函数：' . $aggregate . '（允许 count/sum/avg/max/min）');
        }
        $field = trim($field);
        if ($agg !== 'count' && $field === '') {
            throw new \RuntimeException('非 count 聚合必须指定字段');
        }

        $meta = self::load($code);
        if ($agg !== 'count' && !in_array($field, $meta['cols'], true)) {
            throw new \RuntimeException('字段不在该查询的列白名单内：' . $field);
        }
        $expr = $agg === 'count' ? 'COUNT(*)' : strtoupper($agg) . '(`' . $field . '`)';
        $sql  = 'SELECT ' . $expr . ' AS v FROM (' . (string) $meta['row']['sql_text'] . ') __v';
        $rows = self::pdo((string) ($meta['row']['connect'] ?? ''))
            ->query($sql, self::bindValues($meta['params'], (string) $meta['row']['sql_text']));
        return ['value' => $rows[0]['v'] ?? null];
    }

    /** 清空进程内缓存（仅供测试；生产不调用） */
    public static function flushCache(): void
    {
        self::$cache = [];
    }

    // ─────────────────────────── 内部 ───────────────────────────

    /**
     * 取底层 PDO 连接（静态类型收窄，运行期零开销）
     *
     * `Db::connect()` 的声明返回类型是 `think\db\ConnectionInterface`，该接口不声明
     * `query()`/`getTables()`；而运行期实现统一是 `think\db\PDOConnection`
     * （Mysql/Sqlite/Pgsql/Sqlsrv 均继承它）。这里集中收窄一次，避免每处调用都被
     * 静态分析判为"方法不存在"——那样连方法名写错也发现不了。
     */
    private static function pdo(string $connect = ''): \think\db\PDOConnection
    {
        /** @var \think\db\PDOConnection $conn */
        $conn = Db::connect($connect);
        return $conn;
    }

    /**
     * 读元数据（含列清单）并复跑只读闸门；命中进程内缓存直接返回
     *
     * @return array{row:array,params:array,cols:string[]}
     */
    private static function load(string $code): array
    {
        if (isset(self::$cache[$code])) {
            return self::$cache[$code];
        }
        $code = trim($code);
        if ($code === '') {
            throw new \RuntimeException('数据查询 code 不能为空');
        }
        $row = SqlQuery::where('code', $code)->whereNull('delete_time')->find();
        if (!$row) {
            throw new \RuntimeException('数据查询不存在或已删除：' . $code);
        }
        $row = $row->toArray();
        if ((int) ($row['status'] ?? 0) !== 1) {
            throw new \RuntimeException(sprintf(
                '数据查询「%s」未启用（status=%s）：请先 php gtsys sql edit %s --status=1',
                $code,
                (string) ($row['status'] ?? ''),
                $code
            ));
        }

        $params = self::parseParams((string) ($row['params'] ?? ''));

        // 运行期复跑只读闸门（元数据被绕过 CLI 直改时兜底，fail-closed）
        // 严格库域（2026-10-05）：第三参 allow_schemas（原始字符串，归一在 guard 内完成）、
        // 第四参当前库（"默认仅当前库"的基准）。库名经 `DataSource::configOf()` 取 ——
        // 本类在 extend 层，不依赖 app\sys\SqlQueryService（交付边界 R5）。
        $gate = SqlQueryGuard::check(
            (string) $row['sql_text'],
            $params,
            (string) ($row['allow_schemas'] ?? ''),
            self::schemaOf((string) ($row['connect'] ?? ''))
        );
        if (!$gate['ok']) {
            throw new \RuntimeException(sprintf('数据查询「%s」未通过只读闸门：%s', $code, $gate['reason']));
        }

        $cols = array_values(array_map('strval', (array) Db::name('sql_query_col')
            ->where('query_id', (string) $row['id'])
            ->whereNull('delete_time')
            ->order('sortid asc, id asc')
            ->column('field')));
        if ($cols === []) {
            throw new \RuntimeException(sprintf('数据查询「%s」没有列清单：请先 php gtsys sql check %s（触发列探测）', $code, $code));
        }

        return self::$cache[$code] = ['row' => $row, 'params' => $params, 'cols' => $cols];
    }

    /**
     * 该连接对应的**库名**（严格库域"默认仅当前库"的基准）
     *
     * 与 `app\sys\service\SqlQueryService::schemaOf()` 同口径，但本类在 `extend` 层
     * 不得引用 `app\sys\`（交付边界 R5），故用 `DataSource::configOf()` 自行取。
     * 取不到时返回空串 → guard 侧 fail-closed（带库名前缀的引用一律拒绝，而非静默放行）。
     */
    private static function schemaOf(string $connect = ''): string
    {
        try {
            return trim((string) (DataSource::configOf($connect)['database'] ?? ''));
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** 解析 `params` JSON（非法/对象一律视为无参数并留空，避免运行期因元数据手改而崩） */
    private static function parseParams(string $json): array
    {
        $json = trim($json);
        if ($json === '') {
            return [];
        }
        $data = json_decode($json, true);
        return is_array($data) && array_is_list($data) ? $data : [];
    }

    /**
     * 参数默认值绑定（按 SQL 实际占位符形态给索引数组 / 关联数组）
     *
     * PDO 对位置占位符只接受索引数组、对具名只接受关联数组；形态给错会抛 `Invalid parameter number`。
     */
    private static function bindValues(array $params, string $sql): array
    {
        if ($params === []) {
            return [];
        }
        $ph = SqlQueryGuard::placeholders(SqlQueryGuard::stripLiterals($sql));
        $out = [];
        if ((int) $ph['question'] > 0) {
            foreach ($params as $p) {
                $out[] = $p['default'] ?? null;
            }
            return $out;
        }
        foreach ($params as $p) {
            $out[(string) ($p['name'] ?? '')] = $p['default'] ?? null;
        }
        return $out;
    }

    /**
     * 构造外层 WHERE（**列名白名单** + 参数绑定）
     *
     * 只接受 `['field' => 值]`（等值）与 `['field', 'LIKE', '%x%']`（模糊）两种形态，列名须匹配标识符正则。
     *
     * @return array{0:string,1:array}
     */
    private static function buildWhere(array $where): array
    {
        if (empty($where)) {
            return ['', []];
        }
        $conds = [];
        $bind  = [];
        foreach ($where as $key => $item) {
            if (is_array($item) && isset($item[0], $item[1], $item[2])) {
                $field = $item[0];
                $op    = strtoupper((string) $item[1]);
                $value = $item[2];
            } else {
                $field = (string) $key;
                $value = $item;
                $op    = '=';
            }
            if (!is_string($field) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $field) !== 1) {
                continue;
            }
            // IN（2026-12-03 新增，供文件站点隔离用）：值必须是非空数组；空白名单 ⇒ 恒假（fail closed）
            if ($op === 'IN') {
                $vals = array_values(array_filter(
                    is_array($value) ? $value : [$value],
                    static fn($v) => $v !== '' && $v !== null
                ));
                if ($vals === []) {
                    $conds[] = '1 = 0';
                    continue;
                }
                $conds[] = '__v.`' . $field . '` IN (' . implode(',', array_fill(0, count($vals), '?')) . ')';
                foreach ($vals as $v) {
                    $bind[] = $v;
                }
                continue;
            }
            if ($value === '' || $value === null) {
                continue;
            }
            $conds[] = $op === 'LIKE'
                ? '__v.`' . $field . '` LIKE ?'
                : '__v.`' . $field . '` = ?';
            $bind[] = $value;
        }
        return [$conds ? ' WHERE ' . implode(' AND ', $conds) : '', $bind];
    }

    /**
     * 构造外层 ORDER BY（**列白名单** + 方向白名单）
     *
     * @param string[] $allow 列清单
     */
    private static function buildOrder(string $order, array $allow): string
    {
        $order = trim($order);
        if ($order === '') {
            return '';
        }
        $parts = preg_split('/\s+/', $order);
        $col   = (string) ($parts[0] ?? '');
        if (!in_array($col, $allow, true)) {
            return '';
        }
        $dir = strtoupper((string) ($parts[1] ?? 'asc')) === 'DESC' ? 'DESC' : 'ASC';
        return " ORDER BY __v.`{$col}` {$dir}";
    }
}
