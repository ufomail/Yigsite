<?php
/**
 * 站点部署策略（2026-12-10）
 * ============================================================================
 * 背景：`php gtsys publish` 只发布 6 张配置表（cd_config / cd_application /
 * cd_data_source / cd_role / cd_language / cd_ui_lang），**不碰 `cd_site*`**。
 * 站点数据的跨环境搬运走 `tools/site-export.php` / `tools/site-import.php`（seed 重放）。
 *
 * 风险：线上已删除的站点，如果本地库还留着、且对应 seed 还能被导入，就会被"复活"。
 * 本清单是**部署意图的唯一声明**：列在这里的 code 表示「不再部署到任何目标环境」。
 *
 * 使用方：
 *   · tools/site-deploy-audit.php  漂移审计（只读）
 *   · tools/site-import.php        导入闸门（默认拒绝，--force 才放行）
 *   · tools/site-export.php        导出过滤（默认跳过，--force 才导出）
 *
 * 维护：站点在线上确认下架后，把 code 加进 exclude_codes；本地库清理完成可保留
 * （保留即"永久墓碑"，防止日后误重放）。
 *
 * @author guangtui
 */

return [
    // 不再部署的站点 code（小写，与 cd_site.code 完全一致）
    'exclude_codes' => [
        'hwarrior',   // 2026-12-05 线上删除
        'kanou',      // 2026-12-05 线上删除
        'zhsteel',    // 2026-12-05 线上删除
        'huigang',    // 2026-12-05 线上删除
        'oryzo',      // 2026-12-08 复刻后按决策删除（仅留决策档，站点不入线上）
        // 以下三个是本机演示/复刻载体：从未上过线，禁止 seed 推到线上
        'apple',      // Apple 复刻（本地验收用）
        'mi',         // 小米官网复刻（本地验收用）
        'gtsites30',  // 30 分钟定制官网落地页（本机演示）
    ],

    // 允许 seed 里出现排除站点、但不允许真正写入的例外（当前无）
    // seed_allow_codes 只影响审计告警级别；导入闸门始终按 exclude_codes 拒绝。
    'seed_allow_codes' => [
        'huigang',   // site-seed-huigang*.php 是历史夹具（PhpArrayWriterTest 用），保留文件但不可导入
        'zhsteel',   // 同上：历史页面 seed，保留作回溯证据
        'gtsites30', // 本机演示页的 seed：可重放到本地，不允许推到线上（guarded by exclude_codes）
        'mi',        // 小米复刻的内页 seed：同上
    ],
];
