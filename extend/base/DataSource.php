<?php
namespace base;

use think\facade\Db;

/**
 * 数据源注册与解析（2026-09-21「多数据管理最小闭环」L0 底座）
 *
 * ## 一、存在理由（要解决的真实故障）
 *
 * 全仓有 20+ 处按**连接名**取连接与前缀的写法：
 *   `Db::connect($connect)`、`config('database.connections.' . $connect . '.prefix')`
 * 而 `$connect` 来自 `cd_table.connect`（用户可填的自由文本，验证器只校验了 `max:100`）。
 * 一旦填了**未声明的连接名**，后果分两种，都是静默的：
 *   · `config('database.connections.xxx')` 返回 `null` → 前缀丢失 → SQL 打到**无前缀表名**上；
 *   · `Db::connect('xxx')` 抛 `InvalidArgumentException: Undefined db config:xxx` —— 报错点离
 *     "填错的那个字"很远，排查成本高（2026-09-09 曾因连接归一问题致 16 张表×233 字段重复插入）。
 *
 * 本类把"连接名是否可用"从散落的隐式假设，收敛为**一个可校验、可体检的入口**：
 *   · 写元数据时：`assertUsable()` 在落库前拦住非法连接名（G3）；
 *   · 取前缀时：`prefix()` 声明式失败，不再返回静默 null；
 *   · 运维体检：`all()` / `test()` 供 `php gtsys datasource` 列出并逐个探测连通性。
 *
 * ## 二、语义边界（与存量数据兼容，**不做迁移**）
 *
 * `cd_table.connect` 存量的三种写法都表示"默认连接"，必须继续放行：
 *   `''`（现行语义）、`NULL`、以及历史写入的**默认连接名本身**（如 `'mysql'`）。
 * 故 `normalize()` 把默认连接名归一为 `''`，`exists()` 对空串直接放行。
 * **本类只做判定、不改写取值** —— 擅自把 `'mysql'` 改写成 `''` 会去撞 `is_sys=1` 表的
 * 字段锁（`connect` 是锁定字段，"空 connect 被回填默认连接名"即判定为修改锁定字段而整单失败）。
 *
 * ## 三、与"数据源注册表"的关系（后续扩展点）
 *
 * 现状连接名来自 `config/database.php` 的 `connections` 显式声明、`config/datasource.php`
 * （「数据源管理」生成）与 `cd_data_source` 注册表三者（2026-09-22 架构）。
 * 若将来落地 `cd_data_source` 表（模式 A：同一 host 换 database），**只需扩展本类的
 * `names()` / `configOf()` 两个方法**（先查注册表、未命中回落 config），调用方零改动。
 *
 * @package base
 */
class DataSource
{
    /**
     * 注册表原始行缓存（`code` => 行），null = 尚未读取
     *
     * 一次请求只读一次库（改元数据即时生效的前提是**不跨请求缓存** —— 用静态属性而非 Cache）。
     */
    private static ?array $registryCache = null;

    /**
     * 由注册表**热注册**进 config 的连接名（`code` => true）
     *
     * 为什么需要它：`configOf()` 会把注册表数据源合并进 `config('database.connections')`（为了让
     * `Db::connect()` / 模型 `protected $connection` 照常工作）。这会让**同一请求内**后续的
     * 「这个 name 是文件声明的还是库内注册的」判定失真 —— 首次实测即踩到：`describe()` 先热注册、
     * 再判 `array_key_exists` → 把注册表项误报成 `source=config`，`shadowed()` 也随之误报
     * "被 config 遮蔽"（2026-09-21）。故用本标记把"热注册来的"与"文件声明的"分开记。
     */
    private static array $hotRegistered = [];

    /**
     * 「数据源管理」生成文件的**历史**标记（2026-09-21 引入，2026-09-22 架构调整后仅用于识别残留）
     *
     * 旧架构把受管连接写在 `config/database.php` 的这道标记之间，实测出过事故：
     * 显式声明的 `sqlite`（`'database' => $sqlitePath`）被搬进区块 → 表达式退化成硬编码字面量，
     * `.env` 的 `DATABASE_SQLITE_PATH` 静默失效。
     *
     * 新架构（2026-09-22，负责人口径）：**受管连接独立成 `config/datasource.php`**，
     * `database.php` 只以 `[...显式声明...] + (is_file(...) ? require ... : [])` 引入它 ——
     * 于是「界面写入」与「显式声明」在物理上分处两个文件，UI 再也动不到 `mysql` / `sqlite` 这些手写声明。
     * 本常量保留只有一个用途：识别存量文件里是否还残留旧区块（`exportToConfig()` 会在返回里提示迁移）。
     */
    private const MANAGED_BEGIN = '//@datasource:begin';

    private const MANAGED_END = '//@datasource:end';

    /**
     * 受管区块（`config/datasource.php`）内的连接名缓存（null = 尚未读取）
     *
     * 为什么要缓存：四处判定（`configNames()` / `registryUsable()` / `shadowed()` / `assertValidCode()`）
     * 都要问"这个名字是不是受管项"，每处读一次文件是不可接受的；同 `$registryCache`
     * 一样按"进程内一次"缓存（改文件后可用 `flushCache()` 清）。
     */
    private static ?array $managedCache = null;

    /**
     * **受管区块之外**显式声明的连接名缓存（null = 尚未读取，2026-09-22 新增）
     *
     * 与 `$managedCache` 是互补的一对：那两个名字集合**只应由文件位置决定**，
     * 不该再叠一层"运行期 config 数组 / 热注册标记"的判定 —— 后者会失真，
     * 实测后果是"显式声明的 sqlite 被当成注册项写进受管区块"（见 `fileDeclaredNames()`）。
     */
    private static ?array $declaredCache = null;

    /**
     * 默认连接名（`config('database.default')`，如 `mysql`）
     *
     * 兜底 `'mysql'`：配置缺失时也不能返回空串 —— 否则 `config('database.connections..prefix')`
     * 会因连续点号解析失败而静默取空。
     */
    public static function defaultName(): string
    {
        $name = (string) config('database.default');

        return $name !== '' ? $name : 'mysql';
    }

    /**
     * 已声明的连接名清单 = `config/database.php` 的显式声明 ∪ `config/datasource.php` 的受管连接
     *                     ∪ 注册表可用数据源
     *
     * 顺序：config 在前（D2：它是显式权威），注册表补其后。去重防同一 code 出现两次。
     *
     * @return string[]
     */
    public static function names(): array
    {
        $configNames = array_values(array_map('strval', array_keys((array) config('database.connections'))));

        return array_values(array_unique(array_merge($configNames, array_keys(self::registryUsable()))));
    }

    /**
     * 归一连接名：`null` / `''` / 默认连接名 → `''`（空串承载"默认连接"语义）
     *
     * 注意：本方法**只归一、不校验**（不抛异常），供"只是要把两种默认写法抹平"的场景使用；
     * 需要拦截非法连接名时用 `assertUsable()`。
     */
    public static function normalize($connect): string
    {
        $name = is_string($connect) ? trim($connect) : '';

        if ($name === '' || $name === self::defaultName()) {
            return '';
        }

        return $name;
    }

    /**
     * 连接名是否可用（空串 = 默认连接，恒可用；默认连接名本身也放行）
     */
    public static function exists($connect): bool
    {
        $name = is_string($connect) ? trim($connect) : '';

        if ($name === '') {
            return true;
        }

        return in_array($name, self::names(), true);
    }

    /**
     * 断言连接名可用，返回归一后的取值（`''` 或具体连接名）
     *
     * 失败即抛 `InvalidArgumentException`：消息里带上**可用连接名清单**与修复指引，
     * 让"填错一个字"在落库前就被打回，而不是等运行期在 `Db::connect()` 处炸出
     * `Undefined db config`（那时已离现场很远）。
     *
     * @param mixed  $connect cd_table.connect 的取值（可能为 null / '' / 'mysql'）
     * @param string $scene   场景描述（进错误消息，便于定位是谁在校验）
     * @throws \InvalidArgumentException 连接名未声明时
     */
    public static function assertUsable($connect, string $scene = ''): string
    {
        if (self::exists($connect)) {
            return self::normalize($connect);
        }

        $bad   = trim((string) $connect);
        $avail = implode(', ', self::names());
        $where = $scene !== '' ? $scene . '：' : '';

        throw new \InvalidArgumentException(sprintf(
            '%s数据库连接 `%s` 未在 config 中声明（可用：%s）。'
            . '请改为已有连接名，或先在 config/database.php 的 connections 中显式声明该连接。',
            $where,
            $bad,
            $avail !== '' ? $avail : '（当前无任何连接配置）'
        ));
    }

    /**
     * 解析为**实际连接名**（空串 → 默认连接名），非法则抛
     *
     * 与 `assertUsable()` 的分工：那个面向"元数据里的 connect 取值"（空串有意义、要保留），
     * 这个面向"马上要用它取配置"的场景（必须得到一个能喂给 `config()` / `Db::connect()` 的名字）。
     */
    public static function resolveName($connect): string
    {
        self::assertUsable($connect, '读取数据源配置');

        $name = is_string($connect) ? trim($connect) : '';

        return $name !== '' ? $name : self::defaultName();
    }

    /**
     * 取连接配置数组（不含任何改写；非法连接名抛异常）
     *
     * @return array<string,mixed>
     */
    public static function configOf($connect): array
    {
        $name = self::resolveName($connect);

        // D2：`config/database.php` 优先 —— 配置文件是运维的**显式权威**，库内数据不得悄悄覆盖它
        $configured = config('database.connections.' . $name);
        if (is_array($configured)) {
            return $configured;
        }

        // 注册表数据源（cd_data_source，2026-09-21）：合并默认连接 + 本行非空字段覆盖，并**热注册**
        // 成正式连接名 —— 之后 `Db::connect($name)`、模型的 `protected $connection` 全部照常工作
        $row = self::registryUsable()[$name] ?? null;
        if ($row === null) {
            // resolveName 刚校验过存在性，走到这里说明注册表在两处读取之间被改动（如刚被软删）
            throw new \InvalidArgumentException(sprintf('数据源 `%s` 不可用（注册表项已失效，请刷新）', $name));
        }

        $cfg = self::mergeRegistry($row);
        config(['connections' => array_merge((array) config('database.connections'), [$name => $cfg])], 'database');
        self::$hotRegistered[$name] = true;   // 标记来源，别让后续"是否 config 声明"的判定失真

        return $cfg;
    }

    /**
     * 把注册表数据源**批量热注册**进 `config('database.connections')`（应用启动期调用一次）
     *
     * 存在的理由：生成代码里写的是 `protected $connection = '{code}'` 字面量，框架直接
     * `Db::connect($code)` —— 那条路径**不经过** `configOf()`，不预热就会抛
     * `Undefined db config`。由 `base\DataSourceBootstrap`（注册在 `app/service.php`）在 boot 期调用。
     *
     * 单个数据源配置异常（例如驱动类写错）不应影响整体启动 —— 它会在真正被用到时再报错。
     */
    public static function registerAll(): void
    {
        foreach (array_keys(self::registryUsable()) as $code) {
            try {
                self::configOf((string) $code);
            } catch (\Throwable $e) {
                // 吞掉：预热是"尽力而为"，不改变各数据源自身的失败语义
            }
        }
    }

    /**
     * 清空注册表缓存，并把**热注册**出来的连接从 config 中摘除（文件声明的原样保留）
     *
     * 用途：① 长驻进程（常驻 worker）在元数据被改动后刷新；② 单元测试在插入/删除注册表行后
     * 让解析重新读库。**不要**只清 `$registryCache` —— 那会留下已热注册的 config 键，
     * 使后续"是否文件声明"的判定与 `shadowed()` 一起失真（对称清理才自洽）。
     */
    public static function flushCache(): void
    {
        if (self::$hotRegistered !== []) {
            $connections = (array) config('database.connections');
            foreach (array_keys(self::$hotRegistered) as $name) {
                unset($connections[$name]);
            }
            config(['connections' => $connections], 'database');
        }

        self::$registryCache = null;
        self::$hotRegistered = [];
        self::$managedCache  = null;   // 配置文件可能刚被 exportToConfig() 重写，受管区块要重读
        self::$declaredCache = null;   // 同理：显式声明段也可能被改写，必须与受管缓存一起失效
    }

    /**
     * 注册表原始行（`code` => 行；**含非法 code 与被遮蔽项**，进程内只读一次）
     *
     * 降级容错：`cd_data_source` 表不存在（老库 / 未建表的客户环境）或库不可用时**静默返回空** ——
     * 一张可选表的缺失，绝不能让整个运行期打崩（此时系统仍可用 config 数据源）。
     *
     * @return array<string,array<string,mixed>>
     */
    private static function registryRows(): array
    {
        if (self::$registryCache !== null) {
            return self::$registryCache;
        }

        try {
            $rows = Db::name('data_source')
                ->whereNull('delete_time')
                ->where('status', 1)
                ->select()
                ->toArray();
        } catch (\Throwable $e) {
            return self::$registryCache = [];
        }

        $out = [];
        foreach ($rows as $row) {
            $code = strtolower(trim((string) ($row['code'] ?? '')));
            if ($code !== '') {
                $out[$code] = $row;   // 同一 code 多条时后者覆盖（唯一索引本应拦住，这里只求不崩）
            }
        }

        return self::$registryCache = $out;
    }

    /**
     * 可用的数据源行（`code` => 行）：过滤掉**非法 code**与**被文件显式声明遮蔽**的项
     *
     * 2026-09-21 简化（负责人口径）：**不再区分"配置文件镜像行 / 库内注册行"** ——
     * `cd_data_source` 已定位为 `config/database.php` 的**配置 WebUI**，表与文件是同一份数据的
     * 两种视图，于是行上的"来源"标记是**冗余的**：哪些行来自文件的显式段，看**文件位置**即可判断
     * （`configNames()` / `managedNames()`），不必再往每行上刻一个 `origin`。
     *
     * D3：`code` 即连接名，必须是 `^[a-z][a-z0-9_]*$`；与文件显式声明重名时以文件为准（D2）。
     */
    private static function registryUsable(): array
    {
        // 遮蔽判定**只看文件**（`fileDeclaredNames()`）：早先用"运行期 config 数组 − 热注册 − 受管投影"，
        // 在 flushCache 摘除热注册键时会误判，把显式声明当成注册项写回受管区块（2026-09-22 实测事故）
        $declared = self::fileDeclaredNames();
        $out      = [];

        foreach (self::registryRows() as $code => $row) {
            if (!preg_match('/^[a-z][a-z0-9_]*$/', (string) $code)) {
                continue;   // 非法连接名：忽略（describe/CLI 会在 shadowed 里提示）
            }
            if (in_array((string) $code, $declared, true)) {
                continue;   // D2：被文件**显式声明**的同名项遮蔽（显式声明优先，本表不得覆盖它）
            }
            $out[(string) $code] = $row;
        }

        return $out;
    }

    /**
     * 被**忽略**的数据源行（仅限 `code` 非法）—— 仅供体检命令提示，不参与解析
     *
     * 为什么要单独暴露：这些行在界面上看着"配了"，实际却不生效。不提示就是静默失效
     * （用户以为换了库，其实还在默认库上）。
     *
     * 2026-09-21 简化：**不再报"与 config 重名被遮蔽"**。因为 `cd_data_source` 已是
     * `config/database.php` 的配置 WebUI —— 表里出现 `mysql`/`sqlite` 这类**文件显式声明**的连接
     * 是**正常且必要**的（WebUI 得看得见全部连接），把它们报成"冲突"纯属噪音。
     *
     * @return array<int,array{code:string,title:string,reason:string}>
     */
    public static function shadowed(): array
    {
        $out = [];

        foreach (self::registryRows() as $code => $row) {
            if (!preg_match('/^[a-z][a-z0-9_]*$/', (string) $code)) {
                $out[] = [
                    'code'   => (string) $code,
                    'title'  => (string) ($row['title'] ?? ''),
                    'reason' => '连接名非法（须匹配 ^[a-z][a-z0-9_]*$）',
                ];
            }
        }

        return $out;
    }

    /**
     * 合并注册表行 → 连接配置（D1：**留空 = 继承默认连接**）
     *
     * 「模式 A」的本质就是"同一套连接参数只换库名"，所以只填 `code/title/database_name` 即可 ——
     * 不必把密码抄第二遍（既省事，也不扩大凭据落库面）。要独立账号/主机时才填对应列。
     */
    private static function mergeRegistry(array $row): array
    {
        $cfg = (array) config('database.connections.' . self::defaultName());

        // 注册表列名 → 连接配置键名（driver 列对应 config 的 type 键）
        $map = [
            'driver'   => 'type',
            'hostname' => 'hostname',
            'hostport' => 'hostport',
            'username' => 'username',
            'password' => 'password',
            'charset'  => 'charset',
            'prefix'   => 'prefix',
        ];
        foreach ($map as $col => $key) {
            $val = trim((string) ($row[$col] ?? ''));
            if ($val !== '') {
                $cfg[$key] = $val;   // 非空才覆盖 → 空 = 继承
            }
        }

        // 库名是模式 A 的核心（必填）：缺失会把连接指回默认库，属**静默连错库**
        $cfg['database'] = trim((string) ($row['database_name'] ?? ''));

        // 只读数据源 → 走 **PDO 连接参数**（2026-09-21 改：原先是自定义连接器类）：
        //   · MySQL ：`MYSQL_ATTR_INIT_COMMAND`（PDO 原生钩子，连接建立后自动执行该 SQL）
        //   · SQLite：`SQLITE_ATTR_OPEN_FLAGS = SQLITE_OPEN_READONLY`（以只读方式打开库文件，**文件级**，
        //             比原先的会话级 `PRAGMA query_only` 更强）
        // 二者都由数据库自身拒绝写（DML + DDL），**无法被应用层绕过**；
        // DDL 层的 assertWritable() 作为更早失败、消息更友好的一层保留。
        //
        // 只读仍走 params（PDO 原生参数），不依赖连接器类。
        //
        // 2026-10-20 起 SQLite 连接使用自定义连接器 base\db\SqliteConnector（修 TEXT/ULID 主键
        // 被 think-orm 误标 autoinc）；因此 SQLite 连接的 type 是类名，config 显式补 Sqlite Builder，
        // 驱动名由 driver() 按继承的框架连接器还原。MySQL 连接仍保持 type=mysql，不需要额外处理。
        // 仍然不另存 driver_name：driver() 的结果就是唯一真实驱动名。
        // 失败仍是 fail-closed：INIT_COMMAND 里的 SQL 出错 → 连接建立即失败；常量未定义 → PHP Error。
        if ((int) ($row['is_readonly'] ?? 0) === 1) {
            $driver = strtolower(trim((string) ($cfg['type'] ?? 'mysql')));
            $cfg['params'] = (array) ($cfg['params'] ?? []) + ($driver === 'sqlite'
                ? [\PDO::SQLITE_ATTR_OPEN_FLAGS => \PDO::SQLITE_OPEN_READONLY]
                : [\PDO::MYSQL_ATTR_INIT_COMMAND => 'SET SESSION TRANSACTION READ ONLY']);
        }

        return $cfg;
    }

    /**
     * **文件声明**的连接名（`config/database.php`，**排除**运行时热注册的注册表数据源）
     *
     * 为什么要与 `names()` 区分：`configOf()` 会把注册表数据源热注册进
     * `config('database.connections')`，于是启动之后那个数组**同时含两类来源**。
     * 需要"只针对配置文件"的操作（如 `datasource sync` 的镜像、`shadowed()` 的冲突判定）
     * 必须用本方法，否则会把库内注册项误当成文件声明项 —— 实测就撞过：sync 把库内注册的
     * `picpim` 判成"与 config 同名冲突"（2026-09-21）。
     *
     * 2026-09-21 增补、2026-09-22 随架构调整定稿：**受管连接**（由 `exportToConfig()` 从注册表生成）
     * 的名字也一并排除 —— 它们写进了文件，但**来源仍是注册表**：不排除的话，
     * `datasource sync` 会拿注册表的投影去镜像注册表自己（回环），`shadowed()` 会把
     * "已生效的注册表项"误报成"被 config 遮蔽"。
     * 新架构下这些名字在 `config/datasource.php`（`managedNames()`），不再与显式声明同文件。
     *
     * @return string[]
     */
    public static function configNames(): array
    {
        return self::fileDeclaredNames();
    }

    /**
     * `config/database.php` 的物理路径（**显式声明**所在文件，程序只读不写）
     */
    private static function configFile(): string
    {
        return app()->getConfigPath() . 'database.php';
    }

    /**
     * `config/datasource.php` 的物理路径（**受管连接**所在文件，`exportToConfig()` 唯一的写入目标）
     *
     * 与 `configFile()` 分开的理由见 `MANAGED_BEGIN` 注释：物理上隔离"UI 写入"与"手写声明"。
     * 该文件可能不存在（从未同步过 / 客户环境手工删掉）—— 调用方一律按"没有额外连接"处理。
     */
    private static function datasourceFile(): string
    {
        return app()->getConfigPath() . 'datasource.php';
    }

    /**
     * **受管连接名**（`config/datasource.php` 的顶层键，由「数据源管理」同步生成）
     *
     * 语义：这些名字来自 `cd_data_source`，不是运维的显式声明 ——
     * 判定"是否被 config 遮蔽""是否与 config 重名"时必须把它们排除，否则投影会把本体判成冲突。
     *
     * 兼容存量：若 `config/database.php` 里还残留旧的 `//@datasource:begin~end` 区块
     * （2026-09-22 架构调整前的格式），该区块内的名字也算受管 —— 这样迁移期间两份投影
     * 不会互相被当成"显式声明"。
     *
     * @return string[]
     */
    public static function managedNames(): array
    {
        if (self::$managedCache !== null) {
            return self::$managedCache;
        }

        $file = self::datasourceFile();
        $names = is_file($file) ? self::parseTopLevelNames((string) file_get_contents($file)) : [];

        // 存量兼容：旧格式的受管区块（写在 database.php 里）也算受管名
        $legacy = self::configFile();
        if (is_file($legacy)) {
            $names = array_merge($names, self::parseManagedBlockNames((string) file_get_contents($legacy)));
        }

        return self::$managedCache = array_values(array_unique($names));
    }

    /**
     * **受管区块之外**（= 真正的"文件显式声明"）的连接名
     *
     * 2026-09-22 新增，替换原先"`config('database.connections')` 的键 − 热注册 − 受管投影"的判定。
     *
     * ## 为什么必须换
     *
     * 旧判定有两处失真，合起来会把**显式声明**写进受管区块：
     *   ① 它读的是**运行期 config 数组**，而 `flushCache()` 会按 `$hotRegistered` 从中 `unset` 连接；
     *   ② 它把"已在受管区块里的项"排除在"显式声明"之外。
     * 于是只要某个连接（实测是 `sqlite`）**一次**被判成注册项写进受管区块，此后就自我维持：
     * `managedNames()` 含它 → `registryUsable()` 不再排除它 → 每次「同步到配置」都继续写它。
     * 而受管区块的内容由 `mergeRegistry()` **展开成字面量**，显式声明里的表达式就此永久丢失 ——
     * 实测 `$sqlitePath`（`Env::get('database.sqlite_path') ?: __DIR__ . '/../database/gtsys.db'`）
     * 被替换成硬编码的绝对路径，用户在 `.env` 里配的 `DATABASE_SQLITE_PATH` 彻底失效。
     *
     * ## 判定口径
     *
     * **只看文件，不看运行期状态**：`config/database.php` 的 `connections` 段里按**方括号深度 = 1**
     * 取那一层的键（先摘掉存量环境可能残留的旧受管区块），故 `'type' => …` 这类连接内部键
     * 不会被当成连接名。`flushCache()` 与热注册都不会再影响它。
     *
     * 2026-09-22 架构调整后，受管连接已独立到 `config/datasource.php`（见 `managedNames()`），
     * 两个集合由**文件**天然分开 —— 界面写入再也碰不到 `mysql` / `sqlite` 这类手写声明。
     *
     * @return string[]
     */
    public static function fileDeclaredNames(): array
    {
        if (self::$declaredCache !== null) {
            return self::$declaredCache;
        }

        $file = self::configFile();
        $src  = is_file($file) ? (string) file_get_contents($file) : '';

        return self::$declaredCache = self::parseDeclaredNames($src);
    }

    /**
     * 从 **`config/database.php` 源码**里抽出"文件显式声明"的连接名（供 `fileDeclaredNames()` 与单测复用）
     *
     * 口径：`connections` 段里**方括号深度 = 1** 那一层的键，且跳过注释行。
     * 新架构下受管连接已搬去 `config/datasource.php`，本方法见到的就是纯手写声明；
     * 仍先摘掉旧格式区块（存量环境迁移前的文件），避免把残留投影误算成显式声明。
     * `database.php` 里那句 `+ (is_file(...) ? (array) require __DIR__ . '/datasource.php' : [])`
     * 不会干扰：`require` 表达式里没有 `'name' =>` 形态的键。
     *
     * @param string $src config/database.php 的源码
     * @return string[]
     */
    private static function parseDeclaredNames(string $src): array
    {
        if ($src === '') {
            return [];
        }

        // ① 摘掉受管区块：它写在文件里，但**来源是注册表**，不算"文件显式声明"
        $plain = (string) preg_replace(
            '/' . preg_quote(self::MANAGED_BEGIN, '/') . '.*?' . preg_quote(self::MANAGED_END, '/') . '/s',
            '',
            $src
        );

        // ② 只扫 connections 段（`default` / `time_query_rule` 等顶层键不可当连接名）
        $pos = strpos($plain, "'connections'");
        if ($pos === false) {
            return [];
        }

        $names = [];
        $depth = 0;
        foreach (preg_split('/\R/', substr($plain, $pos)) ?: [] as $line) {
            $trim = ltrim($line);
            // 注释行不算声明：`// 'sqlite' => [...]` 是注释掉的连接
            $isComment = $trim === ''
                || str_starts_with($trim, '//')
                || str_starts_with($trim, '*')
                || str_starts_with($trim, '/*');

            // 先判定后累加深度：连接名那一行本身在 depth=1 处被看见
            if (!$isComment && $depth === 1 && preg_match("/^'([a-z][a-z0-9_]*)'\s*=>/", $trim, $m) === 1) {
                $names[] = $m[1];
            }

            $depth += substr_count($line, '[') - substr_count($line, ']');
        }

        return array_values(array_unique($names));
    }

    /**
     * 解析 `config/datasource.php` 源码里的**顶层**连接名
     *
     * 该文件由 `buildDatasourceFile()` 生成，形态固定为 `return [ 'code' => [ … ], … ];`，
     * 故"顶层"= 方括号深度 1 那一层。不用单条正则直抓的原因：每个连接内部还有
     * `'type'` / `'hostname'` 等同形键，一律匹配会把它们当成连接名。
     *
     * @return string[]
     */
    private static function parseTopLevelNames(string $src): array
    {
        return self::collectNamesByDepth($src, 1);
    }

    /**
     * 解析**旧格式**受管区块（写在 `config/database.php` 的 `//@datasource:begin~end` 之间）的连接名
     *
     * 仅服务于存量迁移期（2026-09-22 之前生成的文件）；新格式下返回空数组。
     *
     * @return string[]
     */
    private static function parseManagedBlockNames(string $src): array
    {
        $begin = strpos($src, self::MANAGED_BEGIN);
        if ($begin === false) {
            return [];
        }
        $end = strpos($src, self::MANAGED_END, $begin);
        if ($end === false) {
            return [];
        }

        return self::collectNamesByDepth(
            substr($src, $begin + strlen(self::MANAGED_BEGIN), $end - $begin - strlen(self::MANAGED_BEGIN)),
            0
        );
    }

    /**
     * 按"方括号深度等于 `$atDepth` 的那一层"收集 `'code' =>` 键（注释行不计）
     *
     * @param string $src     待解析源码片段
     * @param int    $atDepth 目标层深度（整文件解析用 1；旧区块片段用 0）
     * @return string[]
     */
    private static function collectNamesByDepth(string $src, int $atDepth): array
    {
        $names = [];
        $depth = 0;

        foreach (preg_split('/\R/', $src) ?: [] as $line) {
            $trim = ltrim($line);
            $isComment = $trim === ''
                || str_starts_with($trim, '//')
                || str_starts_with($trim, '*')
                || str_starts_with($trim, '/*');

            // 先判定后累加深度：键所在那一行本身应算在目标层
            if (!$isComment && $depth === $atDepth && preg_match("/^'([a-z][a-z0-9_]*)'\s*=>/", $trim, $m) === 1) {
                $names[] = $m[1];
            }

            $depth += substr_count($line, '[') - substr_count($line, ']');
        }

        return array_values(array_unique($names));
    }

    /**
     * 把注册表数据源**写回** `config/datasource.php`（表 → 文件的唯一实现）
     *
     * ## 为什么要有这个方向
     *
     * `php gtsys datasource sync` 是 **config → 表**（镜像，只服务展示与下拉）；
     * 本方法补上反向：**表 → 文件**，让界面上维护的数据源落成文件。收益是
     * "连接不再依赖启动期热注册"——框架原生 `Db::connect('code')`、模型
     * `protected $connection = 'code'`、以及**没有 `cd_data_source` 表的目标环境**都能直接用。
     *
     * ## 为什么写独立文件（2026-09-22 架构调整）
     *
     * 旧实现把受管连接写在 `config/database.php` 的 `//@datasource:begin~end` 区块里，
     * 与运维手写的显式声明**同处一个文件**，结果出过事故：显式声明的 `sqlite`
     * （`'database' => $sqlitePath`）被搬进区块 → 表达式退化成硬编码字面量、
     * `.env` 的 `DATABASE_SQLITE_PATH` 静默失效。
     * 现在受管连接独立成 `config/datasource.php`，`database.php` 只以
     * `[...显式声明...] + (is_file(__DIR__.'/datasource.php') ? require … : [])` 引入 ——
     * **界面写入与手写声明在物理上分处两个文件**，UI 再也动不到 `mysql` / `sqlite` 这类声明。
     *
     * ## 写出来的连接是**展开后自洽**的
     *
     * 每条都过 `mergeRegistry()`（D1：留空 = 继承默认连接），所以文件里的连接**不依赖**
     * 本类的合并逻辑即可工作；只读数据源写出的是只读 PDO 参数（语义不丢）。
     *
     * @param  bool  $dryRun 只算不写（供界面/CLI 预览）
     * @return array{codes:string[],changed:bool,file:string,content:string,legacy_block:bool}
     * @throws \RuntimeException 写入目标不可读 / 结构异常 / 写盘失败
     */
    public static function exportToConfig(bool $dryRun = false): array
    {
        // 先清进程内缓存：本方法几乎总在"刚写完库"之后被调用（增/改/删/还原），
        // 而 `registryRows()` 在**启动期预热**时就把整表读进静态缓存了 —— 不刷新就会把
        // 旧快照写回文件（2026-09-21 实测：删除数据源后 probe_cfg 仍留在受管区块里）
        self::flushCache();

        // 只导出"表里有、文件显式声明里没有"的连接：`registryUsable()` 已把被显式声明遮蔽的行排除
        $rows = self::registryUsable();

        // 兜底校验：显式声明的连接**不得**出现在导出结果里（新架构下它们由 database.php 手写维护，
        // 写进 datasource.php 只会是无效投影 —— `+` 运算符让左侧的显式声明胜出，UI 显示将与人所见不符）
        $forbidden = array_intersect(array_keys($rows), self::fileDeclaredNames());
        if ($forbidden) {
            throw new \RuntimeException(
                '拒绝导出：这些连接已在 config/database.php 中显式声明，不得写进 config/datasource.php —— '
                . implode('、', $forbidden)
            );
        }

        $file   = self::datasourceFile();
        $source = is_file($file) ? (string) file_get_contents($file) : '';
        $new    = self::buildDatasourceFile($rows);

        // 存量提示：旧的受管区块若还留在 database.php 里，两份投影会并存（显式声明仍优先，
        // 但界面显示可能对不上）—— 如实回报，由控制器/CLI 提示用户迁移
        $legacy = is_file(self::configFile())
            && strpos((string) file_get_contents(self::configFile()), self::MANAGED_BEGIN) !== false;

        if (!$dryRun && $new !== $source) {
            self::writeConfigFile($file, $new);
            self::flushCache();   // 受管名缓存与热注册都要按新文件重算
        }

        return [
            'codes'        => array_map('strval', array_keys($rows)),
            'changed'      => $new !== $source,
            'file'         => $file,
            'content'      => $new,
            'legacy_block' => $legacy,
        ];
    }

    /**
     * 生成 `config/datasource.php` 的完整源码
     *
     * 为什么整份生成而不是"区块替换"：这个文件**整个**都是受管的（没有手写内容），
     * 整份生成才能保证幂等、也让"UI 只写它"这条边界一目了然。
     *
     * @param array<string,array<string,mixed>> $rows
     */
    private static function buildDatasourceFile(array $rows): string
    {
        $lines   = [];
        $lines[] = '<?php';
        $lines[] = '';
        $lines[] = '// 数据源管理（cd_data_source）同步生成 —— 请勿手工编辑';
        $lines[] = '// 「数据源管理 → 同步到配置」整份覆盖本文件；要手工维护的连接请写 config/database.php 的';
        $lines[] = '// connections 显式声明（那里优先，且界面/同步永远不会改写它）。';
        $lines[] = '//';
        $lines[] = '// 由 base\\DataSource::exportToConfig() 写入；database.php 以';
        $lines[] = "// `[...显式声明...] + (is_file(__DIR__ . '/datasource.php') ? (array) require __DIR__ . '/datasource.php' : [])` 引入。";
        $lines[] = '';
        $lines[] = 'return [';

        foreach ($rows as $code => $row) {
            $cfg = self::mergeRegistry((array) $row);
            // 运行期绝对路径（app()->getRuntimePath() 的求值结果）不能固化进文件：换机器即失效
            unset($cfg['schema_cache_path']);

            $lines[] = sprintf("    '%s' => [", (string) $code);
            foreach ($cfg as $k => $v) {
                $lines[] = sprintf(
                    '        %s => %s,',
                    var_export((string) $k, true),
                    self::exportConfigValue((string) $k, $v)
                );
            }
            $lines[] = '    ],';
            $lines[] = '';
        }

        // 去掉最后一个连接后的空行：`return [` … `];` 之间保持紧凑
        if ($rows) {
            array_pop($lines);
        }

        $lines[] = '];';
        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * 受管区块里**单个配置值**的源码形态
     *
     * 特例：`params` 是 PDO 属性数组，键几乎都是 `PDO::*` 常量的**数字值**。直接 `var_export`
     * 会写出 `1002 => '…'` —— 配置文件里根本看不出 `1002` 是什么，而且 var_export 的多行格式
     * 还会把缩进搞乱（2026-09-21 实测受管区块里就是这样）。这里把它**符号化**成
     * `\PDO::MYSQL_ATTR_INIT_COMMAND => '…'`，并统一成项目惯用的短数组风格。
     */
    private static function exportConfigValue(string $key, $value): string
    {
        if ($key !== 'params' || !is_array($value)) {
            return is_array($value) && $value === [] ? '[]' : var_export($value, true);
        }

        if ($value === []) {
            return '[]';
        }

        $out = "[";
        foreach ($value as $pk => $pv) {
            $out .= sprintf(
                "\n            %s => %s,",
                is_int($pk) ? self::pdoConstName($pk) : var_export($pk, true),
                var_export($pv, true)
            );
        }

        return $out . "\n        ]";
    }

    /**
     * PDO 常量的数值 → 源码形态的常量名（找不到对应常量时回退数字字面量）
     *
     * ⚠️ 必须用**反射**取类常量：`get_defined_constants(true)['pdo']` 返回的是**全局常量**，
     * 而 PDO 的常量全是**类常量**（`PDO::MYSQL_ATTR_INIT_COMMAND`）—— 那里一个都取不到
     * （2026-09-21 实测：该分组常量数为 0，于是首版实现静默回退成 `1002`，看起来"没生效"）。
     *
     * 同值多常量时**优先驱动专属名**（`MYSQL_ATTR_*` / `SQLITE_ATTR_*`）：`PDO::ATTR_*` 里有不少
     * 与驱动属性同值的项，取错虽然运行时等价，但配置文件的可读性正是本方法存在的理由。
     */
    private static function pdoConstName(int $value): string
    {
        static $map = null;

        if ($map === null) {
            $map = [];
            foreach ((new \ReflectionClass(\PDO::class))->getConstants() as $name => $val) {
                if (!is_int($val)) {
                    continue;
                }
                $name   = (string) $name;
                $driver = str_contains($name, 'MYSQL_ATTR') || str_contains($name, 'SQLITE_ATTR');
                if (!isset($map[$val]) || ($driver && !str_contains((string) $map[$val], '_ATTR'))) {
                    $map[$val] = '\\PDO::' . $name;
                }
            }
        }

        return $map[$value] ?? (string) $value;
    }

    /**
     * 原子写 `config/datasource.php` + 备份（写坏会让整站起不来，故先自检、再备份、最后 rename）
     *
     * 顺序：自检 → 先备份 → 写临时文件 → `rename` 覆盖。`rename` 在同一分区上是原子的，
     * 因此不存在"写到一半被读到半截 PHP"的窗口。
     *
     * 2026-09-22：写入目标从 `config/database.php`（受管区块）改为独立的 `config/datasource.php` ——
     * 手写的显式声明（`mysql` / `sqlite` 等）从此**不会被任何同步路径碰**。
     */
    private static function writeConfigFile(string $file, string $content): void
    {
        // 生成内容自检（**先验证再覆盖**）：自检失败即抛错放弃写入 ——
        // 原文件一个字节不动，用户至多看到"同步失败"，而不是白屏。
        // 判据按目标文件区分：database.php 要含 connections 段，datasource.php 本身就是连接表
        self::assertConfigContentLoadable($file, $content, $file === self::configFile());

        $dir = runtime_path() . 'bak-datasource-config';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        // 备份名带毫秒：同一秒内的连续写入（如批量增改数据源）此前会互相覆盖，丢掉中间快照
        $stamp = date('Ymd-His') . '-' . substr((string) microtime(true), -4);
        @copy($file, $dir . DIRECTORY_SEPARATOR . 'datasource.php.' . $stamp);

        // 备份只留最近 20 份：这个目录会随"每次增改数据源"增长，不设上限迟早撑爆 runtime
        $old = glob($dir . DIRECTORY_SEPARATOR . 'datasource.php.*') ?: [];
        if (count($old) > 20) {
            sort($old);
            foreach (array_slice($old, 0, count($old) - 20) as $stale) {
                @unlink($stale);
            }
        }

        $tmp = $file . '.tmp' . getmypid();
        if (file_put_contents($tmp, $content) === false) {
            throw new \RuntimeException('写入数据源配置失败（临时文件不可写）：' . $tmp);
        }
        if (!rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException('写入数据源配置失败（覆盖 config/datasource.php 未成功）');
        }
    }

    /**
     * 配置内容自检：把生成好的源码写到探针文件并 `include` 一次，验证"能加载 + 结构正确"
     *
     * 两个目标文件的判据不同（2026-09-22 架构调整后）：
     *   · `config/database.php` —— 必须返回含 `connections` 段的数组（`$expectConnections = true`）；
     *   · `config/datasource.php` —— 本身就是"连接名 => 配置"的数组，逐个值必须是数组即可。
     * 真正的判据始终是"PHP 能把它读成预期结构"。用静态闭包 include 是为了**隔离变量作用域** ——
     * 被包含文件里的 `$sqlitePath` 之类局部变量不会污染本方法。
     *
     * 失败即抛 `RuntimeException`（调用方 `writeConfigFile()` 由此放弃覆盖原文件）。
     */
    private static function assertConfigContentLoadable(string $file, string $content, bool $expectConnections = true): void
    {
        $probe = $file . '.probe' . getmypid() . '.php';
        $label = basename($file);

        if (file_put_contents($probe, $content) === false) {
            throw new \RuntimeException('数据源配置自检失败（探针文件不可写）：' . $probe);
        }

        try {
            $loaded = (static function () use ($probe) {
                return include $probe;
            })();
        } catch (\Throwable $e) {
            @unlink($probe);
            throw new \RuntimeException(
                '生成的 ' . $label . ' 无法加载，已放弃写入（原文件未改动）：' . $e->getMessage()
            );
        }
        @unlink($probe);

        if (!is_array($loaded)) {
            throw new \RuntimeException('生成的 ' . $label . ' 结构异常（未返回数组），已放弃写入');
        }

        if ($expectConnections) {
            if (!isset($loaded['connections']) || !is_array($loaded['connections'])) {
                throw new \RuntimeException('生成的 ' . $label . ' 结构异常（缺少 connections 段），已放弃写入');
            }

            return;
        }

        // datasource.php：顶层键即连接名，值必须是配置数组
        foreach ($loaded as $code => $cfg) {
            if (!is_array($cfg)) {
                throw new \RuntimeException(
                    sprintf('生成的 %s 结构异常（连接 `%s` 的值不是配置数组），已放弃写入', $label, (string) $code)
                );
            }
        }
    }

    // ── 2026-09-21 移除 ──────────────────────────────────────────────
    // `mirrorRowFor()`（镜像行写入口径）与 `mirrorDrift()`（config↔表的漂移检测）随
    // 「`cd_data_source` = `config/database.php` 的**配置 WebUI**」这一定位一并删除：
    // 表与文件是**同一份数据的两种视图**，于是行上的"来源"标记（`origin` 列）与据此做的
    // 双向漂移比对都成了冗余 —— 哪些连接来自文件显式段，看**文件位置**即可判断
    // （`configNames()` / `managedNames()`），不必往每行刻标记，也不必让用户理解两套来源。

    /**
     * 该连接在元数据里的**等价写法清单**（用于 `whereIn` 过滤，2026-09-21 G5）
     *
     * `cd_table.connect` 对"默认连接"有三种历史写法：`''`（现行）、`NULL`（早期列可空）、
     * 以及**默认连接名本身**（如 `'mysql'`，旧版 `table add` 的默认值）。按连接过滤元数据时
     * 只写 `''` 会漏掉后两种 —— 实测本机 38 + 17 = 55 行，漏 17 行。
     *
     * 用法：
     *   `->whereIn('connect', DataSource::connectVariants($connect))`
     * 注意：MySQL 的 `IN` **不匹配 NULL**，若目标列可能为 NULL，请另加 `->whereOr('connect', null)`；
     * `cd_table.connect` 实测无 NULL 行（2026-09-21），故调用方按实际需要决定。
     *
     * @return string[] 归一后的连接名（非默认连接只有一项；默认连接含 '' 与默认连接名）
     */
    public static function connectVariants($connect): array
    {
        $store = self::normalize($connect);

        // 默认连接：'' 与默认连接名是同一个语义（去重后返回，避免 whereIn 里出现重复项）
        // 2026-10-27：显式写了默认连接名（如 cd_table.connect='mysql'）也按默认连接归一，
        // 否则「主表 mysql / 关联表 ''」这类同库不同写法会被误判为跨连接。
        if ($store === '' || $store === self::defaultName()) {
            return array_values(array_unique(['', self::defaultName()]));
        }

        return [$store];
    }

    /**
     * 取驱动类型（`mysql` / `sqlite` / …；缺失时回落连接名本身）
     *
     * 供 DDL 分流用（`SqliteStructureService::isSqlite()`）——非法连接名同样抛异常，
     * 避免"驱动判不出来 → 走错分支"这种更难查的失败。
     */
    public static function driver($connect): string
    {
        $cfg = self::configOf($connect);
        // 只读数据源改走 `params`（PDO 连接参数）后，`type` **保持真实驱动名**，直接读即可
        $type = (string) ($cfg['type'] ?? '');

        // 连接器允许写成自定义类名（如 base\db\SqliteConnector：修正 SQLite 把 TEXT 主键当自增）。
        // 驱动名必须按它继承的框架连接器还原；否则 isSqlite()/describe() 会把 sqlite 连接当成
        // 非 sqlite，走到 MySQL 的 SHOW 分支（2026-10-20 实测）。
        if ($type !== '' && str_contains($type, '\\') && class_exists($type)) {
            $map = [
                \think\db\connector\Sqlite::class => 'sqlite',
                \think\db\connector\Mysql::class  => 'mysql',
                \think\db\connector\Pgsql::class  => 'pgsql',
                \think\db\connector\Sqlsrv::class => 'sqlsrv',
            ];
            foreach ($map as $class => $name) {
                if (is_a($type, $class, true)) {
                    return $name;
                }
            }
        }

        return $type !== '' ? $type : self::resolveName($connect);
    }

    /**
     * 取业务表前缀（**安全版**：连接非法时抛异常，而不是静默返回 null）
     *
     * 这是替换散落的 `config('database.connections.' . $connect . '.prefix')` 的入口。
     * 为什么要替换：那句在连接名非法时返回 `null`，拼出来的物理表名会**丢掉前缀**，
     * SQL 仍能执行（打到同名的无前缀表）或报"表不存在"，两种都不指向真正的病根。
     */
    public static function prefix($connect): string
    {
        $prefix = self::configOf($connect)['prefix'] ?? '';

        return is_string($prefix) ? $prefix : '';
    }

    /**
     * 该数据源是否标记为**只读**（注册表 `cd_data_source.is_readonly = 1`）
     *
     * 语义边界：只读标记约束的是**本系统发起的写操作**（结构变更 / DDL）。它**不是**数据库账号权限，
     * 也不阻止直接用别的客户端连上去写。config 文件声明的连接没有该标记（恒为可写）。
     */
    public static function isReadonly($connect): bool
    {
        $row = self::registryUsable()[self::normalize($connect)] ?? null;

        return $row !== null && (int) ($row['is_readonly'] ?? 0) === 1;
    }

    /**
     * 断言数据源**可写** —— 结构变更（DDL）前的闸门
     *
     * 为什么设在 DDL 入口：`FieldStructureService` / `SqliteStructureService` 是全系统**唯一**的结构变更通道
     * （模型事件、CLI、界面、配方都经它们），在这两个类里收口即可覆盖所有写路径，
     * 且它们是**交付物**（`extend/data/structure/`），客户环境同样生效。
     *
     * @throws \RuntimeException 数据源被标记为只读时
     */
    public static function assertWritable($connect, string $scene = ''): void
    {
        if (!self::isReadonly($connect)) {
            return;
        }

        $where = $scene !== '' ? $scene . '：' : '';

        throw new \RuntimeException(sprintf(
            '%s数据源 `%s` 已标记为只读（cd_data_source.is_readonly=1），禁止对其做结构变更',
            $where,
            self::resolveName($connect)
        ));
    }

    /**
     * 校验数据源 `code`（写入前调用）：必须是合法连接名，且不与 config / 既有数据源重名
     *
     * D3 的"写入端预拦"——底座读取时也会过滤并报出，但那是**事后可见**；这里让界面/CLI/配方
     * 在**落库前**就被打回，避免脏数据进库（脏数据在 mult-connection 场景的表现是静默连错库）。
     *
     * @param string $code     待校验的连接名
     * @param int|string $ignoreId 编辑场景下忽略自身行（0 = 新增；主键可为 int 自增或 ULID 串）
     * @throws \InvalidArgumentException
     */
    public static function assertValidCode(string $code, int|string $ignoreId = 0): void
    {
        $code = trim($code);

        if (!preg_match('/^[a-z][a-z0-9_]*$/', $code)) {
            throw new \InvalidArgumentException(
                "连接名 `{$code}` 非法：只允许小写字母、数字与下划线，且以字母开头（如 picpim、erp_2024）"
            );
        }

        // 受管区块里的同名项是**本数据源自己的投影**（`exportToConfig()` 写出去的），不算重名冲突 ——
        // 否则"同步到 config 之后就再也改不动自己了"（改名会被自己写出去的那份拦住）
        //
        // 2026-09-22 修（G3 缺口）：还须豁免**编辑自身且未改名**的场景。像 `sqlite` / `mysql` 这类
        // **config 显式声明**的连接，会被 `datasource sync` 镜像成 `cd_data_source` 行；用户编辑该行
        // （哪怕只是改显示名称 title）时表单会原样带上 `code`，于是撞上本条判定 →
        // 界面报「连接名 `sqlite` 与 config/database.php 中已声明的连接重名」，**一个值都没改也保存不了**。
        // 该冲突在这行诞生时就已存在、并非本次写入造成，故"原样保存"必须放行；
        // 只有**改了名**（新 code ≠ 该行原 code）时才按闸门拦下（防"改个名去占用 config 声明的连接"）。
        if (array_key_exists($code, (array) config('database.connections'))
            && !in_array($code, self::managedNames(), true)
            && !self::isSelfUnchangedCode($code, $ignoreId)) {
            throw new \InvalidArgumentException(
                "连接名 `{$code}` 与 config/database.php 中已声明的连接重名 —— config 优先，该数据源将永远不会生效，请换一个名字"
            );
        }

        try {
            $exists = Db::name('data_source')
                ->where('code', $code)
                ->whereNull('delete_time')
                ->when(
                    $ignoreId !== 0 && $ignoreId !== '' && $ignoreId !== null,
                    fn($q) => $q->where('id', '<>', $ignoreId)
                )
                ->find();
        } catch (\Throwable $e) {
            // **不阻断**的唯一合法情形：注册表**表本身不存在**（客户环境未建 `cd_data_source`）
            // —— 此时"没有注册表数据源"是正常状态，放行。
            //
            // 其余情形（库不可用、权限不足、连接故障…）一律 **fail-closed 抛出**（2026-10-05 收紧）：
            // 原实现把**所有**异常都折算成"放行"，等于连接名唯一性**校验失败时反而写入** ——
            // 而多库下重名连接的表现是**静默连错库**，正是本闸门存在的理由。
            if (!self::registryTableExists()) {
                return;
            }
            throw new \RuntimeException(sprintf(
                '无法校验连接名 `%s` 的唯一性（注册表查询失败）：%s。请确认数据库可用后重试',
                $code,
                $e->getMessage()
            ));
        }

        if ($exists) {
            throw new \InvalidArgumentException("连接名 `{$code}` 已存在（数据源「{$exists['title']}」），请换一个");
        }
    }

    /**
     * 注册表物理表（`cd_data_source`）是否存在
     *
     * 用途：把 `assertValidCode()` 的"表未建（放行）"与"查询失败（拒绝）"分开 ——
     * 前者是客户环境常态，后者是真实故障，不该被同一个 catch 抹平成"放行"。
     * 探测本身失败时按**存在**处理（倾向 fail-closed：宁可报错也不放行未校验的写入）。
     */
    private static function registryTableExists(): bool
    {
        try {
            $table = (string) config('database.connections.' . self::defaultName() . '.prefix', '') . 'data_source';

            // 用连接自身的表清单（`getTables()` 是既有 API，避免拼 SQL / 依赖具体驱动的 PDO 句柄）
            return in_array($table, self::pdo(self::defaultName())->getTables(), true);
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * 编辑场景判定：待校验的 code 是否**就是该行原本的 code**（即本次没有改名）
     *
     * 用途见 `assertValidCode()` 的 config 重名豁免 —— 让"config 显式声明连接的镜像行"能被正常编辑
     * （改标题、改口令、改前缀等都属"原样保存 code"），同时不放行任何**改名去占用 config 声明名**的写入。
     *
     * 保守取向：查不到行（ignoreId=0 / 表缺失 / 行已删）一律返回 false，即**不豁免**，交回闸门拦下。
     *
     * @param string     $code     待写入的连接名
     * @param int|string $ignoreId 编辑场景的行主键（0 = 新增；主键可为 int 自增或 ULID 串）
     */
    private static function isSelfUnchangedCode(string $code, int|string $ignoreId): bool
    {
        if ($ignoreId === 0 || $ignoreId === '' || $ignoreId === null) {
            return false;
        }

        try {
            $old = Db::name('data_source')->where('id', $ignoreId)->value('code');
        } catch (\Throwable $e) {
            return false;   // 注册表不存在/查询失败 → 不豁免
        }

        return $old !== null && trim((string) $old) === $code;
    }

    /**
     * 连接画像（**已脱敏**：不含 username / password）
     *
     * 供 CLI 列表、后续数据源管理界面展示；SQLite 没有 host，用文件路径占位。
     *
     * @return array{name:string,config_name:string,driver:string,host:string,database:string,prefix:string,is_default:bool,source:string,registered_tables:int}
     */
    public static function describe($connect): array
    {
        $configName = self::resolveName($connect);
        // 来源判定只看文件（2026-09-22 改）：早先用"config 数组 + 热注册标记 + 受管投影"三者相减，
        // 那套判定在 flushCache 摘键、或某连接曾被误写进受管区块时都会给出错的来源标签
        $fromConfig = in_array($configName, self::fileDeclaredNames(), true);
        $cfg        = self::configOf($configName);
        $driver     = self::driver($configName);
        $source     = $fromConfig ? 'config' : 'registry';

        // 主机:端口拼成一体（SQLite 无主机，用 '-' 占位，避免列表里出现空列看不出是"没有"还是"没配"）
        $hostname = (string) ($cfg['hostname'] ?? '');
        $hostport = (string) ($cfg['hostport'] ?? '');
        $host     = $hostname === '' ? '-' : ($hostport !== '' ? $hostname . ':' . $hostport : $hostname);

        return [
            'name'             => self::normalize($connect),
            'config_name'      => $configName,
            'driver'           => $driver,
            'host'             => $host,
            'database'         => self::displayDatabase($driver, (string) ($cfg['database'] ?? '')),
            'prefix'           => (string) ($cfg['prefix'] ?? ''),
            'is_default'       => $configName === self::defaultName(),
            'source'           => $source,
            // 已登记到元数据（cd_table）的表数：口径与「表格管理」列表一致（不含软删）
            'registered_tables' => self::registeredTables($connect),
        ];
    }

    /**
     * 该数据源在元数据里已登记的表数（`cd_table.connect` 口径，含默认连接的三种历史写法）
     *
     * 默认连接必须是**三种写法之和**：`''`（现行）、`NULL`（早期列可空）、以及历史写入的
     * **默认连接名本身**（如 `'mysql'`，由旧版 `php gtsys table add` 的默认值产生）。
     * 只统计 `''` 会漏掉 17 行（2026-09-21 实测：38 + 17 = 55），体检结论会误导。
     * 三者互斥，故分别 count 再相加不会重复计数。
     */
    public static function registeredTables($connect): int
    {
        $store = self::normalize($connect);

        try {
            $base = static fn(): \think\db\Query => Db::name('table')->whereNull('delete_time');

            $count = (int) $base()->where('connect', $store)->count();

            if ($store === '') {
                $count += (int) $base()->where('connect', self::defaultName())->count();
                $count += (int) $base()->whereNull('connect')->count();
            }

            return $count;
        } catch (\Throwable $e) {
            // 元数据表不可用（如全新库尚未建 cd_table）不应让"数据源画像"整体失败
            return 0;
        }
    }

    /**
     * 展示用的"库标识"：SQLite 把配置里的相对路径（如 `config/../database/gtsys.db`）
     * 规范化为真实绝对路径，便于人一眼确认"连的是哪个文件"
     */
    private static function displayDatabase(string $driver, string $database): string
    {
        if ($driver !== 'sqlite' || $database === '' || !is_file($database)) {
            return $database;
        }

        return (string) (realpath($database) ?: $database);
    }

    /**
     * 连通性自检（**不抛异常**，失败以 `ok=false` 表达）
     *
     * 探针内容：`SELECT 1` 活性 → 实际落库名 → 物理表数量。
     * 落库名的取法按驱动分流：MySQL 用 `DATABASE()`；SQLite 没有该函数（实测
     * `no such function: DATABASE`），改用配置里的文件路径。
     *
     * @return array{name:string,config_name:string,driver:string,database:?string,tables:?int,ok:bool,msg:string}
     */
    public static function test($connect): array
    {
        $base = [
            'name'        => '',
            'config_name' => '',
            'driver'      => '',
            'database'    => null,
            'tables'      => null,
            'ok'          => false,
            'msg'         => '',
        ];

        try {
            $configName = self::resolveName($connect);
            $cfg        = (array) config('database.connections.' . $configName);
            $driver     = (string) ($cfg['type'] ?? $configName);

            $base['name']        = self::normalize($connect);
            $base['config_name'] = $configName;
            $base['driver']      = $driver;

            $conn = self::pdo($configName);
            $conn->query('SELECT 1');

            // 落库名：SQLite 不支持 DATABASE()，用配置文件路径表达"你连的是哪个库"
            if ($driver === 'sqlite') {
                $base['database'] = self::displayDatabase($driver, (string) ($cfg['database'] ?? ''));
            } else {
                $rows = $conn->query('SELECT DATABASE() AS db');
                $base['database'] = isset($rows[0]['db']) ? (string) $rows[0]['db'] : null;
            }

            $base['tables'] = count($conn->getTables());
            $base['ok']     = true;
            $base['msg']    = '连接正常';
        } catch (\Throwable $e) {
            // 连接不上是"体检结论"，不是命令异常：交给调用方按 ok 决定退出码
            $base['msg'] = $e->getMessage();
        }

        return $base;
    }

    /**
     * 全部数据源画像（不含连通性探测，避免列表页拖慢）
     *
     * @return array<int,array<string,mixed>>
     */
    public static function all(): array
    {
        $out = [];
        foreach (self::names() as $name) {
            $out[] = self::describe($name);
        }

        return $out;
    }

    /**
     * 取底层 PDO 连接（静态类型收窄，运行期零开销）
     *
     * `Db::connect()` 的声明返回类型是 `think\db\ConnectionInterface`，该接口不声明
     * `query()`/`getTables()`；运行期实现统一是 `think\db\PDOConnection`（各驱动均继承它）。
     * 收窄后既压掉一类静态误报，也让连接方法名写错能在分析期暴露。
     */
    private static function pdo(string $connect = ''): \think\db\PDOConnection
    {
        /** @var \think\db\PDOConnection $conn */
        $conn = Db::connect($connect);
        return $conn;
    }
}
