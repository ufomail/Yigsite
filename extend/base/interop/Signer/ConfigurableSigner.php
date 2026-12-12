<?php
namespace base\interop\Signer;

use base\interop\Contract\SignerInterface;
use base\interop\Exception\InteropException;
use base\interop\Vault\Vault;

/**
 * 配置化签名器（2026-10-08，Interop P1）—— 用一段**声明式规则**表达厂商签名
 *
 * ## 规则格式（`cd_interop_signer.rules`，JSON）
 *
 * | 键 | 取值 | 说明 |
 * |----|------|------|
 * | `stage` | `call`（默认）/ `token` / `both` | 生效阶段；不匹配则本阶段不改动 |
 * | `secret` | `cred:<凭据code>.<键名>` 或字面量 | HMAC 密钥 / 参与摘要的密钥 |
 * | `key` | 同上 | 可选的第二凭据（appKey / accessKeyId 之类） |
 * | `canonical.source` | `params`（默认）/ `headers` | 参与签名的数据来源 |
 * | `canonical.exclude` / `.include` | 字符串数组 | 排除 / 只选（`include` 非空时白名单生效） |
 * | `canonical.order` | `asc`（默认）/ `desc` / `none` | 键排序 |
 * | `canonical.join` / `.kv` | 字符串（可空串） | 键值对之间 / 键与值之间的连接符 |
 * | `canonical.encode` | `none`（默认）/ `urlencode` / `rfc3986` | 逐键逐值编码 |
 * | `dynamic.<名>.type` | `timestamp` / `random` / `ulid` | 动态值；`timestamp` 带 `unit: s\|ms`，`random` 带 `chars`/`len` |
 * | `template` | 模板串（默认 `{canonical}`） | 待签串 |
 * | `algorithm` | `md5`/`sha1`/`sha256`/`hmac-sha256`/… / `none` | `none` = 模板串本身就是签名 |
 * | `encode` | `hex` / `HEX` / `base64` | **大小写敏感**：`HEX` 输出大写（厂商文档里两者是不同输出） |
 * | `inject.into` | `params` / `headers` / `body` | 注入位置 |
 * | `inject.name` | 模板串（默认 `sign`） | 参数名 / 头名 |
 *
 * **模板占位符**：`{canonical}` · `{secret}` · `{key}` · `{method}` · `{url}` · `{<dynamic 名>}` · `{<参数名>}`；
 * **未命中的占位符原样保留**（便于排障，不静默清空）。
 *
 * ## 与旧体系的关系（D15：旧体系冻结，本类是新体系的独立实现）
 *
 * 语义**逐条对齐**旧 `base\http\signer\ConfigurableSigner`，包括它踩过的两个坑：
 *   ① 注入时必须 `[$name => $sign] + $params` —— PHP 并集**左优先**，写反了旧签名会赢（实测注入后仍是原值且不报错）；
 *   ② `HEX` 与 `hex` 是两种输出，**不能先 lowercase 再分支**（实测被压成小写、与手工复算不一致）。
 *
 * 差异一处：密钥引用改 `secret:<code>` → **`cred:<凭据code>.<键名>`**（新体系凭据是多键的）。
 * 旧写法**明确报错**并给出新写法，不静默取错值。
 */
final class ConfigurableSigner implements SignerInterface
{
    /** @var array 规则体 */
    private array $rule;

    /** @param array $rule 规则体（见类注释；空规则即抛） */
    public function __construct(array $rule)
    {
        if ($rule === []) {
            throw InteropException::config('配置化签名器缺少规则（rules 为空）');
        }
        $this->rule = $rule;
    }

    public function sign(array $ctx): array
    {
        // 阶段过滤：不匹配则"不改动"（合法：规则可声明只在 call 或只在 token 阶段生效）
        $want  = strtolower(trim((string) ($this->rule['stage'] ?? 'call')));
        $stage = strtolower(trim((string) ($ctx['stage'] ?? 'call')));
        if ($want !== 'both' && $want !== $stage) {
            return [];
        }

        $secret = $this->resolveRef((string) ($this->rule['secret'] ?? ''));
        $key    = $this->resolveRef((string) ($this->rule['key'] ?? ''));

        // 动态值（时间戳 / 随机数 / ULID）
        $dyn = [];
        foreach ((array) ($this->rule['dynamic'] ?? []) as $name => $spec) {
            $dyn[(string) $name] = self::buildDynamic((array) $spec);
        }

        $params    = is_array($ctx['params'] ?? null) ? $ctx['params'] : [];
        $headers   = is_array($ctx['headers'] ?? null) ? $ctx['headers'] : [];
        $canonical = self::buildCanonical((array) ($this->rule['canonical'] ?? []), $params, $headers);

        $vars = $dyn + [
            'canonical' => $canonical,
            'secret'    => $secret,
            'key'       => $key,
            'method'    => (string) ($ctx['method'] ?? ''),
            'url'       => (string) ($ctx['url'] ?? ''),
        ];
        // 参数名也可作占位符（未与上面重名时）
        foreach ($params as $k => $v) {
            if (is_scalar($v) && !isset($vars[(string) $k])) {
                $vars[(string) $k] = (string) $v;
            }
        }

        $plain = self::render((string) ($this->rule['template'] ?? '{canonical}'), $vars);
        $raw   = self::digest($plain, strtolower(trim((string) ($this->rule['algorithm'] ?? 'md5'))), $secret);
        $sign  = self::encode($raw, trim((string) ($this->rule['encode'] ?? 'hex')));

        return self::inject((array) ($this->rule['inject'] ?? []), $sign, $ctx, $vars);
    }

    // ────────────────────────── 纯函数（可单独复算，便于与手工结果对照） ──────────────────────────

    /**
     * 解析凭据引用
     *
     * `cred:<凭据code>.<键名>` → 取明文；其它一律按**字面量**原样返回。
     *
     * @throws InteropException 格式非法 / 旧写法 / 凭据取不到
     */
    public function resolveRef(string $ref): string
    {
        $ref = trim($ref);
        if ($ref === '') {
            return '';
        }
        if (str_starts_with($ref, 'cred:')) {
            $rest = substr($ref, 5);
            $pos  = strrpos($rest, '.');
            if ($pos === false || $pos === 0 || $pos === strlen($rest) - 1) {
                throw InteropException::config("凭据引用格式应为 cred:<凭据code>.<键名>：{$ref}");
            }
            return Vault::get(substr($rest, 0, $pos), substr($rest, $pos + 1));
        }
        if (str_starts_with($ref, 'secret:')) {
            throw InteropException::config(
                '旧体系的 secret:<code> 引用在新体系已不再支持（凭据是多键的），请改用 cred:<凭据code>.<键名>：' . $ref
            );
        }
        return $ref;
    }

    /** 构造动态值：timestamp（s/ms）/ random（alnum|digit|hex）/ ulid */
    public static function buildDynamic(array $spec): string
    {
        $type = strtolower(trim((string) ($spec['type'] ?? '')));
        switch ($type) {
            case 'timestamp':
                $unit = strtolower(trim((string) ($spec['unit'] ?? 's')));
                return $unit === 'ms' ? (string) (int) (microtime(true) * 1000) : (string) time();

            case 'random':
                $chars = strtolower(trim((string) ($spec['chars'] ?? 'alnum')));
                $len   = max(1, min(64, (int) ($spec['len'] ?? 16)));
                $pool  = match ($chars) {
                    'digit' => '0123456789',
                    'hex'   => '0123456789abcdef',
                    default => '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ',
                };
                $out = '';
                for ($i = 0; $i < $len; $i++) {
                    $out .= $pool[random_int(0, strlen($pool) - 1)];
                }
                return $out;

            case 'ulid':
                return \base\Ulid::generate();

            default:
                throw InteropException::config('动态值类型不支持：' . ($type === '' ? '(空)' : $type));
        }
    }

    /**
     * 参数规范化串
     *
     * @param array $params  请求参数
     * @param array $headers 请求头（`['K: V']` 形态，source=headers 时用）
     */
    public static function buildCanonical(array $cfg, array $params, array $headers): string
    {
        $source = strtolower(trim((string) ($cfg['source'] ?? 'params')));
        $pairs  = [];
        if ($source === 'headers') {
            foreach ($headers as $h) {
                $pos = strpos((string) $h, ':');
                if ($pos !== false) {
                    $pairs[trim(substr((string) $h, 0, $pos))] = trim(substr((string) $h, $pos + 1));
                }
            }
        } else {
            foreach ($params as $k => $v) {
                if (is_scalar($v) || $v === null) {
                    $pairs[(string) $k] = (string) $v;
                }
            }
        }

        $exclude = array_map('strval', (array) ($cfg['exclude'] ?? []));
        $include = array_map('strval', (array) ($cfg['include'] ?? []));
        $pairs   = array_filter(
            $pairs,
            static fn ($k): bool => !in_array($k, $exclude, true) && ($include === [] || in_array($k, $include, true)),
            ARRAY_FILTER_USE_KEY
        );

        $order = strtolower(trim((string) ($cfg['order'] ?? 'asc')));
        if ($order === 'asc') {
            ksort($pairs);
        } elseif ($order === 'desc') {
            krsort($pairs);
        }

        $encode = strtolower(trim((string) ($cfg['encode'] ?? 'none')));
        $kv     = (string) ($cfg['kv'] ?? '=');
        $join   = (string) ($cfg['join'] ?? '&');

        $parts = [];
        foreach ($pairs as $k => $v) {
            if ($encode === 'urlencode') {
                $k = urlencode($k);
                $v = urlencode($v);
            } elseif ($encode === 'rfc3986') {
                // 阿里云等要求 RFC3986：空格 %20、`+`/`*` 二次编码、`~` 不编码
                $k = str_replace(['+', '*'], ['%20', '%2A'], rawurlencode($k));
                $v = str_replace(['+', '*'], ['%20', '%2A'], rawurlencode($v));
            }
            $parts[] = $k . $kv . $v;
        }

        return implode($join, $parts);
    }

    /** 模板渲染：未命中的占位符**原样保留**（便于排障，不静默清空） */
    public static function render(string $tpl, array $vars): string
    {
        return (string) preg_replace_callback(
            '/\{([A-Za-z0-9_]+)\}/',
            static fn (array $m): string => array_key_exists($m[1], $vars) ? (string) $vars[$m[1]] : $m[0],
            $tpl
        );
    }

    /**
     * 摘要
     *
     * `hmac-*` 用 `$secret` 作 HMAC 密钥；`none` 表示"模板串本身就是签名"（厂商确有）。
     *
     * @param string $algorithm 已 lowercase
     * @throws InteropException 算法不支持 / hmac 缺密钥
     */
    public static function digest(string $plain, string $algorithm, string $secret): string
    {
        if (str_starts_with($algorithm, 'hmac-')) {
            if ($secret === '') {
                throw InteropException::config('签名算法 ' . $algorithm . ' 需要密钥，但规则未提供 secret');
            }
            $algo = substr($algorithm, 5);
            if (!in_array($algo, hash_hmac_algos(), true)) {
                throw InteropException::config('不支持的签名算法：' . $algorithm);
            }
            return hash_hmac($algo, $plain, $secret, true);
        }
        if ($algorithm === 'none') {
            return $plain;
        }
        if (!in_array($algorithm, hash_algos(), true)) {
            throw InteropException::config('不支持的签名算法：' . $algorithm);
        }

        return hash($algorithm, $plain, true);
    }

    /**
     * 编码：`none`（原样）/ `hex`（小写）/ `HEX`（大写）/ `base64`
     *
     * **大小写按原文判定**：厂商文档普遍用 `HEX` 表示大写、`hex` 表示小写 —— 两者是不同输出。
     * 判定口径：枚举值本身含大写字母即视为要大写输出，全小写则小写输出。
     *
     * `none` 的用途（2026-10-19 补）：配 `algorithm=none` 时，签名串本身就是**最终值**
     * （固定头 `product-code: W0602`、或凭据里已算好的 md5 token）。缺 `none` 时只能选
     * `hex`/`base64`，会把 `W0602` 变成 `5730363032` —— 表面"配好了"，服务端一律 401。
     *
     * @throws InteropException 编码不支持
     */
    public static function encode(string $raw, string $encode): string
    {
        $lower = strtolower($encode);
        if ($lower === 'none') {
            return $raw;
        }
        if ($lower === 'base64') {
            return base64_encode($raw);
        }
        if (in_array($lower, ['hex', 'hexup', 'hex-upper', 'upper'], true)) {
            $hex   = bin2hex($raw);
            $upper = $encode !== $lower;   // 原文含大写 → 大写输出
            return $upper ? strtoupper($hex) : $hex;
        }
        throw InteropException::config('不支持的编码方式：' . $encode);
    }

    /**
     * 注入签名
     *
     *   · `into=params`：并入请求参数（GET 拼 query / POST 进 JSON body）；
     *   · `into=headers`：追加请求头（名为 `name`）；
     *   · `into=body`：把签名放进 JSON body（在现有 params 基础上追加后整体替换 params）。
     *
     * ⚠ 顺序要紧：`[$name => $sign] + $params` 才是"签名覆盖同名原参数"（PHP 并集左优先）。
     */
    public static function inject(array $cfg, string $sign, array $ctx, array $vars): array
    {
        $into = strtolower(trim((string) ($cfg['into'] ?? 'params')));
        $name = self::render((string) ($cfg['name'] ?? 'sign'), $vars + ['sign' => $sign]);
        if (trim($name) === '') {
            throw InteropException::config('签名注入位置缺少名称（inject.name 为空）');
        }

        return match ($into) {
            'params', 'body' => ['params' => [$name => $sign] + (is_array($ctx['params'] ?? null) ? $ctx['params'] : [])],
            'headers'        => ['headers' => [$name . ': ' . $sign]],
            default          => throw InteropException::config('不支持的签名注入位置：' . $into),
        };
    }
}
