<?php
/**
 * 把主站实例的库从「晨光咖啡演示站」换成「艺个站项目站」。
 * 用法：php apply-marketing.php /path/to/marketing-blueprint.json
 * 说明：只在主站实例执行；演示站实例保持原样。
 */
declare(strict_types=1);

// 既支持在项目根运行，也支持在 ops/ 下运行
$root = is_file(__DIR__ . '/vendor/autoload.php') ? __DIR__ : dirname(__DIR__);
require $root . '/vendor/autoload.php';

$bpFile = $argv[1] ?? '';
if ($bpFile === '' || !is_file($bpFile)) {
    fwrite(STDERR, "缺少蓝图文件\n");
    exit(2);
}
$raw = json_decode((string) file_get_contents($bpFile), true);
$bp  = $raw['blueprint'] ?? null;
if (!is_array($bp)) {
    fwrite(STDERR, "蓝图 JSON 无法解析或缺 blueprint 段\n");
    exit(2);
}

$app = new \think\App();
$app->initialize();

use think\facade\Db;

// 1) 删掉演示站（code=yigsite）及其子数据
$demoId = Db::name('site')->where('code', 'yigsite')->value('id');
if ($demoId) {
    $demoId = (int) $demoId;
    echo "删除演示站 site_id={$demoId}\n";
    // 区块放置表只有 block_id，需按区块反查
    $blockIds = Db::name('site_block')->where('site_id', $demoId)->column('id');
    if ($blockIds !== []) {
        Db::name('site_block_placement')->whereIn('block_id', $blockIds)->delete();
    }
    foreach ([
        'site_block', 'site_page', 'site_content', 'site_content_category',
        'site_menu', 'site_css', 'site_js', 'site_domain', 'site_form_entry', 'site_user',
    ] as $t) {
        $n = Db::name($t)->where('site_id', $demoId)->delete();
        printf("  清理 %-24s %d 行\n", $t, $n);
    }
    Db::name('site')->where('id', $demoId)->delete();
} else {
    echo "未发现演示站（可能已清理）\n";
}

// 2) 应用主站蓝图（mode=merge 幂等：同 code 再跑会更新）
try {
    $res = \app\api\service\BlueprintService::apply($bp, ['mode' => 'merge', 'dry_run' => false]);
} catch (\Throwable $e) {
    fwrite(STDERR, '应用蓝图失败：' . $e->getMessage() . "\n");
    exit(1);
}

echo "\n=== 蓝图结果 ===\n";
echo 'action: ' . (string) ($res['site']['action'] ?? '?') . "\n";
echo 'site_id: ' . (string) ($res['site']['id'] ?? '?') . "\n";
foreach ((array) ($res['counts'] ?? []) as $k => $v) {
    printf("  %-12s %s\n", $k, is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE));
}

// 3) 结果核对
echo "\n=== 库内站点 ===\n";
foreach (Db::name('site')->field('id,name,code,status')->select()->toArray() as $s) {
    printf("  #%s %s (%s) status=%s\n", $s['id'], $s['name'], $s['code'], $s['status']);
}
