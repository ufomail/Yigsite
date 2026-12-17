<?php
namespace base;

use app\api\service\SiteGrantService;

/**
 * API 产品身份与权限模型元数据
 * ============================================================================
 * 回答三个问题：
 *   1. 当前是什么产品（code/name/edition/version/deployment）；
 *   2. 当前产品支持哪些能力（features）；
 *   3. 站点授权档位与能力语义（permission_model）。
 *
 * 开源单站版与 SaaS 版共用同一接口契约；差异由常量与部署形态声明。
 *
 * @author guangtui
 */
final class ApiProduct
{
    /** 产品标识（机器可读） */
    public const CODE = 'yigsite';

    /** 产品名称 */
    public const NAME = '艺个站 Yigsite';

    /** 版本形态：单站社区版 */
    public const EDITION = 'community';

    /** API 元数据契约版本 */
    public const API_VERSION = '1.0';

    /**
     * 产品身份
     */
    public static function info(): array
    {
        return [
            'code'        => self::CODE,
            'name'        => self::NAME,
            'edition'     => self::EDITION,
            'version'     => (string) \app\BaseController::VERSION,
            'api_version' => self::API_VERSION,
            'deployment'  => [
                'mode'    => 'single-site',
                'storage' => 'sqlite',
                'tenancy' => 'single-tenant',
            ],
        ];
    }

    /**
     * 产品能力清单
     */
    public static function features(): array
    {
        return [
            'sites.single',
            'sites.grant',
            'sites.publish',
            'sites.releases',
            'sites.domains',
            'site.media',
            'api.node_guard_optional',
        ];
    }

    /**
     * 站点授权档位与能力模型
     */
    public static function permissionModel(): array
    {
        return [
            'site_levels' => [
                ['value' => SiteGrantService::L_READ, 'key' => 'read', 'name' => '只读', 'capabilities' => self::capabilitiesForLevel(SiteGrantService::L_READ)],
                ['value' => SiteGrantService::L_WRITE, 'key' => 'write', 'name' => '可写', 'capabilities' => self::capabilitiesForLevel(SiteGrantService::L_WRITE)],
                ['value' => SiteGrantService::L_ADMIN, 'key' => 'admin', 'name' => '管理', 'capabilities' => self::capabilitiesForLevel(SiteGrantService::L_ADMIN)],
                ['value' => SiteGrantService::L_SUPER, 'key' => 'super', 'name' => '仅超管', 'capabilities' => self::capabilitiesForLevel(SiteGrantService::L_SUPER)],
            ],
            'notes' => [
                'capabilities' => '站点级粗粒度能力摘要；逐接口所需档位以 OpenAPI 的 x-required-site-level 为准',
                'openapi'      => 'GET /api/system/openapi 的每个操作带 x-action-key / x-required-site-level',
                'super'        => '超管不受站点授权限制',
            ],
        ];
    }

    /**
     * 产品公开入口
     */
    public static function endpoints(): array
    {
        return [
            'meta'    => '/api/meta',
            'login'   => '/api/auth/login',
            'me'      => '/api/auth/me',
            'can'     => '/api/auth/can',
            'openapi' => '/api/system/openapi',
            'catalog' => '/api/system/catalog',
            'health'  => '/api/system/health',
        ];
    }

    /**
     * 统一错误码模型
     */
    public static function errorModel(): array
    {
        return [
            'envelope' => '{status,msg,code?,data?}',
            'codes'    => [
                'AUTH_REQUIRED'       => '未携带 token',
                'TOKEN_INVALID'       => 'token 无效、过期或已注销',
                'ACCOUNT_UNAVAILABLE' => '账号不存在、已停用或已删除',
                'SITE_FORBIDDEN'      => '站点不存在或当前账号无该站点访问权',
                'SITE_LEVEL_REQUIRED' => '站点授权档位不足（data 带 required_level/current_level）',
                'NODE_FORBIDDEN'      => 'api_node_guard 开启时角色节点不足',
                'SUPER_ONLY'          => '该操作仅限超级管理员',
                'ACTION_UNKNOWN'      => '动作未在站点授权等级表登记',
            ],
        ];
    }

    /**
     * 单站版无租户概念；统一返回 null，便于客户端三产品共用同一响应结构。
     *
     * @param string $uid
     * @return array|null
     */
    public static function tenantInfo(string $uid): ?array
    {
        return null;
    }

    /**
     * 单站版无套餐门禁，API 恒可用。
     *
     * @param string $uid
     * @return bool
     */
    public static function apiEnabled(string $uid = ''): bool
    {
        return true;
    }

    /**
     * 某站点档位的粗粒度能力摘要
     */
    public static function siteCapabilities(int $level, bool $isSuper = false): array
    {
        if ($isSuper) {
            $level = SiteGrantService::L_ADMIN;
        }

        return self::capabilitiesForLevel($level);
    }

    /**
     * 账号级能力
     */
    public static function globalCapabilities(bool $isSuper): array
    {
        return $isSuper ? ['site.create', 'theme.write'] : [];
    }

    /**
     * 档位 → 能力摘要
     */
    private static function capabilitiesForLevel(int $level): array
    {
        switch ($level) {
            case SiteGrantService::L_READ:
                return ['read'];
            case SiteGrantService::L_WRITE:
                return ['read', 'write'];
            case SiteGrantService::L_ADMIN:
                return ['read', 'write', 'publish', 'site.settings', 'domain', 'site.delete'];
            case SiteGrantService::L_SUPER:
                return ['read', 'write', 'publish', 'site.settings', 'domain', 'site.delete', 'site.create', 'theme.write'];
            default:
                return [];
        }
    }
}
