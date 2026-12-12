<?php
namespace base\collect\Contract;

/**
 * 采集站点钩子（2026-10-08，Interop P2）
 *
 * ## 为什么要留这层
 *
 * 站点怪癖是**代码级知识**：登录参数要现算签名、列表是 JS 拼出来的、翻页靠游标而非页码……
 * 配置面追不上。故：**能配的配**（`cd_collect_site` + `cd_collect_flow`），配不了的写钩子类。
 *
 * ## 注册与 fail-closed
 *
 * 站点行 `hook_class` 填类名；解析时**类不存在 / 未实现本接口 → 直接抛**，
 * **绝不静默降级为"纯配置化"**（那会让"钩子明明配了却没生效"变成悬案）。
 *
 * ## 纪律
 *
 *   · 失败抛 `InteropException`（调用方转 status=01，绝不 500）；
 *   · **不得引用 `app\*`**（红线 R5），实现类放 `extend/`；
 *   · 钩子里**不要自己发 HTTP**：要额外请求请通过 `$ctx['http']`（保留限速/流水/闸门治理）。
 */
interface SiteHookInterface
{
    /**
     * 登录前：加工登录参数（加签名、时间戳、加密字段）
     *
     * @param array $ctx 上下文：`site` / `flow` / `params`（即将提交的登录参数）/ `http`
     * @return array 覆盖后的上下文（至少把 `params` 原样带回）
     */
    public function beforeLogin(array $ctx): array;

    /**
     * 登录后：校验登录态 / 提取站点特征
     *
     * @param array $ctx 上下文：`site` / `response_body` / `cookies` / `http`
     * @return array 覆盖后的上下文（可加 `ok` => false 表示判定登录失败）
     */
    public function afterLogin(array $ctx): array;

    /**
     * 覆盖默认列表解析（HTML 不是标准表格时）
     *
     * @param array $ctx 上下文：`site` / `flow` / `url` / `page` / `http`
     * @return array<int,array<string,mixed>> 抽好的行；空数组 = 本页无数据
     */
    public function parseList(string $html, array $ctx): array;

    /**
     * 覆盖翻页推导（游标式、JS 拼接 URL 等）
     *
     * @param array $ctx 上下文：`site` / `flow` / `html` / `page` / `rows`
     * @return string|null 下一页 URL；null = 没有下一页
     */
    public function nextPage(array $ctx): ?string;

    /**
     * 覆盖详情页解析
     *
     * @param array $ctx 上下文：`site` / `flow` / `url` / `row`（列表页抽到的行）/ `http`
     * @return array<string,mixed> 补全后的行
     */
    public function parseDetail(string $html, array $ctx): array;
}
