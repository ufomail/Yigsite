<?php

namespace base\sync;

use base\interop\Interop;
use base\job\JobService;
use data\model\SyncObject;

/**
 * 外部集成编排层门面（**业务代码与生成产物只认这个类**）
 *
 * 三件事各归其位：
 *   - 生成产物（控制器骨架的保存/删除钩子）→ {@see Sync::changed()}：**按本地表找契约 → 入队**，
 *     未挂契约时**静默返回**（这是"未挂契约的菜单产物零改动"的保证）；
 *   - CLI / 计划任务 → {@see Sync::pull()} / {@see Sync::push()} / {@see Sync::delete()}：同步执行；
 *   - 运维 → {@see Sync::doctor()} / {@see Sync::discover()}：自检与"扫字段出契约骨架"。
 *
 * ⚠ 调用约定的红线：`changed()` **绝不抛异常**（同步是旁路，不能把业务保存搞挂）；
 * 而 `pull/push/delete` **该抛就抛**（调用方是 CLI/队列，需要明确的失败信号）。
 *
 * @author guangtui
 */
final class Sync
{
    /** 任务类型（与 config/job.php 的 handlers 键一致） */
    public const JOB_PULL   = 'sync.pull';
    public const JOB_PUSH   = 'sync.push';
    public const JOB_DELETE = 'sync.delete';

    /** 按契约 code / id 装载契约（含保存期校验） */
    public static function contract(string $codeOrId): Contract
    {
        return Contract::load($codeOrId);
    }

    /** 建一个执行器（同一契约多次调用请复用同一实例） */
    public static function executor(string $codeOrId): Executor
    {
        return new Executor(self::contract($codeOrId));
    }

    // ── 同步执行（CLI / 队列 / 测试用）────────────────────────────────────────

    public static function pull(string $codeOrId, array $opt = []): array
    {
        return self::executor($codeOrId)->pull($opt);
    }

    public static function push(string $codeOrId, string $localPk, array $opt = []): array
    {
        return self::executor($codeOrId)->push($localPk, $opt);
    }

    public static function delete(string $codeOrId, string $localPk, array $opt = []): array
    {
        return self::executor($codeOrId)->delete($localPk, $opt);
    }

    // ── 生成产物调用点（保存 / 删除钩子）──────────────────────────────────────

    /**
     * 本地记录发生变更 → 按契约入队推送（**失败只记日志，不抛**）
     *
     * 生成器在控制器的保存/删除钩子里注入一行：
     *   `\base\sync\Sync::changed('<本地表>', <主键值>, 'save'|'delete');`
     *
     * @param string $localTable 本地物理表名（带库前缀，如 cd_kingdee_customer）
     * @param string $localPk    本地主键值
     * @param string $event      save=新增/修改；delete=删除
     * @return array{queued:array,skipped:string} queued=已入队的 [契约code => 任务id]，skipped=未入队原因
     */
    public static function changed(string $localTable, string $localPk, string $event = 'save'): array
    {
        $out = ['queued' => [], 'skipped' => ''];
        try {
            $logical = self::normalizeTable($localTable);
            $action  = $event === 'delete' ? Executor::ACT_DELETE : Executor::ACT_PUSH;

            foreach (self::contractsForTable($logical, $event) as $row) {
                $code = (string) $row['code'];
                try {
                    if ($action === Executor::ACT_DELETE && !self::truthy($row['trigger_on_delete'] ?? 0)) {
                        $out['skipped'] = '契约未开启删除同步';

                        continue;
                    }
                    if ($action === Executor::ACT_PUSH && !self::truthy($row['trigger_on_save'] ?? 0)) {
                        $out['skipped'] = '契约未开启保存同步';

                        continue;
                    }
                    if ((int) ($row['direction'] ?? Contract::DIR_PULL) === Contract::DIR_PULL) {
                        $out['skipped'] = '契约方向为仅拉取';

                        continue;
                    }

                    $r = self::enqueue($action, $code, $localPk);
                    $out['queued'][$code] = $r['id'];
                } catch (\Throwable $e) {
                    // 单个契约出问题不影响其它契约，更不能影响业务保存
                    \think\facade\Log::error('[sync] 入队失败：' . $e->getMessage());
                    $out['skipped'] = $e->getMessage();
                }
            }

            return $out;
        } catch (\Throwable $e) {
            \think\facade\Log::error('[sync] changed() 异常：' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());

            return $out;
        }
    }

    /**
     * 入队一条同步任务（幂等键 = 契约+动作+主键+**载荷指纹**）
     *
     * 载荷指纹进幂等键的用意：同一条记录**内容没变**时重复保存 ⇒ 命中原任务（不重复推）；
     * 内容变了 ⇒ 新键、新任务（不会被"还没跑完的旧任务"吞掉）。
     */
    public static function enqueue(string $action, string $codeOrId, string $localPk, array $opt = []): array
    {
        $c    = self::contract($codeOrId);
        $type = $action === Executor::ACT_DELETE ? self::JOB_DELETE : self::JOB_PUSH;

        $digest = '';
        if ($action === Executor::ACT_PUSH) {
            $local = Executor::findLocal($c, $localPk);
            $digest = $local === null ? 'missing' : Ledger::digest($local);
        }

        $key = 'sync:' . $action . ':' . $c->code() . ':' . $localPk . ':' . $digest;

        return JobService::submit($type, ['code' => $c->code(), 'pk' => $localPk], array_merge([
            'name'           => ($action === Executor::ACT_DELETE ? '同步删除 ' : '同步推送 ') . $c->name() . ' #' . $localPk,
            'idempotent_key' => $key,
            'max_retry'      => $c->unsafeRetry() ? 3 : 1,   // ★ 非幂等动作最多"再来一次"都不给：1 = 不做自动重试
            'source'         => 'sync',
        ], $opt));
    }

    /** 按本地表查启用中的契约（拉取方向也用得上：定时任务按表找契约） */
    public static function contractsForTable(string $localTable, string $event = ''): array
    {
        $q = SyncObject::where('local_table', self::normalizeTable($localTable))->where('status', 1);
        if ($event === 'delete') {
            $q->where('trigger_on_delete', 1);
        } elseif ($event === 'save') {
            $q->where('trigger_on_save', 1);
        }

        return $q->order('sortid asc,id asc')->select()->toArray();
    }

    /**
     * 按**本地表**触发拉取（生成产物的 type27「集成同步」拉取方向按钮走这里）
     *
     * 生成器只知道"这是哪张表"，不知道契约 code —— 故按表查全部启用中的可拉取契约，逐个跑一轮。
     *
     * @return array{ran:array,skipped:string} ran=[契约code => 统计]；skipped=未跑原因
     */
    public static function pullByTable(string $localTable, array $opt = []): array
    {
        $out = ['ran' => [], 'skipped' => ''];
        $rows = self::contractsForTable($localTable);
        if ($rows === []) {
            $out['skipped'] = '该表未挂同步契约';

            return $out;
        }

        foreach ($rows as $row) {
            if ((int) ($row['direction'] ?? Contract::DIR_PULL) === Contract::DIR_PUSH) {
                $out['skipped'] = '契约方向为仅推送';

                continue;
            }
            $out['ran'][(string) $row['code']] = self::pull((string) $row['code'], $opt);
        }

        return $out;
    }

    // ── 运维：自检 / 扫字段 ───────────────────────────────────────────────────

    /**
     * 契约自检（doctor）：逐条给出"能不能跑、缺什么"
     *
     * @return array{ok:bool,items:array}
     */
    public static function doctor(): array
    {
        $items = [];
        $ok    = true;

        foreach (SyncObject::order('sortid asc,id asc')->select()->toArray() as $row) {
            $code  = (string) $row['code'];
            $entry = ['code' => $code, 'name' => (string) $row['name'], 'status' => (int) $row['status'], 'problems' => []];

            // ① 契约自身校验
            try {
                Contract::fromRow($row)->validate();
            } catch (SyncException $e) {
                $entry['problems'][] = $e->getMessage();
            }

            // ② 接口 code 是否真在对接中心
            foreach (['api_list' => '列表', 'api_detail' => '详情', 'api_save' => '保存', 'api_delete' => '删除'] as $k => $label) {
                $apiCode = trim((string) ($row[$k] ?? ''));
                if ($apiCode === '') {
                    continue;
                }
                $exists = \data\model\InteropApi::where('code', $apiCode)->find();
                if ($exists === null) {
                    $entry['problems'][] = "{$label}接口「{$apiCode}」在对接中心不存在";
                }
            }

            // ③ 本地模型/表是否存在
            $model = trim((string) ($row['local_model'] ?? ''));
            if ($model !== '' && !class_exists($model)) {
                $entry['problems'][] = "本地模型类不存在：{$model}";
            }

            // ④ 对照表行数（观测用，不算问题）
            $entry['map_rows'] = KeyMap::count((string) $row['id']);
            $entry['fields']   = count(Contract::fromRow($row)->fields());
            if ($entry['problems'] !== []) {
                $ok = false;
            }
            $items[] = $entry;
        }

        return ['ok' => $ok, 'items' => $items];
    }

    /**
     * 扫字段出契约骨架（`discover`）：调一次列表接口，**递归收集字段路径**
     *
     * 这是"免手写契约"的关键一步（对齐 SAP EDMX / NetSuite metadata catalog / Airbyte discover）：
     * 把返回结构摊平成一维路径，人只要勾选、改名、填本地列即可。
     *
     * @param int $depth 递归深度（默认 3；再深的路径通常意味着该用子表增量）
     * @return array{api:string,rows:int,fields:array}
     */
    public static function discover(string $apiCode, int $depth = 3): array
    {
        $resp = Interop::api($apiCode)->call(['page' => 1, 'page_size' => 1]);
        $rows = FieldMap::pick(is_array($resp) ? $resp : [], 'data.rows');

        if (!is_array($rows) || $rows === []) {
            // 详情类接口（无 rows）→ 直接拿 data 当一条
            $rows = [FieldMap::pick(is_array($resp) ? $resp : [], 'data') ?? []];
        }

        $sample = is_array($rows) ? (array) reset($rows) : [];
        $fields = [];
        self::flatten($sample, '', $fields, $depth);

        return ['api' => $apiCode, 'rows' => count($rows), 'fields' => $fields];
    }

    /** 把一行样本摊平成 `路径 => 值类型` 列表 */
    private static function flatten(array $row, string $prefix, array &$out, int $depth): void
    {
        foreach ($row as $k => $v) {
            $path = $prefix === '' ? (string) $k : $prefix . '.' . $k;
            if (is_array($v)) {
                if ($depth > 0 && $v !== [] && !array_is_list($v)) {
                    self::flatten($v, $path, $out, $depth - 1);
                } else {
                    $out[$path] = 'list';
                }
                continue;
            }
            $out[$path] = $v === null ? 'null' : gettype($v);
        }
    }

    // ── 小工具 ────────────────────────────────────────────────────────────────

    /** 物理表名 → 逻辑表名（去掉库前缀，使契约里的 local_table 与生成产物传参口径一致） */
    public static function normalizeTable(string $table): string
    {
        $table  = trim($table);
        // 前缀走 DataSource：连接名非法时它会抛异常，避免 `null . 表名` 静默丢前缀（守卫要求）
        $prefix = \base\DataSource::prefix((string) config('database.default'));
        if ($prefix !== '' && str_starts_with($table, $prefix)) {
            return substr($table, strlen($prefix));
        }

        return $table;
    }

    private static function truthy($v): bool
    {
        return (int) $v === 1;
    }
}
