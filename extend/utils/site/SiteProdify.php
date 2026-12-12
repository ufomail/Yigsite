<?php
/**
 * 站点上线路径规范化（2026-12-08 从 tools/site-clone-prodify.php 抽出）
 * ============================================================================
 * ## 为什么抽成类
 *
 * 原来这套「去掉调试前缀 / 调试参数」的规则只活在 `tools/site-clone-prodify.php` 里，
 * 是纯 CLI 闭包 —— 想验证「哪段 JS 会被改坏」只能跑真实站点、肉眼看结果
 * （2026-12-05 明账站就是这么被改坏的：5 处正则/选择器被替换成空串）。
 * 抽成静态方法后可以在单测里直接打，规则本身有了判据。
 *
 * ## 三件事
 *
 *   · {@see rules()}            —— 替换规则（`/siteweb/` → `/`、`?site=code` → 去掉）
 *   · {@see rewrite()}          —— 按规则替换，返回新串与命中次数
 *   · {@see isJsPrefixHelper()} —— 识别"浏览器端去前缀脚本"（**不能按字面替换**）
 *
 * ## 为什么服务器端收口后还要这个工具
 *
 * 应用层（`app/siteweb/middleware/CanonicalPath`）与 nginx 只负责把**访问地址**
 * 301 回根路径；库里内容写死的 `/siteweb/...` 仍是脏链接（页面能开，但源码里
 * 一直是调试前缀，外链与 SEO 都受影响）。存量清理仍然要跑一次数据改写。
 *
 * @author guangtui
 */

namespace utils\site;

class SiteProdify
{
    /**
     * 构造替换规则
     *
     * 顺序有讲究：先处理带 `&` 的，再处理 `?`，否则会留下孤立的 `?` 或 `&`。
     *
     * @param string $base 调试根路径，默认 `/siteweb`
     * @param string $code 站点 code（用于匹配 `?site=<code>`）
     * @return array<int,array{0:string,1:string}> [待替换, 替换为]
     */
    public static function rules(string $base = '/siteweb', string $code = ''): array
    {
        $list = [];

        if ($base !== '') {
            $list[] = [$base . '/', '/'];   // /siteweb/p/about → /p/about
            $list[] = [$base, ''];          // 兜底（如 /siteweb 本身）
        }

        if ($code !== '') {
            $list[] = ['&site=' . $code, ''];
            $list[] = ['?site=' . $code . '&', '?'];
            $list[] = ['?site=' . $code, ''];
        }

        return $list;
    }

    /**
     * 按规则替换一个字符串
     *
     * @param string $value
     * @param array  $rules {@see rules()} 的返回值
     * @return array{0:string,1:int} [新串, 命中次数]
     */
    public static function rewrite(string $value, array $rules): array
    {
        $count = 0;

        foreach ($rules as [$from, $to]) {
            if ($from === '') {
                continue;
            }
            $value = str_replace($from, $to, $value, $n);
            $count += (int) $n;
        }

        return [$value, $count];
    }

    /**
     * 这段 JS 是不是"浏览器端去前缀脚本"（按字面替换会改坏它）
     *
     * 克隆站的 `site_js` 里常有一段在正式域名下把 `/siteweb` 洗掉的脚本，
     * 里面 `/siteweb` 是**正则与选择器的一部分**：
     *
     *   url.replace(/^\/siteweb(?=\/|$)/, "")      → 被替换成 /^/，正则彻底失效
     *   document.querySelectorAll('a[href^="/siteweb"]')  → 变成 a[href^=""]，匹配不到任何节点
     *   location.pathname.indexOf('/siteweb')      → 变成 indexOf('')，恒为 0，逻辑反转
     *
     * 而服务器端收口之后，这类脚本本身已经多余（前缀在服务端就被 301 纠正了），
     * 所以正确处置是**跳过 + 报告**，由运维在后台删掉对应片段。
     *
     * @param string $js JS 源码
     * @return bool
     */
    public static function isJsPrefixHelper(string $js): bool
    {
        if ($js === '' || !str_contains($js, '/siteweb')) {
            return false;
        }

        // \/siteweb（正则转义）｜href^="/siteweb（选择器）
        // ｜indexOf('/siteweb、startsWith('/siteweb（前缀判断）
        return (bool) preg_match(
            '/(\\\\\/siteweb|href\^=["\']?\/siteweb|indexOf\(["\']\/siteweb|startsWith\(["\']\/siteweb)/',
            $js
        );
    }

    /**
     * 清理"浏览器端去前缀脚本"（2026-12-09）
     *
     * 为什么要清而不是留着：这类脚本是**因为平台 nginx 曾经把 `/siteweb` 暴露给浏览器**
     * 才写的（把前缀洗掉、把 `?site=` 去掉、再清地址栏）。服务器端做了 301 收口之后：
     *
     *   · 生产环境：URL 里根本不会再出现前缀 ⇒ 整段是死代码；
     *   · 本地调试：它们本来就带 `if (!isProd) return;` / `if (!isLocalHost)` 守卫 ⇒ 从不执行。
     *
     * 也就是说**删掉它不改变任何环境的行为**，但能把残留的 `/siteweb` 字面量从源码里清掉
     * （否则前台 JS 文件里永远留着这个调试路径）。
     *
     * 四种形态（按真实站点归纳，全部有单测）：
     *   · `marker` —— 脚本里有一节独立的前缀归一（注释里带「归一」字样）⇒ 只剪掉那一节，
     *                 其余功能（页头、动效、灯箱…）原样保留；
     *   · `tail`   —— `if (!isProd) {` 守卫之后全是前缀归一，且**之前**有真实功能
     *                 （如明账给区块补 id 的 DOM 代码）⇒ 从该行剪到文件末尾，保留功能与 IIFE 收尾；
     *   · `stub`   —— 整个片段就只有这一个作用 ⇒ 换成一行说明注释（留痕）；
     *   · `none`   —— 认不出来 ⇒ 原样返回，交由人工处理（**不猜**）。
     *
     * 头部注释里若提到调试前缀也会一并改写（不能整行删：块注释的结束符可能就在那一行）。
     * 返回值里的 `remaining` 是清理后仍存在的 `/siteweb` 次数 —— 生产环境里恒为
     * 「本地调试分支」（如 `location.pathname.indexOf('…') === 0 ? … : ''`），它们不是链接，
     * 报告出来便于人工确认。
     *
     * @param string $js   片段源码
     * @param string $code 站点 code（写进留痕注释，便于溯源）
     * @return array{content:string,changed:bool,mode:string,remaining:int}
     */
    public static function cleanJsHelper(string $js, string $code = ''): array
    {
        $result = self::cutJsHelper($js, $code);

        if ($result['changed']) {
            $result['content'] = self::rewriteHelperComment($result['content'], $code);
        }

        $result['remaining'] = substr_count($result['content'], '/siteweb');

        return $result;
    }

    /**
     * 按形态剪掉"浏览器端去前缀"那一段（不改注释，见 {@see cleanJsHelper()}）
     *
     * @param string $js
     * @param string $code
     * @return array{content:string,changed:bool,mode:string}
     */
    private static function cutJsHelper(string $js, string $code): array
    {
        if (!self::isJsPrefixHelper($js)) {
            return ['content' => $js, 'changed' => false, 'mode' => 'none'];
        }

        // —— 形态一：独立一节（注释首行带「归一」，到下一个注释块为止）——
        // 例：brilliance 的 `/* —— 0. 线上根路径归一 ——` … `/* —— 1. 页头 —— */`
        if (preg_match('/\n\s*\/\*[^\n]*归一[^\n]*\n/u', $js, $m, PREG_OFFSET_CAPTURE)) {
            $start = $m[0][1];
            $rest  = substr($js, $start + strlen($m[0][0]));

            if (preg_match('/\n\s*\/\*[^\n]*\n/u', $rest, $m2, PREG_OFFSET_CAPTURE)) {
                return [
                    'content' => substr($js, 0, $start) . substr($rest, $m2[0][1]),
                    'changed' => true,
                    'mode'    => 'marker',
                ];
            }
        }

        // —— 形态二 / 三：从 `if (!isProd) {` 起 ——
        if (preg_match('/\n\s*if\s*\(\s*!isProd\s*\)\s*\{\s*\n/u', $js, $m, PREG_OFFSET_CAPTURE)) {
            $head = substr($js, 0, $m[0][1]);

            // 守卫之前有没有真实功能？有 ⇒ 只剪尾部；没有 ⇒ 整个片段就是个去前缀壳子 ⇒ 留痕注释
            $hasWork = (bool) preg_match('/(document\.|window\.|querySelector|addEventListener|classList)/', $head);

            if ($hasWork) {
                // `var isProd = ...;` 只服务于被剪掉的守卫 ⇒ 一并去掉（用出现次数收紧：别处还用到就留着）
                if (substr_count($head, 'isProd') === 1) {
                    $head = (string) preg_replace('/\n\s*var\s+isProd\s*=[^\n;]*;\n/', "\n", $head);
                }

                $close = '';
                if (preg_match('/\}\)\(\);\s*$/u', $js, $m2)) {
                    $close = "\n" . trim($m2[0]) . "\n";
                }

                return [
                    'content' => rtrim($head) . $close,
                    'changed' => true,
                    'mode'    => 'tail',
                ];
            }

            return [
                'content' => self::helperStub($code),
                'changed' => true,
                'mode'    => 'stub',
            ];
        }

        // —— 认不出来的形态：不猜，交人工 ——
        return ['content' => $js, 'changed' => false, 'mode' => 'none'];
    }

    /** 留痕注释（**故意不写 `/siteweb` 字面量**，否则清理就没意义了） */
    private static function helperStub(string $code): string
    {
        return '/* ' . ($code !== '' ? $code . '：' : '')
            . "原「浏览器端去调试前缀」脚本已于 2026-12-09 移除 ——\n"
            . "   服务器端已对该前缀做 301 收口，脚本已无作用。\n"
            . "   见 docs/site-prod-path-canonicalization.md */\n";
    }

    /**
     * 改写提到调试前缀的头部注释
     *
     * 只动**最前面的那个块注释**：脚本正文的注释（如「本地保留前缀调试」）留着不影响运行，
     * 而这里的头部注释是整段说明，改写掉才能把字面量清干净。
     * 不能按行删：块注释的结束符可能正好在被删的那一行，删了就语法错。
     */
    private static function rewriteHelperComment(string $js, string $code): string
    {
        if (!preg_match('/^(\s*\/\*.*?\*\/)/s', $js, $m)) {
            return $js;
        }

        if (!str_contains($m[1], '/siteweb')) {
            return $js;
        }

        return '/* ' . ($code !== '' ? $code . '：' : '') . '本站点脚本。'
            . '2026-12-09 起服务器端对调试前缀做 301 收口，脚本内原有的「浏览器端去前缀」逻辑已移除。 */'
            . substr($js, strlen($m[1]));
    }
}
