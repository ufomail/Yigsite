<?php
/**
 * 站点部署策略（纯逻辑，无 IO）
 * ============================================================================
 * 事实源：`config/site_deploy.php`（排除清单 + seed 例外）。
 * 为什么单独抽一个类：导入工具、导出工具、审计工具、测试都要用**同一套判定**，
 * 散在三个脚本里复制 paste 迟早漂移（"导不出去却导得进来"）。
 *
 * 语义：
 *   · isExcluded(code)       = 该站点已声明不再部署；
 *   · assertImportable(code) = 导入闸门：排除站点默认拒绝，--force 才放行；
 *   · exportable(codes)      = 导出过滤：默认剔除排除站点，--force 才全量。
 *
 * @author guangtui
 */

namespace base;

final class SiteDeployPolicy
{
    /** 排除清单（小写 code，去空去重） */
    public static function excludedCodes(): array
    {
        $codes = (array) config('site_deploy.exclude_codes', []);
        $out   = [];
        foreach ($codes as $code) {
            $code = strtolower(trim((string) $code));
            if ($code !== '') {
                $out[$code] = true;
            }
        }

        return array_keys($out);
    }

    /** 该 code 是否已声明不再部署 */
    public static function isExcluded(string $code): bool
    {
        return in_array(strtolower(trim($code)), self::excludedCodes(), true);
    }

    /** 该 code 的 seed 是否允许保留（仅影响审计告警，不解除导入闸门） */
    public static function isSeedAllowed(string $code): bool
    {
        $codes = (array) config('site_deploy.seed_allow_codes', []);
        foreach ($codes as $one) {
            if (strtolower(trim((string) $one)) === strtolower(trim($code))) {
                return true;
            }
        }

        return false;
    }

    /**
     * 导入闸门
     *
     * @param string $code
     * @param bool   $force 显式强制（运维明确知道在复活站点时）
     * @return void
     * @throws \RuntimeException 命中排除清单且未 force
     */
    public static function assertImportable(string $code, bool $force = false): void
    {
        if ($force || !self::isExcluded($code)) {
            return;
        }

        throw new \RuntimeException(
            '站点 `' . $code . '` 在 config/site_deploy.php 中被标记为「不再部署」（线上已下架）。'
            . "\n如果确实要恢复它：先确认线上需要，再从 exclude_codes 移除该 code；"
            . "\n单次应急可加 --force，但不会改变策略本身。"
        );
    }

    /**
     * 导出过滤
     *
     * @param string[] $codes
     * @param bool     $force
     * @return array{kept:string[],skipped:string[]}
     */
    public static function filterForExport(array $codes, bool $force = false): array
    {
        $kept = $skipped = [];
        foreach ($codes as $code) {
            $code = trim((string) $code);
            if ($code === '') {
                continue;
            }
            if (!$force && self::isExcluded($code)) {
                $skipped[] = $code;
            } else {
                $kept[] = $code;
            }
        }

        return ['kept' => array_values(array_unique($kept)), 'skipped' => array_values(array_unique($skipped))];
    }
}
