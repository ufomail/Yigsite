<?php
/**
 * api 业务接口基类
 * ============================================================================
 * 与骨架自带的 `Common` / `Base` 分工：
 *   · `Common`   —— 框架级取参、JWT 签发、统一信封（骨架产物，尽量不改）；
 *   · `Base`     —— 上传/验证码（骨架产物）；
 *   · **本类**   —— api 全部业务接口的公共能力：
 *       1. 强制 JWT（`$middleware = ['JwtAuth']`）；
 *       2. 入参统一还原（全局 `html_in` 会把引号/& 实体化，JSON 场景必须先 `html_out`）；
 *       3. 站点解析（支持主键 id 或站点 code）；
 *       4. 统一响应：`{status,msg,data}`，成功 200 / 业务失败 201；
 *       5. 异常收口：RuntimeException 的业务文案可直接给客户端，系统异常只记日志。
 *
 * 约定：**所有对外字段使用 snake_case**，与 `cd_site_*` 表列名一致，避免 AI Agent
 * 在"文档字段"与"真实列"之间做二次映射。
 *
 * @author guangtui
 */

namespace app\api\controller;

use app\api\service\SiteGrantService;
use base\ApiException;
use data\model\Site;
use think\exception\ValidateException;
use think\facade\Log;

class Api extends Common
{
    /**
     * 业务接口一律要求 JWT。
     *
     * 登录/公开元数据接口不继承本类（见 AuthApi / System），因此这里不需要 except。
     */
    protected $middleware = ['JwtAuth'];

    /** @var array|null 归一化后的入参（请求内只算一次） */
    private ?array $inputCache = null;

    // ---------------------------------------------------------------------
    // 响应
    // ---------------------------------------------------------------------

    /**
     * 成功响应
     *
     * @param mixed  $data 业务数据（空数组/空串/null 时不输出 data 键）
     * @param string $msg  面向客户端的提示
     * @return \think\response\Json
     */
    protected function ok($data = [], string $msg = '操作成功')
    {
        $res = ['status' => $this->successCode, 'msg' => $msg];
        if ($data !== [] && $data !== '' && $data !== null) {
            $res['data'] = $data;
        }

        return json($res);
    }

    /**
     * 失败响应
     *
     * @param string     $msg  可安全展示给客户端的文案
     * @param string|int $code 业务码（缺省 201）
     * @return \think\response\Json
     */
    protected function fail(string $msg, $code = null)
    {
        return json(['status' => $code ?? $this->errorCode, 'msg' => $msg]);
    }

    /**
     * 带统一机器错误码的失败响应
     *
     * 说明：旧客户端仍可只看 status/msg；新客户端用 code 判定原因，
     * 权限/档位相关上下文放在 data 里（结构固定）。
     *
     * @param string     $msg       可安全展示的业务文案
     * @param string     $errorCode 统一错误码
     * @param array      $data      可公开的上下文
     * @param string|int $status    兼容旧业务码（默认 201）
     * @return \think\response\Json
     */
    protected function failWithError(string $msg, string $errorCode, array $data = [], $status = null)
    {
        $res = ['status' => $status ?? $this->errorCode, 'msg' => $msg, 'code' => $errorCode];
        if ($data !== []) {
            $res['data'] = $data;
        }

        return json($res);
    }

    /**
     * 分页响应
     *
     * @param array $rows  当前页数据
     * @param int   $total 总条数
     * @param int   $page  页码
     * @param int   $limit 每页条数
     * @return \think\response\Json
     */
    protected function paginate(array $rows, int $total, int $page, int $limit)
    {
        return $this->ok([
            'rows'  => $rows,
            'total' => $total,
            'page'  => $page,
            'limit' => $limit,
            'pages' => $limit > 0 ? (int) ceil($total / $limit) : 0,
        ]);
    }

    // ---------------------------------------------------------------------
    // 入参
    // ---------------------------------------------------------------------

    /**
     * 归一化入参：递归 `html_out`
     *
     * 为什么必须做：`app/Request.php` 给所有请求参数挂了 `html_in` 过滤器
     * （htmlspecialchars + addslashes）。表单时代靠各控制器逐个字段还原；
     * JSON 接口里如果直接把 `config` / `body` / 数组落库，会得到
     * `{&quot;title&quot;:&quot;x&quot;}` 这种"看着像 JSON、其实不是"的脏数据。
     *
     * @return array
     */
    protected function input(): array
    {
        if ($this->inputCache !== null) {
            return $this->inputCache;
        }

        $raw = $this->request->param();
        unset($raw['timestamp']);   // Common 构造里注入的辅助键，不是业务参数

        $this->inputCache = $this->normalize($raw);

        return $this->inputCache;
    }

    /**
     * 递归还原实体字符
     *
     * @param mixed $value
     * @return mixed
     */
    private function normalize($value)
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = $this->normalize($v);
            }

            return $out;
        }
        if (is_string($value)) {
            return html_out($value);
        }

        return $value;
    }

    /**
     * 取字符串参数
     *
     * @param string $key     参数名
     * @param string $default 缺省值
     * @return string
     */
    protected function str(string $key, string $default = ''): string
    {
        $data = $this->input();

        return array_key_exists($key, $data) ? trim((string) $data[$key]) : $default;
    }

    /**
     * 取整数参数
     *
     * @param string $key     参数名
     * @param int    $default 缺省值
     * @return int
     */
    protected function int(string $key, int $default = 0): int
    {
        $data = $this->input();
        if (!array_key_exists($key, $data) || $data[$key] === '' || $data[$key] === null) {
            return $default;
        }

        return (int) $data[$key];
    }

    /**
     * 取布尔参数（兼容 1/0、"true"/"false"、true/false）
     *
     * @param string $key
     * @param bool   $default
     * @return bool
     */
    protected function bool(string $key, bool $default = false): bool
    {
        $data = $this->input();
        if (!array_key_exists($key, $data)) {
            return $default;
        }
        $v = $data[$key];
        if (is_bool($v)) {
            return $v;
        }

        return in_array(strtolower((string) $v), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * 取数组参数（允许 JSON 字符串）
     *
     * @param string $key
     * @param array  $default
     * @return array
     */
    protected function arr(string $key, array $default = []): array
    {
        $data = $this->input();
        if (!array_key_exists($key, $data)) {
            return $default;
        }
        $v = $data[$key];
        if (is_array($v)) {
            return $v;
        }
        if (is_string($v) && trim($v) !== '') {
            $decoded = json_decode($v, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return $default;
    }

    /**
     * 必填校验
     *
     * @param array $data   数据
     * @param array $fields 字段 => 中文名
     * @return void
     * @throws ValidateException
     */
    protected function requireFields(array $data, array $fields): void
    {
        foreach ($fields as $field => $label) {
            if (!array_key_exists($field, $data) || $data[$field] === '' || $data[$field] === null) {
                throw new ValidateException($label . '不能为空');
            }
        }
    }

    /**
     * 分页参数（limit 上限 100，防单次拉全站）
     *
     * @return array{0:int,1:int}
     */
    protected function pageParams(): array
    {
        $page  = max(1, $this->int('page', 1));
        $limit = $this->int('limit', 20);
        $limit = max(1, min(100, $limit));

        return [$page, $limit];
    }

    // ---------------------------------------------------------------------
    // 资源定位
    // ---------------------------------------------------------------------

    /**
     * 按 id / code 解析站点
     *
     * @param string $key        站点主键或 code（也接受主域名）
     * @param bool   $onlyActive 是否只允许启用站点
     * @return Site
     * @throws \RuntimeException 站点不存在
     */
    protected function siteOrFail(string $key, bool $onlyActive = false): Site
    {
        $site = \app\api\service\SiteApiService::findSite($key, $onlyActive);
        if ($site === null) {
            throw new ApiException('站点不存在或已删除：' . $key, 'SITE_FORBIDDEN');
        }

        // 站点级授权（2026-12-03）：按**当前动作**登记所需等级校验；超管不受限，无授权即拒。
        // 放在解析成功之后、任何读写之前 —— 这是所有"带 site 参数"端点的唯一闸门。
        $this->guardSite((int) $site->id);

        return $site;
    }

    /**
     * 当前动作所需的站点授权等级
     *
     * 等级表在 {@see SiteGrantService}（唯一事实源）；未登记的动作会抛错而非放行。
     *
     * @return int
     */
    protected function needLevel(): int
    {
        return SiteGrantService::levelFor(
            (string) $this->request->controller(),
            (string) $this->request->action()
        );
    }

    /**
     * 站点授权守卫（**站点 id 形态**）
     *
     * 用于"先按主键查到资源行、再从行里取 site_id"的端点（页面/区块/内容/菜单/CSS/JS/回收站/域名）——
     * 这些路径没有 site 参数，无法走 {@see siteOrFail()}，必须显式调用本方法。
     *
     * @param int $siteId 目标站点主键
     * @return void
     * @throws \RuntimeException 无授权 / 档位不足
     */
    protected function guardSite(int $siteId): void
    {
        SiteGrantService::assertSite($this->userId(), $siteId, $this->needLevel());
    }

    /**
     * 仅超管守卫（新建站点 / 蓝图建站）
     *
     * @return void
     * @throws \RuntimeException 非超管
     */
    protected function guardSuper(): void
    {
        SiteGrantService::assertSuper($this->userId());
    }

    /**
     * 执行一段业务逻辑并统一收口异常
     *
     * - ValidateException / RuntimeException：文案直接回给客户端（业务可读）；
     * - 其它 Throwable：写运行日志，客户端只看到通用文案（不泄露 SQL/路径）。
     *
     * @param callable $fn
     * @return mixed
     */
    protected function run(callable $fn)
    {
        try {
            return $fn();
        } catch (ApiException $e) {
            return $this->failWithError($e->getMessage(), $e->getApiCode(), $e->getDetails());
        } catch (ValidateException $e) {
            return $this->fail($e->getMessage());
        } catch (\RuntimeException $e) {
            return $this->fail($e->getMessage());
        } catch (\Throwable $e) {
            Log::error('[api] ' . get_class($e) . '：' . $e->getMessage()
                . ' @ ' . $e->getFile() . ':' . $e->getLine());
            $msg = app()->isDebug() ? ('接口异常：' . $e->getMessage()) : '服务器内部错误，请查看运行日志';

            return $this->fail($msg);
        }
    }

    /**
     * 当前登录用户
     *
     * @return array
     */
    protected function user(): array
    {
        return is_array($this->request->user ?? null) ? $this->request->user : [];
    }

    /**
     * 当前登录用户主键
     *
     * @return string
     */
    protected function userId(): string
    {
        return (string) ($this->request->uid ?? '');
    }
}
