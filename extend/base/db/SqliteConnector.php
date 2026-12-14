<?php
namespace base\db;

use PDO;

/**
 * SQLite 连接器（2026-10-20，修 think-orm 的 TEXT 主键误判）
 *
 * ## 为什么需要
 *
 * 上游 `think\db\connector\Sqlite::getFields()` 把**任何**主键都标成 `autoinc`：
 *
 * ```php
 * 'primary' => '1' == $val['pk'],
 * 'autoinc' => '1' == $val['pk'],   // ← 错：TEXT/CHAR 主键并不是自增
 * ```
 *
 * 而 `think\db\Model::save()` 在插入后会执行：
 *
 * ```php
 * $key = $db->getAutoInc();          // 拿到 'menu_id'
 * $val = $db->getLastInsID();        // SQLite 返回 rowid（如 229）
 * if ($key && $val) { $this->setData($key, $val); }   // ← 把 ULID 覆盖成 229
 * ```
 *
 * 后果（2026-10-20 实测）：`Menu::create()` 落库的 `menu_id` 是 ULID，但**模型对象里变成了 rowid**，
 * 于是 `MenuService::add()` 返回 229；配方建菜单后立刻用该 id 去补挂 table_id / 派生字段，
 * 全部命中"菜单不存在: menu_id=229"（`BusinessContext` 抛错），`recipe apply --build` 整批失败。
 * MySQL 上不显形是因为 MySQL 对 char 主键返回的 lastInsertId 通常是 0（`if ($key && $val)` 不成立）。
 *
 * ## 修法
 *
 * 只有 **`INTEGER PRIMARY KEY`**（含 `INT` 前缀类型声明）才是 SQLite 的 rowid 别名、才具备自增语义；
 * 其余主键（`char(26)` 的 ULID、复合/文本主键）一律标 `autoinc = false`。
 *
 * 注册方式：`config/database.php` 里把 SQLite 连接的 `type` 换成本类，并显式指定 SQLite Builder；
 * `base\DataSource::driver()` 负责把连接器类名还原成 `sqlite` 驱动名。
 */
class SqliteConnector extends \think\db\connector\Sqlite
{
    /**
     * 建立连接后立即设置 SQLite 的写并发参数（2026-12-14）
     *
     * 为什么需要：默认的 rollback journal 模式下，写事务期间读会被阻塞；
     * 而且**没有 busy_timeout** 时，遇到锁冲突是立刻抛 `SQLITE_BUSY`，
     * 而不是等一会儿重试 —— 单机小流量站点最可能踩到的就是这个。
     *
     * 三个 PRAGMA：
     *   · `journal_mode = WAL`  —— 读不阻塞写、写不阻塞读（同机多进程同一个库时尤其明显）
     *   · `busy_timeout = 5000` —— 锁冲突等 5 秒再放弃，把「偶发失败」变成「稍慢但成功」
     *   · `synchronous = NORMAL`—— WAL 下的常规折中（掉电最多丢最后一个事务，不会损坏库）
     *
     * 失败一律吞掉：只读目录、网络盘、内存库等场景 WAL 建不起来，
     * 这时退回驱动默认行为即可，不能因为优化参数让站点起不来。
     */
    public function connect(array $config = [], $linkNum = 0, $autoConnection = false): PDO
    {
        $pdo = parent::connect($config, $linkNum, $autoConnection);
        $this->applyConcurrencyPragmas($pdo);

        return $pdo;
    }

    /**
     * 给连接设置并发相关 PRAGMA（幂等；失败静默降级）
     */
    private function applyConcurrencyPragmas(PDO $pdo): void
    {
        try {
            $pdo->exec('PRAGMA journal_mode = WAL');
            $pdo->exec('PRAGMA busy_timeout = 5000');
            $pdo->exec('PRAGMA synchronous = NORMAL');
        } catch (\Throwable $e) {
            // 故意忽略：优化失败不影响可用性
        }
    }

    /**
     * 取得数据表的字段信息（覆盖上游实现，仅修正 autoinc 判定，其余字段保持原语义）
     */
    public function getFields(string $tableName): array
    {
        [$tableName] = explode(' ', $tableName);

        $sql    = 'PRAGMA table_info( \'' . $tableName . '\' )';
        $pdo    = $this->getPDOStatement($sql);
        $result = $pdo->fetchAll(PDO::FETCH_ASSOC);
        $info   = [];

        if (!empty($result)) {
            foreach ($result as $val) {
                $val = array_change_key_case($val);

                $pk = '1' == $val['pk'];
                // 只有 INTEGER 家族的主键才是 rowid 别名（自增）；TEXT/CHAR/其它一律不是
                $autoinc = $pk && stripos((string) $val['type'], 'INT') === 0;

                $info[$val['name']] = [
                    'name'    => $val['name'],
                    'type'    => $val['type'],
                    'notnull' => 1 === $val['notnull'],
                    'default' => $val['dflt_value'],
                    'primary' => $pk,
                    'autoinc' => $autoinc,
                ];
            }
        }

        return $this->fieldCase($info);
    }
}
