<?php
/**
 * base\FileScope —— 文件库的可见范围（题目 I4：跨应用、跨用户不可枚举）
 *
 * 背景：UEditor 的 `listimage` 曾只查 `status=1`，任意登录账号都能借它枚举全站上传文件
 * （IT-20261122-01-C）。修复后逻辑散在控制器里，无法单独复跑；抽到本类后，
 * “谁能看见哪些文件”变成一条可单测的规则。
 *
 * 规则（fail-closed）：
 *   1. 只返回 `status=1` 且未软删的行；
 *   2. 调用方给了应用名 → 只返回该应用的行；
 *   3. 非超管 → 只返回**本人上传**的行；取不到本人标识时返回空集（不是“全放行”）；
 *   4. 超管（`is_super` 或 `role_is_super(role_ids)`）→ 应用内全部上传人可见。
 *
 * 作者：guangtui
 */

namespace base;

use think\facade\Db;

final class FileScope
{
    /**
     * @param string     $appDir     当前应用（空 = 不按应用过滤，仅测试/CLI 用）
     * @param array|null $session    当前应用的登录会话（null = 由调用方自行传入；不隐式读全局）
     * @param bool       $byUploader 非超管是否再按**上传人**收窄（默认 true，保持既有语义）
     *
     * `$byUploader=false` 是给**站点域产品**（gtsites）准备的：素材是站点的资产，
     * 可见性应由"站点"这一维度决定（`base\FileSite`），再叠加"上传人"会让客户
     * 看不到运营代传的本站素材（与媒体库口径不一致）。非站点域的通用应用不传该参数，
     * 行为逐字节不变 —— 蓝图模板因此无需改动。
     */
    public static function query(string $appDir, ?array $session = [], bool $byUploader = true): \think\db\Query
    {
        $session = is_array($session) ? $session : [];
        $q = Db::name('file')->where('status', 1)->whereNull('delete_time');

        if ($appDir !== '') {
            $q->where('app_dir', $appDir);
        }

        if ($byUploader && !self::isSuper($session)) {
            $uid = self::uid($session);
            if ($uid === '') {
                // fail-closed：认不出“我是谁”时不能把应用内所有人的文件都吐出去
                $q->whereRaw('1 = 0');
            } else {
                $q->where('user_id', $uid);
            }
        }

        return $q;
    }

    /** 会话里的用户主键（admin 应用用 pk_id；其它应用历史上写 user_id） */
    public static function uid(array $session): string
    {
        return (string) ($session['pk_id'] ?? $session['user_id'] ?? '');
    }

    public static function isSuper(array $session): bool
    {
        if ((bool) ($session['is_super'] ?? false)) {
            return true;
        }
        $roles = $session['role_ids'] ?? [];
        return function_exists('role_is_super') ? (bool) role_is_super($roles) : false;
    }
}
