<?php
/**
 * 站点发布快照与回滚
 * ============================================================================
 * 为什么用文件而不是建表：
 *   快照是"某一次发布的完整站点数据"，体积随内容数增长（实测 300+ 内容约 1–2 MB），
 *   放进业务表会让 cd_* 元数据与备份体积失控；发布记录本来就是运维事实，
 *   与 api 既有的 `runtime/api/publish/{site}.json` 同一口径。
 *
 * 目录：runtime/api/releases/{siteId}/
 *   {id}.json       完整快照（site + pages + blocks + placements + contents + categories + menus + css + js）
 *   {id}.meta.json  列表用元信息（避免列表页把每个几 MB 的快照都读一遍）
 *
 * 回滚语义：
 *   - 回滚前**自动再拍一张**当前状态（备注"回滚前自动备份"），回滚错了还能回来；
 *   - 事务内整体替换该站点的页面/区块/放置/内容/分类/菜单/CSS/JS，保留主键，关系不断；
 *   - 站点行只恢复展示与内容相关字段；状态、到期、负责人、通知配置不随快照回退。
 *
 * @author guangtui
 */

namespace data\service;

use data\model\Site;
use data\model\SiteBlock;
use data\model\SiteBlockPlacement;
use data\model\SiteContent;
use data\model\SiteContentCategory;
use data\model\SiteCss;
use data\model\SiteJs;
use data\model\SiteMenu;
use data\model\SitePage;
use think\facade\Db;
use utils\site\SiteCache;

class SiteReleaseService
{
    /** 快照格式版本：结构变更时递增，回滚时拒绝不认识的版本 */
    private const FORMAT = 1;

    /** 单站点保留的快照数量（含自动备份） */
    private const KEEP = 20;

    /** 参与快照/回滚的子表：模型类 => 说明 */
    private const TABLES = [
        SitePage::class            => 'pages',
        SiteBlock::class           => 'blocks',
        SiteContent::class         => 'contents',
        SiteContentCategory::class => 'categories',
        SiteMenu::class            => 'menus',
        SiteCss::class             => 'css',
        SiteJs::class              => 'js',
    ];

    /** 站点行里允许随快照回退的字段（不含 status/expire_at/owner_id/通知配置） */
    private const SITE_FIELDS = [
        'name', 'theme_code', 'layout_key', 'default_lang', 'logo', 'phone', 'email',
        'address', 'icp', 'seo_title', 'seo_keywords', 'seo_description', 'sortid',
    ];

    /**
     * 拍一张快照
     *
     * @param Site   $site
     * @param string $operator 操作者标识（用户名或 agent）
     * @param string $remark   备注（如"手动发布"/"回滚前自动备份"）
     * @return array 元信息
     */
    public static function snapshot(Site $site, string $operator = '', string $remark = ''): array
    {
        $siteId = (int) $site->id;
        $id     = date('YmdHis') . '-' . substr(md5(uniqid('', true)), 0, 6);
        $data   = ['site' => $site->toArray()];
        $counts = [];

        // 快照会落盘（备份/迁移可能被拷走）：通知 Webhook 里带机器人 key，属于凭据，不入快照。
        // 回滚也不恢复通知配置（见 SITE_FIELDS），所以剔除不影响回滚语义。
        unset($data['site']['notify_webhook'], $data['site']['notify_email']);

        foreach (self::TABLES as $class => $key) {
            $rows = $class::where('site_id', $siteId)->select()->toArray();
            $data[$key] = $rows;
            $counts[$key] = count($rows);
        }

        // 放置关系没有 site_id，只能经区块归属反查
        $data['placements'] = self::placementRows($siteId);
        $counts['placements'] = count($data['placements']);

        $payload = [
            'format'   => self::FORMAT,
            'site_id'  => $siteId,
            'site_code'=> (string) $site->code,
            'created_at' => date('Y-m-d H:i:s'),
            'operator' => $operator,
            'remark'   => $remark,
            'counts'   => $counts,
            'data'     => $data,
        ];

        $dir = self::dir($siteId);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        // 先写临时文件再 rename：避免列表读到写了一半的快照
        $tmp = $dir . '/' . $id . '.json.tmp';
        file_put_contents($tmp, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
        rename($tmp, $dir . '/' . $id . '.json');

        $meta = self::meta($payload, $id);
        file_put_contents($dir . '/' . $id . '.meta.json', json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), LOCK_EX);

        self::prune($siteId);

        return $meta;
    }

    /**
     * 列出快照（新→旧）
     *
     * @param int $siteId
     * @return array<int, array>
     */
    public static function history(int $siteId): array
    {
        $out = [];
        foreach (glob(self::dir($siteId) . '/*.meta.json') ?: [] as $file) {
            $row = json_decode((string) file_get_contents($file), true);
            if (is_array($row) && isset($row['id'])) {
                $out[] = $row;
            }
        }
        usort($out, static fn($a, $b) => strcmp((string) $b['id'], (string) $a['id']));

        return $out;
    }

    /**
     * 读一份完整快照
     *
     * @param int    $siteId
     * @param string $id
     * @return array|null
     */
    public static function read(int $siteId, string $id): ?array
    {
        $id = self::safeId($id);
        if ($id === '') {
            return null;
        }
        $file = self::dir($siteId) . '/' . $id . '.json';
        if (!is_file($file)) {
            return null;
        }
        $row = json_decode((string) file_get_contents($file), true);

        return is_array($row) && ($row['site_id'] ?? 0) === $siteId ? $row : null;
    }

    /**
     * 回滚到指定快照
     *
     * @param Site   $site
     * @param string $id
     * @param string $operator
     * @return array{ok:bool,msg:string,backup:string,counts:array}
     */
    public static function restore(Site $site, string $id, string $operator = ''): array
    {
        $siteId = (int) $site->id;
        $snap   = self::read($siteId, $id);
        if ($snap === null) {
            return ['ok' => false, 'msg' => '快照不存在或不属于本站点', 'backup' => '', 'counts' => []];
        }
        if ((int) ($snap['format'] ?? 0) !== self::FORMAT) {
            return ['ok' => false, 'msg' => '快照格式版本不兼容，无法回滚', 'backup' => '', 'counts' => []];
        }

        // 回滚前先备份当前状态：回滚本身也是破坏性操作
        $backup = self::snapshot($site, $operator, '回滚前自动备份（目标：' . $id . '）');

        $data = (array) ($snap['data'] ?? []);

        Db::transaction(function () use ($site, $siteId, $data) {
            // 1) 站点行：只回退展示/内容字段
            $patch = [];
            foreach (self::SITE_FIELDS as $field) {
                if (array_key_exists($field, (array) ($data['site'] ?? []))) {
                    $patch[$field] = $data['site'][$field];
                }
            }
            if ($patch !== []) {
                $site->save($patch);
            }

            // 2) 清空子表（含回收站行：快照里的主键要与它们共存）
            //    放置关系没有 site_id：先按当前区块归属清掉，再删区块
            self::deletePlacements($siteId);
            foreach (self::TABLES as $class => $key) {
                $rows = $class::withTrashed()->where('site_id', $siteId)->select();
                foreach ($rows as $row) {
                    $row->force()->delete();
                }
            }

            // 3) 按原主键回插（显式 id → 页面/区块/内容之间的引用不断）
            //    归属列以“当前站点负责人”为准：快照可能拍于换负责人之前，
            //    原样回插会把数据还给旧负责人，新负责人登录后反而看不到。
            $owner = (string) ($site->owner_id ?? '');
            foreach (self::TABLES as $class => $key) {
                $rows = (array) ($data[$key] ?? []);
                if ($rows === []) {
                    continue;
                }
                if (array_key_exists('owner_id', (array) ($rows[0] ?? []))) {
                    foreach ($rows as &$row) {
                        $row['owner_id'] = $owner;
                    }
                    unset($row);
                }
                $class::insertAll($rows);
            }
            $placements = (array) ($data['placements'] ?? []);
            if ($placements !== []) {
                SiteBlockPlacement::insertAll($placements);
            }
        });

        // 4) 清缓存：回滚后立即生效
        SiteCache::purge($siteId);

        return [
            'ok'     => true,
            'msg'    => '已回滚到 ' . $id,
            'backup' => (string) ($backup['id'] ?? ''),
            'counts' => (array) ($snap['counts'] ?? []),
        ];
    }

    /**
     * 快照与「当前状态」的差异（只读，供回滚前评估影响面）
     *
     * 口径：按主键比对；`update_time` 属噪声列，不参与「内容是否变化」的判断。
     * 只返回计数与前 5 条样例主键，不返回整行 —— 快照可能有几 MB，避免把响应撑爆。
     *
     * @param int    $siteId
     * @param string $id
     * @return array|null null=快照不存在
     */
    public static function diff(int $siteId, string $id): ?array
    {
        $snap = self::read($siteId, $id);
        if ($snap === null) {
            return null;
        }
        $data  = (array) ($snap['data'] ?? []);
        $table = [];

        foreach (self::TABLES as $class => $key) {
            $current = $class::where('site_id', $siteId)->select()->toArray();
            $table[$key] = self::diffRows((array) ($data[$key] ?? []), $current);
        }
        $table['placements'] = self::diffRows((array) ($data['placements'] ?? []), self::placementRows($siteId));

        $total = ['added' => 0, 'removed' => 0, 'changed' => 0];
        foreach ($table as $row) {
            foreach ($total as $k => $_) {
                $total[$k] += (int) ($row[$k] ?? 0);
            }
        }

        return [
            'release'    => $id,
            'created_at' => (string) ($snap['created_at'] ?? ''),
            'counts'     => $table,
            'total'      => $total,
        ];
    }

    /**
     * 两组行按主键比对
     *
     * @param array $old 快照行
     * @param array $new 当前行
     * @return array{added:int,removed:int,changed:int,sample:array}
     */
    private static function diffRows(array $old, array $new): array
    {
        $a = [];
        foreach ($old as $row) {
            if (is_array($row) && isset($row['id'])) {
                $a[(string) $row['id']] = $row;
            }
        }
        $b = [];
        foreach ($new as $row) {
            if (is_array($row) && isset($row['id'])) {
                $b[(string) $row['id']] = $row;
            }
        }

        $added = $removed = $changed = [];
        foreach ($b as $id => $row) {
            if (!isset($a[$id])) {
                $added[] = $id;
            } elseif (self::rowHash($a[$id]) !== self::rowHash($row)) {
                $changed[] = $id;
            }
        }
        foreach ($a as $id => $_) {
            if (!isset($b[$id])) {
                $removed[] = $id;
            }
        }

        return [
            'added'   => count($added),
            'removed' => count($removed),
            'changed' => count($changed),
            'sample'  => [
                'added'   => array_slice($added, 0, 5),
                'removed' => array_slice($removed, 0, 5),
                'changed' => array_slice($changed, 0, 5),
            ],
        ];
    }

    /** 行指纹：剔除噪声列（update_time）后按稳定顺序序列化 */
    private static function rowHash(array $row): string
    {
        unset($row['update_time']);
        ksort($row);

        return md5((string) json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * 删除一份快照
     */
    public static function delete(int $siteId, string $id): bool
    {
        $id = self::safeId($id);
        if ($id === '') {
            return false;
        }
        $dir = self::dir($siteId);
        @unlink($dir . '/' . $id . '.json');
        @unlink($dir . '/' . $id . '.meta.json');

        return !is_file($dir . '/' . $id . '.json');
    }

    /** 站点下全部区块主键（含回收站：清理由区块归属决定） */
    private static function blockIds(int $siteId): array
    {
        $ids = SiteBlock::withTrashed()->where('site_id', $siteId)->column('id');

        return array_map('intval', (array) $ids);
    }

    /** 快照用：只取活区块的放置关系（含回收站行会在回滚时被清掉） */
    private static function placementRows(int $siteId): array
    {
        $ids = SiteBlock::where('site_id', $siteId)->column('id');
        if ((array) $ids === []) {
            return [];
        }

        return SiteBlockPlacement::whereIn('block_id', (array) $ids)->select()->toArray();
    }

    /** 回滚用：清掉本站点全部区块的放置关系（含回收站） */
    private static function deletePlacements(int $siteId): void
    {
        $ids = self::blockIds($siteId);
        if ($ids === []) {
            return;
        }
        foreach (SiteBlockPlacement::withTrashed()->whereIn('block_id', $ids)->select() as $row) {
            $row->force()->delete();
        }
    }

    /** 快照目录 */
    public static function dir(int $siteId): string
    {
        return rtrim(str_replace('\\', '/', root_path()), '/') . '/runtime/api/releases/' . $siteId;
    }

    /** 只允许日期-随机串形式，防目录穿越 */
    private static function safeId(string $id): string
    {
        return preg_match('/^[0-9]{14}-[0-9a-f]{6}$/', $id) ? $id : '';
    }

    /** 列表元信息（不含 data） */
    private static function meta(array $payload, string $id): array
    {
        return [
            'id'         => $id,
            'site_id'    => $payload['site_id'],
            'site_code'  => $payload['site_code'],
            'created_at' => $payload['created_at'],
            'operator'   => $payload['operator'],
            'remark'     => $payload['remark'],
            'counts'     => $payload['counts'],
        ];
    }

    /** 只保留最近 N 份（先删最旧） */
    private static function prune(int $siteId): void
    {
        $all = self::history($siteId);
        if (count($all) <= self::KEEP) {
            return;
        }
        foreach (array_slice($all, self::KEEP) as $row) {
            self::delete($siteId, (string) $row['id']);
        }
    }
}
