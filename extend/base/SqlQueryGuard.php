<?php
namespace base;

/**
 * 数据查询（cd_sql_query）**只读形态闸门** —— 护栏 L0 / L1
 *
 * 定位：本类是**纯函数**集合（不碰库、不执行 SQL、不写盘），故可离线单测、可在任何环节复用
 * （CLI `sql check` / `sql add` / 生成期 `SqlQueryDataSource` 校验 / 运行期 `SqlQueryRunner` 前置）。
 *
 * **为什么在 `extend/base`（2026-09-21 迁入）**：运行期共享执行器 `base\SqlQueryExecutor` 需要复跑本闸门，
 * 而 `extend/` 不得引用 `app\sys\`（交付边界 R5）→ 闸门作为可交付的运行时安全原语下沉到 `base\`。
 *
 * 为什么"只读"必须由应用层白名单保证（2026-09-20 实测）：
 *   ① 普通会话下 `INSERT` 语句**可以执行成功**；
 *   ② `SLEEP(0)` 可执行；`SELECT … INTO OUTFILE` 仅因服务端 `--secure-file-priv` 被挡（**环境偶然，不可依赖**）；
 *   ③ 多语句（`SELECT 1; SELECT 2`）由 PDO 单语句模式天然拒绝（1064），但那是"顺带挡住"，不是设计。
 *   → 故 DB 侧设置（`SET SESSION TRANSACTION READ ONLY` / `MAX_EXECUTION_TIME`）只作纵深防御，
 *     **主闸在这里**：语句形态、动词黑名单、函数黑名单、库域、参数绑定四项全部 fail-closed。
 *
 * 扫描口径（关键）：所有判定都在**剥离了字符串字面量、反引号标识符、注释**之后的文本上做 ——
 * 否则 `WHERE title = 'DROP TABLE'` 这类字面量会误判，而"块注释 + SELECT"这类注释前缀又会绕过首关键字检查。
 * 剥离反引号标识符还有一个好处：``SELECT `into` FROM t`` 这类**合法的保留字列名**不会被动词黑名单误杀。
 */
class SqlQueryGuard
{
    /** 允许的起始关键字：CTE（WITH）也是 SELECT 语句 */
    public const LEADING_KEYWORDS = ['SELECT', 'WITH'];

    /**
     * 动词 / 子句黑名单（设计 §5 L0）
     *
     * `INTO` 单独列出：它同时覆盖 `INTO OUTFILE` / `INTO DUMPFILE` / `INTO @var` 三种写面，
     * 而合法的只读查询里不会有顶层 `INTO`（`INSERT … SELECT` 本就不在允许范围）。
     */
    public const DENY_KEYWORDS = [
        'INSERT', 'UPDATE', 'DELETE', 'REPLACE', 'DROP', 'ALTER', 'TRUNCATE', 'CREATE', 'RENAME',
        'GRANT', 'REVOKE', 'CALL', 'DO', 'SET', 'LOAD', 'OUTFILE', 'DUMPFILE', 'HANDLER',
        'LOCK', 'UNLOCK', 'XA', 'PREPARE', 'EXECUTE', 'INTO',
    ];

    /** 危险函数黑名单（阻塞/读文件/拿锁 —— 只读查询没有正当用途） */
    public const DENY_FUNCTIONS = [
        'SLEEP', 'BENCHMARK', 'LOAD_FILE', 'GET_LOCK', 'RELEASE_LOCK',
        'IS_FREE_LOCK', 'IS_USED_LOCK', 'MASTER_POS_WAIT',
    ];

    /** 参数类型白名单（`params.type`） */
    public const PARAM_TYPES = ['string', 'int', 'decimal', 'date', 'datetime', 'time', 'bool', 'list'];

    /** 默认禁止直接访问的系统库（只读查询没有理由读它们；放开等于把 mysql.user 交给查询编辑器） */
    public const SYSTEM_SCHEMAS = ['information_schema', 'mysql', 'performance_schema', 'sys'];

    /**
     * 全量闸门（L0 形态 + 库域 + 函数 + L1 参数），一次跑完
     *
     * @param string $sql            SELECT 原文
     * @param array  $params         参数定义（§4.3 契约；可为空数组）
     * @param string|array $allowedSchemas **额外允许访问的库名**（直接传 `cd_sql_query.allow_schemas`
     *                               原始字符串即可，逗号/换行/空格分隔；本类内部归一）。
     *                               语义见 `firstUnpermittedSchema()` 的**严格白名单**口径。
     * @param string $currentSchema  **该查询所在库**（即 `connect` 指向连接的 database；空 = 未知）。
     *                               严格模式下"默认仅当前库"即由它承载 —— 调用方必须传，
     *                               否则任何带库名前缀的引用都会被拒（fail-closed）。
     * @return array{ok:bool,code:string,reason:string,stripped:string,placeholders:array}
     *         ok=false 时 reason 即给用户看的失败原因（可直接进 CLI `<error>` / JSON error 字段）
     */
    public static function check(string $sql, array $params = [], string|array $allowedSchemas = [], string $currentSchema = ''): array
    {
        $stripped = self::stripLiterals($sql);

        // ① 空 / 起始关键字
        if (trim($stripped) === '') {
            return self::fail('empty', 'SQL 不能为空', $stripped);
        }
        $lead = self::leadingKeyword($stripped);
        if (!in_array($lead, self::LEADING_KEYWORDS, true)) {
            return self::fail(
                'not_select',
                sprintf('只接受 SELECT 语句（含 WITH … SELECT）：当前起始关键字是 %s', $lead === '' ? '（无法识别）' : $lead),
                $stripped
            );
        }

        // ② 单语句
        if (($err = self::checkSingleStatement($stripped)) !== null) {
            return self::fail('multi_statement', $err, $stripped);
        }

        // ③ 动词黑名单
        if (($hit = self::firstDeniedKeyword($stripped)) !== null) {
            return self::fail('deny_keyword', sprintf('检测到非只读关键字 `%s`：本模块只接受 SELECT 语句', $hit), $stripped);
        }

        // ④ 危险函数
        if (($hit = self::firstDeniedFunction($stripped)) !== null) {
            return self::fail('deny_function', sprintf('检测到禁用函数 `%s`：只读查询不得阻塞、读文件或拿锁', $hit), $stripped);
        }

        // ⑤ 库域（系统库默认拒绝）
        if (($hit = self::firstSystemSchema($stripped)) !== null) {
            return self::fail('deny_schema', sprintf('检测到系统库访问 `%s.`：只读查询不得跨系统库', $hit), $stripped);
        }

        // ⑤-2 业务库许可（2026-10-05，A 类纳管异构库；**严格白名单**）
        // 设计稿原写"库域白名单：**默认仅当前库**，跨库/系统库需显式开关"。
        // 首批实现是黑名单（只挡 4 个系统库）→ 跨业务库默认放行；本批补齐为严格口径：
        //   · 允许集 = **该查询所在库**（`$currentSchema`）+ `allow_schemas` 显式声明的库；
        //   · 引用了不在允许集内的库 → 拒绝，并提示在「允许库清单」声明；
        //   · 判据只看 `FROM`/`JOIN` 后紧跟的 `库.表`（别名引用如 `m.id` 天然不命中，见 foreignSchemas()）。
        // 影响面已实测：库内 15 条查询中**无一条**因此被拒（唯一的库限定引用指向其自身所在库）。
        if (($hit = self::firstUnpermittedSchema($stripped, $allowedSchemas, $currentSchema)) !== null) {
            return self::fail(
                'deny_schema_unpermitted',
                sprintf(
                    '检测到未许可的跨库访问 `%s.`：默认仅允许该查询所在库；'
                    . '确需跨库请在「数据查询管理」的「允许库清单」中显式声明',
                    $hit
                ),
                $stripped
            );
        }

        // ⑥ 参数定义合法性
        if (($err = self::validateParams($params)) !== null) {
            return self::fail('bad_params', $err, $stripped);
        }

        // ⑦ 占位符 ↔ 参数定义逐一对应
        $ph = self::placeholders($stripped);
        if (($err = self::matchPlaceholders($ph, $params)) !== null) {
            $result = self::fail('placeholder_mismatch', $err, $stripped);
            $result['placeholders'] = $ph;
            return $result;
        }

        $ok = self::fail('', '', $stripped);
        $ok['ok'] = true;
        $ok['placeholders'] = $ph;
        return $ok;
    }

    /**
     * 动作数据源的额外要求：**每个参数都必须有默认值**（设计 §7.2）
     *
     * 为什么：控制器取数只传 `page/limit/where/order`，**没有用户参数通道**，故生成期必须把
     * `params.default` 烘成常量绑定落码；缺默认值会生成"运行期必然参数未绑定"的产物
     * （典型"配了不生效"的静默坑），故在生成期直接 fail-closed。
     *
     * @return string|null null=通过；字符串=失败原因
     */
    public static function checkActionSourceParams(array $params): ?string
    {
        $missing = [];
        foreach ($params as $p) {
            if (!array_key_exists('default', $p) || $p['default'] === null || $p['default'] === '') {
                $missing[] = (string) ($p['name'] ?? '?');
            }
        }
        if ($missing !== []) {
            return '作为动作数据源时，每个参数都必须给默认值（生成期会把默认值落码绑定）：缺默认值的是 '
                . implode('、', $missing) . '；请补 default，或改用 CLI 预览显式传参';
        }
        return null;
    }

    /**
     * 剥离字符串字面量 / 反引号标识符 / 注释，返回"只剩下语法骨架"的文本
     *
     * 逐字符扫描（而非正则替换）的原因：要正确处理转义与引号内的引号（`'it\'s'`、`'a''b'`、`"x""y"`），
     * 正则做不到且容易留下绕过面。
     */
    public static function stripLiterals(string $sql): string
    {
        $out = '';
        $len = strlen($sql);
        for ($i = 0; $i < $len; $i++) {
            $c = $sql[$i];

            // 单/双引号字符串（MySQL 默认下 `"` 是字符串而非标识符）
            if ($c === "'" || $c === '"') {
                $quote = $c;
                $i++;
                while ($i < $len) {
                    $d = $sql[$i];
                    if ($d === '\\') {           // 反斜杠转义：跳过下一个字符
                        $i += 2;
                        continue;
                    }
                    if ($d === $quote) {
                        // 连续两个引号 = 转义后的引号本身（SQL 标准写法）
                        if ($i + 1 < $len && $sql[$i + 1] === $quote) {
                            $i += 2;
                            continue;
                        }
                        break;
                    }
                    $i++;
                }
                $out .= ' ';                     // 字面量整体替换为一个空格（保持词边界）
                continue;
            }

            // 反引号标识符
            if ($c === '`') {
                $i++;
                while ($i < $len && $sql[$i] !== '`') {
                    $i++;
                }
                $out .= ' ';
                continue;
            }

            // 行注释 `-- ` / `#`
            if ($c === '#' || ($c === '-' && $i + 1 < $len && $sql[$i + 1] === '-')) {
                while ($i < $len && $sql[$i] !== "\n") {
                    $i++;
                }
                $out .= ' ';
                continue;
            }

            // 块注释 /* … */（MySQL 不支持嵌套）。**`/*!` 是可执行注释**（MySQL 会真的执行里面的内容），
            // 若按普通注释整块剥离，`/*!32302 INSERT … */` 就能绕过动词黑名单 → 故对可执行注释
            // **保留其内部文本参与扫描**（fail-closed：宁可把带提示注释的语句挡下，也不放过写面）。
            if ($c === '/' && $i + 1 < $len && $sql[$i + 1] === '*') {
                $executable = ($i + 2 < $len && $sql[$i + 2] === '!');
                $i += 2;
                if ($executable) {
                    $i++;
                }
                $start = $i;
                while ($i + 1 < $len && !($sql[$i] === '*' && $sql[$i + 1] === '/')) {
                    $i++;
                }
                if ($executable) {
                    $out .= ' ' . substr($sql, $start, max(0, $i - $start)) . ' ';
                } else {
                    $out .= ' ';
                }
                $i++;                            // 跳过 `*/` 的 `/`
                continue;
            }

            $out .= $c;
        }
        return $out;
    }

    /** 起始关键字（大写；识别不到返回空串） */
    public static function leadingKeyword(string $sql): string
    {
        if (preg_match('/^\s*([A-Za-z_]+)/', $sql, $m) === 1) {
            return strtoupper($m[1]);
        }
        return '';
    }

    /** 单语句判定：允许一个**尾随**分号；正文里出现分号即拒绝 */
    public static function checkSingleStatement(string $stripped): ?string
    {
        $body = rtrim($stripped);
        $semicolons = substr_count($body, ';');
        if ($semicolons === 0) {
            return null;
        }
        if ($semicolons === 1 && str_ends_with($body, ';')) {
            return null;
        }
        return '只接受单条 SELECT 语句：检测到多条语句（分号分隔）';
    }

    /** 首个命中的黑名单关键字（大写返回；无命中返回 null） */
    public static function firstDeniedKeyword(string $stripped): ?string
    {
        foreach (self::DENY_KEYWORDS as $kw) {
            // 词边界：`update_time` 不算 `UPDATE`（`_` 属词字符，故无边界）
            if (preg_match('/\b' . $kw . '\b/i', $stripped) === 1) {
                return $kw;
            }
        }
        return null;
    }

    /** 首个命中的危险函数（要求后紧跟左括号，避免把同名列当函数误报） */
    public static function firstDeniedFunction(string $stripped): ?string
    {
        foreach (self::DENY_FUNCTIONS as $fn) {
            if (preg_match('/\b' . $fn . '\s*\(/i', $stripped) === 1) {
                return $fn;
            }
        }
        return null;
    }

    /** 首个命中的系统库限定名（`mysql.user` 形式） */
    public static function firstSystemSchema(string $stripped): ?string
    {
        foreach (self::SYSTEM_SCHEMAS as $s) {
            if (preg_match('/\b' . $s . '\s*\./i', $stripped) === 1) {
                return $s;
            }
        }
        return null;
    }

    /**
     * 提取 SQL 中引用的**库限定表**（`库名.表名`），返回 `库名 => 表名`
     *
     * ## 为什么不能简单扫 `\w+\.`（本方法存在的原因）
     *
     * 只扫"标识符后跟点号"会把**表别名列引用**当成库名 —— `SELECT m.id, m.title FROM cd_menu m`
     * 里的 `m.` 会被误判成库 `m`（实测粗筛时 15 条查询里 3 条误报）。
     * 精确判据：**只有 `FROM` / `JOIN` 之后紧跟**的 `标识符.标识符` 才是库限定表引用 ——
     * 别名出现在 SELECT/WHERE/ON 里，不会跟在这两个关键字后面；
     * 子查询形式 `FROM (SELECT …)` 的点号前是 `(`，也不命中。
     *
     * 输入须是**已剥离字符串字面量与注释**的 SQL（`stripLiterals()` 的产物），否则字面量里的
     * `a.b` 会被误判。
     *
     * @return array<string,string> 库名（小写）=> 首次出现的表名
     */
    public static function foreignSchemas(string $stripped): array
    {
        $out = [];
        if (preg_match_all(
            '/\b(?:FROM|JOIN)\s+`?([A-Za-z_][A-Za-z0-9_]*)`?\s*\.\s*`?([A-Za-z_][A-Za-z0-9_]*)`?/i',
            $stripped,
            $m,
            PREG_SET_ORDER
        )) {
            foreach ($m as $one) {
                $schema = strtolower((string) $one[1]);
                if (!isset($out[$schema])) {
                    $out[$schema] = (string) $one[2];
                }
            }
        }
        return $out;
    }

    /**
     * 首个**未许可**的跨库引用（**严格白名单**：默认仅当前库）
     *
     * 允许集 = `$currentSchema`（该查询所在库）+ `$allowedSchemas`（`cd_sql_query.allow_schemas` 显式声明）。
     * 系统库由 `firstSystemSchema()` 前置恒拒，此处只判业务库。
     *
     * **fail-closed 取向**：调用方必须传 `$currentSchema`；若它为空且未声明许可，
     * 则**任何**带库名前缀的引用都会被拒 —— 不知道"当前库"就无法判定"是否跨库"，宁可拒绝。
     *
     * @param string|array $allowedSchemas 额外允许的库名：**可直接传原始字符串**（逗号/换行/空格分隔，
     *                                     本方法内部归一），也可传已拆好的数组。库名大小写不敏感。
     * @param string       $currentSchema  该查询所在库（`connect` 指向连接的 database）
     */
    public static function firstUnpermittedSchema(
        string $stripped,
        string|array $allowedSchemas = [],
        string $currentSchema = ''
    ): ?string {
        $refs = self::foreignSchemas($stripped);
        if ($refs === []) {
            return null;
        }

        // 系统库交给 firstSystemSchema()：此处只判"业务库"
        $refs = array_diff_key($refs, array_flip(self::SYSTEM_SCHEMAS));
        if ($refs === []) {
            return null;
        }

        // 允许集：显式许可 ∪ 当前库（归一：小写、多分隔符、标识符白名单）
        $allowed = [];
        $candidates = is_array($allowedSchemas)
            ? $allowedSchemas
            : (preg_split('/[\s,]+/', (string) $allowedSchemas) ?: []);
        $current = strtolower(trim($currentSchema));
        if ($current !== '') {
            $candidates[] = $current;
        }
        foreach ($candidates as $s) {
            $s = strtolower(trim((string) $s));
            if ($s !== '' && preg_match('/^[a-z_][a-z0-9_]*$/', $s) === 1) {
                $allowed[$s] = true;
            }
        }

        foreach (array_keys($refs) as $schema) {
            if (!isset($allowed[$schema])) {
                return (string) $schema;
            }
        }
        return null;
    }

    /**
     * 提取占位符
     *
     * @return array{question:int, named:string[]} question=`?` 个数；named=具名占位符名（去重、保持出现序）
     */
    public static function placeholders(string $stripped): array
    {
        $named = [];
        if (preg_match_all('/(?<![:\w@]):([A-Za-z_][A-Za-z0-9_]*)/', $stripped, $m)) {
            foreach ($m[1] as $n) {
                if (!in_array($n, $named, true)) {
                    $named[] = $n;
                }
            }
        }
        return [
            'question' => substr_count($stripped, '?'),
            'named'    => $named,
        ];
    }

    /**
     * 参数定义合法性（§4.3）
     *
     * @return string|null null=通过
     */
    public static function validateParams(array $params): ?string
    {
        $seen = [];
        foreach ($params as $i => $p) {
            if (!is_array($p)) {
                return sprintf('参数定义第 %d 项不是对象', $i + 1);
            }
            $name = trim((string) ($p['name'] ?? ''));
            if ($name === '') {
                return sprintf('参数定义第 %d 项缺少 name', $i + 1);
            }
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
                return sprintf('参数名 `%s` 非法：只允许字母/数字/下划线，且不以数字开头', $name);
            }
            if (isset($seen[$name])) {
                return sprintf('参数名 `%s` 重复', $name);
            }
            $seen[$name] = true;

            $type = strtolower(trim((string) ($p['type'] ?? 'string')));
            if ($type === '') {
                $type = 'string';
            }
            if (!in_array($type, self::PARAM_TYPES, true)) {
                return sprintf('参数 `%s` 的类型 `%s` 不在白名单内（可用：%s）', $name, $type, implode('/', self::PARAM_TYPES));
            }
            if ($type === 'list' && empty($p['options'])) {
                return sprintf('参数 `%s` 的类型是 list，必须提供 options（[{"value":…,"label":…}]）', $name);
            }
        }
        return null;
    }

    /**
     * 占位符 ↔ 参数定义逐一对应（多、少、错名、混用一律拒绝）
     *
     * @param array $ph     placeholders() 的返回值
     * @param array $params 参数定义
     * @return string|null null=通过
     */
    public static function matchPlaceholders(array $ph, array $params): ?string
    {
        $q = (int) $ph['question'];
        $named = (array) $ph['named'];
        $declared = array_values(array_map(fn($p) => (string) ($p['name'] ?? ''), $params));

        if ($q > 0 && $named !== []) {
            return 'SQL 里混用了 `?` 与 `:name` 两种占位符：请统一成一种';
        }
        if ($q > 0) {
            if ($q !== count($declared)) {
                return sprintf('SQL 有 %d 个 `?` 占位符，但参数定义有 %d 个：两者必须逐一对应', $q, count($declared));
            }
            return null;
        }
        if ($named !== []) {
            $miss = array_values(array_diff($named, $declared));
            $extra = array_values(array_diff($declared, $named));
            if ($miss !== [] || $extra !== []) {
                $parts = [];
                if ($miss !== []) {
                    $parts[] = 'SQL 用到但未定义：' . implode('、', $miss);
                }
                if ($extra !== []) {
                    $parts[] = '已定义但 SQL 未用到：' . implode('、', $extra);
                }
                return '具名占位符与参数定义不匹配（' . implode('；', $parts) . '）';
            }
            return null;
        }
        // SQL 无占位符：允许"定义了参数但没用"吗？——不允许，那是配置错误而非无害冗余
        if ($declared !== []) {
            return '参数定义里有 ' . count($declared) . ' 个参数，但 SQL 里没有任何占位符：请补上 `?`/`:name` 或删掉多余参数定义';
        }
        return null;
    }

    /**
     * 把占位符替换为**字面量**（仅为"拿元数据/建探测视图"服务，绝不用来执行查询）
     *
     * 为什么需要它：`CREATE VIEW` 与 `information_schema` 依赖探测都**不接受占位符**，
     * 而"只读查询 + 全参数带默认值"是本模块的常规形态，故需把默认值安全地内联进去。
     *
     * 安全性：引号化**一律由调用方注入的 `$quote` 回调完成**（生产路径传 `PDO::quote()`），
     * 本方法自身只负责"只替换字面量之外的占位符"（字符串字面量/反引号标识符/注释内的
     * `?` 与 `:name` **原样保留**，否则会把 `WHERE t = '?'` 这种数据改坏）。
     *
     * 注意：本方法**不是纯函数**（依赖回调），但仍是"零副作用"的文本变换。
     *
     * @param string   $sql    SELECT 原文
     * @param array    $values 绑定值：索引数组=按序填 `?`；关联数组=按名填 `:name`
     * @param callable $quote  引号化回调 fn(mixed $v): string
     */
    public static function inlinePlaceholders(string $sql, array $values, callable $quote): string
    {
        if ($values === []) {
            return $sql;
        }
        $positional = array_is_list($values);
        $queue = array_values($values);
        $idx = 0;

        $out = '';
        $len = strlen($sql);
        for ($i = 0; $i < $len; $i++) {
            $c = $sql[$i];

            // 字符串字面量 / 反引号标识符 / 注释：**原样复制**（内部占位符不替换）
            if ($c === "'" || $c === '"' || $c === '`') {
                $quoteCh = $c;
                $start = $i;
                $i++;
                while ($i < $len) {
                    if ($sql[$i] === '\\' && $quoteCh !== '`') {
                        $i += 2;
                        continue;
                    }
                    if ($sql[$i] === $quoteCh) {
                        if ($i + 1 < $len && $sql[$i + 1] === $quoteCh) {
                            $i += 2;
                            continue;
                        }
                        break;
                    }
                    $i++;
                }
                $out .= substr($sql, $start, $i - $start + 1);
                continue;
            }
            if ($c === '#' || ($c === '-' && $i + 1 < $len && $sql[$i + 1] === '-')) {
                $start = $i;
                while ($i < $len && $sql[$i] !== "\n") {
                    $i++;
                }
                $out .= substr($sql, $start, $i - $start);
                $i--;
                continue;
            }
            if ($c === '/' && $i + 1 < $len && $sql[$i + 1] === '*') {
                $start = $i;
                $i += 2;
                while ($i + 1 < $len && !($sql[$i] === '*' && $sql[$i + 1] === '/')) {
                    $i++;
                }
                $i++;
                $out .= substr($sql, $start, $i - $start + 1);
                continue;
            }

            // 位置占位符
            if ($positional && $c === '?') {
                $out .= $idx < count($queue) ? (string) $quote($queue[$idx]) : '?';
                $idx++;
                continue;
            }
            // 具名占位符
            if (!$positional && $c === ':' && $i + 1 < $len && preg_match('/[A-Za-z_]/', $sql[$i + 1]) === 1
                && ($i === 0 || preg_match('/[:\w@]/', $sql[$i - 1]) !== 1)) {
                $start = $i + 1;
                $j = $start;
                while ($j < $len && preg_match('/[A-Za-z0-9_]/', $sql[$j]) === 1) {
                    $j++;
                }
                $name = substr($sql, $start, $j - $start);
                $out .= array_key_exists($name, $values) ? (string) $quote($values[$name]) : ':' . $name;
                $i = $j - 1;
                continue;
            }

            $out .= $c;
        }
        return $out;
    }

    /**
     * SQL 归一化指纹（空白折叠后 md5）
     *
     * 用途：`sql_hash` 陈旧检测。折叠空白是为了"只重排了缩进"不被当成变更，
     * 而**大小写与字面量保持敏感**（`'A'` 与 `'a'` 是不同查询，不能误判为未变）。
     */
    public static function fingerprint(string $sql): string
    {
        return md5((string) preg_replace('/\s+/', ' ', trim($sql)));
    }

    /** 构造失败结果 */
    private static function fail(string $code, string $reason, string $stripped): array
    {
        return [
            'ok'           => false,
            'code'         => $code,
            'reason'       => $reason,
            'stripped'     => $stripped,
            'placeholders' => ['question' => 0, 'named' => []],
        ];
    }
}
