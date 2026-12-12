<?php
namespace base;

use data\model\Field;
use data\model\FormEntry;
use data\model\FormValue;
use data\model\Menu;
use data\model\Table;
use think\Collection;
use think\facade\Db;

/**
 * 通用表单 · 竖表存取引擎（2026-10-10）
 *
 * 定位：`cd_table.table_type='form'`（竖表模式）的**唯一数据通道** —— 生成出来的
 * `data\service\{X}Service`（由 `app/sys/template/data/service.form.php` 产出）把每个方法
 * 委托到本引擎，于是"横表 Service / 竖表 Service"的差异**只在这一处**，Controller / Validate /
 * View 产物与普通表完全同款。设计见 `docs/universal-form-design.md`。
 *
 * ## 两个维度都来自「表定义」（不再靠约定推断）
 *
 * | 维度 | 列 | 取值 | 作用 |
 * |------|----|------|------|
 * | **模式** | `cd_table.form_mode` | `single`（默认，空/未知按此）/ `record` | 整表单一份值 / 每条记录一组值 |
 * | **值源** | `cd_table.form_source` | 空 = 共享表；非空 JSON = 专属物理竖表 | 值落 `cd_form_value` / 落指定表 |
 *
 * 组合出四种形态，代码路径只有两处分叉（值源、模式）：
 *
 * ```
 *                     form_source 空（shared）        form_source 非空（owned）
 *   form_mode=single  值落 cd_form_value，恒一行      值落指定竖表（filter 圈定集合）
 *   form_mode=record  值落 cd_form_value，按 record_id 分组（列表/分页属二期，当前 fail-closed）
 *                     owned 的 record 模式还需 form_source.record 指定记录列
 * ```
 *
 * ### 为什么 record_id 在 single 模式下是**空串**而不是 NULL
 *
 * 唯一键 `(table_id, record_id, field)` 里 **NULL 不参与唯一性判定**（MySQL 语义：多行 NULL 互不冲突）
 * ⇒ 若写 NULL，同一字段可以重复插行，唯一约束形同虚设。空串是"这一维不适用"的**确定值**，
 * 约束照样生效。实测对照见 `runtime/tmp/probe-record-id.php`（NULL 两行都进，空串第二行被 Duplicate 拦下）。
 *
 * ## owned 形态的配置（`cd_table.form_source`，**表名不带 `cd_` 前缀**，如 `ui_lang`）
 *
 * ```jsonc
 * {
 *   "table":  "ui_lang",         // 值表（必填）
 *   "pk":     "ui_lang_id",      // 行主键列（必填）
 *   "field":  "item",            // 字段标识列（必填）
 *   "value":  "value",           // 值列（必填）
 *   "record": "",                // 记录标识列；form_mode=record 时**必填**
 *   "filter": {"lang": "en_us"}, // 固定筛选 —— **一表多用的隔离靠它**
 *   "soft_delete": "delete_time",// 软删列（读时过滤 / 删时软删；不配 = 物理删）
 *   "pk_value": "auto"           // auto（默认交给 DB）| ulid（引擎生成 CHAR(26)）
 * }
 * ```
 * **一表多用**＝同一张物理竖表挂多套 form 定义（各带不同 `filter` / 字段子集），各自出菜单，
 * 数据零迁移。配置非法（JSON 坏 / 必填键缺 / 标识符非法 / record 模式缺记录列）一律 **fail-closed**。
 *
 * ## 为什么 owned 分支用 `Db::name()`
 *
 * 项目规范是"控制器/服务层禁止 `db()` 直查业务表，必须用数据模型"。此处是**元数据驱动的动态表名**
 * （值表由 `form_source` 指定，运行期才知道），无法为它生成模型类；本类属基础设施层（`extend/base`），
 * 且表名/列名都过了**标识符白名单**，故用 Query 构造器直查。
 *
 * @package base
 */
final class FormEntryEngine
{
    /** 单例模式的记录标识（整表单一份值） */
    public const SINGLE_RECORD = '';

    /** 值源形态：共享竖表 `cd_form_value`（默认） */
    private const SOURCE_SHARED = 'shared';

    /** 值源形态：专属物理竖表（一表多用） */
    private const SOURCE_OWNED = 'owned';

    /** 模式：单例（整张表单只有一份值）—— `cd_table.form_mode` 空/未知时的默认 */
    public const MODE_SINGLE = 'single';

    /** 模式：多记录（每条记录一组值，`record_id` 必填） */
    public const MODE_RECORD = 'record';

    /** 进程内缓存：值源 + 模式描述（每表单一份） */
    private static array $profiles = [];

    /** 进程内缓存：字段元数据（每表单一份） */
    private static array $fieldsCache = [];

    /**
     * 清进程内缓存（值源/模式描述 + 字段元数据）
     *
     * 什么时候需要：① **测试**（同一进程内改了 `form_source` / `form_mode` / 字段定义后要重读）；
     * ② 长驻进程（worker / 队列）在元数据变更后刷新。CLI 单次生成会话内不需要（元数据不变）。
     */
    public static function forget(?string $tableId = null): void
    {
        if ($tableId === null) {
            self::$profiles    = [];
            self::$fieldsCache = [];
            return;
        }
        unset(self::$profiles[$tableId], self::$fieldsCache[$tableId]);
    }

    /**
     * 解析表单的「模式 + 值源」（进程内缓存，见 forget()）
     *
     * @param string $tableId cd_table.id
     * @return array{source:string,mode:string,table_id:string,table:string,pk:string,record:string,field:string,value:string,filter:array<string,string>,soft_delete:string,pk_value:string}
     * @throws \RuntimeException 配置非法（JSON 坏 / 必填键缺 / 标识符非法 / record 模式缺记录列）
     */
    public static function profile(string $tableId): array
    {
        if (isset(self::$profiles[$tableId])) {
            return self::$profiles[$tableId];
        }

        // 一次取两列（值源 + 模式）
        $row  = Table::where('id', $tableId)->whereNull('delete_time')->field('form_source,form_mode')->find();
        $raw  = trim((string) ($row['form_source'] ?? ''));
        $mode = strtolower(trim((string) ($row['form_mode'] ?? '')));
        $mode = in_array($mode, [self::MODE_SINGLE, self::MODE_RECORD], true) ? $mode : self::MODE_SINGLE;

        if ($raw === '') {
            return self::$profiles[$tableId] = self::sharedProfile($tableId, $mode);
        }

        $cfg = json_decode($raw, true);
        if (!is_array($cfg)) {
            throw new \RuntimeException("表单值源配置不是合法 JSON（cd_table.form_source，table_id={$tableId}）");
        }
        // 必填四要素：缺任一即 fail-closed（静默回落 shared 会变成"配了没反应"）
        $miss = [];
        foreach (['table', 'pk', 'field', 'value'] as $k) {
            if (trim((string) ($cfg[$k] ?? '')) === '') {
                $miss[] = $k;
            }
        }
        if ($miss !== []) {
            throw new \RuntimeException(sprintf(
                '表单值源配置缺必填键：%s（cd_table.form_source，table_id=%s；必填 table/pk/field/value）',
                implode('/', $miss),
                $tableId
            ));
        }
        // 列名会进 SQL：白名单校验（表名同理，且**不带 cd_ 前缀**，交给 Db::name 补前缀）
        foreach (['table', 'pk', 'field', 'value', 'record', 'soft_delete'] as $k) {
            $v = trim((string) ($cfg[$k] ?? ''));
            if ($v !== '' && !self::isIdentifier($v)) {
                throw new \RuntimeException("表单值源配置的 {$k} 非法（须为标识符）：" . var_export($v, true));
            }
        }
        $filter = [];
        foreach ((array) ($cfg['filter'] ?? []) as $col => $val) {
            if (!self::isIdentifier((string) $col)) {
                throw new \RuntimeException('表单值源 filter 的列名非法：' . var_export($col, true));
            }
            $filter[(string) $col] = (string) $val;
        }
        // record 模式必须能在值表里定位"记录"这一维：owned 靠 form_source.record 列
        $recordCol = trim((string) ($cfg['record'] ?? ''));
        if ($mode === self::MODE_RECORD && $recordCol === '') {
            throw new \RuntimeException(
                "表声明为 record（多记录）模式，但值源未指定记录列：请在 cd_table.form_source 里补 \"record\": \"<列名>\""
                . "（table_id={$tableId}）"
            );
        }

        return self::$profiles[$tableId] = [
            'source'      => self::SOURCE_OWNED,
            'mode'        => $mode,
            'table_id'    => $tableId,
            'table'       => trim((string) $cfg['table']),
            'pk'          => trim((string) $cfg['pk']),
            'record'      => $recordCol,
            'field'       => trim((string) $cfg['field']),
            'value'       => trim((string) $cfg['value']),
            'filter'      => $filter,
            'soft_delete' => trim((string) ($cfg['soft_delete'] ?? '')),
            'pk_value'    => strtolower(trim((string) ($cfg['pk_value'] ?? 'auto'))),
        ];
    }

    /** 共享表形态的描述（默认） */
    private static function sharedProfile(string $tableId, string $mode): array
    {
        return [
            'source'      => self::SOURCE_SHARED,
            'mode'        => $mode,
            'table_id'    => $tableId,
            'table'       => '',
            'pk'          => 'id',
            'record'      => 'record_id',
            'field'       => 'field',
            'value'       => 'value',
            'filter'      => [],
            'soft_delete' => '',
            'pk_value'    => 'ulid',
        ];
    }

    /**
     * 记录标识归一（**模式闸门**）
     *
     * · `single`：忽略调用方传入值，恒用 `SINGLE_RECORD`（空串）—— 空串是"这一维不适用"的
     *   **确定值**（不是 NULL：唯一索引里 NULL 不参与判定，会让 `(table_id,record_id,field)`
     *   唯一约束形同虚设，实测见 `runtime/tmp/probe-record-id.php`）；
     * · `record`：**必须**显式给出非空 record_id，否则抛错 —— "漏传 record_id 被静默当成单例"
     *   会让所有记录的值挤进同一格（最危险的静默错），故 fail-closed。
     *
     * @throws \RuntimeException record 模式缺 record_id
     */
    private static function resolveRecordId(array $p, string $recordId): string
    {
        if ($p['mode'] !== self::MODE_RECORD) {
            return self::SINGLE_RECORD;
        }
        $rid = trim($recordId);
        // `'0'` 必须与空串同等拦下：生成产物的编辑入口在"没收到主键"时会给出 `$pk = $data['id'] ?? 0`
        // （见 `LiveRec::edit()` 的 `$pk = $data['id'] ?? 0`）——普通表那只是"更新 0 行"（静默无害），
        // **竖表却会真的按 `record_id='0'` 写进一批孤儿值行 + 一条空记录头**，而且响应还是"修改成功"
        // （2026-10-10 真机实测的静默脏写）。故这里与空串同等对待。
        if ($rid === '' || $rid === '0') {
            throw new \RuntimeException(
                '本表是 record（多记录）模式，必须提供 record_id（收到：' . var_export($recordId, true)
                . "；cd_table.form_mode=record，table_id={$p['table_id']}）；"
                . '缺参或假值时静默写值会造成数据错位，故此处 fail-closed'
            );
        }
        return $rid;
    }

    /**
     * 字段元数据（`[字段标识 => 元信息]`）—— **运行期从 `cd_field` 取，不在生成期快照**
     *
     * 为什么不做生成期快照：字段定义本来就住在 `cd_field`（业务字段表），而 View/Validate 产物
     * 也按它生成；若数据层再快照一份，加字段就得多跑一条 `gen data` 命令，还会出现"快照与
     * `cd_field` 不一致"的第二种真相。运行期读取的成本是**每请求一次查询**（进程内缓存），
     * 对本场景（配置/登记表单，低并发）完全可接受。
     *
     * 归属桥接：`cd_field` 按 `menu_id` 组织，而引擎只持有 `table_id` → 经 `cd_menu.table_id`
     * 反查该表的全部菜单（同表多菜单时取并集，与"字段跨菜单同源"的既有口径一致）。
     *
     * @param string $tableId cd_table.id
     * @return array<string,array{type:int,default_value:string,config:string,not_empty:int,is_post:int}>
     */
    public static function fieldsOf(string $tableId): array
    {
        if (isset(self::$fieldsCache[$tableId])) {
            return self::$fieldsCache[$tableId];
        }
        $menuIds = Menu::where('table_id', $tableId)->whereNull('delete_time')->column('menu_id');
        if (!$menuIds) {
            return self::$fieldsCache[$tableId] = [];
        }
        $out = [];
        $rows = Field::whereIn('menu_id', $menuIds)
            ->whereNull('delete_time')
            ->order('sortid asc, id asc')
            ->select();
        foreach ($rows as $row) {
            $name = (string) $row->getAttr('field');
            if ($name === '') {
                continue;
            }
            $out[$name] = [
                'type'          => (int) $row->getAttr('type'),
                'default_value' => (string) $row->getAttr('default_value'),
                'config'        => (string) $row->getAttr('config'),
                'not_empty'     => (int) $row->getAttr('not_empty'),
                'is_post'       => (int) $row->getAttr('is_post'),
            ];
        }

        return self::$fieldsCache[$tableId] = $out;
    }

    /**
     * 读某记录的值映射：`[字段标识 => 值]`
     *
     * @param string $tableId  cd_table.id（表单标识）
     * @param string $recordId 记录标识：single 模式忽略（恒空串）；record 模式**必填**
     * @return array<string,string>
     */
    public static function values(string $tableId, string $recordId = self::SINGLE_RECORD): array
    {
        $p        = self::profile($tableId);
        $recordId = self::resolveRecordId($p, $recordId);

        if ($p['source'] === self::SOURCE_OWNED) {
            // 值表 = 元数据指定的物理表（动态表名，无法建模型；表名/列名已过白名单）
            $q = Db::name($p['table']);
            self::scopeOwned($q, $p, $recordId);

            return array_map('strval', (array) $q->column($p['value'], $p['field']));
        }

        $rows = FormValue::where('table_id', $tableId)
            ->where('record_id', $recordId)
            ->column('value', 'field');

        return is_array($rows) ? array_map('strval', $rows) : [];
    }

    /**
     * 详情：透视出单行（**无值时返回空壳行**，让编辑页可以直接渲染并保存）
     *
     * 为什么不用 `null` 表达"还没存过值"：生成产物的编辑页会先 `info()` 判空再渲染，
     * 返回 null 会让"首次配置"必须先点一次新增 —— 单例配置场景没有"新增"这一步。
     *
     * `record` 模式下 `$id` 就是 record_id（详情按记录取数）；`single` 模式忽略 `$id`。
     *
     * @param string $tableId cd_table.id
     * @param mixed  $id      对外主键：single 模式为表单 id（仅作回显）；record 模式为 record_id
     * @param array  $fields  字段元数据 `[字段标识 => ['type'=>int,'default_value'=>string]]`
     * @return array<string,string>
     */
    public static function info(string $tableId, $id = null, array $fields = []): array
    {
        $fields = $fields ?: self::fieldsOf($tableId);
        $p      = self::profile($tableId);
        // record 模式：$id 即 record_id（缺则 fail-closed）；single：忽略 $id
        $recordId = $p['mode'] === self::MODE_RECORD
            ? self::resolveRecordId($p, (string) $id)
            : self::SINGLE_RECORD;

        return self::pivot($tableId, self::values($tableId, $recordId), $fields, (string) ($id ?: $tableId));
    }

    /**
     * 列表：**`{rows,total}` 契约**（与 `service.single.php` 的 indexList 同型，勿改成 Bootstrap 的
     * `{code,count,data}` —— 控制器 `methods/list.php` 与 `verify-module` L7 都按 rows/total 消费，
     * 改形状会让列表页**静默空**）。
     *
     * · `single` 恒一行（无值时是空壳行，保证列表页有编辑入口）；
     * · `record` 走**记录列表**：分页，每条记录一行，值**批量透视**（一次查这批 record_id 的值行，避免 N+1）。
     *
     * @param array $params 查询参数（record 模式消费 `page` / `limit`；single 模式不消费）
     * @return array{rows:array<int,array<string,string>>,total:int}
     */
    public static function indexList(string $tableId, array $params = [], array $fields = []): array
    {
        $fields = $fields ?: self::fieldsOf($tableId);
        $p      = self::profile($tableId);
        if ($p['mode'] === self::MODE_RECORD) {
            return self::entryPage($tableId, $params, $fields);
        }
        $row = self::pivot($tableId, self::values($tableId), $fields, $tableId);

        return ['rows' => [$row], 'total' => 1];
    }

    /**
     * 全量取数（导出用）：返回 `think\Collection`，与 `service.single.php` 的同名方法同型
     *
     * `record` 模式导出**全部记录**（不分页、不截断 —— 上限由导出通道自己管）。
     */
    public static function allList(string $tableId, array $params = [], array $fields = []): Collection
    {
        $fields = $fields ?: self::fieldsOf($tableId);
        $p      = self::profile($tableId);
        if ($p['mode'] === self::MODE_RECORD) {
            $rows = FormEntry::where('table_id', $tableId)
                ->whereNull('delete_time')
                ->order('sortid asc, create_time desc, id asc')
                ->select();

            return new Collection(self::pivotEntries($rows, $tableId, $fields));
        }
        $row = self::pivot($tableId, self::values($tableId), $fields, $tableId);

        return new Collection([$row]);
    }

    // ─────────────────────── record（多记录）模式接口 ───────────────────────

    /**
     * 记录列表（分页）：一条记录一行
     *
     * 记录 = `cd_form_entry` 的一行（承载 title/sortid/软删），值仍住在值表（`record_id` 指过来）。
     * **为什么需要这张头表**：没有它就无法"新建一条空记录再填值"，也无法按记录软删/排序。
     *
     * @param array $params `page`（默认 1）/ `limit`（默认 20，硬上限 200）
     */
    public static function entryPage(string $tableId, array $params = [], array $fields = []): array
    {
        $fields = $fields ?: self::fieldsOf($tableId);
        $p      = self::profile($tableId);
        $limit  = (int) ($params['limit'] ?? 20);
        $limit  = ($limit > 0 && $limit <= 200) ? $limit : 20;   // 上限保护：防一次拉爆
        $page   = max(1, (int) ($params['page'] ?? 1));
        $where  = is_array($params['where'] ?? null) ? $params['where'] : [];
        $order  = trim((string) ($params['order'] ?? ''));

        // 条件构造抽成闭包：count 与取数两次都要用（避免两处口径漂移）
        $apply = static function ($q) use ($p, $where, $fields): void {
            self::applyEntryFilters($q, $p, $where, $fields);
        };

        $total = (int) FormEntry::where('table_id', $tableId)->whereNull('delete_time')->where($apply)->count();
        $q     = FormEntry::where('table_id', $tableId)->whereNull('delete_time')->where($apply);
        self::applyEntryOrder($q, $p, $order, $fields);
        $rows  = $q->page($page, $limit)->select();

        return ['rows' => self::pivotEntries($rows, $tableId, $fields), 'total' => $total];
    }

    /**
     * 新增记录：建记录头 + 写值，返回新的 `record_id`
     *
     * @param string $title 记录标题（可空；仅作记录头展示用，不参与值表）
     */
    public static function entryAdd(string $tableId, array $data, array $fields = [], string $title = ''): string
    {
        $fields = $fields ?: self::fieldsOf($tableId);
        $p      = self::profile($tableId);
        self::assertRecordMode($p);

        $rid = Ulid::generate();
        FormEntry::create([
            'id'          => $rid,
            'table_id'    => $tableId,
            'title'       => $title,
            'sortid'      => 0,
            'create_time' => time(),
            'update_time' => time(),
        ]);
        self::save($tableId, $data, $fields, $rid);

        return $rid;
    }

    /** 修改记录：按 record_id 写值（记录头不存在时自动补建，避免"必须先建记录"的隐性前置） */
    public static function entrySave(string $tableId, string $recordId, array $data, array $fields = []): int
    {
        $fields = $fields ?: self::fieldsOf($tableId);
        $p      = self::profile($tableId);
        self::assertRecordMode($p);
        self::ensureEntry($tableId, $recordId);

        return self::save($tableId, $data, $fields, $recordId);
    }

    /**
     * 删除记录：软删记录头（一行）+ **物理清该记录的值行**（值表不软删，软删会永久占唯一键）
     *
     * @param string $ids 逗号分隔的 record_id（与生成产物的批量删除入口同型）
     * @return int 处理的记录数
     */
    public static function entryRemove(string $tableId, string $ids): int
    {
        $p = self::profile($tableId);
        self::assertRecordMode($p);

        $list = array_values(array_filter(
            array_map('trim', explode(',', $ids)),
            static fn($v) => $v !== ''
        ));
        $n = 0;
        foreach ($list as $rid) {
            // 值行物理删 —— 值表**没有** `delete_time` 列（唯一键 `(table_id,record_id,field)` 若含软删行
            // 会永久占位，`cd_language_value` 的既有教训）。
            self::remove($tableId, $rid);
            // 记录头也**物理删**（用 Query 构造器绕过模型软删 scope）：竖表**有意不做回收站** ——
            // 值既已物理删，软删头既看不到、也还原不出值（还原只能得到空壳 = 欺骗性功能），留着纯属残留。
            // `cd_form_entry.delete_time` 列保留作预留，但**当前不写它**。
            Db::name('form_entry')->where('table_id', $tableId)->where('id', $rid)->delete();
            $n++;
        }

        return $n;
    }

    /**
     * 批量修改（与普通表 `batchUpdate(string $ids, array $data): bool` **同签名同语义**）
     *
     * 为什么必须有：生成产物的批量修改动作按**普通表口径**调 `Service::batchUpdate($ids, $data)`，
     * 竖表若没有这个方法就是 `Call to undefined method …`（真机 500 实测）。签名对齐后，
     * 控制器/视图/动作配置**都不必分叉**。
     *
     * · `record`：按 `record_id` **逐条**写值（只改记录头存在且未删的那些；一条都没命中 → false，
     *   与普通表"主键不存在则 0 行"的口径一致，避免"传了不存在的 id 也回成功"）；
     * · `single`：批量修改等价于"改那份唯一值"，忽略 ids，恒 true。
     *
     * @param string $ids  逗号分隔的 record_id（single 模式忽略）
     * @param array  $data 只含"要改的字段"（调用方已剔除空值）
     * @return bool 是否至少匹配到一条可改记录
     */
    public static function entryBatchUpdate(string $tableId, string $ids, array $data, array $fields = []): bool
    {
        $fields = $fields ?: self::fieldsOf($tableId);
        $p      = self::profile($tableId);

        if ($p['mode'] !== self::MODE_RECORD) {
            self::save($tableId, $data, $fields);   // 单例：改那份唯一值

            return true;
        }

        $list = array_values(array_filter(array_map('trim', explode(',', $ids)), static fn($v) => $v !== ''));
        if ($list === []) {
            return false;
        }

        $hit = 0;
        foreach ($list as $rid) {
            // 只改"记录头存在且未删"的记录（模型带软删 scope ⇒ 已软删的匹配不到）
            if (!FormEntry::where('table_id', $tableId)->where('id', $rid)->find()) {
                continue;
            }
            self::save($tableId, $data, $fields, $rid);
            $hit++;
        }

        return $hit > 0;
    }

    // ─────────────────────────── 内部实现 ───────────────────────────

    /** record 模式断言：非 record 表调用记录级接口 → 报错（避免把单例表当多记录用） */
    private static function assertRecordMode(array $p): void
    {
        if ($p['mode'] !== self::MODE_RECORD) {
            throw new \RuntimeException(
                "本表不是 record（多记录）模式，不能使用记录级接口（table_id={$p['table_id']}）；"
                . '如确需多记录，请把 cd_table.form_mode 设为 record'
            );
        }
    }

    /**
     * 保证记录头存在（写值前调用）：不存在则补建 —— 让"直接写某个 record_id"也能自洽
     *
     * ⚠️ 必须**按 `id` 查（不限 table_id、且含软删行）**：`cd_form_entry.id` 是**全局唯一主键**
     * （ULID），若只按 `table_id + id` 查，遇到"同一 id 属于别的表单"或"该记录已软删"时都会
     * 直接 INSERT → 撞主键报 1062（而非给出可理解的错误）。故这里用 Query 构造器绕过模型软删 scope
     * 查一次，再做**归属校验**：不属于本表单 → 显式报错（跨表单串数据必须拦下）。
     */
    private static function ensureEntry(string $tableId, string $recordId): void
    {
        if ($recordId === self::SINGLE_RECORD) {
            return;
        }
        // 统一过模式闸门（含 `'0'` 拒绝）：`entrySave()` 是先 ensureEntry 再 save，
        // 若只靠 save 里的闸门，假值会**先**建出一条 `id='0'` 的空记录头再报错（真机踩过）。
        $recordId = self::resolveRecordId(self::profile($tableId), $recordId);

        $exists = Db::name('form_entry')->where('id', $recordId)->find();
        if ($exists) {
            $owner = (string) ($exists['table_id'] ?? '');
            if ($owner !== $tableId) {
                throw new \RuntimeException(
                    "记录标识 {$recordId} 已被其它表单占用（属于 table_id={$owner}）："
                    . '`cd_form_entry.id` 必须全局唯一，不能跨表单复用'
                );
            }
            return;
        }
        FormEntry::create([
            'id'          => $recordId,
            'table_id'    => $tableId,
            'title'       => '',
            'sortid'      => 0,
            'create_time' => time(),
            'update_time' => time(),
        ]);
    }

    /**
     * 记录集合 → 透视行集合（**批量取值，避免 N+1**）
     *
     * 列表页每页 20 条记录，若逐条查值就是 20 次查询 —— 这里一次 `whereIn(record_id)` 取回整批值行再透视。
     *
     * @param iterable $entries cd_form_entry 行集合
     * @return array<int,array<string,string>>
     */
    private static function pivotEntries($entries, string $tableId, array $fields): array
    {
        $list = [];
        foreach ($entries as $e) {
            $list[] = (string) (is_array($e) ? ($e['id'] ?? '') : $e->getAttr('id'));
        }
        $bucket = self::valuesBatch($tableId, $list);

        $out = [];
        foreach ($list as $rid) {
            $out[] = self::pivot($tableId, $bucket[$rid] ?? [], $fields, $rid);
        }

        return $out;
    }

    /**
     * 批量取值：`[record_id => [字段 => 值]]`（owned 走值表的记录列，shared 走 record_id 列）
     *
     * @param array<int,string> $recordIds
     */
    private static function valuesBatch(string $tableId, array $recordIds): array
    {
        if ($recordIds === []) {
            return [];
        }
        $p   = self::profile($tableId);
        $out = [];

        if ($p['source'] === self::SOURCE_OWNED) {
            // 值表 = 元数据指定的物理表（动态表名，无法建模型；表名/列名已过白名单）
            $q = Db::name($p['table'])->whereIn($p['record'], $recordIds);
            foreach ($p['filter'] as $col => $fval) {
                $q->where($col, $fval);
            }
            if ($p['soft_delete'] !== '') {
                $q->whereNull($p['soft_delete']);
            }
            foreach ($q->select() as $row) {
                $out[(string) $row[$p['record']]][(string) $row[$p['field']]] = (string) $row[$p['value']];
            }

            return $out;
        }

        $rows = FormValue::where('table_id', $tableId)->whereIn('record_id', $recordIds)->select();
        foreach ($rows as $row) {
            $out[(string) $row->getAttr('record_id')][(string) $row->getAttr('field')] = (string) $row->getAttr('value');
        }

        return $out;
    }

    // ─────────────── record 列表的搜索与排序（2026-10-10 二期）───────────────

    /**
     * 记录头表**可直查列白名单**（除此之外的键一律按"值字段"走子查询分支）
     *
     * 为什么不靠"是否在 cd_field 里"单独判断：`where`/`order` 的键来自表单提交（可任意伪造），
     * 只有先把头表列收进白名单，才能安全地把其余键交给值字段分支 —— 否则等于把列名拼进 SQL。
     */
    private const ENTRY_HEAD_COLUMNS = ['id', 'table_id', 'title', 'sortid', 'create_time', 'update_time'];

    /** `where` 允许的操作符白名单（其余一律当非法条件丢弃，不把操作符当注入面） */
    private const ENTRY_OPS = ['=', '<>', '>', '>=', '<', '<=', 'like', 'not like', 'in', 'not in', 'between', 'not between'];

    private static function isEntryHeadColumn(string $name): bool
    {
        return in_array($name, self::ENTRY_HEAD_COLUMNS, true);
    }

    /**
     * 值表的定位信息：`[物理表名(含前缀), 记录列, 字段列, 值列, filter 列, 软删列]`
     *
     * shared 与 owned 的差异只在这六元组里；调用方（过滤/排序）因此可以共用一套逻辑。
     */
    private static function valueTableBits(array $p): array
    {
        $prefix = DataSource::prefix(config('database.default'));

        return $p['source'] === self::SOURCE_OWNED
            ? [$prefix . $p['table'], $p['record'], $p['field'], $p['value'], $p['filter'], $p['soft_delete']]
            : [$prefix . 'form_value', 'record_id', 'field', 'value', [], ''];
    }

    /** 记录头表的物理表名（带前缀） */
    private static function entryHeadTable(): string
    {
        return DataSource::prefix(config('database.default')) . 'form_entry';
    }

    /**
     * 归一提交上来的条件：`['like', '%x%']` → `['like', '%x%']`；标量 → `['=', $v]`；非法 → `[null, null]`
     *
     * @return array{0:?string,1:mixed}
     */
    private static function normalizeCond($cond): array
    {
        if (is_array($cond)) {
            if (count($cond) < 2) {
                return [null, null];
            }
            $op = strtolower(trim((string) $cond[0]));

            return in_array($op, self::ENTRY_OPS, true) ? [$op, $cond[1]] : [null, null];
        }

        return ['=', $cond];
    }

    /**
     * 施加列表过滤：**记录头列直查** + **值字段 EXISTS 子查询**
     *
     * 值字段的语义是"该记录的某个字段值满足条件" ⇒ 用 `EXISTS(值表里存在该记录 + 该字段 + 值条件)`，
     * 于是 shared / owned、单值 / 多值都能用同一套 SQL 表达（不需要 join、不会因多行值而重复记录行）。
     *
     * @param \think\db\Query $q
     */
    private static function applyEntryFilters($q, array $p, array $where, array $fields): void
    {
        if ($where === []) {
            return;
        }
        [$vTable, $recCol, $fieldCol, $valueCol, $filter, $softCol] = self::valueTableBits($p);
        $headTable = self::entryHeadTable();

        foreach ($where as $key => $cond) {
            // 生成产物（`ControllerSearchTrait`）会产出**两种形状**，必须都认：
            //   ① 关联：`$params['where']['f_status'] = 1`，或 `['f_title' => ['like', '%x%']]`
            //   ② 追加：`$params['where'][] = ['f_title', 'like', '%x%']` → 值是 `[字段, 操作符, 值]`
            // 只认一种会让另一种**静默失效**（真机实测：`f_title=苹` 的模糊搜索被当未知键丢弃，
            // 列表纹丝不动、count 仍是全量 —— 正是"配了没反应"那类最难查的缺陷）。故先归一再分支。
            if (is_int($key) && is_array($cond) && count($cond) >= 3) {
                $name = (string) $cond[0];
                $cond = [(string) $cond[1], $cond[2]];
            } else {
                $name = (string) $key;
            }
            if ($name === '') {
                continue;
            }
            if (self::isEntryHeadColumn($name)) {          // 记录头列：直查头表
                [$op, $val] = self::normalizeCond($cond);
                if ($op !== null) {
                    $q->where($name, $op, $val);
                }
                continue;
            }
            if ($fields !== [] && !array_key_exists($name, $fields)) {
                continue;                                   // 非头表列、也非声明过的字段 → 丢弃（与字段白名单同口径）
            }
            $q->whereExists(function ($sub) use ($vTable, $recCol, $fieldCol, $valueCol, $filter, $softCol, $headTable, $name, $cond) {
                $sub->table($vTable)
                    ->whereRaw("`{$recCol}` = `{$headTable}`.`id`")
                    ->where($fieldCol, $name);
                [$op, $val] = self::normalizeCond($cond);
                if ($op !== null) {
                    $sub->where($valueCol, $op, $val);
                }
                foreach ($filter as $c => $v) {
                    $sub->where($c, $v);
                }
                if ($softCol !== '') {
                    $sub->whereNull($softCol);
                }
            });
        }
    }

    /**
     * 施加列表排序：**记录头列直查** + **值字段标量子查询排序**
     *
     * 值字段排序用 `ORDER BY (SELECT value FROM 值表 WHERE 记录列 = 头表.id AND 字段列 = ? …)`：
     * 每页 20 行 ⇒ 最多 20 次子查询，换来"按任意值字段排序"且无需 join（join 会因同记录多行值而放大结果集）。
     * 非法段一律丢弃（`order` 来自表单，绝不拼进 SQL）；全段未命中时回落到稳定默认序。
     *
     * @param \think\db\Query $q
     */
    private static function applyEntryOrder($q, array $p, string $order, array $fields): void
    {
        $order = $order !== '' ? $order : 'sortid asc, create_time desc, id asc';

        [$vTable, $recCol, $fieldCol, $valueCol, $filter, $softCol] = self::valueTableBits($p);
        $headTable = self::entryHeadTable();
        $applied   = false;

        foreach (explode(',', $order) as $seg) {
            $seg = trim($seg);
            if ($seg === '' || preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\s*(asc|desc)?$/i', $seg, $m) !== 1) {
                continue;
            }
            $col = $m[1];
            $dir = (strtoupper($m[2] ?? 'ASC') === 'DESC') ? 'DESC' : 'ASC';

            if (self::isEntryHeadColumn($col)) {
                $q->order($col, $dir);
                $applied = true;
                continue;
            }
            if ($fields !== [] && array_key_exists($col, $fields)) {
                $sql   = "(SELECT `{$valueCol}` FROM `{$vTable}` WHERE `{$recCol}` = `{$headTable}`.`id`"
                    . " AND `{$fieldCol}` = ?";
                $binds = [$col];
                foreach ($filter as $c => $v) {
                    $sql .= " AND `{$c}` = ?";
                    $binds[] = $v;
                }
                if ($softCol !== '') {
                    $sql .= " AND `{$softCol}` IS NULL";
                }
                $sql .= ") {$dir}";
                $q->orderRaw($sql, $binds);
                $applied = true;
            }
        }

        if (!$applied) {
            $q->order('sortid', 'ASC')->order('id', 'ASC');   // 兜底稳定序
        }
    }

    /**
     * 保存（值行 upsert）：`['字段标识' => 值]` → 逐字段落竖表
     *
     * 两道闸门（都是 fail-closed，防"界面上有值、库里没有"或"库里被写进脏字段"）：
     *   ① **字段白名单**：只接受 `$fields` 里声明过的字段（表单提交可被伪造，
     *      非声明字段一律丢弃，不落库）；
     *   ② **类型归一**：值经 `FormFieldType::normalize()`（与渲染/校验同一口径），
     *      数值去非法字符、开关收敛到两态值、自动字段恒空。
     *
     * 另有**模式闸门**：record 模式必须给出 record_id（见 resolveRecordId）。
     *
     * @param string $tableId  cd_table.id
     * @param array  $data     提交数据 `[字段标识 => 值]`
     * @param array  $fields   字段元数据（同 info）
     * @param string $recordId 记录标识：single 忽略；record 必填
     * @return int 实际写入（含更新）的值行数
     */
    public static function save(string $tableId, array $data, array $fields = [], string $recordId = self::SINGLE_RECORD): int
    {
        $fields   = $fields ?: self::fieldsOf($tableId);
        $p        = self::profile($tableId);
        $recordId = self::resolveRecordId($p, $recordId);
        if ($p['mode'] === self::MODE_RECORD) {
            self::ensureEntry($tableId, $recordId);   // 记录头不存在则补建（避免"必须先建记录"的隐性前置）
        }
        $now      = time();
        $wrote    = 0;

        foreach ($data as $name => $value) {
            $val = self::normalizeForSave((string) $name, $value, $fields);
            if ($val === null) {
                continue; // 未声明字段 / 自动字段 → 丢弃
            }
            if ($p['source'] === self::SOURCE_OWNED) {
                $wrote += self::ownedUpsert($p, (string) $name, $val, $recordId);
                continue;
            }
            $exists = FormValue::where('table_id', $tableId)
                ->where('record_id', $recordId)
                ->where('field', (string) $name)
                ->find();
            if ($exists) {
                if ((string) $exists->getAttr('value') === $val) {
                    continue; // 无变化不写：避免 update_time 每存一次都抖动
                }
                $exists->save(['value' => $val, 'update_time' => $now]);
            } else {
                FormValue::create([
                    'table_id'    => $tableId,
                    'record_id'   => $recordId,
                    'field'       => (string) $name,
                    'value'       => $val,
                    'update_time' => $now,
                ]);
            }
            $wrote++;
        }

        return $wrote;
    }

    /**
     * 删除：清空该记录的值
     *
     * shared：**物理删**值行（值表不软删 —— 唯一键 `(table_id,record_id,field)` 不含 `delete_time`，
     * 软删行会永久占用唯一键，`cd_language_value` 的既有教训）。
     * owned：**尊重原表语义** —— 配了 `soft_delete` 列就软删，否则物理删。
     */
    public static function remove(string $tableId, string $recordId = self::SINGLE_RECORD): void
    {
        $p        = self::profile($tableId);
        $recordId = self::resolveRecordId($p, $recordId);

        if ($p['source'] === self::SOURCE_OWNED) {
            $q = Db::name($p['table']);
            self::scopeOwned($q, $p, $recordId);
            if ($p['soft_delete'] !== '') {
                $q->update([$p['soft_delete'] => time()]);
            } else {
                $q->delete();
            }
            return;
        }

        FormValue::where('table_id', $tableId)->where('record_id', $recordId)->delete();
    }

    // ─────────────────────────── 内部实现 ───────────────────────────

    /**
     * 提交值的白名单 + 类型归一（两种形态共用）
     *
     * @return string|null null = 该字段不该落库（未声明 / 自动字段）
     */
    private static function normalizeForSave(string $name, $value, array $fields): ?string
    {
        // `id` 是**对外主键/记录标识**（record 模式下就是 record_id），不是字段：
        // 表单提交必然带它，若落进值表就会多出一行 `field='id'` 的脏值（`$fields` 为空时白名单会放行它）。
        if ($name === '' || $name === 'id') {
            return null;
        }
        if ($fields !== [] && !array_key_exists($name, $fields)) {
            return null; // ① 白名单
        }
        $meta = $fields[$name] ?? [];
        $type = (int) ($meta['type'] ?? 0);
        if ($type > 0 && FormFieldType::isAuto($type)) {
            return null; // 自动字段（创建/删除时间）不由表单写入
        }
        $raw = is_array($value) ? implode(',', $value) : $value;

        return $type > 0
            ? FormFieldType::normalize($type, $raw, $meta)
            : trim((string) $raw);
    }

    /** owned 形态的写：按 (作用域 + field) upsert 一行 */
    private static function ownedUpsert(array $p, string $name, string $val, string $recordId): int
    {
        // 值表 = 元数据指定的物理表（动态表名，无法建模型；表名/列名已过白名单）
        $find = Db::name($p['table']);
        self::scopeOwned($find, $p, $recordId);
        $row = $find->where($p['field'], $name)->find();

        if ($row) {
            if ((string) ($row[$p['value']] ?? '') === $val) {
                return 0; // 无变化不写
            }
            Db::name($p['table'])->where($p['pk'], $row[$p['pk']])->update([$p['value'] => $val]);
            return 1;
        }

        $ins = [];
        foreach ($p['filter'] as $col => $fval) {
            $ins[$col] = $fval; // 固定筛选列随写入落库（读写对称，"一表多用"的隔离靠它）
        }
        if ($p['record'] !== '') {
            $ins[$p['record']] = $recordId;
        }
        $ins[$p['field']] = $name;
        $ins[$p['value']] = $val;
        if ($p['pk_value'] === 'ulid') {
            // 值表主键无 DB 默认值时由引擎补 CHAR(26)（与项目 ULID 口径一致）
            $ins[$p['pk']] = Ulid::generate();
        }
        Db::name($p['table'])->insert($ins);

        return 1;
    }

    /**
     * 施加 owned 作用域：record 列（多记录）+ filter（一表多用）+ 软删过滤
     *
     * @param \think\db\Query $q
     */
    private static function scopeOwned($q, array $p, string $recordId): void
    {
        if ($p['record'] !== '') {
            $q->where($p['record'], $recordId);
        }
        foreach ($p['filter'] as $col => $fval) {
            $q->where($col, $fval);
        }
        if ($p['soft_delete'] !== '') {
            $q->whereNull($p['soft_delete']);
        }
    }

    /** 标识符白名单（表名/列名进 SQL 前统一校验） */
    private static function isIdentifier(string $s): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $s) === 1;
    }

    /**
     * 值行 → 横表行（**只输出已声明字段**）
     *
     * 已删字段的历史值不会被带出来（否则界面上会冒出"字段管理里已经没有的字段"）。
     * 未声明字段（`$fields` 为空表示调用方没给元数据，此时按值行原样输出，供调试/迁移用）。
     *
     * @param array<string,string> $values 值映射
     * @param array                $fields 字段元数据
     * @return array<string,string> 含对外主键 `id` 的行
     */
    private static function pivot(string $tableId, array $values, array $fields, string $pkValue): array
    {
        $row = ['id' => $pkValue];
        if ($fields === []) {
            foreach ($values as $k => $v) {
                $row[(string) $k] = (string) $v;
            }
            return $row;
        }
        foreach ($fields as $name => $meta) {
            $name = (string) $name;
            // 对外主键 `id` **不可被同名字段覆盖**：form 菜单自动带一个 `field=id` 的「编号」字段
            // （type22 主键轨），而值表里并没有 `id` 这一行值 —— 若让它参与赋值，
            // 透视行的 id 会变成空串（列表/行内按钮/编辑页拿到的 id 全空，靠引擎忽略 id 才侥幸能用）。
            if ($name === 'id') {
                continue;
            }
            $row[$name] = array_key_exists($name, $values)
                ? (string) $values[$name]
                : (string) ($meta['default_value'] ?? '');
        }

        return $row;
    }
}
