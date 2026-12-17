<?php

namespace app\api\middleware;
// JWT 单例工具住在 `extend/base/`（**不是** 控制器目录）：它曾经放在 `app/{应用}/controller/Jwt.php`，
// 被框架当控制器路由 → 访问 `/api/Jwt/*` 撞私有构造 → HTTP 500（2026-10-06 修，见 base\JwtToken 类注释）。
// ⚠ 必须 `as Jwt`：本文件正文是 `Jwt::getInstance()`，只改 `use` 不加别名会把 `Jwt` 解析成
//   `app\{应用}\middleware\Jwt`（不存在的类）→ 带 token 的请求 500。
// 本行**不写应用名占位符**（工具类跨应用共用，不是本应用的产物）。
use base\JwtBlacklist;
use base\JwtToken as Jwt;


class JwtAuth
{
	
    public function handle($request, \Closure $next)
    {	
		$token = $request->header('Authorization');
		// 兼容 `Authorization: Bearer <token>`（OpenAPI/主流客户端默认带 Bearer；
		// 本项目的 JWT 校验只认裸 token，这里统一剥掉前缀，两种写法都可用）
		$token = is_string($token) ? (string) preg_replace('/^Bearer\s+/i', '', trim($token)) : $token;
		if(!$token){
			return json(['status'=>config('my.errorCode'),'code'=>'AUTH_REQUIRED','msg'=>'token不能为空']);
		}
		if(count(explode('.',$token)) <> 3){
			return json(['status'=>config('my.errorCode'),'code'=>'TOKEN_INVALID','msg'=>'token格式错误']);
		}
		$jwt = Jwt::getInstance();
		// JWT 参数：优先应用级 config（jwt_iss/jwt_aud/jwt_secret，见
		// docs/application-config-design.md §2.2），未配置键回退全局 my.* 默认
		$jwt->setIss(app_cfg(null, 'jwt_iss', config('my.jwt_iss')))
			->setAud(app_cfg(null, 'jwt_aud', config('my.jwt_aud')))
			->setSecrect(app_cfg(null, 'jwt_secret', config('my.jwt_secrect')))
			->setToken($token);

		// 解码（firebase 内部完成签名校验与 exp/iat/nbf 时间校验），异常按类型分流：
		// 过期 → 过期码；其余（签名不符/格式错误等）→ 失效码
		try {
			$payload = $jwt->decode();
		} catch (\Firebase\JWT\ExpiredException $e) {
			return json(['status'=>config('my.jwtExpireCode'),'code'=>'TOKEN_INVALID','msg'=>'token过期']);
		} catch (\Throwable $e) {
			return json(['status'=>config('my.jwtErrorCode'),'code'=>'TOKEN_INVALID','msg'=>'token失效']);
		}

		// 注销黑名单（2026-10-22）：退出登录后 token 在 exp 前仍会带签名，必须服务端拒绝
		if (JwtBlacklist::isRevoked($token)) {
			return json(['status'=>config('my.jwtErrorCode'),'code'=>'TOKEN_INVALID','msg'=>'token已注销']);
		}

		// ── 双凭证分流（2026-10-11）：client JWT（typ=client + sub=client_id，Oauth::token 签发）
		//    查 cd_api_token 吊销表；用户 JWT 走原 validate() 路径（二者共用 jwt_secret 验签）
		if (is_object($payload) && property_exists($payload, 'typ')
			&& (string) $payload->typ === 'client') {
			$sub  = trim((string) ($payload->sub ?? ''));
			$hash = hash('sha256', $token);
			$now  = time();
			$row  = \data\model\ApiToken::where('access_hash', $hash)
				->where('client_id', $sub)
				->where('revoked', 0)
				->where('expires_at', '>', $now)
				->find();
			if (!$row) {
				return json(['status'=>config('my.jwtErrorCode'),'code'=>'TOKEN_INVALID','msg'=>'token失效']);
			}
			$row->save(['last_used_at' => $now]);
			$request->uid = 'c:' . $sub;
			return ApiProjection::filter($request, $next($request));
		}

		// 载荷声明校验（iss/aud + 用户标识 claim 存在，claim 名由 jwt_uid_field 决定）
		if($jwt->validate()){
			// 用户主键取 Jwt 解码结果（按 config jwt_uid_field 的 claim 读取）
			$request->uid = $jwt->getUid();
			$uid  = (string) $request->uid;
			$user = $this->loadUser($uid);
			if ($user === null) {
				// 2026-10-22 收口：token 签名有效 ≠ 用户仍存在/仍启用。
				// 原实现只验签，已删除/禁用用户拿旧 token 仍可调全部接口（最长 jwt_expire 窗口）。
				return json(['status'=>config('my.jwtErrorCode'),'code'=>'ACCOUNT_UNAVAILABLE','msg'=>'账号不存在或已停用']);
			}
			$request->uid  = $uid;
			$request->user = $user;

			// 节点授权（opt-in）：默认 0 保持存量 api 客户端行为不变；
			// 小程序/内部 API 在应用 config 设 `api_node_guard=1` 后按 cd_action 节点判权。
			if ((int) app_cfg(null, 'api_node_guard', 0)) {
				$app  = (string) app('http')->getName();
				// 优先取**已分发**的控制器/方法：api 有 REST 路由（/sites、/pages/{id}/layout…），
				// 按 pathinfo 第一段会把 `sites` 当成控制器，节点永远匹配不上。
				// 控制器中间件阶段 dispatch 已完成，controller()/action() 可用；取不到再回退 pathinfo。
				$ctrl = (string) $request->controller();
				$act  = (string) $request->action();
				if ($ctrl === '') {
					$path = strtolower(trim((string) $request->pathinfo(), '/'));
					$path = (string) preg_replace('/\.(html|json)$/', '', $path);
					$seg  = explode('/', $path);
					$ctrl = (string) ($seg[0] ?? '');
					$act  = (string) ($seg[1] ?? '');
				}
				$ctrl = strtolower($ctrl);
				$act  = strtolower($act);
				$node = node_url($app, $ctrl, $act);
				$except = $this->nodeGuardExcept();
				$key = strtolower($ctrl . '/' . $act);
				if (!in_array($key, $except, true) && !has_node_for_user($uid, $node, $app)) {
					return json(['status'=>config('my.errorCode'),'code'=>'NODE_FORBIDDEN','msg'=>'没有该操作权限','node'=>$node], 403);
				}
			}
			return ApiProjection::filter($request, $next($request));
		}else{
			return json(['status'=>config('my.jwtErrorCode'),'code'=>'TOKEN_INVALID','msg'=>'token失效']);
		}
    }

	/**
	 * 按应用登录配置加载用户行，并做「存在 + 未软删 + 状态启用」校验
	 *
	 * 表名/主键/状态列来自 `app_login_cfg()` 与 `login_status_field`，全部做标识符校验
	 * （配置虽由管理员维护，但这里直接拼进 where，仍按不可信输入处理）。
	 *
	 * @return array|null 命中且可用返回行；否则 null
	 */
	private function loadUser(string $uid): ?array
	{
		if ($uid === '') {
			return null;
		}
		$cfg   = app_login_cfg();
		$table = (string) ($cfg['login_table'] ?? '');
		$pk    = (string) ($cfg['login_pk'] ?? '');
		$ident = '/^[A-Za-z_][A-Za-z0-9_]{0,63}$/';
		if (preg_match($ident, $table) !== 1 || preg_match($ident, $pk) !== 1) {
			return null;
		}
		try {
			$query  = \think\facade\Db::name($table);
			$fields = \think\facade\Db::getTableFieldsInfo($query->getTable());
			$row    = $query->where($pk, $uid)->find();
			if (!$row) {
				return null;
			}
			// 软删列存在且非空 → 视为已删除（与 Wx/登录族同口径）
			if (isset($fields['delete_time']) && !empty($row['delete_time'])) {
				return null;
			}
			$statusField = (string) app_cfg(null, 'login_status_field', 'status');
			if ($statusField !== '' && preg_match($ident, $statusField) === 1
				&& isset($fields[$statusField]) && array_key_exists($statusField, $row)
				&& $row[$statusField] !== null && $row[$statusField] !== ''
				&& (string) $row[$statusField] !== '1') {
				return null;
			}
			return $row;
		} catch (\Throwable $e) {
			// 表/字段配置错误时 fail closed（绝不放行一个无法确认状态的 token）
			return null;
		}
	}

	/**
	 * 节点守卫免检清单（`api_node_guard=1` 时生效）
	 *
	 * 协议端点（登录/回调/支付回调）本身已由控制器 `$middleware` 的 except 放行，
	 * 正常不会走到这里；此清单用于「需要 JWT 但故意不做菜单节点的自定义端点」。
	 *
	 * @return string[] 形如 `wx/phone`（小写 controller/action）
	 */
	private function nodeGuardExcept(): array
	{
		$raw = (string) app_cfg(null, 'api_node_guard_except', '');
		if ($raw === '') {
			return [];
		}
		$out = [];
		foreach (preg_split('/[\s,]+/', $raw) ?: [] as $item) {
			$item = strtolower(trim($item));
			if ($item !== '') {
				$out[] = $item;
			}
		}
		return $out;
	}
} 
