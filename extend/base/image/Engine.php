<?php
namespace base\image;

/**
 * 抠图引擎接口（`base\image` 家族的对外契约）
 *
 * ## 契约三条（每条都是对 qipeima 缺陷的对症修正）
 *
 * 1. **进二进制、出二进制**：`matting(string $bytes): string`。
 *    qipeima 的 `airemovebg($url, $type)` 进的是 **OSS 公网 URL**（还带 `?x-oss-process=` 让对端去拉），
 *    出的是**未校验的 Stream 对象**（`ImageService.php:1832-1899`）—— 既绑死存储，又无法判断产物真假。
 *    纯字节契约让引擎可单测、可换实现（HTTP / 本地 CLI / 以后接 ONNX）。
 *
 * 2. **失败一律抛异常，绝不"返回原图"糊过去**。
 *    qipeima 在失败时 `return $path;`（原图 URL）且 `catch` 里 `var_dump()+exit`，
 *    调用方拿到的"成功结果"其实是原图，用户与计费都被骗（方案 §三 P0#3、§三 A2）。
 *    降级是**调用方的策略**（{@see Matting} 负责记 `status=failed` 与回执），不是引擎的隐藏行为。
 *
 * 3. **引擎不认识业务**：不读写数据库、不碰计费、不决定缓存。
 *    qipeima 把 `CompanyService::op_money()`（扣金币）写进了图像服务（`ImageService.php:1826`），
 *    还跨层 `use app\admin\service\...` —— 本接口刻意只留一个纯函数。
 *
 * ## 实现者清单
 *   · {@see HttpEngine}  —— 走对接中心内核的 JSON(base64) 引擎（推荐，复用接口/认证/重试治理）
 *   · {@see LocalEngine} —— 本地可执行文件（如 rembg），无外部依赖与费用
 */
interface Engine
{
    /**
     * 抠图：输入原图二进制，返回**透明底 PNG** 二进制
     *
     * @param string $bytes 原图内容（已通过 {@see Gd::isImage()} 校验）
     * @param array  $opt   调用级覆盖项（如 `['max_edge'=>1500]`），实现可忽略不认识的键
     * @return string 透明底 PNG 二进制（实现**必须**用 {@see Gd::info()} 自校验后返回）
     * @throws \RuntimeException 引擎不可用 / 参数非法 / 上游失败 / 产物不是合法图片
     */
    public function matting(string $bytes, array $opt = []): string;

    /**
     * 引擎标识（写进 `cd_image_asset.params_hash` 的参与项，用于"换引擎后缓存自动失效"）
     *
     * 必须在同一份配置下**稳定**；不同引擎/不同端点/不同关键参数应得到不同标识。
     */
    public function fingerprint(): string;
}
