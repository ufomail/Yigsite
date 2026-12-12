<?php
/**
 * 队列与计划任务配置（T4）
 *
 * 本文件是**引擎的业务挂载点**：引擎（`extend/base/job/`）只认"任务类型 → 处理器"的映射，
 * 具体要跑什么由这里声明。**换项目/换客户只改本文件，引擎代码不动。**
 *
 * 生成器/配方产物不应直接改本文件（它是手写基础设施，与 `config/` 下其它文件同性质）。
 *
 * 作者：guangtui
 */

return [
    /*
    |--------------------------------------------------------------------------
    | 任务处理器注册表
    |--------------------------------------------------------------------------
    | 键 = 任务类型（约定小写点分，如 `image.matting`）；值 = 类名（须实现
    | `base\job\Handler`）或闭包。**未在此登记的类型，提交与执行都会 fail-closed。**
    |
    | 示例：
    |   'demo.echo' => \base\job\handler\DemoEcho::class,
    */
    'handlers' => [
        // 内置：把载荷原样回显进结果（冒烟/联调/验收用，不写任何业务数据）
        'demo.echo'   => \base\job\handler\DemoEcho::class,
        // 内置：分批示例 —— 演示断点续跑与游标推进（验收判据①的载体）
        'demo.batch'  => \base\job\handler\DemoBatch::class,
        // 内置：恒定失败 —— 演示退避重试与终态判失败（验收判据②的载体）
        'demo.fail'   => \base\job\handler\DemoFail::class,
        // 内置：维护 —— 清理终态任务与过期日志（建议配一条每天执行的计划任务）
        'system.purge' => \base\job\handler\SystemPurge::class,

        // 外部集成编排层（2026-10-10 新增）：契约驱动的对象同步
        //   pull   —— 计划任务用（外部 → 本地：分页 + 幂等 upsert + 整批成功才推进水位线）
        //   push   —— 本地保存钩子用（入队由 \base\sync\Sync::changed() 完成；非幂等动作默认不自动重试）
        //   delete —— 本地删除钩子用（先删后回查复核）
        'sync.pull'    => \base\sync\handler\Pull::class,
        'sync.push'    => \base\sync\handler\Push::class,
        'sync.delete'  => \base\sync\handler\Delete::class,

        // 母机运维（2026-10-19 新增）：Docker 交付包出包
        //   Web 端只"提交 + 轮询"，真正执行在这里 —— 一轮是分钟级（构建镜像 + 起容器自检），
        //   放请求里必超时。载荷白名单见 handler 注释；日志落 runtime/log/docker-pack-<job_id>.log。
        'docker.pack'  => \base\job\handler\DockerPack::class,

        // 母机运维（2026-10-19 新增）：**只重建镜像**（不写交付包、不起容器自检）
        //   改完代码想让 compose 立刻看到效果时用，20~60 秒；构建命令与 docker-pack 的 build 段同源。
        'docker.build' => \base\job\handler\DockerBuild::class,

        // 图片增强（IT-20261113-05，2026-11-14）：文件管理的「批量白底 / 批量裁剪居中」后台通道
        //   前端串行批量会占着浏览器且关页即断，这里把同一批（white/fit）丢进队列慢慢跑；
        //   按 batch_size 切片、回传 cursor 断点续跑，逐条幂等（同一张图同一动作只做一次）。
        'image.enhance' => \base\job\handler\ImageEnhanceBatch::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | 调度与执行参数
    |--------------------------------------------------------------------------
    */
    // 退避基数（秒）：第 n 次失败后等 base * 2^(n-1)
    'backoff_base' => 30,
    // 退避上限（秒）
    'backoff_max'  => 3600,
    // 租约时长（秒）：worker 心跳间隔的上界；崩溃后至少这么久才被回收
    'lease'        => 300,
    // 单次 work 循环默认跑几条
    'batch_claim'  => 10,
    // 一轮 `--loop` 里没有任务时睡多少秒（避免空转把 CPU 打满）
    'idle_sleep'   => 3,
];
