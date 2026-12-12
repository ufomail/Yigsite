<?php
/**
 * 站点区块 · 参数契约（单一事实源，2026-12-01 新增）
 * ============================================================================
 * 定位：声明**每种站点区块**（`cd_site_block.block_type`）的 `config` JSON 长什么样，
 * 供后台「区块管理」表单渲染**联动参数表单**（选区块类型 → 显示对应字段），
 * 让运营不必手写 JSON。
 *
 * ## 与 `sysblock.php` 的分工（别混）
 *
 *   · `app/sys/config/sysblock.php` —— **页面组合**（SPA 多端）的区块与布局注册表，
 *     类型是 action-view / metric / chart / text / iframe，落在 `cd_page_block`；
 *   · 本文件 —— **官网站群**的区块参数契约，类型是 hero / feature-grid / …（30 种），
 *     落在 `cd_site_block`。两者是不同链路，类型名不重叠、不得互相引用。
 *
 * ## 字段类型（`type`）白名单
 *
 *   text      单行文本
 *   textarea  多行文本（换行保留在 JSON 字符串里）
 *   image     图片地址（文本框 + 缩略预览；不接管上传控件，粘贴 URL 即可）
 *   url       链接地址（文本框；支持 /p/contact 这类站内相对路径）
 *   select    下拉，需给 `options`（「显示名」=> 值）
 *   number    数字
 *   button    按钮对象 `{text, url, style}`，style ∈ primary / secondary / ghost
 *
 * ## 可选键 `picker`（2026-12-02）
 *
 *   给「本质是媒体文件地址」的 url 字段（背景视频 mp4、资料下载地址）声明
 *   `'picker' => 'file'`（或 `'image'`），后台参数表单会在输入框右侧渲染「选文件/选图」按钮，
 *   复用媒体库选择窗口回填**文件地址**（与手动粘贴写同一 JSON 键）。
 *   不声明该键的 url 字段仍是纯文本框（站内路径/外链不需要选择器）。
 *
 * ## 列表字段（`items`）
 *
 *   区块里可重复的条目（卡片、步骤、评价…）用 `items` 声明：
 *     'items' => [
 *         'label'  => '卡片',          // 列表标题（后台显示"卡片 1 / 卡片 2"）
 *         'min'    => 0,               // 最少条数（0=可空）
 *         'fields' => [ ...同上字段声明... ],
 *     ]
 *
 * ## 维护约定（新增区块类型时三处同步 + 一处可选）
 *
 *   ① `view/block/{type}.html` 模板（蓝图 `app/sys/template/sites/` 与实例 `app/siteweb/` 两份都要改）
 *   ② `docs/meta/site-db.php` 的 `block_type` 下拉
 *   ③ **本文件**的 `block_types` 段（否则后台只能手写 JSON）
 *   ④ 可选：`docs/site-module-design.md` §4.3 参数表
 *   ⑤ 可选：`BlockGallery::demoOverride()` 一条贴近真实站点的示例
 *      （不补也能渲染：`autoProps()` 按字段类型自动兜底）
 *
 *   **契约键必须与模板读取的键同名**，否则后台填了页面不显示。若渲染期需要结构转换
 *   （如 textarea 拆成数组、扁平键拼成嵌套结构），在 `BlockGallery::PROP_ALIAS` 里登记
 *   别名，并在 `Base::normalizeBlockProps()` 写对应转换——两处缺一，总览页就会报漂移。
 *
 *   守卫：`tests/Unit/Builder/SiteBlockContractTest.php` 校验
 *   "模板类型集合 == 契约类型集合 == 枚举类型集合"。
 *
 * @author guangtui
 */

// 常用字段片段（减少重复；返回新数组，避免引用共享）
$eyebrow = static fn () => ['key' => 'eyebrow', 'label' => '眉标（小标签）', 'type' => 'text'];
$title   = static fn (string $d = '标题') => ['key' => 'title', 'label' => $d, 'type' => 'text'];
$subtitle = static fn () => ['key' => 'subtitle', 'label' => '副标题', 'type' => 'textarea'];
$columns3 = static fn () => [
    'key'     => 'columns',
    'label'   => '列数',
    'type'    => 'select',
    'options' => ['2' => '2 列', '3' => '3 列', '4' => '4 列'],
    'default' => '3',
];
$btn = static fn (string $key, string $label) => ['key' => $key, 'label' => $label, 'type' => 'button'];

/**
 * 「内容列表（通用）」的 type 下拉选项
 *
 * 直接读 `sitecontent.php`（内容类型单一事实源），只保留**有频道页**的类型：
 * 单页没有列表页，列进下拉只会让运营配出一个永远空着的区块。
 */
$contentTypeOptions = (static function (): array {
    $file = __DIR__ . '/sitecontent.php';
    $all  = is_file($file) ? (array) require $file : [];
    $opts = [];
    foreach ((array) ($all['types'] ?? []) as $type => $def) {
        if (!empty($def['channel'])) {
            $opts[(string) $type] = (string) ($def['label'] ?? $type);
        }
    }

    return $opts;
})();

return [
    'version' => 1,

    /**
     * 视频区块允许内嵌的主机白名单（2026-12-01）
     *
     * `video.html` 会把 `embed` 原样塞进 `<iframe src>`，不加白名单等于允许任何人
     * 在页面上加载任意第三方页面（含 `javascript:` / `data:`）。`Base::sanitizeVideoProps()`
     * 按此清单 fail-closed：不在清单内就**丢弃 embed**，退回"封面图 + 跳转链接"。
     *
     * 命中规则：主机名等于清单项，或其子域（`player.bilibili.com` 命中 `bilibili.com`）。
     * 新增平台时在这里加一行即可（无需改代码）。
     */
    'video_embed_hosts' => [
        // 国内主流
        'bilibili.com', 'b23.tv',
        'v.qq.com', 'qq.com',
        'youku.com', 'v.youku.com',
        'ixigua.com', 'douyin.com',
        'mgtv.com', 'iqiyi.com',
        // 国际
        'youtube.com', 'youtu.be', 'youtube-nocookie.com',
        'vimeo.com', 'player.vimeo.com',
        'wistia.com', 'wistia.net',
    ],

    'block_types' => [

        // ── 结构类 ────────────────────────────────────────────────
        'hero' => [
            'label'  => '主视觉',
            'fields' => [
                $eyebrow(),
                ['key' => 'title', 'label' => '主标题', 'type' => 'text', 'required' => true],
                ['key' => 'subtitle', 'label' => '副标题', 'type' => 'textarea'],
                ['key' => 'align', 'label' => '对齐', 'type' => 'select', 'options' => ['' => '默认（左对齐）', 'center' => '居中'], 'default' => ''],
                // 2026-12-01：标题进场方式（逐词/逐字上浮，纯 CSS；不动 opacity，动画不跑也可读）
                ['key' => 'reveal', 'label' => '标题进场', 'type' => 'select', 'options' => ['fade' => '整块升起（默认）', 'words' => '逐词上浮', 'none' => '无动效'], 'default' => 'fade'],
                ['key' => 'image', 'label' => '主图', 'type' => 'image'],
                // 2026-12-02 变体：背景视频（静音循环）。填了就用视频做背景，主图退化为 poster
                ['key' => 'video', 'label' => '背景视频（mp4 地址）', 'type' => 'url', 'picker' => 'file',
                 'note' => '站内（/uploads/…）或 http(s) 外链；自动静音循环播放，移动端不自动播放时回落到主图'],
                // 指标条：一行一个「数值|说明」，渲染期拆成 hero.html 读的 stats[]
                ['key' => 'stats', 'label' => '指标条', 'type' => 'textarea', 'note' => '每行一个，格式「数值|说明」，如 120+|服务客户；留空不显示'],
            ],
            'items'  => [
                'label'  => '按钮',
                'min'    => 0,
                'fields' => [
                    ['key' => 'text', 'label' => '按钮文案', 'type' => 'text'],
                    ['key' => 'url', 'label' => '链接', 'type' => 'url'],
                    ['key' => 'style', 'label' => '样式', 'type' => 'select', 'options' => ['primary' => '主按钮', 'secondary' => '次按钮', 'ghost' => '幽灵按钮'], 'default' => 'primary'],
                ],
            ],
            // hero.html 读 $props['ctas']，不是 items（2026-12-01 对齐）
            'items_key' => 'ctas',
            // 2026-12-01 契约对齐：指标条是**第二个列表**，一层 items 表达不了，
            // 改为「一行一个 数值|说明」的 textarea，渲染期由 Base::normalizeBlockProps()
            // 拆成 hero.html 读的 stats[]（存量手写 JSON 的 stats 数组原样保留）。
        ],
        'rich-text' => [
            'label'  => '富文本',
            'fields' => [
                $title('标题（可空）'),
                ['key' => 'html', 'label' => '正文 HTML', 'type' => 'textarea', 'note' => '允许 HTML 标签；为空时区块不输出'],
            ],
        ],
        'image-text' => [
            'label'  => '图文',
            'fields' => [
                $eyebrow(),
                $title(),
                ['key' => 'html', 'label' => '正文 HTML', 'type' => 'textarea'],
                ['key' => 'image', 'label' => '配图', 'type' => 'image'],
                ['key' => 'reverse', 'label' => '图文左右互换', 'type' => 'select', 'options' => ['0' => '图左文右', '1' => '图右文左'], 'default' => '0'],
                // 2026-12-02 变体：图文占比（默认各半，可让图或文更宽）
                ['key' => 'ratio', 'label' => '图文占比', 'type' => 'select',
                 'options' => ['balanced' => '各半（默认）', 'wide-media' => '图更宽', 'wide-text' => '文更宽'], 'default' => 'balanced'],
                $btn('button', '按钮'),
            ],
        ],
        'feature-grid' => [
            'label'  => '功能网格',
            'fields' => [
                $eyebrow(),
                $title(),
                $subtitle(),
                $columns3(),
                // 2026-12-02 变体：大小混排（首卡放大 / 首卡通栏），打破"全等分"的模板感
                ['key' => 'layout', 'label' => '排布', 'type' => 'select',
                 'options' => ['equal' => '等分（默认）', 'mosaic' => '首卡放大（两格）', 'wide' => '首卡通栏'], 'default' => 'equal'],
            ],
            'items'  => [
                'label'  => '卡片',
                'min'    => 1,
                'fields' => [
                    ['key' => 'icon', 'label' => '图标（单字/符号）', 'type' => 'text', 'note' => '如 ◎ ◈ ▲；与配图二选一'],
                    ['key' => 'image', 'label' => '配图', 'type' => 'image'],
                    $title('卡片标题'),
                    ['key' => 'desc', 'label' => '说明', 'type' => 'textarea'],
                    ['key' => 'link', 'label' => '链接', 'type' => 'url'],
                    // 2026-12-10：卡片链接文案可配（仿站/英文站不必写死「了解更多」）
                    ['key' => 'link_text', 'label' => '链接文案', 'type' => 'text', 'note' => '留空则用默认「了解更多」'],
                ],
            ],
        ],
        'module-tabs' => [
            'label'  => '模块页签',
            'fields' => [$eyebrow(), $title(), $subtitle(), $columns3()],
            'items'  => [
                'label'  => '页签',
                'min'    => 1,
                'fields' => [
                    $title('页签名称'),
                    ['key' => 'desc', 'label' => '说明', 'type' => 'textarea'],
                    ['key' => 'items', 'label' => '条目', 'type' => 'textarea', 'note' => '每行一条，渲染成页签下的要点列表；存量 tabs[].items 数组原样保留'],
                    ['key' => 'image', 'label' => '配图', 'type' => 'image'],
                    ['key' => 'icon', 'label' => '图标', 'type' => 'text'],
                ],
            ],
            // module-tabs.html 读 $props['tabs']（存量手写 JSON 就是这个键）
            'items_key' => 'tabs',
        ],
        'stats' => [
            'label'  => '数据指标',
            'fields' => [$title(), $subtitle()],
            'items'  => [
                'label'  => '指标',
                'min'    => 1,
                'fields' => [
                    ['key' => 'value', 'label' => '数值', 'type' => 'text', 'required' => true, 'note' => '如 120+ / 40%'],
                    ['key' => 'label', 'label' => '说明', 'type' => 'text'],
                ],
            ],
        ],

        // ── 内容类 ────────────────────────────────────────────────
        'logo-wall' => [
            'label'  => 'logo 墙',
            'fields' => [$title(), $subtitle()],
            'items'  => [
                'label'  => 'logo',
                'min'    => 1,
                'fields' => [
                    ['key' => 'image', 'label' => 'logo 图片', 'type' => 'image'],
                    ['key' => 'title', 'label' => '名称（图片缺失时显示）', 'type' => 'text'],
                    ['key' => 'link', 'label' => '链接', 'type' => 'url'],
                ],
            ],
        ],
        'case-list' => [
            'label'  => '案例列表',
            'fields' => [
                $eyebrow(), $title(), $subtitle(), $columns3(),
                ['key' => 'limit', 'label' => '显示条数', 'type' => 'number', 'default' => '6'],
                ['key' => 'category', 'label' => '限定分类（slug，可空）', 'type' => 'text'],
            ],
            'items'  => null,
        ],
        'news-list' => [
            'label'  => '新闻列表',
            'fields' => [
                $eyebrow(), $title(), $subtitle(), $columns3(),
                ['key' => 'limit', 'label' => '显示条数', 'type' => 'number', 'default' => '6'],
                ['key' => 'category', 'label' => '限定分类（slug，可空）', 'type' => 'text'],
            ],
            'items'  => null,
        ],
        // 2026-12-01 新增：任意内容类型的通用列表（产品/活动/资料/招聘/团队/公告…）
        // 老类型 1/2 仍可用 case-list / news-list，新类型统一用本区块。
        'content-list' => [
            'label'  => '内容列表（通用）',
            'fields' => [
                ['key' => 'type', 'label' => '内容类型', 'type' => 'select', 'options' => $contentTypeOptions, 'default' => '1', 'note' => '决定拉取哪类内容，选项来自 sitecontent.php（只列有频道页的类型）'],
                $eyebrow(), $title(), $subtitle(),
                $columns3(),
                ['key' => 'limit', 'label' => '显示条数', 'type' => 'number', 'default' => '6'],
                ['key' => 'category', 'label' => '限定分类（slug，可空）', 'type' => 'text'],
            ],
            'items'  => null,
        ],
        'faq' => [
            'label'  => 'FAQ',
            'fields' => [$title(), $subtitle()],
            'items'  => [
                'label'  => '问答',
                'min'    => 1,
                'fields' => [
                    ['key' => 'q', 'label' => '问题', 'type' => 'text', 'required' => true],
                    ['key' => 'a', 'label' => '回答', 'type' => 'textarea'],
                ],
            ],
        ],
        'comparison-table' => [
            'label'  => '对比表',
            'fields' => [
                $title(), $subtitle(),
                // 2026-12-01 契约对齐：模板读 columns / rows，契约原先是 head / items[cells]，
                // 后台填了完全不显示。现直接按模板键声明（columns 一行一个列名），
                // 数据行仍走 items（一行一个单元格）。存量 head/cells 由归一化兜底。
                ['key' => 'columns', 'label' => '表头', 'type' => 'textarea', 'note' => '每行一个列名，第 1 列为行标题列'],
            ],
            'items'  => [
                'label'  => '数据行',
                'min'    => 1,
                'fields' => [
                    ['key' => 'cells', 'label' => '单元格', 'type' => 'textarea', 'note' => '每行一个单元格；数量与表头列数一致'],
                ],
            ],
            // 数据行在模板里是 rows（二维数组），归一化把 items[].cells 拆成 rows
            'items_key' => 'rows',
        ],
        // 2026-12-01 新增：产品/方案的纵向规格表
        // 与 comparison-table 的分工：对比表是「横向多方案比高低」（首列行标题、其余各方案），
        // 规格表是「纵向列参数」（参数名 / 参数值），产品页、方案页、下载页都用得上。
        'spec-table' => [
            'label'  => '规格参数表',
            'fields' => [
                $eyebrow(), $title(), $subtitle(),
                ['key' => 'layout', 'label' => '版式', 'type' => 'select', 'options' => ['2' => '两栏（参数名 / 参数值）', '1' => '一栏（上下堆叠）'], 'default' => '2'],
                ['key' => 'note', 'label' => '表尾说明', 'type' => 'textarea'],
            ],
            'items'  => [
                'label'  => '参数行',
                'min'    => 1,
                'fields' => [
                    ['key' => 'label', 'label' => '参数名', 'type' => 'text', 'required' => true],
                    ['key' => 'value', 'label' => '参数值', 'type' => 'text'],
                    ['key' => 'note', 'label' => '备注', 'type' => 'text'],
                ],
            ],
        ],

        // ── 转化类 ────────────────────────────────────────────────
        'pricing' => [
            'label'  => '价格方案',
            'fields' => [$eyebrow(), $title(), $subtitle(), $columns3()],
            'items'  => [
                'label'  => '方案（注意：模板读 plans，见下）',
                'min'    => 1,
                'fields' => [
                    ['key' => 'name', 'label' => '方案名', 'type' => 'text', 'required' => true],
                    ['key' => 'price', 'label' => '价格', 'type' => 'text'],
                    ['key' => 'badge', 'label' => '角标', 'type' => 'text'],
                    ['key' => 'highlight', 'label' => '强调此方案', 'type' => 'select', 'options' => ['0' => '否', '1' => '是'], 'default' => '0'],
                    ['key' => 'features', 'label' => '功能点', 'type' => 'textarea', 'note' => '每行一个'],
                    $btn('button', '按钮'),
                ],
            ],
            // ⚠ 兼容：批量模板 pricing.html 读 $props['plans'] 而非 items
            'items_key' => 'plans',
        ],
        'cta' => [
            'label'  => '行动号召',
            'fields' => [
                ['key' => 'title', 'label' => '标题', 'type' => 'text', 'default' => '开始合作'],
                ['key' => 'html', 'label' => '说明 HTML', 'type' => 'textarea'],
                $btn('button', '按钮'),
            ],
        ],
        'contact-form' => [
            'label'  => '询价表单',
            'fields' => [
                $title(), $subtitle(),
                ['key' => 'form_key', 'label' => '表单标识', 'type' => 'text', 'default' => 'contact', 'note' => '写入 site_form_entry.form_key，用于区分来源'],
                ['key' => 'submit_text', 'label' => '提交按钮文案', 'type' => 'text', 'default' => '提交'],
                ['key' => 'qr', 'label' => '微信二维码', 'type' => 'image'],
                ['key' => 'qr_text', 'label' => '二维码说明', 'type' => 'text', 'default' => '微信扫码咨询'],
            ],
            // 2026-12-01 契约对齐：联系方式列表原先未进契约（后台填不了），
            // 模板读 props.info，故 items_key 指向 info；按钮文案改叫 submit_text（顺带修好旧 button 键）。
            'items'  => [
                'label'  => '联系方式',
                'min'    => 0,
                'fields' => [
                    ['key' => 'label', 'label' => '名称', 'type' => 'text', 'note' => '如 电话 / 地址 / 邮箱'],
                    ['key' => 'value', 'label' => '内容', 'type' => 'text'],
                ],
            ],
            'items_key' => 'info',
        ],
        // 2026-12-01 新增：联系页的地图/到访信息
        // contact-form 只有文字 info + 二维码，没有「导航到我们」；本区块补这一格。
        // 有经纬度走地图 URI 内嵌（无需 key），无坐标回退截图，两者都没有就只显示地址与交通提示。
        'map' => [
            'label'  => '地图/到访',
            'fields' => [
                $title('标题（可空）'),
                ['key' => 'provider', 'label' => '地图服务', 'type' => 'select', 'options' => ['amap' => '高德', 'tencent' => '腾讯', 'baidu' => '百度'], 'default' => 'amap'],
                ['key' => 'address', 'label' => '地址', 'type' => 'text', 'required' => true],
                ['key' => 'lng', 'label' => '经度', 'type' => 'text', 'note' => '如 113.2644；与纬度同时填写才显示地图'],
                ['key' => 'lat', 'label' => '纬度', 'type' => 'text', 'note' => '如 23.1291'],
                ['key' => 'cover', 'label' => '地图截图（无坐标时用）', 'type' => 'image'],
                ['key' => 'traffic', 'label' => '交通提示', 'type' => 'textarea', 'note' => '每行一条，如「地铁 3 号线 · 市民中心站 B 口 800m」'],
            ],
        ],
        // 2026-12-01 新增：全站悬浮联系条
        // 与 nav / footer-links 同一种用法——每页各配一条（本系统没有"站点级组件"配置位，
        // 全站组件就是每页都放一条）。区块模板用 position:fixed 常驻右下角，
        // 所以放在页面流哪个位置都不影响显示；回顶按钮由 site.js 接管。
        'float-contact' => [
            'label'  => '悬浮联系',
            'fields' => [
                ['key' => 'phone', 'label' => '电话', 'type' => 'text', 'note' => '填了显示电话按钮（tel: 直达）'],
                $title('悬浮栏标题（可空）'),
                ['key' => 'wechat_qr', 'label' => '微信二维码', 'type' => 'image', 'note' => '悬停展开二维码'],
                ['key' => 'wechat_text', 'label' => '二维码说明', 'type' => 'text', 'default' => '微信扫码咨询'],
                ['key' => 'qq', 'label' => 'QQ 号', 'type' => 'text'],
                ['key' => 'email', 'label' => '邮箱', 'type' => 'text'],
                ['key' => 'message', 'label' => '留言按钮链接', 'type' => 'url', 'default' => '/p/contact'],
                ['key' => 'position', 'label' => '位置', 'type' => 'select', 'options' => ['right' => '右侧', 'left' => '左侧'], 'default' => 'right'],
                ['key' => 'back_top', 'label' => '回顶按钮', 'type' => 'select', 'options' => ['1' => '显示', '0' => '不显示'], 'default' => '1'],
            ],
        ],

        // ── 骨架类 ────────────────────────────────────────────────
        'nav' => [
            'label'  => '导航',
            'fields' => [
                // nav.html 只读 $props['cta_text'] / $props['cta_url']；logo 取站点 logo、导航项取「导航菜单」表（2026-12-01 对齐）
                ['key' => 'cta_text', 'label' => '右侧按钮文案', 'type' => 'text', 'default' => '预约演示', 'note' => '导航项请在「页面编排 → 导航菜单」维护'],
                // 2026-12-02：按钮地址参数化（原先写死 /p/contact，想去频道页得改模板）
                ['key' => 'cta_url', 'label' => '右侧按钮链接', 'type' => 'url', 'default' => '/p/contact', 'note' => '可填站内路径（/products、/p/contact）或外链'],
                // 2026-12-02：品牌区与搜索框的显隐开关（此前两者都写死，运营无法按站点取舍）
                ['key' => 'show_logo', 'label' => '显示 Logo', 'type' => 'select',
                 'options' => ['1' => '显示（有图显示图，无图显示站点名）', '0' => '不显示图（只显示站点名）'], 'default' => '1'],
                ['key' => 'show_search', 'label' => '显示搜索框', 'type' => 'select',
                 'options' => ['1' => '显示', '0' => '隐藏（桌面输入框与移动菜单入口一起隐藏）'], 'default' => '1'],
            ],
        ],
        'footer-links' => [
            'label'  => '页脚链接',
            'fields' => [
                // footer-links.html 读 brand{name,desc} + columns[{title,items[{text,url}]}]；
                // 契约只有一层字段，故用扁平键，渲染期由 Base::normalizeBlockProps() 归一化（2026-12-01）
                ['key' => 'brand_name', 'label' => '品牌名（可选）', 'type' => 'text'],
                ['key' => 'brand_desc', 'label' => '品牌简介（可选）', 'type' => 'textarea'],
            ],
            'items'  => [
                'label'  => '链接',
                'min'    => 0,
                'fields' => [
                    ['key' => 'title', 'label' => '列标题', 'type' => 'text', 'note' => '相同列标题会归为一列'],
                    ['key' => 'text', 'label' => '链接文案', 'type' => 'text'],
                    ['key' => 'url', 'label' => '链接地址', 'type' => 'url'],
                ],
            ],
            // ⚠ 站点若配了「页脚菜单」，模板优先用菜单，本区块参数只作兜底
        ],
        'copyright' => [
            'label'  => '版权',
            'fields' => [
                ['key' => 'text', 'label' => '版权文案', 'type' => 'text', 'note' => '留空用站点名 + 年份自动生成'],
                ['key' => 'icp', 'label' => '备案号', 'type' => 'text'],
                ['key' => 'link', 'label' => '备案链接', 'type' => 'url'],
            ],
        ],

        // ── 2026-12-01 新增 ──────────────────────────────────────
        'steps' => [
            'label'  => '流程步骤',
            'fields' => [$eyebrow(), $title(), $subtitle()],
            'items'  => [
                'label'  => '步骤',
                'min'    => 1,
                'fields' => [
                    ['key' => 'step', 'label' => '序号（留空自动）', 'type' => 'text'],
                    $title('步骤标题'),
                    ['key' => 'desc', 'label' => '说明', 'type' => 'textarea'],
                ],
            ],
        ],
        // 2026-12-01 新增：滚动叙事（pinned）
        // 与 steps 的分工：steps 是"一屏看完的流程条"，本块是"左文案钉住、右节点随滚动推进"，
        // 用于产品故事/交付过程这类需要节奏的段落。sticky 由 CSS 完成，节点点亮走 view() timeline。
        'sticky-story' => [
            'label'  => '滚动叙事',
            'fields' => [
                $eyebrow(), $title(), $subtitle(),
                ['key' => 'side', 'label' => '文案位置', 'type' => 'select', 'options' => ['left' => '左文右步（默认）', 'right' => '左步右文'], 'default' => 'left'],
                $btn('cta', '文案区按钮（可空）'),
            ],
            'items'  => [
                'label'  => '叙事节点',
                'min'    => 2,
                'fields' => [
                    ['key' => 'step', 'label' => '序号（留空自动）', 'type' => 'text'],
                    $title('节点标题'),
                    ['key' => 'desc', 'label' => '说明', 'type' => 'textarea'],
                ],
            ],
        ],
        // 2026-12-01 新增：轮播（图片幻灯）
        // 与 gallery 的分工：gallery 是"看完全部"的网格/横向列表，轮播是"一次只看一张、自动前进"。
        // 滚动交给原生 scroll-snap（触摸/触控板天然可用），site.js 只做自动播放与指示点同步。
        'carousel' => [
            'label'  => '轮播',
            'fields' => [
                $eyebrow(), $title(), $subtitle(),
                ['key' => 'ratio', 'label' => '图片比例', 'type' => 'select', 'options' => ['wide' => '16:9 宽屏', 'standard' => '4:3 常规', 'square' => '1:1 方图'], 'default' => 'wide'],
                ['key' => 'autoplay', 'label' => '自动播放', 'type' => 'select', 'options' => ['1' => '是（悬停/聚焦时暂停）', '0' => '否（只手动）'], 'default' => '1'],
                ['key' => 'interval', 'label' => '切换间隔（秒）', 'type' => 'number', 'default' => '5'],
                ['key' => 'arrows', 'label' => '左右按钮', 'type' => 'select', 'options' => ['1' => '显示', '0' => '不显示'], 'default' => '1'],
                ['key' => 'dots', 'label' => '指示点', 'type' => 'select', 'options' => ['1' => '显示', '0' => '不显示'], 'default' => '1'],
            ],
            'items'  => [
                'label'  => '幻灯片',
                'min'    => 2,
                'fields' => [
                    ['key' => 'image', 'label' => '图片', 'type' => 'image', 'required' => true],
                    $title('标题（可空）'),
                    ['key' => 'desc', 'label' => '说明（可空）', 'type' => 'textarea'],
                    ['key' => 'link', 'label' => '点击跳转', 'type' => 'url'],
                ],
            ],
        ],
        'team' => [
            'label'  => '团队成员',
            'fields' => [$eyebrow(), $title(), $subtitle(), $columns3()],
            'items'  => [
                'label'  => '成员',
                'min'    => 1,
                'fields' => [
                    ['key' => 'avatar', 'label' => '头像', 'type' => 'image'],
                    ['key' => 'name', 'label' => '姓名', 'type' => 'text', 'required' => true],
                    ['key' => 'role', 'label' => '职位', 'type' => 'text'],
                    ['key' => 'desc', 'label' => '简介', 'type' => 'textarea'],
                ],
            ],
        ],
        'testimonials' => [
            'label'  => '客户评价',
            'fields' => [$eyebrow(), $title(), $subtitle(), $columns3()],
            'items'  => [
                'label'  => '评价',
                'min'    => 1,
                'fields' => [
                    ['key' => 'quote', 'label' => '评价内容', 'type' => 'textarea', 'required' => true],
                    ['key' => 'name', 'label' => '姓名', 'type' => 'text'],
                    ['key' => 'company', 'label' => '公司', 'type' => 'text'],
                    ['key' => 'rating', 'label' => '星级', 'type' => 'select', 'options' => ['5' => '★★★★★', '4' => '★★★★', '3' => '★★★', '2' => '★★', '1' => '★'], 'default' => '5'],
                    ['key' => 'avatar', 'label' => '头像', 'type' => 'image'],
                ],
            ],
        ],
        'timeline' => [
            'label'  => '时间线',
            'fields' => [$eyebrow(), $title(), $subtitle()],
            'items'  => [
                'label'  => '节点',
                'min'    => 1,
                'fields' => [
                    ['key' => 'date', 'label' => '时间', 'type' => 'text', 'note' => '如 2021 / 2026 Q1'],
                    $title('节点标题'),
                    ['key' => 'desc', 'label' => '说明', 'type' => 'textarea'],
                ],
            ],
        ],
        'gallery' => [
            'label'  => '图片墙',
            'fields' => [
                $eyebrow(), $title(), $subtitle(), $columns3(),
                // 2026-12-01：横向滚动画廊（scroll-snap，纯 CSS；桌面可拖滚动条/触控板横滑）
                ['key' => 'axis', 'label' => '排布', 'type' => 'select', 'options' => ['grid' => '网格（默认）', 'horizontal' => '横向滚动'], 'default' => 'grid'],
            ],
            'items'  => [
                'label'  => '图片',
                'min'    => 1,
                'fields' => [
                    ['key' => 'image', 'label' => '图片', 'type' => 'image', 'required' => true],
                    ['key' => 'title', 'label' => '说明', 'type' => 'text'],
                ],
            ],
        ],
        'bento' => [
            'label'  => '便当盒网格',
            'fields' => [
                $eyebrow(), $title(), $subtitle(),
                // 2026-12-01：活体模式——格子按序轻微浮起（纯 CSS 循环，像"网格在呼吸"）
                ['key' => 'live', 'label' => '活体交换', 'type' => 'select', 'options' => ['0' => '静态（默认）', '1' => '依次浮起（循环）'], 'default' => '0'],
            ],
            'items'  => [
                'label'  => '格子',
                'min'    => 1,
                'fields' => [
                    ['key' => 'icon', 'label' => '图标', 'type' => 'text'],
                    $title('格子标题'),
                    ['key' => 'desc', 'label' => '说明', 'type' => 'textarea'],
                    ['key' => 'link', 'label' => '链接', 'type' => 'url'],
                    ['key' => 'size', 'label' => '占用', 'type' => 'select', 'options' => ['' => '常规 1×1', 'wide' => '横向 2×1', 'tall' => '纵向 1×2', 'big' => '大格 2×2']],
                ],
            ],
        ],
        'video' => [
            'label'  => '视频',
            'fields' => [
                $title('区块标题'),
                $subtitle(),
                ['key' => 'embed', 'label' => '内嵌地址（iframe）', 'type' => 'url', 'note' => '填了就用 iframe 播放，如 B 站/腾讯视频播放器地址；留空则用封面+链接'],
                ['key' => 'cover', 'label' => '封面图', 'type' => 'image'],
                ['key' => 'url', 'label' => '点击跳转地址', 'type' => 'url'],
                ['key' => 'desc', 'label' => '说明', 'type' => 'textarea'],
            ],
        ],
        'download' => [
            'label'  => '资料下载',
            'fields' => [$eyebrow(), $title(), $subtitle()],
            'items'  => [
                'label'  => '文件',
                'min'    => 1,
                'fields' => [
                    $title('文件名称'),
                    ['key' => 'desc', 'label' => '类型说明', 'type' => 'text', 'note' => '如 PDF / ZIP'],
                    ['key' => 'size', 'label' => '大小', 'type' => 'text', 'note' => '如 2.4 MB'],
                    ['key' => 'url', 'label' => '下载地址', 'type' => 'url', 'required' => true, 'picker' => 'file'],
                ],
            ],
        ],
        'banner-bar' => [
            'label'  => '通告条',
            'fields' => [
                ['key' => 'text', 'label' => '文案', 'type' => 'text', 'required' => true],
                ['key' => 'tag', 'label' => '小标签', 'type' => 'text'],
                ['key' => 'tone', 'label' => '配色', 'type' => 'select', 'options' => ['' => '品牌色', 'soft' => '浅色', 'dark' => '深色']],
                $btn('button', '右侧按钮'),
            ],
        ],
        'quick-links' => [
            'label'  => '快捷入口',
            'fields' => [$eyebrow(), $title(), $subtitle(), $columns3()],
            'items'  => [
                'label'  => '入口',
                'min'    => 1,
                'fields' => [
                    ['key' => 'icon', 'label' => '图标', 'type' => 'text'],
                    $title('标题'),
                    ['key' => 'desc', 'label' => '说明', 'type' => 'text'],
                    ['key' => 'link', 'label' => '链接', 'type' => 'url'],
                ],
            ],
        ],
        'marquee-text' => [
            'label'  => '滚动文字',
            'fields' => [],
            'items'  => [
                'label'  => '词条',
                'min'    => 1,
                'fields' => [
                    ['key' => 'text', 'label' => '文字', 'type' => 'text', 'required' => true],
                ],
            ],
        ],
        'accordion' => [
            'label'  => '折叠面板',
            'fields' => [$eyebrow(), $title(), $subtitle()],
            'items'  => [
                'label'  => '条目',
                'min'    => 1,
                'fields' => [
                    ['key' => 'q', 'label' => '标题', 'type' => 'text', 'required' => true],
                    ['key' => 'a', 'label' => '内容 HTML', 'type' => 'textarea'],
                ],
            ],
        ],

        // ── 交互类（2026-12-02，P3）：纯前端实现，不依赖后端接口 ──────────
        //
        // 共同约定：**无 JS 时必须可读**（静态降级），JS 只做增强 ——
        // 与 SiteMotionTest「不靠 opacity/动画藏内容」是同一条底线。
        'countdown' => [
            'label'  => '倒计时',
            'fields' => [
                $eyebrow(),
                $title(),
                ['key' => 'target', 'label' => '截止时间', 'type' => 'text', 'required' => true,
                 'note' => '格式 2026-12-31 23:59（按访客本地时区倒数）；留空或解析失败则不倒数，只显示文案'],
                ['key' => 'ended_text', 'label' => '结束文案', 'type' => 'text',
                 'note' => '归零后替换数字区，如「活动已结束」'],
                ['key' => 'tone', 'label' => '配色', 'type' => 'select',
                 'options' => ['light' => '浅色（默认）', 'dark' => '深色'], 'default' => 'light'],
                $btn('button', '按钮'),
            ],
        ],
        'pricing-toggle' => [
            'label'  => '价格切换',
            'fields' => [
                $title(),
                $subtitle(),
                ['key' => 'monthly_label', 'label' => '按月标签', 'type' => 'text', 'default' => '按月付费'],
                ['key' => 'annual_label', 'label' => '按年标签', 'type' => 'text', 'default' => '按年付费'],
                ['key' => 'annual_note', 'label' => '年付提示', 'type' => 'text',
                 'note' => '显示在切换器旁，如「年付省 20%」'],
            ],
            'items'  => [
                'label'  => '方案',
                'min'    => 1,
                'fields' => [
                    ['key' => 'name', 'label' => '方案名', 'type' => 'text', 'required' => true],
                    ['key' => 'desc', 'label' => '说明', 'type' => 'text'],
                    ['key' => 'monthly', 'label' => '月付价格', 'type' => 'text', 'note' => '可直接写 ¥99 或 99'],
                    ['key' => 'annual', 'label' => '年付价格', 'type' => 'text', 'note' => '可直接写 ¥999 或 999'],
                    ['key' => 'unit', 'label' => '单位', 'type' => 'text', 'note' => '如 /月、/年，可空'],
                    ['key' => 'features', 'label' => '包含功能', 'type' => 'textarea', 'note' => '一行一条'],
                    ['key' => 'highlight', 'label' => '高亮', 'type' => 'select',
                     'options' => ['0' => '普通', '1' => '推荐（描边强调）'], 'default' => '0'],
                    $btn('button', '按钮'),
                ],
            ],
        ],
        'testimonial-slider' => [
            'label'  => '评价轮播',
            'fields' => [
                $eyebrow(),
                $title(),
                $subtitle(),
                ['key' => 'autoplay', 'label' => '自动播放', 'type' => 'select',
                 'options' => ['1' => '开（默认）', '0' => '关'], 'default' => '1'],
                ['key' => 'interval', 'label' => '间隔秒数', 'type' => 'number', 'default' => '6'],
            ],
            'items'  => [
                'label'  => '评价',
                'min'    => 1,
                'fields' => [
                    ['key' => 'quote', 'label' => '评价内容', 'type' => 'textarea', 'required' => true],
                    ['key' => 'name', 'label' => '姓名', 'type' => 'text'],
                    ['key' => 'company', 'label' => '公司/职位', 'type' => 'text'],
                    ['key' => 'avatar', 'label' => '头像', 'type' => 'image'],
                    ['key' => 'rating', 'label' => '星级（1-5）', 'type' => 'number', 'default' => '5'],
                ],
            ],
        ],
        'counter' => [
            'label'  => '数字滚动',
            'fields' => [
                $eyebrow(),
                $title(),
                $subtitle(),
                $columns3(),
            ],
            'items'  => [
                'label'  => '指标',
                'min'    => 1,
                'fields' => [
                    ['key' => 'value', 'label' => '数值', 'type' => 'text', 'required' => true,
                     'note' => '可带小数，如 98.5；进入视口时从 0 滚到该值'],
                    ['key' => 'label', 'label' => '说明', 'type' => 'text'],
                    ['key' => 'prefix', 'label' => '前缀', 'type' => 'text', 'note' => '如 ¥'],
                    ['key' => 'suffix', 'label' => '后缀', 'type' => 'text', 'note' => '如 %、+、家'],
                ],
            ],
        ],
        'before-after' => [
            'label'  => '前后对比',
            'fields' => [
                $eyebrow(),
                $title(),
                $subtitle(),
                ['key' => 'before_image', 'label' => '改造前图片', 'type' => 'image', 'required' => true],
                ['key' => 'after_image', 'label' => '改造后图片', 'type' => 'image', 'required' => true],
                ['key' => 'before_label', 'label' => '前标签', 'type' => 'text', 'default' => 'Before'],
                ['key' => 'after_label', 'label' => '后标签', 'type' => 'text', 'default' => 'After'],
                ['key' => 'ratio', 'label' => '画面比例', 'type' => 'select',
                 'options' => ['wide' => '16:9（默认）', 'square' => '1:1', 'tall' => '4:5'], 'default' => 'wide'],
            ],
        ],
        'toc' => [
            'label'  => '页内目录',
            'fields' => [
                ['key' => 'title', 'label' => '目录标题', 'type' => 'text', 'default' => '本页目录'],
                ['key' => 'sticky', 'label' => '滚动吸顶', 'type' => 'select',
                 'options' => ['1' => '是（默认）', '0' => '否'], 'default' => '1'],
                ['key' => 'position', 'label' => '位置', 'type' => 'select',
                 'options' => ['inline' => '跟随内容（需放在主区顶部，默认）', 'left' => '左侧浮动'], 'default' => 'inline'],
                // 2026-12-11 删掉原「空目录时」`note` 字段：模板与 site.js 都没有渲染路径
                // （无 h2 时整块隐藏），留着只会让运营以为能配空态文案 —— 总览页契约漂移检查发现。
            ],
        ],

        // ── 2026-12-02 新增：站内搜索 ──────────────────────────
        'search' => [
            'label'  => '站内搜索',
            'fields' => [
                ['key' => 'title', 'label' => '标题', 'type' => 'text', 'default' => '站内搜索'],
                ['key' => 'subtitle', 'label' => '说明', 'type' => 'text'],
                ['key' => 'placeholder', 'label' => '输入框提示', 'type' => 'text',
                 'default' => '输入关键词，搜索站内内容…'],
                ['key' => 'button_text', 'label' => '按钮文案', 'type' => 'text', 'default' => '搜索'],
            ],
        ],
        // ── 2026-12-03 新增：自定义 HTML（仿站逃生舱）──────────────
        // 为什么需要：原站是 Vue + Tailwind 的整屏视觉稿，绝对定位装饰层与整页结构
        // 用现有语义区块无法表达；给运营一个"原样输出 HTML"的区块，用于逐屏复刻，
        // 同时正文/链接仍可在后台改。CSS 走「页面编排 → CSS 管理」按 page_slug/block_key 限定。
        'raw-html' => [
            'label'  => '自定义 HTML',
            'fields' => [
                ['key' => 'html', 'label' => 'HTML 源码', 'type' => 'textarea', 'required' => true,
                 'note' => '原样输出到页面（不转义）；可含 div/图片/内联样式，脚本标签会被浏览器执行，仅授信运营使用'],
                ['key' => 'css_class', 'label' => '外层 class', 'type' => 'text',
                 'note' => '可选，如 wms-hero；页面 CSS 用它定位本区块'],
            ],
        ],
    ],
];
