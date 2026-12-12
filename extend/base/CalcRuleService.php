<?php

namespace base;

use think\facade\Db;
use think\facade\Log;

/**
 * 计算规则服务（平台层，2026-11-16 从 app/bookstore 上提）
 *
 * 解决的是"派生值三处各写一套"的老问题：行内小计在前端、主单金额在服务层、模板里还有一份。
 * 本服务让**公式成为元数据**，前端预览与服务端权威值读同一份配置：
 *
 *   行内派生（scope=row）：目标字段的 `cd_field.config` 写
 *       {"row_total":"price*qty*discount"}          // 省略目标列 ⇒ 默认 subtotal
 *       {"row_total":"subtotal=price*qty*discount"} // 也可以写全
 *
 *   单据汇总（scope=doc）：主单目标字段的 `cd_field.config` 写
 *       {"doc_rule":{"sum":"subtotal"}}                        // Σ明细列
 *       {"doc_rule":{"count":"book_id"}}                       // 计数
 *       {"doc_rule":{"expr":"total_amount-discount_amount","min":0}} // 表达式（可引用前面算出的列）
 *
 * 空单/缺依赖的处理：**跳过不写 0**——宁可不算，也不要写一个假 0 让账目失真。
 *
 * 调用方式（任何应用都可用，不依赖具体业务表）：
 *   $row  = \base\CalcRuleService::applyRow('your_item_table', $row);
 *   $docs = \base\CalcRuleService::applyDoc('your_main_table', $lines, ['discount_amount' => 10]);
 *
 * 表达式约束：只允许「列名 / 数字」+ `*` 与 `+ -`；禁函数调用、禁跨表；先乘后加减。
 *
 * 作者：guangtui
 */
class CalcRuleService
{
    /** 源码级缓存：同一请求内同一张表只查一次元数据 */
    private static array $rowCache = [];
    private static array $docCache = [];

    /**
     * 行内公式（元数据优先；表上没配返回空串）
     */
    public static function rowSpec(string $table): string
    {
        if (array_key_exists($table, self::$rowCache)) {
            return self::$rowCache[$table];
        }
        $spec = self::configFragment($table, 'row_total');
        self::$rowCache[$table] = $spec;
        return $spec;
    }

    /**
     * 按行内规则补算派生字段（服务端权威值）
     *
     * @param string $table 明细表名（不带 cd_ 前缀）
     * @param array  $row   明细行
     * @return array 补算后的行（不修改入参；无规则/缺依赖时原样返回）
     */
    public static function applyRow(string $table, array $row): array
    {
        $spec = self::rowSpec($table);
        if ($spec === '') {
            return $row;
        }
        $parts  = explode('=', $spec, 2);
        $target = count($parts) === 2 ? trim($parts[0]) : 'subtotal';
        $expr   = count($parts) === 2 ? trim($parts[1]) : trim($spec);
        $value  = self::evalExpr($expr, $row);
        if ($value === null) {
            return $row;   // 依赖缺失：跳过，不写 0
        }
        $row[$target] = round($value, 2);
        return $row;
    }

    /**
     * 单据汇总规则（表名 => 目标列 => 规则）
     */
    public static function docRules(string $table): array
    {
        if (array_key_exists($table, self::$docCache)) {
            return self::$docCache[$table];
        }
        $rules = [];
        $rows = self::fieldsOfTable($table, 'doc_rule');
        foreach ($rows as $r) {
            $cfg = json_decode((string) ($r['config'] ?? ''), true);
            if (!is_array($cfg) || empty($cfg['doc_rule']) || !is_array($cfg['doc_rule'])) {
                continue;
            }
            $rule = $cfg['doc_rule'];
            if (empty($rule['type'])) {
                // 简写归一：{"sum":"subtotal"} / {"count":"book_id"} / {"expr":"a-b","min":0}
                if (isset($rule['sum'])) {
                    $rule = ['type' => 'sum', 'from' => (string) $rule['sum'], 'round' => 2];
                } elseif (isset($rule['count'])) {
                    $rule = ['type' => 'count', 'from' => (string) $rule['count']];
                } elseif (isset($rule['expr'])) {
                    $rule = ['type' => 'expr', 'expr' => (string) $rule['expr'], 'round' => 2, 'min' => $rule['min'] ?? null];
                } else {
                    continue;
                }
            }
            $rules[(string) $r['field']] = $rule;
        }
        self::$docCache[$table] = $rules;
        return $rules;
    }

    /**
     * 按单据汇总规则算出主单字段（只算不写库，由调用方决定落库）
     *
     * @param string $table 主表名
     * @param array  $lines 明细行数组（已过滤掉空行）
     * @param array  $doc   主单当前值（供 expr 规则引用，如 discount_amount）
     * @return array 目标列 => 值
     */
    public static function applyDoc(string $table, array $lines, array $doc = []): array
    {
        $out = [];
        $ctx = $doc;   // 结果逐条并进上下文：后面的规则可引用前面算出的列
        foreach (self::docRules($table) as $target => $rule) {
            $type = (string) ($rule['type'] ?? '');
            if ($type === 'count') {
                $field = (string) ($rule['from'] ?? 'book_id');
                $n = 0;
                foreach ($lines as $line) {
                    if ((int) ($line[$field] ?? 0) > 0) {
                        $n++;
                    }
                }
                $out[$target] = $n;
                $ctx[$target] = $n;
                continue;
            }
            if ($type === 'sum') {
                $from = (string) ($rule['from'] ?? '');
                $sum = 0.0;
                foreach ($lines as $line) {
                    $sum += (float) ($line[$from] ?? 0);
                }
                $v = round($sum, (int) ($rule['round'] ?? 2));
                $out[$target] = $v;
                $ctx[$target] = $v;
                continue;
            }
            if ($type === 'expr') {
                $v = self::evalExpr((string) ($rule['expr'] ?? ''), $ctx);
                if ($v === null) {
                    continue;
                }
                if (isset($rule['min']) && $rule['min'] !== null) {
                    $v = max((float) $rule['min'], $v);
                }
                $v = round($v, (int) ($rule['round'] ?? 2));
                $out[$target] = $v;
                $ctx[$target] = $v;
            }
        }
        return $out;
    }

    /**
     * 前后端差异记录：表单提交值与服务端重算值不一致时留痕
     *
     * @param string $table    主表
     * @param mixed  $pk       主键
     * @param array  $posted   前端提交的汇总值
     * @param array  $computed 服务端重算值
     */
    public static function logDiff(string $table, $pk, array $posted, array $computed): void
    {
        $diff = [];
        foreach ($computed as $field => $value) {
            if (!array_key_exists($field, $posted)) {
                continue;
            }
            if (abs((float) $posted[$field] - (float) $value) > 0.001) {
                $diff[$field] = ['posted' => $posted[$field], 'computed' => $value];
            }
        }
        if (!$diff) {
            return;
        }
        Log::info('[calc.diff] ' . json_encode([
            'table' => $table,
            'pk'    => $pk,
            'diff'  => $diff,
        ], JSON_UNESCAPED_UNICODE));
    }

    /**
     * 取某表某字段上 config 里的某个片段（json 的键）
     */
    private static function configFragment(string $table, string $key): string
    {
        foreach (self::fieldsOfTable($table, $key) as $r) {
            $cfg = json_decode((string) ($r['config'] ?? ''), true);
            if (is_array($cfg) && !empty($cfg[$key]) && is_string($cfg[$key])) {
                return trim($cfg[$key]);
            }
        }
        return '';
    }

    /**
     * 某张物理表（经菜单关联）上带指定 config 片段的字段行
     *
     * @return array<int,array{field:string,config:string}>
     */
    private static function fieldsOfTable(string $table, string $key): array
    {
        return Db::name('field')->alias('f')
            ->join('menu m', 'm.menu_id = f.menu_id')
            ->join('table t', 't.id = m.table_id')
            ->where('t.table_name', $table)
            ->whereNull('f.delete_time')
            ->whereLike('f.config', '%' . $key . '%')
            ->field('f.field,f.config')
            ->select()
            ->toArray();
    }

    /**
     * 极简表达式求值：列名 / 数字，支持 `*` 与 `+ -`（先乘后加减）
     *
     * @return float|null 依赖缺失或含非法 token 时返回 null
     */
    private static function evalExpr(string $expr, array $row): ?float
    {
        $expr = str_replace(' ', '', $expr);
        if ($expr === '') {
            return null;
        }
        $parts = preg_split('/([+\-])/', $expr, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $total = 0.0;
        $sign = 1;
        $seen = false;
        foreach ($parts as $part) {
            if ($part === '+' || $part === '-') {
                $sign = $part === '-' ? -1 : 1;
                continue;
            }
            if ($part === '') {
                continue;
            }
            $term = self::evalProduct($part, $row);
            if ($term === null) {
                return null;
            }
            $total += $sign * $term;
            $seen = true;
        }
        return $seen ? $total : null;
    }

    /** 单个乘积项求值（只允许列名 / 数字） */
    private static function evalProduct(string $term, array $row): ?float
    {
        $result = 1.0;
        foreach (explode('*', $term) as $token) {
            if ($token === '') {
                return null;
            }
            if (is_numeric($token)) {
                $result *= (float) $token;
                continue;
            }
            if (!preg_match('/^[a-z_][a-z0-9_]*$/i', $token)) {
                return null;   // 非法 token（函数调用等一律拒绝）
            }
            if (!array_key_exists($token, $row) || $row[$token] === '' || $row[$token] === null) {
                return null;   // 依赖缺失
            }
            $result *= (float) $row[$token];
        }
        return $result;
    }
}
