<?php
/**
 * 多租户模式（T1，2026-11-24 产品决策）
 * ============================================================================
 * 产品形态：**一实例多租户**。同一套代码、同一个库，用 `tenant_id` 做行级隔离：
 *   · SaaS 部署：`cd_platform` = 平台（运营方），`cd_tenant` = 租户（客户企业）；
 *   · 企业内部部署：`cd_platform` = 集团，`cd_tenant` = 公司。
 * 两者是同一套表与判定，只是界面术语不同，由 `profile` 决定文案。
 *
 * ## 两个独立开关（不要合并）
 *
 * | 键 | 值 | 作用 |
 * |----|----|------|
 * | `mode` | `single` / `multi` | **运行期强制程度**：single = 不强制租户谓词（存量兼容）；multi = 租户表恒加 `tenant_id` 条件，未绑租户 fail closed |
 * | `profile` | `saas` / `group` | **只影响文案**：平台/租户 或 集团/公司；不改变任何 SQL |
 *
 * ⚠ `mode` 是**部署级**开关，必须全实例一致；不要做成按应用切换（同一库里的多个应用
 * 共享业务表，口径不一致会出现"这个应用隔离、那个应用不隔离"）。
 *
 * ⚠ 从 `single` 切到 `multi` 前必须先完成：业务表 `tenant_id` 覆盖 + 存量回填默认租户 +
 * `cd_table.data_scope_field` 声明；否则开关一开，未迁移的表会被写侧钩子拒绝或读侧漏数据。
 * 判据：`php gtsys tenant doctor`（只读体检，后续批次提供）。
 *
 * @see docs/data-scope-design.md           行级权限与租户写入归属
 * @see docs/platform-table-registry.md     租户域三张平台表
 * @author guangtui
 */

return [
    // 运行期模式：single（单租户，存量默认）/ multi（一实例多租户）
    // 上线切换请在 .env 显式写 TENANT_MODE=multi，不要改本文件的默认值。
    'mode' => env('TENANT_MODE', 'single'),

    // 产品外壳：saas（平台/租户）/ group（集团/公司）
    'profile' => env('TENANT_PROFILE', 'saas'),

    // 单租户模式的兜底租户：留空则取库内第一条启用租户（cd_tenant.status=1, 最早创建）
    // 多租户模式不使用该兜底（未绑租户必须 fail closed）。
    'default_tenant_id' => env('TENANT_DEFAULT_ID', ''),

    // 界面/命令行术语（只影响展示，不参与鉴权）
    'labels' => [
        'saas'  => ['platform' => '平台', 'tenant' => '租户'],
        'group' => ['platform' => '集团', 'tenant' => '公司'],
    ],
];
