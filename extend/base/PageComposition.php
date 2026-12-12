<?php
namespace base;

use data\model\Page;
use data\model\PageBlock;

/**
 * 页面组合读取与组树（2026-10-23）
 *
 * 只读平台元数据（cd_page / cd_page_block），不写库。
 * DB 主源；Schema 与快照都从这里取同一份树，避免两处各拼一套。
 *
 * @author guangtui
 */
final class PageComposition
{
    /** 按宿主动作取组合树；无记录/停用返回 null（调用方回退现状渲染） */
    public static function ofAction(string $actionId): ?array
    {
        if ($actionId === '') {
            return null;
        }
        $page = Page::where('action_id', $actionId)
            ->where('status', 1)
            ->whereNull('delete_time')
            ->find();
        if (!$page) {
            return null;
        }
        $rows = PageBlock::where('page_id', (string) $page['id'])
            ->order('sortid asc,id asc')
            ->select()
            ->toArray();
        $root = self::compose($rows);
        if ($root === []) {
            return null;
        }
        return [
            'title' => (string) ($page['title'] ?? ''),
            'root'  => $root,
        ];
    }

    /**
     * 行数组 → 单根树（停用节点及其子树整体跳过）
     *
     * @param array<int,array> $rows
     * @return array 根节点；无可用根返回 []
     */
    public static function compose(array $rows): array
    {
        $byId = [];
        foreach ($rows as $r) {
            if ((int) ($r['status'] ?? 1) === 0) {
                continue;
            }
            $byId[(string) $r['id']] = $r;
        }
        // 父节点被停用 ⇒ 子节点也不可用
        $valid = [];
        foreach ($byId as $id => $r) {
            $pid = (string) ($r['pid'] ?? '');
            if ($pid !== '' && !isset($byId[$pid])) {
                continue;
            }
            $valid[$id] = $r;
        }

        $kids = [];
        $roots = [];
        foreach ($valid as $id => $r) {
            $pid = (string) ($r['pid'] ?? '');
            if ($pid === '') {
                $roots[] = $id;
                continue;
            }
            $kids[$pid][] = $id;
        }
        // 读路径 fail-closed（2026-10-23 复审）：根必须唯一且为 layout。
        // 多根/非 layout 根若只取第一个会静默丢弃其余子树，前端拿到半棵树；
        // 这里返回 [] 交由 ofAction() 转 null，调用方回退现状渲染。
        if (count($roots) !== 1) {
            return [];
        }
        $root = $roots[0];
        if ((string) ($valid[$root]['node_type'] ?? '') !== 'layout') {
            return [];
        }

        return self::node($root, $valid, $kids);
    }

    private static function node(string $id, array $byId, array $kids): array
    {
        $r = $byId[$id];
        $cfg = json_decode((string) ($r['config'] ?? ''), true);
        $node = [
            'node_type' => (string) ($r['node_type'] ?? ''),
            'block_key' => (string) ($r['block_key'] ?? ''),
            'title'     => (string) ($r['title'] ?? ''),
            'config'    => is_array($cfg) ? $cfg : [],
        ];
        $node['layout_type'] = (string) ($r['layout_type'] ?? '');
        $node['block_type']  = (string) ($r['block_type'] ?? '');
        if ($node['node_type'] === 'layout') {
            // layout 的 config 在 Schema 里叫 props
            unset($node['config']);
            $node['props'] = is_array($cfg) ? $cfg : [];
            $node['children'] = array_map(
                static fn (string $child): array => self::node($child, $byId, $kids),
                $kids[$id] ?? []
            );
        }
        return $node;
    }
}
