<?php

namespace app\api\service;

use base\miniapp\AuthService as MpAuth;
use base\miniapp\TokenService;
use data\service\UserBindService;
use think\facade\Db;

/**
 * API 微信认证业务服务（2026-10-23）
 *
 * 从 `app/api/controller/Wx.php` 抽出：code→openid、按 cd_user_bind 定位/自动注册、
 * 手机号绑定落库、注销。协议能力委托 `base\miniapp\AuthService`/`TokenService`，
 * 控制器只做参数校验和响应信封。
 *
 * 用户表由 `app_login_cfg()` 按应用 config 决定，故这里保留可配置表名查询；
 * 绑定关系始终走 `UserBindService`（channel=wechat/phone）。
 *
 * @author guangtui
 */
class WxAuthService
{
    private MpAuth $auth;

    public function __construct(?MpAuth $auth = null)
    {
        $this->auth = $auth ?? new MpAuth();
    }

    /** 小程序登录：wx.login code → openid → 定位/注册 → token */
    public function loginByCode(string $code): array
    {
        $sess = $this->auth->code2Session($code);
        return $this->resolveWxUser(
            (string) ($sess['openid'] ?? ''),
            isset($sess['unionid']) ? (string) $sess['unionid'] : null
        );
    }

    /** 网页授权登录：已拿到的 openid/unionid → 定位/注册 → token */
    public function loginByOpenid(string $openid, ?string $unionid = null): array
    {
        return $this->resolveWxUser($openid, $unionid);
    }

    /**
     * 手机号绑定：授权 code → 手机号 → cd_user_bind(phone) + 登录表手机号列
     *
     * @return array{ok:bool,msg:string,uid?:string,phone?:string,masked?:string}
     */
    public function bindPhone(string $uid, string $code): array
    {
        $uid = trim($uid);
        if ($uid === '' || str_starts_with($uid, 'c:')) {
            return ['ok' => false, 'msg' => '请先登录'];
        }
        try {
            $info = $this->auth->phoneNumber($code);
        } catch (\Throwable $e) {
            return ['ok' => false, 'msg' => $e->getMessage()];
        }
        $phone = trim((string) ($info['purePhoneNumber'] ?? ''));
        if ($phone === '') {
            return ['ok' => false, 'msg' => '微信未返回手机号'];
        }

        $cfg   = app_login_cfg();
        $table = (string) ($cfg['login_table'] ?? '');
        $pk    = (string) ($cfg['login_pk'] ?? '');
        $field = (string) app_cfg(null, 'login_mobile_field', 'mobile');
        $ident = '/^[A-Za-z_][A-Za-z0-9_]{0,63}$/';
        if (preg_match($ident, $table) !== 1 || preg_match($ident, $pk) !== 1 || preg_match($ident, $field) !== 1) {
            return ['ok' => false, 'msg' => '登录表手机号配置不合法'];
        }

        try {
            $query  = Db::name($table);
            $fields = Db::getTableFieldsInfo($query->getTable());
            if (!isset($fields[$field])) {
                return ['ok' => false, 'msg' => '登录表未配置手机号列：' . $field];
            }
            $row = $query->where($pk, $uid)->find();
            if (!$row) {
                return ['ok' => false, 'msg' => '账号不存在'];
            }
            // 同手机号已属其他账号 → 拒绝（与 UserBind 唯一性口径一致，提前给可读文案）
            $dup = Db::name($table)->where($field, $phone)->where($pk, '<>', $uid);
            if (isset($fields['delete_time'])) {
                $dup->whereNull('delete_time');
            }
            if ($dup->find()) {
                return ['ok' => false, 'msg' => '该手机号已绑定其他账号'];
            }

            // 先写绑定（内部事务），再更新登录表；更新失败则回滚绑定，避免“绑了但资料没落”
            $bind = UserBindService::bind($uid, UserBindService::CHANNEL_PHONE, $phone);
            if (!$bind['ok']) {
                return ['ok' => false, 'msg' => $bind['msg']];
            }
            try {
                Db::name($table)->where($pk, $uid)->update([$field => $phone]);
            } catch (\Throwable $e) {
                UserBindService::unbind($uid, UserBindService::CHANNEL_PHONE);
                return ['ok' => false, 'msg' => '手机号保存失败，请稍后重试'];
            }
        } catch (\Throwable $e) {
            return ['ok' => false, 'msg' => '手机号绑定失败，请稍后重试'];
        }

        $masked = strlen($phone) >= 7
            ? substr($phone, 0, 3) . '****' . substr($phone, -4)
            : $phone;
        return ['ok' => true, 'msg' => '绑定成功', 'uid' => $uid, 'phone' => $phone, 'masked' => $masked];
    }

    /** 注销当前 token（黑名单） */
    public function logout(string $token): void
    {
        $this->auth->logout($token);
    }

    /**
     * 查找或自动注册微信用户并签发 JWT（登录/授权回调共用）
     *
     * @return array{ok:bool,msg:string,uid:mixed,openid:string,token:string}
     */
    private function resolveWxUser(string $openid, ?string $unionid): array
    {
        $fail = static fn(string $msg): array => [
            'ok' => false, 'msg' => $msg, 'uid' => null, 'openid' => '', 'token' => '',
        ];
        if ($openid === '') {
            return $fail('微信未返回openid');
        }
        $cfg = app_login_cfg();
        $ch  = UserBindService::CHANNEL_WECHAT;

        // 绑定表为唯一真源：openid 精确命中 → unionid 兜底
        $bind = UserBindService::findByIdentity($ch, $openid);
        if (!$bind && $unionid !== null && $unionid !== '') {
            $bind = UserBindService::findByUnionid($ch, $unionid);
            if ($bind) {
                // 命中即补绑新 openid（换微信号/换 appid）；先确认用户行仍存在，避免给已删用户刷脏绑定
                $bu = Db::name($cfg['login_table'])->where($cfg['login_pk'], (string) $bind['user_id'])->find();
                if ($bu) {
                    UserBindService::bind((string) $bind['user_id'], $ch, $openid, $unionid);
                }
            }
        }
        if ($bind) {
            $uid  = (string) $bind['user_id'];
            $user = Db::name($cfg['login_table'])->where($cfg['login_pk'], $uid)->find();
            if ($user) {
                // 账号状态检查与 admin 登录同口径（login_status_field 默认 status）
                $statusField = (string) app_cfg(null, 'login_status_field', 'status');
                $statusVal   = $statusField !== '' ? ($user[$statusField] ?? null) : null;
                if ($statusVal !== null && (string) $statusVal !== '1') {
                    return $fail('账号已被禁用，请联系管理员');
                }
                return [
                    'ok' => true, 'msg' => '登录成功', 'uid' => $uid,
                    'openid' => $openid, 'token' => TokenService::issue($uid),
                ];
            }
            // 绑定行存在但用户已被物理删除：清理脏绑定，按未绑定继续
            UserBindService::unbind($uid, $ch);
        }

        // 未命中：wx_auto_register 默认 1 = 自动建号；显式置 0 则拒
        if (!(int) app_cfg(null, 'wx_auto_register', 1)) {
            return $fail('该微信未绑定账号');
        }
        // 账号列 = wx_ + md5(openid) 前 16 位（不落 openid 原文）；密码列 = bcrypt(随机串)
        $ins = [
            $cfg['login_user_field'] => 'wx_' . substr(md5($openid), 0, 16),
            $cfg['login_pwd_field']  => pwd_make(bin2hex(random_bytes(16))),
        ];
        // 主键形态分流：ULID 主键表不能 insertGetId（恒返回 0）
        $autoIncPk = (string) (Db::getTableFieldsInfo(Db::name($cfg['login_table'])->getTable())['_autoinc'] ?? '');
        Db::startTrans();
        try {
            if ($autoIncPk === (string) $cfg['login_pk']) {
                $uid = Db::name($cfg['login_table'])->insertGetId($ins);
            } else {
                $ins[$cfg['login_pk']] = \base\Ulid::generate();
                Db::name($cfg['login_table'])->insert($ins);
                $uid = $ins[$cfg['login_pk']];
            }
            // 用户行与绑定行同事务：任一失败整体回滚，避免“有号无绑定”的孤儿账号
            $r = UserBindService::bind(
                (string) $uid,
                $ch,
                $openid,
                ($unionid !== null && $unionid !== '') ? $unionid : null
            );
            if (!$r['ok']) {
                throw new \RuntimeException($r['msg']);
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            \think\facade\Log::error('微信自动注册失败: ' . $e->getMessage());
            return $fail('登录失败，请稍后重试');
        }
        return [
            'ok' => true, 'msg' => '登录成功', 'uid' => $uid,
            'openid' => $openid, 'token' => TokenService::issue((string) $uid),
        ];
    }
}
