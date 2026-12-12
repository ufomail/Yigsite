<?php

namespace base;

/**
 * 页面数据契约的**纯函数**校验层（2026-11-02）
 *
 * 为什么要有这一层：页面契约有三处消费方 ——
 *   ① 运行时 `app/{应用}/controller/Page.php`（决定一个块能不能执行）；
 *   ② 运维 CLI `tools/verify-pages.php`（改契约后体检）；
 *   ③ 单元测试（锁住非法块必须被拒）。
 * 如果三处各写一份白名单，改一处漏两处的漂移几乎必然发生。故白名单与判定逻辑**只住在这里**，
 * 三处都调它；本类不碰数据库、不碰请求，纯数组进、数组出，便于单测。
 *
 * 契约形态（存在 `cd_menu.config.page_data`，是**页列表**）：
 *   [ { page, title, blocks: { 块名: {label, service, method, params, auth, required, cache} } }, ... ]
 *
 * 作者：guangtui
 */
final class PageDataContract
{
    /** 允许被调用的服务类前缀（运行期会追加当前应用的 service 目录） */
    public const SERVICE_PREFIX = ['data\\service\\', 'base\\miniapp\\'];

    /** 只读方法白名单：显式列 + List/Info 后缀族，写动词天然不匹配 */
    public const METHOD_ALLOW = '/^(indexList|recycleList|list|info|find|get[A-Z][A-Za-z0-9_]*|[A-Za-z][A-Za-z0-9_]*(List|Info))$/';

    /** 单页最多块数（防契约写飞了拖垮一次请求） */
    public const MAX_BLOCKS = 12;

    /** 服务类是否命中白名单（含本应用 service 目录） */
    public static function serviceAllowed(string $service, string $appDir = ''): bool
    {
        if ($service === '') {
            return false;
        }
        $prefix = self::SERVICE_PREFIX;
        if ($appDir !== '') {
            $prefix[] = 'app\\' . $appDir . '\\service\\';
        }
        foreach ($prefix as $p) {
            if ($p !== '' && strpos($service, $p) === 0) {
                return true;
            }
        }
        return false;
    }

    /** 方法名是否只读白名单 */
    public static function methodAllowed(string $method): bool
    {
        return $method !== '' && (bool) preg_match(self::METHOD_ALLOW, $method);
    }

    /**
     * 校验单个页
     *
     * @param array  $page   页定义（page/title/blocks）
     * @param string $appDir 应用目录名（用于拼 app\{appDir}\service\ 前缀）
     * @return string[] 问题列表（空数组 = 通过）
     */
    public static function checkPage(array $page, string $appDir = ''): array
    {
        $problems = [];
        $pageKey  = (string) ($page['page'] ?? '');
        if ($pageKey === '') {
            return ['页面缺少 page 名'];
        }
        // `_` 前缀 = 负样本自测页，跳过
        if (strpos($pageKey, '_') === 0) {
            return [];
        }

        $blocks = $page['blocks'] ?? null;
        if (!is_array($blocks) || !$blocks) {
            return ["页面 {$pageKey} 没有 blocks"];
        }
        if (count($blocks) > self::MAX_BLOCKS) {
            $problems[] = "页面 {$pageKey} 块数 " . count($blocks) . ' 超过上限 ' . self::MAX_BLOCKS;
        }

        $hasRequired = false;
        foreach ($blocks as $bKey => $b) {
            $where = "{$pageKey}.{$bKey}";
            if (!is_array($b)) {
                $problems[] = "{$where} 不是数组";
                continue;
            }
            if (!empty($b['required'])) {
                $hasRequired = true;
            }
            $service = (string) ($b['service'] ?? '');
            $method  = (string) ($b['method'] ?? '');
            if ($service === '' || $method === '') {
                $problems[] = "{$where} 缺少 service 或 method";
                continue;
            }
            if (!self::serviceAllowed($service, $appDir)) {
                $problems[] = "{$where} 服务类不在白名单：{$service}";
                continue;
            }
            if (!class_exists($service)) {
                $problems[] = "{$where} 服务类不存在：{$service}";
                continue;
            }
            if (!self::methodAllowed($method)) {
                $problems[] = "{$where} 方法不是只读白名单：{$method}";
                continue;
            }
            if (!method_exists($service, $method)) {
                $problems[] = "{$where} 方法不存在：{$service}::{$method}";
                continue;
            }
            try {
                $ref = new \ReflectionMethod($service, $method);
                if (!$ref->isStatic() || !$ref->isPublic()) {
                    $problems[] = "{$where} 方法必须是 public static：{$method}";
                }
            } catch (\ReflectionException $e) {
                $problems[] = "{$where} 方法不可反射：{$method}";
            }
        }

        if (!$hasRequired) {
            $problems[] = "页面 {$pageKey} 没有任何 required 块（整包永远不会失败）";
        }
        return $problems;
    }

    /**
     * 校验一批页（含同应用内页名重复检查）
     *
     * @param array  $pages 页列表
     * @param string $appDir 应用目录名
     * @return array{pages:int,blocks:int,problems:string[]}
     */
    public static function checkPages(array $pages, string $appDir = ''): array
    {
        $problems = [];
        $pageCnt  = 0;
        $blockCnt = 0;
        $seen     = [];

        foreach ($pages as $page) {
            if (!is_array($page)) {
                $problems[] = '页面定义不是数组';
                continue;
            }
            $name = (string) ($page['page'] ?? '');
            if ($name === '' || strpos($name, '_') === 0) {
                // 无名页/负样本页：交给 checkPage 的语义，跳过计数
                if ($name === '') {
                    $problems[] = '有页面缺 page 名';
                }
                continue;
            }
            $pageCnt++;
            if (isset($seen[$name])) {
                $problems[] = "页名重复：{$name}";
            }
            $seen[$name] = true;
            $blockCnt += is_array($page['blocks'] ?? null) ? count($page['blocks']) : 0;
            foreach (self::checkPage($page, $appDir) as $p) {
                $problems[] = $p;
            }
        }

        return ['pages' => $pageCnt, 'blocks' => $blockCnt, 'problems' => $problems];
    }
}
