<?php

namespace base\http\signer\kingdee;

/**
 * 字符串工具（移植自 pure_old `extend/tui/jdy/util/StringUtil.class.php`）
 *
 * 只保留 URL 拼装实际用到的两个判断，避免移植一堆用不上的方法。
 *
 * 位置沿革：原住 `base\integration\kingdee`（旧外部集成栈）；2026-10-10 随 S0「反依赖解耦」搬到此处
 * （消费方为 `KingdeeSigner` 与旧适配器 `KingdeeXingchenAdapter`），搬迁只改命名空间，行为未动。
 */
class StringUtil
{
    /** 是否以指定前缀开头 */
    public static function startWith(string $haystack, string $needle): bool
    {
        return $needle === '' || str_starts_with($haystack, $needle);
    }

    /** 是否以指定后缀结尾 */
    public static function endWith(string $haystack, string $needle): bool
    {
        return $needle === '' || str_ends_with($haystack, $needle);
    }
}
