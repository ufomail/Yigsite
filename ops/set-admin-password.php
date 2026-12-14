<?php
/**
 * 重置后台账号口令（运维用）
 *
 * 用法：
 *   php ops/set-admin-password.php <新口令> [--user=admin]
 *
 * 说明：
 * - 明文只从命令行传入，脚本与仓库里不保存任何口令；
 * - 哈希口径与登录校验一致（pwd_make → bcrypt），并顺手清掉 pwd_reset 强制改密标记；
 * - 结尾用 password_verify 回验，避免「写进去了但登不上」。
 */
declare(strict_types=1);

$root = is_file(__DIR__ . '/vendor/autoload.php') ? __DIR__ : dirname(__DIR__);
require $root . '/vendor/autoload.php';

$plain = $argv[1] ?? '';
$user  = 'admin';
foreach (array_slice($argv, 2) as $arg) {
    if (str_starts_with($arg, '--user=')) {
        $user = substr($arg, 7);
    }
}

if ($plain === '') {
    fwrite(STDERR, "用法：php ops/set-admin-password.php <新口令> [--user=admin]\n");
    exit(2);
}
if (strlen($plain) < 6) {
    fwrite(STDERR, "口令至少 6 位\n");
    exit(2);
}

$app = new \think\App();
$app->initialize();

use think\facade\Db;

$row = Db::name('user')->where('user', $user)->find();
if (!$row) {
    fwrite(STDERR, "账号不存在：{$user}\n");
    exit(2);
}

$hash = \pwd_make($plain);

Db::name('user')->where('user_id', $row['user_id'])->update([
    'pwd'       => $hash,
    'pwd_reset' => 0,
    'status'    => 1,
]);

$check  = Db::name('user')->where('user', $user)->find();
$passed = \pwd_verify($plain, (string) $check['pwd']);

printf("账号        : %s（%s）\n", $user, $row['name']);
printf("哈希前缀    : %s\n", substr((string) $check['pwd'], 0, 7));
printf("pwd_reset   : %s\n", (string) $check['pwd_reset']);
printf("回验结果    : %s\n", $passed ? '通过（能用新口令登录）' : '失败');

exit($passed ? 0 : 1);
