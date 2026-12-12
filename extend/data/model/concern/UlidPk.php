<?php
declare(strict_types=1);

namespace data\model\concern;

use base\PkGen;
use base\Ulid;

/**
 * ULID 主键自动生成（模型级，2026-09-24）
 * ------------------------------------------------------------------
 * ULID 主键没有 AUTO_INCREMENT，值必须在 insert **之前**写好。
 * 生成器会为普通模型注入 `onBeforeInsert` 钩子
 * （`app/sys/template/data/model/hooks/public_id.php`），但下面这些模型是
 * **手写 / `@gen:protected`**、生成器不覆盖 → 必须由本 trait 补上：
 *   · `data\model\Fieldset`（cd_fieldset，带结构同步钩子）
 *   · `data\model\Table`（cd_table，带建表钩子）
 *
 * 只在该表 `cd_table.pk_type = 'ulid'` 时才生成，故对 int 自增表零影响。
 */
trait UlidPk
{
    /** 插入前补主键（ThinkPHP 模型事件；与生成器注入的同名钩子等价） */
    public static function onBeforeInsert($model)
    {
        $pk = (string) $model->getPk();
        if ($pk === '' || !PkGen::missing($model->getData($pk))) {
            return;
        }
        // 模型名即裸表名（`cd_table.table_name` 口径），据此查 cd_table.pk_type
        $bare = (string) $model->getName();
        if ($bare !== '' && PkGen::meta($bare)['ulid']) {
            $model->setAttr($pk, Ulid::generate());
        }
    }
}
