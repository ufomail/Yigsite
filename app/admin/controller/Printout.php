<?php

namespace app\admin\controller;

use app\admin\controller\Admin;
use think\facade\Db;
use think\response\Json;
use think\response\View;
use base\PrintService;
use base\ImportService;

/**
 * admin 应用 · 打印模板公共控制器（模板下拉数据源 + 模板管理页）
 *
 * 设计：打印为模板驱动（cd_print_template，菜单级）。type25「打印」按钮 → 前端先查本控制器
 * templates：**无模板 → 直接默认打印**（export_show 列渲染表格，零配置可用）；
 * **有模板 → 弹下拉选模板**（含"管理模板"入口）→ 打印方法（生成器产出）按 template_id 渲染
 * 可打印 HTML 文档，浏览器侧自动唤起打印预览。
 * 模板管理页（manage，?src_menu_id= 定位目标菜单）：列表 + 新建/编辑（名称/纸张/方向/HTML 内容）
 * + 草稿预览（preview）/复制（duplicate）/删除；占位符口径由 PrintService::tokenHelp() 单一提供。
 * 所有数据访问经 base\PrintService（引擎）与数据模型，控制器不直查业务表。
 *
 * 2026-11-22 打印功能优化：
 *   - manage / templates / fields 统一读 **src_menu_id**（生成器按钮与打印面板都传这个键）；
 *   - 主键一律按**字符串**处理（菜单与模板主键均为 ULID，`parseInt`/`<= 0` 会截断成数字前缀，
 *     表现为"打开管理页提示缺少菜单参数""编辑第一条模板"）；
 *   - 新增 fields?scope=all（含非导出字段）、preview（草稿版式）、duplicate（复制模板）。
 */
class Printout extends Admin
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
     * 返回含 content_len（内容长度）便于管理页提示"空模板 = 默认打印样式"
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
                foreach (PrintService::trashTemplates($menuId) as $t) {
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
            $bindings = $this->templateBindings($menuId, 'print_template');
            $out = array_map(function ($t) use ($bindings) {
                $content = (string) ($t['content'] ?? '');
                return [
                    'id'          => (string) $t['id'],
                    'name'        => (string) $t['name'],
                    'status'      => (int) ($t['status'] ?? 1),
                    'paper'       => (string) ($t['paper'] ?? ''),
                    'orientation' => (string) ($t['orientation'] ?? ''),
                    'remark'      => (string) ($t['remark'] ?? ''),
                    'content'     => $content,
                    'content_len' => mb_strlen($content, 'UTF-8'),
                    // 引用该模板的动作显示名（无绑定时为空数组）
                    'bound'       => $bindings[(string) $t['name']] ?? [],
                ];
            }, PrintService::allTemplates($menuId));
            // 本菜单的打印动作清单（管理页「绑定到动作」勾选用；bound = 当前绑定的模板名）
            $actions = [];
            foreach (\data\model\Action::where('menu_id', $menuId)->where('type', 25)->select() as $action) {
                $cfg       = json_decode((string) ($action['config'] ?? ''), true);
                $actions[] = [
                    'id'    => (string) $action['id'],
                    'name'  => (string) (($action['name'] ?? '') !== '' ? $action['name'] : ($action['action_name'] ?? '')),
                    'bound' => is_array($cfg) ? (string) ($cfg['print_template'] ?? '') : '',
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
            PrintService::restoreTemplate($menuId, $id);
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
            PrintService::purgeTemplate($menuId, $id);
            return json(['status' => '00', 'msg' => '已彻底删除']);
        } catch (\Throwable $e) {
            return json(['status' => '01', 'msg' => $e->getMessage()]);
        }
    }

    /**
     * 模板 → 动作绑定（管理页「绑定到动作」保存）
     *
     * POST：menu_id / id（模板）/ action_ids（逗号分隔或数组；空 = 解绑本模板）
     * 写 `cd_action.config.print_template`，只动本菜单 type=25 的动作。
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
            $changed = PrintService::bindToActions($menuId, $templateId, $ids);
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
     * 动作级绑定写在 `cd_action.config` 的键里（type25 = print_template / type28 = lodop_template，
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
     *
     * 默认口径：与默认打印列同源（export_show=1），保持旧调用方不变。
     * `scope=all`：返回**全部登记字段**（含未勾选"导出显示"的字段）并带 export_show 标记，
     * 供模板编辑器分组展示 —— 模板占位符替换只看数据行里的键，非导出字段同样可用。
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
                foreach (PrintService::allFields($menuId) as $f) {
                    $out[] = [
                        'field'       => $f['field'],
                        'name'        => $f['name'],
                        'type'        => $f['type'],
                        'export_show' => $f['export_show'],
                        // 1 = 真正在默认打印列（前端按它分组，别再用 export_show 推断）
                        'in_default'  => $f['in_default'],
                        'token'       => '{{' . $f['field'] . '}}',
                    ];
                }
                return json(['status' => '00', 'data' => $out]);
            }
            $cols = PrintService::defaultColumns($menuId);
            $out = [];
            foreach ($cols as $field => $name) {
                $out[] = ['field' => $field, 'name' => $name, 'token' => '{{' . $field . '}}'];
            }
            return json(['status' => '00', 'data' => $out]);
        } catch (\Throwable $e) {
            return json(['status' => '01', 'msg' => $e->getMessage()]);
        }
    }

    /** 模板占位符说明（单一口径来自 PrintService::tokenHelp，避免文档与实现两处各写一份） */
    public function tokens(): Json
    {
        return json(['status' => '00', 'data' => PrintService::tokenHelp()]);
    }

    /** 模板管理页（iframe 弹窗，?src_menu_id= 定位目标菜单） */
    public function manage(): View
    {
        $menuId = (string) input('get.src_menu_id', '');
        $this->view->assign('printMenuId', $menuId);
        return view('base/printTemplate');
    }

    /**
     * 草稿预览（模板编辑器右侧 iframe）
     * POST：menu_id / content / paper / orientation
     *
     * 返回**可打印 HTML**（不自动唤起打印）。数据优先取本菜单真实首条记录；
     * 表内无记录时按字段造样例（source=sample），前端据此提示"当前为样例数据"。
     */
    public function preview(): Json
    {
        try {
            $menuId = input('post.menu_id');
            if (empty($menuId)) {
                return json(['status' => '01', 'msg' => '缺少菜单参数']);
            }
            $this->assertMenuPrintable($menuId);
            // 模板正文走 request->post 原样读取（不经全局 html_in 过滤的二次转义）
            $content = (string) $this->request->post('content', '', null);
            $out = PrintService::renderDraft(
                $menuId,
                $content,
                (string) input('post.paper', ''),
                (string) input('post.orientation', ''),
                // 预览缩放（0.4~1.5，引擎内 clamp）：超宽模板可拉到 50% 一屏看全
                (float) input('post.zoom', 0.75)
            );
            return json(['status' => '00', 'data' => $out]);
        } catch (\Throwable $e) {
            return json(['status' => '01', 'msg' => $e->getMessage()]);
        }
    }

    /** 保存/新建模板（POST：menu_id/name/content/paper/orientation/remark/status/id 可选） */
    public function save(): Json
    {
        try {
            $menuId = input('post.menu_id');
            if (empty($menuId)) {
                return json(['status' => '01', 'msg' => '缺少菜单参数']);
            }
            $this->assertMenuPrintable($menuId);
            // 内容走 request->post 原样读取（不经全局 html_in 过滤链的二次转义，
            // HTML 模板需保留标签与花括号；模板属管理员录入的受信内容）
            $content = (string) $this->request->post('content', '', null);
            $id = PrintService::saveTemplate(
                $menuId,
                (string) input('post.name', ''),
                $content,
                (string) input('post.paper', ''),
                (string) input('post.orientation', ''),
                (string) input('post.remark', ''),
                (int) input('post.status', 1),
                input('post.id', 0)
            );
            return json(['status' => '00', 'msg' => '保存成功', 'data' => ['id' => $id]]);
        } catch (\Throwable $e) {
            return json(['status' => '01', 'msg' => $e->getMessage()]);
        }
    }

    /**
     * 复制模板（POST：menu_id / id）
     * 同菜单内克隆为「原名（副本）」，方便"单据模板只差抬头/落款"的场景。
     */
    public function duplicate(): Json
    {
        try {
            $menuId = input('post.menu_id');
            $id     = input('post.id');
            if (empty($menuId) || empty($id)) {
                return json(['status' => '01', 'msg' => '缺少菜单或模板参数']);
            }
            $this->assertMenuPrintable($menuId);
            $newId = PrintService::duplicateTemplate($menuId, $id);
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
            // 主键为 ULID（char(26)）：不得用 `<= 0` 判定（字符串比较语义不直观），
            // 统一用 empty()（覆盖 null / '' / 0 / '0'，ULID 一律非空）
            if (empty($id)) {
                return json(['status' => '01', 'msg' => '缺少模板 id']);
            }
            // 归属校验：管理页会带 menu_id，传了就必须属于该菜单 ——
            // 否则拿到别家模板 id 直调接口即可删除（跨菜单数据越权）。不传保持旧调用兼容。
            $menuId = input('post.menu_id');
            if (!empty($menuId)) {
                PrintService::getTemplate($menuId, $id);
            }
            PrintService::deleteTemplate($id);
            return json(['status' => '00', 'msg' => '删除成功']);
        } catch (\Throwable $e) {
            return json(['status' => '01', 'msg' => $e->getMessage()]);
        }
    }
}
