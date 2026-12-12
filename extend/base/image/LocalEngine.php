<?php
namespace base\image;

/**
 * 本地抠图引擎（可执行文件，如 rembg / onnxruntime 命令行）
 *
 * 用途：无外部依赖、无按次费用的兜底与离线方案。**默认不启用**（`config/image.php` 里 `command` 为空）。
 *
 * ## 两个刻意的设计取舍（都写在这里，避免后人"顺手改回去"）
 *
 * 1. **必须用 `{in}` / `{out}` 临时文件，不走 stdin/stdout 管道**。
 *    管道在受限沙箱（Windows 命名管道受限）与部分 Windows 运行时下会直接失败，
 *    而且失败方式往往是"命令返回 0 但 stdout 为空"，很难排障。
 *    临时文件还能把"引擎到底写了什么"留证。
 *    副作用：临时文件**必须清理**——qipeima 的 `tempnam("/removebg")` 从不 `unlink`，
 *    每抠一张图就在系统临时目录留一个僵尸文件（方案 §3.4 D5），这里用 `finally` 兜住。
 *
 * 2. **命令用数组式参数拼接 + 转义，不做字符串拼 shell**。
 *    qipeima 的 `exec(root_path().'/tools/zip2png.exe '.$tmpfname, ...)` 路径未加引号，
 *    部署路径含空格即崩，且第三个参数 `$res` 还覆盖了调用方的 `$res`（方案 §三 B9）。
 */
final class LocalEngine implements Engine
{
    private array $cfg;

    public function __construct(array $cfg)
    {
        $this->cfg = $cfg;
    }

    public function fingerprint(): string
    {
        $cfg = $this->cfg;
        ksort($cfg);
        return 'local:' . md5(json_encode($cfg, JSON_UNESCAPED_UNICODE));
    }

    public function matting(string $bytes, array $opt = []): string
    {
        $command = trim((string) ($this->cfg['command'] ?? ''));
        if ($command === '') {
            throw new \RuntimeException('本地抠图引擎未配置命令：请填 config/image.php 的 engines.local.command');
        }
        if (!str_contains($command, '{in}') || !str_contains($command, '{out}')) {
            throw new \RuntimeException('本地引擎命令必须同时包含 {in} 与 {out} 占位符（不走管道，见类注释）');
        }

        $maxPixels = max(0, (int) ($opt['max_pixels'] ?? $this->cfg['max_pixels'] ?? 0));
        $maxEdge   = max(0, (int) ($opt['max_edge'] ?? $this->cfg['max_edge'] ?? 0));
        $timeout   = max(1, (int) ($opt['timeout'] ?? $this->cfg['timeout'] ?? 60));

        Gd::info($bytes, $maxPixels);
        $payload = Gd::fit($bytes, $maxEdge, $maxPixels);

        $dir = self::tmpDir();
        // 随机名 + 固定 .png 后缀：引擎多按扩展名判格式
        $in  = $dir . DIRECTORY_SEPARATOR . 'in_' . bin2hex(random_bytes(8)) . '.png';
        $out = $dir . DIRECTORY_SEPARATOR . 'out_' . bin2hex(random_bytes(8)) . '.png';

        try {
            if (file_put_contents($in, $payload) === false) {
                throw new \RuntimeException('写入临时输入文件失败：' . $in);
            }
            $cmd = str_replace(['{in}', '{out}'], [self::quote($in), self::quote($out)], $command);
            $this->run($cmd, $timeout);

            if (!is_file($out)) {
                throw new \RuntimeException('本地引擎未产出文件（命令返回成功但 ' . $out . ' 不存在）：' . $command);
            }
            $result = (string) file_get_contents($out);
            try {
                Gd::info($result, $maxPixels);
            } catch (\Throwable $e) {
                throw new \RuntimeException('本地引擎产物不是合法图片：' . $e->getMessage(), 0, $e);
            }
            return $result;
        } finally {
            // 无论成败都清理（qipeima 从不清，是这个类刻意要修的坑）
            @unlink($in);
            @unlink($out);
        }
    }

    /**
     * 执行命令并等待，超时**杀进程**
     *
     * 两个实现细节都是为了在受限环境里也能稳定工作：
     *   · 子进程的 stdout/stderr **重定向到日志文件**而不是管道 —— 受限沙箱下命名管道会直接失败，
     *     且失败方式常是"返回 0 但读不到内容"，极难排障；
     *   · 超时由本方法自己控制，不依赖命令自身 ——qipeima 的引擎调用连 `timeout` 都没设
     *     （Guzzle 默认 0 = 永不超时），上游挂起时 PHP-FPM worker 被永久占死（方案 §三 A4）。
     *
     * @return string 子进程输出（stdout+stderr，供失败时拼错误信息）
     */
    private function run(string $cmd, int $timeout): string
    {
        $dir = self::tmpDir();
        $log = $dir . DIRECTORY_SEPARATOR . 'log_' . bin2hex(random_bytes(6)) . '.txt';
        $descriptors = [
            1 => ['file', $log, 'w'],
            2 => ['file', $log, 'a'],
        ];
        $pipes = [];
        $proc = @proc_open($cmd, $descriptors, $pipes);
        if (!is_resource($proc)) {
            throw new \RuntimeException('本地引擎启动失败（proc_open 不可用）：' . $cmd);
        }

        $start = microtime(true);
        while (true) {
            $status = proc_get_status($proc);
            if (!$status['running']) {
                break;
            }
            if (microtime(true) - $start > $timeout) {
                proc_terminate($proc, 9);
                proc_close($proc);
                $out = is_file($log) ? (string) file_get_contents($log) : '';
                @unlink($log);
                throw new \RuntimeException("本地引擎执行超时（{$timeout}s）：" . $cmd
                    . ($out === '' ? '' : '；输出=' . mb_substr(trim($out), 0, 200)));
            }
            usleep(50000);   // 50ms 轮询：不 busy-wait
        }
        $exit = (int) ($status['exitcode'] ?? -1);
        proc_close($proc);

        $output = is_file($log) ? (string) file_get_contents($log) : '';
        @unlink($log);

        if ($exit !== 0) {
            throw new \RuntimeException(sprintf(
                '本地引擎执行失败（退出码 %d）：%s；输出=%s',
                $exit, $cmd, mb_substr(trim($output), 0, 300)
            ));
        }
        return $output;
    }

    /** 临时目录（项目内绝对路径，自动创建）——绝不用 `tempnam("/removebg")` 那种根路径写法 */
    public static function tmpDir(): string
    {
        $rel = (string) (config('image.tmp_dir') ?: 'runtime/image-tmp');
        $dir = self::abs($rel);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('临时目录不可创建：' . $dir);
        }
        return $dir;
    }

    /** 项目根相对路径 → 绝对路径（已是绝对路径则原样返回） */
    public static function abs(string $path): string
    {
        if ($path === '') {
            return $path;
        }
        if (preg_match('#^(?:[A-Za-z]:[\\\\/]|/)#', $path) === 1) {
            return $path;   // 已是绝对路径
        }
        return rtrim(root_path(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . ltrim($path, '/\\');
    }

    /**
     * 项目内路径 → **可访问 URL**（如 `public/uploads/image/matting/a/b/x.png` → `/uploads/image/matting/a/b/x.png`）
     *
     * 为什么必须有这一步：`image.out_dir` 默认落在 **public 盘根**（`filesystem.disks.public.root`
     * = `public/uploads`，url = `/uploads`）之内，所以产物天然可访问；但"绝对路径"与"URL"之间
     * 隔着一层盘配置。**不要在调用处手拼 `/uploads`** —— 盘根/url 一旦改配置，手拼的字符串就静默失效。
     *
     * @param string $path 绝对路径或项目根相对路径
     * @throws \RuntimeException 该路径不在 public 盘内（映射不出 URL）
     */
    public static function webUrl(string $path): string
    {
        $norm = static fn(string $p): string => str_replace('\\', '/', $p);
        $root = rtrim($norm((string) config('filesystem.disks.public.root')), '/');
        $abs  = $norm(self::abs($path));
        if ($root === '' || $abs === '') {
            throw new \RuntimeException('无法解析 public 盘根：' . $path);
        }
        // Windows 盘符大小写不敏感：前缀比较用小写副本，切分仍用原串
        if (!str_starts_with(strtolower($abs), strtolower($root) . '/')) {
            throw new \RuntimeException('该路径不在 public 盘内，映射不出访问 URL：' . $path
                . '（public 盘根 = ' . $root . '）');
        }
        $url = (string) config('filesystem.disks.public.url', '/uploads');
        return '/' . trim($url, '/') . '/' . ltrim(substr($abs, strlen($root)), '/');
    }

    /**
     * 可访问 URL → 项目内绝对路径（{@see webUrl()} 的逆运算）
     *
     * 只接受**本站 public 盘前缀**的 URL；带域名/OSS 外链一律拒绝
     * （上传后处理依赖"拿得到本地文件"，OSS 直传模式下服务端根本没收到文件，必须显式失败而不是猜）。
     *
     * @throws \RuntimeException 不是本站 public 盘路径
     */
    public static function pathFromWebUrl(string $url): string
    {
        $url = trim($url);
        // ⚠️ 必须先拒绝**带 scheme / host 的绝对 URL**：只比路径前缀是不够的 ——
        // 实测 `https://cdn.example.com/uploads/x.jpg` 的 path 也是 `/uploads/x.jpg`，
        // 前缀判定会放行，于是"外部 URL"被映射到**本站同名路径**上（读错文件）。
        $parts = parse_url($url);
        if ($parts === false) {
            throw new \RuntimeException('URL 无法解析：' . $url);
        }
        if (!empty($parts['scheme']) || !empty($parts['host'])) {
            throw new \RuntimeException('只接受本站根相对路径（形如 /uploads/…），不接受带域名/协议的绝对 URL：' . $url);
        }
        $prefix = '/' . trim((string) config('filesystem.disks.public.url', '/uploads'), '/') . '/';
        $path   = (string) ($parts['path'] ?? '');
        if ($path === '' || !str_starts_with($path, $prefix)) {
            // 例外：**编辑中间态**目录（默认 `public/tmp/image`）—— 它在 public 下、但不在
            // `filesystem.disks.public.root`（`public/uploads`）之内。见 tmpWebUrl() 的反向映射。
            $tmp = self::tmpPathFromWebUrl($path);
            if ($tmp !== '') {
                return $tmp;
            }
            throw new \RuntimeException('不是本站 public 盘的访问路径，无法定位本地文件：' . $url);
        }
        $root = rtrim(str_replace('\\', '/', (string) config('filesystem.disks.public.root')), '/');
        $rel  = ltrim(substr($path, strlen($prefix)), '/');
        if ($rel === '' || str_contains($rel, '..')) {
            throw new \RuntimeException('路径非法：' . $url);
        }
        return $root . '/' . $rel;
    }

    /** 单参数转义（Windows 与 *nix 都用双引号包裹，并对内部双引号做转义） */
    private static function quote(string $s): string
    {
        return '"' . str_replace('"', '\\"', $s) . '"';
    }

    // ─────────────── 编辑中间态目录的双向映射 ───────────────
    //
    // 为什么单独一套：**本站真实 web 根是 `public/`**（`__PUBLIC__/admin/js/…` 即
    // `public/admin/js/…`），而 `filesystem.disks.public.root` 只是其中的 `public/uploads`
    // 这一块。中间态刻意放在 `public/tmp/image`（不在 uploads 里，免得被"孤儿文件扫描"
    // 当成无主上传物），于是它既在 web 根下、又不在盘根内 —— 需要这**一对**映射函数，
    // 否则 `webUrl()` 会抛、`toUrl()` 会静默转投 OSS（那正是中间态最不该去的地方：对象存储要钱）。
    //
    // 规则就一条：**去掉开头的 `public/` 即访问地址**（与 web 服务器 docroot 一致）。

    /** 中间态目录的 web 前缀（如 `/tmp/image`，无尾斜杠） */
    public static function tmpWebPrefix(): string
    {
        $rel = str_replace('\\', '/', trim((string) (config('image.tmp_dir_web') ?: 'public/tmp/image'), '/'));
        $rel = preg_replace('#^public/#', '', $rel) ?? $rel;
        return '/' . trim($rel, '/');
    }

    /**
     * 中间态绝对路径 → 访问地址；不是中间态则返回空串
     *
     * @param string $absPath 绝对路径或项目根相对路径
     */
    public static function tmpWebUrl(string $absPath): string
    {
        $norm = static fn(string $p): string => str_replace('\\', '/', $p);
        $abs  = $norm(self::abs($absPath));
        $root = $norm(self::abs((string) (config('image.tmp_dir_web') ?: 'public/tmp/image')));
        if ($root === '' || !str_starts_with(strtolower($abs), strtolower($root) . '/')) {
            return '';
        }
        return self::tmpWebPrefix() . '/' . ltrim(substr($abs, strlen($root)), '/');
    }

    /**
     * 访问地址 → 中间态绝对路径；不是中间态则返回空串（{@see tmpWebUrl()} 的逆运算）
     *
     * @param string $path 根相对路径（如 `/tmp/image/a/b/x.png`）
     */
    public static function tmpPathFromWebUrl(string $path): string
    {
        $prefix = self::tmpWebPrefix() . '/';
        if (!str_starts_with($path, $prefix)) {
            return '';
        }
        $rel = ltrim(substr($path, strlen($prefix)), '/');
        if ($rel === '' || str_contains($rel, '..')) {
            return '';
        }
        return self::abs((string) (config('image.tmp_dir_web') ?: 'public/tmp/image')) . '/' . $rel;
    }
}
