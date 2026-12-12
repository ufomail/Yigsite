<?php
/**
 * 上报入库服务（API 应用动作类型 report / type33 的服务端实现）
 * ============================================================================
 * 背景（IDE-20261113-12 · P2，2026-11-14）：名片小程序的 `Visit::report` 这类埋点上报，
 * 每个应用都要重写“解析批量 → 字段白名单 → 去重 → 落库”。本类收口成一处，供生成动作
 * `type33 report` 复用：**只做同步小批量入库**（异步队列属后续能力，不在此伪装）。
 *
 * 契约：
 *   ingest(string $table, $payload, array $cfg) → ['received','inserted','skipped','failed']
 *   · $table 是**逻辑表名**（=`cd_table.table_name`，如 `visit_log`），模型类按 `data\model\{Studly}` 解析；
 *   · $payload 支持：单条关联数组 / 关联数组列表 / `{"events":[...]}`；
 *   · 字段白名单 = 上报键 ∩ 物理列；未知键静默丢弃（防脏列注入），空行跳过；
 *   · 去重：`cfg.dedupe_field` 指定的列，批内去重 + 与库中已存在值比对；
 *   · 时间列：`cfg.ts_field` 为空时自动填 `date('Y-m-d H:i:s')`；
 *   · 失败计数：逐条 create 失败计入 failed（不中断整批），错误写日志。
 *
 * 作者 guangtui
 */

namespace base;

use think\facade\Db;
use think\helper\Str;

final class ReportService
{
    /**
     * 批量入库
     *
     * @param string $table   逻辑表名（cd_table.table_name）
     * @param mixed  $payload 原始上报内容（数组或 JSON 字符串）
     * @param array{batch?:bool,dedupe_field?:string,ts_field?:string,max_batch?:int} $cfg
     * @return array{received:int,inserted:int,skipped:int,failed:int}
     */
    public static function ingest(string $table, $payload, array $cfg = []): array
    {
        $events = self::normalize($payload);
        if ($events === []) {
            throw new \InvalidArgumentException('上报内容为空');
        }

        $table = trim($table);
        if ($table === '' || preg_match('/^[A-Za-z0-9_]+$/', $table) !== 1) {
            throw new \InvalidArgumentException('未配置或非法的上报表（config.report_table）');
        }

        $max = max(1, min(1000, (int) ($cfg['max_batch'] ?? 200)));
        if (count($events) > $max) {
            throw new \InvalidArgumentException("单次上报条数超过上限（{$max}）");
        }

        $columns = self::columns($table);
        if ($columns === []) {
            throw new \InvalidArgumentException('上报表不存在或没有字段：' . $table);
        }

        $modelClass = '\\data\\model\\' . Str::studly($table);
        if (!class_exists($modelClass)) {
            throw new \InvalidArgumentException('上报表没有对应的数据层模型：' . ltrim($modelClass, '\\'));
        }

        $dedupe = trim((string) ($cfg['dedupe_field'] ?? ''));
        if ($dedupe !== '' && !in_array($dedupe, $columns, true)) {
            $dedupe = '';
        }
        $tsField = trim((string) ($cfg['ts_field'] ?? ''));
        if ($tsField !== '' && !in_array($tsField, $columns, true)) {
            $tsField = '';
        }

        $received = count($events);
        $skipped  = 0;
        $failed   = 0;
        $rows     = [];

        foreach ($events as $event) {
            if (!is_array($event) || $event === []) {
                $skipped++;
                continue;
            }
            $row = array_intersect_key($event, array_flip($columns));
            if ($row === []) {
                $skipped++;
                continue;
            }
            if ($tsField !== '' && empty($row[$tsField])) {
                $row[$tsField] = date('Y-m-d H:i:s');
            }
            $rows[] = $row;
        }

        // 去重：批内 + 库中已存在
        if ($dedupe !== '') {
            $seen    = [];
            $values  = [];
            $deduped = [];
            foreach ($rows as $row) {
                $v = $row[$dedupe] ?? null;
                if ($v !== null && $v !== '') {
                    $key = (string) $v;
                    if (isset($seen[$key])) {
                        $skipped++;
                        continue;   // 批内重复：直接丢行（同时保证 $rows 与 seen 一致）
                    }
                    $seen[$key] = true;
                    $values[]   = $v;
                }
                $deduped[] = $row;
            }
            $rows = $deduped;

            if ($values !== []) {
                $existing = $modelClass::whereIn($dedupe, $values)->column($dedupe);
                $existingMap = [];
                foreach ((array) $existing as $v) {
                    $existingMap[(string) $v] = true;
                }
                if ($existingMap !== []) {
                    $kept = [];
                    foreach ($rows as $row) {
                        $v = (string) ($row[$dedupe] ?? '');
                        if ($v !== '' && isset($existingMap[$v])) {
                            $skipped++;
                            continue;
                        }
                        $kept[] = $row;
                    }
                    $rows = $kept;
                }
            }
        }

        $inserted = 0;
        foreach ($rows as $row) {
            try {
                $modelClass::create($row);
                $inserted++;
            } catch (\Throwable $e) {
                $failed++;
                \think\facade\Log::warning('[report] 写入失败：' . $table . ' · ' . $e->getMessage());
            }
        }

        return ['received' => $received, 'inserted' => $inserted, 'skipped' => $skipped, 'failed' => $failed];
    }

    /** 上报内容归一为「事件数组的数组」 */
    private static function normalize($payload): array
    {
        if (is_string($payload)) {
            $decoded = json_decode($payload, true);
            $payload = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($payload)) {
            return [];
        }
        if (isset($payload['events']) && is_array($payload['events'])) {
            $payload = $payload['events'];
        } elseif ($payload !== [] && !array_is_list($payload)) {
            $payload = [$payload];
        }
        return array_values(array_filter($payload, 'is_array'));
    }

    /** 物理列清单（只读表结构，不做数据查询） */
    private static function columns(string $table): array
    {
        try {
            $fields = Db::name($table)->getFields();
        } catch (\Throwable $e) {
            return [];
        }
        if (!is_array($fields)) {
            return [];
        }
        // TP 不同版本返回「字段名列表」或「字段名=>类型」两种形态，统一取名字
        $names = array_is_list($fields) ? $fields : array_keys($fields);
        return array_values(array_filter(array_map('strval', $names), static fn($v) => $v !== ''));
    }
}
