<?php

namespace base\http;

/**
 * 凭据引用解析（`cred:<凭据code>.<键名>` → 解密明文）
 *
 * 从 `ConfigurableSigner::resolveRef` 提取的公共实现：签名器与其它组件
 * 共用同一套「fail-closed（不存在/停用/格式非法即抛）」口径，避免两份拷贝漂移。
 *
 * **2026-10-09（旧「API接口管理」下线）**：原 `secret:<code>` 分支（旧 `cd_http_secret` 密钥库）
 * 已随旧体系删除，**唯一**引用语法是 `cred:`（对接中心多键凭据，由 `Vault` 解密）。
 * 不带前缀的值仍按字面量原样返回（历史行为：允许直接把常量写进配置）。
 *
 * 为什么这个"字面量放行"必须留着、且必须放在 `cred:` 判断**之后**：
 * 2026-10-09 实测事故 —— 从旧体系迁来的签名器用 `cred:kingdee_jdy.client_id` 读凭据，
 * 彼时本方法对它一律"原样返回"，于是**这 26 个字符的引用串被当作真密钥发给了金蝶**，
 * 金蝶回 `errcode=5002`（认证失败），一路被误判成"凭据无效"。
 * 教训：**引用语法必须 fail-closed**，认不出的前缀不能静默当字面量。
 */
class SecretRef
{
    /**
     * 解析引用：`cred:<凭据code>.<键名>` 走对接中心 Vault；其它按字面量
     *
     * @throws \RuntimeException 引用格式非法 / 用的是已下线的旧语法 / 凭据不存在或已停用
     */
    public static function resolve(string $ref): string
    {
        $ref = trim($ref);
        if ($ref === '') {
            return '';
        }
        // 旧语法显式拒绝（**不能**落进下面的字面量分支 —— 那正是"引用串被当密钥发出去"的形态）
        if (str_starts_with($ref, 'secret:')) {
            throw new \RuntimeException(
                "凭据引用「{$ref}」用的是旧语法 secret:<code>：旧「API接口管理」的密钥库已下线，"
                . '请改用 cred:<凭据code>.<键名>（对接中心 → 对接凭据）'
            );
        }
        if (!str_starts_with($ref, 'cred:')) {
            return $ref;
        }
        $rest = substr($ref, 5);
        $pos  = strrpos($rest, '.');
        if ($pos === false || $pos === 0 || $pos === strlen($rest) - 1) {
            throw new \RuntimeException("凭据引用格式应为 cred:<凭据code>.<键名>：{$ref}");
        }
        return \base\interop\Vault\Vault::get(substr($rest, 0, $pos), substr($rest, $pos + 1));
    }

    /**
     * 清空凭据缓存（测试收尾 / 凭据轮换后调用）
     *
     * 转发到对接中心 `Vault` —— 本类不再自持缓存（旧密钥库的进程内缓存已随 `secret:` 分支退役）。
     */
    public static function flushCache(): void
    {
        \base\interop\Vault\Vault::flushCache();
    }
}
