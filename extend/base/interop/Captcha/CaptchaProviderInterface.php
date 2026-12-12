<?php
namespace base\interop\Captcha;

/**
 * 打码服务契约（2026-10-08，Interop P3）
 *
 * ## 为什么是"服务"而不是"表"
 *
 * 打码本质就是**调一个外部接口**（D13）：识别形态是 `cd_interop_api` 的一行（`typeid` 作为常量参数），
 * 账号是 `cd_interop_credential`（密文），限额是 `cd_interop_auth.config`。所以此处只留**行为契约**，
 * 不新增任何表。
 *
 * ## 成本护栏（每个实现都必须遵守）
 *
 *   1. **日限额**：`daily_limit` 用尽即拒（打码按次扣费，验证码一变就可能无限重试）；
 *   2. **超时**：调用方须保证 `>=60s`（图鉴官方要求：主动断开**同样扣费**）；
 *   3. **失败退费**：识别结果不可用时按 `auto_report_error` 上报（服务商 5 分钟内受理）；
 *   4. **用量可核**：每次识别落一条 `stage=captcha` 流水（含 `captcha_id`），与账单同源。
 *
 * @see \base\interop\Captcha\TtshituProvider 图鉴（ttshitu）实现
 */
interface CaptchaProviderInterface
{
    /**
     * 识别一张验证码
     *
     * @param string $imageBytes 图片**原始字节**（内部转 base64；不要自己带 `data:image/...` 前缀）
     * @param array  $opts       可选：`typeid`（覆盖接口行常量，仅当接口声明了该入参时有效）
     * @return array{text:string,id:string,ms:int} `id` 用于报错退费
     * @throws \base\interop\Exception\InteropException 限额用尽 / 识别失败 / 配置错
     */
    public function recognize(string $imageBytes, array $opts = []): array;

    /**
     * 上报识别错误（退费）
     *
     * @param string $id `recognize()` 返回的 id
     * @return bool 是否上报成功（失败**不抛**：不该让退费问题打断主流程）
     */
    public function reportError(string $id): bool;

    /**
     * 查询账户余额与用量
     *
     * @return array<string,mixed> 形如 `['balance'=>'1.34','consumed'=>'4.66','successNum'=>'2329','failNum'=>'0']`
     */
    public function balance(): array;

    /** 当日已用次数（数据源 = `cd_interop_log` 当日 `stage=captcha` 行数） */
    public function usedToday(): int;

    /** 日限额（0 = 不限；`usedToday() >= dailyLimit()` 即拒） */
    public function dailyLimit(): int;
}
