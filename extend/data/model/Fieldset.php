<?php
namespace data\model;
// 二开保护：本文件为整文件人工接管，任何生成流程（含 --force）不得覆盖或修改
//@gen:protected
//@gen:keep useblock
use think\Model;
use think\model\concern\SoftDelete;
use base\DataSource;
use data\model\concern\UlidPk;
use data\structure\FieldStructureService;
use data\structure\SqliteStructureService;
//@gen:end useblock
/**
 * Fieldset 数据层模型
 * 对应物理表：fieldset（主键：id）
 * 自动生成代码，修改请谨慎（重新生成会覆盖）
 */
class Fieldset extends Model
{
    use SoftDelete;
    // ULID 主键表：insert 前补主键（本模型受 @gen:protected 保护，生成器不会注入钩子）
    use UlidPk;

    // 主键字段名
    protected $pk = 'id';
    // 物理表名
    protected $name = 'fieldset';
    // 软删除时间字段（SoftDelete trait 使用）
    protected $deleteTime = 'delete_time';

    protected $connection = 'mysql';


    //@gen:block table    
    /**
    * belongsTo 关联 table  
    * 本表外键 table_id -> 主表主键 id  
    * @return \think\model\relation\BelongsTo
    */
    public function table()
    {
        return $this->belongsTo('\data\model\Table', 'table_id', 'id');
    }
    //@gen:end table

    //@gen:block languageValue
    /**
     * hasMany 关联 language_value
     * 本表主键 id -> 子表外键 fieldset_id
     * 登记来源：cd_table_relation id=29（table_id=5 fieldset → language_value.fieldset_id，2026-09-14）
     * 本文件为整文件人工接管（//@gen:protected），生成器不会写入本方法，故按生成器模板
     * （app/sys/template/data/model/relation/has_many.php）同形手工补入，方法名/块名与
     * 生成规则一致（lcfirst(Pascal(sub_table))），便于将来移除保护后平滑接管。
     * @return \think\model\relation\HasMany
     */
    public function languageValue()
    {
        return $this->hasMany('\data\model\LanguageValue', 'fieldset_id', 'id');
    }
    //@gen:end languageValue

    //@gen:keep custcode
    /**
     * 新增字段集记录后自动同步物理表（模型事件：after_insert）
     * 当字段标记为 is_field 时，执行 ALTER TABLE ADD COLUMN
     */
    public static function onAfterInsert($model)
    {
        if (!$model->getData('is_field') || !$model->getData('field') || !$model->getData('table_id')) {
            return;
        }

        $tableInfo = Table::find($model->getData('table_id'));
        if (!$tableInfo || !$tableInfo['table_status'] || !$tableInfo['table_name']) {
            return;
        }

        $connect = $tableInfo['connect'] ?: config('database.default');
        $prefix = DataSource::prefix($connect);
        $table = $prefix . $tableInfo['table_name'];
        $fieldData = $model->getData();

        if (SqliteStructureService::isSqlite($connect)) {
            if (SqliteStructureService::tableExists($table, $connect)) {
                SqliteStructureService::addColumn($fieldData, $table, $connect);
            }
        } else {
            if (FieldStructureService::tableExists($table, $connect)) {
                FieldStructureService::addColumn($fieldData, $table, $connect);
            }
        }
    }
 
    /**
     * 更新字段集记录前同步物理表结构（模型事件：before_update）
     * 当字段名、数据类型、长度或 is_field 状态变化时，执行 ALTER TABLE CHANGE COLUMN
     *
     * ⚠ 变更判定必须相对 origin（2026-09-29 修复，只改显示名不再动 DDL）：
     *   旧实现用 `$model->getData()`（**从库读出的全量数据**，而非本次提交的键）判
     *   `isset($newData['datatype'])` → **恒为真**，于是每次 `fieldset edit`（哪怕只改显示名）
     *   都执行一次 CHANGE COLUMN。两处后果都是实测到的：
     *     ① 复合主键表（`cd_field` 是 `PRIMARY KEY (id, type)`）必被 MySQL 以
     *        `1171 All parts of a PRIMARY KEY must be NOT NULL` 拒绝 —— 普通列 DDL 由
     *        `buildColumnDef()` 生成 `DEFAULT NULL`（会把主键成员改成可空）→ "只改个显示名却报主键错"，
     *        且整条 `fieldset edit` 失败（改名落不了库）；
     *     ② 外接库（如 picpim 的 `field` 表）会被无关的元数据编辑连带改结构。
     *   改判 `getChangedData()` 后：只有 field/datatype/length/is_field **真的变了**才动 DDL。
     *   有意副作用：改 `name` 不再顺带刷新物理列注释（本仓无人读 COLUMN_COMMENT，登记见
     *   `docs/works/` 会话档）；确需同步时与结构变更同批提交即可。
     */
    public static function onBeforeUpdate($model)
    {
        $origin = $model->getOrigin();
        if (empty($origin)) return;

        $newData = $model->getData();
        $fieldData = array_merge($origin, $newData);

        $tableId = $fieldData['table_id'];
        $tableInfo = Table::find($tableId);
        if (!$tableInfo || !$tableInfo['table_status'] || !$tableInfo['table_name']) {
            return;
        }

        $connect = $tableInfo['connect'] ?: config('database.default');
        $prefix = DataSource::prefix($connect);
        $table = $prefix . $tableInfo['table_name'];

        // 本次真正变更的键（相对 origin）—— DDL 触发条件只看结构相关键
        $changed  = $model->getChangedData();
        $newField = $changed['field'] ?? null;
        $oldField = $origin['field'] ?? '';
        $originIsField = !empty($origin['is_field']);
        $willBeField = array_key_exists('is_field', $changed) ? !empty($changed['is_field']) : $originIsField;
        $needChange  = ($newField !== null)
            || isset($changed['datatype'])
            || isset($changed['length'])
            || array_key_exists('is_field', $changed);

        if (!empty($origin['field'])) {
            if ($originIsField && $willBeField) {
                // 原是字段且仍是字段 → 仅结构键真变化时才 CHANGE COLUMN
                if ($needChange) {
                    if (SqliteStructureService::isSqlite($connect)) {
                        if (SqliteStructureService::tableExists($table, $connect)) {
                            SqliteStructureService::changeColumn($fieldData, $oldField, $table, $connect);
                        }
                    } else {
                        if (FieldStructureService::tableExists($table, $connect)) {
                            FieldStructureService::changeColumn($fieldData, $oldField, $table, $connect);
                        }
                    }
                }
            } elseif (!$originIsField && $willBeField) {
                // 从非字段变为字段 → ADD COLUMN
                if (SqliteStructureService::isSqlite($connect)) {
                    if (SqliteStructureService::tableExists($table, $connect)) {
                        SqliteStructureService::addColumn($fieldData, $table, $connect);
                    }
                } else {
                    if (FieldStructureService::tableExists($table, $connect)) {
                        FieldStructureService::addColumn($fieldData, $table, $connect);
                    }
                }
            }
        }

        $currentName = $fieldData['name'] ?? '';
        $currentField = $newField ?? $oldField;
        if ($currentName == '编号' && $currentField != $tableInfo['pk_id']) {
            Table::update(['id' => $tableInfo['id'], 'pk_id' => $currentField]);
        }
    }

    /**
     * 删除字段集记录前同步物理表结构（模型事件：before_delete）
     * 当字段标记为 is_field 时，执行 ALTER TABLE DROP COLUMN
     */
    public static function onBeforeDelete($model)
    {
        $data = $model->getData();
        if (empty($data['is_field']) || empty($data['table_id'])) {
            return;
        }

        $tableInfo = Table::find($data['table_id']);
        if (!$tableInfo || !$tableInfo['table_status'] || !$tableInfo['table_name']) {
            return;
        }

        $connect = $tableInfo['connect'] ?: config('database.default');
        $prefix = DataSource::prefix($connect);
        $table = $prefix . $tableInfo['table_name'];

        foreach (explode('|', $data['field']) as $v) {
            if (SqliteStructureService::isSqlite($connect)) {
                SqliteStructureService::dropColumn($table, $v, $connect);
            } else {
                FieldStructureService::dropColumn($table, $v, $connect);
            }
        }
    }
    //@gen:end custcode
}
