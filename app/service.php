<?php

use app\AppService;

// 系统服务定义文件
// 服务在完成全局初始化之后执行
return [
    AppService::class,
    // 语言字典（cd_language）启用语言并入 TP 语言包配置（allow_lang_list / extend_list）：
    // Service::register() 在 config 加载之后、think\Lang 实例化之前执行 —— 这是唯一能
    // 影响 Lang 内部 config 快照的钩子（AppInit 太晚，见 extend/base/DbLang.php 类注释）。
    // 作用：语言字典新增语言后，界面词条无需改静态配置、也无需新增语言包文件即可生效。
    \base\DbLang::class,
    // 数据源注册表（cd_data_source）**启动期预热**：把库内注册的数据源热注册成正式连接名。
    // 必须早于任何 `Db::connect('<code>')` —— 生成代码里的 `protected $connection = '<code>'`
    // 走的就是那条路径（不经过 base\DataSource::configOf()），不预热会报 Undefined db config。
    \base\DataSourceBootstrap::class,
    // SQL 日志脱敏（2026-10-05）：接管 think-orm 的 SQL 日志出口，把凭据/令牌类列的**字面量值**
    // 掩成 `***` —— 根因是 `trigger_sql=true` 会把 `INSERT INTO cd_http_auth_code … access_token='明文'`
    // 原样写进 runtime/log，与「令牌明文不出服务端」的口径冲突。非敏感 SQL 的日志行逐字节不变。
    \base\DbLogSanitizer::class,
    // SQLite 的 MySQL 兼容函数（2026-10-18）：模板 `{sql}` 片段用了 `IF()` / `CONCAT()`，
    // 而 `{sql}` 是原样执行的 —— 纯 SQLite 部署会在**视图渲染期**抛 `no such function: IF`，
    // 表现为「HTTP 200 + 空响应」（27 个模板 / 32 处，含 `/sys/Table/*`）。
    // 本服务在 boot 期给已存在的 SQLite 连接补注册同名函数；MySQL 部署直接 return（零开销）。
    // **不要**改成"把 database.php 的 type 换成连接器子类"：type 还被用于选 Builder 与判驱动
    // （2026-09-21 已踩过并回退，守卫 DataSourceGateTest 锁死）。
    \base\DbSqliteCompat::class,
];
