<?php
/**
 * base\FileSite —— 文件库的**站点可见范围**（2026-12-03 站点隔离）
 *
 * 背景：`cd_file` 原先只有 `user_id`（上传人）与 `app_dir`（来源应用）两个维度，
 * 媒体库与选图器因此"能登录就能翻全平台图片"（登记在 `docs/works/_遗留问题汇总.md` H2）。
 * 本次给 `cd_file` 加 `site_id` 后，"谁能看见哪些图"需要一条**可单测、可复用**的规则——
 * 本类就是那条规则，媒体库/选图器/UEditor 在线管理/写守卫统一调用它，不再各写一份。
 *
 * 规则（与后台既有口径同源，fail-closed）：
 *   1. 超管（`role_is_super`）**不限**：未指定站点 = 全部（含 `site_id = 0` 的通用素材）；
 *      指定站点 = 只看该站；
 *   2. 非超管：可见站点集 = `cd_site` 里落在本人行级数据范围（`data_scope_where('owner_id')`）内的站点；
 *      · 指定站点且在其中 → 只看该站；
 *      · 指定站点但不在其中 → **空集**（越权探测不泄露"该站是否存在"）；
 *      · 未指定站点 → 看"可见站点集"内的全部素材，**不含 `site_id = 0`**（通用素材/未归属素材仅超管可见，
 *        由 2026-12-03 决策确定）；
 *      · 可见站点集为空 → 空集。
 *
 * 为什么复用 `data_scope_where('owner_id')`：后台站点轨（2026-12-02 落地）已经用
 * "站点负责人 + 角色数据范围"决定账号能管哪些站；文件可见性必须与之同源，否则会出现
 * "能看到站点却看不到它的图"或反之。
 *
 * 作者：guangtui
 */

namespace base;

use data\model\Site;

final class FileSite
{
    /**
     * 当前账号可见的站点 id 列表
     *
     * @return array|null null = 不限（超管，或角色数据范围=全部）；数组 = 白名单（可能为空）
     */
    public static function visibleSiteIds(): ?array
    {
        $scope = data_scope_where('owner_id');
        if ($scope === null) {
            // 超管 / 未登录 / 角色范围=全部：不限（与列表侧 data_scope 口径一致）
            return null;
        }

        $query = Site::whereNull('delete_time');
        if (is_array($scope)) {
            $query->where($scope[0], $scope[1], $scope[2]);
        } else {
            $query->where($scope);
        }

        return array_values(array_map('intval', $query->column('id')));
    }

    /**
     * 给查询加站点条件（媒体库列表 / 回收站 / 选图器 / 写守卫共用）
     *
     * @param \think\db\Query|object $query   目标查询（TP Query 或模型查询）
     * @param int                    $siteId  请求指定的站点（0 = 未指定）
     * @return object 同一个查询对象（链式）
     */
    public static function apply($query, int $siteId = 0)
    {
        $visible = self::visibleSiteIds();

        if ($visible === null) {
            // 不限：指定了站点就收窄到该站，否则全部（含 site_id = 0）
            if ($siteId > 0) {
                $query->where('site_id', $siteId);
            }

            return $query;
        }

        if ($siteId > 0) {
            if (!in_array($siteId, $visible, true)) {
                // 越权：给一个恒假条件，而不是报错——不泄露"站点是否存在"
                return $query->whereRaw('1 = 0');
            }

            return $query->where('site_id', $siteId);
        }

        if ($visible === []) {
            return $query->whereRaw('1 = 0');
        }

        // 未指定站点：只看可见站点（**不含** site_id = 0 的通用素材）
        return $query->whereIn('site_id', $visible);
    }

    /**
     * 给 `SqlQueryExecutor` 的 params.where 追加站点条件（选图器走虚拟 SQL，不能链式加条件）
     *
     * 形态与 buildWhere 约定一致：单站 → `['site_id' => X]`；多站 → `['site_id', 'IN', [..]]`；
     * 空集 → 恒假条件（用主键列不可能的取值表达）。
     *
     * @param array $where  现有 where 数组
     * @param int   $siteId 请求指定的站点（0 = 未指定）
     * @return array
     */
    public static function whereForSql(array $where, int $siteId = 0): array
    {
        $visible = self::visibleSiteIds();

        if ($visible === null) {
            if ($siteId > 0) {
                $where['site_id'] = $siteId;
            }

            return $where;
        }

        if ($siteId > 0) {
            $where['site_id'] = in_array($siteId, $visible, true) ? $siteId : -1;

            return $where;
        }

        if ($visible === []) {
            $where['site_id'] = -1;

            return $where;
        }

        $where[] = ['site_id', 'in', $visible];

        return $where;
    }

    /**
     * 选择页（图片/文件弹窗）当前站点：显式传参优先，并记进 session 供后续 AJAX 沿用
     *
     * 为什么需要 session：选择页是"首屏带参 + 后续翻页/搜索走 AJAX"的两段式。
     * 站点作用域未启用的选择页，AJAX 请求**不带** site_id —— 若不记住，翻页就会从"本站在选"
     * 变成"全部可见站点"，与首屏不一致。
     *
     * 关键区分：`input('param.site_id')` 为 null = 没传（沿用 session）；为空串 = 显式选了
     * 「全部站点」（超管），必须覆盖成 0，否则会沿用上一次的站点。
     *
     * @return int 0 = 不限（超管全部）或未指定
     */
    public static function pickerSiteId(): int
    {
        $raw = function_exists('input') ? input('param.site_id') : null;
        if ($raw !== null) {
            $siteId = (int) $raw;
            if (function_exists('session')) {
                session('gtsys_picker_site_id', $siteId);
            }

            return $siteId;
        }

        return function_exists('session') ? (int) session('gtsys_picker_site_id') : 0;
    }

    /**
     * 校验"上传时想写入的站点归属"，返回**可以安全落库**的 site_id
     *
     * 为什么必须校验：上传请求里的 `site_id` 是浏览器可改的参数。若不校验，客户账号可以
     * 把图传到别人的站点（跨站串图），或把自己的图伪造成"无站点"（仅超管可见 = 自己也看不见）。
     *
     * 口径（不阻断上传，只纠正归属）：
     *   · 超管 / 不限：原样；
     *   · 非超管：指定的站点必须在其可见站点集内 —— 不在集内（含恶意指定）一律归 **0**，
     *     上传照常成功，但该素材只有超管能看见（安全侧）。
     *
     * @param int $siteId 请求指定的站点（0 = 未指定）
     * @return int
     */
    public static function validateUploadSite(int $siteId): int
    {
        $visible = self::visibleSiteIds();
        if ($visible === null) {
            return $siteId;
        }
        if ($siteId <= 0) {
            return 0;
        }

        return in_array($siteId, $visible, true) ? $siteId : 0;
    }
}
