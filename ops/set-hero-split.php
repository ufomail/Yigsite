<?php
/**
 * 首页首屏改成「左右分栏型」（参考 cases.guangtuitech.com/p/clone-095 的版式）
 *   · 左侧一块视觉面板（演示站截图），右侧 kicker + 大标题 + 副标题 + 两个 pill 按钮
 *   · 原来的 hero 区块下线（status=0），保留以便回退
 * 幂等：重复执行只更新同一个 raw-html 区块。
 */
declare(strict_types=1);

$bpFile = 'D:/www/yigsite/ops/marketing-blueprint.json';
$bag = json_decode((string) file_get_contents($bpFile), true);
if (!is_array($bag)) {
    exit("蓝图解析失败\n");
}

$html = <<<'HTML'
<div class="yg-split">
  <div class="yg-w">
    <div class="yg-split__grid">
      <div class="yg-split__media">
        <img src="/static/site/shots/frontend-hero.png" alt="用本产品搭出来的演示站首屏" loading="eager" decoding="async">
      </div>
      <div class="yg-split__text">
        <p class="yg-kicker">PHP + SQLite · MIT 开源</p>
        <h1>AI 能直接操作的后台</h1>
        <p class="yg-lead">用 AI 建站，不再开盲盒——43 种区块各有参数契约，整站结构用一份蓝图一次写入，
          接口是 REST + JWT，仓库里还带了写给 Agent 的技能说明书。底座仍然是 PHP + SQLite，一个人也维护得动。</p>
        <div class="yg-ctas">
          <a class="yg-btn" href="/p/aiwork">看 AI 怎么建站</a>
          <a class="yg-btn yg-btn--ghost" href="https://demo.yigsite.cn" target="_blank" rel="noopener">打开在线演示</a>
        </div>
      </div>
    </div>
  </div>
</div>
<style>
.yg-w{max-width:1140px;margin:0 auto;padding:0 28px}
.yg-split{padding:64px 0 72px;border-bottom:1px solid #243149}
.yg-split__grid{display:grid;grid-template-columns:1.05fr .95fr;gap:44px;align-items:center}
.yg-split__media{
  border-radius:20px;overflow:hidden;border:1px solid #243149;
  background:linear-gradient(160deg,#4c8dff,#38bdf8);
}
.yg-split__media img{display:block;width:100%;height:auto}
.yg-kicker{
  font-size:12px;letter-spacing:.18em;text-transform:uppercase;
  color:#4c8dff;font-weight:700;margin:0 0 12px;
}
.yg-split__text h1{
  margin:0 0 18px;font-size:clamp(30px,3.6vw,46px);line-height:1.14;
  letter-spacing:-.02em;color:#eef3fb;font-weight:800;
}
.yg-lead{
  margin:0 0 24px;font-size:15.5px;line-height:1.75;color:#9fb0c9;max-width:52ch;
}
.yg-ctas{display:flex;gap:12px;flex-wrap:wrap}
.yg-btn{
  display:inline-block;padding:11px 22px;border-radius:999px;
  background:#4c8dff;color:#fff;font-weight:600;font-size:13.5px;text-decoration:none;
  transition:background .2s;
}
.yg-btn:hover{background:#3b7bf0}
.yg-btn--ghost{background:transparent;border:1px solid #243149;color:#eef3fb}
.yg-btn--ghost:hover{background:#131c2e;border-color:#4c8dff}
.yg-btn:focus-visible{outline:2px solid #4c8dff;outline-offset:3px}
@media (max-width:900px){
  .yg-split{padding:40px 0 48px}
  .yg-split__grid{grid-template-columns:1fr;gap:26px}
  .yg-split__media{order:-1}
  .yg-split__text h1{font-size:clamp(26px,7vw,34px)}
}
</style>
HTML;

$block = [
    'block_type' => 'raw-html',
    'block_key'  => 'home-split-hero',
    'title'      => '首屏（左右分栏）',
    'region'     => 'main',
    'config'     => ['html' => $html],
    'sortid'     => 5,
];

$hit = 0;
foreach ($bag['blueprint']['pages'] as &$page) {
    if (($page['slug'] ?? '') !== 'home') {
        continue;
    }
    $list = [];
    foreach ($page['blocks'] as $b) {
        $key = $b['block_key'] ?? '';
        // 原 hero 下线（保留记录，便于回退）
        if ($key === 'hero-home') {
            $b['status'] = 0;
            $list[] = $b;
            $list[] = $block;
            $hit++;
            continue;
        }
        if ($key === 'home-split-hero') {
            continue; // 由本次重新生成
        }
        $list[] = $b;
    }
    $page['blocks'] = $list;
}
unset($page);

file_put_contents($bpFile, json_encode($bag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
echo $hit > 0 ? "已插入分栏首屏，原 hero-home 下线\n" : "未找到 hero-home（可能已处理过）\n";
