<?php
/**
 * 可观测性中间件（2026-12-01）
 * ============================================================================
 * 三件事，全部**不阻塞响应**（写文件用 @ 抑制，磁盘满也不影响出页）：
 *
 *   ① 慢请求日志：耗时 ≥ 500ms 记一行（含 URL 与耗时），用来找"哪个页面慢"；
 *   ② 4xx/5xx 日志：单独写 `runtime/log/site-404.log`（JSON Lines），
 *      带 referer —— 死链从哪来、谁在爬，一比就知道；
 *   ③ 不走数据库：日志是文本，聚合交给 `tools/site-404-report.php`（只读）。
 *
 * ⚠ 404 页面由 `Base::notFound()` 抛 `HttpResponseException` 返回，
 *   **不会**以"正常返回值"经过中间件 —— 必须 catch 它拿到 Response 再原样抛出，
 *   否则 404 日志永远为空（本目录第一版就踩了这个坑）。
 *
 * @author guangtui
 */

namespace app\siteweb\middleware;

use Closure;
use think\exception\HttpResponseException;
use think\Request;

class Observability
{
    /** 慢请求阈值（毫秒） */
    private const SLOW_MS = 500;

    /**
     * 单个日志文件上限（字节）：超过就切到 `.1`，旧的 `.1` 丢弃
     *
     * 2026-12-02 加：这两个日志是"只增不减"的 JSON Lines，开发机两个月就长到
     * 700MB+（实测）；生产面对爬虫扫 404 会更快。20MB 上限 + 系统 logrotate
     * 双保险，容器/小盘机器不会被日志打满。
     */
    private const MAX_BYTES = 10 * 1024 * 1024;

    /**
     * @param Request $request 当前请求
     * @param Closure $next    后续处理
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        $start = microtime(true);

        try {
            $response = $next($request);
        } catch (HttpResponseException $e) {
            // 404/403 等"直接返回响应"的异常：先记录，再原样抛给框架
            $this->record($request, $e->getResponse(), microtime(true) - $start);

            throw $e;
        }

        $this->record($request, $response, microtime(true) - $start);

        return $response;
    }

    /**
     * 记录慢请求与错误响应
     *
     * @param Request $request
     * @param mixed   $response
     * @param float   $seconds
     * @return void
     */
    private function record(Request $request, $response, float $seconds): void
    {
        $cost   = $seconds * 1000;
        $code   = (is_object($response) && method_exists($response, 'getCode')) ? (int) $response->getCode() : 200;
        // TP8 多应用下 runtime_path() 在 HTTP 上下文返回 `runtime/{应用}/`、CLI 下返回 `runtime/`；
        // 统一用 root_path()/runtime/log，避免"日志写到另一个目录、以为没生效"。
        $logDir = rtrim(str_replace('\\', '/', root_path()), '/') . '/runtime/log';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0755, true);
        }

        if ($cost >= self::SLOW_MS) {
            $this->append($logDir . '/site-slow.log', [
                't'      => date('c'),
                'ms'     => round($cost, 1),
                'code'   => $code,
                'method' => $request->method(),
                'url'    => $request->url(true),
            ]);
        }

        if ($code >= 400) {
            $this->append($logDir . '/site-404.log', [
                't'       => date('c'),
                'code'    => $code,
                'url'     => $request->url(true),
                'path'    => '/' . ltrim((string) $request->pathinfo(), '/'),
                'referer' => (string) $request->header('referer', ''),
                'ua'      => mb_substr((string) $request->header('user-agent', ''), 0, 200),
            ]);
        }
    }

    /**
     * 追加一行 JSON（失败不抛：日志不能影响出页）
     *
     * @param string $file
     * @param array  $row
     * @return void
     */
    private function append(string $file, array $row): void
    {
        // 按大小轮转（2026-12-02）：单文件到 MAX_BYTES 就切到 `.1`。
        // 先 unlink 再 rename：Linux 上 rename 会原子覆盖，Windows 上目标存在则失败，
        // 故统一先删——并发时最多丢几行，日志可接受。
        clearstatcache(true, $file);
        if (is_file($file) && (int) @filesize($file) >= self::MAX_BYTES) {
            if (is_file($file . '.1')) {
                @unlink($file . '.1');
            }
            @rename($file, $file . '.1');
        }

        @file_put_contents(
            $file,
            json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n",
            FILE_APPEND | LOCK_EX
        );
    }
}
