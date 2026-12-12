<?php

namespace base;

/**
 * 单元格级拒收异常（D7 错误分类学）
 *
 * 为什么单独一个异常类：导入的失败必须能被**机器聚合**——错误码用于统计与回归，
 * context 用于回执页展示「哪张表、第几行、第几列、原值、期望值」。
 * 过去只有一条中文 reason，既不能聚合也不能断言（`tests/Unit/Import` 只能断言抛没抛）。
 *
 * 错误码命名：E_<域>_<原因>，全大写；域内不复用码（新增即新增）。
 */
class ImportCellException extends \InvalidArgumentException
{
    /** 整数列收到非整数（"12.7"、"约500"、"1.5e3"） */
    public const E_INT_NOT_INTEGER = 'E_INT_NOT_INTEGER';
    /** 小数列收到非数字（"约500"） */
    public const E_DECIMAL_NOT_NUMBER = 'E_DECIMAL_NOT_NUMBER';
    /** 日期列收到纯数字（可能是手工填的序列号，无法判定语义） */
    public const E_DATE_AMBIGUOUS_NUMBER = 'E_DATE_AMBIGUOUS_NUMBER';
    /** 日期列收到无法识别的格式 */
    public const E_DATE_UNRECOGNIZED = 'E_DATE_UNRECOGNIZED';
    /** 静态选项/字典反查未命中 */
    public const E_OPTION_NOT_FOUND = 'E_OPTION_NOT_FOUND';
    /** 文本列收到 ≥16 位纯数字：Excel 已按双精度存过，精度不可恢复 */
    public const E_NUMBER_PRECISION_RISK = 'E_NUMBER_PRECISION_RISK';
    /** 引用列按名称查不到来源行（且未开自动建行） */
    public const E_REF_NOT_FOUND = 'E_REF_NOT_FOUND';
    /** 数据区末尾的合计/页脚行，不应入库 */
    public const E_ROW_TOTAL_OR_FOOTER = 'E_ROW_TOTAL_OR_FOOTER';
    /** 必填列整列为空 */
    public const E_REQUIRED_MISSING = 'E_REQUIRED_MISSING';
    /** 表头出现重名列：两列都映射同一字段会静默覆盖，必须让用户改名 */
    public const E_HEADER_DUPLICATE = 'E_HEADER_DUPLICATE';
    /** 文件本身不可信（zip 条目过多/解压后过大/超大小上限） */
    public const E_FILE_UNSAFE = 'E_FILE_UNSAFE';

    /** @var string 机器可读错误码 */
    private $errorCode;

    /** @var array 出错上下文（field/col/raw/expected/sheet） */
    private $context;

    public function __construct(string $errorCode, string $message, array $context = [])
    {
        parent::__construct($message);
        $this->errorCode = $errorCode;
        $this->context = $context;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    public function getContext(): array
    {
        return $this->context;
    }
}
