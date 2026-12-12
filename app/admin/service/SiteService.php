<?php
namespace app\admin\service;
//@gen:block use_block
use data\service\SiteService as BaseSiteService;
use think\Collection;
//@gen:end use_block

/**
 * SiteService 业务层服务
 * 继承数据层 SiteService，可在本类中添加业务逻辑或覆盖基类行为
 */
class SiteService extends BaseSiteService
{
    //@gen:keep customer_code_here
    /**
     * 站点列表：逐行注入「前台访问地址」虚拟列 `visit_url`
     *
     * 背景（2026-12-01 用户反馈「站点管理少了跳转网站的链接」）：
     * 站点管理列表原本只有 查看/修改/删除，要打开某个站点的前台，只能自己记住域名或
     * `/siteweb/?site=code` 拼地址。这里按行算出一个可直接点的地址，供行内动作
     * `{visit_url}` 占位符消费（cd_action.jump=`{visit_url}`，前端 fillRowUrl 逐行替换；
     * 算不出来时留空 → 前端按"占位符未解析"直接不渲染按钮，不会打开 404）。
     *
     * 取值口径（**域名优先**，与前台 SiteResolver 的解析顺序一致）：
     *  1) `cd_site_domain` 里该站 `is_primary=1` 的绑定域名 → `//域名/`（协议相对，http/https 都能用；
     *     前台按 Host 解析站点，见 app/siteweb 的 SiteResolver）；
     *  2) 无绑定域名时退到 `cd_site.domain`（主域名字段）；
     *  3) 再退到**开发态单入口**：`/{站群前台目录}/?site={code}`（仅 app()->isDebug() 生效，
     *     因为 `?site=` 切换只在 debug 下被 siteweb 认；生产环境返回空串，按钮自动不显示，
     *     避免把人带到错误站点）。
     *
     * @param array $params 与数据层同口径（where/field/order/limit/page）
     * @return array ['rows' => 数组列表（每行含 visit_url）, 'total' => 总数]
     */
    public static function indexList(array $params): array
    {
        $data = parent::indexList($params);

        // 数据层返回的是模型对象；转数组后再挂虚拟列，避免 Model 动态属性被严格模式拦下
        $rows = [];
        foreach ($data['rows'] as $row) {
            $item = is_object($row) && method_exists($row, 'toArray') ? $row->toArray() : (array) $row;
            $item['visit_url'] = self::visitUrl($item);
            $rows[] = $item;
        }
        $data['rows'] = $rows;

        return $data;
    }

    /**
     * 算某个站点的前台访问地址（口径见 indexList 注释）
     *
     * 优先级（**实测校正 2026-12-01**）：
     *  1) **调试态优先单入口** `/{站群前台目录}/?site={code}` —— 本机 `expo.local / erporder.local`
     *     并没有写进 hosts（实测 `Resolve-DnsName expo.local` = DNS name does not exist），
     *     若优先返回 `//expo.local/`，用户点"访问网站"只会看到浏览器 DNS 报错；
     *  2) 生产态（非 debug）用**绑定的主域名** → 站点 `domain` 字段，协议相对 `//域名/`；
     *  3) 都没有 → 空串，前端按"占位符未解析"自动不渲染按钮。
     *
     * @param mixed $site 站点记录（模型或数组，需含 id/code/domain）
     * @return string 可直接打开的地址；无可用地址时返回空串（前端据此隐藏按钮）
     */
    public static function visitUrl($site): string
    {
        $siteId = (int) (is_object($site) ? ($site->id ?? 0) : ($site['id'] ?? 0));
        $code   = trim((string) (is_object($site) ? ($site->code ?? '') : ($site['code'] ?? '')));
        $front  = self::frontAppDir();

        // 1) 调试态：单入口 + ?site=code（siteweb 只在 debug 下认 ?site=，见 Base.php site_query）
        if ($code !== '' && $front !== '' && app()->isDebug()) {
            return '/' . $front . '/?site=' . rawurlencode($code);
        }

        // 2) 绑定的主域名（多站点靠 Host 解析，这才是生产的真实入口）
        if ($siteId > 0) {
            $domain = (string) \data\model\SiteDomain::where('site_id', $siteId)
                ->where('is_primary', 1)
                ->whereNull('delete_time')
                ->value('domain');
            if ($domain !== '') {
                return self::withScheme($domain);
            }
        }

        // 3) 站点主域名字段
        $domain = trim((string) (is_object($site) ? ($site->domain ?? '') : ($site['domain'] ?? '')));

        return $domain !== '' ? self::withScheme($domain) : '';
    }

    /**
     * 站群前台应用的目录名（cd_application.app_type=7）
     *
     * 不写死 `siteweb`：应用目录可改，按类型现查（请求内静态缓存，列表 20 行只查一次）。
     */
    private static function frontAppDir(): string
    {
        static $dir = null;
        if ($dir === null) {
            $dir = (string) \data\model\Application::where('app_type', 7)
                ->where('status', 1)
                ->whereNull('delete_time')
                ->order('app_id asc')
                ->value('app_dir');
        }

        return $dir;
    }

    /**
     * 域名补协议：已是 `http(s)://` 原样返回，否则用协议相对 `//域名`（跟随当前页面协议）
     */
    private static function withScheme(string $domain): string
    {
        $domain = trim($domain);
        if ($domain === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $domain)) {
            return $domain;
        }
        if (str_starts_with($domain, '//')) {
            return $domain;
        }

        return '//' . rtrim($domain, '/') . '/';
    }
    //@gen:end customer_code_here
}