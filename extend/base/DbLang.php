<?php
namespace base;

use think\Service;
use think\facade\Config;

/**
 * 运行期语言引导：把「语言字典（cd_language）」的启用语言并入 TP 语言包配置
 *
 * 解决的问题（2026-09-14 多语言收尾）：
 *   `base\UiLang::langs()` / `ui_lang()` 早已是 DB 驱动（读 cd_language 的 status=1），
 *   但 **ThinkPHP 的语言包机制只认 `config('lang.allow_lang_list')` / `extend_list`**：
 *     · `think\middleware\LoadLangPack::detect()` 判定 `in_array($langSet, $config['allow_lang_list'])`，
 *       不合法就保持默认语言 → 经「语言字典」新增的语言（如 ja-jp）**切不过去**；
 *     · `think\Lang::switchLangSet()` 只加载 `app/lang/{langset}.*` 与 `config('lang.extend_list')`
 *       里登记的文件 → 新语言没有语言包文件，即使切过去也读不到业务词条。
 *
 * 做法（在**自定义 Service 的 register()** 里，见下"为什么不是 AppInit"）：
 *   1. 把 DB 启用语言并入 `allow_lang_list`（保留静态配置项，DB 语言追加去重）；
 *   2. 为每个 DB 语言把 `extend_list` 指向**同一个动态薄壳** `app/lang/_db.php`
 *      → 新增语言**无需**再添加语言包文件，词条统一来自 cd_ui_lang。
 *
 * 为什么不是 AppInit 事件：TP 的 `App::initialize()` 顺序为
 *   `load()`（加载 config/event/service —— **本 register() 在此被调用**）
 *   → `loadLangPack()`（实例化 `think\Lang`，**此刻把 config('lang') 快照进 `Lang::$config`**）
 *   → `trigger(AppInit)`。
 * 放到 AppInit 时，`Lang` 与中间件 `LoadLangPack` 都已持有旧快照（白名单无新语言）→ 切语言依旧失败；
 * `register()` 是"配置已加载、`Lang` 尚未实例化"的唯一天然钩子
 * （见 vendor/topthink/framework/src/think/App.php:458-483、532-558、200-223）。
 *
 * 动态薄壳可行的依据：`Lang::switchLangSet()` 是「先 `setLangSet($lang)` → 再 load 语言包」，
 * 故薄壳内 `Lang::getLangSet()` 已是本次请求语言（vendor/topthink/framework/src/think/Lang.php:128-150）。
 *
 * 交付边界（知识库 §19）：本类位于 extend/base/（交付物）；`app/lang/_db.php` 薄壳、
 * `app/service.php` 注册同属交付物；禁止把逻辑放进 app/sys/（不交付客户）。
 *
 * 兜底：`UiLang::langs()` 内部对「表缺失 / 连接异常」已 try/catch 并回退静态配置，
 * 故本类在安装未完成的环境下同样安全（等价于"只改 extend_list 不扩白名单"）。
 */
class DbLang extends Service
{
    /** 动态薄壳文件名（app/lang/ 下，所有 DB 启用语言共用一份） */
    public const SHIM_FILE = '_db.php';

    /**
     * 服务注册入口（`app/service.php` 注册 `\base\DbLang`）
     *
     * @return void
     */
    public function register(): void
    {
        self::bootstrap();
    }

    /**
     * 主逻辑：DB 启用语言 → config('lang') 的 allow_lang_list / extend_list
     *
     * 幂等：与当前配置完全一致时直接返回，不做无谓写入。
     *
     * @return void
     */
    public static function bootstrap(): void
    {
        // DB 启用语言（语言字典 status=1，按 sortid 排序；异常时 UiLang 内部回退静态配置）
        $langs = UiLang::langs();
        if (!$langs) {
            return;
        }

        $cfg = (array) Config::get('lang');

        // 1) 白名单并入：静态配置项在前（保序），DB 语言追加去重
        $allow = self::mergeLangs((array) ($cfg['allow_lang_list'] ?? []), $langs);

        // 2) 语言包：每个 DB 语言 → 同一个动态薄壳（不覆盖手工登记的其它语言包）
        $shim  = self::shimPath();
        $extend = (array) ($cfg['extend_list'] ?? []);
        foreach ($langs as $lang) {
            $extend[$lang] = [$shim];
        }

        // 无变化直接返回（避免每请求重复写配置）
        if ($allow === (array) ($cfg['allow_lang_list'] ?? []) && $extend === (array) ($cfg['extend_list'] ?? [])) {
            return;
        }

        $cfg['allow_lang_list'] = $allow;
        $cfg['extend_list']     = $extend;

        // Config::set($值, $组名)：整体替换 lang 组 —— $cfg 基于现有配置副本，故其它键不丢
        Config::set($cfg, 'lang');
    }

    /**
     * 语言标识并集（小写、去空白、去重、保序）
     *
     * @param array $base   先出现的语言（静态配置）
     * @param array $append 追加语言（DB 启用语言）
     * @return string[]
     */
    public static function mergeLangs(array $base, array $append): array
    {
        $out = [];
        foreach (array_merge($base, $append) as $item) {
            $item = strtolower(trim((string) $item));
            if ($item !== '' && !in_array($item, $out, true)) {
                $out[] = $item;
            }
        }
        return $out;
    }

    /**
     * 动态薄壳绝对路径（app/lang/_db.php）
     *
     * 注意用**根路径**而非 `getAppPath()`：语言包目录固定是 `app/lang/`（与
     * config/lang.php 的 extend_list 口径一致），不随 MultiApp 当前应用变化。
     *
     * @return string
     */
    public static function shimPath(): string
    {
        $root = rtrim(str_replace('\\', '/', app()->getRootPath()), '/') . '/';
        return $root . 'app/lang/' . self::SHIM_FILE;
    }
}
