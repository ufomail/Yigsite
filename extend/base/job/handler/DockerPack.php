<?php

namespace base\job\handler;

use base\job\Handler;

/**
 * Docker 交付包出包任务（`docker.pack`）
 *
 * ## 为什么走队列而不是直接在请求里跑
 *
 * `tools/docker-pack.php` 一轮是**分钟级**（构建镜像 20~60s + 起容器自检 30~120s + 可选配方应用），
 * 而 Web 请求有 php-fpm/nginx/浏览器三重超时。故拆成"提交任务 → 队列执行 → 页面轮询"：
 * 本 handler 负责执行并把**完整输出落日志文件**，页面只读日志尾（毫秒级）。
 *
 * ## 载荷（只认这几个键，其余一律拒绝）
 *
 * | 键 | 取值 | 说明 |
 * |----|------|------|
 * | `mode`       | `web` / `sqlite` / `all` | 出哪种形态，缺省 `all` |
 * | `tier`       | `dev` / `runtime`        | 交付档位，缺省 `dev` |
 * | `flavor`     | `debian` / `alpine`      | 底座，缺省 `debian` |
 * | `port`       | 1024~65535 整数           | 自检容器端口，缺省交给工具自己挑 |
 * | `recipe`     | `docs/meta/*.php` 相对路径 | 可选：先套配方再出包 |
 * | `skip_up`    | bool                     | 只出包不起容器自检（快，但没有运行期判据） |
 *
 * 白名单是刻意写死的：这个 handler 会把参数拼进命令行，**任何自由文本都不进命令串**
 *（与 `app\sys\controller\Docker::ops()` 同一条红线，避免把管理面做成 RCE）。
 *
 * ## 日志落点
 *
 * `runtime/log/docker-pack-<job_id>.log`（追加写、带 LOCK_EX，供页面轮询尾部）。
 * 为什么不落 `cd_job.result_msg`：那个字段是给人读的一句话结论，塞完整构建输出会把表撑坏。
 *
 * @author guangtui
 */
final class DockerPack extends DockerCommand implements Handler
{
    public function handle(array $payload, array $job): array
    {
        $root   = rtrim(root_path(), '/\\');
        $jobId  = (string) ($job['id'] ?? 'unknown');
        $type   = (string) ($job['type'] ?? 'docker.pack');
        $script = $root . '/tools/docker-pack.php';

        if (!is_file($script)) {
            return ['status' => '01', 'msg' => '找不到 tools/docker-pack.php（部署不完整？）'];
        }

        try {
            $args = $this->buildArgs($payload);
        } catch (\Throwable $e) {
            // 参数非法是**不可重试**的错误：直接终态失败，别让引擎按退避重试同一份坏载荷
            return ['status' => '01', 'msg' => '载荷非法：' . $e->getMessage()];
        }

        $logFile = self::logFileOf($type, $jobId);
        $this->writeHeader($logFile, '出包任务 ' . $jobId, array_merge(['php', 'tools/docker-pack.php'], $args));

        [$exit, $output] = $this->runStream($root, array_merge([PHP_BINARY, $script], $args), $logFile);

        $packs  = $this->parsePacks($output);
        $passed = $this->parseConclusions($output);

        $this->writeFooter($logFile, $exit, sprintf(
            '包 %d 个，结论 %s',
            count($packs),
            $passed === [] ? '（无）' : implode(' / ', $passed)
        ));

        $ok = $exit === 0 && ($passed === [] || !in_array('未通过', $passed, true));

        return [
            'status' => $ok ? '00' : '01',
            'msg'    => $ok
                ? ('出包完成：' . (count($packs) > 0 ? implode('、', $packs) : '（未识别到包目录）'))
                : ('出包失败（退出码 ' . $exit . '）：' . $this->firstErrorLine($output)),
            'data'   => [
                'exit'  => $exit,
                'packs' => $packs,
                'log'   => 'runtime/log/' . basename($logFile),
                'tail'  => self::tailOf($jobId, self::TAIL_BYTES, $type),
            ],
        ];
    }

    /**
     * 载荷 → 命令行参数（白名单翻译）
     *
     * @return string[] 参数数组（不含 php 与脚本路径）
     * @throws \InvalidArgumentException 任一取值越界
     */
    private function buildArgs(array $payload): array
    {
        $mode   = (string) ($payload['mode'] ?? 'all');
        $tier   = (string) ($payload['tier'] ?? 'dev');
        $flavor = (string) ($payload['flavor'] ?? 'debian');

        if (!in_array($mode, ['web', 'sqlite', 'all'], true)) {
            throw new \InvalidArgumentException('mode 只能是 web / sqlite / all');
        }
        if (!in_array($tier, ['dev', 'runtime'], true)) {
            throw new \InvalidArgumentException('tier 只能是 dev / runtime');
        }
        if (!in_array($flavor, ['debian', 'alpine'], true)) {
            throw new \InvalidArgumentException('flavor 只能是 debian / alpine');
        }

        $args = ['--mode=' . $mode, '--tier=' . $tier];
        if ($flavor === 'alpine') {
            $args[] = '--flavor=alpine';
        }

        if (isset($payload['port']) && $payload['port'] !== '') {
            $port = (int) $payload['port'];
            if ($port < 1024 || $port > 65535) {
                throw new \InvalidArgumentException('port 需在 1024~65535');
            }
            $args[] = '--port=' . $port;
        }

        // 配方路径只允许 docs/meta 下、且必须是已存在的 .php：既是白名单也堵住路径穿越
        $recipe = trim((string) ($payload['recipe'] ?? ''));
        if ($recipe !== '') {
            $normalized = str_replace('\\', '/', $recipe);
            if (!preg_match('#\Adocs/meta/[A-Za-z0-9_./-]+\.php\z#', $normalized) || strpos($normalized, '..') !== false) {
                throw new \InvalidArgumentException('recipe 只允许 docs/meta 下的 .php 相对路径');
            }
            $args[] = '--recipe=' . $normalized;
        }

        if (!empty($payload['skip_up'])) {
            $args[] = '--skip-up';
        }

        return $args;
    }

    /** 从输出里抽 `出包目录：dist/docker/<名字>`（对多形态会有多行） */
    private function parsePacks(string $output): array
    {
        $packs = [];
        if (preg_match_all('/出包目录：(\S+)/u', $output, $m)) {
            foreach ($m[1] as $p) {
                $p = trim($p);
                if ($p !== '' && !in_array($p, $packs, true)) {
                    $packs[] = $p;
                }
            }
        }

        return $packs;
    }

    /** 抽 `结论：通过 / 未通过`（每个形态一行） */
    private function parseConclusions(string $output): array
    {
        $out = [];
        if (preg_match_all('/结论：(通过|未通过)/u', $output, $m)) {
            foreach ($m[1] as $c) {
                if (!in_array($c, $out, true)) {
                    $out[] = $c;
                }
            }
        }

        return $out;
    }
}