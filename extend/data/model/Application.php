<?php
namespace data\model;
//@gen:block useblock
use think\Model;
use think\model\concern\SoftDelete;
//@gen:end useblock

/**
 * Application 数据层模型
 * 对应物理表：application（主键：app_id）
 * 自动生成代码，修改请谨慎（重新生成会覆盖）
 */
class Application extends Model
{
    use SoftDelete;

    // 主键字段名
    protected $pk = 'app_id';
    // 物理表名
    protected $name = 'application';
    // 软删除时间字段（SoftDelete trait 使用）
    protected $deleteTime = 'delete_time';


    //@gen:block onBeforeInsert
    /**
     * ULID 列自动生成（对外标识 `public_id` / ULID 主键）
     *
     * **为什么生成点必须在 Model 事件，而不是控制器 `add`**：
     * 实测 `SubgridService`（主子表单网格，`:105/$rowModel->save()`、`:109/$modelClass::create()`）、
     * `SyncService`（外部集成，`:431/$row->save()`、`:438/$modelClass::create()`）、
     * `StagingWorker`（`:288/$model->save()`、`:294/$modelClass::create()`）**都直接用 Model 写入**，
     * 绕过数据层 Service。只在控制器生成会让这些路径的 public_id **静默为空**（不报错）。
     * 数据层 `Service::add`（控制器路径、`ImportService`）内部同样经 Model，
     * 故本钩子是**唯一全覆盖的单点**。
     *
     * **取值来源必须是 `\base\Ulid::generate()`**（48 位毫秒时间戳 + 80 位 CSPRNG）：
     * type33「随机数(自动)」的默认口径 `substr(md5(uniqid(mt_rand(),true)),0,16)`
     * 基于微秒时间与伪随机数，**不可预测性不成立**，不能用于对外标识。
     *
     * 已显式赋值时**尊重原值**：导入、外部对接、数据迁移可自带标识。
     * 唯一性兜底 = 物理列的 UNIQUE 索引（`cd_fieldset.indexdata='UNIQUE'`）；
     * 本钩子不做查重（应用层查重覆盖不到直连 Model 的路径）。
     */
    public static function onBeforeInsert($model)
    {
        // 需自动生成 ULID 的列（生成期快照）：
        //   ① 对外标识列 —— cd_field.type=33 且 config.mode=ulid；
        //   ② ULID 主键列 —— cd_table.pk_type=ulid（无 AUTO_INCREMENT，值必须在 insert 前写好）
        $ulidFields = ['app_id'];
        foreach ($ulidFields as $field) {
            if (empty($model->getData($field))) {
                $model->setAttr($field, \base\Ulid::generate());
            }
        }
    }
    //@gen:end onBeforeInsert

    //@gen:block menu   
    /**
     * hasMany 关联 menu  
     * 本表主键 app_id -> 子表外键 app_id  
     * @return \think\model\relation\HasMany
     */
    public function menu()
    {
        return $this->hasMany('\data\model\Menu', 'app_id', 'app_id');
    }
    //@gen:end menu
    //@gen:block role   
    /**
     * hasMany 关联 role  
     * 本表主键 app_id -> 子表外键 app_id  
     * @return \think\model\relation\HasMany
     */
    public function role()
    {
        return $this->hasMany('\data\model\Role', 'app_id', 'app_id');
    }
    //@gen:end role
    //@gen:keep customercodehere
    /**
     * 删除前系统保护：默认应用禁止软删 / 彻底删除（2026-09-14 恢复并升级口径）
     *
     * 默认应用（`cd_application.is_default=1`：`sys` 代码生成器 / `admin` 客户管理后台 /
     * `api` 接口层）随产品交付，删除会级联清掉其菜单与角色，并使平台级能力
     * （跨应用授权、账号管理，见 app/common.php::is_platform_app）失效，故一律禁止。
     *
     * 覆盖范围：think-orm 的 `BeforeDelete` 事件在 force 判定**之前**触发，因此
     * 软删（`destroy`/`delete`）与物理删（`force()->delete()`）两条路径都被拦截；
     * UI（`ApplicationService::delete/forceDelete`）与 CLI（`app\sys\model\Application`，
     * 本类是其父类）共用同一事件。
     *
     * 历史：2026-08-25 曾以 `PROTECTED_APP_DIRS`（sys/api 名单）实现在本 keep 块内，
     * 后续重构中丢失（只剩 ExceptionHandle 的异常分支）；本次按 `is_default` 口径恢复，
     * 并保留 `sys` 目录名兜底（即便 is_default 被误清也不可删生成器自身）。
     *
     * @param \think\Model $model 待删除的模型实例
     * @return void
     * @throws \RuntimeException 命中默认应用保护时中断删除
     */
    public static function onBeforeDelete($model)
    {
        $appDir = (string) $model->app_dir;
        if ((int) $model->is_default === 1 || $appDir === 'sys') {
            throw new \RuntimeException(
                '系统保护：应用 [' . $appDir . '] 为默认应用（随产品交付），禁止删除'
            );
        }

        // 物理删除（彻底删除 / CLI remove|purge）：一并清理应用目录与 runtime 缓存
        // （2026-08-24 原始设计，与保护锁同期丢失）。软删不动目录 —— 回收站还原后目录仍在。
        if ($model->isForce() && $appDir !== '') {
            // app_dir 会拼进文件路径：白名单校验防路径穿越（该列可由 CLI/导入写入）
            if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $appDir) !== 1) {
                throw new \RuntimeException('应用目录名非法，拒绝清理目录：' . $appDir);
            }
            $root = app()->getRootPath();
            deldir($root . 'app' . DIRECTORY_SEPARATOR . $appDir);
            deldir($root . 'runtime' . DIRECTORY_SEPARATOR . $appDir);
        }
    }
    //@gen:end customercodehere

    //@gen:block log    
    /**
    * belongsTo 关联 log  
    * 本表外键 app_dir -> 主表主键 application_name  
    * @return \think\model\relation\BelongsTo
    */
    public function log()
    {
        return $this->belongsTo('\data\model\Log', 'app_dir', 'application_name');
    }
    //@gen:end log
}
