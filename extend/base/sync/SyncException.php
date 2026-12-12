<?php

namespace base\sync;

/**
 * 外部集成编排层异常
 *
 * 约定：**凡是"用户/配置层面需要修"的问题都抛本异常**（契约缺失、必填项为空、映射指向不存在的列…），
 * 由 CLI / 队列 handler 捕获后转成可读提示；传输层异常仍由内核的 `InteropException` 表达。
 *
 * @author guangtui
 */
class SyncException extends \RuntimeException
{
    /** 契约/映射配置错误（改配置即可修） */
    public const ERR_CONFIG = 1001;

    /** 数据问题（外部数据缺必填字段、类型不符等） */
    public const ERR_DATA = 1002;

    /** 状态冲突（如缺少幂等主键、水位线字段不存在） */
    public const ERR_STATE = 1003;

    public static function config(string $msg): self
    {
        return new self($msg, self::ERR_CONFIG);
    }

    public static function data(string $msg): self
    {
        return new self($msg, self::ERR_DATA);
    }

    public static function state(string $msg): self
    {
        return new self($msg, self::ERR_STATE);
    }
}
