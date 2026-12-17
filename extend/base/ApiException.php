<?php
namespace base;

/**
 * API 可机器识别的权限/业务异常
 * ============================================================================
 * 继承 RuntimeException，兼容既有 catch；额外携带统一错误码 code 与上下文 data，
 * 由 app\api\controller\Api::run() 统一输出到响应体：
 *   {status,msg,code,data?}
 *
 * 旧的 status/HTTP 口径保持不变，新增 code 供客户端与 Agent 判定权限原因。
 *
 * @author guangtui
 */
class ApiException extends \RuntimeException
{
    /** @var string 统一错误码（如 SITE_FORBIDDEN / SITE_LEVEL_REQUIRED） */
    private string $apiCode;

    /** @var array 可公开的上下文字段（如 required_level/current_level） */
    private array $details;

    /**
     * @param string $message 面向客户端的中文提示
     * @param string $apiCode 机器错误码
     * @param array  $details 可公开的上下文
     * @param int    $status  兼容旧状态码（默认 0，不参与判断）
     */
    public function __construct(string $message, string $apiCode, array $details = [], int $status = 0)
    {
        parent::__construct($message, $status);
        $this->apiCode = $apiCode;
        $this->details = $details;
    }

    /**
     * 机器错误码
     */
    public function getApiCode(): string
    {
        return $this->apiCode;
    }

    /**
     * 可公开的上下文字段
     */
    public function getDetails(): array
    {
        return $this->details;
    }
}
