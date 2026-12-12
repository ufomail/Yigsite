<?php
/**
 * 前端渲染器注册表（C 档，2026-11-02）—— 单一事实源
 *
 * ============================================================================
 * ## 它解决什么
 *
 * app_type=5（Schema 驱动）已经把"后端产物"与"前端栈"解耦了：
 *   · 后端只出 **界面 Schema JSON**（`GET /{app}/Schema/page`）；
 *   · 前端工程各自实现渲染（`web/{key}/` → `public/{key}/`）；
 *   · 具体用哪个前端，由**应用实例**的 `cd_application.config.frontend_key` 决定。
 *
 * 但"有哪些前端渲染器、它们各自支持什么"此前是**隐式**的：靠人记得 `web/` 下有哪几个目录、
 * 靠零散文档描述。新增第三个渲染器（Svelte / Angular / 小程序…）时没有任何地方需要登记，
 * 也没有任何守卫会发现"应用指向了一个不存在的渲染器"。
 *
 * 本文件把这件事收成**注册表**：一个 key 一条记录，声明它的工程目录、产物目录、以及
 * **它实现了哪些页面形态/布局**（能力声明）。后端据此做三方对账：
 *
 *   应用的 frontend_key  ←→  本注册表  ←→  web/{key} 与 public/{key} 目录
 *
 * ## 与其它配置的分工（别重复维护）
 *
 * | 配置 | 回答什么问题 |
 * |---|---|
 * | `sysshape.php` | 后端**契约**：view_template → page.shape，以及"该形态是否已有生产实现" |
 * | `sysuischema.php` | 后端**契约**：字段类型 → 前端组件名（端中立） |
 * | **本文件** | **落实方**：每个渲染器 key 支持哪些 shape / layout、源码与产物在哪 |
 *
 * 所以这里**不重复**列 47 个字段类型的组件映射（那是 sysuischema 的事，所有渲染器默认全支持）；
 * 只有当某个渲染器**不支持某形态**时才需要在 `shapes` 里如实少列 —— 少列会被守卫发现
 * （`sysshape.shapes[*].supported=true` 必须至少被一个 production 渲染器覆盖）。
 *
 * ## 新增一个渲染器要做什么（完整步骤见 `docs/frontend-renderer-onboarding.md`）
 *
 * 1. 建 `web/{key}/`（Vite 工程，消费 `GET /{app}/Schema/page` 与 `/Me/menus`）；
 * 2. 在本文件加一条记录（`status` 先写 `experimental`）；
 * 3. 在本机建一个 app_type=5 的应用，`config.frontend_key={key}`，跑 `php gtsys gen frontend {key}`；
 * 4. 通过验收后把 `status` 改成 `production`（此时可参与"契约覆盖"校验）。
 *
 * ## 字段说明
 *
 * · `status`：`production`（生产可用，参与契约覆盖校验）/ `experimental`（在研）/
 *   `reference`（只做契约验证、**不部署**，如 `web/probe` 的纯 TS 渲染器）。
 * · `web_dir` / `public_dir`：相对项目根；`public_dir` 为 `null` 表示不部署产物。
 * · `schema_version`：该渲染器实现所对齐的 Schema 契约版本（当前契约版本见
 *   `UiSchemaBuilder` 输出的 `schema_version`）。
 * · `shapes`：该渲染器实现的页面形态（键必须 ⊆ `sysshape.shapes` 的键；
 *   `status=reference` 可为空 = 未登记能力）。
 * · `layouts`：支持的布局变体（如 `select-aside` 用 `aside`）。
 *
 * @see docs/frontend-renderer-onboarding.md
 * @author guangtui
 */

return [
    'naive' => [
        'label'          => 'Vue 3 + Naive UI',
        'status'         => 'production',
        'web_dir'        => 'web/naive',
        'public_dir'     => 'public/naive',
        'schema_version' => '1.0',
        'shapes'         => [
            'table', 'table-picker', 'card', 'board', 'tabs-list',
            'form', 'readonly', 'single', 'tabs-form', 'master-form', 'master-view',
        ],
        'layouts'        => ['default', 'aside'],
    ],

    'shadcn' => [
        'label'          => 'React 19 + shadcn/ui',
        'status'         => 'production',
        'web_dir'        => 'web/shadcn',
        'public_dir'     => 'public/shadcn',
        'schema_version' => '1.0',
        'shapes'         => [
            'table', 'table-picker', 'card', 'board', 'tabs-list',
            'form', 'readonly', 'single', 'tabs-form', 'master-form', 'master-view',
        ],
        'layouts'        => ['default', 'aside'],
    ],

    // 第 3 个渲染器（2026-11-02 接入演练）：纯 TS + 原生 DOM，无 UI 框架。
    // 实现在 `web/probe/src/`：fixture 模式（无后端验证契约）+ live 模式（取真实 Schema 与列表数据）。
    // 能力只覆盖它真正实现的 3 个形态 —— 其余形态会显式报「本端不支持」（fail-closed，不降级）。
    'probe' => [
        'label'          => '契约探针（纯 TS + 原生 DOM）',
        'status'         => 'experimental',
        'web_dir'        => 'web/probe',
        'public_dir'     => 'public/probe',
        'schema_version' => '1.0',
        'shapes'         => ['table', 'form', 'readonly'],
        'layouts'        => ['default'],
    ],
];
