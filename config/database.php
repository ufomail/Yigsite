<?php
use think\facade\Env;

// SQLite 数据库路径
$sqlitePath = (string) Env::get('database.sqlite_path', '');
if ($sqlitePath === '') {
    $sqlitePath = __DIR__ . '/../database/crm.db';
} elseif (preg_match('#^(/|[A-Za-z]:[\\\\/])#', $sqlitePath) !== 1) {
    // 相对路径一律按「项目根」解析。
    // 为什么：`.env` 里写的是 `./database/yigsite.db`，而相对路径由 **进程 cwd** 决定——
    // `php think run` 的 cwd 是项目根，PHP-FPM 的 cwd 是 public/，于是同一份配置
    // 在 CLI 下正常、在 nginx+FPM 下报 `SQLSTATE[HY000] [14] unable to open database file`。
    $sqlitePath = dirname(__DIR__) . '/' . preg_replace('#^\./#', '', str_replace('\\', '/', $sqlitePath));
}

// SQLite 部署时 `mysql` 连接是同一文件的别名连接（docs/sqlite-deployment.md §1.3）；
// 它也必须是自定义连接器，否则 ULID/TEXT 主键仍会被 think-orm 误标 autoinc。
$dbType = (string) Env::get('database.type', 'mysql');
if (strtolower($dbType) === 'sqlite') {
    $dbType = \base\db\SqliteConnector::class;
}
$dbBuilder = str_contains($dbType, '\\') ? \think\db\builder\Sqlite::class : null;

return [
    // 默认使用的数据库连接配置
    'default'         => Env::get('database.driver', 'mysql'),

    // 自定义时间查询规则
    'time_query_rule' => [],

    // 自动写入时间戳字段
    // true为自动识别类型 false关闭
    // 字符串则明确指定时间字段类型 支持 int timestamp datetime date
    'auto_timestamp'  => false,

    // 时间字段取出后的默认时间格式
    'datetime_format' => 'Y-m-d H:i:s',

    // 数据库连接配置信息
    'connections'     => [
        'mysql' => [
            // 数据库类型（SQLite 部署时这里也是自定义连接器，见文件头）
            'type'              => $dbType,
            // 连接器子类时必须显式指定 Builder；MySQL 部署不落这个键
            ...($dbBuilder ? ['builder' => $dbBuilder] : []),
            // 服务器地址
            'hostname'          => Env::get('database.hostname', '127.0.0.1'),
            // 数据库名
            'database'          => Env::get('database.database', 'gtsys'),
            // 用户名
            'username'          => Env::get('database.username', 'root'),
            // 密码
            'password'          => Env::get('database.password', 'phpts'),
            // 端口
            'hostport'          => Env::get('database.hostport', '3306'),
            // 数据库连接参数
            'params'            => [],
            // 数据库编码默认采用utf8
            'charset'           => Env::get('database.charset', 'utf8'),
            // 数据库表前缀
            'prefix'            => Env::get('database.prefix', 'cd_'),

            // 数据库部署方式:0 集中式(单一服务器),1 分布式(主从服务器)
            'deploy'            => 0,
            // 数据库读写是否分离 主从式有效
            'rw_separate'       => false,
            // 读写分离后 主服务器数量
            'master_num'        => 1,
            // 指定从服务器序号
            'slave_no'          => '',
            // 是否严格检查字段是否存在
            'fields_strict'     => false,
            // 是否需要断线重连
            'break_reconnect'   => false,
            // 监听SQL
            'trigger_sql'       => true,
            // 开启字段缓存
            'fields_cache'      => false,
            // 字段缓存路径
            'schema_cache_path' => app()->getRuntimePath() . 'schema' . DIRECTORY_SEPARATOR,
        ],

        // SQLite 连接
        'sqlite' => [
            // 自定义连接器：只有 INTEGER PRIMARY KEY 才标 autoinc，避免 ULID/TEXT 主键被 rowid 覆盖
            'type'              => \base\db\SqliteConnector::class,
            // 用连接器子类时框架拼不出 Builder，必须显式指定
            'builder'           => \think\db\builder\Sqlite::class,
            'database'          => $sqlitePath,
            'prefix'            => Env::get('database.prefix', 'cd_'),
            'params'            => [],
            'fields_strict'     => false,
            'break_reconnect'   => false,
            'trigger_sql'       => true,
        ],
    ]
    // 「数据源管理」（cd_data_source）里维护的连接独立存放在 config/datasource.php：
    // 界面与「同步到配置」**只写那个文件**；本文件上面的显式声明（mysql / sqlite 等）
    // 纯手工维护，任何同步路径都不会改写它 —— 所以 `$sqlitePath` 这类表达式可以放心用。
    // 用 `+`（左侧优先）而非 array_merge：万一两边出现同名连接，以本文件的显式声明为准。
    + (is_file(__DIR__ . '/datasource.php') ? (array) require __DIR__ . '/datasource.php' : []),
];
