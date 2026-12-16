<?php
// +----------------------------------------------------------------------
// | base 站点/上传基础配置
// |
// | 说明：本文件集中提供后台（sys）与代码生成蓝图依赖的 base.* 配置键，
// | 包括站点信息、URL 形式、上传类型/大小限制、水印等。上传相关键
// | （file_type/file_size）由 Upload 控制器 upload() 校验使用，缺失会导致
// | file_size=0 使全部上传校验失败，故必须提供。
// +----------------------------------------------------------------------
return [

    // 后台皮肤开关（2026-12-12，开源版「艺个站 Yigsite」P0）：
    //   hplus = 历史 H+ 4.1 商业皮肤（style.css / hplus.js / animate.css，仅授权内部使用，禁止随开源包分发）
    //   yig   = 原创 MIT 皮肤（yig.css / yig-shell.js，自有版权，可随开源版分发）
    // 母机默认 hplus（零视觉回归）；开源构建（standalone 导出 --skin=yig）注入 .env 的 ADMIN_SKIN=yig 切到 yig。
    // fail-closed 取值：只认 hplus/yig 两个白名单值，其余一律回落 hplus，避免配错导致样式裸奔。
    'admin_skin' => in_array(env('APP.ADMIN_SKIN', 'hplus'), ['hplus', 'yig'], true)
        ? env('APP.ADMIN_SKIN', 'hplus')
        : 'hplus',

    // 站点基础信息（供 sys 视图/登录页渲染，缺失仅显示为空，不报错）
    'site_title' => '站点管理后台',
    'site_logo'  => '/admin/img/logo.png',
    // 旧版默认背景 denglu.jpg 已不在包内（2026-12-16 清理）；留空由皮肤/管理员配置决定
    'background' => '',

    // URL 形式：1=兼容模式（pathinfo），生成器 common.php 兜底默认 1
    'url_type' => 1,

    // 万能验证码（仅开发测试环境用；**默认空 = 关闭该闸门**，生产必须留空）
    // 历史哨兵值 9527 已外置到 .env 的 [APP] 段 CAPTCHA_MASTER（env 名归一为 APP_CAPTCHA_MASTER），
    // 不再硬编码在仓库里；校验统一走 app/common.php 的 captcha_master_check()（空值 fail-closed）。
    'captcha_master' => env('APP.CAPTCHA_MASTER', ''),

    // 上传类型白名单（逗号分隔扩展名，upload_replace 仅剔除 php 系列黑名单）
    'file_type' => 'jpg,jpeg,gif,png,bmp,pdf,doc,docx,xls,xlsx,ppt,pptx,zip,rar,txt,mp4,mp3',

    // 上传大小上限（单位 MB），Upload 控制器以 MB*1024*1024 校验
    'file_size' => 20,

    // 单次导出上限（行数，2026-10-21）：超过即提示缩小范围，避免把百万行整表读进内存（128M 下 OOM→500）。
    // 0 = 关闭闸门（不建议；大表必 OOM）。全量导出需另做流式方案。
    'export_max_rows' => 20000,

    // 水印相关（Upload 控制器 thumb() 引用，经 upload_config 且仅 OSS/缩略图场景
    // 触发；项目默认不建 cd_upload_config，故仅作兜底默认值避免 null）
    'water_logo'    => '/static/img/watermark.png',
    'water_status'  => false,
    'water_position' => 9,
];
