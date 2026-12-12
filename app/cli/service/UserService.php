<?php
namespace app\cli\service;
//@gen:block use_block
use data\service\UserService as BaseUserService;
use think\Collection;
//@gen:end use_block

/**
 * UserService 业务层服务
 * 继承数据层 UserService，可在本类中添加业务逻辑或覆盖基类行为
 */
class UserService extends BaseUserService
{
    //@gen:keep customer_code_here
    /**
     * 密码字段名（取本应用登录配置，缺省 pwd）
     * 显式传本应用目录（cli）——CLI 环境无 HTTP 应用上下文，显式指定才能稳定读到
     * cd_application.config 的 login_pwd_field，保证加密口径与登录一致。
     * 可见性/签名必须与基类 data\service\UserService::pwdField() 对齐：
     * 基类是 protected（2026-10-01 下沉公共实现时改为 protected+可选 appDir），
     * 子类收窄成 private 会在类加载期抛 "Access level ... must be protected"
     * → 与 admin 侧同批问题（2026-10-04 admin 全量 Web 测试连带排查）。
     */
    protected static function pwdField(?string $appDir = null): string
    {
        try {
            $dir   = $appDir ?: 'cli';
            $field = (string) (app_login_cfg($dir)['login_pwd_field'] ?? '');
        } catch (\Throwable $e) {
            $field = '';
        }
        return $field !== '' ? $field : 'pwd';
    }

    /**
     * 密码加密（2026-09-14 B 档改口径）：新口令一律 bcrypt（pwd_make）；
     * 已是哈希形态的值原样放行，避免重复加密（兼容导入历史 md5 / 已 bcrypt 的值）
     * 可见性/签名对齐基类 data\service\UserService::encryptPwd()（protected + 可选 appDir），
     * 否则类加载期 "Access level ... must be protected"。
     */
    protected static function encryptPwd(array $data, ?string $appDir = null): array
    {
        $field = self::pwdField($appDir);
        if (!isset($data[$field]) || trim((string) $data[$field]) === '') {
            return $data;
        }
        $val = (string) $data[$field];
        if (!preg_match('/^[0-9a-f]{32}$/i', $val) && !str_starts_with($val, '$2')) {
            $data[$field] = pwd_make($val);
        }
        return $data;
    }

    /**
     * 新增用户：密码按平台口径加密后落库；同时标记 pwd_reset=1 —— 新建账号首次登录必须自行修改密码
     */
    public static function add(array $data, bool $cascade = true): int|string
    {
        $data = self::encryptPwd($data);
        $field = self::pwdField();
        if (!empty($data[$field])) {
            $data['pwd_reset'] = 1;
        }
        return parent::add($data, $cascade);
    }

    /**
     * 修改用户：密码留空 = 不改密码；填了则视为重置密码，按平台口径加密并标记 pwd_reset=1
     */
    public static function update(array $data, bool $cascade = true): int|string
    {
        $field = self::pwdField();
        if (!isset($data[$field]) || trim((string) $data[$field]) === '') {
            unset($data[$field]);
        } else {
            $data = self::encryptPwd($data);
            $data['pwd_reset'] = 1;
        }
        return parent::update($data, $cascade);
    }
    //@gen:end customer_code_here
}