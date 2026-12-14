<?php
/**
 * 首页「它有的，和它没有的」换表现方式：从两段纯列表 → 左右对照双栏卡。
 * 承诺内容不变（有 9 条 / 没有 4 条），只换结构与视觉。
 */
declare(strict_types=1);

$bpFile = 'D:/www/yigsite/ops/marketing-blueprint.json';
$bag = json_decode((string) file_get_contents($bpFile), true);
if (!is_array($bag)) {
    exit("蓝图解析失败\n");
}

$has = [
    ['AI 可操作', 'REST + JWT，区块参数有契约，整站结构可用蓝图一次写入'],
    ['页面与区块', '任意增删、调整顺序、单独下线，改完前台立刻生效'],
    ['43 种区块', '首屏、功能网格、对比表、价格表、FAQ、表单、图集、时间线……'],
    ['10 种内容类型', '分类、SEO 字段、封面、定时发布'],
    ['多级菜单', '页头与页脚各一套，支持站内路径与外链'],
    ['媒体库', '本地磁盘或阿里云 OSS，二选一'],
    ['账号与权限', '角色 + 节点级授权，够小团队分工'],
    ['完整 REST 接口', '站点 / 页面 / 区块 / 内容 / 菜单都有端点'],
    ['AI 技能包', 'Agent 读完说明书就能直接操作'],
];

$gtsites = '<a href="https://gtsites.guangtuitech.com/" target="_blank" rel="noopener">gtsites 站群系统</a>';
$hasNot = [
    ['多站点矩阵', '那是另一条产品线：' . $gtsites],
    ['插件市场与多套主题', '主题有 32 套，但没有应用商店'],
    ['安装向导', '包里自带演示库，删了要自己建'],
    ['会员、支付、审批流', '这类业务逻辑留给你的业务系统'],
];

$yes = '';
foreach ($has as $i => $it) {
    $yes .= '<li><span class="yg-cap-ico" aria-hidden="true">✓</span><span><b>' . htmlspecialchars($it[0], ENT_QUOTES) . '</b>'
        . '<em>' . htmlspecialchars($it[1], ENT_QUOTES) . '</em></span></li>';
}
$no = '';
foreach ($hasNot as $it) {
    // 第二条说明里可能含链接，保留 HTML
    $desc = in_array($it[0], ['多站点矩阵'], true) ? $it[1] : htmlspecialchars($it[1], ENT_QUOTES);
    $no .= '<li><span class="yg-cap-ico yg-cap-ico--no" aria-hidden="true">—</span><span><b>' . htmlspecialchars($it[0], ENT_QUOTES) . '</b>'
        . '<em>' . $desc . '</em></span></li>';
}

$html = <<<HTML
<div class="yg-wrap" id="capability">
  <div class="yg-cap-head">
    <h2>它有的，和它没有的</h2>
    <p>先说清楚边界：左边是现在就能用的，右边是明确不做的。写得这么直白，是为了你动手前就知道，
      而不是部署完才发现。</p>
  </div>
  <div class="yg-cap">
    <div class="yg-cap-col yg-cap-col--yes">
      <div class="yg-cap-title"><span>有这个</span><b>9</b></div>
      <ul class="yg-cap-list">{$yes}</ul>
    </div>
    <div class="yg-cap-col yg-cap-col--no">
      <div class="yg-cap-title"><span>没有这个</span><b>4</b></div>
      <ul class="yg-cap-list">{$no}</ul>
      <p class="yg-cap-tail">有几条是故意的：单站点版把「多站点、插件、会员支付」都留在了外面，
        换来的是一个人也能维护完。</p>
    </div>
  </div>
</div>
<style>
.yg-wrap{max-width:1180px;margin:0 auto;padding:0 24px}
.yg-cap-head h2{margin:0 0 .4em;font-size:clamp(24px,2.4vw,32px);letter-spacing:-.018em}
.yg-cap-head p{margin:0 0 26px;color:var(--color-text-muted);max-width:74ch}
.yg-cap{display:grid;grid-template-columns:1.15fr .85fr;gap:18px;align-items:start}
.yg-cap-col{border:1px solid #243149;border-radius:16px;padding:20px 20px 18px}
.yg-cap-col--yes{background:#131c2e}
.yg-cap-col--no{background:#0e1522}
.yg-cap-title{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:14px;padding-bottom:12px;border-bottom:1px solid #243149}
.yg-cap-title span{font-size:13px;letter-spacing:.14em;text-transform:uppercase;font-weight:700}
.yg-cap-col--yes .yg-cap-title span{color:#4c8dff}
.yg-cap-col--no .yg-cap-title span{color:#7c8aa3}
.yg-cap-title b{font-size:13px;font-weight:700;padding:2px 9px;border-radius:999px}
.yg-cap-col--yes .yg-cap-title b{background:rgba(76,141,255,.14);color:#8fb6ff}
.yg-cap-col--no .yg-cap-title b{background:rgba(124,138,163,.14);color:#9aa7bd}
.yg-cap-list{list-style:none;margin:0;padding:0;display:grid;gap:11px}
.yg-cap-col--yes .yg-cap-list{grid-template-columns:1fr 1fr;gap:11px 20px}
.yg-cap-list li{display:flex;gap:10px;align-items:flex-start;font-size:13.5px;line-height:1.6}
.yg-cap-ico{flex:none;width:17px;height:17px;border-radius:999px;display:grid;place-items:center;font-size:11px;font-weight:700;margin-top:2px}
.yg-cap-col--yes .yg-cap-ico{background:rgba(76,141,255,.16);color:#7fb0ff}
.yg-cap-col--no .yg-cap-ico{background:rgba(124,138,163,.12);color:#6f7b91}
.yg-cap-list b{display:block;font-weight:600;color:#eef3fb}
.yg-cap-col--no .yg-cap-list b{color:#b9c4d6;font-weight:600}
.yg-cap-list em{display:block;font-style:normal;color:#9fb0c9;font-size:12.5px;margin-top:2px}
.yg-cap-col--no .yg-cap-list em{color:#7c8aa3}
.yg-cap-list em a{color:#4c8dff;text-decoration:none}
.yg-cap-list em a:hover{text-decoration:underline}
.yg-cap-tail{margin:16px 0 0;padding-top:13px;border-top:1px solid #243149;font-size:12.5px;line-height:1.7;color:#7c8aa3}
@media (max-width:900px){
  .yg-cap{grid-template-columns:1fr}
  .yg-cap-col--yes .yg-cap-list{grid-template-columns:1fr}
}
</style>
HTML;

$hit = 0;
foreach ($bag['blueprint']['pages'] as &$page) {
    if (($page['slug'] ?? '') !== 'home') {
        continue;
    }
    $list = [];
    foreach ($page['blocks'] as $b) {
        if (($b['block_key'] ?? '') === 'home-capability') {
            $list[] = [
                'block_type' => 'raw-html',
                'block_key'  => 'home-capability',
                'title'      => '有的与没有的',
                'region'     => 'main',
                'config'     => ['html' => $html],
                'sortid'     => (int) ($b['sortid'] ?? 70),
            ];
            $hit++;
            continue;
        }
        $list[] = $b;
    }
    $page['blocks'] = $list;
}
unset($page);

file_put_contents($bpFile, json_encode($bag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
echo $hit > 0 ? "已换成双栏对照卡（有 9 / 没有 4）\n" : "未找到 home-capability\n";
