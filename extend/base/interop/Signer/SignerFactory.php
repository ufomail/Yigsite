<?php
namespace base\interop\Signer;

use base\interop\Contract\SignerInterface;
use base\interop\Exception\InteropException;
use data\model\InteropSigner;

/**
 * 签名器工厂（2026-10-08，Interop P1）
 *
 * 按 `cd_interop_signer` 行分派：
 *   · `mode=config` → {@see ConfigurableSigner}（声明式规则，规则 JSON 来自 `rules` 列）；
 *   · `mode=class`  → 手写类（`class` 列全名，须实现 {@see SignerInterface}）。
 *
 * ## fail-closed（与旧体系同口径）
 *
 *   · 签名器行不存在 / 已停用 / 规则为空 / 类不存在 / 类未实现接口 —— **一律抛**；
 *   · **绝不静默跳过签名**：那在下游只会表现为 4008/401 这类含糊错误，排障成本极高。
 *
 * ## 进程内复用
 *
 * 同一签名器 code 在一次请求内只实例化一次（`$instances`）；签名器若有前置请求缓存
 * （如两跳取中间凭据），复用能省掉重复往返。
 */
final class SignerFactory
{
    /** @var array<string,SignerInterface> code → 实例 */
    protected static array $instances = [];

    /** @var array<string,SignerInterface> **显式注册**的实例（优先于查库；单测注入缝，2026-10-09 评审改进） */
    protected static array $registered = [];

    /**
     * 注册一个签名器实例 —— **单测注入缝**（2026-10-09 设计评审改进）
     *
     * **为什么需要**：`makeByCode()` 要**查库**，导致单测必须建真实 `cd_interop_signer` 行、用完再删
     * （`InteropAuthTest` 的 `makeClassSigner()` 就是这么绕的）。注册后 `makeByCode()` 命中即用，**不碰库**。
     * 对照旧引擎有 `registerSigner()` —— 新内核此前缺这个缝（报告 §4 第 1 项）。
     *
     * @param string $codeOrId 签名器 code 或 id（与 `makeByCode()` 入参同口径）
     */
    public static function register(string $codeOrId, SignerInterface $signer): void
    {
        $key = trim($codeOrId);
        if ($key === '') {
            throw InteropException::config('注册签名器时 code/id 不能为空');
        }
        self::$registered[$key] = $signer;
        unset(self::$instances[$key]);   // 覆盖注册后，旧实例作废
    }

    /** 清空注册表（测试收尾）—— **只清显式注册的**，不动按行实例化的缓存 */
    public static function forgetRegistered(): void
    {
        self::$registered = [];
    }

    /**
     * 按签名器行造实例
     *
     * @param array $row cd_interop_signer 行（含 code/mode/class/rules/status）
     * @throws InteropException 停用 / 配置不全 / 类不可用
     */
    public static function make(array $row): SignerInterface
    {
        $code = trim((string) ($row['code'] ?? ''));
        if ($code === '') {
            throw InteropException::config('签名器缺少 code');
        }
        if ((int) ($row['status'] ?? 1) === 0) {
            throw InteropException::config("签名器「{$code}」已停用");
        }
        if (isset(self::$instances[$code])) {
            return self::$instances[$code];
        }

        $mode = strtolower(trim((string) ($row['mode'] ?? 'class')));
        if ($mode === 'config') {
            $rules = trim((string) ($row['rules'] ?? ''));
            if ($rules === '') {
                throw InteropException::config("配置化签名器「{$code}」未填写规则（rules 为空）");
            }
            $rule = json_decode($rules, true);
            if (!is_array($rule)) {
                throw InteropException::config("配置化签名器「{$code}」的规则不是合法 JSON（" . json_last_error_msg() . '）');
            }
            return self::$instances[$code] = new ConfigurableSigner($rule);
        }
        // 2026-10-19：静态头签名器（固定几个请求头，不做摘要）。
        // 单独一个 mode 而不是让 mode=class 的构造器带参 —— 签名器类一律 new $class()（无参），
        // 改那条口径会波及从旧体系迁来的 4 个手写签名器。
        if ($mode === StaticHeadersSigner::MODE) {
            $rules = trim((string) ($row['rules'] ?? ''));
            if ($rules === '') {
                throw InteropException::config("静态头签名器「{$code}」未填写规则（rules 为空）");
            }
            $rule = json_decode($rules, true);
            if (!is_array($rule)) {
                throw InteropException::config("静态头签名器「{$code}」的规则不是合法 JSON（" . json_last_error_msg() . '）');
            }
            return self::$instances[$code] = new StaticHeadersSigner($rule);
        }

        // mode=class：手写类
        $class = trim((string) ($row['class'] ?? ''));
        if ($class === '') {
            throw InteropException::config("签名器「{$code}」未配置实现类（class 为空）");
        }
        if (!class_exists($class)) {
            throw InteropException::config("签名器「{$code}」的实现类不存在：{$class}");
        }
        $obj = new $class();
        if ($obj instanceof SignerInterface) {
            return self::$instances[$code] = $obj;
        }
        // 旧体系签名器（base\http\SignerInterface）：自动包一层适配器 ——
        // 使从 cd_http_signer 迁过来的 4 个手写签名器**在新体系里真能用**
        // （2026-10-08 数据迁移批次 3；迁移时 class 列原样保留旧类名）。
        if ($obj instanceof \base\http\SignerInterface) {
            return self::$instances[$code] = new LegacySignerAdapter($obj);
        }
        throw InteropException::config("签名器「{$code}」的实现类未实现 SignerInterface：{$class}");
    }

    /** 按 code/id 从库里取行再实例化（缺失即抛）；**显式注册的优先**，命中则不查库 */
    public static function makeByCode(string $codeOrId): SignerInterface
    {
        // 先看显式注册（单测注入 / 运行期覆盖）—— 命中即用，**不碰库**
        $key = trim($codeOrId);
        if (isset(self::$registered[$key])) {
            return self::$instances[$key] = self::$registered[$key];
        }

        $row = InteropSigner::whereNull('delete_time')
            ->where(function ($w) use ($codeOrId) {
                $w->where('id', $codeOrId)->whereOr('code', $codeOrId);
            })->find();
        if (!$row) {
            throw InteropException::config("签名器「{$codeOrId}」不存在或已删除");
        }
        return self::make($row->toArray());
    }

    /** 清空实例缓存（测试收尾；签名器改规则后也建议清） */
    public static function forget(): void
    {
        self::$instances = [];
    }
}
