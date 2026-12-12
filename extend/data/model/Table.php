<?php
namespace data\model;
// 二开保护：本文件为整文件人工接管，任何生成流程（含 --force）不得覆盖或修改
//@gen:protected
//@gen:keep useblock
use think\Model;
use think\model\concern\SoftDelete;
use think\facade\Db;
use base\DataSource;
use data\model\concern\UlidPk;
use data\structure\FieldStructureService;
use data\structure\SqliteStructureService;
//@gen:end useblock
/**
 * Table 数据层模型
 * 对应物理表：table（主键：id）
 * 自动生成代码，修改请谨慎（重新生成会覆盖）
 */
class Table extends Model
{
    use SoftDelete;
    // ULID 主键表：insert 前补主键（本模型受 @gen:protected 保护，生成器不会注入钩子）
    use UlidPk;

    // 主键字段名
    protected $pk = 'id';
    // 物理表名
    protected $name = 'table';
    // 软删除时间字段（SoftDelete trait 使用）
    protected $deleteTime = 'delete_time';

    protected $connection = 'mysql';

    // 系统记录豁免字段：生成期快照（所属菜单 editable=1）∪ sortid
    // data_scope_field（数据权限归属列，2026-09-14）为元数据配置字段，需允许系统记录修改
    protected static $sysProtectAllowFields = ['sortid', 'data_scope_field'];

    //@gen:keep onBeforeUpdate
    /**
     * is_sys 系统保护（字段级豁免）：系统内置记录仅允许修改豁免字段
     * 实例路径兜底：origin 为空（静态 Model::update）时放行，判定交给 Service 主闸
     */
    public static function onBeforeUpdate($model)
    {
        $origin = $model->getOrigin();
        if (empty($origin) || empty($origin['is_sys'])) {
            return;
        }
        $pk = (new static)->getPk();
        $allow = static::$sysProtectAllowFields ?? [];
        foreach ($model->getChangedData() as $field => $value) {
            if ($field === $pk || in_array($field, $allow, true)) {
                continue;
            }
            $old = $origin[$field] ?? null;
            if ($value === $old) {
                continue;
            }
            // 空值宽容：新值/原值任一为空串或 null 且另一值为空串、null 或 0 时跳过
            if (in_array($value, ['', null], true) && in_array($old, ['', null, 0], true)) {
                continue;
            }
            throw new \Exception('系统记录不可修改字段：' . $field);
        }

        $newTableName = $model->getData('table_name') ?? ($origin['table_name'] ?? '');
        $newPkId = $model->getData('pk_id') ?? ($origin['pk_id'] ?? '');
        $newTableStatus = $model->getData('table_status') !== null ? (int) $model->getData('table_status') : (int) ($origin['table_status'] ?? 0);
        $connect = ($model->getData('connect') ?? $origin['connect'] ?? '') ?: config('database.default');
        $prefix = DataSource::prefix($connect);
        $isSqlite = SqliteStructureService::isSqlite($connect);

        if ($newTableStatus && $newTableName && $newPkId) {
            // 竖表模式（table_type='form'）无物理横表：改名/改主键不产生任何 DDL（值在 cd_form_value）
            $tableType = (string) ($model->getData('table_type') ?? $origin['table_type'] ?? 'single');
            if ($tableType === 'form') {
                return;
            }
            $fullTable = $prefix . $newTableName;
            $oldTable = $prefix . ($origin['table_name'] ?? '');

            if (!empty($origin['table_status']) && !empty($origin['table_name'])) {
                if ($newPkId != ($origin['pk_id'] ?? '')) {
                    if ($isSqlite) {
                        // SQLite 不支持 ALTER TABLE CHANGE COLUMN，仅更新 cd_table 记录
                    } else {
                        Db::connect($connect)->execute("ALTER TABLE `{$oldTable}` CHANGE `{$origin['pk_id']}` `{$newPkId}` INT(11) COMMENT '编号' NOT NULL AUTO_INCREMENT");
                        if (Db::connect($connect)->query("SHOW KEYS FROM `{$oldTable}` WHERE Key_name = 'PRIMARY'")) {
                            Db::connect($connect)->execute("ALTER TABLE `{$oldTable}` DROP PRIMARY KEY, ADD PRIMARY KEY (`{$newPkId}`)");
                        }
                    }
                }
                if ($newTableName != ($origin['table_name'] ?? '')) {
                    if ($isSqlite) {
                        SqliteStructureService::renameTable($oldTable, $fullTable, $connect);
                    } else {
                        Db::connect($connect)->execute("RENAME TABLE `{$oldTable}` TO `{$fullTable}`");
                    }
                }
            } else {
                // pk_type 同 onAfterInsert：**显式传**，否则 ULID 表被重建时主键退化成 int 自增
                if ($isSqlite) {
                    SqliteStructureService::createTable($fullTable, $connect, $newPkId, []);
                } else {
                    FieldStructureService::createTable($fullTable, $connect, $newPkId, [], (string) $model->getData('pk_type'));
                }
                Db::name('table')->where('id', $model->id)->update(['table_status' => 1]);
            }
        } elseif (!$newTableStatus && !empty($origin['table_status']) && !empty($origin['table_name'])) {
            $oldTable = $prefix . $origin['table_name'];
            if ($isSqlite) {
                SqliteStructureService::dropTableSafe($oldTable, $connect);
            } else {
                FieldStructureService::dropTableSafe($oldTable, $connect);
            }
        }
    }
    //@gen:end onBeforeUpdate
    //@gen:keep onBeforeDelete
    /**
     * is_sys 系统保护：系统内置记录禁止删除
     */
    public static function onBeforeDelete($model)
    {
        if (!empty($model->getData('is_sys'))) {
            throw new \Exception('系统记录不可删除');
        }
        if ($model->getData('table_status') && $model->getData('table_name')) {
            $connect = $model->getData('connect') ?: config('database.default');
            $prefix = DataSource::prefix($connect);
            $fullTable = $prefix . $model->getData('table_name');
            if (SqliteStructureService::isSqlite($connect)) {
                if (SqliteStructureService::tableExists($fullTable, $connect)) {
                    SqliteStructureService::dropTableSafe($fullTable, $connect);
                }
            } else {
                // 物理表名拼接进 SHOW/ALTER/RENAME 前白名单校验（防元数据污染经拼接放大，2026-09-09）
                FieldStructureService::assertIdent($fullTable);
                $exists = Db::connect($connect)->query("SHOW TABLES LIKE '{$fullTable}'");
                if (!empty($exists)) {
                    FieldStructureService::dropTableSafe($fullTable, $connect);
                }
            }
        }
    }
    //@gen:end onBeforeDelete
    //@gen:block children
    /**
     * 自引用 hasMany：获取子节点列表（pid → id）
     * @return \think\model\relation\HasMany
     */
    public function children()
    {
        return $this->hasMany(__CLASS__, 'pid', 'id');
    }
    //@gen:end children
    //@gen:block parent    
    /**
     * 自引用 belongsTo：获取父节点（pid → id）
     * @return \think\model\relation\BelongsTo
     */
    public function parent()
    {
        return $this->belongsTo(__CLASS__, 'pid', 'id');
    }
    //@gen:end parent

    //@gen:keep custcode    
    //自定义的二开代码
    /**
     * 新增数据表记录后自动创建物理表（模型事件：after_insert）
     * 根据表名和主键字段在数据库中创建对应的物理表
     */
    public static function onAfterInsert($model)
    {
        // 竖表模式（table_type='form'）：**无专属物理列** —— 字段值落共享竖表 `cd_form_value`，
        // 故不建表、`table_status` 保持 0（语义="无物理横表"）。见 docs/universal-form-design.md §4.2
        if ((string) ($model->getData('table_type') ?: 'single') === 'form') {
            return;
        }
        if (!$model->getData('table_name') || !$model->getData('pk_id')) {
            return;
        }
        $connect = $model->getData('connect') ?: config('database.default');
        $prefix = DataSource::prefix($connect);
        $fullTable = $prefix . $model->getData('table_name');
        // pk_type 必须**显式传**（2026-10-06 修，与应用层 `app\sys\model\Table` 同源）：
        // 不传时 createTable 会走"回查 cd_table"的兜底，在本事件里那行虽已落库，但
        // 兜底一旦拿到空值就会把 **ULID 表静默建成 int(11) AUTO_INCREMENT 主键**，
        // 与元数据层的 pk_type='ulid' 长期不一致（PkGen 会按元数据补 CHAR(26) 值插进 int 列）。
        $pkType = (string) $model->getData('pk_type');
        if (SqliteStructureService::isSqlite($connect)) {
            SqliteStructureService::createTable($fullTable, $connect, $model->getData('pk_id'), []);
        } else {
            FieldStructureService::createTable($fullTable, $connect, $model->getData('pk_id'), [], $pkType);
        }
        $model->where('id', $model->id)->update(['table_status' => 1]);
    }

    /**
     * 恢复软删除的数据表记录后恢复物理表（模型事件：after_restore）
     * 将备份重命名的物理表恢复为原表名
     */
    public static function onAfterRestore($model)
    {
        // 竖表模式无备份物理表可恢复（其值恒在共享竖表 cd_form_value，随记录软删一并保留）
        if ((string) ($model->getData('table_type') ?: 'single') === 'form') {
            return;
        }
        if (!$model->getData('table_name')) {
            return;
        }
        $connect = $model->getData('connect') ?: config('database.default');
        $prefix = DataSource::prefix($connect);
        $fullTable = $prefix . $model->getData('table_name');
        if (SqliteStructureService::isSqlite($connect)) {
            SqliteStructureService::restoreTable($fullTable, $connect);
        } else {
            FieldStructureService::restoreTable($fullTable, $connect);
        }
    }
    //@gen:end custcode
}
