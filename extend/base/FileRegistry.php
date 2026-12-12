<?php
/**
 * base\FileRegistry —— 上传登记的唯一写入口（cd_file 账本的“记账员”）
 *
 * 为什么要有这一层（题目 I1/I2）：
 *   · 现状是**三个写入口各记各的账**：admin 控制器（hash+user_id）、API `UploadService`（hash+user_id）、
 *     图片工作台 `ViewerService`（按 filepath）——同一份内容可以被记成多行、多对象；
 *   · 三个入口都是「先查再插」，而 `cd_file` 原先没有 (hash,user_id) 唯一约束（2026-11-25 已补
 *     `uq_file_hash_user_id`），并发下必然穿透；
 *   · `user_id` 既可能是 NULL（未登录/工作台）又可能是 ''（API 未带 uid），同义不同值 → 查重永远打不中。
 *
 * 本类的三条口径（写死，别再各写一份）：
 *   1. `user_id` 一律归一为字符串（NULL → ''），落库与查重都用同一个值；
 *   2. 先查后插，但**以数据库唯一索引为最终裁决**：插入撞唯一键 = 别人先到，回退到复用，
 *      不把 500 抛给用户；
 *   3. 抢输的一方必须**丢弃自己刚落的文件**（`discard()`），否则账本平了、对象却多一份。
 *
 * 作者：guangtui
 */

namespace base;

use data\model\File as FileModel;
use utils\oss\OssService;

final class FileRegistry
{
    /**
     * 仅测试用：在「查重完成、写入之前」插入一个回调，用来模拟并发抢占。
     * 生产代码永远为 null，不产生任何开销。
     *
     * @var callable|null
     */
    private static $raceHook = null;

    /** @internal 仅供单测注入并发抢占；传 null 清除 */
    public static function setRaceHookForTest(?callable $fn): void
    {
        self::$raceHook = $fn;
    }

    /**
     * 按 (hash, user_id, site_id) 查已有账
     *
     * `user_id` 为 '' 时同时匹配 NULL —— 历史数据里有 7 行 NULL（工作台早期写入），
     * 只匹配 '' 会让这些文件被当成“没传过”而重复落盘。
     *
     * 站点维度（2026-12-03）：同一张图在 A、B 两站上传**各记一行**（唯一键含 site_id），
     * 这样两站媒体库各自看得到；不传站点（0 = 无站点上下文）时按 0 记账。
     *
     * @param int $siteId 站点主键（0 = 无站点上下文）
     * @return mixed FileModel|null
     */
    public static function lookup(string $hash, string $uid, int $siteId = 0)
    {
        if ($hash === '') {
            return null;
        }
        $q = FileModel::where('hash', $hash)->where('site_id', $siteId);
        if ($uid === '') {
            $q->where(function ($w) {
                $w->where('user_id', '')->whereOr('user_id', null);
            });
        } else {
            $q->where('user_id', $uid);
        }
        return $q->find();
    }

    /**
     * 查“含回收站”的账
     *
     * 软删行仍在物理表里，也就仍占着 `(hash,user_id)` 唯一键；上面的 lookup 因 SoftDelete
     * 作用域看不到它。冲突兜底必须看得到，否则“删了再传同一张图”会被唯一键打成 500。
     *
     * @return mixed FileModel|null
     */
    private static function lookupTrashed(string $hash, string $uid, int $siteId = 0)
    {
        if ($hash === '') {
            return null;
        }
        $q = FileModel::withTrashed()->where('hash', $hash)->where('site_id', $siteId);
        if ($uid === '') {
            $q->where(function ($w) {
                $w->where('user_id', '')->whereOr('user_id', null);
            });
        } else {
            $q->where('user_id', $uid);
        }
        return $q->find();
    }

    /**
     * 登记一次上传：命中即复用；并发撞唯一索引时回退到复用
     *
     * @param array $attrs cd_file 列值（必须含 hash / filepath / user_id）
     * @return array{id:string,filepath:string,reused:bool}
     * @throws \Throwable 非唯一键冲突的写入失败照常抛出（不吞异常）
     */
    public static function register(array $attrs): array
    {
        $hash = (string) ($attrs['hash'] ?? '');
        $uid  = (string) ($attrs['user_id'] ?? '');
        // 站点维度（2026-12-03）：归一为 int 后参与查重与唯一键 (hash, user_id, site_id)
        $siteId = (int) ($attrs['site_id'] ?? 0);
        $attrs['hash']    = $hash;
        $attrs['user_id'] = $uid;
        $attrs['site_id'] = $siteId;

        if ($hash !== '') {
            $hit = self::lookup($hash, $uid, $siteId);
            if ($hit !== null) {
                return ['id' => (string) $hit['id'], 'filepath' => (string) $hit['filepath'], 'reused' => true];
            }
        }

        if (self::$raceHook !== null) {
            (self::$raceHook)($attrs);   // 测试钩子：此刻让“另一个进程”先插入
        }

        try {
            $row = FileModel::create($attrs);
        } catch (\Throwable $e) {
            // 唯一键冲突 = 并发下别人先记账：复用它，而不是把异常抛给调用方
            if ($hash === '' || !self::isDuplicateKey($e)) {
                throw $e;
            }
            // 注意：软删行仍占着唯一键（回收站语义），上面的 lookup 看不到它 ——
            // 必须带上回收站再查一次，否则“删了再传同一张图”会 500。
            $hit = self::lookupTrashed($hash, $uid, $siteId);
            if ($hit === null) {
                throw $e;   // 撞了唯一键却查不到赢家，说明约束与实际数据不一致，不能假装成功
            }
            if (!empty($hit['delete_time'])) {
                // 回收站里的旧行：恢复它，并把路径指向本次新落的文件（旧对象交给审计/回收处理）
                $newPath = (string) ($attrs['filepath'] ?? $hit['filepath']);
                FileModel::withTrashed()->where('id', $hit['id'])->update([
                    'delete_time' => null,
                    'status'      => 1,
                    'filepath'    => $newPath,
                    'file_size'   => $attrs['file_size'] ?? $hit['file_size'],
                    'create_time' => time(),
                ]);
                return ['id' => (string) $hit['id'], 'filepath' => $newPath, 'reused' => false];
            }
            return ['id' => (string) $hit['id'], 'filepath' => (string) $hit['filepath'], 'reused' => true];
        }

        return [
            'id'       => (string) $row->id,
            'filepath' => (string) ($attrs['filepath'] ?? ''),
            'reused'   => false,
        ];
    }

    /**
     * 丢弃一个刚刚落盘、但没有成为账本事实的对象（抢输时补偿）
     *
     * 只删“确定是自己刚写的”那一个 URL；OSS 走 OssService，本地走 public 盘。
     * 失败不抛异常（文件已在别处被清理/权限不足都不该阻断上传主流程），返回是否删成功。
     */
    public static function discard(string $url): bool
    {
        if ($url === '') {
            return false;
        }
        if (preg_match('#^https?://#i', $url) === 1) {
            try {
                return OssService::OssDelete($url);
            } catch (\Throwable $e) {
                return false;
            }
        }
        $abs = public_path() . ltrim($url, '/');
        return is_file($abs) ? (bool) @unlink($abs) : false;
    }

    /** 是否唯一键冲突（MySQL 1062 / SQLSTATE 23000；沿异常链找，兼容框架包装） */
    private static function isDuplicateKey(\Throwable $e): bool
    {
        for ($cur = $e; $cur !== null; $cur = $cur->getPrevious()) {
            if ((string) $cur->getCode() === '23000') {
                return true;
            }
            if (preg_match('/1062|Duplicate entry/i', $cur->getMessage()) === 1) {
                return true;
            }
        }
        return false;
    }
}
