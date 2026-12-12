<?php
namespace base\push;

/**
 * 握手票据签发（会话校验之后的那一半）
 *
 * ## 为什么只做"这一半"
 * "当前用户是谁"必须由**各应用自己的会话**回答（`admin` 用 `session('admin')`、
 * `sys` 用 `session('sys')`，两者互不相通）。把会话校验放在 `extend/` 里就等于让
 * 交付层去认识各应用的会话名，跨应用时必然错。所以：
 *
 * - **应用层控制器**：校验自己的会话，取出 `pk_id`；
 * - **本类**：只负责开关判断、有效期、签名。
 *
 * 这样新增一个应用要开长连接，只需在它的控制器里复制那 6 行会话校验。
 *
 * @author guangtui
 */
final class TicketIssuer
{
    /**
     * 用已确认的用户主键签发一张票据
     *
     * @param string $uid 用户主键（会话里的 `pk_id`，字符串化以兼容 ULID）
     * @return array{ok:bool,msg:string,data:array}
     *         `ok=false` 时 `msg` 可直接回给前端（措辞已脱敏，不含内部信息）
     */
    public static function issueFor(string $uid): array
    {
        if (!(bool) config('push.enable')) {
            return ['ok' => false, 'msg' => '长连接服务未启用', 'data' => []];
        }
        if ($uid === '') {
            return ['ok' => false, 'msg' => '会话缺少用户标识，请重新登录', 'data' => []];
        }

        try {
            // TTL 下限取 5 秒：配成 0/负数会签出"立即可用但已过期"的票，极难排查
            $exp    = time() + max(5, (int) config('push.ticket_ttl'));
            $ticket = Signer::ticket($uid, $exp);
        } catch (\Throwable $e) {
            // 密钥没配属于配置问题，不该把异常抛给前端（也避免把内部信息带出去）
            return ['ok' => false, 'msg' => '推送密钥未配置，请联系管理员', 'data' => []];
        }

        return [
            'ok'   => true,
            'msg'  => 'ok',
            'data' => [
                'ticket' => $ticket,
                'exp'    => $exp,
                'url'    => (string) config('push.ws_url'),
            ],
        ];
    }
}
