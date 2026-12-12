<?php

/**
 * 动作类型配置（按应用类型ID分组，类型ID=0为默认值）
 *
 * 结构: app_type_id => [ action_type_id => [ 差异字段 => 值 ] ]
 *   第一层: 应用类型ID（1=admin, 2=api, 3=layadmin, 4=cli）
 *   第二层: 动作类型ID（0=默认值, 其余为具体类型；admin 段含 19 service_form/20 options，
 *   类型编号仅作索引，具体语义见各条目 typename——2026-09-08 移除 17 登录/18 修改密码：
 *   登录/改密为应用级装配物，统一由 template/admin 蓝图克隆 + 运行时实现提供（见
 *   template/admin/controller/Login.php / Base.php，不再占用动作类型））
 *   字段名直接对应 cd_action 表列名
 *   typename 为跨应用统一动作语义标识（admin/api/cli 同类型同名），并直接作为方法模板文件名：
 *     控制器方法模板 = template/gen/{admin|api}/controller/methods/{typename}.php
 *     CLI 命令方法模板 = template/gen/cli/command/methods/{typename}.php
 *     （无同名模板的动作不生成对应方法；view_template 决定动作视图渲染模板，如 list→index、add/edit→form）
 *   类型 19（service_form）为"参数弹窗调服务"：工具栏按钮（不选行）→ 弹窗录入
 *   动作 fields 勾选字段 → 提交后整包参数数组调本菜单 Service 方法
 *   （config.service_method ?? action_name，服务方法需在业务 Service 内 @gen:keep 二开）。
 */
return [

       // ============================================================
       // 1 - admin（后台管理）
       // ============================================================
       1 => [
              0 => ['typename' => '', 'name' => '', 'pagesize' => 20, 'default_orderby' => '', 'tree_config' => '', 'icon' => '', 'toolbar_button' => 0, 'row_button' => 0, 'label_color' => '', 'css_class' => 'btn-default', 'tooltip' => '', 'group_name' => '', 'dialog_width' => '900px', 'dialog_height' => '100%', 'request_method' => 'post', 'row_check' => 0, 'confirm_text' => '', 'batch_limit' => 0, 'success_callback' => '', 'visible_rule' => '', 'input_schema' => '', 'output_schema' => '', 'view_template' => '', 'fields' => ''],

              1  => ['typename' => 'list',         'name' => '数据列表',   'view_template' => 'index'],
              2  => ['typename' => 'add',          'name' => '添加',      'icon' => 'fa-plus',      'toolbar_button' => 1, 'css_class' => 'btn-primary',  'dialog_width' => '900px', 'dialog_height' => '100%', 'view_template' => 'form'],
              3  => ['typename' => 'edit',         'name' => '修改',      'icon' => 'fa-pencil',    'row_check' => 1, 'toolbar_button' => 1, 'row_button' => 1, 'css_class' => 'btn-default', 'dialog_width' => '900px', 'dialog_height' => '100%', 'view_template' => 'form'],
              4  => ['typename' => 'delete',       'name' => '移除',      'icon' => 'fa-trash',     'row_check' => 1, 'confirm_text' => '确定删除吗？', 'row_button' => 1, 'css_class' => 'btn-danger'],
              5  => ['typename' => 'view',         'name' => '查看详情',  'icon' => 'fa-eye',       'row_check' => 1, 'request_method' => 'get', 'row_button' => 1, 'css_class' => 'btn-info',    'dialog_width' => '800px', 'dialog_height' => '80%', 'view_template' => 'view'],
              6  => ['typename' => 'export',       'name' => '导出',      'icon' => 'fa-download',  'row_check' => 4, 'request_method' => 'get', 'toolbar_button' => 1, 'css_class' => 'btn-info'],
              // 6 export：模板驱动导出（2026-09-16）——按钮 URL 附带 menu_id（生成器），前端下拉选模板
              // （cd_export_template 菜单级：列快照+格式 csv/xlsx），薄壳 export() 调 base\ExportService；
              // 无模板回退默认列（export_show=1）csv，与历史产物一致。模板管理页 Export/manage。
              // 7 import：导入入口由运行时公共页面（base/importData.html + startImport.html）承接，
              // 生成侧未提供 importData 骨架，原默认 view_template='importData' 会让 gen view 对每个
              // type=7 动作报"视图渲染失败"——自 2026-09-08 起不设默认模板（_default 空值兜底跳过生成）
              7  => ['typename' => 'import',       'name' => '导入',      'icon' => 'fa-upload',    'toolbar_button' => 1, 'css_class' => 'btn-info',    'dialog_width' => '1000px', 'dialog_height' => '90%'],
              8  => ['typename' => 'batch_update', 'name' => '批量修改',  'icon' => 'fa-edit',      'row_check' => 2, 'toolbar_button' => 1, 'css_class' => 'btn-warning', 'dialog_width' => '900px', 'dialog_height' => '100%', 'view_template' => 'form'],
              9  => ['typename' => 'open',         'name' => '弹窗操作',  'icon' => 'fa-rocket',    'row_check' => 1, 'row_button' => 1, 'css_class' => 'btn-primary'],
              // 9 open：默认 view_template 仍留空（2026-11-12 甄别后回退）——若在 sysaction 里写 confirm，
              // `resolveViewTemplate()` 会对**存量**空模板动作也回退 confirm ⇒ 菜单管理「生成插件包」这类
              // 自定义页面被 gen check 判陈旧、重生成会覆盖。D2 改为只在 ActionService::add 新建动作时补 confirm。
              10 => ['typename' => 'redirect',     'name' => '跳转链接',  'icon' => 'fa-external-link', 'request_method' => 'get', 'toolbar_button' => 1, 'css_class' => 'btn-default'],
              11 => ['typename' => 'update_field', 'name' => '字段操作',  'icon' => 'fa-toggle-on', 'css_class' => 'btn-default'],
              12 => ['typename' => 'soft_delete',  'name' => '软删除',    'icon' => 'fa-trash-o',   'row_check' => 2, 'confirm_text' => '确定删除选中的记录吗？', 'toolbar_button' => 1, 'row_button' => 1, 'css_class' => 'btn-danger'],
              13 => ['typename' => 'recycle',      'name' => '回收站列表', 'icon' => 'fa-recycle',   'toolbar_button' => 1, 'css_class' => 'btn-default', 'dialog_width' => '900px', 'dialog_height' => '100%', 'view_template' => 'index'],
              14 => ['typename' => 'force_delete', 'name' => '彻底删除',  'icon' => 'fa-times',     'row_check' => 2, 'confirm_text' => '确定彻底删除吗？', 'toolbar_button' => 1, 'row_button' => 1, 'css_class' => 'btn-danger'],
              15 => ['typename' => 'restore',      'name' => '还原',      'icon' => 'fa-undo',      'row_check' => 2, 'confirm_text' => '确定还原吗？', 'toolbar_button' => 1, 'row_button' => 1, 'css_class' => 'btn-success'],
              16 => ['typename' => 'call_service', 'name' => '调用服务',  'icon' => 'fa-cogs',      'row_check' => 1, 'confirm_text' => '确定执行吗？', 'row_button' => 1, 'css_class' => 'btn-primary'],
              19 => ['typename' => 'service_form', 'name' => '服务弹窗',  'icon' => 'fa-cog',       'toolbar_button' => 1, 'css_class' => 'btn-primary', 'dialog_width' => '700px', 'dialog_height' => '80%', 'view_template' => 'form'],
              // 20 options：选项数据源——纯数据接口（无视图无按钮），供下拉字段 url config 动态取选项
              // （设计见 docs/superpowers/specs/2026-09-08-url-options-source-design.md）：
              //   source=record → 按动作声明白名单参数相等过滤，模型直查返回 {code:0,data:[{id,name}]}
              //   source=config → 直出 config('sysoptions.*') 选项数组（不查库）
              // 控制器方法模板 = template/gen/admin/controller/methods/options.php
              20 => ['typename' => 'options', 'name' => '选项数据源', 'row_check' => 0, 'toolbar_button' => 0, 'row_button' => 0],
              // 21/22：数值增减 / 箭头排序（2026-09-08 补，对齐旧版 pure ACT_INC/ACT_DEC/ACT_ARROW_SORT）
              //   inc_dec    —— 行按钮：把选中行的 config.field 数值列原子增减 config.step（direction inc|dec，默认 inc/1），
              //                 生成控制器方法调数据服务 updateInc（数据层 service.single.php 同名单方法）
              //   arrow_sort —— 行按钮：上移/下移（config.direction up|down）交换相邻行 sortid，调数据服务 moveSort
              //   配置键 field/step/direction 见 ActionConfig::KNOWN_KEYS；无弹窗无选值，属轻量行内操作
              21 => ['typename' => 'inc_dec',    'name' => '数值增减', 'icon' => 'fa-plus-circle', 'row_button' => 1, 'row_check' => 1, 'css_class' => 'btn-default'],
              22 => ['typename' => 'arrow_sort', 'name' => '箭头排序', 'icon' => 'fa-arrows-v',   'row_button' => 1, 'row_check' => 0, 'css_class' => 'btn-default'],
              // 23 call_http：调用 HTTP 接口（2026-09-16，设计见 specs/2026-09-16-call-http-action-design.md；
              //   2026-10-09 旧「API接口管理」下线：引擎换到**对接中心内核**
              //   `base\interop\Interop::api($code)->call()`，config 键由 endpoint 改 api_code）：
              //   行按钮 → 确认后 POST 行主键 → 运行时经对接中心调外部接口（cd_interop_api.code），
              //   按 HTTP/内核判定成败，output_schema.data_key 可回显远端响应体；config.api_code 引用接口 code
              23 => ['typename' => 'call_http', 'name' => 'HTTP调用', 'icon' => 'fa-globe', 'row_check' => 1, 'confirm_text' => '确定调用吗？', 'row_button' => 1, 'css_class' => 'btn-primary'],
              // 24 call_http_form：HTTP 弹窗（2026-09-16，参照 19 service_form 的弹窗形态 + 23 的调用引擎）：
              //   工具栏按钮（不选行）→ 弹窗录入参数（字段 = 动作勾选的 cd_action.fields，视图按 form 骨架生成）
              //   → 提交后按同一 fields 白名单收集参数，交对接中心内核调 config.api_code 接口。
              //   与 23 的分工：23 是"行按钮确认即调"（参数取自行数据 / input_schema 直读请求）；
              //   24 是"弹窗填参后再调"（参数取自弹窗表单白名单数组 $params，可一次录入多字段）。
              24 => ['typename' => 'call_http_form', 'name' => 'HTTP弹窗', 'icon' => 'fa-globe', 'toolbar_button' => 1, 'css_class' => 'btn-primary', 'dialog_width' => '700px', 'dialog_height' => '80%', 'view_template' => 'form'],
              // 25 print：打印（2026-09-16，参照 6 export 的「模板驱动 + 无模板默认」范式）：
              //   工具栏/行内按钮 → 先查 cd_print_template 启用模板：**无模板直接默认打印**（export_show 列成表），
              //   **有模板弹下拉选模板**（含"管理模板"入口）；服务端产出可打印 HTML 文档，
              //   浏览器窗口自动唤起打印预览（可选打印机/份数/纸张）——不依赖任何客户端控件。
              //   row_check=4 与 export 同义：带 ids 只打选中行，不带打当前查询全部。
              25 => ['typename' => 'print', 'name' => '打印', 'icon' => 'fa-print', 'row_check' => 4, 'request_method' => 'get', 'toolbar_button' => 1, 'row_button' => 1, 'css_class' => 'btn-default'],
              // 26 chart_data：图表数据源（2026-09-20，图表看板第一批）：
              //   纯数据接口——**无按钮、无视图、不选行**，只产一个返回图表数据 JSON 的控制器方法，
              //   形态与 20 options（选项数据源）同族。数据来自 `cd_action.sql_query` 声明的**虚拟表**
              //   （须含聚合/GROUP BY，见 TableService::resolveQuerySql 的聚合支持），
              //   出图格式由动作 config.chart 声明（维度列/指标列/形态/排序/上限/数据范围列），
              //   生成期由 app\sys\service\ChartConfig fail-closed 校验（列必须在虚拟表字段集内）。
              //   运行时 \base\ChartData::build() 把虚拟视图行转成 {categories, series} 契约。
              26 => ['typename' => 'chart_data', 'name' => '图表数据', 'icon' => 'fa-bar-chart', 'toolbar_button' => 0, 'row_button' => 0, 'row_check' => 0],
              // 27 integration_sync：外部系统集成同步（2026-09-20，设计见
              //   specs/2026-09-20-kingdee-xingchen-external-integration-design.md；
              //   2026-09-23 由 mapping 链路迁到方法契约链路）：
              //   行/工具栏按钮 → 确认后 POST 行主键 → 运行时经 extend/base/integration/StagingService
              //   按 cd_sync_object 契约拉取/推送到暂存（config 四键 method/connect/table_name/integration_id
              //   由配方 apply 期从契约行解析写入，故配方里只写可移植的 method 引用）；
              //   方向取 config.integration_direction；触发开关（sync_on_save/on_delete）以契约行为唯一权威；
              //   落暂存不直接写业务表（消费由 base\sync\Executor 异步完成）；
              //   失败恒收口 status01，绝不 500。仅 admin/layadmin（api/cli 段不注册）。
              27 => ['typename' => 'integration_sync', 'name' => '集成同步', 'icon' => 'fa-exchange', 'row_check' => 1, 'confirm_text' => '确定执行集成同步吗？', 'toolbar_button' => 1, 'row_button' => 1, 'css_class' => 'btn-primary'],
              // 28 lodop_print：LODOP 客户端控件打印（2026-09-29，与 25 print 并列的"打印家族"第二引擎）：
              //   工具栏/行内按钮 → 先查 cd_lodop_template 启用模板：**无模板直接默认打印**（export_show 列成表，
              //   与默认导出同源），**有模板弹下拉选模板**（含"管理模板"入口）；
              //   服务端产出 **LODOP 打印页**，由打印终端上的客户端控件（C-Lodop / LODOP）执行
              //   预览 / 直接打印 / 打印维护（模板字段 print_mode），并可指定打印机、份数、纸张、方向与打印样式。
              //   与 25 的分工：25 走浏览器 window.print（跨平台零安装，打印机/纸张在浏览器对话框里选）；
              //   28 走 LODOP 控件（免预览直打、0.1mm 精确定位、标签逐张分页）——**两者模板实体独立**
              //   （cd_print_template / cd_lodop_template），动作类型也各自独立，谁都不影响谁。
              //   row_check=4 与 export/25 同义：带 ids 只打选中行，不带打当前查询全部。仅 admin/layadmin。
              28 => ['typename' => 'lodop_print', 'name' => 'LODOP打印', 'icon' => 'fa-print', 'row_check' => 4, 'request_method' => 'get', 'toolbar_button' => 1, 'row_button' => 1, 'css_class' => 'btn-default'],
// 29 copy_selected：勾选复制（2026-10-20）—— 把勾选行按 config.copy_template 拼成文本写入剪贴板。
//   纯前端能力（不发请求），request_method 仅为占位；row_check=2 ⇒ 必须勾选多行。
29 => ['typename' => 'copy_selected', 'name' => '勾选复制', 'icon' => 'fa-copy', 'row_check' => 2, 'request_method' => 'post', 'toolbar_button' => 1, 'row_button' => 0, 'css_class' => 'btn-default'],
// 30 upload：文件上传（2026-11-14，IDE-20261113-12 首批）——api 段同号同义（api ⊂ admin 的硬契约）。
//   实现收口在 `base\UploadService`；admin 响应 {status:'00',msg,data}，api 走应用信封。
30 => ['typename' => 'upload', 'name' => '上传', 'icon' => 'fa-upload', 'row_check' => 0, 'request_method' => 'post', 'toolbar_button' => 0, 'row_button' => 0, 'css_class' => 'btn-default'],
// 31 webhook：回调接收（2026-11-14，IDE-20261113-12 第二批）——验签→解析→分发到业务处理器；
//   接口型无按钮；api ⊂ admin 同号同义。
31 => ['typename' => 'webhook', 'name' => '回调接收', 'icon' => 'fa-exchange', 'row_check' => 0, 'request_method' => 'post', 'toolbar_button' => 0, 'row_button' => 0, 'css_class' => 'btn-default'],
// 32 qrcode：二维码生成（2026-11-14，IDE-20261113-12 第三批）——服务端出码返回 dataUrl；
//   接口型无按钮；api ⊂ admin 同号同义。
32 => ['typename' => 'qrcode', 'name' => '二维码', 'icon' => 'fa-qrcode', 'row_check' => 0, 'request_method' => 'get', 'toolbar_button' => 0, 'row_button' => 0, 'css_class' => 'btn-default'],
// 33 report：埋点/事件上报（2026-11-14，P2）——解析→白名单→去重→入库；接口型无按钮；api ⊂ admin。
33 => ['typename' => 'report', 'name' => '上报', 'icon' => 'fa-upload', 'row_check' => 0, 'request_method' => 'post', 'toolbar_button' => 0, 'row_button' => 0, 'css_class' => 'btn-default'],
       ],

       // ============================================================
       // 3 - layadmin（layui/layuimini 版后台）
       //     控制器方法与视图语义与 admin 同源，仅视图模板目录不同：
       //     template/gen/layadmin/（2026-09-15 新增，见 spec §四.2）
       // ============================================================
       3 => [
              0 => ['typename' => '', 'name' => '', 'pagesize' => 20, 'default_orderby' => '', 'tree_config' => '', 'icon' => '', 'toolbar_button' => 0, 'row_button' => 0, 'label_color' => '', 'css_class' => 'btn-default', 'tooltip' => '', 'group_name' => '', 'dialog_width' => '900px', 'dialog_height' => '100%', 'request_method' => 'post', 'row_check' => 0, 'confirm_text' => '', 'batch_limit' => 0, 'success_callback' => '', 'visible_rule' => '', 'input_schema' => '', 'output_schema' => '', 'view_template' => '', 'fields' => ''],

              1  => ['typename' => 'list',         'name' => '数据列表',   'view_template' => 'index'],
              2  => ['typename' => 'add',          'name' => '添加',      'icon' => 'fa-plus',      'toolbar_button' => 1, 'css_class' => 'btn-primary',  'dialog_width' => '900px', 'dialog_height' => '100%', 'view_template' => 'form'],
              3  => ['typename' => 'edit',         'name' => '修改',      'icon' => 'fa-pencil',    'row_check' => 1, 'toolbar_button' => 1, 'row_button' => 1, 'css_class' => 'btn-default', 'dialog_width' => '900px', 'dialog_height' => '100%', 'view_template' => 'form'],
              4  => ['typename' => 'delete',       'name' => '移除',      'icon' => 'fa-trash',     'row_check' => 1, 'confirm_text' => '确定删除吗？', 'row_button' => 1, 'css_class' => 'btn-danger'],
              5  => ['typename' => 'view',         'name' => '查看详情',  'icon' => 'fa-eye',       'row_check' => 1, 'request_method' => 'get', 'row_button' => 1, 'css_class' => 'btn-info',    'dialog_width' => '800px', 'dialog_height' => '80%', 'view_template' => 'view'],
              6  => ['typename' => 'export',       'name' => '导出',      'icon' => 'fa-download',  'row_check' => 4, 'request_method' => 'get', 'toolbar_button' => 1, 'css_class' => 'btn-info'],
              // 7 import：导入入口由运行时公共页面（base/importData.html + startImport.html）承接，
              // 生成侧未提供 importData 骨架，原默认 view_template='importData' 会让 gen view 对每个
              // type=7 动作报"视图渲染失败"——自 2026-09-08 起不设默认模板（_default 空值兜底跳过生成）
              7  => ['typename' => 'import',       'name' => '导入',      'icon' => 'fa-upload',    'toolbar_button' => 1, 'css_class' => 'btn-info',    'dialog_width' => '1000px', 'dialog_height' => '90%'],
              8  => ['typename' => 'batch_update', 'name' => '批量修改',  'icon' => 'fa-edit',      'row_check' => 2, 'toolbar_button' => 1, 'css_class' => 'btn-warning', 'dialog_width' => '900px', 'dialog_height' => '100%', 'view_template' => 'form'],
              9  => ['typename' => 'open',         'name' => '弹窗操作',  'icon' => 'fa-rocket',    'row_check' => 1, 'row_button' => 1, 'css_class' => 'btn-primary'],
              10 => ['typename' => 'redirect',     'name' => '跳转链接',  'icon' => 'fa-external-link', 'request_method' => 'get', 'toolbar_button' => 1, 'css_class' => 'btn-default'],
              11 => ['typename' => 'update_field', 'name' => '字段操作',  'icon' => 'fa-toggle-on', 'css_class' => 'btn-default'],
              12 => ['typename' => 'soft_delete',  'name' => '软删除',    'icon' => 'fa-trash-o',   'row_check' => 2, 'confirm_text' => '确定删除选中的记录吗？', 'toolbar_button' => 1, 'row_button' => 1, 'css_class' => 'btn-danger'],
              13 => ['typename' => 'recycle',      'name' => '回收站列表', 'icon' => 'fa-recycle',   'toolbar_button' => 1, 'css_class' => 'btn-default', 'dialog_width' => '900px', 'dialog_height' => '100%', 'view_template' => 'index'],
              14 => ['typename' => 'force_delete', 'name' => '彻底删除',  'icon' => 'fa-times',     'row_check' => 2, 'confirm_text' => '确定彻底删除吗？', 'toolbar_button' => 1, 'row_button' => 1, 'css_class' => 'btn-danger'],
              15 => ['typename' => 'restore',      'name' => '还原',      'icon' => 'fa-undo',      'row_check' => 2, 'confirm_text' => '确定还原吗？', 'toolbar_button' => 1, 'row_button' => 1, 'css_class' => 'btn-success'],
              16 => ['typename' => 'call_service', 'name' => '调用服务',  'icon' => 'fa-cogs',      'row_check' => 1, 'confirm_text' => '确定执行吗？', 'row_button' => 1, 'css_class' => 'btn-primary'],
              19 => ['typename' => 'service_form', 'name' => '服务弹窗',  'icon' => 'fa-cog',       'toolbar_button' => 1, 'css_class' => 'btn-primary', 'dialog_width' => '700px', 'dialog_height' => '80%', 'view_template' => 'form'],
              // 20 options：选项数据源——纯数据接口（无视图无按钮），供下拉字段 url config 动态取选项
              // （设计见 docs/superpowers/specs/2026-09-08-url-options-source-design.md）：
              //   source=record → 按动作声明白名单参数相等过滤，模型直查返回 {code:0,data:[{id,name}]}
              //   source=config → 直出 config('sysoptions.*') 选项数组（不查库）
              // 控制器方法模板 = template/gen/admin/controller/methods/options.php
              20 => ['typename' => 'options', 'name' => '选项数据源', 'row_check' => 0, 'toolbar_button' => 0, 'row_button' => 0],
              // 21/22：数值增减 / 箭头排序（2026-09-08 补，对齐旧版 pure ACT_INC/ACT_DEC/ACT_ARROW_SORT）
              //   inc_dec    —— 行按钮：把选中行的 config.field 数值列原子增减 config.step（direction inc|dec，默认 inc/1），
              //                 生成控制器方法调数据服务 updateInc（数据层 service.single.php 同名单方法）
              //   arrow_sort —— 行按钮：上移/下移（config.direction up|down）交换相邻行 sortid，调数据服务 moveSort
              //   配置键 field/step/direction 见 ActionConfig::KNOWN_KEYS；无弹窗无选值，属轻量行内操作
              21 => ['typename' => 'inc_dec',    'name' => '数值增减', 'icon' => 'fa-plus-circle', 'row_button' => 1, 'row_check' => 1, 'css_class' => 'btn-default'],
              22 => ['typename' => 'arrow_sort', 'name' => '箭头排序', 'icon' => 'fa-arrows-v',   'row_button' => 1, 'row_check' => 0, 'css_class' => 'btn-default'],
              // 23 call_http：调用 HTTP 接口（2026-09-16，设计见 specs/2026-09-16-call-http-action-design.md；
              //   2026-10-09 旧「API接口管理」下线：引擎换到**对接中心内核**
              //   `base\interop\Interop::api($code)->call()`，config 键由 endpoint 改 api_code）：
              //   行按钮 → 确认后 POST 行主键 → 运行时经对接中心调外部接口（cd_interop_api.code），
              //   按 HTTP/内核判定成败，output_schema.data_key 可回显远端响应体；config.api_code 引用接口 code
              23 => [
                     'typename' => 'call_http',
                     'name' => 'HTTP调用',
                     'icon' => 'fa-globe',
                     'row_check' => 1,
                     'confirm_text' => '确定调用吗？',
                     'row_button' => 1,
                     'css_class' => 'btn-primary'
              ],
              // 24 call_http_form：HTTP 弹窗（2026-09-16，参照 19 service_form 的弹窗形态 + 23 的调用引擎）：
              //   工具栏按钮（不选行）→ 弹窗录入参数（字段 = 动作勾选的 cd_action.fields，视图按 form 骨架生成）
              //   → 提交后按同一 fields 白名单收集参数，交对接中心内核调 config.api_code 接口。
              //   与 23 的分工：23 是"行按钮确认即调"（参数取自行数据 / input_schema 直读请求）；
              //   24 是"弹窗填参后再调"（参数取自弹窗表单白名单数组 $params，可一次录入多字段）。
              24 => [
                     'typename' => 'call_http_form',
                     'name' => 'HTTP弹窗',
                     'icon' => 'fa-globe',
                     'toolbar_button' => 1,
                     'css_class' => 'btn-primary',
                     'dialog_width' => '700px',
                     'dialog_height' => '80%',
                     'view_template' => 'form'
              ],
              // 25 print：打印（2026-09-16，参照 6 export 的「模板驱动 + 无模板默认」范式）：
              //   工具栏/行内按钮 → 先查 cd_print_template 启用模板：**无模板直接默认打印**（export_show 列成表），
              //   **有模板弹下拉选模板**（含"管理模板"入口）；服务端产出可打印 HTML 文档，
              //   浏览器窗口自动唤起打印预览（可选打印机/份数/纸张）——不依赖任何客户端控件。
              //   row_check=4 与 export 同义：带 ids 只打选中行，不带打当前查询全部。
              25 => [
                     'typename' => 'print',
                     'name' => '打印',
                     'icon' => 'fa-print',
                     'row_check' => 4,
                     'request_method' => 'get',
                     'toolbar_button' => 1,
                     'row_button' => 1,
                     'css_class' => 'btn-default'
              ],
              // 26 chart_data：图表数据源（2026-09-20，与 admin 段同源；语义见 1 段注释）
              26 => [
                     'typename' => 'chart_data',
                     'name' => '图表数据',
                     'icon' => 'fa-bar-chart',
                     'toolbar_button' => 0,
                     'row_button' => 0,
                     'row_check' => 0
              ],
              // 27 integration_sync：外部系统集成同步（与 admin 段同源；语义见 1 段注释）
              27 => [
                     'typename' => 'integration_sync',
                     'name' => '集成同步',
                     'icon' => 'fa-exchange',
                     'row_check' => 1,
                     'confirm_text' => '确定执行集成同步吗？',
                     'toolbar_button' => 1,
                     'row_button' => 1,
                     'css_class' => 'btn-primary'
              ],
              // 28 lodop_print：LODOP 客户端控件打印（与 admin 段同源；语义见 1 段注释；2026-09-29）
              28 => [
                     'typename' => 'lodop_print',
                     'name' => 'LODOP打印',
                     'icon' => 'fa-print',
                     'row_check' => 4,
                     'request_method' => 'get',
                     'toolbar_button' => 1,
                     'row_button' => 1,
                     'css_class' => 'btn-default'
              ],
              // 29 copy_selected：勾选复制（与 admin 段同源；语义见 1 段注释；2026-10-20）
              29 => [
                     'typename' => 'copy_selected',
                     'name' => '勾选复制',
                     'icon' => 'fa-copy',
                     'row_check' => 2,
                     'request_method' => 'post',
                     'toolbar_button' => 1,
                     'row_button' => 0,
                     'css_class' => 'btn-default'
              ],
               // 30 upload：文件上传（与 admin 段同源；语义见 1 段注释；2026-11-14）
               30 => [
                     'typename' => 'upload',
                     'name' => '上传',
                     'icon' => 'fa-upload',
                     'row_check' => 0,
                     'request_method' => 'post',
                     'toolbar_button' => 0,
                     'row_button' => 0,
                     'css_class' => 'btn-default'
              ],
              // 31 webhook：回调接收（与 admin 段同源；2026-11-14）
              31 => [
                     'typename' => 'webhook',
                     'name' => '回调接收',
                     'icon' => 'fa-exchange',
                     'row_check' => 0,
                     'request_method' => 'post',
                     'toolbar_button' => 0,
                     'row_button' => 0,
                     'css_class' => 'btn-default'
              ],
              // 32 qrcode：二维码（与 admin 段同源；2026-11-14）
              32 => [
                     'typename' => 'qrcode',
                     'name' => '二维码',
                     'icon' => 'fa-qrcode',
                     'row_check' => 0,
                     'request_method' => 'get',
                     'toolbar_button' => 0,
                     'row_button' => 0,
                     'css_class' => 'btn-default'
              ],
              // 33 report：上报（与 admin 段同源；2026-11-14）
              33 => [
                     'typename' => 'report',
                     'name' => '上报',
                     'icon' => 'fa-upload',
                     'row_check' => 0,
                     'request_method' => 'post',
                     'toolbar_button' => 0,
                     'row_button' => 0,
                     'css_class' => 'btn-default'
              ],
       ],
       // ============================================================
       // ============================================================
       // 2 - api（JSON 接口，无视图）
       // ============================================================
       2 => [
              0 => ['typename' => '', 'name' => '', 'pagesize' => 20, 'default_orderby' => '', 'tree_config' => '', 'tooltip' => '', 'request_method' => 'post', 'confirm_text' => '', 'batch_limit' => 0, 'success_callback' => '', 'visible_rule' => '', 'input_schema' => '', 'output_schema' => ''],

              1  => ['typename' => 'list',         'name' => '数据列表'],
              2  => ['typename' => 'add',          'name' => '添加'],
              3  => ['typename' => 'edit',         'name' => '修改',     'row_check' => 1],
              4  => ['typename' => 'delete',       'name' => '移除',     'row_check' => 1],
              5  => ['typename' => 'view',         'name' => '查看详情', 'row_check' => 1, 'request_method' => 'get'],
              6  => ['typename' => 'export',       'name' => '导出',     'row_check' => 4, 'request_method' => 'get'],
              // 2026-10-11 摘除：7 import（TODO 占位空壳）/ 8 batch_update / 10 redirect（二者 api 段零消费方）；
              // 21/22（2026-09-14 按 pure ActionSetService::apiList 对齐补齐，见 action-system-design.md §15.4）：
              //   21 inc_dec      —— 数值增减，对应 pure apiList 的「7 数值加 / 8 数值减」（gtsys 合一：config.direction=inc|dec + step）
              //   22 arrow_sort   —— 箭头排序（上移/下移，config.direction=up|down）；与 21 同属 config 驱动的轻量行内数据操作
              // 登录族（pure apiList 17 账号密码登录 / 18 发送短信验证码 / 19 手机号登录）**不占动作类型**：
              // 由 api 骨架蓝图 Common::loginByPassword / sendSmsCode / loginBySms 在运行时提供（2026-09-08 决策）。
              11 => ['typename' => 'update_field', 'name' => '字段操作'],
              12 => ['typename' => 'soft_delete',  'name' => '软删除',   'row_check' => 2],
              13 => ['typename' => 'recycle',      'name' => '回收站列表'],
              14 => ['typename' => 'force_delete', 'name' => '彻底删除', 'row_check' => 2],
              15 => ['typename' => 'restore',      'name' => '还原',     'row_check' => 2],
              16 => ['typename' => 'call_service', 'name' => '调用服务', 'row_check' => 1],
              // 20/23/26/27（2026-09-26 · api 段扩类型）：四者均属「纯服务端 / 数据接口」型，
              // **不依赖视图与字段 UI** —— 这是它们能进 api 段的判据：
              //   20 options          —— 选项数据源（客户端下拉/选择器可用）；
              //   23 call_http        —— 服务端代理调外部接口（接口 config.api_code → cd_interop_api）；
              //   26 chart_data       —— 图表数据接口（内层 data 与 admin 段同构，供客户端直接消费）；
              //   27 integration_sync —— 外部系统集成同步（拉取/推送落暂存）。
              // ⚠ **响应契约与 admin 段不同**：本段统一走应用信封
              //   `$this->ajaxReturn($this->successCode|errorCode, msg, data)`（码取 config/my.php，默认 200/201），
              //   **不是** admin 的 `{code:0,data}` / `{status:'00'|'01'}`。生成器按 appTypeId 分支落码。
              // **刻意不纳入本段**（沿用"按段能力注册"口径）：9 open / 19 service_form / 24 call_http_form
              //   —— 三者本质是"弹窗 + UI"，api 无视图，其"传参调服务"语义已由 16 call_service 覆盖；
              //   25 print —— 依赖浏览器打印。判据：`php runtime/_r13_decision_probe.php`。
              20 => ['typename' => 'options',     'name' => '选项数据源'],
              21 => ['typename' => 'inc_dec',      'name' => '数值增减', 'row_check' => 1],
              22 => ['typename' => 'arrow_sort',   'name' => '箭头排序', 'row_check' => 0],
              23 => ['typename' => 'call_http',   'name' => 'HTTP调用',   'row_check' => 1],
              26 => ['typename' => 'chart_data',  'name' => '图表数据'],
              27 => ['typename' => 'integration_sync', 'name' => '集成同步', 'row_check' => 1],
              // 30 upload（2026-11-14，IDE-20261113-12 首批）：文件上传接口，**与 admin 段同号同义**
              //   （api 段必须是 admin 的子集：编号体系逐端对齐语义）。
              //   与手写 `api\controller\Base::upload()` 同口径（mime/大小/去重/cd_file 落库），
              //   实现收口在 `base\UploadService`；无视图、无字段 UI。
              //   契约：POST multipart，字段名 file；成功 {status:成功码,data:{url,name,size,ext,reused}}，
              //   失败 {status:失败码,msg}（不 500）。
              30 => ['typename' => 'upload', 'name' => '上传', 'request_method' => 'post'],
              // 31 webhook（2026-11-14）：回调接收，验签/解析/分发收口 `base\WebhookService`；
              //   接口型无按钮；与 admin 段同号同义。
              31 => ['typename' => 'webhook', 'name' => '回调接收', 'request_method' => 'post'],
              // 32 qrcode（2026-11-14）：二维码生成，返回 dataUrl；接口型无按钮；与 admin 段同号同义。
              32 => ['typename' => 'qrcode', 'name' => '二维码', 'request_method' => 'get'],
              // 33 report（2026-11-14）：埋点/事件上报，入库收口 base\ReportService；接口型无按钮。
              33 => ['typename' => 'report', 'name' => '上报', 'request_method' => 'post'],
       ],

       // ============================================================
       // 4 - cli（命令行，无视图）
       // ============================================================
       4 => [
              0 => ['typename' => '', 'name' => ''],

              // typename 为跨应用统一动作语义标识（与 admin/api 同类型同名），且与 cli 方法模板
              // 文件名一致：template/gen/cli/command/methods/{typename}.php（CliCommandGenerator
              // 直接以此为模板路径定位，不再维护本地 type→文件名映射）
              1  => ['typename' => 'list',         'name' => '数据列表'],
              2  => ['typename' => 'add',          'name' => '添加'],
              3  => ['typename' => 'edit',         'name' => '修改'],
              4  => ['typename' => 'delete',       'name' => '移除'],
              5  => ['typename' => 'view',         'name' => '查看详情'],
              12 => ['typename' => 'soft_delete',  'name' => '软删除'],
              13 => ['typename' => 'recycle',      'name' => '回收站列表'],
              14 => ['typename' => 'force_delete', 'name' => '彻底删除'],
              15 => ['typename' => 'restore',      'name' => '还原'],
              16 => ['typename' => 'call_service', 'name' => '调用服务'],
       ],

       // ============================================================
       // 7 - 站点前台（骨架型）：**无动作类型**。
       //     空段表达"本类型没有动作"，同时避免 ActionService/MetaCheck 把未知段当异常。
       // ============================================================
       7 => [],
];
