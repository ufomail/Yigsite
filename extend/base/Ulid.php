<?php

namespace base;

/**
 * ULID 生成器（对外标识 `public_id` 的取值来源，2026-09-23）
 *
 * ## 为什么不用现成方案
 *
 * - **UUIDv4 做主键/标识**：128 位全随机 → 无序，且 `UUID_TO_BIN(x, 1)` 的交换标志
 *   只对 UUIDv1 有效（对 v4 毫无作用，常被误当"官方有序化"用）。本机 MySQL 8.0.19
 *   亦**无内置 UUIDv7**。
 * - **UUIDv1**：含 MAC/时间，可预测。
 * - **ULID**：48 位毫秒时间戳 + 80 位 CSPRNG 随机，Crockford Base32 编码为 **26 字符**——
 *   时间有序（顺序插入不恶化 InnoDB 聚簇索引局部性）、不可枚举（80 位随机）、
 *   且**可口述/可进 URL/可人工核对**（26 字符、无易混字符 I/L/O/U）。
 *   我司 composer 未引入 ramsey/uuid / symfony/uid，故自实现，零新依赖。
 *
 * ## 与 type33「随机数(自动)」既有生成器的区别（**不可混用**）
 *
 * sysfield type33 默认表达式为 `substr(md5(uniqid(mt_rand(), true)), 0, 16)`：
 * `uniqid()` 基于微秒时间、`mt_rand()` **不是**密码学随机源 —— 项目文档已自认其
 * "非密码学强度警示、强随机走专门 token"。因此**防枚举场景禁止使用 type33 默认模式**，
 * 必须走本类（`config.mode = "ulid"`）。
 *
 * @see docs/field-type-usage-examples.md §4-C「随机数(自动)」的 ulid 模式
 */
final class Ulid
{
    /** Crockford Base32 字母表：剔除易混字符 I / L / O / U */
    public const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    /** 编码后长度：10 字符时间戳 + 16 字符随机 */
    public const LENGTH = 26;

    /**
     * 生成一个 ULID
     *
     * 时间戳取当前毫秒；随机段必须来自 `random_bytes()`（CSPRNG），
     * **禁止**换成 uniqid/mt_rand/rand —— 那会让标识可预测，防枚举失效。
     */
    public static function generate(): string
    {
        return self::encode(self::packTimestamp() . random_bytes(10));
    }

    /**
     * 用**指定毫秒时间戳**生成 ULID（随机段仍为 CSPRNG）
     *
     * 用途：**批量迁移**。`generate()` 在同一毫秒内靠随机段排序 → 批量生成的顺序是随机的；
     * 而平台列表默认按 `{主键} desc` 排序（`ServiceGenerator` 的 `defaultOrder`），
     * 迁移时必须让"新主键升序 == 旧主键升序"，否则"最新在前"的语义会**静默变成随机序**。
     * 故迁移按旧 id 升序逐行传入**严格递增**的毫秒值。
     *
     * @param int $ms 毫秒时间戳（须由调用方保证单调递增）
     */
    public static function at(int $ms): string
    {
        $out = '';
        for ($i = 5; $i >= 0; $i--) {
            $out .= chr(($ms >> ($i * 8)) & 0xFF);
        }
        return self::encode($out . random_bytes(10));
    }

    /**
     * 16 字节 → 26 字符（Crockford Base32）
     *
     * 128 位左侧补 2 个 0 使总长成为 130 = 26 × 5，故**首字符恒为 0~7**。
     * 用逐位字符串而非 base_convert：后者对 128 位整数会丢精度。
     *
     * @param string $bin 恰好 16 字节的二进制串
     */
    public static function encode(string $bin): string
    {
        if (strlen($bin) !== 16) {
            throw new \InvalidArgumentException('ULID 编码需要恰好 16 字节输入，实际 ' . strlen($bin));
        }
        $bits = '';
        for ($i = 0; $i < 16; $i++) {
            $bits .= str_pad(decbin(ord($bin[$i])), 8, '0', STR_PAD_LEFT);
        }
        $bits = str_pad($bits, 130, '0', STR_PAD_LEFT);

        $out = '';
        for ($i = 0; $i < self::LENGTH; $i++) {
            $out .= self::ALPHABET[bindec(substr($bits, $i * 5, 5))];
        }
        return $out;
    }

    /**
     * 校验是否为合法 ULID（长度 26 且全字符属字母表；首字符 ≤ 7）
     *
     * 用途：写入前的入参校验（如"按 public_id 定位记录"的接口），
     * 避免把非法值带进 SQL 查询。
     */
    public static function isValid(string $ulid): bool
    {
        if (strlen($ulid) !== self::LENGTH) {
            return false;
        }
        // 补的 2 个 0 位使首字符只能是 0~7
        if (strpos('01234567', $ulid[0]) === false) {
            return false;
        }
        for ($i = 0; $i < self::LENGTH; $i++) {
            if (strpos(self::ALPHABET, $ulid[$i]) === false) {
                return false;
            }
        }
        return true;
    }

    /**
     * 解析出毫秒时间戳（排障/审计/按时间粗排用）
     *
     * 前 10 个字符承载 50 位，去掉补的 2 位即 48 位毫秒时间戳。
     */
    public static function timestampMs(string $ulid): int
    {
        if (!self::isValid($ulid)) {
            throw new \InvalidArgumentException('非法 ULID：' . $ulid);
        }
        $bits = '';
        for ($i = 0; $i < 10; $i++) {
            $bits .= str_pad(decbin((int) strpos(self::ALPHABET, $ulid[$i])), 5, '0', STR_PAD_LEFT);
        }
        return (int) bindec(substr($bits, 2));
    }

    /**
     * 48 位毫秒时间戳 → 大端 6 字节
     *
     * 取整到毫秒而非秒：同秒内生成的多个标识也能保持字典序 ≈ 时间序。
     */
    private static function packTimestamp(): string
    {
        $ms  = (int) floor(microtime(true) * 1000);
        $out = '';
        for ($i = 5; $i >= 0; $i--) {
            $out .= chr(($ms >> ($i * 8)) & 0xFF);
        }
        return $out;
    }
}
