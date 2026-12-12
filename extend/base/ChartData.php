<?php
declare(strict_types=1);

namespace base;

/**
 * 图表数据装配引擎（2026-09-20 图表看板；2026-09-21 契约按「形状族」重构）
 *
 * 职责：把**取数结果行**按请求形态转成前端契约。与 `base\ImportService` / `base\AjaxReturnResolver` 同族：
 * **公共能力落 extend/**（可交付），生成出来的控制器方法只做"收参与回包"的薄壳。
 *
 * ## 契约按「形状族（shape）」分，不按 type 分（用户 2026-09-20 拍板）
 *
 * 图表类型与数据形状**不是一一对应**（`table` 既能吃"类目×多指标"也能吃"名称×值"；
 * 柱+线混合图不属于任何单一 type），若"格式跟着 type 走"就会出现伪类型与 ×N 套渲染/校验。
 * 故本引擎只认 **5 个形状族**，一期实现 A/B，其余预留：
 *
 *   | 形状 | 语义 | 覆盖形态 | payload |
 *   |------|------|----------|---------|
 *   | A | 类目 × 多指标 | bar / line / table / card | `{categories:[], series:[{name,type,data:[]}], total}` |
 *   | B | 名称 × 值 | pie / gauge | `{items:[{name,value}], total}` |
 *   | C | 二维点 / 矩阵（预留） | scatter / heatmap | — |
 *   | D | 层级 / 关系（预留） | treemap / sankey | — |
 *   | E | 区间（预留） | candlestick / boxplot | — |
 *
 * 好处：**同一份取数结果**可在同族内自由换形态（柱↔条↔折线↔明细表；饼↔仪表），
 * 不必改动作、不必改 SQL、不必重生成；异形图（C/D/E）有正当通道，不会被迫把结构压进字符串。
 *
 * ## 形态从哪来
 *
 * 有效形态 = **请求参数 `chart_type`**（由字段 config.type 传下来）> 动作 `config.chart.type`；
 * 形状 = 动作 `config.chart.shape` 显式声明（pin）> 由有效形态推导（`SHAPE_BY_TYPE`）。
 * 这样"字段定形态、动作定数据"两侧职责清晰，动作不必为每种形态各写一套取数。
 *
 * ## 一律失败关闭（fail-closed）
 *
 * 形态非法 / 形状未实现 / 列缺失 / 数据范围档位不可下推 —— 全部抛 `\RuntimeException`，
 * 由生成的控制器方法转成 `{code:1,msg}`，前端在**卡片内红字**显示，绝不返回半成品数据。
 *
 * 作者 guangtui
 */
final class ChartData
{
    /**
     * 允许的图表形态（**运行时唯一事实源**；生成器 `app\sys\service\ChartConfig` 引用本常量，
     * 避免"两处枚举各写一份"漂移）
     *
     * 与仓内图表库对齐：`public/admin/js/echarts-all.js` 是 **ECharts 2.2.7**（唯一离线可用版本），
     * 故暂不登记 `doughnut`（环形是 3.x+ 能力）——宁可不给该选项，也不做"配了却出饼图"的静默降级。
     */
    public const TYPES = ['bar', 'line', 'pie', 'gauge', 'card', 'table'];

    /** 已实现的形状族（一期） */
    public const SHAPES = ['A', 'B'];

    /** 预留的形状族（二期；配了会被显式拒绝并说明，不静默忽略） */
    public const RESERVED_SHAPES = ['C', 'D', 'E'];

    /** 形态 → 形状族 的默认映射（可被动作 `config.chart.shape` 显式覆盖） */
    public const SHAPE_BY_TYPE = [
        'bar'   => 'A',
        'line'  => 'A',
        'table' => 'A',
        'card'  => 'A',
        'pie'   => 'B',
        'gauge' => 'B',
    ];

    /**
     * 装配图表数据（**视图通道**：走虚拟表 data 层 Service 取数）
     *
     * @param string      $serviceClass data 层 Service 类名（`cd_action.sql_query` 指向的虚拟表）
     * @param array       $spec         生成期落码的图表规格（`ChartConfig::resolve()` 的产物；
     *                                  控制器可先把 `type` 覆盖为请求的 `chart_type`）
     * @param array       $params       控制器白名单收下的请求参数
     * @param string|null $appDir       应用目录（行级数据权限判定用；null=当前 HTTP 应用）
     * @param callable|null $scopeResolver 数据范围解析器（缺省 = 全局 `data_scope_where()`）。
     *        该参数只为**可测性**存在：`data_scope_where()` 依赖登录会话，CLI 下无法伪造会话，
     *        故把"范围解析"这一依赖做成注入缝 —— 生产调用方（生成的控制器方法）**不传**该参数。
     * @return array 前端契约数组（含 `shape` 标识）
     * @throws \RuntimeException 形态/形状非法、列缺失、数据范围档位不支持、服务类不存在等
     */
    public static function build(
        string $serviceClass,
        array $spec,
        array $params = [],
        ?string $appDir = null,
        ?callable $scopeResolver = null
    ): array {
        return self::assembleWith($spec, $params, $appDir, $scopeResolver, static function (array $query) use ($serviceClass): array {
            // 取数：虚拟表 data 层 Service::indexList（分页 + 列白名单排序 + where 等值过滤）
            if (!class_exists($serviceClass)) {
                throw new \RuntimeException('图表数据源服务不存在：' . $serviceClass . '（先执行 php gtsys gen data <虚拟表id>）');
            }
            $result = $serviceClass::indexList($query);
            return is_array($result) ? (array) ($result['rows'] ?? []) : (array) $result;
        });
    }

    /**
     * 装配图表数据（**SQL 查询数据源通道**：共享执行器按 `code` 取数，2026-09-21）
     *
     * 与 `build()` 的区别只有"服务类换成执行器 + 首参是 code"；形状装配、空值语义、
     * 行级数据范围（`scope_col` 可等值下推则叠加，否则拒绝）全部复用同一份实现。
     */
    public static function buildFromQuery(
        string $code,
        array $spec,
        array $params = [],
        ?string $appDir = null,
        ?callable $scopeResolver = null
    ): array {
        return self::assembleWith($spec, $params, $appDir, $scopeResolver, static function (array $query) use ($code): array {
            $result = SqlQueryExecutor::indexList($code, $query);
            return (array) ($result['rows'] ?? []);
        });
    }

    /**
     * 装配主流程（`build` / `buildFromQuery` 共用）：规格自检 → 参数白名单 → 数据范围 → 取数 → 装配
     *
     * @param callable $fetch fn(array $query): array 取数回调（返回行数组）
     */
    private static function assembleWith(array $spec, array $params, ?string $appDir, ?callable $scopeResolver, callable $fetch): array
    {
        [$catCol, $seriesSpec, $type, $shape] = self::resolveSpec($spec);

        // ① 请求参数白名单透传（未声明的参数在生成的方法里就已被 array_intersect_key 丢弃，
        //    这里再做一次键校验，防调用方绕过控制器直接复用本方法时注入任意列）
        $where = self::buildWhere($spec, $params);

        // ② 行级数据权限（最高危的一条防线）：聚合数字比明细更隐蔽，
        //    一旦漏过滤，"只看自己的销售"就能从看板读出全公司的汇总。
        //    scope_col = 视图里承载归属的列；能表达成等值（本人档）就叠加，
        //    不能表达（本角色档需 IN 子查询）就**拒绝出图**。
        self::applyScope($spec, $where, $appDir, $scopeResolver);

        $rows = $fetch(self::buildQuery($spec, $where));

        return self::assemble($rows, $spec, $catCol, $seriesSpec, $type, $shape);
    }

    /**
     * 装配图表数据（**二开通道**：数据由业务 Service 方法给出）
     *
     * 与 `build()` 的区别只有"行从哪来"：本入口直接吃行数组，用于 `config.source='service'`
     * 的动作（实表 / 多表 / 窗口函数 / 外部取数都由二开方法负责），图表层的形状装配、空值语义、
     * 数值化完全复用同一份实现。
     *
     * ⚠️ **行级数据范围由二开方法自理**：`build()` 那条通道有 `scope_col` 可下推，
     * 这条通道的 SQL 在业务代码里，图表层无法安全改写 → 二开方法里必须自己调
     * `data_scope_where()` 并把条件拼进查询（否则聚合数字会越范围，见知识库/动作用例集）。
     *
     * @param array  $rows 取数结果行（每行一个关联数组：维度列 + 各指标列）
     * @return array 前端契约数组（含 `shape` 标识）
     * @throws \RuntimeException 形态/形状非法、列缺失等
     */
    public static function buildFromRows(array $rows, array $spec): array
    {
        [$catCol, $seriesSpec, $type, $shape] = self::resolveSpec($spec);
        return self::assemble($rows, $spec, $catCol, $seriesSpec, $type, $shape);
    }

    // ============================================================
    // 内部实现
    // ============================================================

    /**
     * 规格自检：维度/指标列 + 有效形态 + 形状族
     *
     * @return array{0:string,1:array,2:string,3:string} [维度列, 指标规格, 有效形态, 形状族]
     * @throws \RuntimeException
     */
    private static function resolveSpec(array $spec): array
    {
        $catCol = (string) ($spec['category']['col'] ?? '');
        if ($catCol === '') {
            throw new \RuntimeException('图表规格缺少维度列（category.col）');
        }
        $seriesSpec = is_array($spec['series'] ?? null) ? $spec['series'] : [];
        if ($seriesSpec === []) {
            throw new \RuntimeException('图表规格缺少指标列（series）');
        }

        $type = strtolower(trim((string) ($spec['type'] ?? 'bar')));
        if ($type === '') {
            $type = 'bar';
        }
        if (!in_array($type, self::TYPES, true)) {
            throw new \RuntimeException(sprintf(
                '图表形态非法：%s（可用：%s）',
                var_export($type, true),
                implode(' / ', self::TYPES)
            ));
        }

        // 形状族：**只有"钉子"才认 `shape`**。
        //   · 生成期落码的 spec 一定带 `shape_pinned`：动作显式声明了 `config.chart.shape` → true（钉死）；
        //     未声明 → false，此时 `shape` 只是"生成当时的默认推导值"（供排障），**不参与判定**；
        //   · 手写 spec（单测/二开直接调 build()）不带该键 → 按旧口径把 `shape` 当钉子。
        // 为什么必须这样：形态可被请求参数 `chart_type` 在运行时覆盖，若把生成期的默认 shape 当钉子，
        // 覆盖后的形态与 payload 会脱节（实测踩到：`?chart_type=pie` 出了 `chart.type=pie` 但仍是 A 族
        // categories/series，饼图拿不到 items）。
        $pinned = !array_key_exists('shape_pinned', $spec) || !empty($spec['shape_pinned']);
        $shape  = $pinned ? strtoupper(trim((string) ($spec['shape'] ?? ''))) : '';
        if ($shape === '') {
            $shape = self::SHAPE_BY_TYPE[$type] ?? 'A';
        }
        if (in_array($shape, self::RESERVED_SHAPES, true)) {
            throw new \RuntimeException(sprintf(
                '形状族 %s（%s）尚未实现：一期只支持 A 类目×多指标 / B 名称×值',
                $shape,
                self::describeShape($shape)
            ));
        }
        if (!in_array($shape, self::SHAPES, true)) {
            throw new \RuntimeException(sprintf(
                '形状族非法：%s（可用：%s；预留：%s）',
                var_export($shape, true),
                implode(' / ', self::SHAPES),
                implode(' / ', self::RESERVED_SHAPES)
            ));
        }

        return [$catCol, $seriesSpec, $type, $shape];
    }

    /** 形状族的人类可读名（错误提示用） */
    private static function describeShape(string $shape): string
    {
        return [
            'A' => '类目×多指标',
            'B' => '名称×值',
            'C' => '二维点/矩阵',
            'D' => '层级/关系',
            'E' => '区间',
        ][$shape] ?? $shape;
    }

    /**
     * 请求参数白名单 → 等值 where
     *
     * @return array<string, mixed>
     */
    private static function buildWhere(array $spec, array $params): array
    {
        $where = [];
        $allow = is_array($spec['params'] ?? null) ? $spec['params'] : [];
        foreach ($allow as $p) {
            $p = (string) $p;
            if ($p === '' || !array_key_exists($p, $params)) {
                continue;
            }
            $val = $params[$p];
            if ($val === '' || $val === null || is_array($val)) {
                continue; // 空值/数组一律忽略（数组会破坏 where 的等值语义）
            }
            $where[$p] = $val;
        }
        return $where;
    }

    /**
     * 行级数据范围下推（本人档等值叠加；本角色档拒绝）
     *
     * 口径已抽到 `base\DataScope::pushdown()`（与 `SqlQueryRunner` 共用单一事实源）；
     * 本方法只负责把结果套进查询构造器的 `$where` 数组。行为与抽前逐字一致。
     */
    private static function applyScope(array $spec, array &$where, ?string $appDir, ?callable $scopeResolver): void
    {
        $push = DataScope::pushdown((string) ($spec['scope_col'] ?? ''), $appDir, $scopeResolver, '该图表');
        if ($push !== null) {
            $where[$push['field']] = $push['value'];
        }
    }

    /**
     * 取数参数（分页 + 排序 + where）
     */
    private static function buildQuery(array $spec, array $where): array
    {
        $query = [
            'page'  => 1,
            'limit' => (int) ($spec['limit'] ?? 20),
            'where' => $where,
        ];
        $sortCol = (string) ($spec['sort']['col'] ?? '');
        if ($sortCol !== '') {
            $query['order'] = $sortCol . ' ' . (($spec['sort']['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc');
        }
        return $query;
    }

    /**
     * 行 → 契约（按形状族）
     *
     * @param array  $rows       取数结果行
     * @param array  $spec       规格
     * @param string $catCol     维度列
     * @param array  $seriesSpec 指标规格
     * @param string $type       有效形态（写进 chart.type 供前端决定细节）
     * @param string $shape      形状族
     */
    private static function assemble(
        array $rows,
        array $spec,
        string $catCol,
        array $seriesSpec,
        string $type,
        string $shape
    ): array {
        // 行 → 中间结构（两种形状族共用一次遍历，避免重复扫描）
        $categories = [];
        $seriesData = [];
        foreach ($seriesSpec as $s) {
            $seriesData[] = [
                'name' => (string) ($s['name'] ?? $s['col'] ?? ''),
                'type' => (string) ($s['type'] ?? $type),
                'data' => [],
            ];
        }
        foreach ($rows as $row) {
            $row = (array) $row;
            $categories[] = self::text($row[$catCol] ?? '');
            foreach ($seriesSpec as $i => $s) {
                $seriesData[$i]['data'][] = self::number($row[(string) ($s['col'] ?? '')] ?? null);
            }
        }

        $chart = [
            'type'          => $type,
            'shape'         => $shape,
            'unit'          => (string) ($spec['unit'] ?? ''),
            'stack'         => !empty($spec['stack']),
            'empty_text'    => (string) ($spec['empty_text'] ?? '暂无数据'),
            'category_name' => (string) ($spec['category']['name'] ?? $catCol),
        ];
        $total = count($rows);

        if ($shape === 'B') {
            // 名称×值：取**第一条指标**与维度配对（饼图/仪表只表达一个度量；多指标请用 A 族形态）
            $metric = $seriesData[0] ?? ['name' => '', 'data' => []];
            $items = [];
            foreach ($categories as $i => $name) {
                $items[] = ['name' => $name, 'value' => $metric['data'][$i] ?? 0];
            }
            $chart['value_name'] = (string) $metric['name'];
            return [
                'shape'    => 'B',
                'chart'    => $chart,
                'items'    => $items,
                'total'    => $total,
            ];
        }

        // A 类目×多指标（默认）
        return [
            'shape'      => 'A',
            'chart'      => $chart,
            'categories' => $categories,
            'series'     => $seriesData,
            'total'      => $total,
        ];
    }

    /**
     * 维度值文本化（MySQL PDO 取回的数值在 PHP 里是字符串，前端做类目轴时统一成文本）
     */
    private static function text($value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        return (string) $value;
    }

    /**
     * 指标值数值化：整数保持 int、小数保持 float、非数值（NULL/空串）→ 0
     *
     * 为什么不用 `+0` 一把梭：前端折线图的类目轴与 tooltip 对 int/float 展示不同，
     * 而 "0" 与 null 在图表里是"有值"与"缺口"的区别——SQL 聚合列理论上不会是 NULL，
     * 但 JOIN 出的维度行可能取到空值，故统一落 0 并在维度上保留空字符串。
     */
    private static function number($value): int|float
    {
        if ($value === null || $value === '' || is_bool($value) || !is_numeric($value)) {
            return 0;
        }
        $float = (float) $value;
        return $float == (int) $float ? (int) $float : $float;
    }
}
