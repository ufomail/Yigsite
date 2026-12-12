<?php

namespace base\interop;

use base\interop\Api\ApiDefinition;
use base\interop\Exception\InteropException;
use base\interop\Support\Registry;
use base\interop\Vault\Vault;
use data\model\Application;
use data\model\InteropApi;
use data\model\InteropAuth;
use data\model\InteropCredential;
use data\model\InteropLog;
use data\model\InteropMapping;
use data\model\Menu;

/**
 * 对接中心 · 接入工作台服务（2026-10-10）
 * ============================================================================
 *
 * 定位：把"**接一个新系统**"与"**调通一个接口**"这两件事收在一屏里完成 —— 界面层
 * （`app/sys/controller/Interop/Workbench.php` + `public/admin/js/gtsys-interop-workbench.js`）
 * 只负责渲染与交互，**全部业务判断都在这里**，因此可以被单测直接覆盖。
 *
 * ## 与 CLI 的关系（重要）
 *
 * 元数据的**唯一事实源是 `Registry`**（模型类 / 中文名 / 必填列 / 写入白名单）——
 * CLI `php gtsys interop …` 与本服务共用同一份，**不做第二套校验**，避免"界面能存、CLI 拦着"的漂移。
 *
 * ## 三条安全纪律
 *
 * 1. **凭据明文只进不出**：`keys` + `values` 一起进来，落库前经 `Vault::pack()` 加密，
 *    出参只回 `keys` 与 `hint`（掩码）——`values_enc` 永不外泄；
 * 2. **疑似机密的配置值一律打码**：`auth.config` / `mapping.*_rules` 里键名含
 *    `password|secret|token|key|signature` 的，出参替换为掩码（防"顺手截图泄密"）；
 * 3. **真发请求要过门控**：`send()` / `replay()` 复用调试开关
 *    （`ApiDebugService::isEnabled()`：`app_debug` 或 `api_debug_enable`），
 *    且**非幂等接口必须显式 confirm**（`ApiDefinition::idempotent()` 为假时）——避免误点造成外部系统脏数据。
 *
 * @author guangtui
 */
final class Workbench
{
    /** 列表默认每页条数（346 个接口的库，一屏拉全不现实） */
    public const PAGE_SIZE = 20;
    public const PAGE_SIZE_MAX = 200;

    /** 响应原文回显上限（防止一个超大响应把页面/日志撑爆） */
    public const RAW_LIMIT = 20000;

    /** 疑似机密的键名特征（打码用） */
    private const SECRET_KEY_HINT = '/password|passwd|secret|token|api_?key|app_?key|access_?key|private|signature|sign/i';

    // ── 开关与总览 ────────────────────────────────────────────────────────────

    /** 调试开关状态（关=只读可看、发送被拒） */
    public static function enabled(): bool
    {
        return \base\ApiDebugService::isEnabled();
    }

    public static function assertEnabled(): void
    {
        if (!self::enabled()) {
            throw InteropException::config(
                '调试开关未打开：发送/重放已禁用（置 app_debug=true 或 api_debug_enable=1 后重试）'
            );
        }
    }

    /**
     * 首屏总览：各资源计数 + 体检摘要 + 开关状态
     *
     * @return array{enabled:bool,counts:array,doctor:array,entities:array}
     */
    public static function overview(): array
    {
        $counts = [];
        foreach (array_keys(Registry::RES) as $entity) {
            $model = Registry::model($entity);
            $counts[$entity] = (int) $model::whereNull('delete_time')->count();
        }

        return [
            'enabled'  => self::enabled(),
            'counts'   => $counts,
            'doctor'   => self::doctor(),
            'entities' => Registry::manifest(),
        ];
    }

    // ── 读 ────────────────────────────────────────────────────────────────────

    /**
     * 列表（关键字 + 状态 + 归属筛选 + 分页）
     *
     * @param array $opt keyword / status / connection_id / page / size / order
     * @return array{total:int,page:int,size:int,rows:array}
     */
    public static function listEntity(string $entity, array $opt = []): array
    {
        $model = Registry::model($entity);
        $query = $model::whereNull('delete_time');

        $keyword = trim((string) ($opt['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->where(static function ($q) use ($keyword): void {
                $q->whereLike('code', '%' . $keyword . '%')->whereOr('name', 'like', '%' . $keyword . '%');
            });
        }
        if (isset($opt['status']) && $opt['status'] !== '' && $opt['status'] !== null) {
            $query->where('status', (int) $opt['status']);
        }
        foreach (['connection_id', 'auth_id', 'signer_id', 'group_id'] as $fk) {
            if (!empty($opt[$fk]) && in_array($fk, Registry::writable($entity), true)) {
                $query->where($fk, (string) $opt[$fk]);
            }
        }

        $size = (int) ($opt['size'] ?? self::PAGE_SIZE);
        $size = max(1, min($size, self::PAGE_SIZE_MAX));
        $page = max(1, (int) ($opt['page'] ?? 1));

        $total = (int) (clone $query)->count();
        $rows  = $query->order('update_time desc, id asc')
            ->limit(($page - 1) * $size, $size)
            ->select()
            ->toArray();

        $rows = array_map(static fn(array $r): array => self::sanitizeRow($entity, $r), $rows);

        // 接口清单带上"最近一次调用"（✓/✗ + 耗时 + 时间）：一眼看出哪些接口是坏的/没调过，
        // 省得逐个点开试。两次查询搞定（先按 api_id 取最新日志 id，再取这些行），不做 N+1。
        if ($entity === 'api' && $rows !== []) {
            $last = self::lastCalls(array_column($rows, 'id'));
            foreach ($rows as &$row) {
                $row['last'] = $last[(string) $row['id']] ?? null;
            }
            unset($row);
        }

        return [
            'total' => $total,
            'page'  => $page,
            'size'  => $size,
            'rows'  => $rows,
        ];
    }

    /**
     * 批量取"每个接口最近一次调用"（`cd_interop_log`）
     *
     * @param string[] $apiIds
     * @return array<string, array{ok:int,http_code:int,ms:int,at:int,stage:string,error:string}>
     */
    private static function lastCalls(array $apiIds): array
    {
        $ids = array_values(array_filter(array_map('strval', $apiIds)));
        if ($ids === []) {
            return [];
        }

        // ULID 主键天然按时间递增 → 每个 api 取 max(id) 即最近一次
        $latest = InteropLog::whereNull('delete_time')
            ->whereIn('api_id', $ids)
            ->field('MAX(id) AS last_id')
            ->group('api_id')
            ->select()
            ->toArray();
        $logIds = array_values(array_filter(array_column($latest, 'last_id')));
        if ($logIds === []) {
            return [];
        }

        $out = [];
        foreach (InteropLog::whereIn('id', $logIds)
            ->field('id,api_id,ok,http_code,ms,stage,error,create_time')
            ->select()->toArray() as $r) {
            // ⚠ `create_time` 经模型读出是 **datetime 字符串**（不是 int）——直接 `(int)` 会得到年份、
            //   显示成 `01-01 08:33`（本会话第 2 次踩，见易错点知识库同类）。两种形态都兼容。
            $ts = is_numeric($r['create_time'])
                ? (int) $r['create_time']
                : (int) (strtotime((string) $r['create_time']) ?: 0);
            $out[(string) $r['api_id']] = [
                'ok'        => (int) $r['ok'],
                'http_code' => (int) $r['http_code'],
                'ms'        => (int) $r['ms'],
                'at'        => $ts,
                'at_text'   => $ts > 0 ? date('m-d H:i', $ts) : '',
                'stage'     => (string) $r['stage'],
                'error'     => self::maskText((string) $r['error']),
            ];
        }

        return $out;
    }

    /** 单条（id 或 code 都能定位；出参已打码） */
    public static function findEntity(string $entity, string $idOrCode): array
    {
        $row = self::rowOf($entity, $idOrCode);

        return self::sanitizeRow($entity, $row->toArray());
    }

    /** 供界面下拉用的精简选项（连接/认证/签名器/映射/分组）+ 调试覆盖所需的归属信息 */
    public static function options(): array
    {
        $out = [];
        foreach (['group', 'connection', 'credential', 'signer', 'auth', 'mapping'] as $entity) {
            $model = Registry::model($entity);
            $out[$entity] = $model::whereNull('delete_time')
                ->order('name asc')
                ->limit(500)
                ->column('name', 'id');
        }

        // 调试切换认证/凭据要按"接口所属连接"过滤，故带出归属列（一次查表，不额外往返）
        $out['auth_detail'] = InteropAuth::whereNull('delete_time')
            ->field('id,name,code,kind,connection_id,credential_id')
            ->select()->toArray();
        $out['credential_detail'] = InteropCredential::whereNull('delete_time')
            ->field('id,name,code,connection_id,hint')
            ->select()->toArray();

        // 数据映射入口要用：接口没配映射时，若全库只有**一份**映射就直接打开它（见 managementMenus 注释）
        $out['mapping_detail'] = InteropMapping::whereNull('delete_time')
            ->field('id,name,code')->order('name asc')->select()->toArray();

        return $out;
    }

    /** 结果里标注"这次用的是哪套认证/凭据"，避免"以为换了其实没换"（调试结论最容易跑偏的地方） */
    private static function authNote(ApiDefinition $def, string $authRef, string $credRef): string
    {
        if ($authRef === '' && $credRef === '') {
            $name = (string) ($def->auth['name'] ?? '');

            return $name === '' ? '接口自带：匿名（未配认证）' : '接口自带认证：' . $name;
        }

        $note = '调试覆盖：';
        $note .= $authRef === '' ? '认证沿用接口自带' : '认证 = ' . $authRef;
        if ($credRef !== '') {
            $note .= '；凭据 = ' . $credRef;
        }

        return $note;
    }

    /**
     * 管理入口清单：对接中心下的"配置类"菜单 —— 供调试器**弹窗调用原生成页**，不重造表单
     *
     * 为什么走弹窗而不是在这里再写一套表单：连接/分组/凭据/认证/映射的增删改查
     * 生成器页面已经做好了（含校验、软删回收站、字段模板），再实现一遍必然出现两套行为不一致；
     * 工作台只负责"挑一个接口 + 调试"，配置一律交给原页面。
     *
     * ⚠ URL 形态与必需参数（2026-10-10 实测）：
     *   · 控制器用**点号**形态：`/sys/Interop.Connection/add`（斜杠形态 404）；
     *   · **必须带 `src_menu_id`**（不带即 404）—— 生成页靠它认领"我是从哪个菜单来的"。
     *
     * ## `ctx`：这些入口要不要带"当前选中接口"的上下文
     *
     *   · `api_id` —— 接口日志：URL 上带 `api_id=<选中接口>`，列表即**只含该接口**的调用记录。
     *     依赖日志菜单的列表动作声明 `url_filter_fields=api_id`（生成器据此给控制器发 GET 兜底、
     *     并把参数拼进列表 data-url）；实测：不带过滤 10677 条 → 带 api_id 后 494 条且行内 api_id 全一致。
     *   · `mapping` —— 数据映射：接口行上的 `mapping_id` 就是它用的那份映射，直接打开**该映射的编辑页**
     *     （映射表本身没有"所属接口"这一列，按接口去筛列表筛不出东西）；
     *     接口没配映射时退回列表页。
     *
     * 按用户要求（2026-10-10）本清单**不含**「外部接口」与「对接签名器」：
     * 接口列表就是本页主视图（增删改用调试台右侧链路即可）、签名器属极少动的配置。
     * 需要时把这两项加回 `$skip` 之外即可（页面与权限都还在，只是不进这个下拉）。
     *
     * @param string $controllerPrefix 控制器前缀（默认 `Interop`；admin 平台页传 `Platform/Interop`）
     * @param string $appDir           强制应用目录（空=按菜单 app_id 查 cd_application；admin 传 `admin`）
     * @param string $glue             前缀与短名之间的连接符（sys 用 `/`；admin 的 Platform/InteropX 用空串）
     * @return array<int, array{title:string,icon:string,list:string,add:string,edit:string,ctx:string}>
     */
    public static function managementMenus(string $controllerPrefix = 'Interop', string $appDir = '', string $glue = '/'): array
    {
        $prefix = rtrim($controllerPrefix, '/');
        $skip = [
            $prefix . $glue . 'Workbench', $prefix . $glue . 'Dashboard',
            $prefix . $glue . 'Api', $prefix . $glue . 'Signer',
        ];

        $rows = Menu::whereNull('delete_time')
            ->whereLike('controller_name', $prefix . '%')
            ->whereNotIn('controller_name', $skip)
            ->order('sortid asc')
            ->field('menu_id,title,controller_name,menu_icon,app_id')
            ->select()
            ->toArray();

        // 菜单所属应用的 app_dir（拼 URL 要用）
        $appIds = array_values(array_unique(array_filter(array_column($rows, 'app_id'))));
        $dirs   = [];
        if ($appIds !== []) {
            foreach (Application::withTrashed()->whereIn('app_id', $appIds)->field('app_id,app_dir')->select()->toArray() as $a) {
                $dirs[(string) $a['app_id']] = (string) $a['app_dir'];
            }
        }

        // 需要"当前选中接口"上下文的入口
        $ctxMap = [$prefix . $glue . 'Log' => 'api_id', $prefix . $glue . 'Mapping' => 'mapping'];

        // 下拉里的展示顺序：先"配置类"（按接入链路：分组→连接→凭据→认证→映射），再把只读流水放最后；
        // 不在此列的入口排在其后（仍按 sortid），保证"日志永远最后、分隔线才画得准"。
        $preferred = [
            $prefix . $glue . 'Group', $prefix . $glue . 'Connection', $prefix . $glue . 'Credential',
            $prefix . $glue . 'Auth', $prefix . $glue . 'Mapping', $prefix . $glue . 'Log',
        ];
        usort($rows, static function (array $a, array $b) use ($preferred): int {
            $ia = array_search($a['controller_name'], $preferred, true);
            $ib = array_search($b['controller_name'], $preferred, true);
            $ia = $ia === false ? 99 : $ia;
            $ib = $ib === false ? 99 : $ib;

            return $ia === $ib ? ((int) $a['sortid'] <=> (int) $b['sortid']) : ($ia <=> $ib);
        });

        $out = [];
        foreach ($rows as $r) {
            $dir  = $appDir !== '' ? $appDir : ($dirs[(string) ($r['app_id'] ?? '')] ?? 'sys');
            $ctrl = (string) $r['controller_name'];
            $dot  = str_replace('/', '.', $ctrl);
            $q    = '?src_menu_id=' . (string) $r['menu_id'];
            $out[] = [
                'title' => (string) $r['title'],
                'icon'  => (string) ($r['menu_icon'] ?? ''),
                'list'  => '/' . $dir . '/' . $dot . '/index' . $q,
                'add'   => '/' . $dir . '/' . $dot . '/add' . $q,
                'edit'  => '/' . $dir . '/' . $dot . '/update' . $q,   // 供"直接打开某一行"用（如接口用的映射）
                'ctx'   => $ctxMap[$ctrl] ?? '',
            ];
        }

        return $out;
    }

    // ── 写 ────────────────────────────────────────────────────────────────────

    /**
     * 新建/修改（快速接入的核心）
     *
     * 约定：**先白名单过滤，再必填校验，最后落库**；编辑时只写传进来的列（"传了才改"）。
     * 凭据另走 `keys` + `values`（同时给才生效，缺一即报错；只给一半=想改却没给全，属配置错误）。
     *
     * @param string $idOrCode 空=新建
     * @return array{id:string,created:bool,entity:string,label:string}
     */
    public static function saveEntity(string $entity, array $data, string $idOrCode = ''): array
    {
        Registry::assertHas($entity);
        if (Registry::isReadonly($entity)) {
            throw InteropException::config(Registry::label($entity) . '是只读资源（由内核引擎写入），不支持手工新增/修改');
        }

        $isCreate = trim($idOrCode) === '';
        $payload  = Registry::filterWritable($entity, $data);
        Registry::assertRequired($entity, $payload, $isCreate);

        // 凭据：keys + values 同时给才处理（加密入库 + 掩码 hint）
        $credentialPack = null;
        if ($entity === 'credential' && (isset($data['keys']) || isset($data['values']))) {
            $credentialPack = self::packCredential($data['keys'] ?? null, $data['values'] ?? null);
        }

        $model = Registry::model($entity);
        $row   = $isCreate ? null : self::rowOf($entity, $idOrCode);

        // code 唯一性（同资源内不许重名 —— 运行期大量按 code 引用，重名会指向错的对象）
        $code = trim((string) ($payload['code'] ?? ($row['code'] ?? '')));
        if ($code !== '') {
            $dup = $model::whereNull('delete_time')->where('code', $code);
            if ($row !== null) {
                $dup->where('id', '<>', (string) $row['id']);
            }
            if ($dup->find() !== null) {
                throw InteropException::config('code 已存在：' . $code . '（同一资源内必须唯一）');
            }
        }

        if ($row === null) {
            $payload['create_time'] = time();
            $payload['update_time'] = time();
            $payload = self::applyCredentialPack($payload, $credentialPack);
            $new = new $model();
            $new->save($payload);

            return ['id' => (string) $new->getKey(), 'created' => true, 'entity' => $entity, 'label' => Registry::label($entity)];
        }

        $payload['update_time'] = time();
        $payload = self::applyCredentialPack($payload, $credentialPack);
        $row->save($payload);

        return ['id' => (string) $row['id'], 'created' => false, 'entity' => $entity, 'label' => Registry::label($entity)];
    }

    /**
     * 删除（默认软删进回收站；`force=true` 真删）
     *
     * 删除前做**引用体检**：被别的资源引用的行不允许删（否则运行期会指向不存在的外键，
     * 报错点会离现场很远）。引用关系写死在下面，随内核表结构演进同步维护。
     */
    public static function removeEntity(string $entity, string $idOrCode, bool $force = false): array
    {
        $row = self::rowOf($entity, $idOrCode);
        $id  = (string) $row['id'];

        $blocked = self::referencesOf($entity, $id);
        if ($blocked !== []) {
            throw InteropException::config(
                Registry::label($entity) . '仍被引用，不能删除：' . implode('；', $blocked)
            );
        }

        if ($force) {
            $row->force()->delete();
        } else {
            $row->delete();
        }

        return ['id' => $id, 'force' => $force, 'label' => Registry::label($entity)];
    }

    // ── 调试：预览 / 发送 ─────────────────────────────────────────────────────

    /**
     * 预览（**不发送**）：最终 URL、方法、body_type、参数缺口
     *
     * @return array{code:string,name:string,method:string,url:string,body_type:string,missing:array,idempotent:bool}
     */
    public static function preview(string $apiRef, array $params = []): array
    {
        $def = ApiDefinition::find($apiRef);

        $missing = [];
        foreach ($def->requestSchema() as $item) {
            if (!is_array($item)) {
                continue;
            }
            // ⚠ 内核 schema 的字段名是 **key**（见 RequestBuilder::declaredParams），不是 field。
            //   这里同时容忍 field 只为兼容早期手写配置；`source=const` 的项由内核填常量，不需要调用方给。
            $field = trim((string) ($item['key'] ?? $item['field'] ?? ''));
            if ($field === '') {
                continue;
            }
            if (strtolower(trim((string) ($item['source'] ?? ''))) === 'const') {
                continue;
            }
            $required = (int) ($item['required'] ?? 0) === 1 || ($item['required'] ?? false) === true;
            if ($required && !isset($params[$field]) && !array_key_exists('default', $item)) {
                $missing[] = $field;
            }
        }

        return [
            'code'       => $def->code(),
            'name'       => $def->name(),
            'method'     => $def->method(),
            'url'        => $def->url($params),
            'body_type'  => $def->bodyType(),
            'missing'    => $missing,
            'idempotent' => $def->idempotent(),
        ];
    }

    /**
     * 发送（真请求）：门控 + 非幂等二次确认 + 计时 + 脱敏回显 + 解码
     *
     * @param array $opt auth / credential：**调试覆盖**（换一套认证/凭据对拍，只影响这一次调用）
     * @return array{ok:bool,http_status:int,ms:int,raw:string,decoded:mixed,headers:array,error:?array,request:array,auth_note:string}
     */
    public static function send(string $apiRef, array $params = [], bool $confirm = false, array $opt = []): array
    {
        self::assertEnabled();

        $def = ApiDefinition::find($apiRef);
        if (!$def->idempotent() && !$confirm) {
            throw InteropException::config(
                '接口「' . $def->name() . '」是非幂等的（可能写外部系统），请勾选"确认执行"后再发'
            );
        }

        $client = Interop::api($apiRef);
        $authRef = trim((string) ($opt['auth'] ?? ''));
        $credRef = trim((string) ($opt['credential'] ?? ''));
        if ($authRef !== '' || $credRef !== '') {
            $client->withAuthOverride($authRef, $credRef);   // 内核按 id/code 解析，找不到即报错（不静默回退）
        }

        $started = microtime(true);
        $request = ['method' => $def->method(), 'url' => $def->url($params), 'body_type' => $def->bodyType()];
        $result  = [
            'ok'          => false,
            'http_status' => 0,
            'ms'          => 0,
            'raw'         => '',
            'decoded'     => null,
            'headers'     => [],
            'error'       => null,
            'request'     => $request,
            'auth_note'   => self::authNote($def, $authRef, $credRef),
        ];

        try {
            $response = $client->send($params);
            $result['ms']          = (int) round((microtime(true) - $started) * 1000);
            $result['http_status'] = $response->getStatusCode();
            $result['raw']         = mb_substr((string) $response->getBody(), 0, self::RAW_LIMIT);
            $result['ok']          = $response->getStatusCode() < 400;

            // 响应头脱敏后回显（Set-Cookie 之类不该出现在界面上）
            foreach ($response->getHeaders() as $name => $values) {
                $result['headers'][$name] = preg_match(self::SECRET_KEY_HINT, (string) $name)
                    ? ['****']
                    : array_map(static fn($v): string => mb_substr((string) $v, 0, 300), (array) $values);
            }

            // 解码（业务错误在这里以异常形式暴露；调试台要**如实展示**它，而不是吞掉）
            try {
                $result['decoded'] = $client->decode($response);
            } catch (\Throwable $e) {
                $result['error'] = ['kind' => 'business', 'retryable' => false, 'message' => $e->getMessage()];
            }
        } catch (InteropException $e) {
            $result['ms']    = (int) round((microtime(true) - $started) * 1000);
            $result['error'] = ['kind' => $e->kind(), 'retryable' => $e->retryable(), 'message' => $e->getMessage()];
        } catch (\Throwable $e) {
            $result['ms']    = (int) round((microtime(true) - $started) * 1000);
            $result['error'] = ['kind' => 'transport', 'retryable' => false, 'message' => $e->getMessage()];
        }

        return $result;
    }

    // ── 调用流水与重放 ────────────────────────────────────────────────────────

    /**
     * 最近调用（来自 `cd_interop_log`，内核每次调用自动落一行）
     *
     * 表结构要点（实测）：按 **`api_id`** 关联接口（**没有** `api_code` 列）、`ok` 为 0/1、
     * `url` 由内核写入时已打码。这里额外补 `api_code`/`api_name` 供界面直接显示（一次查表，避免 N+1）。
     *
     * @param array $opt api_id / api_code / ok / stage / page / size
     */
    public static function logs(array $opt = []): array
    {
        $size = max(1, min((int) ($opt['size'] ?? self::PAGE_SIZE), self::PAGE_SIZE_MAX));
        $page = max(1, (int) ($opt['page'] ?? 1));

        $query = InteropLog::whereNull('delete_time');

        // 接口过滤：既收 api_id，也收 api_code（界面按 code 传更顺手）
        $apiId   = trim((string) ($opt['api_id'] ?? ''));
        $apiCode = trim((string) ($opt['api_code'] ?? ''));
        if ($apiId === '' && $apiCode !== '') {
            $apiId = (string) (InteropApi::whereNull('delete_time')->where('code', $apiCode)->value('id') ?? '');
            if ($apiId === '') {
                return ['total' => 0, 'page' => $page, 'size' => $size, 'rows' => []];   // code 不存在 ⇒ 空结果（不是错误）
            }
        }
        if ($apiId !== '') {
            $query->where('api_id', $apiId);
        }
        if (!empty($opt['stage'])) {
            $query->where('stage', (string) $opt['stage']);
        }
        if (isset($opt['ok']) && $opt['ok'] !== '' && $opt['ok'] !== null) {
            $query->where('ok', (int) $opt['ok']);
        }

        $total = (int) (clone $query)->count();
        $rows  = $query->order('id desc')->limit(($page - 1) * $size, $size)->select()->toArray();

        // 补接口 code/name（流水里只有 api_id，界面上光看 id 没法认）
        $ids  = array_values(array_unique(array_filter(array_map(static fn(array $r): string => (string) $r['api_id'], $rows))));
        $meta = [];
        if ($ids !== []) {
            foreach (InteropApi::withTrashed()->whereIn('id', $ids)->field('id,code,name')->select()->toArray() as $a) {
                $meta[(string) $a['id']] = $a;
            }
        }

        $rows = array_map(static function (array $r) use ($meta): array {
            $id = (string) $r['api_id'];
            $r['api_code'] = (string) ($meta[$id]['code'] ?? '');
            $r['api_name'] = (string) ($meta[$id]['name'] ?? '');
            // 流水里的 URL / 错误文本可能有签名参数或敏感片段 → 统一打码后再回显
            foreach (['url', 'error', 'step'] as $k) {
                if (isset($r[$k]) && is_string($r[$k])) {
                    $r[$k] = self::maskText($r[$k]);
                }
            }

            return $r;
        }, $rows);

        return ['total' => $total, 'page' => $page, 'size' => $size, 'rows' => $rows];
    }

    /** 按流水重放（参数可覆盖）；同样受门控 */
    public static function replay(string $logId, array $params = []): array
    {
        self::assertEnabled();

        return Interop::replay($logId, $params);
    }

    // ── 体检 ──────────────────────────────────────────────────────────────────

    /** 内核体检（密钥库 / 凭据可解密 / 引用完整性），出参打码 */
    public static function doctor(): array
    {
        try {
            $report = Interop::doctor();
        } catch (\Throwable $e) {
            return ['ok' => false, 'items' => [], 'message' => $e->getMessage()];
        }

        if (isset($report['items']) && is_array($report['items'])) {
            $report['items'] = array_map(static function ($item) {
                if (is_array($item) && isset($item['message']) && is_string($item['message'])) {
                    $item['message'] = self::maskText($item['message']);
                }

                return $item;
            }, $report['items']);
        }

        return $report;
    }

    // ── 内部工具 ──────────────────────────────────────────────────────────────

    /** 按 id 或 code 取行（不存在即报错，错误信息带资源中文名） */
    private static function rowOf(string $entity, string $idOrCode): object
    {
        Registry::assertHas($entity);
        $model = Registry::model($entity);
        $key   = trim($idOrCode);
        if ($key === '') {
            throw InteropException::config('缺少标识（id 或 code）');
        }

        $row = $model::whereNull('delete_time')->where('id', $key)->find();
        if ($row === null) {
            $row = $model::whereNull('delete_time')->where('code', $key)->find();
        }
        if ($row === null) {
            throw InteropException::config(Registry::label($entity) . '不存在：' . $key);
        }

        return $row;
    }

    /**
     * 出参打码：凭据永不带出密文；其余资源的疑似机密字段（config/rules 里的 token/secret…）替换为掩码
     */
    private static function sanitizeRow(string $entity, array $row): array
    {
        if ($entity === 'credential') {
            unset($row['values_enc']);                       // 密文不出库外
            $row['keys'] = self::decodeJson($row['keys'] ?? '');   // 字段声明是结构信息，可以看
            $row['hint'] = self::decodeJson($row['hint'] ?? '');
        }

        foreach (['config', 'request_rules', 'response_rules', 'rules'] as $col) {
            if (isset($row[$col]) && is_string($row[$col]) && trim($row[$col]) !== '') {
                $row[$col] = self::maskJsonString($row[$col]);
            }
        }

        foreach (['proxy'] as $col) {
            if (!empty($row[$col]) && is_string($row[$col])) {
                $row[$col] = preg_replace('#//[^@]+@#', '//****@', $row[$col]);
            }
        }

        return $row;
    }

    /** JSON 字符串解析（解析失败原样返回，让界面能看见脏值而不是空白） */
    private static function decodeJson($raw)
    {
        if (!is_string($raw) || trim($raw) === '') {
            return $raw;
        }
        $decoded = json_decode($raw, true);

        return $decoded === null ? $raw : $decoded;
    }

    /** JSON 文本里疑似机密的键打码（保留结构，便于看清"配了哪些键"） */
    private static function maskJsonString(string $json): string
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return self::maskText($json);
        }
        $masked = self::maskArray($decoded);

        return (string) json_encode($masked, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function maskArray(array $data): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            if (is_array($v)) {
                $out[$k] = self::maskArray($v);
                continue;
            }
            $out[$k] = (is_string($k) && preg_match(self::SECRET_KEY_HINT, $k) && $v !== '' && $v !== null)
                ? '****'
                : $v;
        }

        return $out;
    }

    /** 纯文本里的凭证片段打码（URL 上的 sign/access_token 等） */
    private static function maskText(string $text): string
    {
        $text = preg_replace('/([?&](?:sign|signature|access_token|token|api_key|secret)=)[^&\s]+/i', '$1****', $text) ?? $text;
        $text = preg_replace('#//[^@/\s]+@#', '//****@', $text) ?? $text;

        return mb_substr($text, 0, self::RAW_LIMIT);
    }

    /**
     * 引用体检：返回"谁还在引用它"的中文描述（空数组=可删）
     *
     * 引用关系（与 `cd_interop_*` 现有外键一致）：
     *   group ← connection.group_id / group.pid
     *   connection ← credential / auth / api
     *   credential ← auth.credential_id
     *   signer ← auth.signer_id / api.signer_id
     *   mapping ← api.mapping_id
     *   auth ← api.auth_id
     */
    private static function referencesOf(string $entity, string $id): array
    {
        $refs = [
            'group'      => [['connection', 'group_id', '外部连接'], ['group', 'pid', '子分组']],
            'connection' => [['credential', 'connection_id', '对接凭据'], ['auth', 'connection_id', '认证方式'], ['api', 'connection_id', '外部接口']],
            'credential' => [['auth', 'credential_id', '认证方式']],
            'signer'     => [['auth', 'signer_id', '认证方式'], ['api', 'signer_id', '外部接口']],
            'mapping'    => [['api', 'mapping_id', '外部接口']],
            'auth'       => [['api', 'auth_id', '外部接口']],
        ];
        $out = [];
        foreach ($refs[$entity] ?? [] as [$refEntity, $col, $label]) {
            $model = Registry::model($refEntity);
            $n = (int) $model::whereNull('delete_time')->where($col, $id)->count();
            if ($n > 0) {
                $out[] = $label . ' ' . $n . ' 条';
            }
        }

        return $out;
    }

    /**
     * 凭据加密打包：`keys`（字段声明）与 `values`（明文）必须**同时**给
     *
     * 注意 `Vault::pack()` 返回的三列**已经是可直接落库的字符串**
     * （`keys` = 规范化后的声明 JSON、`values_enc` = gcm 密文、`hint` = 掩码 JSON），
     * 调用方不要再 `json_encode` 一次（会变成"字符串的 JSON"）。
     *
     * @return array{keys:string,values_enc:string,hint:string}
     */
    private static function packCredential($keys, $values): array
    {
        if (!is_array($keys) || !is_array($values)) {
            throw InteropException::config('凭据必须同时提供字段声明（keys）与明文键值（values）—— 只给一半无法判断是想改什么');
        }
        if ($keys === []) {
            throw InteropException::config('凭据字段声明不能为空（keys 至少一项）');
        }

        return Vault::pack($keys, $values);   // 内部校验 key/label/required 并加密
    }

    /** 把凭据打包结果并入 payload（null=本次不改凭据） */
    private static function applyCredentialPack(array $payload, ?array $pack): array
    {
        if ($pack === null) {
            return $payload;
        }
        $payload['keys']       = $pack['keys'];
        $payload['values_enc'] = $pack['values_enc'];
        $payload['hint']       = $pack['hint'];

        return $payload;
    }
}
