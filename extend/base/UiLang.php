<?php
namespace base;

use think\facade\Cache;
use think\facade\Db;

/**
 * 界面词条引擎（cd_ui_lang）
 *
 * 职责：把 cd_ui_lang 表按语言整包读为 item => value，供 ThinkPHP 语言包（lang()）
 * 与全局助手 ui_lang() 消费；带缓存，避免每次请求都全表查询。
 *
 * 交付边界（知识库 §19）：本类位于 extend/base/（交付物），业务应用产物会引用它；
 * app/lang/{lang}.php 语言包薄壳、app/common.php 的 ui_lang() 同属交付物。
 * 禁止把读取逻辑放进 app/sys/（app/sys 不交付客户）。
 *
 * 2026-09-14 多语言落地批次 1（见 logdocs/works/2026-09/2026-09-14-多语言实现现状调研与建议.md §7）
 */
class UiLang
{
    /** 缓存 key 前缀（按语言区分，如 gtsys_uilang_zh-cn） */
    private const CACHE_PREFIX = 'gtsys_uilang_';

    /**
     * 缓存有效期（秒）
     *
     * 词条的单条增删改经 UiLang 模型事件即时清缓存（见 extend/data/model/UiLang.php 的
     * keep 块）；批量写入口（batchUpdate/updateInc）走 SQL 直更、不触发模型事件，
     * 故保留短 TTL 作为兜底——最迟该秒数后生效。
     */
    private const CACHE_TTL = 60;

    /**
     * 进程内「启用语言列表」缓存（null = 未加载）
     *
     * 为什么需要：`langs()` 是语言白名单的真源（顶栏切换 / 当前语言解析 / 翻译弹窗语言项），
     * 而 `currentLang()` 会被 `ui_lang()` 每个字段调用一次 —— 若每次都查 `cd_language`，
     * 一个页面数百个词条就放大成数百次查询。故单进程只查一次。
     *
     * 失效：语言字典（`cd_language`）写入后经 `data\model\Language` 的模型事件调用
     * `forgetLangs()` 清理（常驻进程 workerman 场景必需）；单次 HTTP 请求本就进程隔离。
     *
     * @var string[]|null
     */
    private static ?array $langsCache = null;

    /**
     * 进程内词条包缓存：lang => [item => value]
     *
     * **为什么要有它，又为什么要能被清**（2026-09-16 修正）：
     * `ui_lang()` 会被一个页面的每个字段各调用一次（数百次），必须进程内缓存；
     * 但此前的缓存建在 `app/common.php::ui_lang()` 的 `static $packed` 里 —— 那是**函数级 static**，
     * 任何 `flush()` 都碰不到它 → **常驻进程（workerman）下改词条后界面永不更新**（HTTP 每请求独立进程掩盖了该缺陷）。
     * 现统一收到本类：`pack()` 读写此缓存，`flush()` 负责清（含文件缓存）。
     *
     * @var array<string,array<string,string>>
     */
    private static array $packCache = [];

    /**
     * 取某语言的整包词条
     *
     * 键统一转小写：与 TP Lang::load 内部的 array_change_key_case 保持一致，
     * 避免大小写不同的 key 出现"能写不能读"的假象。
     *
     * @param string $lang 语言标识（如 zh-cn）
     * @return array<string,string> item => value
     */
    public static function pack(string $lang): array
    {
        $lang = strtolower(trim($lang));
        if ($lang === '') {
            return [];
        }

        // 进程内缓存优先（见 $packCache 说明：flush() 会清它）
        if (isset(self::$packCache[$lang])) {
            return self::$packCache[$lang];
        }

        $key = self::CACHE_PREFIX . $lang;

        // 缓存读写全部兜底：语言包在请求早期（App::initialize → loadLangPack）加载，
        // 此处任何异常都会拖垮整个请求（缓存目录无权限、驱动未就绪等）→ 降级为直查/不缓存。
        try {
            $cached = Cache::get($key);
            if (is_array($cached)) {
                return self::$packCache[$lang] = $cached;
            }
        } catch (\Throwable $e) {
            // 缓存不可用：继续直查
        }

        $data = self::query($lang);

        try {
            Cache::set($key, $data, self::CACHE_TTL);
        } catch (\Throwable $e) {
            // 写缓存失败不影响本次返回
        }

        return self::$packCache[$lang] = $data;
    }

    /**
     * 直查词条表
     *
     * 异常兜底空数组：语言包加载发生在请求早期（Lang::get 首次调用时自动 switchLangSet），
     * 若此处抛错会拖垮整个请求（如安装未完成、表缺失场景），因此静默降级为空词条，
     * 由调用方（ui_lang 助手）回退默认值。
     *
     * @param string $lang 语言标识
     * @return array<string,string>
     */
    protected static function query(string $lang): array
    {
        try {
            $rows = Db::name('ui_lang')
                ->where('lang', $lang)
                ->whereNull('delete_time')
                ->column('value', 'item');

            return array_change_key_case(is_array($rows) ? $rows : [], CASE_LOWER);
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * 语言列表（供语言切换 UI 与词条缓存清理使用）
     *
     * 数据源优先 `cd_language`（语言字典表，2026-09-14 批次 2 落地）：仅取 `status=1` 的启用语言，
     * 按 `sortid` 排序；表缺失/查询异常时回退 `config('lang.allow_lang_list')`。
     * **进程内缓存一次**：`currentLang()` 每次解析白名单都要用它（`ui_lang()` 逐字段调用），
     * 故结果缓存在 `self::$langsCache`，语言字典写入后经 `forgetLangs()` 失效。
     *
     * @return string[] 语言标识列表（小写）
     */
    public static function langs(): array
    {
        if (self::$langsCache !== null) {
            return self::$langsCache;
        }

        $list = [];
        try {
            $rows = Db::name('language')
                ->whereNull('delete_time')
                ->where('status', 1)
                ->order('sortid asc, language_id asc')
                ->column('language_ab');

            $list = self::normalizeLangs($rows);
        } catch (\Throwable $e) {
            // cd_language 未落地/连接不可用 → 回退配置
        }

        if (!$list) {
            $list = self::normalizeLangs((array) config('lang.allow_lang_list', []));
        }
        if (!$list) {
            $list = [strtolower((string) config('lang.default_lang', 'zh-cn')) ?: 'zh-cn'];
        }

        self::$langsCache = $list;

        return $list;
    }

    /**
     * 清「启用语言列表」进程内缓存
     *
     * 调用时机：语言字典（`cd_language`）增删改/软删/还原后（见 `data\model\Language` 模型事件）。
     * 单次 HTTP 请求进程隔离、天然失效，此方法主要为常驻进程（workerman）与同进程内的
     * "写后立即读" 场景（如新增语言紧接着渲染翻译弹窗）兜底。
     *
     * @return void
     */
    public static function forgetLangs(): void
    {
        self::$langsCache = null;
    }

    /**
     * 语言标识归一化：转小写、去空白、去空项、去重
     *
     * @param array $list 原始语言标识集合
     * @return string[]
     */
    protected static function normalizeLangs(array $list): array
    {
        $out = [];
        foreach ($list as $item) {
            $item = strtolower(trim((string) $item));
            if ($item !== '' && !in_array($item, $out, true)) {
                $out[] = $item;
            }
        }
        return $out;
    }

    /**
     * 清词条缓存
     *
     * @param string|null $lang 指定语言；null=清全部已配置语言
     * @return void
     */
    public static function flush(?string $lang = null): void
    {
        if ($lang === null) {
            self::$packCache = [];   // 进程内缓存一并清（常驻进程场景必需）
            foreach (self::langs() as $item) {
                Cache::delete(self::CACHE_PREFIX . $item);
            }
            return;
        }

        $lang = strtolower(trim($lang));
        if ($lang !== '') {
            unset(self::$packCache[$lang]);
            Cache::delete(self::CACHE_PREFIX . $lang);
        }
    }

    /**
     * 取单条词条（带默认值回退）
     *
     * @param string      $item    词条键（如 field_279_name）
     * @param string      $default 缺词条时的回退值（通常传 cd_field.name 等原始中文）
     * @param string|null $lang    指定语言；null=当前语言
     * @return string
     */
    public static function get(string $item, string $default = '', ?string $lang = null): string
    {
        $item = strtolower(trim($item));
        if ($item === '') {
            return $default;
        }

        $lang  = $lang ?: self::currentLang();
        $value = self::pack($lang)[$item] ?? '';

        return ($value === '' || $value === null) ? $default : (string) $value;
    }

    /**
     * 当前语言标识
     *
     * **自行按 config('lang') 的侦测顺序解析**（?detect_var → header → cookie），
     * 不依赖 `Lang::getLangSet()`：实测（2026-09-14 批次 4b）中间件 `LoadLangPack`
     * 已把请求参数/cookie 解析为 en-us（其 `saveToCookie` 也写入了响应 cookie），
     * 但 facade 读到的 `getLangSet()` 仍是默认语言 —— 两者不同步，
     * 会导致"切换语言后界面不变"。此处按同一顺序自解析，语义可控且不受容器实例影响。
     *
     * 解析顺序与中间件一致；命中非法语言则跳过下一个候选，最终兜底 `default_lang`。
     *
     * @return string 小写语言标识（如 zh-cn）
     */
    public static function currentLang(): string
    {
        $cfg    = (array) config('lang');
        // 白名单与语言字典（cd_language 的启用语言）同源（2026-09-14 语言字典菜单批次修正）：
        // 此前此处读 config('lang.allow_lang_list')，而顶栏语言切换项来自 langs()（DB 驱动）
        // → 经「语言字典」菜单新增语言后，顶栏能选到、切换却无效（候选被判非法后回退默认）。
        // langs() 内部已含配置兜底（表缺失/异常时用 allow_lang_list），故这里直接用其结果。
        $allow  = self::langs();
        $map    = (array) ($cfg['accept_language'] ?? []);
        $detect = (string) ($cfg['detect_var'] ?? 'lang');
        $cookie = (string) ($cfg['cookie_var'] ?? 'think_lang');
        $header = (string) ($cfg['header_var'] ?? 'think-lang');

        $candidates = [];
        try {
            $request = request();
            if ($request) {
                $candidates[] = $request->get($detect);
                $candidates[] = $request->header($header);
                $candidates[] = $request->cookie($cookie);
            }
        } catch (\Throwable $e) {
            // 无请求上下文（纯 CLI 脚本）→ 走兜底
        }

        foreach ($candidates as $candidate) {
            $candidate = strtolower(trim((string) $candidate));
            if ($candidate === '') {
                continue;
            }
            if (isset($map[$candidate])) {
                $candidate = strtolower((string) $map[$candidate]);
            }
            if (!$allow || in_array($candidate, $allow, true)) {
                return $candidate;
            }
        }

        // 兜底：Lang 的 range（中间件未启用时即 default_lang）→ config 默认语言
        try {
            $lang = strtolower(trim((string) \think\facade\Lang::getLangSet()));
            if ($lang !== '') {
                return $lang;
            }
        } catch (\Throwable $e) {
            // 忽略：使用配置默认值
        }

        return strtolower((string) config('lang.default_lang', 'zh-cn')) ?: 'zh-cn';
    }
}
