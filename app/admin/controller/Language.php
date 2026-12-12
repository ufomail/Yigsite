<?php
namespace app\admin\controller;

use base\FieldLang;
use base\TranslateService;
use think\response\Json;
use think\response\View;

/**
 * 业务字段值多语言翻译弹窗（业务应用蓝图）
 *
 * 用途：`cd_field.is_lang=1` 的字段在列表/表单页出现「多语言」按钮，
 * 点击打开本弹窗逐语言编辑**记录字段值**的翻译（与界面词条 cd_ui_lang 无关）。
 *
 * 数据与保存逻辑全部委托 `base\FieldLang`（引擎落 extend/base/，属交付物）；
 * 本控制器是**薄壳**，不含任何库表名/业务表名硬编码。
 * 克隆到业务应用时仅做命名空间替换（admin → 实际应用名）。
 *
 * 约定：基准语言（config lang.default_lang）的值保存后同时回写业务主表，
 * 使列表排序 / 导出 / 关联下拉在启用多语言后仍有兜底值（详见 base\FieldLang 头注释）。
 *
 * 2026-09-14 多语言落地批次 2 · 蓝图即规范（与 app/sys/controller/Language.php 同源）
 */
class Language extends Admin
{
    /**
     * 翻译弹窗：GET 渲染表单；POST 保存
     *
     * @return View|Json
     */
    public function update(): View|Json
    {
        $fieldId = $this->request->param('fieldset_id', 0);
        $pkValue = (string) $this->request->param('pk_id', '');

        if ($fieldId <= 0) {
            return json(['status' => '01', 'msg' => '参数错误：缺少 fieldset_id']);
        }

        // 保存
        if ($this->request->isPost()) {
            // 视图逐语言提交 name="lang[<language_id>]"，未提交的语言保持原值不动
            $langValues = (array) $this->request->post('lang', []);
            if (!$langValues) {
                return json(['status' => '01', 'msg' => '未提交任何语言内容']);
            }

            $result = FieldLang::save($fieldId, $pkValue, $langValues);

            return json([
                'status' => '00',
                'msg'    => '修改成功',
                // 基准语言文本：父页据此回填表单字段，避免用户看到旧值
                'text'   => $result['text'],
            ]);
        }

        // 渲染
        if ($pkValue === '') {
            return json(['status' => '01', 'msg' => '参数错误：缺少 pk_id']);
        }

        $data = FieldLang::list($fieldId, $pkValue);

        $this->view->assign('fieldset_id', $fieldId);
        $this->view->assign('pk_id', $pkValue);
        $this->view->assign('context', $data['context']);
        $this->view->assign('items', $data['items']);
        // 父页表单中该字段的 input 名（保存成功后由父页回填）
        $this->view->assign('form_input', $data['context']['field']);

        return view('language/update');
    }

    /**
     * 自动翻译（多语言弹窗「自动翻译」按钮；2026-09-14 接入多语言维护）
     *
     * 语义：取**基准语言**（`config('lang.default_lang')`）内容为源文，经有道智云译为各目标语言，
     * **只把译文返回前端回填、不落库** —— 用户在弹窗中确认后再点「确认提交」走 `update()` 保存，
     * 机翻结果永远经过人工过目，不会静默写进业务数据。
     *
     * 译文来源：`base\TranslateService`（与界面词条的 CLI/后台按钮同一个引擎，语言码映射内置）。
     *
     * 注意（权限现状）：本 URL 与 `update` 同属弹窗端点、未登记 `cd_action` 权限节点，
     * 非超管访问会被 Admin 基类的节点校验拦下（与 `update` 现状一致，已在会话档登记为遗留）。
     *
     * @return Json {status:'00', msg, data:{language_id: 译文}}
     */
    public function translate(): Json
    {
        $fieldId = $this->request->param('fieldset_id', 0);
        $pkValue = (string) $this->request->param('pk_id', '');

        if ($fieldId <= 0) {
            return json(['status' => '01', 'msg' => '参数错误：缺少 fieldset_id']);
        }
        if ($pkValue === '') {
            return json(['status' => '01', 'msg' => '参数错误：缺少 pk_id']);
        }
        if (!TranslateService::isEnabled()) {
            return json(['status' => '01', 'msg' => TranslateService::disabledReason()]);
        }

        $data = FieldLang::list($fieldId, $pkValue);

        // 源文＝基准语言值（list() 中 is_base=true 的行，其值已从业务主表回退读取）
        $baseAb   = FieldLang::baseLang();
        $baseText = '';
        foreach ($data['items'] as $item) {
            if (!empty($item['is_base'])) {
                $baseText = trim((string) ($item['value'] ?? ''));
                break;
            }
        }
        if ($baseText === '') {
            return json(['status' => '01', 'msg' => '基准语言内容为空，请先填写再自动翻译']);
        }

        $result  = [];
        $skipped = [];
        foreach ($data['items'] as $item) {
            if (!empty($item['is_base'])) {
                continue;
            }
            $ab = (string) ($item['language_ab'] ?? '');
            if ($ab === '') {
                continue;
            }
            try {
                $text = TranslateService::one($baseText, $baseAb, $ab);
            } catch (\Throwable $e) {
                return json(['status' => '01', 'msg' => '翻译失败：' . $e->getMessage()]);
            }
            // 无译文 / 与原文相同（专有名词等）→ 不回填，保留用户已填内容
            if ($text === '' || $text === $baseText) {
                $skipped[] = (string) ($item['language_name'] ?? $ab);
                continue;
            }
            $result[$item['language_id']] = $text;
        }

        if (!$result) {
            $msg = $skipped
                ? ('接口未返回可用译文（' . implode('、', $skipped) . '）')
                : '没有可翻译的目标语言（请先在「语言字典」启用语言）';
            return json(['status' => '01', 'msg' => $msg]);
        }

        $msg = '已生成 ' . count($result) . ' 种语言译文，请确认后提交';
        if ($skipped) {
            $msg .= '（' . implode('、', $skipped) . ' 未生成）';
        }
        return json(['status' => '00', 'msg' => $msg, 'data' => $result]);
    }
}
