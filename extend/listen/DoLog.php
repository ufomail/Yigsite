<?php

//操作日志写入数据库

namespace listen;
use think\facade\Db;
use base\SyslogRecorder;

class DoLog
{
    /**
     * sys 元数据管理控制器（cd_* 变更来源）→ [物理表名(cd_ 前缀略), 主键]；其余控制器不写系统变更日志。
     * 用于先反查变更前快照再生成 change_json 的 before/after 摘要。
     */
    private const META_TABLE_MAP = [
        'Table'       => ['table', 'id'],
        'Fieldset'    => ['fieldset', 'id'],
        'Field'       => ['field', 'id'],
        'Action'      => ['action', 'id'],
        'Menu'        => ['menu', 'menu_id'],
        'Application' => ['application', 'app_id'],
        'Relation'    => ['table_relation', 'id'],
    ];

    /** 写操作白名单：增改删/批量/行内编辑/type16 调用服务（生成代码/同步数据库等） */
    private const WRITE_ACTIONS = [
        'add', 'update', 'delete', 'restore', 'forceDelete', 'batchUpdate',
        'updateField', 'moveSort', 'remove', 'purge',
        'syncDatabase', 'createApplication', 'generateCode', 'generate', 'fast',
    ];
	
    public function handle($event): void{
        // 仅跳过微信票据类端点（含 ticket/state/code 与轮询噪音）；Login 其余写操作照常审计
        $skipActions = ['qrTicket', 'qrStatus', 'wxCallback', 'wxGrant'];
        if (request()->controller() === 'Login' && in_array(request()->action(), $skipActions, true)) {
            return;
        }
        if(request()->isAjax() && !in_array(request()->action(),['index','getExtends'])){
			$content = request()->except(['s', '_pjax']);
			if ($content) {
				foreach ($content as $k => $v) {
					if ((is_string($v) && strlen($v) > 200) || stripos($k, 'password') !== false) {
						unset($content[$k]);
					}
				}
			}
			// 纵深防御：票据/凭据等敏感键一律不落审计表（保留业务字段 code）
			$logKeys = ['ticket', 'state', 'secret', 'wx_secret', 'wx_credential_code'];
			$content = \base\HttpLogRedactor::params($content, $logKeys);
		
			$data['application_name'] = app('http')->getName();
			$data['controller_name'] = request()->controller();
			$data['action_name'] = request()->action();
			$data['username'] = session(app('http')->getName().'.username');
			$data['url'] = \base\HttpLogRedactor::url(request()->url(true), $logKeys);
			$data['ip'] = request()->ip();
			$data['useragent'] = request()->server('HTTP_USER_AGENT');
			$data['content'] = json_encode($content);
			$data['create_time'] = time();
			$data['type'] = 2;
			\base\PkGen::insert('log', $data);

            self::recordSyslog($content);
		}   
    }

    /**
     * 元数据管理写操作同步写 cd_syslog：记录谁通过后台改了什么对象、提交内容摘要。
     * target_id 从请求参数提取（单条 id / batch ids 首元素 / menu_id/table_id/app_id）。
     * change_json = 关键列 before/after 快照：事件在控制器 action 执行前触发，
     * 此刻数据库仍是旧值，据此反查 before 与提交内容 after 做差异摘要。
     */
    private static function recordSyslog(array $content): void
    {
        $controller = (string) request()->controller();
        $action     = (string) request()->action();
        $meta = self::META_TABLE_MAP[$controller] ?? null;
        if ($meta === null || !in_array($action, self::WRITE_ACTIONS, true)) {
            return;
        }
        [$table, $pk] = $meta;

        // ⚠️ 不得 (int) 强转（2026-09-24）：主键可为 ULID；空值留 null（列已可空）
        $targetId = $content['id'] ?? $content['menu_id'] ?? $content['table_id'] ?? $content['app_id'] ?? (($content['ids'] ?? '') ?: null);
        if (empty($targetId) && is_string($content['ids'] ?? null) && strpos($content['ids'], ',') !== false) {
            $targetId = explode(',', $content['ids'])[0];
        }

        // 反查 before（action 执行前数据库仍为旧值；批量更新取 ids 首行的旧值作为摘要基准）
        $before = !empty($targetId) ? Db::name($table)->where($pk, $targetId)->find() : null;

        SyslogRecorder::record([
            'source'         => 'http',
            'username'       => session('sys.username') ?: '',
            'event_type'     => 'http:' . strtolower($controller) . '/' . strtolower($action),
            'target_type'    => strtolower($controller === 'Relation' ? 'tablerelation' : $controller),
            'target_id'      => $targetId,
            'target_name'    => '',
            'command'        => $controller . '/' . $action,
            'is_force'       => 0,
            'change_json'    => self::buildChangeJson($before, $action, $content, $pk),
            'detail'         => json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'affected_count' => 0,
            'status'         => 1,
            'errmsg'         => null,
            'ip'             => request()->ip(),
        ]);
    }

    /**
     * 生成关键列 before/after 快照（写入 cd_syslog.change_json）：
     *  - 删除/恢复类 delete/restore/forceDelete/purge/remove：after=null，记录被删行关键列旧值；
     *  - 新增类 add/fast：before=null，记录提交内容关键列新值；
     *  - 其余写操作（update/batchUpdate/updateField/moveSort 等）：仅记录提交中有变化的列。
     * 过滤：password 等敏感键在 handle() 已剔除；此处再排除主键与删除标记，避免把定位列当变更。
     */
    private static function buildChangeJson(?array $before, string $action, array $content, string $pk): string
    {
        $isDelete = in_array($action, ['delete', 'restore', 'forceDelete', 'purge', 'remove'], true);
        $isAdd    = in_array($action, ['add', 'fast'], true);
        $diff = [];

        if ($isDelete && is_array($before)) {
            foreach ($before as $k => $v) {
                if ($k === $pk || in_array($k, ['delete_time', 'create_time'], true)) {
                    continue;
                }
                $diff[$k] = ['before' => $v, 'after' => null];
            }
        } elseif ($isAdd || !is_array($before)) {
            // 无旧值（新增或 before 反查失败）：以提交内容为 after
            foreach ($content as $k => $v) {
                if ($k === $pk || $k === 'id' || in_array($k, ['delete_time', 'create_time'], true)) {
                    continue;
                }
                $diff[$k] = ['before' => null, 'after' => $v];
            }
        } else {
            foreach ($content as $k => $v) {
                if ($k === $pk || $k === 'id' || $k === 'ids' || in_array($k, ['delete_time', 'create_time'], true)) {
                    continue;
                }
                // 仅当服务层白名单字段才纳入（避免把 request 杂质/关联 id 等当变更）
                if (!isset($before[$k])) {
                    continue;
                }
                $beforeV = is_array($before[$k]) ? json_encode($before[$k]) : (string) $before[$k];
                $afterV  = is_array($v) ? json_encode($v) : (string) $v;
                if ($beforeV !== $afterV) {
                    $diff[$k] = ['before' => $before[$k], 'after' => $v];
                }
            }
        }

        if (empty($diff)) {
            return '';
        }
        $json = json_encode($diff, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return is_string($json) ? $json : '';
    }
}
