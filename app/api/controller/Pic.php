<?php
namespace app\api\controller;

use base\image\PicRenderService;

/**
 * 通用图片渲染端点（gtsys 版 pic/show，2026-10-09）
 *
 * 对位 qipeima 的 `/api/pic/show`：源图 + 模板动态合成（可先抠图）直出 image/png，
 * 供后台与交付端任意 `<img src>` 引用。设计：docs/superpowers/specs/2026-10-09-api-pic-render-design.md
 *
 * 鉴权：**免验**（不声明 JwtAuth —— api 的 JWT 是控制器级中间件，见 Approval.php 先例）。
 *   防刷面 = src 走 md5 hash 不可枚举 + 抠图缓存先于引擎（同图不重复扣点）+ 无 force 通道。
 *   ⚠️ 若未来要收紧，入口是给本类声明 `protected $middleware = ['JwtAuth']`（或加签名参数），
 *   **不是**在渲染链里加开关。
 *
 * 输出：api 通道 JSON 信封的**显式例外**——直出二进制（错误为 text/plain），
 *   例外登记见 docs/integration-capability-boundary.md §5「响应信封」行。
 */
class Pic extends Common
{
    /**
     * GET /api/pic/show?src=&template=&matting=&tx=&ctx[xxx]=
     *
     * 304 逻辑：If-None-Match 与本次渲染产物 ETag 精确匹配（或含 *）→ 空 body 304，
     * ETag/Cache-Control 照给，让浏览器安心用本地缓存（免验端点的流量闸门）。
     * 注：ETag 比对**在渲染之后**——304 省的是重传，不省重算（compose 毫秒级、抠图命中缓存）。
     */
    public function show()
    {
        $inm = trim((string) $this->request->header('if-none-match', ''));
        $r   = PicRenderService::render($this->request->get());

        if ($r['status'] === 200 && $r['etag'] !== '' && $inm !== '') {
            $tags = array_map('trim', explode(',', $inm));
            if (in_array($r['etag'], $tags, true) || in_array('*', $tags, true)) {
                return response('', 304)->header([
                    'ETag'          => $r['etag'],
                    'Cache-Control' => 'public, max-age=86400',
                ]);
            }
        }

        // I3：只有 200 的产物值得长缓存；4xx/5xx 若也发 86400，浏览器/CDN 会把错误钉住一天
        $headers = ['Cache-Control' => $r['status'] === 200 ? 'public, max-age=86400' : 'no-store'];
        if ($r['etag'] !== '') {
            $headers['ETag'] = $r['etag'];
        }
        $type = $r['type'];
        if ($r['type'] === 'text/plain') {
            $type .= '; charset=utf-8';
        }
        $headers['Content-Type'] = $type;
        return response($r['body'], $r['status'])->header($headers);
    }
}
