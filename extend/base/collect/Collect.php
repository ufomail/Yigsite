<?php
namespace base\collect;

use base\interop\Exception\InteropException;
use base\collect\Contract\SiteHookInterface;
use data\model\CollectFlow;
use data\model\CollectSite;
use data\model\InteropAuth;
use data\model\InteropConnection;
use data\model\InteropLog;

/**
 * 采集模块门面（2026-10-08，Interop P2）
 *
 * **对外唯一入口**：CLI、后台按钮、业务代码、队列处理器都只依赖本类；
 * `FlowRunner` / `Extractor` / `SessionManager` 属内部件，换实现不外溢。
 *
 * ## 定位（与内核的关系）
 *
 * · **内核**（`base\interop\`）：连接 / 凭据 / 认证 / 传输 / 治理 / 状态 / 流水 —— 唯一；
 * · **采集模块**（`base\collect\`）：站点 / 流程 / 抽取 / 会话编排 —— **单向依赖内核**，内核不得反向依赖它。
 *
 * ## 结果不入库（D6）
 *
 * `run()` 只**返回**结构化数据；要不要落库、落到哪，由调用方决定
 * （动作产物、业务代码、队列处理器各自按需处理）。
 */
final class Collect
{
    /** 版本标识（落体检报告，便于确认现场跑的是哪一版） */
    public const VERSION = 'p2.0';

    /**
     * 跑一个采集流程
     *
     * @param array $opts `max_pages`（覆盖站点上限）/ `no_detail`（跳过详情页）
     * @return array{site:string,flow:string,pages:int,count:int,rows:array,steps:array,truncated:bool}
     * @throws InteropException 配置错 / 传输错 / HTTP 非 2xx
     */
    public static function run(string $flowCodeOrId, array $opts = []): array
    {
        return FlowRunner::for($flowCodeOrId)->run($opts);
    }

    /**
     * 重放一次采集（P4）：按流水 id 找到流程并**重跑整个流程**
     *
     * 与内核 `Interop::replay()` 同一语义（流水按纪律不落 payload，见 `CallLog`）：
     * 重放的是**同一个流程**，而不是"当时那一页的原始请求"。重跑会产生新流水，旧流水不动。
     *
     * @param array $opts 同 {@see run()}（`max_pages` / `no_detail`）
     * @return array{kind:string,target:string,source_log:string,data:array}
     * @throws InteropException 流水不存在 / 不属于采集流程 / 流程已删除
     */
    public static function replay(string $logId, array $opts = []): array
    {
        $log = InteropLog::where('id', $logId)->find();
        if (!$log) {
            throw InteropException::config("流水「{$logId}」不存在");
        }
        $row    = $log->toArray();
        $flowId = trim((string) ($row['flow_id'] ?? ''));
        if ($flowId === '') {
            throw InteropException::config('该流水不属于采集流程（无 flow_id），无法由采集模块重放');
        }
        $flow = CollectFlow::where('id', $flowId)->whereNull('delete_time')->find();
        if (!$flow) {
            throw InteropException::config('该流水关联的采集流程已删除，无法重放');
        }

        return [
            'kind'       => 'flow',
            'target'     => (string) $flow['code'],
            'source_log' => $logId,
            'data'       => self::run((string) $flow['code'], $opts),
        ];
    }

    /** 站点清单（软删过滤） */
    public static function sites(): array
    {
        return CollectSite::whereNull('delete_time')->order('create_time', 'desc')->select()->toArray();
    }

    /**
     * 流程清单（可按站点过滤）
     *
     * @param string $siteCodeOrId 空 = 全部
     */
    public static function flows(string $siteCodeOrId = ''): array
    {
        $q = CollectFlow::whereNull('delete_time');
        if (trim($siteCodeOrId) !== '') {
            $site = CollectSite::where('id', $siteCodeOrId)->whereNull('delete_time')->find()
                ?: CollectSite::where('code', $siteCodeOrId)->whereNull('delete_time')->find();
            if (!$site) {
                return [];
            }
            $q->where('site_id', (string) $site['id']);
        }
        return $q->order('create_time', 'desc')->select()->toArray();
    }

    /**
     * 体检：引用完整性 / 步骤与抽取规则 JSON / 钩子类可用性
     *
     * 与内核 `Interop::doctor()` 同范式：把"配置错了只会在跑的时候炸"提前到不跑的时候暴露。
     *
     * @return array{ok:bool,version:string,checks:array<int,array{name:string,ok:bool,detail:string}>}
     */
    public static function doctor(): array
    {
        $checks = [];

        // ① 站点 → 内核连接 / 认证
        $bad = [];
        $sites = CollectSite::whereNull('delete_time')->select()->toArray();
        foreach ($sites as $s) {
            $connId = trim((string) ($s['connection_id'] ?? ''));
            if ($connId === '' || !InteropConnection::where('id', $connId)->whereNull('delete_time')->find()) {
                $bad[] = "{$s['code']}.connection_id 指向的连接不存在";
            }
            $authId = trim((string) ($s['auth_id'] ?? ''));
            if ($authId !== '' && !InteropAuth::where('id', $authId)->whereNull('delete_time')->find()) {
                $bad[] = "{$s['code']}.auth_id 指向的认证不存在";
            }
            // 钩子类可用性（fail-closed 前置检查：跑之前就能发现写错类名）
            $hook = trim((string) ($s['hook_class'] ?? ''));
            if ($hook !== '') {
                if (!class_exists($hook)) {
                    $bad[] = "{$s['code']}.hook_class 类不存在：{$hook}";
                } elseif (!(new $hook()) instanceof SiteHookInterface) {
                    $bad[] = "{$s['code']}.hook_class 未实现 SiteHookInterface：{$hook}";
                }
            }
        }
        $checks[] = [
            'name'   => '站点 → 连接/认证/钩子（' . count($sites) . ' 个站点）',
            'ok'     => $bad === [],
            'detail' => $bad === [] ? '全部有效' : implode('；', array_slice($bad, 0, 10)),
        ];

        // ② 流程 → 站点 + JSON 合法性
        $bad2   = [];
        $flows  = CollectFlow::whereNull('delete_time')->select()->toArray();
        foreach ($flows as $f) {
            $siteId = trim((string) ($f['site_id'] ?? ''));
            if ($siteId === '' || !CollectSite::where('id', $siteId)->whereNull('delete_time')->find()) {
                $bad2[] = "{$f['code']}.site_id 指向的站点不存在";
            }
            foreach (['steps', 'extract'] as $col) {
                $raw = trim((string) ($f[$col] ?? ''));
                if ($raw === '') {
                    if ($col === 'steps') {
                        $bad2[] = "{$f['code']}.steps 为空（流程必须有步骤声明）";
                    }
                    continue;
                }
                if (!is_array(json_decode($raw, true))) {
                    $bad2[] = "{$f['code']}.{$col} 不是合法 JSON";
                }
            }
        }
        $checks[] = [
            'name'   => '流程 → 站点 / 步骤与抽取 JSON（' . count($flows) . ' 条流程）',
            'ok'     => $bad2 === [],
            'detail' => $bad2 === [] ? '全部有效' : implode('；', array_slice($bad2, 0, 10)),
        ];

        // ③ 内核可用性（采集依赖内核的连接与认证 —— 缺了采集无从谈起）
        $checks[] = [
            'name'   => '内核依赖（连接 / 认证）',
            'ok'     => InteropConnection::whereNull('delete_time')->count() > 0,
            'detail' => InteropConnection::whereNull('delete_time')->count() > 0
                ? '已登记外部连接'
                : '尚无外部连接：采集站点必须引用一条内核连接（基址/超时/限速/代理都在那里）',
        ];

        $ok = true;
        foreach ($checks as $c) {
            if (!$c['ok']) {
                $ok = false;
                break;
            }
        }

        return ['ok' => $ok, 'version' => self::VERSION, 'checks' => $checks];
    }
}
