<?php
// 评测用：把页面上宣称的数字与配置里的事实对一遍
$root = 'D:/www/yigsite';

echo "=== 动效预设 ===\n";
$m = require $root . '/extend/base/config/sysblockmotion.php';
$presets = $m['presets'] ?? $m['motion'] ?? $m;
if (is_array($presets)) {
    $keys = array_keys($presets);
    $keys = array_filter($keys, 'is_string');
    echo '  预设数：' . count($keys) . "\n";
    echo '  清单：' . implode(', ', $keys) . "\n";
}

echo "\n=== 内容类型 ===\n";
$c = require $root . '/extend/base/config/sitecontent.php';
$types = $c['types'] ?? $c;
if (is_array($types)) {
    $keys = array_filter(array_keys($types), 'is_string');
    echo '  类型数：' . count($keys) . "\n";
    echo '  清单：' . implode(', ', $keys) . "\n";
}

echo "\n=== 区块类型（syssiteblock） ===\n";
$b = require $root . '/extend/base/config/syssiteblock.php';
$bk = $b['blocks'] ?? $b;
if (is_array($bk)) {
    $keys = array_filter(array_keys($bk), 'is_string');
    echo '  区块定义数：' . count($keys) . "\n";
}

echo "\n=== 数据库表数 ===\n";
$p = new PDO('sqlite:' . $root . '/database/yigsite.db');
echo '  ' . $p->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table'")->fetchColumn() . " 张\n";

echo "\n=== 代码行数（app + extend，不含 vendor） ===\n";
$lines = 0;
$files = 0;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/app'));
foreach ($it as $f) {
    if ($f->isFile() && $f->getExtension() === 'php') {
        $lines += count(file($f->getPathname()));
        $files++;
    }
}
echo "  app：{$files} 个 PHP 文件，{$lines} 行\n";

$lines2 = 0;
$files2 = 0;
$it2 = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/extend'));
foreach ($it2 as $f) {
    if ($f->isFile() && $f->getExtension() === 'php') {
        $lines2 += count(file($f->getPathname()));
        $files2++;
    }
}
echo "  extend：{$files2} 个 PHP 文件，{$lines2} 行\n";
echo '  合计：' . ($lines + $lines2) . " 行\n";
