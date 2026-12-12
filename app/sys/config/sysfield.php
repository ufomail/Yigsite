<?php
/**
 * 字段类型配置（**47 种**；ID 段 `1~39` 与 `50~57`，`40~49` 预留扩展）
 *
 * ⚠ 本条目的**单一事实源**：类型清单与逐类型用例见 `docs/field-type-usage-examples.md`（§3 全量登记表 + §4 逐类型）；
 *   模板实现细节见 `docs/field-template-dev-guide.md`（§5 已注册 field_tpl + §5.1 占位类型渲染契约）；
 *   交互视角的分族与结论见 `docs/interaction-methodology.md` §二之补二。
 *   本文件头的"数量"表述曾长期写作「10 个基础类型 + 4 个占位类型」（2026-10-12 订正 ✗）——
 *   那是初版口径，**现行为 47 种**（判据 `php gtsys schema field_type --json`）。
 *
 * 每个类型定义：
 *   name            显示名称
 *   datatype        对应 SQL 数据类型（含默认长度），生成物理表/字段集时使用
 *   is_field        false=占位类型（无物理列，纯视图）
 *   value_source    值来源标记（可选；'relation' = 关联列字段类型 37——生成器据此分流
 *                   "业务层批量回填 + where exists 搜索"；'subgrid' = 子表网格 38；
 *                   'ajaxreturn' = 接口取值 39——生成器据此产出占位列与页面批量取值配置
 *                   （列表与 layadmin 骨架走 {$sqlMaps} 位、admin 表单/详情骨架走
 *                   {$ajaxReturnScript} 位），模板层仍复用 row_tpl/search_tpl，零新增模板；见各类型注释）
 *   params          可配置参数列表
 *   lang            多语言支持
 *   features        该类型支持的 cd_field 功能特性列表
 *   row_tpl         列表行显示模板名
 *   form_tpl        新增/编辑表单模板名
 *   search_tpl      搜索条件模板名
 *   row_edit_tpl    行内编辑模板名
 *   show_tpl        详情查看模板名
 *   output_process  取值处理函数名（`app/common.php::renderFieldShow()` 运行时消费，如 getFieldVal/date_format）
 *   input_process   录入数据处理函数名
 *   sortable        列表列是否可排序（默认 true）
 *
 * ⚠ 键清单以**条目本身的声明**为准（`php gtsys schema field_type --json` 可反查）：
 *   头注释曾长期列着一个从未被任何条目声明、也无消费方的 `dump_tpl`（"导出转换函数名"），
 *   已于 2026-09-29 删除 —— 导出值转换是**产品决策**（导出显示值还是存储值），若将来要做，
 *   按新需求设计消费点并同步 `SysfieldContractTest::KNOWN_TOP_KEYS` 白名单，勿只复活一个键名。
 *
 * *_tpl（row_tpl/form_tpl/search_tpl/row_edit_tpl/show_tpl）为 **null 的语义**：
 *   该字段类型不支持对应场景——生成视图时该字段在对应模板中**不显示**：
 *     - row_tpl=null（如 iframe/隐藏域/分割线）→ 列表不输出该列
 *     - form_tpl=null（如删除时间等纯系统字段）→ add/edit/详情表单不渲染该行
 *     - search_tpl=null（如单图上传/密码框/iframe 等）→ 搜索栏不渲染该字段，
 *       控制器搜索参数同样不生成（前后端跳过逻辑同源）
 *     - row_edit_tpl=null（大多数类型）→ 行内编辑不可用，仅 row_tpl 只读显示
 *   空字符串与 null 等价处理；只有"非空非 null"的模板名才会被渲染。
 *
 * 展示模板（**不绑定任何类型**，2026-11-23）：video/audio/money/link/colorshow/progress/
 *   qrcode/code/avatar/copy/picapi 是"只换展示、不换录入"的显示模板，经 `cd_field.tpl_config`
 *   的 row_tpl/show_tpl 逐字段选用，**不要**为它们新增 type（清单与安全口径见
 *   docs/field-template-dev-guide.md §5.2；白名单 FieldTplConfig::DISPLAY_ONLY_TEMPLATES）。
 *   其中 qrcode 仅支持 show_tpl（无行 formatter）；picapi（2026-11-24）把图片经
 *   `/api/pic/show` 现场合成后展示，契约见 docs/image-capability-design.md §16。
 *
 * features 可选值：
 *   not_empty   是否支持必填开关
 *   unique      是否支持唯一校验
 *   rule        是否支持验证规则 JSON
 *   placeholder 是否支持占位文本
 *   readonly    是否支持只读（2026-09-04 起生成器生效：cd_field.readonly=1 → 表单按只读渲染，
 *               与 is_post=0、详情场景并列；主键字段除外，需随表单提交定位记录）
 *   editable    是否支持列表行内编辑
 *   summary     是否支持汇总类型（2026-09-09 起生成器消费：list_show 数值列在列表底部输出
 *               合计行 sum/avg/count/max/min，仅对当前已加载数据行求值，见 cd_field-design.md §2.7）
 *   export_show 是否支持导出开关
 *   config_options 是否支持静态选项配置（名称|值）
 *   config_json    是否支持 JSON 配置（Ajax 数据源等）
 *   config_url     是否支持 URL 配置（iframe 嵌入等）
 *   cell_click     是否支持列表单元格点击（cell_click=1 → ViewGenerator 输出 cellClick
 *                 列配置、前端整格可点打开详情/动作弹窗/新标签/外链，见
 *                 docs/cd_field-cell-click-design.md）。口径：默认开放"列表可展示列"类型，
 *                 行内容形态不合适的类型不追加——单图/多图上传、单/多文件上传、密码框、
 *                 富文本、Markdown、占位类型（10/11/13/14/15/27/28/50~53）——其余类型均
 *                 支持（2026-09-09 收尾落地；服务校验/字段管理 UI 门禁同源消费本特性）
 *
 * 顶层属性（非 feature：类型级能力声明，经 mergeFieldDefaults 注入模板 $field）：
 *   edit_optional  编辑场景允许留空（语义「留空 = 不修改」）。当前仅密码框(11)声明，2026-09-15 起
 *                  生成器三处**同源**消费：
 *                    · ViewGenerator::renderField —— 编辑表单不输出必填红星，且 data-rule 去掉 notEmpty；
 *                    · FieldRuleBuilder::toFrontend/toFrontendJson 第 3 参 $editOptional；
 *                    · ControllerGenerator —— edit 方法在 validate 前 unset 空值，防后端 require 反拦
 *                      （否则前端放行、后端照旧报"不能为空"，形成前后端不一致）。
 *   cli_out         CLI 输出是否包含该类型字段（2026-09-15）。false = 生成器在 CLI list/show/recycle
 *                   输出时剔除（如密码框 11）；缺省 true 正常输出。与 edit_optional 同构，经
 *                   mergeFieldDefaults 注入模板 $field，CliCommandGenerator 消费。
 *
 * 生成器消费对照（builder + template/gen）：
 *   not_empty/unique/rule/placeholder/readonly/editable/export_show 已消费；
 *   cell_click 已消费（2026-09-09）：ViewGenerator::buildCellClick + 前端 gtsys.cellOpen；
 *   类型门禁同源：FieldService add/update 校验 + 字段管理表单按 type 显隐（features 为准）
 *   tab_menu_name 自 2026-09-04 起被消费：默认骨架按"表单分区标题"分组（add/edit/详情
 *     同名组聚拢、空组名不输出标题）；可选 tabform 骨架（动作 view_template=tabform，
 *     skeleton/tabform.php）按组渲染为 layui-tab 分页面板（未分组字段归「基本信息」）；
 *     singleform（批量修改）不分组；存量全空零回归；
 *   summary 已消费（2026-09-09）：ViewGenerator 按 list_show+数值物理 datatype 输出列表底部
 *   合计行（data-show-footer + 列 footerFormatter + gtsys.summary 运行脚本）；
 *   cd_field 表列 name_en 在生成器中无消费方（is_lang 已于 2026-09-14 **迁至 cd_fieldset.is_lang**）
 *   （多语言走 cd_ui_lang），仅元数据维护；cd_field.delete_time 只做软删过滤
 *   （数据层 SoftDelete），非生成属性。详见 docs/cd_field-columns-usage-audit.md。
 *   ——多语言接线（2026-09-14 批次 3）：
 *   · `lang.support` **已消费** —— `ViewGenerator::buildLangButton()` 以它作为
 *     `cd_fieldset.is_lang=1` 字段（物理列级开关）是否输出「多语言内容」按钮的类型门禁（业务**记录字段值**翻译，
 *     引擎 `base\FieldLang`、弹窗 `Language/update`；见 logdocs/works/2026-09/2026-09-14-多语言落地批次3-生成器接线.md）；
 *   · `lang.storage`（text/muitext）**仍无消费方** —— 批次 2 已把字段值翻译统一为单列 `value TEXT`，
 *     该声明暂作类型能力备注保留；
 *   · 界面词条（按钮/标签文案）走 `cd_ui_lang` + `ui_lang()`（批次 1/3），与上面两者分层，勿混。
 *
 * ID 段预留：10~19、20~29、30~39、40~49 等供后续扩展追加
 * 后端自动字段（创建时间/修改时间/delete_time/排序/IP/session/token/随机数/订单号）
 * 由系统通过字段命名约定或 cd_fieldset 元数据自动注入，不在用户可选类型中
 */

return [
    // ============================================================
    // 1 - 文本框 (TYPE_TEXT)
    // 参数: type:text|color|email|url
    // ============================================================
    1 => [
        'name' => '文本框',
        'datatype' => 'varchar',
        'params' => ['type' => ['text', 'email', 'url']],
        'lang' => ['support' => true, 'storage' => 'text'],
        'features' => ['not_empty', 'unique', 'rule', 'placeholder', 'readonly', 'editable', 'export_show', 'cell_click'],
        'row_tpl' => 'text',
        'form_tpl' => 'input',
        'search_tpl' => 'input',
        'row_edit_tpl' => 'input',
        'show_tpl' => 'text',
        'output_process' => null,
        'input_process' => null,
        'sortable' => true,
    ],

    // ============================================================
    // 2 - 整数 (TYPE_INT)
    // ============================================================
    2 => [
        'name' => '整数',
        'datatype' => 'int',
        'lang' => ['support' => false],
        'features' => ['not_empty', 'unique', 'rule', 'placeholder', 'readonly', 'editable', 'summary', 'export_show', 'cell_click'], // summary：2026-09-09 起生成器消费——数值列表列底部合计行（见头注释）
        'row_tpl' => 'text',
        'form_tpl' => 'input',
        'search_tpl' => 'num_range',
        'row_edit_tpl' => 'input',
        'show_tpl' => 'text',
        'output_process' => null,
        'input_process' => null,
        'sortable' => true,
    ],

    // ============================================================
    // 3 - 小数 (TYPE_DECIMAL)
    // ============================================================
    3 => [
        'name' => '小数',
        'datatype' => 'decimal',
        'lang' => ['support' => false],
        'features' => ['not_empty', 'unique', 'rule', 'placeholder', 'readonly', 'editable', 'summary', 'export_show', 'cell_click'], // summary：2026-09-09 起生成器消费——数值列表列底部合计行（见头注释）
        'row_tpl' => 'text',
        'form_tpl' => 'input',
        'search_tpl' => 'num_range',
        'row_edit_tpl' => 'input',
        'show_tpl' => 'text',
        'output_process' => null,
        'input_process' => null,
        'sortable' => true,
    ],

    // ============================================================
    // 4 - 文本域 (TYPE_TEXTAREA)
    // ============================================================
    4 => [
        'name' => '文本域',
        'datatype' => 'text',
        'lang' => ['support' => true, 'storage' => 'muitext'],
        'features' => ['not_empty', 'unique', 'rule', 'placeholder', 'readonly', 'export_show', 'cell_click'],
        'row_tpl' => 'muitext',
        'form_tpl' => 'textarea',
        'search_tpl' => 'input',
        'row_edit_tpl' => null,
        'show_tpl' => 'muitext',
        'output_process' => null,
        'input_process' => null,
        'sortable' => false,
    ],

    // ============================================================
    // 5 - 下拉框 (TYPE_SELECT)
    // 参数: data_source:config|sql|api
    // ============================================================
    5 => [
        'name' => '下拉框',
        'datatype' => 'varchar',
        'params' => ['data_source' => ['config', 'sql', 'api']],
        'lang' => ['support' => false],
        'features' => ['not_empty', 'readonly', 'editable', 'export_show', 'config_options', 'config_json', 'cell_click'],
        // 2026-11-19：列表里的外键值不再套默认蓝色 label（改由 label formatter 判色：
        // 没有显式配色 → 纯文本，有配色 → badge）。这里仍保留 label，
        // 因为它是唯一会读 FMTMAP 把 id 翻成名称的 formatter。
        'row_tpl' => 'label',
        'form_tpl' => 'select',
        'search_tpl' => 'select',
        'row_edit_tpl' => 'select',
        'show_tpl' => 'label',
        'output_process' => 'getFieldVal',
        'input_process' => null,
        'sortable' => true,
    ],

    // ============================================================
    // 6 - 单选框 (TYPE_RADIO)
    // ============================================================
    6 => [
        'name' => '单选框',
        'datatype' => 'tinyint',
        'lang' => ['support' => false],
        'features' => ['not_empty', 'readonly', 'editable', 'export_show', 'config_options', 'cell_click'],
        'row_tpl' => 'badge',
        'form_tpl' => 'inputs',
        'search_tpl' => 'select',
        'row_edit_tpl' => 'select',
        'show_tpl' => 'badge',
        'output_process' => 'getFieldVal',
        'input_process' => null,
        'sortable' => true,
    ],

    // ============================================================
    // 7 - 多选框 (TYPE_CHECKBOX)
    // ============================================================
    7 => [
        'name' => '多选框',
        'datatype' => 'varchar',
        'lang' => ['support' => false],
        'features' => ['not_empty', 'readonly', 'export_show', 'config_options', 'cell_click'],
        'row_tpl' => 'badge',
        'form_tpl' => 'inputs',
        'search_tpl' => 'select',
        'row_edit_tpl' => null,
        'show_tpl' => 'badge',
        'output_process' => 'getFieldVal',
        'input_process' => 'implode',
        'sortable' => true,
    ],

    // ============================================================
    // 8 - 开关按钮 (TYPE_SWITCH)
    // ============================================================
    8 => [
        'name' => '开关按钮',
        'datatype' => 'tinyint',
        'lang' => ['support' => false],
        'features' => ['not_empty', 'readonly', 'editable', 'export_show', 'config_options', 'cell_click'],
        'row_tpl' => 'badge',
        'form_tpl' => 'switch',
        'search_tpl' => 'select',
        'row_edit_tpl' => 'switch',
        'show_tpl' => 'badge',
        'output_process' => 'getFieldVal',
        'input_process' => null,
        'sortable' => true,
    ],

    // ============================================================
    // 9 - 日期框 (TYPE_DATE)
    // 参数: type:date|datetime|time
    // ============================================================
    9 => [
        'name' => '日期框',
        'datatype' => 'datetime',
        'params' => ['type' => ['date', 'datetime', 'time']],
        'lang' => ['support' => false],
        // features **去掉 editable**（2026-09-27 R9 定性）：`row_edit_tpl` 为 null，且 date.php 的
        // row 分支只输出只读裸值 —— `ViewColumnTrait:149` 要求 `editable` 与 `row_edit_tpl`
        // **同时非空**才启用行内编辑，故原声明等于"允许开一个必然无效的开关"（配了没反应）。
        // 实测：全库 225 个 type9 字段无人开 editable=1，本次收敛零产物影响。
        'features' => ['not_empty', 'rule', 'placeholder', 'readonly', 'export_show', 'cell_click'],
        'row_tpl' => 'date',
        'form_tpl' => 'date',
        'search_tpl' => 'date_range',
        'row_edit_tpl' => null,
        'show_tpl' => 'date',
        'output_process' => 'date_format',
        'input_process' => 'strtotime',
        'sortable' => true,
    ],

    // ============================================================
    // 10 - 单图上传 (TYPE_UPLOAD)
    // 参数: type:image|file
    // ============================================================
    10 => [
        'name' => '单图上传',
        'datatype' => 'varchar',
        'params' => ['type' => ['image', 'file']],
        // config 的第二种形态（2026-09-30 新增）：「从素材库选择」按钮
        //   JSON {"type":"image|file","picker":"<选择页地址>","picker_title":"<按钮/弹窗标题>"}
        //   —— picker 非空时表单上传控件旁输出按钮，选中 Picker.Image/Picker.File 选择页的一条
        //      回填**本字段**（与手动上传同一列，存相对路径）。契约测试：UploadPickerConfigTest。
        //   注：JSON 形态由 FieldService::assertConfigShape 的「D. 放行边界（…/ {…} JSON / @meta:key）」兜住，
        //   params.type 值域只作用于**非 JSON** 的纯串写法（'file' 仍是文件模式，零回归）。

        'lang' => ['support' => false],
        'features' => ['not_empty', 'readonly', 'export_show'],
        'row_tpl' => 'image',
        // form_tpl='image'：表单渲染单图上传控件（uploader 协议，ViewGenerator
        // buildUploadScripts 对 form_tpl=image 输出 uploader() 初始化）。
        // 2026-09-03 修正：此前误配为 'tui-input'（TUI 富文本编辑器模板），
        // 与"单图上传"语义不符且 tui-editor 静态资源不存在，生成的图片字段
        // 变成了不可用的富文本编辑器。
        'form_tpl' => 'image',
        'search_tpl' => null,
        'row_edit_tpl' => null,
        'show_tpl' => 'image',
        'output_process' => null,
        'input_process' => null,
        'sortable' => false,
    ],

    // ============================================================
    // 11 - 密码框 (TYPE_PASSWORD)
    // ============================================================
    11 => [
        'name' => '密码框',
        'datatype' => 'varchar',
        'lang' => ['support' => false],
        'features' => ['not_empty', 'placeholder', 'readonly'],
        // 编辑场景「留空 = 不修改」：密文不回填，服务层 update 钩子 empty→unset 保持原密码不变
        // （extend/data/service/*Service 的 password md5 分支）。故编辑表单**不做必填校验、不显示红星**，
        // 新增场景仍按 not_empty 正常必填。生成器三处同源消费（2026-09-15）：
        // ViewGenerator（红星 + data-rule）、FieldRuleBuilder::toFrontend($editOptional)、
        // ControllerGenerator（edit 方法 validate 前 unset 空值，防后端 require 反拦）。
        'edit_optional' => true,
        // cli_out=false：CLI list/show 输出剔除该字段（密文不外泄）；缺省 true 即正常输出
        'cli_out' => false,
        'row_tpl' => 'password',
        'form_tpl' => 'password',
        'search_tpl' => null,
        'row_edit_tpl' => null,
        'show_tpl' => 'pwdtext',
        'output_process' => null,
        'input_process' => null,
        'sortable' => false,
    ],

    // ============================================================
    // 12 - 颜色选择器 (TYPE_COLOR)
    // ============================================================
    12 => [
        'name' => '颜色选择器',
        'datatype' => 'varchar',
        'lang' => ['support' => false],
        'features' => ['not_empty', 'readonly', 'cell_click'],
        'row_tpl' => 'text',
        'form_tpl' => 'color',
        'search_tpl' => null,
        'row_edit_tpl' => null,
        'show_tpl' => 'text',
        'output_process' => null,
        'input_process' => null,
        'sortable' => true,
    ],

    // ============================================================
    // 13 - 多图上传 (TYPE_IMAGES)
    // ============================================================
    13 => [
        'name' => '多图上传',
        'datatype' => 'text',
        'lang' => ['support' => false],
        'features' => ['not_empty', 'readonly'],
        'row_tpl' => 'imageslist',
        'form_tpl' => 'images',
        'search_tpl' => null,
        'row_edit_tpl' => null,
        'show_tpl' => 'images',
        'output_process' => null,
        'input_process' => null,
        'sortable' => false,
    ],

    // ============================================================
    // 14 - 单文件上传 (TYPE_FILE)
    // ============================================================
    14 => [
        'name' => '单文件上传',
        'datatype' => 'varchar',
        'lang' => ['support' => false],
        // config 支持「从素材库选择」JSON（2026-09-30，与 type10 同协议，无 type 键）：
        //   {"picker":"Picker.File/select?text_field=filepath","picker_title":"从媒体库选择"}
        //   —— 非 JSON / 未配 picker 的存量字段产物逐字节不变。

        'features' => ['not_empty', 'readonly'],
        'row_tpl' => 'file',
        'form_tpl' => 'file',
        'search_tpl' => null,
        'row_edit_tpl' => null,
        'show_tpl' => 'file',
        'output_process' => null,
        'input_process' => null,
        'sortable' => false,
    ],

    // ============================================================
    // 15 - 多文件上传 (TYPE_FILES)
    // ============================================================
    15 => [
        'name' => '多文件上传',
        'datatype' => 'text',
        'lang' => ['support' => false],
        'features' => ['not_empty', 'readonly'],
        'row_tpl' => 'files',
        'form_tpl' => 'files',
        'search_tpl' => null,
        'row_edit_tpl' => null,
        'show_tpl' => 'fileshow',
        'output_process' => null,
        'input_process' => null,
        'sortable' => false,
    ],

    // ============================================================
    // 16 - 选择录入(值) (TYPE_POPUP_VALUE)
    // 弹窗选择 → 输入框显示值 → DB 存值
    // config 约定（config_json）：{"url":"选择页URL","title":"弹窗标题（可选）"}
    //   或纯 URL 字符串（老数据兼容）——popup.php 模板解析为 data-popup-url，
    //   gtsys.openPopup 打开选择页，选中后经 popupSelected 回填输入框 + {field}_id 隐藏域
    // 行内编辑（row_edit_tpl=popup，2026-09-09）：
    //   列表字段 editable=1 且存在 update_field 动作时，列渲染「当前文本 + 选择」按钮，
    //   gtsys.formatter.popup 打开同 config 选择页（单选），「保存」后按"存值"语义把
    //   选中文本提交到本列（updateField），显示与库均存文本；type 17 存键不提供行内形态
    // ============================================================
    16 => [
        'name' => '选择录入(值)',
        'datatype' => 'varchar',
        'lang' => ['support' => false],
        // features **补 editable**（2026-09-27 R9 定性）：本类型 `row_edit_tpl='popup'`
        // （行内弹窗选择，2026-09-09 增补），但 features 原本不含 editable → 字段管理 UI 不显示
        // "行内编辑"开关，而 `ViewColumnTrait:149` 又要求 editable 非空才启用该模板
        // ⇒ 该能力**从界面无法开启**（全库已有 2 个字段靠 CLI 直配 editable=1 在用）。
        // 补声明后 UI 与实现对齐，不改变既有产物。
        // placeholder（2026-10-10 补）：与 type17 同理——popup.php 的 form 场景可见输入框
        // 已消费 cd_field.placeholder（D1 修复批次），此前未声明 ⇒ UI 不显示该输入项、配了也不生效。
        'features' => ['not_empty', 'readonly', 'placeholder', 'editable', 'config_json', 'cell_click'],
        'row_tpl' => 'text',
        'form_tpl' => 'popup',
        'search_tpl' => null,
        'row_edit_tpl' => 'popup',
        'show_tpl' => 'text',
        'output_process' => null,
        'input_process' => null,
        'sortable' => true,
    ],

    // ============================================================
    // 17 - 选择录入(键) (TYPE_POPUP_KEY)
    // 弹窗选择 → 输入框显示值 → DB 存键（2026-09-11 起真正落库）
    // 提交契约（popup.php 分流，键按 data-field 提交）：
    //   - 可见输入框只展示文本（name/data-field = {field}_text，非库列 → 提交后被白名单丢弃）
    //   - 隐藏域 name={field}_id（gtsys.popupSelected 回填键）、data-field={field}（提交入库列）
    //   - 编辑回显：库列是键，展示文本按 cd_field.sql（id/name 两列约定）经 {label} 翻译
    // config 约定：同 type 16（config_json：{"url":"选择页URL","title":"可选"}/纯 URL）
    // 行内编辑：暂不提供（存键需双列承载，列表单列语义不清，row_edit_tpl=null）
    // show_tpl=null（2026-09-11）：详情页回退 form_tpl=popup，走其 show 分支的 {label} 翻译，
    //   详情显示关联名称而非原始键（库列仍存键；未配 sql 时该分支原样输出键值）
    // ============================================================
    17 => [
        'name' => '选择录入(键)',
        'datatype' => 'varchar',
        'lang' => ['support' => false],
        // placeholder（2026-10-10 补）：弹窗选择框的**可见输入框**由 popup.php 的 form 场景渲染，
        //   该模板已消费 cd_field.placeholder（D1 修复批次）；此前未声明 → 配了也不生效。
        //   注：置键的隐藏域不吃 placeholder，占位文本只影响展示框。
        'features' => ['not_empty', 'readonly', 'placeholder', 'config_json', 'cell_click'],
        'row_tpl' => 'text',
        'form_tpl' => 'popup',
        'search_tpl' => null,
        'row_edit_tpl' => null,
        'show_tpl' => null,
        'output_process' => null,
        'input_process' => null,
        'sortable' => true,
    ],

    // ============================================================
    // 50~59 - 占位类型 (is_field=false, 纯视图用, 无物理列)
    // 生成器跳过 Model/Service/Validate, 只在 View 中渲染
    // ============================================================

    // ============================================================
    // 50 - iframe嵌入 (TYPE_IFRAME)
    // 参数: menu_id 引用其他菜单ID
    // ============================================================
    50 => [
        'name' => 'iframe嵌入',
        'datatype' => '',
        'is_field' => false,
        'params' => ['menu_id' => 'int'],
        'lang' => ['support' => false],
        'features' => ['readonly', 'export_show', 'config_url'],
        'row_tpl' => null,
        'form_tpl' => 'iframe',
        'search_tpl' => null,
        'row_edit_tpl' => null,
        'show_tpl' => null,
        'output_process' => null,
        'input_process' => null,
        'sortable' => false,
    ],

    // ============================================================
    // 51 - 隐藏域 (TYPE_HIDDEN)
    // ============================================================
    51 => [
        'name' => '隐藏域(视图)',
        'datatype' => '',
        'is_field' => false,
        'lang' => ['support' => false],
        // 隐藏域不参与校验（bootstrapValidator 默认排除 :hidden），因此不支持必填开关
        'features' => ['readonly', 'export_show'],
        'row_tpl' => null,
        'form_tpl' => 'hidden',
        'search_tpl' => null,
        'row_edit_tpl' => null,
        'show_tpl' => null,
        'output_process' => null,
        'input_process' => null,
        'sortable' => false,
    ],

    // ============================================================
    // 52 - 分割线 (TYPE_DIVIDER)
    // ============================================================
    52 => [
        'name' => '分割线',
        'datatype' => '',
        'is_field' => false,
        'lang' => ['support' => false],
        'features' => ['export_show'],
        'row_tpl' => null,
        'form_tpl' => 'divider',
        'search_tpl' => null,
        'row_edit_tpl' => null,
        'show_tpl' => null,
        'output_process' => null,
        'input_process' => null,
        'sortable' => false,
    ],

    // ============================================================
    // 53 - 纯文本 (TYPE_STATIC)
    // ============================================================
    53 => [
        'name' => '纯文本',
        'datatype' => '',
        'is_field' => false,
        'lang' => ['support' => true, 'storage' => 'text'],
        'features' => ['readonly', 'export_show'],
        'row_tpl' => 'text',
        'form_tpl' => 'static',
        'search_tpl' => null,
        'row_edit_tpl' => null,
        'show_tpl' => 'text',
        'output_process' => null,
        'input_process' => null,
        'sortable' => false,
    ],

    // ============================================================
    // 18~24 - 特殊字段类型（系统自动处理的字段，仅用于展示/搜索配置）
    // ============================================================

    // ============================================================
    // 18 - 创建时间(自动) (TYPE_CREATE_TIME)
    // datatype=int（unix 时间戳），新增时系统自动赋值 time()
    // ============================================================
    18 => [
        'name' => '创建时间(自动)',
        'datatype' => 'int',
        'lang' => ['support' => false],
        'features' => ['readonly', 'export_show', 'cell_click'],
        'row_tpl' => 'date',
        // form_tpl=null：系统自动维护，新增/编辑表单不渲染（详情页走 show_tpl=date）
        'form_tpl' => null,
        'search_tpl' => 'date_range',
        'row_edit_tpl' => null,
        'show_tpl' => 'date',
        'output_process' => null,
        'input_process' => null,
        'sortable' => true,
    ],

    // ============================================================
    // 19 - 修改时间(自动) (TYPE_UPDATE_TIME)
    // 修改时系统自动赋值 time()
    // ============================================================
    19 => [
        'name' => '修改时间(自动)',
        'datatype' => 'int',
        'lang' => ['support' => false],
        'features' => ['readonly', 'export_show', 'cell_click'],
        'row_tpl' => 'date',
        // form_tpl=null：系统自动维护，新增/编辑表单不渲染（详情页走 show_tpl=date）
        'form_tpl' => null,
        'search_tpl' => 'date_range',
        'row_edit_tpl' => null,
        'show_tpl' => 'date',
        'output_process' => null,
        'input_process' => null,
        'sortable' => true,
    ],

    // ============================================================
    // 20 - 删除时间(软删除) (TYPE_DELETE_TIME)
    // 软删除时系统自动赋值 time()，未删除时为 null
    // 表单静态展示（readonly 系统字段），不可录入、不提交
    // ============================================================
    20 => [
        'name' => '删除时间(软删除)',
        'datatype' => 'int',
        'lang' => ['support' => false],
        'features' => ['readonly', 'export_show', 'cell_click'],
        'row_tpl' => 'date',
        'form_tpl' => null,
        'search_tpl' => 'date_range',
        'row_edit_tpl' => null,
        'show_tpl' => null,
        'output_process' => null,
        'input_process' => null,
        'sortable' => true,
    ],

    // ============================================================
    // 21 - 排序 (TYPE_SORT)
    // 新增时系统自动取 max(sortid)+1，支持行内编辑
    // ============================================================
    21 => [
        'name' => '排序',
        'datatype' => 'int',
        'lang' => ['support' => false],
        'features' => ['not_empty', 'readonly', 'editable', 'export_show', 'cell_click'],
        'row_tpl' => 'text',
        'form_tpl' => 'input',
        'search_tpl' => 'num_range',
        'row_edit_tpl' => 'input',
        'show_tpl' => 'text',
        'output_process' => null,
        'input_process' => null,
        'sortable' => true,
    ],

    // ============================================================
    // 22 - ulid (TYPE_ULID) —— 2026-09-24 主键改造：本类型语义收窄为「ULID 主键」
    //   ULID 主键表（`cd_table.pk_type='ulid'`）的主键列：char(26)、**无 AUTO_INCREMENT**，
    //   值由模型钩子 `data\model\concern\UlidPk` / 生成器注入的 onBeforeInsert 生成（insert 前写好）。
    //   渲染形态与 55(pkid(自增)) 完全一致：表单 hidden 提交（主键随 add/edit 传递）、详情静态展示。
    //   ★ 列表形态（2026-09-30 起）：row_tpl='ulid' —— 26 位 ULID 在列表里显示为「.. 后 6 位」
    //     并在右侧带复制按钮（gtsys.formatter.ulid，完整值仍可悬停查看/一键复制）。
    //     仅收窄**显示层**：列表数据、排序、搜索、导出、详情页一律仍是完整 26 位值。
    //   ⚠️ 语义边界：datatype 只表达"字符串主键"这一族（`datatype.php` 的 char → TEXT 族）；
    //   真实精度（26 位）住在 `cd_fieldset.datatype='char'` + `length='26'` 与物理列上，
    //   故 `FieldRuleBuilder::resolveFieldType()` 仍以 fieldset 真实列类型为准。
    //   新增于本次的 55 承载"int AUTO_INCREMENT 主键"（picpim/sqlite 等非 ULID 连接、仍用自增主键的表）。
    // ============================================================
    22 => [
        'name' => 'ulid',
        'datatype' => 'char',
        'lang' => ['support' => false],
        'features' => ['readonly', 'export_show', 'cell_click'],
        'row_tpl' => 'ulid',
        'form_tpl' => 'hidden',
        'search_tpl' => 'input',
        'row_edit_tpl' => null,
        'show_tpl' => 'text',
        'output_process' => null,
        'input_process' => null,
        'sortable' => true,
    ],

    // ============================================================
    // 23 - IP(自动) (TYPE_IP)
    // 新增时系统自动采集 request()->ip()
    // ============================================================
    23 => [
        'name' => 'IP(自动)',
        'datatype' => 'varchar',
        'lang' => ['support' => false],
        'features' => ['readonly', 'export_show', 'cell_click'],
        'row_tpl' => 'text',
        // form_tpl=null：系统自动维护，新增/编辑表单不渲染（详情页走 show_tpl=text）
        'form_tpl' => null,
        'search_tpl' => 'input',
        'row_edit_tpl' => null,
        'show_tpl' => 'text',
        'output_process' => null,
        'input_process' => null,
        'sortable' => true,
    ],

    // ============================================================
    // 24 - 用户ID(自动) (TYPE_UID)
    // 新增时系统自动采集 session('user_id')
    // ============================================================
    24 => [
        'name' => '用户ID(自动)',
        'datatype' => 'int',
        'lang' => ['support' => false],
        'features' => ['readonly', 'export_show', 'cell_click'],
        'row_tpl' => 'text',
        // form_tpl=null：系统自动维护，新增/编辑表单不渲染（详情页走 show_tpl=text）
        'form_tpl' => null,
        'search_tpl' => 'input',
        'row_edit_tpl' => null,
        'show_tpl' => 'text',
        'output_process' => null,
        'input_process' => null,
        'sortable' => true,
    ],

    // ============================================================
    // 25 - 下拉快输 (TYPE_COMBO_INPUT)
    // 可手输的输入框 + 旁边可选值下拉：用户可直接手输，也可点右侧下拉快速选中
    // 一项（依赖 gtsys.js syncSelectValue：select[data-to] 变化回填 input[name]）。
    // 数据源：config 静态选项「名称|值,名称|值」（两段制，取值=第2段，getFieldVal 同源）。
    // 场景形态：搜索/行编辑文本框、列表/导出走 label 映射（config 有选项时按名称+配色显示，
    // 值不在选项内回退原文；2026-09-09 起由 text 改 label，修列表显示原始值问题）。
    // ============================================================
    25 => [
        'name' => '下拉快输',
        'datatype' => 'varchar',
        'lang' => ['support' => false],
        'features' => ['not_empty', 'unique', 'rule', 'placeholder', 'readonly', 'editable', 'export_show', 'config_options', 'cell_click'],
        'row_tpl' => 'label',
        'form_tpl' => 'combo-input',
        'search_tpl' => 'input',
        'row_edit_tpl' => 'input',
        'show_tpl' => 'text',
        'output_process' => null,
        'input_process' => null,
        'sortable' => true,
    ],

    // ============================================================
    // 26 - 下拉快输（文本域） (TYPE_COMBO_TEXTAREA)
    // type 25 的文本域形态：可多行手输 + 右侧/下方下拉快选（config 选项同两段制，支持
    // 含换行按行分项承载整段 JSON 候选）。适合长 JSON/长文本需"套模板后手改"的场景
    // （如 cd_application.config 应用配置）。其余场景（列表/搜索/详情）文本框替补。
    // ============================================================
    26 => [
        'name' => '下拉快输（文本域）',
        'datatype' => 'text',
        'lang' => ['support' => false],
        'features' => ['not_empty', 'rule', 'placeholder', 'readonly', 'export_show', 'config_options', 'cell_click'],
        'row_tpl' => 'text',
        'form_tpl' => 'combo-textarea',
        'search_tpl' => 'input',
        'row_edit_tpl' => null,
        'show_tpl' => 'text',
        'output_process' => null,
        'input_process' => null,
        'sortable' => false,
    ],

    // ============================================================
    // 27 - 富文本编辑器（ueditor） (TYPE_UEDITOR)
    // 百度 UEditor 富文本编辑器，存储 HTML 原文（text 列）。
    // 资源 public/admin/js/ueditor/（按需引入：ueditor.config.js + ueditor.all.min.js 由字段模板
    // field/ueditor.php 与 fragment/ueditor_row.php 在字段行引入，骨架 _container 不再全局加载，勿改回），
    // 上传走 Upload::uploadUeditor（getEditorUploadUrl 拼当前应用 Upload/uploadUeditor）。
    // 表单初始化行由 ViewGenerator buildUploadScripts 汇入 __tabUploadInit 页面脚本区
    // （Tab 显示后初始化，避免隐藏面板建编辑器失败）；提交前 gtsys.js 统一 ue.sync() 回写 textarea。
    // 展示：详情原样 HTML；列表用 richtext 摘要 formatter（剥标签截断，防整段 HTML 撑爆单元格）。
    // 值回显：textarea 内容体一律 HTML 转义（default_filter 为空，TP 不自动转义，见 combo-textarea 同款说明）。
    // ============================================================
    27 => [
        'name' => '富文本编辑器',
        'datatype' => 'text',
        'lang' => ['support' => false],
        'features' => ['not_empty', 'rule', 'readonly', 'export_show'],
        'row_tpl' => 'richtext',
        'form_tpl' => 'ueditor',
        'search_tpl' => null,
        'row_edit_tpl' => null,
        'show_tpl' => 'ueditor',
        'output_process' => null,
        'input_process' => null,
        'sortable' => false,
    ],

    // ============================================================
    // 28 - Markdown编辑器（meditor/editormd） (TYPE_MARKDOWN)
    // Editor.md Markdown 编辑器，存储 Markdown 原文（text 列）。
    // 资源 public/admin/js/meditor/（css/editormd.css + editormd.min.js + lib/）；
    // 因 meditor 非全局引入，由 markdown.php 字段模板在 form 场景按需输出 css/js 引用。
    // 上传走 Upload::markDownUpload（editormd-image-file 字段 key）。
    // 详情/列表 v1 按原文展示（与旧版一致，不引入 md→html 运行时渲染）。
    // ============================================================
    28 => [
        'name' => 'Markdown编辑器',
        'datatype' => 'text',
        'lang' => ['support' => false],
        'features' => ['not_empty', 'rule', 'readonly', 'export_show'],
        'row_tpl' => 'richtext',
        'form_tpl' => 'markdown',
        'search_tpl' => null,
        'row_edit_tpl' => null,
        'show_tpl' => 'markdown',
        'output_process' => null,
        'input_process' => null,
        'sortable' => false,
    ],

    // ============================================================
    // 29 - 下拉(带搜索) (TYPE_CHOSEN_SELECT)
    // chosen 单选框：点击展开可输入过滤检索（适用于大选项集省空间的单选录入）。
    // 选项源沿用 type 5 的 config 静态两段制 / sql（{sql} 树形/平铺）双源；
    // 仅表单录入启用 chosen 增强（独立 chosen.php 模板），其余场景与 type 5 相同
    // （search 原生下拉、行内编辑原生下拉、show/row label 映射）。
    // 资源 public/admin/js/plugins/chosen/（chosen.jquery.js + chosen.min.css），模板按需引入。
    // ============================================================
    29 => [
        'name' => '下拉(带搜索)',
        'datatype' => 'varchar',
        'lang' => ['support' => false],
        'features' => ['not_empty', 'readonly', 'editable', 'export_show', 'config_options', 'cell_click'],
        'row_tpl' => 'label',
        'form_tpl' => 'chosen',
        'search_tpl' => 'select',
        'row_edit_tpl' => 'select',
        'show_tpl' => 'select',
        'output_process' => 'getFieldVal',
        'input_process' => null,
        'sortable' => true,
    ],

    // ============================================================
    // 30 - 下拉(多选·带搜索) (TYPE_CHOSEN_MULTI)
    // chosen 多选框：点击展开可输入过滤检索、勾选多项，存储逗号分隔（varchar）。
    // 语义对齐 type 7 多选框：row/show badge 映射（逗号分项）、搜索走 select 单选选项 +
    // input_process=implode → 后端 FIND_IN_SET"包含所选选项"过滤（ControllerGenerator）。
    // 表单录入（chosen.php）启用 chosen multiple；行内编辑不支持（与 type 7 同，row_edit_tpl=null）。
    // ============================================================
    30 => [
        'name' => '下拉(多选·带搜索)',
        'datatype' => 'varchar',
        'lang' => ['support' => false],
        'features' => ['not_empty', 'readonly', 'export_show', 'config_options', 'cell_click'],
        'row_tpl' => 'badge',
        'form_tpl' => 'chosen',
        'search_tpl' => 'select',
        'row_edit_tpl' => null,
        'show_tpl' => 'badge',
        'output_process' => 'getFieldVal',
        'input_process' => 'implode',
        'sortable' => true,
    ],

    // ============================================================
    // 31 - 标签输入 (TYPE_TAGS)
    // bootstrap-tagsinput 胶囊式标签录入（回车/逗号分隔成标签），存储逗号分隔（text）。
    // 资源 public/admin/js/plugins/tagsinput/（自 pure_old 引入，bootstrap-tagsinput v0.8.0），
    // 由 tags.php 模板在录入场景按需引入并初始化（自由标签无固定字典，不做 config/sql）。
    // 列表/详情按原文展示（row_tpl=text）；不搜索、不参与 singleform 批量修改（同富文本）。
    // ============================================================
    31 => [
        'name' => '标签输入',
        'datatype' => 'text',
        'lang' => ['support' => false],
        'features' => ['not_empty', 'readonly', 'export_show', 'cell_click'],
        'row_tpl' => 'text',
        'form_tpl' => 'tags',
        'search_tpl' => null,
        'row_edit_tpl' => null,
        'show_tpl' => 'tags',
        'output_process' => null,
        'input_process' => null,
        'sortable' => false,
    ],

    // ============================================================
    // 32~34 - 自动值族（后端生成字段，2026-09-09）
    // 承接旧版（pure_old）"订单号/随机数/session值"类型，并把 sysfield 头注
    // "后端自动字段由系统自动注入"的承诺落地：字段类型 32~34 均 is_post=0（用户不可录），
    // 由 ControllerGenerator 在 add 动作方法体注入后端赋值语句（见 generateAutoFieldAssigns）。
    // 表单不渲染（form_tpl=null），列表/详情只读展示，可搜索。
    // 说明：创建时间(18)/修改时间(19)/IP(23)/UID(24)/排序(21) 的自动填充走数据服务层
    // 字段命名约定（ServiceGenerator::detectAutoFields）；32~34 无固定字段英文名，
    // 值依赖"类型语义"而非列名，故由业务层控制器生成端注入，两套机制互补。
    // ============================================================

    // ============================================================
    // 32 - 订单号(自动) (TYPE_ORDER_NO)
    // datatype varchar(32)；新增时后端生成（ControllerGenerator::generateAutoFieldAssigns）
    // 默认 date('YmdHis') . str_pad(mt_rand(0,999999),6,'0',LEFT)。
    // cd_field.config JSON 可定制（2026-09-09 起）：
    //   {"prefix":"ORD-","date":"YmdHis","rand":6}
    //   prefix 前缀（默认 ''）；date PHP date() 格式段（默认 YmdHis，"" 去掉日期段）；
    //   rand 尾部随机数字位数 0~12（默认 6，等宽前导补零，0=无随机段）
    // ============================================================
    32 => [
        'name' => '订单号(自动)',
        'datatype' => 'varchar',
        'lang' => ['support' => false],
        'features' => ['readonly', 'export_show', 'cell_click'],
        'row_tpl' => 'text',
        'form_tpl' => null,
        'search_tpl' => 'input',
        'row_edit_tpl' => null,
        'show_tpl' => 'text',
        'output_process' => null,
        'input_process' => null,
        'sortable' => true,
    ],

    // ============================================================
    // 33 - 随机数(自动) (TYPE_RANDOM_CODE)
    // datatype varchar(32)；新增时后端生成
    // 默认 substr(md5(uniqid(mt_rand(),true)),0,16)（hex 16 位）。
    // cd_field.config JSON 可定制（2026-09-09 起）：
    //   {"prefix":"U-","mode":"hex","len":16}
    //   prefix 前缀（默认 ''）；mode hex（默认，md5 派生）| num（随机数字等宽）|
    //   alnum（字母数字混合）；len 随机段长度（hex 1~32 默认 16；num 1~16 默认 8；
    //   alnum 1~64 默认 16，超界钳制）
    //
    //   ★ mode=ulid（2026-09-23 新增）：**对外标识 public_id** ——
    //     48 位毫秒时间戳 + 80 位 CSPRNG，编码为 26 位 Crockford Base32
    //     （时间有序 → 顺序插入不恶化 InnoDB 聚簇索引；80 位随机 → 不可枚举；26 字符 → 可口述）。
    //     **生成点不在控制器**，而在数据层 Model 的 onBeforeInsert
    //     （`template/data/model/hooks/public_id.php`）—— 因为 SubgridService（子表网格）、
    //     SyncService / StagingWorker（外部集成）都直接用 `$model->save()` / `Model::create()`
    //     写入、**绕过数据层 Service**，只在控制器生成会让这些路径的标识静默为空。
    //     故 ControllerFormTrait::generateAutoFieldAssigns 见 ulid **直接跳过**（保证生成点单一）。
    //     取值走 `\base\Ulid::generate()`；**禁止**用本类型默认的 uniqid/mt_rand 口径承担防枚举
    //     （默认口径基于微秒时间与伪随机数，可预测）。
    //     列长建议 ≥26（varchar(26) 起）；唯一性的**真保障**是物理列 UNIQUE 索引
    //     （`php gtsys fieldset edit <id> --indexdata=UNIQUE`），钩子本身不查重。
    // ============================================================
    33 => [
        'name' => '随机数(自动)',
        'datatype' => 'varchar',
        'lang' => ['support' => false],
        'features' => ['readonly', 'export_show', 'cell_click'],
        'row_tpl' => 'text',
        'form_tpl' => null,
        'search_tpl' => 'input',
        'row_edit_tpl' => null,
        'show_tpl' => 'text',
        'output_process' => null,
        'input_process' => null,
        'sortable' => true,
    ],

    // ============================================================
    // 34 - session值(自动) (TYPE_SESSION_VALUE)
    // datatype varchar(255)；新增时从 cd_field.default_value 指定的 session 键取值回填
    // （default_value 承载键名，如 user_id/openid；未配置键名则不赋值）。
    // ============================================================
    34 => [
        'name' => 'session值(自动)',
        'datatype' => 'varchar',
        'lang' => ['support' => false],
        'features' => ['readonly', 'export_show', 'cell_click'],
        'row_tpl' => 'text',
        'form_tpl' => null,
        'search_tpl' => 'input',
        'row_edit_tpl' => null,
        'show_tpl' => 'text',
        'output_process' => null,
        'input_process' => null,
        'sortable' => true,
    ],

    // ============================================================
    // 35 - JSON编辑器 (TYPE_JSON_EDITOR)
    // CodeMirror JSON 语法高亮 + 提交前 JSON 合法性校验 + 预设 JSON 模板下拉。
    // 资源复用 meditor 附带的 CodeMirror v5.0（public/admin/js/meditor/lib/codemirror/），
    // 零新增第三方依赖；字段模板 field/json.php 在 form 场景按需引入 css/js，
    // 初始化行由 ViewGenerator buildUploadScripts 汇入 __tabUploadInit（同 markdown）。
    // 存储 JSON 原文（text 列）；场景对齐 markdown：show pre-wrap 原文、列表 richtext 摘要。
    // singleform 不参与批量修改、不提供搜索。
    // 值回显：textarea 内容体一律 HTML 转义（default_filter 为空，TP 不自动转义）。
    // 落库：全局 html_in 会转义双引号，控制器表单通道 html_out 还原（type35 已入
    // generateJsonRestoreSnippet 还原名单）。
    // ============================================================
    35 => [
        'name' => 'JSON编辑器',
        'datatype' => 'text',
        'lang' => ['support' => false],
        'features' => ['not_empty', 'rule', 'readonly', 'export_show', 'config_options'],
        'row_tpl' => 'richtext',
        'form_tpl' => 'json',
        'search_tpl' => null,
        'row_edit_tpl' => null,
        'show_tpl' => 'json',
        'output_process' => null,
        'input_process' => null,
        'sortable' => false,
    ],

    // ============================================================
    // 36 - 关键字 (TYPE_KEYWORD)，2026-09-11
    // 虚拟占位字段（is_field=false，无物理列，不进 Model/Service/Validate/POST 白名单）：
    // 仅在搜索栏渲染单个输入框，输入值对本表 config 声明的多个物理列做 OR 模糊匹配
    // （如 config='title,remark,content' → 生成 `title LIKE '%kw%' OR remark LIKE ...`）。
    // 不进列表/表单/详情/批量（row/form/show/row_edit_tpl 全 null），不可导出。
    // features 仅 placeholder（占位文本，由 cd_field.placeholder 承载，空时模板回退 name）。
    // 生成期校验（admin 控制器 / cli 命令同源，见 BusinessBaseGenerator::parseKeywordConfig）：
    //   config 列名须为合法标识符且属于本菜单 is_field=1 物理字段集，空 config 抛错。
    // ============================================================
    36 => [
        'name' => '关键字',
        'datatype' => '',
        'is_field' => false,
        'lang' => ['support' => false],
        'features' => ['placeholder'],
        'row_tpl' => null,
        'form_tpl' => null,
        'search_tpl' => 'keyword',
        'row_edit_tpl' => null,
        'show_tpl' => null,
        'output_process' => null,
        'input_process' => null,
        'sortable' => false,
    ],

    // ============================================================
    // 37 - 关联列 (TYPE_RELATION_COLUMN)，2026-09-11
    // 虚拟占位字段（is_field=false，无物理列，不进 Model/Service/Validate/POST 白名单）：
    // 声明「本表外键列 → 关联表某一列」的取值关系，列表按页批量回填该列值、
    // 搜索生成 where exists 子查询、导出随 allList 回填自动带上；只读，不参与
    // 表单录入/行内编辑/排序/汇总。设计见 docs/superpowers/specs/
    // 2026-09-11-relation-column-field-type-design.md。
    // config 为 JSON（features 含 config_json）：
    //   {"local":"customer_id","ref_table":"customer","ref_col":"name"[,"ref_key":"id"][,"match":"like|eq"]}
    //   local     必填，本表外键列（须为本菜单 is_field=1 物理列）
    //   ref_table 必填，关联表 cd_table.table_name（不含前缀），须已注册且非 virtual
    //   ref_col   必填，关联表显示列（须在 cd_fieldset 注册）
    //   ref_key   可选，缺省取关联表 pk_id（再缺省 id）
    //   match     可选，缺省按 cd_field.search_type（2=like / 1=eq）
    // value_source='relation' 为生成器消费标记（本类型专属；模板层复用 text/input，
    // 零新增字段模板）。生成期校验见 BusinessBaseGenerator::parseRelationColumnConfig，
    // 保存期前置校验见 FieldService。
    // 必须显式 is_field=0 / is_post=0（CLI field add 默认 1，不按 type 推导）。
    // ============================================================
    37 => [
        'name' => '关联列',
        'datatype' => '',
        'is_field' => false,
        'value_source' => 'relation',
        'lang' => ['support' => false],
        'features' => ['placeholder', 'config_json', 'export_show', 'cell_click'],
        'row_tpl' => 'text',
        'form_tpl' => null,
        'search_tpl' => 'input',
        'row_edit_tpl' => null,
        'show_tpl' => null,
        'output_process' => null,
        'input_process' => null,
        'sortable' => false,
    ],

    // ============================================================
    // 38 子表网格（master-detail 主子表单）
    // ============================================================
    // 主表表单内嵌"子表行网格"（订单头+订单行同表单编辑）。纯表现定位：
    // datatype 不入库、is_field=false 不建物理列（与 36/37 虚拟类型一致）。
    // 表单场景（scene=form）按 field/subgrid.php 模板渲染子表网格区；其它场景不产出。
    // 关系指定：cd_field.sub_relation_id 指向 cd_table_relation.id（hasMany），
    //   填值显式优先；空值按本菜单主表首个 hasMany 自动推断（设计 doc
    //   docs/superpowers/specs/2026-09-16-master-detail-form-design.md §4.3）。
    // 必须显式 is_field=0 / is_post=0（CLI field add 默认 1，不按 type 推导）。
    // 不支持普通字段特性：not_empty / unique / lang / search / editable /
    // export / cell_click 等——校验器对类型 38 跳过（非录入字段，见计划 T9）。
    // ============================================================
    38 => [
        'name' => '子表网格',
        'datatype' => '',
        'is_field' => false,
        'value_source' => 'subgrid',
        'lang' => ['support' => false],
        'features' => ['placeholder', 'config_json', 'width'],
        'row_tpl' => 'text',
        'form_tpl' => 'subgrid',
        'search_tpl' => null,
        'row_edit_tpl' => null,
        'show_tpl' => null,
        'output_process' => null,
        'input_process' => null,
        'sortable' => false,
    ],

    // ============================================================
    // 39 - 接口取值 (TYPE_AJAX_RETURN)，2026-09-16
    // 虚拟展示字段（is_field=false，无物理列，不进 Model/Service/Validate/POST 白名单）：
    // 列表/详情/表单只渲染**占位节点**，值由**浏览器 ajax**在渲染完成后按行/按次请求
    // 「本应用的代理接口方法」取回并回填（列表按字段批量；一行一次远端调用；导出/打印不含该列）。
    // 取值链路：浏览器 → {应用}/{控制器}/ajaxReturn?field=<字段名>&id=<行主键>
    //   （2026-09-16 起代理落在独立控制器：POST {应用}/AjaxReturn/index {menu_id, field, pks[, params]}）
    //   → base\AjaxReturnResolver（读 cd_field.config 拿对接中心接口 code / 取值键 / 参数映射）
    //   → base\interop\Interop::api($code)->call()（服务端带令牌调远端，**密钥不出前端**）
    //   → 抽取 data_key 后回 {status:'00', data:{values:{主键:显示值}, empty}}。
    // config 为 JSON（features 含 config_json）：
    //   {"api_code":"http_ep_xxx"[,"data_key":"data.name"][,"id_field":"id"][,"empty_text":"—"]
    //    [,"params":{"接口参数名":"页面控件name"}]}
    //   api_code   必填，对接中心「外部接口」的 code（cd_interop_api.code；2026-10-09 旧
    //              「API接口管理」的 endpoint 通道已随旧体系下线，存量配置须改配本键）
    //   data_key   可选，取值路径（点号分级，逐级下探；缺省取整个 data）
    //   id_field   可选，取行内哪一列作为 {pk} 传给接口，缺省用本菜单主键列
    //   empty_text 可选，取不到值时的占位文案，缺省 '—'
    //   params     可选，**表单场景的动态参数**：把页面控件的当前值作为接口参数发出，
    //              控件变化即自动重新取数（典型：填表时按「币种」下拉取现时汇率）
    // 三场景行为：
    //   row（列表，row_tpl=ajaxreturn）→ 列占位，浏览器按字段批量取数；
    //   form（表单，form_tpl=ajaxreturn，2026-09-16 起启用）→ 只读信息行，**新增表单无行主键**，
    //        走"单次取数"（可配合 params 动态刷新，典型：按「币种」下拉取现时汇率）；
    //   show（详情，show_tpl=ajaxreturn）→ 同只读展示。
    // 只读展示：无搜索/行内编辑/导出/排序/汇总；列/单元格可点击（cell_click）由使用者自选。
    // **is_field 必须显式 0**（CLI field add 默认 1，不按 type 推导）——虚拟字段无物理列。
    // is_post 决定"要不要出现在新增/编辑表单里"（生成器只渲染 is_post=1 的字段）：
    //   仅列表/详情用 → is_post=0（推荐，页面零开销）；
    //   表单里也要看 → is_post=1（建议同时 --readonly=1 表达"只读"，与 iframe/hidden 等
    //   虚拟表单字段同一口径）。**不会被提交**：POST 白名单要求 is_field=1
    //   （ControllerGenerator::generatePostFieldList），虚拟字段天然被排除。
    // 保存期校验：FieldService（config 必须能被 parseConfig 解析、端点须存在且启用）；
    // 生成期校验：BusinessBaseGenerator::parseAjaxReturnField（另校验 id_field 属物理列）。
    // ============================================================
    39 => [
        'name' => '接口取值',
        'datatype' => '',
        'is_field' => false,
        'value_source' => 'ajaxreturn',
        'lang' => ['support' => false],
        'features' => ['config_json', 'cell_click'],
        'row_tpl' => 'ajaxreturn',
        'form_tpl' => 'ajaxreturn',
        'search_tpl' => null,
        'row_edit_tpl' => null,
        'show_tpl' => 'ajaxreturn',
        'output_process' => null,
        'input_process' => null,
        'sortable' => false,
    ],

    // ============================================================
    // 54 - 图表看板（TYPE_CHARTBOARD，虚拟字段，2026-09-20 图表看板第一批；2026-09-21 改一字段一图）
    //   定位：**一张图一个字段** —— 字段 config_json 只描述这一张图的契约
    //   （action_id/type/span/height/title/link，绑本菜单的 type26 chart_data 动作），
    //   卡片顺序 = cd_field.sortid；整页参数（刷新秒数）住**首页动作的 config.board**。
    //   由 board 骨架经 $v->chartArea() / $v->chartScript() 渲染。
    //   is_field=0（无物理列，不进 Model/Validate/POST 白名单）；不进列表列/搜索/行内编辑；
    //   form_tpl=chartboard 走 field/chartboard.php（提示型占位，表单里不承载任何录入控件）。
    //   校验：app\sys\service\ChartBoardConfig（**保存期 FieldService + 生成期**双层 fail-closed：
    //   动作必须存在、属本菜单、type=26；旧式"一字段多卡 cards 数组"写法被显式拒绝并给迁移提示）。
    //   注意：本字段**要求菜单首页动作 view_template=board** 才有效果（普通列表页不渲染看板）。
    // ============================================================
    54 => [
        'name' => '图表看板',
        'datatype' => '',
        'is_field' => false,
        'value_source' => 'chartboard',
        'lang' => ['support' => false],
        'features' => ['config_json', 'width'],
        'row_tpl' => null,
        'form_tpl' => 'chartboard',
        'search_tpl' => null,
        'row_edit_tpl' => null,
        'show_tpl' => null,
        'output_process' => null,
        'input_process' => null,
        'sortable' => false,
    ],

    // ============================================================
    // 55 - pkid(自增) (TYPE_PKID_AUTO) —— 2026-09-24 主键改造拆出的「int 自增主键」语义
    //   与 22(ulid) 成对：22 = ULID 主键（char(26)，无自增）；55 = int AUTO_INCREMENT 主键。
    //   存在意义：`cd_table.pk_type` 为空/非 ulid 的连接（picpim / sqlite）与仍用自增主键的表，
    //   需要能显式表达"这就是自增主键"（否则只能借 22，而 22 的 datatype 已是 char）。
    //   渲染形态与 22 完全一致：表单 hidden 提交（主键随 add/edit 传递）、详情静态展示；
    //   主键值由数据库 AUTO_INCREMENT 生成，生成期不做任何自动赋值。
    // ============================================================
    55 => [
        'name' => 'pkid(自增)',
        'datatype' => 'int',
        'lang' => ['support' => false],
        'features' => ['readonly', 'export_show', 'cell_click'],
        'row_tpl' => 'text',
        'form_tpl' => 'hidden',
        'search_tpl' => 'input',
        'row_edit_tpl' => null,
        'show_tpl' => 'text',
        'output_process' => null,
        'input_process' => null,
        'sortable' => true,
    ],

    // ============================================================
    // 56 - 扫码输入（2026-10-19 新增）
    //   需求形态：一个输入框 + 旁边一个「扫码」按钮。两种取码方式按**有没有扫码硬件**自动选：
    //     · PDA / 扫码枪（有物理扫码键）：被动探测"快速连续输入 + Enter"后自动隐藏按钮，扫码内容
    //       直接落进输入框；
    //     · 普通电脑/手机（无扫码键）：点按钮开摄像头，用浏览器**原生 BarcodeDetector** 识别
    //       二维码与常见一维码后回填。
    //   为什么不能复用 type1（文本框）：多了**取码链路**（硬件探测 / 摄像头 + 解码 / 回填事件派发），
    //   属于新增的渲染形态 + 新增的取值方式，符合"真正新增的字段类型都带新机制"的判据。
    //   实现：`view/field/scan.php`（admin/layadmin 两段）+ `public/admin/js/gtsys-scan.js`。
    //   type1 的 `params.type`（text/email/url）在这里**不适用**（扫码内容不需要浏览器原生格式校验），
    //   故不声明 params。
    // ============================================================
    56 => [
        'name' => '扫码输入',
        'datatype' => 'varchar',
        'lang' => ['support' => false], // 条码/编号类值不需要多语言
        'features' => ['not_empty', 'unique', 'rule', 'placeholder', 'readonly', 'editable', 'export_show', 'cell_click'],
        'row_tpl' => 'text',
        'form_tpl' => 'scan',
        'search_tpl' => 'input',      // 搜索可手输；扫码只在录入场景有意义
        'row_edit_tpl' => 'input',    // 行内编辑空间小，用普通输入（扫码按钮会挤）
        'show_tpl' => 'text',
        'output_process' => null,
        'input_process' => null,
        'sortable' => true,
    ],

    // ============================================================
    // 57 - 跨表号码搜索（2026-10-20 新增）
    //   需求来源：对标 D:\www\tou_data 的「多号码搜索」（cd_product_number / cd_part_number
    //   两个从表 + 规范化列 `search_number` + 跨表 IN 子查询），补 gtsys 的一个真实缺口 ——
    //   type36「关键字」只能搜**本表物理列**，撑不住"号码存在从表、一个产品多行号码"（一物多码）。
    //
    //   形态：**虚拟搜索字段**（is_field=false，无物理列，不进 Model/Service/Validate/POST），
    //   只在搜索栏渲染一个输入框，其余五场景全 null（与 type36 同族，仅 search_tpl 有效）。
    //
    //   config（JSON，生成期 fail-closed 校验，见 BusinessBaseGenerator::parseNumberSearchConfig）：
    //     {"from":"product_number",     // 从表（必填，物理表必须存在）
    //      "on":"product_id",           // 从表上指向本表的关联列（必填）
    //      "columns":["search_number"], // 参与匹配的列（必填，可多个 => OR）
    //      "match":"exact",             // exact|like|prefix|locate（默认 exact，走索引）
    //      "normalize":"upper_alnum",   // none|trim|upper|alnum|upper_alnum（默认对标 OnlySTR）
    //      "split":" ,\r\n",            // 多号分隔符集合（默认空格/逗号/换行；空串=不拆）
    //      "extra":{}}                  // 附加固定过滤（列名 => 字面量，走绑定）
    //
    //   生成结果形如：主表主键 IN (SELECT on 列 FROM 从表 WHERE columns 匹配 :kw)
    //   —— 参数走绑定；表名/列名经白名单与 information_schema 双校验（规格：跨表标识符一律 fail-closed）。
    //   ⚠ 性能全押在从表 `(columns)` 或 `(on, columns)` 的索引上：生成期查 information_schema.STATISTICS，
    //     缺索引**只警告并打印建议 DDL**（按用户 2026-10-20 拍板，不阻断生成）。
    // ============================================================
    57 => [
        'name' => '跨表号码搜索',
        'datatype' => '',
        'is_field' => false,
        // 虚拟类型的取值来源标记（SysfieldContractTest 要求 is_field=0 必须声明）：
        // 本类型不写库、也不回填，只在搜索时构造 EXISTS 半连接 ⇒ 标为 numbersearch 供后续工具识别；
        // 真正的分流走 search_tpl（见 SearchPlan::NUMBERSEARCH），不依赖本键。
        'value_source' => 'numbersearch',
        'lang' => ['support' => false],
        'features' => ['placeholder'],
        'row_tpl' => null,
        'form_tpl' => null,
        'search_tpl' => 'numbersearch',
        'row_edit_tpl' => null,
        'show_tpl' => null,
        'output_process' => null,
        'input_process' => null,
        'sortable' => false,
    ],
];