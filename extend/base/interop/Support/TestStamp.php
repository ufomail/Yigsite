<?php
namespace base\interop\Support;

/**
 * 测试戳（2026-10-09 设计评审批次 B）
 *
 * ## 为什么有这个类
 *
 * `last_test`（varchar 200）把「成功与否 / 耗时 / 说明 / 时间」揉成**一行给人看的摘要**，
 * 后果是**无法用 SQL 统计**（"哪些接口最近连续失败""平均耗时"）：
 *
 * ```
 * 连通 404 / 285ms / 10-08 18:06
 * 失败 330ms / 换取令牌失败：HTTP 519 / 10-08 20:16
 * 成功 892ms / 23625 字节 / 10-08 17:57:08     ← 时间格式还不一致
 * ```
 *
 * 批次 B 已为 `interop_connection` / `interop_auth` / `interop_api` 各补 4 列
 * （`last_test_at` / `last_test_ms` / `last_test_ok` / `last_test_msg`），本类负责统一写出。
 *
 * ## 两个入口
 *
 *   · {@see fromSummary()} —— 从既有摘要解析。**兼容存量写法**，且**回填脚本复用同一实现**；
 *   · {@see of()}          —— 结构化直填。**新代码推荐**，不必再解析字符串。
 *
 * 两者都过 {@see sanitize()} 脱敏（口径同 `InteropException`：消息里不得出现令牌/密钥/请求体）。
 */
final class TestStamp
{
    /**
     * 从摘要解析出 4 列（**解析失败只填 msg，绝不抛** —— 戳记是附属信息，不该影响主流程）
     *
     * @param string $summary 形如 `连通 200 / 312ms / 10-08 18:20`
     */
    public static function fromSummary(string $summary): array
    {
        $summary = trim($summary);
        $at  = time();
        $ms  = 0;
        $ok  = false;
        $msg = $summary;

        // 首词判定成败；**首词与 ms 之间的描述也要留下**（如 `404`、`DNS 解析失败`）——
        // 那是排障最需要的信息，首版把它丢了（实测 `连通 404 / 285ms / …` 的 404 消失）
        if (preg_match('/^(成功|失败|连通|不通)\s+(?:(.*?)\s+)?(\d+)ms\s*\/\s*(.*)$/u', $summary, $m)) {
            $ok     = in_array($m[1], ['成功', '连通'], true);
            $ms     = (int) $m[3];
            $prefix = trim((string) ($m[2] ?? ''), " /\t");
            $rest   = trim((string) $m[4]);

            // 结尾时间：`说明 / 10-08 18:06[:ss]` **或整段就是时间**（如 `连通 200 / 312ms / 10-08 18:20`）
            if (preg_match('/^(?:(.*?)\s*\/\s*)?(\d{2})-(\d{2}) (\d{2}):(\d{2})(?::(\d{2}))?$/u', $rest, $t)) {
                $msg = trim((string) ($t[1] ?? ''));
                // ⚠ mktime(hour, minute, second, **month, day**, year) —— 顺序写错会静默得到错误日期
                //   （首版把月/日传反，实测解析成"今天"，已由 runtime/_i05_stamp.php 抓到）
                $ts  = mktime((int) $t[4], (int) $t[5], (int) ($t[6] ?? 0), (int) $t[2], (int) $t[3], (int) date('Y'));
                $at  = $ts > 0 ? $ts : $at;
            } else {
                $msg = $rest;
            }

            // 把"首词与 ms 之间的描述"并回说明（两段都有时用 ` / ` 连）
            $msg = trim($prefix . ($prefix !== '' && $msg !== '' ? ' / ' : '') . $msg);
            if ($msg === '') {
                $msg = '（无说明）';   // 只有首词+耗时+时间时留占位，避免空串
            }
        }

        return self::of($ok, $ms, $msg, $summary, $at);
    }

    /**
     * 结构化直填（**新代码推荐**）
     *
     * @param bool        $ok      是否成功
     * @param int         $ms      耗时毫秒
     * @param string      $msg     说明（会脱敏）
     * @param string|null $summary 展示用摘要；**传 null 则不写该列**（不覆盖原值）
     * @param int|null    $at      时间戳；默认 now
     */
    public static function of(bool $ok, int $ms, string $msg, ?string $summary = null, ?int $at = null): array
    {
        $out = [
            'last_test_at'  => $at ?? time(),
            'last_test_ms'  => max(0, $ms),
            'last_test_ok'  => $ok ? 1 : 0,
            'last_test_msg' => self::sanitize($msg),
        ];
        if ($summary !== null) {
            $out['last_test'] = self::sanitize($summary, 200);
        }
        return $out;
    }

    /**
     * 脱敏：抹掉常见凭据形态（**口径同 `InteropException`** —— 消息里不得出现令牌/密钥/请求体）
     *
     * 覆盖两类：
     *   · **query / 表单**形态：`token=`、`access_token=`、`appKey=`、`client_secret=`、`password=`、`sign=`…
     *   · **请求头**形态：`Authorization: …`、`Bearer …`、`app-token: …`、`x-acs-dingtalk-access-token: …`
     *
     * 注意：只替换**值**、保留键名，便于排障时仍能看出"这里原本有个令牌"。
     *
     * @param int|null $max 截断长度（`last_test` 列是 varchar(200)，写它时传 200）
     */
    public static function sanitize(string $text, ?int $max = null): string
    {
        $patterns = [
            // query / 表单：key=value（**长键名在前**，否则 `access_token=` 会被裸 `token` 抢先只吃掉尾段）
            '/((?:access_?token|refresh_?token|id_?token|token|app_?key|app_?secret|client_?secret|client_?id|secret|password|passwd|pwd|signature|sign|api_?key)=)([^&\s]+)/iu',
            // 请求头：Authorization: xxx [yyy]
            '/(authorization\s*:\s*)([^\r\n]+)/iu',
            // Bearer 令牌
            '/(bearer\s+)([A-Za-z0-9._\-]+)/iu',
            // 厂商自定义令牌头
            '/((?:app-token|access-token|x-acs-dingtalk-access-token|app_token)\s*:\s*)([^\s,;]+)/iu',
        ];
        $text = (string) preg_replace($patterns, '$1***', $text);

        if ($max !== null && mb_strlen($text) > $max) {
            $text = mb_substr($text, 0, $max);
        }
        return $text;
    }
}
