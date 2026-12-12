<?php
/**
 * 站点区块 · 动效契约（2026-12-08 新增）
 * ============================================================================
 * 动效是**区块的附加配置**：写进 `cd_site_block.config.motion`，渲染时由
 * `app/siteweb/controller/Base::wrapBlockKey()` 转成 `data-motion-*` 属性，
 * 样式在 `public/static/site/css/motion.css`、触发在 `public/static/site/js/site.js`。
 *
 * 为什么是「预设 + 参数」而不是让运营选一堆 CSS：
 *   ① 预设由我们在 CSS 里写好，**保证可读性与减动效兜底**（运营填不出坏样式）；
 *   ② 参数只放真正会按运营意图变化的几项（时长/延迟/距离/错峰），
 *      再多就变成"调参游戏"，页面反而不统一。
 *
 * 契约消费方（改这里要一起看）：
 *   · `app/siteweb/controller/Base::resolveMotion()`  —— 渲染期白名单与范围收敛；
 *   · `app/siteweb/controller/BlockGallery.php`       —— `/blocks` 演示页的预设清单；
 *   · `app/api/service/SiteApiService::blockMotions()` —— 接口暴露（`GET /system/catalog` 的 `block_motions`，
 *                                                       2026-12-11 新增：调用方要能查到合法预设，
 *                                                       否则猜错 key 只会"静默不动"）；
 *   · `public/admin/js/gtsys-block-form.js`           —— 后台「动效」面板（键名需与 presets 对齐，
 *                                                        `tests/Unit/Builder/SiteBlockMotionTest.php` 守着）；
 *   · `public/static/site/css/motion.css`             —— 每个 preset 对应一组 `[data-motion="..."]` 规则。
 *
 * 安全底线（与 tokens.css 动效系统同一条）：
 *   · 动效只在 `.is-motion-in` 加上后播放，**没有"默认隐藏"状态**，
 *     禁用 JS / 动画不跑时内容照常可读；
 *   · 关键帧只动 transform / opacity / filter / clip-path，不触发布局；
 *   · `prefers-reduced-motion: reduce` 下整层动效关闭。
 *
 * @author guangtui
 */

return [
    /**
     * 预设清单
     *
     * 字段：
     *   label    后台/演示页显示名
     *   group    分组（后台面板按组排序，演示页按组排卡）
     *   note     一句话说明"什么时候选它"
     *   loop     是否循环播放（true 时 `once` 无效，进入视口就一直动）
     *   defaults 该预设的默认参数（覆盖下方 defaults）
     */
    'presets' => [
        'fade' => [
            'label'    => '淡入',
            'group'    => '基础',
            'note'     => '只做透明度变化，没有位移；适合大图、背景层、纯文案段。',
            'defaults' => ['duration' => 600],
        ],
        'fade-up' => [
            'label'    => '上浮淡入',
            'group'    => '基础',
            'note'     => '从下方浮起并淡入，最通用的入场；默认预设。',
            'defaults' => ['duration' => 700],
        ],
        'fade-down' => [
            'label'    => '下沉淡入',
            'group'    => '基础',
            'note'     => '从上方落下，适合导航下方的第一块内容。',
            'defaults' => ['duration' => 700],
        ],
        'fade-left' => [
            'label'    => '左滑淡入',
            'group'    => '基础',
            'note'     => '从左侧进入，适合横向排布或左右分栏的区块。',
            'defaults' => ['duration' => 700],
        ],
        'fade-right' => [
            'label'    => '右滑淡入',
            'group'    => '基础',
            'note'     => '从右侧进入，与「左滑淡入」交替使用可做左右呼应。',
            'defaults' => ['duration' => 700],
        ],
        'zoom-in' => [
            'label'    => '放大淡入',
            'group'    => '强调',
            'note'     => '从 94% 放大到 100%，适合主视觉、价格卡等需要聚焦的内容。',
            'defaults' => ['duration' => 600],
        ],
        'zoom-out' => [
            'label'    => '缩小淡入',
            'group'    => '强调',
            'note'     => '从 106% 收回 100%，像镜头对焦；适合大图与图集。',
            'defaults' => ['duration' => 700],
        ],
        'blur-in' => [
            'label'    => '模糊淡入',
            'group'    => '强调',
            'note'     => '由模糊到清晰；适合摄影图、品牌大图，文字块慎用。',
            'defaults' => ['duration' => 700],
        ],
        'flip-up' => [
            'label'    => '翻转入场',
            'group'    => '强调',
            'note'     => '沿 X 轴轻微翻转落下，适合卡片墙、案例列表。',
            'defaults' => ['duration' => 800],
        ],
        'rotate-in' => [
            'label'    => '旋入',
            'group'    => '强调',
            'note'     => '小幅旋转加缩放，适合图标、便当盒等小体量元素。',
            'defaults' => ['duration' => 700],
        ],
        'clip-up' => [
            'label'    => '遮罩上推',
            'group'    => '强调',
            'note'     => '从下往上揭开（clip-path），**不改透明度**；适合通栏大图/视频。',
            'defaults' => ['duration' => 900],
        ],
        'stagger-up' => [
            'label'    => '子项依次上浮',
            'group'    => '群体',
            'note'     => '卡片/格子/步骤等子项依次上浮，错峰时长用「子项错峰」调；比整块平移更有节奏。',
            'defaults' => ['duration' => 600],
        ],
        'stagger-zoom' => [
            'label'    => '子项依次放大',
            'group'    => '群体',
            'note'     => '子项依次放大淡入，适合图标墙、能力矩阵。',
            'defaults' => ['duration' => 600],
        ],
        'pulse' => [
            'label'    => '呼吸',
            'group'    => '持续',
            'note'     => '循环缩放提示重点（如主按钮、活动标签）；`once` 对它无效，进入视口后持续播放。',
            'loop'     => true,
            'defaults' => ['duration' => 2400],
        ],
        'float' => [
            'label'    => '漂浮',
            'group'    => '持续',
            'note'     => '循环上下浮动，适合插画、图标、装饰元素；文字块慎用。',
            'loop'     => true,
            'defaults' => ['duration' => 3600],
        ],
    ],

    /** 触发方式：动效在什么时机播放 */
    'triggers' => [
        'scroll' => '进入视口（滚动到才播，默认）',
        'load'   => '页面加载（首屏区块用）',
        'hover'  => '鼠标悬停（每次移入重播）',
        'click'  => '点击播放（适合按钮/卡片）',
    ],

    /**
     * 缓动：`css` 是真正写进内联样式变量的值
     *
     * `expo` / `soft` 复用 tokens.css 的缓动令牌，主题可整体换手感；
     * 其余两项是少量"物理感"补充，不新增主题负担。
     */
    'easings' => [
        'expo'   => ['label' => '指数缓出（推荐）', 'css' => 'var(--ease-out-expo)'],
        'soft'   => ['label' => '柔和缓出', 'css' => 'var(--ease-out-soft)'],
        'in-out' => ['label' => '缓入缓出', 'css' => 'cubic-bezier(.45,.05,.55,.95)'],
        'back'   => ['label' => '轻微回弹', 'css' => 'cubic-bezier(.18,1.25,.42,1)'],
        'linear' => ['label' => '匀速', 'css' => 'linear'],
    ],

    /** 后台下拉里给的时长档位（毫秒；也接受手填任意值，服务端会收敛范围） */
    'durations' => [300, 500, 600, 700, 900, 1200, 1600],

    /**
     * 未显式填参数时的默认值
     *
     * 与后台面板的初始值、`/blocks` 演示页的初始状态同源。
     */
    'defaults' => [
        'preset'   => '',
        'trigger'  => 'scroll',
        'duration' => 700,
        'delay'    => 0,
        'easing'   => 'expo',
        'distance' => 24,
        'stagger'  => 80,
        'once'     => 1,
    ],

    /**
     * 参数范围（服务端 clamp，防止运营手填 9000ms / 9999px 拖垮体验）
     *
     * 单位：时长/延迟/错峰 = ms，距离 = px。
     */
    'limits' => [
        'duration' => [200, 4000],
        'delay'    => [0, 3000],
        'distance' => [0, 120],
        'stagger'  => [0, 400],
    ],
];
