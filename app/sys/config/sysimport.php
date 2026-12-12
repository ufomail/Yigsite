<?php
/**
 * cd_fieldset → cd_field 控件类型智能推断配置（MenuService::quickCreate / supplement 使用）
 *
 * 推断链（命中即停）：
 *   L1 主键   → 22(ulid)
 *   L2 auto_fields  字段英文名精确匹配 → 系统自动字段类型 18~21
 *   L3 外键   source_table_id>0 → 下拉框(5) + cd_field.sql（关联表 id/name）
 *   L4 keyword_map   字段英文名包含/前缀匹配 → 对应类型
 *   L4 keyword_cn    字段中文名/注释包含匹配 → 对应类型
 *   L5 tinyint 形态  → 开关(8) 或 单选框(6)
 *   L6 兜底   systype.php 的 datatype 粗分
 */
return [
    // L2 系统自动字段：field 英文名精确匹配 → type
    'auto_fields' => [
        'create_time' => 18, 'created_at' => 18, 'addtime' => 18,
        'update_time' => 19, 'updated_at' => 19,
        'delete_time' => 20, 'deleted_at' => 20,
        'sort' => 21, 'order' => 21, 'ordernum' => 21, 'px' => 21, 'sortid' => 21,
        'ip' => 23, 'user_ip' => 23,
        'uid' => 24,
        // 自动值族（2026-09-09）：订单号按标准英文名推断；随机数/session 键无固定命名不作猜测
        'order_no' => 32, 'order_sn' => 32, 'orderno' => 32,
    ],
    // L3 外键推断类型（下拉框）
    'foreign_key_type' => 5,
    // 外键下拉框取值/显示列（拼进 cd_field.sql）
    'foreign_value_col' => 'id',
    'foreign_name_col'  => 'name',
    // L4 英文关键词：field 小写包含（prefix=true 时按前缀匹配）
    'keyword_map' => [
        // 上传类：复数词（多图/多文件）必须先于单数词（单图/单文件），否则 t_images/t_files 命中 image/file 误判为单数类型
        ['keys' => ['images'], 'type' => 13],
        ['keys' => ['image', 'pic', 'logo', 'avatar', 'thumb', 'photo', 'cover'], 'type' => 10],
        ['keys' => ['files'], 'type' => 15],
        ['keys' => ['file', 'upload', 'attachment'], 'type' => 14],
        // 选择录入（弹出选择）：含 key 存键(17)，否则存值(16)；popup_key 必须先于 popup，避免 t_popup_key 命中 popup→16
        ['keys' => ['popup_key'], 'type' => 17],
        ['keys' => ['popup'], 'type' => 16],
        ['keys' => ['password', 'pwd'], 'type' => 11],
        ['keys' => ['color', 'colour'], 'type' => 12],
        ['keys' => ['is_'], 'prefix' => true, 'type' => 8],
        ['keys' => ['status', 'state'], 'type' => 8],
        ['keys' => ['gender', 'sex', '_type'], 'type' => 6],
        // 枚举控件标准英文名：select→下拉框(5)、checkbox→多选框(7)、switch→开关(8)、radio→单选框(6)
        ['keys' => ['select', 'dropdown'], 'type' => 5],
        ['keys' => ['checkbox'], 'type' => 7],
        ['keys' => ['switch'], 'type' => 8],
        ['keys' => ['radio'], 'type' => 6],
    ],
    // L4 中文关键词：name / comment 包含匹配
    'keyword_cn' => [
        ['keys' => ['图片', '封面', '头像', '照片'], 'type' => 10],
        ['keys' => ['密码'], 'type' => 11],
        ['keys' => ['颜色'], 'type' => 12],
        ['keys' => ['状态', '是否'], 'type' => 8],
        ['keys' => ['性别', '类型'], 'type' => 6],
        // 枚举控件标准中文名（用精确控件名称，避免宽泛词如"选择"误伤 选择录入(16/17) 等类型）
        ['keys' => ['下拉', '下拉框', '下拉选择'], 'type' => 5],
        ['keys' => ['单选'], 'type' => 6],
        ['keys' => ['多选'], 'type' => 7],
        ['keys' => ['开关'], 'type' => 8],
    ],
    // L5 tinyint：default_value ∈ {0,1} → 开关(8)；其余 tinyint → 单选框(6)
    'tinyint_switch' => true,
    'tinyint_radio'  => true,

    // ============================================================
    // 导入默认配置（MenuService 组装 cd_field 时按类型套用）
    // 依据 docs/cd_field-design.md 第 8 节「字段记录设置判断依据」：
    //   - 主键(22) 是物理列主定义：is_field=1，列表可显示，不录入
    //   - 系统自动字段(18/19/20/23/24) 系统维护：不可录入、只读
    //   - 软删除(20) 列表不显示、不参与搜索
    //   - 名称类(1) 默认可搜索（模糊）；枚举/开关(5/6/7/8) 默认可搜索（精确）
    //   - 其余类型（数值/长文本/日期/上传/占位）不搜索，宁缺勿猜
    // ============================================================
    'default_show' => [
        // 列表不显示的类型（软删除字段由后台维护，无展示价值）
        'list_show_hidden' => [20],
        // 默认可搜索的类型
        'search_show' => [1, 5, 6, 7, 8],
        // 各类型的默认搜索匹配方式：1=精确 2=模糊（名称类模糊、枚举类精确）
        'search_type_map' => [1 => 2, 5 => 1, 6 => 1, 7 => 1, 8 => 1],
        // 不可录入（is_post=0）的类型：系统自动维护字段（18~20/23/24 数据层注入，
        // 32~34 自动值族 2026-09-09 起由控制器 add 生成端注入）
        'is_post_hidden' => [18, 19, 20, 23, 24, 32, 33, 34],
        // 表单只读（readonly=1）的类型：系统自动维护字段
        'readonly_types' => [18, 19, 20, 23, 24, 32, 33, 34],
        // 列表行内编辑默认开启（editable=1）的类型：editable 是行内编辑硬开关，
        // 类型自带 row_edit_tpl 不能绕过它。排序(21) 排序号支持列表直接改，默认开启
        'editable_types' => [21],
        // 开关(8) 的默认静态选项（**每行一对**「名称|值」，换行是全链路唯一分隔符；
        // 单选框/多选框的选项依赖具体业务值域，无法推断，宁缺勿猜）
        'switch_config' => "启用|1\n禁用|0",
    ],
];