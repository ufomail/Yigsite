<?php

namespace base\image;

use data\model\File;
use think\facade\Log;

/**
 * api 通用图片渲染端点（GET /api/pic/show）的渲染服务（2026-10-09）
 *
 * 设计：docs/superpowers/specs/2026-10-09-api-pic-render-design.md
 * 定位：应用无关层（与 ViewerService/Matting/Composer 同层），api 控制器只做薄壳。
 *
 * 三条不可破的口径：
 *   ① **免验**（拍板）——防刷面 = md5 hash 不可枚举 + 抠图缓存先于引擎 + 绝不提供 force；
 *   ② **抠图不重复扣点**——缓存判定（cd_image_asset 组合键）在 Matting::runBytes 内部、引擎调用之前；
 *   ③ **输出是 api 通道信封的显式例外**——本服务返回 status/body/type/etag，由控制器直出二进制。
 */
class PicRenderService
{
    /**
     * 解析 GET 参数（不做 I/O）
     *
     * @param array $get $_GET 形状
     * @return array 成功 ['ok'=>1,'src'=>string,'template'=>string,'matting'=>string,'ctx'=>array]
     *               失败 ['ok'=>0,'status'=>int,'msg'=>string]
     */
    public static function parse(array $get): array
    {
        // 非标量核心参数在读参层直接拒：数组曾被 (string) 强转 → "Array to string conversion" 警告
        // （PHP 8 下被异常桥接成 500）；src 数组语义上等同缺参
        foreach (['src', 'template', 'matting'] as $k) {
            if (array_key_exists($k, $get) && !is_scalar($get[$k])) {
                return ['ok' => 0, 'status' => 400,
                    'msg' => $k === 'src' ? '缺少 src 参数' : $k . ' 参数必须是标量'];
            }
        }
        $src = trim((string) ($get['src'] ?? ''));
        if ($src === '') {
            return ['ok' => 0, 'status' => 400, 'msg' => '缺少 src 参数'];
        }
        $template = trim((string) ($get['template'] ?? ''));
        $matting  = trim((string) ($get['matting'] ?? ''));
        if ($template === '' && $matting === '') {
            return ['ok' => 0, 'status' => 400, 'msg' => 'template 与 matting 至少给一个'];
        }
        // 引擎名白名单形态（1 = EngineFactory 默认引擎；否则须与 php gtsys image engines 的枚举同形）
        if ($matting !== '' && $matting !== '1'
            && preg_match('/^[A-Za-z0-9_]{1,32}$/', $matting) !== 1) {
            return ['ok' => 0, 'status' => 400, 'msg' => 'matting 引擎名非法（枚举见 php gtsys image engines）'];
        }
        // I2：先完成 ctx 组装（tx 与 ctx[k] 同池），再做**统一校验 pass** ——
        //     校验必须在组装全部结束之后，避免"校验后又混入未经校验的值"（tx 曾这样绕过）
        $ctx = [];
        if (array_key_exists('tx', $get) && is_scalar($get['tx'])) {
            $ctx['tx'] = (string) $get['tx'];
        }
        foreach ((array) ($get['ctx'] ?? []) as $k => $v) {
            // 只收标量、键名限定形态：ctx 直通 Composer 的 {{变量}}，不给嵌套结构留入口
            if (is_scalar($v) && preg_match('/^[A-Za-z0-9_]{1,32}$/', (string) $k) === 1) {
                $ctx[(string) $k] = (string) $v;
            }
        }
        $allow = null;   // 懒取白名单：只有真出现 URL 形态的 ctx 值才去读配置
        foreach ($ctx as $k => $val) {
            // 先 trim 再判形态：消费端 Composer::sourceBytes 也是 trim 后 fetch，
            // 两边口径必须逐字一致（前导空白曾逃过锚定正则）
            $val = trim((string) $val);
            // URL 形态的 ctx 值会随 {{k}} 进模板图层被直 fetch（Composer::sourceBytes），
            // 必须与用户输入 src 同口径过取图白名单，否则等于给访客开了 SSRF 入口
            if (preg_match('#^https?://#i', $val) === 1) {
                $host  = strtolower((string) parse_url($val, PHP_URL_HOST));
                $allow = $allow ?? ViewerService::allowedHosts();
                if ($host === '' || !in_array($host, $allow, true)) {
                    return ['ok' => 0, 'status' => 400, 'msg' => sprintf(
                        'ctx[%s] 的 URL 主机不在取图白名单：%s（可用：%s；扩充见 config/image.php 的 src_allow_hosts）',
                        (string) $k,
                        $host === '' ? '(空)' : $host,
                        $allow === [] ? '（清单为空）' : implode('、', $allow)
                    )];
                }
            }
            $ctx[$k] = $val;   // ctx 里存的也是 trim 后的值（与消费端一致）
        }
        return ['ok' => 1, 'src' => $src, 'template' => $template, 'matting' => $matting, 'ctx' => $ctx];
    }

    /**
     * src → 图片字节
     *
     * 双形态（spec §5）：
     *   · 32 位 hex → 当 hash 查 `cd_file`（登记数据可信：filepath 是 OSS 绝对 URL 直接 fetch，
     *     站内路径走 pathFromWebUrl）——**不走**用户 URL 的 host 白名单（白名单防的是用户输入探测内网，
     *     这里的地址来自管理员上传登记，威胁模型不同）；
     *   · 其余 → 交 ViewerService::resolveBytes（data URI / 远端 URL 过 SSRF 白名单 / 站内路径）。
     *
     * @throws PicRenderException 404（hash 查无 / 站内文件缺失）
     * @throws \RuntimeException 地址形态不被允许 / 主机不在白名单 / 内容不是图片（fail-closed）
     */
    public static function srcBytes(string $src): string
    {
        if (preg_match('/^[0-9a-f]{32}$/i', $src) === 1) {
            $row = File::where('hash', strtolower($src))->whereNull('delete_time')->find();
            if (!$row) {
                throw new PicRenderException(404, '源图 hash 不存在：' . $src);
            }
            $fp = (string) $row['filepath'];
            if (preg_match('#^https?://#i', $fp) === 1) {
                $bytes = HttpEngine::fetch($fp);
            } else {
                $bytes = (string) @file_get_contents(LocalEngine::pathFromWebUrl($fp));
                if ($bytes === '') {
                    throw new PicRenderException(404, '源图文件缺失：' . $fp);
                }
            }
        } else {
            $bytes = ViewerService::resolveBytes($src);
        }
        Gd::info($bytes, (int) (config('image.max_pixels') ?: 0));   // fail-closed：不是图片就地拒绝
        return $bytes;
    }

    /**
     * 端点主链：参数 → 源图 → [抠图] → [合成] → 输出决策
     *
     * @return array{status:int,type:string,body:string,etag:string}
     *         200：body=png 字节，type=image/png，etag="<md5>"（供控制器做 304）；
     *         4xx/5xx：body=text/plain 短文案（<img> 上表现为 alt），etag=''。
     *         意外 Throwable 兜底成 500 text/plain：不能让它冒到框架变成 api JSON 信封。
     */
    public static function render(array $get): array
    {
        $p = self::parse($get);
        if ($p['ok'] !== 1) {
            return ['status' => $p['status'], 'type' => 'text/plain', 'body' => $p['msg'], 'etag' => ''];
        }
        // C1：顶层 matting 是付费引擎入口，只认 32 位 hex hash（cd_file 登记源图）；
        //     必须在任何 I/O / 引擎调用之前拒 —— 否则匿名者可用 data URI/任意 URL 白刷付费引擎
        if ($p['matting'] !== '' && preg_match('/^[0-9a-f]{32}$/i', $p['src']) !== 1) {
            return [
                'status' => 400, 'type' => 'text/plain', 'etag' => '',
                'body'   => '免验端点：matting 仅支持 src=32 位 hash 源图（防付费引擎被匿名刷）',
            ];
        }
        try {
            $bytes   = self::srcBytes($p['src']);
            $srcPath = ViewerService::bytesToTemp($bytes);   // Composer 的 {{src}} 要文件路径

            if ($p['matting'] !== '') {
                $opt = [];
                if ($p['matting'] !== '1') {
                    $opt['engine'] = $p['matting'];
                }
                // ⚠️ 绝不传 force：免验端点不能有"重做=重新扣钱"的开关；
                //    缓存判定（cd_image_asset 组合键）在 runBytes 内部、引擎调用之前 → 同图不重复扣点。
                $res     = Matting::runBytes($bytes, $opt);
                // 注意：$res['bytes'] 是**字节数**不是内容 → 抠图结果必须回盘读
                $srcPath = ViewerService::bytesToTemp((string) file_get_contents($res['path']));
            }

            if ($p['template'] !== '') {
                $tpl = TemplateRepo::get($p['template']);   // 不存在 → RuntimeException（下方统一映射）
                // C1：模板里的 matting 图层同样是付费入口 → 非 hash 源在此拦下，不给 Composer 调引擎的机会
                if (preg_match('/^[0-9a-f]{32}$/i', $p['src']) !== 1 && self::hasMattingLayer($tpl)) {
                    return [
                        'status' => 400, 'type' => 'text/plain', 'etag' => '',
                        'body'   => '免验端点：模板含抠图图层，src 仅支持 32 位 hash 源图（防付费引擎被匿名刷）',
                    ];
                }
                $ctx = $p['ctx'];
                $ctx['src'] = $srcPath;
                $out = Composer::compose($tpl, $ctx);
                // I5：单层失败不炸整张图，但跳过必须留痕（排障/告警）；
                //     日志自身出问题也不允许影响出图（展示链路优先）
                if (!empty($out['skipped'])) {
                    try {
                        Log::warning('[pic/show] 模板图层被跳过：code=' . $p['template']
                            . ' skipped=' . json_encode($out['skipped'], JSON_UNESCAPED_UNICODE));
                    } catch (\Throwable $e) {
                        // 吞掉：日志失败不阻断出图
                    }
                }
                $png = $out['png'];
            } else {
                $png = (string) file_get_contents($srcPath);   // 仅 matting：抠图产物直出
            }
        } catch (PicRenderException $e) {
            return ['status' => $e->status, 'type' => 'text/plain', 'body' => $e->getMessage(), 'etag' => ''];
        } catch (\RuntimeException $e) {
            $msg    = $e->getMessage();
            $status = (str_contains($msg, '不存在') || str_contains($msg, '缺失')) ? 404 : 400;
            return ['status' => $status, 'type' => 'text/plain', 'body' => $msg, 'etag' => ''];
        } catch (\Throwable $e) {
            Log::error('[pic/show] 渲染失败：' . $e->getMessage());
            return ['status' => 500, 'type' => 'text/plain', 'body' => '渲染失败', 'etag' => ''];
        }

        return ['status' => 200, 'type' => 'image/png', 'body' => $png, 'etag' => '"' . md5($png) . '"'];
    }

    /**
     * 模板 layout 是否含 `matting` 图层（C1：非 hash 源不允许触发付费抠图引擎）
     *
     * 解析口径与 `Composer::compose` 逐字一致：优先 `layout_arr`（TemplateRepo::get 已解析），
     * 否则现场 `parseLayout($tpl['layout'])`。
     */
    private static function hasMattingLayer(array $tpl): bool
    {
        $layout = $tpl['layout_arr'] ?? TemplateRepo::parseLayout((string) ($tpl['layout'] ?? ''));
        foreach ((array) ($layout['layers'] ?? []) as $layer) {
            if (is_array($layer) && strtolower(trim((string) ($layer['type'] ?? ''))) === 'matting') {
                return true;
            }
        }
        return false;
    }
}
