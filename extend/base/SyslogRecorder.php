<?php

namespace base;

use think\facade\Db;

/**
 * 系统变更日志记录器（2026-09-08）
 *
 * 统一向 cd_syslog（系统变更日志）写入“代码生成与修改”的变更记录，
 * 与 cd_log（应用/用户操作流水）职责分离：cd_syslog 面向变更审计，
 * 记录事件、变更对象、产出文件/参数摘要、成败与耗时。
 *
 * 写入来源两类：
 *   - cli：CommandBase::run() 记录全部 sys CLI 命令执行；
 *          Gen::execute 追加记录“生成事件”（含产出文件清单）
 *   - http：extend/listen/DoLog.php 对元数据管理控制器的写操作追加记录
 *
 * 记录失败一律静默：变更日志绝不影响原命令/请求的执行与返回。
 */
class SyslogRecorder
{
    /** 记录一次生成/修改变更 */
    public static function record(array $ctx): void
    {
        try {
            // 查询构造器不触发模型事件 → ULID 主键表须显式补主键（PkGen 双时代兼容）
            Db::name('syslog')->insert(PkGen::fill('syslog', [
                'source'         => (string) ($ctx['source'] ?? 'cli'),
                'username'       => (string) ($ctx['username'] ?? ''),
                'event_type'     => (string) ($ctx['event_type'] ?? ''),
                'target_type'    => (string) ($ctx['target_type'] ?? ''),
                // 目标主键可为 int 自增或 CHAR(26) ULID（2026-09-24）：不得 (int) 强转，空值写 NULL
                'target_id'      => ($ctx['target_id'] ?? null) ?: null,
                'target_name'    => (string) ($ctx['target_name'] ?? ''),
                'command'        => (string) ($ctx['command'] ?? ''),
                'is_force'       => (int) ($ctx['is_force'] ?? 0),
                'change_json'    => (string) ($ctx['change_json'] ?? ''),
                'detail'         => (string) ($ctx['detail'] ?? ''),
                'affected_count' => (int) ($ctx['affected_count'] ?? 0),
                'status'         => (int) ($ctx['status'] ?? 1),
                'spend_time'     => (int) ($ctx['spend_time'] ?? 0),
                'errmsg'         => ($ctx['errmsg'] ?? null),
                'ip'             => (string) ($ctx['ip'] ?? ''),
                'create_time'    => (int) ($ctx['create_time'] ?? time()),
            ]));
        } catch (\Throwable $ignore) {
            // 记录失败静默，不影响调用方
        }
    }
}