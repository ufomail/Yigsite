<?php
namespace base\package;

/**
 * 包版本/依赖族（2026-10-24 从 base\PackageService 二次抽出，P1-10 续）
 * ============================================================================
 * 承载已装版本查询、语义化版本比较（含 range/wildcard）与 requires 归一；
 * `$this` / `self::` 仍指向使用它的 PackageService；行为不变（方法体逐字未改）。
 */
trait PackageVersionTrait
{

    /**
     * 已装版本（= `installedInfo()` 的版本，含 upgrade 记录与"卸载后归零"语义）
     *
     * 2026-09-20 修正：原实现只扫 `action=install` → **升级后的版本读不到**（依赖判定会拿旧版本），
     * 且卸载后仍返回旧版本。统一委托 `installedInfo()`，单一事实源。
     */
    private static function installedVersion(string $code, $appId): string
    {
        return (string) self::installedInfo($code, $appId)['version'];
    }


    /**
     * 版本约束判定（P1 区间强化，2026-09-20）
     *
     * 支持的写法（空格 = AND，多个约束全满足才通过；逗号只用于分隔多个依赖包，不在这里解析）：
     *   `''` / `*`        任意版本
     *   `1.2.3`           精确相等
     *   `>=1.2.3`         比较运算符（`>=` `<=` `>` `<` `=` `!=`）
     *   `>=1.0.0 <2.0.0`  区间
     *   `^1.2.3`          兼容升级：`>=1.2.3 <2.0.0`（主版本为 0 时按 `0.(次+1).0` 收口）
     *   `~1.2.3`          补丁升级：`>=1.2.3 <1.3.0`（`~1.2` = `>=1.2 <2.0`）
     *   `1.2.*`           通配：`>=1.2.0 <1.3.0`
     */
    public static function versionSatisfies(string $have, string $constraint): bool
    {
        $have       = trim($have);
        $constraint = trim($constraint);
        if ($constraint === '' || $constraint === '*') {
            return true; // 未声明约束 = 只要求包存在（存在性由调用方保证）
        }
        if ($have === '') {
            return false; // 声明了约束但目标环境没有版本可比 → 不满足
        }
        foreach (preg_split('/[\s]+/', $constraint) ?: [] as $part) {
            $part = trim($part);
            if ($part !== '' && !self::satisfiesOne($have, $part)) {
                return false;
            }
        }
        return true;
    }


    /** 单个版本约束（区间/通配/运算符/精确） */
    private static function satisfiesOne(string $have, string $part): bool
    {
        // ① ^ / ~ 范围语法
        if ($part[0] === '^' || $part[0] === '~') {
            $base = trim(substr($part, 1));
            if ($base === '') {
                return false;
            }
            [$lo, $hi] = self::rangeOf($part[0], $base);
            return version_compare($have, $lo, '>=') && version_compare($have, $hi, '<');
        }

        // ② 通配 `1.2.*` / `1.*`
        if (str_contains($part, '*')) {
            $prefix = rtrim(substr($part, 0, (int) strpos($part, '*')), '.');
            if ($prefix === '') {
                return true;
            }
            [$lo, $hi] = self::wildcardRange($prefix);
            return version_compare($have, $lo, '>=') && version_compare($have, $hi, '<');
        }

        // ③ 比较运算符 / 精确
        $op = '=';
        foreach (['>=', '<=', '!=', '==', '>', '<', '='] as $cand) {
            if (str_starts_with($part, $cand)) {
                $op   = $cand === '==' ? '=' : $cand;
                $part = trim(substr($part, strlen($cand)));
                break;
            }
        }
        $cmp = version_compare($have, $part);
        return match ($op) {
            '>='    => $cmp >= 0,
            '<='    => $cmp <= 0,
            '>'     => $cmp > 0,
            '<'     => $cmp < 0,
            '!='    => $cmp !== 0,
            default => $cmp === 0,
        };
    }


    /** `^x.y.z` / `~x.y.z` → [下界, 上界) */
    private static function rangeOf(string $sigil, string $base): array
    {
        $segs = array_map('intval', array_pad(explode('.', $base), 3, '0'));
        $lo   = implode('.', $segs);
        if ($sigil === '^') {
            // 兼容升级：主版本 +1；主版本为 0 时按次版本 +1（与 composer 语义一致）
            $hi = $segs[0] > 0 ? [$segs[0] + 1, 0, 0] : [0, $segs[1] + 1, 0];
        } else {
            // 补丁升级：给了三段（或更多）→ 次版本 +1；只给一段/两段 → 主版本 +1
            $given = count(array_filter(explode('.', $base), static fn(string $s): bool => $s !== ''));
            $hi = $given >= 3 ? [$segs[0], $segs[1] + 1, 0] : [$segs[0] + 1, 0, 0];
        }
        return [$lo, implode('.', $hi)];
    }


    /** 通配前缀 → [下界, 上界)：`1.2` → [1.2.0, 1.3.0)，`1` → [1.0.0, 2.0.0) */
    private static function wildcardRange(string $prefix): array
    {
        $segs = array_map('intval', explode('.', $prefix));
        $lo   = array_pad($segs, 3, 0);
        $hi   = $lo;
        $hi[count($segs) - 1] = $lo[count($segs) - 1] + 1;
        for ($i = count($segs); $i < 3; $i++) {
            $hi[$i] = 0;
        }
        return [implode('.', $lo), implode('.', $hi)];
    }


    /** requires 归一化：[{code,version}] */
    private static function normalizeRequires(mixed $requires): array
    {
        $out = [];
        foreach ((array) $requires as $r) {
            if (is_string($r) && trim($r) !== '') {
                $out[] = ['code' => self::normalizeCode($r), 'version' => ''];
                continue;
            }
            if (is_array($r) && trim((string) ($r['code'] ?? '')) !== '') {
                $out[] = ['code' => self::normalizeCode((string) $r['code']), 'version' => trim((string) ($r['version'] ?? ''))];
            }
        }
        return $out;
    }

}
