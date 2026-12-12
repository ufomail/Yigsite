<?php
namespace base\interop\Contract;

use Psr\Http\Client\ClientInterface;

/**
 * 协议驱动契约（2026-10-08，Interop P0；D4：本期只实现 HTTP，但留扩展点）
 *
 * ## 为什么继承 PSR-18 而不是另起一套
 *
 * 治理链（认证 / 签名 / 映射 / 重试 / 流水）只需要"发一个请求、拿一个响应"——
 * 这正是 `Psr\Http\Client\ClientInterface` 的语义。继承它有两个好处：
 *   ① 治理层**不依赖任何具体传输**（guzzle 只是当前的实现）；
 *   ② 将来接 SFTP / 消息队列时，只需再写一个 Driver，治理层一行不改。
 *
 * ## 与 PSR-18 的两点差异（刻意的）
 *
 *   · PSR-18 规定"非 2xx 抛 ClientExceptionInterface"——本体系**不抛**：
 *     外部系统的 4xx/5xx 往往带业务错误体（如 `errcode`），抛掉就连判定的机会都没了。
 *     故实现**一律返回 Response**，由 `ApiClient` 按 `response_schema` 判定成败；
 *   · 网络层失败（DNS/超时/TLS）仍抛 `base\interop\Exception\InteropException::transport()`。
 *
 * @see \base\interop\Driver\HttpDriver 当前唯一实现
 */
interface DriverInterface extends ClientInterface
{
    /**
     * 协议标识（落 `cd_interop_connection.driver`）
     *
     * @return string 本期为 `http`（同时覆盖 https）
     */
    public function protocol(): string;

    /** 人类可读的驱动名（界面/日志用，如 `HTTP(S)`） */
    public function label(): string;

    /**
     * 能力声明（治理层据此决定是否走某条分支）
     *
     * @return array{cookie_jar:bool,stream_body:bool,follow_redirect:bool,proxy:bool}
     */
    public function capabilities(): array;
}
