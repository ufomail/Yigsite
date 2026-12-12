<?php
//@gen:protected
namespace data\service;

use data\model\UserBind;
use think\facade\Db;
use think\facade\Log;

/**
 * 用户渠道绑定服务（微信扫码登录 / api 微信登录共用 · 单一真源，2026-10-20）
 *
 * 软删语义：解绑与换绑均软删旧行（delete_time 非空）；在绑行一律 delete_time IS NULL。
 * 唯一性：`cd_table.unique_index = app_id|channel|identity|delete_time` 沿用 sync_field 惯例；
 * MySQL 唯一索引对 NULL 不去重，故「在绑唯一」的强约束由本服务的先查后写保证。
 *
 * **应用作用域（2026-11-03 新增 `app_id` 列）**：
 *  - 一个绑定行归属「哪个应用的账号空间」；`''` = 历史全局空间（加列前的 36 行已回填为 `''`）。
 *  - 所有方法末参 `$appId` 默认 `''`，**存量调用点零改动**，行为与加列前完全一致。
 *  - 多应用共用同一登录表（如 api 与 admin 都用 `cd_user`）时，应传**同一个** `$appId`，
 *    否则同一个账号在两个入口会各有一份绑定，互相找不到。
 *  - 新应用（如电子名片 `mp`）显式传自己的 `app_id`，即可与其它应用完全隔离。
 *
 * 变更事件（2026-10-21）：bind/unbind 提交成功后派发 `UserBindChanged`
 * （payload: action/user_id/channel/identity/unionid/bind_id），供下游监听同步自己的身份表；
 * 监听器异常只记 warning，不影响绑定主流程。
 *
 * @author guangtui
 */
class UserBindService
{
    /**
     * 给查询挂上应用作用域
     *
     * `''` 是历史全局空间：加列时存量行被回填为 `''`，但绕过本服务直接写库的路径
     * （历史脚本 / 测试夹具）可能落 NULL —— 两者语义相同，故一并匹配。
     * 非空作用域只精确匹配该 app_id。
     *
     * @param mixed  $query 查询构造器
     * @param string $appId 应用作用域（'' = 历史全局空间）
     * @return mixed
     */
    private static function applyScope($query, string $appId)
    {
        $appId = trim($appId);
        if ($appId === '') {
            return $query->where(function ($q) {
                $q->whereNull('app_id')->whereOr('app_id', '');
            });
        }
        return $query->where('app_id', $appId);
    }

    /** 微信渠道标识 */
    public const CHANNEL_WECHAT = 'wechat';

    /** 手机号渠道标识（2026-10-22：微信一键授权手机号后与 member/用户表绑定） */
    public const CHANNEL_PHONE = 'phone';

    /**
     * 绑定渠道身份
     *
     * 事务内完成「身份冲突 + unionid 冲突 + 旧行软删 + 新行写入」：
     * - 身份/unionid 已被他人占用 → 回滚并返回冲突（不抛裸异常）；
     * - 本人同渠道已有在绑行 → 软删旧行再插新行（换绑）。
     * 查询一律加行锁，避免并发下同时通过检查后写入重复在绑行。
     *
     * @param string      $appId    应用作用域（'' = 历史全局空间；新应用传自己的 app_id）
     * @return array{ok:bool,msg:string,id:string}
     */
    public static function bind(string $userId, string $channel, string $identity, ?string $unionid = null, string $appId = ''): array
    {
        $userId   = trim($userId);
        $channel  = trim($channel);
        $identity = trim($identity);
        $unionid  = ($unionid !== null && trim($unionid) !== '') ? trim($unionid) : null;
        $appId    = trim($appId);
        if ($userId === '' || $channel === '' || $identity === '') {
            return ['ok' => false, 'msg' => '绑定参数不完整', 'id' => ''];
        }

        Db::startTrans();
        try {
            // ① 身份冲突检查（行锁）：同一作用域 + channel|identity 在绑行已属他人 → 拒绝
            $held = self::applyScope(UserBind::where('channel', $channel)->where('identity', $identity), $appId)
                ->lock(true)->find();
            if ($held && (string) $held['user_id'] !== $userId) {
                Db::rollback();
                return ['ok' => false, 'msg' => '该渠道身份已绑定其他账号', 'id' => ''];
            }

            // ② unionid 冲突检查（行锁）：同一作用域内同一微信只能归属一个账号
            if ($unionid !== null) {
                $heldUnion = self::applyScope(UserBind::where('channel', $channel)->where('unionid', $unionid), $appId)
                    ->lock(true)->find();
                if ($heldUnion && (string) $heldUnion['user_id'] !== $userId) {
                    Db::rollback();
                    return ['ok' => false, 'msg' => '该微信已绑定其他账号', 'id' => ''];
                }
            }

            // ③ 换绑：本人同渠道旧行在事务内软删（不留「无在绑行」窗口）
            $old = self::applyScope(UserBind::where('user_id', $userId)->where('channel', $channel), $appId)
                ->lock(true)->find();
            if ($old) {
                self::softDeleteRow((string) $old['id']);
            }

            // ④ 写入新在绑行
            $id = \base\Ulid::generate();
            UserBind::create([
                'id'          => $id,
                'app_id'      => $appId,
                'user_id'     => $userId,
                'channel'     => $channel,
                'identity'    => $identity,
                'unionid'     => $unionid,
                'create_time' => time(),
            ]);
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            Log::error('用户绑定写入失败: ' . $e->getMessage());
            return ['ok' => false, 'msg' => '绑定失败，请稍后重试', 'id' => ''];
        }

        // 事务已提交后再派发：监听器读到的是已落库的在绑行（读不到半提交状态）
        self::dispatchChanged('bind', [
            'user_id'  => $userId,
            'channel'  => $channel,
            'identity' => $identity,
            'unionid'  => $unionid,
        ], $id);

        return ['ok' => true, 'msg' => '绑定成功', 'id' => $id];
    }

    /**
     * 解绑（软删本人该渠道在绑行）
     *
     * 事务内加行锁取行后软删，避免与并发换绑交错导致删错行。
     */
    public static function unbind(string $userId, string $channel, string $appId = ''): bool
    {
        $userId  = trim($userId);
        $channel = trim($channel);
        $appId   = trim($appId);
        if ($userId === '' || $channel === '') {
            return false;
        }

        Db::startTrans();
        $changed = [];
        $bindId  = '';
        try {
            $old = self::applyScope(UserBind::where('user_id', $userId)->where('channel', $channel), $appId)
                ->lock(true)->find();
            if (!$old) {
                Db::rollback();
                return false;
            }
            $changed = [
                'user_id'  => (string) $old['user_id'],
                'channel'  => (string) $old['channel'],
                'identity' => (string) $old['identity'],
                'unionid'  => $old['unionid'] !== null ? (string) $old['unionid'] : null,
            ];
            $bindId = (string) $old['id'];
            self::softDeleteRow($bindId);
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            Log::error('用户解绑失败: ' . $e->getMessage());
            return false;
        }

        self::dispatchChanged('unbind', $changed, $bindId);
        return true;
    }

    /**
     * 派发 UserBindChanged（供下游监听同步自己的身份表）
     *
     * **失败不影响主流程**：监听器异常只记 warning，绑定/解绑结果不变。
     * 无监听器时 TP 的 event() 是空操作，故不注册监听的部署零影响。
     *
     * payload：action=bind|unbind, user_id, channel, identity, unionid, bind_id。
     */
    private static function dispatchChanged(string $action, array $row, string $bindId): void
    {
        try {
            event('UserBindChanged', [
                'action'   => $action,
                'user_id'  => (string) ($row['user_id'] ?? ''),
                'channel'  => (string) ($row['channel'] ?? ''),
                'identity' => (string) ($row['identity'] ?? ''),
                'unionid'  => $row['unionid'] !== null ? (string) $row['unionid'] : null,
                'bind_id'  => $bindId,
            ]);
        } catch (\Throwable $e) {
            Log::warning('UserBindChanged 监听器执行失败（已忽略，不影响绑定结果）: ' . $e->getMessage());
        }
    }

    /**
     * 软删一行：delete_time 取「当前秒 + 重试序号」
     *
     * 唯一索引 channel|identity|delete_time 在软删墓碑同秒写入时会撞键
     * （同一身份反复解绑/换绑），故失败后顺延 1 秒重试，三次仍失败才抛出最后一个异常。
     */
    private static function softDeleteRow(string $id): void
    {
        $ts   = time();
        $last = null;
        for ($i = 0; $i < 3; $i++) {
            try {
                Db::name('user_bind')->where('id', $id)->update(['delete_time' => $ts + $i]);
                return;
            } catch (\Throwable $e) {
                $last = $e;
            }
        }
        if ($last !== null) {
            throw $last;
        }
    }

    /**
     * 按渠道身份查在绑行
     *
     * @param string $appId 应用作用域（'' = 历史全局空间）
     */
    public static function findByIdentity(string $channel, string $identity, string $appId = ''): ?array
    {
        $channel  = trim($channel);
        $identity = trim($identity);
        if ($channel === '' || $identity === '') {
            return null;
        }
        $row = self::applyScope(UserBind::where('channel', $channel)->where('identity', $identity), $appId)->find();
        return $row ? $row->toArray() : null;
    }

    /**
     * 按 unionid 兜底查在绑行（空 unionid 直接返回 null）
     *
     * @param string $appId 应用作用域（'' = 历史全局空间）
     */
    public static function findByUnionid(string $channel, string $unionid, string $appId = ''): ?array
    {
        $channel = trim($channel);
        $unionid = trim($unionid);
        if ($channel === '' || $unionid === '') {
            return null;
        }
        $row = self::applyScope(UserBind::where('channel', $channel)->where('unionid', $unionid), $appId)->find();
        return $row ? $row->toArray() : null;
    }

    /**
     * 查用户当前在绑行（一用户一渠道）
     *
     * @param string $appId 应用作用域（'' = 历史全局空间）
     */
    public static function bindOf(string $userId, string $channel, string $appId = ''): ?array
    {
        $userId  = trim($userId);
        $channel = trim($channel);
        if ($userId === '' || $channel === '') {
            return null;
        }
        $row = self::applyScope(UserBind::where('user_id', $userId)->where('channel', $channel), $appId)->find();
        return $row ? $row->toArray() : null;
    }
}
