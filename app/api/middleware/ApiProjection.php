<?php

namespace app\api\middleware;

use data\model\Action;
use data\model\Application;
use data\model\Field;
use data\model\Menu;
use data\model\Table;

/**
 * API 响应字段裁剪（2026-10-22 小程序/API 收口）
 *
 * 背景：api 段生成的 list/view 直接返回数据层 `field('*')` 的全部物理列；`cd_field.list_show`
 * 只在后台视图生成期生效，api 段不消费。小程序/外部客户端因此可能拿到 `pwd`、`openid`、
 * `access_hash` 等不该出网的列。逐个方法模板加 `field()` 既漏又难维护，故在**响应出口**统一裁剪。
 *
 * 规则（按优先级）：
 *   ① `api_hidden_fields`（应用 config，逗号串）：强删名单，默认含口令/密钥/微信身份列；
 *   ② `cd_action.config.api_hidden_fields`：动作级追加；
 *   ③ `cd_action.config.api_fields`：白名单（非空时只保留这些键 + 主键），用于"只给客户端卡片字段"。
 *
 * 只处理 JSON 响应的 `data` 段；顶层 `status/msg/token` 不动。递归处理关联数组/行数组，
 * 列表数组按元素逐个过滤；标量原样返回。
 *
 * @author guangtui
 */
class ApiProjection
{
    /** 默认强删列（小写比较） */
    private const DEFAULT_HIDDEN = [
        'pwd', 'password', 'passwd', 'secret', 'client_secret',
        'token', 'access_token', 'refresh_token', 'access_hash', 'refresh_hash',
        'openid', 'unionid', 'session_key', 'private_key', 'wx_secret',
    ];

    /**
     * 对响应做字段裁剪（由 JwtAuth 在控制器返回后调用）
     *
     * @param mixed $request  think\Request
     * @param mixed $response think\Response
     * @return mixed 原响应（Json）或新 Json
     */
    public static function filter($request, $response)
    {
        if (!$response instanceof \think\response\Json) {
            return $response;
        }
        // 协议端点豁免：Oauth 的 token/refresh 响应本身就是 `access_token/refresh_token`，
        // 被默认强删名单裁掉会直接破坏客户端凭证续期。默认豁免 Oauth，可用应用 config
        // `api_projection_except` 追加（逗号串，按 pathinfo 前缀匹配）。
        $path = strtolower(trim((string) $request->pathinfo(), '/'));
        $except = strtolower((string) app_cfg(null, 'api_projection_except', 'oauth,wx/accesstoken'));
        foreach (preg_split('/[\s,]+/', $except) ?: [] as $prefix) {
            if ($prefix !== '' && ($path === $prefix || str_starts_with($path, $prefix . '/'))) {
                return $response;
            }
        }
        $payload = $response->getData();
        if (!is_array($payload)) {
            return $response;
        }

        [$hidden, $allow] = self::rules($request);
        if ($hidden === [] && $allow === []) {
            return $response;
        }

        // 只裁 data 段；没有 data 的裸数组响应整体裁
        if (array_key_exists('data', $payload)) {
            $payload['data'] = self::walk($payload['data'], $hidden, $allow);
        } else {
            $payload = self::walk($payload, $hidden, $allow);
        }

        return json($payload, $response->getCode(), $response->getHeader());
    }

    /**
     * 解析当前请求的隐藏/白名单
     *
     * @return array{0:string[],1:string[]} [hidden, allow]
     */
    private static function rules($request): array
    {
        static $cache = [];
        $app = (string) app('http')->getName();
        $key = $app . '|' . (string) $request->controller() . '|' . (string) $request->action();
        if (isset($cache[$key])) {
            return $cache[$key];
        }

        $hidden = self::DEFAULT_HIDDEN;
        $raw = (string) app_cfg(null, 'api_hidden_fields', '');
        foreach (preg_split('/[\s,]+/', $raw) ?: [] as $item) {
            $item = strtolower(trim($item));
            if ($item !== '') {
                $hidden[] = $item;
            }
        }

        $allow = [];
        try {
            $appId = (string) Application::where('app_dir', $app)->whereNull('delete_time')->value('app_id');
            if ($appId !== '') {
                $menu = Menu::where('app_id', $appId)
                    ->where('controller_name', (string) $request->controller())
                    ->whereNull('delete_time')
                    ->find();
                if ($menu) {
                    $action = Action::where('menu_id', (string) $menu['menu_id'])
                        ->where('action_name', (string) $request->action())
                        ->whereNull('delete_time')
                        ->find();
                    $cfg = $action ? json_decode((string) ($action['config'] ?? ''), true) : null;
                    if (is_array($cfg)) {
                        foreach (preg_split('/[\s,]+/', (string) ($cfg['api_hidden_fields'] ?? '')) ?: [] as $item) {
                            $item = strtolower(trim($item));
                            if ($item !== '') {
                                $hidden[] = $item;
                            }
                        }
                        foreach (preg_split('/[\s,]+/', (string) ($cfg['api_fields'] ?? '')) ?: [] as $item) {
                            $item = trim($item);
                            if ($item !== '') {
                                $allow[] = $item;
                            }
                        }
                    }

                    // 2026-10-22 opt-in：列表/回收站按 cd_field.list_show=0 收列（详情不裁，详情需要可读字段）。
                    // 默认关闭（api_list_show=0），避免存量客户端"突然少列"；主键始终保留。
                    $act = strtolower((string) $request->action());
                    if ((int) app_cfg(null, 'api_list_show', 0) === 1 && in_array($act, ['index', 'recycle'], true)) {
                        $tableId = (string) ($menu['table_id'] ?? '');
                        if ($tableId !== '') {
                            $hide = Field::where('menu_id', (string) $menu['menu_id'])
                                ->where('list_show', 0)
                                ->whereNull('delete_time')
                                ->column('field');
                            foreach ($hide as $f) {
                                $hidden[] = strtolower((string) $f);
                            }
                            // 主键不能被 list_show=0 误裁（很多表 id 的 list_show 就是 0）
                            $pk = (string) Table::where('id', $tableId)->value('pk_id');
                            $keep = array_filter(['id', strtolower($pk)]);
                            $hidden = array_values(array_diff($hidden, $keep));
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            // 元数据不可用时只保留默认强删名单（fail safe，不影响正常响应）
        }

        $hidden = array_values(array_unique($hidden));
        $allow  = array_values(array_unique($allow));
        return $cache[$key] = [$hidden, $allow];
    }

    /**
     * 递归裁剪：键值数组按键过滤；列表数组逐元素递归；标量原样
     *
     * @param mixed    $node
     * @param string[] $hidden
     * @param string[] $allow
     * @return mixed
     */
    private static function walk($node, array $hidden, array $allow)
    {
        // 数据层可能返回 stdClass / Model / Arrayable（json 编码后才变成对象），
        // 不先转数组就会整行跳过裁剪（实测：ApiVerify 的 rows 元素是 object）。
        if (is_object($node)) {
            if ($node instanceof \JsonSerializable) {
                $node = $node->jsonSerialize();
            } elseif (method_exists($node, 'toArray')) {
                $node = $node->toArray();
            } elseif ($node instanceof \stdClass) {
                $node = (array) $node;
            } else {
                return $node;
            }
        }
        if (!is_array($node)) {
            return $node;
        }
        $isList = array_is_list($node);
        $out = [];
        foreach ($node as $k => $v) {
            if (!$isList && is_string($k)) {
                $lk = strtolower($k);
                if (self::isHidden($lk, $hidden)) {
                    continue;
                }
                if ($allow !== [] && !in_array($k, $allow, true) && !in_array($lk, ['id', 'uid', 'user_id'], true)) {
                    continue;
                }
            }
            $out[$k] = self::walk($v, $hidden, $allow);
        }
        return $out;
    }

    /**
     * 敏感键判定：精确命中或**包含**敏感词（覆盖 f_password / wx_openid 这类前缀变体）
     *
     * @param string   $key
     * @param string[] $hidden
     */
    private static function isHidden(string $key, array $hidden): bool
    {
        foreach ($hidden as $word) {
            if ($word !== '' && str_contains($key, $word)) {
                return true;
            }
        }
        return false;
    }
}
