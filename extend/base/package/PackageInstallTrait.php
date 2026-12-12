<?php
declare(strict_types=1);

namespace base\package;

use base\DataSource;
use data\model\PackageLog;
use data\structure\FieldStructureService;
use think\facade\Db;

/**
 * 包安装/卸载族（2026-10-24 从 base\PackageService 抽出，P1-10 续）
 * ============================================================================
 * 承载安装/卸载/回滚/数据导出导入与已装清单查询；`$this` / `self::` 仍指向
 * 使用它的 PackageService；行为不变（方法体逐字未改）。
 */
trait PackageInstallTrait
{

    // ============================================================
    // 5. 安装（元数据 ID 重映射 + 代码落盘 + 备份回滚）
    // ============================================================

    /**
     * 执行安装（幂等：逻辑键已存在则更新）
     *
     * 步骤（规划稿 §7）：
     *   ① 预检（有 error 直接拒绝）→ ② 备份（元数据 JSON + 待覆盖文件）
     *   → ③ 代码落盘 → ④ DB 事务：表 → 字段集 → 关联 → 菜单 → 动作 → 字段
     *   → ⑤ 写日志；任一步失败：回滚事务 + 还原文件 + 记失败日志。
     *
     * @param string $staging inspect() 返回的 staging key
     * @param $appId   目标应用 ID
     * @param array  $opt     operator（操作人）/ overwrite_files（bool）/ menus（只装其中部分菜单逻辑键）
     * @return array 安装结果
     * @throws \RuntimeException 预检不通过 / 安装失败
     */
    public static function install(string $staging, $appId, array $opt = []): array
    {
        $stage = self::stageDir($staging);
        $manifest = self::readManifest($stage);
        $report = self::precheck($stage, $manifest, $appId);
        if (!$report['ok']) {
            $errors = array_values(array_filter($report['items'], static fn(array $i): bool => $i['level'] === 'error'));
            throw new \RuntimeException(ui_lang('ui_pkgmsg_precheck_pre', '预检未通过：') . implode('；', array_map(static fn(array $i): string => (string) $i['text'], $errors)));
        }

        $app = self::appById($appId);
        if (!$app) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_target_app_missing', '目标应用不存在: ') . $appId);
        }

        $root     = rtrim((string) root_path(), '/\\');
        $code     = (string) $manifest['code'];
        $version  = (string) $manifest['version'];
        $appDir   = (string) $app['app_dir'];
        $bakDir   = self::runtimeRoot() . 'bak-install-' . $code . '-' . date('YmdHis');
        self::mkDir($bakDir);

        // ★ P1 升级判定（2026-09-20）：同一 code 已装时按版本决策 —— 高版本=升级（差异安装，语义与
        // install 同为"幂等 upsert"，差别只在**不删除包外对象**与日志动作）、同版本=幂等重装、
        // 低版本=拒绝（防误用旧包覆盖客户已升级的库；确需降级用 --allow-downgrade 显式放行）。
        $installed   = self::installedInfo($code, $appId);
        $action      = self::decideAction($version, (string) $installed['version'], (bool) ($opt['allow_downgrade'] ?? false));
        $fromVersion = (string) $installed['version'];

        // 只装部分菜单（规划稿 §7 步骤③"选择安装内容"）：未选中的菜单及其专属动作/字段跳过
        $onlyMenus = [];
        foreach ((array) ($opt['menus'] ?? []) as $k) {
            $k = trim((string) $k);
            if ($k !== '') {
                $onlyMenus[$k] = true;
            }
        }
        $wantMenu = static function (string $key) use ($onlyMenus): bool {
            return $onlyMenus === [] || isset($onlyMenus[$key]);
        };

        $menus     = array_values(array_filter(self::readMeta($stage, 'menu'), static fn(array $m): bool => $wantMenu((string) ($m['_key'] ?? ''))));
        $menuKeys  = array_column($menus, '_key');
        $actions   = array_values(array_filter(self::readMeta($stage, 'action'), static fn(array $a): bool => in_array((string) ($a['_menu_key'] ?? ''), $menuKeys, true)));
        $fields    = array_values(array_filter(self::readMeta($stage, 'field'), static fn(array $f): bool => in_array((string) ($f['_menu_key'] ?? ''), $menuKeys, true)));
        $tables    = self::readMeta($stage, 'table');
        $fieldsets = self::readMeta($stage, 'fieldset');
        $relations = self::readMeta($stage, 'relation');

        // ② 备份（元数据快照 + 待覆盖文件）
        self::backupMeta($bakDir, ['menu' => $menus, 'action' => $actions, 'field' => $fields, 'table' => $tables]);
        $filePlan = ['written' => [], 'skipped' => [], 'protected' => []];
        $overwrite = !empty($opt['overwrite_files']);

        // ③ 先落代码文件（DB 事务外：文件无法回滚，故失败时按备份还原）
        $filesWritten = [];
        $srcAppDir    = (string) ($manifest['built_from']['app_dir'] ?? '');
        try {
            foreach (self::packageFiles($stage) as $rawRel) {
                // 跨应用安装：包内 app/{源应用}/** → app/{目标应用}/**
                $rel = self::mapCodePath($rawRel, $srcAppDir, $appDir);
                $abs = $root . '/' . $rel;
                if (!self::isAllowedCodePath($rel, $appDir)) {
                    throw new \RuntimeException(ui_lang('ui_pkgmsg_not_whitelisted_pre', '包内文件不在允许落盘的白名单内: ') . $rel);
                }
                // 目标文件内容 = 包内原文（跨应用时已重写命名空间/路径）
                $newContent = self::packageFileContent($stage, $rawRel, $srcAppDir, $appDir);
                if (is_file($abs)) {
                    $content = (string) @file_get_contents($abs);
                    if (str_contains($content, '@gen:protected')) {
                        $filePlan['protected'][] = $rel;
                        continue;
                    }
                    if (hash('sha256', $content) === hash('sha256', $newContent)) {
                        continue; // 内容一致
                    }
                    if (!$overwrite) {
                        $filePlan['skipped'][] = $rel; // D2=b：保留客户版本
                        continue;
                    }
                    self::copyWithBackup($abs, $bakDir . '/files/' . $rel);
                }
                self::mkDir(dirname($abs));
                if (@file_put_contents($abs, $newContent) === false) {
                    throw new \RuntimeException(ui_lang('ui_pkgmsg_write_failed_pre', '文件写入失败: ') . $rel . ui_lang('ui_pkgmsg_check_dir_perm', '（检查目录写权限）'));
                }
                $filesWritten[] = $abs;
                $filePlan['written'][] = $rel;
            }

            // ④ 元数据安装（DB 事务）
            Db::startTrans();
            try {
                $result = self::installMeta($app, $menus, $actions, $fields, $tables, $fieldsets, $relations);
                // 示例数据（P2，可选）：与元数据同一事务，失败一起回滚
                $dataImport = null;
                if (array_key_exists('import_data', $opt)) {
                    $dataImport = self::importTableData($stage, (array) $opt['import_data']);
                }
                Db::commit();
            } catch (\Throwable $e) {
                Db::rollback();
                throw $e;
            }
        } catch (\Throwable $e) {
            // 失败还原：删掉本次写入的文件（备份过的用备份覆盖回来）
            foreach ($filesWritten as $abs) {
                $rel = ltrim(str_replace('\\', '/', substr($abs, strlen($root))), '/');
                if (is_file($bakDir . '/files/' . $rel)) {
                    @copy($bakDir . '/files/' . $rel, $abs);
                } else {
                    @unlink($abs);
                }
            }
            self::log([
                'package_code' => $code, 'package_name' => (string) $manifest['name'], 'version' => $version,
                'type' => (string) $manifest['type'], 'app_id' => $appId, 'app_dir' => $appDir,
                'action' => $action, 'status' => 0,
                'menu_count' => count($menus), 'table_count' => count($tables), 'file_count' => count($filesWritten),
                'detail_json' => json_encode([
                    'error' => $e->getMessage(), 'backup' => $bakDir, 'from_version' => $fromVersion,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ], (int) ($opt['operator'] ?? 0));
            throw new \RuntimeException(ui_lang('ui_pkgmsg_install_rollback_pre', '安装失败（已回滚并还原文件）：') . $e->getMessage(), 0, $e);
        }

        // ⑤ 清缓存（模板编译 / 应用配置）
        self::flushCache();

        $detail = [
            'backup'       => $bakDir,
            'meta'         => $result,
            'files'        => $filePlan,
            'entry'        => $manifest['entry']['menus'] ?? [],
            'precheck'     => $report['summary'],
            'action'       => $action,
            'from_version' => $fromVersion,
            'data_import'  => $dataImport ?? null,
            // 清单摘要（卸载的"被依赖检查"与升级的版本比对都靠它；不存整包 manifest，避免日志膨胀）
            'manifest'     => [
                'code'     => $code,
                'name'     => (string) $manifest['name'],
                'version'  => $version,
                'type'     => (string) $manifest['type'],
                'app_type' => (int) ($manifest['app_type'] ?? 0),
                'requires' => (array) ($manifest['requires'] ?? []),
            ],
        ];
        $logId = self::log([
            'package_code' => $code, 'package_name' => (string) $manifest['name'], 'version' => $version,
            'type' => (string) $manifest['type'], 'app_id' => $appId, 'app_dir' => $appDir,
            'action' => $action, 'status' => 1,
            'menu_count' => count($result['menus']), 'table_count' => count($result['tables']['created']) + count($result['tables']['reused']),
            'file_count' => count($filePlan['written']),
            'detail_json' => json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ], (int) ($opt['operator'] ?? 0));

        return [
            'log_id'       => $logId,
            'action'       => $action,
            'from_version' => $fromVersion,
            'app_id'       => $appId,
            'app_dir'      => $appDir,
            'backup'       => $bakDir,
            'meta'         => $result,
            'data_import'  => $dataImport ?? null,
            'files'        => $filePlan,
            'warnings'     => array_values(array_map(static fn(array $i): string => (string) $i['text'],
                array_filter($report['items'], static fn(array $i): bool => $i['level'] === 'warn'))),
        ];
    }


    /**
     * 安全的应用目录名（预检阶段只做提示，非法值不该让整个预检抛异常）
     */
    private static function safeAppDirOrEmpty(string $dir): string
    {
        $dir = strtolower(trim($dir));
        return preg_match('/^[a-z][a-z0-9_]{1,31}$/', $dir) === 1 ? $dir : '';
    }


    /**
     * 安装**应用级包**：在目标环境**新建一个应用**（规划稿 §2 A 层）
     *
     * 与 `install()`（插件包，往既有应用里加菜单）的差别：
     *   ① 目标由 `--app_dir` 指定**新目录名**（不是 `--app_id`）；目录/应用已存在即拒绝（不覆盖）；
     *   ② 先落**骨架**（`skeleton/**` → `app/{app_dir}/**`，`ApplicationName` 占位符替换为新目录名），
     *      再落代码产物（`app/{源}/**` 跨应用重写），最后新建 `cd_application` 并装全部菜单元数据；
     *   ③ 失败回滚：元数据走事务，已落盘的文件与空目录一并清理（避免"半个应用"卡住下次安装）。
     *
     * @param string $staging 解包暂存 key
     * @param string $appDir  新应用目录名（空=用包内 app.app_dir）
     * @param array  $opt     name（应用名覆盖）/ operator
     * @return array 安装结果
     * @throws \RuntimeException 非应用包 / 目录或应用已存在 / 落盘或元数据失败
     */
    public static function installApplication(string $staging, string $appDir = '', array $opt = []): array
    {
        $stage    = self::stageDir($staging);
        $manifest = self::readManifest($stage);
        if ((string) ($manifest['type'] ?? '') !== self::TYPE_APPLICATION) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_not_app_pack_pre', '这不是应用级包（manifest.type=') . (string) ($manifest['type'] ?? '')
                . '）；插件包请用 install --app_id=N，应用包用 install --app_dir=<新目录>');
        }

        $appMeta = (array) ($manifest['app'] ?? []);
        $appDir  = self::normalizeAppDir($appDir !== '' ? $appDir : (string) ($appMeta['app_dir'] ?? ''));
        $root    = rtrim((string) root_path(), '/\\');

        if (is_dir($root . '/app/' . $appDir)) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_target_dir_exists_pre', '目标目录已存在：app/') . $appDir . ui_lang('ui_pkgmsg_need_fresh_dir', '（应用包安装要求全新目录）'));
        }
        $exist = Db::name('application')->where('app_dir', $appDir)->find();
        if ($exist && empty($exist['delete_time'])) {
            throw new \RuntimeException(sprintf(ui_lang('ui_pkgmsg_app_exists', '目标应用已存在：app_dir=%s（app_id=%s）'), $appDir, (string) $exist['app_id']));
        }

        $appType   = (int) ($manifest['app_type'] ?? $appMeta['app_type'] ?? 1);
        $appName   = trim((string) ($opt['name'] ?? '')) ?: (string) ($appMeta['name'] ?? $manifest['name']);
        $code      = (string) $manifest['code'];
        $version   = (string) $manifest['version'];
        $srcAppDir = (string) ($manifest['built_from']['app_dir'] ?? '');
        $bakDir    = self::runtimeRoot() . 'bak-install-' . $code . '-' . date('YmdHis');
        self::mkDir($bakDir);

        // 签名策略（与插件包同一套）
        $report = self::precheck($stage, $manifest, 0, $appDir);
        if (!$report['ok']) {
            $errors = array_values(array_filter($report['items'], static fn(array $i): bool => $i['level'] === 'error'));
            throw new \RuntimeException(ui_lang('ui_pkgmsg_precheck_pre', '预检未通过：') . implode('；', array_map(static fn(array $i): string => (string) $i['text'], $errors)));
        }

        $menus     = self::readMeta($stage, 'menu');
        $actions   = self::readMeta($stage, 'action');
        $fields    = self::readMeta($stage, 'field');
        $tables    = self::readMeta($stage, 'table');
        $fieldsets = self::readMeta($stage, 'fieldset');
        $relations = self::readMeta($stage, 'relation');

        $filePlan     = ['skeleton' => [], 'written' => []];
        $filesWritten = [];
        $appId        = 0;
        try {
            // ① 骨架（ApplicationName 占位 → 新应用目录名，与 `application build` 同一替换口径）
            foreach (self::packageSkeletonFiles($stage) as $rel) {
                $target = 'app/' . $appDir . '/' . $rel;
                if (!self::isAllowedCodePath($target, $appDir)) {
                    throw new \RuntimeException(ui_lang('ui_pkgmsg_skeleton_escape_pre', '包内骨架路径越界: skeleton/') . $rel);
                }
                $abs = $root . '/' . $target;
                self::mkDir(dirname($abs));
                $content = str_replace('ApplicationName', $appDir, (string) file_get_contents($stage . '/skeleton/' . $rel));
                if (@file_put_contents($abs, $content) === false) {
                    throw new \RuntimeException(ui_lang('ui_pkgmsg_skeleton_write_pre', '骨架写入失败: ') . $target);
                }
                $filesWritten[] = $abs;
                $filePlan['skeleton'][] = $target;
            }

            // ② 代码产物（跨应用重写 app/{源}/** → app/{目标}/**，含命名空间）
            foreach (self::packageFiles($stage) as $rawRel) {
                $rel = self::mapCodePath($rawRel, $srcAppDir, $appDir);
                if (!self::isAllowedCodePath($rel, $appDir)) {
                    throw new \RuntimeException(ui_lang('ui_pkgmsg_not_whitelisted_pre', '包内文件不在允许落盘的白名单内: ') . $rel);
                }
                $abs = $root . '/' . $rel;
                self::mkDir(dirname($abs));
                if (@file_put_contents($abs, self::packageFileContent($stage, $rawRel, $srcAppDir, $appDir)) === false) {
                    throw new \RuntimeException(ui_lang('ui_pkgmsg_write_failed_pre', '文件写入失败: ') . $rel);
                }
                $filesWritten[] = $abs;
                $filePlan['written'][] = $rel;
            }

            // ③ 元数据：新建应用 + 全部菜单（事务）
            Db::startTrans();
            try {
                $appId = \base\PkGen::insert('application', [
                    'name'       => $appName,
                    'app_dir'    => $appDir,
                    'status'     => 1,
                    'app_type'   => $appType,
                    'domain'     => (string) ($appMeta['domain'] ?? ''),
                    'config'     => (string) json_encode((array) ($appMeta['config'] ?? []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'is_default' => 0,
                ]);
                $app = self::appById($appId);
                if (!$app) {
                    throw new \RuntimeException(ui_lang('ui_pkgmsg_app_record_failed', '应用记录创建失败'));
                }
                $result = self::installMeta($app, $menus, $actions, $fields, $tables, $fieldsets, $relations);
                // 示例数据（P2，可选）：与元数据同一事务
                $dataImport = null;
                if (array_key_exists('import_data', $opt)) {
                    $dataImport = self::importTableData($stage, (array) $opt['import_data']);
                }
                Db::commit();
            } catch (\Throwable $e) {
                Db::rollback();
                throw $e;
            }
        } catch (\Throwable $e) {
            // 失败清理：删掉已写文件与留下的空目录（否则下次安装会因"目录已存在"被拒）
            foreach ($filesWritten as $abs) {
                @unlink($abs);
            }
            self::pruneEmptyDirsFor($filesWritten, $root . '/app');
            self::log([
                'package_code' => $code, 'package_name' => (string) $manifest['name'], 'version' => $version,
                'type' => self::TYPE_APPLICATION, 'app_id' => 0, 'app_dir' => $appDir,
                'action' => 'install', 'status' => 0,
                'menu_count' => count($menus), 'table_count' => count($tables), 'file_count' => count($filesWritten),
                'detail_json' => json_encode(['error' => $e->getMessage(), 'app_dir' => $appDir], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ], (int) ($opt['operator'] ?? 0));
            throw new \RuntimeException(ui_lang('ui_pkgmsg_app_install_failed_pre', '应用包安装失败（已清理落盘文件）：') . $e->getMessage(), 0, $e);
        }

        self::flushCache();

        $logId = self::log([
            'package_code' => $code, 'package_name' => (string) $manifest['name'], 'version' => $version,
            'type' => self::TYPE_APPLICATION, 'app_id' => $appId, 'app_dir' => $appDir,
            'action' => 'install', 'status' => 1,
            'menu_count' => count($result['menus']), 'table_count' => count($tables), 'file_count' => count($filesWritten),
            'detail_json' => json_encode([
                'backup'      => $bakDir,
                'meta'        => $result,
                'files'       => $filePlan,
                'entry'       => $manifest['entry']['menus'] ?? [],
                'data_import' => $dataImport ?? null,
                'manifest'    => [
                    'code' => $code, 'name' => (string) $manifest['name'], 'version' => $version,
                    'type' => self::TYPE_APPLICATION, 'requires' => (array) ($manifest['requires'] ?? []),
                ],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ], (int) ($opt['operator'] ?? 0));

        return [
            'log_id'   => $logId,
            'action'   => 'install',
            'type'     => self::TYPE_APPLICATION,
            'app_id'   => $appId,
            'app_dir'  => $appDir,
            'app_name' => $appName,
            'meta'     => $result,
            'data_import' => $dataImport ?? null,
            'files'    => $filePlan,
            'warnings' => array_values(array_map(static fn(array $i): string => (string) $i['text'],
                array_filter($report['items'], static fn(array $i): bool => $i['level'] === 'warn'))),
        ];
    }


    /**
     * 应用目录名归一化（新应用落盘目录 + 会话前缀，必须严格合法）
     *
     * @throws \RuntimeException 非法目录名
     */
    public static function normalizeAppDir(string $dir): string
    {
        $dir = strtolower(trim(str_replace('\\', '/', $dir)));
        if (preg_match('/^[a-z][a-z0-9_]{1,31}$/', $dir) !== 1) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_app_dir_invalid_pre', '应用目录名非法（小写字母开头、2~32 位字母数字下划线）：') . $dir);
        }
        return $dir;
    }


    /** 包内 `skeleton/` 下的文件（相对 skeleton/ 的路径） */
    private static function packageSkeletonFiles(string $stage): array
    {
        $dir = str_replace('\\', '/', rtrim($stage, '/\\')) . '/skeleton';
        $out = [];
        foreach (self::listFilesAbs($dir) as $abs) {
            $out[] = ltrim(substr($abs, strlen($dir)), '/');
        }
        sort($out);
        return $out;
    }


    /** 清理"本批文件写过的目录链"里留下的空目录（非空自动失败，不会误删） */
    private static function pruneEmptyDirsFor(array $absFiles, string $stopAt): void
    {
        $stop = str_replace('\\', '/', rtrim($stopAt, '/\\'));
        $dirs = [];
        foreach ($absFiles as $abs) {
            $d = str_replace('\\', '/', dirname((string) $abs));
            while (strlen($d) > strlen($stop) && str_starts_with($d, $stop . '/')) {
                $dirs[$d] = true;
                $next = dirname($d);
                if ($next === $d) {
                    break;
                }
                $d = $next;
            }
        }
        $dirs = array_keys($dirs);
        usort($dirs, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($dirs as $d) {
            @rmdir($d);
        }
    }


    /**
     * 安装决策（P1 升级语义，2026-09-20）
     *
     * @param string $pkgVersion       包内版本
     * @param string $installedVersion 目标环境已装版本（空串=未装）
     * @param bool   $allowDowngrade   是否放行降级
     * @return string `install`（首次安装 / 同版本幂等重装）或 `upgrade`（高版本差异安装，含显式放行的降级）
     * @throws \RuntimeException 低版本安装且未显式放行
     */
    public static function decideAction(string $pkgVersion, string $installedVersion, bool $allowDowngrade = false): string
    {
        if ($installedVersion === '') {
            return 'install';
        }
        $cmp = version_compare($pkgVersion, $installedVersion);
        if ($cmp > 0) {
            return 'upgrade';
        }
        if ($cmp < 0) {
            if ($allowDowngrade) {
                return 'upgrade'; // 降级也走"差异安装"同一条路径，只是版本号变小
            }
            throw new \RuntimeException(sprintf(
                '包版本 %s 低于目标环境已装版本 %s：降级安装被拒绝（确需降级请显式放行 allow_downgrade / --allow-downgrade）',
                $pkgVersion,
                $installedVersion
            ));
        }
        return 'install';
    }


    /**
     * 确保物理表存在（不存在则按主键建空表，列由随后的 cd_fieldset 写入自动 ADD）
     *
     * 为什么必须显式做：`\base\PkGen::insert('table', )` 走 **Query Builder**，**不触发**模型的
     * `onAfterInsert`（extend/data/model/Table.php 里那段自动建表），所以插入 cd_table 记录后物理表
     * 并不会自己出现；而 `data\model\Fieldset` 的 ADD COLUMN 事件又只在物理表已存在时才生效 ——
     * 两者叠加的后果是"cd_table 有记录、物理表不存在、列也没建"的半成品。
     * 2026-09-20 实测：目标库缺表时（真实客户环境的首装场景）装完 pkg_probe 后物理表根本没建。
     * reused 分支同样调用：记录在、物理表被安全删表 RENAME 走 / 客户手工删过时也能自愈。
     *
     * @return bool 是否本次新建
     */
    private static function ensurePhysicalTable(string $tableName, string $connect, string $pkId): bool
    {
        $connectName = $connect !== '' ? $connect : (string) config('database.default');
        // 安全取前缀（2026-09-21 收口）：非法连接名抛异常，不再静默丢前缀
        $prefix      = DataSource::prefix($connectName);
        $full        = $prefix . $tableName;
        if (FieldStructureService::tableExists($full, $connectName)) {
            return false;
        }
        FieldStructureService::createTable($full, $connectName, $pkId !== '' ? $pkId : 'id', []);
        return true;
    }


    /**
     * 元数据安装主体（**必须在事务内调用**）：ID 重映射 + 幂等 upsert
     *
     * 顺序 = 外键依赖自底向上：表 → 字段集 → 关联 → 菜单 → 动作 → 字段。
     * 全程维护 逻辑键 → 新 ID 映射，写子对象时回填。
     *
     * @return array{menus:array,actions:int,fields:int,tables:array,fieldsets:int,relations:int}
     */
    private static function installMeta(array $app, array $menus, array $actions, array $fields, array $tables, array $fieldsets, array $relations): array
    {
        $appId  = (string) $app['app_id'];
        $appDir = (string) $app['app_dir'];

        // ── ① 表：不存在则插入，存在则补齐列定义；**虚拟表只写元数据不建物理表**（P2）──
        $tableMap  = [];
        $tblResult = ['created' => [], 'reused' => []];
        foreach ($tables as $t) {
            $name      = (string) $t['table_name'];
            $connect   = self::resolveConnect((string) ($t['connect'] ?? ''));
            $isVirtual = (string) ($t['table_type'] ?? 'single') === 'virtual';
            $exist     = Db::name('table')->where('table_name', $name)->where('connect', $connect)->find();
            $row       = self::filterColumns('table', array_merge($t, ['connect' => $connect]));
            unset($row['id']);
            if ($exist) {
                if (!empty($exist['delete_time'])) {
                    $row['delete_time'] = null; // 复用软删记录（唯一索引 table_name+connect）
                }
                $row['table_status'] = $isVirtual ? 0 : 1;
                Db::name('table')->where('id', (string) $exist['id'])->update($row);
                $tableMap[$name] = (string) $exist['id'];
                $tblResult['reused'][] = $name;
                if (!$isVirtual) {
                    self::ensurePhysicalTable($name, $connect, (string) ($row['pk_id'] ?? 'id'));
                }
            } else {
                $row['table_status'] = $isVirtual ? 0 : $row['table_status'];
                $newId = \base\PkGen::insert('table', $row);
                $tableMap[$name] = $newId;
                $tblResult['created'][] = $name;
                if (!$isVirtual) {
                    self::ensurePhysicalTable($name, $connect, (string) ($row['pk_id'] ?? 'id'));
                }
            }
        }

        // ── ② 字段集：(table_name, field) 逻辑键 upsert；模型事件自动 ADD COLUMN ──
        //    关联实体（source_table_id / source_field_id）需要**两遍**：先建全部字段集拿到新 id，
        //    再回填"指向哪个表的哪个字段"（被指向的字段集可能在后半段才建，一遍写会漏）——P2
        $fieldsetMap = [];
        $fsCount = 0;
        foreach ($fieldsets as $fs) {
            $tName = (string) ($fs['_table_name'] ?? '');
            if (!isset($tableMap[$tName])) {
                continue;
            }
            $tId  = $tableMap[$tName];
            $fld  = (string) $fs['field'];
            $key  = $tName . '.' . $fld;
            $row  = self::filterColumns('fieldset', $fs);
            unset($row['id']);
            $row['table_id'] = $tId;
            $exist = Db::name('fieldset')->where('table_id', $tId)->where('field', $fld)->find();
            if ($exist) {
                if (!empty($exist['delete_time'])) {
                    $row['delete_time'] = null;
                }
                Db::name('fieldset')->where('id', (string) $exist['id'])->update($row);
                $fieldsetMap[$key] = (string) $exist['id'];
            } else {
                $fieldsetMap[$key] = \base\PkGen::insert('fieldset', $row);
            }
            $fsCount++;
        }
        // 第二遍：回填关联实体引用（表名 → 新 id；(表名,字段) → 新 fieldset id）
        foreach ($fieldsets as $fs) {
            $tName = (string) ($fs['_table_name'] ?? '');
            $key   = $tName . '.' . (string) ($fs['field'] ?? '');
            if (!isset($fieldsetMap[$key])) {
                continue;
            }
            $srcTableName = (string) ($fs['_source_table_name'] ?? '');
            $srcFieldKey  = (string) ($fs['_source_field_key'] ?? '');
            if ($srcTableName === '' && $srcFieldKey === '') {
                continue;
            }
            Db::name('fieldset')->where('id', $fieldsetMap[$key])->update([
                'source_table_id' => ($srcTableName !== '' && isset($tableMap[$srcTableName])) ? $tableMap[$srcTableName] : 0,
                'source_field_id' => ($srcFieldKey !== '' && isset($fieldsetMap[$srcFieldKey])) ? $fieldsetMap[$srcFieldKey] : 0,
            ]);
        }

        // ── ③ 关联：(table_name, type, sub_table, sub_key) upsert ──
        $relationMap = [];
        $relCount = 0;
        foreach ($relations as $rel) {
            $tName = (string) ($rel['_table_name'] ?? '');
            if (!isset($tableMap[$tName])) {
                continue;
            }
            $key = (string) ($rel['_key'] ?? self::relationKey($rel));
            $row = self::filterColumns('table_relation', $rel);
            unset($row['id']);
            $row['table_id'] = $tableMap[$tName];
            // 关系连接取自主表（2026-09-21 G5）：跨库关联不支持，故 connect 是派生值 ——
            // 以目标库里主表实际的 connect 为准（包的来源库连接名在目标环境可能不存在，不能照搬）
            $row['connect'] = DataSource::normalize((string) (Db::name('table')->where('id', (string) $row['table_id'])->value('connect') ?? ''));
            $exist = Db::name('table_relation')
                ->where('table_id', $row['table_id'])
                ->where('type', (string) $row['type'])
                ->where('sub_table', (string) ($row['sub_table'] ?? ''))
                ->where('sub_key', (string) ($row['sub_key'] ?? ''))
                ->find();
            if ($exist) {
                if (!empty($exist['delete_time'])) {
                    $row['delete_time'] = null;
                }
                Db::name('table_relation')->where('id', (string) $exist['id'])->update($row);
                $relationMap[$key] = (string) $exist['id'];
            } else {
                $relationMap[$key] = \base\PkGen::insert('table_relation', $row);
            }
            $relCount++;
        }

        // ── ④ 菜单：先全部插入（pid=0），再第二遍回填父级 ──
        $menuMap = [];
        $menuResult = [];
        foreach ($menus as $m) {
            $key  = (string) ($m['_key'] ?? '');
            $ctrl = (string) ($m['controller_name'] ?? '');
            $tName = (string) ($m['_table_name'] ?? '');
            $row  = self::filterColumns('menu', $m);
            unset($row['menu_id'], $row['pid']);
            $row['pid']     = 0;
            $row['app_id']  = $appId;
            $row['table_id'] = $tName !== '' && isset($tableMap[$tName]) ? $tableMap[$tName] : null;
            $exist = ($ctrl !== '' && $ctrl !== '-')
                ? Db::name('menu')->where('app_id', $appId)->where('controller_name', $ctrl)
                    ->where('menu_type', '<>', 'group')->find()
                : Db::name('menu')->where('app_id', $appId)->where('title', (string) $row['title'])
                    ->where('controller_name', $ctrl)->find();
            if ($exist) {
                if (!empty($exist['delete_time'])) {
                    $row['delete_time'] = null;
                }
                // 幂等更新：不覆盖已有的 is_sys（系统菜单保护）
                if (!empty($exist['is_sys'])) {
                    unset($row['is_sys']);
                }
                Db::name('menu')->where('menu_id', (string) $exist['menu_id'])->update($row);
                $menuMap[$key] = (string) $exist['menu_id'];
                $menuResult[] = ['key' => $key, 'title' => (string) $row['title'], 'menu_id' => (string) $exist['menu_id'], 'status' => 'updated'];
            } else {
                $newId = \base\PkGen::insert('menu', $row);
                $menuMap[$key] = $newId;
                $menuResult[] = ['key' => $key, 'title' => (string) $row['title'], 'menu_id' => $newId, 'status' => 'created'];
            }
        }
        // 第二遍：父级（父不在包内 → 保持顶层，避免悬空 pid）
        foreach ($menus as $m) {
            $pk = (string) ($m['_parent_key'] ?? '');
            $key = (string) ($m['_key'] ?? '');
            if ($pk === '' || !isset($menuMap[$pk], $menuMap[$key])) {
                continue;
            }
            Db::name('menu')->where('menu_id', $menuMap[$key])->update(['pid' => $menuMap[$pk]]);
        }

        // ── ⑤ 动作：(menu_key, action_name) upsert；parent 两遍 ──
        $actionMap = [];
        foreach ($actions as $a) {
            $key  = (string) ($a['_key'] ?? '');
            $mKey = (string) ($a['_menu_key'] ?? '');
            if (!isset($menuMap[$mKey])) {
                continue;
            }
            $row = self::filterColumns('action', $a);
            unset($row['id'], $row['parent_id'], $row['sql_query']);
            $row['menu_id']   = $menuMap[$mKey];
            $row['parent_id'] = 0;
            // 虚拟表数据源（P2）：逻辑键 → 本次建的表 id（找不到则置空）
            $sqTable = (string) ($a['_sql_query_table'] ?? '');
            $row['sql_query'] = ($sqTable !== '' && isset($tableMap[$sqTable])) ? $tableMap[$sqTable] : null;
            $exist = Db::name('action')->where('menu_id', $row['menu_id'])
                ->where('action_name', (string) $row['action_name'])->find();
            if ($exist) {
                if (!empty($exist['delete_time'])) {
                    $row['delete_time'] = null;
                }
                Db::name('action')->where('id', (string) $exist['id'])->update($row);
                $actionMap[$key] = (string) $exist['id'];
            } else {
                $actionMap[$key] = \base\PkGen::insert('action', $row);
            }
        }
        foreach ($actions as $a) {
            $pk  = (string) ($a['_parent_key'] ?? '');
            $key = (string) ($a['_key'] ?? '');
            if ($pk === '' || !isset($actionMap[$pk], $actionMap[$key])) {
                continue;
            }
            Db::name('action')->where('id', $actionMap[$key])->update(['parent_id' => $actionMap[$pk]]);
        }

        // ── ⑥ 字段：(menu_key, field) upsert；fieldset/sub_relation 重映射 ──
        //    注意 cd_field 主键是复合 (id, type)：id 自增分配，type 随快照写入
        $fieldCount = 0;
        foreach ($fields as $f) {
            $mKey = (string) ($f['_menu_key'] ?? '');
            if (!isset($menuMap[$mKey])) {
                continue;
            }
            $row = self::filterColumns('field', $f);
            unset($row['id'], $row['fieldset_id'], $row['sub_relation_id']);
            $row['menu_id'] = $menuMap[$mKey];
            $fsKey = (string) ($f['_fieldset_key'] ?? '');
            $row['fieldset_id'] = ($fsKey !== '' && isset($fieldsetMap[$fsKey])) ? $fieldsetMap[$fsKey] : null;
            // 子表关系（P2）：逻辑键 → 本次建的关联 id；找不到则置空（预检已提示）
            $relKey = (string) ($f['_relation_key'] ?? '');
            $row['sub_relation_id'] = ($relKey !== '' && isset($relationMap[$relKey])) ? $relationMap[$relKey] : null;
            $exist = Db::name('field')->where('menu_id', $row['menu_id'])->where('field', (string) $row['field'])->find();
            if ($exist) {
                Db::name('field')->where('id', (string) $exist['id'])->where('type', (int) $exist['type'])->update($row);
            } else {
                \base\PkGen::insert('field', $row);
            }
            $fieldCount++;
        }

        return [
            'menus'     => $menuResult,
            'actions'   => count($actionMap),
            'fields'    => $fieldCount,
            'tables'    => $tblResult,
            'fieldsets' => $fsCount,
            'relations' => $relCount,
        ];
    }


    // ============================================================
    // 6. 日志 / 历史 / 已装清单 / 卸载
    // ============================================================

    /**
     * 某应用内**当前已装**扩展包的运行时画像（升级判定与卸载都靠它）
     *
     * 数据来源＝`cd_package_log` 的 install/upgrade/uninstall 记录**按时间正序聚合**：
     *   · `menus` / `tables` / `files` = 本包历次安装**新建**出来的对象（并集）——
     *     卸载要删的正是这批；`updated` 的对象是目标环境原有的，卸载时**不动**；
     *   · 序号上"最后一次 uninstall 晚于最后一次 install/upgrade"即视为**未安装**（卸载后可再次安装）；
     *   · `requires` 取最近一次安装声明的依赖（卸载的"被依赖检查"据此反向扫描其它包）。
     *
     * 为什么要跨记录聚合而不是只看最后一次：**升级时表/菜单都是 `reused`**（已存在），
     * 只看最后一次会把"本包最初创建的表"误判成"客户既有的表"→ 卸载不敢动（或反过来误删）。
     *
     * @param string $code  包标识
     * @param $appId 目标应用
     * @return array{code:string,installed:bool,version:string,name:string,type:string,last_log_id:int,menus:array<int,int>,tables:array<int,string>,files:array<int,string>,requires:array}
     */
    public static function installedInfo(string $code, $appId): array
    {
        $out = [
            'code' => $code, 'installed' => false, 'version' => '', 'name' => '', 'type' => '',
            'last_log_id' => 0, 'menus' => [], 'tables' => [], 'files' => [], 'requires' => [],
        ];
        if ($code === '' || !has_id($appId)) {
            return $out;
        }

        $rows = PackageLog::where('package_code', $code)->where('app_id', $appId)
            ->whereIn('action', ['install', 'upgrade', 'uninstall'])
            ->whereNull('delete_time')
            ->order('id', 'asc')
            ->select()
            ->toArray();

        $menuIds = [];
        $tables  = [];
        $files   = [];
        $lastInstallId   = 0;
        $lastUninstallId = 0;

        foreach ($rows as $r) {
            $action = (string) $r['action'];
            if ((int) $r['status'] !== 1) {
                continue; // 失败记录不参与聚合（失败已回滚）
            }
            if ($action === 'uninstall') {
                $lastUninstallId = (string) $r['id'];
                continue;
            }
            $lastInstallId = (string) $r['id'];
            $out['version'] = (string) $r['version'];
            $out['name']    = (string) $r['package_name'];
            $out['type']    = (string) $r['type'];

            $d = json_decode((string) $r['detail_json'], true);
            $d = is_array($d) ? $d : [];
            foreach ((array) ($d['meta']['menus'] ?? []) as $m) {
                if (($m['status'] ?? '') === 'created' && !empty($m['menu_id'])) {
                    $menuIds[(string) $m['menu_id']] = true;
                }
            }
            foreach ((array) ($d['meta']['tables']['created'] ?? []) as $t) {
                $tables[(string) $t] = true;
            }
            foreach ((array) ($d['files']['written'] ?? []) as $f) {
                $files[(string) $f] = true;
            }
            if (!empty($d['manifest']['requires'])) {
                $out['requires'] = (array) $d['manifest']['requires'];
            }
        }

        $out['last_log_id'] = $lastInstallId;
        // 主键原生类型透传：数组键里 ULID 本就是字符串，`intval` 会把它们全压成 1
        // （int 时代的数字串键已由 PHP 自动规整为 int，无需再转）
        $out['menus']       = array_values(array_keys($menuIds));
        $out['tables']      = array_values(array_keys($tables));
        $out['files']       = array_values(array_keys($files));
        // 卸载记录更晚 → 已卸下（可再次安装）；从未装过 → false
        $out['installed']   = $lastInstallId > 0 && $lastInstallId > $lastUninstallId;
        if (!$out['installed']) {
            // 卸载后版本视为"未装"：否则"卸掉 v1.1.0 再装回 v1.0.0"会被降级闸门误拒
            // （2026-09-20 实测：卸载成功但重装 1.0.0 报"低于已装 1.1.0"）
            $out['version'] = '';
        }

        return $out;
    }


    /**
     * 某应用**当前已装**扩展包清单（admin「扩展管理」页与 `pack list --installed` 用）
     *
     * @return array<int,array{code:string,name:string,version:string,time:string,log_id:int,menus:int,tables:int,requires:array}>
     */
    public static function installedList($appId, int $limit = 100): array
    {
        $out = [];
        foreach (self::installedCodes($appId) as $code) {
            if (count($out) >= $limit) {
                break;
            }
            $info = self::installedInfo($code, $appId);
            if (!$info['installed']) {
                continue;
            }
            $row = PackageLog::find($info['last_log_id']);
            $out[] = [
                'code'     => $code,
                'name'     => $info['name'],
                'version'  => $info['version'],
                'time'     => $row ? self::formatTime($row->getData('create_time')) : '',
                'log_id'   => $info['last_log_id'],
                // 计数显示**当前活跃**的菜单/表（聚合集合里可能含历次升级后又被手工软删/卸载过的项）
                'menus'    => self::activeMenuCount($info['menus']),
                'tables'   => self::activeTableCount($info['tables']),
                'requires' => $info['requires'],
            ];
        }
        return $out;
    }


    /**
     * 卸载扩展包（P1，规划稿 §7「卸载」）
     *
     * 语义（**只动本包新建出来的东西**）：
     *   ① 菜单/动作/字段 **软删**（进回收站，可还原）；
     *   ② 本包新建的物理表走项目「安全删表」约定 **RENAME `del_{YYYYMMDD}_{表名}`**（绝不 DROP），
     *      并软删对应 `cd_table`；**仍被包外菜单引用的表跳过 RENAME**（否则会连带打断别人的功能）；
     *   ③ 本包写入的代码文件 **移动**到 `runtime/uninstall-{code}-{ts}/`（保留目录结构，可人工回搬）；
     *   ④ 被其它已装包 `requires` 引用时**拒绝卸载**（先卸依赖方）；
     *   ⑤ `dry_run=true` 只算计划不落任何动作（页面/CLI 先预览再确认）。
     *
     * @param string $code  包标识
     * @param $appId 目标应用
     * @param array  $opt   dry_run（bool）/ operator（int）
     * @return array{code:string,version:string,app_id:int,app_dir:string,dry_run?:bool,plan:array,result?:array,log_id?:int}
     * @throws \RuntimeException 未安装 / 被依赖 / 执行失败
     */
    public static function uninstall(string $code, $appId, array $opt = []): array
    {
        $code = self::normalizeCode($code);
        $app  = self::appById($appId);
        if (!$app) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_target_app_missing', '目标应用不存在: ') . $appId);
        }
        $info = self::installedInfo($code, $appId);
        if (!$info['installed']) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_ext_missing_pre', '该应用未安装扩展包：') . $code . ui_lang('ui_pkgmsg_ext_missing_suf', '（或已卸载）'));
        }

        // ④ 被依赖闸门（先卸依赖方）
        $blockers = self::dependentPackages($code, $appId);
        if ($blockers !== []) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_dep_blockers_pre', '以下已装扩展依赖本包，请先卸载它们：') . implode('；', $blockers));
        }

        $plan = self::uninstallPlan($info, $appId);
        $base = [
            'code'    => $code,
            'version' => (string) $info['version'],
            'app_id'  => $appId,
            'app_dir' => (string) $app['app_dir'],
            'plan'    => $plan,
        ];
        if (!empty($opt['dry_run'])) {
            return array_merge($base, ['dry_run' => true]);
        }

        $now    = time();
        $root   = rtrim((string) root_path(), '/\\');
        $menuIds = array_column($plan['menus'], 'menu_id');

        // ①② 元数据（事务内）
        Db::startTrans();
        try {
            foreach (array_chunk($menuIds, 200) as $chunk) {
                Db::name('menu')->whereIn('menu_id', $chunk)->whereNull('delete_time')->update(['delete_time' => $now]);
                Db::name('action')->whereIn('menu_id', $chunk)->whereNull('delete_time')->update(['delete_time' => $now]);
                Db::name('field')->whereIn('menu_id', $chunk)->whereNull('delete_time')->update(['delete_time' => $now]);
            }
            foreach ($plan['tables'] as $t) {
                $row = Db::name('table')->where('id', (string) $t['table_id'])->find();
                if (!$row) {
                    continue;
                }
                $connect = self::resolveConnect((string) ($row['connect'] ?? ''));
                $connect = $connect !== '' ? $connect : (string) config('database.default');
                $prefix  = DataSource::prefix($connect);
                $full    = $prefix . (string) $t['table_name'];
                if (FieldStructureService::tableExists($full, $connect)) {
                    FieldStructureService::dropTableSafe($full, $connect);
                }
                Db::name('table')->where('id', (string) $t['table_id'])->update(['delete_time' => $now]);
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            self::log([
                'package_code' => $code, 'package_name' => (string) $info['name'], 'version' => (string) $info['version'],
                'type' => (string) $info['type'], 'app_id' => $appId, 'app_dir' => (string) $app['app_dir'],
                'action' => 'uninstall', 'status' => 0,
                'menu_count' => count($menuIds), 'table_count' => count($plan['tables']), 'file_count' => 0,
                'detail_json' => json_encode(['error' => $e->getMessage(), 'plan' => $plan], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ], (int) ($opt['operator'] ?? 0));
            throw new \RuntimeException(ui_lang('ui_pkgmsg_uninstall_rollback_pre', '卸载失败（元数据已回滚）：') . $e->getMessage(), 0, $e);
        }

        // ③ 代码文件移到 runtime/uninstall-{code}-{ts}/
        $moved = self::moveFilesToUninstall($plan['files'], $code, $root, (string) $app['app_dir']);

        self::flushCache();

        $result = [
            'menus_disabled'  => $menuIds,
            'tables_renamed'  => array_column($plan['tables'], 'table_name'),
            'tables_kept'     => array_column($plan['tables_kept'], 'table_name'),
            'files_moved'     => $moved['moved'],
            'files_missing'   => $moved['missing'],
            'files_dir'       => $moved['dir'],
        ];
        $logId = self::log([
            'package_code' => $code, 'package_name' => (string) $info['name'], 'version' => (string) $info['version'],
            'type' => (string) $info['type'], 'app_id' => $appId, 'app_dir' => (string) $app['app_dir'],
            'action' => 'uninstall', 'status' => 1,
            'menu_count' => count($menuIds), 'table_count' => count($plan['tables']), 'file_count' => count($moved['moved']),
            'detail_json' => json_encode(array_merge($result, [
                'manifest' => ['code' => $code, 'name' => (string) $info['name'], 'version' => (string) $info['version'], 'requires' => $info['requires']],
            ]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ], (int) ($opt['operator'] ?? 0));

        return array_merge($base, ['dry_run' => false, 'result' => $result, 'log_id' => $logId]);
    }


    /**
     * 卸载计划（只读）：算出"会软删哪些菜单 / 会 RENAME 哪些表 / 会移走哪些文件"
     *
     * @return array{menus:array,tables:array,tables_kept:array,files:array,files_missing:array}
     */
    private static function uninstallPlan(array $info, $appId): array
    {
        $plan = ['menus' => [], 'tables' => [], 'tables_kept' => [], 'files' => [], 'files_missing' => []];

        // ① 菜单：本包新建、且当前仍存在未软删的
        if ($info['menus'] !== []) {
            $rows = Db::name('menu')->whereIn('menu_id', $info['menus'])->whereNull('delete_time')
                ->field('menu_id,title,controller_name')->select()->toArray();
            foreach ($rows as $r) {
                $plan['menus'][] = [
                    'menu_id'         => (string) $r['menu_id'],
                    'title'           => (string) $r['title'],
                    'controller_name' => (string) $r['controller_name'],
                ];
            }
        }
        $excludeMenuIds = array_column($plan['menus'], 'menu_id');

        // ② 表：本包新建的；**仍被包外菜单引用 → 保留**（不 RENAME，避免打断别人的功能）
        foreach ($info['tables'] as $name) {
            $row = Db::name('table')->where('table_name', $name)->whereNull('delete_time')->find();
            if (!$row) {
                continue;
            }
            if (self::tableStillReferenced((string) $row['id'], $excludeMenuIds)) {
                $plan['tables_kept'][] = ['table_name' => $name, 'reason' => '仍被其它菜单引用（跨包/跨应用），保留物理表'];
                continue;
            }
            $plan['tables'][] = ['table_name' => $name, 'table_id' => (string) $row['id']];
        }

        // ③ 文件：仍存在的才移动；已不存在的记入 files_missing（人工删过）
        $root = rtrim((string) root_path(), '/\\');
        foreach ($info['files'] as $rel) {
            if (is_file($root . '/' . $rel)) {
                $plan['files'][] = $rel;
            } else {
                $plan['files_missing'][] = $rel;
            }
        }

        return $plan;
    }


    /**
     * 表是否仍被"包外"菜单引用（决定卸载时敢不敢 RENAME）
     *
     * 判定范围是**全库**而非仅目标应用：公共表（如 cd_user/cd_file）可能被多个应用引用，
     * 只按当前应用判断会把别人的功能一起删掉。`$excludeMenuIds` = 本包即将软删的菜单。
     */
    private static function tableStillReferenced($tableId, array $excludeMenuIds): bool
    {
        $q = Db::name('menu')->where('table_id', $tableId)->whereNull('delete_time');
        if ($excludeMenuIds !== []) {
            $q->whereNotIn('menu_id', $excludeMenuIds);
        }
        return (bool) $q->find();
    }


    /** 指定菜单集合中"仍然活跃"（未软删）的数量 */
    private static function activeMenuCount(array $menuIds): int
    {
        if ($menuIds === []) {
            return 0;
        }
        return (int) Db::name('menu')->whereIn('menu_id', $menuIds)->whereNull('delete_time')->count();
    }


    /** 指定表名集合中"仍然活跃"（cd_table 未软删）的数量 */
    private static function activeTableCount(array $tableNames): int
    {
        if ($tableNames === []) {
            return 0;
        }
        return (int) Db::name('table')->whereIn('table_name', $tableNames)->whereNull('delete_time')->count();
    }


    /** 该应用"当前已装"的全部包标识 */
    private static function installedCodes($appId): array    {
        $codes = PackageLog::where('app_id', $appId)
            ->whereIn('action', ['install', 'upgrade', 'uninstall'])
            ->whereNull('delete_time')
            ->group('package_code')
            ->column('package_code');
        return array_values(array_map('strval', $codes));
    }


    /**
     * 依赖本包（`requires` 指向 `$code`）的其它已装包（卸载闸门）
     *
     * @return array<int,string> 形如 `other_pkg（要求 >=1.0.0）`
     */
    private static function dependentPackages(string $code, $appId): array
    {
        $out = [];
        foreach (self::installedCodes($appId) as $other) {
            if ($other === $code) {
                continue;
            }
            $info = self::installedInfo($other, $appId);
            if (!$info['installed']) {
                continue;
            }
            foreach ((array) $info['requires'] as $req) {
                if ((string) ($req['code'] ?? '') === $code) {
                    $out[] = $other . (($req['version'] ?? '') !== '' ? '（要求 ' . (string) $req['version'] . '）' : '');
                }
            }
        }
        return $out;
    }


    /**
     * 把本包写入的代码文件移动到 `runtime/uninstall-{code}-{ts}/`（保留相对路径，便于人工回搬）
     *
     * @param array<int,string> $rels 相对项目根路径
     * @param string            $appDir 目标应用目录（落盘白名单判定用，与安装同口径）
     * @return array{moved:array<int,string>,missing:array<int,string>,dir:string}
     */
    private static function moveFilesToUninstall(array $rels, string $code, string $root, string $appDir): array
    {
        $dir   = self::runtimeRoot() . 'uninstall-' . $code . '-' . date('YmdHis');
        $moved = [];
        $missing = [];
        foreach ($rels as $rel) {
            $rel = ltrim(str_replace('\\', '/', (string) $rel), '/');
            $abs = $root . '/' . $rel;
            if (!is_file($abs)) {
                $missing[] = $rel;
                continue;
            }
            if (!self::isAllowedCodePath($rel, $appDir)) {
                // 白名单之外的路径不移动（本包只可能写过白名单内的文件；越界说明元数据被污染）
                $missing[] = $rel;
                continue;
            }
            $dst = $dir . '/' . $rel;
            self::mkDir(dirname($dst));
            if (@rename($abs, $dst)) {
                $moved[] = $rel;
            } else {
                $missing[] = $rel;
            }
        }

        // 移走文件后清理留下的空目录（自底向上试删，非空即自动失败——不会误删他人文件）
        $dirs = [];
        foreach ($moved as $rel) {
            $d = dirname($root . '/' . $rel);
            while (strlen($d) > strlen($root) + 1) {
                $dirs[$d] = true;
                $next = dirname($d);
                if ($next === $d) {
                    break;
                }
                $d = $next;
            }
        }
        $dirs = array_keys($dirs);
        usort($dirs, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($dirs as $d) {
            @rmdir($d);
        }

        return ['moved' => $moved, 'missing' => $missing, 'dir' => $dir];
    }


    /**
     * 手工回滚一次安装（恢复备份文件 + 软删本次新增的元数据）
     *
     * 边界（P0）：**不删物理表**（安全删表属卸载流程，P1）；只把 cd_table 记录还原/软删。
     *
     * @param int|string $logId cd_package_log.id（action=install 且 status=1；int 自增或 ULID 字符串）
     * @return array 回滚摘要
     * @throws \RuntimeException 日志不存在 / 不是可回滚记录
     */
    public static function rollback(int|string $logId): array
    {
        $log = PackageLog::find($logId);
        if (!$log) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_log_missing_pre', '安装记录不存在: ') . $logId);
        }
        $detail = json_decode((string) $log['detail_json'], true) ?: [];
        $bak    = (string) ($detail['backup'] ?? '');
        if ((string) $log['action'] !== 'install' || (int) $log['status'] !== 1) {
            throw new \RuntimeException(ui_lang('ui_pkgmsg_rollback_only_success', '只有「安装成功」的记录可以回滚'));
        }

        $restored = 0;
        // ① 还原备份文件（备份目录下 files/ 保留被覆盖前的原文件）
        $bakFiles = $bak !== '' ? str_replace('\\', '/', $bak) . '/files' : '';
        if ($bakFiles !== '' && is_dir($bakFiles)) {
            $root = str_replace('\\', '/', rtrim((string) root_path(), '/\\'));
            foreach (self::listFilesAbs($bakFiles) as $abs) {
                $rel = ltrim(substr($abs, strlen($bakFiles)), '/');
                $target = $root . '/' . $rel;
                self::mkDir(dirname($target));
                if (@copy($abs, $target)) {
                    $restored++;
                }
            }
        }

        // ② 软删本次新建的菜单/动作/字段（有 id 记录才动，避免误删人工新增）
        $now  = time();
        $meta = (array) ($detail['meta'] ?? []);
        $menuIds = [];
        foreach ((array) ($meta['menus'] ?? []) as $m) {
            if (($m['status'] ?? '') === 'created' && !empty($m['menu_id'])) {
                $menuIds[] = (string) $m['menu_id'];
            }
        }
        foreach (array_chunk($menuIds, 200) as $chunk) {
            Db::name('menu')->whereIn('menu_id', $chunk)->update(['delete_time' => $now]);
            Db::name('action')->whereIn('menu_id', $chunk)->whereNull('delete_time')->update(['delete_time' => $now]);
            Db::name('field')->whereIn('menu_id', $chunk)->whereNull('delete_time')->update(['delete_time' => $now]);
        }

        self::log([
            'package_code' => (string) $log['package_code'],
            'package_name' => (string) $log['package_name'],
            'version'      => (string) $log['version'],
            'type'         => (string) $log['type'],
            'app_id'       => (string) $log['app_id'],
            'app_dir'      => (string) $log['app_dir'],
            'action'       => 'rollback',
            'status'       => 1,
            'menu_count'   => count($menuIds),
            'table_count'  => 0,
            'file_count'   => $restored,
            'detail_json'  => json_encode(['rollback_of' => $logId, 'restored_files' => $restored], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ], (int) ($log['operator'] ?? 0));

        return ['log_id' => $logId, 'restored_files' => $restored, 'disabled_menus' => $menuIds];
    }


    /**
     * 导出示例数据到包目录（`data/{table}.php`）
     *
     * **默认导出全部表**（`--with-data`），也可只导指定表（`--with-data=user,role`）。
     * 行内**保留主键原值**作为"旧 id 锚点"（导入时用它建 `old→new` 映射回填 `pid`），
     * 并剔除 `delete_time`（软删标记不该跟着走）。
     *
     * @param array<int,string> $tableNames 目标表（空=闭包内全部表）
     * @param array<int,string> $allTables  闭包内全部表名（`$tableNames` 为空时取它）
     * @return array{tables:array<string,int>,rows:int}
     */
    private static function exportTableData(array $tableNames, array $allTables, string $stage): array
    {
        $targets = $tableNames !== [] ? array_values(array_intersect($tableNames, $allTables)) : $allTables;
        $info    = ['tables' => [], 'rows' => 0];
        foreach ($targets as $name) {
            $rows = Db::name($name)->limit(self::DATA_ROWS_LIMIT)->select()->toArray();
            foreach ($rows as &$r) {
                unset($r['delete_time']);
            }
            unset($r);
            self::writePhpArray(
                $stage . '/' . self::DATA_DIR . '/' . $name . '.php',
                ['table' => $name, 'rows' => $rows],
                '示例数据 ' . $name
            );
            $info['tables'][$name] = count($rows);
            $info['rows'] += count($rows);
        }
        return $info;
    }


    /**
     * 导入包内示例数据（**安装时显式开启**才跑：`--import-data[=表名,表名]`）
     *
     * 口径（P2）：
     *   · 只导入目标表**实际存在的列**（按列集合交集），主键由目标库自增分配；
     *   · 用行内保留的旧主键建 `old → new` 映射，第二遍回填 **`pid` 自引用**（层级/树形数据才自洽）；
     *   · 其余外键列**不做**跨表重写（示例数据只保证"本表自洽"），需要严格引用的场景请用"数据字典/独立表"；
     *   · 不查重、不清表：目标表已有数据时是**追加**（重复导入会翻倍，报告里明示）。
     *
     * @param array<int,string> $wanted 只导这些表（空=包内全部有数据的表）
     * @return array{tables:array<string,int>,rows:int,skipped:array<int,string>}
     */
    private static function importTableData(string $stage, array $wanted = []): array
    {
        $dir = str_replace('\\', '/', rtrim($stage, '/\\')) . '/' . self::DATA_DIR;
        $out = ['tables' => [], 'rows' => 0, 'skipped' => []];
        if (!is_dir($dir)) {
            return $out;
        }
        foreach (self::listFilesAbs($dir) as $abs) {
            $name = (string) pathinfo($abs, PATHINFO_FILENAME);
            if ($wanted !== [] && !in_array($name, $wanted, true)) {
                continue;
            }
            // 目标表必须已存在（本次安装建过 / 客户既有）——不存在则跳过并报告
            $row = Db::name('table')->where('table_name', $name)->whereNull('delete_time')->find();
            if (!$row) {
                $out['skipped'][] = $name . '（目标环境没有该表）';
                continue;
            }
            $payload = self::readPhpArray($abs);
            $rows    = (array) ($payload['rows'] ?? []);
            if ($rows === []) {
                continue;
            }
            $pk   = (string) ($row['pk_id'] ?? 'id') ?: 'id';
            $cols = self::tableColumns($name);
            $map  = [];
            $pend = [];
            foreach ($rows as $r) {
                // 主键可为 ULID：旧 id 一律按**字符串**参与映射（`(int)` 会把 ULID 截断成数字前缀，
                // 导致 map 键错位 → pid 回填指错父级）。int 自增时代字符串键与整型键在 PHP 里等价。
                $oldId   = (string) ($r[$pk] ?? '');
                $hasOld  = !($oldId === '' || $oldId === '0');
                $oldPid  = isset($r['pid']) ? (string) $r['pid'] : null;
                $insert = [];
                foreach ($r as $k => $v) {
                    if ($k === $pk || $k === 'delete_time' || !isset($cols[$k])) {
                        continue; // 主键自增、软删标记丢弃；目标表没有的列跳过
                    }
                    $insert[$k] = $v;
                }
                $newId = \base\PkGen::insert($name, $insert);
                if ($hasOld) {
                    $map[$oldId] = $newId;
                }
                if ($oldPid !== null) {
                    $pend[] = ['new' => $newId, 'pid' => $oldPid];
                }
            }
            // 第二遍：回填 pid（树形/层级数据）
            if ($map !== [] && isset($cols['pid'])) {
                foreach ($pend as $p) {
                    $oldPid = (string) $p['pid'];
                    $hasPid = !($oldPid === '' || $oldPid === '0');
                    $newPid = $hasPid && isset($map[$oldPid]) ? $map[$oldPid] : 0;
                    if ((string) $newPid !== $oldPid) {
                        Db::name($name)->where($pk, $p['new'])->update(['pid' => $newPid]);
                    }
                }
            }
            $out['tables'][$name] = count($rows);
            $out['rows'] += count($rows);
        }
        return $out;
    }


    /** 包内示例数据的表清单（预检/安装计划用） */
    private static function packageDataTables(string $stage): array
    {
        $dir = str_replace('\\', '/', rtrim($stage, '/\\')) . '/' . self::DATA_DIR;
        $out = [];
        foreach (self::listFilesAbs($dir) as $abs) {
            $out[] = (string) pathinfo($abs, PATHINFO_FILENAME);
        }
        sort($out);
        return $out;
    }

}
