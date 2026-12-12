<?php
/**
 * 前台首页控制器
 *
 * @author guangtui
 */

namespace app\siteweb\controller;

use data\model\SitePage;

class Index extends Base
{
    /**
     * 首页：取 is_home=1 的页面；没有则取排序最靠前的已发布页面
     *
     * @return string
     */
    public function index()
    {
        $page = SitePage::where('site_id', $this->site->id)
            ->where('is_home', 1)
            ->where('status', 1)
            ->whereNull('delete_time')
            ->find();

        if (!$page) {
            $page = SitePage::where('site_id', $this->site->id)
                ->where('status', 1)
                ->whereNull('delete_time')
                ->order('sortid asc, id asc')
                ->find();
        }

        if (!$page) {
            abort(404, '首页未配置，请先在「网站后台 → 页面」创建并设为首页');
        }

        return $this->renderPage($page);
    }
}
