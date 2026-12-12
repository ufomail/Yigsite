<?php
namespace base\interop;

use base\SecretBox;
use base\interop\Api\ApiClient;
use base\interop\Exception\InteropException;
use base\interop\Support\CallLog;
use base\interop\Vault\Vault;
use data\model\InteropApi;
use data\model\InteropLog;
use data\model\InteropAuth;
use data\model\InteropConnection;
use data\model\InteropCredential;
use data\model\InteropGroup;
use data\model\InteropMapping;
use data\model\InteropSigner;
use data\model\InteropState;

/**
 * 对接中心门面（2026-10-08，Interop P0）
 *
 * **对外唯一入口**：调用方（动作产物 / CLI / 业务代码 / api 应用 / 采集模块）
 * 只依赖本类，不直接触碰内核里的 Driver / Vault / Mapper 等部件 —— 这样内核换实现
 * （如 P1 加状态型认证、P5 换并发传输）不会外溢到调用点。
 *
 * ## 用法
 *
 * ```php
 * // 调一条已登记的接口（按 code）
 * $data = \base\interop\Interop::api('kingdee_customer_list')->call(['page' => 1]);
 *
 * // 体检（CLI `php gtsys interop doctor` 同一份实现）
 * $report = \base\interop\Interop::doctor();
 * ```
 *
 * ## 交付红线
 *
 * 本类与整个 `base\interop\` 都在 `extend/`（交付物），**不得引用 `app\*`**（R5）。
 */
final class Interop
{
    /** 版本标识（落日志/体检报告，便于确认现场跑的是哪一版） */
    public const VERSION = 'p4.0';

    /** 按 code 或 id 取接口客户端 */
    public static function api(string $codeOrId): ApiClient
    {
        return ApiClient::for($codeOrId);
    }

    /**
     * 凭据的**掩码视图**（界面/CLI 只允许拿到这个）
     *
     * @return array{code:string,name:string,keys:array,values:array<string,string>}
     */
    public static function credentialMask(string $codeOrId): array
    {
        $row = InteropCredential::where('id', $codeOrId)->whereNull('delete_time')->find()
            ?: InteropCredential::where('code', $codeOrId)->whereNull('delete_time')->find();
        if (!$row) {
            return ['code' => '', 'name' => '', 'keys' => [], 'values' => []];
        }
        $loaded = Vault::load((string) $row['code']);

        return [
            'code'   => (string) $row['code'],
            'name'   => (string) $row['name'],
            'keys'   => $loaded['keys'],
            'values' => Vault::mask($loaded['keys'], $loaded['values']),
        ];
    }

    /** 清理过期流水（分级保留，见 CallLog） */
    public static function purgeLog(): int
    {
        return CallLog::purge();
    }

    /**
     * 体检：配置完整性 / 引用完整性 / 凭据可解密
     *
     * 设计意图（D10/D12 的配套）：本体系"一切皆配置"，配置错了只会在调用时炸；
     * 体检把这些错误**提前到不调用的时候**暴露出来，CLI 与界面共用这一份实现。
     *
     * @return array{ok:bool,version:string,checks:array<int,array{name:string,ok:bool,detail:string}>}
     */
    /**
     * 重放一次**接口**调用（P4）
     *
     * ## 重放的到底是什么（必须说清楚，否则会误以为"能复现当时那一发"）
     *
     * 流水按纪律**不落 payload**（{@see CallLog}：只记阶段/方法/脱敏 URL/状态码/耗时/成败），
     * 因此引擎**无法**复现当时的请求体 —— 那等于把凭据与业务数据落库，安全上不可接受。
     * 于是重放的语义是**同一个接口**：
     *   · 流水关联了接口（`api_id`）→ 用该接口定义重发，业务参数由调用方补 `$params`；
     *   · 关联的是采集流程 → **本方法拒绝**，改走 `\base\collect\Collect::replay()`
     *     （内核不得依赖采集模块，依赖方向是单向的）；
     *   · 都没有（如打码业务事件行）→ **明确拒绝**，不拼凑一个"看起来像"的请求。
     *
     * 重放会产生**新流水**（旧流水保持不动：它是历史事实，不该被覆盖）。
     *
     * @param array $params 业务参数（仅 api 重放用；不传则用接口默认）
     * @return array{kind:string,target:string,source_log:string,data:mixed}
     * @throws InteropException 流水不存在 / 接口已删 / 该流水不可由内核重放
     */
    public static function replay(string $logId, array $params = []): array
    {
        $log = InteropLog::where('id', $logId)->find();
        if (!$log) {
            throw InteropException::config("流水「{$logId}」不存在");
        }
        $row = $log->toArray();

        $flowId = trim((string) ($row['flow_id'] ?? ''));
        if ($flowId !== '') {
            throw InteropException::config(
                '该流水属于采集流程，请用 `php gtsys collect replay ' . $logId . '` 重放（内核不依赖采集模块）'
            );
        }

        $apiId = trim((string) ($row['api_id'] ?? ''));
        if ($apiId === '') {
            throw InteropException::config('该流水没有关联接口（如打码业务事件行），无法重放');
        }
        $api = InteropApi::where('id', $apiId)->whereNull('delete_time')->find();
        if (!$api) {
            throw InteropException::config('该流水关联的接口已删除或已停用，无法重放');
        }

        $data = self::api((string) $api['code'])->withoutCache()->call($params);

        return [
            'kind'        => 'api',
            'target'      => (string) $api['code'],
            'source_log'  => $logId,
            'data'        => $data,
        ];
    }

    /**
     * 清掉某个接口某组入参的结果缓存（2026-10-29）
     *
     * 场景：对方数据改了、而我们这边缓存还没过期（`cache_ttl` 没到）—— 运维需要"立刻重取"。
     * 只删**这一条请求**的键（键算法见 {@see \base\interop\Support\ResponseCache::key}）；
     * 想清全部就走 `php think cache:clear` 或换 `cache_ttl`。
     *
     * @param string $codeOrId 接口 code 或 id
     * @param array  $params   与当初调用相同的入参（`cache_vary` 只要覆盖它声明的那些键）
     * @return bool 是否确实删掉了
     */
    public static function forgetCache(string $codeOrId, array $params = []): bool
    {
        $client = self::api($codeOrId);

        return \base\interop\Support\ResponseCache::forget($client->cacheKey($params));
    }

    /**
     * 统计看板（P4）：成功率 / 耗时 / 用量
     *
     * 全部**现算自 `cd_interop_log`**（不建汇总表）：口径单一，且与"打码限额""账单核对"
     * 用的是同一份数据 —— 不会出现"看板说 98%、账单说 91%"这种对不上的情况。
     *
     * @param array $filter `days`（默认 7）/ `stage` / `connection_id` / `api_id` / `flow_id`
     * @return array{range:array,overall:array,by_stage:array,by_api:array}
     */
    public static function stats(array $filter = []): array
    {
        $days = max(1, (int) ($filter['days'] ?? 7));
        $from = time() - $days * 86400;

        $base = static function () use ($filter, $from) {
            $q = InteropLog::where('create_time', '>=', $from);
            foreach (['stage', 'connection_id', 'api_id', 'flow_id'] as $k) {
                if (trim((string) ($filter[$k] ?? '')) !== '') {
                    $q->where($k, (string) $filter[$k]);
                }
            }
            return $q;
        };

        // ① 总量与成功率
        $total = (int) $base()->count();
        $ok    = (int) $base()->where('ok', 1)->count();
        $fail  = $total - $ok;

        // ② 耗时（avg / max / p95）
        $avgMs = $total > 0 ? (int) round((float) $base()->avg('ms')) : 0;
        $maxMs = $total > 0 ? (int) $base()->max('ms') : 0;
        $p95Ms = 0;
        if ($total > 0) {
            // P95：取升序第 ceil(total*0.95) 条。
            // 只取 `ms` 一列在 PHP 里取分位 —— 不用 `limit($offset,$length)`：
            // TP8 上它的偏移语义与直觉不符（2026-10-08 实测返回了最小值），而统计窗口内
            // 行数有限（保留策略兜着），一列数据的内存开销可以忽略。
            $offset = max(0, (int) ceil($total * 0.95) - 1);
            $allMs  = $base()->order('ms', 'asc')->column('ms');
            $p95Ms  = (int) ($allMs[$offset] ?? 0);
        }

        // ③ 按阶段分组（用量）
        $byStage = [];
        foreach ($base()->field('stage, COUNT(*) AS cnt, SUM(ok) AS ok_cnt, AVG(ms) AS avg_ms')
                     ->group('stage')->select()->toArray() as $r) {
            $cnt = (int) $r['cnt'];
            $byStage[(string) $r['stage']] = [
                'count'        => $cnt,
                'ok'           => (int) $r['ok_cnt'],
                'success_rate' => $cnt > 0 ? round((int) $r['ok_cnt'] / $cnt * 100, 2) : 0.0,
                'avg_ms'       => (int) round((float) $r['avg_ms']),
            ];
        }

        // ④ 按接口 TOP（用量）
        $byApi = [];
        foreach ($base()->where('api_id', '<>', '')
                     ->field('api_id, COUNT(*) AS cnt, SUM(ok) AS ok_cnt, AVG(ms) AS avg_ms')
                     ->group('api_id')->order('cnt', 'desc')->limit(20)->select()->toArray() as $r) {
            $code = (string) (InteropApi::where('id', (string) $r['api_id'])->value('code') ?? '');
            $cnt  = (int) $r['cnt'];
            $byApi[] = [
                'api_id'       => (string) $r['api_id'],
                'api_code'     => $code !== '' ? $code : '(已删除)',
                'count'        => $cnt,
                'ok'           => (int) $r['ok_cnt'],
                'success_rate' => $cnt > 0 ? round((int) $r['ok_cnt'] / $cnt * 100, 2) : 0.0,
                'avg_ms'       => (int) round((float) $r['avg_ms']),
            ];
        }

        return [
            'range'   => ['days' => $days, 'from' => $from, 'to' => time()],
            'overall' => [
                'total'        => $total,
                'ok'           => $ok,
                'fail'         => $fail,
                'success_rate' => $total > 0 ? round($ok / $total * 100, 2) : 0.0,
                'avg_ms'       => $avgMs,
                'max_ms'       => $maxMs,
                'p95_ms'       => $p95Ms,
            ],
            'by_stage' => $byStage,
            'by_api'   => $byApi,
        ];
    }

    public static function doctor(): array
    {
        $checks = [];

        // ① 密钥库可用性（凭据加解密的前提）
        $checks[] = [
            'name'   => '密钥库（SecretBox）',
            'ok'     => SecretBox::isEnabled(),
            'detail' => SecretBox::isEnabled()
                ? '主密钥已配置，AES-256-GCM 可用'
                : '未配置 config/my.php 的 secret_box_key（或 password_secrect）—— 凭据将无法加密/解密',
        ];

        // ② 凭据可解密（逐条试解，失败点名到 code）
        $credBad = [];
        $credAll = InteropCredential::whereNull('delete_time')->select()->toArray();
        foreach ($credAll as $row) {
            try {
                Vault::load((string) $row['code']);
            } catch (\Throwable $e) {
                $credBad[] = (string) $row['code'] . '（' . $e->getMessage() . '）';
            }
        }
        $checks[] = [
            'name'   => '凭据可解密（' . count($credAll) . ' 条）',
            'ok'     => $credBad === [],
            'detail' => $credBad === [] ? '全部可解密' : '解密失败：' . implode('；', $credBad),
        ];

        // ③ 引用完整性（逐类检查"引用的行还在不在"）
        $checks[] = self::checkRefs(
            '连接 → 分组',
            InteropConnection::whereNull('delete_time')->select()->toArray(),
            'group_id',
            InteropGroup::class
        );
        $checks[] = self::checkRefs(
            '接口 → 连接',
            InteropApi::whereNull('delete_time')->select()->toArray(),
            'connection_id',
            InteropConnection::class,
            true
        );
        $checks[] = self::checkRefs(
            '接口 → 认证/签名器/映射',
            InteropApi::whereNull('delete_time')->select()->toArray(),
            ['auth_id', 'signer_id', 'mapping_id'],
            [InteropAuth::class, InteropSigner::class, InteropMapping::class]
        );
        $checks[] = self::checkRefs(
            '认证 → 凭据/签名器/打码接口',
            InteropAuth::whereNull('delete_time')->select()->toArray(),
            ['credential_id', 'signer_id', 'captcha_api_id'],
            [InteropCredential::class, InteropSigner::class, InteropApi::class]
        );
        $checks[] = self::checkRefs(
            '状态 → 认证',
            InteropState::whereNull('delete_time')->select()->toArray(),
            'auth_id',
            InteropAuth::class,
            true
        );

        $ok = true;
        foreach ($checks as $c) {
            if (!$c['ok']) {
                $ok = false;
                break;
            }
        }

        return ['ok' => $ok, 'version' => self::VERSION, 'checks' => $checks];
    }

    /**
     * 引用完整性检查
     *
     * @param string       $label    检查项名
     * @param array        $rows     被检查的行
     * @param string|array $columns  引用列（单列或数组）
     * @param string|array $models   目标模型类（与列一一对应；单值则所有列共用）
     * @param bool         $required 该引用是否必填（空值是否算错）
     */
    private static function checkRefs(
        string $label,
        array $rows,
        string|array $columns,
        string|array $models,
        bool $required = false
    ): array {
        $cols = (array) $columns;
        $mods = (array) $models;
        if (count($mods) === 1) {
            $mods = array_fill(0, count($cols), $mods[0]);
        }

        $bad = [];
        foreach ($rows as $row) {
            // 行标识：各表的主标识列不同 —— `interop_state` **没有 code 列**。
            // 2026-10-08 实测缺陷：迁移写入 2 条状态后 doctor 直接崩在 `{$row['code']}` 上
            // （`Undefined array key "code"`）；而"报告引用问题"正是 doctor 的本职，
            // 绝不能因为少一列就崩 —— 缺一列只是少个标签，不该让整个体检挂掉。
            $rowLabel = (string) ($row['code'] ?? $row['name'] ?? $row['id'] ?? '?');
            foreach ($cols as $i => $col) {
                $val = trim((string) ($row[$col] ?? ''));
                if ($val === '') {
                    if ($required) {
                        $bad[] = "{$rowLabel}.{$col} 为空（必填）";
                    }
                    continue;
                }
                $model = $mods[$i] ?? $mods[0];
                $exists = $model::where('id', $val)->whereNull('delete_time')->find();
                if (!$exists) {
                    $bad[] = "{$rowLabel}.{$col} → {$val} 指向的行不存在或已删除";
                }
            }
        }

        return [
            'name'   => '引用完整性：' . $label . '（' . count($rows) . ' 行）',
            'ok'     => $bad === [],
            'detail' => $bad === [] ? '全部引用有效' : implode('；', array_slice($bad, 0, 10))
                . (count($bad) > 10 ? '（共 ' . count($bad) . ' 处）' : ''),
        ];
    }
}
