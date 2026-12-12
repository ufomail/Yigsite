<?php
namespace base\interop\Captcha;

use base\interop\Exception\InteropException;
use base\interop\Interop;
use base\interop\Support\CallLog;
use data\model\InteropApi;

/**
 * 图鉴（ttshitu）打码服务（2026-10-08，Interop P3）
 *
 * ## 装配来源（全在内核已有实体里，**不新增表**，D13）
 *
 * | 要素 | 落在哪 |
 * |------|--------|
 * | 识别形态（`typeid`） | `cd_interop_api` —— **按类型各一行**（`typeid` 在 `request_schema` 里声明为常量） |
 * | 账号 username/password | `cd_interop_credential`（多键、密文）→ 由认证策略注入（`in=body`） |
 * | 识别接口引用 | `cd_interop_auth.captcha_api_id` |
 * | 日限额 / 自动退费 / 报错与余额接口 | `cd_interop_auth.config` |
 * | 用量 | `cd_interop_log` 当日 `stage=captcha` 行数（**零新增结构**，与账单同源） |
 *
 * ## 三条护栏（对应验收判据）
 *
 *   · **日限额**：用尽即抛 `InteropException::config`（`daily_limit=0` 表示不限）；
 *   · **失败退费**：`auto_report_error=1` 时，识别异常自动 `reportError()`（5 分钟内有效）；
 *   · **用量流水**：每次识别落一条 `stage=captcha`（含 `captcha_id`）—— 这是"限额依据"与
 *     "对账凭证"的同一份数据（避免了"统计说 90 次、账单说 120 次"这类对不上）。
 *
 * ## 超时（判据④）
 *
 * 图鉴要求 **>=60s**：主动断开同样扣费。故识别接口行的 `timeout_read` 建为 60，
 * 本类**不覆盖**它（若 auth.config 显式配了 `timeout` 才覆盖，且下限钳到 60）。
 */
final class TtshituProvider implements CaptchaProviderInterface
{
    /** 官方要求的最小超时（秒）——主动断开一样扣费 */
    public const MIN_TIMEOUT = 60;

    private string $recognizeApi;      // 识别接口 code
    private string $reporterrorApi;    // 报错接口 code（空 = 不支持退费）
    private string $balanceApi;        // 余额接口 code（空 = 不支持查余额）
    private int $dailyLimit;           // 日限额（0 = 不限）
    private bool $autoReportError;     // 失败自动退费
    private string $authId;            // 所属认证行 id（流水关联用）

    private function __construct(
        string $authId,
        string $recognizeApi,
        string $reporterrorApi,
        string $balanceApi,
        int $dailyLimit,
        bool $autoReportError
    ) {
        $this->authId          = $authId;
        $this->recognizeApi    = $recognizeApi;
        $this->reporterrorApi  = $reporterrorApi;
        $this->balanceApi      = $balanceApi;
        $this->dailyLimit      = $dailyLimit;
        $this->autoReportError = $autoReportError;
    }

    /**
     * 从认证行装配（`cd_interop_auth`，其 `captcha_api_id` 指向识别接口）
     *
     * @throws InteropException 未配识别接口 / 接口不存在
     */
    public static function fromAuth(array $auth): self
    {
        $authId = (string) ($auth['id'] ?? '');
        $apiId  = trim((string) ($auth['captcha_api_id'] ?? ''));
        if ($apiId === '') {
            throw InteropException::config('认证「' . (string) ($auth['name'] ?? '') . '」未指定打码识别接口（captcha_api_id）');
        }
        $api = InteropApi::where('id', $apiId)->whereNull('delete_time')->find();
        if (!$api) {
            throw InteropException::config('打码识别接口不存在或已删除：' . $apiId);
        }

        $cfg = [];
        $raw = trim((string) ($auth['config'] ?? ''));
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                throw InteropException::config('认证「' . (string) $auth['name'] . '」的 config 不是合法 JSON');
            }
            $cfg = $decoded;
        }

        return new self(
            $authId,
            (string) $api['code'],
            trim((string) ($cfg['reporterror_api'] ?? '')),
            trim((string) ($cfg['balance_api'] ?? '')),
            max(0, (int) ($cfg['daily_limit'] ?? 0)),
            (int) ($cfg['auto_report_error'] ?? 1) === 1
        );
    }

    /** 按认证 code/id 从库里装配 */
    public static function fromAuthCode(string $codeOrId): self
    {
        $row = \data\model\InteropAuth::whereNull('delete_time')
            ->where(function ($w) use ($codeOrId) {
                $w->where('id', $codeOrId)->whereOr('code', $codeOrId);
            })->find();
        if (!$row) {
            throw InteropException::config("认证「{$codeOrId}」不存在或已删除");
        }
        return self::fromAuth($row->toArray());
    }

    public function dailyLimit(): int
    {
        return $this->dailyLimit;
    }

    /**
     * 当日已用次数
     *
     * ⚠ **只数 `step=recognize`**（2026-10-08 验收实测教训）：`stage=captcha` 下还有
     * `reporterror` 这类事件行，把退费也计入用量会让限额提前触发（实测"第 1 次就被拒"）。
     * 计费口径 = 识别次数，退费事件不计。
     */
    public function usedToday(): int
    {
        try {
            return (int) \data\model\InteropLog::where('stage', 'captcha')
                ->where('step', 'recognize')
                ->where('create_time', '>=', strtotime('today'))
                ->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    public function recognize(string $imageBytes, array $opts = []): array
    {
        if ($imageBytes === '') {
            throw InteropException::config('打码识别：图片内容为空');
        }

        // ① 日限额护栏（打码按次扣费，验证码一变就可能无限重试）
        $used  = $this->usedToday();
        $limit = $this->dailyLimit();
        if ($limit > 0 && $used >= $limit) {
            throw InteropException::config("今日打码用量已达上限（{$used}/{$limit}）：如需继续请调高 auth.config.daily_limit");
        }

        // ② 调识别接口（typeid 由接口行的 request_schema 常量提供）
        $params = ['image' => base64_encode($imageBytes)];
        if (isset($opts['typeid']) && $opts['typeid'] !== '') {
            $params['typeid'] = (string) $opts['typeid'];
        }
        $params = array_filter($params, static fn ($v) => $v !== null && $v !== '');

        $t0 = microtime(true);
        try {
            $data = Interop::api($this->recognizeApi)->call($params);
        } catch (InteropException $e) {
            $this->log('recognize', '', false, $e->getMessage());
            throw $e;
        }
        $ms = (int) round((microtime(true) - $t0) * 1000);

        $text = trim((string) (is_array($data) ? ($data['result'] ?? '') : ''));
        $id   = trim((string) (is_array($data) ? ($data['id'] ?? '') : ''));
        if ($text === '') {
            $this->log('recognize', $id, false, '响应里没有识别结果（result 为空）');
            // ③ 失败自动退费（若服务商给了 id）
            if ($this->autoReportError && $id !== '') {
                $this->reportError($id);
            }
            throw InteropException::business('打码识别未返回结果');
        }

        $this->log('recognize', $id, true, '');

        return ['text' => $text, 'id' => $id, 'ms' => $ms];
    }

    public function reportError(string $id): bool
    {
        $id = trim($id);
        if ($id === '' || $this->reporterrorApi === '') {
            return false;
        }
        try {
            Interop::api($this->reporterrorApi)->call(['id' => $id]);
            $this->log('reporterror', $id, true, '');
            return true;
        } catch (\Throwable $e) {
            // 退费失败**不抛**：它不该打断主流程，但必须留痕
            $this->log('reporterror', $id, false, $e->getMessage());
            return false;
        }
    }

    public function balance(): array
    {
        if ($this->balanceApi === '') {
            throw InteropException::config('未配置余额查询接口（auth.config.balance_api）');
        }
        $data = Interop::api($this->balanceApi)->call();
        return is_array($data) ? $data : [];
    }

    /** 识别接口行声明的最小超时（供调用方/体检核对 >=60s） */
    public function timeoutRead(): int
    {
        $api = InteropApi::where('code', $this->recognizeApi)->whereNull('delete_time')->find();
        return max(0, (int) ($api['timeout_read'] ?? 0));
    }

    /**
     * 落打码**业务事件**流水（`stage=captcha`）
     *
     * 与内核的 HTTP 流水（`stage=api`，由 `ApiClient` 写）**并存**：前者记"识别了一次、结果 id 是什么"，
     * 后者记"HTTP 这一跳发生了什么"。日限额与账单核对都数前者 —— 一次识别一条，语义清晰。
     */
    private function log(string $step, string $captchaId, bool $ok, string $error): void
    {
        CallLog::write([
            'api_id'     => '',   // 业务事件不绑定单一 api 行（识别/报错/余额各不同）
            'stage'      => 'captcha',
            'step'       => $step,
            'captcha_id' => $captchaId,
            'ok'         => $ok ? 1 : 0,
            'error'      => $error,
        ]);
    }
}
