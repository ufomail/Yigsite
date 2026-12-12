<?php
namespace base\package;

/**
 * 包签名/密钥族（2026-10-24 从 base\PackageService 抽出，P1-10 巨型类拆分）
 * ============================================================================
 * 只承载清单签名、验签、密钥对与 OpenSSL 配置相关方法；`$this` / `self::` 仍指向
 * 使用它的 PackageService（trait 编译期并入类）。行为不变：方法体逐字未改。
 */
trait PackageSignatureTrait
{

    /**
     * 对 manifest 签名（RSA-SHA256，返回 base64 签名）
     *
     * 覆盖范围＝**除 `signature` 自身以外的整份 manifest**（含 `checksum.files` 逐文件哈希），
     * 因此"签名通过"等价于"清单与全部代码文件未被篡改"。序列化走 `canonicalJson()`
     * （递归键排序），避免键序差异导致验签失败。
     *
     * @param array  $manifest       包清单
     * @param string $privateKeyFile 私钥 PEM 文件（缺省 `runtime/package-key/private.pem`）
     * @throws \RuntimeException openssl 不可用 / 私钥缺失或非法
     */
    public static function signManifest(array $manifest, string $privateKeyFile = ''): string
    {
        self::assertOpenssl();
        $file = $privateKeyFile !== '' ? $privateKeyFile : self::defaultKeyDir() . '/private.pem';
        if (!is_file($file)) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_key_missing_pre', '私钥文件不存在：') . $file . ui_lang('ui_pkgmsg_key_missing_suf', '（先用 `php gtsys pack keygen` 生成）'));
        }
        $key = openssl_pkey_get_private((string) file_get_contents($file));
        if ($key === false) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_key_unusable_pre', '私钥不可用（PEM 格式错误或已加密）：') . $file);
        }
        $payload = self::canonicalJson($manifest);
        $sig     = '';
        if (!openssl_sign($payload, $sig, $key, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_sign_failed_pre', '签名失败：') . (string) openssl_error_string());
        }
        return base64_encode($sig);
    }


    /**
     * 验签（manifest 自带 `signature` 字段）
     *
     * @param array  $manifest      包清单（含 signature）
     * @param string $publicKeyPem  公钥 PEM 内容（不是路径）
     * @return bool true=验签通过；false=签名不匹配/公钥非法/无签名
     */
    public static function verifyManifestSignature(array $manifest, string $publicKeyPem): bool
    {
        $sig = trim((string) ($manifest['signature'] ?? ''));
        if ($sig === '' || trim($publicKeyPem) === '' || !function_exists('openssl_verify')) {
            return false;
        }
        $key = openssl_pkey_get_public($publicKeyPem);
        if ($key === false) {
            return false;
        }
        $payload = self::canonicalJson($manifest);
        return openssl_verify($payload, (string) base64_decode($sig, true), $key, OPENSSL_ALGO_SHA256) === 1;
    }


    /**
     * 目标环境的签名策略（预检用）
     *
     * 公钥来源优先级：应用 config `package_public_key`（PEM 内容）→ 应用 config
     * `package_public_key_file`（路径）→ `runtime/package-key/public.pem`（缺省约定）。
     * 强制开关：应用 config `package_require_signature`（`1`=必须有有效签名，默认 `0`）。
     *
     * @return array{required:bool,public_key:string}
     */
    public static function signaturePolicy($appId = 0): array
    {
        $required  = false;
        $publicKey = '';

        if (has_id($appId)) {
            $app = self::appById($appId);
            $cfg = [];
            if ($app && !empty($app['config'])) {
                $decoded = json_decode((string) $app['config'], true);
                $cfg = is_array($decoded) ? $decoded : [];
            }
            $required = !empty($cfg['package_require_signature']);
            if (!empty($cfg['package_public_key'])) {
                $publicKey = (string) $cfg['package_public_key'];
            } elseif (!empty($cfg['package_public_key_file']) && is_file((string) $cfg['package_public_key_file'])) {
                $publicKey = (string) file_get_contents((string) $cfg['package_public_key_file']);
            }
        }
        if (trim($publicKey) === '') {
            $default = self::defaultKeyDir() . '/public.pem';
            if (is_file($default)) {
                $publicKey = (string) file_get_contents($default);
            }
        }
        return ['required' => $required, 'public_key' => $publicKey];
    }


    /**
     * 生成 RSA 密钥对（`php gtsys pack keygen` 用）
     *
     * @param string $dir        输出目录（缺省 `runtime/package-key`）
     * @param int    $bits       密钥长度（2048 起步；4096 更慢但更稳）
     * @param bool   $overwrite  已存在时是否覆盖
     * @return array{dir:string,private:string,public:string,bits:int}
     * @throws \RuntimeException openssl 不可用 / 目录不可写 / 已存在且未允许覆盖
     */
    public static function generateKeyPair(string $dir = '', int $bits = 2048, bool $overwrite = false): array
    {
        self::assertOpenssl();
        $dir = $dir !== '' ? rtrim(str_replace('\\', '/', $dir), '/') : self::defaultKeyDir();
        self::mkDir($dir);
        $privFile = $dir . '/private.pem';
        $pubFile  = $dir . '/public.pem';
        if (!$overwrite && (is_file($privFile) || is_file($pubFile))) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_key_exists_pre', '密钥已存在：') . $dir . ui_lang('ui_pkgmsg_key_exists_suf', '（确需重建请先手工删除，或换 --out= 目录）'));
        }
        $res = openssl_pkey_new(self::opensslConfig() + [
            'private_key_bits' => $bits,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        if ($res === false) {
            throw new \RuntimeException(
                '生成密钥失败：' . (string) openssl_error_string()
                . '；Windows 下通常是缺 openssl.cnf（PHP 官方构建在 <php>/extras/ssl/openssl.cnf，'
                . '可用 OPENSSL_CONF 环境变量指定，引擎也会自动探测）'
            );
        }
        $privPem = '';
        openssl_pkey_export($res, $privPem, null, self::opensslConfig());
        $details = openssl_pkey_get_details($res);
        $pubPem  = is_array($details) ? (string) ($details['key'] ?? '') : '';
        if ($privPem === '' || $pubPem === '') {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_key_export_pre', '导出密钥失败：') . (string) openssl_error_string());
        }
        if (@file_put_contents($privFile, $privPem) === false || @file_put_contents($pubFile, $pubPem) === false) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_key_write_pre', '写入密钥文件失败（检查目录写权限）：') . $dir);
        }
        @chmod($privFile, 0600);

        return ['dir' => $dir, 'private' => $privFile, 'public' => $pubFile, 'bits' => $bits];
    }


    /** 待签/待验的规范化 JSON（递归按键名排序；与运行时环境无关，可复算） */
    public static function canonicalJson(array $data): string
    {
        $payload = $data;
        unset($payload['signature'], $payload['signed_at']);
        self::ksortRecursive($payload);
        return (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }


    /** 默认密钥目录（项目根 runtime/package-key） */
    private static function defaultKeyDir(): string
    {
        return rtrim(self::runtimeRoot(), '/') . '/' . self::KEY_DIR;
    }


    /** 递归按键名排序（`ksort` 只处理一层） */
    private static function ksortRecursive(array &$data): void
    {
        ksort($data);
        foreach ($data as &$v) {
            if (is_array($v)) {
                self::ksortRecursive($v);
            }
        }
        unset($v);
    }


    /** openssl 扩展可用性闸门（签名功能的前置条件；不可用时给出可读原因） */
    private static function assertOpenssl(): void
    {
        if (!function_exists('openssl_sign') || !function_exists('openssl_pkey_new')) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_no_openssl', 'PHP 未启用 openssl 扩展：签名/验签不可用（php.ini 打开 extension=openssl）'));
        }
    }


    /**
     * openssl 配置（`openssl_pkey_new` 的 `config` 参数）
     *
     * Windows 下 PHP 官方构建不会自动找到自带的 `extras/ssl/openssl.cnf`，缺它时 `openssl_pkey_new`
     * 直接报 `error:80000003:system library::No such process`（2026-09-20 实测踩到）。
     * 探测顺序：`OPENSSL_CONF` 环境变量 → `<php>/extras/ssl/openssl.cnf` → `<php>/extras/openssl/openssl.cnf`
     * → **自建最小 cnf 落到 `runtime/package-key/openssl.cnf`**（自包含，客户环境无需额外配置）。
     *
     * @return array<string,string> 可直接 `+` 进 openssl_* 的 options 数组
     */
    private static function opensslConfig(): array
    {
        $env = (string) getenv('OPENSSL_CONF');
        if ($env !== '' && is_file($env)) {
            return ['config' => $env];
        }
        $phpDir = dirname((string) PHP_BINARY);
        foreach ([
            $phpDir . '/extras/ssl/openssl.cnf',
            $phpDir . '/extras/openssl/openssl.cnf',
            $phpDir . '/openssl.cnf',
        ] as $cand) {
            if (is_file($cand)) {
                return ['config' => $cand];
            }
        }
        // 兜底：写一份最小 cnf（生成 RSA 密钥只需 [req] 段与 distinguished_name 声明）
        $file = self::defaultKeyDir() . '/openssl.cnf';
        if (!is_file($file)) {
            self::mkDir(dirname($file));
            @file_put_contents(
                $file,
                "[ req ]\ndefault_md = sha256\ndistinguished_name = req_distinguished_name\nprompt = no\n"
                . "[ req_distinguished_name ]\nCN = gtsys package\n"
            );
        }
        return is_file($file) ? ['config' => $file] : [];
    }

}
