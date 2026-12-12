<?php
declare(strict_types=1);

namespace base;

use think\facade\Db;
use data\model\PackageLog;
use data\structure\FieldStructureService;

/**
 * gtsys「应用/插件包」打包 → 分发 → 安装 引擎（B15，P0 插件包闭环）
 *
 * 设计正文：`docs/package-install-design.md`（2026-09-14 规划稿）。本类是**引擎**，
 * 打包侧（sys 菜单管理）与安装侧（admin 扩展管理）都是它的薄壳调用方。
 *
 * ── 现状：**2026-11-20 起入口下线、引擎冻结（暂停维护）**──────────────────────────
 * 装机入口（各应用「扩展管理」菜单 / 页面 / 蓝图件）已移除 —— 上线两个月实测仅 1 次 build、
 * 0 次 install，「客户环境不能跑 php gtsys」的场景在现行交付形态下不成立。
 * 本引擎与 `php gtsys pack` **保留可用但不再演进**；恢复入口只需补回 UI 三件套
 * （控制器 / 视图 / preset 声明），安装逻辑不必重写。
 * 决策与判据：`docs/package-install-design.md` 顶部「暂停维护」状态块。
 *
 * ── 为什么必须落在 `extend/base/`（第一约束，知识库 §19）──────────────────────────
 * 客户环境**不交付 `app/sys/` 与 `php gtsys`**，但客户要能安装包 —— 故安装引擎必须是交付物。
 * 同理本文件**禁止引用任何 `app\sys\*` 类**：只允许 `base\*`、`data\model\*`、`data\structure\*`。
 *
 * ── 三个核心设计决定（对应规划稿 §11 D1~D7 的倾向值）─────────────────────────────
 * ① **包内不存自增 ID**：快照里的 id/pid/menu_id/table_id/fieldset_id… 一律在导出时
 *    翻译成**逻辑键**（表名 / (表名,字段) / (app_dir,控制器) / (菜单键,动作名)），安装时
 *    再翻译回目标库的新 ID。这是跨环境安装唯一可行的做法（自增 ID 必然不同）。
 * ② **包内快照按物理列动态导出**（`SHOW FULL COLUMNS`），安装时按目标表**实际列交集**写入 ——
 *    两端 cd_* 表版本不同时不会因多列/少列炸掉（多列忽略、少列跳过）。
 * ③ **文件落盘白名单 + 默认不覆盖**（D2=b）：只允许写 `app/{app_dir}/`、`extend/`、`public/`
 *    下的路径；目标文件已存在且内容不同 → **保留并记录**（`@gen:protected` 永不动），
 *    避免升级包把客户二开覆盖掉。`options['overwrite_files']=true` 可显式覆盖。
 *
 * ── P0 边界（明确不做，见规划稿 §10）─────────────────────────────────────────────
 * 不含：签名校验、版本升级差异安装、卸载（安全删表 RENAME）、在线仓库、包内示例数据。
 * virtual 表 / 关联实体（fieldset.source_table_id）/ 动作 sql_query 属未支持引用：
 * 打包时**直接报错**而不是静默产出坏包（宁可打不出，不可装出脏数据）。
 *
 * ── 与既有约定的契合 ─────────────────────────────────────────────────────────
 *   · 元数据写入一律走 `data\model\*`（Table/Fieldset 模型的 onAfterInsert 会自动建表/加列，
 *     见 extend/data/model/Table.php、Fieldset.php），本类不写裸 DDL、**绝不 DROP**；
 *   · 日志表 `cd_package_log` 与 `cd_import_log` 同范式（批次 + 状态 + 明细 JSON + 操作人）；
 *   · 编码红线：包内文本一律 UTF-8 无 BOM（manifest 读取时显式拒绝 BOM）。
 *
 * 作者 guangtui
 */
class PackageService
{
    // 签名/密钥族（2026-10-24 P1-10 拆分）：方法体搬到 base\package\PackageSignatureTrait
    use \base\package\PackageSignatureTrait;
    use \base\package\PackageVersionTrait;
    use \base\package\PackageInstallTrait;

    /** 包格式标识（manifest.format） */
    public const FORMAT = 'gtsys-package';
    /** 包格式版本（结构变更时递增，安装侧按此拒绝不认识的包） */
    public const FORMAT_VERSION = 1;
    /** 包扩展名 */
    public const EXT = 'gtpkg';
    /** 包类型 */
    public const TYPE_PLUGIN = 'plugin';
    public const TYPE_APPLICATION = 'application';

    /** 快照覆盖的元数据表：逻辑表名 => 自增主键列（导出时剔除，安装时重新分配） */
    public const META_TABLES = [
        'table'          => 'id',
        'fieldset'       => 'id',
        'table_relation' => 'id',
        'menu'           => 'menu_id',
        'action'         => 'id',
        'field'          => 'id',
    ];

    /** 包内快照的载体（单一格式：.php 返回数组，与项目元数据配置一致） */
    private const META_FILES = [
        'table'          => 'metadata/table.php',
        'fieldset'       => 'metadata/fieldset.php',
        'table_relation' => 'metadata/relation.php',
        'menu'           => 'metadata/menu.php',
        'action'         => 'metadata/action.php',
        'field'          => 'metadata/field.php',
    ];

    /** 允许落盘的代码前缀白名单（zip slip 之外的第二道闸） */
    private const CODE_PREFIXES = ['app/', 'extend/', 'public/'];

    /** 解包上限（防 zip 炸弹） */
    private const MAX_FILES       = 5000;
    private const MAX_TOTAL_BYTES = 104857600; // 100 MB
    private const MAX_FILE_BYTES  = 20971520;  // 20 MB

    /** 列清单缓存（SHOW FULL COLUMNS 结果，按逻辑表名） */
    private static array $columnCache = [];

    /** app_id → app_dir 缓存 */
    private static array $appDirCache = [];

    // ============================================================
    // 1. 打包侧主流程
    // ============================================================

    /**
     * 打包插件包（P0：以「菜单集合」为入口）
     *
     * @param array $menuIds 勾选的菜单 ID（group 菜单自动带全部后代）
     * @param array $meta    包元信息：code（必填）/ name / version / note
     * @param array $opt     选项：out（输出目录，默认 runtime/pack）
     * @return array 打包结果摘要（含 package 文件路径、依赖闭包统计、警告清单）
     * @throws \RuntimeException 参数非法 / 依赖不支持 / 写包失败
     */
    public static function packPlugin(array $menuIds, array $meta, array $opt = []): array
    {
        // 主键原生类型透传：`intval` 会把 26 位 ULID menu_id 压成 1 → 打进包的菜单集合全错
        $menuIds = array_values(array_unique(array_filter(
            array_map(static fn($v) => is_int($v) ? $v : trim((string) $v), $menuIds),
            static fn($v) => $v !== 0 && $v !== '0' && $v !== '' && $v !== null
        )));
        if ($menuIds === []) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_pick_menus', '请先勾选要打包的菜单'));
        }

        $code    = self::normalizeCode((string) ($meta['code'] ?? ''));
        $name    = trim((string) ($meta['name'] ?? ''));
        $version = trim((string) ($meta['version'] ?? '1.0.0')) ?: '1.0.0';
        if ($name === '') {
            $name = $code;
        }

        $closure = self::collectClosure($menuIds);
        $app     = $closure['app'];
        if ($app['app_dir'] === 'sys') {
            $closure['warnings'][] = '源菜单属于开发工具台（sys）：其控制器/视图**不随包分发**（交付边界），'
                . '包内只含数据层与元数据；安装到客户环境后该模块不可直接运行。';
        }

        // ── 代码文件收集（按表/菜单约定路径；缺失只告警，允许"仅元数据包"降级）──
        $files = self::collectCodeFiles($closure);
        $closure['warnings'] = array_merge($closure['warnings'], $files['warnings']);

        // ── 组装包目录（先落到临时目录，再压成 zip）──
        $stage = self::packStageDir() . '/' . $code . '-' . $version . '-' . substr(md5((string) microtime(true)), 0, 8);
        self::mkDir($stage);

        $counts = [
            'menus'   => count($closure['menus']),
            'tables'  => count($closure['tables']),
            'actions' => count($closure['actions']),
            'fields'  => count($closure['fields']),
            'files'   => count($files['map']),
        ];

        $manifest = [
            'format'         => self::FORMAT,
            'format_version' => self::FORMAT_VERSION,
            'type'           => self::TYPE_PLUGIN,
            'code'           => $code,
            'name'           => $name,
            'version'        => $version,
            'note'           => (string) ($meta['note'] ?? ''),
            'app_type'       => (int) $app['app_type'],
            'target_app'     => '',
            'requires'       => self::normalizeRequires($meta['requires'] ?? []),
            'entry'          => ['menus' => array_values(array_map(
                static fn(array $m): string => (string) $m['_key'],
                $closure['menus']
            ))],
            'built_at'       => date('Y-m-d H:i:s'),
            'built_from'     => ['app_id' => (string) $app['app_id'], 'app_dir' => (string) $app['app_dir']],
            'counts'         => $counts,
            'checksum'       => ['algorithm' => 'sha256', 'files' => []],
        ];

        // 快照写盘（每条记录剔除自增主键；引用列已翻译为逻辑键）
        foreach (self::META_FILES as $logical => $rel) {
            $rows = $closure[$logical === 'table_relation' ? 'relations' : $logical . 's'] ?? [];
            self::writePhpArray($stage . '/' . $rel, array_values($rows), $logical . ' 快照');
        }

        // 代码写盘（相对项目根，包内固定在 code/ 前缀下）
        foreach ($files['map'] as $rel => $abs) {
            $target = $stage . '/code/' . $rel;
            self::mkDir(dirname($target));
            if (@copy($abs, $target) === false) {
                throw new \RuntimeException(ui_lang('ui_pkgmsg_code_copy_pre', '代码文件复制失败: ') . $rel);
            }
            $manifest['checksum']['files']['code/' . $rel] = (string) hash_file('sha256', $target);
        }

        // manifest 最后写（此时 checksum 已齐）
        // P2 示例数据：显式开启才导出（`--with-data[=表名,…]`）；文件哈希同样进 checksum，签名一起覆盖
        if (array_key_exists('with_data', $opt)) {
            $dataInfo = self::exportTableData(
                (array) $opt['with_data'],
                array_map(static fn(array $t): string => (string) $t['table_name'], $closure['tables']),
                $stage
            );
            foreach ($dataInfo['tables'] as $tName => $n) {
                $manifest['checksum']['files'][self::DATA_DIR . '/' . $tName . '.php']
                    = (string) hash_file('sha256', $stage . '/' . self::DATA_DIR . '/' . $tName . '.php');
            }
            $manifest['data'] = $dataInfo;
        }
        // P1 签名：覆盖除 signature/signed_at 之外的整份 manifest（含 checksum）→ 签名通过即"清单与代码未被篡改"
        if (!empty($opt['sign'])) {
            $manifest['signature'] = self::signManifest($manifest, trim((string) ($opt['key'] ?? '')));
            $manifest['signed_at'] = date('Y-m-d H:i:s');
        }
        self::writePhpArray($stage . '/manifest.php', $manifest, '包清单 manifest');

        // ── 压成 zip ──
        $outDir = trim((string) ($opt['out'] ?? ''));
        if ($outDir === '') {
            $outDir = self::runtimeRoot() . 'pack';
        }
        self::mkDir($outDir);
        $pkgFile = rtrim($outDir, '/\\') . '/' . $code . '-' . $version . '.' . self::EXT;
        self::zipDir($stage, $pkgFile);
        self::rmDir($stage);

        // ── 打包留痕（cd_package_log，action=build）──
        self::log([
            'package_code' => $code,
            'package_name' => $name,
            'version'      => $version,
            'type'         => self::TYPE_PLUGIN,
            'app_id'       => 0,
            'app_dir'      => (string) $app['app_dir'],
            'action'       => 'build',
            'status'       => 1,
            'menu_count'   => $counts['menus'],
            'table_count'  => $counts['tables'],
            'file_count'   => $counts['files'],
            'detail_json'  => json_encode([
                'file'     => $pkgFile,
                'entry'    => $manifest['entry']['menus'],
                'warnings' => $closure['warnings'],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ], (int) ($opt['operator'] ?? 0));

        return [
            'file'     => $pkgFile,
            'name'     => $name,
            'code'     => $code,
            'version'  => $version,
            'size'     => is_file($pkgFile) ? (int) filesize($pkgFile) : 0,
            'signed'   => trim((string) ($manifest['signature'] ?? '')) !== '',
            'counts'   => $counts,
            'entry'    => $manifest['entry']['menus'],
            'tables'   => array_map(static fn(array $t): string => (string) $t['table_name'], $closure['tables']),
            'files'    => array_keys($files['map']),
            'warnings' => $closure['warnings'],
        ];
    }

    // ============================================================
    // 1b. 应用级包（A 层，P1：自包含骨架的整应用打包）
    // ============================================================

    /**
     * 打包**应用级包**（`type=application`：整应用交付）
     *
     * 与插件包（B 层）的差别只在"顶层范围"与"目标环境处理"（规划稿 §2）：
     *   · 入口 = 该应用**全部菜单**（不是勾选子集）；
     *   · 额外带 **应用声明**（name/app_dir/app_type/config）与 **应用骨架**（`skeleton/**`，
     *     来自 `app/sys/template/{admin,layadmin}` 蓝图）—— 客户环境不交付 sys/CLI 也没有这些骨架，
     *     包必须自带，安装时才能凭空建出一个可登录的应用目录；
     *   · 安装走 `installApplication()`（新建应用），落点是"另一个目录"，不是"往既有应用里加菜单"。
     *
     * @param $appId 源应用 ID
     * @param array $meta  code（必填）/ name / version / note
     * @param array $opt   out / sign / key / operator
     * @return array 打包结果摘要
     * @throws \RuntimeException 应用不存在 / app_type 不支持 / 骨架缺失 / 写包失败
     */
    public static function packApplication($appId, array $meta, array $opt = []): array
    {
        $app = self::appById($appId);
        if (!$app) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_app_missing_pre', '应用不存在: ') . $appId);
        }
        $appType = (int) $app['app_type'];
        $code    = self::normalizeCode((string) ($meta['code'] ?? $app['app_dir']));
        $name    = trim((string) ($meta['name'] ?? '')) ?: (string) $app['name'];
        $version = trim((string) ($meta['version'] ?? '1.0.0')) ?: '1.0.0';

        // ① 全部菜单（应用包 = 整应用；含分组与祖先链，交给同一套闭包收集）
        // 主键原生类型透传：`intval` 会把 26 位 ULID menu_id 压成 1 → 应用包菜单集合全错
        $menuIds = array_map(static fn($v) => is_int($v) ? $v : (string) $v,
            Db::name('menu')->where('app_id', $appId)->whereNull('delete_time')->column('menu_id'));
        if ($menuIds === []) {
            throw new \RuntimeException(sprintf(ui_lang('ui_pkgmsg_no_menus', '应用「%s」没有任何菜单，应用包无内容可打'), (string) $app['name']));
        }
        $closure = self::collectClosure($menuIds);

        // ② 骨架（客户环境没有蓝图，必须随包分发）
        $skeleton = self::collectSkeleton($appType);

        // ③ 代码产物
        $files = self::collectCodeFiles($closure);
        $closure['warnings'] = array_merge($closure['warnings'], $files['warnings']);

        $stage = self::packStageDir() . '/' . $code . '-' . $version . '-app-' . substr(md5((string) microtime(true)), 0, 8);
        self::mkDir($stage);

        $counts = [
            'menus'    => count($closure['menus']),
            'tables'   => count($closure['tables']),
            'actions'  => count($closure['actions']),
            'fields'   => count($closure['fields']),
            'files'    => count($files['map']),
            'skeleton' => count($skeleton['map']),
        ];

        $manifest = [
            'format'           => self::FORMAT,
            'format_version'   => self::FORMAT_VERSION,
            'type'             => self::TYPE_APPLICATION,
            'code'             => $code,
            'name'             => $name,
            'version'          => $version,
            'note'             => (string) ($meta['note'] ?? ''),
            'app_type'         => $appType,
            'target_app'       => '',              // 应用包安装时用 --app_dir 指定新目录名
            'skeleton_segment' => $skeleton['segment'],
            'app'              => [
                'name'     => (string) $app['name'],
                'app_dir'  => (string) $app['app_dir'],
                'app_type' => $appType,
                'domain'   => (string) ($app['domain'] ?? ''),
                'config'   => json_decode((string) ($app['config'] ?? ''), true) ?: [],
            ],
            'requires'         => self::normalizeRequires($meta['requires'] ?? []),
            'entry'            => ['menus' => array_values(array_map(
                static fn(array $m): string => (string) $m['_key'],
                $closure['menus']
            ))],
            'built_at'         => date('Y-m-d H:i:s'),
            'built_from'       => ['app_id' => $appId, 'app_dir' => (string) $app['app_dir']],
            'counts'           => $counts,
            'checksum'         => ['algorithm' => 'sha256', 'files' => []],
        ];

        // 快照（与插件包同一套 metadata 结构）
        foreach (self::META_FILES as $logical => $rel) {
            $rows = $closure[$logical === 'table_relation' ? 'relations' : $logical . 's'] ?? [];
            self::writePhpArray($stage . '/' . $rel, array_values($rows), $logical . ' 快照');
        }

        // 代码 + 骨架落包（骨架按 template/{seg}/ 的相对路径存 skeleton/ 下）
        foreach ($files['map'] as $rel => $abs) {
            $target = $stage . '/code/' . $rel;
            self::mkDir(dirname($target));
            if (@copy($abs, $target) === false) {
                throw new \RuntimeException(ui_lang('ui_pkgmsg_code_copy_pre', '代码文件复制失败: ') . $rel);
            }
            $manifest['checksum']['files']['code/' . $rel] = (string) hash_file('sha256', $target);
        }
        foreach ($skeleton['map'] as $rel => $abs) {
            $target = $stage . '/skeleton/' . $rel;
            self::mkDir(dirname($target));
            if (@copy($abs, $target) === false) {
                throw new \RuntimeException(ui_lang('ui_pkgmsg_skeleton_copy_pre', '骨架文件复制失败: ') . $rel);
            }
            $manifest['checksum']['files']['skeleton/' . $rel] = (string) hash_file('sha256', $target);
        }

        // P2 示例数据（应用包同样支持；显式开启才导）
        if (array_key_exists('with_data', $opt)) {
            $dataInfo = self::exportTableData(
                (array) $opt['with_data'],
                array_map(static fn(array $t): string => (string) $t['table_name'], $closure['tables']),
                $stage
            );
            foreach ($dataInfo['tables'] as $tName => $n) {
                $manifest['checksum']['files'][self::DATA_DIR . '/' . $tName . '.php']
                    = (string) hash_file('sha256', $stage . '/' . self::DATA_DIR . '/' . $tName . '.php');
            }
            $manifest['data'] = $dataInfo;
        }
        if (!empty($opt['sign'])) {
            $manifest['signature'] = self::signManifest($manifest, trim((string) ($opt['key'] ?? '')));
            $manifest['signed_at'] = date('Y-m-d H:i:s');
        }
        self::writePhpArray($stage . '/manifest.php', $manifest, '应用包清单 manifest');
        $outDir = trim((string) ($opt['out'] ?? ''));
        if ($outDir === '') {
            $outDir = self::runtimeRoot() . 'pack';
        }
        self::mkDir($outDir);
        $pkgFile = rtrim($outDir, '/\\') . '/' . $code . '-app-' . $version . '.' . self::EXT;
        self::zipDir($stage, $pkgFile);
        self::rmDir($stage);

        self::log([
            'package_code' => $code,
            'package_name' => $name,
            'version'      => $version,
            'type'         => self::TYPE_APPLICATION,
            'app_id'       => 0,
            'app_dir'      => (string) $app['app_dir'],
            'action'       => 'build',
            'status'       => 1,
            'menu_count'   => $counts['menus'],
            'table_count'  => $counts['tables'],
            'file_count'   => $counts['files'] + $counts['skeleton'],
            'detail_json'  => json_encode([
                'file' => $pkgFile, 'source_app_id' => $appId, 'skeleton' => $skeleton['segment'],
                'entry' => $manifest['entry']['menus'], 'warnings' => $closure['warnings'],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ], (int) ($opt['operator'] ?? 0));

        return [
            'file'     => $pkgFile,
            'code'     => $code,
            'name'     => $name,
            'version'  => $version,
            'size'     => is_file($pkgFile) ? (int) filesize($pkgFile) : 0,
            'signed'   => trim((string) ($manifest['signature'] ?? '')) !== '',
            'type'     => self::TYPE_APPLICATION,
            'app'      => $manifest['app'],
            'skeleton' => $skeleton['segment'],
            'counts'   => $counts,
            'entry'    => $manifest['entry']['menus'],
            'warnings' => $closure['warnings'],
        ];
    }

    /**
     * 收集应用骨架（`app/sys/template/{admin|layadmin}` 整目录）
     *
     * 交付边界带来的必然设计：客户环境**不交付 `app/sys/`**，蓝图模板自然也不在 ——
     * 所以应用包必须把骨架打进包内，安装时才能在新目录里凭空生出 `Admin.php`/`Login.php`/
     * `view/common/_container.html` 这些"框架件"（它们不在 cd_menu 里，不会被菜单快照覆盖）。
     *
     * @return array{segment:string,map:array<string,string>} map = 相对骨架根 => 绝对路径
     */
    private static function collectSkeleton(int $appType): array
    {
        $segment = match ($appType) {
            1       => 'admin',
            3       => 'layadmin',
            default => '',
        };
        if ($segment === '') {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_app_type_only', '应用包暂只支持后台类应用（app_type=1 admin / 3 layadmin）'));
        }
        $dir = str_replace('\\', '/', rtrim((string) root_path(), '/\\')) . '/app/sys/template/' . $segment;
        if (!is_dir($dir)) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_blueprint_pre', '应用骨架蓝图缺失：app/sys/template/') . $segment
                . '（打包应用包需要完整的开发工具台环境）');
        }
        $map = [];
        foreach (self::listFilesAbs($dir) as $abs) {
            $map[ltrim(substr($abs, strlen($dir)), '/')] = $abs;
        }
        ksort($map);
        return ['segment' => $segment, 'map' => $map];
    }

    // ============================================================
    // 2. 依赖闭包收集（打包侧核心算法，规划稿 §4）
    // ============================================================

    /**
     * 收集「菜单集合 → 依赖闭包」
     *
     * 规则（规划稿 §4）：
     *   · 选中菜单 + （选中 group 菜单的）全部后代 + 祖先 group 链（保留侧栏层级）；
     *   · 菜单引用的 cd_field → cd_fieldset（物理列）→ cd_table；
     *   · 表关系 cd_table_relation（含 pivot 表）；
     *   · 动作含父动作闭包（补齐分组/父按钮，否则按钮渲染不出来）。
     *
     * @param array $menuIds 勾选菜单 ID
     * @return array{app:array,menus:array,actions:array,fields:array,tables:array,fieldsets:array,relations:array,warnings:array}
     * @throws \RuntimeException 菜单不存在 / 跨应用 / 未支持的引用（virtual / 关联实体 / sql_query）
     */
    public static function collectClosure(array $menuIds): array
    {
        // 主键原生类型透传：`intval` 会把 26 位 ULID menu_id 压成 1 → 打进包的菜单集合全错
        $menuIds = array_values(array_unique(array_filter(
            array_map(static fn($v) => is_int($v) ? $v : trim((string) $v), $menuIds),
            static fn($v) => $v !== 0 && $v !== '0' && $v !== '' && $v !== null
        )));
        $warnings = [];
        $menus = [];   // menu_id => row

        foreach ($menuIds as $id) {
            $row = Db::name('menu')->where('menu_id', $id)->whereNull('delete_time')->find();
            if (!$row) {
                throw new \RuntimeException(ui_lang('ui_pkgmsg_menu_missing_pre', '菜单不存在或已删除: ') . $id);
            }
            $menus[$id] = $row;
            if ((string) $row['menu_type'] === 'group') {
                foreach (self::descendantMenus($id) as $d) {
                    $menus[(string) $d['menu_id']] = $d;
                }
            }
        }

        // 祖先 group 链（侧栏层级必须完整，否则装完菜单挂不上）
        // ⚠️ 不得 `(int) $pid`（2026-09-24）：主键可为 ULID，强转会把父级压成 0 →
        // 祖先链整体断掉、包里漏掉容器菜单。改按"原始值 + 空判定"。
        foreach (array_keys($menus) as $id) {
            $pid   = $menus[$id]['pid'] ?? null;
            $guard = 0;
            while (!empty($pid) && $guard++ < 30) {
                if (isset($menus[$pid])) {
                    $pid = $menus[$pid]['pid'] ?? null;
                    continue;
                }
                $row = Db::name('menu')->where('menu_id', $pid)->whereNull('delete_time')->find();
                if (!$row) {
                    break;
                }
                $menus[$pid] = $row;
                $pid = $row['pid'] ?? null;
            }
        }

        // 应用一致性：一个包只能来自同一个应用（跨应用 = 两个包或人工决策）
        // ⚠️ 返回类型不得写 `: int`（2026-09-24）：**声明即强转** —— 函数体里返回 (string) 也会被压回 int，
        // ULID app_id 全部变 1 → 跨应用校验失效（不同应用被判成同一个）
        $appIds = array_values(array_unique(array_map(static fn(array $m): string => (string) $m['app_id'], $menus)));
        if (count($appIds) > 1) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_cross_app', '勾选的菜单跨多个应用，请只勾选同一个应用的菜单（跨应用公共表由依赖闭包自动携带）'));
        }
        // 主键原生类型透传：app_id 可为 ULID 串（`(int)` 压成 1 → appById 查不到 → 打包直接报"应用不存在: 1"）
        $appId  = (string) ($appIds[0] ?? '');
        $appRow = self::appById($appId);
        if (!$appRow) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_menu_app_missing', '菜单所属应用不存在: ') . $appId);
        }

        // ── 菜单快照：pid → 逻辑键 ──
        $menuKeys = [];
        foreach ($menus as $id => $row) {
            $menuKeys[$id] = self::menuKey($row);
        }
        $menuRows = [];
        foreach ($menus as $id => $row) {
            $r = self::stripIds($row, self::META_TABLES['menu']);
            $pid = $row['pid'] ?? null;   // 不得 (int)：主键可为 ULID（2026-09-24）
            $r['_key']        = $menuKeys[$id];
            $r['_parent_key'] = (!empty($pid) && isset($menuKeys[$pid])) ? $menuKeys[$pid] : '';
            // table_id 是 cd_table 自增 ID → 换成表名（目标库 ID 必不相同）
            $r['_table_name'] = '';
            if (!empty($row['table_id'])) {
                $t = Db::name('table')->where('id', (string) $row['table_id'])->find();
                if ($t) {
                    $r['_table_name'] = (string) $t['table_name'];
                }
            }
            unset($r['table_id']);
            $menuRows[] = $r;
        }

        // ── 动作（含父动作闭包）──
        $menuIdList = array_keys($menus);
        $actions = Db::name('action')->whereIn('menu_id', $menuIdList)->whereNull('delete_time')->select()->toArray();
        $byId = [];
        // ⚠️ 数组键不得 `(int)`（2026-09-24）：主键可为 ULID，强转会把所有行塌缩到键 0。
        // 用 (string) 对两种主键都安全（PHP 会把纯数字字符串键规范化为 int 键，旧行为不变）。
        foreach ($actions as $a) {
            $byId[(string) $a['id']] = $a;
        }
        // 父动作向上闭包（父不在本菜单内也要补：分组容器/继承按钮）
        foreach ($actions as $a) {
            $pid   = $a['parent_id'] ?? null;
            $guard = 0;
            while (!empty($pid) && $guard++ < 30) {
                if (isset($byId[$pid])) {
                    $pid = $byId[$pid]['parent_id'] ?? null;
                    continue;
                }
                $p = Db::name('action')->where('id', $pid)->find();
                if (!$p) {
                    break;
                }
                $byId[$pid] = $p;
                // 父动作的菜单若不在包内，则补菜单（否则父动作无处可挂）
                $pMenuId = (string) $p['menu_id'];
                if (!isset($menus[$pMenuId])) {
                    $pm = Db::name('menu')->where('menu_id', $pMenuId)->whereNull('delete_time')->find();
                    if ($pm) {
                        $menus[$pMenuId] = $pm;
                        $menuKeys[$pMenuId] = self::menuKey($pm);
                        $r = self::stripIds($pm, self::META_TABLES['menu']);
                        $r['_key'] = $menuKeys[$pMenuId];
                        $r['_parent_key'] = '';
                        $r['_table_name'] = '';
                        unset($r['table_id']);
                        $menuRows[] = $r;
                    }
                }
                $pid = $p['parent_id'] ?? null;
            }
        }
        $actionById = $byId;
        $actionKeys = [];
        foreach ($actionById as $aid => $a) {
            $actionKeys[$aid] = $menuKeys[(string) $a['menu_id']] . '#' . (string) $a['action_name'];
        }
        $actionRows = [];
        $sqlQueryTableNames = [];   // 动作虚拟表数据源引用的表名（稍后并入闭包）
        foreach ($actionById as $aid => $a) {
            $r = self::stripIds($a, self::META_TABLES['action']);
            $pid = $a['parent_id'] ?? null;
            $r['_key']         = $actionKeys[$aid];
            $r['_menu_key']    = $menuKeys[(string) $a['menu_id']];
            $r['_parent_key']  = (!empty($pid) && isset($actionKeys[$pid])) ? $actionKeys[$pid] : '';
            // 虚拟表数据源（sql_query 存的是 cd_table.id）→ 翻译成表名逻辑键（P2，2026-09-20）
            $r['_sql_query_table'] = '';
            if (!empty($a['sql_query'])) {
                $t = Db::name('table')->where('id', (string) $a['sql_query'])->find();   // 主键可为 ULID（2026-09-24）
                if ($t) {
                    $r['_sql_query_table'] = (string) $t['table_name'];
                    $sqlQueryTableNames[$r['_sql_query_table']] = true;
                } else {
                    $warnings[] = sprintf('动作「%s」的 sql_query 指向的表已不存在，安装时该动作的数据源置空',
                        (string) $a['action_name']);
                }
            }
            unset($r['parent_id'], $r['sql_query']);
            $actionRows[] = $r;
        }

        // ── 字段（fieldset_id / sub_relation_id → 逻辑键）──
        $fields = Db::name('field')->whereIn('menu_id', array_keys($menus))->whereNull('delete_time')->select()->toArray();
        $fieldRows = [];
        foreach ($fields as $f) {
            $r = self::stripIds($f, self::META_TABLES['field']);
            $r['_menu_key'] = $menuKeys[(string) $f['menu_id']] ?? '';
            $r['_fieldset_key'] = '';
            if (!empty($f['fieldset_id'])) {
                $fs = Db::name('fieldset')->where('id', (string) $f['fieldset_id'])->find();
                if ($fs) {
                    $t = Db::name('table')->where('id', (string) $fs['table_id'])->find();
                    if ($t) {
                        $r['_fieldset_key'] = (string) $t['table_name'] . '.' . (string) $fs['field'];
                    }
                }
            }
            // 子表关系（sub_relation_id 存 cd_table_relation.id）→ 翻译成关联逻辑键（P2，2026-09-20）
            $r['_relation_key'] = '';
            if (!empty($f['sub_relation_id'])) {
                $rel = Db::name('table_relation')->where('id', (string) $f['sub_relation_id'])->find();
                if ($rel) {
                    $r['_relation_key'] = self::relationKey($rel);
                } else {
                    $warnings[] = sprintf('字段「%s」的子表关系记录已不存在，安装时该配置置空', (string) $f['field']);
                }
            }
            unset($r['fieldset_id'], $r['sub_relation_id']);
            $fieldRows[] = $r;
        }

        // ── 表：菜单 table_id ∪ 字段所属表 ∪ 关联涉及表 ──
        $tableIds = [];
        foreach ($menus as $row) {
            if (!empty($row['table_id'])) {
                $tableIds[(string) $row['table_id']] = true;
            }
        }
        foreach ($fields as $f) {
            if (!empty($f['fieldset_id'])) {
                $fs = Db::name('fieldset')->where('id', (string) $f['fieldset_id'])->find();
                if ($fs) {
                    $tableIds[(string) $fs['table_id']] = true;
                }
            }
        }
        // 关联涉及的表（用表名找 cd_table）
        $relations = [];
        if ($tableIds !== []) {
            $relations = Db::name('table_relation')->whereIn('table_id', array_keys($tableIds))
                ->whereNull('delete_time')->select()->toArray();
        }
        foreach ($relations as $rel) {
            foreach (['main_table', 'sub_table', 'pivot_table'] as $col) {
                $name = trim((string) ($rel[$col] ?? ''));
                if ($name === '') {
                    continue;
                }
                $t = Db::name('table')->where('table_name', $name)->whereNull('delete_time')->find();
                if ($t) {
                    $tableIds[(string) $t['id']] = true;
                } else {
                    $warnings[] = "关联引用的表「{$name}」在 cd_table 中不存在，已跳过（安装后该关联会缺表）";
                }
            }
        }
        // 关联实体（fieldset.source_table_id）引用的表也要进闭包（P2）
        $srcTableIds = $tableIds === [] ? [] : Db::name('fieldset')->whereIn('table_id', array_keys($tableIds))
            ->where('source_table_id', '>', 0)->whereNull('delete_time')->column('source_table_id');
        foreach ($srcTableIds as $sid) {
            // 主键原生类型透传（2026-09-24）：$tableIds 的键一律字符串（ULID 不得 `(int)` 压成 1）
            $tableIds[(string) $sid] = true;
        }

        // 动作虚拟表数据源（sql_query）引用的表也要进闭包（P2）——否则安装时映射不到新 id，数据源被置空
        foreach (array_keys($sqlQueryTableNames ?? []) as $sqName) {
            $sqRow = Db::name('table')->where('table_name', $sqName)->whereNull('delete_time')->find();
            if ($sqRow) {
                $tableIds[(string) $sqRow['id']] = true;
            } else {
                $warnings[] = "动作虚拟表数据源引用的表「{$sqName}」不在 cd_table 中（安装后该动作数据源置空）";
            }
        }

        $tableRows = [];
        if ($tableIds !== []) {
            $tableRows = Db::name('table')->whereIn('id', array_keys($tableIds))->whereNull('delete_time')->select()->toArray();
        }
        // 虚拟表（table_type=virtual）自 P2 起**允许**打包：它没有物理表，只有 query_sql 文本；
        // 安装时只写 cd_table（不建物理表），预检阶段校验 query_sql 引用的表是否存在。
        foreach ($tableRows as $t) {
            if ((string) $t['table_type'] === 'virtual' && trim((string) ($t['query_sql'] ?? '')) === '') {
                $warnings[] = sprintf('虚拟表「%s」没有 query_sql（安装后该视图无数据源）', (string) $t['table_name']);
            }
        }
        // virtual 表的 query_sql 引用到的表也要进闭包（否则客户环境缺表 → 视图报错）
        $inClosure = [];
        foreach ($tableRows as $t) {
            $inClosure[(string) $t['table_name']] = true;
        }
        $addedByVirtual = false;
        foreach ($tableRows as $t) {
            if ((string) $t['table_type'] !== 'virtual') {
                continue;
            }
            foreach (self::referencedTables((string) ($t['query_sql'] ?? '')) as $refName) {
                if ($refName === (string) $t['table_name'] || isset($inClosure[$refName])) {
                    continue;
                }
                $refRow = Db::name('table')->where('table_name', $refName)->whereNull('delete_time')->find();
                if ($refRow) {
                    $tableIds[(string) $refRow['id']] = true;
                    $inClosure[$refName] = true;
                    $addedByVirtual = true;
                } else {
                    $warnings[] = "虚拟表 query_sql 引用的表「{$refName}」不在 cd_table 中（安装后该视图可能报错）";
                }
            }
        }
        if ($addedByVirtual) {
            $tableRows = Db::name('table')->whereIn('id', array_keys($tableIds))->whereNull('delete_time')->select()->toArray();
        }

        // ── 字段集：包内所有表的完整列定义（不只是菜单用到的字段）──
        // ⚠️ 返回类型不得写 `: int`（同 appIds 说明）：ULID table_id 全变 1 → 字段集查询落到别的表
        $tableIdList = array_map(static fn(array $t): string => (string) $t['id'], $tableRows);
        $fieldsets = $tableIdList === [] ? [] : Db::name('fieldset')->whereIn('table_id', $tableIdList)
            ->whereNull('delete_time')->select()->toArray();
        $tableNameById = [];
        foreach ($tableRows as $t) {
            $tableNameById[(string) $t['id']] = (string) $t['table_name'];
        }
        $fieldsetRows = [];
        foreach ($fieldsets as $fs) {
            $r = self::stripIds($fs, self::META_TABLES['fieldset']);
            $r['_table_name'] = $tableNameById[(string) $fs['table_id']] ?? '';
            // 关联实体（source_table_id/source_field_id）：翻译成 (表名) 与 (表名,字段) 逻辑键（P2）
            $r['_source_table_name'] = '';
            if (!empty($fs['source_table_id'])) {
                $st = Db::name('table')->where('id', (string) $fs['source_table_id'])->find();
                if ($st) {
                    $r['_source_table_name'] = (string) $st['table_name'];
                }
            }
            $r['_source_field_key'] = '';
            if (!empty($fs['source_field_id'])) {
                $sf = Db::name('fieldset')->where('id', (string) $fs['source_field_id'])->find();
                if ($sf) {
                    $stt = Db::name('table')->where('id', (string) $sf['table_id'])->find();
                    if ($stt) {
                        $r['_source_field_key'] = (string) $stt['table_name'] . '.' . (string) $sf['field'];
                    }
                }
            }
            unset($r['table_id'], $r['source_table_id'], $r['source_field_id']);
            $fieldsetRows[] = $r;
        }

        // ── 关联快照（table_id → _table_name）──
        $relationRows = [];
        foreach ($relations as $rel) {
            $r = self::stripIds($rel, self::META_TABLES['table_relation']);
            $r['_table_name'] = $tableNameById[(string) $rel['table_id']] ?? '';
            $r['_key']        = self::relationKey($rel);
            unset($r['table_id']);
            $relationRows[] = $r;
        }

        // 表快照（踢掉自增主键；connect 保留）
        $tableSnapshots = [];
        foreach ($tableRows as $t) {
            $tableSnapshots[] = self::stripIds($t, self::META_TABLES['table']);
        }

        return [
            'app'       => [
                'app_id'   => $appId,
                'app_dir'  => (string) $appRow['app_dir'],
                'app_type' => (int) $appRow['app_type'],
                'name'     => (string) $appRow['name'],
            ],
            'menus'     => $menuRows,
            'actions'   => $actionRows,
            'fields'    => $fieldRows,
            'tables'    => $tableSnapshots,
            'fieldsets' => $fieldsetRows,
            'relations' => $relationRows,
            'warnings'  => $warnings,
        ];
    }

    /**
     * 打包前的"预览"摘要（sys 弹窗展示依赖闭包用；不落盘不报错，异常转成 string 返回）
     *
     * @return array{ok:bool,msg:string,menus:array,tables:array,actions:int,fields:int,fieldsets:int,files:int,warnings:array}
     */
    public static function preview(array $menuIds): array
    {
        try {
            $closure = self::collectClosure($menuIds);
        } catch (\Throwable $e) {
            return ['ok' => false, 'msg' => $e->getMessage(), 'menus' => [], 'tables' => [], 'actions' => 0, 'fields' => 0, 'fieldsets' => 0, 'files' => 0, 'warnings' => []];
        }
        $files = self::collectCodeFiles($closure);

        return [
            'ok'        => true,
            'msg'       => '',
            'app'       => $closure['app'],
            'menus'     => array_map(static fn(array $m): array => [
                'key'   => (string) $m['_key'],
                'title' => (string) $m['title'],
                'type'  => (string) $m['menu_type'],
            ], $closure['menus']),
            'tables'    => array_map(static fn(array $t): string => (string) $t['table_name'], $closure['tables']),
            'actions'   => count($closure['actions']),
            'fields'    => count($closure['fields']),
            'fieldsets' => count($closure['fieldsets']),
            'files'     => array_keys($files['map']),
            'warnings'  => array_merge($closure['warnings'], $files['warnings']),
        ];
    }

    // ============================================================
    // 3. 代码文件收集（约定路径 + 存在性判定）
    // ============================================================

    /**
     * 收集依赖闭包对应的生成产物文件（相对项目根 => 绝对路径）
     *
     * 路径规则来自生成器约定（`app/sys/builder/business/*`）：
     *   · 数据层：`extend/data/model/{Studly}.php`、`extend/data/service/{Studly}Service.php`
     *   · 业务层：`app/{app_dir}/controller/{Controller}.php`（controller_name 可含 `System/` 之类子目录）
     *             `app/{app_dir}/service|validate/{末段}*.php`、`app/{app_dir}/view/{目录段}/{lcfirst(末段)}/**`
     * 候选路径逐一探测，命中即收 —— 猜不到的路径不会误收（宁少不多，缺失进 warnings）。
     *
     * @return array{map:array<string,string>,warnings:array<int,string>}
     */
    private static function collectCodeFiles(array $closure): array
    {
        $appDir = (string) $closure['app']['app_dir'];
        $root   = rtrim((string) root_path(), '/\\');
        $map    = [];
        $warnings = [];

        $add = static function (string $rel) use (&$map, &$warnings, $root): void {
            $rel = str_replace('\\', '/', ltrim($rel, '/'));
            $abs = $root . '/' . $rel;
            if (is_file($abs)) {
                $map[$rel] = $abs;
            }
        };

        // ① 数据层 + 业务层模型/服务（类名走生成器**唯一命名入口**的口径：默认连接 = `Studly(表名)`，
        //    非默认连接 = `Studly(连接名)+Studly(表名)`）
        //    ⚠️ 必须带 connect（2026-10-05 多库收口）：原先按裸表名拼路径，**非默认连接表的产物静默漏出包**
        //    （`$add()` 仅 `is_file()` 为真才收录 → 漏文件没有任何提示）。
        //    规则用 `base\TableNaming::className()` —— `extend/` 不得引用 `app\sys\`（交付边界 R5）。
        foreach ($closure['tables'] as $t) {
            $studly = \base\TableNaming::className(
                (string) $t['table_name'],
                (string) ($t['connect'] ?? '')
            );
            $add('extend/data/model/' . $studly . '.php');
            $add('extend/data/service/' . $studly . 'Service.php');
            $add('app/' . $appDir . '/model/' . $studly . '.php');
            $add('app/' . $appDir . '/service/' . $studly . 'Service.php');
        }

        // ② 业务层（菜单 → 控制器 / 验证器 / 视图目录）
        foreach ($closure['menus'] as $m) {
            $ctrl = trim((string) ($m['controller_name'] ?? ''));
            if ($ctrl === '' || $ctrl === '-') {
                continue; // 分组 / 纯链接菜单：无控制器产物
            }
            $ctrl = str_replace('\\', '/', $ctrl);
            $add('app/' . $appDir . '/controller/' . $ctrl . '.php');
            $add('app/' . $appDir . '/validate/' . $ctrl . '.php');

            // 视图目录：整目录收集（`app/{app}/view/{目录段原样}/{snake(末段)}/`）
            $viewDir = 'app/' . $appDir . '/view/' . self::viewDirOf($ctrl);
            foreach (self::scanDir($root . '/' . $viewDir) as $rel) {
                $map[$rel] = $root . '/' . $rel;
            }
        }

        if ($map === [] && $closure['menus'] !== []) {
            $warnings[] = '未收集到任何代码文件（仅打包元数据）；安装后需人工补齐控制器与视图';
        }

        ksort($map);
        return ['map' => $map, 'warnings' => $warnings];
    }

    /** 递归列出目录下的**文件绝对路径**（统一 '/'，按路径排序保证可复现） */
    private static function listFilesAbs(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $out = [];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $file) {
            /** @var \SplFileInfo $file */
            if ($file->isFile()) {
                $out[] = str_replace('\\', '/', $file->getPathname());
            }
        }
        sort($out);
        return $out;
    }

    /** 递归列出目录下的文件（返回**相对项目根**路径，跳过隐藏文件） */
    private static function scanDir(string $dir): array
    {
        $root = str_replace('\\', '/', rtrim((string) root_path(), '/\\'));
        $out  = [];
        foreach (self::listFilesAbs($dir) as $abs) {
            if (!str_starts_with($abs, $root . '/')) {
                continue; // 目录不在项目内（如 runtime 备份目录）→ 由调用方用绝对路径处理
            }
            $rel = ltrim(substr($abs, strlen($root)), '/');
            if ($rel === '' || str_contains($rel, '/.')) {
                continue;
            }
            $out[] = $rel;
        }
        return $out;
    }

    // ============================================================
    // 4. 包读取与预检（安装侧）
    // ============================================================

    /**
     * 接收一个包文件：解包到 `runtime/pkg/` 并做预检（**不写库、不落代码**）
     *
     * @param string $pkgFile 上传的 .gtpkg 绝对路径
     * @param $appId   目标应用 ID（0=不校验应用类型）
     * @return array 预检报告 + staging key（供 install 使用）
     * @throws \RuntimeException 解包失败 / manifest 非法
     */
    public static function inspect(string $pkgFile, $appId = 0, string $targetAppDir = ''): array
    {
        if (!is_file($pkgFile)) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_pkg_missing_pre', '包文件不存在: ') . $pkgFile);
        }
        $key = self::normalizeCode((string) pathinfo($pkgFile, PATHINFO_FILENAME)) . '-' . date('YmdHis') . '-' . substr(md5($pkgFile . microtime()), 0, 6);
        $stage = self::pkgRoot() . '/' . $key;
        self::rmDir($stage);
        self::mkDir($stage);

        self::unzip($pkgFile, $stage);

        $manifest = self::readManifest($stage);
        $report   = self::precheck($stage, $manifest, $appId, $targetAppDir);

        $report['staging']  = $key;
        $report['manifest'] = $manifest;

        // 上传/预检留痕
        self::log([
            'package_code' => (string) $manifest['code'],
            'package_name' => (string) $manifest['name'],
            'version'      => (string) $manifest['version'],
            'type'         => (string) $manifest['type'],
            'app_id'       => $appId,
            'app_dir'      => '',
            'action'       => 'upload',
            'status'       => $report['ok'] ? 1 : 0,
            'menu_count'   => (int) ($manifest['counts']['menus'] ?? 0),
            'table_count'  => (int) ($manifest['counts']['tables'] ?? 0),
            'file_count'   => (int) ($manifest['counts']['files'] ?? 0),
            'detail_json'  => json_encode($report['items'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ], 0);

        return $report;
    }

    /**
     * 预检（不写库、不落代码）：格式 / 环境 / 依赖 / 冲突 / 目标应用
     *
     * @param string $stage         解包目录
     * @param array  $manifest      包清单
     * @param $appId         目标应用（插件包用；应用包传 0）
     * @param string $targetAppDir  目标应用目录（应用包安装时=将要新建的目录名）——
     *                              文件冲突/跨应用重写提示都按它算，否则会拿**源应用**目录误报冲突
     *                              （2026-09-20 实测：装应用包时提示"app/train/controller/Config.php 已受保护"）
     * @return array{ok:bool,items:array,summary:array,plan:array}
     */
    public static function precheck(string $stage, array $manifest, $appId = 0, string $targetAppDir = ''): array
    {
        $items = [];
        $push  = static function (string $level, string $scope, string $text) use (&$items): void {
            $items[] = ['level' => $level, 'scope' => $scope, 'text' => $text];
        };

        // ① 格式与版本
        if ((string) ($manifest['format'] ?? '') !== self::FORMAT) {
            $push('error', 'format', '不是 gtsys 扩展包（manifest.format 缺失或不为 ' . self::FORMAT . '）');
        }
        if ((int) ($manifest['format_version'] ?? 0) > self::FORMAT_VERSION) {
            $push('error', 'format', '包格式版本高于本系统支持（包 ' . (int) $manifest['format_version'] . ' > 系统 ' . self::FORMAT_VERSION . '），请升级系统');
        }
        $type = (string) ($manifest['type'] ?? '');
        if (!in_array($type, [self::TYPE_PLUGIN, self::TYPE_APPLICATION], true)) {
            $push('error', 'format', '未知的包类型: ' . $type);
        }
        if (trim((string) ($manifest['code'] ?? '')) === '') {
            $push('error', 'format', '包标识 code 为空');
        }
        if ((string) ($manifest['type'] ?? '') === self::TYPE_APPLICATION) {
            $push('ok', 'format', sprintf(
                '应用级包（type=application，骨架段 %s）：安装时用 --app_dir=<新目录> 新建应用，不往既有应用里加菜单',
                (string) ($manifest['skeleton_segment'] ?? '?')
            ));
            if ((int) ($manifest['app_type'] ?? 0) === 0) {
                $push('error', 'format', '应用包缺少 app_type（无法判定目标应用类型与骨架段）');
            }
        }

        // ①′ 签名校验（P1，2026-09-20）：包带签名且环境有公钥 → 硬校验；环境强制签名（app config
        //     package_require_signature=1）时，未签名/验签失败一律 error 拒绝安装
        $policy = self::signaturePolicy($appId);
        $sig    = trim((string) ($manifest['signature'] ?? ''));
        if ($sig !== '') {
            if (trim($policy['public_key']) === '') {
                $push($policy['required'] ? 'error' : 'warn', 'sign',
                    '包已签名，但目标环境未配置公钥（`runtime/package-key/public.pem` 或应用 config `package_public_key`），无法验签');
            } elseif (self::verifyManifestSignature($manifest, $policy['public_key'])) {
                $push('ok', 'sign', '签名校验通过（RSA-SHA256，覆盖清单与全部代码文件哈希）');
            } else {
                $push('error', 'sign', '签名校验失败：包内容与签名不匹配（可能被篡改或公钥不匹配）');
            }
        } elseif ($policy['required']) {
            $push('error', 'sign', '目标环境要求扩展包必须签名（app config `package_require_signature=1`），但本包未签名');
        } else {
            $push('warn', 'sign', '包未签名（目标环境未强制签名；生产交付建议 `pack plugin --sign`）');
        }

        // ② 环境
        if (!class_exists('ZipArchive')) {
            $push('error', 'env', 'PHP 未启用 zip 扩展，无法解包');
        }
        $root = rtrim((string) root_path(), '/\\');
        foreach (['app', 'extend'] as $d) {
            if (!is_dir($root . '/' . $d) || !is_writable($root . '/' . $d)) {
                $push('warn', 'env', "目录 {$d}/ 不可写：代码文件将无法落盘（可仅安装元数据）");
            }
        }

        // ③ 目标应用（主键判存在统一走 has_id()，2026-09-26）
        $app = has_id($appId) ? self::appById($appId) : null;
        if (has_id($appId) && !$app) {
            $push('error', 'target', "目标应用不存在: {$appId}");
        }
        if ($app) {
            $pkgAppType = (int) ($manifest['app_type'] ?? 0);
            if ($pkgAppType > 0 && $pkgAppType !== (int) $app['app_type']) {
                $push('error', 'target', sprintf('应用类型不匹配：包要求 app_type=%d，目标应用「%s」是 %d', $pkgAppType, (string) $app['name'], (int) $app['app_type']));
            }
            $targetApp = trim((string) ($manifest['target_app'] ?? ''));
            if ($targetApp !== '' && $targetApp !== (string) $app['app_dir']) {
                $push('error', 'target', "包限定了目标应用（{$targetApp}），与当前应用（{$app['app_dir']}）不符");
            }
            $push('ok', 'target', sprintf('目标应用：%s（%s）', (string) $app['name'], (string) $app['app_dir']));
        }

        // ④ 依赖
        foreach ((array) ($manifest['requires'] ?? []) as $req) {
            $rCode = (string) ($req['code'] ?? '');
            $rVer  = (string) ($req['version'] ?? '');
            if ($rCode === '' || $rCode === (string) ($manifest['code'] ?? '')) {
                continue;
            }
            $installed = self::installedVersion($rCode, $appId);
            if ($installed === '') {
                $push('error', 'depend', "缺少依赖包：{$rCode}（要求 {$rVer}）");
                continue;
            }
            if ($rVer !== '' && !self::versionSatisfies($installed, $rVer)) {
                $push('error', 'depend', "依赖版本不满足：{$rCode} 已装 {$installed}，要求 {$rVer}");
            } else {
                $push('ok', 'depend', "依赖满足：{$rCode} {$installed}");
            }
        }

        // ④′ 升级/降级提示（P1，2026-09-20）：决策在 install() 里落，这里先上屏让人一眼看到
        //      "这是首次安装、还是升级、还是会因降级被拒"
        $pkgCode = (string) ($manifest['code'] ?? '');
        if ($app && $pkgCode !== '') {
            $inst = self::installedInfo($pkgCode, $appId);
            if ($inst['installed']) {
                $cmp = version_compare((string) ($manifest['version'] ?? '0'), (string) $inst['version']);
                if ($cmp > 0) {
                    $push('ok', 'upgrade', sprintf(
                        '检测到已装 %s v%s → 本次为**升级**安装（差异：新增/收敛包内对象，不删除包外对象）',
                        $pkgCode, $inst['version']
                    ));
                } elseif ($cmp < 0) {
                    $push('warn', 'upgrade', sprintf(
                        '包版本 v%s 低于目标环境已装 v%s：安装会被拒绝（确需降级须显式放行 --allow-downgrade）',
                        (string) ($manifest['version'] ?? ''), $inst['version']
                    ));
                } else {
                    $push('ok', 'upgrade', sprintf('同版本（v%s）重装：幂等更新，不产生重复菜单', $inst['version']));
                }
            }
        }

        // ⑤ 冲突扫描 + 安装计划
        $plan = ['menus_new' => [], 'menus_update' => [], 'tables_new' => [], 'tables_reuse' => [], 'files_new' => [], 'files_conflict' => [], 'files_protected' => []];
        $appDir       = $app ? (string) $app['app_dir'] : self::safeAppDirOrEmpty($targetAppDir);
        $srcAppDir    = (string) ($manifest['built_from']['app_dir'] ?? '');
        $targetAppDir = $appDir !== '' ? $appDir : $srcAppDir;
        if ($appDir !== '' && $srcAppDir !== '' && $srcAppDir !== $appDir) {
            $push('ok', 'target', sprintf('跨应用安装：包内 app/%s/** 将落盘为 app/%s/**（含命名空间重写）', $srcAppDir, $appDir));
        }

        foreach ((array) self::readMeta($stage, 'menu') as $m) {
            $key   = (string) ($m['_key'] ?? '');
            $ctrl  = (string) ($m['controller_name'] ?? '');
            $title = (string) ($m['title'] ?? '');
            $found = 0;
            if ($app && $ctrl !== '' && $ctrl !== '-') {
                $row = Db::name('menu')->where('app_id', $appId)->where('controller_name', $ctrl)
                    ->where('menu_type', '<>', 'group')->whereNull('delete_time')->find();
                $found = $row ? (string) $row['menu_id'] : 0;
            }
            if ($found > 0) {
                $plan['menus_update'][] = ['key' => $key, 'title' => $title, 'menu_id' => $found];
            } else {
                $plan['menus_new'][] = ['key' => $key, 'title' => $title];
            }
            // 同名菜单提示（不阻断：同名不等于冲突，仅提示）
            if ($app && $title !== '') {
                $same = Db::name('menu')->where('app_id', $appId)->where('title', $title)->whereNull('delete_time')->find();
                if ($same && !$found) {
                    $push('warn', 'conflict', sprintf('菜单标题「%s」在目标应用中已存在（menu_id=%s），将新建同名菜单', $title, (string) $same['menu_id']));
                }
            }
        }

        foreach ((array) self::readMeta($stage, 'table') as $t) {
            $name    = (string) ($t['table_name'] ?? '');
            $connect = self::resolveConnect((string) ($t['connect'] ?? ''));
            $exist   = Db::name('table')->where('table_name', $name)->where('connect', $connect)->find();
            if ($exist) {
                $plan['tables_reuse'][] = $name;
                $push('ok', 'conflict', "数据表已存在，复用并补齐列：{$name}");
            } else {
                $plan['tables_new'][] = $name;
            }
        }

        foreach ((array) self::packageFiles($stage) as $rawRel) {
            $rel = self::mapCodePath($rawRel, $srcAppDir, $targetAppDir);
            $abs = $root . '/' . $rel;
            if (!is_file($abs)) {
                $plan['files_new'][] = $rel;
                continue;
            }
            $content = (string) @file_get_contents($abs);
            if (str_contains($content, '@gen:protected')) {
                $plan['files_protected'][] = $rel;
                $push('warn', 'conflict', "目标文件受整文件保护（@gen:protected），本次跳过：{$rel}");
            } elseif (hash('sha256', $content) === hash('sha256', self::packageFileContent($stage, $rawRel, $srcAppDir, $targetAppDir))) {
                // 内容一致：无事发生
            } else {
                $plan['files_conflict'][] = $rel;
                $push('warn', 'conflict', "目标文件已存在且内容不同（默认保留客户版本）：{$rel}");
            }
        }

        // ⑤′ 示例数据提示（P2）：包内有数据但**默认不导入**，安装时加 --import-data 才生效
        $dataTables = self::packageDataTables($stage);
        if ($dataTables !== []) {
            $push('ok', 'data', sprintf(
                '包内含示例数据（%d 张表：%s）——安装时加 --import-data[=表名] 才会导入，默认不动数据',
                count($dataTables),
                implode('、', array_slice($dataTables, 0, 6)) . (count($dataTables) > 6 ? '…' : '')
            ));
        }

        $summary = ['ok' => 0, 'warn' => 0, 'error' => 0];
        foreach ($items as $it) {
            $summary[$it['level']]++;
        }

        return [
            'ok'      => $summary['error'] === 0,
            'items'   => $items,
            'summary' => $summary,
            'plan'    => $plan,
        ];
    }

    // ── 日志 / 历史 / 回滚 ──────────────────────────────────────

    /** 写入 cd_package_log（返回日志 ID） */
    public static function log(array $data, $operator = 0): int|string
    {
        $now  = time();
        $data = array_merge($data, [
            'operator'    => $operator,
            'create_time' => $now,
            'update_time' => $now,
        ]);
        // 显式白名单：只写包日志自有列，避免脏键落库报 1054
        $model = PackageLog::create($data, array_keys($data));
        return $model->getKey();
    }

    /** 已装包历史（admin「扩展管理」页用；按安装时间倒序） */
    public static function history(int $limit = 50, string $packageCode = ''): array
    {
        $q = PackageLog::whereNull('delete_time');
        if ($packageCode !== '') {
            $q->where('package_code', $packageCode);
        }
        return $q->order('id', 'desc')->limit($limit)->select()->toArray();
    }

    /**
     * 包日志的**筛选 + 分页**检索（P1「界面化检索」，2026-09-20）
     *
     * 与 `history()` 的分工：`history()` 是无条件取最近 N 条（引擎内部/CLI 简表用）；
     * 本方法服务页面检索表单与 `pack list` 的筛选选项。
     *
     * @param array $filter 支持：code（模糊）/ app_id / action / status（0|1）/ keyword（包名或明细模糊）
     *                      / date_from / date_to（`Y-m-d`，含当天）
     * @param int   $page   页码（从 1 起）
     * @param int   $size   每页条数（1..200）
     * @return array{items:array,total:int,page:int,size:int,pages:int}
     */
    public static function historyPage(array $filter = [], int $page = 1, int $size = 20): array
    {
        $page = max(1, $page);
        $size = min(200, max(1, $size));

        $q = PackageLog::whereNull('delete_time');
        if (trim((string) ($filter['code'] ?? '')) !== '') {
            $q->where('package_code', 'like', '%' . trim((string) $filter['code']) . '%');
        }
        if ((string) ($filter['app_id'] ?? '') > 0) {
            $q->where('app_id', (string) $filter['app_id']);
        }
        if (trim((string) ($filter['action'] ?? '')) !== '') {
            $q->where('action', trim((string) $filter['action']));
        }
        if (($filter['status'] ?? '') !== '' && $filter['status'] !== null) {
            $q->where('status', (int) $filter['status']);
        }
        if (trim((string) ($filter['keyword'] ?? '')) !== '') {
            $kw = trim((string) $filter['keyword']);
            $q->where(function ($sub) use ($kw): void {
                $sub->where('package_name', 'like', '%' . $kw . '%')
                    ->whereOr('detail_json', 'like', '%' . $kw . '%');
            });
        }
        if (trim((string) ($filter['date_from'] ?? '')) !== '') {
            $q->where('create_time', '>=', (int) strtotime(trim((string) $filter['date_from']) . ' 00:00:00'));
        }
        if (trim((string) ($filter['date_to'] ?? '')) !== '') {
            $q->where('create_time', '<=', (int) strtotime(trim((string) $filter['date_to']) . ' 23:59:59'));
        }

        $total = (int) (clone $q)->count();
        $items = $q->order('id', 'desc')->page($page, $size)->select()->toArray();
        foreach ($items as &$it) {
            $it['time'] = self::formatTime($it['create_time'] ?? null);
        }
        unset($it);

        return [
            'items' => $items,
            'total' => $total,
            'page'  => $page,
            'size'  => $size,
            'pages' => (int) ceil($total / $size),
        ];
    }

    /**
     * 时间戳列的安全格式化（`cd_package_log.create_time` 是 int 列，但**模型 getAttr 会把它
     * 格式化成 `Y-m-d H:i:s` 字符串**；直接 `(int)` 会截成 "2026" → 显示 1970-01-01。
     * 实测见 2026-09-20：`getData()` 是 int、`getAttr()/数组访问` 是字符串，两种形态都要认。
     */
    public static function formatTime(mixed $value): string
    {
        if ($value === null || $value === '' || $value === 0 || $value === '0') {
            return '';
        }
        if (is_numeric($value)) {
            return date('Y-m-d H:i:s', (int) $value);
        }
        return (string) $value;
    }

    // ============================================================
    // 6b. 示例数据（P2，可选）：打包时导出、安装时显式导入
    // ============================================================

    /** 包内示例数据目录 */
    private const DATA_DIR = 'data';

    /** 每表示例数据行数上限（防包体膨胀；超限只导出前 N 行并在清单里记明） */
    private const DATA_ROWS_LIMIT = 500;

    // ============================================================
    // 6c. 在线仓库（P2）：索引拉取 + 包下载（含 sha256 校验）
    // ============================================================

    /** 仓库索引格式标识 */
    public const REPO_FORMAT = 'gtsys-package-repo';

    /** 索引/包的体积上限（防拉爆；索引 2MB、单包 100MB） */
    private const REPO_INDEX_MAX = 2097152;
    private const REPO_FILE_MAX  = 104857600;

    /**
     * 拉取仓库索引（`{repo}/index.json`，也接受直接给索引 URL）
     *
     * 索引是**分发协议**用的 JSON（不是元数据载体，元数据仍是 `.php` 返回数组）：
     * ```json
     * {"format":"gtsys-package-repo","format_version":1,"name":"官方仓库",
     *  "packages":[{"code":"shop","name":"商城后台","version":"1.0.0","type":"application",
     *               "file":"shop-app-1.0.0.gtpkg","sha256":"…","size":123456,"note":"…"}]}
     * ```
     * 也接受 `.php` 索引（远端执行后输出 JSON 文本），便于用既有工具生成。
     *
     * @param string $repoUrl 仓库基址或索引 URL（仅 http/https）
     * @return array{name:string,packages:array<int,array<string,mixed>>,url:string}
     * @throws \RuntimeException URL 非法 / 拉取失败 / 格式不符
     */
    public static function fetchRepoIndex(string $repoUrl): array
    {
        $base = trim($repoUrl);
        if (preg_match('#^https?://#i', $base) !== 1) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_repo_scheme_pre', '仓库地址只支持 http:// 或 https://（当前：') . $base . '）');
        }
        // SSRF 防护（2026-10-10 补）：协议已校验，这里补**内网/保留地址**拦截。
        // 仓库地址是管理员显式给的 ⇒ 按 `my.pack_allow_private` 决定是否放行（默认不放行）
        if (!self::repoAllowPrivate()) {
            \base\interop\Support\UrlGuard::assertNotPrivate($base);
        }
        $base = rtrim($base, '/');
        $candidates = preg_match('/\.(json|php)$/i', $base) === 1
            ? [$base]
            : [$base . '/index.json', $base . '/index.php'];

        $lastErr = '';
        foreach ($candidates as $url) {
            try {
                $body = self::httpGet($url, self::REPO_INDEX_MAX, self::repoAllowPrivate());
            } catch (\Throwable $e) {
                $lastErr = $e->getMessage();
                continue;
            }
            $data = json_decode($body, true);
            if (is_array($data) && (string) ($data['format'] ?? '') === self::REPO_FORMAT) {
                $data['url'] = $url;
                $data['packages'] = array_values((array) ($data['packages'] ?? []));
                $data['name'] = (string) ($data['name'] ?? parse_url($url, PHP_URL_HOST) ?? '仓库');
                return $data;
            }
            $lastErr = '索引格式不符（缺少 format=' . self::REPO_FORMAT . '）: ' . $url;
        }
        throw new \RuntimeException(ui_lang('ui_pkgmsg_repo_index_pre', '拉取仓库索引失败：') . ($lastErr !== '' ? $lastErr : ui_lang('ui_pkgmsg_no_index', '无可用索引')));
    }

    /**
     * 从仓库索引里挑一个包条目（同 code 多版本时取最高版本；给了 `$version` 则精确匹配）
     *
     * @param array<int,array<string,mixed>> $packages 索引里的 packages
     * @return array<string,mixed> 命中的条目
     * @throws \RuntimeException 未找到
     */
    public static function pickRepoPackage(array $packages, string $code, string $version = ''): array
    {
        $hits = array_values(array_filter($packages, static fn(array $p): bool => (string) ($p['code'] ?? '') === $code));
        if ($hits === []) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_repo_no_pack_pre', '仓库里没有包：') . $code);
        }
        if ($version !== '') {
            foreach ($hits as $p) {
                if ((string) ($p['version'] ?? '') === $version) {
                    return $p;
                }
            }
            throw new \RuntimeException(sprintf(ui_lang('ui_pkgmsg_repo_no_version', '仓库里没有 %s 的版本 %s'), $code, $version));
        }
        usort($hits, static fn(array $a, array $b): int => version_compare((string) ($b['version'] ?? '0'), (string) ($a['version'] ?? '0')));
        return $hits[0];
    }

    /**
     * 包仓库地址是否允许内网（`my.pack_allow_private`，默认 **false**）
     *
     * 为什么单独给一个开关：仓库地址是**管理员显式指定**的（CLI `--repo=` / 页面输入），
     * 本机自建仓库（`php -S 127.0.0.1:9091 -t public`）是既有且合理的用法。
     * 而**来自远端索引的 URL**（条目里的 `file`、跳转目标）属不可信输入，**没有**这个开关。
     */
    private static function repoAllowPrivate(): bool
    {
        // 2026-10-12：改为**应用配置优先**（`cd_application.config` 里的 `pack_allow_private`）——
        // 这样 sys 工具台自测内网仓库时，在「应用管理 → 修改 → 配置」里填一个键即可，**不必手改文件**
        // （该界面的配置就是个 JSON 文本框 + 初始化模板按钮）。全局 `config/my.php` 的同名键仍作回退，
        // 便于"整站放行"的部署形态。`app_cfg()` 是全局助手（与本类已在用的 `ui_lang()` 同源）。
        $app = app_cfg(null, 'pack_allow_private', null);
        if ($app !== null) {
            return (bool) $app;
        }

        return (bool) config('my.pack_allow_private', false);
    }

    /**
     * 下载仓库包到 `runtime/repo-cache/`（校验 sha256；索引未给哈希时只记大小）
     *
     * @param string $indexUrl 索引 URL（用于解析相对 file 路径）
     * @param array  $entry    索引条目
     * @return array{file:string,size:int,sha256:string}
     * @throws \RuntimeException 下载失败 / 哈希不匹配 / 体积超限
     */
    public static function downloadRepoPackage(string $indexUrl, array $entry): array
    {
        $rel = trim((string) ($entry['file'] ?? ''));
        if ($rel === '') {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_index_no_file', '索引条目缺少 file 字段（无法定位包文件）'));
        }
        $url = preg_match('#^https?://#i', $rel) === 1
            ? $rel
            : preg_replace('#/[^/]*$#', '/', $indexUrl) . ltrim($rel, '/');

        // ⚠️ 这里的 `$url` 来自**远端索引**（`file` 字段可以是任意绝对 URL），属不可信输入 ⇒
        // 一律**不允许**内网（用 httpGet 的默认 `$allowPrivate = false`），跳转目标同理。
        $body = self::httpGet($url, self::REPO_FILE_MAX);
        $sha  = hash('sha256', $body);
        $want = strtolower(trim((string) ($entry['sha256'] ?? '')));
        if ($want !== '' && $want !== $sha) {
            throw new \RuntimeException(sprintf(ui_lang('ui_pkgmsg_hash_mismatch', '包哈希不匹配（索引 %s / 实际 %s）：下载可能被篡改或索引过期'),
                substr($want, 0, 12) . '…', substr($sha, 0, 12) . '…'));
        }

        $dir = rtrim(self::runtimeRoot(), '/') . '/repo-cache';
        self::mkDir($dir);
        $safe = self::normalizeCode((string) pathinfo($rel, PATHINFO_FILENAME)) . '-' . substr($sha, 0, 8) . '.' . self::EXT;
        $path = $dir . '/' . $safe;
        if (@file_put_contents($path, $body) === false) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_download_write_pre', '写入下载文件失败：') . $path);
        }
        return ['file' => $path, 'size' => strlen($body), 'sha256' => $sha];
    }

    /**
     * 极简 HTTP GET（只允许 http/https；带超时与体积上限）
     *
     * 为什么不用对接中心的接口内核：那是"业务 HTTP 调用"用的（带凭据/认证/日志语义），
     * 这里只需要"拉一个公开文件"，用 stream context 更轻且无额外副作用。
     *
     * **SSRF 防护（2026-10-10 补）**：入口与**每一跳**都过 `UrlGuard`（协议白名单 + 内网/保留地址拦截）。
     * 此前这里只有协议检查、且用 `follow_location=1` 自动跟随 —— 而索引条目里的 `file` 可以是任意绝对
     * URL、跳转目标更完全不可控，等于"公网首跳 + 302 到 127.0.0.1"就能读到内网资源。
     * 现在改为**自己逐跳跟随**（最多 {@see self::HTTP_MAX_HOPS} 跳），且**跳转后不再允许内网**
     * （`$allowPrivate` 只对"管理员显式指定的仓库地址"生效）。
     *
     * @param string $url          入口 URL
     * @param int    $maxBytes     响应体上限（字节）
     * @param bool   $allowPrivate 是否允许内网（**仅限管理员显式的 `--repo=` 入口**；跳转目标一律不允许）
     * @throws \RuntimeException 协议不允许 / 指向内网 / 请求失败 / 跳转过多 / 超限
     */
    private static function httpGet(string $url, int $maxBytes, bool $allowPrivate = false): string
    {
        $current = $url;
        for ($hop = 0; $hop <= self::HTTP_MAX_HOPS; $hop++) {
            // 入口可按配置允许内网；**跳转目标一律不允许** —— 它来自响应头，属不可信输入
            \base\interop\Support\UrlGuard::assertAllowed($current, $hop === 0 ? $allowPrivate : false);

            // Host 头必须**显式带端口**：PHP 的 http stream wrapper 在非默认端口时不会自动补端口，
            // 而按虚拟主机/docroot 匹配的服务器（含 PHP 内置服务器）会因此判 400 → wrapper 直接返回 false
            // （2026-09-20 实测：`pack repo --repo=http://127.0.0.1:9091/...` 永远"请求失败"，curl 却 200）
            $parts   = parse_url($current) ?: [];
            $hostHdr = (string) ($parts['host'] ?? '');
            if (!empty($parts['port'])) {
                $hostHdr .= ':' . (int) $parts['port'];
            }
            $ctx = stream_context_create([
                'http' => [
                    'method'           => 'GET',
                    'timeout'          => 15,
                    // 自己逐跳跟随（不用 wrapper 的 follow_location）：见上方 SSRF 说明
                    'follow_location'  => 0,
                    'ignore_errors'    => true,   // 3xx/4xx 也把响应头交回来，便于读 Location 与状态码
                    'protocol_version' => 1.1,
                    'header'           => "Host: {$hostHdr}\r\nUser-Agent: gtsys-pack/1.0\r\nConnection: close\r\n",
                ],
                'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
            ]);
            $body = @file_get_contents($current, false, $ctx);
            if ($body === false) {
                throw new \RuntimeException(ui_lang('ui_pkgmsg_request_failed_pre', '请求失败（网络不可达 / 404 / TLS 校验失败）：') . $current);
            }

            // `$http_response_header` 由 file_get_contents 在当前作用域填充（故只能就地解析，不能抽方法）
            $status   = 0;
            $location = '';
            foreach ((array) ($http_response_header ?? []) as $line) {
                $line = (string) $line;
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                    $status = (int) $m[1];   // 多跳时以最后一个状态行为准
                }
                if (stripos($line, 'Location:') === 0) {
                    $location = trim(substr($line, 9));
                }
            }
            if ($status >= 400) {
                throw new \RuntimeException(ui_lang('ui_pkgmsg_request_failed_pre', '请求失败（网络不可达 / 404 / TLS 校验失败）：') . $current . '（HTTP ' . $status . '）');
            }
            if ($status >= 300 && $status < 400 && $location !== '') {
                $current = self::resolveUrl($current, $location);
                continue;
            }

            if (strlen($body) > $maxBytes) {
                throw new \RuntimeException(sprintf(ui_lang('ui_pkgmsg_body_too_large', '响应体超过上限（%d 字节 > %d）：%s'), strlen($body), $maxBytes, $current));
            }
            return $body;
        }

        throw new \RuntimeException(sprintf(
            ui_lang('ui_pkgmsg_too_many_redirects', '跳转次数过多（超过 %d 次）：%s'),
            self::HTTP_MAX_HOPS,
            $url
        ));
    }

    /** 跳转上限（自己跟随，逐跳校验） */
    private const HTTP_MAX_HOPS = 3;

    /** 相对 Location → 绝对 URL（http/https 常见形态：绝对地址 / 根路径 / 同级相对） */
    private static function resolveUrl(string $base, string $location): string
    {
        if (preg_match('#^https?://#i', $location) === 1) {
            return $location;
        }
        $p      = parse_url($base) ?: [];
        $origin = ($p['scheme'] ?? 'http') . '://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '');
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }
        $dir = (string) preg_replace('#/[^/]*$#', '/', (string) ($p['path'] ?? '/'));

        return $origin . $dir . $location;
    }

    // ============================================================
    // 7. 包读写（zip / manifest / 快照）
    // ============================================================

    /** 读取 manifest（拒绝 BOM；顶层必须是数组） */
    public static function readManifest(string $stage): array
    {
        $file = rtrim($stage, '/\\') . '/manifest.php';
        if (!is_file($file)) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_no_manifest', '包内缺少 manifest.php（不是有效的 gtsys 包）'));
        }
        $data = self::readPhpArray($file);
        if ((string) ($data['format'] ?? '') !== self::FORMAT) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_bad_format_pre', 'manifest.format 不是 ') . self::FORMAT . ui_lang('ui_pkgmsg_not_valid_pkg', '（不是有效的 gtsys 包）'));
        }
        return $data;
    }

    /** 读取某类元数据快照（不存在 → 空数组） */
    private static function readMeta(string $stage, string $logical): array
    {
        $rel  = self::META_FILES[$logical] ?? '';
        $file = rtrim($stage, '/\\') . '/' . $rel;
        if ($rel === '' || !is_file($file)) {
            return [];
        }
        return array_values(self::readPhpArray($file));
    }

    /** 包内 code/ 下的全部文件（相对 code/ 的路径，统一 '/'） */
    private static function packageFiles(string $stage): array
    {
        $dir = self::codeDir($stage);
        $out = [];
        foreach (self::listFilesAbs($dir) as $abs) {
            $out[] = ltrim(substr($abs, strlen($dir)), '/');
        }
        return $out;
    }

    /** 包内 code/ 目录绝对路径（统一 '/'） */
    private static function codeDir(string $stage): string
    {
        return str_replace('\\', '/', rtrim($stage, '/\\')) . '/code';
    }

    /** 包内某个代码文件的绝对路径（$rel 相对 code/） */
    private static function codePath(string $stage, string $rel): string
    {
        return self::codeDir($stage) . '/' . ltrim(str_replace('\\', '/', $rel), '/');
    }

    /**
     * 跨应用代码路径映射：包内 `app/{源应用}/**` → `app/{目标应用}/**`
     *
     * 为什么必须做：包是从**源应用**（如 train）打包的，产物路径与命名空间都写着源应用目录；
     * 装到另一个应用（如客户自建应用）时若原样落盘，控制器会落在错误的命名空间下 ——
     * 自动加载按路径找类，页面直接 500。同应用重装（源=目标）时原样返回。
     */
    private static function mapCodePath(string $rel, string $srcAppDir, string $targetAppDir): string
    {
        $rel = ltrim(str_replace('\\', '/', $rel), '/');
        if ($srcAppDir === '' || $targetAppDir === '' || $srcAppDir === $targetAppDir) {
            return $rel;
        }
        $prefix = 'app/' . $srcAppDir . '/';
        if (str_starts_with($rel, $prefix)) {
            return 'app/' . $targetAppDir . '/' . substr($rel, strlen($prefix));
        }
        return $rel;
    }

    /**
     * 包内文件的**目标落盘内容**（跨应用时重写命名空间与路径前缀）
     *
     * 重写两处：`app\{源}\`（PHP 命名空间/类引用）与 `app/{源}/`（字符串里的路径）。
     * 只对包内 `app/{源应用}/` 下的文件生效；`extend/data/**` 是全局数据层，不重写。
     */
    private static function packageFileContent(string $stage, string $rawRel, string $srcAppDir, string $targetAppDir): string
    {
        $content = (string) @file_get_contents(self::codePath($stage, $rawRel));
        $rawRel  = ltrim(str_replace('\\', '/', $rawRel), '/');
        if ($srcAppDir === '' || $targetAppDir === '' || $srcAppDir === $targetAppDir
            || !str_starts_with($rawRel, 'app/' . $srcAppDir . '/')) {
            return $content;
        }
        return str_replace(
            ['app\\' . $srcAppDir . '\\', 'app/' . $srcAppDir . '/'],
            ['app\\' . $targetAppDir . '\\', 'app/' . $targetAppDir . '/'],
            $content
        );
    }

    /**
     * 解压（zip slip 防护 + 体积/文件数限制）
     *
     * @throws \RuntimeException 非法条目 / 超限
     */
    private static function unzip(string $zipFile, string $to): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipFile) !== true) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_zip_open_pre', '无法打开包文件（不是 zip？）: ') . basename($zipFile));
        }
        try {
            $count = $zip->numFiles;
            if ($count > self::MAX_FILES) {
                throw new \RuntimeException(ui_lang('ui_pkgmsg_file_count_pre', '包内文件数超限: ') . $count);
            }
            $total = 0;
            for ($i = 0; $i < $count; $i++) {
                $stat = $zip->statIndex($i);
                $name = (string) ($stat['name'] ?? '');
                // ① 拒绝绝对路径 / 上跳 / 反斜杠 / 空名
                $norm = str_replace('\\', '/', $name);
                if ($norm === '' || str_starts_with($norm, '/') || preg_match('#(^|/)\.\.(/|$)#', $norm) === 1
                    || preg_match('#^[A-Za-z]:#', $norm) === 1) {
                    throw new \RuntimeException(ui_lang('ui_pkgmsg_zip_slip_pre', '包内存在非法路径条目（zip slip）: ') . $name);
                }
                // ② 只接受包格式约定的顶层目录（`skeleton`=应用骨架；`data`=示例数据）
                $top = explode('/', $norm)[0];
                if (!in_array($top, ['manifest.php', 'metadata', 'code', 'skeleton', 'data', 'docs', 'README.md'], true)) {
                    throw new \RuntimeException(ui_lang('ui_pkgmsg_unknown_entry_pre', '包内存在未知顶层条目: ') . $name);
                }
                $size = (int) ($stat['size'] ?? 0);
                if ($size > self::MAX_FILE_BYTES) {
                    throw new \RuntimeException(ui_lang('ui_pkgmsg_file_size_pre', '包内单文件超限: ') . $name);
                }
                $total += $size;
                if ($total > self::MAX_TOTAL_BYTES) {
                    throw new \RuntimeException(ui_lang('ui_pkgmsg_total_size', '包总体积超限'));
                }
            }
            if (!$zip->extractTo($to)) {
                throw new \RuntimeException(ui_lang('ui_pkgmsg_unzip_failed', '解压失败（检查 runtime 目录写权限）'));
            }
        } finally {
            $zip->close();
        }
    }

    /** 打包：把目录压成 zip（条目路径统一 '/'，按文件名排序保证可复现） */
    private static function zipDir(string $dir, string $zipFile): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipFile, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_zip_create_pre', '无法创建包文件: ') . $zipFile);
        }
        $prefix    = str_replace('\\', '/', rtrim($dir, '/\\')) . '/';
        $prefixLen = strlen($prefix);
        foreach (self::listFilesAbs($dir) as $abs) {
            $zip->addFile($abs, substr($abs, $prefixLen));
        }
        $zip->close();
    }

    /** 写 PHP 数组文件（唯一元数据载体格式；UTF-8 无 BOM） */
    private static function writePhpArray(string $file, array $data, string $label): void
    {
        self::mkDir(dirname($file));
        $body = "<?php\n/**\n * {$label}（gtsys 扩展包自动生成，勿手改）\n */\nreturn " . var_export($data, true) . ";\n";
        if (@file_put_contents($file, $body) === false) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_zip_write_pre', '写入失败: ') . $file);
        }
    }

    /** 读 PHP 数组文件（拒绝 BOM；顶层必须数组） */
    private static function readPhpArray(string $file): array
    {
        $head = (string) @file_get_contents($file, false, null, 0, 3);
        if (strncmp($head, "\xEF\xBB\xBF", 3) === 0) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_bom_pre', '文件带 UTF-8 BOM（项目编码红线）: ') . $file);
        }
        $data = (static function (string $__f) {
            return require $__f;
        })($file);
        if (!is_array($data)) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_config_array_pre', '配置文件必须 return 数组: ') . $file);
        }
        return $data;
    }

    // ============================================================
    // 8. 签名（P1，RSA+SHA256）
    // ============================================================

    /** 默认密钥目录（runtime 下，gitignore；客户环境由交付方放置公钥） */
    private const KEY_DIR = 'package-key';

    /** 签名/验签用的摘要算法（openssl 常量名，同时写进 manifest 便于排障） */
    private const SIGN_ALGO = 'sha256';

    // ============================================================
    // 9. 工具方法
    // ============================================================

    /** 包标识归一化（小写字母数字下划线；D1=a 手工填 + 唯一性由 code 保证） */
    public static function normalizeCode(string $code): string
    {
        $code = strtolower(trim($code));
        $code = (string) preg_replace('/[^a-z0-9_]+/', '_', $code);
        $code = trim($code, '_');
        if ($code === '') {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_code_required', '包标识（code）不能为空（只允许小写字母、数字、下划线）'));
        }
        return $code;
    }

    /** 菜单逻辑键：`{app_dir}/{controller_name}`；分组/链接菜单用 `@url` 或 `@title:` 兜底 */
    public static function menuKey(array $menu): string
    {
        $appDir = self::appDirOf((string) ($menu['app_id'] ?? ''));
        $ctrl   = trim((string) ($menu['controller_name'] ?? ''));
        if ($ctrl !== '' && $ctrl !== '-') {
            return $appDir . '/' . $ctrl;
        }
        $url = trim((string) ($menu['url'] ?? ''));
        if ($url !== '') {
            return $appDir . '/@' . $url;
        }
        return $appDir . '/@title:' . trim((string) ($menu['title'] ?? ''));
    }

    /**
     * 从 SQL 文本里**粗提**表名（P2：虚拟表 `query_sql` 的依赖表收集）
     *
     * 只做"把依赖表也带进包"这一件事，**不是 SQL 解析器**：取 `FROM` / `JOIN` 后的第一个标识符，
     * 去掉库前缀与 `cd_` 表前缀，返回 `cd_table.table_name` 形态的名字。取不到的（子查询别名、
     * 视图名）不会误报，只会"少带"——由预检的警告兜底。
     *
     * @return array<int,string>
     */
    public static function referencedTables(string $sql): array
    {
        $out = [];
        if ($sql === '' || preg_match_all('/\b(?:from|join)\s+`?([A-Za-z0-9_$.]+)`?/i', $sql, $m) <= 0) {
            return [];
        }
        $prefix = DataSource::prefix('');   // 空串 = 默认连接（2026-09-21 收口）
        foreach ($m[1] as $name) {
            $name = (string) $name;
            if (str_contains($name, '.')) {
                $name = substr($name, (int) strrpos($name, '.') + 1);
            }
            if ($prefix !== '' && str_starts_with($name, $prefix)) {
                $name = substr($name, strlen($prefix));
            }
            if ($name !== '' && !in_array($name, $out, true)) {
                $out[] = $name;
            }
        }
        return $out;
    }

    /** 关联逻辑键：(主表, 类型, 从表, 从表键) */
    public static function relationKey(array $rel): string    {
        return implode('|', [
            (string) ($rel['main_table'] ?? ''),
            (string) ($rel['type'] ?? ''),
            (string) ($rel['sub_table'] ?? ''),
            (string) ($rel['sub_key'] ?? ''),
        ]);
    }

    /** 剔除自增主键与软删列（包内不存环境相关 ID） */
    private static function stripIds(array $row, string $pk): array
    {
        unset($row[$pk], $row['delete_time']);
        return $row;
    }

    /** 按目标表实际列过滤（少列跳过 / 多列忽略；`_` 前缀是包格式自有键，不落库） */
    private static function filterColumns(string $logical, array $row): array
    {
        $out = [];
        $cols = self::tableColumns($logical);
        foreach ($row as $k => $v) {
            if ($k !== '' && $k[0] === '_') {
                continue;
            }
            if (isset($cols[$k])) {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    /** 目标表实际列清单（SHOW FULL COLUMNS，静态缓存） */
    private static function tableColumns(string $logical): array
    {
        if (isset(self::$columnCache[$logical])) {
            return self::$columnCache[$logical];
        }
        $prefix = DataSource::prefix('');   // 空串 = 默认连接（2026-09-21 收口）
        $table  = $prefix . $logical;
        $rows   = Db::query("SHOW FULL COLUMNS FROM `{$table}`");
        $cols   = [];
        foreach ($rows as $r) {
            $cols[(string) $r['Field']] = true;
        }
        return self::$columnCache[$logical] = $cols;
    }

    /** 连接名归一：包内声明的连接在目标环境不存在时回落默认连接 */
    private static function resolveConnect(string $connect): string
    {
        $connect = trim($connect);
        if ($connect === '') {
            return '';
        }
        $conns = (array) config('database.connections');
        return isset($conns[$connect]) ? $connect : '';
    }

    /** 应用记录（含软删过滤） */
    private static function appById($appId): ?array
    {
        // 主键原生类型透传（2026-09-24）：`$appId <= 0` 是 int 语义（ULID 下判据漂移）→ 空值判定
        if ($appId === null || $appId === '' || $appId === 0 || $appId === '0') {
            return null;
        }
        $row = Db::name('application')->where('app_id', (string) $appId)->whereNull('delete_time')->find();
        return $row ?: null;
    }

    /** app_id → app_dir（菜单逻辑键用；查不到回 'app{id}'） */
    private static function appDirOf($appId): string
    {
        if (isset(self::$appDirCache[$appId])) {
            return self::$appDirCache[$appId];
        }
        $row = Db::name('application')->where('app_id', $appId)->find();
        return self::$appDirCache[$appId] = $row ? (string) $row['app_dir'] : ('app' . $appId);
    }

    /** 后代菜单（group 菜单递归展开） */
    private static function descendantMenus($pid): array
    {
        $out = [];
        $stack = [$pid];
        $guard = 0;
        while ($stack !== [] && $guard++ < 500) {
            $cur = (int) array_pop($stack);
            $rows = Db::name('menu')->where('pid', $cur)->whereNull('delete_time')->select()->toArray();
            foreach ($rows as $r) {
                $out[] = $r;
                if ((string) $r['menu_type'] === 'group') {
                    $stack[] = (string) $r['menu_id'];
                }
            }
        }
        return $out;
    }

    /** 代码落盘白名单：`app/{app_dir}/`、`extend/`、`public/` */
    private static function isAllowedCodePath(string $rel, string $appDir): bool
    {
        $rel = ltrim(str_replace('\\', '/', $rel), '/');
        if (preg_match('#(^|/)\.\.(/|$)#', $rel) === 1) {
            return false;
        }
        if (str_starts_with($rel, 'extend/')) {
            return true;
        }
        if (str_starts_with($rel, 'public/')) {
            // public 下只允许静态资源目录，禁止写 PHP（防供应链投毒）
            return !str_ends_with(strtolower($rel), '.php') && !str_contains($rel, '/php/');
        }
        return $appDir !== '' && str_starts_with($rel, 'app/' . $appDir . '/');
    }

    /** 备份既有元数据（JSON 快照，供人工比对/回滚） */
    private static function backupMeta(string $bakDir, array $meta): void
    {
        self::mkDir($bakDir);
        $dump = [];
        foreach ($meta['menu'] ?? [] as $m) {
            $key = (string) ($m['_key'] ?? '');
            $ctrl = (string) ($m['controller_name'] ?? '');
            $dump['menu'][$key] = ($ctrl !== '' && $ctrl !== '-')
                ? Db::name('menu')->where('controller_name', $ctrl)->whereNull('delete_time')->select()->toArray()
                : [];
        }
        foreach (['table', 'action', 'field'] as $logical) {
            foreach ($meta[$logical] ?? [] as $row) {
                $k = $logical === 'table' ? (string) ($row['table_name'] ?? '') : (string) ($row['_key'] ?? '');
                if ($k === '') {
                    continue;
                }
                $dump[$logical][$k] = true;
            }
        }
        $dump['tables'] = array_map(static fn(array $t): string => (string) $t['table_name'], $meta['table'] ?? []);
        @file_put_contents($bakDir . '/meta.json', (string) json_encode($dump, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    }

    /** 复制文件到备份目录（保持相对路径） */
    private static function copyWithBackup(string $abs, string $bakFile): void
    {
        self::mkDir(dirname($bakFile));
        @copy($abs, $bakFile);
    }

    /** 清缓存：模板编译 + 应用配置（装完代码/元数据后必须，否则页面还是旧的） */
    private static function flushCache(): void
    {
        try {
            \think\facade\Cache::clear();
        } catch (\Throwable $e) {
            // 缓存清理失败不影响安装结果（下次请求会自然重建）
        }
    }

    // ── 目录/字符串小工具 ────────────────────────────────────────

    /**
     * 包引擎的工作根目录（**固定项目根 `runtime/`**，不随应用分段）
     *
     * 为什么不用 `runtime_path()`：多应用模式下它返回 `runtime/{app}/`（实测 web 打包含落到
     * `runtime/sys/pack/`，而 CLI 落在 `runtime/pack/`）—— 打包（sys）与安装（admin/其它应用）
     * 是两个应用，产物与暂存目录必须**跨应用可见**，否则"CLI 打的包在后台装不上"、
     * 备份目录也散落各应用段下难以排障。
     */
    private static function runtimeRoot(): string
    {
        return str_replace('\\', '/', rtrim((string) root_path(), '/\\')) . '/runtime/';
    }

    /** 打包临时目录 */
    private static function packStageDir(): string
    {
        $dir = self::runtimeRoot() . 'pack-stage';
        self::mkDir($dir);
        return $dir;
    }

    /** 解包根目录（runtime/pkg） */
    private static function pkgRoot(): string
    {
        $dir = self::runtimeRoot() . 'pkg';
        self::mkDir($dir);
        return $dir;
    }

    /** staging key → 绝对目录（严格校验 key，防目录穿越） */
    private static function stageDir(string $staging): string
    {
        $key = trim($staging);
        if ($key === '' || preg_match('/^[A-Za-z0-9_.\-]{1,128}$/', $key) !== 1) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_bad_staging', '非法的安装暂存标识'));
        }
        $dir = self::pkgRoot() . '/' . $key;
        if (!is_dir($dir)) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_staging_missing', '安装暂存目录不存在（可能已过期），请重新上传包'));
        }
        return $dir;
    }

    /** 建目录（递归；失败抛异常） */
    private static function mkDir(string $dir): void
    {
        if (is_dir($dir)) {
            return;
        }
        if (!@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_mkdir_pre', '创建目录失败: ') . $dir);
        }
    }

    /** 删目录（递归，忽略失败） */
    private static function rmDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            /** @var \SplFileInfo $f */
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }

    /**
     * 下划线/斜杠 → 驼峰（与 base\ImportService::studly 同口径，独立实现避免耦合）
     *
     * ⚠️ **已无生产调用者**（2026-10-05 多库收口）：打包产物路径改走 `base\TableNaming::className()`
     * （带 `connect` 前缀，修掉"非默认连接表产物静默漏出包"）。本方法保留以兼容既有测试断言
     * （`PackageServiceTest`）与可能的外部调用；**新代码请用 `TableNaming`**。
     */
    public static function studly(string $name): string
    {
        $name = str_replace(['-', '/'], '_', $name);
        return str_replace(' ', '', ucwords(str_replace('_', ' ', $name)));
    }

    /**
     * 菜单视图目录（相对 `app/{应用}/view/`）
     *
     * 与生成器 `ControllerName::viewDir()` 同口径（TP view driver 的定位规则）：
     * 目录段原样保留 + `/` + `Str::snake(末段)` —— 如 `System/User` → `System/user`、
     * `TrainCustomer` → `train_customer`、`Contract/Payment` → `Contract/payment`。
     */
    public static function viewDirOf(string $controllerName): string
    {
        $parts = array_values(array_filter(explode('/', str_replace('\\', '/', trim($controllerName))), static fn(string $s): bool => $s !== ''));
        if ($parts === []) {
            return '';
        }
        $last = \think\helper\Str::snake((string) array_pop($parts));
        return $parts === [] ? $last : implode('/', $parts) . '/' . $last;
    }
}
