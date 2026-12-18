<?php
/**
 * build-manifest.php —— 重建技能包的 manifest.json
 *
 * 为什么需要：manifest 是发版快照（版本 / 构建时间 / 每个文件的字节数与 SHA-256）。
 * 手工维护必然漂移（实测 v1.8 的清单里列了 PUBLISH.md，文件却早已不存在）。
 *
 * 用法（在技能根目录执行）：
 *   php scripts/build-manifest.php                 # 版本从 CHANGELOG 第一行解析
 *   php scripts/build-manifest.php --version=1.9.0 # 显式指定
 *
 * 产物：manifest.json（排除自身）
 * 退出码：0 成功 / 1 失败
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$self = __FILE__;
$manifestPath = $root . '/manifest.json';

$version = '';
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--version=')) {
        $version = substr($arg, 10);
    }
}

// 版本：优先参数；否则取 CHANGELOG 第一个 "## vX.Y" 行
if ($version === '') {
    $cl = @file_get_contents($root . '/CHANGELOG.md');
    if ($cl !== false && preg_match('/^##\s+v([0-9]+\.[0-9]+(?:\.[0-9]+)?)/m', $cl, $m)) {
        $version = $m[1];
    }
}
if ($version === '') {
    fwrite(STDERR, "cannot determine version (pass --version=X.Y.Z)\n");
    exit(1);
}

// 与技能内容无关、不该进清单的目录/文件
$skipDirs = ['.git', 'node_modules', '.idea', '__pycache__'];
$skipFiles = ['manifest.json'];

$files = [];
$it = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::SELF_FIRST
);

foreach ($it as $file) {
    /** @var SplFileInfo $file */
    if (!$file->isFile()) {
        continue;
    }
    $abs = $file->getPathname();
    $rel = str_replace('\\', '/', substr($abs, strlen($root) + 1));

    foreach ($skipDirs as $d) {
        if (str_starts_with($rel, $d . '/')) {
            continue 2;
        }
    }
    if (in_array($rel, $skipFiles, true)) {
        continue;
    }

    $files[] = [
        'path'   => $rel,
        'bytes'  => $file->getSize(),
        'sha256' => hash_file('sha256', $abs),
    ];
}

usort($files, static fn(array $a, array $b): int => strcmp($a['path'], $b['path']));

$manifest = [
    'name'       => basename($root),
    'version'    => $version,
    'built_at'   => (new DateTimeImmutable('now', new DateTimeZone('Asia/Shanghai')))->format('c'),
    'file_count' => count($files),
    'total_bytes'=> array_sum(array_column($files, 'bytes')),
];
if (is_file($root . '/icon.png')) {
    $manifest['icon'] = 'icon.png';
}
$manifest['files'] = $files;

$json = json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
if ($json === false || file_put_contents($manifestPath, $json . "\n") === false) {
    fwrite(STDERR, "cannot write manifest\n");
    exit(1);
}

printf("manifest.json written: %s v%s, %d files, %.1f KB\n",
    basename($root), $version, count($files), array_sum(array_column($files, 'bytes')) / 1024);
