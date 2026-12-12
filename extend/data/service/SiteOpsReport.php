<?php
/**
 * 站点运营报表数据（2026-12-11）
 * ============================================================================
 * 给后台首页 / CLI 报表提供两组聚合数据：
 *
 *   ① leadSources()  线索来源转化：按 UTM 来源聚合总数、待处理、已联系、已成交、无效与成交率；
 *   ② siteHealth()   按站健康分聚合：逐站调用 `SiteApiService::audit()`，汇总 ok/warning/error
 *                    与均分，并缓存到 `runtime/report/site-health.json`（默认 5 分钟），
 *                    避免每次打开后台都把 20+ 站点全量巡检一遍。
 *
 * 口径：
 *   · 线索只统计 `delete_time IS NULL`；时间窗按 `create_time`（int 时间戳）；
 *   · 未填 UTM 的线索归入「未标记（自然/直接）」——不猜渠道；
 *   · 健康分只算 `status=1` 且未删除的站点（停用/回收站不参与，避免长期拖低均分）；
 *   · 巡检本身是只读的（不写业务表），缓存只是性能手段，删掉缓存文件即可强制重算。
 *
 * @author guangtui
 */

namespace data\service;

use app\api\service\SiteApiService;
use base\SiteDeployPolicy;
use data\model\Site;
use think\facade\Db;

final class SiteOpsReport
{
    /** 健康分缓存文件（相对仓库根） */
    private const HEALTH_CACHE = 'runtime/report/site-health.json';

    /** 缓存有效期（秒） */
    public const HEALTH_TTL = 300;

    /**
     * 线索来源转化（近 N 天）
     *
     * @param int $days  统计天数（默认 30）
     * @param int $limit 最多返回多少来源（默认 12）
     * @return array{since:string,days:int,rows:array,total:array}
     */
    public static function leadSources(int $days = 30, int $limit = 12): array
    {
        $days  = max(1, $days);
        $since = time() - $days * 86400;

        $rows = Db::name('site_form_entry')
            ->whereNull('delete_time')
            ->where('create_time', '>=', $since)
            // NULL 与空串都归入「未标记」：否则 GROUP BY 会把同一含义拆成两行
            ->field("COALESCE(NULLIF(utm_source, ''), '') AS src,
                COUNT(*) AS total,
                SUM(status = 0) AS pending,
                SUM(status = 1) AS contacted,
                SUM(status = 2) AS won,
                SUM(status = 3) AS invalid")
            ->group('src')
            ->order('total desc')
            ->limit($limit)
            ->select()
            ->toArray();

        $out   = [];
        $total = ['total' => 0, 'pending' => 0, 'contacted' => 0, 'won' => 0, 'invalid' => 0];
        foreach ($rows as $row) {
            $one = [
                'source'    => trim((string) $row['src']) !== '' ? (string) $row['src'] : '未标记（自然/直接）',
                'total'     => (int) $row['total'],
                'pending'   => (int) $row['pending'],
                'contacted' => (int) $row['contacted'],
                'won'       => (int) $row['won'],
                'invalid'   => (int) $row['invalid'],
            ];
            $one['rate'] = self::conversionRate($one['won'], $one['total']);
            foreach ($total as $k => $v) {
                $total[$k] += $one[$k];
            }
            $out[] = $one;
        }
        $total['rate'] = self::conversionRate($total['won'], $total['total']);

        return [
            'since' => date('Y-m-d', $since),
            'days'  => $days,
            'rows'  => $out,
            'total' => $total,
        ];
    }

    /**
     * 按站健康分聚合（带文件缓存）
     *
     * @param bool $refresh 忽略缓存强制重算
     * @return array{generated_at:string,cached:bool,ttl:int,summary:array,sites:array}
     */
    public static function siteHealth(bool $refresh = false): array
    {
        $file = rtrim(str_replace('\\', '/', root_path()), '/') . '/' . self::HEALTH_CACHE;
        if (!$refresh && is_file($file) && (time() - (int) filemtime($file)) < self::HEALTH_TTL) {
            $cached = json_decode((string) file_get_contents($file), true);
            if (is_array($cached) && isset($cached['summary'])) {
                $cached['cached'] = true;

                return $cached;
            }
        }

        $sites = Db::name('site')
            ->whereNull('delete_time')
            ->where('status', 1)
            ->field('id,code,name')
            ->order('sortid asc,id asc')
            ->select()
            ->toArray();

        $rows = [];
        $excluded = 0;
        foreach ($sites as $row) {
            // 部署排除清单里的站点（线上已下架 / 本地演示载体）不参与健康分，
            // 否则长期低分会把在产站点的均分掩盖掉（P0-2 口径，2026-12-11）
            if (SiteDeployPolicy::isExcluded((string) $row['code'])) {
                $excluded++;
                continue;
            }
            $site = Site::find($row['id']);
            if ($site === null) {
                continue;
            }
            try {
                $audit = SiteApiService::audit($site);
            } catch (\Throwable $e) {
                $rows[] = [
                    'code' => (string) $row['code'], 'name' => (string) $row['name'],
                    'score' => 0, 'level' => 'error', 'errors' => 1, 'warnings' => 0,
                    'top' => ['AUDIT_FAILED'],
                ];
                continue;
            }
            $codes = [];
            $errors = $warnings = 0;
            foreach ((array) ($audit['issues'] ?? []) as $issue) {
                if (($issue['level'] ?? '') === 'error') {
                    $errors++;
                } elseif (($issue['level'] ?? '') === 'warning') {
                    $warnings++;
                }
                $code = (string) ($issue['code'] ?? '');
                if ($code !== '') {
                    $codes[$code] = ($codes[$code] ?? 0) + 1;
                }
            }
            arsort($codes);
            $rows[] = [
                'code'     => (string) $row['code'],
                'name'     => (string) $row['name'],
                'score'    => (int) ($audit['score'] ?? 0),
                'level'    => (string) ($audit['level'] ?? 'warning'),
                'errors'   => $errors,
                'warnings' => $warnings,
                'top'      => array_slice(array_keys($codes), 0, 3),
            ];
        }

        usort($rows, static fn(array $a, array $b): int => $a['score'] <=> $b['score']);

        $summary = ['total' => count($rows), 'ok' => 0, 'warning' => 0, 'error' => 0, 'avg' => 0, 'excluded' => $excluded];
        $sum = 0;
        foreach ($rows as $r) {
            $sum += (int) $r['score'];
            if (($r['level'] ?? '') === 'ok') {
                $summary['ok']++;
            } elseif (($r['level'] ?? '') === 'error') {
                $summary['error']++;
            } else {
                $summary['warning']++;
            }
        }
        $summary['avg'] = $rows === [] ? 0 : (int) round($sum / count($rows));

        $result = [
            'generated_at' => date('Y-m-d H:i:s'),
            'cached'       => false,
            'ttl'          => self::HEALTH_TTL,
            'summary'      => $summary,
            'sites'        => $rows,
        ];

        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        @file_put_contents($file, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), LOCK_EX);

        return $result;
    }

    /** 成交率（0~1，保留三位；总数为 0 时返回 0.0，不造百分比） */
    public static function conversionRate(int $won, int $total): float
    {
        if ($total <= 0) {
            return 0.0;
        }

        return round(max(0, $won) / $total, 3);
    }
}
