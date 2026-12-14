<?php
/**
 * 在 /p/aiwork 的「四场景」之前插入「一句话安装技能」区块，
 * 并把 hero 的第一个 CTA 指向它。命令按技能包 INSTALL.md 里各 Agent 的真实技能目录。
 */
declare(strict_types=1);

$bpFile = 'D:/www/yigsite/ops/marketing-blueprint.json';
$bag = json_decode((string) file_get_contents($bpFile), true);
if (!is_array($bag)) {
    exit("蓝图解析失败\n");
}

$zip = '/static/download/siteweb-builder.zip';
$abs = 'https://yigsite.cn' . $zip;

// 每个 Agent 一条可复制的命令（下载 + 解压到该 Agent 的技能目录）
$targets = [
    [
        'id'    => 'claude',
        'label' => 'Claude Code',
        'cmd'   => "mkdir -p .claude/skills && curl -fsSL {$abs} -o sb.zip && unzip -oq sb.zip -d .claude/skills && rm sb.zip",
        'note'  => '项目级装到 <code>.claude/skills/</code>；想全局可用就把路径换成 <code>~/.claude/skills/</code>',
    ],
    [
        'id'    => 'opencode',
        'label' => 'opencode / DSH',
        'cmd'   => "mkdir -p .opencode/skills && curl -fsSL {$abs} -o sb.zip && unzip -oq sb.zip -d .opencode/skills && rm sb.zip",
        'note'  => '与 DSH 同构：都在工作区的 <code>.opencode/skills/</code> 下被扫描',
    ],
    [
        'id'    => 'workbuddy',
        'label' => 'WorkBuddy',
        'cmd'   => "mkdir -p .workbuddy/skills && curl -fsSL {$abs} -o sb.zip && unzip -oq sb.zip -d .workbuddy/skills && rm sb.zip",
        'note'  => '装好后技能面板里出现 <code>siteweb-builder</code> 即可用',
    ],
    [
        'id'    => 'windows',
        'label' => 'Windows (PowerShell)',
        'cmd'   => "iwr {$abs} -OutFile sb.zip; Expand-Archive sb.zip -DestinationPath .claude\\skills -Force; Remove-Item sb.zip",
        'note'  => '没有 <code>unzip</code> 的 Windows 用这条；把路径换成你所用 Agent 的技能目录',
    ],
];

$tabs = '';
$panels = '';
foreach ($targets as $i => $t) {
    $on = $i === 0 ? ' is-on' : '';
    $tabs .= '<button type="button" class="yg-in-tab' . $on . '" data-t="' . $t['id'] . '">' . htmlspecialchars($t['label'], ENT_QUOTES) . '</button>';
    $panels .= '<div class="yg-in-panel' . $on . '" data-p="' . $t['id'] . '">'
        . '<div class="yg-in-cmd"><code>' . htmlspecialchars($t['cmd'], ENT_QUOTES) . '</code>'
        . '<button type="button" class="yg-in-copy" data-copy="' . htmlspecialchars($t['cmd'], ENT_QUOTES) . '">复制</button></div>'
        . '<p class="yg-in-note">' . $t['note'] . '</p>'
        . '</div>';
}

$html = <<<HTML
<div class="yg-wrap">
  <div class="yg-head">
    <h2>一句话，把技能装进你的 Agent</h2>
    <p>技能包就是一个目录（<code>SKILL.md</code> + 参考文档 + 两个接口脚本）。
       选你用的 Agent，复制一条命令，它自己会下载解压到正确的技能目录。</p>
  </div>

  <div class="yg-in">
    <div class="yg-in-tabs">{$tabs}</div>
    <div class="yg-in-panels">{$panels}</div>
    <div class="yg-in-foot">
      <a class="yg-in-dl" href="{$zip}" download>直接下载 zip（118 KB）</a>
      <a class="yg-in-doc" href="/p/install">看完整教程：安装 → 自检 → 第一次改站 →</a>
    </div>
  </div>

  <ol class="yg-in-next">
    <li><b>装完先自检</b>：<code>bash tools/gt-api.sh doctor</code>（Windows 用 <code>tools\\gt-api.ps1 doctor</code>）——五项全过才算通。</li>
    <li><b>再把这三样给它</b>：<code>GT_API_BASE</code>、<code>GT_API_USER</code>、<code>GT_API_PASS</code>。口令只放环境变量。</li>
    <li><b>然后直接说需求</b>：「给首页加一个批发合作页」——它会先给结构，再调接口。</li>
  </ol>
</div>
<style>
.yg-wrap{max-width:1180px;margin:0 auto;padding:0 24px}
.yg-head h2{margin:0 0 .4em;font-size:clamp(24px,2.4vw,32px);letter-spacing:-.018em}
.yg-head p{margin:0 0 22px;color:var(--color-text-muted);max-width:74ch}
.yg-in{border:1px solid var(--color-border);border-radius:16px;overflow:hidden;background:var(--color-bg-soft)}
.yg-in-tabs{display:flex;flex-wrap:wrap;gap:8px;padding:14px 16px;border-bottom:1px solid var(--color-border);background:var(--color-bg)}
.yg-in-tab{padding:7px 14px;border:1px solid var(--color-border);border-radius:999px;background:transparent;color:inherit;font:inherit;font-size:13.5px;cursor:pointer}
.yg-in-tab:hover{border-color:var(--color-brand)}
.yg-in-tab.is-on{background:var(--color-brand);border-color:var(--color-brand);color:#fff}
.yg-in-tab:focus-visible{outline:2px solid var(--color-brand);outline-offset:3px}
.yg-in-panel{display:none;padding:16px}
.yg-in-panel.is-on{display:block}
.yg-in-cmd{position:relative;display:flex;gap:10px;align-items:flex-start}
.yg-in-cmd code{
  flex:1;display:block;padding:14px 16px;border-radius:12px;
  background:#0a101b;border:1px solid #243149;color:#dbe6f5;
  font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;
  font-size:12.5px;line-height:1.7;white-space:pre-wrap;word-break:break-all;
}
.yg-in-copy{
  flex:none;padding:10px 14px;border-radius:9px;cursor:pointer;font:inherit;font-size:13px;
  border:1px solid var(--color-border);background:var(--color-bg);color:inherit;
}
.yg-in-copy:hover{border-color:var(--color-brand);color:var(--color-brand)}
.yg-in-copy.is-ok{border-color:#12a150;color:#12a150}
.yg-in-note{margin:10px 0 0;font-size:13px;color:var(--color-text-muted)}
.yg-in-note code{font-size:12.5px}
.yg-in-foot{display:flex;flex-wrap:wrap;gap:16px;align-items:center;padding:14px 16px;border-top:1px solid var(--color-border);background:var(--color-bg)}
.yg-in-dl{font-size:13.5px;font-weight:600;color:var(--color-brand);text-decoration:none}
.yg-in-dl:hover{text-decoration:underline}
.yg-in-doc{font-size:13.5px;color:var(--color-text-muted);text-decoration:none}
.yg-in-doc:hover{color:var(--color-brand)}
.yg-in-next{margin:22px 0 0;padding-left:1.2em;color:var(--color-text-muted);font-size:14px;line-height:1.9}
.yg-in-next b{color:var(--color-text)}
.yg-in-next code{font-size:12.5px}
</style>
<script>
(function(){
  var tabs = [].slice.call(document.querySelectorAll('.yg-in-tab'));
  var panels = [].slice.call(document.querySelectorAll('.yg-in-panel'));
  tabs.forEach(function(t){
    t.addEventListener('click', function(){
      var id = t.getAttribute('data-t');
      tabs.forEach(function(x){ x.classList.toggle('is-on', x === t); });
      panels.forEach(function(p){ p.classList.toggle('is-on', p.getAttribute('data-p') === id); });
    });
  });
  [].slice.call(document.querySelectorAll('.yg-in-copy')).forEach(function(btn){
    btn.addEventListener('click', function(){
      var text = btn.getAttribute('data-copy') || '';
      var done = function(){ btn.textContent = '已复制'; btn.classList.add('is-ok'); setTimeout(function(){ btn.textContent = '复制'; btn.classList.remove('is-ok'); }, 1600); };
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(done, function(){ btn.textContent = '请手动复制'; });
      } else {
        var ta = document.createElement('textarea');
        ta.value = text; document.body.appendChild(ta); ta.select();
        try { document.execCommand('copy'); done(); } catch(e) { btn.textContent = '请手动复制'; }
        document.body.removeChild(ta);
      }
    });
  });
})();
</script>
HTML;

$installBlock = [
    'block_type' => 'raw-html',
    'block_key'  => 'aiwork-install',
    'title'      => '一句话安装',
    'region'     => 'main',
    'config'     => ['html' => $html],
    'sortid'     => 12,
];

$inserted = 0;
foreach ($bag['blueprint']['pages'] as &$page) {
    if (($page['slug'] ?? '') !== 'aiwork') {
        continue;
    }
    $list = [];
    foreach ($page['blocks'] as $b) {
        $key = $b['block_key'] ?? '';
        if ($key === 'aiwork-install') {
            continue; // 由本次重新生成
        }
        // hero 之后、四场景之前插入
        if ($key === 'aiwork-scenes' && $inserted === 0) {
            $list[] = $installBlock;
            $inserted = 1;
        }
        // hero 的首个 CTA 改指向安装
        if ($key === 'hero-aiwork' && isset($b['config']['ctas'])) {
            $b['config']['subtitle'] = '技能包装好，Agent 就能读文档、调接口，直接给你搭出整套页面。'
                . '先装它——一句话的事；装完跑一次自检，再看它能干什么。';
            $b['config']['ctas'] = [
                ['text' => '一句话安装', 'url' => '#install', 'style' => 'primary'],
                ['text' => '看四个场景', 'url' => '#scenes', 'style' => 'ghost'],
            ];
        }
        $list[] = $b;
    }
    if ($inserted === 0) {
        array_unshift($list, $installBlock);
    }
    $page['blocks'] = $list;
}
unset($page);

file_put_contents($bpFile, json_encode($bag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
echo $inserted ? "已插入「一句话安装」区块（在四场景之前）\n" : "已补插入（未找到 scenes 锚点）\n";
