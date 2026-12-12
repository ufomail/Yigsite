<?php
declare(strict_types=1);

namespace base;

/**
 * 后台皮肤解析器（开源版「艺个站 Yigsite」P0，2026-12-12）
 * ============================================================================
 * 单一事实源：后台「皮肤该引哪些 CSS / JS」只在这里映射，模板（内页容器头 _container.html、
 * 主框架 index.html）与轻应用导出器（StandaloneService 皮肤净化）共用本类，避免两处漂移。
 *
 * 两套皮肤：
 *   - hplus：历史 H+ 4.1 商业皮肤（style.css + animate.css + hplus.js）。
 *            仅授权内部使用，**禁止随开源包公开分发**；母机默认走这套（零视觉回归）。
 *   - yig  ：原创 MIT 皮肤（yig.css + yig-shell.js，「艺个站」品牌皮肤），自有版权，随开源版分发。
 *
 * 资源分三组（刻意对齐现状，保证切到 hplus 时渲染结果与改造前逐字节等价）：
 *   coreCss()  内页容器头 _container.html 用 —— hplus 历史只引 style.css（mtime 版本）
 *   frameCss() 主框架 index.html 用        —— hplus 历史引 animate.css（无版本）+ style.css（4.1.4）
 *   frameJs()  主框架 index.html 用        —— hplus 历史引 hplus.js（4.1.4）+ contabs.js（4.1.3，多标签页）；
 *                                            内页不引外壳脚本。yig 用一个合并实现的 yig-shell.js 等价替代两者。
 *
 * 取值 fail-closed：配置只认 hplus / yig 白名单（见 config/base.php 的 admin_skin），
 * 本类再兜底一次，任何异常值都回落 hplus，绝不输出空皮肤导致页面裸奔。
 *
 * 两套皮肤都**不动** bootstrap / font-awesome / bootstrap-table / layer / layui
 * 这些 MIT 组件（本身可自由分发），皮肤只覆盖「外壳布局 + 卡片 + 主色 + 动效」。
 *
 * @author guangtui
 */
final class AdminSkin
{
    /** hplus 皮肤标识（商业皮肤，内部专用） */
    public const HPLUS = 'hplus';

    /** yig 皮肤标识（原创 MIT，开源分发，艺个站品牌） */
    public const YIG = 'yig';

    /** @var string[] 合法皮肤白名单 */
    private const ALLOWED = [self::HPLUS, self::YIG];

    /**
     * 皮肤 → 三组资源映射
     * 版本规则：'mtime:/相对路径' = 文件 mtime；其它字符串 = 固定版本号
     *
     * @var array<string,array{
     *   core_css:array<int,array{href:string,ver?:string}>,
     *   frame_css:array<int,array{href:string,ver?:string}>,
     *   frame_js:array<int,array{src:string,ver?:string}>,
     *   login_css:array<int,array{href:string,ver?:string}>
     * }>
     */
    private const ASSETS = [
        self::HPLUS => [
            // 内页容器头：现状只引 style.css，版本取 mtime（见 _container.html 2026-09-11 改动）
            'core_css' => [
                ['href' => '/admin/css/style.css', 'ver' => 'mtime:/admin/css/style.css'],
            ],
            // 主框架：现状引 animate.css（无 ?v=）+ style.css（固定 4.1.4）
            'frame_css' => [
                ['href' => '/admin/css/animate.css'],
                ['href' => '/admin/css/style.css', 'ver' => '4.1.4'],
            ],
            // 主框架外壳脚本：hplus.js（侧边栏/折叠）+ contabs.js（多标签页），均为 H+ 分发件
            'frame_js' => [
                ['src' => '/admin/js/hplus.js', 'ver' => '4.1.4'],
                ['src' => '/admin/js/contabs.js', 'ver' => '4.1.3'],
            ],
            // 登录页：hplus 沿用自身 login.css（含 H+ 背景照片），不额外注入
            'login_css' => [],
            // 登录页底座：hplus 用 layuiAdmin 的 admin.css + login.css（LPPL 商业件，不得随开源分发）；
            // yig 输出空（布局职责已由 yig-login.css 自足实现）
            'login_base_css' => [
                ['href' => '/admin/page/login/admin.css'],
                ['href' => '/admin/page/login/login.css'],
            ],
        ],
        self::YIG => [
            // 原创皮肤表（外壳 + 卡片 + 主色 + 轻动效全在一份 yig.css），内页/主框架都引它
            'core_css' => [
                ['href' => '/admin/css/yig.css', 'ver' => 'mtime:/admin/css/yig.css'],
            ],
            'frame_css' => [
                ['href' => '/admin/css/yig.css', 'ver' => 'mtime:/admin/css/yig.css'],
            ],
            // 原创外壳脚本：一个文件等价实现「侧边栏折叠 + 多标签页」（hplus.js + contabs.js），自有版权
            'frame_js' => [
                ['src' => '/admin/js/yig-shell.js', 'ver' => 'mtime:/admin/js/yig-shell.js'],
            ],
            // 登录页品牌皮肤：去 H+ 背景照片 + 卡片/主按钮换品牌靛蓝（登录页不复用容器头，需单独注入）
            'login_css' => [
                ['href' => '/admin/css/yig-login.css', 'ver' => 'mtime:/admin/css/yig-login.css'],
            ],
            // yig 不引 layuiAdmin 的登录底座（LPPL 商业件），布局由 yig-login.css 自足实现
            'login_base_css' => [],
        ],
    ];

    /**
     * 取当前生效皮肤标识（白名单外一律回落 hplus）
     */
    public static function current(): string
    {
        $skin = (string) \config('base.admin_skin', self::HPLUS);
        return in_array($skin, self::ALLOWED, true) ? $skin : self::HPLUS;
    }

    /**
     * 是否为 yig（开源）皮肤
     */
    public static function isYig(): bool
    {
        return self::current() === self::YIG;
    }

    /**
     * 内页容器头 CSS 清单
     *
     * @return array<int,array{href:string,ver?:string}>
     */
    public static function coreCss(): array
    {
        return self::ASSETS[self::current()]['core_css'];
    }

    /**
     * 主框架 CSS 清单
     *
     * @return array<int,array{href:string,ver?:string}>
     */
    public static function frameCss(): array
    {
        return self::ASSETS[self::current()]['frame_css'];
    }

    /**
     * 主框架外壳 JS 清单
     *
     * @return array<int,array{src:string,ver?:string}>
     */
    public static function frameJs(): array
    {
        return self::ASSETS[self::current()]['frame_js'];
    }

    /**
     * 登录页皮肤 CSS 清单（登录页不复用容器头，单独注入）
     *
     * @return array<int,array{href:string,ver?:string}>
     */
    public static function loginCss(): array
    {
        return self::ASSETS[self::current()]['login_css'];
    }

    /**
     * 渲染登录页皮肤 CSS 的 <link> 标签串（hplus 为空串，不影响现状）
     */
    public static function loginCssTags(): string
    {
        return self::renderCss(self::loginCss());
    }

    /**
     * 渲染登录页「底座 CSS」标签串
     *
     * hplus → layuiAdmin 的 admin.css + login.css（老外观，保持现状）；
     * yig   → 空串（这两个文件是 LPPL 商业件，开源包不得分发；布局已由 yig-login.css 自足实现）。
     */
    public static function loginBaseCssTags(): string
    {
        return self::renderCss(self::ASSETS[self::current()]['login_base_css']);
    }

    /**
     * public 资源前缀（对应模板占位符 `__PUBLIC__` 的映射值）
     *
     * 为什么不直接在输出里写 `__PUBLIC__`：该占位符是**模板编译期**替换的，
     * 而本类是在**运行期**由 `<?php echo ?>` 输出，写占位符会原样落到 HTML 里
     * （实测 href 变成 `__PUBLIC__/admin/css/style.css` → 404 → 整站样式丢失）。
     * 故这里读取项目自身的映射（config/view.php 的 tpl_replace_string），输出最终路径。
     */
    private static function publicPrefix(): string
    {
        $map = (array) \config('view.tpl_replace_string', []);
        return (string) ($map['__PUBLIC__'] ?? '');
    }

    /**
     * 把资源项的版本规则渲染成 `?v=` 缓存戳
     *
     * - 'mtime:/admin/css/x.css' → 文件 mtime（改样式即拉新，与现有 gtsys-*.css 口径一致）
     * - 普通字符串（如 '4.1.4'）   → 原样返回
     * - 缺省                      → 不带 ?v=（如 animate.css 现状）
     *
     * 注意 public_path() 把参数当目录（TP8 helper），故用 public_path() . '相对路径' 拼接，
     * 与 _container.html 既有写法保持一致（历史踩坑见容器头注释）。
     */
    public static function version(array $item): string
    {
        $ver = (string) ($item['ver'] ?? '');
        if ($ver === '') {
            return ''; // 无版本（如 animate.css 现状就不带 ?v=）
        }
        if (str_starts_with($ver, 'mtime:')) {
            $rel = substr($ver, 6); // 去掉 'mtime:' 前缀，得到 '/admin/css/x.css'
            $abs = rtrim(public_path(), '/\\') . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            return (string) (@filemtime($abs) ?: '1.0.0');
        }
        return $ver;
    }

    /**
     * 渲染内页容器头皮肤 CSS 的 <link> 标签串
     */
    public static function coreCssTags(): string
    {
        return self::renderCss(self::coreCss());
    }

    /**
     * 渲染主框架皮肤 CSS 的 <link> 标签串
     */
    public static function frameCssTags(): string
    {
        return self::renderCss(self::frameCss());
    }

    /**
     * 渲染主框架皮肤 JS 的 <script> 标签串
     */
    public static function frameJsTags(): string
    {
        $prefix = self::publicPrefix();
        $out = '';
        foreach (self::frameJs() as $item) {
            $src = htmlspecialchars($prefix . $item['src'], ENT_QUOTES);
            $v = self::version($item);
            $suffix = $v !== '' ? '?v=' . htmlspecialchars($v, ENT_QUOTES) : '';
            $out .= '<script src="' . $src . $suffix . '"></script>';
        }
        return $out;
    }

    /**
     * @param array<int,array{href:string,ver?:string}> $items
     */
    private static function renderCss(array $items): string
    {
        $prefix = self::publicPrefix();
        $out = '';
        foreach ($items as $item) {
            $href = htmlspecialchars($prefix . $item['href'], ENT_QUOTES);
            $v = self::version($item);
            $suffix = $v !== '' ? '?v=' . htmlspecialchars($v, ENT_QUOTES) : '';
            $out .= '<link href="' . $href . $suffix . '" rel="stylesheet">';
        }
        return $out;
    }
}
