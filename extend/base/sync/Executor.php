<?php

namespace base\sync;

use base\interop\Exception\InteropException;
use base\interop\Interop;

/**
 * 同步执行器：把"契约 + 字段映射"跑成"真实的外部调用 + 本地落库 + 台账"
 *
 * ## 三条不可动摇的语义（都是设计稿 §11.8 的修正项）
 *
 * 1. **幂等**：拉取时先按 `(object_id, ext_id)` 查 {@see KeyMap}，命中即 update、未命中才 insert。
 *    重复跑同一批数据 ⇒ 业务表行数与对照表行数都不变。
 * 2. **水位线只在整批落库成功后推进**：任一行失败（严格模式）或整页失败 ⇒ **不推进**，下一轮重拉
 *    （宁重不丢）。推进值取"本轮见过的最大水位线"，同一时间戳的多条记录靠**重叠窗口**兜住。
 * 3. **非幂等动作默认不自动重试**：推送/删除失败时，只有契约 `unsafe_retry=1` 才把错误标记为可重试；
 *    否则一律终态 + 人工重放（避免"外部已写入、本地以为失败又写一次"的重复单据）。
 *
 * ## 厂商差异全部走配置（零适配器）
 *
 * 列表行路径、总数路径、保存后新 ID 路径、删除的入参与请求体模板，全部由契约 `extra_json` 声明：
 * ```json
 * {
 *   "list_path": "data.rows", "total_path": "data.total",
 *   "save_id_path": "data.id",
 *   "delete_params": {"id": "{ext_id}"},
 *   "delete_body": {"data": {"entity_number": "bd_material", "ids": "{ext_id}"}},
 *   "list_params": {"status": "1"}
 * }
 * ```
 * 于是"接一个新的外部系统"= 建契约 + 配映射，**不需要写 PHP 适配器**。
 *
 * @author guangtui
 */
final class Executor
{
    public const ACT_PULL   = 'pull';
    public const ACT_PUSH   = 'push';
    public const ACT_DELETE = 'delete';

    private Contract $c;
    private FieldMap $map;

    public function __construct(Contract $c)
    {
        $this->c   = $c;
        $this->map = new FieldMap($c->fields());
    }

    // ── 拉取（外部 → 本地）────────────────────────────────────────────────────

    /**
     * 按契约拉取并落库
     *
     * @param array $opt job_id/attempt/limit(本轮最多处理多少行，干跑调试用)
     * @return array{ok:bool,pages:int,fetched:int,created:int,updated:int,skipped:int,failed:int,errors:array,watermark:?string}
     */
    public function pull(array $opt = []): array
    {
        if (!$this->c->canPull()) {
            throw SyncException::config('契约「' . $this->c->code() . '」方向不含拉取（direction=' . $this->c->direction() . '）');
        }

        $cfg     = $this->extra();
        $rowsKey = (string) ($cfg['list_path'] ?? 'data.rows');
        $totKey  = (string) ($cfg['total_path'] ?? 'data.total');
        $limit   = max(0, (int) ($opt['limit'] ?? 0));

        $stat = [
            'ok' => true, 'pages' => 0, 'fetched' => 0, 'created' => 0, 'updated' => 0,
            'skipped' => 0, 'failed' => 0, 'errors' => [], 'watermark' => null,
        ];

        $maxWatermark = null;
        $wmField      = $this->c->watermarkField();
        $page         = 1;

        while ($page <= $this->c->maxPages()) {
            $params = array_merge(
                ['page' => $page, 'page_size' => $this->c->pageSize()],
                (array) ($cfg['list_params'] ?? [])
            );

            // 增量模式：把水位线作为查询参数带下去（参数名由契约声明，缺省 modify_time）
            if ($this->c->syncMode() === Contract::MODE_INCR && $wmField !== '' && $this->c->watermarkValue() !== '') {
                $paramName = (string) ($cfg['watermark_param'] ?? 'modify_time');
                $params[$paramName] = $this->c->watermarkValue();
            }

            $resp = $this->invoke($this->c->apiList(), $params, null, self::ACT_PULL, '', '', $opt);
            $stat['pages']++;

            // invoke() 的返回类型就是 array，无需再判 is_array（静态已证明恒真）
            $rows = FieldMap::pick($resp, $rowsKey);
            if (!is_array($rows) || $rows === []) {
                break;   // 没有更多数据（空页即终止，不靠 total 猜）
            }

            foreach ($rows as $extRow) {
                if (!is_array($extRow)) {
                    continue;
                }
                if ($limit > 0 && $stat['fetched'] >= $limit) {
                    break 2;   // 调试用：到量即停，水位线按已处理部分推进
                }
                $stat['fetched']++;

                if ($wmField !== '') {
                    $v = FieldMap::pick($extRow, $wmField);
                    if ($v !== null && (string) $v !== '' && ($maxWatermark === null || (string) $v > $maxWatermark)) {
                        $maxWatermark = (string) $v;   // 外部时间戳是"可比较字符串"（金蝶为 YYYY-MM-DD HH:MM:SS）
                    }
                }

                $one = $this->upsertRow($extRow, $opt);
                $stat[$one['result']]++;
                if (isset($one['error'])) {
                    $stat['errors'][] = $one['error'];
                }
            }

            // 终止条件：总数已知且已取够；或本页不足一页（最后一页）
            $total = FieldMap::pick($resp, $totKey);
            if (is_numeric($total) && $stat['fetched'] >= (int) $total) {
                break;
            }
            if (count($rows) < $this->c->pageSize()) {
                break;
            }
            $page++;
        }

        // ★ 水位线推进时机：只有"零行级错误"才推进（严格模式下有错即整批算失败）
        if ($stat['failed'] > 0 && $this->c->strictMode()) {
            $stat['ok'] = false;
        }
        if ($stat['ok'] && $maxWatermark !== null) {
            $this->c->saveWatermark($maxWatermark);
            $stat['watermark'] = $maxWatermark;
        }

        return $stat;
    }

    /**
     * 单行 upsert（幂等的核心）
     *
     * @return array{result:'created'|'updated'|'skipped'|'failed',error?:string}
     */
    private function upsertRow(array $extRow, array $opt): array
    {
        $startTime = microtime(true);
        // 外部 ID 取 `ext_id_field`（默认 id）——**不是** match_field：
        // 金蝶 number 是业务编码、id 才是接口主键；拿 number 当 id 会被当成"新建"（真机实测）
        $extId = (string) (FieldMap::pick($extRow, $this->c->extIdField()) ?? '');
        if ($extId === '') {
            $extId = (string) FieldMap::pick($extRow, $this->c->matchField());
        }
        if ($extId === '') {
            return $this->rowFail('外部记录缺少幂等主键「' . $this->c->matchField() . '」与接口 ID「' . $this->c->extIdField() . '」', '', $opt, $startTime);
        }

        $mapped = $this->map->extract($extRow);
        if ($mapped['errors'] !== []) {
            return $this->rowFail(implode('；', $mapped['errors']), $extId, $opt, $startTime);
        }
        if ($mapped['missing'] !== []) {
            return $this->rowFail('外部记录缺少必填字段：' . implode('、', $mapped['missing']), $extId, $opt, $startTime);
        }

        $modelClass = self::modelOf($this->c);
        $pkName     = $this->c->localPk();
        $localPk    = KeyMap::localPkOf($this->c->id(), $extId);

        try {
            if ($localPk !== null) {
                // find() 查不到会返回 null，注解必须写成可空，否则下面的判空被当成恒假
                /** @var \think\Model|null $m */
                $m = $modelClass::where($pkName, $localPk)->find();
                if ($m === null) {
                    // 对照表指向的本地行已不存在（被人为删除）→ 退化为新建，并重新绑定
                    $localPk = null;
                } else {
                    if ($this->isSysRow($m)) {
                        return $this->rowSkip('本地记录 is_sys=1，受系统保护不覆盖', $extId, $localPk, $opt, $startTime);
                    }
                    $m->save($mapped['data']);
                    KeyMap::bind($this->c->id(), $extId, $this->c->localTable(), (string) $localPk);
                    // 子表（明细行）：逐行 upsert 或整表替换（失败即视为该行失败，不吞）
                    $subErr = $this->writeSubtables($extRow, (string) $localPk);
                    if ($subErr !== []) {
                        return $this->rowFail('明细写入失败：' . implode('；', $subErr), $extId, $opt, $startTime);
                    }
                    $this->ledger($extId, $localPk, self::ACT_PULL, Ledger::OK, '更新', $startTime, $opt);

                    return ['result' => 'updated'];
                }
            }

            /** @var \think\Model $m */
            $m = new $modelClass();
            $m->save($mapped['data']);
            $localPk = (string) $m->getKey();
            KeyMap::bind($this->c->id(), $extId, $this->c->localTable(), $localPk);
            $subErr = $this->writeSubtables($extRow, $localPk);
            if ($subErr !== []) {
                return $this->rowFail('明细写入失败：' . implode('；', $subErr), $extId, $opt, $startTime);
            }
            $this->ledger($extId, $localPk, self::ACT_PULL, Ledger::OK, '新建', $startTime, $opt);

            return ['result' => 'created'];
        } catch (\Throwable $e) {
            return $this->rowFail('落库失败：' . $e->getMessage(), $extId, $opt, $startTime);
        }
    }

    // ── 推送（本地 → 外部）────────────────────────────────────────────────────
    /**
     * 推送一条本地记录到外部（保存即同步的落点）
     *
     * @return array{ok:bool,ext_id:string,action:string,msg:string,retryable:bool}
     */
    public function push(string $localPk, array $opt = []): array
    {
        if (!$this->c->canPush()) {
            throw SyncException::config('契约「' . $this->c->code() . '」方向不含推送');
        }
        $startTime = microtime(true);
        $cfg       = $this->extra();

        $row = self::findLocal($this->c, $localPk);
        if ($row === null) {
            throw SyncException::data('本地记录不存在：' . $this->c->localTable() . '#' . $localPk);
        }

        $payload = $this->map->compose($row);
        if ($payload['errors'] !== []) {
            throw SyncException::config(implode('；', $payload['errors']));
        }

        // 外部 ID 先取出来：**更新类推送必须带上它**（否则外部会当"新建"再建一条）
        $extId  = $this->extIdOfLocal($localPk);
        $vars   = ['ext_id' => $extId, 'local_pk' => $localPk];
        $body   = $payload['data'];

        // 主子结构：把本地子表组装成外部明细数组（整表替换模式下即便明细为空也要下发空数组）
        $subErrors = $this->composeSubtables($body, $localPk);
        if ($subErrors !== []) {
            throw SyncException::config('明细组装失败：' . implode('；', $subErrors));
        }

        // 厂商差异的落点：契约 extra_json.save_extra 里可写固定字段与占位符
        //（如金蝶物料保存必填 base_unit_id、且建议 ignore_warn=true → {"ignore_warn":true,"id":"{ext_id}"}）
        if (isset($cfg['save_extra'])) {
            $extra = self::interpolate((array) $cfg['save_extra'], $vars);
            // 占位符解析为空 ⇒ 不下发该键（新建时没有 ext_id，硬塞 "id":"" 会被外部当成非法主键）
            foreach ($extra as $k => $v) {
                if ($v === '') {
                    unset($extra[$k]);
                }
            }
            $body = array_merge($body, $extra);
        }

        // ★ read-modify-write（`extra_json.push_base=detail`）：
        //   有的 ERP **更新**已有记录时会校验"整套必填字段"（金蝶物料实测：
        //   "基本单位不允许为空…请填写采购单位/销售单位/计量单位…"），只发差量会被拒。
        //   此时以**详情接口返回的完整对象**为底、用映射结果覆盖 —— 这是 ERP 集成的标准做法。
        if (($cfg['push_base'] ?? '') === 'detail' && $this->c->apiDetail() !== '' && $extId !== '') {
            try {
                $detail = Interop::api($this->c->apiDetail())->call(['id' => $extId]);
                $base   = FieldMap::pick($detail, (string) ($cfg['detail_path'] ?? 'data'));
                if (is_array($base) && $base !== []) {
                    // 只保留"标量字段"作底：详情里的数组/对象（子表、附件）原样回传常被判非法
                    $flat = [];
                    foreach ($base as $k => $v) {
                        if (!is_array($v)) {
                            $flat[$k] = $v;
                        }
                    }
                    // 契约可排除若干基线字段（`detail_drop`）：详情里合法、但**保存接口拒收**的字段
                    //（真机实测：金蝶客户 `bank_account` 回传报"输入长度超出限定范围[0,80]"）
                    foreach ((array) ($cfg['detail_drop'] ?? []) as $drop) {
                        unset($flat[(string) $drop]);
                    }
                    $body = array_merge($flat, $body);
                }
            } catch (\Throwable $e) {
                // 取详情失败不阻断推送：退回"只发差量"，由外部决定收不收
                \think\facade\Log::warning('[sync] 取详情作推送底稿失败：' . $e->getMessage());
            }
        }

        $params = (array) ($cfg['save_params'] ?? []);
        try {
            $resp = $this->invokeWrite(
                $this->c->apiSave(),
                array_merge($params, $body),
                (string) ($cfg['save_body_mode'] ?? 'params'),
                self::ACT_PUSH,
                $localPk,
                $extId,
                $opt
            );
        } catch (InteropException $e) {
            $this->ledger($extId, $localPk, self::ACT_PUSH, Ledger::FAIL, $e->getMessage(), $startTime, $opt);

            return [
                'ok'        => false,
                'ext_id'    => $extId,
                'action'    => self::ACT_PUSH,
                'msg'       => $e->getMessage(),
                'retryable' => $e->retryable() && $this->c->unsafeRetry(),   // ★ 非幂等动作默认不重试
            ];
        }

        // 外部返回的新 ID：路径由契约声明（金蝶保存返回 `data.ids.0`（批量）或 `data.id`）
        $newId = self::pickFirst($resp, (array) ($cfg['save_id_paths'] ?? [$cfg['save_id_path'] ?? 'data.id']));
        if (($newId === null || (string) $newId === '') && $extId === '') {
            // 没有 ext_id 就无法建立对照：明确报出来，避免"推了但下次又新建一条"
            $this->ledger($extId, $localPk, self::ACT_PUSH, Ledger::FAIL, '保存成功但未取到外部 ID', $startTime, $opt);

            return [
                'ok'        => false,
                'ext_id'    => '',
                'action'    => self::ACT_PUSH,
                'msg'       => '保存成功但未取到外部 ID（检查契约 extra_json.save_id_path）',
                'retryable' => false,
            ];
        }

        $finalId = (string) ($newId ?? $extId);
        KeyMap::bind($this->c->id(), $finalId, $this->c->localTable(), $localPk, Ledger::digest($body));
        $this->ledger($finalId, $localPk, self::ACT_PUSH, Ledger::OK, $extId === '' ? '新建' : '更新', $startTime, $opt);

        return ['ok' => true, 'ext_id' => $finalId, 'action' => self::ACT_PUSH, 'msg' => '推送成功', 'retryable' => false];
    }

    // ── 删除（本地 → 外部）────────────────────────────────────────────────────

    /**
     * 删除外部对应记录（**删后回查复核**：删完再查一次，遏制"接口回成功但没删掉"的静默失败）
     *
     * @return array{ok:bool,ext_id:string,msg:string,retryable:bool}
     */
    public function delete(string $localPk, array $opt = []): array
    {
        if (!$this->c->canPush()) {
            throw SyncException::config('契约「' . $this->c->code() . '」方向不含推送（删除属推送方向）');
        }
        $startTime = microtime(true);
        $cfg       = $this->extra();

        $extId = $this->extIdOfLocal($localPk);
        if ($extId === '') {
            $this->ledger('', $localPk, self::ACT_DELETE, Ledger::SKIP, '本地记录没有外部对照，无需删除', $startTime, $opt);

            return ['ok' => true, 'ext_id' => '', 'msg' => '无外部对照，跳过删除', 'retryable' => false];
        }
        if ($this->c->apiDelete() === '') {
            throw SyncException::config('契约「' . $this->c->code() . '」未配置删除接口 api_delete');
        }

        $vars   = ['ext_id' => $extId, 'local_pk' => $localPk];
        $params = self::interpolate((array) ($cfg['delete_params'] ?? []), $vars);
        $fields = isset($cfg['delete_body'])
            ? array_merge($params, self::interpolate((array) $cfg['delete_body'], $vars))
            : $params;

        try {
            $this->invokeWrite(
                $this->c->apiDelete(),
                $fields,
                (string) ($cfg['delete_body_mode'] ?? 'params'),
                self::ACT_DELETE,
                $localPk,
                $extId,
                $opt
            );
        } catch (InteropException $e) {
            $this->ledger($extId, $localPk, self::ACT_DELETE, Ledger::FAIL, $e->getMessage(), $startTime, $opt);

            return [
                'ok'        => false,
                'ext_id'    => $extId,
                'msg'       => $e->getMessage(),
                'retryable' => $e->retryable() && $this->c->unsafeRetry(),
            ];
        }

        // 删后回查：查得到 ⇒ 视为"没删干净"，记台账但**不重试**（由人工判断，避免误删别的记录）
        $verified = $this->verifyDeleted($extId);
        if ($verified === false) {
            $this->ledger($extId, $localPk, self::ACT_DELETE, Ledger::FAIL, '删除后回查仍能查到该记录', $startTime, $opt);

            return ['ok' => false, 'ext_id' => $extId, 'msg' => '删除后回查仍存在（可能只是被停用）', 'retryable' => false];
        }

        KeyMap::unbind($this->c->id(), $extId);
        $this->ledger($extId, $localPk, self::ACT_DELETE, Ledger::OK, '删除成功', $startTime, $opt);

        return ['ok' => true, 'ext_id' => $extId, 'msg' => '删除成功', 'retryable' => false];
    }

    /** 删除后回查：查不到 ⇒ true；查得到 ⇒ false；没配详情接口 ⇒ null（不判定） */
    private function verifyDeleted(string $extId): ?bool
    {
        if ($this->c->apiDetail() === '') {
            return null;
        }
        try {
            $resp = Interop::api($this->c->apiDetail())->call(['id' => $extId]);
        } catch (InteropException $e) {
            // 业务错（如"未找到对应数据"）正是我们想要的证据 → 视为已删除
            return $e->kind() === InteropException::KIND_BUSINESS ? true : null;
        }

        // call() 返回 array：空数组即视为"详情查不到"（原先的 !is_array 分支恒不成立）
        return $resp === [];
    }

    // ── 公共小工具 ────────────────────────────────────────────────────────────

    /** 调一次接口（统一计时 + 台账由调用方写，避免"成功也写两条"） */
    private function invoke(string $apiCode, array $params, ?array $body, string $action, string $localPk, string $extId, array $opt): array
    {
        if ($apiCode === '') {
            throw SyncException::config('契约「' . $this->c->code() . '」缺少 ' . $action . ' 对应的接口 code');
        }

        return Interop::api($apiCode)->call($params, $body);
    }

    /**
     * 把"要写入外部的字段"变成一次真实调用
     *
     * ⚠ **请求体形态是内核的坑，必须按 `body_type` 走**（2026-10-10 真机踩）：
     *   内核 `ApiClient::call($params, $body)` 的**第二个参数只在 `body_type=raw` 时生效**
     *   （见 `Api\RequestBuilder` 的入参说明）；`body_type=json` 的接口是由**入参**按声明装进请求体的。
     *   早先把字段塞进第二个参数 ⇒ 发出去的是**空体** ⇒ 金蝶回"基本单位不允许为空 / 客户名称必填"，
     *   看起来像"字段没映射对"，实则是体根本没带上。
     *   故默认把字段当 `$params` 传；确需原始体（`body_type=raw`）时用契约 `extra_json.*_body_mode=raw` 切回。
     */
    private function invokeWrite(string $apiCode, array $fields, string $bodyMode, string $action, string $localPk, string $extId, array $opt): array
    {
        if ($apiCode === '') {
            throw SyncException::config('契约「' . $this->c->code() . '」缺少 ' . $action . ' 对应的接口 code');
        }

        $client = Interop::api($apiCode);

        return $bodyMode === 'raw'
            ? $client->call([], $fields)      // body_type=raw：走原始请求体
            : $client->call($fields, null);   // body_type=json/form：字段即入参（内核按声明装体）
    }

    /** 本地记录 → 外部 ID（反查对照表） */
    private function extIdOfLocal(string $localPk): string
    {
        $row = \data\model\SyncMap::where('object_id', $this->c->id())
            ->where('local_pk', $localPk)
            ->order('id desc')
            ->find();

        return $row === null ? '' : (string) $row['ext_id'];
    }

    /** 契约 extra_json（厂商差异的承载处） */
    private function extra(): array
    {
        $raw = trim((string) ($this->c->row()['extra_json'] ?? ''));
        if ($raw === '') {
            return [];
        }
        $json = json_decode($raw, true);

        return is_array($json) ? $json : [];
    }

    /** 本地模型类名（契约声明优先；缺省按表名推导数据层模型） */
    public static function modelOf(Contract $c): string
    {
        $model = $c->localModel();
        if ($model === '') {
            throw SyncException::config('契约「' . $c->code() . '」未声明 local_model');
        }
        if (!class_exists($model)) {
            throw SyncException::config("本地模型类不存在：{$model}（检查契约 local_model）");
        }

        return $model;
    }

    /** 读一条本地业务行（数组） */
    public static function findLocal(Contract $c, string $localPk): ?array
    {
        $modelClass = self::modelOf($c);
        $m          = $modelClass::where($c->localPk(), $localPk)->find();

        return $m === null ? null : $m->toArray();
    }

    /** 模板占位替换：`{"ids":["{ext_id}"]}` + `['ext_id'=>'123']` → `{"ids":["123"]}`（递归）
     *
     *  ⚠ 只对**字符串**做替换：布尔/数字/空值原样保留 —— 否则 `ignore_warn: true` 会被写成 `"1"`，
     *  很多外部接口会因此判类型错误（金蝶的 ignore_warn 就要真正的布尔）。
     */
    public static function interpolate(array $tpl, array $vars): array
    {
        $out = [];
        foreach ($tpl as $k => $v) {
            if (is_array($v)) {
                $out[$k] = self::interpolate($v, $vars);
                continue;
            }
            if (!is_string($v)) {
                $out[$k] = $v;   // bool / int / float / null 原样
                continue;
            }
            $s = $v;
            foreach ($vars as $name => $val) {
                $s = str_replace('{' . $name . '}', (string) $val, $s);
            }
            $out[$k] = $s;
        }

        return $out;
    }

    /** 按候选路径列表取第一个非空值（外部响应形态不一：`data.ids.0` / `data.id` / `data.rows.0.id`） */
    public static function pickFirst(array $row, array $paths)
    {
        foreach ($paths as $p) {
            $v = FieldMap::pick($row, (string) $p);
            if ($v !== null && $v !== '' && !is_array($v)) {
                return $v;
            }
            if (is_array($v) && isset($v[0]) && !is_array($v[0])) {
                return $v[0];   // 形如 data.ids = ["123"] 的情形
            }
        }

        return null;
    }

    // ── 子表（明细行）──────────────────────────────────────────────────────────

    /**
     * 拉取方向：把外部明细数组写进本地子表
     *
     * 语义（对齐金蝶 `IsDeleteEntry` 三分支 / NetSuite keyed·non-keyed，§11.8 修正 3）：
     *   · `subtable_mode=1`（逐行 upsert）：按 `sub_fk + line_key` 定位子行 → 命中则更新、未命中则插入；
     *     外部未出现的旧子行**保留**（不擅自删，避免"接口只回部分明细"时误删本地数据）；
     *   · `subtable_mode=2`（整表替换）：先软删该父行下全部子行，再整批插入（**没有稳定行键时用这个**）。
     * 外部**完全没给**该明细路径 ⇒ 本地明细一律不动（宁可不删）。
     *
     * @return string[] 行级错误（非空 ⇒ 该父行判失败，由调用方处置）
     */
    private function writeSubtables(array $extRow, string $parentPk): array
    {
        $errors = [];

        foreach ($this->map->groups() as $g) {
            $extPath = trim((string) ($g['ext_field'] ?? ''));
            $items   = FieldMap::pick($extRow, $extPath);
            if ($items === null || $items === '') {
                continue;   // 外部没给明细 → 不动本地明细
            }
            if (!is_array($items)) {
                $errors[] = "子表「" . FieldMap::groupTable($g) . "」的外部路径 {$extPath} 不是数组";

                continue;
            }

            $childTable = FieldMap::groupTable($g);
            $fk         = FieldMap::groupFk($g);
            $lineKey    = FieldMap::groupLineKey($g);
            $replace    = FieldMap::isReplaceMode($g);

            try {
                $childModel = self::modelOfTable($childTable);
            } catch (SyncException $e) {
                $errors[] = $e->getMessage();

                continue;
            }

            if ($replace) {
                // 整表替换：**先软删旧子行再插入**，两步必须在同一事务里 ——
                // 否则中途失败会让该父行"明细被清空且没补回来"（比不做替换更糟）
                \think\facade\Db::startTrans();

                try {
                    // ⚠ 必须**逐行用实例 delete()**：软删模型上 `Model::where(...)->delete()`
                    //   **静默返回 0、什么都不删**（2026-10-10 实测；同类静默失效见易错点知识库 §63）。
                    //   软删旧子行（保留审计痕迹；软删行不挡新插入，因为唯一索引带 delete_time）。
                    foreach ($childModel::where($fk, $parentPk)->select() as $oldRow) {
                        $oldRow->delete();
                    }
                } catch (\Throwable $e) {
                    \think\facade\Db::rollback();
                    $errors[] = "子表「{$childTable}」替换前清理失败：" . $e->getMessage();

                    continue;
                }
            }

            $rowErrors = [];
            foreach ($items as $elem) {
                if (!is_array($elem)) {
                    continue;
                }
                $mapped = $this->map->extractChild($elem, $childTable);
                if ($mapped['errors'] !== []) {
                    $rowErrors[] = implode('；', $mapped['errors']);

                    continue;
                }
                $data       = $mapped['data'];
                $data[$fk]  = $parentPk;

                if (!$replace && $lineKey !== '' && !empty($data[$lineKey])) {
                    $exists = $childModel::where($fk, $parentPk)->where($lineKey, $data[$lineKey])->find();
                    if ($exists !== null) {
                        $exists->save($data);

                        continue;
                    }
                }

                try {
                    (new $childModel())->save($data);
                } catch (\Throwable $e) {
                    $rowErrors[] = '子表「' . $childTable . '」写入失败：' . $e->getMessage();
                }
            }

            if ($replace) {
                // 有任何一条明细写失败 ⇒ 整组回滚（父行的明细保持替换前状态），并把错误往上抛
                if ($rowErrors !== []) {
                    \think\facade\Db::rollback();
                    $errors = array_merge($errors, $rowErrors);

                    continue;
                }
                \think\facade\Db::commit();
            }

            $errors = array_merge($errors, $rowErrors);
        }

        return $errors;
    }

    /**
     * 推送方向：把本地子表组装成外部的明细数组（写进 `body[组行.ext_field]`）
     *
     * @param array $body    已组装好的父行载荷（引用修改）
     * @return string[] 错误
     */
    private function composeSubtables(array &$body, string $parentPk): array
    {
        $errors = [];

        foreach ($this->map->groups() as $g) {
            $childTable = FieldMap::groupTable($g);
            $fk         = FieldMap::groupFk($g);
            $replace    = FieldMap::isReplaceMode($g);

            try {
                $childModel = self::modelOfTable($childTable);
            } catch (SyncException $e) {
                $errors[] = $e->getMessage();

                continue;
            }

            $list = [];
            foreach ($childModel::where($fk, $parentPk)->order('sortid asc,id asc')->select()->toArray() as $childRow) {
                $item = $this->map->composeChild($childRow, $childTable);
                if ($item['errors'] !== []) {
                    $errors[] = implode('；', $item['errors']);

                    continue;
                }
                $list[] = $item['data'];
            }

            // 有明细、或声明了整表替换（此时"空明细"本身就是要下发的事实）→ 才写进载荷
            if ($list !== [] || $replace) {
                FieldMap::put($body, (string) $g['ext_field'], $list);
            }
        }

        return $errors;
    }

    /** 子表逻辑表名 → 数据层模型类（约定 `data\model\<大驼峰>`；与生成器同名规则一致） */
    public static function modelOfTable(string $logicalTable): string
    {
        $name  = str_replace(' ', '', ucwords(str_replace('_', ' ', strtolower(trim($logicalTable)))));
        $class = 'data\\model\\' . $name;
        if (!class_exists($class)) {
            throw SyncException::config("子表模型类不存在：{$class}（子表逻辑名 {$logicalTable} 对应不上生成的数据层模型）");
        }

        return $class;
    }

    private function isSysRow(\think\Model $m): bool
    {
        $data = $m->getData();
        if (!array_key_exists('is_sys', $data)) {
            return false;
        }

        return (int) $data['is_sys'] === 1;
    }

    private function rowFail(string $msg, string $extId, array $opt, float $start): array
    {
        $this->ledger($extId, '', self::ACT_PULL, Ledger::FAIL, $msg, $start, $opt);

        return ['result' => 'failed', 'error' => $msg];
    }

    private function rowSkip(string $msg, string $extId, string $localPk, array $opt, float $start): array
    {
        $this->ledger($extId, $localPk, self::ACT_PULL, Ledger::SKIP, $msg, $start, $opt);

        return ['result' => 'skipped'];
    }

    private function ledger(string $extId, string $localPk, string $action, int $result, string $hint, float $start, array $opt): void
    {
        Ledger::write([
            'object_id' => $this->c->id(),
            'direction' => $action === self::ACT_PULL ? Contract::DIR_PULL : Contract::DIR_PUSH,
            'action'    => $action,
            'job_id'    => (string) ($opt['job_id'] ?? ''),
            'local_pk'  => (string) $localPk,
            'ext_id'    => $extId,
            'result'    => $result,
            'hint'      => $hint,
            'ms'        => (int) round((microtime(true) - $start) * 1000),
            'attempt'   => (int) ($opt['attempt'] ?? 1),
        ]);
    }
}
