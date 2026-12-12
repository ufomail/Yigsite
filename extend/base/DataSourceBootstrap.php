<?php
namespace base;

use think\Service;

/**
 * 数据源注册表**启动期预热**服务（2026-09-21）
 *
 * ## 为什么必须在启动期做（而不是用到时才做）
 *
 * `base\DataSource::configOf()` 会把注册表数据源**热注册**进 `config('database.connections')` ——
 * 但**生成代码不走 `configOf()`**：生成的数据层/业务层模型里写的是
 *
 * ```php
 * protected $connection = 'picpim';   // cd_table.connect 的字面量
 * ```
 *
 * 框架拿这个名字直接调 `Db::connect('picpim')` → `DbManager::getConnectionConfig()` 只认
 * `config('database.connections')` → 没有预注册就抛 `InvalidArgumentException: Undefined db config:picpim`。
 *
 * 这个缺口**首次实测没暴露**（探针先调了 `describe()`/`configOf()`，顺手完成了热注册），
 * 是在给只读连接器写端到端测试、直接 `Db::connect($code)` 时才炸出来的（2026-09-21）。
 *
 * ## 为什么放 `boot()` 而不是 `register()`
 *
 * `register()` 阶段 config 刚加载、DB 未必可用；`boot()` 在全局初始化之后执行（同 `base\DbLang`
 * 选择的时机口径），此时默认连接可查 `cd_data_source`。
 *
 * ## 代价与降级
 *
 * · 每请求多**一条** SELECT（cd_data_source 是小表；`registryRows()` 进程内缓存，不重复查）；
 * · 表不存在 / 库不可用 → `registryRows()` 内部 catch → 空列表 → 等价于"没有注册表数据源"，
 *   **不影响启动**（客户环境未建该表时系统照常运行，只是用不了注册表数据源）。
 */
class DataSourceBootstrap extends Service
{
    public function boot(): void
    {
        DataSource::registerAll();
    }
}
