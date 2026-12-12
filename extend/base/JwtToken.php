<?php
namespace base;

use Firebase\JWT\JWT as FirebaseJwt;
use Firebase\JWT\Key;

/**
 * JWT 封装（基于项目依赖 firebase/php-jwt v7，见 composer.json）
 *
 * ## 为什么叫 JwtToken 而不是 Jwt
 * 本类要 `use Firebase\JWT\JWT as FirebaseJwt`，而 **PHP 类名大小写不敏感** —— 若本类也叫
 * `Jwt`，`base\jwt\Jwt` 与 `Firebase\JWT\JWT` 在同一个文件里会构成"同名类"冲突风险
 * （这正是本仓 `app\sys\command\Datasource` 必须给 `base\DataSource` 起别名的同一类坑，
 * 见该文件头注释）。改名 `JwtToken` 一次消除歧义，且不依赖别名是否写对。
 *
 * ## 为什么住在 `extend/base/` 而不是 `app/{应用}/controller/`（2026-10-06 迁）
 * 本类**不是 HTTP 控制器**：它是单例工具（`getInstance()` + 私有构造），由
 * `app/{应用}/middleware/JwtAuth.php`（验签）与 `app/{应用}/controller/Common.php`（签发）调用。
 * 但它原先放在 `app/api/controller/Jwt.php`，于是**被框架当控制器路由**：任何人访问
 * `/api/Jwt/index`（或任何 `/api/Jwt/*`）时 `think\Container::invokeClass()` 会去实例化它，
 * 撞上私有构造 ⇒
 * ```
 * ReflectionException: Access to non-public constructor of class ＜该控制器 FQCN＞
 * ```
 * ⇒ **HTTP 500**（2026-10-06 实测，api 应用 5 个端点全中）。
 * 把工具类放进控制器目录，本身就是违背"路径即契约"：控制器目录里的每个类都会被路由当作
 * 可实例化的控制器。
 *
 * > 措辞说明：上面刻意**不写那个类的完整限定名**。`ClassNameCaseGuardTest` 会按行扫
 * > `Xxx::` 形态的字面量做"类名大小写"对账，而 FQCN 里的首段 `app` 会被解析成全局命名空间下的
 * > `app`，与 `extend/base/app.php` 声明的 `base\app` 大小写不符 —— 一条注释里的异常类名就会被
 * > 判成"引用大小写错"（2026-10-06 实测踩到）。凡是注释里要举 FQCN 的例子，一律用占位符或改写。
 *
 * 迁到 `extend/base/` 后：
 *   · 不再占用任何路由（`/api/Jwt/*` 变成正常的 404「控制器不存在」，而不是 500）；
 *   · 与同目录的 {@see Ulid} / {@see PkGen} / {@see SecretBox} 等单文件工具同构；
 *   · **跨应用共用**：`apply` 新建 api 应用时不再往 `controller/` 里塞一个非控制器类
 *     （原模板 `app/sys/template/api/controller/Jwt.php` 已随本次一并删除）。
 *
 * ## 历史
 * 2026-09-05：原实现按 lcobucci/jwt v3 API（Builder/Parser/ValidationData）编写，
 * 但项目从未安装 lcobucci —— token 生成运行期必然 Class not found（api 认证链路一直不可用）。
 * 已改写为 firebase/php-jwt v7（项目既有依赖，PHP 8.4 官方支持），对外链式接口保持不变：
 * `setIss/setAud/setSecrect/setUid/setExpTime → encode → getToken`；`setToken → decode/validate/verify`。
 *
 * 用户标识 claim 名由应用级 config `jwt_uid_field` 决定（见 {@see claimName()}），
 * 其余载荷键 `iss/aud/iat/exp` 为 JWT 标准注册声明。
 *
 * @author guangtui
 */
class JwtToken
{
    private static $instance = null;

    private $token;
    /** @var \stdClass|null 解码后的载荷 */
    private $decodeToken;
    private $iss;      // 发送数据端
    private $aud;      // 数据接收
    private $uid;      // 用户 UID
    private $secrect;
    private $expTime;

    public static function getInstance()
    {
        if (is_null(self::$instance)) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * 私有构造：单例的**唯一入口是 {@see getInstance()}**
     *
     * 这个私有构造曾经是把本类放进控制器目录的"事故放大器"（框架实例化即 500）。
     * 现在本类不在路由空间内，它就是单纯的单例约束 —— 保留是有意的。
     */
    private function __construct()
    {
    }

    public function getToken()
    {
        return (string) $this->token;
    }

    public function setToken($token)
    {
        $this->token = $token;
        return $this;
    }

    public function setUid($uid)
    {
        $this->uid = $uid;
        return $this;
    }

    public function getUid()
    {
        return $this->uid;
    }

    public function setExpTime($expTime)
    {
        $this->expTime = $expTime;
        return $this;
    }

    public function setIss($iss)
    {
        $this->iss = $iss;
        return $this;
    }

    public function setAud($aud)
    {
        $this->aud = $aud;
        return $this;
    }

    public function setSecrect($secrect)
    {
        $this->secrect = $secrect;
        return $this;
    }

    /**
     * 生成 token（HS256）：载荷 = iss/aud/iat/exp + 用户标识 claim（jwt_uid_field）
     */
    public function encode()
    {
        $time = time();
        $payload = [
            'iss'  => $this->iss,
            'aud'  => $this->aud,
            'iat'  => $time,
            'exp'  => $time + (int) $this->expTime,
            $this->claimName() => $this->uid,
        ];
        $this->token = FirebaseJwt::encode($payload, (string) $this->secrect, 'HS256');
        return $this;
    }

    /**
     * 解码 token（firebase 内部完成签名与 exp/iat/nbf 校验，异常类型原样上抛，
     * 调用方可按 \Firebase\JWT\ExpiredException 等分流）
     *
     * @return \stdClass 载荷对象
     */
    public function decode()
    {
        if ($this->token === null || $this->token === '') {
            throw new \UnexpectedValueException('token未设置');
        }
        $this->decodeToken = FirebaseJwt::decode((string) $this->token, new Key((string) $this->secrect, 'HS256'));
        $name = $this->claimName();
        $this->uid = property_exists($this->decodeToken, $name) ? $this->decodeToken->{$name} : null;
        return $this->decodeToken;
    }

    /**
     * 校验载荷声明：iss/aud 与签发时配置一致、且含用户标识 claim（jwt_uid_field）
     *
     * @return bool 校验是否通过（decode 失败不抛错，返回 false）
     */
    public function validate()
    {
        $d = $this->decodeToken;
        if (!$d instanceof \stdClass) {
            return false;
        }
        if (isset($d->iss) && $this->iss !== null && (string) $d->iss !== (string) $this->iss) {
            return false;
        }
        if (isset($d->aud) && $this->aud !== null && (string) $d->aud !== (string) $this->aud) {
            return false;
        }
        return property_exists($d, $this->claimName());
    }

    /**
     * 独立验签：重新解码一次校验签名（decode 已验签时通常直接为 true）
     *
     * @return bool
     */
    public function verify()
    {
        if ($this->token === null || $this->token === '' || $this->secrect === null) {
            return false;
        }
        try {
            FirebaseJwt::decode((string) $this->token, new Key((string) $this->secrect, 'HS256'));
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 用户标识 claim 名：优先应用级 config 的 `jwt_uid_field`
     * （见 `docs/application-config-design.md` §2.2，encode/decode/validate 必须使用同一 claim 名），
     * 未配置回退历史约定 `uid`
     */
    private function claimName(): string
    {
        $field = app_cfg(null, 'jwt_uid_field', 'uid');
        return (is_scalar($field) && (string) $field !== '') ? (string) $field : 'uid';
    }

    /**
     * 单例复位（**测试用**：要在同一进程里换密钥重签或验证失败分支时用）
     */
    public static function resetInstance(): void
    {
        self::$instance = null;
    }
}
