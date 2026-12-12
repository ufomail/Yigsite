<?php
/**
 * api 应用（app_type=2）「应用级基础菜单」预置声明
 *
 * 用途：`ApplicationService::createApplication()` 造壳后由 `ApplicationPreset::installApiPreset()` 读取本文件，
 *       经 `RecipeService::applyMenus()` 幂等套用。
 *
 * 为什么必须登记这两个菜单：api 应用的「管理首页 / 接口调试」是**手写页**（`is_create=0`，不参与生成），
 * 但它们继承 `Auth`（session 会话 + 节点权限）；权限树候选由 `cd_menu` × `cd_action` 派生
 * （见 docs/admin-app-design.md §2.3）——没有对应菜单/动作记录，管理员在「权限分配」里根本看不到节点、
 * 无从授权。故随应用骨架生成自动登记（幂等，可重复执行）。
 *
 * 为什么动作不必额外加标记（2026-09-20 P-007 收口口径）：这两个菜单是**会话轨的控制台页**，
 * 而「API 调试台 / 内置接口清单 / 管理首页统计」的清单口径是"该应用全部 module 菜单的全部动作"
 * （`base\ApiDebugService::buildInterfaces()`）——它们的节点已在 **`config/apidebug.php` 的排除清单**里
 * （`exclude_nodes` = `api/index/index`、`api/index/interfaces`、`api/debug/index`），
 * 故**不需要**在元数据里加任何标记；权限节点派生/授权页读全部动作，完全不受影响。
 *
 * 格式 / 占位符 / 收尾项说明：见 `template/admin/preset.php` 文件头（此处不重复）。
 * 全部菜单均为**无表菜单**（不关联 cd_table），故不涉及字段覆盖与代码生成。
 *
 * 2026-10-11 追加微信/开放授权/支付/审批回调四组隐藏节点（version 2）：
 * 协议端点控制器（Wx/Oauth/Pay/Approval）手写不生成，但节点须进权限树与接口清单，
 * 故随预置登记为无表菜单（is_create=0）+ 动作 type=1 仅作节点承载。
 *
 * 2026-10-22 追加「手机号绑定」节点与「上传接口」菜单（version 3）：
 * 小程序手机号 / JWT 上传仍走手写控制器，节点同样只为权限树与接口清单。
 *
 * 作者 guangtui
 */
return [
    'version' => 3,
    'menus'   => [
        // ── ① 管理首页：api 应用登录落地页（隐藏，不进侧栏）──────────────────────────
        // sortid 998：排在「接口调试」（999）之前
        [
            'title'           => '管理首页',
            'controller_name' => 'Index',
            'status'          => 0,   // 隐藏：登录落地页不进侧栏
            'sortid'          => 998,
            'is_create'       => 0,   // 手写页：禁止界面「生成代码」覆盖
            'note'            => 'api 应用登录落地页（骨架随附）；权限节点由本菜单派生',
            'actions'         => [
                ['action_name' => 'index', 'type' => 1, 'name' => '管理首页',
                 'request_method' => 'get', 'row_check' => 0, 'sortid' => 1],
                ['action_name' => 'interfaces', 'type' => 1, 'name' => '接口清单',
                 'request_method' => 'get', 'row_check' => 0, 'sortid' => 2],
            ],
        ],

        // ── ② 接口调试：api 应用内置调试页（隐藏）──────────────────────────────────
        // 动作 type=1 仅作**节点承载**（调试页是手写页，不参与生成）
        [
            'title'           => '接口调试',
            'controller_name' => 'Debug',
            'status'          => 0,
            'sortid'          => 999,
            'is_create'       => 0,
            'note'            => 'api 应用内置调试页（骨架随附）；权限节点由本菜单派生',
            'actions'         => [
                ['action_name' => 'index', 'type' => 1, 'name' => '调试页',
                 'request_method' => 'get', 'row_check' => 0, 'sortid' => 1],
            ],
        ],

        // ── ③ 微信接口：协议端点节点（隐藏；控制器 Wx 手写）────────────────────
        [
            'title'           => '微信接口',
            'controller_name' => 'Wx',
            'status'          => 0,
            'sortid'          => 995,
            'is_create'       => 0,
            'note'            => '微信登录/授权/AccessToken（骨架随附）；节点进权限树与接口清单',
            'actions'         => [
                ['action_name' => 'loginByCode',       'type' => 1, 'name' => '小程序登录',   'request_method' => 'post', 'row_check' => 0, 'sortid' => 1],
                ['action_name' => 'authorizeUrl',      'type' => 1, 'name' => '授权地址',     'request_method' => 'get',  'row_check' => 0, 'sortid' => 2],
                ['action_name' => 'authorizeCallback', 'type' => 1, 'name' => '授权回调',     'request_method' => 'get',  'row_check' => 0, 'sortid' => 3],
                ['action_name' => 'accessToken',       'type' => 1, 'name' => '微信令牌代理', 'request_method' => 'get',  'row_check' => 0, 'sortid' => 4],
                // 2026-10-22：小程序一键手机号（需 JWT；控制器 Wx::phone 调 phonenumber.getPhoneNumber）
                ['action_name' => 'phone',             'type' => 1, 'name' => '手机号绑定',   'request_method' => 'post', 'row_check' => 0, 'sortid' => 5],
                // 2026-10-22：退出登录（需 JWT；写 sha256 黑名单，JwtAuth 拒绝旧 token）
                ['action_name' => 'logout',            'type' => 1, 'name' => '退出登录',     'request_method' => 'post', 'row_check' => 0, 'sortid' => 6],
            ],
        ],

        // ── ③-b 上传接口：JWT 鉴权版（隐藏；控制器 Upload 手写；2026-10-22）──────
        [
            'title'           => '上传接口',
            'controller_name' => 'Upload',
            'status'          => 0,
            'sortid'          => 992,
            'is_create'       => 0,
            'note'            => '小程序/客户端上传（JWT）；老 Base/upload 保留匿名兼容',
            'actions'         => [
                ['action_name' => 'image', 'type' => 1, 'name' => '图片上传', 'request_method' => 'post', 'row_check' => 0, 'sortid' => 1],
                ['action_name' => 'file',  'type' => 1, 'name' => '文件上传', 'request_method' => 'post', 'row_check' => 0, 'sortid' => 2],
            ],
        ],

        // ── ④ 开放授权：第三方 client_credentials（隐藏；控制器 Oauth 手写）────────
        [
            'title'           => '开放授权',
            'controller_name' => 'Oauth',
            'status'          => 0,
            'sortid'          => 994,
            'is_create'       => 0,
            'note'            => '第三方 access_token 签发/刷新/吊销（骨架随附）',
            'actions'         => [
                ['action_name' => 'token',   'type' => 1, 'name' => '换取令牌', 'request_method' => 'post', 'row_check' => 0, 'sortid' => 1],
                ['action_name' => 'refresh', 'type' => 1, 'name' => '刷新令牌', 'request_method' => 'post', 'row_check' => 0, 'sortid' => 2],
                ['action_name' => 'revoke',  'type' => 1, 'name' => '吊销令牌', 'request_method' => 'post', 'row_check' => 0, 'sortid' => 3],
            ],
        ],

        // ── ⑤ 支付接口（隐藏；控制器 Pay 手写；未配商户号恒回「支付未启用」）──────
        [
            'title'           => '支付接口',
            'controller_name' => 'Pay',
            'status'          => 0,
            'sortid'          => 993,
            'is_create'       => 0,
            'note'            => '支付全家桶（骨架随附）；开关=wx_*商户配置任一缺失即未启用',
            'actions'         => [
                ['action_name' => 'unifiedOrder', 'type' => 1, 'name' => '统一下单', 'request_method' => 'post', 'row_check' => 0, 'sortid' => 1],
                ['action_name' => 'notify',       'type' => 1, 'name' => '支付回调', 'request_method' => 'post', 'row_check' => 0, 'sortid' => 2],
                ['action_name' => 'refund',       'type' => 1, 'name' => '申请退款', 'request_method' => 'post', 'row_check' => 0, 'sortid' => 3],
                ['action_name' => 'query',        'type' => 1, 'name' => '订单查询', 'request_method' => 'get',  'row_check' => 0, 'sortid' => 4],
            ],
        ],

        // ── ⑥ 审批回调（隐藏；控制器 Approval 蓝图回流，钉钉/企微回调+免登录快照）──
        [
            'title'           => '审批回调',
            'controller_name' => 'Approval',
            'status'          => 0,
            'sortid'          => 992,
            'is_create'       => 0,
            'note'            => '审批对外免登录入口（骨架随附）；准入=厂商签名/自有快照令牌',
            'actions'         => [
                ['action_name' => 'callback', 'type' => 1, 'name' => 'OA回调接收',   'request_method' => 'post', 'row_check' => 0, 'sortid' => 1],
                ['action_name' => 'snapshot', 'type' => 1, 'name' => '免登录快照页', 'request_method' => 'get',  'row_check' => 0, 'sortid' => 2],
            ],
        ],
    ],
];
