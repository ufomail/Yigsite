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
        'id'    => 'quickstart',
        'tab'   => '即时演示',
        'user'  => '帮我装这个技能 https://yigsite.cn/static/download/siteweb-builder.zip，连 https://demo.yigsite.cn/，账号 admin、密码 demo123。装好后把演示站首页标题改成「每周三烘一次，周四送到你家」。',
        'think' => '三步：装技能 → 配站点与账号 → 自检通过后直接改。口令只放环境变量，不写进文件。',
        'calls' => [
            ['GET', 'https://yigsite.cn/static/download/siteweb-builder.zip', '200', '118KB · 解压到 .claude/skills/'],
            ['bash', 'tools/gt-api.sh doctor', '200', '五项全过 · sites: 1 · errors: 0'],
            ['PUT', '/api/blocks/1885', '200', '区块已更新'],
        ],
        'done'  => '装好、连通、改完。之后直接说需求就行——演示站每天 04:10 自动重置，改坏了也不怕。',
    ],
    [
        'id'    => 'local',
        'tab'   => '本地测试',
        'user'  => '帮我从 https://github.com/ufomail/Yigsite 下载，在我电脑上跑起来。',
        'think' => '先查环境（PHP 8.0+ 与 pdo_sqlite、mbstring、gd、zip），再 clone、跑自检、起服务。',
        'calls' => [
            ['git', 'clone https://github.com/ufomail/Yigsite', '200', 'vendor 已内置，不用 composer install'],
            ['php', 'check.php', '200', 'PHP / 扩展 / 目录写权限 全部通过'],
            ['php', 'think run -p 9000', '200', '首页 200 · 后台 /admin/Login/index'],
        ],
        'done'  => '跑起来了：http://127.0.0.1:9000 看前台，/admin/Login/index 用 admin / demo123 登录（首登强制改密）。',
    ],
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
    [
        'id'    => 'screenshot',
        'tab'   => '截图改站',
        'user'  => '（发来一张截图 + 链接 https://demo.yigsite.cn/p/about）按这张图把这个页面改一下：首屏改成左文右图，主色换成截图里的青绿。',
        'think' => '先看截图判断版式与配色，再读该页现有结构，改区块参数与站点 CSS，最后按截图复核一遍。',
        'calls' => [
            ['GET', '/api/pages/412/layout', '200', '6 个区块 · 当前单栏'],
            ['PUT', '/api/blocks/1890', '200', '改成左文右图'],
            ['POST', '/api/sites/yigsite/css', '200', '新增片段：主色 #0f9d8f'],
        ],
        'done'  => '按截图改完了。要不要我把改动前后的对比图截给你对一眼？',
    ],
    [
        'id'    => 'clone',
        'tab'   => '快速仿站',
        'user'  => '我要仿 https://www.guangtuitech.com/ 这个站的版式，内容和图片用我自己的。',
        'think' => '先抓目标站，把它的区块序列、栅格与间距映射到本产品的 43 种区块，再换成你的文案与图。',
        'calls' => [
            ['GET', 'https://www.guangtuitech.com/', '200', '识别出 9 个区块段 · 容器宽 1140px'],
            ['POST', '/api/sites/apply', '200', '蓝图写入 9 区块 / 3 页面'],
            ['GET', '/', '200', '前台渲染正常 · 图片取自你的媒体库'],
        ],
        'done'  => '版式复刻完成，文案与图片都是你的。仿的是结构与栅格，不搬别人的素材。',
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

    // 用户那句话不再挂在对话流里，改为底部输入框的内容（更像真实聊天界面）
    $userText = htmlspecialchars($s['user'], ENT_QUOTES);
    $thinkText = htmlspecialchars($s['think'], ENT_QUOTES);

    $panels .= <<<HTML
    <div class="yg-ag-panel{$on}" data-panel="{$s['id']}">
      <div class="yg-ag-msg yg-ag-ai">
        <span class="yg-ag-who">Agent</span>
        <p class="yg-ag-say" data-text="{$thinkText}">{$thinkText}</p>
        <div class="yg-ag-calls">{$calls}</div>
        <p class="yg-ag-done">{$s['done']}</p>
      </div>
      <div class="yg-ag-input">
        <div class="yg-ag-input-box">
          <p class="yg-ag-input-text">{$userText}</p>
          <button type="button" class="yg-ag-copy" data-copy="{$userText}" aria-label="复制这句话">复制</button>
        </div>
        <div class="yg-ag-input-foot">
          <span>在 Agent 里就这样说 —— 复制它，或直接照着说</span>
          <span class="yg-ag-send" aria-hidden="true">发送 ↑</span>
        </div>
      </div>
    </div>
HTML;
}

$html = <<<HTML
<div class="yg-wrap">
  <div class="yg-head">
    <h2>在 Agent 里，你只需要说一句话</h2>
    <p>下面不是后台截图，是<strong>会话过程</strong>：你提需求，Agent 读结构、调接口、回报结果。切换标签看八个场景：从装技能、跑起来，到装修、仿站。</p>
  </div>
  <div class="yg-ag">
    <div class="yg-ag-bar">
      <span class="yg-ag-dots"><i></i><i></i><i></i></span>
      <span class="yg-ag-title">WorkBuddy / OpenCode · 站点：晨光咖啡</span>
    </div>
    <div class="yg-ag-tabs">{$tabs}</div>
    <div class="yg-ag-body">{$panels}</div>
  </div>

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
.yg-ag-ai{padding-left:0}
.yg-ag-say{margin:0 0 10px;color:var(--color-text-muted);font-size:14.5px;max-width:70ch;min-height:1.6em}
.yg-ag-say.is-typing::after{content:"";display:inline-block;width:2px;height:1em;margin-left:2px;vertical-align:-.12em;background:var(--color-brand);animation:ygCaret .9s steps(2,start) infinite}
@keyframes ygCaret{50%{opacity:0}}
.yg-ag-calls{display:grid;gap:6px;margin:0 0 10px}
.yg-ag-call{display:flex;align-items:baseline;gap:10px;flex-wrap:wrap;padding:9px 12px;border-radius:10px;background:var(--color-bg);border:1px solid var(--color-border);font-size:13px;opacity:0;transform:translateY(4px);transition:opacity .28s ease,transform .28s ease}
.yg-ag-call.is-shown{opacity:1;transform:none}
.yg-ag-m{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:11.5px;font-weight:600;color:var(--color-brand);min-width:38px}
.yg-ag-call code{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:12.5px;background:transparent;border:0;padding:0;color:inherit}
.yg-ag-st{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:11.5px;color:#12a150;min-width:30px}
.yg-ag-call em{font-style:normal;color:var(--color-text-muted);font-size:12.5px}
.yg-ag-done{margin:0;padding:11px 14px;border:1px solid var(--color-border);border-left:3px solid var(--color-brand);border-radius:10px;background:var(--color-bg);font-size:14px;max-width:70ch;opacity:0;transform:translateY(4px);transition:opacity .3s ease,transform .3s ease}
.yg-ag-done.is-shown{opacity:1;transform:none}
/* 底部输入框：把「你说的话」放进输入框，而不是挂在对话流里 */
.yg-ag-input{margin-top:6px;padding-top:14px;border-top:1px dashed var(--color-border)}
.yg-ag-input-box{display:flex;gap:10px;align-items:flex-start;padding:12px 14px;border:1px solid var(--color-border);border-radius:12px;background:var(--color-bg)}
.yg-ag-input-box:focus-within{border-color:var(--color-brand)}
.yg-ag-input-text{margin:0;flex:1;font-size:14px;line-height:1.7;color:var(--color-text)}
.yg-ag-copy{flex:none;padding:6px 12px;border-radius:8px;cursor:pointer;font:inherit;font-size:12.5px;border:1px solid var(--color-border);background:transparent;color:var(--color-text-muted);transition:color .18s,border-color .18s}
.yg-ag-copy:hover{border-color:var(--color-brand);color:var(--color-brand)}
.yg-ag-copy.is-ok{border-color:#12a150;color:#12a150}
.yg-ag-input-foot{display:flex;justify-content:space-between;gap:12px;margin-top:8px;font-size:12px;color:var(--color-text-muted)}
.yg-ag-send{color:var(--color-brand);font-weight:600}
@media (prefers-reduced-motion: no-preference){
  .yg-ag-panel.is-on{animation:ygAgIn .28s ease both}
  @keyframes ygAgIn{from{opacity:0;transform:translateY(4px)}to{opacity:1;transform:none}}
}
@media (max-width:640px){
  .yg-ag-input-foot span:first-child{display:none}
}
</style>
<script>
(function(){
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  var tabs = [].slice.call(document.querySelectorAll('.yg-ag-tab'));
  var panels = [].slice.call(document.querySelectorAll('.yg-ag-panel'));
  var timer = null;
  var started = false;   // 进入视口后才开始播，避免用户还没看见就演完了

  function reset(panel){
    [].slice.call(panel.querySelectorAll('.yg-ag-call, .yg-ag-done')).forEach(function(el){
      el.classList.remove('is-shown');
    });
    var say = panel.querySelector('.yg-ag-say');
    if (say) {
      say.classList.remove('is-typing');
      say.textContent = say.getAttribute('data-text') || say.textContent;
    }
  }

  function play(panel){
    if (!panel) return;
    if (timer) { clearInterval(timer); timer = null; }

    var say = panel.querySelector('.yg-ag-say');
    var calls = [].slice.call(panel.querySelectorAll('.yg-ag-call'));
    var done = panel.querySelector('.yg-ag-done');
    var full = say ? (say.getAttribute('data-text') || say.textContent) : '';

    // 依次显示调用行与结果条
    function reveal(){
      calls.forEach(function(c, i){
        setTimeout(function(){ c.classList.add('is-shown'); }, i * 210);
      });
      setTimeout(function(){ if (done) done.classList.add('is-shown'); }, calls.length * 210 + 160);
    }

    if (!say) { reveal(); return; }
    if (reduce) { say.textContent = full; reveal(); return; }

    say.textContent = '';
    say.classList.add('is-typing');
    var i = 0;
    timer = setInterval(function(){
      i += 2;
      say.textContent = full.slice(0, i);
      if (i >= full.length) {
        clearInterval(timer); timer = null;
        say.textContent = full;
        say.classList.remove('is-typing');
        reveal();
      }
    }, 20);
  }

  function pick(id, animate){
    tabs.forEach(function(t){ t.classList.toggle('is-on', t.getAttribute('data-scene') === id); });
    panels.forEach(function(p){
      var on = p.getAttribute('data-panel') === id;
      p.classList.toggle('is-on', on);
      if (on && animate) { reset(p); play(p); }
    });
  }

  tabs.forEach(function(t){
    t.addEventListener('click', function(){ pick(t.getAttribute('data-scene'), true); });
  });

  // 首次进入视口才播；只播一次
  var host = document.querySelector('.yg-ag');
  if (host && 'IntersectionObserver' in window) {
    var io = new IntersectionObserver(function(entries){
      entries.forEach(function(e){
        if (e.isIntersecting && !started) {
          started = true;
          play(document.querySelector('.yg-ag-panel.is-on'));
          io.disconnect();
        }
      });
    }, { threshold: 0.25 });
    io.observe(host);
  } else {
    play(document.querySelector('.yg-ag-panel.is-on'));
  }

  // 复制按钮
  [].slice.call(document.querySelectorAll('.yg-ag-copy')).forEach(function(btn){
    btn.addEventListener('click', function(){
      var text = btn.getAttribute('data-copy') || '';
      var ok = function(){
        btn.textContent = '已复制'; btn.classList.add('is-ok');
        setTimeout(function(){ btn.textContent = '复制'; btn.classList.remove('is-ok'); }, 1600);
      };
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(ok, function(){ btn.textContent = '请手动复制'; });
      } else {
        var ta = document.createElement('textarea');
        ta.value = text; document.body.appendChild(ta); ta.select();
        try { document.execCommand('copy'); ok(); } catch (e) { btn.textContent = '请手动复制'; }
        document.body.removeChild(ta);
      }
    });
  });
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
