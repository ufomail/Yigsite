<?php

namespace base;

use think\facade\Db;

/**
 * 业务联动解释器（平台层，2026-11-16）
 *
 * 作用：把「单据 → 库存/积分/余额」的副作用与约束从硬编码搬成数据行（`cd_flow_rule` +
 * `cd_flow_guard`），由本服务解释执行。**不替代**业务服务：业务服务负责"什么时候触发"，
 * 本服务负责"触发之后按规则做什么"。
 *
 * 一条规则的执行链：
 *   ① 取规则（`source_table` + `trigger_action` 匹配、`status=1`，按 `sortid` 升序）
 *   ② 幂等：`idem_key` 命中 `cd_flow_run` 里 status=ok/skip 的记录 → 直接跳过
 *   ③ 守卫：`cd_flow_guard` 逐条校验，任一不过 → 记 fail 并返回业务错误（调用方回滚）
 *   ④ 生效：按 `effect(add|sub|set)` + `qty_expr` 算出增量，写 `target_table`
 *   ⑤ 留痕：`cd_flow_run` 记一条 ok/skip/fail
 *
 * 安全边界（刻意做窄）：
 *   · `qty_expr` 只允许「列名 / 数字」+ `*` 与 `+ -`，禁函数、禁跨表；
 *   · 目标表只允许"按键更新单行数值列"，不做删除、不写非数值列；
 *   · `dryRun=true` 只算不写（不写目标表、不写执行账），用来给配置页做"预演"。
 *
 * 作者：guangtui
 */
class FlowService
{
    /**
     * 按触发点取规则
     *
     * @param string $sourceTable  触发表（明细或主表名，不带 cd_ 前缀）
     * @param string $triggerAction 触发动作名（空=保存即触发，也能匹配到 trigger_action 为空的规则）
     * @return array<int,array<string,mixed>>
     */
    public static function rulesFor(string $sourceTable, string $triggerAction = ''): array
    {
        $query = Db::name('flow_rule')
            ->where('source_table', $sourceTable)
            ->where('status', 1)
            ->whereNull('delete_time');
        if ($triggerAction === '') {
            $query->where(function ($q) {
                $q->where('trigger_action', '')->whereOr('trigger_action', null);
            });
        } else {
            $query->where(function ($q) use ($triggerAction) {
                $q->where('trigger_action', $triggerAction)->whereOr('trigger_action', '')->whereOr('trigger_action', null);
            });
        }
        return $query->order('sortid asc')->select()->toArray();
    }

    /**
     * 取规则下的启用守卫
     */
    public static function guardsOf(string $ruleId): array
    {
        return Db::name('flow_guard')
            ->where('rule_id', $ruleId)
            ->where('status', 1)
            ->whereNull('delete_time')
            ->order('sortid asc')
            ->select()
            ->toArray();
    }

    /**
     * 执行某个触发点上的全部规则
     *
     * @param string $sourceTable   触发表
     * @param string $triggerAction 触发动作（空=保存触发）
     * @param array  $rows          逐行数据（line 粒度）或单行（header 粒度）
     * @param array  $context       主表上下文（如 store_id、code），解析 target_key 用
     * @param bool   $dryRun        只算不写
     * @return array{ok:bool,msg:string,plan:array,ran:array}
     */
    public static function run(string $sourceTable, string $triggerAction, array $rows, array $context = [], bool $dryRun = false): array
    {
        $rules = self::rulesFor($sourceTable, $triggerAction);
        if (!$rules) {
            return ['ok' => true, 'msg' => '没有匹配的联动规则', 'plan' => [], 'ran' => []];
        }
        $plan = [];
        $ran  = [];
        foreach ($rules as $rule) {
            $ruleCode = (string) $rule['code'];
            $idem     = self::idemValue((string) ($rule['idem_key'] ?? ''), $context, $rows);
            // ② 幂等
            if ($idem !== '' && self::alreadyRan($ruleCode, $idem)) {
                $ran[] = ['rule' => $ruleCode, 'status' => 'skip', 'msg' => '幂等键已执行过'];
                continue;
            }
            // ③ 守卫
            $guard = self::checkGuards($rule, $rows, $context);
            if (!$guard['ok']) {
                $ran[] = ['rule' => $ruleCode, 'status' => 'fail', 'msg' => $guard['msg']];
                if (!$dryRun) {
                    self::logRun($ruleCode, $idem, $sourceTable, (string) ($context['__pk'] ?? ''), 'fail', $guard['msg']);
                }
                return ['ok' => false, 'msg' => $guard['msg'], 'plan' => $plan, 'ran' => $ran];
            }
            // ④ 逐行算增量
            foreach ($rows as $row) {
                $delta = self::evalExpr((string) ($rule['qty_expr'] ?? '0'), $row + $context);
                if ($delta === null) {
                    $ran[] = ['rule' => $ruleCode, 'status' => 'fail', 'msg' => '数量表达式算不出来（缺列或含非法标记）'];
                    return ['ok' => false, 'msg' => '数量表达式算不出来', 'plan' => $plan, 'ran' => $ran];
                }
                $keys = self::resolveKeys((string) ($rule['target_key'] ?? ''), $row, $context);
                if ($keys === null) {
                    $ran[] = ['rule' => $ruleCode, 'status' => 'fail', 'msg' => '目标键解析不出（缺 store_id/book_id 之类）'];
                    return ['ok' => false, 'msg' => '目标键解析不出', 'plan' => $plan, 'ran' => $ran];
                }
                $effect = (string) ($rule['effect'] ?? 'add');
                $plan[] = [
                    'rule'   => $ruleCode,
                    'table'  => (string) $rule['target_table'],
                    'keys'   => $keys,
                    'effect' => $effect,
                    'delta'  => $delta,
                ];
                if (!$dryRun) {
                    self::applyEffect($rule, (string) $rule['target_table'], $keys, $effect, $delta, [
                        'ref_no' => (string) ($context['code'] ?? ''),
                        'op_uid' => (string) ($context['op_uid'] ?? ''),
                    ]);
                }
            }
            if (!$dryRun) {
                self::logRun($ruleCode, $idem, $sourceTable, (string) ($context['__pk'] ?? ''), 'ok', '');
            }
            $ran[] = ['rule' => $ruleCode, 'status' => 'ok', 'msg' => '已执行 ' . count($rows) . ' 行'];
        }
        return ['ok' => true, 'msg' => '联动执行完成', 'plan' => $plan, 'ran' => $ran];
    }

    /**
     * 双跑比对：规则只预演，把「规则算出的增量」与「业务服务实际写入的增量」对齐比较
     *
     * 为什么需要：规则层刚上，不能让业务直接切换（库存是钱）。
     * 先让两边同时算，差异写日志 `flow.diff`，连续无差异再切 `flow.mode=apply`。
     *
     * @param string $sourceTable   触发表
     * @param string $triggerAction 触发动作
     * @param array  $rows          明细行
     * @param array  $context       主表上下文
     * @param array  $actual        实际写入：每项 ['table'=>, 'keys'=>[k=>v], 'delta'=>浮点]
     * @return bool                 是否一致
     */
    public static function compare(string $sourceTable, string $triggerAction, array $rows, array $context, array $actual): bool
    {
        $mode = (string) config('flow.mode', 'compare');
        if ($mode === 'off') {
            return true;
        }
        $dry = self::run($sourceTable, $triggerAction, $rows, $context, true);
        if (!$dry['ok']) {
            \think\facade\Log::warning('[flow.diff] 规则预演失败：' . $dry['msg'] . ' / ' . json_encode($dry['ran'], JSON_UNESCAPED_UNICODE));
            return false;
        }
        // 归约成 "table|k=v,k=v|delta" 的签名集合，顺序无关
        // 归约签名：计划项按 effect 折算成**带符号**增量，才能与实际写入（已带符号）对齐
        $sig = static function (array $items): array {
            $out = [];
            foreach ($items as $it) {
                $keys = $it['keys'] ?? [];
                ksort($keys);
                $pairs = [];
                foreach ($keys as $k => $v) {
                    $pairs[] = $k . '=' . $v;
                }
                $delta = (float) ($it['delta'] ?? 0);
                if (isset($it['effect'])) {
                    $delta = ($it['effect'] === 'sub') ? -$delta : $delta;
                }
                $out[] = ($it['table'] ?? '') . '|' . implode(',', $pairs) . '|' . round($delta, 4);
            }
            sort($out);
            return $out;
        };
        $planned = $sig($dry['plan']);
        $done    = $sig($actual);
        if ($planned === $done) {
            return true;
        }
        \think\facade\Log::warning('[flow.diff] 规则与实际不一致 ' . json_encode([
            'source'  => $sourceTable,
            'trigger' => $triggerAction,
            'planned' => $planned,
            'actual'  => $done,
        ], JSON_UNESCAPED_UNICODE));
        return false;
    }
    /** 守卫校验：任一条不过即返回 */
    private static function checkGuards(array $rule, array $rows, array $context): array
    {
        foreach (self::guardsOf((string) $rule['id']) as $g) {
            $type  = (string) $g['guard_type'];
            $field = (string) ($g['field'] ?? '');
            $msg   = (string) ($g['message'] ?? '校验不通过');
            if ($type === 'state_in') {
                $allowed = array_filter(array_map('trim', explode(',', (string) ($g['guard_value'] ?? ''))));
                $state   = (string) ($context[$field] ?? '');
                if ($allowed && !in_array($state, $allowed, true)) {
                    return ['ok' => false, 'msg' => $msg];
                }
                continue;
            }
            if ($type === 'unique_pending') {
                $table = (string) ($rule['target_table'] ?? '');
                if ($table !== '' && !empty($context['__pk'])) {
                    $n = Db::name($table)->where($field, $context['__pk'])->whereNull('delete_time')->count();
                    if ($n > 0) {
                        return ['ok' => false, 'msg' => $msg];
                    }
                }
                continue;
            }
            // not_negative / lte_field：逐行判断
            foreach ($rows as $row) {
                $value = (float) ($row[$field] ?? 0);
                if ($type === 'not_negative' && $value < 0) {
                    return ['ok' => false, 'msg' => $msg];
                }
                if ($type === 'lte_field') {
                    $compare = (float) ($row[(string) ($g['compare_field'] ?? '')] ?? 0);
                    if ($value > $compare) {
                        return ['ok' => false, 'msg' => $msg];
                    }
                }
            }
        }
        return ['ok' => true, 'msg' => ''];
    }

    /**
     * 写目标表：按主键/键组更新数值列；配了 `log_table` 时同时写一条流水
     *
     * 为什么要写流水：库存是"物化账 + 流水账"两层，只改物化不动流水 → 账实分叉
     * （本项目真实踩过：73 条库存行里 68 条与流水累计不一致）。
     * 流水行的形态由目标表的真实列决定（用 information_schema 取交集），
     * 所以本方法对所有"带 before_qty/after_qty 的台账表"都成立，不只是书店。
     *
     * @param array       $rule   规则行（取 log_table / log_type / code）
     * @param string      $table  目标表
     * @param array       $keys   目标行键组
     * @param string      $effect add|sub|set
     * @param float       $delta  增量（无符号）
     * @param array       $extra  额外上下文（ref_no、op_uid 等）
     */
    private static function applyEffect(array $rule, string $table, array $keys, string $effect, float $delta, array $extra = []): void
    {
        if ($table === '') {
            return;
        }
        $column = 'qty';
        $query  = Db::name($table)->whereNull('delete_time');
        foreach ($keys as $k => $v) {
            $query->where($k, $v);
        }
        $exists = $query->find();
        if (!$exists) {
            return;   // 目标行不存在：不擅自建行（建行属业务初始化，不由规则负责）
        }
        $before = (float) ($exists[$column] ?? 0);
        $signed = $effect === 'sub' ? -$delta : $delta;
        $after  = $effect === 'set' ? $delta : $before + $signed;
        Db::name($table)->where('id', $exists['id'])->update([
            $column      => $after,
            'update_time' => time(),
        ]);
        // 流水（可选）：只写目标表真实存在的列，缺列自动跳过
        $logTable = (string) ($rule['log_table'] ?? '');
        if ($logTable === '') {
            return;
        }
        $row = array_merge($keys, [
            'type'       => (int) ($rule['log_type'] ?? 0),
            'qty'        => $signed,
            'before_qty' => $before,
            'after_qty'  => $after,
            'ref_no'     => (string) ($extra['ref_no'] ?? ''),
            'op_uid'     => (string) ($extra['op_uid'] ?? ''),
            'remark'     => (string) ($rule['name'] ?? $rule['code'] ?? ''),
            'create_time' => time(),
            'update_time' => time(),
        ]);
        // 流水表名是**逻辑名**（不带前缀），物理表要补前缀，否则 SHOW COLUMNS 会抛异常、
        // 列集合为空 → 整条流水被静默跳过（本轮实测踩到）
        $prefix = (string) \base\DataSource::prefix((string) config('database.default'));
        $full   = str_starts_with($logTable, $prefix) ? $logTable : $prefix . $logTable;
        $cols   = self::columnsOf($full);
        $data   = [];
        foreach ($row as $k => $v) {
            if (isset($cols[$k])) {
                $data[$k] = $v;
            }
        }
        if ($data !== []) {
            \base\PkGen::insert($logTable, $data);
        }
    }

    /** 目标表真实列（带缓存，用于筛选流水行字段） */
    private static function columnsOf(string $table): array
    {
        static $cache = [];
        if (isset($cache[$table])) {
            return $cache[$table];
        }
        $cols = [];
        try {
            foreach (Db::query('SHOW COLUMNS FROM ' . $table) as $c) {
                $cols[$c['Field']] = true;
            }
        } catch (\Throwable $e) {
            $cols = [];
        }
        return $cache[$table] = $cols;
    }


    /** 幂等键取值：支持 {列名} 占位 */
    private static function idemValue(string $tpl, array $context, array $rows): string
    {
        if ($tpl === '') {
            return '';
        }
        $row = $rows[0] ?? [];
        return (string) preg_replace_callback('/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/', function ($m) use ($row, $context) {
            return (string) ($context[$m[1]] ?? $row[$m[1]] ?? '');
        }, $tpl);
    }

    /** 是否已执行过（幂等） */
    private static function alreadyRan(string $ruleCode, string $idem): bool
    {
        return Db::name('flow_run')
            ->where('rule_code', $ruleCode)
            ->where('idem_key', $idem)
            ->whereIn('run_status', ['ok', 'skip'])
            ->whereNull('delete_time')
            ->count() > 0;
    }

    /** 写执行账 */
    private static function logRun(string $ruleCode, string $idem, string $sourceTable, string $pk, string $status, string $err): void
    {
        // PkGen::insert 会按表的主键类型（ulid/int）补主键再插入，比手写 ULID 稳
        \base\PkGen::insert('flow_run', [
            'rule_code'    => $ruleCode,
            'idem_key'     => $idem,
            'source_table' => $sourceTable,
            'source_pk'    => $pk,
            'run_status'   => $status,
            'err_msg'      => $err,
            'run_time'     => time(),
            'create_time'  => time(),
            'update_time'  => time(),
        ]);
    }

    /** 解析目标键：逗号分隔的列名，逐列从行/上下文取值 */
    private static function resolveKeys(string $spec, array $row, array $context): ?array
    {
        $spec = trim($spec);
        if ($spec === '') {
            return null;
        }
        $keys = [];
        foreach (explode(',', $spec) as $col) {
            $col = trim($col);
            if ($col === '') {
                continue;
            }
            $v = $row[$col] ?? $context[$col] ?? null;
            if ($v === null || $v === '') {
                return null;
            }
            $keys[$col] = $v;
        }
        return $keys ?: null;
    }

    /** 极简表达式：列名/数字，`*` 连乘，`+ -` 加减，允许一元负号 */
    private static function evalExpr(string $expr, array $row): ?float
    {
        $expr = str_replace(' ', '', $expr);
        if ($expr === '') {
            return null;
        }
        $parts = preg_split('/([+\-])/', $expr, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $total = 0.0;
        $sign  = 1;
        $seen  = false;
        foreach ($parts as $part) {
            if ($part === '+' || $part === '-') {
                $sign = $part === '-' ? -1 : 1;
                continue;
            }
            if ($part === '') {
                continue;
            }
            $product = 1.0;
            foreach (explode('*', $part) as $token) {
                if ($token === '') {
                    return null;
                }
                if (is_numeric($token)) {
                    $product *= (float) $token;
                    continue;
                }
                if (!preg_match('/^[a-z_][a-z0-9_]*$/i', $token)) {
                    return null;
                }
                if (!array_key_exists($token, $row) || $row[$token] === '' || $row[$token] === null) {
                    return null;
                }
                $product *= (float) $row[$token];
            }
            $total += $sign * $product;
            $seen = true;
        }
        return $seen ? $total : null;
    }
}
