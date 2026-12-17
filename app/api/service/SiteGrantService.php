<?php
/**
 * 站点授权服务（账号 × 站点 × 权限档）
 * ============================================================================
 * 回答「**哪个账号能编辑哪些站点**」：授权真源是 `cd_site_user`（user_id + site_id + level），
 * 由后台 admin「站点与域名 → 站点授权」维护；本服务是 **api 侧唯一的判定入口**。
 *
 * 三档语义（与后台菜单「权限档」下拉文案同源）：
 *   1 只读 —— 只允许 GET：读站点/页面/区块/内容/菜单/CSS/JS/回收站
 *   2 可写 —— 内容域增删改：页面/区块/内容/分类/菜单/CSS/JS、上传、回收站还原、页面上下线
 *   3 管理 —— 再含站点级危险动作：改站点设置、发布、清缓存、定时发布、域名增删改、删站、主题文件
 *   9 仅超管 —— 新建站点与蓝图建站（2026-12-03 决策：开站由运营做，客户不得自助扩站）
 *
 * 三条硬口径（改动前先想清楚，别放松）：
 *   1. **超管不受限** —— 与 `data_scope_where()` 的"超管不限"同口径；
 *   2. **无授权记录 = 拒绝**（fail closed）—— 文案与"站点不存在"合并，不给人探测站点是否存在的机会；
 *   3. **未登记的动作 = 拒绝** —— 等级表是本文件的唯一事实源，新增动作若忘了登记，
 *      运行时抛错（不是默认放行）；契约测试 `SiteGrantContractTest` 会枚举控制器方法强制覆盖。
 *
 * 为什么默认档不是"按 HTTP 方法猜"：GET/POST 与"只读/可写"并不一一对应
 * （`GET /system/theme-files` 读的是全站主题文件、`POST /pages/{id}/publish` 只是内容上下线），
 * 猜错的方向只有两种——要么把管理动作降级成可写（越权），要么把日常动作升级成管理（不可用）。
 * 所以逐动作显式登记，让"漏登记"暴露成运行期错误。
 *
 * @author guangtui
 */

namespace app\api\service;

use base\ApiException;
use data\model\Site;
use data\model\SiteUser;

class SiteGrantService
{
    /** 只读：仅 GET */
    public const L_READ = 1;
    /** 可写：内容域增删改 */
    public const L_WRITE = 2;
    /** 管理：站点级危险动作 */
    public const L_ADMIN = 3;
    /** 仅超管：新建站点 / 蓝图建站 */
    public const L_SUPER = 9;

    /**
     * 站点域动作 → 所需等级（**唯一事实源**）
     *
     * 键 = `控制器/动作`（小写）；与 app/api/route/route.php 的路由表一一对应。
     * 新增路由时必须在此登记，否则运行期直接拒绝（见类注释第 3 条）。
     */
    private const LEVELS = [
        // ── 站点（Site）────────────────────────────────────────────────
        'site/index'        => self::L_READ,   // 站点列表：再按授权收窄（Site::index）
        'site/read'         => self::L_READ,
        'site/context'      => self::L_READ,
        'site/health'       => self::L_READ,
        'site/lastpublish'  => self::L_READ,
        'site/schedule'     => self::L_READ,
        'site/domains'      => self::L_READ,
        'site/create'       => self::L_SUPER,  // 新站只允许超管建
        'site/apply'        => self::L_WRITE,  // 站点不存在时内部再要求超管（Site::apply）
        'site/update'       => self::L_ADMIN,  // 站点设置（名称/主题/骨架/到期/状态）
        'site/delete'       => self::L_ADMIN,  // 软删站点
        'site/publish'      => self::L_ADMIN,  // 发布快照
        'site/releases'     => self::L_READ,   // 快照列表（只读元信息）
        'site/release'      => self::L_READ,   // 单份快照摘要
        'site/releasediff'  => self::L_READ,   // 快照 vs 当前差异（只读）
        'site/rollback'     => self::L_ADMIN,  // 回滚是破坏性操作：管理档
        'site/deleterelease'=> self::L_ADMIN,  // 删除快照
        'site/purge'        => self::L_ADMIN,  // 清缓存
        'site/runschedule'  => self::L_ADMIN,  // 触发到点发布
        'site/adddomain'    => self::L_ADMIN,
        'site/updatedomain' => self::L_ADMIN,
        'site/deletedomain' => self::L_ADMIN,

        // ── 页面与布局（Page）──────────────────────────────────────────
        'page/index'      => self::L_READ,
        'page/read'       => self::L_READ,
        'page/layout'     => self::L_READ,
        'page/create'     => self::L_WRITE,
        'page/update'     => self::L_WRITE,
        'page/delete'     => self::L_WRITE,
        'page/savelayout' => self::L_WRITE,
        'page/addblock'   => self::L_WRITE,
        'page/duplicate'  => self::L_WRITE,
        'page/publish'    => self::L_WRITE,    // 页面上下线属内容运营
        'page/unpublish'  => self::L_WRITE,

        // ── 区块与放置（Block）─────────────────────────────────────────
        'block/index'       => self::L_READ,
        'block/read'        => self::L_READ,
        'block/types'       => self::L_READ,   // 系统级：区块类型契约（无站点上下文）
        'block/validate'    => self::L_READ,   // 只校验不落库
        'block/create'      => self::L_WRITE,
        'block/update'      => self::L_WRITE,
        'block/delete'      => self::L_WRITE,
        'block/placement'   => self::L_WRITE,
        'block/unplacement' => self::L_WRITE,

        // ── 内容与分类（Content）───────────────────────────────────────
        'content/index'          => self::L_READ,
        'content/read'           => self::L_READ,
        'content/export'         => self::L_READ,
        'content/categories'     => self::L_READ,
        'content/create'         => self::L_WRITE,
        'content/update'         => self::L_WRITE,
        'content/delete'         => self::L_WRITE,
        'content/batch'          => self::L_WRITE,
        'content/import'         => self::L_WRITE,
        'content/publish'        => self::L_WRITE,
        'content/unpublish'      => self::L_WRITE,
        'content/createcategory' => self::L_WRITE,
        'content/updatecategory' => self::L_WRITE,
        'content/deletecategory' => self::L_WRITE,

        // ── 导航菜单（Menu）────────────────────────────────────────────
        'menu/index'  => self::L_READ,
        'menu/save'   => self::L_WRITE,
        'menu/create' => self::L_WRITE,
        'menu/update' => self::L_WRITE,
        'menu/delete' => self::L_WRITE,

        // ── CSS ───────────────────────────────────────────────────────
        'css/index'         => self::L_READ,
        'css/read'          => self::L_READ,
        'css/compiled'      => self::L_READ,
        'css/validate'      => self::L_READ,
        'css/themes'        => self::L_READ,   // 系统级：主题包清单
        'css/tokens'        => self::L_READ,   // 系统级：设计变量
        'css/create'        => self::L_WRITE,
        'css/update'        => self::L_WRITE,
        'css/delete'        => self::L_WRITE,
        // 主题文件是**全站共用**资产（不属于任何站点，无法用站点档位表达）→ 仅超管
        'css/themefiles'    => self::L_SUPER,
        'css/readthemefile' => self::L_SUPER,
        'css/savethemefile' => self::L_SUPER,

        // ── JS ────────────────────────────────────────────────────────
        'js/index'    => self::L_READ,
        'js/read'     => self::L_READ,
        'js/compiled' => self::L_READ,
        'js/validate' => self::L_READ,
        'js/create'   => self::L_WRITE,
        'js/update'   => self::L_WRITE,
        'js/delete'   => self::L_WRITE,

        // ── 回收站（Recycle）──────────────────────────────────────────
        'recycle/index'   => self::L_READ,
        'recycle/restore' => self::L_WRITE,

        // ── 上传（Upload）─────────────────────────────────────────────
        'upload/index' => self::L_READ,
        'upload/image' => self::L_WRITE,
        'upload/file'  => self::L_WRITE,
    ];

    /**
     * 取某动作所需的授权等级
     *
     * @param string $controller 控制器名（Request::controller()）
     * @param string $action     动作名（Request::action()）
     * @return int
     * @throws \RuntimeException 未登记的动作（fail closed，绝不默认放行）
     */
    public static function levelFor(string $controller, string $action): int
    {
        $key = strtolower(trim($controller)) . '/' . strtolower(trim($action));
        if (!array_key_exists($key, self::LEVELS)) {
            throw new ApiException('站点域动作未登记授权等级：' . $key, 'ACTION_UNKNOWN');
        }

        return self::LEVELS[$key];
    }

    /**
     * 已登记的动作键（契约测试枚举比对用）
     *
     * @return array
     */
    public static function registeredActions(): array
    {
        return array_keys(self::LEVELS);
    }

    /**
     * 是否超管（按账号当前角色判定，与后台同源）
     *
     * @param string $uid
     * @return bool
     */
    public static function isSuper(string $uid): bool
    {
        if ($uid === '') {
            return false;
        }

        return role_is_super(user_role_ids($uid));
    }

    /**
     * 账号在某站点的授权等级（0 = 无授权）
     *
     * @param string $uid
     * @param int    $siteId
     * @return int
     */
    public static function levelOf(string $uid, int $siteId): int
    {
        if ($uid === '' || $siteId <= 0) {
            return 0;
        }

        $row = SiteUser::where('user_id', $uid)
            ->where('site_id', $siteId)
            ->whereNull('delete_time')
            ->find();

        return $row === null ? 0 : (int) $row->level;
    }

    /**
     * 断言"仅超管可做"（新建站点 / 蓝图建站）
     *
     * @param string $uid
     * @return void
     * @throws \RuntimeException 非超管
     */
    public static function assertSuper(string $uid): void
    {
        if (!self::isSuper($uid)) {
            throw new ApiException('该操作仅限管理员', 'SUPER_ONLY', [
                'required_level'      => self::L_SUPER,
                'required_level_name' => self::levelName(self::L_SUPER),
            ]);
        }
    }

    /**
     * 断言账号对某站点具备所需等级
     *
     * 拒绝文案分两种：**无授权**与"站点不存在"合并（防探测）；**档位不足**明说只读，
     * 因为对方已经知道该站点存在，说清楚才可自助判断。
     *
     * @param string $uid
     * @param int    $siteId
     * @param int    $need
     * @return void
     * @throws \RuntimeException 无授权 / 档位不足 / 仅超管
     */
    public static function assertSite(string $uid, int $siteId, int $need): void
    {
        if (self::isSuper($uid)) {
            return;
        }
        if ($need >= self::L_SUPER) {
            throw new ApiException('该操作仅限管理员', 'SUPER_ONLY', [
                'required_level'      => self::L_SUPER,
                'required_level_name' => self::levelName(self::L_SUPER),
            ]);
        }
        if ($uid === '') {
            throw new ApiException('登录状态已失效，请重新登录', 'AUTH_REQUIRED');
        }

        $level = self::levelOf($uid, $siteId);
        if ($level === 0) {
            throw new ApiException('站点不存在或无权操作', 'SITE_FORBIDDEN');
        }
        if ($level < $need) {
            throw new ApiException(
                '当前账号对该站点的权限不足（' . self::levelName($level) . '），该操作需要'
                . self::levelName($need) . '档',
                'SITE_LEVEL_REQUIRED',
                [
                    'site_id'             => $siteId,
                    'required_level'      => $need,
                    'required_level_name' => self::levelName($need),
                    'current_level'       => $level,
                    'current_level_name'  => self::levelName($level),
                ]
            );
        }
    }

    /**
     * 档位中文名（拒绝文案与后台菜单文案同源）
     *
     * @param int $level
     * @return string
     */
    public static function levelName(int $level): string
    {
        return [
            self::L_READ  => '只读',
            self::L_WRITE => '可写',
            self::L_ADMIN => '管理',
            self::L_SUPER => '仅超管',
        ][$level] ?? '未知';
    }

    /**
     * 可访问的站点 id 列表；**超管返回 null（表示不限）**
     *
     * @param string $uid
     * @return array|null
     */
    public static function grantedSiteIds(string $uid): ?array
    {
        if (self::isSuper($uid)) {
            return null;
        }
        if ($uid === '') {
            return [];
        }

        $ids = SiteUser::where('user_id', $uid)->whereNull('delete_time')->column('site_id');

        return array_values(array_map('intval', $ids));
    }

    /**
     * 可访问站点清单（登录响应与 /auth/me 的 sites 字段、站点列表收窄共用）
     *
     * @param string $uid
     * @param bool   $onlyActive 只列启用站点
     * @return array
     */
    public static function grantedSites(string $uid, bool $onlyActive = true): array
    {
        $ids = self::grantedSiteIds($uid);
        if ($ids !== null && $ids === []) {
            return [];
        }

        $query = Site::whereNull('delete_time');
        if ($onlyActive) {
            $query->where('status', 1);
        }
        if ($ids !== null) {
            $query->whereIn('id', $ids);
        }

        return $query->order('sortid asc, id asc')
            ->field('id,code,name,domain,theme_code,layout_key')
            ->select()
            ->toArray();
    }
}
