<?php

namespace base;

use think\console\Command;
use think\console\Input;
use think\facade\Db;

/**
 * CLI 命令执行日志记录器（2026-09-06）
 *
 * 为 sys/cli 及未来 CLI 应用的所有命令提供统一命令日志：命令基类（app\sys\command\CommandBase
 * 与各 CLI 应用 command/Base.php）在 run() 中对 execute 结果/异常调用本记录器，写入 cd_log：
 *   - application_name = 命令类所在应用目录（app\{app_dir}\command，如 sys / cli）
 *   - controller_name  = 命令 setName 符号（如 table:list / cli:menu；取不到回退类短名）
 *   - action_name      = 子命令参数（argument action/sub，如 list/add/edit…）
 *   - url              = 'cli:{symbol}'（CLI 无 HTTP url 时的可辨识占位）
 *   - content          = 命令 arguments/options 摘要 JSON（敏感键 password/secret/token 等置 ***）
 *   - errmsg           = 命令抛异常时记录异常消息（成功为 NULL，见 menu84「日志表」type=2 语义）
 *   - ip / useragent   = 空（CLI 无请求上下文）
 *   - type             = 2（操作，与 DoLog/ApiLog 同档；如需"命令"独立枚举另行扩展）
 * 记录失败一律静默：日志绝不影响命令执行与退出码。
 */
class CliLog
{
    /** 键名包含即脱敏的参数片段 */
    private const SENSITIVE = ['password', 'pwd', 'secret', 'token', 'key', 'authorization', 'cookie'];

    /**
     * 记录一次命令执行
     * @param Command   $cmd  已执行的命令实例
     * @param Input     $input 命令输入
     * @param \Throwable|null $err 命令抛出的异常（成功为 null）
     *
     * 注（2026-11-17）：异常类型必须带前导 `\`——本类在 `base` 命名空间下，
     * 写成 `Throwable` 会被解析成 `base\Throwable`（不存在的类），phpstan 判 invalid type。
     */
    public static function record(Command $cmd, Input $input, ?\Throwable $err = null): void
    {
        try {
            // 类命名空间推导应用目录：app\sys\command\Foo → sys
            $appDir = '';
            if (preg_match('#^app\\\\([^\\\\]+)\\\\command\\\\#', get_class($cmd), $mm)) {
                $appDir = $mm[1];
            }

            $symbol = (string) $cmd->getName();
            if ($symbol === '') {
                $symbol = (new \ReflectionClass($cmd))->getShortName();
            }

            // 子命令名（sys 命令 argument 名为 sub；cli/业务 CLI 为 action）
            $action = '';
            foreach (['action', 'sub'] as $argName) {
                if ($input->hasArgument($argName)) {
                    $av = $input->getArgument($argName);
                    if ($av !== null && (string) $av !== '') {
                        $action = (string) $av;
                        break;
                    }
                }
            }

            // 参数摘要：arguments 全量 + 显式传入（非默认值）的 options
            $parts = [];
            $args = $input->getArguments();
            if (is_array($args)) {
                foreach ($args as $k => $v) {
                    // 跳过命令名与子命令参数（action/sub 值已记入 action_name），param/id 等保留
                    if (in_array($k, ['command', 'action', 'sub'], true)) {
                        continue;
                    }
                    self::appendParam($parts, (string) $k, $v);
                }
            }
            $opts = $input->getOptions();
            if (is_array($opts)) {
                foreach ($opts as $k => $v) {
                    // 只记"被显式给定"的值：跳过未传(默认 null)、布尔 false、空数组等
                    if ($v === null || $v === false || $v === [] || $v === '') {
                        continue;
                    }
                    self::appendParam($parts, (string) $k, $v);
                }
            }

            $content = json_encode($parts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($content)) {
                $content = '';
            } elseif (mb_strlen($content) > 2000) {
                $content = mb_substr($content, 0, 2000);
            }

            \base\PkGen::insert('log', [
                'application_name' => $appDir !== '' ? $appDir : 'cli',
                'controller_name'  => $symbol,
                'action_name'      => $action,
                'username'         => '',
                'url'              => 'cli:' . $symbol,
                'ip'               => '',
                'useragent'        => '',
                'content'          => $content,
                'errmsg'           => $err !== null ? (string) $err->getMessage() : null,
                'create_time'      => time(),
                'type'             => 2,
            ]);
        } catch (\Throwable $ignore) {
            // 日志失败静默，不影响命令执行
        }
    }

    /**
     * 组装参数段：敏感键置 ***、对象/资源摘要、数组递归、超长截断
     */
    private static function appendParam(array &$parts, string $key, $value): void
    {
        foreach (self::SENSITIVE as $s) {
            if (stripos($key, $s) !== false) {
                $parts[$key] = '***';
                return;
            }
        }
        if (is_object($value) || is_resource($value)) {
            $parts[$key] = '(object)';
        } elseif (is_array($value)) {
            $sub = [];
            foreach ($value as $k2 => $v2) {
                self::appendParam($sub, (string) $k2, $v2);
            }
            $parts[$key] = $sub;
        } elseif (is_bool($value)) {
            $parts[$key] = $value ? 1 : 0;
        } elseif ($value === null) {
            $parts[$key] = '';
        } else {
            $s = (string) $value;
            $parts[$key] = mb_strlen($s) > 500 ? mb_substr($s, 0, 500) . '…' : $s;
        }
    }
}
