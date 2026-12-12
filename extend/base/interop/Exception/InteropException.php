<?php
namespace base\interop\Exception;

/**
 * 对接中心统一异常族（2026-10-08，Interop P0）
 *
 * ## 为什么要有分型
 *
 * 调用方（动作产物 / 采集 / CLI / api 应用）对失败的处理口径**不同**：
 *   · `config`    —— 配置错（连接不存在、方法不支持、凭据缺失）：**必须让人看见**，不该重试；
 *   · `transport` —— 网络错（DNS / 超时 / TLS）：可重试（幂等方法）；
 *   · `auth`      —— 认证错（令牌换取失败、会话失效）：处置是"重新认证"，不是"重试业务"；
 *   · `business`  —— 业务错（HTTP 200 但业务码非成功）：**绝不重试**，原样回给调用方。
 *
 * 上层的 `RetryMiddleware` 只重试 transport；`ApiClient` 把其余三类按原文案抛出。
 *
 * ## 纪律
 *
 * 异常消息里**不得出现令牌/密钥/请求体**（安全口径与 `SecretBox` 同源）——
 * 只允许出现：端点/接口 code、HTTP 状态码、业务错误码、阶段名。
 */
class InteropException extends \RuntimeException
{
    public const KIND_CONFIG    = 'config';
    public const KIND_TRANSPORT = 'transport';
    public const KIND_AUTH      = 'auth';
    public const KIND_BUSINESS  = 'business';

    /** @var string 异常分型（四选一） */
    protected string $kind;

    public function __construct(string $message, string $kind = self::KIND_CONFIG, int $code = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
        $this->kind = $kind;
    }

    public function kind(): string
    {
        return $this->kind;
    }

    /** 配置错（fail-closed：让人看见，不重试） */
    public static function config(string $message, ?\Throwable $previous = null): self
    {
        return new self($message, self::KIND_CONFIG, 0, $previous);
    }

    /** 传输错（可重试） */
    public static function transport(string $message, ?\Throwable $previous = null): self
    {
        return new self($message, self::KIND_TRANSPORT, 0, $previous);
    }

    /** 认证错（处置是重新认证） */
    public static function auth(string $message, ?\Throwable $previous = null): self
    {
        return new self($message, self::KIND_AUTH, 0, $previous);
    }

    /** 业务错（HTTP 200 + 业务码失败；绝不重试） */
    public static function business(string $message, ?\Throwable $previous = null): self
    {
        return new self($message, self::KIND_BUSINESS, 0, $previous);
    }

    /** 是否可重试（仅传输错） */
    public function retryable(): bool
    {
        return $this->kind === self::KIND_TRANSPORT;
    }
}
