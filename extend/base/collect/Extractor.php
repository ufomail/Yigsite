<?php
namespace base\collect;

use base\interop\Exception\InteropException;
use base\interop\Mapping\DataMapper;
use Symfony\Component\CssSelector\CssSelectorConverter;

/**
 * 抽取器（2026-10-08，Interop P2）—— 四种来源：`xpath` / `css` / `regex` / `json`
 *
 * ## 为什么四种都要
 *
 * | 来源 | 典型场景 | 依赖 |
 * |------|----------|------|
 * | `xpath` | 标准 HTML 表格/列表；**表达力最强**（按位置、属性、文本筛选） | 内置 `DOMDocument` |
 * | `css` | 配置者熟悉前端选择器；写法短 | `symfony/css-selector`（**转成 XPath 后同路执行**，所以两条路能力一致） |
 * | `regex` | 规则藏在 `<script>` 里的值；非 HTML 文本 | 内置 |
 * | `json` | 站点其实是前后端分离的 JSON 接口（此时"采集"就是调接口） | 复用内核 `DataMapper::pick` |
 *
 * ## 规则形态
 *
 * **多行（列表页）**：
 * ```jsonc
 * {"row": "//table[@id='list']//tr[position()>1]",     // 行容器（css 亦可：table#list tr）
 *  "from": "xpath",
 *  "fields": [
 *    {"field": "order_no", "expr": "./td[1]", "type": "string"},
 *    {"field": "amount",   "expr": "./td[3]", "type": "float"},
 *    {"field": "detail_url","expr": "./td[1]/a", "attr": "href"}
 *  ]}
 * ```
 *
 * **单行（详情页）**：给字段数组即可（无 `row` 键），字段表达式相对整个文档。
 *
 * ## 纪律
 *
 *   · 表达式写错 → 该字段为 `null`（**不静默填空串**：空串与"真没这个值"必须可区分）；
 *   · `from` 取值越界 / 表达式非法 → 抛 `InteropException::config()`（配置错要让人看见）；
 *   · 本类不碰网络、不碰数据库：纯函数，便于单测。
 */
final class Extractor
{
    /** 支持的来源 */
    public const SOURCES = ['xpath', 'css', 'regex', 'json'];

    /** 支持的字段类型（P2 基础集） */
    public const TYPES = ['string', 'int', 'float', 'bool', 'raw'];

    /**
     * 抽多行（列表页）
     *
     * @param array $extract 规则（见类注释；无 `row` 时退化为"单行"）
     * @return array<int,array<string,mixed>>
     */
    public static function rows(string $html, array $extract): array
    {
        $fields = self::fieldsOf($extract);
        if ($fields === []) {
            return [];
        }

        // 无 row 容器 → 单行（详情页形态）
        if (!isset($extract['row']) || trim((string) $extract['row']) === '') {
            return [self::row($html, $fields, (string) ($extract['from'] ?? 'xpath'))];
        }

        $from    = strtolower(trim((string) ($extract['from'] ?? 'xpath')));
        $rowExpr = trim((string) $extract['row']);

        // regex / json 的多行形态：按正则全匹配 / JSON 数组遍历
        if ($from === 'regex') {
            return self::rowsByRegex($html, $rowExpr, $fields);
        }
        if ($from === 'json') {
            return self::rowsByJson($html, $rowExpr, $fields);
        }

        $dom = self::dom($html);
        $xp  = new \DOMXPath($dom);
        $out = [];
        foreach ($xp->query(self::toXPath($from, $rowExpr)) ?: [] as $node) {
            $row = [];
            foreach ($fields as $f) {
                $row[(string) $f['field']] = self::cellFromNode($xp, $node, $f, $from);
            }
            $out[] = $row;
        }

        return $out;
    }

    /**
     * 抽单行（详情页）
     *
     * @param array  $fields 字段规则数组
     * @param string $from   缺省来源（字段可用自己的 `from` 覆盖）
     * @return array<string,mixed>
     */
    public static function row(string $html, array $fields, string $from = 'xpath'): array
    {
        if ($from === 'regex' || $from === 'json') {
            $out = [];
            foreach ($fields as $f) {
                $out[(string) $f['field']] = self::pick($html, (string) ($f['from'] ?? $from), (string) ($f['expr'] ?? ''), (string) ($f['attr'] ?? ''));
            }
            return $out;
        }

        $dom = self::dom($html);
        $xp  = new \DOMXPath($dom);
        $out = [];
        foreach ($fields as $f) {
            $src = strtolower(trim((string) ($f['from'] ?? $from)));
            if ($src === 'regex' || $src === 'json') {
                $out[(string) $f['field']] = self::pick($html, $src, (string) ($f['expr'] ?? ''), (string) ($f['attr'] ?? ''));
                continue;
            }
            $out[(string) $f['field']] = self::cellFromNode($xp, $dom, $f, $src);
        }

        return $out;
    }

    /**
     * 单表达式取值（四来源统一入口）
     *
     * @param string $content 页面内容（HTML 或 JSON 文本）
     * @param string $from    xpath / css / regex / json
     * @param string $expr    表达式
     * @param string $attr    取属性名（xpath/css 用；空 = 取文本）
     * @return mixed 取不到返回 null
     */
    public static function pick(string $content, string $from, string $expr, string $attr = ''): mixed
    {
        $from = strtolower(trim($from));
        $expr = trim($expr);
        if ($expr === '') {
            return null;
        }

        if ($from === 'regex') {
            $m = [];
            if (@preg_match($expr, $content, $m) !== 1) {
                return null;
            }
            return trim((string) ($m[1] ?? ($m[0] ?? '')));
        }

        if ($from === 'json') {
            $decoded = json_decode($content, true);
            if (!is_array($decoded)) {
                return null;
            }
            $v = DataMapper::pick($decoded, $expr);
            return is_scalar($v) || $v === null ? $v : null;
        }

        if (!in_array($from, ['xpath', 'css'], true)) {
            throw InteropException::config('抽取来源不支持：' . ($from === '' ? '(空)' : $from)
                . '（可用：' . implode(' / ', self::SOURCES) . '）');
        }

        $dom  = self::dom($content);
        $xp   = new \DOMXPath($dom);
        $node = $xp->query(self::toXPath($from, $expr))->item(0);

        return self::valueOfNode($node, $attr);
    }

    // ────────────────────────── 内部 ──────────────────────────

    /** 取规则里的字段数组（兼容 `fields` 键与"直接给数组"两种写法） */
    private static function fieldsOf(array $extract): array
    {
        $fields = $extract['fields'] ?? null;
        if (is_array($fields)) {
            return array_values(array_filter($fields, static fn ($f): bool => is_array($f) && trim((string) ($f['field'] ?? '')) !== ''));
        }
        // 直接给字段数组（无 row/fields 包裹）
        $direct = array_values(array_filter($extract, static fn ($f): bool => is_array($f) && trim((string) ($f['field'] ?? '')) !== ''));
        return $direct;
    }

    /** 从某个节点抽一个单元格 */
    private static function cellFromNode(\DOMXPath $xp, \DOMNode $ctx, array $f, string $from): mixed
    {
        $expr = trim((string) ($f['expr'] ?? ''));
        if ($expr === '') {
            // 没写 expr：直接把行节点本身当值（少见，但可用于"整行文本"）
            return self::cast(self::valueOfNode($ctx, (string) ($f['attr'] ?? '')), (string) ($f['type'] ?? 'string'));
        }
        $node = $xp->query(self::toXPath($from, $expr), $ctx)->item(0);

        return self::cast(self::valueOfNode($node, (string) ($f['attr'] ?? '')), (string) ($f['type'] ?? 'string'));
    }

    /** 取节点值：attr 非空取属性，否则取文本（trim） */
    private static function valueOfNode(?\DOMNode $node, string $attr): mixed
    {
        if ($node === null) {
            return null;
        }
        if ($attr !== '') {
            $v = $node instanceof \DOMElement ? $node->getAttribute($attr) : '';
            return $v === '' ? null : $v;
        }
        // 文本：归一连续空白（HTML 里的缩进换行不该进值里）
        $txt = (string) $node->textContent;
        $txt = trim((string) preg_replace('/\s+/u', ' ', $txt));
        return $txt === '' ? null : $txt;
    }

    /** 类型转换（转换失败回落原值：采集场景"拿到什么"比"严格要求"重要） */
    private static function cast(mixed $v, string $type): mixed
    {
        if ($v === null) {
            return null;
        }
        $type = strtolower(trim($type)) ?: 'string';
        if (!in_array($type, self::TYPES, true)) {
            throw InteropException::config('抽取字段类型不支持：' . $type . '（可用：' . implode(' / ', self::TYPES) . '）');
        }

        return match ($type) {
            'int'   => is_numeric(str_replace(',', '', (string) $v)) ? (int) str_replace(',', '', (string) $v) : $v,
            'float' => is_numeric(str_replace(',', '', (string) $v)) ? (float) str_replace(',', '', (string) $v) : $v,
            'bool'  => in_array(strtolower((string) $v), ['1', 'true', 'yes', 'on', '是'], true),
            'raw'   => $v,          // 保留原始（不 trim 前的形态由调用方自行处理）
            default => (string) $v,
        };
    }

    /** CSS → XPath 转换（`css` 与 `xpath` 走同一条执行路径，能力一致） */
    private static function toXPath(string $from, string $expr): string
    {
        if ($from === 'css') {
            try {
                return (new CssSelectorConverter())->toXPath($expr);
            } catch (\Throwable $e) {
                throw InteropException::config('CSS 选择器非法：' . $expr . '（' . $e->getMessage() . '）', $e);
            }
        }
        if ($from !== 'xpath') {
            throw InteropException::config('抽取来源不支持：' . $from);
        }
        return $expr;
    }

    /** 载入 DOM（强制 UTF-8；解析失败不打断——HTML 容错交给 libxml） */
    private static function dom(string $html): \DOMDocument
    {
        $dom = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        // 前缀 XML 声明是为了让 libxml 按 UTF-8 解析（否则中文站点会出现乱码）
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        return $dom;
    }

    /** regex 多行：每个匹配一段（第 1 捕获组或整体） */
    private static function rowsByRegex(string $content, string $rowExpr, array $fields): array
    {
        $m = [];
        if (@preg_match_all($rowExpr, $content, $m, PREG_SET_ORDER) === false) {
            throw InteropException::config('正则表达式非法：' . $rowExpr);
        }
        $out = [];
        foreach ($m as $match) {
            $row = [];
            foreach ($fields as $f) {
                $raw   = (string) ($f['expr'] ?? '');
                // 字段 expr 视为"对本次匹配整体再跑一次正则"或"取第 N 组"
                $value = null;
                if (ctype_digit($raw)) {
                    $value = $match[(int) $raw] ?? null;
                } elseif ($raw !== '') {
                    $m2 = [];
                    $value = @preg_match($raw, $match[0], $m2) === 1 ? ($m2[1] ?? ($m2[0] ?? null)) : null;
                }
                $row[(string) $f['field']] = self::cast($value === null ? null : trim((string) $value), (string) ($f['type'] ?? 'string'));
            }
            $out[] = $row;
        }

        return $out;
    }

    /** json 多行：按点号路径取数组后逐项展开 */
    private static function rowsByJson(string $content, string $rowExpr, array $fields): array
    {
        $decoded = json_decode($content, true);
        if (!is_array($decoded)) {
            return [];
        }
        $list = DataMapper::pick($decoded, $rowExpr);
        if (!is_array($list)) {
            return [];
        }

        $out = [];
        foreach ($list as $item) {
            if (!is_array($item)) {
                continue;
            }
            $row = [];
            foreach ($fields as $f) {
                $v = DataMapper::pick($item, (string) ($f['expr'] ?? ''));
                $row[(string) $f['field']] = self::cast($v, (string) ($f['type'] ?? 'string'));
            }
            $out[] = $row;
        }

        return $out;
    }
}
