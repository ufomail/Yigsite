<?php
namespace base;

/**
 * 行级数据范围在**原生 SQL 取数**场景下的下推口径 —— 单一事实源
 *
 * ## 为什么需要它
 *
 * 框架的行级权限助手 `data_scope_where($col, $app)`（`app/common.php`）有三个返回形态：
 *   · `null`                     —— 不限（超管 / 未登录 / 角色档 = 0「全部」/ 无角色）；
 *   · `[$col, '=', $uid]`        —— 「本人」档：**可表达成等值条件**，能安全下推；
 *   · `\think\db\Raw`（子查询）  —— 「本角色」档：`col IN (SELECT user_id FROM …)`。
 *
 * 对"框架自己拼 where 的查询构造器"来说三者都能直接用；但对**原生 SQL / 聚合取数**，
 * 「本角色」档的 Raw 无法安全地嵌进别人的 SQL（列名限定、别名、聚合语义都可能错位）。
 * 历史口径（2026-09-20 图表看板 `ChartData::applyScope`）是：**能等值就下推，不能就整单拒绝**
 * —— 宁可不出数，也绝不返回**未过滤的聚合数字**（聚合数字比明细隐蔽得多）。
 *
 * 本类把这个口径抽出来共用（`ChartData` 与 `SqlQueryRunner` 都调它），避免两处各写一份后漂移。
 *
 * ## 与 `data_scope_where` 的分工
 *
 * 本类**不做权限判定**（角色档位、超管、登录态一律由 `data_scope_where` 决定），
 * 只做"这个返回形态能不能安全下推"的判定与拒绝。
 *
 * @see \app\common.php::data_scope_where()
 */
final class DataScope
{
    /**
     * 解析可下推的数据范围条件
     *
     * @param string        $scopeCol      归属列（来自 `cd_sql_query.data_scope_field` / `chart.scope_col`）
     * @param string|null   $appDir        应用目录（缺省取当前 HTTP 应用；CLI 下为空串）
     * @param callable|null $scopeResolver 范围解析器（缺省 = 全局 `data_scope_where()`）；
     *                                     该参数主要为**可测性**存在 —— 它依赖登录会话，CLI 下无法伪造
     * @param string        $subject       错误文案主语（"该图表" / "该数据查询"）
     * @return array{field:string,value:mixed}|null null = 不限（调用方**不得**叠加条件）
     * @throws \RuntimeException 声明了范围列，但当前档位无法安全下推（「本角色」子查询档）
     */
    public static function pushdown(string $scopeCol, ?string $appDir = null, ?callable $scopeResolver = null, string $subject = '该数据源'): ?array
    {
        $scopeCol = trim($scopeCol);
        if ($scopeCol === '') {
            return null;
        }

        $resolver = $scopeResolver;
        if ($resolver === null && function_exists('data_scope_where')) {
            $resolver = 'data_scope_where';
        }
        $scope = $resolver !== null ? $resolver($scopeCol, $appDir) : null;

        if (is_array($scope) && count($scope) === 3 && (string) ($scope[1] ?? '') === '=') {
            return ['field' => (string) $scope[0], 'value' => $scope[2]];
        }
        if ($scope !== null) {
            throw new \RuntimeException(
                $subject . '声明了数据范围列「' . $scopeCol . '」，但当前角色的数据范围档位无法安全下推'
                . '（仅支持「全部」与「本人」；「本角色」需子查询）。请调整角色数据范围或联系管理员。'
            );
        }
        return null;   // 不限
    }
}
