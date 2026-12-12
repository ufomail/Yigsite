<?php
namespace base;

use data\model\Fieldset;
use data\model\Language;
use data\model\Table;
use think\facade\Db;

/**
 * 业务字段值多语言引擎（cd_language + cd_language_value）
 *
 * 定位：与 `base\UiLang`（界面词条，cd_ui_lang）**互补的另一半**——
 *   · UiLang      → 界面/元数据文案（按钮、字段标签、菜单名），键驱动 `lang('...')` / `ui_lang()`
 *   · FieldLang   → **用户录入的记录字段值**（文章标题、商品名…），由 `cd_fieldset.is_lang=1` 触发
 *   两者表不同、键不同、消费场景不同，切勿混用（口径见 logdocs/works/2026-09/2026-09-14-多语言实现现状调研与建议.md §7）。
 *
 * 数据模型（对齐 pure 旧套并规范化）：
 *   cd_language       语言字典（language_ab 与 TP lang 标识一致：zh-cn / en-us）
 *   cd_language_value **一语言一列**：`(fieldset_id, pk_value)` 唯一，每种非基准语言占一列
 *                     （列名 = language_ab 的 `-`→`_`，如 en-us → en_us）
 *
 * 2026-09-14 列化改造（原为「一语言一行」EAV）：
 *   **行数 = 记录数 × 可译字段数**（不再 × 语言数）—— 一条记录的一个字段只占 1 行，容纳全部非基准语言；
 *   唯一键由 (fieldset_id,pk_value,language_id) 收敛为 (fieldset_id,pk_value)。
 *   注意：唯一键**条目**本身几乎没瘦（只去掉 language_id 的 4 字节，约 206B→202B），
 *   真正的收益在**行数 ÷ 语言数**（索引总量同比例下降）与"语言列可建索引"
 *   （使"按翻译文本搜索"从全表 LIKE 变为可走索引；现状仍用 LIKE，见遗留）。
 *   运行手册与账见 logdocs/works/2026-09/2026-09-14-语言值表列化改造.md。
 *
 * 约定（沿用 pure 旧套 + 列化）：
 *   ① **主表存基准语言值**（config('lang.default_lang')），**附表不存基准语言列** ——
 *      读取时基准语言直接回退主表。这样列表排序 / 导出 / 关联下拉在未启用多语言时行为零变化。
 *   ② **NULL = 未翻译，空串 = 翻译成空**：写入空串即把该语言列置 NULL（清除该语言翻译）；
 *      整行所有语言列都为空时**物理删除该行**，保持"未翻译的记录在附表 0 行"。
 *   ③ 本表**不使用行级软删**（delete_time 列保留仅为 cd_* 结构约定一致）；
 *      兼容历史软删行：所有读取一律带 `whereNull('delete_time')`。
 *
 * 交付边界（知识库 §19）：本类位于 extend/base/（交付物），业务应用控制器与生成产物都要引用；
 * 禁止把本逻辑落进 app/sys/。
 *
 * 2026-09-14 多语言落地批次 2
 * 2026-09-14 附表列化改造
 */
class FieldLang
{
    /**
     * 非语言维度的保留列名
     *
     * 语言列名由 language_ab 派生，理论上可能与固定列撞名 → 撞名时该语言视为不可用（跳过并报错），
     * 而不是覆盖固定列。
     */
    protected const RESERVED_COLUMNS = ['language_value_id', 'pk_value', 'fieldset_id', 'delete_time'];

    /** 启用语言字典缓存（请求级，避免同一请求内重复查库） */
    protected static ?array $languagesCache = null;

    /** 翻译表物理列名缓存（请求级） */
    protected static ?array $physicalColumnsCache = null;

    /** 本次请求是否已做过语言列补齐检查（save 路径调用一次即可） */
    protected static bool $columnsSynced = false;

    /**
     * 「字段集标识 → cd_fieldset.id」解析缓存（请求级，2026-10-02 A39）
     *
     * 键可能是**可移植键** `表名.字段名`（新产物）或**纯 id**（存量产物），
     * 见 `resolveFieldsetId()`。缓存"查不到"的空结果同样有意义（避免反复查库）。
     */
    protected static array $fsIdCache = [];

    /**
     * 基准语言标识（主表存该语言的值）
     *
     * @return string 小写语言标识，如 zh-cn
     */
    public static function baseLang(): string
    {
        return strtolower((string) config('lang.default_lang', 'zh-cn')) ?: 'zh-cn';
    }

    /**
     * 清空本类的请求级缓存（语言字典 / 物理列集合变更后**必须**调用）
     *
     * 使用场景：`cd_language` 增删改（新增启用语言、语言标识改名、启停）之后 ——
     * 本类缓存了「启用语言列表」与「翻译表物理列集合」，同进程内不失效会出现
     * "列已建好但引擎仍认为不可用 / 标识已改但引擎仍读旧列"的假象。
     * 触发点：`data\model\Language` 的模型事件（见该文件 keep 块）与
     * `data\service\LanguageService` 的联动方法。
     *
     * @return void
     */
    public static function forgetCaches(): void
    {
        self::$languagesCache = null;
        self::$physicalColumnsCache = null;
        self::$columnsSynced = false;
        self::$fsIdCache = [];   // A39：可移植键 → fieldset id 的解析缓存
    }

    /**
     * 启用中的语言字典（按 sortid 排序）
     *
     * @param bool $fresh true=绕过请求级缓存重新查库
     * @return array<int,array<string,mixed>> [['language_id','language_ab','language_name','language_code'], ...]
     */
    public static function languages(bool $fresh = false): array
    {
        if (!$fresh && self::$languagesCache !== null) {
            return self::$languagesCache;
        }

        $rows = Language::where('status', 1)
            ->order('sortid asc, language_id asc')
            ->field('language_id,language_ab,language_name,language_code')
            ->select();

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'language_id'   => (string) $row['language_id'],
                'language_ab'   => strtolower((string) $row['language_ab']),
                'language_name' => (string) ($row['language_name'] ?: $row['language_ab']),
                'language_code' => (string) $row['language_code'],
            ];
        }

        return self::$languagesCache = $out;
    }

    /**
     * 基准语言的 language_id（无匹配返回 0）
     *
     * 返回类型放宽为 int|string：cd_language.id 在 ULID 主键库中是 26 位字符串。
     * 调用方比较时**两侧统一转字符串**，勿直接 `===`（'1' === 1 恒假，会把基准语言误判为非基准）。
     *
     * @return int|string
     */
    public static function baseLanguageId(): int|string
    {
        $base = self::baseLang();
        foreach (self::languages() as $lang) {
            if ($lang['language_ab'] === $base) {
                return $lang['language_id'];
            }
        }
        return 0;
    }

    /**
     * 翻译表全名（含前缀），如 cd_language_value
     *
     * @return string
     */
    public static function tableName(): string
    {
        return (string) Db::name('language_value')->getTable();
    }

    /**
     * 翻译表物理列名集合（请求级缓存）
     *
     * @param bool $fresh true=强制重新读库（补列后刷新用）
     * @return string[]
     */
    public static function physicalColumns(bool $fresh = false): array
    {
        if (!$fresh && self::$physicalColumnsCache !== null) {
            return self::$physicalColumnsCache;
        }

        try {
            /** @var \think\db\PDOConnection $conn */
            $conn = Db::connect();
            $rows = $conn->query('SHOW COLUMNS FROM `' . self::tableName() . '`');
            self::$physicalColumnsCache = array_map('strval', array_column($rows, 'Field'));
        } catch (\Throwable $e) {
            self::$physicalColumnsCache = []; // 表异常时降级为"无任何语言列"（只读路径不抛错）
        }

        return self::$physicalColumnsCache;
    }

    /**
     * 语言标识 → 语言列名（`-` 换 `_`）
     *
     * @param string $ab 语言标识，如 en-us
     * @return string|null 合法列名（en_us）；标识非法或与保留列撞名返回 null
     */
    public static function columnOf(string $ab): ?string
    {
        $col = str_replace('-', '_', strtolower(trim($ab)));
        if (!preg_match('/^[a-z][a-z0-9_]{0,28}$/', $col)) {
            return null;
        }

        return in_array($col, self::RESERVED_COLUMNS, true) ? null : $col;
    }

    /**
     * 启用语言 × 语言列映射（非基准语言才有列）
     *
     * @param bool $fresh true=绕过缓存重新探测物理列
     * @return array<int,array{language_id:int,language_ab:string,language_name:string,column:?string,is_base:bool,available:bool}>
     *         available = 该语言列在物理表上确实存在（缺列时写入需先 syncColumns）
     */
    public static function langColumns(bool $fresh = false): array
    {
        $baseId  = self::baseLanguageId();
        $columns = self::physicalColumns($fresh);

        $out = [];
        foreach (self::languages() as $lang) {
            // 两侧转字符串比较：language_id 可能是 int，也可能是 ULID 串（'1' === 1 恒假会误判基准语言）
            $isBase = (string) $lang['language_id'] === (string) $baseId;
            $col    = $isBase ? null : self::columnOf($lang['language_ab']);

            $out[$lang['language_id']] = [
                'language_id'   => $lang['language_id'],
                'language_ab'   => $lang['language_ab'],
                'language_name' => $lang['language_name'],
                'column'        => $col,
                'is_base'       => $isBase,
                'available'     => $col !== null && in_array($col, $columns, true),
            ];
        }

        return $out;
    }

    /**
     * 幂等补齐缺失的语言列（cd_language 新增启用语言后无需人工加列）
     *
     * 实现走**与 CLI 完全同源**的结构通道：写 `cd_fieldset` 一行 → `Fieldset` 模型 `onAfterInsert`
     * 触发 `FieldStructureService::addColumn`（内部 `columnExists` 查重，天然幂等 → 并发安全）。
     * 因此既不会绕过元数据（无"物理列/元数据"漂移），也不会重复 ALTER 报错。
     *
     * MySQL 8 的 ADD COLUMN 走 INSTANT（实测 20 万行表 0.1 秒，不重建表），大表亦安全。
     * 开关：`config('lang.value_column_auto_sync')`；只读路径（list/value/搜索/覆写）一律不调本方法。
     *
     * @return array{created:string[],failed:string[],skipped:string[]}
     */
    public static function syncColumns(): array
    {
        $created = [];
        $failed  = [];
        $skipped = [];

        // 主键可为 ULID（char(26)）：不得 (int) 强转——`(int)'01M38…'` 得 1（非 0），
        // 会让后续 INSERT 写进 table_id=1 并与历史行撞唯一键 (table_id, field)。
        $tableId = Table::where('table_name', 'language_value')->value('id');
        if ($tableId === null || $tableId === '' || $tableId === 0 || $tableId === '0') {
            return ['created' => [], 'failed' => [], 'skipped' => ['cd_table 无 language_value 记录']];
        }

        foreach (self::langColumns(true) as $lang) {
            if ($lang['is_base']) {
                continue; // 基准语言：不建列（值只在业务主表）
            }
            if ($lang['column'] === null) {
                $skipped[] = $lang['language_ab'] . '（标识非法或与保留列撞名）';
                continue;
            }
            if ($lang['available'] && \data\structure\FieldStructureService::columnReallyExists(
                self::tableName(),
                $lang['column'],
                (string) config('database.default')
            )) {
                continue; // 列确实已存在
            }
            // 注意：不能用 `$lang['available']` 单独判定 —— 它来自 SHOW COLUMNS（information_schema），
            // DDL 后可能短暂陈旧，会让引擎"以为有列"而**漏建**（2026-09-14 实测，见 fieldset add 路径）。

            $sortid = (int) Fieldset::where('table_id', $tableId)->max('sortid') + 1;

            try {
                // `cd_fieldset` 唯一键 (table_id, field) **不含 delete_time** → 历史软删行会占住键位，
                // 直接 INSERT 必然 Duplicate（2026-09-14 语言列联动实测）。先物理清除软删残留：
                // 该列此前已 DROP，回收站里这一行本就没有对应物理列，留着只会挡住同名列重建。
                Db::name('fieldset')
                    ->where('table_id', $tableId)
                    ->where('field', $lang['column'])
                    ->whereNotNull('delete_time')
                    ->delete();

                $fieldset = new Fieldset();
                $fieldset->save([
                    'table_id' => $tableId,
                    'name'     => $lang['language_name'],  // cd_fieldset.name 即物理列注释源（知识库 §2）
                    'field'    => $lang['column'],
                    'datatype' => 'text',
                    'length'   => '',
                    'is_field' => 1,
                    'required' => 0,
                    'sortid'   => $sortid,
                ]);
                $created[] = $lang['column'];
            } catch (\Throwable $e) {
                // 并发下另一请求可能已建好列 → 复核物理列，存在即视为成功
                if (in_array($lang['column'], self::physicalColumns(true), true)) {
                    $created[] = $lang['column'];
                } else {
                    $failed[] = $lang['column'] . '（' . $e->getMessage() . '）';
                }
            }
        }

        if ($created) {
            self::$physicalColumnsCache = null; // 列集合已变，缓存作废
        }
        self::$columnsSynced = true;

        return ['created' => $created, 'failed' => $failed, 'skipped' => $skipped];
    }

    /**
     * 把「字段集标识」归一为 `cd_fieldset.id`（2026-10-02，A39 第一阶段）
     *
     * 为什么要它：生成产物此前**内嵌本环境的 fieldset id**
     * （如 `FieldLang::applyLangFields($rows, ['01M38Z3N7RVASNVWCKKPJ5E130'], 'pk')`），
     * 配方跨环境 zero-origin 重建后 id 漂移 → 翻译值**静默取不到**（显示基准语言、不报错）。
     * 现约定产物携带**可移植键** `表名.字段名`（`cd_table.table_name` + `cd_fieldset.field`，
     * 已验证在 `cd_fieldset` 里唯一），由本方法在运行时解析回 id。
     *
     * **两种形态都认**（平滑过渡的关键）：纯 id 原样返回 —— 存量产物尚未重生成，必须继续可用；
     * `表.字段` 形态则查表解析。都认不出时返回 `''`（调用方按"无此字段集"处理，与既有空值语义一致）。
     */
    public static function resolveFieldsetId(string $key): string
    {
        $key = trim($key);
        if ($key === '') {
            return '';
        }
        if (array_key_exists($key, self::$fsIdCache)) {
            return self::$fsIdCache[$key];
        }

        $resolved = '';
        if (str_contains($key, '.')) {
            // 可移植键：`表名.字段名`（字段名本身可能含点，故按**最后一个**点切分）
            $pos   = strrpos($key, '.');
            $table = substr($key, 0, $pos);
            $field = substr($key, $pos + 1);
            if ($table !== '' && $field !== '') {
                $tid = Table::where('table_name', $table)->whereNull('delete_time')->value('id');
                if ($tid) {
                    $resolved = (string) (Fieldset::where('table_id', $tid)->where('field', $field)
                        ->whereNull('delete_time')->value('id') ?? '');
                }
            }
        } else {
            $resolved = $key;   // 纯 id：存量产物形态，原样放行
        }

        self::$fsIdCache[$key] = $resolved;
        return $resolved;
    }

    /**
     * 解析字段上下文：业务表名 / 主键列 / 字段列 / 字段类型
     *
     * 链路：cd_fieldset.table_id → cd_table（table_name + pk_id）。
     * 注意 gtsys 的 cd_menu **没有** table_name 列（旧版 pure 有），必须经 cd_table 取，见知识库 §2。
     *
     * @param $fieldsetId cd_fieldset.id（**物理列**标识）
     * @return array<string,mixed>|null 字段集不存在/未关联数据表时返回 null
     */
    public static function fieldContext($fieldsetId): ?array
    {
        // 2026-09-14 改：绑定键由 cd_field.id 换成 cd_fieldset.id（物理列）。
        // 旧链路 cd_field.menu_id → cd_menu.table_id → cd_table 是三步，且以"某菜单下的字段表现"为键 ——
        // 同一物理列被多个菜单各建一条 cd_field 记录时（如 cd_t_field.t_text 被 menu93/109-113 共用），
        // 翻译会分散到各菜单、互不相通；物理列才是与"记录值"同层的稳定标识。
        $fieldset = Fieldset::where('id', $fieldsetId)->find();
        if (!$fieldset || empty($fieldset['field'])) {
            return null;
        }

        $table = Table::where('id', $fieldset['table_id'])->find();
        if (!$table || empty($table['table_name'])) {
            return null;
        }

        return [
            'fieldset_id' => $fieldsetId,
            'field'       => (string) $fieldset['field'],
            'name'        => (string) ($fieldset['name'] ?: $fieldset['field']),
            // 业务控件类型在 cd_field（业务层）；cd_fieldset 只有物理 datatype/length →
            // 弹窗按 datatype 决定单行/多行（text 用 textarea，其余 input）
            'datatype'    => (string) ($fieldset['datatype'] ?? 'varchar'),
            'length'      => (int) ($fieldset['length'] ?? 0),
            'table_name'  => (string) $table['table_name'],
            'pk_id'       => (string) ($table['pk_id'] ?: 'id'),
            'connect'     => (string) ($table['connect'] ?? ''),
        ];
    }

    /**
     * 读取某记录某字段的各语言翻译（基准语言回退主表）
     *
     * @param $fieldsetId cd_fieldset.id
     * @param string $pkValue 业务记录主键值
     * @return array{context:array<string,mixed>,items:array<int,array<string,mixed>>}
     * @throws \RuntimeException 字段不存在或未关联数据表
     */
    public static function list($fieldsetId, string $pkValue): array
    {
        $ctx = self::fieldContext($fieldsetId);
        if ($ctx === null) {
            throw new \RuntimeException('字段不存在，或该字段所属菜单未关联数据表');
        }

        $langColumns = self::langColumns();
        $readable    = [];   // language_id => 语言列（非基准且物理存在）
        $baseCol     = null; // 基准语言列：列化约定下通常不存在（基准值只在主表）
        foreach ($langColumns as $lang) {
            if ($lang['column'] === null || !$lang['available']) {
                continue;
            }
            if ($lang['is_base']) {
                $baseCol = $lang['column'];
            } else {
                $readable[$lang['language_id']] = $lang['column'];
            }
        }

        // 一次查询取回本记录全部语言列（无 N+1）
        $row = null;
        $pick = array_values($readable);
        if ($baseCol !== null) {
            $pick[] = $baseCol;
        }
        if ($pick) {
            $row = Db::name('language_value')
                ->where('fieldset_id', $fieldsetId)
                ->where('pk_value', $pkValue)
                ->whereNull('delete_time')
                ->field(implode(',', $pick))
                ->find();
        }

        $baseId    = self::baseLanguageId();
        $savedBase = ($baseCol !== null && $row) ? (string) ($row[$baseCol] ?? '') : '';
        $baseValue = null;
        if ($baseId === 0 || $baseId === '0' || $baseId === '' || trim($savedBase) === '') {
            // 基准语言附表无值 → 回退读主表（列化约定下这是**常态**，不是兜底）
            $baseValue = self::readMainValue($ctx, $pkValue);
        }

        $items = [];
        foreach ($langColumns as $lang) {
            $id    = $lang['language_id'];
            $value = '';
            if ((string) $id === (string) $baseId) {
                $value = trim($savedBase) !== '' ? $savedBase : (string) $baseValue;
            } elseif (isset($readable[$id]) && $row) {
                $value = (string) ($row[$readable[$id]] ?? '');
            }
            $items[] = [
                'language_id'   => $id,
                'language_ab'   => $lang['language_ab'],
                'language_name' => $lang['language_name'],
                'value'         => $value,
                'is_base'       => (string) $id === (string) $baseId,
            ];
        }

        return ['context' => $ctx, 'items' => $items];
    }

    /**
     * 保存各语言翻译
     *
     * - 只接受**启用语言**的 language_id（未启用的一律忽略，防脏数据）
     * - 基准语言：**只回写业务主表**，不落附表（附表无基准语言列）
     * - 其余语言：空串 → 该语言列置 NULL（= 清除该语言翻译）；整行全空 → 物理删除该行
     * - 唯一键 (fieldset_id, pk_value)：同一记录同一字段始终只有 0 或 1 行
     *
     * @param $fieldsetId cd_fieldset.id
     * @param string             $pkValue    业务记录主键值
     * @param array<int,string>  $langValues [language_id => value]
     * @return array{text:string,context:array<string,mixed>,saved:int}
     * @throws \RuntimeException 字段不存在 / 未启用语言 / 语言列缺失且补列失败
     */
    public static function save($fieldsetId, string $pkValue, array $langValues): array
    {
        $ctx = self::fieldContext($fieldsetId);
        if ($ctx === null) {
            throw new \RuntimeException('字段不存在，或该字段所属菜单未关联数据表');
        }

        if (!self::languages()) {
            throw new \RuntimeException('未配置启用的语言（cd_language 无 status=1 记录）');
        }

        // 新增启用语言后自动补列（每请求一次）：失败则明确报错，绝不静默丢翻译
        if (!self::$columnsSynced && config('lang.value_column_auto_sync', true)) {
            $sync = self::syncColumns();
            if (!empty($sync['failed'])) {
                throw new \RuntimeException(
                    '语言列缺失且自动补齐失败：' . implode('、', $sync['failed']) .
                    '；请执行 php gtsys fieldset add 467 --field=<语言列名> --datatype=text 手工加列'
                );
            }
        }

        $cols   = self::langColumns(true);
        $baseAb = self::baseLang();

        $abById  = [];   // language_id => 语言标识
        $colById = [];   // language_id => 语言列（仅非基准且列可用）
        foreach ($cols as $lang) {
            $abById[$lang['language_id']] = $lang['language_ab'];
            if (!$lang['is_base'] && $lang['available'] && $lang['column'] !== null) {
                $colById[$lang['language_id']] = $lang['column'];
            }
        }

        $existing = Db::name('language_value')
            ->where('fieldset_id', $fieldsetId)
            ->where('pk_value', $pkValue)
            ->whereNull('delete_time')
            ->find();

        $data     = [];   // 语言列 => 新值（本次提交）
        $baseText = null;
        $saved    = 0;
        $skipped  = [];

        foreach ($langValues as $langId => $value) {
            // 主键原生类型透传（2026-09-26）：cd_language 主键是 ULID —— `(int)` 会压成 1，
            // 而 `$abById` 的键是 language_id 原值 → `isset($abById[1])` 恒 false →
            // **所有语言值保存都被当作"非启用语言"跳过**（多语言编辑保存完全失效）
            $langId = is_int($langId) ? $langId : (string) $langId;
            if (!isset($abById[$langId])) {
                continue; // 非启用语言：忽略
            }

            $value = (string) $value;
            if ($abById[$langId] === $baseAb) {
                $baseText = $value; // 基准语言只回写主表
                continue;
            }
            if (!isset($colById[$langId])) {
                $skipped[] = $abById[$langId]; // 无对应语言列（标识非法/补列失败）
                continue;
            }

            $data[$colById[$langId]] = trim($value) === '' ? null : $value;
            $saved++;
        }

        if ($saved === 0 && $baseText === null) {
            throw new \RuntimeException(
                '未提交任何可保存的语言内容' . ($skipped ? '（' . implode('、', $skipped) . ' 无对应语言列）' : '')
            );
        }

        // 与既有行合并后判断整行是否为空：全空则删行（"未翻译 = 附表 0 行"）
        $merged   = [];
        foreach ($colById as $col) {
            $merged[$col] = $existing[$col] ?? null;
        }
        foreach ($data as $col => $v) {
            $merged[$col] = $v;
        }
        $allEmpty = true;
        foreach ($merged as $v) {
            if ($v !== null && trim((string) $v) !== '') {
                $allEmpty = false;
                break;
            }
        }

        if ($allEmpty) {
            if ($existing) {
                // 空行不保留：本表不使用行级软删（软删行会与新唯一键 (fieldset_id, pk_value) 冲突）
                Db::name('language_value')->where('language_value_id', (string) $existing['language_value_id'])->delete();
            }
        } elseif ($existing) {
            Db::name('language_value')->where('language_value_id', (string) $existing['language_value_id'])->update($data);
        } else {
            // 查询构造器不触发模型事件 → ULID 主键表须显式补主键
            Db::name('language_value')->insert(PkGen::fill('language_value', array_merge([
                'fieldset_id' => $fieldsetId,
                'pk_value'    => $pkValue,
            ], $data)));
        }

        // 基准语言回写主表（pure 旧套约定：主表始终持有可排序/可导出的基准值）
        if ($baseText !== null) {
            self::writeMainValue($ctx, $pkValue, $baseText);
        }

        return ['text' => (string) $baseText, 'context' => $ctx, 'saved' => $saved];
    }

    /**
     * 取某记录某字段在指定语言下的值（供生成产物读取）
     *
     * @param $fieldsetId cd_fieldset.id
     * @param string      $pkValue 业务记录主键值
     * @param string|null $lang    语言标识；null=当前请求语言
     * @return string|null 无翻译时返回 null（调用方回退主表值）
     */
    public static function value($fieldsetId, string $pkValue, ?string $lang = null): ?string
    {
        $lang = $lang !== null && $lang !== '' ? strtolower($lang) : UiLang::currentLang();

        // 基准语言：主表即基准值 → 返回 null 让调用方回退主表（省一次查询）
        if ($lang === self::baseLang()) {
            return null;
        }

        $col = self::columnOf($lang);
        if ($col === null || !in_array($col, self::physicalColumns(), true)) {
            return null; // 未启用/无该语言列
        }

        $value = Db::name('language_value')
            ->where('fieldset_id', $fieldsetId)
            ->where('pk_value', $pkValue)
            ->whereNull('delete_time')
            ->value($col);

        return ($value === null || trim((string) $value) === '') ? null : (string) $value;
    }

    /**
     * 按翻译文本反查业务主键集合（多语言内容搜索支撑）
     *
     * 用途：列表搜索当语言非基准语言时，先把关键词在翻译表中命中的 pk 取出来，
     * 再以 `pk IN (...)` 参与主查询。列化后语言是**列**，可给高频语言列加索引（前缀/全文）
     * 让搜索走索引；本版仍是 LIKE（与本表历史行为一致，未启用语言时零影响）。
     *
     * @param $fieldsetId cd_fieldset.id
     * @param string $keyword 关键词
     * @param bool   $exact   true=精确匹配，false=模糊匹配
     * @param string|null $lang 语言标识；null=当前请求语言
     * @return string[] 命中的业务主键值
     */
    public static function searchPkValues($fieldsetId, string $keyword, bool $exact = false, ?string $lang = null): array
    {
        // A39（2026-10-02）：产物可能传可移植键 `表.字段`（新形态）或纯 id（存量形态），先归一。
        // 放在**接收点**的好处：存量产物（仍有裸 id 的）无需重生成即刻可用，且与新产物行为一致。
        $fieldsetId = self::resolveFieldsetId((string) $fieldsetId);
        if ($fieldsetId === '') {
            return [];
        }
        $keyword = trim($keyword);
        if ($keyword === '') {
            return [];
        }

        $lang = $lang !== null && $lang !== '' ? strtolower($lang) : UiLang::currentLang();

        // 基准语言：主表的 LIKE 条件已覆盖，无需查翻译表（旧版此处会白查一次附表）
        if ($lang === self::baseLang()) {
            return [];
        }

        $col = self::columnOf($lang);
        if ($col === null || !in_array($col, self::physicalColumns(), true)) {
            return [];
        }

        $query = Db::name('language_value')
            ->where('fieldset_id', $fieldsetId)
            ->whereNotNull($col)
            ->whereNull('delete_time');

        $exact ? $query->where($col, $keyword) : $query->whereLike($col, '%' . $keyword . '%');

        return array_values(array_unique(array_map('strval', $query->column('pk_value'))));
    }

    /**
     * 列表/详情行数据按当前语言覆写多语言字段值（供生成的 Service 调用）
     *
     * 为什么需要：列表 SQL 取值来自**主表**（主表只存基准语言值），当前语言非基准语言时
     * 必须用翻译表的值覆写，否则界面永远显示基准语言内容。
     * **基准语言 / 无翻译的行保持原值**（主表值即基准值）→ 未翻译时行为与改造前逐字一致。
     *
     * 性能：字段列名一次查询、翻译一次批量查询（按 pk 集合），**无 N+1**。
     *
     * @param iterable    $rows     行数据（数组或 think\Collection；就地修改并返回）
     * @param int[]       $fieldsetIds cd_fieldset.id 集合（生成期由 is_lang=1 字段决定）
     * @param string      $pkField  业务主键列名
     * @param string|null $lang     语言标识；null=当前语言
     * @return iterable 处理后的行集合
     */
    public static function applyLangFields(iterable $rows, array $fieldsetIds, string $pkField = 'id', ?string $lang = null): iterable
    {
        // A39（2026-10-02）：元素可能是可移植键 `表.字段`（新产物）或纯 id（存量产物），先归一
        $fieldsetIds = array_map(static fn($v) => self::resolveFieldsetId((string) $v), $fieldsetIds);

        // 主键原生类型透传：`intval` 会把 26 位 ULID fieldset_id 压成 1 → 多语言列挂到别的字段集
        $fieldsetIds = array_values(array_unique(array_filter(
            array_map(static fn($v) => is_int($v) ? $v : trim((string) $v), $fieldsetIds),
            static fn($v) => $v !== 0 && $v !== '0' && $v !== '' && $v !== null
        )));
        if (!$fieldsetIds) {
            return $rows;
        }

        $lang = $lang !== null && $lang !== '' ? strtolower($lang) : UiLang::currentLang();
        if ($lang === self::baseLang()) {
            return $rows; // 基准语言：主表值即目标值，零开销返回
        }

        $col = self::columnOf($lang);
        if ($col === null || !in_array($col, self::physicalColumns(), true)) {
            return $rows; // 未启用的语言 / 无该语言列
        }

        // fieldset_id → 业务列名（一次查询；cd_fieldset 即物理列定义）
        $cols = Fieldset::whereIn('id', $fieldsetIds)->column('field', 'id');
        if (!$cols) {
            return $rows;
        }

        // 收集本页主键值
        $pkValues = [];
        foreach ($rows as $row) {
            $pk = self::rowValue($row, $pkField);
            if ($pk !== null && $pk !== '') {
                $pkValues[(string) $pk] = true;
            }
        }
        if (!$pkValues) {
            return $rows;
        }

        // 批量取翻译（一次查询）：fieldset_id|pk_value => value
        // 注意：语言是**列**，此处只需取当前语言一列（不再有 language_id 过滤）
        $map  = [];
        $list = Db::name('language_value')
            ->whereIn('fieldset_id', $fieldsetIds)
            ->whereIn('pk_value', array_keys($pkValues))
            ->whereNull('delete_time')
            ->whereNotNull($col)
            ->field('fieldset_id,pk_value,' . $col)
            ->select();
        foreach ($list as $item) {
            $value = (string) $item[$col];
            if ($value !== '') {
                $map[(string) $item['fieldset_id'] . '|' . (string) $item['pk_value']] = $value;
            }
        }
        if (!$map) {
            return $rows;
        }

        // 就地覆写：数组行写回下标；Model/Collection 亦支持下标赋值（offsetSet 就地生效）
        foreach ($rows as $k => $row) {
            $pk = (string) self::rowValue($row, $pkField);
            $hit = false;
            foreach ($cols as $fid => $field) {
                // 主键原生类型透传（2026-09-24）：$map 的键是 (string) fieldset_id|pk_value，
                // 此处 `(int) $fid` 会把 ULID 压成 1 → 键对不上、翻译静默丢失（显示原文）
                $value = $map[(string) $fid . '|' . $pk] ?? null;
                if ($value === null) {
                    continue;
                }
                $row[$field] = $value;
                $hit = true;
            }
            if ($hit) {
                $rows[$k] = $row;
            }
        }

        return $rows;
    }

    /**
     * 单行数据的多语言覆写（详情页场景；`applyLangFields` 的便捷包装）
     *
     * 为什么单独提供：详情页（控制器 `view()`）拿到的是**单条**记录（`Service::info()` 返回
     * Model 或 null），而 `applyLangFields` 接受 iterable 集合 —— 生成代码里直接写
     * `applyLangFields([$info], ...)[0]` 既啰嗦又容易在 null 上出错，故封装为语义明确的方法。
     *
     * 与列表同源：内部转 `[$row]` 调用 `applyLangFields`，基准语言 / 无翻译 / 无该语言列
     * 一律原样返回（零开销）。**不做任何写库**：覆写只作用于内存中的行数据。
     * null 直接返回 null（详情页「无 id / 无效 id / 已软删」的兜底数组不受影响）。
     *
     * 注意：**不可**用于编辑表单的 `info()` 回填（那会把译文写回业务主表基准列），
     * 生成器只在 `view()` 详情方法里落码（见 ControllerGenerator::buildLangRowApply）。
     *
     * @param mixed       $row        单行数据（数组 / ArrayAccess / think\Model；null 原样返回）
     * @param int[]       $fieldsetIds cd_fieldset.id 集合（is_lang=1 字段）
     * @param string      $pkField    业务主键列名
     * @param string|null $lang       语言标识；null=当前语言
     * @return mixed 覆写后的行（与入参同类型；null 入参返回 null）
     */
    public static function applyLangRow($row, array $fieldsetIds, string $pkField = 'id', ?string $lang = null)
    {
        if ($row === null) {
            return null;
        }

        $rows = [$row];
        $out  = self::applyLangFields($rows, $fieldsetIds, $pkField, $lang);

        // applyLangFields 对数组是值语义 / 对 Model 是就地修改，两种情况都返回同一位置的值
        return is_array($out) ? ($out[0] ?? $row) : $row;
    }

    /**
     * 读行数据的某个键（兼容数组 / ArrayAccess / think\Model）
     *
     * @param mixed  $row 行
     * @param string $key 键名
     * @return mixed
     */
    protected static function rowValue($row, string $key)
    {
        if (is_array($row)) {
            return $row[$key] ?? null;
        }
        if ($row instanceof \ArrayAccess) {
            return $row[$key] ?? null;
        }

        return $row->$key ?? null;
    }

    /**
     * 读主表基准值
     *
     * 业务表为**动态表名**（cd_table.table_name 运行时决定），无对应模型 → 必须用 Db；
     * 这是本引擎唯一允许 Db 直查业务表的位置（知识库 §19 交付边界内的必要例外）。
     *
     * @param array  $ctx     字段上下文（fieldContext 返回值）
     * @param string $pkValue 业务记录主键值
     * @return string|null
     */
    protected static function readMainValue(array $ctx, string $pkValue): ?string
    {
        try {
            $row = self::mainQuery($ctx)
                ->where($ctx['pk_id'], $pkValue)
                ->find();

            return $row ? (string) ($row[$ctx['field']] ?? '') : null;
        } catch (\Throwable $e) {
            return null; // 表/字段异常时静默降级（弹窗仍可编辑附表翻译）
        }
    }

    /**
     * 写主表基准值
     *
     * @param array  $ctx     字段上下文
     * @param string $pkValue 业务记录主键值
     * @param string $text    基准语言文本
     * @return void
     */
    protected static function writeMainValue(array $ctx, string $pkValue, string $text): void
    {
        self::mainQuery($ctx)
            ->where($ctx['pk_id'], $pkValue)
            ->update([$ctx['field'] => $text]);
    }

    /**
     * 构造主表查询（按 cd_table.connect 选择连接，空=默认连接）
     *
     * @param array $ctx 字段上下文
     * @return \think\db\Query
     */
    protected static function mainQuery(array $ctx)
    {
        $connect = $ctx['connect'] !== '' ? Db::connect($ctx['connect']) : Db::connect();

        return $connect->name($ctx['table_name']);
    }
}
