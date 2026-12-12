<?php
/**
 * LODOP 打印控件配置（动作类型 type28 `lodop_print` 专用）
 *
 * 背景：LODOP 是**客户端控件**（打印终端需安装 C-Lodop / LODOP 打印控件），
 * 与 type25（print，浏览器 window.print，零安装）互为补充：
 *   - 需要"指定打印机、免预览直打、精确定位 0.1mm、标签机逐张"时用 type28；
 *   - 只要"能打印就行、跨平台零安装"时用 type25。
 *
 * 配置项：
 *   certno —— LODOP 商业授权号（LODOP 官网申请后填这里）。
 *             **默认留空 = 未授权**：前端不会调用 SET_LICENSES，
 *             未授权时控件可能带水印/功能受限 —— 本项目**不内置任何第三方授权号**。
 *   assets —— 前端资源目录（`gtsys-lodop.js` 与 `lodop/LodopFuncs.js` 所在，相对站点根）。
 *             子目录部署（非站点根）时改成实际前缀，如 '/gtsys/admin/js'。
 *   js     —— 直接指定 LodopFuncs.js 的完整 URL（非空时优先于 assets 拼接）。
 *             控件装在别的域（CLodop 云打印）时可填 http(s) 绝对地址。
 */
return [
    'certno' => '',
    'assets' => '/admin/js',
    'js'     => '',
];
