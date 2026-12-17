<?php
/**
 * 同步 api OpenAPI 权限元数据
 * ============================================================================
 * 用法：php tools/sync-openapi-perms.php [项目根目录]
 * 被 tools/gen-siteapi-openapi.php 在生成 JSON 后调用，幂等。
 *
 * 做三件事：
 *   1. 给路由表里每个操作补 x-action-key（控制器/动作，小写）；
 *   2. 按 SiteGrantService::LEVELS 补 x-required-site-level（read/write/admin/super）；
 *   3. 路由表已有但 OpenAPI 漏写的接口，按最小合法声明补进文档（接口目录完整）。
 *
 * 说明：OpenAPI 的所有 path 以 / 开头；路由表里的 `:param` 转成 `{param}`。
 * 新增路由后重新生成 OpenAPI 即可自动获得权限元数据。
 *
 * @author guangtui
 */

/**
 * 执行同步
 *
 * @param string $root 项目根目录
 * @return array{paths:int,operations:int}
 */
function sync_openapi_perms(string $root): array
{
    $root       = rtrim($root, '/\\');
    $routeFile  = $root . '/app/api/route/route.php';
    $openapiFile = $root . '/app/api/openapi.json';
    $serviceFile = $root . '/app/api/service/SiteGrantService.php';

    $routeSrc   = (string) file_get_contents($routeFile);
    $serviceSrc = (string) file_get_contents($serviceFile);

    // 档位常量
    $levels = [];
    if (preg_match_all('/(?:public|private|protected) const (L_\w+)\s*=\s*(\d+);/', $serviceSrc, $mm, PREG_SET_ORDER)) {
        foreach ($mm as $row) {
            $levels[$row[1]] = (int) $row[2];
        }
    }

    // 动作 → 所需档位
    $actionLevels = [];
    if (preg_match_all("/'([a-z0-9_]+\\/[a-z0-9_]+)'\\s*=>\\s*self::(L_\\w+)/", $serviceSrc, $mm, PREG_SET_ORDER)) {
        foreach ($mm as $row) {
            $actionLevels[$row[1]] = $levels[$row[2]] ?? 0;
        }
    }
    $levelKeys = [1 => 'read', 2 => 'write', 3 => 'admin', 9 => 'super'];

    // 路由表 → 方法/路径/动作
    $routes = [];
    if (preg_match_all("/\\\$(get|post|put|delete)\\('([^']*)',\\s*'([^']+)'\\)/", $routeSrc, $mm, PREG_SET_ORDER)) {
        foreach ($mm as $row) {
            $method = strtolower($row[1]);
            $path   = (string) preg_replace_callback('/:([A-Za-z0-9_\-]+)/', static fn($m) => '{' . $m[1] . '}', $row[2]);
            if ($path === '' || $path === '/') {
                $path = '/';
            } elseif ($path[0] !== '/') {
                $path = '/' . $path;
            }
            $routes[$method . ' ' . $path] = [
                'method' => $method,
                'path'   => $path,
                'action' => strtolower($row[3]),
            ];
        }
    }

    $doc = json_decode((string) file_get_contents($openapiFile), true);
    if (!is_array($doc) || !isset($doc['paths']) || !is_array($doc['paths'])) {
        throw new RuntimeException('openapi.json 无法解析');
    }

    // 缺失接口的兜底中文摘要（其余用 action + 兼容入口）
    $summaryMap = [
        'system/meta'      => '产品身份与权限模型元数据',
        'authapi/can'      => '操作权限预检',
        'site/releases'    => '发布快照列表',
        'site/release'     => '发布快照详情',
        'site/releasediff' => '发布快照与当前差异',
        'site/rollback'    => '回滚到发布快照',
        'site/deleterelease' => '删除发布快照',
    ];
    $tagMap = [
        'site' => '站点', 'page' => '页面', 'block' => '区块', 'content' => '内容',
        'menu' => '菜单', 'css' => 'CSS', 'js' => 'JS', 'recycle' => '回收站',
        'upload' => '上传', 'system' => '系统', 'authapi' => '认证',
    ];
    $publicActions = ['system/meta', 'authapi/login'];

    foreach ($routes as $key => $info) {
        $method = $info['method'];
        $path   = $info['path'];
        $action = $info['action'];
        $op     = $doc['paths'][$path][$method] ?? null;

        if ($op === null) {
            // 最小合法声明：路径参数/认证/统一响应
            $op = [
                'tags'        => [$tagMap[explode('/', $action)[0]] ?? '其他'],
                'summary'     => $summaryMap[$action] ?? ($action . '（兼容入口）'),
                'description' => in_array($action, ['system/meta', 'authapi/can'], true)
                    ? ''
                    : '路由表已有、由 OpenAPI 权限元数据同步脚本自动补充的接口声明；详细字段以对应控制器/技能文档为准。',
                'security'    => in_array($action, $publicActions, true) ? [] : [['bearerAuth' => []]],
                'responses'   => [
                    '200' => [
                        'description' => '统一信封；业务成功 status=200，业务失败 status=201',
                        'content'     => [
                            'application/json' => [
                                'schema' => ['$ref' => '#/components/schemas/Envelope'],
                            ],
                        ],
                    ],
                ],
            ];

            if ($action === 'authapi/can') {
                $op['requestBody'] = [
                    'required' => true,
                    'content'  => [
                        'application/json' => [
                            'schema'  => ['type' => 'object', 'additionalProperties' => true],
                            'example' => ['site' => 'kesui', 'action' => 'page/update'],
                        ],
                    ],
                ];
            }

            if (preg_match_all('/\{([^}]+)\}/', $path, $pm)) {
                $params = [];
                foreach ($pm[1] as $name) {
                    $params[] = [
                        'name'     => $name,
                        'in'       => 'path',
                        'required' => true,
                        'schema'   => ['type' => 'string'],
                    ];
                }
                if ($params !== []) {
                    $op['parameters'] = $params;
                }
            }

            $doc['paths'][$path][$method] = $op;
        }

        // 统一权限标记：所有操作有 action-key；有等级表再加 required-site-level
        $doc['paths'][$path][$method]['x-action-key'] = $action;
        if (isset($actionLevels[$action])) {
            $doc['paths'][$path][$method]['x-required-site-level'] = $levelKeys[$actionLevels[$action]] ?? (string) $actionLevels[$action];
        }
    }

    $doc['info']['x-api-meta'] = '/api/meta';
    $doc['info']['x-permission-fields'] = ['x-action-key', 'x-required-site-level'];

    // 统一错误信封说明（不删除旧字段，保持向后兼容）
    if (isset($doc['components']['schemas']['Envelope']['properties'])
        && is_array($doc['components']['schemas']['Envelope']['properties'])) {
        $props = &$doc['components']['schemas']['Envelope']['properties'];
        $props['code'] = [
            'type'        => 'string',
            'description' => '统一机器错误码；详见 GET /api/meta 的 errors.codes',
        ];
        if (isset($props['data'])) {
            $props['data']['description'] = '业务数据；权限失败时可能是 {required_level,current_level,...} 等上下文';
        }
        unset($props);
    }

    $json = json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if ($json === false) {
        throw new RuntimeException('OpenAPI JSON 编码失败：' . json_last_error_msg());
    }
    file_put_contents($openapiFile, $json . "\n");

    $operations = 0;
    foreach ($doc['paths'] as $methods) {
        foreach (['get', 'post', 'put', 'delete', 'patch'] as $m) {
            if (isset($methods[$m])) {
                $operations++;
            }
        }
    }

    return ['paths' => count($doc['paths']), 'operations' => $operations];
}

// 独立执行：php tools/sync-openapi-perms.php [root]
if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $root = $argv[1] ?? dirname(__DIR__);
    $stat = sync_openapi_perms($root);
    echo 'synced ' . $root . '（' . $stat['paths'] . ' 条路径 / ' . $stat['operations'] . ' 个操作）' . PHP_EOL;
}
