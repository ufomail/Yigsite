<?php
/**
 * 站点内容类型注册表（单一事实源，2026-12-01 新增）
 * ============================================================================
 * 声明 `cd_site_content.type` 有哪些取值，以及每个类型对应：
 *   · **频道页**（列表页 URL 与标题）—— `null` 表示没有频道页（如单页）；
 *   · **列表区块**（`block_type`）—— 老类型沿用 `case-list` / `news-list`，新类型统一走 `content-list`。
 *
 * ## 为什么要有这份配置
 *
 * 在此之前，"内容类型"散落在 8 处：字段枚举、两条硬路由、两个列表区块、
 * 面包屑 if/elseif、sitemap 的两行、分类的 content_type 映射。
 * 每加一个类型要改 8~10 处，漏一处就是"后台能录、前台不认识"。
 *
 * 本文件把类型清单收口成**一处**：新增类型 = 加一段配置 + 改字段枚举（两处），
 * 频道页、面包屑、列表区块、sitemap 全部自动跟随。
 *
 * ## 与其它配置的分工（别重复维护）
 *
 * | 配置 | 回答什么 |
 * |---|---|
 * | `docs/meta/site-db.php` | **表结构**：`type` 字段存什么（枚举值必须 ⊆ 本文件） |
 * | **本文件** | **语义**：每个类型叫什么、有没有频道页、用哪个列表区块 |
 * | `syssiteblock.php` | **区块参数**：`content-list` 的 `type` 下拉选项从本文件取 |
 *
 * ## 新增一个类型（四步）
 *
 *   ① 本文件加一段（编号接着排，**不复用已删编号**）；
 *   ② `docs/meta/site-db.php` 的 `site_content.type` 与 `site_content_category.content_type`
 *      两处下拉各加一行，然后 `php gtsys recipe apply docs/meta/site-admin.php`；
 *   ③ 重生成后台表单：`php gtsys gen view <SiteContent 菜单 id> --force`；
 *   ④ 若给了频道页，在 `app/sys/template/sites/route/route.php` 加一条路由 +
 *      `Page` 控制器加一个一行方法（当前实现是显式方法，不依赖 TP 的路由默认参数）。
 *
 * 守卫：`tests/Unit/Builder/SiteContentTypeTest.php` 校验「本文件类型集合 == 字段枚举集合」。
 *
 * @author guangtui
 */

return [
    'version' => 1,

    /**
     * 内容类型（键 = `cd_site_content.type`）
     *
     * 字段：
     *   label     后台与面包屑显示的名字
     *   channel   频道页配置：path（URL）/ name（面包屑）/ title（频道标题）/ subtitle（频道副标题）；
     *             为 null 表示没有频道页（内容只能通过 /c/{slug} 访问）
     *   list_block 该类型默认用哪个列表区块渲染（新类型统一 `content-list`）
     *   legacy     是否历史类型（1/2 有专属区块与专属列，保持不动）
     */
    'types' => [
        1 => [
            'label'      => '案例',
            'channel'    => [
                'path'     => '/cases',
                'name'     => '案例',
                'title'    => '成功案例',
                'subtitle' => '看看不同行业的客户如何用这套系统提升成交与复购。',
            ],
            'list_block' => 'case-list',
            'legacy'     => true,
        ],
        2 => [
            'label'      => '新闻',
            'channel'    => [
                'path'     => '/news',
                'name'     => '新闻',
                'title'    => '新闻动态',
                'subtitle' => '产品更新、行业观察与客户动态。',
            ],
            'list_block' => 'news-list',
            'legacy'     => true,
        ],
        3 => [
            'label'      => '单页',
            'channel'    => null, // 单页走 /p/{slug}，没有列表页
            'list_block' => 'content-list',
            'legacy'     => true,
        ],

        // ── 2026-12-01 新增 ──────────────────────────────────────────
        4 => [
            'label'      => '产品',
            'channel'    => [
                'path'     => '/products',
                'name'     => '产品',
                'title'    => '产品中心',
                'subtitle' => '按场景拆开的产品与能力，点进去看规格与适用边界。',
            ],
            'list_block' => 'content-list',
        ],
        5 => [
            'label'      => '服务与方案',
            'channel'    => [
                'path'     => '/services',
                'name'     => '服务',
                'title'    => '服务与方案',
                'subtitle' => '从选型、实施到运维，按阶段交付的服务清单。',
            ],
            'list_block' => 'content-list',
        ],
        6 => [
            'label'      => '活动与展会',
            'channel'    => [
                'path'     => '/events',
                'name'     => '活动',
                'title'    => '活动与展会',
                'subtitle' => '近期展会、线上直播与线下活动，欢迎来展位聊聊。',
            ],
            'list_block' => 'content-list',
        ],
        7 => [
            'label'      => '资料下载',
            'channel'    => [
                'path'     => '/downloads',
                'name'     => '资料',
                'title'    => '资料下载',
                'subtitle' => '白皮书、实施手册与行业报告，留联系方式即可获取。',
            ],
            'list_block' => 'content-list',
        ],
        8 => [
            'label'      => '招聘岗位',
            'channel'    => [
                'path'     => '/jobs',
                'name'     => '招聘',
                'title'    => '招聘岗位',
                'subtitle' => '我们在找能一起把产品做深的人。',
            ],
            'list_block' => 'content-list',
        ],
        9 => [
            'label'      => '团队与专家',
            'channel'    => [
                'path'     => '/team',
                'name'     => '团队',
                'title'    => '团队与专家',
                'subtitle' => '交付、实施与客户成功团队。',
            ],
            'list_block' => 'content-list',
        ],
        10 => [
            'label'      => '公告通知',
            'channel'    => [
                'path'     => '/notices',
                'name'     => '公告',
                'title'    => '公告通知',
                'subtitle' => '版本发布、服务变更与维护通知。',
            ],
            'list_block' => 'content-list',
        ],
    ],

    /**
     * 频道 slug → 类型（路由与 sitemap 用）
     *
     * 由 `types[*].channel.path` 推导，这里显式列出是为了让路由文件可读、
     * 也便于守卫发现"配置了频道却没加路由"。
     */
    'channels' => [
        'cases'     => 1,
        'news'      => 2,
        'products'  => 4,
        'services'  => 5,
        'events'    => 6,
        'downloads' => 7,
        'jobs'      => 8,
        'team'      => 9,
        'notices'   => 10,
    ],
];
