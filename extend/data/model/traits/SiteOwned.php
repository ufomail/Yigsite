<?php
/**
 * 站点数据归属（行级数据权限 owner 版）
 * ============================================================================
 * 用途：`cd_table.data_scope_field` 声明归属列后，生成器只在**查询/写入已有行**上做过滤；
 * 新增行如果归属列为空，会变成"谁都看不见"的孤儿。本 trait 在模型写入前补齐归属：
 *
 *   - 站点（Site）：非超管新建站点，强制归自己；超管可显式指定负责人；
 *   - 子表：归属 = 所属站点的负责人（`site.owner_id`），而不是"当前操作人"——
 *     超管替客户录内容时，客户登录后要能看见；
 *   - 线索（SiteFormEntry）：用 `site_owner_id` 做隔离，`owner_id` 仍表示"跟进人"；
 *   - 站点换负责人：级联更新该站子表的归属，避免"换了人却看不到数据"。
 *
 * 边界：只做归属补全，不做越权判定；越权由生成器的 data_scope 守卫负责。
 * 没有登录态（CLI / api / 前台）时，子表仍按站点负责人补全，站点本身保持原值。
 *
 * @author guangtui
 */

namespace data\model\traits;

use data\model\Site;
use data\model\SiteBlock;
use data\model\SiteContent;
use data\model\SiteContentCategory;
use data\model\SiteCss;
use data\model\SiteDomain;
use data\model\SiteFormEntry;
use data\model\SiteJs;
use data\model\SiteMenu;
use data\model\SitePage;

trait SiteOwned
{
    /**
     * 新增前补归属
     *
     * @param mixed $model
     * @return void
     */
    public function onBeforeInsert($model): void
    {
        $uid     = $this->currentUid();
        $isSuper = $uid !== '' && role_is_super(session('admin.role_ids'));

        // 站点自身：非超管必须归自己（防止表单伪造 owner_id）
        if ($model instanceof Site) {
            if ($uid !== '' && !$isSuper) {
                $model->owner_id = $uid;
            }

            return;
        }

        $siteId = (int) ($model->site_id ?? 0);
        if ($siteId <= 0) {
            return;
        }

        $siteOwner = (string) Site::where('id', $siteId)->value('owner_id');

        if ($model instanceof SiteFormEntry) {
            // 归属必须跟站点走，不信任表单/其它自动填充
            $model->site_owner_id = $siteOwner;

            return;
        }

        // 归属必须跟站点走：即便上层写入了别的值（历史租户钩子、表单伪造）也纠正回来
        $model->owner_id = $siteOwner;
    }

    /**
     * 修改前守住站点归属
     *
     * 客户账号可以编辑自己的站点，但不能把 owner_id 改成别人（否则等于把站点及全部数据送出去）。
     *
     * @param mixed $model
     * @return void
     */
    public function onBeforeUpdate($model): void
    {
        if (!$model instanceof Site) {
            return;
        }

        $uid     = $this->currentUid();
        $isSuper = $uid !== '' && role_is_super(session('admin.role_ids'));
        if ($uid !== '' && !$isSuper) {
            // 非超管一律不允许改归属：哪怕是范围=0 的运营，也不能把客户站点"认领"成自己的
            $old = $model->getOrigin('owner_id');
            $model->owner_id = $old === null ? null : (string) $old;
        }
    }

    /**
     * 站点换负责人后，级联更新子表归属
     *
     * 只对 Site 生效；其它模型命中后直接返回。
     *
     * @param mixed $model
     * @return void
     */
    public function onAfterUpdate($model): void
    {
        if (!$model instanceof Site) {
            return;
        }

        $new = (string) ($model->owner_id ?? '');
        $old = (string) $model->getOrigin('owner_id');
        if ($new === '' || $new === $old) {
            return;
        }

        $siteId = (int) $model->id;
        $tables = [
            SitePage::class,
            SiteBlock::class,
            SiteContent::class,
            SiteContentCategory::class,
            SiteMenu::class,
            SiteCss::class,
            SiteJs::class,
            SiteDomain::class,
        ];
        foreach ($tables as $class) {
            $class::where('site_id', $siteId)->update(['owner_id' => $new]);
        }
        SiteFormEntry::where('site_id', $siteId)->update(['site_owner_id' => $new]);
    }

    /**
     * 当前后台用户主键（无登录态返回空串）
     */
    private function currentUid(): string
    {
        $session = (array) session('admin');

        return (string) ($session['pk_id'] ?? '');
    }
}
