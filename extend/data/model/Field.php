<?php
namespace data\model;
//@gen:block useblock
use think\Model;
use think\model\concern\SoftDelete;
//@gen:end useblock

/**
 * Field 数据层模型
 * 对应物理表：field（主键：id）
 * 自动生成代码，修改请谨慎（重新生成会覆盖）
 */
class Field extends Model
{
    use SoftDelete;

    // 主键字段名
    protected $pk = 'id';
    // 物理表名
    protected $name = 'field';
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
        $ulidFields = ['id'];
        foreach ($ulidFields as $field) {
            if (empty($model->getData($field))) {
                $model->setAttr($field, \base\Ulid::generate());
            }
        }
    }
    //@gen:end onBeforeInsert

    //@gen:block menu    
    /**
    * belongsTo 关联 menu  
    * 本表外键 menu_id -> 主表主键 menu_id  
    * @return \think\model\relation\BelongsTo
    */
    public function menu()
    {
        return $this->belongsTo('\data\model\Menu', 'menu_id', 'menu_id');
    }
    //@gen:end menu
    //@gen:block fieldset    
    /**
    * belongsTo 关联 fieldset  
    * 本表外键 fieldset_id -> 主表主键 id  
    * @return \think\model\relation\BelongsTo
    */
    public function fieldset()
    {
        return $this->belongsTo('\data\model\Fieldset', 'fieldset_id', 'id');
    }
    //@gen:end fieldset
    //@gen:keep customercodehere
    //二开保留区（keep）：重新生成不覆盖本块内容

    /**
     * config 列写入校验（2026-09-30 统一制式）
     *
     * 背景：字典类配置（「名称|值」条目）原先 UI 是单行输入框，只可能用逗号分隔；现 UI 改为多行
     * textarea 并**统一多行制**，生成器的 `explode(',')` 兼容分支已随之删除 → 写入口在此 fail-closed：
     *
     *   ① 字典形态（含逗号、无换行、含竖线、非 JSON）→ 拒绝，提示「每行一对：名称|值」；
     *   ② type16/17（选择录入 / 关联选择）的 config 必须是 JSON `{"url":…,"title":…}` ——
     *      `ViewFieldConfigTrait::resolvePopupSource()` 的「非 JSON 整串当 URL」兼容分支已删。
     *
     * **为什么落在模型修改器**：`app/sys/controller/Field.php` 与 `app/sys/validate/Field.php` 都是
     * **生成产物**（改后会被重生成覆盖），而本区 `@gen:keep` 重生成保留，且模型是所有写入口
     * （UI / CLI `field add|edit` / recipe / 测试夹具）的必经单点。
     * 注意：Query 直更（`where()->update()`）不经修改器 —— 勿用该路径改 `config`。
     *
     * @param mixed $value 原始 config 值
     * @return mixed 原值（**只校验不改写**：失败即抛错，绝不静默转换）
     * @throws \RuntimeException 制式不符
     */
    public function setConfigAttr($value)
    {
        $v = (string) $value;
        if ($v === '') {
            return $v;
        }

        // ① 字典形态必须多行（值里的逗号不再被当作选项分隔符）
        if (strpos($v, ',') !== false
            && strpos($v, "\n") === false && strpos($v, "\r") === false
            && strpos($v, '|') !== false
            && json_decode($v, true) === null
        ) {
            throw new \RuntimeException(
                '选项配置须「每行一对：名称|值」（如 "启用|1' . "\n" . '禁用|0"），不再支持逗号分隔：' . $v
            );
        }

        // ② 选择录入 / 关联选择：config 必须是 JSON
        $type = (int) ($this->getData('type') ?? 0);
        if (in_array($type, [16, 17], true) && json_decode($v, true) === null) {
            throw new \RuntimeException(
                '选择录入/关联选择字段（type16/17）的配置须为 JSON：{"url":"控制器/动作","title":"标题"}；当前值：' . $v
            );
        }

        return $v;
    }
    //@gen:end customercodehere
}
