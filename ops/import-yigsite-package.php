#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * 导入 SaaS 站点导出包到自部署版（gtsites）
 * ============================================================================
 * 用法：
 *   php tools/import-yigsite-package.php <export.zip> [--db=database/yigsite.db]
 *        [--uploads=public/uploads] [--site-id=70] [--dry-run] [--no-backup]
 *
 * 说明：
 *   · 只导入站点范围数据，不导入 SaaS 账号/域名/计费；
 *   · 先删除目标站点现有内容，再重新插入并重映射 page/block/分类 id；
 *   · 目标主题/布局必须已存在于当前代码；不存在则直接报错，不覆盖站点；
 *   · 默认先备份目标数据库，再事务写入。
 */

require __DIR__ . '/../vendor/autoload.php';

$args = $argv;
array_shift($args);
$positionals = [];
$opts = [];
foreach ($args as $arg) {
    if (str_starts_with($arg, '--')) {
        $body = substr($arg, 2);
        if (str_contains($body, '=')) {
            [$k, $v] = explode('=', $body, 2);
            $opts[$k] = $v;
        } else {
            $opts[$body] = true;
        }
    } else {
        $positionals[] = $arg;
    }
}

$zipFile = (string) ($positionals[0] ?? ($opts['zip'] ?? ''));
if ($zipFile === '') {
    fwrite(STDERR, "用法：php tools/import-yigsite-package.php <export.zip> [--db=...] [--uploads=...] [--site-id=N]\n");
    exit(2);
}
$root      = dirname(__DIR__);
$dbFile    = (string) ($opts['db'] ?? ($root . '/database/yigsite.db'));
$uploads   = (string) ($opts['uploads'] ?? ($root . '/public/uploads'));
$siteIdArg = isset($opts['site-id']) ? (int) $opts['site-id'] : 0;
$dryRun    = !empty($opts['dry-run']);
$noBackup  = !empty($opts['no-backup']);

if (!is_file($zipFile)) {
    fwrite(STDERR, "导出包不存在：{$zipFile}\n");
    exit(2);
}
if (!is_file($dbFile)) {
    fwrite(STDERR, "目标数据库不存在：{$dbFile}\n");
    exit(2);
}
if (!class_exists(ZipArchive::class)) {
    fwrite(STDERR, "当前 PHP 缺少 zip 扩展，无法读取导出包\n");
    exit(2);
}

$zip = new ZipArchive();
if ($zip->open($zipFile) !== true) {
    fwrite(STDERR, "无法打开导出包：{$zipFile}\n");
    exit(2);
}
$manifestJson = $zip->getFromName('manifest.json');
$dataJson     = $zip->getFromName('site-data.json');
if (!is_string($manifestJson) || !is_string($dataJson)) {
    fwrite(STDERR, "导出包缺少 manifest.json 或 site-data.json\n");
    exit(2);
}
$manifest = json_decode($manifestJson, true);
$data     = json_decode($dataJson, true);
if (!is_array($manifest) || !is_array($data) || ($manifest['format'] ?? '') !== 'yigsite-site-export') {
    fwrite(STDERR, "导出包格式不正确\n");
    exit(2);
}

$sourceSite = (array) (($data['cd_site'] ?? [])[0] ?? []);
if ($sourceSite === []) {
    fwrite(STDERR, "导出包没有 cd_site 数据\n");
    exit(2);
}
$theme = trim((string) ($sourceSite['theme_code'] ?? $manifest['site']['theme_code'] ?? ''));
$layout = trim((string) ($sourceSite['layout_key'] ?? $manifest['site']['layout_key'] ?? 'default'));
if ($theme === '' || !is_file($root . '/public/static/site/theme/' . $theme . '.css')) {
    fwrite(STDERR, "目标自部署版缺少主题：{$theme}（请先安装主题再导入）\n");
    exit(2);
}
$layout = $layout !== '' ? $layout : 'default';
if (!is_file($root . '/app/siteweb/view/layout/' . $layout . '.html')) {
    fwrite(STDERR, "目标自部署版缺少布局：{$layout}\n");
    exit(2);
}

$pdo = new PDO('sqlite:' . $dbFile);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$targetSite = null;
if ($siteIdArg > 0) {
    $st = $pdo->prepare('SELECT * FROM cd_site WHERE id = :id AND delete_time IS NULL LIMIT 1');
    $st->execute([':id' => $siteIdArg]);
    $targetSite = $st->fetch();
} else {
    $targetSite = $pdo->query('SELECT * FROM cd_site WHERE delete_time IS NULL ORDER BY id ASC LIMIT 1')->fetch();
}
if (!is_array($targetSite)) {
    fwrite(STDERR, "目标数据库没有可用站点，请先初始化自部署版站点，或指定存在的 --site-id\n");
    exit(2);
}
$siteId = (int) $targetSite['id'];
$counts = [];
foreach (['cd_site_page','cd_site_block','cd_site_content','cd_site_content_category','cd_site_menu','cd_site_css','cd_site_js','cd_site_form_entry'] as $t) {
    $counts[$t] = count((array) ($data[$t] ?? []));
}
if ($dryRun) {
    echo "dry-run：目标站点 #{$siteId} {$targetSite['name']}，主题={$theme}，布局={$layout}\n";
    foreach ($counts as $t => $n) {
        echo "  {$t}={$n}\n";
    }
    exit(0);
}

if (!$noBackup) {
    $bak = $dbFile . '.bak-' . date('Ymd-His');
    if (!@copy($dbFile, $bak)) {
        fwrite(STDERR, "备份目标数据库失败：{$bak}\n");
        exit(2);
    }
    echo "已备份数据库：{$bak}\n";
}

$tableCols = [];
$columns = static function (string $table) use ($pdo, &$tableCols): array {
    if (!isset($tableCols[$table])) {
        $tableCols[$table] = [];
        foreach ($pdo->query('PRAGMA table_info(' . $table . ')') as $r) {
            $tableCols[$table][] = $r['name'];
        }
    }
    return $tableCols[$table];
};

$insertRow = static function (string $table, array $row, array $override = []) use ($pdo, $columns): int {
    $cols = $columns($table);
    $names = [];
    $vals = [];
    foreach ($row as $k => $v) {
        if ($k === 'id' || !in_array($k, $cols, true)) {
            continue;
        }
        if (array_key_exists($k, $override)) {
            $v = $override[$k];
        }
        $names[] = $k;
        $vals[] = $v;
    }
    $sql = 'INSERT INTO ' . $table . ' ("' . implode('","', $names) . '") VALUES (' . implode(',', array_fill(0, count($names), '?')) . ')';
    $pdo->prepare($sql)->execute($vals);
    return (int) $pdo->lastInsertId();
};

$pdo->beginTransaction();
try {
    // 清空目标站点现有内容（按引用顺序）
    $pdo->prepare('DELETE FROM cd_site_block_placement WHERE page_id IN (SELECT id FROM cd_site_page WHERE site_id=:s) OR block_id IN (SELECT id FROM cd_site_block WHERE site_id=:s2)')
        ->execute([':s' => $siteId, ':s2' => $siteId]);
    foreach (['cd_site_block','cd_site_page','cd_site_content','cd_site_content_category','cd_site_menu','cd_site_css','cd_site_js','cd_site_form_entry'] as $t) {
        $pdo->prepare('DELETE FROM ' . $t . ' WHERE site_id = :s')->execute([':s' => $siteId]);
    }

    $ownerClear = ['site_id' => $siteId, 'owner_id' => ''];
    $pageMap = [];
    foreach ((array) ($data['cd_site_page'] ?? []) as $row) {
        $old = (int) ($row['id'] ?? 0);
        $new = $insertRow('cd_site_page', $row, $ownerClear);
        if ($old > 0) $pageMap[$old] = $new;
    }

    $catMap = [];
    $catRows = (array) ($data['cd_site_content_category'] ?? []);
    foreach ($catRows as $row) {
        $old = (int) ($row['id'] ?? 0);
        $new = $insertRow('cd_site_content_category', $row, $ownerClear + ['parent_id' => 0]);
        if ($old > 0) $catMap[$old] = $new;
    }
    foreach ($catRows as $row) {
        $old = (int) ($row['id'] ?? 0);
        $parent = (int) ($row['parent_id'] ?? 0);
        if ($old > 0 && $parent > 0 && isset($catMap[$old], $catMap[$parent])) {
            $pdo->prepare('UPDATE cd_site_content_category SET parent_id=:p WHERE id=:id')->execute([':p' => $catMap[$parent], ':id' => $catMap[$old]]);
        }
    }

    $menuMap = [];
    $menuRows = (array) ($data['cd_site_menu'] ?? []);
    foreach ($menuRows as $row) {
        $old = (int) ($row['id'] ?? 0);
        $new = $insertRow('cd_site_menu', $row, $ownerClear + ['parent_id' => 0]);
        if ($old > 0) $menuMap[$old] = $new;
    }
    foreach ($menuRows as $row) {
        $old = (int) ($row['id'] ?? 0);
        $parent = (int) ($row['parent_id'] ?? 0);
        if ($old > 0 && $parent > 0 && isset($menuMap[$old], $menuMap[$parent])) {
            $pdo->prepare('UPDATE cd_site_menu SET parent_id=:p WHERE id=:id')->execute([':p' => $menuMap[$parent], ':id' => $menuMap[$old]]);
        }
    }

    $blockMap = [];
    $blockRows = (array) ($data['cd_site_block'] ?? []);
    foreach ($blockRows as $row) {
        $old = (int) ($row['id'] ?? 0);
        $override = $ownerClear + ['page_id' => $pageMap[(int)($row['page_id'] ?? 0)] ?? 0, 'parent_id' => 0];
        $new = $insertRow('cd_site_block', $row, $override);
        if ($old > 0) $blockMap[$old] = $new;
    }
    foreach ($blockRows as $row) {
        $old = (int) ($row['id'] ?? 0);
        $parent = (int) ($row['parent_id'] ?? 0);
        if ($old > 0 && $parent > 0 && isset($blockMap[$old], $blockMap[$parent])) {
            $pdo->prepare('UPDATE cd_site_block SET parent_id=:p WHERE id=:id')->execute([':p' => $blockMap[$parent], ':id' => $blockMap[$old]]);
        }
    }

    foreach ((array) ($data['cd_site_block_placement'] ?? []) as $row) {
        $oldPage = (int) ($row['page_id'] ?? 0);
        $oldBlock = (int) ($row['block_id'] ?? 0);
        if (!isset($pageMap[$oldPage], $blockMap[$oldBlock])) {
            continue;
        }
        $pdo->prepare('INSERT INTO cd_site_block_placement(block_id,page_id,parent_id,region,sortid,status,delete_time) VALUES(:b,:p,:par,:r,:s,:st,:d)')
            ->execute([
                ':b' => $blockMap[$oldBlock],
                ':p' => $pageMap[$oldPage],
                ':par' => $blockMap[(int)($row['parent_id'] ?? 0)] ?? 0,
                ':r' => $row['region'] ?? 'main',
                ':s' => (int) ($row['sortid'] ?? 0),
                ':st' => (int) ($row['status'] ?? 1),
                ':d' => $row['delete_time'] ?? null,
            ]);
    }

    foreach ((array) ($data['cd_site_content'] ?? []) as $row) {
        $cat = (int) ($row['category_id'] ?? 0);
        $insertRow('cd_site_content', $row, $ownerClear + ['category_id' => $cat > 0 ? ($catMap[$cat] ?? 0) : 0]);
    }
    foreach (['cd_site_css','cd_site_js'] as $t) {
        foreach ((array) ($data[$t] ?? []) as $row) {
            $insertRow($t, $row, $ownerClear);
        }
    }
    foreach ((array) ($data['cd_site_form_entry'] ?? []) as $row) {
        $insertRow('cd_site_form_entry', $row, ['site_id' => $siteId, 'owner_id' => '', 'site_owner_id' => '']);
    }

    // 更新目标站点资料，但保留目标站自己的 code/domain/status/expire 等身份字段
    $allowedSite = ['name','theme_code','layout_key','default_lang','logo','phone','email','address','icp','seo_title','seo_keywords','seo_description','notify_webhook','notify_email','extra'];
    $updates = [];
    $params = [':id' => $siteId];
    foreach ($allowedSite as $field) {
        if (array_key_exists($field, $sourceSite)) {
            $updates[] = '"' . $field . '" = :' . $field;
            $params[':' . $field] = $sourceSite[$field];
        }
    }
    if ($updates !== []) {
        $pdo->prepare('UPDATE cd_site SET ' . implode(', ', $updates) . ', update_time=:now WHERE id=:id')
            ->execute($params + [':now' => time()]);
    }

    $pdo->commit();
    echo "数据库导入完成：站点 #{$siteId} {$targetSite['name']}\n";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "导入失败：{$e->getMessage()}\n");
    exit(2);
}

// 解出 uploads/（只从 ZIP 读取，限制在目标 uploads 目录内）
if (!is_dir($uploads)) {
    @mkdir($uploads, 0775, true);
}
$uploaded = 0;
for ($i = 0; $i < $zip->numFiles; $i++) {
    $name = (string) $zip->getNameIndex($i);
    if (!str_starts_with($name, 'uploads/')) {
        continue;
    }
    $rel = substr($name, strlen('uploads/'));
    if ($rel === '' || str_contains($rel, '..')) {
        continue;
    }
    $dest = rtrim(str_replace('\\', '/', $uploads), '/') . '/' . $rel;
    if (str_ends_with($name, '/')) {
        @mkdir($dest, 0775, true);
        continue;
    }
    @mkdir(dirname($dest), 0775, true);
    $in = $zip->getStream($name);
    if (!$in) {
        continue;
    }
    $out = @fopen($dest, 'wb');
    if (!$out) {
        fclose($in);
        continue;
    }
    stream_copy_to_stream($in, $out);
    fclose($in);
    fclose($out);
    $uploaded++;
}
$zip->close();
echo "上传文件导入：{$uploaded} 个 → {$uploads}\n";
