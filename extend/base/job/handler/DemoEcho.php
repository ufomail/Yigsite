<?php
namespace base\job\handler;

use base\job\Handler;

/**
 * 回显任务（**内置冒烟载体**，不写任何业务数据）
 *
 * 用途：验证"提交 → 排队 → 被抢到 → 执行成功"这条链路，以及联调期确认 worker 真的在跑。
 * 载荷原样进结果，因此可以从 `cd_job.result_msg` 里看出"worker 读到的载荷是什么"。
 *
 * | 载荷键 | 作用 |
 * |--------|------|
 * | `msg`  | 自定义回显文案 |
 * | `fail` | 传 `true` 则本次失败（用来演示"失败也走统一收口"） |
 *
 * @author guangtui
 */
final class DemoEcho implements Handler
{
    public function handle(array $payload, array $job): array
    {
        if (!empty($payload['fail'])) {
            return ['status' => '01', 'msg' => '按载荷要求失败（demo.echo 的 fail=true）'];
        }

        return [
            'status' => '00',
            'msg'    => sprintf(
                '回显：%s｜第 %d 次尝试｜worker=%s',
                (string) ($payload['msg'] ?? '（空载荷）'),
                (int) ($job['attempt'] ?? 0) + 1,
                (string) ($job['worker'] ?? '-')
            ),
            'data' => $payload,
        ];
    }
}
