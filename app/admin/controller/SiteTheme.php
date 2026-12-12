<?php
/**
 * 主题样式文件编辑 + 版本回滚
 * ============================================================================
 * 只允许编辑 public/static/site/theme/*.css：
 *   · 文件名白名单（防目录穿越）；
 *   · 保存前备份到 runtime/theme-backup/（版本列表可回滚，2026-12-11）；
 *   · 大小上限 200KB；
 *   · 写入不加 BOM，保持 UTF-8。
 * 主题文件是部署资产，本页是给运维做紧急微调的受控入口；
 * 常规单站微调仍建议用「页面编排 → CSS 管理」的 site_css 片段。
 *
 * @author guangtui
 */

namespace app\admin\controller;

use data\service\SiteThemeService;
use think\facade\Log;
use think\facade\View as ViewFacade;
use think\response\Json;
use think\response\View;

class SiteTheme extends Admin
{
    /** 单文件大小上限（字节） */
    private const MAX_BYTES = 200000;

    /**
     * 列表 + 编辑器 + 历史版本
     *
     * @return View
     */
    public function index(): View
    {
        $files = SiteThemeService::files();
        $file  = trim((string) input('get.file', ''));

        if ($file === '' || !in_array($file, $files, true)) {
            $file = $files[0] ?? '';
        }

        $content = '';
        if ($file !== '') {
            $path = SiteThemeService::themeDir() . DIRECTORY_SEPARATOR . $file;
            if (is_file($path)) {
                $content = (string) file_get_contents($path);
            }
        }

        ViewFacade::assign([
            'files'    => $files,
            'current'  => $file,
            'content'  => $content,
            'versions' => $file === '' ? [] : SiteThemeService::versions($file),
        ]);

        return view('index');
    }

    /**
     * 保存主题文件（保存前自动备份）
     *
     * @return Json
     */
    public function save(): Json
    {
        $file    = trim((string) input('post.file', ''));
        $content = (string) input('post.content', '');
        // 必须还原全局输入过滤（2026-12-11 修，实测事故）：
        // `app/Request.php` 的全局 `html_in()` 把 " & < > ' 转成 HTML 实体，
        // 而 CSS 是要**原样写进文件**的 —— 不还原就会把样式表写坏，且**每次保存叠加一层**。
        // 实测（保存「未做任何修改」的 amber.css）：`'amber'` → `&#039;amber&#039;`，文件 1433 → 1399 字节；
        // 危害远不止引号：选择器里的**子组合符 `>`** 会变 `&gt;`（`.a > .b` 整条失效）、
        // `&` 变 `&amp;`、`"` 变 `&quot;`（`content:"\201C"` 一类声明被破坏）。
        // 口径与 `Config::save`（同文件 252~255 行注释）、Action 控制器对 tree_config/config 的处理一致。
        $content = html_out($content);

        if (!SiteThemeService::isSafeFile($file)) {
            return json(['status' => '01', 'msg' => '文件名不合法']);
        }
        if (strlen($content) > self::MAX_BYTES) {
            return json(['status' => '01', 'msg' => 'CSS 文件过大（上限 ' . self::MAX_BYTES . ' 字节）']);
        }

        $path = SiteThemeService::themeDir() . DIRECTORY_SEPARATOR . $file;
        if (!is_file($path)) {
            return json(['status' => '01', 'msg' => '主题文件不存在：' . $file]);
        }

        // 保存前备份：版本列表与回滚都依赖它（服务层统一命名，2026-12-11）
        $backup = SiteThemeService::backup($file);

        if (file_put_contents($path, $content, LOCK_EX) === false) {
            return json(['status' => '01', 'msg' => '写入失败，请检查 public/static/site/theme 目录权限']);
        }

        Log::info('[SiteTheme] 主题文件已保存：' . $file . '（备份：' . (string) $backup . '）');

        return json(['status' => '00', 'msg' => '保存成功，刷新前台即可看到效果']);
    }

    /**
     * 历史版本列表（JSON，供编辑器刷新用）
     *
     * @return Json
     */
    public function versions(): Json
    {
        $file = trim((string) input('get.file', ''));
        if (!SiteThemeService::isSafeFile($file)) {
            return json(['status' => '01', 'msg' => '文件名不合法']);
        }

        return json(['status' => '00', 'data' => SiteThemeService::versions($file)]);
    }

    /**
     * 读取某个备份的内容（预览用；不写盘）
     *
     * @return Json
     */
    public function version(): Json
    {
        $file = trim((string) input('get.file', ''));
        $name = trim((string) input('get.name', ''));
        if (!SiteThemeService::isSafeFile($file)) {
            return json(['status' => '01', 'msg' => '文件名不合法']);
        }
        $parsed = SiteThemeService::parseVersionName($name);
        if ($parsed === null || $parsed['file'] !== $file) {
            return json(['status' => '01', 'msg' => '版本不存在或不属于该文件']);
        }
        $path = SiteThemeService::backupDir() . DIRECTORY_SEPARATOR . $name;
        if (!is_file($path)) {
            return json(['status' => '01', 'msg' => '备份文件已不存在']);
        }
        if ((int) filesize($path) > self::MAX_BYTES) {
            return json(['status' => '01', 'msg' => '备份文件过大，无法预览']);
        }

        return json([
            'status' => '00',
            'data'   => ['name' => $name, 'time' => $parsed['time'], 'content' => (string) file_get_contents($path)],
        ]);
    }

    /**
     * 回滚到某个备份（回滚前会再备份一次当前文件）
     *
     * @return Json
     */
    public function restore(): Json
    {
        $file = trim((string) input('post.file', ''));
        $name = trim((string) input('post.name', ''));

        $res = SiteThemeService::restore($file, $name);
        if (empty($res['ok'])) {
            return json(['status' => '01', 'msg' => (string) ($res['msg'] ?? '回滚失败')]);
        }

        Log::info('[SiteTheme] 主题已回滚：' . $file . ' ← ' . $name . '（回滚前备份：' . (string) $res['backup'] . '）');

        return json([
            'status' => '00',
            'msg'    => (string) $res['msg'] . '；回滚前版本已备份为 ' . (string) $res['backup'],
        ]);
    }
}
