<?php

namespace base\job\handler;

/**
 * Docker 类任务处理器基类（`docker.pack` / `docker.build` 共用）
 *
 * ## 抽出来的是什么
 *
 * "起子进程 → 边跑边把输出写进日志文件 → 到点强杀 → 返回退出码 + 输出" 这段，
 * 两个任务完全一样。复制两份的代价不是代码量，而是**两处超时/日志/截断策略迟早不一致**
 * （一处改了 buffer 上限、另一处没改），排查时人会先怀疑业务。
 *
 * ## 日志命名约定
 *
 * `runtime/log/docker-<kind>-<job_id>.log`，其中 `kind` 由任务类型推导：
 * `docker.pack` → `pack`，`docker.build` → `build`。页面轮询与下载都按这个约定找文件，
 * 所以**改命名要同时改 `logFileOf()`、控制器与页面**（三处只认这一个约定）。
 *
 * @author guangtui
 */
abstract class DockerCommand
{
    /** 日志尾读取上限（页面轮询只看尾，避免大文件拖垮请求） */
    protected const TAIL_BYTES = 12000;

    /** 单轮最长执行时间（秒）：慢机上"构建 + 起容器自检"实测约 4 分钟，留足余量 */
    protected const MAX_WALL_SECONDS = 1800;

    /** 任务类型 → 日志文件名（`docker.pack` → `docker-pack-<id>.log`） */
    public static function logFileOf(string $type, string $jobId): string
    {
        $kind = str_replace('.', '-', strtolower(trim($type)));
        $safe = preg_replace('/[^A-Za-z0-9_-]/', '', $jobId);

        return rtrim(root_path(), '/\\') . '/runtime/log/' . $kind . '-' . $safe . '.log';
    }

    /** 读日志尾部（页面轮询用） */
    public static function tailOf(string $jobId, int $bytes = self::TAIL_BYTES, string $type = 'docker.pack'): string
    {
        $file = self::logFileOf($type, $jobId);
        if (!is_file($file)) {
            return '';
        }
        $size = (int) @filesize($file);
        $fh   = @fopen($file, 'rb');
        if (!$fh) {
            return '';
        }
        if ($size > $bytes) {
            fseek($fh, $size - $bytes);
        }
        $data = (string) stream_get_contents($fh);
        fclose($fh);

        return $data;
    }

    /**
     * 起子进程执行并把输出流式写日志
     *
     * @param string $root    工作目录（项目根）
     * @param array  $cmd     完整命令（首个元素是可执行文件）
     * @param string $logFile 日志绝对路径
     * @return array{0:int,1:string} [退出码, 输出（超出 1MB 只留尾部）]
     */
    protected function runStream(string $root, array $cmd, string $logFile): array
    {
        $desc = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        // bypass_shell：Windows 上不经 cmd.exe，避免路径含空格/特殊字符被转义规则坑（本仓踩过）
        $proc = @proc_open($cmd, $desc, $pipes, $root, null, ['bypass_shell' => true]);
        if (!is_resource($proc)) {
            return [1, '无法启动子进程（proc_open 不可用）'];
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $buffer = '';
        $start  = time();
        $open   = [1 => $pipes[1], 2 => $pipes[2]];

        while ($open !== []) {
            $read = array_values($open);
            $write = null;
            $except = null;
            // 200ms 超时：既能及时收输出，又能定期检查总时限
            if (@stream_select($read, $write, $except, 0, 200000) === false) {
                break;
            }
            foreach ($read as $stream) {
                $chunk = (string) fread($stream, 65536);
                if ($chunk === '' && feof($stream)) {
                    foreach ($open as $fd => $s) {
                        if ($s === $stream) {
                            fclose($s);
                            unset($open[$fd]);
                        }
                    }
                    continue;
                }
                if ($chunk === '') {
                    continue;
                }
                $buffer .= $chunk;
                if (strlen($buffer) > 1048576) {      // 只留最后 1MB，防爆内存
                    $buffer = substr($buffer, -524288);
                }
                @file_put_contents($logFile, $chunk, FILE_APPEND | LOCK_EX);
            }
            if (time() - $start > self::MAX_WALL_SECONDS) {
                proc_terminate($proc, 9);
                @file_put_contents(
                    $logFile,
                    "\n[handler] 超过 " . self::MAX_WALL_SECONDS . " 秒，已强制终止\n",
                    FILE_APPEND | LOCK_EX
                );
                break;
            }
        }

        foreach ($open as $s) {
            @fclose($s);
        }
        $exit = proc_close($proc);

        return [$exit, $buffer];
    }

    /** 失败时给一句能定位的错（取输出里第一条含"错误/失败/Error"的行） */
    protected function firstErrorLine(string $output): string
    {
        foreach (preg_split('/\R/u', $output) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '' && preg_match('/错误|失败|Error|error|Fatal/u', $line)) {
                return mb_substr($line, 0, 200);
            }
        }
        $lines = preg_split('/\R/u', trim($output)) ?: [];

        return $lines === [] ? '（无输出）' : mb_substr((string) end($lines), 0, 200);
    }

    protected function ensureDir(string $dir): void
    {
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
    }

    /** 日志头部（每个任务开头写清"谁、跑了什么命令"） */
    protected function writeHeader(string $logFile, string $title, array $cmd): void
    {
        $this->ensureDir(dirname($logFile));
        @file_put_contents($logFile, sprintf(
            "==== %s %s ====\n命令：%s\n",
            date('Y-m-d H:i:s'),
            $title,
            implode(' ', $cmd)
        ), LOCK_EX);
    }

    protected function writeFooter(string $logFile, int $exit, string $extra = ''): void
    {
        @file_put_contents($logFile, sprintf(
            "==== %s 结束：退出码 %d%s ====\n",
            date('Y-m-d H:i:s'),
            $exit,
            $extra === '' ? '' : '，' . $extra
        ), FILE_APPEND | LOCK_EX);
    }
}
