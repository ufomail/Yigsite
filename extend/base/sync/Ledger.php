<?php

namespace base\sync;

use data\model\SyncLog;

/**
 * 同步台账（`cd_sync_log`）：**每次同步动作一行**
 *
 * 与内核 `cd_interop_log` 的分工（两层观测，别混）：
 *   - `cd_interop_log`：**单次 HTTP 调用**的流水（内核写，含签名/重试/脱敏后的出入参）；
 *   - `cd_sync_log`（本表）：**业务语义**的动作（哪条契约、哪个方向、哪条本地记录、结果与尝试次数）。
 *   排障顺序：先看本表定位"哪条记录、什么动作、几次尝试"，再拿 `job_id` 去内核流水看那次调用的原始细节。
 *
 * 结果口径：`result` 1=成功 / 2=失败 / 3=跳过（如"外部无此记录""本地已是最新"这类正常跳过）。
 *
 * @author guangtui
 */
final class Ledger
{
    public const OK = 1;
    public const FAIL = 2;
    public const SKIP = 3;

    /**
     * 写一行台账（**永不抛异常** —— 台账写失败不该把同步本身搞失败）
     *
     * @param array $data object_id/direction/action/job_id/local_pk/ext_id/result/hint/http_code/ms/attempt/payload_digest
     */
    public static function write(array $data): string
    {
        try {
            $now = time();
            $m   = new SyncLog();
            $m->save([
                'object_id'      => (string) ($data['object_id'] ?? ''),
                'direction'      => (int) ($data['direction'] ?? Contract::DIR_PULL),
                'action'         => mb_substr((string) ($data['action'] ?? ''), 0, 32),
                'job_id'         => mb_substr((string) ($data['job_id'] ?? ''), 0, 32),
                'local_pk'       => mb_substr((string) ($data['local_pk'] ?? ''), 0, 64),
                'ext_id'         => mb_substr((string) ($data['ext_id'] ?? ''), 0, 128),
                'result'         => (int) ($data['result'] ?? self::OK),
                'hint'           => mb_substr((string) ($data['hint'] ?? ''), 0, 255),
                'http_code'      => (int) ($data['http_code'] ?? 0),
                'ms'             => (int) ($data['ms'] ?? 0),
                'attempt'        => max(1, (int) ($data['attempt'] ?? 1)),
                'payload_digest' => mb_substr((string) ($data['payload_digest'] ?? ''), 0, 64),
                'create_time'    => $now,
            ]);

            return (string) $m->getKey();
        } catch (\Throwable $e) {
            // 台账是"观测"，不该成为失败源：吞掉异常，但留一条系统日志便于追查
            \think\facade\Log::error('[sync] 台账写入失败：' . $e->getMessage());

            return '';
        }
    }

    /** 请求/载荷指纹（幂等键与"同载荷是否变化"判定都用它） */
    public static function digest(array $payload): string
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE);

        return substr(hash('sha256', (string) $json), 0, 32);
    }
}
