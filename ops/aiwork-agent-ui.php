<?php
/**
 * 把 aiwork 页的「四场景」从后台截图改成 **Agent 对话界面**演示。
 *
 * 内容真实性：下面每条接口调用都是本机真实跑过的（登录、读布局、改区块、加动效、批量写内容、上传图片），
 * 状态码与返回结构取自真实响应；不虚构「AI 说了什么」之外的技术细节。
 */
declare(strict_types=1);

$bpFile = 'D:/www/yigsite/ops/marketing-blueprint.json';
$bag = json_decode((string) file_get_contents($bpFile), true);
if (!is_array($bag)) {
    exit("蓝图解析失败\n");
}

$scenes = [
    [
        'id'    => 'decorate',
        'tab'   => '装修站点',
        'user'  => '把首页首屏标题改成「每周三烘一次，周四送到你家」，副标题也顺手缩短一点。',
        'think' => '先读页面结构，确认首屏区块是哪个，再改它的参数。',
        'calls' => [
            ['GET', '/api/pages/411/layout', '200', 'main 区 7 个区块'],
            ['PUT', '/api/blocks/1885', '200', '区块已更新'],
        ],
        'done'  => '首屏标题已改，刷新前台就能看到。要顺便把这段文案的颜色调浅一点吗？',
    ],
    [
        'id'    => 'motion',
        'tab'   => '加动效',
        'user'  => '给首页那个功能网格加淡入上浮，时长 900，子项错峰 120。',
        'think' => '先取现有 config，合并 motion 再写回——只传 motion 会被契约校验拦下。',
        'calls' => [
            ['GET', '/api/blocks/1887', '200', '取回 items 等原有配置'],
            ['PUT', '/api/blocks/1887', '200', '区块已更新'],
            ['GET', '/', '200', 'data-motion="fade-up" --motion-duration:900ms'],
        ],
        'done'  => '动效已生效。这是区块级参数，用户系统开「减少动态效果」时会自动跳过。',
    ],
    [
        'id'    => 'schedule',
        'tab'   => '定时发文',
        'user'  => '写一篇烘焙笔记「水温这件事」，下周一早上 9 点发，类型选新闻。',
        'think' => '内容写入时把 publish_at 设成未来时间即可——前台按时间过滤，不需要定时任务。',
        'calls' => [
            ['POST', '/api/sites/yigsite/contents/batch', '200', '批量操作完成'],
            ['GET', '/', '200', '此刻前台不含该条（未到发布时间）'],
        ],
        'done'  => '已创建，发布时间到点后自动出现在前台，最多延迟约 1 分钟（整页缓存 60 秒）。',
    ],
    [
        'id'    => 'upload',
        'tab'   => '批量传图',
        'user'  => '把这批产品图传到媒体库，按「产品名-序号」命名，然后分别设成对应产品的封面。',
        'think' => '上传接口每次收一个文件，我逐张上传拿到 URL，再批量回填封面字段。',
        'calls' => [
            ['POST', '/api/upload/image', '200', '/uploads/site/yigsite/202612/…jpg'],
            ['POST', '/api/sites/yigsite/contents/batch', '200', '批量更新封面'],
        ],
        'done'  => '图片已入库并回填封面。后台一次只能传一张，批量靠接口循环——这是接口能力，不在界面上。',
    ],
];

$tabs = '';
$panels = '';
foreach ($scenes as $i => $s) {
    $on = $i === 0 ? ' is-on' : '';
    $tabs .= '<button type="button" class="yg-ag-tab' . $on . '" data-scene="' . $s['id'] . '">' . htmlspecialchars($s['tab'], ENT_QUOTES) . '</button>';

    $calls = '';
    foreach ($s['calls'] as $c) {
        $calls .= '<div class="yg-ag-call"><span class="yg-ag-m">' . htmlspecialchars($c[0], ENT_QUOTES) . '</span>'
            . '<code>' . htmlspecialchars($c[1], ENT_QUOTES) . '</code>'
            . '<span class="yg-ag-st">' . htmlspecialchars($c[2], ENT_QUOTES) . '</span>'
            . '<em>' . htmlspecialchars($c[3], ENT_QUOTES) . '</em></div>';
    }

    $panels .= <<<HTML
    <div class="yg-ag-panel{$on}" data-panel="{$s['id']}">
      <div class="yg-ag-msg yg-ag-user"><span class="yg-ag-who">你</span><p>{$s['user']}</p></div>
      <div class="yg-ag-msg yg-ag-ai">
        <span class="yg-ag-who">Agent</span>
        <p class="yg-ag-say">{$s['think']}</p>
        <div class="yg-ag-calls">{$calls}</div>
        <p class="yg-ag-done">{$s['done']}</p>
      </div>
    </div>
HTML;
}

$html = <<<HTML
<div class="yg-wrap">
  <div class="yg-head">
    <h2>在 Agent 里，你只需要说一句话</h2>
    <p>下面不是后台截图，是<strong>会话过程</strong>：你提需求，Agent 读结构、调接口、回报结果。切换标签看四个最常被问到的场景。</p>
  </div>
  <div class="yg-ag">
    <div class="yg-ag-bar">
      <span class="yg-ag-dots"><i></i><i></i><i></i></span>
      <span class="yg-ag-title">WorkBuddy / OpenCode · 站点：晨光咖啡</span>
    </div>
    <div class="yg-ag-tabs">{$tabs}</div>
    <div class="yg-ag-body">{$panels}</div>
  </div>
  <p class="yg-ag-note">会话内容按本机真实调用整理：登录、读布局、改区块、加动效、批量写内容、上传图片都是实跑过的，
    状态码与返回结构未虚构。想让 Agent 替你改站，把 <code>aiwork/siteweb-builder</code> 装进它的技能目录即可。</p>
</div>
<style>
.yg-wrap{max-width:1180px;margin:0 auto;padding:0 24px}
.yg-head h2{margin:0 0 .4em;font-size:clamp(24px,2.4vw,32px);letter-spacing:-.018em}
.yg-head p{margin:0 0 24px;color:var(--color-text-muted);max-width:74ch}
.yg-ag{border:1px solid var(--color-border);border-radius:16px;overflow:hidden;background:var(--color-bg-soft)}
.yg-ag-bar{display:flex;align-items:center;gap:10px;padding:12px 16px;border-bottom:1px solid var(--color-border);background:var(--color-bg)}
.yg-ag-dots{display:flex;gap:6px}
.yg-ag-dots i{width:10px;height:10px;border-radius:99px;background:var(--color-border);display:block}
.yg-ag-dots i:first-child{background:#f0685f}
.yg-ag-dots i:nth-child(2){background:#f3bd4e}
.yg-ag-dots i:nth-child(3){background:#5ac07a}
.yg-ag-title{font-size:12.5px;color:var(--color-text-muted);font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace}
.yg-ag-tabs{display:flex;flex-wrap:wrap;gap:8px;padding:14px 16px;border-bottom:1px solid var(--color-border);background:var(--color-bg)}
.yg-ag-tab{padding:7px 14px;border:1px solid var(--color-border);border-radius:999px;background:transparent;color:inherit;font:inherit;font-size:13.5px;cursor:pointer}
.yg-ag-tab:hover{border-color:var(--color-brand)}
.yg-ag-tab.is-on{background:var(--color-brand);border-color:var(--color-brand);color:#fff}
.yg-ag-tab:focus-visible{outline:2px solid var(--color-brand);outline-offset:3px}
.yg-ag-body{padding:20px 18px 24px}
.yg-ag-panel{display:none}
.yg-ag-panel.is-on{display:block}
.yg-ag-msg{margin-bottom:16px}
.yg-ag-who{display:inline-block;font-size:11.5px;letter-spacing:.06em;color:var(--color-text-muted);margin-bottom:6px}
.yg-ag-user p{margin:0;padding:12px 14px;border:1px solid var(--color-border);border-radius:12px 12px 12px 2px;background:var(--color-bg);max-width:70ch}
.yg-ag-ai{padding-left:0}
.yg-ag-say{margin:0 0 10px;color:var(--color-text-muted);font-size:14.5px;max-width:70ch}
.yg-ag-calls{display:grid;gap:6px;margin:0 0 10px}
.yg-ag-call{display:flex;align-items:baseline;gap:10px;flex-wrap:wrap;padding:9px 12px;border-radius:10px;background:var(--color-bg);border:1px solid var(--color-border);font-size:13px}
.yg-ag-m{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:11.5px;font-weight:600;color:var(--color-brand);min-width:38px}
.yg-ag-call code{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:12.5px;background:transparent;border:0;padding:0;color:inherit}
.yg-ag-st{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:11.5px;color:#12a150;min-width:30px}
.yg-ag-call em{font-style:normal;color:var(--color-text-muted);font-size:12.5px}
.yg-ag-done{margin:0;padding:11px 14px;border:1px solid var(--color-border);border-left:3px solid var(--color-brand);border-radius:10px;background:var(--color-bg);font-size:14px;max-width:70ch}
.yg-ag-note{font-size:13px;color:var(--color-text-muted);margin:14px 0 0;max-width:82ch}
@media (prefers-reduced-motion: no-preference){
  .yg-ag-panel.is-on{animation:ygAgIn .28s ease both}
  @keyframes ygAgIn{from{opacity:0;transform:translateY(4px)}to{opacity:1;transform:none}}
}
</style>
<script>
(function(){
  var tabs = [].slice.call(document.querySelectorAll('.yg-ag-tab'));
  var panels = [].slice.call(document.querySelectorAll('.yg-ag-panel'));
  function pick(id){
    tabs.forEach(function(t){ t.classList.toggle('is-on', t.getAttribute('data-scene') === id); });
    panels.forEach(function(p){ p.classList.toggle('is-on', p.getAttribute('data-panel') === id); });
  }
  tabs.forEach(function(t){ t.addEventListener('click', function(){ pick(t.getAttribute('data-scene')); }); });
})();
</script>
HTML;

$hit = 0;
foreach ($bag['blueprint']['pages'] as &$page) {
    if (($page['slug'] ?? '') !== 'aiwork') {
        continue;
    }
    foreach ($page['blocks'] as &$b) {
        if (($b['block_key'] ?? '') === 'aiwork-scenes') {
            $b['config']['html'] = $html;
            $hit++;
        }
    }
    unset($b);
}
unset($page);

file_put_contents($bpFile, json_encode($bag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
echo $hit > 0 ? "已把四场景换成 Agent 对话界面（{$hit} 个区块）\n" : "未找到 aiwork-scenes\n";
