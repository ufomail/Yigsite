<?php
/**
 * 站点线索通知
 * ============================================================================
 * 触发时机：前台表单提交成功、线索落库之后。
 * 通道：
 *   ① Webhook（企业微信群机器人 / 钉钉机器人 / 飞书机器人）—— 按域名自动选消息体；
 *   ② 邮件（PHP mail()，需要服务器已配置 sendmail / SMTP）。
 * 设计约束：
 *   - **绝不阻断提交**：任何通道失败只写日志，不影响访客看到"提交成功"；
 *   - 超时 2 秒：宁可漏一条通知，不能让访客卡在提交按钮上；
 *   - 配置为空 = 该通道关闭（站点未配置时不发）。
 *
 * @author guangtui
 */

namespace app\siteweb\service;

use data\model\Site;

class SiteNotify
{
    /** 单次 HTTP 超时（秒） */
    private const TIMEOUT = 2;

    /**
     * 推送一条新线索
     *
     * @param Site  $site 当前站点（读 notify_webhook / notify_email）
     * @param array $lead 线索数据（含 id/name/phone/email/content/source_url/utm_source 等）
     * @return array{webhook:?bool,email:?bool} null = 未配置
     */
    public static function lead(Site $site, array $lead): array
    {
        $result = ['webhook' => null, 'email' => null];
        $text   = self::text($site, $lead);

        $webhook = trim((string) ($site->notify_webhook ?? ''));
        if ($webhook !== '') {
            $result['webhook'] = self::post($webhook, self::payload($webhook, $text));
        }

        $emails = trim((string) ($site->notify_email ?? ''));
        if ($emails !== '') {
            $result['email'] = self::mail($emails, $site, $lead, $text);
        }

        self::log($site, $lead, $result, $webhook, $emails);

        return $result;
    }

    /**
     * 组织通知正文（纯文本，企业微信/钉钉/邮件通用）
     */
    private static function text(Site $site, array $lead): string
    {
        $utm = array_filter([
            (string) ($lead['utm_source'] ?? ''),
            (string) ($lead['utm_medium'] ?? ''),
            (string) ($lead['utm_campaign'] ?? ''),
        ], static fn ($v) => $v !== '');

        $lines = [
            '【新询盘】' . (string) ($site->name ?? ''),
            '姓名：' . (string) ($lead['name'] ?? ''),
            '电话：' . (string) ($lead['phone'] ?? ''),
        ];
        if (!empty($lead['email'])) {
            $lines[] = '邮箱：' . (string) $lead['email'];
        }
        $content = trim((string) ($lead['content'] ?? ''));
        if ($content !== '') {
            $lines[] = '留言：' . mb_substr($content, 0, 300);
        }
        $lines[] = '表单：' . (string) ($lead['form_key'] ?? 'contact');
        if (!empty($lead['source_url'])) {
            $lines[] = '页面：' . (string) $lead['source_url'];
        }
        if ($utm !== []) {
            $lines[] = '渠道：' . implode(' / ', $utm);
        }
        $lines[] = '时间：' . date('Y-m-d H:i:s');

        return implode("\n", $lines);
    }

    /**
     * 按 Webhook 域名选择消息体
     *
     * 企业微信 / 钉钉：{"msgtype":"text","text":{"content":"…"}}
     * 飞书：          {"msg_type":"text","content":{"text":"…"}}
     */
    private static function payload(string $url, string $text): array
    {
        if (str_contains($url, 'open.feishu.cn')) {
            return ['msg_type' => 'text', 'content' => ['text' => $text]];
        }

        return ['msgtype' => 'text', 'text' => ['content' => $text]];
    }

    /**
     * POST JSON（curl 优先，回落 stream），任何异常都吞掉
     */
    private static function post(string $url, array $payload): bool
    {
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($body === false) {
            return false;
        }

        try {
            if (function_exists('curl_init')) {
                $ch = curl_init($url);
                curl_setopt_array($ch, [
                    CURLOPT_POST           => true,
                    CURLOPT_POSTFIELDS     => $body,
                    CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
                    CURLOPT_TIMEOUT        => self::TIMEOUT,
                ]);
                $response = curl_exec($ch);
                $status   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);

                return $response !== false && $status >= 200 && $status < 300;
            }

            $ctx = stream_context_create([
                'http' => [
                    'method'        => 'POST',
                    'header'        => "Content-Type: application/json\r\n",
                    'content'       => $body,
                    'timeout'       => self::TIMEOUT,
                    'ignore_errors' => true,
                ],
            ]);

            return @file_get_contents($url, false, $ctx) !== false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 邮件通知（best-effort；服务器未配置 mail 时返回 false，不回滚线索）
     */
    private static function mail(string $emails, Site $site, array $lead, string $text): bool
    {
        $subject = '【新询盘】' . (string) ($site->name ?? '') . ' - ' . (string) ($lead['name'] ?? '');
        $host    = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        $headers = "From: no-reply@" . $host . "\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n";

        $ok = false;
        foreach (preg_split('/[,;，；\s]+/', $emails) ?: [] as $to) {
            $to = trim($to);
            if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            $ok = @mail($to, $subject, $text, $headers) || $ok;
        }

        return $ok;
    }

    /**
     * 通知日志（排障用；不含密钥）
     */
    private static function log(Site $site, array $lead, array $result, string $webhook, string $emails): void
    {
        $dir = rtrim(str_replace('\\', '/', root_path()), '/') . '/runtime/log';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        @file_put_contents(
            $dir . '/site-lead-notify.log',
            json_encode([
                't'       => date('c'),
                'site_id' => (int) ($site->id ?? 0),
                'lead_id' => (int) ($lead['id'] ?? 0),
                'webhook' => $webhook === '' ? 'off' : ($result['webhook'] ? 'ok' : 'fail'),
                'email'   => $emails === '' ? 'off' : ($result['email'] ? 'ok' : 'fail'),
            ], JSON_UNESCAPED_UNICODE) . "\n",
            FILE_APPEND | LOCK_EX
        );
    }
}
