#!/usr/bin/env php
<?php
/**
 * gtsites API CLI 客户端（可选工具）
 * ============================================================================
 * 目的：让 Agent/运维不必手写 curl；环境自检、登录、调用、蓝图 apply、巡检一条命令完成。
 *
 * 用法：
 *   php scripts/siteapi.php doctor [--json] [--out=env-doctor.json]
 *   php scripts/siteapi.php doctor --probe-local          # 无 API 根时探测本机站群/演练服务
 *   php scripts/siteapi.php onboard                       # 还没有站点？打印本机安装/托管注册入口
 *   php scripts/siteapi.php connect --base=...            # 本机设置环境变量后登录并保存 token（不打印密码/token）
 *   php scripts/siteapi.php login --base=https://your-domain/api --user=<account> --password=<password>
 *   php scripts/siteapi.php meta --base=...               # 产品身份/能力/权限模型
 *   php scripts/siteapi.php catalog --base=...
 *   php scripts/siteapi.php call GET /sites/demo/context --token=...
 *   php scripts/siteapi.php can <site> <action> --token=...  # 写前权限预检
 *   php scripts/siteapi.php apply blueprint.json --token=...          # 文件里 dry_run 决定干跑/落库
 *   php scripts/siteapi.php health demo --token=...
 *   php scripts/siteapi.php publish demo --token=...
 *
 * API 根解析顺序（仅 doctor 会自动解析；其它命令必须显式给）：
 *   --base=  →  环境变量 GT_API_BASE  →  --config=/GT_API_CONFIG 指定的 key=value 文件。
 *   刻意不内置任何默认地址：本工具面向线上环境，默认值会把请求打到错误的地方。
 *   doctor 额外支持 --probe-local：显式探测 127.0.0.1 上常见端口（9098/9099/9000/8000）。
 *
 * token 读取顺序：--token → 环境变量 GT_API_TOKEN → 当前目录 `.gtsites-api-token` 文件。
 * 不主动写 token 文件（避免把凭证留在仓库）；需要时自己重定向保存。
 *
 * 退出码：0 成功 / doctor 判定可执行（E0/E1）；1 请求/业务失败；2 参数错误；
 *         3 doctor 判定只到演练级（E2/mock）；4 doctor 判定不可达（E3/blocked）。
 *
 * @author guangtui
 */

// CLI 始终按文档时区解释 publish_at，避免每次 doctor 都报 UTC 时区警告
date_default_timezone_set('Asia/Shanghai');

$argvCopy = $argv;
array_shift($argvCopy);
$command = array_shift($argvCopy) ?: 'help';

$opts = [];
$pos  = [];
foreach ($argvCopy as $arg) {
    if (str_starts_with($arg, '--')) {
        $pair = explode('=', substr($arg, 2), 2);
        // 无等号的布尔开关（--json / --probe-local / --dry-run）记为 true
        $opts[$pair[0]] = $pair[1] ?? true;
    } else {
        $pos[] = $arg;
    }
}

function fail(string $msg, int $code = 2): void
{
    fwrite(STDERR, $msg . PHP_EOL);
    exit($code);
}

/**
 * 从 key=value 配置文件读环境变量（不覆盖已有环境变量）。
 * 只读 base/user/pass/token 四类键，其余忽略；文件里的口令不会回显。
 */
function load_config(?string $file): void
{
    if ($file === null || $file === '' || !is_file($file)) {
        return;
    }
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $t = trim($line);
        if ($t === '' || str_starts_with($t, '#')) {
            continue;
        }
        $i = strpos($t, '=');
        if ($i === false || $i < 1) {
            continue;
        }
        $k = trim(substr($t, 0, $i));
        $v = trim(substr($t, $i + 1));
        if ($k !== '' && getenv($k) === false) {
            putenv($k . '=' . $v);
        }
    }
}

/** 解析 API 根；返回 [值, 来源] */
function resolve_base(array $opts, bool $allowProbe): array
{
    if (!empty($opts['base']) && is_string($opts['base'])) {
        return [rtrim($opts['base'], '/'), 'param'];
    }
    $env = getenv('GT_API_BASE');
    if (is_string($env) && $env !== '') {
        return [rtrim($env, '/'), 'env'];
    }
    $cfg = $opts['config'] ?? (getenv('GT_API_CONFIG') ?: null);
    load_config(is_string($cfg) ? $cfg : null);
    $env = getenv('GT_API_BASE');
    if (is_string($env) && $env !== '') {
        return [rtrim($env, '/'), 'config'];
    }
    return ['', $allowProbe ? 'none' : 'none'];
}

function has_curl(): bool
{
    return function_exists('curl_init');
}

/**
 * 发请求（不 exit，返回结构化结果；doctor 需要"失败也能继续"）
 *
 * @return array{ok:bool,code:int,body:string,json:mixed,error:string,ms:int}
 */
function http(string $method, string $url, ?string $body = null, ?string $token = null, int $timeout = 10): array
{
    $headers = ['Accept: application/json'];
    if ($token !== null && $token !== '') {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json; charset=utf-8';
    }

    $t0 = microtime(true);

    if (has_curl()) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $resp  = curl_exec($ch);
        $err   = (string) curl_error($ch);
        $code  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $ms = (int) round((microtime(true) - $t0) * 1000);

        return ['ok' => $resp !== false, 'code' => $code, 'body' => (string) $resp,
                'json' => json_decode((string) $resp, true), 'error' => $err, 'ms' => $ms];
    }

    // 无 curl 扩展时的兜底：stream（沙箱里常见）
    $ctx = stream_context_create(['http' => [
        'method'        => strtoupper($method),
        'header'        => implode("\r\n", $headers),
        'content'       => $body ?? '',
        'timeout'       => $timeout,
        'ignore_errors' => true,
    ]]);
    $resp = @file_get_contents($url, false, $ctx);
    $ms   = (int) round((microtime(true) - $t0) * 1000);
    $code = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
            $code = (int) $m[1];
        }
    }

    return ['ok' => $resp !== false, 'code' => $code, 'body' => (string) $resp,
            'json' => json_decode((string) $resp, true), 'error' => $resp === false ? 'stream failed' : '', 'ms' => $ms];
}

function request(string $method, string $url, ?string $body = null, ?string $token = null): array
{
    $res = http($method, $url, $body, $token, 60);
    if (!$res['ok']) {
        fail('请求失败：' . $res['error'], 1);
    }
    return $res;
}

function emit(array $res, bool $raw = false): void
{
    if ($raw) {
        echo $res['body'] . PHP_EOL;
    } else {
        $json = $res['json'];
        if (is_array($json)) {
            echo json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . PHP_EOL;
        } else {
            echo $res['body'] . PHP_EOL;
        }
    }

    $ok = is_array($res['json']) && (string) ($res['json']['status'] ?? '') === '200';
    exit($ok ? 0 : 1);
}

function token_from(array $opts): string
{
    if (!empty($opts['token']) && is_string($opts['token'])) {
        return $opts['token'];
    }
    $env = getenv('GT_API_TOKEN');
    if (is_string($env) && $env !== '') {
        return $env;
    }
    $file = getcwd() . DIRECTORY_SEPARATOR . '.gtsites-api-token';
    if (is_file($file)) {
        return trim((string) file_get_contents($file));
    }
    return '';
}

/**
 * 环境握手：探活 → 登录 → catalog → 站点范围 → 判定环境等级
 * 等级：E0 平台线上 / E1 本机站群(真实接口) / E2 演练服务(mock) / E3 不可达
 */
function doctor(array $opts): int
{
    $probeLocal = !empty($opts['probe-local']);
    $jsonOut    = !empty($opts['json']);
    $outFile    = is_string($opts['out'] ?? null) ? $opts['out'] : '';
    [$base, $source] = resolve_base($opts, $probeLocal);

    $candidates = [];
    if ($base !== '') {
        $candidates[] = ['base' => $base, 'source' => $source];
    }
    if ($probeLocal) {
        // 只探回环地址：9098（本机站群 think run）/ 9099（演练服务）/ 9000·8000（常见本机端口）
        foreach ([9098, 9099, 9000, 8000] as $port) {
            $b = 'http://127.0.0.1:' . $port . '/api';
            $skip = false;
            foreach ($candidates as $c) {
                if ($c['base'] === $b) {
                    $skip = true;
                }
            }
            if (!$skip) {
                $candidates[] = ['base' => $b, 'source' => 'probe-local'];
            }
        }
    }

    $report = [
        'schema'    => 1,
        'tool'      => 'siteapi doctor',
        'checked_at' => date('c'),
        'timezone'  => date_default_timezone_get(),
        'php'       => PHP_VERSION,
        'curl'      => has_curl(),
        'base'      => ['value' => $base, 'source' => $source],
        'probes'    => [],
        'meta'      => ['ok' => false, 'product' => null],
        'auth'      => ['attempted' => false, 'ok' => false, 'sites' => 0],
        'catalog'   => ['ok' => false, 'content_types' => 0, 'layouts' => 0, 'themes' => 0, 'block_types' => 0],
        'env_level' => 'E3',
        'evidence_level' => 'none',
        'delivery_state' => 'blocked',
        'blockers'  => [],
        'next'      => [],
    ];

    if (!$candidates) {
        $report['blockers'][] = [
            'code' => 'NO_API_BASE',
            'msg'  => '没有 API 根：未传 --base、环境变量 GT_API_BASE 为空、未提供 --config 文件',
        ];
        $report['next'][] = '向平台方索取 API 根与账号，然后 export GT_API_BASE=… / GT_API_USER=… / GT_API_PASS=…';
        $report['next'][] = '还没有站点？站群向平台方开通；Yigsite 单站托管：https://platform.mostui.com/signup（国内 https://q0p.top/signup）；Yigsite 单站本机：https://github.com/ufomail/Yigsite（教程 https://yigsite.cn/p/install）';
        $report['next'][] = '或加 --probe-local 探测本机（9098 本机站群 / 9099 演练服务）';
    }

    $picked = null;
    foreach ($candidates as $c) {
        $p = ['base' => $c['base'], 'source' => $c['source'], 'reachable' => false,
              'http' => 0, 'status' => '', 'mock' => false, 'ms' => 0, 'error' => ''];
        $res = http('GET', $c['base'] . '/system/health', null, null, 4);
        $p['ms'] = $res['ms'];
        if (!$res['ok']) {
            $p['error'] = $res['error'] !== '' ? $res['error'] : 'connect failed';
        } else {
            $p['http'] = $res['code'];
            $j = $res['json'];
            $p['status'] = is_array($j) ? (string) ($j['status'] ?? '') : '';
            $p['mock']   = is_array($j) && !empty($j['data']['mock']);
            // 判据：HTTP 200 且信封 status=200 才算可达（HTTP 200 不等于成功）
            $p['reachable'] = $res['code'] === 200 && $p['status'] === '200';
            if (!$p['reachable']) {
                $p['error'] = 'health 未通过：http=' . $res['code'] . ' status=' . $p['status'];
            }
        }
        $report['probes'][] = $p;
        if ($p['reachable'] && $picked === null) {
            $picked = ['base' => $c['base'], 'source' => $c['source'], 'mock' => $p['mock']];
        }
    }

    if ($picked === null) {
        if ($candidates) {
            $report['blockers'][] = [
                'code' => 'API_UNREACHABLE',
                'msg'  => '所有候选 API 根都不通或 health 未通过（HTTP 非 200 或信封 status!=200）',
            ];
            if (!$probeLocal) {
                $report['next'][] = '本机没有 API 时加 --probe-local；仍不通则按 SKILL.md §19 出 blocked-report.json，不要手写响应';
            }
        }
        return doctor_finish($report, $jsonOut, $outFile, 4);
    }

    $report['base'] = ['value' => $picked['base'], 'source' => $picked['source']];

    // 产品身份与能力（旧版服务端可能没有 /meta，不阻断，只提示降级）
    $meta = http('GET', $picked['base'] . '/meta', null, null, 10);
    $mj   = $meta['json'];
    if ($meta['ok'] && is_array($mj) && (string) ($mj['status'] ?? '') === '200') {
        $report['meta'] = [
            'ok'       => true,
            'product'  => (array) ($mj['data']['product'] ?? []),
            'features' => (array) ($mj['data']['features'] ?? []),
        ];
    } else {
        $report['warnings'][] = [
            'code' => 'META_UNAVAILABLE',
            'msg'  => '服务端未提供 /api/meta（可能为旧版本）；按 /auth/me 的 sites 与 OpenAPI 人工确认产品/权限',
        ];
    }

    // catalog：唯一事实源，拿不到就说明契约不可用
    $cat = http('GET', $picked['base'] . '/system/catalog', null, null, 10);
    $cj  = $cat['json'];
    if ($cat['ok'] && is_array($cj) && (string) ($cj['status'] ?? '') === '200') {
        $d = (array) ($cj['data'] ?? []);
        $report['catalog'] = [
            'ok'            => true,
            'content_types' => count((array) ($d['content_types'] ?? [])),
            'layouts'       => count((array) ($d['layouts'] ?? [])),
            'themes'        => count((array) ($d['themes'] ?? [])),
            'block_types'   => count((array) ($d['block_types'] ?? [])),
        ];
        if ($report['catalog']['block_types'] === 0) {
            $report['blockers'][] = ['code' => 'CATALOG_EMPTY', 'msg' => 'catalog 的 block_types 为空，无法取证区块契约'];
        }
    } else {
        $report['blockers'][] = ['code' => 'CATALOG_FAIL', 'msg' => 'GET /system/catalog 未拿到 status=200'];
    }

    // 登录：有账号才试；没有账号就不是"接口不可用"，而是"凭证缺失"
    $user = (string) ($opts['user'] ?? getenv('GT_API_USER') ?: '');
    $pass = (string) ($opts['password'] ?? getenv('GT_API_PASS') ?: '');
    $token = token_from($opts);
    if ($token === '' && $user !== '' && $pass !== '') {
        $report['auth']['attempted'] = true;
        $r = http('POST', $picked['base'] . '/auth/login',
            json_encode(['username' => $user, 'password' => $pass], JSON_UNESCAPED_UNICODE));
        $j = $r['json'];
        if ($r['ok'] && is_array($j) && (string) ($j['status'] ?? '') === '200') {
            $token = (string) ($j['data']['token'] ?? '');
            $report['auth']['ok'] = $token !== '';
            $report['auth']['sites'] = count((array) ($j['data']['sites'] ?? []));
        } else {
            $report['auth']['msg'] = is_array($j) ? (string) ($j['msg'] ?? '') : $r['error'];
        }
    } elseif ($token !== '') {
        $report['auth']['attempted'] = true;
        $report['auth']['ok'] = true;
        $report['auth']['token_source'] = !empty($opts['token']) ? 'param' : 'env-or-file';
    }

    if ($token === '') {
        if ($picked['mock']) {
            // 演练服务对账号只看"非空"，缺账号不是环境故障，是没开始演练
            $report['warnings'][] = [
                'code' => 'MOCK_NEEDS_ANY_ACCOUNT',
                'msg'  => '演练服务：传任意非空 --user/--password（或 --token=mock-token）即可完成登录与写链路演练',
            ];
        } else {
            $report['blockers'][] = [
                'code' => 'NO_CREDENTIAL',
                'msg'  => '没有账号或 token：无法执行写接口（建站/导入/发布）',
            ];
            $report['next'][] = '向平台方索取账号口令，或让平台方签发 token 后设 GT_API_TOKEN';
            $report['next'][] = '还没有站点？先运行 php scripts/siteapi.php onboard 查看站群开通 / Yigsite 单站托管 / 单站本机三条路径';
        }
    }

    // 账号能力：始终读取 /auth/me（产品、站点档位、租户 API 状态、是否平台管理员）
    if ($token !== '') {
        $me = http('GET', $picked['base'] . '/auth/me', null, $token, 10);
        $mj = $me['json'];
        if ($me['ok'] && is_array($mj) && (string) ($mj['status'] ?? '') === '200') {
            $data = (array) ($mj['data'] ?? []);
            $sites = (array) ($data['sites'] ?? []);
            $report['auth']['sites'] = count($sites);
            $report['auth']['is_super'] = (bool) ($data['is_super'] ?? false);
            $report['auth']['tenant'] = $data['tenant'] ?? null;
            $report['auth']['site_codes'] = array_values(array_map(
                fn($s) => (string) ($s['code'] ?? ''), $sites));
            $report['auth']['site_levels'] = array_values(array_map(
                fn($s) => [
                    'code'         => (string) ($s['code'] ?? ''),
                    'level'        => (int) ($s['level'] ?? 0),
                    'level_name'   => (string) ($s['level_name'] ?? ''),
                    'capabilities' => (array) ($s['capabilities'] ?? []),
                ], $sites));
            if (empty($report['meta']['ok']) && !empty($data['product'])) {
                $report['meta']['ok'] = true;
                $report['meta']['product'] = (array) $data['product'];
            }
            if (array_key_exists('api_enabled', (array) ($data['tenant'] ?? []))
                && ($data['tenant']['api_enabled'] ?? true) === false) {
                $report['blockers'][] = [
                    'code' => 'API_NOT_ENABLED',
                    'msg'  => '当前站点套餐未开放 API；/auth/me 与 /auth/can 仍可读权限，但业务接口会被拒',
                ];
                $report['next'][] = '请到站点后台「套餐与续费」领取试用或升级，完成后再重跑 doctor；不要反复重试登录';
            }
            if ($report['auth']['sites'] === 0) {
                $report['next'][] = '当前账号没有可用站点：请平台方分配站点授权（只读/可写/管理）后再重跑 doctor';
            } else {
                $levelItems = array_map(
                    fn($s) => (string) ($s['code'] ?? '') . '（' . (string) ($s['level_name'] ?? '?') . '）',
                    $sites
                );
                $shown = array_slice($levelItems, 0, 5);
                $more  = count($levelItems) > 5 ? ' 等共 ' . count($levelItems) . ' 个（完整见 --json）' : '';
                $report['next'][] = '可用站点：' . implode('、', $shown) . $more . '；写前先用 `php scripts/siteapi.php can <site> <action>` 预检';
            }
        }
    }

    // 定级
    $host = (string) parse_url($picked['base'], PHP_URL_HOST);
    $isLoopback = in_array($host, ['127.0.0.1', 'localhost', '::1', '[::1]'], true);
    if ($picked['mock']) {
        $report['env_level']      = 'E2';
        $report['evidence_level'] = 'mock';
        $report['delivery_state'] = 'rehearsal';
        $report['next'][] = '当前是演练服务：可以跑通整条调用链，但产出只能标 evidence_level=mock';
        $report['next'][] = '生产验收必须换 E0（平台方 API 根）重跑同一套命令';
    } elseif ($isLoopback) {
        $report['env_level']      = 'E1';
        $report['evidence_level'] = 'local';
        $report['delivery_state'] = 'executable_local';
        $report['next'][] = '本机站群可用：真实接口、真实库，产物 evidence_level=local';
        $report['next'][] = '客户上线验收仍需在 E0 上重跑 publish + 前台 200';
    } else {
        $report['env_level']      = 'E0';
        $report['evidence_level'] = 'live';
        $report['delivery_state'] = 'executable_live';
    }

    $blockedCodes = array_column($report['blockers'], 'code');
    $blocked = (bool) array_filter($blockedCodes, fn($c) => in_array($c, ['NO_CREDENTIAL', 'API_UNREACHABLE', 'CATALOG_FAIL', 'CATALOG_EMPTY', 'NO_API_BASE', 'API_NOT_ENABLED'], true));
    $code = $blocked ? ($report['env_level'] === 'E3' ? 4 : 1) : ($report['env_level'] === 'E2' ? 3 : 0);
    if ($blocked && $report['env_level'] !== 'E3') {
        // 接口可通但缺凭证/套餐未开放 API：仍不可执行写链路
        $report['delivery_state'] = in_array('API_NOT_ENABLED', $blockedCodes, true)
            ? 'blocked_on_plan'
            : 'blocked_on_credential';
    }

    // 时区：publish_at 按 Asia/Shanghai 解释，PHP 默认时区不同会让排期偏 8 小时
    $tz = date_default_timezone_get();
    $report['timezone'] = $tz;
    if (!in_array($tz, ['Asia/Shanghai', 'PRC'], true)) {
        $report['warnings'][] = [
            'code' => 'TZ_NOT_SHANGHAI',
            'msg'  => 'PHP 默认时区是 ' . $tz . '，但 publish_at 按 Asia/Shanghai 解释；排期时间会整体偏移，写排期前先校正',
        ];
    }

    return doctor_finish($report, $jsonOut, $outFile, $code);
}

function doctor_finish(array $report, bool $jsonOut, string $outFile, int $code): int
{
    $text = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if ($outFile !== '') {
        file_put_contents($outFile, $text . PHP_EOL);
    }
    if ($jsonOut) {
        echo $text . PHP_EOL;
    } else {
        echo '== 环境握手 doctor' . PHP_EOL;
        echo '   API 根     : ' . ($report['base']['value'] !== '' ? $report['base']['value'] . ' (' . $report['base']['source'] . ')' : '(未提供)') . PHP_EOL;
        $prod = $report['meta']['product'] ?? [];
        echo '   产品       : ' . (!empty($report['meta']['ok'])
            ? (($prod['name'] ?? '') . '（' . ($prod['code'] ?? '?') . ' / ' . ($prod['edition'] ?? '?') . '）')
            : '未提供 /meta（旧版服务端）') . PHP_EOL;
        echo '   环境等级   : ' . $report['env_level'] . ' / evidence=' . $report['evidence_level'] . ' / delivery=' . $report['delivery_state'] . PHP_EOL;
        echo '   catalog    : ' . ($report['catalog']['ok'] ? 'ok（block_types=' . $report['catalog']['block_types'] . '）' : '不可用') . PHP_EOL;
        $authLine = $report['auth']['ok'] ? 'ok（sites=' . $report['auth']['sites'] . '）' : '未通过';
        if ($report['auth']['ok']) {
            if (!empty($report['auth']['is_super'])) {
                $authLine .= '；平台管理员=是';
            }
            if (is_array($report['auth']['tenant'] ?? null)
                && array_key_exists('api_enabled', $report['auth']['tenant'])) {
                $authLine .= '；API 开通=' . (!empty($report['auth']['tenant']['api_enabled']) ? '是' : '否');
            }
        }
        echo '   认证       : ' . $authLine . PHP_EOL;
        foreach ($report['probes'] as $p) {
            echo '   探测       : ' . $p['base'] . ' → ' . ($p['reachable'] ? '可达' : '不通') . ' (' . ($p['error'] ?: ('http=' . $p['http'])) . ', ' . $p['ms'] . 'ms)' . PHP_EOL;
        }
        foreach ($report['blockers'] as $b) {
            echo '   ! ' . $b['code'] . '：' . $b['msg'] . PHP_EOL;
        }
        foreach (($report['warnings'] ?? []) as $w) {
            echo '   ※ ' . $w['code'] . '：' . $w['msg'] . PHP_EOL;
        }
        foreach ($report['next'] as $n) {
            echo '   → ' . $n . PHP_EOL;
        }
        if ($outFile !== '') {
            echo '   已落盘     : ' . $outFile . PHP_EOL;
        }
    }
    return $code;
}

// ---------------------------------------------------------------------------

switch ($command) {
    case 'onboard':
        echo "还没有 API 根或账号？先选一种接入方式：\n";
        echo "A. gtsites / AIwork 站群（向平台方索取 API 根与账号；产品了解/开通咨询：https://gtsites.guangtuitech.com/）\n";
        echo "   - 站群本机部署需平台方提供部署包/文档；不要把 Yigsite 单站当站群\n";
        echo "B. Yigsite 单站托管（推荐普通客户）\n";
        echo "   - 海外免备案：https://platform.mostui.com/signup\n";
        echo "   - 国内备案：https://q0p.top/signup\n";
        echo "   - 注册成功页会显示站点域名、后台初始密码和计费链接，请先保存\n";
        echo "   - API 根 = https://<站点域名>/api；免费/轻量版先到后台「套餐与续费」领取 API 试用或升级\n";
        echo "C. Yigsite 单站本机（技术用户，需 PHP 8.3+）\n";
        echo "   - 下载/克隆：https://github.com/ufomail/Yigsite\n";
        echo "   - 安装教程：https://yigsite.cn/p/install\n";
        echo "   - 进入目录启动：php think run -p 9000\n";
        echo "   - 后台：http://localhost:9000/admin/Login/index（首次登录按提示改密）\n";
        echo "   - API 根：http://localhost:9000/api\n";
        echo "选好后：在本机终端 export GT_API_BASE=... GT_API_USER=... GT_API_PASS=...（不要把密码发到聊天）\n";
        echo "然后运行：php scripts/siteapi.php connect\n";
        exit(0);

    case 'connect':
        $base = resolve_base($opts, false)[0];
        if ($base === '') {
            fail('缺少 API 根：用 --base=https://your-domain/api，或先运行 onboard 选择接入方式', 2);
        }
        $token = token_from($opts);
        if ($token === '') {
            $user = (string) ($opts['user'] ?? getenv('GT_API_USER') ?: '');
            $pass = (string) ($opts['password'] ?? getenv('GT_API_PASS') ?: '');
            if ($user === '' || $pass === '') {
                fail('缺少账号口令。请在本机终端设置 GT_API_USER / GT_API_PASS（或 GT_API_TOKEN），不要把密码发到聊天；设置后重跑 connect', 2);
            }
            $r = http('POST', $base . '/auth/login',
                json_encode(['username' => $user, 'password' => $pass], JSON_UNESCAPED_UNICODE), null, 20);
            $j = $r['json'];
            if (!$r['ok'] || !is_array($j) || (string) ($j['status'] ?? '') !== '200'
                || empty($j['data']['token'])) {
                $msg = is_array($j) ? (string) ($j['msg'] ?? '登录失败') : ($r['error'] ?: '登录失败');
                fail('连接失败：' . $msg, 1);
            }
            $token = (string) $j['data']['token'];
            $file = getcwd() . DIRECTORY_SEPARATOR . '.gtsites-api-token';
            @file_put_contents($file, $token . PHP_EOL);
            @chmod($file, 0600);
            echo '登录成功：token 已保存到 ' . $file . PHP_EOL;
        }
        $meta = http('GET', $base . '/meta', null, null, 10);
        $me   = http('GET', $base . '/auth/me', null, $token, 10);
        $mj   = $me['json'];
        if (!$me['ok'] || !is_array($mj) || (string) ($mj['status'] ?? '') !== '200') {
            $msg = is_array($mj) ? (string) ($mj['msg'] ?? '读取账号失败') : ($me['error'] ?: '读取账号失败');
            fail('连接失败：' . $msg, 1);
        }
        $data = (array) ($mj['data'] ?? []);
        $product = (array) ($data['product'] ?? []);
        if (!$product && is_array($meta['json'] ?? null)) {
            $product = (array) ($meta['json']['data']['product'] ?? []);
        }
        $tenant = (array) ($data['tenant'] ?? []);
        $sites = (array) ($data['sites'] ?? []);
        if (!empty($opts['json'])) {
            echo json_encode([
                'status' => '200',
                'product' => $product,
                'is_super' => (bool) ($data['is_super'] ?? false),
                'tenant' => $tenant,
                'sites' => $sites,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . PHP_EOL;
            exit(0);
        }
        echo '已连接：' . (($product['name'] ?? '') ?: '未知产品')
            . '（' . ($product['code'] ?? '?') . ' / ' . ($product['edition'] ?? '?') . '）' . PHP_EOL;
        if (array_key_exists('api_enabled', $tenant)) {
            echo 'API 开通：' . (!empty($tenant['api_enabled']) ? '是' : '否') . PHP_EOL;
            if (empty($tenant['api_enabled'])) {
                echo '提示：当前套餐未开放 API，请登录站点后台「套餐与续费」领取试用或升级后再试；不要反复重试。' . PHP_EOL;
            }
        }
        if (!$sites) {
            echo '当前账号没有可用站点：请平台方分配站点授权。' . PHP_EOL;
        } else {
            $items = array_map(
                fn($s) => (string) ($s['code'] ?? '') . '（' . (string) ($s['level_name'] ?? '?') . '）',
                $sites
            );
            echo '可用站点（' . count($sites) . '）：' . implode('、', array_slice($items, 0, 5))
                . (count($items) > 5 ? ' 等' : '') . PHP_EOL;
            echo '下一步：写前运行 php scripts/siteapi.php can <site> <action> 预检；或运行 doctor 做完整检查。' . PHP_EOL;
        }
        exit(0);

    case 'doctor':
        exit(doctor($opts));

    case 'meta':
        $base = resolve_base($opts, false)[0];
        if ($base === '') {
            fail('缺少 API 根：用 --base=https://your-domain/api，或设环境变量 GT_API_BASE', 2);
        }
        emit(request('GET', $base . '/meta'));
        break;

    case 'login':
        $base = resolve_base($opts, false)[0];
        if ($base === '') {
            fail('缺少 API 根：用 --base=https://your-domain/api，或设环境变量 GT_API_BASE', 2);
        }
        $user = (string) ($opts['user'] ?? $opts['username'] ?? '');
        $pass = (string) ($opts['password'] ?? '');
        if ($user === '' || $pass === '') {
            fail('login 需要 --user= 与 --password=', 2);
        }
        $res = request('POST', $base . '/auth/login', json_encode([
            'username' => $user,
            'password' => $pass,
        ], JSON_UNESCAPED_UNICODE));

        // 只打印 token 与用户，避免把整段用户对象刷屏
        $j = $res['json'];
        if (is_array($j) && (string) ($j['status'] ?? '') === '200') {
            echo json_encode([
                'status' => '200',
                'token'  => $j['data']['token'] ?? '',
                'user'   => $j['data']['user'] ?? [],
                'product'=> $j['data']['product'] ?? null,
                'is_super' => $j['data']['is_super'] ?? false,
                'tenant' => $j['data']['tenant'] ?? null,
                'sites'  => $j['data']['sites'] ?? [],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . PHP_EOL;
            exit(0);
        }
        emit($res);
        break;

    case 'catalog':
        $base = resolve_base($opts, false)[0];
        if ($base === '') {
            fail('缺少 API 根：用 --base=https://your-domain/api，或设环境变量 GT_API_BASE', 2);
        }
        emit(request('GET', $base . '/system/catalog'));
        break;

    case 'health':
        $base = resolve_base($opts, false)[0];
        if ($base === '') {
            fail('缺少 API 根：用 --base=https://your-domain/api，或设环境变量 GT_API_BASE', 2);
        }
        $site = $pos[0] ?? ($opts['site'] ?? '');
        if ($site === '') {
            fail('health 需要站点：health <site> 或 --site=', 2);
        }
        emit(request('GET', $base . '/sites/' . rawurlencode($site) . '/health', null, token_from($opts)));
        break;

    case 'context':
        $base = resolve_base($opts, false)[0];
        if ($base === '') {
            fail('缺少 API 根：用 --base=https://your-domain/api，或设环境变量 GT_API_BASE', 2);
        }
        $site = $pos[0] ?? ($opts['site'] ?? '');
        if ($site === '') {
            fail('context 需要站点：context <site> 或 --site=', 2);
        }
        emit(request('GET', $base . '/sites/' . rawurlencode($site) . '/context', null, token_from($opts)));
        break;

    case 'can':
        $base = resolve_base($opts, false)[0];
        if ($base === '') {
            fail('缺少 API 根：用 --base=https://your-domain/api，或设环境变量 GT_API_BASE', 2);
        }
        $site = $pos[0] ?? ($opts['site'] ?? '');
        $action = $pos[1] ?? ($opts['action'] ?? '');
        if ($site === '' || $action === '') {
            fail('can 需要站点与动作：can <site> <action>（动作如 page/update 或 page.update）', 2);
        }
        $res = http('POST', $base . '/auth/can',
            json_encode(['site' => $site, 'action' => $action], JSON_UNESCAPED_UNICODE),
            token_from($opts), 10);
        if (!$res['ok']) {
            fail('请求失败：' . $res['error'], 1);
        }
        $j = $res['json'];
        if (!is_array($j) || (string) ($j['status'] ?? '') !== '200') {
            emit($res);
            break;
        }
        $d = (array) ($j['data'] ?? []);
        if (!empty($opts['json'])) {
            echo json_encode($j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . PHP_EOL;
        } elseif (!empty($d['allowed'])) {
            echo '允许：对站点 ' . $site . ' 执行 ' . ($d['action'] ?? $action)
                . '（当前档位：' . ($d['current_level_name'] ?? '?') . '；需要：' . ($d['required_level_name'] ?? '?') . '）' . PHP_EOL;
        } else {
            echo '不允许：' . ($d['reason'] ?? ($j['msg'] ?? '无权限'))
                . '；code=' . ($d['code'] ?? '') . '；当前档位：' . ($d['current_level_name'] ?? '?')
                . '；需要：' . ($d['required_level_name'] ?? '?') . PHP_EOL;
        }
        exit(!empty($d['allowed']) ? 0 : 1);

    case 'publish':
        $base = resolve_base($opts, false)[0];
        if ($base === '') {
            fail('缺少 API 根：用 --base=https://your-domain/api，或设环境变量 GT_API_BASE', 2);
        }
        $site = $pos[0] ?? ($opts['site'] ?? '');
        if ($site === '') {
            fail('publish 需要站点：publish <site> 或 --site=', 2);
        }
        emit(request('POST', $base . '/sites/' . rawurlencode($site) . '/publish', null, token_from($opts)));
        break;

    case 'apply':
        $base = resolve_base($opts, false)[0];
        if ($base === '') {
            fail('缺少 API 根：用 --base=https://your-domain/api，或设环境变量 GT_API_BASE', 2);
        }
        $file = $pos[0] ?? ($opts['file'] ?? '');
        if ($file === '' || !is_file($file)) {
            fail('apply 需要蓝图文件：apply blueprint.json', 2);
        }
        $raw = (string) file_get_contents($file);
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            fail('蓝图不是合法 JSON：' . $file, 2);
        }
        // 允许两种文件：① {dry_run,mode,blueprint} ② 直接是 blueprint
        if (!isset($data['blueprint']) && !isset($data['site'])) {
            fail('蓝图缺少 blueprint/site', 2);
        }
        if (!isset($data['blueprint']) && isset($data['site'])) {
            $data = ['mode' => 'merge', 'blueprint' => $data];
        }
        if (isset($opts['dry-run'])) {
            $data['dry_run'] = 1;
        }
        emit(request('POST', $base . '/sites/apply', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), token_from($opts)));
        break;

    case 'call':
        $base = resolve_base($opts, false)[0];
        if ($base === '') {
            fail('缺少 API 根：用 --base=https://your-domain/api，或设环境变量 GT_API_BASE', 2);
        }
        $method = strtoupper((string) ($pos[0] ?? $opts['method'] ?? 'GET'));
        $path   = (string) ($pos[1] ?? $opts['path'] ?? '');
        if ($path === '') {
            fail('call 需要路径：call GET /sites', 2);
        }
        if (!str_starts_with($path, '/')) {
            $path = '/' . $path;
        }
        $body = null;
        if (isset($opts['file'])) {
            $body = (string) file_get_contents((string) $opts['file']);
        } elseif (isset($opts['data'])) {
            $body = (string) $opts['data'];
        }
        emit(request($method, $base . $path, $body, token_from($opts)), !empty($opts['raw']));
        break;

    case 'help':
    default:
        echo <<<TXT
gtsites API CLI

  doctor   [--json] [--out=env-doctor.json] [--probe-local] [--user= --password=]
           环境握手：探活 → 产品(meta) → catalog → 登录 → /auth/me 权限/站点档位，判定 E0/E1/E2/E3
           退出码 0=E0/E1 可执行 / 3=E2 仅演练 / 4=E3 不可达（须出 blocked 报告）
  onboard                                   # 还没有站点：打印本机安装/托管注册入口
  connect  --base= [--user= --password=]    # 本机环境变量/口令登录并保存 token，输出连接结果（不显示密码/token）
  login    --base= --user= --password=
  meta     --base=
  catalog  --base=
  health   <site> --token=
  context  <site> --token=
  can      <site> <action> --token=    # 写前预检：返回是否允许及所需/当前档位；不允许退出码 1
  publish  <site> --token=
  apply    <blueprint.json> [--dry-run] --token=
  call     <METHOD> <path> [--data='{...}' | --file=body.json] [--raw] --token=

API 根：--base → GT_API_BASE → --config/GT_API_CONFIG 文件（doctor 支持 --probe-local）
token：--token → GT_API_TOKEN → ./.gtsites-api-token
示例：
  php scripts/siteapi.php doctor --json --out=env-doctor.json
  php scripts/siteapi.php doctor --probe-local
  php scripts/siteapi.php context demo --token=<token>

TXT;
        exit(0);
}
