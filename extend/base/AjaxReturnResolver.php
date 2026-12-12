<?php

namespace base;

use data\model\Field;

/**
 * type39 ajaxreturn（虚拟字段「接口取值」）运行时解析器（2026-09-16）
 *
 * 职责：把「本应用代理接口」的请求（菜单 + 字段名 + 行主键）解析成**显示值**：
 *   ① 读 cd_field 行（软删自动过滤）→ 校验 type=39 且 is_field=0（虚拟展示字段）；
 *   ② 解析 cd_field.config（parseConfig，**生成期与运行期同源**）拿**对接中心接口 code** / 取值键 / 主键列；
 *   ③ Interop::api($apiCode)->call(['id' => $pk]) —— 连接/认证/签名器/限速/闸门/流水全部由
 *      对接中心内核负责（cd_interop_*），**密钥不出前端**；
 *   ④ 按 data_key（点号分级）取值并转字符串。
 *
 * 交付红线：本类不得 use app\sys\* / app\api\*（见易错点知识库 §19）。
 * 可测试性：hookField/hookCallApi 均可注入，单元测试用其子类覆盖即可，无需 DB/网络。
 *
 * 安全口径：
 *   - 代理接口的**方法名不在**菜单权限节点里（与 ColumnPref 同类：属"页面辅助只读接口"），
 *     故基类把它列入免校验并**在本类内自查归属**：字段必须属于请求控制器所在的菜单，
 *     行主键只允许 [A-Za-z0-9_-]{1,64}（防注入/防越权拼 URL，URL 模板本身在服务端）。
 */
class AjaxReturnResolver
{
    /** 本能力对应的字段类型 ID（sysfield.php 39「接口取值」；保存期/生成期门禁共用） */
    public const TYPE_ID = 39;

    /** 批量取值时"连续失败多少行即提前终止"（2026-10-05，P1-H8 第②步的安全子集） */
    public const FAIL_ABORT_THRESHOLD = 3;

    /** config 解析：非法时 error 非空（生成期据此报错，运行期据此拒绝） */
    public static function parseConfig($raw): array
    {
        // 2026-10-09（旧「API接口管理」下线）：原 `endpoint`（cd_http_credential.id）通道随旧体系删除，
        // 唯一通道是 `api_code`（对接中心 cd_interop_api.code）。code 本身跨环境稳定，
        // 因此不再需要 `endpoint_name` 这类"按名转换"的可移植引用。
        $out = ['api_code' => '', 'data_key' => '', 'id_field' => '', 'empty_text' => '—', 'params' => [], 'error' => ''];
        $raw = is_string($raw) ? trim($raw) : '';
        if ($raw === '') {
            $out['error'] = '接口取值字段缺少 config（需 JSON：{"api_code":"对接中心接口code"[,"data_key":"x.y"][,"id_field":"id"][,"params":{"参数名":"控件名"}][,"empty_text":"—"]}）';
            return $out;
        }
        $cfg = json_decode($raw, true);
        if (!is_array($cfg)) {
            $out['error'] = '接口取值字段 config 不是合法 JSON 对象';
            return $out;
        }
        $apiCode = trim((string) ($cfg['api_code'] ?? ''));
        if ($apiCode === '') {
            // 存量配置若还留着旧键，给一条"改什么、改成什么"的可执行提示（别只说"缺少参数"）
            $out['error'] = array_key_exists('endpoint', $cfg)
                ? '接口取值字段 config.endpoint 已随旧「API接口管理」下线，请改配 api_code（对接中心「外部接口」的 code）'
                : '接口取值字段 config 需给出 api_code（对接中心「外部接口」的 code）';
            return $out;
        }
        if (!preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $apiCode)) {
            $out['error'] = '接口取值字段 config.api_code 只允许字母数字与下划线/连字符';
            return $out;
        }
        $out['api_code'] = $apiCode;
        $out['data_key']   = trim((string) ($cfg['data_key'] ?? ''));
        $out['id_field']   = trim((string) ($cfg['id_field'] ?? ''));
        $out['empty_text'] = array_key_exists('empty_text', $cfg) && $cfg['empty_text'] !== ''
            ? (string) $cfg['empty_text'] : '—';
        if ($out['id_field'] !== '' && !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $out['id_field'])) {
            $out['error'] = '接口取值字段 config.id_field 须为合法列名';
            return $out;
        }
        if ($out['data_key'] !== '' && !preg_match('/^[A-Za-z0-9_.\[\]]+$/', $out['data_key'])) {
            $out['error'] = '接口取值字段 config.data_key 只允许字母数字与 . [] 组合（点号分级路径）';
            return $out;
        }
        // params：表单场景的"动态参数"映射 —— {端点参数名: 页面控件 name}
        //   典型用法：填表时按"币种"下拉的当前值取现时汇率 {"base":"currency"}
        if (array_key_exists('params', $cfg) && $cfg['params'] !== null && $cfg['params'] !== '') {
            if (!is_array($cfg['params'])) {
                $out['error'] = '接口取值字段 config.params 须为对象：{"端点参数名":"页面控件name"}';
                return $out;
            }
            if (count($cfg['params']) > 5) {
                $out['error'] = '接口取值字段 config.params 最多 5 项';
                return $out;
            }
            foreach ($cfg['params'] as $pKey => $pSrc) {
                $pKey = is_string($pKey) ? trim($pKey) : '';
                $pSrc = is_string($pSrc) ? trim($pSrc) : '';
                if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $pKey)
                    || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $pSrc)) {
                    $out['error'] = '接口取值字段 config.params 的键与值都必须是合法标识符（端点参数名 → 页面控件 name）';
                    return $out;
                }
                $out['params'][$pKey] = $pSrc;
            }
        }
        return $out;
    }

    /**
     * 运行时取值（列表/详情：带行主键；表单场景见 valueFor(null, …)）
     *
     * @param $menuId 菜单 id（必须与请求控制器所属菜单一致，由调用方保证）
     * @param string $field  字段名（cd_field.field）
     * @param mixed  $pk     行主键值
     * @param array  $extra  额外端点参数（config.params 映射来的当前值）
     * @return array{ok:bool,value:string,empty:string,msg:string}
     */
    public static function value($menuId, string $field, $pk, array $extra = []): array
    {
        $pk = is_scalar($pk) ? (string) $pk : '';
        return static::valueFor($menuId, $field, $pk, $extra);
    }

    /**
     * 取值实现
     *
     * @param string|null $pk    null = **无行主键**（表单场景：新增表单还没有记录，汇率/牌价这类
     *                           与记录无关的接口不该被主键约束）；字符串 = 该行的主键
     * @param array       $extra 额外端点参数（只允许 config.params 声明过的键，由 handle 白名单过滤）
     */
    /**
     * 读取字段行（可注入钩子，2026-10-05）
     *
     * 抽成钩子的理由：`values()` 的批量失败统计（P1-H8 第①步）此前**无法单测** ——
     * `valueFor()` 直连 `Field` 模型与对接中心内核，测试要么依赖真实库、要么只能空跑。
     * 默认实现走模型，测试子类覆盖即可注入。
     *
     * @return array{type:int,is_field:int,config:mixed}|null null = 字段不存在
     */
    protected static function hookField($menuId, string $field): ?array
    {
        /** @var Field|null $row */
        $row = Field::where('menu_id', $menuId)->where('field', $field)->find();
        if (!$row) {
            return null;
        }

        return [
            'type'     => (int) $row->getData('type'),
            'is_field' => (int) $row->getData('is_field'),
            'config'   => $row->getData('config'),
        ];
    }

    /**
     * 调用对接中心接口（可注入钩子，2026-10-08 新增；2026-10-09 成为唯一通道）
     *
     * 2026-10-09（旧「API接口管理」下线）：原先并存的 `hookCall`（走旧引擎的通道）
     * 已随旧体系删除，本方法成为**唯一**出口 —— 连接/认证/签名器/限速/闸门/流水全生效。
     */
    protected static function hookCallApi(string $apiCode, array $params): array
    {
        return \base\interop\Interop::api($apiCode)->call($params);
    }

    public static function valueFor($menuId, string $field, ?string $pk, array $extra = []): array
    {
        $fail = static function (string $msg): array {
            return ['ok' => false, 'value' => '', 'empty' => '—', 'msg' => $msg];
        };
        // 主键判存在统一走 has_id()（2026-09-26）：ULID 下 `<= 0` 是字符串比较
        if (!has_id($menuId) || $field === '') {
            return $fail('缺少菜单或字段参数');
        }
        // 行主键白名单：只允许常见标识符形态（URL 模板在服务端，此处仅防越权拼参与脏读）
        if ($pk !== null && ($pk === '' || !preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $pk))) {
            return $fail('行主键非法');
        }

        $fieldRow = static::hookField($menuId, $field);
        if (!$fieldRow) {
            return $fail('字段不存在');
        }
        if ((int) ($fieldRow['type'] ?? 0) !== static::TYPE_ID || (int) ($fieldRow['is_field'] ?? 0) !== 0) {
            return $fail('该字段不是接口取值类型（type39 且 is_field=0）');
        }

        $cfg = static::parseConfig($fieldRow['config'] ?? '');
        if ($cfg['error'] !== '') {
            return $fail($cfg['error']);
        }

        // 端点参数：pk（有行主键时） + 声明白名单内的 extra（值做长度/字符约束）
        $params = [];
        if ($pk !== null) {
            $params['id'] = $pk;
        }
        foreach ($cfg['params'] as $pKey => $pSrc) {
            unset($pSrc);   // 映射关系只用于生成期/前端取控件值；服务端按 key 白名单接收
            if (!array_key_exists($pKey, $extra)) {
                continue;
            }
            $val = is_scalar($extra[$pKey]) ? trim((string) $extra[$pKey]) : '';
            if ($val !== '' && (strlen($val) > 120 || preg_match('/[\x00-\x1f]/', $val))) {
                return $fail('接口取值参数非法：' . $pKey);
            }
            if ($val !== '') {
                $params[$pKey] = $val;
            }
        }
        // 无行主键又无任何参数 → 仍允许（如"当前汇率"这类无参接口）；内核会把多余参数拼进
        // querystring（GET）或 JSON body（POST）

        try {
            // 2026-10-09：旧端点回落分支已随旧体系删除，一律走对接中心内核
            $res = static::hookCallApi((string) $cfg['api_code'], $params);
        } catch (\Throwable $e) {
            // 失败只回可读原因（接口名/状态码/阶段已由内核写进 cd_interop_log），不把响应体回前端
            return ['ok' => false, 'value' => '', 'empty' => (string) $cfg['empty_text'], 'msg' => $e->getMessage()];
        }

        return [
            'ok'    => true,
            'value' => static::extract($res, (string) $cfg['data_key']),
            'empty' => (string) $cfg['empty_text'],
            'msg'   => '',
        ];
    }

    /**
     * 从响应体里取值
     *
     * 口径（与 api 应用 ajaxReturn 信封 {status,msg,data} 及 admin 的 {status,msg,data} 同源）：
     *   ① data_key 为空 → 取 $res['data']（无 data 键时退回整个响应体）；
     *   ② data_key 非空 → **先在 data 内按点号分级下探**（a.b.c），未命中再在整个响应体里下探
     *      （便于 data_key 写 "status" 之类的顶层键）。
     * 非标量值（数组/对象）转 JSON 字符串显示（中文不转义）。
     *
     * @param array $res      响应体（对接中心内核已 json_decode）
     * @param string $dataKey 取值路径
     */
    public static function extract(array $res, string $dataKey): string
    {
        $data = array_key_exists('data', $res) ? $res['data'] : $res;
        $val  = $dataKey === '' ? $data : static::walk($data, $dataKey);
        if ($val === null && $dataKey !== '') {
            $val = static::walk($res, $dataKey);
        }
        if ($val === null) {
            return '';
        }
        if (is_scalar($val)) {
            return (string) $val;
        }
        $json = json_encode($val, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $json === false ? '' : $json;
    }

    /**
     * 批量取值（列表页用：**一次请求取一页的值**）
     *
     * 为什么批量而不是前端逐行请求：PHP 会话文件锁会把同一会话的并发请求**串行化**，
     * 逐行请求 = N 次串行往返（20 行就会明显卡顿）；批量后浏览器只发 1 个请求，
     * 服务端在**已释放会话**的上下文里顺序调 curl。
     *
     * @param $menuId 菜单 id（调用方需先校验调用者对该菜单有访问权）
     * @param string       $field  字段名
     * @param string|array $pks    行主键（数组或逗号串），最多 200 个（防滥用）
     * @return array{ok:bool,values:array<string,string>,empty:string,msg:string}
     */
    public static function values($menuId, string $field, $pks, array $extra = []): array
    {
        $fail = static function (string $msg): array {
            return ['ok' => false, 'values' => [], 'empty' => '—', 'msg' => $msg];
        };
        if (is_string($pks)) {
            $pks = trim($pks) === '' ? [] : explode(',', $pks);
        }
        if (!is_array($pks)) {
            return $fail('缺少行主键参数');
        }
        // 表单场景（无行主键）：单次取数，结果键为空串（前端按空 id 回填）
        if (!$pks) {
            $one = static::valueFor($menuId, $field, null, $extra);
            if (!$one['ok']) {
                return ['ok' => false, 'values' => [], 'empty' => (string) $one['empty'], 'msg' => (string) $one['msg']];
            }
            return ['ok' => true, 'values' => ['' => (string) $one['value']], 'empty' => (string) $one['empty'], 'msg' => ''];
        }
        $list = [];
        foreach ($pks as $one) {
            $one = trim((string) $one);
            if ($one !== '' && preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $one)) {
                $list[$one] = $one;   // 键值同串，天然去重
            }
        }
        if (!$list) {
            return $fail('行主键非法或为空');
        }
        $list = array_slice($list, 0, 200, true);

        // 先做一次字段/配置校验（失败时不必逐行打接口）
        $first  = static::valueFor($menuId, $field, array_key_first($list), $extra);
        $empty  = (string) ($first['empty'] ?? '—');
        if (!$first['ok']) {
            // 单行失败可能是端点侧问题；仍返回 empty 文案，便于前端统一展示
            return ['ok' => false, 'values' => [], 'empty' => $empty, 'msg' => (string) $first['msg']];
        }
        $values = [array_key_first($list) => (string) $first['value']];
        // 失败行留痕（2026-10-05，P1-H8 第①步）：此前第 2..N 行失败会被**静默吞成空值**，
        // 用户把"取不到"误读成"对方没数据"（首行失败仍走整批 01，行为不变）
        $failed     = [];
        $failStreak = 0;
        $rest       = array_slice($list, 1, null, true);
        foreach ($rest as $pk) {
            $r = static::valueFor($menuId, $field, $pk, $extra);
            if (!empty($r['ok'])) {
                $values[$pk] = (string) $r['value'];
                $failStreak  = 0;   // 成功即清零：偶发失败不该触发终止
                continue;
            }
            $values[$pk] = '';
            $failed[$pk] = (string) ($r['msg'] ?? '');
            $failStreak++;

            // 连续失败达阈值 → 端点大概率已挂 / 令牌失效：继续逐行打只是**白等 200 次超时**
            // （每行 15 秒意味着十分钟起步）。剩余行直接记失败，原因写清楚（不是"没取到"）
            if ($failStreak >= static::FAIL_ABORT_THRESHOLD) {
                $reason = sprintf('连续 %d 行失败（%s），已提前终止本页剩余取值', $failStreak, (string) ($r['msg'] ?? ''));
                foreach ($rest as $left) {
                    if (!array_key_exists($left, $values)) {
                        $values[$left] = '';
                        $failed[$left] = $reason;
                    }
                }
                break;
            }
        }

        $out = ['ok' => true, 'values' => $values, 'empty' => $empty, 'msg' => ''];
        if ($failed) {
            // 可选键：老前端不认也不受影响（契约只增不改）
            $out['failed'] = $failed;
        }

        return $out;
    }

    /**
     * 代理接口总入口（控制器只调用本方法 → 逻辑集中在此，便于单测）
     *
     * @param string $sessionPrefix 会话前缀：sys / admin / layadmin（各应用基类登录时写入的键名前缀）
     * @param $appId         当前应用 id（控制器传 current_app_id()，避免 extend/base 反向依赖 app 助手）
     * @param array  $post          请求参数：menu_id / field / pks（逗号串，最多 200 个）/ params（表单动态参数）
     * @return array{status:string,msg:string,data?:array} 统一响应信封（与 $ax / layui 两侧同口径）
     */
    public static function handle(string $sessionPrefix, $appId, string $appName, array $post): array
    {
        $menuId = (string) ($post['menu_id'] ?? '');
        $field  = trim((string) ($post['field'] ?? ''));
        // pks 允许空串：表单场景（新增表单还没有记录）走"单次取数"，此时无行主键
        $pks    = trim((string) ($post['pks'] ?? ''));
        // params：表单场景的动态参数（config.params 声明过的键才接收，值做长度/控制字符约束）
        $params = static::parsePostedParams($post['params'] ?? '');
        // 主键判存在统一走 has_id()（2026-09-26）：ULID 下 `<= 0` 是字符串比较
        if (!has_id($menuId) || $field === '') {
            return ['status' => '01', 'msg' => '缺少 menu_id / field 参数'];
        }
        if (!static::canAccessMenu($sessionPrefix, $appId, $appName, $menuId)) {
            return ['status' => '01', 'msg' => '你没操作权限'];
        }
        // 会话数据已读完 → 立刻释放会话锁：批量取值会串行调远端接口（可能秒级），
        // 不释放会让同会话的其它 ajax（翻页/搜索）排队等待。
        if (function_exists('session_write_close')) {
            session_write_close();
        }
        $res  = static::values($menuId, $field, $pks, $params);
        if (!$res['ok']) {
            return ['status' => '01', 'msg' => $res['msg'], 'data' => ['empty' => $res['empty']]];
        }
        $data = ['values' => $res['values'], 'empty' => $res['empty']];
        // 失败行（pk => 原因）随响应下发，供前端**可见地**标出来（P1-H8 第①步）
        if (!empty($res['failed'])) {
            $data['failed'] = $res['failed'];
        }

        return ['status' => '00', 'msg' => '获取成功', 'data' => $data];
    }

    /**
     * 解析表单场景的动态参数（代理接口 POST 来的 `params`）
     *
     * 兼容两种提交形态（前端默认第一种）：
     *   ① JSON 字符串：`params={"base":"currency"}` → `['base' => 'currency']`；
     *   ② 数组：`params[base]=currency` → 逐值还原后返回。
     *
     * **为什么不能直接 json_decode**（2026-09-16 真机实测踩到）：`app/Request.php` 的全局输入过滤
     * `protected $filter = ['html_in']` 会把 POST 文本里的双引号转成 `&quot;`、`&` 转成 `&amp;`、
     * 并对引号补反斜杠，于是 `{"base":"测试货"}` 取到的是 `{&quot;base&quot;:&quot;测试货&quot;}` —— 直接解码
     * **必然失败**，参数被静默丢掉（表现：表单里的汇率永远取"无参数"的那档，控制台无异常）。
     * 修法与同源先例一致：先按 html_in 的逆过程 `html_out()` 还原（见 `JsonRestoreSnippetTest` 记载的
     * type26/27/28/35 控制器 `{$jsonRestore}` 段），再解码。
     *
     * @param mixed $raw POST 里的 params（字符串 / 数组 / 缺失）
     * @return array<string,mixed> 解析结果；无法解析时返回空数组（调用方按"无动态参数"处理）
     */
    public static function parsePostedParams($raw): array
    {
        if (is_array($raw)) {
            $out = [];
            foreach ($raw as $k => $v) {
                if (is_string($k) && $k !== '' && is_scalar($v)) {
                    $out[$k] = function_exists('html_out') ? html_out((string) $v) : (string) $v;
                }
            }
            return $out;
        }
        if (!is_string($raw)) {
            return [];
        }
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) && function_exists('html_out')) {
            // 已被全局 html_in 过滤（&quot; / &amp; / 反斜杠）→ 还原后再解码
            $decoded = json_decode(html_out($raw), true);
        }
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * 菜单节点前缀（与 `node_url()` **同源**，供本类权限自查使用）
     *
     * ## 为什么必须同源（2026-10-05 修）
     *
     * 权限节点串（session 的 `*.nodes`）**一律由 `node_url()` 构造**，且**多级控制器归一为点号形态**：
     * `cd_menu.controller_name = 'Interop/Api'` → 节点 `sys/interop.api/index`。
     * 本类原先直接拼 `{app}/{controller_name}/`（斜杠形态）→ 前缀 `sys/interop/api/`，
     * 对点号节点**恒不匹配** ⇒ **非超管在所有二级控制器菜单上的 type39 取值都被判无权限**
     * （超管走 `is_super` 短路，故长期未暴露）。
     *
     * 返回**两种形态**（点号优先、斜杠兜底）：点号是与 `node_url()` 同源的权威形态；
     * 斜杠形态保留，只为兼容"节点串按菜单侧原样写入"的历史/二开数据 —— 两者都不匹配才拒绝。
     *
     * @param string $appName    当前应用目录名（`app('http')->getName()`，与 node_url 的 app 段同源）
     * @param string $controller `cd_menu.controller_name`（可能含 `/` 或 `.`）
     * @return string[] 非空前缀数组（每项均以 `/` 结尾）；无法构造时返回空数组
     */
    public static function nodePrefixes(string $appName, string $controller): array
    {
        $appName    = strtolower(trim($appName, '/'));
        $controller = trim($controller);
        if ($appName === '' || $controller === '' || $controller === '-') {
            return [];
        }

        $prefixes = [];

        // ① 权威形态：node_url() 同源 —— 剥掉尾部 action 段，留下 `{app}/{controller}/`
        $node = node_url($appName, $controller);
        $pos  = strrpos($node, '/');
        if ($pos !== false) {
            $prefixes[] = substr($node, 0, $pos + 1);
        }

        // ② 兼容形态：菜单侧原样拼接（历史/二开数据里的斜杠写法）
        $prefixes[] = strtolower($appName . '/' . $controller . '/');

        return array_values(array_unique(array_filter(
            $prefixes,
            fn ($p) => $p !== '' && $p !== '/'
        )));
    }

    /**
     * 读取权限自查（代理接口在 config/my.php 的 nocheck 里，不走基类节点校验，故在此补齐等价准入）
     * 规则：菜单存在 + 属于当前应用 + 会话拥有该菜单**任一**动作节点（超管放行）。
     * 目的：只允许读"自己能看到其列表"的菜单的字段值，避免用别家 menu_id 越权取值。
     *
     * @param string $appName 当前应用目录名（app('http')->getName()，与 node_url 的 app 段同源）
     */
    public static function canAccessMenu(string $sessionPrefix, $appId, string $appName, $menuId): bool
    {
        // 主键可为 ULID（char(26)）：`<= 0` 对字符串主键不可靠 → 显式枚举「无主键」
        if ($sessionPrefix === '' || $appName === ''
            || $appId === null || $appId === '' || $appId === 0 || $appId === '0'
            || $menuId === null || $menuId === '' || $menuId === 0 || $menuId === '0') {
            return false;
        }
        $menu = \data\model\Menu::where('menu_id', $menuId)->find();
        if (!$menu) {
            return false;
        }
        // 两侧统一转字符串（只转一侧 → 恒真 → 归属校验失效）
        if ((string) ($menu['app_id'] ?? '') !== (string) $appId) {
            return false;
        }
        if ((bool) session($sessionPrefix . '.is_super') || role_is_super(session($sessionPrefix . '.role_id'))) {
            return true;
        }
        // 节点串形态与 node_url() 同源（**多级控制器是点号**，如 sys/ops.httpmapping/index）：
        // 前缀必须由 nodePrefixes() 构造 —— 直接拼斜杠形态会对二级控制器恒不匹配（2026-10-05 修）
        $prefixes = static::nodePrefixes($appName, (string) ($menu['controller_name'] ?? ''));
        if ($prefixes === []) {
            return false;
        }
        // 按前缀匹配"该菜单的任一动作节点"，避免写死 index（回收站/分页签等入口同权）
        foreach ((array) (session($sessionPrefix . '.nodes') ?? []) as $node) {
            $node = strtolower((string) $node);
            foreach ($prefixes as $prefix) {
                if (str_starts_with($node, $prefix)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** 点号分级下探（a.b.0.c；数组下标用数字段） */
    public static function walk($data, string $path)
    {
        foreach (explode('.', $path) as $seg) {
            $seg = trim($seg);
            if ($seg === '') {
                return null;
            }
            if (is_array($data) && array_key_exists($seg, $data)) {
                $data = $data[$seg];
                continue;
            }
            return null;
        }
        return $data;
    }
}
