<?php

namespace app\cli\command;

use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\console\Table;

/**
 * CLI 命令基类
 * 提供统一的输出格式（表格、键值对、成功/失败提示）
 * 新建 CLI 应用时复制为 app/{app_dir}/command/Base.php
 */
class Base extends Command
{
    /**
     * 以表格形式输出二维数组
     * @param array $headers 表头 ['ID', '名称', ...]
     * @param array $rows    数据行 [['id'=>1, 'name'=>'...'], ...]
     * @param Output $output
     */
    protected function formatTable(array $headers, array $rows, Output $output): void
    {
        $table = new Table();
        $table->setHeader($headers);
        foreach ($rows as $row) {
            $table->addRow(array_values($row));
        }
        $output->writeln($table->render());
    }

    /**
     * 以键值对形式输出单条记录
     * @param array $data ['字段名' => '值', ...]
     */
    protected function formatDetail(array $data, Output $output): void
    {
        $maxKeyLen = 0;
        foreach ($data as $key => $val) {
            $len = mb_strlen($key);
            if ($len > $maxKeyLen) $maxKeyLen = $len;
        }
        foreach ($data as $key => $val) {
            $padding = str_repeat(' ', $maxKeyLen - mb_strlen($key) + 2);
            $output->writeln("<info>{$key}</info>{$padding}{$val}");
        }
    }

    /**
     * 输出成功提示
     */
    protected function success(string $msg, Output $output): void
    {
        $output->writeln("<info>✓ {$msg}</info>");
    }

    /**
     * 输出错误提示
     */
    protected function error(string $msg, Output $output): void
    {
        $output->writeln("<error>✗ {$msg}</error>");
    }

    /**
     * 判定是否输出 JSON（--json 选项）。AI agent 消费用：输出稳定信封，不解析中文表格。
     */
    protected function isJson(Input $input): bool
    {
        return (bool) $input->getOption('json');
    }

    /**
     * 输出统一 JSON 信封（对齐 gtsys 信封契约子集）
     * {command, action, ok, exit_code, error, data}
     */
    protected function jsonOut(Output $output, string $action, bool $ok, string $error, array $data = []): void
    {
        // 0 时间戳归一（2026-11-01）：ThinkPHP 的 `Model::toArray()` 会把 int 0 的 `*_time`
        // 格式化成 `1970-01-01 08:00:00`（东八区），CLI 原样输出会让人/agent 误读成
        // "该记录创建于 1970"。口径：1970 年的时间字段一律输出 null（= 从未发生）。
        $data = $this->normalizeZeroTimes($data);
        $output->writeln(json_encode([
            'command'   => $this->getName(),
            'action'    => $action,
            'ok'        => $ok,
            'exit_code' => $ok ? 0 : 1,
            'error'     => $error,
            'data'      => $data,
        ], JSON_UNESCAPED_UNICODE));
    }

    /**
     * 递归把「1970 年的时间字段」置 null
     *
     * 只动 `*_time` 键，且值必须是完整的 1970-01-01 日期串 —— 避免误伤正常历史数据
     * （如真的在 1970 年建的测试数据，本项目不可能存在）。
     */
    private function normalizeZeroTimes(array $data): array
    {
        foreach ($data as $k => $v) {
            if (is_array($v)) {
                $data[$k] = $this->normalizeZeroTimes($v);
                continue;
            }
            if (is_string($v)
                && str_ends_with((string) $k, '_time')
                && preg_match('/^1970-01-01[ T]\d{2}:\d{2}:\d{2}$/', $v)) {
                $data[$k] = null;
            }
        }
        return $data;
    }

    /**
     * 统一响应出口：--json 时输出信封；否则文本（textFn 闭包优先，缺省 success/error）。
     *
     * @param Input    $input
     * @param Output   $output
     * @param string   $action 子命令名（如 list/add/show）
     * @param bool     $ok     成功与否（决定 exit_code 与 error 字段）
     * @param string   $msg    文本分支消息 / json error 内容
     * @param array    $data   json data 内容
     * @param ?\Closure $textFn 文本分支自定义输出（如 formatTable/formatDetail），null 走 success/error
     */
    protected function respond(Input $input, Output $output, string $action, bool $ok, string $msg, array $data = [], ?\Closure $textFn = null): int
    {
        if ($this->isJson($input)) {
            $this->jsonOut($output, $action, $ok, $ok ? '' : $msg, $data);
            return $ok ? 0 : 1;
        }
        if ($textFn !== null) {
            $textFn();
            return $ok ? 0 : 1;
        }
        $ok ? $this->success($msg, $output) : $this->error($msg, $output);
        return $ok ? 0 : 1;
    }
}