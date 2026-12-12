<?php

namespace base\approval;

use data\model\ApprovalConnection;
use data\model\ApprovalFlow;

/**
 * 审批引擎管理端：连接/流程解析 + 适配器注册表
 *
 * 与 `base\integration\IntegrationManager` 同范式（本项目内保持一致）：
 *   - 适配器注册表存**类名字符串**而非实例，便于延迟加载（未安装某驱动时本类仍可加载，
 *     缺失只在真正取实例时 fail-closed）；
 *   - 未注册的驱动**直接抛**，不静默回落默认实现（否则"配置写着钉钉、实际走了别家"这种串味极难排查）；
 *   - 连接行按 id 做**进程内缓存**（同一次请求里流程解析会反复读同一行）。
 *
 * 交付红线：本类在 extend/base/（交付物），不得引用 app\sys\* / app\api\*（R5）。
 */
class ApprovalManager
{
    /**
     * 适配器注册表：驱动标识 => 适配器类名
     *
     * 新增平台只加一行（类文件放 `extend/base/approval/adapter/`），不改任何调用方 ——
     * 这就是"供应商无关抽象层"的兑现方式。
     */
    protected static array $adapters = [
        'dingtalk' => 'base\approval\adapter\DingTalkAdapter',
        // 企业微信（审批应用）：2026-11-26 客户端真机跑通取令牌/模板详情，提交受"审批API权限"制约
        'wecom'    => 'base\approval\adapter\WeComAdapter',
    ];

    /** 适配器实例缓存：连接 id => AdapterInterface（一次请求内复用） */
    protected static array $instances = [];

    /** 连接行缓存：连接 id => array */
    protected static array $connections = [];

    /**
     * 注册/覆盖一个适配器（二开扩展点）
     *
     * 生产代码目前无调用点；给客户自建平台（泛微/致远/飞书等）留的口子，
     * 与 `IntegrationManager::registerAdapter()` 同口径。
     */
    public static function registerAdapter(string $driver, string $class): void
    {
        self::$adapters[$driver] = $class;
    }

    /**
     * 已注册的驱动清单（配置界面下拉选项用）
     *
     * @return string[]
     */
    public static function drivers(): array
    {
        return array_keys(self::$adapters);
    }

    /**
     * 清空进程内缓存（测试用：同一进程里改了连接配置后需要重读）
     */
    public static function flushCache(): void
    {
        self::$instances   = [];
        self::$connections = [];
    }

    /**
     * 读取连接行（带进程内缓存）
     *
     * @param string $connectionId cd_approval_connection.id（ULID）
     * @return array 连接行数组
     * @throws \RuntimeException 连接不存在/已停用
     */
    public static function connection(string $connectionId): array
    {
        $connectionId = trim($connectionId);
        if ($connectionId === '') {
            throw new \RuntimeException('审批连接 id 为空');
        }
        if (isset(self::$connections[$connectionId])) {
            return self::$connections[$connectionId];
        }

        $row = ApprovalConnection::find($connectionId);
        if (!$row) {
            throw new \RuntimeException("审批连接不存在或已删除（id={$connectionId}）");
        }

        $data = $row->toArray();
        if ((int) ($data['status'] ?? 1) !== 1) {
            throw new \RuntimeException('审批连接「' . (string) ($data['name'] ?? '') . '」已停用');
        }

        self::$connections[$connectionId] = $data;
        return $data;
    }

    /**
     * 读取流程定义行
     *
     * @param string $flowId cd_approval_flow.id（ULID）
     * @throws \RuntimeException 流程不存在/未启用
     */
    public static function flow(string $flowId): array
    {
        $row = ApprovalFlow::find(trim($flowId));
        if (!$row) {
            throw new \RuntimeException("审批流程定义不存在或已删除（id={$flowId}）");
        }
        $data = $row->toArray();
        if ((int) ($data['status'] ?? 1) !== 1) {
            throw new \RuntimeException('审批流程「' . (string) ($data['name'] ?? '') . '」已停用');
        }
        return $data;
    }

    /**
     * 按业务编码取流程定义（业务侧发起审批的入口：用可移植的 code，不用 ULID）
     *
     * 为什么用 code：ULID 每库各自生成、导出即断；业务代码/配方里必须引用业务键（项目红线之一）。
     *
     * @throws \RuntimeException 编码不存在 / 命中多条（配置歧义，不猜）
     */
    public static function flowByCode(string $code): array
    {
        $code = trim($code);
        if ($code === '') {
            throw new \RuntimeException('审批流程编码（code）为空');
        }

        $rows = ApprovalFlow::where('code', $code)->limit(2)->select();
        if (count($rows) === 0) {
            throw new \RuntimeException("未找到审批流程定义（code={$code}）");
        }
        if (count($rows) > 1) {
            // 唯一索引在 code 上，走到这里说明索引被绕过（例如手工改库）——fail-closed 不猜
            throw new \RuntimeException("审批流程编码「{$code}」存在多条定义，请先清理重复数据");
        }

        $data = $rows[0]->toArray();
        if ((int) ($data['status'] ?? 1) !== 1) {
            throw new \RuntimeException("审批流程「{$code}」已停用");
        }
        return $data;
    }

    /**
     * 取流程对应的适配器实例（连接 + 驱动校验 + 配置注入一次做完）
     *
     * @param array $flow 流程定义行（含 connection_id / ext_process_code）
     * @return adapter\AdapterInterface
     * @throws \RuntimeException 驱动未注册 / 类不存在 / 类未实现契约 / 配置缺项
     */
    public static function adapterFor(array $flow): adapter\AdapterInterface
    {
        $connectionId = trim((string) ($flow['connection_id'] ?? ''));
        if ($connectionId === '') {
            throw new \RuntimeException('审批流程未关联连接（connection_id），无法发起审批');
        }

        $connection = self::connection($connectionId);
        $driver     = trim((string) ($connection['driver'] ?? ''));
        $cacheKey   = $connectionId . ':' . $driver;

        // 缓存命中时也要确认模板编码没变（同一连接可挂多条流程，各自 processCode 不同）
        $processCode = trim((string) ($flow['ext_process_code'] ?? ''));
        $cacheKey   .= ':' . md5($processCode);

        if (isset(self::$instances[$cacheKey])) {
            return self::$instances[$cacheKey];
        }

        if ($driver === '') {
            throw new \RuntimeException('审批连接未配置平台驱动（driver）');
        }
        if (!isset(self::$adapters[$driver])) {
            throw new \RuntimeException("未注册的审批平台驱动「{$driver}」；可用：" . implode('、', self::drivers()));
        }

        $class = self::$adapters[$driver];
        if (!class_exists($class)) {
            throw new \RuntimeException("审批平台适配器类不存在：{$class}");
        }

        $adapter = new $class();
        if (!$adapter instanceof adapter\AdapterInterface) {
            throw new \RuntimeException("审批平台适配器未实现契约：{$class}");
        }
        // 二次核对驱动标识：注册错类时立刻暴露，而不是"配置写钉钉、实跑是别家"
        if ($adapter->supported() !== $driver) {
            throw new \RuntimeException("适配器驱动标识不匹配：连接配置为「{$driver}」，适配器声明为「{$adapter->supported()}」");
        }

        $adapter->connect(self::mergeConfig($connection, $processCode));
        self::$instances[$cacheKey] = $adapter;

        return $adapter;
    }

    /**
     * 合并连接与流程的配置，得到适配器需要的 cfg
     *
     * 取数口径：**只取适配器契约里声明的键**（不整行透传）—— 避免把 callback_token、
     * sign_key 这类密钥材料无意识扩散给适配器，也避免将来加列时适配器"意外拿到新键"。
     */
    public static function mergeConfig(array $connection, string $processCode = ''): array
    {
        return [
            'connection_id'      => (string) ($connection['id'] ?? ''),
            'driver'             => (string) ($connection['driver'] ?? ''),
            'corp_id'            => (string) ($connection['corp_id'] ?? ''),
            'agent_id'           => (string) ($connection['agent_id'] ?? ''),
            'submit_endpoint_id' => (string) ($connection['submit_endpoint_id'] ?? ''),
            'detail_endpoint_id' => (string) ($connection['detail_endpoint_id'] ?? ''),
            'list_endpoint_id'   => (string) ($connection['list_endpoint_id'] ?? ''),
            'withdraw_endpoint_id' => (string) ($connection['withdraw_endpoint_id'] ?? ''),
            'process_code'       => $processCode,
            // 回调验签解密材料：只在 parseCallback/callbackAck 里用，不参与出站请求
            'callback_token'     => (string) ($connection['callback_token'] ?? ''),
            'callback_aes_key'   => (string) ($connection['callback_aes_key'] ?? ''),
            // 快照链接签名密钥
            'sign_key'           => (string) ($connection['sign_key'] ?? ''),
        ];
    }

    /**
     * 取连接的快照签名密钥（快照页/链接签发用；不经过适配器）
     */
    public static function signKeyOf(string $connectionId): string
    {
        $connection = self::connection($connectionId);
        return (string) ($connection['sign_key'] ?? '');
    }
}
