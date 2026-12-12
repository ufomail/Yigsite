<?php
$commands = [];

// 自动加载 CLI 应用生成的命令（app/*/command/register.php）
foreach (glob('app/*/command/register.php') as $file) {
    $appCommands = include $file;
    $commands = array_merge($commands, $appCommands);
}

return ['commands' => $commands];