<?php
namespace base\interop\Vault;

use base\SecretBox;
use base\interop\Exception\InteropException;
use data\model\InteropCredential;

/**
 * 凭据保险箱（2026-10-08，Interop P0）
 *
 * ## 与旧体系的核心差异（这是本次重构要消灭的头号缺口）
 *
 * 旧体系是「单值密钥表 + `secret:<code>` **字符串引用**散落在 `token_params` / `sig_config` 里」，
 * 而**只有签名器会解析**那串引用 —— 引擎侧不解析。实测后果：钉钉 Mock 的 3 个端点正在把
 * `secret:approval_mock_appkey` 当**字面量**发给下游（不报错、不告警）。
 *
 * 本体系把凭据做成**一组键值、整组加密**，由 `Vault::resolve()` **统一注入**：
 * 没有字符串引用、没有"谁来解析"的歧义 —— 从结构上消灭那类缺口。
 *
 * ## 数据形态（`cd_interop_credential`）
 *
 * ```jsonc
 * // keys 列（字段声明，明文，界面上按它渲染表单）
 * [{"key":"client_id","label":"ClientId","secret":0},
 *  {"key":"client_secret","label":"ClientSecret","secret":1}]
 *
 * // values_enc 列（**整组 JSON 加密**后的落库串，前缀 gcm1:）
 * "gcm1:...."
 *
 * // hint 列（敏感键的展示提示，明文，只有尾 4 位）
 * {"client_secret":"****01e2"}
 * ```
 *
 * ## 纪律
 *
 *   · 明文**只在内存**：不进日志、不进异常消息、不进界面（界面只拿 {@see mask()} 的提示）；
 *   · 一切失败 **fail-closed**：凭据不存在/停用、密文解不开、引用了未声明的键 → 抛 `InteropException::config()`；
 *   · 本类在 `extend/base/`（交付物），不引用 `app\*`（红线 R5）。
 */
class Vault
{
    /** 进程内缓存：凭据 code/id → ['keys' => array, 'values' => array] */
    protected static array $cache = [];

    /**
     * 载入并解析一条凭据（含进程内缓存）
     *
     * @param string $codeOrId 凭据 code 或 id
     * @return array{keys:array<int,array{key:string,label:string,secret:int,required:int}>,values:array<string,string>}
     * @throws InteropException 凭据不存在/已停用/密文解不开/字段声明非法
     */
    public static function load(string $codeOrId): array
    {
        $codeOrId = trim($codeOrId);
        if ($codeOrId === '') {
            throw InteropException::config('凭据标识为空');
        }
        if (isset(self::$cache[$codeOrId])) {
            return self::$cache[$codeOrId];
        }

        // 先按主键、再按 code（两者都可能被引用；软删一律排除）
        $row = InteropCredential::where('id', $codeOrId)->whereNull('delete_time')->find();
        if (!$row) {
            $row = InteropCredential::where('code', $codeOrId)->whereNull('delete_time')->find();
        }
        if (!$row) {
            throw InteropException::config("凭据「{$codeOrId}」不存在或已删除");
        }
        if ((int) ($row['status'] ?? 1) === 0) {
            throw InteropException::config('凭据「' . (string) $row['name'] . '」已停用');
        }

        $keys   = self::normalizeKeys((string) ($row['keys'] ?? ''), (string) $row['name']);
        $values = self::decryptValues((string) ($row['values_enc'] ?? ''), (string) $row['name'], $keys);

        return self::$cache[$codeOrId] = ['keys' => $keys, 'values' => $values];
    }

    /**
     * 解析出**明文键值对**（引擎注入请求前调用）
     *
     * @return array<string,string>
     */
    public static function resolve(string $codeOrId): array
    {
        return self::load($codeOrId)['values'];
    }

    /**
     * 取单个键的明文（缺失即抛，绝不静默回空串）
     *
     * 为什么不允许"缺键回空"：凭据缺一个字段，往往意味着配置没配完或键名写错；
     * 静默回空串会把错误推迟到下游（表现为含糊的 401/参数错），排障成本陡增。
     */
    public static function get(string $codeOrId, string $key): string
    {
        $values = self::resolve($codeOrId);
        if (!array_key_exists($key, $values)) {
            throw InteropException::config("凭据「{$codeOrId}」未声明键「{$key}」");
        }
        return (string) $values[$key];
    }

    /**
     * 打包写入（界面/CLI 保存凭据时调用）
     *
     * @param array $keyDefs 字段声明（见类注释；`key` 必填，`label`/`secret`/`required` 可选）
     * @param array $values  待写入的键值（未声明的键会被**丢弃**，不静默落库）
     * @return array{keys:string,values_enc:string,hint:string} 直接赋给模型的三列
     * @throws InteropException 声明非法 / 必填键为空 / 密钥库未启用
     */
    public static function pack(array $keyDefs, array $values): array
    {
        $keys = self::normalizeKeys($keyDefs, '（待写入）');

        $clean = [];
        foreach ($keys as $def) {
            $k = $def['key'];
            // 未提交的键：保留原值由调用方负责（此处只处理提交上来的）
            if (!array_key_exists($k, $values)) {
                if ($def['required'] === 1) {
                    throw InteropException::config("必填凭据项「{$def['label']}」不能为空");
                }
                continue;
            }
            $v = (string) $values[$k];
            if ($def['required'] === 1 && trim($v) === '') {
                throw InteropException::config("必填凭据项「{$def['label']}」不能为空");
            }
            $clean[$k] = $v;
        }
        if ($clean === []) {
            throw InteropException::config('凭据内容为空：至少要有一个键值');
        }

        try {
            $enc = SecretBox::encrypt((string) json_encode($clean, JSON_UNESCAPED_UNICODE));
        } catch (\RuntimeException $e) {
            // SecretBox 的消息本身不含明文/密钥，可原样转述
            throw InteropException::config($e->getMessage(), $e);
        }

        return [
            'keys'       => (string) json_encode($keys, JSON_UNESCAPED_UNICODE),
            'values_enc' => $enc,
            'hint'       => (string) json_encode(self::hintOf($keys, $clean), JSON_UNESCAPED_UNICODE),
        ];
    }

    /**
     * 展示用掩码（列表/详情只允许出现这个）
     *
     * @return array<string,string> 键 → `****后4位`（非敏感键不返回）
     */
    public static function mask(array $keyDefs, array $values): array
    {
        return self::hintOf($keyDefs, $values);
    }

    /** 清空进程内缓存（凭据轮换后 / 测试收尾） */
    public static function flushCache(): void
    {
        self::$cache = [];
    }

    // ────────────────────────── 内部实现 ──────────────────────────

    /**
     * 规范化字段声明（兼容 JSON 串与数组两种入参）
     *
     * @param string|array $raw
     * @return array<int,array{key:string,label:string,secret:int,required:int}>
     */
    protected static function normalizeKeys(string|array $raw, string $owner): array
    {
        if (is_string($raw)) {
            $raw = trim($raw);
            if ($raw === '') {
                throw InteropException::config("凭据「{$owner}」未声明任何字段（keys 为空）");
            }
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                throw InteropException::config("凭据「{$owner}」的字段声明不是合法 JSON");
            }
            $raw = $decoded;
        }

        $out  = [];
        $seen = [];
        foreach ($raw as $item) {
            if (!is_array($item) || trim((string) ($item['key'] ?? '')) === '') {
                throw InteropException::config("凭据「{$owner}」的字段声明缺少 key");
            }
            $k = trim((string) $item['key']);
            if (isset($seen[$k])) {
                throw InteropException::config("凭据「{$owner}」的字段声明里「{$k}」重复");
            }
            $seen[$k] = true;
            $out[] = [
                'key'      => $k,
                'label'    => trim((string) ($item['label'] ?? $k)),
                'secret'   => (int) ($item['secret'] ?? 1) === 1 ? 1 : 0,
                'required' => (int) ($item['required'] ?? 0) === 1 ? 1 : 0,
            ];
        }
        if ($out === []) {
            throw InteropException::config("凭据「{$owner}」的字段声明为空");
        }

        return $out;
    }

    /**
     * 解密整组值
     *
     * @param array $keys 字段声明（用于校验键集合）
     * @return array<string,string>
     */
    protected static function decryptValues(string $enc, string $owner, array $keys): array
    {
        if (trim($enc) === '') {
            // 允许"只声明未填值"的过渡态：返回全空串（调用方按 required 自行判定）
            return array_fill_keys(array_column($keys, 'key'), '');
        }
        try {
            $plain = SecretBox::decrypt($enc);
        } catch (\RuntimeException $e) {
            throw InteropException::config("凭据「{$owner}」解密失败：" . $e->getMessage(), $e);
        }
        $values = json_decode($plain, true);
        if (!is_array($values)) {
            throw InteropException::config("凭据「{$owner}」的内容不是合法 JSON");
        }

        $out = [];
        foreach ($keys as $def) {
            $out[$def['key']] = isset($values[$def['key']]) ? (string) $values[$def['key']] : '';
        }
        return $out;
    }

    /** 敏感键的提示串（非敏感键不回） */
    protected static function hintOf(array $keyDefs, array $values): array
    {
        $out = [];
        foreach ($keyDefs as $def) {
            if (($def['secret'] ?? 0) !== 1) {
                continue;
            }
            $out[$def['key']] = SecretBox::hint((string) ($values[$def['key']] ?? ''));
        }
        return $out;
    }
}
