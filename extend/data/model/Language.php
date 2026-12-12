<?php
namespace data\model;
//@gen:block useblock
use think\Model;
use think\model\concern\SoftDelete;
//@gen:end useblock

/**
 * Language 数据层模型
 * 对应物理表：language（主键：language_id）
 * 自动生成代码，修改请谨慎（重新生成会覆盖）
 */
class Language extends Model
{
    use SoftDelete;

    // 主键字段名
    protected $pk = 'language_id';
    // 物理表名
    protected $name = 'language';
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
        $ulidFields = ['language_id'];
        foreach ($ulidFields as $field) {
            if (empty($model->getData($field))) {
                $model->setAttr($field, \base\Ulid::generate());
            }
        }
    }
    //@gen:end onBeforeInsert
    //@gen:keep customercodehere
    //二开保留区（keep）：重新生成不覆盖本块内容
    //
    // ==================================================================
    // 语言字典 → cd_language_value 结构联动（2026-09-14 二开，触发点）
    //
    // 为什么放**模型事件**而不是控制器：不论从后台「语言字典」菜单、`php gtsys` CLI
    // 还是脚本修改语言字典，联动都会执行（控制器只覆盖"界面这一条路"）。
    //
    // 核心实现见 `data\service\LanguageService`（同目录 keep 块）：
    //   · syncValueColumns()   补列：新增 / 重新启用语言 → 缺的语言列补齐（幂等）
    //   · renameValueColumn()  改名：language_ab 变更 → 旧列 CHANGE 成新列（翻译数据保留）
    //   · langColumnStatus()   体检：缺列 / 停用语言列 / 真孤儿列
    //   · dropValueColumn()    删列：**危险操作，仅人工/工具显式调用**
    //
    // 语义约定（可逆优先，绝不静默丢翻译）：
    //   · 停用（status=0）/ 软删 / 彻底删除语言 → **保留**语言列与翻译数据；
    //   · 标记改名的冲突（新列已有翻译）→ 抛异常让保存失败，交人工决策。
    //
    // 另：本模型同时负责清「语言白名单」请求级缓存（UiLang::forgetLangs）——
    // `ui_lang()` 逐字段调用 `UiLang::currentLang()`，其白名单进程内缓存一次，
    // 语言字典增删改后不失效会出现"新增语言不生效 / 停用语言仍可切换"。
    // ==================================================================

    /** update 事件暂存的旧值（after_update 阶段 getOrigin() 已不可靠） */
    protected static array $updateOrigin = [];

    /**
     * 新增语言**写库后**：清缓存；启用状态则补齐翻译表语言列
     *
     * 必须在 after：`FieldLang::syncColumns()` 以「库中启用语言」为输入，
     * before 阶段新语言还没入库 → 补不到它（实测：before 里补列会静默漏掉本语言）。
     *
     * @param \think\Model $model 当前模型实例
     * @return void
     */
    public static function onAfterInsert($model): void
    {
        self::flushLangCaches();

        if ((int) $model->getData('status') === 1) {
            \data\service\LanguageService::syncValueColumns();
        }
    }

    /**
     * 更新语言**写库前**：语言标识改名 → 语言列跟随改名（冲突即中止保存）
     *
     * 放 before 的理由：改名冲突（新列已有翻译）必须让本次保存**失败**——
     * 若放到 after，标识已写库而列没改，翻译就"失联"了（下次保存会新建空列）。
     *
     * @param \think\Model $model 当前模型实例
     * @return void
     * @throws \RuntimeException 改名冲突 / 元数据漂移（保存随之失败）
     */
    public static function onBeforeUpdate($model): void
    {
        $id = (int) $model->getData('language_id');

        // 取旧值：优先 getOrigin()；**为空时必须回查数据库** ——
        // TP 的静态 `Model::update($data)` 实现为 `new static()->exists(true)->save()`，
        // 只标记"记录存在"而**不加载原值**，故 before_update 阶段 getOrigin() 可能是空的
        // （2026-09-14 实测：语言标识改名联动因此被整段跳过）。此刻 UPDATE 尚未执行，回查即旧值。
        $oldAb     = strtolower((string) $model->getOrigin('language_ab'));
        $oldStatus = $model->getOrigin('status');

        if ($oldAb === '' || $oldStatus === null) {
            $row = static::where('language_id', $id)->field('language_ab,status')->find();
            if ($row) {
                if ($oldAb === '') {
                    $oldAb = strtolower((string) $row['language_ab']);
                }
                if ($oldStatus === null) {
                    $oldStatus = (int) $row['status'];
                }
            }
        }

        // 暂存旧值供 after_update 判断"是否首次启用/是否改过标识"
        self::$updateOrigin[$id] = [
            'language_ab' => $oldAb,
            'status'      => (int) $oldStatus,
        ];

        $newAb = strtolower((string) $model->getData('language_ab'));
        if ($oldAb === '' || $newAb === '' || $oldAb === $newAb) {
            return;
        }

        $name = (string) ($model->getData('language_name') ?: $model->getOrigin('language_name'));

        // ① 字段值翻译表（cd_language_value）：语言列改名，翻译数据随列保留
        \data\service\LanguageService::renameValueColumn($oldAb, $newAb, $name);

        // ② 界面词条（cd_ui_lang）：语言标识同步迁移 —— 不迁则切换语言时整包读不到词条，
        //    界面文案全部回退中文原文（看起来"没翻译"）。冲突项（目标已有同 item）不覆盖，留痕待人工处置。
        $ui = \data\service\LanguageService::migrateUiLangOnRename($oldAb, $newAb);
        if ($ui['reason'] !== '' || $ui['skipped']) {
            \think\facade\Log::warning(sprintf(
                '[语言改名] 界面词条迁移未完全成功：%s → %s，moved=%d reason=%s skipped=%s',
                $oldAb,
                $newAb,
                $ui['moved'],
                $ui['reason'] !== '' ? $ui['reason'] : '-',
                $ui['skipped'] ? implode(',', array_slice($ui['skipped'], 0, 20)) : '-'
            ));
        }
    }

    /**
     * 更新语言写库后：清缓存；若"标识改过 / 由停用转启用"则按**库中最新标识**补列
     *
     * 补列放在 after 且以库为准：`FieldLang::syncColumns()` 读 `cd_language` 的启用语言，
     * 写库前调用只会补出旧标识的列（改名场景）。
     *
     * @param \think\Model $model 当前模型实例
     * @return void
     */
    public static function onAfterUpdate($model): void
    {
        $id     = (int) $model->getData('language_id');
        $origin = self::$updateOrigin[$id] ?? null;
        unset(self::$updateOrigin[$id]);

        self::flushLangCaches();

        $newAb     = strtolower((string) $model->getData('language_ab'));
        $newStatus = (int) $model->getData('status');
        $changedAb = $origin && $origin['language_ab'] !== '' && $origin['language_ab'] !== $newAb;
        $enabled   = $origin ? $origin['status'] !== 1 : false;

        if ($newStatus === 1 && ($changedAb || $enabled)) {
            \data\service\LanguageService::syncValueColumns();
        }
    }

    /**
     * 删除（软删 / 彻底删除）语言后：**保留**翻译列与数据，仅清缓存
     *
     * 删除语言是低频且高危的动作，自动 DROP 列不可逆（翻译数据无备份）——
     * 因此联动只在数据侧"停读"，结构侧保持原样；确需清理时显式调
     * `LanguageService::dropValueColumn()`（并先跑 `langColumnStatus()` 体检）。
     *
     * @param \think\Model $model 当前模型实例
     * @return void
     */
    public static function onAfterDelete($model): void
    {
        self::flushLangCaches();
    }

    /**
     * 清语言相关的请求级缓存（UiLang 语言白名单 + FieldLang 语言/列集合）
     *
     * @return void
     */
    protected static function flushLangCaches(): void
    {
        \base\UiLang::forgetLangs();
        \base\FieldLang::forgetCaches();
    }
    //@gen:end customercodehere
}
