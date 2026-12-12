<?php
/**
 * 系统运行配置元数据（同 sysfield 体系：键声明集中于此，页面按此动态渲染）
 *
 * 仅描述「可运行时调整的业务配置」；框架配置（根 config 目录、各应用 config 目录下的
 * ThinkPHP 应用级配置、sysfield/sysaction 等生成器元数据常量）不纳入。
 * 配置值存储载体 = 每组的 file（app/sys/config/ 下 PHP return array）。
 *
 * 控件类型 type（**2026-10-11 起改用 sysfield 编号**，勿再写 text/switch 这类自有词表）：
 *   1=文本框 · 3=小数 · 4=文本域 · 5=下拉框 · 8=开关按钮 · 10=单图上传 …
 *   完整清单见 `app/sys/config/sysfield.php`（45 种）与 `php gtsys schema field_type`；
 *   运行期渲染由 `base\FieldRenderer`（extend/base/）按编号取字段模板出图，
 *   **新增一种控件类型只改 sysfield.php 一处**。
 *   历史遗留的字符串词表（text/textarea/number/select/switch/upload）仍被
 *   `ConfigFileService::normalize()` 兼容识别，但**新配置一律写编号**。
 *
 * 键属性：
 *   label       中文名（必填）
 *   type        控件类型（sysfield 编号；缺省 1=文本框）
 *   default     默认值（读取时缺键回退默认值，再兜底全局 config('base.*')）
 *   required    必填校验（渲染器输出必填标识；提交侧由 ConfigFileService 白名单收口）
 *   placeholder 占位文本
 *   note        字段说明（渲染在控件下方的小字；**写"这项改哪里生效"而不是复述标签**，2026-11-24）
 *   section     所属分区 id（对应本组 `sections` 的键；缺省并入无名分区）
 *   options     type=5 下拉框的选项，两种形态：
 *                 · 纯值数组 ['dev','ops'] —— 显示名=提交值（历史形态，仍支持）
 *                 · 带名数组 [['value'=>'dev','label'=>'开发模式（dev）']] —— 机器值只进 value，
 *                   人看到的是中文名（2026-11-24：部署形态原先直接显示 dev/ops/readonly，
 *                   等于把英文令牌当界面文案）
 *   ext         type=10 单图上传的资源类型（image/file）
 *
 * 组级属性：
 *   title       页面标题
 *   intro       标题下的一句话说明（这页改什么、何时生效）
 *   sections    分区声明：id => ['title'=>分区标题, 'note'=>分区说明]
 *               —— 分区顺序按字段**首次出现**的顺序，与 sections 的书写顺序无关
 *
 * 消费方：app/sys/controller/Base.php::config()（按 section 分组 → base\FieldRenderer::renderForm）
 *        + app/sys/view/base/config.html（逐分区输出渲染结果）
 */
return [
    'base' => [
        'title'    => '基本设置',
        'file'     => 'base.php',
        'intro'    => '站点品牌、搜索信息与运行形态。保存后立即生效，无需重启服务。',
        'sections' => [
            'brand' => [
                'title' => '品牌与登录',
                // 2026-11-24（用户取舍）：单字段说明只留给会伤到系统的两项（万能验证码 / 部署形态），
                // 品牌区的尺寸建议**合并到分区说明**——否则 8 条说明把页高顶到 1048px，
                // 900×760 下要滚一下才看到保存按钮。信息不丢，只是从"每行一条"变成"一区一条"。
                'note'  => '决定后台与登录页的对外形象，改完刷新即可看到。名称建议 12 字以内，LOGO 建议 180×46 透明底 PNG。',
            ],
            'seo' => [
                'title' => '搜索与分享',
                'note'  => '供对外站点与分享卡片读取（关键词用英文逗号分隔）；后台页面本身不展示这两项。',
            ],
            'runtime' => [
                'title' => '安全与运行形态',
                'note'  => '影响全站的登录校验与可写性，改动前请确认当前部署环境。',
            ],
        ],
        'fields' => [
            // ── 品牌与登录 ────────────────────────────────────────────────────
            'site_title'     => [
                'label'       => '系统名称',
                'type'        => 1,
                'required'    => true,
                'placeholder' => '例如：广推数据中台',
                'section'     => 'brand',
            ],
            'site_logo'      => [
                'label'       => '系统LOGO',
                'type'        => 10,
                'ext'         => 'image',
                'placeholder' => '例如：/admin/img/logo.png',
                'section'     => 'brand',
            ],
            'background'     => [
                'label'       => '登录背景',
                'type'        => 10,
                'ext'         => 'image',
                'placeholder' => '例如：/admin/page/login/images/denglu.jpg',
                'section'     => 'brand',
            ],
            'copyright'      => [
                'label'       => '页脚版权',
                'type'        => 1,
                'placeholder' => '例如：Copyright © 2026 某某公司',
                'section'     => 'brand',
            ],

            // ── 搜索与分享 ────────────────────────────────────────────────────
            // ⚠ 事实核对（2026-11-24）：`config('base.keyword')` 与 `config('base.description')`
            //   在 app/ 下**当前无消费方**（后台页面不输出 meta keywords/description）。
            //   保留字段是为了"对外站点/主题模板读同一份配置"这条既有约定，不删键（删了下次保存会丢数据）；
            //   但分区说明必须写清"后台页面不展示"，不能让人以为填了这里后台就会变。
            'keyword'        => [
                'label'       => '关键词',
                'type'        => 1,
                'placeholder' => '例如：数据中台,后台管理,低代码',
                'section'     => 'seo',
            ],
            'description'    => [
                'label'       => '站点描述',
                'type'        => 4,
                'placeholder' => '一句话介绍这个系统，建议 80 字以内',
                'section'     => 'seo',
            ],

            // ── 安全与运行形态 ────────────────────────────────────────────────
            'captcha_master' => [
                'label'       => '万能验证码',
                'type'        => 1,
                'placeholder' => '留空则关闭万能验证码',
                'note'        => '配置后，任何账号都可用此码通过验证码校验。仅限开发调试，生产环境请留空。',
                'section'     => 'runtime',
            ],
            // 部署形态（IT-20261122-01-P1）：dev=开发全能力；ops=客户运维（禁生成/物理删除/SQL/调试台等）；
            // readonly=只读（在 ops 基础上再禁一切写请求，含本页保存 —— 改回需用顶部「维护模式」临时解锁）。
            // 选项用中文名 + 机器值（value 仍写 dev/ops/readonly，配置文件与 SysCapability 的判据不变）。
            'sys_mode' => [
                'label'   => '部署形态',
                'type'    => 5,
                'default' => 'dev',
                'options' => [
                    ['value' => 'dev', 'label' => '开发模式（dev）—— 全部能力'],
                    ['value' => 'ops', 'label' => '客户运维（ops）—— 禁用生成与危险操作'],
                    ['value' => 'readonly', 'label' => '只读（readonly）—— 禁一切写入'],
                ],
                'note'    => '切到 readonly 后本页保存会被后端拒绝，需用页面顶部「维护模式」临时解锁再改回。',
                'section' => 'runtime',
            ],
        ],
    ],
];
