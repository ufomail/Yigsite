<?php
namespace base\collect;

use base\interop\Driver\HttpDriver;
use base\interop\Exception\InteropException;
use base\interop\Support\CallLog;
use data\model\CollectFlow;
use GuzzleHttp\Psr7\Request;
use Psr\Http\Client\ClientInterface;

/**
 * 采集流程步骤机（2026-10-08，Interop P2）
 *
 * ```
 * ① 会话准备   站点有认证时，首个请求触发内核策略登录（Cookie/令牌落内核 state 表）
 * ② 列表页     GET steps.list.url（`{page}` 占位）→ 解析成行（钩子优先，否则 Extractor）
 * ③ 翻页       pager.type = page（页码递增）/ next_link（从 HTML 找下一页）/ none（只采一页）
 * ④ 详情（可选）逐行 GET steps.detail.url（`{字段}` 占位）→ 抽取后**合并进该行**
 * ⑤ 去重       dedup_key 字段在**结果内**去重
 * ⑥ 返回       结构化数组 —— **引擎不落库**（D6：要入库由调用方决定）
 * ```
 *
 * ## 三条硬约束
 *
 *   · **不入库**：本类不写任何业务表（判据：跑完 `cd_*` 业务表计数不变）；
 *   · **每步落流水**：`cd_interop_log`（`stage=collect`，含 step 名/页码/状态码/耗时），
 *     出问题时能定位"第几页第几步断的"；
 *   · **限速交给内核**：`connection.rate_limit_ms` 由 `HttpDriver::throttle()` 生效，
 *     本类**不重复实现**（一处实现、一处口径）。
 *
 * ## 钩子调用点（P2 实况，如实标注）
 *
 * 已调用：`parseList` / `nextPage` / `parseDetail`；
 * **未调用**：`beforeLogin` / `afterLogin` —— 登录由内核认证策略执行（`LoginFlow`），
 * 钩子插入登录工序需要与打码（P3）一并设计，避免现在做一个半成品抽象。
 */
final class FlowRunner
{
    /** 翻页类型 */
    public const PAGER_TYPES = ['page', 'next_link', 'none'];

    /** 采集请求的默认 UA（标明来源身份，合规要求之一） */
    public const USER_AGENT = 'gtsys-collect/1.0';

    private SiteDefinition $site;
    private array $flow;
    private ClientInterface $http;
    private SessionManager $session;

    private function __construct(SiteDefinition $site, array $flow, ClientInterface $http, SessionManager $session)
    {
        $this->site    = $site;
        $this->flow    = $flow;
        $this->http    = $http;
        $this->session = $session;
    }

    /**
     * 按流程 code/id 装配（可注入自定义客户端：测试替身）
     *
     * @throws InteropException 流程/站点不存在或停用、引用的连接与认证不可用
     */
    public static function for(string $flowCodeOrId, ?ClientInterface $http = null): self
    {
        $codeOrId = trim($flowCodeOrId);
        $flow = CollectFlow::where('id', $codeOrId)->whereNull('delete_time')->find()
            ?: CollectFlow::where('code', $codeOrId)->whereNull('delete_time')->find();
        if (!$flow) {
            throw InteropException::config("采集流程「{$codeOrId}」不存在或已删除");
        }
        if ((int) ($flow['status'] ?? 1) === 0) {
            throw InteropException::config('采集流程「' . (string) $flow['name'] . '」已停用');
        }
        $flowArr = $flow->toArray();

        $site = SiteDefinition::find((string) $flowArr['site_id']);

        return new self(
            $site,
            $flowArr,
            $http ?? new HttpDriver($site->connection),
            SessionManager::forSite($site)
        );
    }

    public function site(): SiteDefinition
    {
        return $this->site;
    }

    /**
     * 跑一次采集
     *
     * @param array $opts `max_pages`（覆盖站点上限）/ `no_detail`（跳过详情）
     * @return array{site:string,flow:string,pages:int,count:int,rows:array,steps:array,truncated:bool}
     * @throws InteropException 配置错 / 传输错 / HTTP 非 2xx
     */
    public function run(array $opts = []): array
    {
        $steps   = $this->jsonColumn('steps', true);
        $extract = $this->jsonColumn('extract', false);
        $pager   = (array) ($steps['pager'] ?? []);
        $pagerType = strtolower(trim((string) ($pager['type'] ?? 'none')));
        if (!in_array($pagerType, self::PAGER_TYPES, true)) {
            throw InteropException::config('翻页类型不支持：' . $pagerType . '（可用：' . implode(' / ', self::PAGER_TYPES) . '）');
        }

        $maxPages  = max(1, (int) ($opts['max_pages'] ?? $this->site->maxPages()));
        $page      = max(1, (int) ($pager['start'] ?? 1));
        $allRows   = [];
        $trace     = [];
        $pages     = 0;
        $truncated = false;
        $url       = $this->listUrl($steps, $page);

        // ② ③ 列表 + 翻页
        while ($url !== '' && $pages < $maxPages) {
            $pages++;
            [$html, $meta] = $this->fetch($url, 'list', ['page' => $page]);
            $rows          = $this->parseList($html, $url, $page, $extract);
            $trace[]       = $meta + ['rows' => count($rows)];

            foreach ($rows as $r) {
                $allRows[] = $r;
            }

            if ($pagerType === 'none') {
                break;
            }
            if ($rows === [] && (bool) ($pager['stop_on_empty'] ?? true)) {
                break;   // 空页即到底（默认行为，可关）
            }

            if ($pagerType === 'page') {
                $page++;
                $url = $this->listUrl($steps, $page);
            } else {
                $url = $this->nextLink($html, $pager) ?? '';
            }
        }
        if ($url !== '' && $pages >= $maxPages) {
            $truncated = true;   // 达到上限仍有下一页 —— 如实上报，不假装采完
        }

        // ④ 详情
        $detail = (array) ($steps['detail'] ?? []);
        if (!($opts['no_detail'] ?? false) && trim((string) ($detail['url'] ?? '')) !== '') {
            foreach ($allRows as $i => $row) {
                $dUrl = $this->detailUrl($detail, $row);
                if ($dUrl === '') {
                    continue;
                }
                [$dHtml, $dMeta] = $this->fetch($dUrl, 'detail', ['page' => null]);
                $allRows[$i]     = array_merge($row, $this->parseDetail($dHtml, $dUrl, $row, $detail));
                $trace[]         = $dMeta + ['rows' => 1];
            }
        }

        // ⑤ 去重（仅结果内去重，不落库）
        $dedup = trim((string) ($this->flow['dedup_key'] ?? ''));
        if ($dedup !== '') {
            $allRows = $this->dedup($allRows, $dedup);
        }

        return [
            'site'      => $this->site->code(),
            'flow'      => (string) $this->flow['code'],
            'pages'     => $pages,
            'count'     => count($allRows),
            'rows'      => $allRows,
            'steps'     => $trace,
            'truncated' => $truncated,
        ];
    }

    // ────────────────────────── 内部 ──────────────────────────

    /** 取一页并落流水（含会话失效重登，最多重试一次） */
    private function fetch(string $url, string $step, array $extra): array
    {
        $start   = microtime(true);
        $request = $this->session->apply(new Request('GET', $url, ['User-Agent' => self::USER_AGENT]));

        try {
            $response = $this->http->sendRequest($request);
            // 会话失效（302 跳登录页 / 401）→ 重登后重试**一次**
            $retry = $this->session->reloginIfExpired($request, $response);
            if ($retry !== null) {
                $response = $this->http->sendRequest($retry);
            }
        } catch (InteropException $e) {
            $this->log($step, $url, 0, $start, false, $e->getMessage());
            throw $e;
        }

        $code = $response->getStatusCode();
        $ms   = (int) round((microtime(true) - $start) * 1000);
        $ok   = $code >= 200 && $code < 300;
        $this->log($step, $url, $code, $start, $ok, $ok ? '' : "HTTP {$code}");

        if (!$ok) {
            throw InteropException::business("采集请求失败：HTTP {$code}（step={$step}）");
        }

        return [$this->toUtf8((string) $response->getBody()), [
            'step'      => $step,
            'page'      => $extra['page'] ?? null,
            'url'       => $url,
            'http_code' => $code,
            'ms'        => $ms,
            'ok'        => true,
        ]];
    }

    /** 落一条采集流水（stage=collect；不含页面正文与凭据） */
    private function log(string $step, string $url, int $code, float $start, bool $ok, string $error): void
    {
        CallLog::write([
            'connection_id' => (string) ($this->site->connection['id'] ?? ''),
            'site_id'       => $this->site->id(),
            'flow_id'       => (string) ($this->flow['id'] ?? ''),
            'stage'         => 'collect',
            'step'          => $step,
            'method'        => 'GET',
            'url'           => $url,
            'http_code'     => $code,
            'ms'            => (int) round((microtime(true) - $start) * 1000),
            'ok'            => $ok ? 1 : 0,
            'error'         => $error,
        ]);
    }

    /** 列表解析（钩子优先） */
    private function parseList(string $html, string $url, int $page, array $extract): array
    {
        if ($this->site->hook !== null) {
            $rows = $this->site->hook->parseList($html, $this->site->hookCtx() + [
                'flow' => $this->flow, 'url' => $url, 'page' => $page, 'http' => $this->http,
            ]);
            if (is_array($rows) && $rows !== []) {
                return $rows;   // 钩子返回空数组 = 本页无数据，回落默认解析无意义，故只在非空时采用
            }
        }
        return Extractor::rows($html, $extract);
    }

    /** 详情解析（钩子优先） */
    private function parseDetail(string $html, string $url, array $row, array $detail): array
    {
        if ($this->site->hook !== null) {
            $extra = $this->site->hook->parseDetail($html, $this->site->hookCtx() + [
                'flow' => $this->flow, 'url' => $url, 'row' => $row, 'http' => $this->http,
            ]);
            if (is_array($extra) && $extra !== []) {
                return $extra;
            }
        }
        $rules = $detail['extract'] ?? null;
        if (!is_array($rules) || $rules === []) {
            return [];
        }
        $from   = strtolower(trim((string) ($rules['from'] ?? 'xpath')));
        $fields = $rules['fields'] ?? $rules;
        return is_array($fields) ? Extractor::row($html, array_values(array_filter($fields, 'is_array')), $from) : [];
    }

    /** 下一页链接（钩子优先，其次选择器） */
    private function nextLink(string $html, array $pager): ?string
    {
        if ($this->site->hook !== null) {
            $next = $this->site->hook->nextPage($this->site->hookCtx() + [
                'flow' => $this->flow, 'html' => $html, 'page' => 0, 'rows' => [],
            ]);
            if (is_string($next) && trim($next) !== '') {
                return $this->site->absolute($next);
            }
        }
        $sel = trim((string) ($pager['selector'] ?? ''));
        if ($sel === '') {
            throw InteropException::config('pager.type=next_link 时必须配 selector（下一页链接的选择器）');
        }
        $from = strtolower(trim((string) ($pager['from'] ?? 'css')));
        $href = Extractor::pick($html, $from, $sel, 'href');

        return $href === null ? null : $this->site->absolute((string) $href);
    }

    /** 列表页 URL（`{page}` 占位） */
    private function listUrl(array $steps, int $page): string
    {
        $tpl = trim((string) ($steps['list']['url'] ?? ''));
        if ($tpl === '') {
            throw InteropException::config('流程未配置列表页地址（steps.list.url）');
        }
        return str_replace(['{page}'], [(string) $page], $tpl);
    }

    /**
     * 详情页 URL（占位符取自列表行）
     *
     * **两种占位符，编码策略不同**（2026-10-08 单测抓到：把"整段路径"当参数值编码会得到
     * `https://x%2fdetail%3fid%3d1` 这种垃圾 URL）：
     *   · `{field}`  —— **rawurlencode**，用于参数值位置（`?id={order_no}`）；
     *   · `{{field}}` —— **原样**，用于整段路径/URL 位置（`https://site{{detail_url}}`）。
     *
     * 未命中的占位符原样保留（便于排障，不静默清空）。
     */
    private function detailUrl(array $detail, array $row): string
    {
        $tpl = trim((string) ($detail['url'] ?? ''));
        if ($tpl === '') {
            return '';
        }
        $pick = static fn (string $k): ?string => array_key_exists($k, $row) && $row[$k] !== null
            ? (string) $row[$k]
            : null;

        // ① 双花括号：原样替换（整段路径/URL）
        $tpl = (string) preg_replace_callback(
            '/\{\{([A-Za-z0-9_]+)\}\}/',
            static fn (array $m): string => $pick($m[1]) ?? $m[0],
            $tpl
        );

        // ② 单花括号：rawurlencode（参数值位置）
        return (string) preg_replace_callback(
            '/\{([A-Za-z0-9_]+)\}/',
            static function (array $m) use ($pick): string {
                $v = $pick($m[1]);
                return $v !== null ? rawurlencode($v) : $m[0];
            },
            $tpl
        );
    }

    /** 结果内去重（键为空的行一律保留 —— 不因缺键而丢数据） */
    private function dedup(array $rows, string $key): array
    {
        $seen = [];
        $out  = [];
        foreach ($rows as $r) {
            $v = is_array($r) ? trim((string) ($r[$key] ?? '')) : '';
            if ($v === '') {
                $out[] = $r;
                continue;
            }
            if (isset($seen[$v])) {
                continue;
            }
            $seen[$v] = true;
            $out[]    = $r;
        }
        return $out;
    }

    /** GBK 等非 UTF-8 站点转码（Extractor 按 UTF-8 解析） */
    private function toUtf8(string $body): string
    {
        $cs = strtolower($this->site->charset());
        if ($cs === 'utf-8' || $cs === 'utf8') {
            return $body;
        }
        $converted = @mb_convert_encoding($body, 'UTF-8', $cs);

        return is_string($converted) ? $converted : $body;
    }

    /** 解析 JSON 列（strict=true 时非法即抛） */
    private function jsonColumn(string $column, bool $strict): array
    {
        $raw = trim((string) ($this->flow[$column] ?? ''));
        if ($raw === '') {
            if ($strict) {
                throw InteropException::config("流程「{$this->flow['code']}」未配置 {$column}（步骤声明）");
            }
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            if ($strict) {
                throw InteropException::config("流程「{$this->flow['code']}」的 {$column} 不是合法 JSON");
            }
            return [];
        }
        return $decoded;
    }
}
