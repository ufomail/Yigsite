<?php
namespace app\api\middleware;

use think\facade\Db;

/**
 * API 请求日志中间件（2026-09-06）
 *
 * 为 api 应用补写操作日志（cd_log，type=2 操作，字段语义见 menu84「日志表」）：
 *   - 仅记录写操作 POST/PUT/PATCH/DELETE（GET/HEAD/OPTIONS 只读跳过，防读接口/轮询刷屏）；
 *   - $next 之后再记录：若请求链含 JwtAuth（向 $request->uid 注入登录 uid）则 username 记 uid，
 *     否则为空——公开写接口（注册/短信/验证码等）同样记录，审计兜底；
 *   - content 脱敏：password/secret/token 等键剔除、文件/对象摘要、超长截断（与 DoLog/ApiLog 同口径）；
 *   - 日志写入失败一律静默，绝不阻断请求。
 * 注册：app/api/middleware.php（Cors 之后）。
 */
class ApiLog
{
    /** 记录写操作方法集 */
    private const WRITE_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];
    /** 键名含即剔除的内容字段 */
    private const SENSITIVE = ['password', 'pwd', 'secret', 'token', 'key', 'authorization', 'cookie'];

    public function handle($request, \Closure $next)
    {
        $response = $next($request);
        try {
            // 未匹配路由（404/405）不算业务操作，跳过（防扫描/乱写接口刷日志）
            if (method_exists($response, 'getCode')) {
                $code = (int) $response->getCode();
                if ($code === 404 || $code === 405) {
                    return $response;
                }
            }
            $method = strtoupper((string) $request->method());
            if (!in_array($method, self::WRITE_METHODS, true)) {
                return $response;
            }
            \base\PkGen::insert('log', [
                'application_name' => app('http')->getName(),
                'controller_name'  => $request->controller(),
                'action_name'      => $request->action(),
                'username'         => isset($request->uid) ? (string) $request->uid : '',
                'url'              => \base\HttpLogRedactor::clampUrl($request->url(true)),   // 按 cd_log.url 列宽截断（日志不得反噬主请求）
                'ip'               => $request->ip(),
                'useragent'        => (string) $request->server('HTTP_USER_AGENT'),
                'content'          => $this->collectContent($request),
                'errmsg'           => null,
                'create_time'      => time(),
                'type'             => 2,
            ]);
        } catch (\Throwable $e) {
            // 日志失败静默，不阻断业务请求
        }
        return $response;
    }

    /** 收集请求参数并脱敏：敏感键剔除、文件/对象摘要、超长截断 */
    private function collectContent($request): string
    {
        $raw = method_exists($request, 'except') ? $request->except(['s', '_pjax']) : $request->param();
        if (!is_array($raw)) {
            return '';
        }
        $clean = [];
        foreach ($raw as $k => $v) {
            if (is_string($k)) {
                foreach (self::SENSITIVE as $s) {
                    if (stripos($k, $s) !== false) {
                        continue 2; // 敏感键整体剔除
                    }
                }
            }
            if (is_object($v) || is_resource($v)) {
                $clean[$k] = '(object)';
            } elseif (is_array($v)) {
                $clean[$k] = '(array)';
            } elseif (is_string($v) && mb_strlen($v) > 500) {
                $clean[$k] = mb_substr($v, 0, 500) . '…';
            } else {
                $clean[$k] = $v;
            }
        }
        $json = json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            return '';
        }
        return mb_strlen($json) > 2000 ? mb_substr($json, 0, 2000) : $json;
    }
}
