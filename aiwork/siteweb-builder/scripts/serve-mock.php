#!/usr/bin/env php
<?php
/**
 * 站群 API 演练服务（mock，仅用于契约联调与流程演练）
 * ============================================================================
 * 为什么存在：
 *   技能的接入路径是「平台方给 API 根 + 账号」。当执行环境里既没有 API 根、
 *   也没有账号，且本机没有站群代码时，Agent 过去只能手写"看起来像响应"的
 *   JSON 交差 —— 这是被明确判定为「编事实」的失败模式。
 *   本脚本提供一个**契约一致、真实读写、可被 curl 打到**的最小服务，让
 *   doctor → catalog → apply(dry_run) → import → schedule → publish 整条链路
 *   可以在无外网、无凭证的环境里**真实执行一遍**。
 *
 * 硬边界（违反即返工）：
 *   1) 本服务产出的任何数字都**只能**标 evidence_level=mock / delivery_state=rehearsal；
 *   2) 不得把 mock 回执写进 site-audit.json 等生产证据位；
 *   3) 不得把 mock 结果对外表述为"已建站 / 已上线 / 已验收"；
 *   4) 真实上线验收必须在 E0（平台方 API）上重跑同一套命令。
 *
 * 用法：
 *   php -S 127.0.0.1:9099 scripts/serve-mock.php
 *   # 或指定状态文件（多个演练并存时）
 *   GT_MOCK_STATE=/tmp/mock.json php -S 127.0.0.1:9099 scripts/serve-mock.php
 *
 * 契约：与 references/api-reference.md 对齐的子集（信封 {"status","msg","data"}，
 *       成功 status="200"，业务失败 status="201"）；账号只要非空即通过登录，
 *       返回固定演示 token `mock-token`。
 *
 * @author guangtui
 */

// 状态文件：默认放系统临时目录（不污染技能包）；可用 GT_MOCK_STATE 覆盖
$STATE_FILE = getenv('GT_MOCK_STATE') ?: (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siteweb-mock-state.json');

/**
 * 读取状态；不存在时初始化一个"空站"（不预置首页，便于演示从零建站）
 */
function state_load(string $file): array
{
    if (is_file($file)) {
        $j = json_decode((string) file_get_contents($file), true);
        if (is_array($j)) {
            return $j + state_default();
        }
    }
    return state_default();
}

function state_default(): array
{
    return [
        'meta'       => ['mock' => true, 'created_at' => date('c'), 'schema' => 1],
        'seq'        => 0,
        'sites'      => [
            // 预置一个演示站：有 code 无内容，用来验证"先读后写"和 health 的 error 分支
            ['id' => 1, 'code' => 'demo', 'name' => '演示站', 'status' => 1,
             'seo_title' => '演示站', 'seo_description' => '', 'domain' => '', 'icp' => '', 'extra' => []],
        ],
        'pages'      => [],
        'blocks'     => [],
        'placements' => [],
        'contents'   => [],
        'categories' => [],
        'menus'      => [],
        'css'        => [],
        'js'         => [],
        'publishes'  => [],
    ];
}

function state_save(string $file, array $st): void
{
    $dir = dirname($file);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    file_put_contents($file, json_encode($st, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
}

function next_id(array &$st): int
{
    $st['seq'] = (int) ($st['seq'] ?? 0) + 1;
    return $st['seq'];
}

/** 统一信封输出 */
function out($data = null, string $status = '200', string $msg = 'ok', int $http = 200): void
{
    http_response_code($http);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['status' => $status, 'msg' => $msg, 'data' => $data],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fail(string $msg, string $status = '201', int $http = 200): void
{
    out(null, $status, $msg, $http);
}

function body_json(): array
{
    $raw = (string) file_get_contents('php://input');
    $j   = json_decode($raw, true);
    return is_array($j) ? $j : [];
}

/** 认证：mock 只认"非空 Bearer"，固定 token，便于脚本复用 */
function require_auth(): void
{
    $auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    if (!preg_match('/^Bearer\s+\S+/i', $auth)) {
        fail('token不能为空', '201', 401);
    }
}

function find_site(array $st, string $key): ?array
{
    foreach ($st['sites'] as $s) {
        if ((string) $s['id'] === (string) $key || (string) $s['code'] === (string) $key) {
            return $s;
        }
    }
    return null;
}

/**
 * 分类目录：与真实 GET /system/catalog 同形。
 * 注意结构：content_types / block_types 都是**关联数组**（key = 类型名或类型 id），
 * 不是 [{block_type:...}] 那种对象列表 —— 2026-12-15 用真实 9098 的 catalog 核对过。
 */
function catalog(): array
{
    return [
        'app'      => 'api',
        'api_base' => 'mock',
        'auth_header' => 'Authorization: Bearer <token>',
        'content_types' => [
            '1' => ['label' => '案例', 'channel' => ['path' => '/cases', 'name' => '案例'], 'list_block' => 'case-list'],
            '2' => ['label' => '新闻', 'channel' => ['path' => '/news', 'name' => '新闻'], 'list_block' => 'news-list'],
            '3' => ['label' => '产品', 'channel' => ['path' => '/products', 'name' => '产品'], 'list_block' => 'content-list'],
            '4' => ['label' => '资料', 'channel' => ['path' => '/docs', 'name' => '资料'], 'list_block' => 'download'],
        ],
        'layouts'  => [
            ['key' => 'default', 'name' => '跟随主题'],
            ['key' => 'full-width', 'name' => '全宽'],
            ['key' => 'landing', 'name' => '落地页'],
        ],
        'themes'   => [
            ['key' => 'expo', 'skeleton' => 'default', 'variants' => ['hero' => 'center', 'nav' => 'sticky'], 'order' => null],
            ['key' => 'corporate', 'skeleton' => 'default', 'variants' => ['hero' => 'left', 'nav' => 'static'], 'order' => null],
        ],
        'block_types' => [
            'hero' => [
                'label'  => '主视觉',
                'fields' => [
                    ['key' => 'title', 'label' => '主标题', 'type' => 'text', 'required' => 1],
                    ['key' => 'subtitle', 'label' => '副标题', 'type' => 'textarea'],
                ],
                'items'     => ['label' => '按钮', 'fields' => [['key' => 'text'], ['key' => 'url']]],
                'items_key' => 'ctas',
            ],
            'rich-text' => [
                'label'  => '富文本',
                'fields' => [
                    ['key' => 'title', 'label' => '标题（可空）', 'type' => 'text'],
                    ['key' => 'html', 'label' => '正文 HTML', 'type' => 'textarea'],
                ],
            ],
            'feature-grid' => [
                'label'  => '特性墙',
                'fields' => [['key' => 'title', 'label' => '标题', 'type' => 'text']],
                'items'     => ['label' => '卡片', 'fields' => [['key' => 'title'], ['key' => 'desc']]],
                'items_key' => 'items',
            ],
            'nav'          => ['label' => '导航', 'fields' => []],
            'faq'          => [
                'label'  => '常见问题',
                'fields' => [['key' => 'title', 'label' => '标题', 'type' => 'text']],
                'items'     => ['label' => '问答', 'fields' => [['key' => 'q'], ['key' => 'a']]],
                'items_key' => 'items',
            ],
            'footer-links' => ['label' => '页脚链接', 'fields' => [['key' => 'title', 'label' => '标题', 'type' => 'text']]],
            'copyright'    => ['label' => '版权', 'fields' => [['key' => 'text', 'label' => '版权文案', 'type' => 'text']]],
            'raw-html'     => ['label' => '自定义 HTML', 'fields' => [['key' => 'html', 'label' => 'HTML', 'type' => 'textarea']]],
            'raw-3d'       => [
                'label'  => '自定义 3D',
                'fields' => [
                    ['key' => 'code', 'label' => 'three.js 代码', 'type' => 'textarea', 'required' => true],
                    ['key' => 'height', 'label' => '画布高度', 'type' => 'select',
                     'options' => ['360' => '360px', '480' => '480px', '600' => '600px', 'screen' => '整屏']],
                    ['key' => 'css_class', 'label' => '外层 class', 'type' => 'text'],
                ],
            ],
        ],
        'block_motions' => ['presets' => ['fade', 'up', 'words', 'none']],
        'regions'  => ['header', 'banner', 'main', 'aside-left', 'aside-right', 'footer'],
        'content_status' => ['0' => '草稿', '1' => '已发布'],
        'slug_rule' => '[a-z0-9][a-z0-9_-]*',
        'env'      => ['mock' => true],
    ];
}

/**
 * 巡检：按 SKILL.md §10.2 的巡检码逐条真算，不写死分数。
 * 这样"演练"也能验证 agent 会不会读 issues 分支。
 */
function site_health(array $st, array $site): array
{
    $issues = [];
    $add = function (string $code, string $level, string $msg) use (&$issues): void {
        $issues[] = ['code' => $code, 'level' => $level, 'message' => $msg];
    };

    if ((int) ($site['status'] ?? 0) !== 1) {
        $add('SITE_DISABLED', 'error', '站点已停用');
    }

    $pages = array_values(array_filter($st['pages'], fn($p) => (string) $p['site'] === (string) $site['code'] && empty($p['deleted'])));
    if (!$pages) {
        $add('NO_PAGE', 'error', '站点没有任何页面');
    }
    $home = null;
    foreach ($pages as $p) {
        if ((int) ($p['is_home'] ?? 0) === 1) {
            $home = $p;
            break;
        }
    }
    if (!$home) {
        $add('NO_HOME', 'error', '没有首页（is_home=1）');
    }

    $knownTypes = array_keys(catalog()['block_types']);

    if ($home) {
        $placed = array_values(array_filter($st['placements'],
            fn($x) => (string) $x['page_id'] === (string) $home['id'] && (string) $x['region'] === 'main'));
        if (!$placed) {
            $add('HOME_EMPTY', 'error', '首页 main 区没有区块');
        }
        foreach ($st['blocks'] as $b) {
            if ((string) ($b['site'] ?? '') !== (string) $site['code']) {
                continue;
            }
            if (!in_array((string) $b['block_type'], $knownTypes, true)) {
                $add('BLOCK_TYPE_UNKNOWN', 'error', '区块类型不存在：' . $b['block_type']);
            }
        }
        // 导航：header 区是否有 nav 区块
        $navInHeader = false;
        foreach ($st['placements'] as $x) {
            if ((string) $x['page_id'] !== (string) $home['id'] || (string) $x['region'] !== 'header') {
                continue;
            }
            foreach ($st['blocks'] as $b) {
                if ((string) $b['id'] === (string) $x['block_id'] && (string) $b['block_type'] === 'nav') {
                    $navInHeader = true;
                }
            }
        }
        if (!$navInHeader) {
            $add('NO_NAV', 'warning', '首页 header 区没有 nav 区块');
        }
    }

    foreach ($st['contents'] as $c) {
        if ((string) $c['site'] !== (string) $site['code'] || !empty($c['deleted'])) {
            continue;
        }
        if (empty($c['cover'])) {
            $add('CONTENT_COVER', 'warning', '内容缺封面：' . ($c['title'] ?? $c['slug'] ?? ''));
        }
        if (empty($c['summary'])) {
            $add('CONTENT_SUMMARY', 'warning', '内容缺摘要：' . ($c['title'] ?? $c['slug'] ?? ''));
        }
    }

    // 菜单死链：指向不存在页面 slug
    $slugs = array_column($pages, 'slug');
    foreach ($st['menus'] as $m) {
        if ((string) ($m['site'] ?? '') !== (string) $site['code']) {
            continue;
        }
        foreach (($m['items'] ?? []) as $it) {
            $url = (string) ($it['url'] ?? '');
            if (str_starts_with($url, '/p/')) {
                $slug = substr($url, 3);
                if (!in_array($slug, $slugs, true)) {
                    $add('MENU_PAGE_MISSING', 'warning', '菜单死链：' . $url);
                }
            }
        }
    }

    $errors   = count(array_filter($issues, fn($i) => $i['level'] === 'error'));
    $warnings = count(array_filter($issues, fn($i) => $i['level'] === 'warning'));
    $score    = max(0, 100 - $errors * 15 - $warnings * 5);
    $level    = $errors > 0 ? 'error' : ($warnings > 0 ? 'warning' : 'ok');

    return ['site' => $site['code'], 'level' => $level, 'score' => $score,
            'issues' => $issues, 'counts' => ['error' => $errors, 'warning' => $warnings],
            'checked_at' => date('c'), 'mock' => true];
}

/** 首页 HTML：让"能打开首页"在演练环境里也是真实 HTTP 200 + 真实渲染结果 */
function render_home(array $st, array $site): string
{
    $pages = array_values(array_filter($st['pages'],
        fn($p) => (string) $p['site'] === (string) $site['code'] && (int) ($p['is_home'] ?? 0) === 1 && empty($p['deleted'])));
    $home = $pages[0] ?? null;
    $title = $home['seo_title'] ?? ((string) ($site['seo_title'] ?? '') !== '' ? $site['seo_title'] : (string) $site['name']);
    $parts = [];
    if ($home) {
        $placed = array_values(array_filter($st['placements'],
            fn($x) => (string) $x['page_id'] === (string) $home['id'] && (string) $x['region'] === 'main'));
        usort($placed, fn($a, $b) => ((int) ($a['sort'] ?? 0)) <=> ((int) ($b['sort'] ?? 0)));
        foreach ($placed as $x) {
            foreach ($st['blocks'] as $b) {
                if ((string) $b['id'] !== (string) $x['block_id']) {
                    continue;
                }
                $cfg = is_array($b['config'] ?? null) ? $b['config'] : [];
                $parts[] = match ((string) $b['block_type']) {
                    'hero'      => '<section class="hero"><h1>' . e($cfg['title'] ?? $title) . '</h1><p>' . e($cfg['subtitle'] ?? '') . '</p></section>',
                    'rich-text', 'text' => '<section class="rich-text">' . ($cfg['html'] ?? ('<p>' . e($cfg['text'] ?? '') . '</p>')) . '</section>',
                    'feature-grid', 'card-grid' => '<section class="feature-grid">' . implode('', array_map(
                        fn($c) => '<div class="card"><h3>' . e($c['title'] ?? '') . '</h3><p>' . e($c['desc'] ?? '') . '</p></div>',
                        (array) ($cfg['items'] ?? []))) . '</section>',
                    'faq'       => '<section class="faq">' . implode('', array_map(
                        fn($q) => '<details><summary>' . e($q['q'] ?? '') . '</summary><p>' . e($q['a'] ?? '') . '</p></details>',
                        (array) ($cfg['items'] ?? []))) . '</section>',
                    'nav'       => '',
                    default     => '<section class="' . e((string) $b['block_type']) . '"></section>',
                };
            }
        }
    } else {
        $parts[] = '<section class="empty"><h1>站点尚未建首页</h1><p>这是演练服务返回的真实 404 语义：no home page。</p></section>';
    }

    return '<!doctype html><html lang="zh-cn"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . e($title) . '</title>'
        . '<meta name="generator" content="siteweb-builder mock rehearsal server">'
        . '</head><body><header><nav>' . e($site['name']) . '</nav></header>'
        . implode('', $parts)
        . '<footer><p>演练数据（evidence_level=mock），不可作为生产验收证据。</p></footer></body></html>';
}

function e(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * 蓝图 apply：dry_run=1 只算计划，dry_run=0 才落库（与真实接口的幂等语义一致）
 */
function apply_blueprint(array &$st, array $payload): array
{
    $dry      = (int) ($payload['dry_run'] ?? 0) === 1;
    $bp       = $payload['blueprint'] ?? $payload;
    $siteCode = (string) ($bp['site']['code'] ?? $bp['site'] ?? '');
    if ($siteCode === '') {
        fail('蓝图缺少 site.code');
    }

    $site = find_site($st, $siteCode);
    $plan = ['site' => [], 'categories' => [], 'pages' => [], 'blocks' => [], 'menus' => [], 'contents' => []];
    $warnings = [];
    $errors   = [];

    // 站点
    if (!$site) {
        $plan['site']['created'][] = $siteCode;
        if (!$dry) {
            $st['sites'][] = ['id' => next_id($st), 'code' => $siteCode, 'name' => (string) ($bp['site']['name'] ?? $siteCode),
                'status' => 1, 'seo_title' => (string) ($bp['site']['seo_title'] ?? $siteCode),
                'seo_description' => '', 'domain' => '', 'icp' => '', 'extra' => []];
            $site = find_site($st, $siteCode);
        }
    } else {
        $plan['site']['skipped'][] = $siteCode;
    }

    $knownTypes = array_keys(catalog()['block_types']);
    $siteKey    = $dry ? $siteCode : (string) ($site['code'] ?? $siteCode);

    // 分类
    foreach ((array) ($bp['categories'] ?? []) as $c) {
        $slug = (string) ($c['slug'] ?? '');
        if ($slug === '') {
            $errors[] = ['scope' => 'category', 'msg' => '分类缺 slug', 'input' => $c];
            continue;
        }
        $exists = false;
        foreach ($st['categories'] as $x) {
            if ((string) $x['site'] === $siteKey && (string) $x['slug'] === $slug) {
                $exists = true;
            }
        }
        $plan['categories'][$exists ? 'skipped' : 'created'][] = $slug;
        if (!$dry && !$exists) {
            $st['categories'][] = ['id' => next_id($st), 'site' => $siteKey, 'slug' => $slug,
                'name' => (string) ($c['name'] ?? $slug), 'sort' => (int) ($c['sort'] ?? 0)];
        }
    }

    // 页面
    $pageSlugs = [];
    foreach ((array) ($bp['pages'] ?? []) as $p) {
        $slug = (string) ($p['slug'] ?? '');
        if ($slug === '') {
            $errors[] = ['scope' => 'page', 'msg' => '页面缺 slug', 'input' => $p];
            continue;
        }
        // 真实接口要求 title 必填（2026-12-15 干跑核对：缺 title 直接 status=201）
        if ((string) ($p['title'] ?? '') === '') {
            $errors[] = ['scope' => 'page', 'msg' => 'pages[].title 不能为空', 'input' => $slug];
            continue;
        }
        if (isset($pageSlugs[$slug])) {
            $errors[] = ['scope' => 'page', 'msg' => '页面 slug 重复：' . $slug, 'input' => $slug];
            continue;
        }
        $pageSlugs[$slug] = true;

        $existing = null;
        foreach ($st['pages'] as $x) {
            if ((string) $x['site'] === $siteKey && (string) $x['slug'] === $slug && empty($x['deleted'])) {
                $existing = $x;
            }
        }
        $plan['pages'][$existing ? 'updated' : 'created'][] = $slug;
        if (!$dry) {
            if ($existing) {
                foreach ($st['pages'] as &$x) {
                    if ((string) $x['id'] === (string) $existing['id']) {
                        $x['seo_title'] = (string) ($p['seo_title'] ?? $x['seo_title']);
                        $x['is_home']   = (int) ($p['is_home'] ?? $x['is_home'] ?? 0);
                        $x['layout_key'] = (string) ($p['layout_key'] ?? $x['layout_key'] ?? 'default');
                        $x['status']    = (int) ($p['status'] ?? 1);
                    }
                }
                unset($x);
            } else {
                $st['pages'][] = ['id' => next_id($st), 'site' => $siteKey, 'slug' => $slug,
                    'seo_title' => (string) ($p['seo_title'] ?? $p['title'] ?? $slug),
                    'is_home' => (int) ($p['is_home'] ?? 0), 'layout_key' => (string) ($p['layout_key'] ?? 'default'),
                    'status' => (int) ($p['status'] ?? 1)];
            }
        }
    }

    // 区块 + 放置：真实蓝图把 blocks 嵌在 pages[].blocks（也兼容顶层 blocks + page 字段）
    // 2026-12-15 用真实 /sites/apply 干跑核对：顶层 blocks 会被忽略（counts.blocks=0）
    $pendingBlocks = [];
    foreach ((array) ($bp['pages'] ?? []) as $p) {
        $pageSlug = (string) ($p['slug'] ?? '');
        foreach ((array) ($p['blocks'] ?? []) as $b) {
            $pendingBlocks[] = [$b, $pageSlug];
        }
    }
    foreach ((array) ($bp['blocks'] ?? []) as $b) {
        $pendingBlocks[] = [$b, (string) ($b['page'] ?? $b['page_slug'] ?? '')];
    }

    $pageIdOf = function (array &$st, string $siteKey, string $slug) {
        foreach ($st['pages'] as $x) {
            if ((string) $x['site'] === $siteKey && (string) $x['slug'] === $slug && empty($x['deleted'])) {
                return $x['id'];
            }
        }
        return null;
    };

    foreach ($pendingBlocks as $pair) {
        [$b, $pageSlug] = $pair;
        $key  = (string) ($b['block_key'] ?? '');
        $type = (string) ($b['block_type'] ?? '');
        if ($key === '') {
            $errors[] = ['scope' => 'block', 'msg' => '区块缺 block_key', 'input' => $b];
            continue;
        }
        if (!in_array($type, $knownTypes, true)) {
            // 与真实接口一致：未知区块类型是硬错，dry_run 也必须报出来
            $errors[] = ['scope' => 'block', 'msg' => '未知区块类型：' . $type, 'input' => $key];
            continue;
        }
        $exists = false;
        foreach ($st['blocks'] as $x) {
            if ((string) $x['site'] === $siteKey && (string) $x['block_key'] === $key) {
                $exists = true;
            }
        }
        $plan['blocks'][$exists ? 'updated' : 'created'][] = $key;
        if (!$dry && !$exists) {
            $pageId = $pageIdOf($st, $siteKey, $pageSlug);
            $bid    = next_id($st);
            $st['blocks'][] = ['id' => $bid, 'site' => $siteKey, 'block_key' => $key,
                'block_type' => $type, 'config' => (array) ($b['config'] ?? [])];
            if ($pageId !== null) {
                $st['placements'][] = ['id' => next_id($st), 'page_id' => $pageId, 'block_id' => $bid,
                    'region' => (string) ($b['region'] ?? 'main'), 'parent_id' => 0, 'sort' => (int) ($b['sort'] ?? 0)];
            }
        }
    }

    // 菜单：真实接口把 menus 当**关联数组** {header: {...}, footer: {...}}，
    // 键就是位置；写成列表会报 "未知位置：0"（2026-12-15 干跑核对）
    foreach ((array) ($bp['menus'] ?? []) as $pos => $m) {
        $position = is_int($pos) ? (string) ($m['position'] ?? '') : (string) $pos;
        if (!in_array($position, ['header', 'footer'], true)) {
            $errors[] = ['scope' => 'menu', 'msg' => 'menus 只支持 header / footer，未知位置：' . $position, 'input' => $position];
            continue;
        }
        $plan['menus']['created'][] = $position;
        if (!$dry) {
            $st['menus'][] = ['id' => next_id($st), 'site' => $siteKey,
                'position' => $position, 'items' => (array) ($m['items'] ?? $m)];
        }
    }

    if ($dry) {
        $counts = [];
        foreach ($plan as $k => $v) {
            foreach ($v as $act => $list) {
                $counts[$k][$act] = count($list);
            }
        }
        return ['dry_run' => 1, 'status' => 'dry_run', 'plan' => $plan, 'counts' => $counts,
                'warnings' => $warnings, 'errors' => $errors, 'mock' => true, 'checked_at' => date('c')];
    }

    state_save($GLOBALS['STATE_FILE'], $st);
    return ['dry_run' => 0, 'status' => 'applied', 'applied' => $plan,
            'warnings' => $warnings, 'errors' => $errors, 'mock' => true, 'applied_at' => date('c')];
}

function import_contents(array &$st, array $site, array $payload): array
{
    $dry         = (int) ($payload['dry_run'] ?? 0) === 1;
    $items       = (array) ($payload['items'] ?? $payload['contents'] ?? []);
    $defaultType = $payload['type'] ?? null;
    $types       = catalog()['content_types'];

    $res     = [];
    $created = 0;
    $updated = 0;
    $skipped = 0;
    $failed  = 0;

    foreach ($items as $i => $it) {
        $slug  = (string) ($it['slug'] ?? '');
        $title = (string) ($it['title'] ?? '');
        // 真实接口要求 type 必须是 content_types 的键（数字字符串），
        // 传 "news" 会报「内容类型不存在：0」（2026-12-15 干跑核对）
        $type  = (string) ($it['type'] ?? $defaultType ?? '');
        $err   = '';
        $exists = false;

        if ($type === '') {
            $err = '内容类型不存在：0';
        } elseif (!isset($types[$type])) {
            $err = '内容类型不存在：' . $type;
        } elseif ($slug === '') {
            $err = '缺 slug';
        } elseif (!preg_match('/^[a-z0-9][a-z0-9_-]*$/', $slug)) {
            $err = 'slug 只允许 [a-z0-9][a-z0-9_-]*';
        } elseif ($title === '') {
            $err = '缺 title';
        } else {
            foreach ($st['contents'] as $c) {
                if ((string) $c['site'] === (string) $site['code'] && (string) $c['slug'] === $slug && empty($c['deleted'])) {
                    $exists = true;
                }
            }
        }

        if ($err !== '') {
            $failed++;
            $res[] = ['kind' => 'content', 'index' => $i, 'ok' => false, 'msg' => $err, 'slug' => $slug];
            continue;
        }

        $id = null;
        if ($exists) {
            $updated++;
        } else {
            $created++;
        }
        if (!$dry) {
            if ($exists) {
                foreach ($st['contents'] as &$c) {
                    if ((string) $c['site'] === (string) $site['code'] && (string) $c['slug'] === $slug) {
                        $c['type']       = $type;
                        $c['title']      = $title;
                        $c['summary']    = (string) ($it['summary'] ?? $c['summary']);
                        $c['cover']      = (string) ($it['cover'] ?? $c['cover']);
                        $c['publish_at'] = (string) ($it['publish_at'] ?? $c['publish_at']);
                        $id = $c['id'];
                    }
                }
                unset($c);
            } else {
                $id = next_id($st);
                $st['contents'][] = ['id' => $id, 'site' => (string) $site['code'], 'type' => $type,
                    'slug' => $slug, 'title' => $title, 'summary' => (string) ($it['summary'] ?? ''),
                    'cover' => (string) ($it['cover'] ?? ''), 'status' => (int) ($it['status'] ?? 1),
                    'publish_at' => (string) ($it['publish_at'] ?? ''), 'created_at' => date('c')];
            }
        }
        $res[] = ['kind' => 'content', 'index' => $i, 'ok' => true,
                  'status' => $exists ? 'would_update' : 'would_create', 'slug' => $slug, 'id' => $id];
    }

    if (!$dry) {
        state_save($GLOBALS['STATE_FILE'], $st);
    }

    return ['dry_run' => $dry ? 1 : 0, 'mode' => 'upsert',
            'summary' => ['created' => $created, 'updated' => $updated, 'skipped' => $skipped, 'failed' => $failed],
            'results' => $res, 'mock' => true];
}

// ---------------------------------------------------------------------------
// 路由
// ---------------------------------------------------------------------------
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$path   = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
$GLOBALS['STATE_FILE'] = $STATE_FILE;

// 非 /api 走前台页面（首页/详情），模拟整页渲染
if (!str_starts_with($path, '/api')) {
    $st   = state_load($STATE_FILE);
    $site = find_site($st, $_GET['site'] ?? 'demo') ?? $st['sites'][0];
    header('Content-Type: text/html; charset=utf-8');
    if ($path === '/' || $path === '/index.html') {
        echo render_home($st, $site);
        exit;
    }
    if (preg_match('#^/(p|c)/([a-z0-9_-]+)$#', $path, $m)) {
        $slug = $m[2];
        $content = null;
        foreach ($st['contents'] as $c) {
            if ((string) $c['slug'] === $slug && (string) $c['site'] === (string) $site['code']) {
                $content = $c;
            }
        }
        if ($m[1] === 'p') {
            // 页面：直接给 200 的空壳（演练环境不渲染内页版式）
            echo '<!doctype html><html lang="zh-cn"><head><meta charset="utf-8"><title>'
                . e($slug) . '</title></head><body><h1>' . e($slug) . '</h1></body></html>';
            exit;
        }
        if ($content) {
            echo '<!doctype html><html lang="zh-cn"><head><meta charset="utf-8"><title>'
                . e((string) $content['title']) . '</title></head><body><article><h1>'
                . e((string) $content['title']) . '</h1><p>' . e((string) $content['summary']) . '</p>'
                . '</article></body></html>';
            exit;
        }
        http_response_code(404);
        echo '<!doctype html><html><head><meta charset="utf-8"><title>404</title></head><body>内容不存在</body></html>';
        exit;
    }
    http_response_code(404);
    echo '<!doctype html><html><head><meta charset="utf-8"><title>404</title></head><body>页面不存在</body></html>';
    exit;
}

$api = substr($path, 4); // 去掉 /api
$api = '/' . ltrim($api, '/');

// 公开端点
if ($method === 'GET' && ($api === '/system/health' || $api === '/system/health/')) {
    $writable = is_writable(dirname($STATE_FILE));
    out(['db' => true, 'jwt' => true, 'writable' => $writable, 'version' => 'mock-1',
         'mock' => true, 'time' => date('c'), 'state_file' => basename($STATE_FILE)]);
}

if ($method === 'GET' && $api === '/system/catalog') {
    out(catalog());
}

if ($method === 'GET' && $api === '/system/openapi') {
    out(['openapi' => '3.1.0', 'info' => ['title' => 'siteweb mock rehearsal API', 'version' => 'mock-1'],
         'note' => '演练服务只实现契约子集，见 references/api-reference.md']);
}

// 登录：账号非空即通过（演练环境不校验口令）
if ($method === 'POST' && $api === '/auth/login') {
    $b = body_json();
    if (trim((string) ($b['username'] ?? '')) === '' || trim((string) ($b['password'] ?? '')) === '') {
        fail('账号或口令不能为空');
    }
    $st = state_load($STATE_FILE);
    out(['token' => 'mock-token', 'user' => ['id' => 1, 'username' => (string) $b['username'], 'role' => 'mock'],
         'sites' => $st['sites'], 'mock' => true]);
}

// 以下需要认证
require_auth();
$st = state_load($STATE_FILE);

if ($method === 'GET' && $api === '/auth/me') {
    out(['id' => 1, 'username' => 'mock-user', 'role' => 'mock', 'sites' => $st['sites'], 'mock' => true]);
}

if ($method === 'GET' && ($api === '/sites' || $api === '/sites/')) {
    out(['items' => $st['sites'], 'total' => count($st['sites']), 'mock' => true]);
}

if ($method === 'POST' && $api === '/sites/apply') {
    $payload = body_json();
    out(apply_blueprint($st, $payload));
}

// /sites/{site}/...
if (preg_match('#^/sites/([a-zA-Z0-9_-]+)(/.*)?$#', $api, $m)) {
    $site = find_site($st, $m[1]);
    if (!$site) {
        fail('站点不存在或已删除：' . $m[1]);
    }
    $rest = $m[2] ?: '/';

    if ($method === 'GET' && $rest === '/health') {
        out(site_health($st, $site));
    }

    if ($method === 'GET' && $rest === '/context') {
        $code = (string) $site['code'];
        $pick = fn(array $rows) => array_values(array_filter($rows, fn($r) => (string) ($r['site'] ?? '') === $code));
        out([
            'site'       => $site,
            'pages'      => $pick($st['pages']),
            'blocks'     => $pick($st['blocks']),
            'categories' => $pick($st['categories']),
            'contents'   => $pick($st['contents']),
            'menus'      => $pick($st['menus']),
            'css'        => $pick($st['css']),
            'js'         => $pick($st['js']),
            'mock'       => true,
        ]);
    }

    if ($method === 'GET' && $rest === '/schedule') {
        $code    = (string) $site['code'];
        $now     = date('Y-m-d H:i:s');
        $pending = [];
        $due     = [];
        foreach ($st['contents'] as $c) {
            if ((string) $c['site'] !== $code || !empty($c['deleted'])) {
                continue;
            }
            $at = (string) ($c['publish_at'] ?? '');
            if ($at === '') {
                continue;
            }
            if ($at > $now) {
                $pending[] = $c;
            } else {
                $due[] = $c;
            }
        }
        out(['site' => $code, 'now' => $now,
             'counts' => ['pending' => count($pending), 'due' => count($due), 'total' => count($pending) + count($due)],
             'pending' => $pending, 'due' => $due, 'mock' => true]);
    }

    if ($method === 'POST' && $rest === '/schedule/run') {
        $code = (string) $site['code'];
        $now  = date('Y-m-d H:i:s');
        $due  = [];
        foreach ($st['contents'] as $c) {
            if ((string) $c['site'] === $code && (string) ($c['publish_at'] ?? '') !== '' && (string) $c['publish_at'] <= $now) {
                $due[] = ['id' => $c['id'], 'slug' => $c['slug'], 'publish_at' => $c['publish_at']];
            }
        }
        out(['site' => $code, 'ran_at' => $now, 'released' => $due, 'released_count' => count($due),
             'cache_purged' => true, 'mock' => true]);
    }

    if ($method === 'GET' && $rest === '/contents') {
        $code = (string) $site['code'];
        $rows = array_values(array_filter($st['contents'], fn($c) => (string) $c['site'] === $code && empty($c['deleted'])));
        if (($_GET['due'] ?? '') === 'pending') {
            $now  = date('Y-m-d H:i:s');
            $rows = array_values(array_filter($rows, fn($c) => (string) ($c['publish_at'] ?? '') > $now));
        }
        out(['items' => $rows, 'total' => count($rows), 'mock' => true]);
    }

    if ($method === 'POST' && $rest === '/contents/import') {
        out(import_contents($st, $site, body_json()));
    }

    if ($method === 'POST' && $rest === '/publish') {
        $code = (string) $site['code'];
        $health = site_health($st, $site);
        // 与真实后端一致：有 error 级巡检码不允许发布
        if ($health['level'] === 'error') {
            fail('发布被拒绝：health 存在 error 级问题（' . implode(',',
                array_column(array_filter($health['issues'], fn($i) => $i['level'] === 'error'), 'code')) . '）');
        }
        $receipt = ['site' => $code, 'published_at' => date('c'),
                    'pages' => count(array_filter($st['pages'], fn($p) => (string) $p['site'] === $code && empty($p['deleted']))),
                    'contents' => count(array_filter($st['contents'], fn($c) => (string) $c['site'] === $code && empty($c['deleted']))),
                    'cache_purged' => true, 'health_score' => $health['score'],
                    'snapshot' => 'runtime/api/publish/' . $code . '.json', 'mock' => true];
        $st['publishes'][] = $receipt;
        state_save($STATE_FILE, $st);
        out($receipt);
    }

    if ($method === 'POST' && $rest === '/cache/purge') {
        out(['site' => (string) $site['code'], 'purged' => true, 'mock' => true]);
    }
}

// 未知路由
fail('路由不存在：' . $method . ' ' . $path, '201', 404);
