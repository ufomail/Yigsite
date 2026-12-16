<?php
/**
 * 百度资源搜索平台「普通收录 → API 提交（主动推送）」CLI
 * ============================================================================
 * 网页里的自动推送 JS 由 `extra.baidu_push` 控制（见 Base::analyticsHtml），
 * 那个靠访客访问触发；本脚本补的是**主动推送**：发布后立刻把 URL 清单
 * POST 给百度，对应 SOP 第十二步「新页面发布后几小时内被收录」。
 *
 * 只做技术底座：token 不落盘、不硬编码，从参数或环境变量读。
 * 站点验证、拿 token、提交 sitemap 这些外部账号操作由运营在百度后台完成。
 *
 * 用法：
 *   php ops/baidu-push.php --site=yigsite.cn --token=xxxxxxxx --dry-run
 *   php ops/baidu-push.php --site=yigsite.cn --token=xxxxxxxx
 *   php ops/baidu-push.php --site=yigsite.cn --token=xxxxxxxx --urls=https://yigsite.cn/p/start
 *   BAIDU_PUSH_TOKEN=xxx php ops/baidu-push.php --site=yigsite.cn
 *
 * 参数：
 *   --site     百度后台登记的站点（不带协议，如 yigsite.cn）；留空取 BAIDU_PUSH_SITE
 *   --token    主动推送密钥；留空取 BAIDU_PUSH_TOKEN
 *   --sitemap  sitemap 索引地址，默认 https://yigsite.cn/sitemap.xml（会递归展开分片）
 *   --urls     逗号分隔的 URL，指定后不再读 sitemap（用于单页发布钩子）
 *   --limit    最多推送条数，默认 2000
 *   --dry-run  只打印将要提交的 URL，不请求百度
 *   --help     显示本说明
 *
 * 建议挂法：发布成功后执行一次；或每天定时全量推一次（百度对重复提交不扣分）。
 */
declare(strict_types=1);

const BAIDU_ENDPOINT  = 'http://data.zz.baidu.com/urls';
const DEFAULT_SITEMAP = 'https://yigsite.cn/sitemap.xml';

$opt = getopt('', ['site:', 'token:', 'sitemap:', 'urls:', 'limit:', 'dry-run', 'help']);

if (isset($opt['help'])) {
    exit("用法: php ops/baidu-push.php --site=yigsite.cn --token=XXX [--dry-run] [--urls=...] [--sitemap=...] [--limit=2000]\n"
        . "token 也可走环境变量 BAIDU_PUSH_TOKEN；站点走 BAIDU_PUSH_SITE。详见文件头注释。\n");
}

$site  = trim((string) ($opt['site'] ?? getenv('BAIDU_PUSH_SITE') ?: ''));
$token = trim((string) ($opt['token'] ?? getenv('BAIDU_PUSH_TOKEN') ?: ''));
$dry   = isset($opt['dry-run']);
$limit = max(1, (int) ($opt['limit'] ?? 2000));

if ($site === '') {
    exit("缺少 --site（百度后台登记的站点，如 yigsite.cn）\n");
}
if ($token === '' && !$dry) {
    exit("缺少 --token。到 百度资源搜索平台 → 普通收录 → API提交 获取，或用环境变量 BAIDU_PUSH_TOKEN。\n");
}

/** 拉一个 URL 的正文，失败返回空串而不是让整批中断 */
function fetchText(string $url): string
{
    $ctx = stream_context_create([
        'http' => ['timeout' => 15, 'header' => "User-Agent: yigsite-baidu-push/1.0\r\n"],
        'ssl'  => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $body = @file_get_contents($url, false, $ctx);

    return is_string($body) ? $body : '';
}

/** 从 sitemap 索引递归收集 <loc>；只保留 <urlset> 里的页面地址 */
function collectSitemap(string $url, array &$urls, int $depth = 0): void
{
    if ($depth > 3 || in_array($url, $GLOBALS['__visited'] ?? [], true)) {
        return;
    }
    $GLOBALS['__visited'][] = $url;

    $xml = fetchText($url);
    if ($xml === '') {
        fwrite(STDERR, "  取不到 sitemap: {$url}\n");
        return;
    }

    // 索引文件：<sitemapindex>，继续展开
    if (str_contains($xml, '<sitemapindex')) {
        preg_match_all('#<loc>\s*([^<]+?)\s*</loc>#i', $xml, $m);
        foreach ($m[1] as $child) {
            collectSitemap(trim($child), $urls, $depth + 1);
        }
        return;
    }

    preg_match_all('#<loc>\s*([^<]+?)\s*</loc>#i', $xml, $m);
    foreach ($m[1] as $loc) {
        $urls[trim($loc)] = true;
    }
}

$urls = [];
if (isset($opt['urls'])) {
    foreach (explode(',', (string) $opt['urls']) as $u) {
        $u = trim($u);
        if ($u !== '') {
            $urls[$u] = true;
        }
    }
} else {
    collectSitemap(trim((string) ($opt['sitemap'] ?? DEFAULT_SITEMAP)), $urls);
}

$list = array_slice(array_keys($urls), 0, $limit);
// 只推 http(s) 且属于本站的地址，避免把外链 / 后台路径送过去
$list = array_values(array_filter($list, static function (string $u) use ($site): bool {
    if (!preg_match('#^https?://#i', $u)) {
        return false;
    }
    $host = strtolower((string) parse_url($u, PHP_URL_HOST));

    return $host === strtolower($site) || str_ends_with($host, '.' . strtolower($site));
}));

if ($list === []) {
    exit("没有可推送的 URL（检查 --sitemap / --urls / --site 是否匹配）\n");
}

echo '站点: ' . $site . ' | 待提交 ' . count($list) . " 条\n";
if ($dry) {
    foreach ($list as $u) {
        echo '  ' . $u . "\n";
    }
    exit("[dry-run] 未请求百度接口\n");
}

$endpoint = BAIDU_ENDPOINT . '?site=' . rawurlencode($site) . '&token=' . rawurlencode($token);
$body     = implode("\n", $list) . "\n";

if (!function_exists('curl_init')) {
    exit("需要 PHP curl 扩展\n");
}
$ch = curl_init($endpoint);
curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => $body,
    CURLOPT_HTTPHEADER     => ['Content-Type: text/plain'],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 30,
]);
$resp = curl_exec($ch);
$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
$err  = curl_error($ch);
curl_close($ch);

if ($resp === false || $code !== 200) {
    exit('推送失败: HTTP ' . $code . ' ' . $err . "\n");
}

$data = json_decode((string) $resp, true);
if (!is_array($data)) {
    exit('百度返回无法解析: ' . substr((string) $resp, 0, 300) . "\n");
}

echo '成功: ' . (int) ($data['success'] ?? 0) . ' 条 | 当日剩余额度: ' . (int) ($data['remain'] ?? 0) . "\n";
foreach (['not_same_site', 'not_valid'] as $key) {
    if (!empty($data[$key])) {
        echo $key . ': ' . implode(', ', array_slice((array) $data[$key], 0, 10)) . "\n";
    }
}
if (isset($data['message'])) {
    echo '提示: ' . (string) $data['message'] . "\n";
}
