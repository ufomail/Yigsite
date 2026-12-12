<?php
namespace base;

use think\facade\Db;

/**
 * 界面词条自动翻译（cd_ui_lang → 有道智云；2026-09-14 接入多语言维护）
 *
 * 职责：把**基准语言**（`config('lang.default_lang')`，本项目 zh-cn）的词条，
 * 经 `base\TranslateService` 译为各目标语言并写回 `cd_ui_lang`。
 *
 * 调用方（共用同一份逻辑，避免 CLI 与后台按钮各写一遍）：
 *   - CLI：`php gtsys lang translate --lang=ja-jp [--limit=] [--force] [--dry-run]`
 *   - 后台入口：**已于 2026-09-17 随 sys「界面语言」菜单（menu 120）一起移除**
 *     （原接法：菜单加 type16 动作 → `app\sys\controller\Uilang::autoTranslate()`（`@gen:keep`）
 *     → `app\sys\service\UiLangService::autoTranslate()` → 本类 `run()`）。
 *     若要在其它应用（如 admin 的「界面语言」菜单 137）恢复按钮入口，照上述三段接法即可，
 *     翻译逻辑本身无需改动（本类不依赖任何应用目录）。
 *
 * 安全默认（与 `php gtsys lang patch` 的"只补不覆盖"同思路）：
 *   - **只填空缺**：目标语言缺行 / 值为空 / 已软删时才写；`$force=true` 才覆盖已有译文
 *     —— 避免把人工校对过的译文冲回机翻；
 *   - **不写坏数据**：译文为空、或与原文相同（专有名词等）时跳过，保持原文回退；
 *   - **失败可见**：接口异常直接抛出（由调用方回执/中断）；接口**未回传**的原文汇总在
 *     `unmatched` 中返回，调用方据此提示"共 N 条未翻译"，不静默。
 *
 * 交付边界：本类在 extend/base/（交付物），不引用 app\sys\*。
 */
class UiLangTranslate
{
    /** 词条来源标记（写入 cd_ui_lang.source） */
    public const SOURCE_TAG = 'translate';

    /** 词条来源说明（写入 cd_ui_lang.note） */
    public const SOURCE_NOTE = '自动翻译（有道智云）';

    /**
     * 机翻兜底的默认域（2026-10-01）：只翻**元数据名称**，不碰 `ui_*` 界面基线文案
     *
     * 为什么要有这个常量、且定义在交付物侧：
     *   · 内容原因：`ui_*` 里含占位符与标记（`%s` / `<code>` / `**`），机翻会把它们拆坏 ——
     *     2026-09-30 实测 900 条 ja 机翻因此被整体软删；而元数据名称是短名词，机翻至少形态可控。
     *   · 位置原因：调用方有**两个**（工具台 CLI `app\sys\command\Lang` 与后台「语言包管理」按钮
     *     `app\admin\service\UiLangService`），而**业务应用不得引用 `app\sys\*`**（红线 R5）。
     *     常量放这里，两侧引用同一份，避免"CLI 收窄了、按钮没收窄"的行为漂移。
     *
     * ⚠ 机翻质量实测（同日）：英文可接受（导出 → Export）；**日语不可用** —— 会给出
     * `応用です` / `ごみ箱です` / `追加します` 这类"句子 + です/します 敬体"形态，
     * 且词义可能错（"应用"译成「応用」而非「アプリ」）。故机翻产出必须人工复核：
     * `php gtsys lang list --lang=<语言> --source=translate`。
     */
    public const META_DOMAINS = ['menu', 'field', 'action'];

    /**
     * 「源已变更」标记（写在 cd_ui_lang.note 上，2026-09-16）
     *
     * 元数据（cd_menu.title / cd_field.name / cd_action.name）改名后，基准语言词条被同步为新文案，
     * 而各目标语言的现有译文对应的是**旧文案**。工具台侧（`app\sys\service\MetaUiLangSync`）不改译文值
     * （译文是人工/机翻成果，清空会让外文界面回退中文），只在 note 尾部追加本标记。
     *
     * 本类把带标记的行**视为待译**（默认"只填空缺"模式也会重译它），重译后 note 被重写为
     * {@see SOURCE_NOTE}，标记自然消失 —— 这样"标记"才是闭环的，而不是一条无人处理的备注。
     *
     * 常量定义在此（交付物侧）：extend/base 不反向依赖 app\sys\*。
     */
    public const STALE_TAG = '[源已变更]';

    /** 基准语言标识 */
    public static function baseLang(): string
    {
        return strtolower(trim((string) config('lang.default_lang', 'zh-cn'))) ?: 'zh-cn';
    }

    /**
     * 该译文行是否带「源已变更」标记
     *
     * 带标记 = 基准语言文案已变、译文对应的是旧文案 → 视为待译（绕开"只填空缺"的跳过分支）。
     *
     * @param array|null $row cd_ui_lang 行（含 note；null = 无该行）
     * @return bool
     */
    protected static function isStale(?array $row): bool
    {
        if (!is_array($row)) {
            return false;
        }

        return strpos((string) ($row['note'] ?? ''), self::STALE_TAG) !== false;
    }

    /**
     * 执行自动翻译
     *
     * @param string[]      $targets 目标语言标识（不含基准语言；空/等于基准的项自动跳过）
     * @param bool          $force   是否覆盖已有译文（默认只填空缺）
     * @param int           $limit   每个语言本次最多处理条数（0=不限；防额度/超时）
     * @param bool          $dryRun  只统计与预览（不调接口、不写库）
     * @param callable|null $log     日志回调 `fn(string $line, string $level)`，level ∈ info|warn|error
     * @param string[]      $domains 限定元数据域（field/action/menu，2026-10-01 新增）；空 = 全部词条
     * @return array{
     *   error:?string, planned:int, written:int, insert:int, update:int, skipped:int,
     *   unmatched:array<int,string>, per_lang:array<string,array{planned:int,limited:int,insert:int,update:int,skipped:int,unmatched:int}>
     * }
     * @throws \RuntimeException 翻译接口异常（调用方可据此中断后续语言）
     */
    public static function run(
        array $targets,
        bool $force = false,
        int $limit = 0,
        bool $dryRun = false,
        ?callable $log = null,
        array $domains = []
    ): array {
        $emit = static function (string $line, string $level = 'info') use ($log): void {
            if ($log !== null) {
                $log($line, $level);
            }
        };

        $out = [
            'error'     => null,
            'planned'   => 0,
            'written'   => 0,
            'insert'    => 0,
            'update'    => 0,
            'skipped'   => 0,
            'unmatched' => [],
            'per_lang'  => [],
        ];

        if (!TranslateService::isEnabled()) {
            $out['error'] = TranslateService::disabledReason();
            $emit($out['error'], 'error');
            return $out;
        }

        $base = self::baseLang();

        // 基准语言词条（仅未软删且值非空）
        $baseRows = Db::name('ui_lang')->where('lang', $base)->whereNull('delete_time')->column('value', 'item');
        $baseRows = array_filter(
            array_map(static fn($v): string => trim((string) $v), $baseRows),
            static fn(string $v): bool => $v !== ''
        );
        if (!$baseRows) {
            $out['error'] = '基准语言（' . $base . '）没有可用词条，请先执行：php gtsys lang patch';
            $emit($out['error'], 'error');
            return $out;
        }
        $emit('基准词条：' . count($baseRows) . ' 条', 'info');

        // 域限定（2026-10-01）：只翻元数据名称（field_/action_/menu_），不碰 ui_* 界面基线文案。
        // 为什么必须留这个开关：ui_* 里含占位符与标记（`%s` / `<code>` / `**`），机翻会把它们拆坏 ——
        // 2026-09-30 实测 900 条 ja 机翻因此被整体软删；而元数据名称是短名词，机翻质量可接受。
        // 放在基准词条集合上过滤（而非 pending 之后）：各语言的 planned 统计随之正确。
        if ($domains !== []) {
            $baseRows = array_filter(
                $baseRows,
                static function (string $v, string $item) use ($domains): bool {
                    foreach ($domains as $d) {
                        if (strpos($item, (string) $d . '_') === 0) { return true; }
                    }
                    return false;
                },
                ARRAY_FILTER_USE_BOTH
            );
            if (!$baseRows) {
                $out['error'] = '域限定（' . implode(',', $domains) . '）后没有可用基准词条';
                $emit($out['error'], 'error');
                return $out;
            }
            $emit('域限定：' . implode(',', $domains) . ' → 基准词条 ' . count($baseRows) . ' 条', 'info');
        }

        $limit = max(0, $limit);

        foreach ($targets as $langRaw) {
            $lang = strtolower(trim((string) $langRaw));
            if ($lang === '' || $lang === $base) {
                continue;
            }

            // 现有词条（含软删，用于区分插入/还原/覆盖；note 用于识别「源已变更」待重译行）
            $existing = Db::name('ui_lang')->where('lang', $lang)->column('value,delete_time,note', 'item');

            $pending = [];
            foreach ($baseRows as $item => $baseValue) {
                $row = $existing[$item] ?? null;
                if ($force
                    || $row === null
                    || trim((string) ($row['value'] ?? '')) === ''
                    || ($row['delete_time'] ?? null) !== null
                    || self::isStale($row)) {
                    $pending[$item] = $baseValue;
                }
            }

            $planned = count($pending);
            $stat = ['planned' => $planned, 'limited' => 0, 'insert' => 0, 'update' => 0, 'skipped' => 0, 'unmatched' => 0];

            if ($planned === 0) {
                $emit("  [{$lang}] 已无缺失词条（如需覆盖已有译文请加 --force）", 'info');
                $out['per_lang'][$lang] = $stat;
                continue;
            }

            if ($limit > 0 && $planned > $limit) {
                $pending = array_slice($pending, 0, $limit, true);
            }
            $stat['limited'] = count($pending);
            $out['planned'] += $planned;

            $emit(sprintf(
                '  [%s] 待译 %d 条%s',
                $lang,
                $planned,
                $stat['limited'] < $planned ? '（本次 ' . $stat['limited'] . ' 条）' : ''
            ), 'info');

            if ($dryRun) {
                $n = 0;
                foreach ($pending as $item => $text) {
                    $emit("      ~ {$item} = {$text}", 'info');
                    if (++$n >= 10) {
                        $emit('      …（其余略）', 'info');
                        break;
                    }
                }
                $out['per_lang'][$lang] = $stat;
                continue;
            }

            // 目标语言的 language_code（映射兜底；引擎内置映射优先）
            $langCode = (string) (Db::name('language')->where('language_ab', $lang)->value('language_code') ?? '');

            $unmatched = [];
            $map = TranslateService::translate(
                array_values($pending),
                $base,
                $lang,
                false,
                $langCode !== '' ? $langCode : null,
                $unmatched
            );

            $insert = [];
            foreach ($pending as $item => $text) {
                $translated = trim((string) ($map[$text] ?? ''));
                // 未取到译文 / 译文与原文相同 → 跳过（保持原文回退，不写坏数据）
                if ($translated === '' || $translated === $text) {
                    $stat['skipped']++;
                    continue;
                }
                $row = $existing[$item] ?? null;
                if ($row === null) {
                    $insert[] = [
                        'lang'   => $lang,
                        'item'   => $item,
                        'value'  => $translated,
                        'source' => self::SOURCE_TAG,
                        'note'   => self::SOURCE_NOTE,
                    ];
                } else {
                    Db::name('ui_lang')
                        ->where('lang', $lang)
                        ->where('item', $item)
                        ->update([
                            'value'       => $translated,
                            'delete_time' => null,
                            'source'      => self::SOURCE_TAG,
                            'note'        => self::SOURCE_NOTE,
                        ]);
                    $stat['update']++;
                }
            }
            if ($insert) {
                // 查询构造器不触发模型事件 → ULID 主键表须显式补主键
                Db::name('ui_lang')->insertAll(PkGen::fillAll('ui_lang', $insert));
                $stat['insert'] = count($insert);
            }

            // 词条包缓存（base\UiLang）清该语言，改动即时可见
            UiLang::flush($lang);

            $stat['unmatched'] = count($unmatched);
            $out['per_lang'][$lang] = $stat;
            $out['insert']  += $stat['insert'];
            $out['update']  += $stat['update'];
            $out['skipped'] += $stat['skipped'];
            $out['written'] += $stat['insert'] + $stat['update'];
            $out['unmatched'] = array_merge($out['unmatched'], $unmatched);

            $emit(sprintf(
                '      写入 %d 条（新增 %d / 更新 %d），跳过 %d 条，未译 %d 条',
                $stat['insert'] + $stat['update'],
                $stat['insert'],
                $stat['update'],
                $stat['skipped'],
                $stat['unmatched']
            ), 'info');
            if ($unmatched) {
                $emit('      <comment>接口未回传（保持原文）：</comment>'
                    . implode(', ', array_slice($unmatched, 0, 5))
                    . (count($unmatched) > 5 ? ' …' : ''), 'warn');
            }
        }

        return $out;
    }
}
