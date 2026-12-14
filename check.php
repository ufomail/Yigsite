<?php
/**
 * 轻应用自检（交付物自带，零依赖）
 *
 * 用法：php check.php [--json]
 * 检查：运行壳 / .env / manifest(v1·v2) / 数据库 / 应用数 / 应用目录 /
 *       库内声明的表 / 超管角色 / 菜单 / autoload；不需要 gtsys，也不需要 composer。
 * 退出码：0 通过 / 2 有失败项。
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('仅命令行运行');
}

$root   = __DIR__;
$json   = in_array('--json', $argv ?? [], true);
$checks = [];

$add = static function (string $name, bool $ok, string $detail = '') use (&$checks): void {
    $checks[] = ['name' => $name, 'ok' => $ok, 'detail' => $detail];
};

// 1) 运行壳
$shell = is_file($root . '/public/index.php') && is_file($root . '/think') && is_file($root . '/vendor/autoload.php');
$add('运行壳文件', $shell, $shell ? '' : '缺少 public/index.php / think / vendor/autoload.php');

// 2) .env
$envFile = $root . '/.env';
$env     = is_file($envFile) ? (parse_ini_file($envFile, true, INI_SCANNER_RAW) ?: []) : [];
$dbPath  = (string) ($env['DATABASE']['sqlite_path'] ?? '');
// 相对路径按产物根解析（与 config/database.php 口径一致；目录整体拷走后仍能定位）
if ($dbPath !== '' && preg_match('#^([A-Za-z]:[\\\\/]|/|\\\\)#', $dbPath) !== 1) {
    $dbPath = $root . '/' . preg_replace('#^[./\\\\]+#', '', str_replace('\\', '/', $dbPath));
}
$prefix  = (string) ($env['DATABASE']['prefix'] ?? 'cd_');
$envOk   = is_file($envFile)
    && strtolower((string) ($env['DATABASE']['driver'] ?? '')) === 'sqlite'
    && $dbPath !== '' && is_file($dbPath)
    && strtolower((string) ($env['CACHE']['driver'] ?? '')) === 'file'
    && strtolower((string) ($env['SESSION']['store'] ?? '')) === 'file';
$add('.env（sqlite + file 缓存/会话）', $envOk, $envOk ? '' : '缺少 .env，或 sqlite_path 指向的库文件不存在');

// 3) manifest（v1 单应用 / v2 套件）
$manifestFile = $root . '/manifest.json';
$manifest     = [];
if (is_file($manifestFile)) {
    $decoded  = json_decode((string) file_get_contents($manifestFile), true);
    $manifest = is_array($decoded) ? $decoded : [];
}
$format = (string) ($manifest['format'] ?? '');
$apps   = [];
// 格式名：社区版用 yigsite-*；历史包可能是 gtsys-standalone-*，一并接受（只读兼容，不再产出旧名）
$suiteFormats = ['yigsite-suite', 'gtsys-standalone-suite'];
$appFormats   = ['yigsite-app', 'gtsys-standalone-app'];
if (in_array($format, $suiteFormats, true)) {
    foreach ((array) ($manifest['suite']['apps'] ?? []) as $a) {
        if (is_array($a) && (string) ($a['app_dir'] ?? '') !== '') {
            $apps[] = $a;
        }
    }
} elseif (in_array($format, $appFormats, true) && (string) ($manifest['app_dir'] ?? '') !== '') {
    $apps[] = $manifest;
}
$known = in_array($format, array_merge($suiteFormats, $appFormats), true);
$add('manifest 可解析', $known && $apps !== [], $known ? count($apps) . ' 个应用' : '缺少或不识别 manifest.json');

// 4) 数据库文件
$dbRel  = (string) ($manifest['database'] ?? '');
$dbFile = $dbRel !== '' ? $root . '/' . str_replace('\\', '/', $dbRel) : $dbPath;
$add('数据库文件存在', $dbFile !== '' && is_file($dbFile), $dbFile !== '' ? $dbFile : 'manifest 未声明 database');

// 5) 库内容
if (is_file($dbFile)) {
    try {
        $pdo = new PDO('sqlite:' . $dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        // 轻应用可能只导业务表：纯前台（app_type=7）产物不含 cd_application / cd_table 等元数据表。
        // 这里逐项判断表是否存在，缺失时降级为说明项；否则整段会被 catch 成「库可读」失败
        // （2026-12-08 单应用导出的 siteweb 包实测：报 no such table: cd_table）。
        $hasTable = static function (string $name) use ($pdo): bool {
            $stmt = $pdo->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name = ?");
            $stmt->execute([$name]);
            return (bool) $stmt->fetchColumn();
        };

        $dbApps = [];
        $roles  = [];
        if ($hasTable($prefix . 'application')) {
            foreach ($pdo->query("SELECT app_id, app_dir, config FROM {$prefix}application")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $dbApps[(string) $r['app_dir']] = (string) $r['app_id'];
                $cfg = json_decode((string) ($r['config'] ?? ''), true) ?: [];
                if (($cfg['login_super_role'] ?? '') !== '') {
                    $roles[(string) $cfg['login_super_role']] = true;
                }
            }
            $add('库内应用数与 manifest 一致', count($dbApps) === count($apps), '库内 ' . count($dbApps) . ' / manifest ' . count($apps));

            $notInDb = [];
            foreach ($apps as $a) {
                if (!isset($dbApps[(string) $a['app_dir']])) {
                    $notInDb[] = (string) $a['app_dir'];
                }
            }
            $add('manifest 应用都在库内', $notInDb === [], implode(',', $notInDb));
        } else {
            $add('库内应用记录', true, '本包不含 ' . $prefix . 'application（纯前台应用无元数据表）');
        }

        $missingDirs = [];
        foreach ($apps as $a) {
            $dir  = (string) $a['app_dir'];
            $type = (int) ($a['app_type'] ?? 0);
            $base = $root . '/app/' . $dir;
            if ($type === 4) {
                $reg  = $base . '/command/register.php';
                $cmds = is_file($reg) ? include $reg : [];
                if (!is_array($cmds) || $cmds === []) {
                    $missingDirs[] = $dir . '(command)';
                }
            } elseif (!is_dir($base . '/controller')) {
                $missingDirs[] = $dir . '(controller)';
            }
        }
        $add('应用目录齐备', $missingDirs === [], implode('，', $missingDirs));

        if ($hasTable($prefix . 'table')) {
            $missingTables = [];
            foreach ($pdo->query("SELECT table_name, table_type FROM {$prefix}table")->fetchAll(PDO::FETCH_ASSOC) as $t) {
                if (in_array((string) ($t['table_type'] ?? ''), ['virtual', 'form'], true)) {
                    continue; // 虚拟表 / 通用表单没有物理表
                }
                $physical = $prefix . (string) $t['table_name'];
                $exists   = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name=" . $pdo->quote($physical))->fetchColumn();
                if (!$exists) {
                    $missingTables[] = $physical;
                }
            }
            $add('库内声明的表齐备', $missingTables === [], implode(',', array_unique($missingTables)));
        } else {
            $add('业务表齐备', true, '本包不含 ' . $prefix . 'table（纯前台应用无元数据表）');
        }

        if ($roles !== [] && $hasTable($prefix . 'role')) {
            $roleMissing = [];
            foreach (array_keys($roles) as $roleId) {
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$prefix}role WHERE role_id = ?");
                $stmt->execute([$roleId]);
                if ((int) $stmt->fetchColumn() === 0) {
                    $roleMissing[] = $roleId;
                }
            }
            $add('超管角色随包', $roleMissing === [], implode(',', $roleMissing));
        }

        if ($hasTable($prefix . 'menu')) {
            $menus = (int) $pdo->query("SELECT COUNT(*) FROM {$prefix}menu")->fetchColumn();
            $add('库内菜单非空', $menus > 0, "{$prefix}menu={$menus}");
        }
    } catch (Throwable $e) {
        $add('库可读', false, $e->getMessage());
    }
}

// 6) 跨应用配置契约（不依赖数据库，先于 autoload 检查）
// 前台/接口/后台多处**直接 require `app/sys/config/<x>.php`** 读契约（不经 config() 加载），
// 缺这些文件时 `/news` `/cases` `/products` 等频道页整片 404，而首页与后台正常。
$needCfg = ['sitecontent.php', 'syssiteblock.php', 'syslayout.php', 'systhemelayout.php', 'sysblockmotion.php', 'sysaction.php'];
$missCfg = [];
foreach ($needCfg as $cfgFile) {
    if (!is_file($root . '/app/sys/config/' . $cfgFile)) {
        $missCfg[] = $cfgFile;
    }
}
$add('跨应用配置齐备', $missCfg === [], $missCfg === [] ? '' : '缺少 app/sys/config/' . implode('、', $missCfg) . '（频道页与区块契约会失效）');

// 7) autoload 完整性
$autoload = $root . '/vendor/composer/autoload_files.php';
if (is_file($autoload)) {
    $lost = [];
    foreach ((array) require $autoload as $f) {
        if (!is_file((string) $f)) {
            $lost[] = basename((string) $f);
        }
    }
    $add('autoload files 完整', $lost === [], implode(',', $lost));
}

$failed = array_values(array_filter($checks, static fn(array $c): bool => !$c['ok']));
$ok     = $failed === [];

if ($json) {
    echo json_encode([
        'ok'     => $ok,
        'out'    => $root,
        'format' => $format,
        'apps'   => $apps,
        'checks' => $checks,
        'failed' => count($failed),
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), PHP_EOL;
} else {
    echo '轻应用自检：' . $root . PHP_EOL . PHP_EOL;
    foreach ($checks as $c) {
        echo '  [' . ($c['ok'] ? 'OK' : '!!') . '] ' . $c['name'] . ($c['detail'] !== '' ? ' — ' . $c['detail'] : '') . PHP_EOL;
    }
    echo PHP_EOL . ($ok ? '结果：通过（' . count($apps) . ' 个应用）' : '结果：未通过（' . count($failed) . ' 项）') . PHP_EOL;
}

exit($ok ? 0 : 2);