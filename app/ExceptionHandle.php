<?php
namespace app;

use think\exception\FuncNotFoundException;
use think\exception\ClassNotFoundException;
use think\exception\ErrorException;
use think\exception\Handle;
use think\exception\HttpException;
use think\exception\ValidateException;
use think\template\exception\TemplateNotFoundException;
use think\Request;
use think\Response;
use Throwable;
use think\facade\Log;
use think\facade\Db;
use think\facade\Cache;

/**
 * 应用异常处理类
 *
 * 渲染策略（2026-09-18 起）：
 *   · **Ajax / JSON 请求** —— 一律返回 `{status, msg}` 结构化响应，**前端 `$ax` 契约不变**；
 *   · **普通页面请求** —— 返回**友好 HTML 错误页**，按 `.env` 的 `APP_DEBUG` 二选一：
 *       - `APP_DEBUG=true`  → `extend/tpl/error_dev.html`（开发版：异常详情 + 智能诊断 + 堆栈 + 上下文）
 *       - `APP_DEBUG=false` → `extend/tpl/error_prod.html`（生产版：只给错误编号，不泄露内部信息）
 *   模板用 `extend/tpl/` 下的**独立 HTML + 占位符替换**（不依赖视图引擎）——
 *   错误发生时应用自身的视图层可能恰好不可用，错误页必须能独立渲染。
 */
class ExceptionHandle extends Handle
{
	// 异常日志是否写入数据库
	private bool $error_log_db = true;
	
    /**
     * Render an exception into an HTTP response.
     * @access public
     * @param \think\Request $request
     * @param Throwable $e
     * @return Response
     */
    public function render(Request $request, Throwable $e): Response
    {
		//方法不存在
        if ($e instanceof FuncNotFoundException) {
			$func = $e->getFunc();
			Log::error('方法不存在: ' . $func);
			if($request->isAjax()){
				return json(['status'=>404,'msg'=>$func.'方法不存在']);
			}
			return $this->renderErrorPage($request, $e, 404, '方法不存在', '地址对应的操作方法没有找到，可能是方法名拼写错误或代码尚未生成。');
        }
		
		//控制器不存在
        if ($e instanceof ClassNotFoundException) {
			if($request->isAjax()){
				return json(['status'=>404,'msg'=>$e->getClass().'控制器不存在']);
			}
			return $this->renderErrorPage($request, $e, 404, '控制器不存在', '地址对应的控制器没有找到，可能是菜单指向的代码尚未生成或已被删除。');
        }
		
		//模板不存在
        if ($e instanceof TemplateNotFoundException) {
			if($request->isAjax()){
				return json(['status'=>404,'msg'=>$e->getTemplate().'模板不存在']);
			}
			return $this->renderErrorPage($request, $e, 404, '模板不存在', '控制器已找到，但它要渲染的模板文件缺失，通常是视图未生成。');
        }
		
		//验证器异常
        // ADM-015（2026-11-25）：权限拒绝曾对**所有形态**返回裸 JSON，导致非超管点菜单看到
        // {"status":411,"msg":"你没操作权限"} 而不是页面。这里按请求形态分流：
        //   · Ajax / JSON → 保持原契约（前端 $ax 弹层依赖 {status,msg}）
        //   · 页面导航（含 layer iframe） → 渲染友好错误页（403 + 说明 + 返回入口）
        // 注意：411 同时被"表单校验失败"复用，此处**只改形态判断，不动状态码**，避免连锁。
        if ($e instanceof ValidateException) {
            if ($request->isAjax() || $request->isJson()) {
                return json(['status'=>411,'msg'=>$e->getError()]);
            }
            return $this->renderErrorPage(
                $request, $e, 403, '无权访问',
                '当前账号没有该功能的操作权限，请联系管理员分配权限。'
            );
        }
		
		// 业务异常（模型保护锁 is_sys/系统保护、参数校验等服务端业务拦截）
        // 模型事件（如 Application onBeforeDelete 的系统保护锁、Menu/Table 的 is_sys 保护、
        // CommonService::checkBatchSysLock）抛 \Exception / \RuntimeException 中断操作，
        // Ajax/JSON 请求下统一转 {status:'01', msg} 供前端 Feng.error 弹层展示，避免直接落到 HTML 错误页；
        // 非 Ajax 请求返回友好错误页；CLI（think 命令）不经过本类不受影响。
        // 注意排除 HttpResponseException：登出/未登录跳转等框架内部响应必须放行给 parent::render
        // 注意排除 HttpException：它 extends \Exception，若被本分支先接住会**丢掉真实状态码**
        // （2026-09-18 实测：控制器不存在本应 404，被此分支吃成 500）
        if ($e instanceof \Exception
            && !$e instanceof \think\exception\HttpResponseException
            && !$e instanceof HttpException) {
            if ($request->isJson() || $request->isAjax()) {
                // 数据库"写入被拒"类错误先翻译成用户能照做的话（2026-11-17 加）：
                // 原样回 `SQLSTATE[23000]... Duplicate entry '21-WH01' for key '...uq_...'`
                // 既看不懂、又把表名/索引名泄给前端（实测书店「库位管理」新增重复库位时的回执）。
                // 原始信息仍写日志，排查不受影响；其它异常的 msg 是业务自己写的，照旧原样回。
                $friendly = $this->dbFriendlyMessage($e);
                if ($friendly !== null) {
                    Log::error('数据库写入被拒（已翻译为前端提示）：' . $e->getMessage());
                    return json(['status' => '01', 'msg' => $friendly]);
                }
                return json(['status' => '01', 'msg' => $e->getMessage()]);
            }
            return $this->renderErrorPage($request, $e, 500, '操作未完成', '服务端在处理这次请求时中断了，下方是它给出的原因。');
        }
		
		//error系统层面错误异常 — 记录详情日志，返回友好错误页（调试模式含完整详情）
        if ($e instanceof ErrorException) {
			Log::error('系统错误: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
			if ($request->isJson() || $request->isAjax()) {
				return json(['status' => 500, 'msg' => $this->app->isDebug() ? $e->getMessage() : '系统错误，请稍后重试'], 500);
			}
			return $this->renderErrorPage($request, $e, 500, '服务器内部错误', 'PHP 在运行期抛出了一个错误（Warning/Notice 被提升为异常）。');
        }
		
        // 请求异常（如 404/403/500）— 区分 Ajax 与普通请求，携带真实 HTTP 状态码
        if ($e instanceof HttpException) {
			$statusCode = $e->getStatusCode();
			$message = $e->getMessage();
			Log::error('错误信息:' . $message);
			if($statusCode == config('my.error_log_code') && $this->error_log_db){
				event('ExceptionLog', $message);
			}
			// Ajax/JSON 请求返回数据，其余返回友好错误页，均携带正确 HTTP 状态码
			if ($request->isJson() || $request->isAjax()) {
				return json(['status' => $statusCode, 'msg' => $message], $statusCode);
			}
			[$heading, $hint] = $this->describeHttpStatus($statusCode, $message);
			return $this->renderErrorPage($request, $e, $statusCode, $heading, $hint);
        }
		
        return parent::render($request, $e);
    }

    /**
     * 友好错误页渲染（开发版 / 生产版，按 `.env` 的 `APP_DEBUG` 切换）
     *
     * @param Request   $request
     * @param Throwable $e
     * @param int       $status  真实 HTTP 状态码
     * @param string    $heading 页面主标题
     * @param string    $hint    一句话说明
     * @return Response
     */
    private function renderErrorPage(Request $request, Throwable $e, int $status, string $heading, string $hint): Response
    {
        try {
            $debug = method_exists($this->app, 'isDebug') && $this->app->isDebug();
            $tpl   = root_path() . 'extend/tpl/' . ($debug ? 'error_dev.html' : 'error_prod.html');
            if (!is_file($tpl)) {
                // 模板缺失（例如误删）：退回纯文本，绝不再抛异常
                return response($heading . '：' . $e->getMessage(), $status);
            }
            $html = (string) file_get_contents($tpl);

            if ($debug) {
                $vars = $this->devErrorVars($request, $e, $status, $heading, $hint);
            } else {
                // 生产版：品牌化文案 + 错误编号 + 日志（**不输出任何内部信息**）
                $vars = $this->prodErrorVars($request, $e, $status);
            }

            return response(strtr($html, $vars), $status)->contentType('text/html; charset=utf-8');
        } catch (Throwable $inner) {
            // 错误页自身渲染失败：只报最原始的信息，且不再抛异常（避免"错误处理错误"的死循环）
            return response('系统错误：' . $e->getMessage() . '（错误页渲染失败：' . $inner->getMessage() . '）', $status);
        }
    }

    /**
     * 解析当前应用目录名（**不能用 `$request->app()`**：项目自定义的 `app\Request`
     * 并未继承 think-multi-app 的 Request 扩展，调用它会抛 "Call to undefined method"，
     * 反而把错误页自己搞挂 —— 2026-09-18 实测踩到）
     */
    private function resolveAppDir(Request $request): string
    {
        // ① 优先取 think-multi-app 注册的应用名
        try {
            $name = (string) app('http')->getName();
            if ($name !== '') {
                return $name;
            }
        } catch (Throwable) {
            // 多应用服务不可用（如启动早期出错）→ 走 ②
        }
        // ② 退回 pathinfo 首段（/sys/Xxx/index.html → sys），并做字符白名单校验
        $seg = explode('/', trim($request->pathinfo(), '/'))[0];
        return preg_match('/^[A-Za-z0-9_]+$/', $seg) === 1 ? $seg : '';
    }

    /**
     * 安全调用请求方法：异常处理期间任何取不到的值都不该再抛异常
     */
    private function safeString(callable $fn, string $default = ''): string
    {
        try {
            $v = $fn();
            return $v === null ? $default : (string) $v;
        } catch (Throwable) {
            return $default;
        }
    }

    /**
     * 开发版错误页的全部占位符（值均已 HTML 转义）
     *
     * @return array<string,string>
     */
    private function devErrorVars(Request $request, Throwable $e, int $status, string $heading, string $hint): array
    {
        $esc = fn($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');

        $trace  = $e->getTraceAsString();
        $action = $this->safeString(fn() => $request->action());
        $appDir = $this->resolveAppDir($request);

        return [
            '{{title}}'          => $esc($heading . ' · ' . $status . ' · ' . $request->pathinfo()),
            '{{code}}'           => (string) $status,
            '{{heading}}'        => $esc($heading),
            '{{hint}}'           => $esc($hint),
            '{{method}}'         => $esc(strtoupper($request->method())),
            '{{path}}'           => $esc('/' . ltrim($request->pathinfo(), '/')),
            '{{diagnose}}'       => $this->diagnoseHtml($request, $e, $esc),
            '{{exception_class}}'=> $esc(get_class($e)),
            '{{message}}'        => $esc($e->getMessage()),
            '{{file}}'           => $esc($e->getFile()),
            '{{line}}'           => (string) $e->getLine(),
            '{{app}}'            => $esc($appDir !== '' ? $appDir : '(未识别)'),
            '{{controller}}'     => $esc($this->safeString(fn() => $request->controller()) ?: '(未识别)'),
            '{{action_text}}'    => $action === '' ? '' : ' / <code>' . $esc($action) . '</code>',
            '{{trace}}'          => $esc($trace),
            '{{trace_count}}'    => (string) count($e->getTrace()),
            '{{context}}'        => $this->contextRows($request, $esc),
            '{{env}}'            => $this->envRows($request, $esc),
        ];
    }

    /**
     * 智能诊断块（开发版核心价值）：把"这个地址为什么打不开、该怎么修"直接写出来
     *
     * 只针对"控制器/方法不存在"这类**配置型故障**做菜单反查；其它异常返回空串（不显示该块）。
     * 所有库查询都包在 try/catch 里 —— 故障场景下数据库本身可能就是坏的。
     *
     * @param callable $esc
     */
    private function diagnoseHtml(Request $request, Throwable $e, callable $esc): string
    {
        // ① 提取目标控制器短名：优先用异常自带的类名，其次按 URL 推断
        $controller = '';
        if ($e instanceof ClassNotFoundException) {
            $controller = (string) $e->getClass();
        } elseif (preg_match('/controller not exists:\s*([A-Za-z0-9_\\\\]+)/i', $e->getMessage(), $m)) {
            $controller = $m[1];
        }
        $controller = trim(substr(strrchr('\\' . $controller, '\\'), 1));
        if ($controller === '') {
            $controller = (string) $request->controller();
        }
        if ($controller === '') {
            return '';
        }
        // 多级控制器（2026-09-19）：请求侧 `$request->controller()` 恒为点号形态（`Ops.Log`），
        // 而 `cd_menu.controller_name` 存的是斜杠形态（`Ops/Log`）、控制器文件落子目录
        // （`controller/Ops/Log.php`）。故下面反查菜单与拼文件路径都必须按**两种形态**试，
        // 否则多级菜单会被误判为"菜单查不到 + 文件不存在"，错误页给出误导性建议。
        $controllerForms = $this->controllerNameForms($controller);

        // ② 反查菜单 + 表（任何查询失败都退化为"不带库信息"的诊断）
        $menu = null;
        $table = null;
        $dbError = '';
        try {
            $menu = Db::name('menu')->whereNull('delete_time')
                ->whereIn('controller_name', $controllerForms)
                ->field('menu_id,title,app_id,table_id,is_create,status,menu_type')
                ->find();
            // 主键原生类型透传（2026-09-26）：table_id/menu_id 可为 ULID，`(int)` 会让反查落空
            if ($menu && (string) ($menu['table_id'] ?? '') !== '') {
                $table = Db::name('table')->whereNull('delete_time')
                    ->where('id', (string) $menu['table_id'])
                    ->field('id,table_name,title,table_type')
                    ->find();
            }
        } catch (Throwable $dbEx) {
            $dbError = $dbEx->getMessage();
        }

        // ③ 控制器文件是否真的不存在（区分"未生成"与"路径/大小写不对"）
        //    多级控制器落子目录（`controller/Ops/Log.php`），故按候选形态逐个试；
        //    文案仍给出**首个候选**的路径，便于与"生成器应该产出到哪"直接对照。
        $appDir = $this->resolveAppDir($request) ?: 'sys';
        $filePaths = [];
        foreach ($controllerForms as $form) {
            $filePaths[] = app_path() . $appDir . DIRECTORY_SEPARATOR . 'controller'
                . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $form) . '.php';
        }
        $filePath   = (string) ($filePaths[0] ?? '');
        $fileExists = false;
        foreach ($filePaths as $candidatePath) {
            if (is_file($candidatePath)) {
                $filePath   = $candidatePath;
                $fileExists = true;
                break;
            }
        }

        $why = [];
        $how = [];

        if ($menu) {
            $menuId = (string) $menu['menu_id'];
            $why[]  = sprintf(
                '地址里的 <code>%s</code> 对应菜单 <code>%s</code>「%s」（应用 <code>%s</code>）。',
                $esc($controller), $menuId, $esc($menu['title']), $esc((string) $menu['app_id'])
            );
            if ($table) {
                $why[] = sprintf(
                    '该菜单挂在%s表 <code>%s</code>「%s」上。',
                    ($table['table_type'] === 'virtual' ? '<b>虚拟</b>' : '实体'),
                    $esc($table['table_name']), $esc($table['title'])
                );
            }
            if ((int) $menu['is_create'] === 0) {
                $why[] = '菜单的 <code>is_create=0</code>：<b>该菜单被标记为"不生成业务代码"</b>，因此本来就没有控制器 —— 直接访问它的 URL 必然报这个错。';
                $how[] = '若这个菜单只作数据/防线夹具，请把它从侧栏隐藏（<code>php gtsys menu edit ' . $menuId . ' --status=0</code>）或删除，避免被点到。';
                $how[] = '若确实需要页面：<code>php gtsys menu edit ' . $menuId . ' --is_create=1</code> 后再 <code>php gtsys gen business ' . $menuId . '</code>。';
            } elseif ($table && $table['table_type'] === 'virtual') {
                $why[] = '菜单挂在<b>虚拟表</b>（只读视角）上：虚拟表不支持写动作，通常也不生成业务控制器。';
                $how[] = '若需要页面，请把菜单改挂到实体表：<code>php gtsys menu edit ' . $menuId . ' --table_id=&lt;实体表id&gt;</code> 后重新生成。';
            } elseif (!$fileExists) {
                $why[] = '控制器文件不存在：<code>' . $esc($filePath) . '</code>';
                $how[] = '生成业务层：<code>php gtsys gen business ' . $menuId . '</code>';
            }
            if (!$fileExists && (int) $menu['status'] === 0) {
                $how[] = '另外该菜单当前 <code>status=0</code>（已停用）。';
            }
        } else {
            $why[] = '控制器名 <code>' . $esc($controller) . '</code> 在 <code>cd_menu</code> 里<b>查不到对应菜单</b> —— 这个地址可能是手工拼的、菜单元数据已被删除，或控制器名与菜单不一致。';
            $how[] = '核对菜单清单：<code>php gtsys menu list --json</code>；按控制器名反查：<code>php gtsys menu list --json | findstr /i "' . $esc($controller) . '"</code>';
        }

        if ($fileExists) {
            $how[] = '控制器文件其实<b>存在</b>（<code>' . $esc($filePath) . '</code>）—— 那更可能是<b>类名/命名空间大小写</b>或路由缓存问题：试 <code>php think clear</code> 后重试。';
        }
        if ($dbError !== '') {
            $why[] = '（诊断期间查库失败，库信息可能不完整：' . $esc($dbError) . '）';
        }

        $html  = '<div class="diag">' . "\n";
        $html .= '    <h2>诊断：这个地址为什么打不开</h2>' . "\n";
        $html .= '    <p class="why">' . implode('<br>', $why) . '</p>' . "\n";
        if ($how !== []) {
            $html .= '    <p class="why"><b>可以这样修：</b></p>' . "\n";
            $html .= '    <ul class="fix">' . "\n";
            foreach ($how as $item) {
                $html .= '        <li>' . $item . '</li>' . "\n";
            }
            $html .= '    </ul>' . "\n";
        }
        $html .= '</div>';

        return $html;
    }

    /**
     * 控制器名候选形态（多级控制器两种写法都试）
     *
     * 为什么需要（2026-09-19 修）：多级控制器在**三个地方形态不同** ——
     *   · 请求侧 `$request->controller()` / 异常文案 → **点号**（`Ops.Log`）；
     *   · `cd_menu.controller_name` 存库值 → **斜杠**（`Ops/Log`，逐段首字母大写）；
     *   · 控制器文件落点 → 斜杠形态映射到**子目录**（`controller/Ops/Log.php`）。
     * 本方法把三种来源（`Ops.Log` / `Ops\Log` / `Ops/Log`）统一成**两种可比形态**
     * （点号形态用于比对语义、斜杠形态用于反查菜单与拼文件路径）。
     *
     * 为什么在异常处理器内自带实现、不复用 `ControllerName`：
     * 错误页必须能在**应用视图层/生成器不可用时**独立渲染（见本类文件头注释），
     * 故诊断路径不跨层依赖 `app\sys\builder\*`；此处只做纯字符串归一，无副作用。
     *
     * @param string $controller 控制器名（任意形态，可能带 `\` 命名空间前缀）
     * @return string[] 去重后的候选形态；无法识别时返回原值单项（保证调用方必有值）
     */
    private function controllerNameForms(string $controller): array
    {
        $raw = trim(str_replace(['.', '\\'], '/', $controller));
        if ($raw === '') {
            return [];
        }
        $segments = array_values(array_filter(explode('/', $raw), 'strlen'));
        if ($segments === []) {
            return [$controller];
        }
        // 逐段首字母大写：与 `cd_menu.controller_name` 的落库口径（ControllerName::normalize）一致
        $segments = array_map(static fn (string $s): string => ucfirst($s), $segments);
        $forms    = [implode('.', $segments), implode('/', $segments)];

        return array_values(array_unique($forms));
    }

    /**
     * 请求上下文表格行（Ajax / 普通请求通用；敏感参数打码）
     */
    private function contextRows(Request $request, callable $esc): string
    {
        $mask = static function (array $arr): string {
            $sensitive = ['password', 'pwd', 'passwd', 'token', 'secret', 'sign', 'access_token'];
            foreach ($arr as $k => $v) {
                if (in_array(strtolower((string) $k), $sensitive, true)) {
                    $arr[$k] = '******';
                } elseif (is_array($v)) {
                    $arr[$k] = json_encode($v, JSON_UNESCAPED_UNICODE);
                }
            }
            $s = http_build_query($arr, '', '&', PHP_QUERY_RFC3986);
            return $s === '' ? '(空)' : $s;
        };

        $rows = [
            '请求方法'   => strtoupper($request->method()),
            '完整 URL'   => (string) $request->url(true),
            '查询参数'   => $mask($request->get()),
            'POST 参数'  => $mask($request->post()),
            '来源页面'   => (string) ($request->header('referer') ?: '(无)'),
            '客户端 IP'  => (string) ($request->ip() ?: '(未知)'),
            'User-Agent' => (string) ($request->header('user-agent') ?: '(无)'),
            '请求类型'   => $request->isAjax() ? 'Ajax' : ($request->isJson() ? 'JSON' : '普通页面'),
            '请求时间'   => date('Y-m-d H:i:s'),
        ];

        $html = '';
        foreach ($rows as $k => $v) {
            $html .= '<tr><th>' . $esc($k) . '</th><td><code>' . $esc($v) . '</code></td></tr>';
        }
        return $html;
    }

    /**
     * 运行环境表格行
     */
    private function envRows(Request $request, callable $esc): string
    {
        $logFile = '';
        try {
            $logFile = (string) app()->getRuntimePath() . 'log' . DIRECTORY_SEPARATOR
                . date('Ym') . DIRECTORY_SEPARATOR . date('d') . '.log';
        } catch (Throwable) {
            // 拿不到日志路径就留空，不影响页面
        }

        $rows = [
            'PHP 版本'    => PHP_VERSION,
            'ThinkPHP'    => class_exists(\think\App::class) ? \think\App::VERSION : '(未知)',
            '应用目录'    => $this->resolveAppDir($request) ?: '(未识别)',
            '调试模式'    => $this->app->isDebug() ? '开启（APP_DEBUG=true）' : '关闭',
            '默认时区'    => (string) config('app.default_timezone'),
            '当日日志'    => $logFile !== '' ? $logFile : '(未知)',
        ];

        $html = '';
        foreach ($rows as $k => $v) {
            $html .= '<tr><th>' . $esc($k) . '</th><td><code>' . $esc($v) . '</code></td></tr>';
        }
        return $html;
    }

    // ────────────────────────── 生产版错误页 ──────────────────────────

    /**
     * 生产版文案表（**内置，不查库** —— 故障时数据库本身可能就是坏的）。
     * 结构：语言 → [状态码 => [图标, 标题, 说明]]，另有 `default` 兜底与按钮/编号标签。
     */
    private const PROD_COPY = [
        'zh-cn' => [
            'ref_label' => '错误编号',
            'home'      => '返回首页',
            'back'      => '返回上一页',
            'retry'     => '重新加载',
            'login'     => '去登录',
            400     => ['🤔', '请求有误', '服务器无法理解这次请求携带的数据。'],
            401     => ['🔑', '登录状态已失效', '请重新登录后再访问该页面。'],
            403     => ['🔒', '没有访问权限', '当前账号无权访问该页面，如需开通请联系管理员。'],
            404     => ['🧭', '页面不存在', '您访问的页面可能已被移除，或链接地址有误。'],
            405     => ['🚫', '请求方式不被允许', '该地址不接受当前的请求方式，请从页面入口正常访问。'],
            419     => ['⌛', '页面已过期', '请返回上一页刷新后重试。'],
            429     => ['🚦', '请求过于频繁', '操作太快啦，请稍后再试。'],
            500     => ['🛠', '服务器开小差了', '我们已记录这次异常，请稍后重试。'],
            502     => ['🔌', '服务暂不可用', '服务正在重启，请稍后重试。'],
            503     => ['⏳', '服务维护中', '系统正在维护升级，请稍后重试。'],
            'default' => ['⚠️', '请求处理失败', '服务端未能完成这次请求，请稍后重试。'],
        ],
        'en-us' => [
            'ref_label' => 'Reference',
            'home'      => 'Back to home',
            'back'      => 'Go back',
            'retry'     => 'Reload',
            'login'     => 'Sign in',
            400     => ['🤔', 'Bad request', 'The server could not understand the data sent with this request.'],
            401     => ['🔑', 'Session expired', 'Please sign in again to continue.'],
            403     => ['🔒', 'Access denied', 'Your account does not have permission to view this page.'],
            404     => ['🧭', 'Page not found', 'The page may have been removed, or the link is incorrect.'],
            405     => ['🚫', 'Method not allowed', 'This address does not accept the current request method.'],
            419     => ['⌛', 'Page expired', 'Please go back, refresh and try again.'],
            429     => ['🚦', 'Too many requests', 'You are going too fast — please try again later.'],
            500     => ['🛠', 'Something went wrong', 'We have logged this error. Please try again later.'],
            502     => ['🔌', 'Service unavailable', 'The service is restarting. Please try again later.'],
            503     => ['⏳', 'Under maintenance', 'The system is being maintained. Please try again later.'],
            'default' => ['⚠️', 'Request failed', 'The server could not complete this request. Please try again later.'],
        ],
    ];

    /**
     * 生产版占位符（品牌化 + 按状态码差异化 + 双语；**值里不含任何内部信息**）
     *
     * @return array<string,string>
     */
    private function prodErrorVars(Request $request, Throwable $e, int $status): array
    {
        $esc  = fn($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $lang = $this->prodLang($request);
        $copy = self::PROD_COPY[$lang] ?? self::PROD_COPY['zh-cn'];
        [$icon, $heading, $desc] = $copy[$status] ?? $copy['default'];

        // 品牌：当前应用的配置优先，其次回退到 admin（多数站点以它为门面），最后只显示状态码
        $appDir    = $this->resolveAppDir($request);
        $cfg       = $this->appConfig($appDir) ?: $this->appConfig('admin') ?: [];
        $siteTitle = trim((string) ($cfg['ui_site_title'] ?? ''));
        $siteLogo  = trim((string) ($cfg['ui_site_logo'] ?? ''));
        $siteFooter= trim((string) ($cfg['ui_footer'] ?? ''));

        // 错误编号 + 日志（同签名 60 秒内只写一次，防同一异常刷爆日志）
        $ref = date('Ymd-His') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
        $this->logSilenced(
            sprintf(
                '[ERR-%s] %s: %s @ %s:%d | %s %s',
                $ref, get_class($e), $e->getMessage(), $e->getFile(), $e->getLine(),
                $request->method(), $request->url()
            ),
            get_class($e) . '|' . $e->getMessage() . '|' . $request->pathinfo()
        );

        // 品牌块：有 logo 或站点名才渲染（都没有就不占位）
        $brand = '';
        if ($siteLogo !== '' || $siteTitle !== '') {
            $brand = '<div class="brand">'
                . ($siteLogo !== '' ? '<img src="' . $esc($siteLogo) . '" alt="' . $esc($siteTitle) . '">' : '')
                . ($siteTitle !== '' ? '<span>' . $esc($siteTitle) . '</span>' : '')
                . '</div>';
        }

        // 操作按钮：先给"最可能有效"的那个，再补"返回首页"
        if ($status === 401) {
            $primary = ['/' . ($appDir !== '' ? $appDir : 'admin') . '/Login/index', $copy['login'], 'btn'];
        } elseif (in_array($status, [500, 502, 503], true)) {
            $primary = ['javascript:location.reload()', $copy['retry'], 'btn'];
        } else {
            $primary = ['javascript:history.back()', $copy['back'], 'btn'];
        }
        $actions = '';
        foreach ([$primary, ['/', $copy['home'], 'btn ghost']] as [$href, $label, $cls]) {
            $actions .= '<a class="' . $cls . '" href="' . $esc($href) . '">' . $esc($label) . '</a>';
        }

        return [
            '{{lang}}'       => $esc($lang),
            '{{page_title}}' => $esc($heading . ' · ' . ($siteTitle !== '' ? $siteTitle : 'HTTP ' . $status)),
            '{{brand}}'      => $brand,
            '{{icon}}'       => $icon,
            '{{heading}}'    => $esc($heading),
            '{{desc}}'       => $esc($desc),
            '{{actions}}'    => $actions,
            '{{ref_label}}'  => $esc($copy['ref_label']),
            '{{ref}}'        => $esc($ref),
            '{{code}}'       => (string) $status,
            '{{footer}}'     => $siteFooter === '' ? '' : $esc($siteFooter),
        ];
    }

    /**
     * 生产版语言：`en*` → en-us，其余 → zh-cn（内置两套，不依赖数据库词条表）
     *
     * 取用顺序：显式 `?lang=` → 框架语言集（中间件/会话）→ `config('lang.default_lang')`。
     * 之所以不只用 `$request->langset()`：实测（2026-09-18）该值在本项目下拿不到 URL 上的 `?lang=`，
     * 错误页会一律落回中文；显式读 query 更可靠。**只用于判断语种，绝不输出用户原文**。
     */
    private function prodLang(Request $request): string
    {
        $candidates = [
            $this->safeString(fn() => (string) $request->get('lang')),
            $this->safeString(fn() => (string) $request->langset()),
            (string) config('lang.default_lang'),
        ];
        foreach ($candidates as $c) {
            $c = strtolower(trim($c));
            if ($c !== '') {
                return str_starts_with($c, 'en') ? 'en-us' : 'zh-cn';
            }
        }
        return 'zh-cn';
    }

    /**
     * 读应用品牌配置（`cd_application.config`）；任何失败返回空数组 —— 错误页不因"取配置失败"而挂
     *
     * @return array<string,mixed>
     */
    private function appConfig(string $appDir): array
    {
        if ($appDir === '') {
            return [];
        }
        try {
            $raw = Db::name('application')->whereNull('delete_time')
                ->where('app_dir', $appDir)->value('config');
            if (!is_string($raw) || trim($raw) === '') {
                return [];
            }
            $cfg = json_decode($raw, true);
            return is_array($cfg) ? $cfg : [];
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * 写错误日志，但**同签名 60 秒内只写一次**（防同一异常在短时间内刷爆日志）；
     * 缓存不可用时照常写（宁可多写，不可漏记）
     */
    private function logSilenced(string $line, string $signature): void
    {
        try {
            $key = 'err_silence_' . md5($signature);
            if (Cache::get($key)) {
                return;
            }
            Cache::set($key, 1, 60);
        } catch (Throwable) {
            // 忽略：缓存不可用
        }
        Log::error($line);
    }

    /**
     * 数据库「写入被拒」类错误 → 用户能照做的提示（2026-11-17 加）
     *
     * ## 为什么需要它
     *
     * 生成的 add/update 方法**不逐个 try/catch**（只有少数服务层会包成 RuntimeException），
     * 因此"提交一条重复记录"会直接冒到本类，落到 Ajax 分支后把
     * `SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '21-WH01'
     *  for key 'cd_bookstore_location.uq_...'` 整串回给前端（实测：书店管理「库位管理」
     * 给同一门店重复建 WH01）。这类文本用户既看不懂，又把表名/索引名泄露到浏览器。
     *
     * ## 只翻"业务上可解释"的四类
     *
     * 唯一键冲突 / 外键被引用 / 必填为空 / 内容超长 —— 这四类都有明确的用户动作。
     * 其余数据库错误（字段不存在、语法错、连接失败…）**保持原样**：那是程序/配置缺陷，
     * 翻译成人话反而会掩盖 bug，让人查不到原因。
     *
     * @return string|null 翻译后的提示；不适用返回 null（调用方回原 msg）
     */
    private function dbFriendlyMessage(Throwable $e): ?string
    {
        $msg = (string) $e->getMessage();
        if ($msg === '') {
            return null;
        }
        // 只认数据库层错误：PDO 的消息里必带 SQLSTATE，或明确出现约束/重复字样
        $isDb = str_contains($msg, 'SQLSTATE')
            || stripos($msg, 'Duplicate entry') !== false
            || stripos($msg, 'constraint violation') !== false;
        if (!$isDb) {
            return null;
        }
        $code = (string) $e->getCode();

        // ① 唯一键冲突：MySQL 1062 / SQLSTATE 23000
        if ($code === '23000' || str_contains($msg, '1062') || stripos($msg, 'Duplicate entry') !== false) {
            return '该记录与已有数据重复：被设为唯一的字段（或字段组合）里已经有相同的值，请修改后重试';
        }
        // ② 外键被引用：MySQL 1451（删除被引用）/ 1452（引用的父行不存在）
        if (str_contains($msg, '1451')) {
            return '这条记录正被其它数据引用，不能删除；如需删除请先处理引用它的数据';
        }
        if (str_contains($msg, '1452')) {
            return '关联的记录不存在（可能已被删除），请重新选择后再保存';
        }
        // ③ 必填为空：MySQL 1048
        if (str_contains($msg, '1048')) {
            return '有必填字段没有填，请补全后再提交';
        }
        // ④ 内容超长：MySQL 1406
        if (str_contains($msg, '1406')) {
            return '有字段的内容超出长度限制，请缩短后再提交';
        }

        return null;
    }

    /**
     * HTTP 状态码 → 友好标题与说明
     *
     * @return array{0:string,1:string}
     */
    private function describeHttpStatus(int $status, string $message): array
    {
        if (stripos($message, 'controller not exists') !== false) {
            return ['控制器不存在', '地址对应的控制器没有找到，通常是菜单指向的代码尚未生成、已被删除，或该菜单本就"不生成代码"。'];
        }
        if (stripos($message, 'method not exists') !== false || stripos($message, 'action not exists') !== false) {
            return ['方法不存在', '控制器已找到，但它里面没有这个操作方法。'];
        }

        return match ($status) {
            400     => ['请求参数有误', '服务器无法理解这次请求携带的数据。'],
            401     => ['尚未登录', '登录状态已失效，请重新登录后再试。'],
            403     => ['没有访问权限', '当前账号无权访问这个地址，请联系管理员分配权限。'],
            404     => ['页面不存在', '请求的地址没有对应的页面或接口，请检查链接是否拼写正确。'],
            405     => ['请求方式不被允许', '该地址不接受当前 HTTP 方法（例如用 GET 访问了只允许 POST 的接口）。'],
            500     => ['服务器内部错误', '服务端在本次请求中抛出了异常。'],
            502,503 => ['服务暂不可用', '服务正在重启或过载，请稍后重试。'],
            default => ['请求处理失败', '服务端未能完成这次请求。'],
        };
    }
}
