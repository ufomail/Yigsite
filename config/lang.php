<?php
// +----------------------------------------------------------------------
// | 多语言设置
// +----------------------------------------------------------------------

use think\facade\Env;

return [
    // 默认语言
    'default_lang'    => Env::get('lang.default_lang', 'zh-cn'),
    // 允许的语言列表（TP 语言包中间件 LoadLangPack 的白名单）
    // 注意：**运行时会被「语言字典」cd_language 的启用语言并入**（extend/base/DbLang.php，
    // 经 app/service.php 注册为 Service，在其 register() 阶段执行 —— 该钩子在 config 加载之后、
    // think\Lang 实例化之前，是唯一能影响 Lang 内部 config 快照的时点；AppInit/中间件都太晚）——
    // 新增语言只需在「语言字典」里启用即可，不必改本行、也不必新增语言包文件
    // （语言包统一走动态薄壳 app/lang/_db.php）。本行保留静态项作兜底：
    // 表缺失 / 连接异常时 UiLang::langs() 回退本列表。
    'allow_lang_list' => ['zh-cn', 'en-us'],
    // 多语言自动侦测变量名
    'detect_var'      => 'lang',
    // 是否按浏览器 Accept-Language 自动推断语言（2026-09-14 多语言批次 4b 显式关闭）
    // 关闭理由：开启后"浏览器语言非中文"的访问者会被整站切到 en-us，而词条翻译尚未覆盖全量
    // → 界面出现"英文词条 + 中文回退"混杂，且用户无从察觉原因。语言只由显式切换（?lang= / cookie）决定。
    'auto_detect_browser' => false,
    // 字段值翻译表（cd_language_value）语言列自动补齐（2026-09-14 附表列化改造）
    // 开启后：cd_language 新增启用语言时，首次保存翻译会自动经 cd_fieldset 建物理列
    // （与 CLI `fieldset add` 同源通道、幂等；MySQL 8 ADD COLUMN 走 INSTANT，不重建表）。
    // 关闭后：缺列时保存会明确报错，需人工执行 php gtsys fieldset add 467 --field=<列名> --datatype=text
    'value_column_auto_sync' => true,
    // 语言标识改名时，翻译表语言列自动跟随改名（2026-09-14 语言字典联动）
    // 开启后：`cd_language.language_ab` 变更（如 en-us → en-gb）会把 `cd_language_value` 的
    // 旧语言列 CHANGE 为新列（走 cd_fieldset → FieldStructureService::changeColumn，**翻译数据保留**）；
    // 若新列已存在且已有翻译 → 抛错拒绝（人工决策），绝不静默覆盖。
    // 关闭后：改名不动结构，旧列成为孤立列（可用 `LanguageService::langColumnStatus()` 体检发现）。
    'value_column_auto_rename' => true,
    // 是否使用Cookie记录
    'use_cookie'      => true,
    // 多语言cookie变量
    'cookie_var'      => 'think_lang',
    // 扩展语言包（跨应用共享）
    // 键=语言标识，值=语言包文件路径数组；TP 按「系统包 → 应用包 app/{应用}/lang/ → 本扩展包」
    // 顺序加载，故此处可覆盖应用包的同名词条。
    // app/lang/*.php 是薄壳，词条数据来自 cd_ui_lang（读取引擎 base\UiLang），
    // 一次配置即对 sys/admin/api 等全部应用生效，避免每个应用各放一份（2026-09-14 多语言落地批次 1）。
    'extend_list'     => [
        'zh-cn' => [dirname(__DIR__) . '/app/lang/zh-cn.php'],
        'en-us' => [dirname(__DIR__) . '/app/lang/en-us.php'],
    ],
    // Accept-Language转义为对应语言包名称
    'accept_language' => [
        'zh-hans-cn' => 'zh-cn',
    ],
    // 是否支持语言分组
    'allow_group'     => false,
];
