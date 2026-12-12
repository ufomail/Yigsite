<?php
namespace app\admin\service;
//@gen:block use_block
use data\service\SiteMenuService as BaseSiteMenuService;
use think\Collection;
//@gen:end use_block

/**
 * SiteMenuService 业务层服务
 * 继承数据层 SiteMenuService，可在本类中添加业务逻辑或覆盖基类行为
 */
class SiteMenuService extends BaseSiteMenuService
{
    //@gen:keep customer_code_here
    /**
     * 导航菜单列表：逐行注入「前台预览地址」虚拟列 `preview_url`
     *
     * 背景（2026-12-02 用户给的页面截图）：导航菜单列表里改了 `链接`，但没有任何入口能立刻
     * 打开前台确认"这条菜单到底跳到哪、显示成什么"。行内动作 `preview`（cd_action.jump=`{preview_url}`）
     * 消费本列：站点前台基址 + 本行 url，一次点击就能看到效果。
     *
     * 取值口径：
     *  - 只处理**站内相对路径**（`/`、`/p/about`、`/cases`、`/#pricing`…）：拼到站点前台基址后面；
     *  - `tel:` / `mailto:` / `http(s)://` / `//域名` 等外部或协议链接**原样返回**（点开行为与前台一致）；
     *  - `#`（二级父项占位）与空链接 → 返回空串，前端按"占位符未解析"直接不渲染按钮；
     *  - 站点基址口径与 `app\admin\service\SiteService::visitUrl()` 完全一致（debug 单入口 / 生产域名），
     *    这里直接复用它，避免两套规则漂移。
     *
     * @param array $params 与数据层同口径（where/field/order/limit/page）
     * @return array ['rows' => 数组列表（每行含 preview_url）, 'total' => 总数]
     */
    public static function indexList(array $params): array
    {
        $data = parent::indexList($params);

        // 站点基址按 site_id 缓存：列表 100 行也只会各查一次
        $bases = [];
        $rows  = [];
        foreach ($data['rows'] as $row) {
            $item = is_object($row) && method_exists($row, 'toArray') ? $row->toArray() : (array) $row;
            $item['preview_url'] = self::previewUrl($item, $bases);
            $rows[] = $item;
        }
        $data['rows'] = $rows;

        return $data;
    }

    /**
     * 本行菜单在前台的预览地址
     *
     * @param array $row   菜单行（需含 site_id/url）
     * @param array $bases site_id → 前台基址 的请求内缓存（引用传递，避免重复查站点）
     * @return string 可直接打开的地址；无可用地址时返回空串
     */
    private static function previewUrl(array $row, array &$bases): string
    {
        $url = trim((string) ($row['url'] ?? ''));
        if ($url === '' || $url === '#') {
            return '';   // 占位/空链接：没有可预览的目标
        }
        // 外部链接与协议链接原样返回（前台也是这么打开的）
        if (preg_match('#^(https?:)?//#i', $url) || preg_match('#^(tel|mailto|javascript):#i', $url)) {
            return $url;
        }

        $siteId = (int) ($row['site_id'] ?? 0);
        if ($siteId <= 0) {
            return '';
        }
        if (!isset($bases[$siteId])) {
            $site = \data\model\Site::where('id', $siteId)->whereNull('delete_time')->find();
            $bases[$siteId] = $site ? SiteService::visitUrl($site) : '';
        }
        $base = $bases[$siteId];
        if ($base === '') {
            return '';
        }

        return self::joinUrl($base, $url);
    }

    /**
     * 站点基址 + 站内路径 拼装
     *
     * 基址有两种形态（见 SiteService::visitUrl）：`/siteweb/?site=expo`（debug 单入口，已带查询串）
     * 与 `//example.com/`（生产域名）。后者直接拼路径；前者要把页面路径塞到 `?site=` **前面**，
     * 即 `/siteweb/p/about?site=expo` —— 否则会拼成 `/siteweb/?site=expo/p/about`（404）。
     */
    private static function joinUrl(string $base, string $url): string
    {
        // 生产域名形态：基址以 / 结尾且不含查询串
        if (strpos($base, '?') === false) {
            return rtrim($base, '/') . '/' . ltrim($url, '/');
        }

        // 调试单入口形态：/siteweb/?site=expo → /siteweb{path}?site=expo
        $q = strpos($base, '?');
        $root = rtrim(substr($base, 0, $q), '/');   // /siteweb
        $query = substr($base, $q);                 // ?site=expo
        $path = $url;
        $hash = '';
        if (($h = strpos($path, '#')) !== false) {
            $hash = substr($path, $h);
            $path = substr($path, 0, $h);
        }
        if ($path === '' || $path === '/') {
            return $root . '/' . $query . $hash;
        }

        return $root . ($path[0] === '/' ? '' : '/') . $path . $query . $hash;
    }
    //@gen:end customer_code_here
}