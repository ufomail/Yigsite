<?php
/**
 * 前台视图配置（应用级覆盖）
 * ============================================================================
 * 不写 view_path：多应用模式下框架会按 view_dir_name 自动解析到
 *   app/siteweb/view/
 * 显式写 view_path 反而会被 parseTemplate 再拼一次应用名，导致
 *   app/siteweb/siteweb/view/...（2026-11-30 实测）。
 *
 * @author guangtui
 */

return [
    'view_suffix' => 'html',
    'view_depr'   => DIRECTORY_SEPARATOR,
];
