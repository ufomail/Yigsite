<?php

namespace base\miniapp;

use think\Model;

/**
 * 用户归属资源 CRUD 基类（2026-10-23）
 *
 * 小程序里的地址/收藏/购物车等“一行属于一个用户”的资源，禁止控制器直接拼 where；
 * 子类只需给出模型类与归属列，本类统一做：
 *   · uid 必须是非 `c:` 的用户身份；
 *   · 列表/详情/改/删一律带 `owner = uid`，查不到即拒绝；
 *   · 新增强制 owner=uid；修改剥离 owner，禁止把行转移给别人。
 *
 * 不返回 JSON、不读 request；业务 Service/控制器传 uid。
 *
 * @author guangtui
 */
abstract class OwnedResourceService
{
    /** @return class-string<Model> */
    abstract protected function modelClass(): string;

    /** 归属列（如 user_id/member_id） */
    abstract protected function ownerField(): string;

    /** @return Model */
    protected function model(): Model
    {
        $class = $this->modelClass();
        if (!class_exists($class) || !is_subclass_of($class, Model::class)) {
            throw new \RuntimeException('归属资源模型未配置或不是 think\Model：' . $class);
        }
        return new $class();
    }

    protected function uid(string $uid): string
    {
        $uid = trim($uid);
        if ($uid === '' || str_starts_with($uid, 'c:')) {
            throw new \RuntimeException('请使用用户身份操作');
        }
        return $uid;
    }

    protected function owner(): string
    {
        $field = $this->ownerField();
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $field) !== 1) {
            throw new \RuntimeException('归属列标识符非法');
        }
        return $field;
    }

    /**
     * 分页列表（强制 owner=uid）
     *
     * @param array $where 额外等值条件（列=>值）
     * @return array{rows:array,total:int,page:int,limit:int}
     */
    public function paginate(string $uid, array $where = [], int $page = 1, int $limit = 20): array
    {
        $uid = $this->uid($uid);
        $page = max(1, $page);
        $limit = min(100, max(1, $limit));
        $query = $this->model()->where($this->owner(), $uid);
        foreach ($where as $field => $value) {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', (string) $field) !== 1) {
                throw new \RuntimeException('查询列标识符非法');
            }
            $query->where((string) $field, $value);
        }
        $total = (clone $query)->count();
        $rows = $query->page($page, $limit)->select()->toArray();
        return ['rows' => $rows, 'total' => (int) $total, 'page' => $page, 'limit' => $limit];
    }

    /** 详情（必须属于 uid） */
    public function find(string $uid, $id): array
    {
        $uid = $this->uid($uid);
        $row = $this->model()->where($this->owner(), $uid)->where($this->model()->getPk(), $id)->find();
        if (!$row) {
            throw new \RuntimeException('记录不存在或无权操作');
        }
        return $row->toArray();
    }

    /** 新增（强制 owner=uid） */
    public function create(string $uid, array $data)
    {
        $uid = $this->uid($uid);
        $owner = $this->owner();
        unset($data[$owner]);
        $data[$owner] = $uid;
        $model = $this->model();
        $model->save($data);
        return $model->getKey();
    }

    /** 修改（必须属于 uid；禁止改 owner） */
    public function update(string $uid, $id, array $data): void
    {
        $uid = $this->uid($uid);
        $owner = $this->owner();
        unset($data[$owner]);
        $model = $this->model();
        $row = $model->where($owner, $uid)->where($model->getPk(), $id)->find();
        if (!$row) {
            throw new \RuntimeException('记录不存在或无权操作');
        }
        $row->save($data);
    }

    /** 删除（必须属于 uid；模型自行决定软删/物理删） */
    public function delete(string $uid, $id): void
    {
        $uid = $this->uid($uid);
        $model = $this->model();
        $row = $model->where($this->owner(), $uid)->where($model->getPk(), $id)->find();
        if (!$row) {
            throw new \RuntimeException('记录不存在或无权操作');
        }
        $row->delete();
    }
}
