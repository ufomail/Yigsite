<?php

namespace base\interop\Support;

use base\interop\Exception\InteropException;
use data\model\InteropApi;
use data\model\InteropAuth;
use data\model\InteropConnection;
use data\model\InteropCredential;
use data\model\InteropGroup;
use data\model\InteropLog;
use data\model\InteropMapping;
use data\model\InteropSigner;
use data\model\InteropState;

/**
 * 对接中心 · 资源注册表（2026-10-10 从 CLI 抽出，供 CLI 与「接入工作台」共用）
 *
 * **为什么要抽出来**：这张表是"哪些列可写、哪些必填、对应哪个模型"的**唯一事实源**。
 * 原先它只活在 `app\sys\command\Interop` 里，界面若再抄一份，两边必然漂移
 * （典型后果：界面能存进去的字段 CLI 不认、或界面临时放开了白名单而 CLI 仍拦着）。
 * 现在 CLI 用 `private const RES = Registry::RES;` 引用，界面调 `Registry::filterWritable()` 等，
 * 一处改动两边同时生效。
 *
 * ## 表结构
 *
 * ```
 * 资源名 => [模型类, 中文名, 必填列[], 可写列[]]
 * ```
 *
 * `可写列` 即写入白名单：白名单之外的键一律丢弃（**不静默落脏数据**）。
 * `必填列` 只在**新建**时校验；编辑时按"传了才改"处理（与生成器页面一致）。
 *
 * 只读资源（`state` / `log`）的可写列为空 —— 它们由内核引擎写入，不该手工改。
 *
 * @author guangtui
 */
final class Registry
{
    /** 资源登记：资源名 => [模型类, 中文名, 必填列, 可写列] */
    public const RES = [
        'group' => [
            InteropGroup::class, '对接分组', ['name'],
            ['pid', 'name', 'code', 'sortid', 'status', 'remark'],
        ],
        'connection' => [
            InteropConnection::class, '外部连接', ['name', 'code', 'base_url'],
            ['group_id', 'name', 'code', 'driver', 'base_url', 'env_tag', 'timeout_connect',
                'timeout_read', 'verify_ssl', 'proxy', 'rate_limit_ms', 'concurrency', 'gate_wait_ms', 'status', 'remark'],
        ],
        'credential' => [
            InteropCredential::class, '对接凭据', ['name', 'code'],
            ['connection_id', 'name', 'code', 'status', 'remark'],   // keys/values 走专门路径（Vault 加密）
        ],
        'auth' => [
            InteropAuth::class, '认证方式', ['name', 'code', 'kind'],
            ['connection_id', 'name', 'code', 'kind', 'credential_id', 'signer_id',
                'captcha_api_id', 'refresh_ahead', 'config', 'status', 'remark'],
        ],
        'api' => [
            InteropApi::class, '外部接口', ['name', 'code', 'connection_id', 'path'],
            ['connection_id', 'auth_id', 'signer_id', 'mapping_id', 'name', 'code', 'method', 'path',
                'body_type', 'request_schema', 'response_type', 'response_schema',
                'timeout_read', 'retry', 'follow_redirect', 'usage_note', 'status', 'remark'],
        ],
        'signer' => [
            InteropSigner::class, '对接签名器', ['name', 'code'],
            ['name', 'code', 'mode', 'class', 'rules', 'stage', 'status', 'remark'],
        ],
        'mapping' => [
            InteropMapping::class, '数据映射', ['name', 'code'],
            ['name', 'code', 'request_rules', 'response_rules', 'status', 'remark'],
        ],
        'state' => [InteropState::class, '对接状态', [], []],
        'log'   => [InteropLog::class, '对接流水', [], []],
    ];

    /** 只读资源（由引擎写入，工具与 CLI 都只能看） */
    public const READONLY = ['state', 'log'];

    /** 可在界面上"快速新增/修改"的资源（顺序即界面展示顺序，按接入的先后关系排） */
    public const WRITABLE_ORDER = ['group', 'connection', 'credential', 'signer', 'auth', 'mapping', 'api'];

    public static function has(string $entity): bool
    {
        return isset(self::RES[$entity]);
    }

    public static function assertHas(string $entity): void
    {
        if (!self::has($entity)) {
            throw InteropException::config('未知资源：' . $entity . '（可选：' . implode('、', array_keys(self::RES)) . '）');
        }
    }

    /** @return array{0:string,1:string,2:array,3:array} [模型类, 中文名, 必填列, 可写列] */
    public static function meta(string $entity): array
    {
        self::assertHas($entity);

        return self::RES[$entity];
    }

    public static function model(string $entity): string
    {
        return self::meta($entity)[0];
    }

    public static function label(string $entity): string
    {
        return self::meta($entity)[1];
    }

    public static function writable(string $entity): array
    {
        return self::meta($entity)[3];
    }

    public static function required(string $entity): array
    {
        return self::meta($entity)[2];
    }

    public static function isReadonly(string $entity): bool
    {
        return in_array($entity, self::READONLY, true);
    }

    /** 白名单过滤：白名单之外的键一律丢弃（**调用方拿到的一定是可写子集**） */
    public static function filterWritable(string $entity, array $data): array
    {
        return array_intersect_key($data, array_flip(self::writable($entity)));
    }

    /**
     * 必填校验（只对新建生效；编辑时"传了才改"）
     *
     * @param array $data     已过滤的数据
     * @param bool  $isCreate true=新建（必填列必须齐）；false=编辑（跳过）
     */
    public static function assertRequired(string $entity, array $data, bool $isCreate = true): void
    {
        if (!$isCreate || self::isReadonly($entity)) {
            return;
        }
        $missing = [];
        foreach (self::required($entity) as $col) {
            if (!isset($data[$col]) || (is_string($data[$col]) && trim($data[$col]) === '')) {
                $missing[] = $col;
            }
        }
        if ($missing !== []) {
            throw InteropException::config(self::label($entity) . '缺少必填项：' . implode('、', $missing));
        }
    }

    /**
     * 界面用的资源清单（含中文名/必填/可写列，供前端动态渲染表单）
     *
     * @return array<int, array{entity:string,label:string,required:array,writable:array,readonly:bool}>
     */
    public static function manifest(): array
    {
        $out = [];
        foreach (self::WRITABLE_ORDER as $entity) {
            [$model, $label, $required, $writable] = self::RES[$entity];
            $out[] = [
                'entity'   => $entity,
                'label'    => $label,
                'required' => array_values($required),
                'writable' => array_values($writable),
                'readonly' => false,
            ];
        }

        return $out;
    }
}
