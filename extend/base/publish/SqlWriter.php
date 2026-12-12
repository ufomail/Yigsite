<?php

namespace base\publish;

/**
 * 发布 SQL 落盘与语句解析（`php gtsys publish` 的“可回滚”底座）
 *
 * ## 为什么单独一个类
 *
 * 环境发布要同时产出**正向 SQL**与**回滚 SQL**（安全红线 4），两者都必须能在事后
 * 直接交给数据库执行。把“文件命名 / 原子写盘 / 语句切分 / 字面量转义”收在一处，
 * 命令层与三个 differ 只负责“算什么”，不各写一份落盘逻辑。
 *
 * ## 文件契约
 *
 * ```
 * runtime/publish-20261107-181500-schema-forward.sql
 * runtime/publish-20261107-181500-schema-rollback.sql
 * ```
 *
 * 文件头带 `-- gtsys publish ...` 注释；每条语句以 `;` 结尾。回滚命令用
 * `splitStatements()` 解析，支持字符串内部的 `;`、反引号与转义引号。
 *
 * @author guangtui
 */
class SqlWriter
{
    /** 文件头标记：回滚命令据此识别“这是本命令产出的文件”（仍允许手写，但先做路径白名单） */
    public const HEADER = '-- gtsys publish';

    /** 输出目录（默认 runtime/；单测传临时目录） */
    private string $dir;

    public function __construct(?string $dir = null)
    {
        $default  = function_exists('runtime_path')
            ? runtime_path()
            : dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'runtime';
        $this->dir = rtrim($dir !== null && $dir !== '' ? $dir : $default, DIRECTORY_SEPARATOR);
    }

    /**
     * 写一对“正向 + 回滚”SQL 文件
     *
     * @param string   $section    分项名（schema / meta / data）
     * @param string[] $forward    正向语句（按执行顺序）
     * @param string[] $rollback   回滚语句（按执行顺序，调用方负责“逆序”）
     * @param array    $meta       仅用于文件头的定位信息（source / target；**不得放口令**）
     * @return array{forward:string,rollback:string,stamp:string}
     */
    public function write(string $section, array $forward, array $rollback, array $meta = []): array
    {
        $stamp   = date('Ymd-His');
        $forward = array_values(array_filter(array_map('strval', $forward), static fn(string $s): bool => trim($s) !== ''));
        $rollback = array_values(array_filter(array_map('strval', $rollback), static fn(string $s): bool => trim($s) !== ''));

        $forwardFile  = $this->dir . DIRECTORY_SEPARATOR . sprintf('publish-%s-%s-forward.sql', $stamp, $this->safeSection($section));
        $rollbackFile = $this->dir . DIRECTORY_SEPARATOR . sprintf('publish-%s-%s-rollback.sql', $stamp, $this->safeSection($section));

        $this->writeFile($forwardFile, $this->render($section, 'forward', $forward, $meta));
        $this->writeFile($rollbackFile, $this->render($section, 'rollback', $rollback, $meta));

        return ['forward' => $forwardFile, 'rollback' => $rollbackFile, 'stamp' => $stamp];
    }

    /**
     * 只写一份 SQL（失败后的“已执行部分回滚”用）
     *
     * @param string[] $statements
     */
    public function writeOne(string $name, array $statements, array $meta = []): string
    {
        $file = $this->dir . DIRECTORY_SEPARATOR . sprintf(
            'publish-%s-%s.sql',
            date('Ymd-His'),
            $this->safeSection($name)
        );

        $this->writeFile($file, $this->render($name, 'partial', array_values($statements), $meta));

        return $file;
    }

    /**
     * 生成文件正文
     *
     * 时间戳只写进 SQL 文件（供人追溯），**不进 `--json` 信封**——信封必须可复现。
     */
    private function render(string $section, string $kind, array $statements, array $meta): string
    {
        $lines   = [];
        $lines[] = self::HEADER . ' ' . $section . ' ' . $kind;
        $lines[] = '-- 生成时间: ' . date('Y-m-d H:i:s');
        if (!empty($meta['source'])) {
            $lines[] = '-- 源连接: ' . (string) $meta['source'];
        }
        if (!empty($meta['target'])) {
            $lines[] = '-- 目标环境: ' . (string) $meta['target'];
        }
        $lines[] = '-- 说明: 本文件由 php gtsys publish 生成；回滚请用 '
            . 'php gtsys publish rollback --file=<本文件> --to=<目标环境>';
        $lines[] = '';

        if ($statements === []) {
            $lines[] = '-- （无语句）';
        } else {
            foreach ($statements as $sql) {
                $sql = rtrim(trim((string) $sql));
                if ($sql === '') {
                    continue;
                }
                // 统一以分号结尾：调用方（differ）只负责语句本体，不各自记“要不要补分号”
                $lines[] = str_ends_with($sql, ';') ? $sql : $sql . ';';
                $lines[] = '';
            }
        }

        return implode("\n", $lines);
    }

    /** 原子写：临时文件 + rename（同分区 rename 不会出现“读到半截文件”） */
    private function writeFile(string $file, string $content): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0755, true) && !is_dir($this->dir)) {
            throw new \RuntimeException('发布 SQL 目录不可写：' . $this->dir);
        }

        $tmp = $file . '.tmp' . getmypid();
        if (@file_put_contents($tmp, $content) === false) {
            throw new \RuntimeException('发布 SQL 写入失败（临时文件不可写）：' . $tmp);
        }
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException('发布 SQL 写入失败（覆盖目标文件未成功）：' . $file);
        }
    }

    /** 分项名只允许字母数字下划线短横（防路径穿越） */
    private function safeSection(string $section): string
    {
        $safe = preg_replace('/[^a-zA-Z0-9_-]+/', '-', $section) ?? 'publish';

        return $safe !== '' ? $safe : 'publish';
    }

    /**
     * 把回滚文件切成可执行语句
     *
     * 支持：`--` 行注释、`/* *\/` 块注释、单/双/反引号字符串、反斜杠转义、字符串内分号。
     * 不依赖 `explode(';')`——那会把 `COMMENT='a;b'` 切坏（中文注释里分号很常见）。
     *
     * @return string[]
     */
    public static function splitStatements(string $sql): array
    {
        // 容忍人工另存时带的 UTF-8 BOM，否则 BOM 会粘在第一条语句前面
        if (str_starts_with($sql, "\xEF\xBB\xBF")) {
            $sql = substr($sql, 3);
        }

        $out     = [];
        $cur     = '';
        $len     = strlen($sql);
        $quote   = null;
        $escaped = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];

            // 字符串内部：只认同种引号结束，反斜杠转义下一个字符
            if ($quote !== null) {
                $cur .= $ch;
                if ($escaped) {
                    $escaped = false;
                    continue;
                }
                if ($ch === '\\') {
                    $escaped = true;
                    continue;
                }
                if ($ch === $quote) {
                    $quote = null;
                }
                continue;
            }

            // 行注释：跳到行尾（保留换行，便于语句间分隔）
            if ($ch === '-' && ($sql[$i + 1] ?? '') === '-') {
                while ($i < $len && $sql[$i] !== "\n") {
                    $i++;
                }
                $cur .= "\n";
                continue;
            }

            // 块注释
            if ($ch === '/' && ($sql[$i + 1] ?? '') === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $i   = $end === false ? $len : $end + 1;
                continue;
            }

            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $quote = $ch;
                $cur  .= $ch;
                continue;
            }

            if ($ch === ';') {
                $stmt = trim($cur);
                if ($stmt !== '') {
                    $out[] = $stmt . ';';
                }
                $cur = '';
                continue;
            }

            $cur .= $ch;
        }

        $stmt = trim($cur);
        if ($stmt !== '') {
            $out[] = $stmt;
        }

        return $out;
    }

    /**
     * 校验并解析回滚文件路径（**只允许 runtime/ 下的 .sql**）
     *
     * 为什么限制：`publish rollback` 会原样执行文件里的 SQL；允许任意路径等于给 CLI
     * 开一个“执行任意 SQL 文件”的入口。限制到 runtime/ 后，生成物与人工另存都在同一处。
     *
     * @throws \InvalidArgumentException 路径不存在 / 越界 / 扩展名不符
     */
    public static function assertSafeRollbackPath(string $file, ?string $dir = null): string
    {
        $runtime = function_exists('runtime_path')
            ? runtime_path()
            : dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'runtime';
        $runtime = rtrim($dir !== null && $dir !== '' ? $dir : $runtime, DIRECTORY_SEPARATOR);

        $raw = trim($file);
        if ($raw === '') {
            throw new \InvalidArgumentException('--file 不能为空');
        }

        // 相对路径按仓库根解析（与命令的工作目录一致）
        $path = preg_match('/^[A-Za-z]:[\\\\\\/]/', $raw) === 1 || str_starts_with($raw, DIRECTORY_SEPARATOR)
            ? $raw
            : dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $raw);

        $real = realpath($path);
        $base = realpath($runtime);
        if ($real === false || !is_file($real)) {
            throw new \InvalidArgumentException('回滚文件不存在：' . $raw);
        }
        if ($base === false || !str_starts_with($real, $base . DIRECTORY_SEPARATOR)) {
            throw new \InvalidArgumentException('回滚文件必须位于 runtime/ 目录下：' . $raw);
        }
        if (strtolower(pathinfo($real, PATHINFO_EXTENSION)) !== 'sql') {
            throw new \InvalidArgumentException('回滚文件必须是 .sql：' . $raw);
        }

        return $real;
    }

    /** 反引号标识符（内部反引号翻倍） */
    public static function ident(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    /**
     * SQL 字面量（NULL / 数字 / 布尔 / 字符串）
     *
     * 只服务于元数据与配置数据的文本/数值列；二进制列不在发布范围内。
     * 字符串按 MySQL 默认模式转义反斜杠、单引号与 NUL。
     */
    public static function value($value): string
    {
        if ($value === null) {
            return 'NULL';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        $s = (string) $value;
        $s = str_replace(
            ["\\", "'", "\0", "\n", "\r", "\x1a"],
            ["\\\\", "\\'", "\\0", "\\n", "\\r", "\\Z"],
            $s
        );

        return "'" . $s . "'";
    }
}
