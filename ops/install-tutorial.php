<?php
/**
 * 新建教程页 /p/install：安装技能 → 配环境 → 自检 → 第一次改站。
 * 所有命令与路径取自技能包 INSTALL.md 与 tools 脚本的真实用法。
 */
declare(strict_types=1);

$bpFile = 'D:/www/yigsite/ops/marketing-blueprint.json';
$bag = json_decode((string) file_get_contents($bpFile), true);
if (!is_array($bag)) {
    exit("蓝图解析失败\n");
}

$zip = '/static/download/siteweb-builder.zip';
$abs = 'https://yigsite.cn' . $zip;

/* ---------- 组件：一句话安装（与 aiwork 页同款，入口不同各自需要） ---------- */
$targets = [
    ['id' => 'claude',    'label' => 'Claude Code', 'dir' => '.claude/skills',    'cmd' => "mkdir -p .claude/skills && curl -fsSL {$abs} -o sb.zip && unzip -oq sb.zip -d .claude/skills && rm sb.zip"],
    ['id' => 'opencode',  'label' => 'opencode / DSH', 'dir' => '.opencode/skills', 'cmd' => "mkdir -p .opencode/skills && curl -fsSL {$abs} -o sb.zip && unzip -oq sb.zip -d .opencode/skills && rm sb.zip"],
    ['id' => 'workbuddy', 'label' => 'WorkBuddy', 'dir' => '.workbuddy/skills', 'cmd' => "mkdir -p .workbuddy/skills && curl -fsSL {$abs} -o sb.zip && unzip -oq sb.zip -d .workbuddy/skills && rm sb.zip"],
    ['id' => 'windows',   'label' => 'Windows', 'dir' => '.claude\\skills', 'cmd' => "iwr {$abs} -OutFile sb.zip; Expand-Archive sb.zip -DestinationPath .claude\\skills -Force; Remove-Item sb.zip"],
];
$tabs = '';
$panels = '';
foreach ($targets as $i => $t) {
    $on = $i === 0 ? ' is-on' : '';
    $tabs .= '<button type="button" class="cl-tab' . $on . '" data-t="' . $t['id'] . '">' . htmlspecialchars($t['label'], ENT_QUOTES) . '</button>';
    $panels .= '<div class="cl-panel' . $on . '" data-p="' . $t['id'] . '">'
        . '<div class="cl-cmd"><code>' . htmlspecialchars($t['cmd'], ENT_QUOTES) . '</code>'
        . '<button type="button" class="cl-copy" data-copy="' . htmlspecialchars($t['cmd'], ENT_QUOTES) . '">复制</button></div>'
        . '<p class="cl-dir">解压后应得到 <code>' . htmlspecialchars($t['dir'], ENT_QUOTES) . '/siteweb-builder/SKILL.md</code></p>'
        . '</div>';
}

$installBox = <<<HTML
<div class="cl-install">
  <div class="cl-tabs">{$tabs}</div>
  <div class="cl-panels">{$panels}</div>
  <div class="cl-foot">
    <a href="{$zip}" download>下载 zip（118 KB）</a>
    <span>·</span>
    <a href="https://github.com/ufomail/Yigsite/tree/main/aiwork/siteweb-builder" target="_blank" rel="noopener">在仓库里看源码</a>
  </div>
</div>
<style>
.cl-install{border:1px solid var(--color-border);border-radius:16px;overflow:hidden;background:var(--color-bg-soft);margin:18px 0 8px}
.cl-tabs{display:flex;flex-wrap:wrap;gap:8px;padding:14px 16px;border-bottom:1px solid var(--color-border);background:var(--color-bg)}
.cl-tab{padding:7px 14px;border:1px solid var(--color-border);border-radius:999px;background:transparent;color:inherit;font:inherit;font-size:13.5px;cursor:pointer}
.cl-tab:hover{border-color:var(--color-brand)}
.cl-tab.is-on{background:var(--color-brand);border-color:var(--color-brand);color:#fff}
.cl-tab:focus-visible{outline:2px solid var(--color-brand);outline-offset:3px}
.cl-panel{display:none;padding:16px}
.cl-panel.is-on{display:block}
.cl-cmd{display:flex;gap:10px;align-items:flex-start}
.cl-cmd code{flex:1;display:block;padding:14px 16px;border-radius:12px;background:#0a101b;border:1px solid #243149;color:#dbe6f5;font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:12.5px;line-height:1.7;white-space:pre-wrap;word-break:break-all}
.cl-copy{flex:none;padding:10px 14px;border-radius:9px;cursor:pointer;font:inherit;font-size:13px;border:1px solid var(--color-border);background:var(--color-bg);color:inherit}
.cl-copy:hover{border-color:var(--color-brand);color:var(--color-brand)}
.cl-copy.is-ok{border-color:#12a150;color:#12a150}
.cl-dir{margin:10px 0 0;font-size:13px;color:var(--color-text-muted)}
.cl-foot{display:flex;flex-wrap:wrap;gap:10px;align-items:center;padding:13px 16px;border-top:1px solid var(--color-border);background:var(--color-bg);font-size:13.5px}
.cl-foot a{color:var(--color-brand);text-decoration:none}
.cl-foot a:hover{text-decoration:underline}
.cl-foot span{color:var(--color-text-muted)}
</style>
<script>
(function(){
  var tabs=[].slice.call(document.querySelectorAll('.cl-tab')), panels=[].slice.call(document.querySelectorAll('.cl-panel'));
  tabs.forEach(function(t){ t.addEventListener('click', function(){
    var id=t.getAttribute('data-t');
    tabs.forEach(function(x){ x.classList.toggle('is-on', x===t); });
    panels.forEach(function(p){ p.classList.toggle('is-on', p.getAttribute('data-p')===id); });
  });});
  [].slice.call(document.querySelectorAll('.cl-copy')).forEach(function(b){
    b.addEventListener('click', function(){
      var txt=b.getAttribute('data-copy')||'';
      var ok=function(){ b.textContent='已复制'; b.classList.add('is-ok'); setTimeout(function(){ b.textContent='复制'; b.classList.remove('is-ok'); },1600); };
      if(navigator.clipboard&&navigator.clipboard.writeText){ navigator.clipboard.writeText(txt).then(ok,function(){ b.textContent='请手动复制'; }); }
      else { var ta=document.createElement('textarea'); ta.value=txt; document.body.appendChild(ta); ta.select(); try{ document.execCommand('copy'); ok(); }catch(e){ b.textContent='请手动复制'; } document.body.removeChild(ta); }
    });
  });
})();
</script>
HTML;

/* ---------- 正文段落 ---------- */
$step0 = '<h3>先确认装到哪</h3>'
    . '<p>技能包就是一个目录：<code>SKILL.md</code>（说明书，Agent 靠 frontmatter 识别）+ <code>references/</code>（接口、区块目录、蓝图格式）+ <code>tools/</code>（两个接口脚本）。'
    . '把它放进你的 Agent 会扫描的技能目录即可。</p>'
    . '<p>各家用各自的约定，路径别混：</p>'
    . '<ul>'
    . '<li><strong>Claude Code</strong>：项目级 <code>.claude/skills/siteweb-builder/</code>，或全局 <code>~/.claude/skills/siteweb-builder/</code></li>'
    . '<li><strong>opencode</strong>：项目级 <code>.opencode/skills/siteweb-builder/</code></li>'
    . '<li><strong>WorkBuddy</strong>：项目级 <code>.workbuddy/skills/siteweb-builder/</code></li>'
    . '<li><strong>DSH</strong>：与 opencode 同构，<code>.opencode/skills/</code></li>'
    . '<li><strong>Cursor / 其他</strong>：放任意位置，让 Agent 先读 <code>SKILL.md</code> 也行——技能本质是文档</li>'
    . '<li><strong>纯命令行</strong>：不用装，直接跑 <code>tools/gt-api.sh</code></li>'
    . '</ul>'
    . '<p>目录名要保住 <code>siteweb-builder</code>，别改成别的。</p>';

$step1 = '<h3>一句话装好</h3>'
    . '<p>下面这条命令做三件事：下载 zip、解压到对应技能目录、删掉临时文件。复制后直接执行。</p>';

$step2 = '<h3>把三样东西给它</h3>'
    . '<p>技能本身不含账号。Agent 要能调接口，需要你的站点地址、账号、口令：</p>'
    . '<pre><code># macOS / Linux，写进 shell 配置或当前会话即可
'
    . 'export GT_API_BASE="https://demo.yigsite.cn/api"
'
    . 'export GT_API_USER="admin"
'
    . 'export GT_API_PASS="你的口令"        # 只放环境变量，别写进文件</code></pre>'
    . '<p>Windows PowerShell：</p>'
    . '<pre><code>$env:GT_API_BASE="https://demo.yigsite.cn/api"
'
    . '$env:GT_API_USER="admin"
'
    . '$env:GT_API_PASS="你的口令"</code></pre>'
    . '<p>也可以走配置文件：把包里的 <code>config.example.env</code> 复制成 <code>config.env</code> 填好，'
    . '再 <code>export GT_API_CONFIG=./config.env</code>，两个脚本都会自动加载。<strong>口令不要写进这个文件。</strong></p>';

$step3 = '<h3>自检：五项全过才算通</h3>'
    . '<p>装完别急着让 Agent 干活，先跑一次自检。这一步会把「网络、账号、契约、区块、站点连通」挨个查一遍，'
    . '一次把所有问题暴露出来，比后面一个个踩快得多。</p>'
    . '<pre><code># macOS / Linux
bash tools/gt-api.sh doctor

# Windows
php tools\\gt-api.ps1 doctor</code></pre>'
    . '<p>正常输出长这样：</p>'
    . '<pre><code>== 1/5 service health (public)        ok
'
    . '== 2/5 account and managed sites      sites: 1
'
    . '== 3/5 contract fingerprint
'
    . '== 4/5 block contract (block-types)
'
    . '== 5/5 site-level connectivity        errors: 0
'
    . '== doctor: OK (no blockers)</code></pre>'
    . '<p>五项分别是：<strong>① 服务是否活着</strong>（不需要登录）、<strong>② 账号能不能登、能管哪些站</strong>、'
    . '<strong>③ 契约指纹</strong>（你和平台的接口版本对不对得上）、<strong>④ 区块契约</strong>（43 种区块是否齐全）、'
    . '<strong>⑤ 站点级连通</strong>（拿真实站点上下文试一次）。</p>';

$step4 = '<h3>第一次改站</h3>'
    . '<p>自检过了，就可以直接说需求。好的说法是「说清改哪个、改成什么、别动什么」：</p>'
    . '<pre><code>给「晨光咖啡」这个站加两个页面：
'
    . '/p/wholesale 批发合作（首屏 + 三条合作方式 + 询价表单）
'
    . '/p/roastery 烘焙间（图文 + 时间线）
'
    . '首页的「在售咖啡豆」改成 4 列，并加一个「本周出炉」的提示条。
'
    . '配色沿用现在的靛蓝，不要改动导航结构。</code></pre>'
    . '<p>它会先回一份结构清单（页面 / 区块 / 内容）让你确认，再通过蓝图接口一次写入。'
    . '改坏了也不要紧——演示站每天自动重置。</p>'
    . '<p>想随时看它做了什么，可以让它输出每次请求的方法、路径与状态码；'
    . '遇到业务报错就对照 <code>references/api-reference.md</code> 里的错误码说明。</p>';

$faqItems = [
    ['q' => '装好了，但 Agent 没发现技能？', 'a' => '先确认三件事：目录名是 siteweb-builder（不是 siteweb-builder-v1.8）；SKILL.md 在目录第一层；目录放在对应 Agent 的 skills 路径下。Claude Code 重启一次会话，opencode 重新打开项目通常会重新扫描。'],
    ['q' => 'doctor 报第 2 项失败（账号）？', 'a' => '检查 GT_API_USER / GT_API_PASS 是否设置、账号是否被禁用、口令是否含特殊字符被 shell 吃掉（建议用单引号包住）。连续失败会触发登录锁定，等几分钟再试。'],
    ['q' => 'doctor 报第 5 项失败（站点连通）？', 'a' => '多半是账号没有被授权到该站点。站点是「按站点 × 档位」授权的，换一个已授权的站点 code 再试。'],
    ['q' => 'Windows 没有 unzip 命令？', 'a' => '用「Windows」那个标签页里的 PowerShell 命令（Expand-Archive），或者手动解压 zip 到技能目录。'],
    ['q' => '口令写在哪最安全？', 'a' => '只放环境变量，或用 config.env 但不要提交到 git、不要贴进对话。技能包里的脚本默认从环境变量读，不会落盘。'],
    ['q' => '能不能不装技能，直接调接口？', 'a' => '能。所有能力都在 REST 接口上：登录取 JWT，然后调 /api/sites/apply 灌蓝图，或逐条调页面、区块、内容接口。技能只是把这套流程写成 Agent 能读的说明书。'],
];
$faqHtml = '';
foreach ($faqItems as $f) {
    $faqHtml .= '<h3>' . htmlspecialchars($f['q'], ENT_QUOTES) . '</h3><p>' . $f['a'] . '</p>';
}

/* ---------- 组装页面 ---------- */
$mk = fn(string $type, string $key, array $config, int $sort) => [
    'block_type' => $type, 'block_key' => $key, 'title' => $key, 'region' => 'main', 'config' => $config, 'sortid' => $sort,
];

$page = [
    'title' => '安装教程',
    'slug' => 'install',
    'is_home' => 0,
    'default_scope' => 'site',
    'layout_key' => 'full-width',
    'status' => 1,
    'sortid' => 22,
    'blocks' => [
        ['block_type' => 'nav', 'block_key' => 'nav-install', 'title' => '导航', 'region' => 'header',
         'config' => ['cta_text' => '在线演示', 'cta_url' => 'https://demo.yigsite.cn']],
        ['block_type' => 'hero', 'block_key' => 'hero-install', 'title' => '页头', 'region' => 'main',
         'config' => [
             'title' => '把技能装进 Agent，然后让它改站',
             'subtitle' => '四步：装技能 → 配三样东西 → 跑自检 → 说需求。全程十分钟以内，不需要写代码。',
             'align' => 'left',
             'ctas' => [['text' => '直接下载技能包', 'url' => $zip, 'style' => 'primary'],
                        ['text' => '看它在 Agent 里怎么跑', 'url' => '/p/aiwork', 'style' => 'ghost']],
         ]],
        $mk('rich-text', 'install-step0', ['title' => '第 0 步', 'html' => $step0], 20),
        $mk('rich-text', 'install-step1', ['title' => '第 1 步', 'html' => $step1], 25),
        $mk('raw-html', 'install-box', ['html' => $installBox], 28),
        $mk('rich-text', 'install-step2', ['title' => '第 2 步', 'html' => $step2], 30),
        $mk('rich-text', 'install-step3', ['title' => '第 3 步', 'html' => $step3], 40),
        $mk('rich-text', 'install-step4', ['title' => '第 4 步', 'html' => $step4], 50),
        $mk('rich-text', 'install-faq', ['title' => '常见问题', 'html' => $faqHtml], 60),
        ['block_type' => 'cta', 'block_key' => 'cta-install', 'title' => '结尾', 'region' => 'main',
         'config' => ['title' => '装好后，先去演示站练手',
                      'subtitle' => '演示站每天自动重置，改坏了也没关系。',
                      'button' => ['text' => '打开在线演示', 'url' => 'https://demo.yigsite.cn', 'style' => 'primary']]],
        ['block_type' => 'footer-links', 'block_key' => 'footer-install', 'title' => '页脚', 'region' => 'footer',
         'config' => ['brand_name' => '艺个站 Yigsite', 'brand_desc' => 'PHP + SQLite 单站点建站后台。', 'items' => []]],
        ['block_type' => 'copyright', 'block_key' => 'copy-install', 'title' => '版权', 'region' => 'footer',
         'config' => ['text' => '艺个站 Yigsite · MIT']],
    ],
];

// 幂等替换
$pages = [];
$replaced = false;
foreach ($bag['blueprint']['pages'] as $p) {
    if (($p['slug'] ?? '') === 'install') {
        $pages[] = $page;
        $replaced = true;
    } else {
        $pages[] = $p;
    }
}
if (!$replaced) {
    $pages[] = $page;
}
$bag['blueprint']['pages'] = $pages;

// 页脚「开源」列加教程入口
foreach ($bag['blueprint']['menus']['footer'] as &$col) {
    if (($col['title'] ?? '') === '开源') {
        $has = false;
        foreach ($col['children'] as $c) {
            if (($c['url'] ?? '') === '/p/install') {
                $has = true;
            }
        }
        if (!$has) {
            $col['children'][] = ['title' => '安装教程', 'url' => '/p/install'];
        }
    }
}
unset($col);

file_put_contents($bpFile, json_encode($bag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
echo "已创建 /p/install（" . count($page['blocks']) . " 个区块），页脚加教程入口\n";
