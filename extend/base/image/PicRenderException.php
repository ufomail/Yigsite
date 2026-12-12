<?php

namespace base\image;

/**
 * 通用图片渲染端点的受控异常（2026-10-09）
 *
 * 与 RuntimeException 的区别：带 HTTP status —— 端点错误要回 4xx/5xx + text/plain，
 * 不能让异常冒到框架变成 JSON 信封（api 通道信封例外见 boundary §5 响应信封行）。
 */
class PicRenderException extends \RuntimeException
{
    /** @var int HTTP 状态码（400/404） */
    public int $status;

    public function __construct(int $status, string $msg)
    {
        parent::__construct($msg);
        $this->status = $status;
    }
}
