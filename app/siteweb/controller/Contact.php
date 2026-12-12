<?php
/**
 * 前台表单提交控制器
 * ============================================================================
 * 统一响应：{status:'00' 成功 / '01' 失败, msg}
 * 站点归属只取当前解析出的 site（不接收前端传的 site_id），防跨站写入。
 *
 * @author guangtui
 */

namespace app\siteweb\controller;

use data\model\SiteFormEntry;
use think\facade\Cache;
use app\siteweb\service\SiteNotify;

class Contact extends Base
{
    /** 同一 IP 每小时最多提交次数（防脚本灌库） */
    private const RATE_LIMIT = 10;

    /** 表单最短填写时长（秒）：比这快基本是脚本 */
    private const MIN_SECONDS = 2;

    /**
     * 提交询价/联系表单
     *
     * 防垃圾三件套（2026-12-01）：
     *   ① 蜜罐 `_hp`：真人看不到该字段，有值即**静默丢弃**（返回成功，不给脚本试探信号）；
     *   ② 最短填写时长 `_t`：从页面渲染到提交不足 2 秒、或超过 2 小时，一律拒绝；
     *   ③ 同 IP 限流：每小时 10 次（`Cache` 计数，无需额外表）。
     *
     * @return \think\response\Json
     */
    public function submit()
    {
        // ① 蜜罐：填了就当机器人，静默成功（不落库、不报错）
        if (trim((string) input('post._hp', '')) !== '') {
            return json(['status' => '00', 'msg' => '提交成功，我们会尽快与您联系']);
        }

        // ② 填写时长：太快/太旧都拒
        $started = (int) input('post._t', 0);
        $now     = time();
        if ($started <= 0 || ($now - $started) < self::MIN_SECONDS || ($now - $started) > 7200) {
            return $this->reject('提交过快，请稍后再试');
        }

        // ③ 同 IP 限流
        $rateKey = 'site_form_rate:' . md5((string) request()->ip());
        $hits    = (int) Cache::get($rateKey, 0);
        if ($hits >= self::RATE_LIMIT) {
            return $this->reject('提交过于频繁，请稍后再试');
        }
        Cache::set($rateKey, $hits + 1, 3600);

        $name    = trim((string) input('post.name', ''));
        $phone   = trim((string) input('post.phone', ''));
        $email   = trim((string) input('post.email', ''));
        $content = trim((string) input('post.content', ''));
        $formKey = trim((string) input('post.form_key', 'contact'));

        if ($name === '' || $phone === '') {
            return $this->reject('请填写姓名和联系电话');
        }

        if (mb_strlen($name) > 50 || mb_strlen($phone) > 32 || mb_strlen($content) > 2000) {
            return $this->reject('内容超出长度限制');
        }

        // 来源归因（2026-12-02）：前端隐藏字段优先，缺省回落到当前 URL / Referer 请求头。
        // 全部截断到列宽，避免恶意超长参数撑爆日志或触发 SQL 报错。
        $sourceUrl = $this->clip(input('post.source_url', ''), 255);
        if ($sourceUrl === '') {
            $sourceUrl = $this->clip((string) request()->url(true), 255);
        }
        $referrer = $this->clip(input('post.referrer', ''), 255);
        if ($referrer === '') {
            $referrer = $this->clip((string) request()->header('referer', ''), 255);
        }

        $lead = SiteFormEntry::create([
            'site_id'      => $this->site->id,
            'form_key'     => $formKey !== '' ? $formKey : 'contact',
            'name'         => $name,
            'phone'        => $phone,
            'email'        => $email,
            'content'      => $content,
            'source_url'   => $sourceUrl,
            'referrer'     => $referrer,
            'utm_source'   => $this->clip(input('post.utm_source', ''), 100),
            'utm_medium'   => $this->clip(input('post.utm_medium', ''), 100),
            'utm_campaign' => $this->clip(input('post.utm_campaign', ''), 150),
            'ip'           => $this->clip((string) request()->ip(), 45),
            'status'       => 0,
            'create_time'  => time(),
        ]);

        // 通知失败不影响提交结果：SiteNotify 内部已吞异常并写日志
        try {
            SiteNotify::lead($this->site, $lead->toArray());
        } catch (\Throwable $e) {
            // 兜底：即使服务类本身出错，也不能让访客看到 500
            @file_put_contents(
                rtrim(str_replace('\\', '/', root_path()), '/') . '/runtime/log/site-lead-notify.log',
                json_encode(['t' => date('c'), 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE) . "\n",
                FILE_APPEND | LOCK_EX
            );
        }

        return json(['status' => '00', 'msg' => '提交成功，我们会尽快与您联系']);
    }

    /**
     * 截断并清理来源字段：去标签、去控制字符、按列宽截断
     *
     * @param mixed $value
     * @param int   $max
     * @return string
     */
    private function clip($value, int $max): string
    {
        $value = trim(strip_tags((string) $value));
        $value = (string) preg_replace('/[\x00-\x1F\x7F]+/u', '', $value);
        // 全局输入过滤 html_in 会把 & 转成 &amp;；落库/推送前还原，避免 URL 变形
        $value = html_out($value);

        return mb_substr($value, 0, $max);
    }

    /**
     * 统一拒绝出口（2026-12-01）：记一条失败日志再返回
     *
     * 为什么要记：表单被拒时访客只看到一句提示，运营完全不知道"最近是不是被刷了"。
     * 日志交给 `tools/site-404-report.php` 聚合展示。
     *
     * @param string $msg 给访客的提示
     * @return \think\response\Json
     */
    private function reject(string $msg)
    {
        $logDir = rtrim(str_replace('\\\\', '/', root_path()), '/') . '/runtime/log';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0755, true);
        }
        @file_put_contents(
            $logDir . '/site-form-fail.log',
            json_encode([
                't'      => date('c'),
                'site'   => (int) ($this->site->id ?? 0),
                'reason' => $msg,
                'ip'     => (string) request()->ip(),
            ], JSON_UNESCAPED_UNICODE) . "\n",
            FILE_APPEND | LOCK_EX
        );

        return json(['status' => '01', 'msg' => $msg]);
    }
}