<?php
declare(strict_types=1);

namespace base;

use think\facade\Db;

/**
 * 业务编号生成（前缀 + 日期 + 4 位序号）
 *
 * 为什么独立成类而不是应用级函数：应用级 `app/{app_dir}/common.php` 里的函数只在
 * **HTTP 应用上下文**被加载，CLI 工具（如 `tools/funeral-e2e.php`）与后台任务里调服务层
 * 会拿到 `Call to undefined function`（2026-11-18 实测）。放 `extend/base` 走 autoload，
 * 任何上下文都能用。
 *
 * 规则：`{prefix}{Ymd}{0001}`，按当日最大号 +1；只认"前缀+日期+4 位数字"的规范串，
 * 手工填过的非常规单号不会把拼号带偏。
 *
 * ⚠ 取候选必须用 `Db::name`（**含软删行**）：`uq_*` 物理唯一索引不含 `delete_time`，
 *   软删行仍占槽 —— 只数活动行会生成一个"看起来空着"的号，落库直接 1062。
 */
class CodeGen
{
    /**
     * 生成下一个编号
     *
     * @param string $table  物理表名（如 fn_tomb）
     * @param string $column 编号列名（如 code）
     * @param string $prefix 前缀（如 MW）
     * @return string
     */
    public static function next(string $table, string $column, string $prefix): string
    {
        $full = $prefix . date('Ymd');
        $rows = Db::name($table)->where($column, 'like', $full . '%')
            ->order($column, 'desc')->column($column);

        $max = 0;
        foreach ((array) $rows as $no) {
            $no = (string) $no;
            if (strlen($no) === strlen($full) + 4 && ctype_digit(substr($no, strlen($full)))) {
                $max = max($max, (int) substr($no, strlen($full)));
            }
        }
        return $full . str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
    }
}
