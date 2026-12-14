<?php
/**
 * 按 WorkBuddy 开放平台要求校验技能包（本地预检）
 * 文档：https://open.workbuddy.cn/docs/skill
 *   frontmatter 必填：name / display_name / display_name_en / description /
 *                    description_zh / description_en / version / author
 *   结构：{skill-name}/SKILL.md（其它目录可选）
 */
declare(strict_types=1);

$dir = 'D:/www/yigsite/aiwork/siteweb-builder';
$md = (string) file_get_contents($dir . '/SKILL.md');

// 取 frontmatter
if (!preg_match('/^---\R(.*?)\R---\R/s', $md, $m)) {
    exit("✗ 没有 frontmatter\n");
}
$fm = $m[1];

// 极简 YAML 解析（只取顶层 key: value / 列表）
$fields = [];
$lines = preg_split('/\R/', $fm);
$cur = null;
foreach ($lines as $line) {
    if (preg_match('/^([a-zA-Z_-]+):\s*(.*)$/', $line, $mm)) {
        $cur = $mm[1];
        $v = trim($mm[2]);
        $fields[$cur] = $v === '' ? [] : trim($v, '"\'');
    } elseif (preg_match('/^\s+-\s*(.+)$/', $line, $mm) && $cur !== null) {
        if (!is_array($fields[$cur])) {
            $fields[$cur] = [];
        }
        $fields[$cur][] = trim($mm[1], '"\'');
    }
}

$required = ['name', 'display_name', 'display_name_en', 'description', 'description_zh', 'description_en', 'version', 'author'];
$ok = true;
echo "=== WorkBuddy 必填字段 ===\n";
foreach ($required as $k) {
    $present = isset($fields[$k]) && $fields[$k] !== '' && $fields[$k] !== [];
    printf("  %-18s %s\n", $k, $present ? '✓' : '✗ 缺失');
    if (!$present) {
        $ok = false;
    }
}

echo "\n=== 规范检查 ===\n";
// name 与目录名一致、kebab-case
$nameOk = ($fields['name'] ?? '') === basename($dir) && preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', (string) $fields['name']);
echo '  name 与目录名一致且 kebab-case: ' . ($nameOk ? '✓' : '✗') . "\n";
// version 形如 x.y.z
$verOk = (bool) preg_match('/^\d+\.\d+\.\d+$/', (string) $fields['version']);
echo '  version 是 SemVer: ' . ($verOk ? '✓' : '✗') . "\n";
// examples 最多 3 条
foreach (['examples_zh', 'examples_en'] as $k) {
    $n = is_array($fields[$k] ?? null) ? count($fields[$k]) : 0;
    echo "  {$k}: {$n} 条" . ($n > 3 ? ' ← 超过 3 条，官方说最多 3 条' : ' ✓') . "\n";
}

echo "\n=== 结构检查 ===\n";
$must = ['SKILL.md'];
foreach ($must as $f) {
    echo '  ' . $f . ': ' . (is_file($dir . '/' . $f) ? '✓' : '✗') . "\n";
}
foreach (['references', 'examples', 'tools', 'scripts', 'templates'] as $d) {
    if (is_dir($dir . '/' . $d)) {
        echo "  {$d}/: " . count(glob($dir . '/' . $d . '/*')) . " 个文件\n";
    }
}

echo "\n=== 品牌残留 ===\n";
$all = '';
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir)) as $f) {
    if ($f->isFile()) {
        $all .= file_get_contents($f->getPathname());
    }
}
foreach (['站群', 'gt_saas', '广推', 'guangtui', 'ufomail'] as $kw) {
    $n = substr_count($all, $kw);
    echo "  {$kw}: {$n}" . ($n > 0 ? ' ← 需处理' : ' ✓') . "\n";
}

echo "\n结果：" . ($ok ? '必填字段齐全' : '缺必填字段') . "\n";
