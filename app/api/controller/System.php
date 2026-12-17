<?php
/**
 * api 系统与元数据接口
 * ============================================================================
 * 公开（无需 JWT）的三条"进门"接口：
 *   · GET /api/system/health   —— 存活/依赖检查（负载均衡与 Agent 自检用）；
 *   · GET /api/system/catalog  —— 全部枚举与契约（内容类型/区块参数/区块动效/骨架/主题/区域）；
 *   · GET /api/system/openapi  —— OpenAPI 3.1 文档（机器可读）。
 *
 * 只暴露"作品形状"，不暴露站点数据、密钥、账号，因此可以匿名访问。
 *
 * @author guangtui
 */

namespace app\api\controller;

use app\api\service\SiteApiService;
use base\ApiProduct;
use think\facade\Db;

class System extends Common
{
    /**
     * 健康检查
     *
     * GET /api/system/health
     *
     * @return \think\response\Json
     */
    public function health()
    {
        $checks = [];

        try {
            $siteCount = Db::name('site')->whereNull('delete_time')->count();
            $checks['database'] = ['ok' => true, 'sites' => $siteCount];
        } catch (\Throwable $e) {
            $checks['database'] = ['ok' => false, 'msg' => app()->isDebug() ? $e->getMessage() : '数据库连接失败'];
        }

        $jwtSecret = (string) app_cfg(null, 'jwt_secret', '');
        $checks['jwt'] = [
            'ok'         => strlen($jwtSecret) >= 32,
            'configured' => $jwtSecret !== '',
            'hint'       => strlen($jwtSecret) >= 32 ? '' : 'jwt_secret 至少需要 32 字节',
        ];

        $dirs = [
            'runtime'        => root_path() . 'runtime',
            'public_uploads' => public_path() . 'uploads',
        ];
        foreach ($dirs as $name => $dir) {
            $item = ['ok' => is_dir($dir) ? is_writable($dir) : false];
            // 2026-12-02：本接口**匿名可访问**（给 LB/监控探活），不回绝对路径 ——
            // 对外公布目录结构没有任何运维收益，只有信息泄露风险。
            // 调试环境仍带 path，方便本地排查。
            if (app()->isDebug()) {
                $item['path'] = $dir;
            }
            $checks['writable_' . $name] = $item;
        }

        $ok = true;
        foreach ($checks as $check) {
            if (isset($check['ok']) && !$check['ok']) {
                $ok = false;
            }
        }

        return json([
            'status' => $this->successCode,
            'msg'    => $ok ? 'ok' : '部分依赖不可用',
            'data'   => [
                'ok'         => $ok,
                'app'        => 'api',
                'version'    => '1.0.0',
                'server_time' => date('Y-m-d H:i:s'),
                'checks'     => $checks,
            ],
        ]);
    }

    /**
     * 元数据总表
     *
     * GET /api/system/catalog
     *
     * 这是建站前"先看有什么"的唯一入口：内容类型、区块参数契约、区块动效预设、骨架、主题、区域、
     * 状态枚举、URL 约定。AI Agent 应先读它，再写任何内容。
     *
     * @return \think\response\Json
     */
    public function catalog()
    {
        $themes = SiteApiService::themes();
        $themeRows = [];
        foreach ($themes as $key => $def) {
            $themeRows[] = [
                'key'        => (string) $key,
                'skeleton'   => (string) ($def['skeleton'] ?? 'default'),
                'variants'   => (array) ($def['variants'] ?? []),
                'order'      => $def['order'] ?? null,
            ];
        }

        $layouts = SiteApiService::layouts();
        $layoutRows = [];
        foreach ($layouts as $key => $def) {
            $layoutRows[] = [
                'key'     => (string) $key,
                'label'   => (string) ($def['label'] ?? $key),
                'regions' => array_values((array) ($def['regions'] ?? [])),
                'note'    => (string) ($def['note'] ?? ''),
            ];
        }

        return json([
            'status' => $this->successCode,
            'msg'    => 'ok',
            'data'   => [
                'app'            => 'api',
                'api_base'       => '/api',
                'auth_header'    => 'Authorization: <token>（兼容 Bearer <token>）',
                'regions'        => SiteApiService::REGIONS,
                'content_types'  => SiteApiService::contentTypes(),
                'block_types'    => SiteApiService::blockContracts(),
                'block_motions'  => SiteApiService::blockMotions(),
                'layouts'        => $layoutRows,
                'themes'         => $themeRows,
                'content_status' => SiteApiService::CONTENT_STATUS,
                'slug_rule'      => '小写字母/数字/连字符/下划线（正则 [a-z0-9][a-z0-9_-]*），中文请先转拼音',
                'url_rules'      => [
                    'page'    => '/p/{slug}',
                    'content' => '/c/{slug}',
                    'channel' => '/{channel.path}（案例 /cases、新闻 /news、产品 /products…）',
                    'custom_css' => '/Css/site?page={slug}',
                    'custom_js'  => '/Js/site?page={slug}（page 可为 category/detail/search）',
                ],
                'js_scopes' => ['global', 'page', 'category', 'detail', 'search'],
            ],
        ]);
    }

    /**
     * 产品身份与权限模型元数据
     *
     * GET /api/meta
     *
     * 公开接口：先告诉客户端“这是什么产品、有哪些能力、权限档位怎么定义”，
     * 再让客户端读 /system/openapi 的 x-action-key / x-required-site-level；
     * 登录后用 /auth/me 获取当前账号的实际站点档位与超管标记。
     *
     * @return \think\response\Json
     */
    public function meta()
    {
        return json([
            'status' => $this->successCode,
            'msg'    => 'ok',
            'data'   => [
                'product'          => ApiProduct::info(),
                'features'         => ApiProduct::features(),
                'permission_model' => ApiProduct::permissionModel(),
                'endpoints'        => ApiProduct::endpoints(),
                'errors'           => ApiProduct::errorModel(),
            ],
        ]);
    }

    /**
     * OpenAPI 文档
     *
     * GET /api/system/openapi
     *
     * @return \think\response\Json
     */
    public function openapi()
    {
        $file = root_path() . 'app' . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . 'openapi.json';
        if (!is_file($file)) {
            return json(['status' => $this->errorCode, 'msg' => 'OpenAPI 文档尚未生成']);
        }

        $doc = json_decode((string) file_get_contents($file), true);
        if (!is_array($doc)) {
            return json(['status' => $this->errorCode, 'msg' => 'OpenAPI 文档不是合法 JSON']);
        }

        return json($doc);
    }
}
