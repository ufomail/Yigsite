<?php

namespace app\admin\controller;

use app\admin\controller\Admin;
use think\facade\Db;
use think\response\Json;
use think\response\View;
use base\LodopService;
use base\ImportService;

/**
 * admin 应用 · LODOP 打印模板公共控制器（模板下拉数据源 + 模板管理页）
 *
 * 设计：LODOP 打印为模板驱动（cd_lodop_template，菜单级）。type28「LODOP打印」按钮 → 前端先查本控制器
 * templates：**无模板 → 直接默认打印**（export_show 列渲染表格，零配置可用）；
 * **有模板 → 弹下拉选模板**（含"管理模板"入口）→ 动作方法（生成器产出）按 template_id 渲染
 * LODOP 打印页，由打印终端上的客户端控件（C-Lodop）按模板 print_mode 执行预览/直接打印/打印维护。
 * 模板管理页（manage，?src_menu_id= 定位目标菜单）：列表 + 新建/编辑（名称/纸张/方向/打印机/份数/打印方式
 * /打印内容/设置代码/打印样式/备注）+ 草稿版式预览（preview）/复制（duplicate）/删除；
 * 占位符与打印方式口径由 LodopService::tokenHelp()/modeHelp() 单一提供。
 *
 * 2026-11-22 打印功能优化：manage/templates/fields 统一读 **src_menu_id**；
 * 新增 fields?scope=all、preview（草稿版式，不执行 LODOP 指令）、duplicate（复制模板）。
 *
 * 与 Printout（type25 浏览器打印）的关系：**并列的两套模板体系**，互不影响 ——
 * Printout 管 cd_print_template（HTML 模板 → window.print），本控制器管 cd_lodop_template（LODOP 模板）。
 */
class Lodopout extends Admin
{
    /** 校验目标菜单归属与可打印性（须有数据服务，与 ImportService 同源判定） */
    private function assertMenuPrintable($menuId): void
    {
        $menu = \data\model\Menu::where('menu_id', $menuId)
            ->where('delete_time', 'exp', Db::raw('is null'))
            ->find();
        if (!$menu) {
            throw new \InvalidArgumentException('菜单不存在');
        }
        ImportService::targetServiceClass($menuId);
    }

    /**
     * 目标菜单启用模板列表（打印面板下拉 + 管理页共用）
     * 返回各段内容长度（便于管理页提示"空模板 = 默认打印样式"与"设置代码/样式是否已配"）
     */
    public function templates(): Json
    {
        try {
            $menuId = input('get.src_menu_id');
            if (empty($menuId)) {
                return json(['status' => '01', 'msg' => '缺少菜单参数']);
            }
            $this->assertMenuPrintable($menuId);
            // 回收站：管理页「回收站」页签用（软删模板可在这里恢复，不必去 CRUD 回收站）
            if ((string) input('get.scope', '') === 'trash') {
                $trash = [];
                foreach (LodopService::trashTemplates($menuId) as $t) {
                    // delete_time 存的是 int 时间戳，但模型层按 datetime_format 读成字符串；
                    // 两种形态都兼容，否则 (int)'2026-11-24 …' 会被当成年份 2026 → 1970。
                    $raw = $t['delete_time'] ?? null;
                    if (is_numeric($raw)) {
                        $deletedAt = (int) $raw > 0 ? date('Y-m-d H:i', (int) $raw) : '';
                    } else {
                        $deletedAt = (string) $raw;
                    }
                    $trash[] = [
                        'id'         => (string) $t['id'],
                        'name'       => (string) $t['name'],
                        'paper'      => (string) ($t['paper'] ?? ''),
                        'deleted_at' => $deletedAt,
                    ];
                }
                return json(['status' => '00', 'data' => $trash]);
            }
            // 模板 → 绑定动作：动作 config 里按模板名绑定（管理页显示「谁在用」，避免改了模板不知道影响谁）
            $bindings = $this->templateBindings($menuId, 'lodop_template');
            $out = array_map(function ($t) use ($bindings) {
                return [
                    'id'          => (string) $t['id'],
                    'name'        => (string) $t['name'],
                    'status'      => (int) ($t['status'] ?? 1),
                    'paper'       => (string) ($t['paper'] ?? ''),
                    'orientation' => (string) ($t['orientation'] ?? ''),
                    'printer'     => (string) ($t['printer'] ?? ''),
                    'copies'      => (int) ($t['copies'] ?? 1),
                    'print_mode'  => (string) ($t['print_mode'] ?? ''),
                    'remark'      => (string) ($t['remark'] ?? ''),
                    'content'     => (string) ($t['content'] ?? ''),
                    'setup_code'  => (string) ($t['setup_code'] ?? ''),
                    'print_css'   => (string) ($t['print_css'] ?? ''),
                    // 列表页不宜回传大段模板正文，这里只给长度做"是否已配"提示
                    'content_len' => mb_strlen((string) ($t['content'] ?? ''), 'UTF-8'),
                    'setup_len'   => mb_strlen((string) ($t['setup_code'] ?? ''), 'UTF-8'),
                    'css_len'     => mb_strlen((string) ($t['print_css'] ?? ''), 'UTF-8'),
                    // 引用该模板的动作显示名（无绑定时为空数组）
                    'bound'       => $bindings[(string) $t['name']] ?? [],
                ];
            }, LodopService::allTemplates($menuId));
            // 本菜单的 LODOP 动作清单（管理页「绑定到动作」勾选用；bound = 当前绑定的模板名）
            $actions = [];
            foreach (\data\model\Action::where('menu_id', $menuId)->where('type', 28)->select() as $action) {
                $cfg       = json_decode((string) ($action['config'] ?? ''), true);
                $actions[] = [
                    'id'    => (string) $action['id'],
                    'name'  => (string) (($action['name'] ?? '') !== '' ? $action['name'] : ($action['action_name'] ?? '')),
                    'bound' => is_array($cfg) ? (string) ($cfg['lodop_template'] ?? '') : '',
                ];
            }
            return json(['status' => '00', 'data' => $out, 'actions' => $actions]);
        } catch (\Throwable $e) {
            return json(['status' => '01', 'msg' => $e->getMessage()]);
        }
    }

    /**
     * 从回收站恢复模板（管理页「回收站」页签）
     *
     * POST：menu_id / id
     */
    public function restore(): Json
    {
        try {
            $menuId = (string) input('post.menu_id', '');
            if ($menuId === '') {
                throw new \InvalidArgumentException('缺少菜单参数');
            }
            $this->assertMenuPrintable($menuId);
            $id = (string) input('post.id', '');
            if ($id === '') {
                throw new \InvalidArgumentException('缺少模板参数');
            }
            LodopService::restoreTemplate($menuId, $id);
            return json(['status' => '00', 'msg' => '已恢复']);
        } catch (\Throwable $e) {
            return json(['status' => '01', 'msg' => $e->getMessage()]);
        }
    }

    /**
     * 彻底删除回收站模板（物理删除，不可恢复）
     *
     * POST：menu_id / id
     */
    public function purge(): Json
    {
        try {
            $menuId = (string) input('post.menu_id', '');
            if ($menuId === '') {
                throw new \InvalidArgumentException('缺少菜单参数');
            }
            $this->assertMenuPrintable($menuId);
            $id = (string) input('post.id', '');
            if ($id === '') {
                throw new \InvalidArgumentException('缺少模板参数');
            }
            LodopService::purgeTemplate($menuId, $id);
            return json(['status' => '00', 'msg' => '已彻底删除']);
        } catch (\Throwable $e) {
            return json(['status' => '01', 'msg' => $e->getMessage()]);
        }
    }

    /**
     * 模板 → 动作绑定（管理页「绑定到动作」保存）
     *
     * POST：menu_id / id（模板）/ action_ids（逗号分隔或数组；空 = 解绑本模板）
     * 写 `cd_action.config.lodop_template`，只动本菜单 type=28 的动作。
     */
    public function bind(): Json
    {
        try {
            $menuId = (string) input('post.menu_id', '');
            if ($menuId === '') {
                throw new \InvalidArgumentException('缺少菜单参数');
            }
            $this->assertMenuPrintable($menuId);
            $templateId = (string) input('post.id', '');
            if ($templateId === '') {
                throw new \InvalidArgumentException('缺少模板参数');
            }
            $raw = $this->request->post('action_ids', '');
            $ids = is_array($raw)
                ? $raw
                : array_values(array_filter(array_map('trim', explode(',', (string) $raw)), static fn($v) => $v !== ''));
            $changed = LodopService::bindToActions($menuId, $templateId, $ids);
            return json([
                'status' => '00',
                'msg'    => $changed > 0 ? "已更新 {$changed} 个动作的绑定" : '绑定未变化',
                'data'   => ['changed' => $changed],
            ]);
        } catch (\Throwable $e) {
            return json(['status' => '01', 'msg' => $e->getMessage()]);
        }
    }

    /**
     * 模板 → 绑定动作映射（只读）
     *
     * 动作级绑定写在 `cd_action.config` 的键里（type28 = lodop_template / type25 = print_template，
     * 值为模板名）。这里是提示信息，取不到不影响模板列表本身，故整体 try/catch 兜底。
     *
     * @param string $menuId    目标菜单
     * @param string $configKey 动作 config 里的键名
     * @return array<string, string[]> 模板名 => 动作显示名列表
     */
    private function templateBindings(string $menuId, string $configKey): array
    {
        $map = [];
        try {
            $rows = \data\model\Action::where('menu_id', $menuId)->select();
            foreach ($rows as $action) {
                $cfg  = json_decode((string) ($action['config'] ?? ''), true);
                $name = is_array($cfg) ? (string) ($cfg[$configKey] ?? '') : '';
                if ($name === '') {
                    continue;
                }
                $label = (string) (($action['name'] ?? '') !== '' ? $action['name'] : ($action['action_name'] ?? ''));
                $map[$name][] = $label;
            }
        } catch (\Throwable $e) {
            // 绑定关系是提示层信息，失败时静默降级为「—」
        }
        return $map;
    }

    /**
     * 目标菜单可打印字段池（管理页提示可用占位符）
     * 默认口径与默认打印列同源；`scope=all` 返回全部登记字段（含非导出字段）。
     */
    public function fields(): Json
    {
        try {
            $menuId = input('get.src_menu_id');
            if (empty($menuId)) {
                return json(['status' => '01', 'msg' => '缺少菜单参数']);
            }
            $this->assertMenuPrintable($menuId);
            if ((string) input('get.scope', '') === 'all') {
                $out = [];
                foreach (LodopService::allFields($menuId) as $f) {
                    $out[] = [
                        'field'       => $f['field'],
                        'name'        => $f['name'],
                        'type'        => $f['type'],
                        'export_show' => $f['export_show'],
                        // 1 = 真正在默认打印列（前端按它分组）
                        'in_default'  => $f['in_default'],
                        'token'       => '{{' . $f['field'] . '}}',
                    ];
                }
                return json(['status' => '00', 'data' => $out]);
            }
            $cols = LodopService::defaultColumns($menuId);
            $out = [];
            foreach ($cols as $field => $name) {
                $out[] = ['field' => $field, 'name' => $name, 'token' => '{{' . $field . '}}'];
            }
            return json(['status' => '00', 'data' => $out]);
        } catch (\Throwable $e) {
            return json(['status' => '01', 'msg' => $e->getMessage()]);
        }
    }

    /** 模板占位符说明（单一口径来自 LodopService::tokenHelp，避免文档与实现两处各写一份） */
    public function tokens(): Json
    {
        return json(['status' => '00', 'data' => LodopService::tokenHelp()]);
    }

    /** 打印方式说明（预览/直接打印/打印维护，口径来自 LodopService::modeHelp） */
    public function modes(): Json
    {
        return json(['status' => '00', 'data' => LodopService::modeHelp()]);
    }

    /** 模板管理页（iframe 弹窗，?src_menu_id= 定位目标菜单） */
    public function manage(): View
    {
        // 2026-11-24：模板总表的「可视化编辑」行内按钮带 `menu={menu_id}`（行字段占位）。
        // 不能用 src_menu_id：生成器会在跳转地址后追加自己的 `src_menu_id=<模板总表菜单>`，
        // 同名参数后值覆盖前值，会把目标菜单指回模板总表自己。
        $menuId = (string) input('get.menu', '');
        if ($menuId === '') {
            $menuId = (string) input('get.src_menu_id', '');
        }
        $this->view->assign('lodopMenuId', $menuId);
        return view('base/lodopTemplate');
    }

    /**
     * 草稿版式预览（模板编辑器右侧 iframe）
     * POST：menu_id / content / setup_code / print_css
     *
     * 只渲染「打印内容」+「打印样式」；设置代码是 LODOP 指令，管理页不执行控件，
     * 故预览里只提示行数（真正版式请保存后打开打印页核对）。
     */
    public function preview(): Json
    {
        try {
            $menuId = input('post.menu_id');
            if (empty($menuId)) {
                return json(['status' => '01', 'msg' => '缺少菜单参数']);
            }
            $this->assertMenuPrintable($menuId);
            $out = LodopService::renderDraftHtml(
                $menuId,
                (string) $this->request->post('content', '', null),
                (string) $this->request->post('setup_code', '', null),
                (string) $this->request->post('print_css', '', null)
            );
            return json(['status' => '00', 'data' => $out]);
        } catch (\Throwable $e) {
            return json(['status' => '01', 'msg' => $e->getMessage()]);
        }
    }

    /**
     * 保存/新建模板
     * POST：menu_id / name / content / setup_code / print_css / paper / orientation
     *       / printer / copies / print_mode / remark / status / id(可选)
     */
    public function save(): Json
    {
        try {
            $menuId = input('post.menu_id');
            if (empty($menuId)) {
                return json(['status' => '01', 'msg' => '缺少菜单参数']);
            }
            $this->assertMenuPrintable($menuId);
            // 三段模板正文均走 request->post 原样读取（不经全局 html_in 过滤链的二次转义）：
            // HTML 模板要保留标签与花括号、设置代码要保留引号与括号；模板属管理员录入的受信内容
            $data = [
                'content'     => (string) $this->request->post('content', '', null),
                'setup_code'  => (string) $this->request->post('setup_code', '', null),
                'print_css'   => (string) $this->request->post('print_css', '', null),
                'name'        => (string) input('post.name', ''),
                'paper'       => (string) input('post.paper', ''),
                'orientation' => (string) input('post.orientation', ''),
                'printer'     => (string) input('post.printer', ''),
                'copies'      => (int) input('post.copies', 1),
                'print_mode'  => (string) input('post.print_mode', ''),
                'remark'      => (string) input('post.remark', ''),
                'status'      => (int) input('post.status', 1),
                'id'          => input('post.id', 0),
            ];
            $id = LodopService::saveTemplate($menuId, $data);
            return json(['status' => '00', 'msg' => '保存成功', 'data' => ['id' => $id]]);
        } catch (\Throwable $e) {
            return json(['status' => '01', 'msg' => $e->getMessage()]);
        }
    }

    /** 复制模板（POST：menu_id / id），同菜单内克隆为「原名（副本）」 */
    public function duplicate(): Json
    {
        try {
            $menuId = input('post.menu_id');
            $id     = input('post.id');
            if (empty($menuId) || empty($id)) {
                return json(['status' => '01', 'msg' => '缺少菜单或模板参数']);
            }
            $this->assertMenuPrintable($menuId);
            $newId = LodopService::duplicateTemplate($menuId, $id);
            return json(['status' => '00', 'msg' => '已复制', 'data' => ['id' => $newId]]);
        } catch (\Throwable $e) {
            return json(['status' => '01', 'msg' => $e->getMessage()]);
        }
    }

    /** 删除模板（POST：id；可选 menu_id —— 传了则校验归属，2026-11-23） */
    public function delete(): Json
    {
        try {
            $id = input('post.id');
            // 主键为 ULID：`empty()` 判定（与 Printout::delete 同口径）
            if (empty($id)) {
                return json(['status' => '01', 'msg' => '缺少模板 id']);
            }
            // 归属校验：管理页会带 menu_id，传了就必须属于该菜单（防跨菜单删除）
            $menuId = input('post.menu_id');
            if (!empty($menuId)) {
                LodopService::getTemplate($menuId, $id);
            }
            LodopService::deleteTemplate($id);
            return json(['status' => '00', 'msg' => '删除成功']);
        } catch (\Throwable $e) {
            return json(['status' => '01', 'msg' => $e->getMessage()]);
        }
    }
}
