<?php
/**
 * api CSS 设计接口
 * ============================================================================
 * 四层样式体系（与 `docs/site-module-design.md` §4.4 一致）：
 *   1. `public/static/site/css/tokens.css` —— 设计变量与组件语义类（主题只覆盖变量）；
 *   2. `public/static/site/theme/{code}.css` —— 主题包（只覆盖 tokens）；
 *   3. `cd_site_css` —— 站点/页面/区块级自定义片段，按 sortid 拼在主题之后；
 *   4. 区块内联变体 —— 只允许 props 里的语义变体，不写裸颜色。
 *
 * 本控制器覆盖第 1~3 层：
 *   · CSS 片段 CRUD（带 page_slug / block_key 作用域）；
 *   · 编译预览（与前台 `/Css/site` 同口径）；
 *   · 语法校验（不写库）；
 *   · 主题文件白名单读写（保存前备份到 runtime/theme-backup/）；
 *   · 设计变量读取（给 AI 生成配色/间距时用真实 token，不猜）。
 *
 * 路由总览（前缀 /api）：
 *   GET    /sites/{site}/css             片段列表
 *   POST   /sites/{site}/css             新建片段
 *   GET    /sites/{site}/css/compiled    编译结果（?page=about）
 *   GET    /css/{id}                     片段详情
 *   PUT    /css/{id}                     修改片段
 *   DELETE /css/{id}                     软删除片段
 *   POST   /css/validate                 只校验语法
 *   GET    /system/themes                主题包清单
 *   GET    /system/design-tokens         设计变量
 *   GET    /system/theme-files           主题 CSS 文件清单
 *   GET    /system/theme-files/{file}    读取主题文件
 *   PUT    /system/theme-files/{file}    保存主题文件（备份 + 白名单）
 *
 * @author guangtui
 */

namespace app\api\controller;

use app\api\service\SiteApiService;
use data\model\SiteBlock;
use data\model\SiteBlockPlacement;
use data\model\SiteCss;
use data\model\SitePage;
use data\service\SiteCssService;
use think\exception\ValidateException;
use think\facade\Log;

class Css extends Api
{
    /**
     * CSS 片段列表
     *
     * GET /api/sites/{site}/css?page_slug=about&status=1
     *
     * @return \think\response\Json
     */
    public function index()
    {
        return $this->run(function () {
            $site  = $this->siteOrFail($this->str('site'));
            $query = SiteCss::where('site_id', (int) $site->id)->whereNull('delete_time');

            if ($this->str('page_slug') !== '') {
                $query->where('page_slug', $this->str('page_slug'));
            }
            if ($this->str('status') !== '') {
                $query->where('status', $this->int('status'));
            }

            $rows = $query->order('sortid asc, id asc')->select()->toArray();

            return $this->ok(['rows' => $rows, 'total' => count($rows)]);
        });
    }

    /**
     * 新建 CSS 片段
     *
     * POST /api/sites/{site}/css
     * Body: {"title":"首页品牌色","page_slug":"","block_key":"","status":1,"sortid":10,
     *        "content":"--brand: #0f766e;"}
     *
     * 作用域：page_slug 空=全站；非空=仅该页；block_key 非空时再限定到该区块（需同时给 page_slug）。
     *
     * @return \think\response\Json
     */
    public function create()
    {
        return $this->run(function () {
            $site = $this->siteOrFail($this->str('site'));
            $data = $this->buildCssData((int) $site->id, $this->input(), null);

            $id = SiteCssService::add($data);
            SiteApiService::purgeCache((int) $site->id);

            return $this->ok(['css' => SiteCss::find($id)->toArray()], 'CSS 片段已创建');
        });
    }

    /**
     * CSS 片段详情
     *
     * GET /api/css/{id}
     *
     * @return \think\response\Json
     */
    public function read()
    {
        return $this->run(function () {
            $row = SiteCss::where('id', $this->int('id'))->whereNull('delete_time')->find();
            if (!$row) {
                throw new \RuntimeException('CSS 片段不存在或已删除');
            }
            // 站点级授权：CSS 片段没有 site 参数，按行内 site_id 校验
            $this->guardSite((int) $row->site_id);

            return $this->ok(['css' => $row->toArray()]);
        });
    }

    /**
     * 修改 CSS 片段
     *
     * PUT /api/css/{id}
     *
     * @return \think\response\Json
     */
    public function update()
    {
        return $this->run(function () {
            $row = SiteCss::where('id', $this->int('id'))->whereNull('delete_time')->find();
            if (!$row) {
                throw new \RuntimeException('CSS 片段不存在或已删除');
            }
            // 站点级授权：CSS 片段没有 site 参数，按行内 site_id 校验
            $this->guardSite((int) $row->site_id);

            $data = $this->buildCssData((int) $row->site_id, $this->input(), $row);
            $data['id'] = (int) $row->id;
            SiteCssService::update($data);
            SiteApiService::purgeCache((int) $row->site_id);

            return $this->ok(['css' => SiteCss::find((int) $row->id)->toArray()], 'CSS 片段已更新');
        });
    }

    /**
     * 软删除 CSS 片段
     *
     * DELETE /api/css/{id}
     *
     * @return \think\response\Json
     */
    public function delete()
    {
        return $this->run(function () {
            $row = SiteCss::where('id', $this->int('id'))->whereNull('delete_time')->find();
            if (!$row) {
                throw new \RuntimeException('CSS 片段不存在或已删除');
            }
            // 站点级授权：CSS 片段没有 site 参数，按行内 site_id 校验
            $this->guardSite((int) $row->site_id);
            $row->delete();
            SiteApiService::purgeCache((int) $row->site_id);

            return $this->ok(null, 'CSS 片段已删除');
        });
    }

    /**
     * 编译站点 CSS（预览）
     *
     * GET /api/sites/{site}/css/compiled?page=about
     *
     * @return \think\response\Json
     */
    public function compiled()
    {
        return $this->run(function () {
            $site = $this->siteOrFail($this->str('site'));
            $page = $this->str('page');

            if ($page !== '') {
                $exists = SitePage::where('site_id', (int) $site->id)->where('slug', $page)->whereNull('delete_time')->find();
                if (!$exists) {
                    throw new ValidateException('页面不存在：' . $page);
                }
            }

            $result = SiteApiService::compileCss((int) $site->id, $page);
            $cssUrl = (string) (SiteApiService::siteUrls($site)['css'] ?? '/Css/site');
            $sep    = str_contains($cssUrl, '?') ? '&' : '?';
            $result['url'] = $cssUrl . ($page !== '' ? $sep . 'page=' . rawurlencode($page) : '');

            return $this->ok($result);
        });
    }

    /**
     * 只校验 CSS 语法
     *
     * POST /api/css/validate
     * Body: {"content":"..."}
     *
     * @return \think\response\Json
     */
    public function validate()
    {
        return $this->run(function () {
            $css = (string) ($this->input()['content'] ?? '');
            $result = SiteApiService::validateCss($css);

            return $this->ok($result, $result['ok'] ? '语法检查通过' : '语法检查未通过');
        });
    }

    /**
     * 主题包清单
     *
     * GET /api/system/themes
     *
     * @return \think\response\Json
     */
    public function themes()
    {
        return $this->run(function () {
            $rows = [];
            foreach (SiteApiService::themes() as $key => $def) {
                $file = 'theme/' . $key . '.css';
                $rows[] = [
                    'key'      => (string) $key,
                    'skeleton' => (string) ($def['skeleton'] ?? 'default'),
                    'variants' => (array) ($def['variants'] ?? []),
                    'order'    => $def['order'] ?? null,
                    'css_url'  => '/static/site/' . $file,
                    'css_file_exists' => is_file(public_path() . 'static/site/theme/' . $key . '.css'),
                ];
            }

            return $this->ok(['rows' => $rows, 'total' => count($rows)]);
        });
    }

    /**
     * 设计变量（tokens.css）
     *
     * GET /api/system/design-tokens
     *
     * @return \think\response\Json
     */
    public function tokens()
    {
        return $this->run(function () {
            return $this->ok(SiteApiService::designTokens());
        });
    }

    /**
     * 主题 CSS 文件清单
     *
     * GET /api/system/theme-files
     *
     * @return \think\response\Json
     */
    public function themeFiles()
    {
        return $this->run(function () {
            // 主题文件全站共用、不属于任何站点：无法用站点档位表达 → 仅超管
            $this->guardSuper();

            return $this->ok(['rows' => $this->themeFileList()]);
        });
    }

    /**
     * 读取主题 CSS 文件
     *
     * GET /api/system/theme-files/{file}
     *
     * @return \think\response\Json
     */
    public function readThemeFile()
    {
        return $this->run(function () {
            // 主题文件全站共用、不属于任何站点 → 仅超管
            $this->guardSuper();

            $file = $this->themeFileOrFail($this->str('file'));
            $path = $this->themeDir() . DIRECTORY_SEPARATOR . $file;

            return $this->ok([
                'file'    => $file,
                'content' => (string) file_get_contents($path),
                'size'    => (int) filesize($path),
                'mtime'   => date('Y-m-d H:i:s', (int) filemtime($path)),
            ]);
        });
    }

    /**
     * 保存主题 CSS 文件（保存前备份）
     *
     * PUT /api/system/theme-files/{file}
     * Body: {"content":"..."}
     *
     * @return \think\response\Json
     */
    public function saveThemeFile()
    {
        return $this->run(function () {
            // 主题文件全站共用、不属于任何站点 → 仅超管（改动会影响所有站点）
            $this->guardSuper();

            $file = $this->themeFileOrFail($this->str('file'));
            $css  = (string) ($this->input()['content'] ?? '');

            $check = SiteApiService::validateCss($css);
            if (!$check['ok']) {
                throw new ValidateException('CSS 语法检查未通过：' . implode('；', $check['errors']));
            }

            $path = $this->themeDir() . DIRECTORY_SEPARATOR . $file;
            if (!is_file($path)) {
                throw new \RuntimeException('主题文件不存在：' . $file);
            }

            // 备份：文件名带时间戳，避免覆盖唯一一份可回滚副本
            $backupDir = rtrim((string) root_path(), '/\\') . DIRECTORY_SEPARATOR . 'runtime' . DIRECTORY_SEPARATOR . 'theme-backup';
            if (!is_dir($backupDir)) {
                @mkdir($backupDir, 0755, true);
            }
            $backup = $backupDir . DIRECTORY_SEPARATOR . date('Ymd-His') . '-' . $file;
            @copy($path, $backup);

            if (file_put_contents($path, $css, LOCK_EX) === false) {
                throw new \RuntimeException('写入失败，请检查 public/static/site/theme 目录权限');
            }

            Log::info('[api] 主题文件已保存：' . $file . '（备份：' . $backup . '）');

            return $this->ok([
                'file'   => $file,
                'backup' => $backup,
                'size'   => strlen($css),
            ], '主题文件已保存，刷新前台即可看到效果');
        });
    }

    // =====================================================================
    // 内部
    // =====================================================================

    /**
     * 组装 CSS 片段字段
     *
     * @param int          $siteId
     * @param array        $in
     * @param SiteCss|null $existing
     * @return array
     */
    private function buildCssData(int $siteId, array $in, ?SiteCss $existing = null): array
    {
        $title = array_key_exists('title', $in) ? trim((string) $in['title']) : ($existing ? (string) $existing->title : '');
        if ($title === '') {
            throw new ValidateException('样式名称不能为空');
        }
        if (mb_strlen($title) > 100) {
            throw new ValidateException('样式名称最长 100 个字符');
        }

        $content = array_key_exists('content', $in) ? (string) $in['content'] : ($existing ? (string) $existing->content : '');
        if (trim($content) === '') {
            throw new ValidateException('样式代码不能为空');
        }
        $check = SiteApiService::validateCss($content);
        if (!$check['ok']) {
            throw new ValidateException('CSS 语法检查未通过：' . implode('；', $check['errors']));
        }

        $pageSlug = array_key_exists('page_slug', $in)
            ? trim((string) $in['page_slug'])
            : ($existing ? (string) $existing->page_slug : '');
        if ($pageSlug !== '') {
            $pageSlug = SiteApiService::normalizeSlug($pageSlug);
            $page = SitePage::where('site_id', $siteId)->where('slug', $pageSlug)->whereNull('delete_time')->find();
            if (!$page) {
                throw new ValidateException('页面标识不存在：' . $pageSlug . '（留空=全站）');
            }
        }

        $blockKey = array_key_exists('block_key', $in)
            ? trim((string) $in['block_key'])
            : ($existing ? (string) $existing->block_key : '');
        if ($blockKey !== '') {
            if ($pageSlug === '') {
                throw new ValidateException('填写区块标识前请先填写页面标识');
            }
            $page = SitePage::where('site_id', $siteId)->where('slug', $pageSlug)->whereNull('delete_time')->find();
            // 区块可能通过放置关系复用在本页（旧 page_id 未必等于本页），两种都认
            $block = SiteBlock::where('site_id', $siteId)->where('block_key', $blockKey)->whereNull('delete_time')->find();
            $placed = $block
                ? SiteBlockPlacement::where('block_id', (int) $block->id)
                    ->where('page_id', (int) $page->id)
                    ->whereNull('delete_time')
                    ->find()
                : null;
            if (!$block || ((int) $block->page_id !== (int) $page->id && !$placed)) {
                throw new ValidateException('区块标识不存在于该页面：' . $blockKey);
            }
        }

        return [
            'site_id'   => $siteId,
            'title'     => $title,
            'content'   => $content,
            'page_slug' => $pageSlug,
            'block_key' => $blockKey,
            'status'    => array_key_exists('status', $in) ? ((int) $in['status'] ? 1 : 0) : ($existing ? (int) $existing->status : 1),
            'sortid'    => array_key_exists('sortid', $in) ? (int) $in['sortid'] : ($existing ? (int) $existing->sortid : 0),
        ];
    }

    /**
     * 主题目录
     *
     * @return string
     */
    private function themeDir(): string
    {
        return rtrim((string) public_path(), '/\\') . DIRECTORY_SEPARATOR . 'static' . DIRECTORY_SEPARATOR . 'site' . DIRECTORY_SEPARATOR . 'theme';
    }

    /**
     * 主题文件白名单清单
     *
     * @return array
     */
    private function themeFileList(): array
    {
        $files = glob($this->themeDir() . DIRECTORY_SEPARATOR . '*.css') ?: [];
        $out = [];
        foreach ($files as $file) {
            $name = basename($file);
            if (!preg_match('/^[a-z0-9][a-z0-9_-]*\.css$/i', $name)) {
                continue;
            }
            $out[] = [
                'file'  => $name,
                'size'  => (int) filesize($file),
                'mtime' => date('Y-m-d H:i:s', (int) filemtime($file)),
            ];
        }
        usort($out, static fn ($a, $b) => strnatcasecmp($a['file'], $b['file']));

        return $out;
    }

    /**
     * 主题文件名校验（白名单 + 防目录穿越）
     *
     * @param string $file
     * @return string
     * @throws ValidateException
     */
    private function themeFileOrFail(string $file): string
    {
        $file = trim($file);
        if (!preg_match('/^[a-z0-9][a-z0-9_-]*\.css$/i', $file)) {
            throw new ValidateException('文件名不合法（只允许主题目录下的 *.css）');
        }
        if (!is_file($this->themeDir() . DIRECTORY_SEPARATOR . $file)) {
            throw new ValidateException('主题文件不存在：' . $file);
        }

        return $file;
    }
}
