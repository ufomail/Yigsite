<?php
namespace app\api\controller;

use data\model\ApiClient;
use data\model\ApiToken;
use think\response\Json;

/**
 * 开放授权（client_credentials：第三方 access_token 签发 / 刷新 / 吊销；2026-10-11）
 *
 * 鉴权口径：三端点均匿名（凭 client_id + client_secret 换令牌，JwtAuth except）；
 * 签出的 access JWT 形态为 `typ=client` + `sub=client_id`，由 JwtAuth 双凭证分流校验
 * （验签共用 jwt_secret，吊销/有效期查 cd_api_token，见 middleware/JwtAuth.php）。
 *
 * 口径要点：
 *   - client_secret 只以 bcrypt 哈希落库（cd_api_client.client_secret_hash），比对走 pwd_verify；
 *     客户端开户（明文回显一次）本批不做管理页，暂经 CLI/手工入库。
 *   - access / refresh 明文只在签发响应出现一次；库内只存 sha256 哈希（cd_api_token）。
 *   - refresh 为轮转型：刷新时旧行整体作废（revoked=1），签发新的一对。
 *   - revoke 幂等：命中与否统一回成功，不泄漏令牌是否存在。
 *   - 时长：oauth_expire（默认 3600）/ oauth_refresh_expire（默认 86400）。
 *
 * @author guangtui
 */
class Oauth extends Common
{
    /**
     * JWT 放行清单：token/refresh/revoke 全匿名（端点自身凭客户端密钥认证）
     */
    protected $middleware = ['JwtAuth' => ['except' => ['token', 'refresh', 'revoke']]];

    /**
     * 换取令牌（POST，匿名）：client_id + client_secret → access_token + refresh_token
     *
     * @param string client_id 客户端ID  @param string client_secret 客户端密钥（明文）
     * @return Json {status, msg, data:{access_token, refresh_token, expires_in}}
     */
    public function token(): Json
    {
        $clientId = trim((string) ($this->_data['client_id'] ?? ''));
        $secret   = (string) ($this->_data['client_secret'] ?? '');
        if ($clientId === '' || $secret === '') {
            return $this->ajaxReturn($this->errorCode, 'client_id与client_secret不能为空');
        }
        // SoftDelete 由模型自动排除软删行；未命中与密钥比对失败同文案，不泄漏 client_id 是否存在
        $row = ApiClient::where('client_id', $clientId)->where('status', 1)->find();
        if (!$row || !pwd_verify($secret, (string) ($row['client_secret_hash'] ?? ''))) {
            return $this->ajaxReturn($this->errorCode, '客户端认证失败');
        }
        [$access, $refresh, $expiresIn] = $this->issueTokens($clientId);
        return $this->ajaxReturn($this->successCode, 'ok', [
            'access_token'  => $access,
            'refresh_token' => $refresh,
            'expires_in'    => $expiresIn,
        ]);
    }

    /**
     * 刷新令牌（POST，匿名）：refresh_token → 新的一对（旧行整体作废，轮转）
     *
     * @param string refresh_token 刷新令牌（明文）
     * @return Json {status, msg, data:{access_token, refresh_token, expires_in}}
     */
    public function refresh(): Json
    {
        $rt = trim((string) ($this->_data['refresh_token'] ?? ''));
        if ($rt === '') {
            return $this->ajaxReturn($this->errorCode, 'refresh_token不能为空');
        }
        // 只认未吊销且未过 refresh 有效期的行；未命中统一「refresh_token 无效」（不细分原因）
        $row = ApiToken::where('refresh_hash', hash('sha256', $rt))
            ->where('revoked', 0)
            ->where('refresh_expires_at', '>', time())
            ->find();
        if (!$row) {
            return $this->ajaxReturn($this->errorCode, 'refresh_token无效');
        }
        // 轮转：旧行（access+refresh 同体）整体作废，再签一对新的
        $row->save(['revoked' => 1, 'update_time' => time()]);
        [$access, $refresh, $expiresIn] = $this->issueTokens((string) $row['client_id']);
        return $this->ajaxReturn($this->successCode, 'ok', [
            'access_token'  => $access,
            'refresh_token' => $refresh,
            'expires_in'    => $expiresIn,
        ]);
    }

    /**
     * 吊销令牌（POST，匿名）：access_token 或 refresh_token 按哈希命中即置 revoked=1
     *
     * 幂等：未命中（不存在/已吊销/传错值）也回成功，不泄漏令牌存在性。
     *
     * @param string access_token 或 refresh_token（明文）
     * @return Json {status, msg}
     */
    public function revoke(): Json
    {
        $raw = trim((string) ($this->_data['access_token'] ?? ''));
        if ($raw === '') {
            $raw = trim((string) ($this->_data['refresh_token'] ?? ''));
        }
        if ($raw !== '') {
            $hash = hash('sha256', $raw);
            $row  = ApiToken::where('access_hash', $hash)->find();
            if (!$row) {
                $row = ApiToken::where('refresh_hash', $hash)->find();
            }
            if ($row && (int) $row['revoked'] === 0) {
                $row->save(['revoked' => 1, 'update_time' => time()]);
            }
        }
        return $this->ajaxReturn($this->successCode, 'ok');
    }

    /**
     * 签发一对令牌并落库（token / refresh 共用）
     *
     * access 为 JWT（iss/aud/secret 与 JwtAuth 完全同口径：应用级 config 优先、回退 my.* 默认），
     * 载荷 = iss/aud/iat/exp + typ=client + sub=client_id；refresh 为 64 位随机十六进制。
     * 库内只落哈希（access_hash / refresh_hash），明文只随响应返回一次。
     *
     * @return array{0:string,1:string,2:int} [access 明文, refresh 明文, 有效时长(秒)]
     */
    protected function issueTokens(string $clientId): array
    {
        $iss    = app_cfg(null, 'jwt_iss', config('my.jwt_iss'));
        $aud    = app_cfg(null, 'jwt_aud', config('my.jwt_aud'));
        $secret = app_cfg(null, 'jwt_secret', config('my.jwt_secrect'));
        $expire = (int) app_cfg(null, 'oauth_expire', 3600);
        $now    = time();

        $access = \Firebase\JWT\JWT::encode([
            'iss' => $iss,
            'aud' => $aud,
            'iat' => $now,
            'exp' => $now + $expire,
            'typ' => 'client',
            'sub' => $clientId,
            // jti 随机串：iat/exp 为秒级粒度，同秒给同一 client 签两次会得到**逐字节相同**的 JWT
            // → access_hash 撞 cd_api_token 唯一索引（refresh 轮转时必现，2026-10-12 实测），故强制唯一
            'jti' => bin2hex(random_bytes(8)),
        ], (string) $secret, 'HS256');
        $refresh = bin2hex(random_bytes(32));

        // auto_timestamp=false（config/database.php）：create_time/update_time 显式落值
        ApiToken::create([
            'client_id'           => $clientId,
            'access_hash'         => hash('sha256', $access),
            'refresh_hash'        => hash('sha256', $refresh),
            'expires_at'          => $now + $expire,
            'refresh_expires_at'  => $now + (int) app_cfg(null, 'oauth_refresh_expire', 86400),
            'revoked'             => 0,
            'create_time'         => $now,
            'update_time'         => $now,
        ]);

        return [$access, $refresh, $expire];
    }
}
