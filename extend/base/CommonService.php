<?php

namespace base;

// 2026-11-17 补：本类在 `base` 命名空间下直接写 `IOFactory::load()`，缺 `use` 会被解析成
// `base\IOFactory`（不存在的类）→ importData() 一调用即致命 Error。与 ImportService 同一来源。
use PhpOffice\PhpSpreadsheet\IOFactory;

class CommonService
{
	//导入excel数据
	public static function importData($key): array
	{
		$file = explode('.', $_FILES['file_name']['name']);
		if (!in_array(end($file), array('xls','xlsx','csv'))) {
			throw new \Exception('请选择xls文件！');
		}
		$path = $_FILES['file_name']['tmp_name'];
		if (empty($path)) {
			throw new \Exception('请选择要上传的文件！');
		}

		set_time_limit(0);

		$spreadsheet = IOFactory::load($path);
		$worksheet = $spreadsheet->getActiveSheet();

		$sheet = $spreadsheet->getActiveSheet();
		$res = [];

		foreach ($sheet->getRowIterator(1) as $row) {
			$tmp = [];
			foreach ($row->getCellIterator() as $cell) {
				$tmp[] = $cell->getFormattedValue();
			}

			if(filterEmptyArray($tmp)){
				$res[$row->getRowIndex()] = $tmp;
			}
		}

		return $res;
	}

	public static function assertNotSysLock(string $modelClass, $id, string $action = '操作'): void
	{
		$record = $modelClass::find($id);
		if ($record && isset($record->is_sys) && $record->is_sys == 1) {
			throw new \Exception("#{$id} 为系统记录，不可{$action}");
		}
	}

	/**
	 * 系统记录字段级安全保护：is_sys=1 仅允许修改豁免字段（生成期快照 editable=1 + sortid）
	 * 判定依据 find 装载的 origin（实例路径）；静态 Model::update 不装载 origin 时不拦截（既有缺口，由 Service 主闸承担）
	 * @param string $modelClass 模型类名（含静态属性 $sysProtectAllowFields）
	 * @param mixed  $id         记录主键
	 * @param array  $data       本次提交字段
	 * @param string $action     操作描述（默认修改）
	 */
	public static function assertSysLockFields(string $modelClass, $id, array $data, string $action = '修改'): void
	{
		$record = $modelClass::find($id);
		if (!$record) {
			return;
		}
		if (!isset($record->is_sys) || $record->is_sys != 1) {
			return;
		}
		// 豁免集：静态属性存在才读取（反射，跨类 protected 访问）；未生成快照时按空集=等效全锁
		$allow = [];
		if (property_exists($modelClass, 'sysProtectAllowFields')) {
			$ref = new \ReflectionProperty($modelClass, 'sysProtectAllowFields');
			if (PHP_VERSION_ID < 80100) {
				$ref->setAccessible(true);
			}
			$allow = $ref->getValue() ?? [];
		}
		$pk    = (new $modelClass)->getPk();
		$origin = $record->toArray();
		foreach ($data as $field => $value) {
			if ($field === $pk || in_array($field, $allow, true)) {
				continue;
			}
			if (!array_key_exists($field, $origin)) {
				continue;
			}
			$old = $origin[$field];
			if ($value === $old) {
				continue;
			}
			// 空值宽容：新值/原值任一为空串或 null 且另一值为空串、null 或 0 时跳过
			if (in_array($value, ['', null], true) && in_array($old, ['', null, 0], true)) {
				continue;
			}
			throw new \Exception("#{$id} 系统记录不可修改字段：{$field}（{$action}）");
		}
	}

	public static function checkBatchSysLock(string $modelClass, $ids, string $action = '操作'): void
	{
		$instance = new $modelClass;
		$pk = $instance->getPk();
		$locked = $modelClass::whereIn($pk, is_array($ids) ? $ids : explode(',', $ids))
			->where('is_sys', 1)->column($pk);
		if ($locked) {
			throw new \Exception('ID: ' . implode(',', $locked) . ' 为系统记录，不可' . $action);
		}
	}

	/**
	 * 行内「提交审批」：把当前单据推送到外部 OA（钉钉）的审批流
	 *
	 * **为什么放在基类**：数据层 Service 全部 `extends base\CommonService`（实测 126/126），
	 * 业务层 Service 又继承 `Base*Service` —— 故本方法**一处实现、全部菜单可用**，
	 * 业务表**零二开**（不必为每张表复制 keep 方法）。落点见 `docs/approval-flow-design.md`。
	 *
	 * 调用方式（纯元数据即可接一条行内按钮，无需写代码）：
	 *   `php gtsys action add --type=16 --action_name=submitApproval --row_button=1`
	 *   `--config={"service_method":"submitApproval","approval_flow_code":"<流程编码>"}`
	 *   `--input_schema={"params":[{"field":"id","required":1}]}`
	 * 生成产物即 `{本菜单业务 Service}::submitApproval(input('post.id'))` → 走到这里。
	 *
	 * ⚠ **参数顺序是契约**：type16 产物按 `input_schema.params` 的声明顺序**位置传参**，
	 * 行内按钮只会传一个"本行 id"，故**第一个参数必须是 $bizId**（流程编码由动作 config 提供）。
	 *
	 * 业务表名与主键由 `base\approval\ApprovalAction` 推导（流程定义优先，其次按当前控制器反查菜单），
	 * 推导不出即**报错而非猜测** —— 猜错会往错表写状态，那比报错难查得多。
	 *
	 * @param string $bizId    业务记录主键值（行内按钮的既有传参契约，恒在第一位）
	 * @param string $flowCode 审批流程编码（cd_approval_flow.code）；空则取动作 config 里的 approval_flow_code
	 * @return array{instance_id:string,ext_instance_id:string,status:int}
	 * @throws \RuntimeException 流程/连接/映射/状态守卫/外部调用任一环节失败（由动作层收口成 status=01）
	 */
	public static function submitApproval(string $bizId = '', string $flowCode = ''): array
	{
		return \base\approval\ApprovalAction::submit($bizId, $flowCode);
	}

	/**
	 * 行内「查看审批进度」：按当前单据取审批实例与免登录快照链接
	 *
	 * 与 `submitApproval` 同属"业务表零二开"的接线：返回值由 type16 的 `output_schema.data_key`
	 * 透出给前端消费（配了 data_key，服务层抛的异常才会被收口成 `status=01`）。
	 *
	 * ⚠ 参数顺序同 `submitApproval`：**第一位是 $bizId**。
	 *
	 * @param string $bizId    业务记录主键值；空则取 `input('post.id')` / `post.ids`
	 * @param string $flowCode 审批流程编码；空则按业务表自动匹配该表的流程定义
	 * @return array 含 instance_id / status / result / snapshot_url（无实例时给空值，不抛错）
	 * @throws \RuntimeException 业务表推导失败等
	 */
	public static function approvalProgress(string $bizId = '', string $flowCode = ''): array
	{
		return \base\approval\ApprovalAction::progress($bizId, $flowCode);
	}
}