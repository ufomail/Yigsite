<?php
/**
 * WAL 模式的配套文案：首页 FAQ「怎么备份？」要说明 .db-wal / .db-shm
 */
declare(strict_types=1);

$bpFile = 'D:/www/yigsite/ops/marketing-blueprint.json';
$bag = json_decode((string) file_get_contents($bpFile), true);
if (!is_array($bag)) {
    exit("蓝图解析失败\n");
}

$newA = '复制 database/ 与 public/uploads/ 两个目录。'
    . '注意 SQLite 跑在 WAL 模式，database/ 下会多出 .db-wal 与 .db-shm 两个附属文件——'
    . '最稳的做法是先停站再复制三个文件；不停站的话，三个一起复制也能拿到一致快照，'
    . '但别只复制主库文件（WAL 里还有没合并进主库的增量）。';

$hit = 0;
foreach ($bag['blueprint']['pages'] as &$page) {
    if (($page['slug'] ?? '') !== 'home') {
        continue;
    }
    foreach ($page['blocks'] as &$b) {
        if (($b['block_key'] ?? '') !== 'faq-home') {
            continue;
        }
        foreach ($b['config']['items'] as &$item) {
            if (($item['q'] ?? '') === '怎么备份？') {
                $item['a'] = $newA;
                $hit++;
            }
        }
        unset($item);
    }
    unset($b);
}
unset($page);

file_put_contents($bpFile, json_encode($bag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
echo $hit > 0 ? "FAQ 备份口径已更新\n" : "未找到备份 FAQ\n";
