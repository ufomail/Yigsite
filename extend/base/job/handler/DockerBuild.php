<?php

namespace base\job\handler;

use base\job\Handler;

/**
 * 重建 Docker 镜像（`docker.build`）
 *
 * ## 与 `docker.pack` 的分工
 *
 * - `docker.build`：**只重建镜像**。改完代码想在 compose 里立刻看到效果时用，20~60 秒；
 * - `docker.pack` ：构建 + 写交付包 + 起容器自检，分钟级，产出 `dist/docker/<形态>-<时间戳>/`。
 *
 * 两者共用同一个 `DockerCommand` 流式执行器与日志命名约定（`runtime/log/docker-<kind>-<job>.log`）。
 *
 * ## 构建命令与 `tools/docker-pack.php` 保持同源
 *
 * ```bash
 * docker build -f docker/Dockerfile[.alpine] --target <web|sqlite> -t <tag> \
 *     --build-arg TIER=<tier> [--build-arg SEED_FILE=<种子文件名>] .
 * ```
 * tag 规则也照抄（`gtsys:web|sqlite` + `-alpine` + `-rt`）：这里若自己发明一套 tag，
 * 页面上的镜像清单就会多出"别人不认识的镜像"，而且 `docker-pack` 下次出包又会再建一份。
 * **改这条命令前先看 `tools/docker-pack.php` 的 build 段**（那是唯一事实源）。
 *
 * ## 载荷白名单
 *
 * | 键 | 取值 | 说明 |
 * |----|------|------|
 * | `what`      | `web` / `sqlite` / `both` | 重建哪个，缺省 `both` |
 * | `tier`      | `dev` / `runtime`       | 档位，缺省 `dev` |
 * | `flavor`    | `debian` / `alpine`     | 底座，缺省 `debian` |
 * | `no_cache`  | bool                    | 加 `--no-cache`（怀疑层缓存吃掉了改动时用） |
 *
 * @author guangtui
 */
final class DockerBuild extends DockerCommand implements Handler
{
    public function handle(array $payload, array $job): array
    {
        $root  = rtrim(root_path(), '/\\');
        $jobId = (string) ($job['id'] ?? 'unknown');
        $type  = (string) ($job['type'] ?? 'docker.build');

        try {
            $what    = (string) ($payload['what'] ?? 'both');
            $tier    = (string) ($payload['tier'] ?? 'dev');
            $flavor  = (string) ($payload['flavor'] ?? 'debian');
            $noCache = !empty($payload['no_cache']);
        } catch (\Throwable $e) {
            return ['status' => '01', 'msg' => '载荷非法：' . $e->getMessage()];
        }

        if (!in_array($what, ['web', 'sqlite', 'both'], true)) {
            return ['status' => '01', 'msg' => 'what 只能是 web / sqlite / both'];
        }
        if (!in_array($tier, ['dev', 'runtime'], true)) {
            return ['status' => '01', 'msg' => 'tier 只能是 dev / runtime'];
        }
        if (!in_array($flavor, ['debian', 'alpine'], true)) {
            return ['status' => '01', 'msg' => 'flavor 只能是 debian / alpine'];
        }

        $dockerfile = $root . '/' . ($flavor === 'alpine' ? 'docker/Dockerfile.alpine' : 'docker/Dockerfile');
        if (!is_file($dockerfile)) {
            return ['status' => '01', 'msg' => '找不到 ' . basename($dockerfile)];
        }

        // sqlite 的种子是烤进镜像的（Dockerfile 的 ARG SEED_FILE），缺文件就别白跑一次构建
        $seedBase = $tier === 'runtime' ? 'gtsys-runtime.db' : 'gtsys.db';
        $seedPath = $root . '/docker/seed/sqlite/' . $seedBase;
        $modes    = $what === 'both' ? ['web', 'sqlite'] : [$what];
        if (in_array('sqlite', $modes, true) && !is_file($seedPath)) {
            return ['status' => '01', 'msg' => '缺少 sqlite 种子 docker/seed/sqlite/' . $seedBase
                . '（先跑 php tools/export-seed.php --to=sqlite --tier=' . $tier . '）'];
        }

        $logFile = self::logFileOf($type, $jobId);
        $results = [];
        $logs    = [];

        foreach ($modes as $m) {
            $image = 'gtsys:' . $m
                . ($flavor === 'alpine' ? '-alpine' : '')
                . ($tier === 'runtime' ? '-rt' : '');

            $cmd = [
                'docker', 'build',
                '-f', $flavor === 'alpine' ? 'docker/Dockerfile.alpine' : 'docker/Dockerfile',
                '--target', $m,
                '-t', $image,
                '--build-arg', 'TIER=' . $tier,
                // **必须显式 plain**：BuildKit 在"输出不是终端"时（我们的日志管道就是）默认那套
                // 动态进度条**一行都不打印**，实测整轮构建 4 分钟日志里除了我们自己写的 header 是空的
                // —— 页面上就是"任务在跑但什么都没输出"，最容易被当成卡死。plain 会逐层打印。
                '--progress=plain',
            ];
            if ($m === 'sqlite') {
                $cmd[] = '--build-arg';
                $cmd[] = 'SEED_FILE=' . $seedBase;
            }
            if ($noCache) {
                $cmd[] = '--no-cache';
            }
            $cmd[] = '.';

            // 每个形态各写一段 header/footer，日志里能分清是哪一次构建
            $this->writeHeader($logFile, '重建镜像 ' . $image . '（任务 ' . $jobId . '）', $cmd);
            $exit   = $this->buildToLog($root, $cmd, $logFile);
            $output = self::tailOf($jobId, 200000, $type);   // 解析用：取本次日志（够长即可）
            $this->writeFooter($logFile, $exit, '镜像 ' . $image);

            $results[$m] = ['image' => $image, 'exit' => $exit];
            $logs[$m]    = trim((string) $this->lastLine($output, 'Successfully tagged|naming to|ERROR|error'));

            if ($exit !== 0) {
                $results[$m]['msg'] = $this->firstErrorLine($output);

                return [
                    'status' => '01',
                    'msg'    => '构建失败（' . $image . '）：' . $results[$m]['msg'],
                    'data'   => [
                        'exit'   => $exit,
                        'images' => $results,
                        'log'    => 'runtime/log/' . basename($logFile),
                    ],
                ];
            }
        }

        // 镜像 ID 顺手回一下，人一眼能看出"真的重建了"（层缓存命中的话 ID 可能不变，属正常）
        $images = [];
        foreach ($results as $m => $r) {
            $inspect = [];
            @exec('docker image inspect --format "{{.Id}}|{{.Size}}" '
                . escapeshellarg($r['image']) . ' 2>&1', $inspect, $code);
            $parts = $code === 0 && isset($inspect[0]) ? explode('|', (string) $inspect[0]) : [];
            $images[] = $r['image']
                . (isset($parts[0]) ? ' ' . substr($parts[0], 7, 12) : '')
                . (isset($parts[1]) ? '（' . round(((int) $parts[1]) / 1048576, 1) . ' MB）' : '');
        }

        return [
            'status' => '00',
            'msg'    => '镜像已重建：' . implode('、', $images),
            'data'   => [
                'exit'   => 0,
                'images' => $results,
                'log'    => 'runtime/log/' . basename($logFile),
            ],
        ];
    }

    /**
     * 执行一次 docker build，把输出**重定向到日志文件**（而不是经管道读）
     *
     * ## 为什么不用 `runStream()` 的管道写法
     *
     * 2026-10-19 实测：`docker build` 在"输出是管道"时**一行都不刷新**（哪怕加了
     * `--progress=plain`）—— 整轮构建几分钟，日志里只有我们自己写的 header，页面上就是
     * "任务在跑但没有任何输出"。同样的命令在终端里逐层打印，`docker version` 走管道也正常，
     * 所以问题出在 buildx 的进度输出对管道/TTY 的处理上。
     *
     * 改成 `cmd /c "... >> 日志 2>&1"`（POSIX 用 `sh` 的等价写法）：输出由**shell**直接写文件，
     * 不经过我们的读取循环，实测立即有内容、且能边跑边 tail（页面轮询正是靠这个）。
     * 代价是拿不到"实时缓冲区"，但日志文件本身就是缓冲区，解析时从文件读尾部即可。
     *
     * @return int 退出码
     */
    private function buildToLog(string $root, array $cmd, string $logFile): int
    {
        $quoted = array_map(static function (string $part): string {
            // 通用引号：含空白/引号/常见 shell 元字符才加引号（我们的参数里不会有 `!`/`%`，
            // 本仓踩过 Windows `escapeshellarg()` 把 `!` 换成空格的坑，故此实现不复用它）
            return preg_match('/[ \t"&|<>^]/', $part) === 1
                ? '"' . str_replace('"', '""', $part) . '"'
                : $part;
        }, $cmd);

        $line = implode(' ', $quoted);
        if (DIRECTORY_SEPARATOR === '\\') {
            $shell = 'cmd /c "' . $line . ' >> "' . $logFile . '" 2>&1"';
        } else {
            $shell = $line . ' >> ' . escapeshellarg($logFile) . ' 2>&1';
        }

        $out  = [];
        $code = 0;
        @exec($shell, $out, $code);

        return (int) $code;
    }

    /** 取输出里最后一条匹配给定模式的行（构建成功/失败的关键行） */
    private function lastLine(string $output, string $pattern): ?string
    {
        $hit = null;
        foreach (preg_split('/\R/u', $output) ?: [] as $line) {
            if ($line !== '' && preg_match('/' . $pattern . '/u', $line)) {
                $hit = $line;
            }
        }

        return $hit;
    }
}
