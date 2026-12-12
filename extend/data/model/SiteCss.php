<?php
namespace data\model;
//@gen:block useblock
use think\Model;
use think\model\concern\SoftDelete;
//@gen:end useblock

/**
 * SiteCss 数据层模型
 * 对应物理表：site_css（主键：id）
 * 自动生成代码，修改请谨慎（重新生成会覆盖）
 */
class SiteCss extends Model
{
    use SoftDelete;

    // 主键字段名
    protected $pk = 'id';
    // 物理表名
    protected $name = 'site_css';
    // 软删除时间字段（SoftDelete trait 使用）
    protected $deleteTime = 'delete_time';


    //@gen:block site    
    /**
    * belongsTo 关联 site  
    * 本表外键 site_id -> 主表主键 id  
    * @return \think\model\relation\BelongsTo
    */
    public function site()
    {
        return $this->belongsTo('\data\model\Site', 'site_id', 'id');
    }
    //@gen:end site

    //@gen:keep customercodehere
    use \data\model\traits\SiteOwned;

    /**
     * 新增前校验：页面标识必须属于该站点，CSS 必须通过基础语法检查
     */
    protected static function onBeforeInsert($model): void
    {
        self::assertSiteCss($model);
    }

    /**
     * 更新前校验：同新增
     */
    protected static function onBeforeUpdate($model): void
    {
        self::assertSiteCss($model);
    }

    /**
     * 页面标识 + CSS 语法的基础守门
     *
     * 只做"能明确判定为坏"的检查：页面 slug 不存在、长度超限、
     * 花括号/引号/注释未闭合、出现明显 HTML/PHP 片段。
     * 不追求完整 CSS 语法解析，避免误伤合法写法。
     */
    private static function assertSiteCss($model): void
    {
        $data = $model->getData();
        if (!is_array($data) || $data === []) {
            $data = $model->toArray();
        }

        $slug     = array_key_exists('page_slug', $data) ? trim((string) $data['page_slug']) : null;
        $blockKey = array_key_exists('block_key', $data) ? trim((string) $data['block_key']) : null;
        $siteId   = (int) ($data['site_id'] ?? 0);

        if ($siteId <= 0 && !empty($model->id)) {
            $siteId = (int) self::where('id', $model->id)->value('site_id');
        }

        // 更新时只改 block_key、未带 page_slug 的情况：回读原行补上下文
        if ($blockKey !== null && $blockKey !== '' && ($slug === null || $slug === '')) {
            if (!empty($model->id)) {
                $row = self::where('id', $model->id)->find();
                if ($row) {
                    $slug = (string) $row->page_slug;
                    if ($siteId <= 0) {
                        $siteId = (int) $row->site_id;
                    }
                }
            }
            if ($slug === null || $slug === '') {
                throw new \RuntimeException('填写区块标识前请先填写页面标识');
            }
        }

        $page = null;
        if ($slug !== null && $slug !== '') {
            if ($siteId <= 0) {
                throw new \RuntimeException('无法确定 CSS 所属站点');
            }
            $page = SitePage::where('site_id', $siteId)
                ->where('slug', $slug)
                ->whereNull('delete_time')
                ->find();
            if (!$page) {
                throw new \RuntimeException(
                    '页面标识不存在：' . $slug . '；请填写该站点页面的 slug，留空=全站'
                );
            }
        }

        if ($blockKey !== null && $blockKey !== '') {
            if (!$page) {
                throw new \RuntimeException('填写区块标识前请先填写页面标识');
            }
            // 2026-12-02：区块与页面已是一对多（放置关系），不能再只按 `site_block.page_id`
            // 判定归属 —— 复用到本页的区块 `page_id` 仍是首次放置的页面，按老口径会误报
            // "区块标识不存在"。这里改为：本页直挂 或 本页有有效放置，二者满足其一即可。
            $block = SiteBlock::where('site_id', $siteId)
                ->where('block_key', $blockKey)
                ->whereNull('delete_time')
                ->find();
            if ($block) {
                $inPage = (int) $block->page_id === (int) $page->id;
                if (!$inPage) {
                    $inPage = (bool) SiteBlockPlacement::where('block_id', (int) $block->id)
                        ->where('page_id', (int) $page->id)
                        ->whereNull('delete_time')
                        ->find();
                }
                if (!$inPage) {
                    $block = null;
                }
            }
            if (!$block) {
                throw new \RuntimeException(
                    '区块标识不存在：' . $blockKey . '；请填写该页面「区块管理」中的节点标识'
                );
            }
        }

        if (array_key_exists('content', $data)) {
            self::assertCssSyntax((string) $data['content']);
        }
    }

    /**
     * CSS 基础语法检查（括号/引号/注释 + 明显危险片段）
     */
    private static function assertCssSyntax(string $css): void
    {
        if ($css === '') {
            return;
        }
        if (strlen($css) > 200000) {
            throw new \RuntimeException('CSS 片段过长（上限 200000 字节）');
        }
        if (preg_match('/<\?php|<script\b|<\/style/i', $css)) {
            throw new \RuntimeException('CSS 中不能包含 PHP/HTML 片段');
        }

        $brace = 0;
        $inComment = false;
        $quote = null;
        $escape = false;
        $len = strlen($css);

        for ($i = 0; $i < $len; $i++) {
            $ch = $css[$i];

            if ($inComment) {
                if ($ch === '*' && ($css[$i + 1] ?? '') === '/') {
                    $inComment = false;
                    $i++;
                }
                continue;
            }

            if ($quote !== null) {
                if ($escape) {
                    $escape = false;
                    continue;
                }
                if ($ch === '\\') {
                    $escape = true;
                    continue;
                }
                if ($ch === $quote) {
                    $quote = null;
                }
                continue;
            }

            if ($ch === '/' && ($css[$i + 1] ?? '') === '*') {
                $inComment = true;
                $i++;
                continue;
            }
            if ($ch === '"' || $ch === "'") {
                $quote = $ch;
                continue;
            }
            if ($ch === '{') {
                $brace++;
            } elseif ($ch === '}') {
                $brace--;
                if ($brace < 0) {
                    throw new \RuntimeException('CSS 花括号未闭合：出现多余的 }');
                }
            }
        }

        if ($inComment) {
            throw new \RuntimeException('CSS 注释未闭合：缺少 */');
        }
        if ($quote !== null) {
            throw new \RuntimeException('CSS 引号未闭合');
        }
        if ($brace !== 0) {
            throw new \RuntimeException('CSS 花括号未闭合：缺少 }');
        }
    }

    //@gen:end customercodehere
}
