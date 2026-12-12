<?php
namespace app\cli\command;

//@gen:block useblock
use app\cli\service\RoleService;
use think\console\Input;
use think\console\input\Argument;
use think\console\input\Option;
use think\console\Output;
//@gen:end useblock

/**
 * 角色管理 CLI 命令
 * 对应数据表：role
 * 自动生成代码，修改请谨慎（重新生成会覆盖）
 */
class Role extends Base
{
    //@gen:block configure
    protected function configure()
    {
        $this->setName('cli:role')
             ->setDescription('角色管理 CRUD 操作')
             ->addArgument('action', Argument::REQUIRED, 'help|list|show|add|edit|delete|recycle|restore|remove|purge')
             ->addArgument('param', Argument::OPTIONAL, '记录ID')
             ->addOption('page', null, Option::VALUE_OPTIONAL, '页码')
             ->addOption('limit', null, Option::VALUE_OPTIONAL, '每页条数')
             ->addOption('force', null, Option::VALUE_NONE, '危险操作确认（delete/soft_delete/force_delete 需 --force）')
             ->addOption('json', null, Option::VALUE_NONE, 'JSON 机器可读输出（AI agent 消费）');
                $this->addOption('role_id', null, Option::VALUE_OPTIONAL, '编号');
        $this->addOption('name', null, Option::VALUE_OPTIONAL, '分组名称');
        $this->addOption('status', null, Option::VALUE_OPTIONAL, '状态 1正常 0禁用');
        $this->addOption('pid', null, Option::VALUE_OPTIONAL, '所属父类');
        $this->addOption('description', null, Option::VALUE_OPTIONAL, '描述');
        $this->addOption('app_id', null, Option::VALUE_OPTIONAL, '应用ID');
        $this->addOption('delete_time', null, Option::VALUE_OPTIONAL, '软删除时间');
        $this->addOption('is_sys', null, Option::VALUE_OPTIONAL, '系统角色');
        $this->addOption('sortid', null, Option::VALUE_OPTIONAL, '排序号');
        $this->addOption('create_time', null, Option::VALUE_OPTIONAL, '创建时间');
        $this->addOption('update_time', null, Option::VALUE_OPTIONAL, '更新时间');
        $this->addOption('data_scope', null, Option::VALUE_OPTIONAL, '数据范围');
    }
    //@gen:end configure

    //@gen:block execute
    protected function execute(Input $input, Output $output)
    {
        $action = $input->getArgument('action');
        switch ($action) {
            case 'list': return $this->execList($input, $output);
            case 'show': return $this->execShow($input, $output);
            case 'add': return $this->execAdd($input, $output);
            case 'edit': return $this->execEdit($input, $output);
            case 'delete': return $this->execDelete($input, $output);
            case 'recycle': return $this->execRecycle($input, $output);
            case 'restore': return $this->execRestore($input, $output);
            case 'remove': return $this->execRemove($input, $output);
            case 'purge': return $this->execPurge($input, $output);

            case 'help':
                return $this->execHelp($input, $output);
            default:
                if ($this->isJson($input)) {
                    $this->jsonOut($output, $action, false, "未知子命令 {$action}");
                    return 1;
                }
                $output->writeln("<error>未知子命令 {$action}</error>");
                $output->writeln("<comment>可用子命令：help|list|show|add|edit|delete|recycle|restore|remove|purge</comment>");
                return 1;
        }
    }
    //@gen:end execute

    //@gen:block help_method
    protected function execHelp(Input $input, Output $output): int
    {
        if ($this->isJson($input)) {
            $this->jsonOut($output, 'help', true, '', [
                'usage'   => 'php ' . $this->getName() . ' <action> [param] [选项]',
                'actions' => [
                    ['name' => 'list', 'param' => '', 'needForce' => false, 'title' => '列表'],
                    ['name' => 'show', 'param' => '<id>', 'needForce' => false, 'title' => '查看'],
                    ['name' => 'add', 'param' => '', 'needForce' => false, 'title' => '添加'],
                    ['name' => 'edit', 'param' => '<id>', 'needForce' => false, 'title' => '修改'],
                    ['name' => 'delete', 'param' => '<id>', 'needForce' => true, 'title' => '删除'],
                    ['name' => 'recycle', 'param' => '', 'needForce' => false, 'title' => '回收站'],
                    ['name' => 'restore', 'param' => '<id>', 'needForce' => false, 'title' => '还原'],
                    ['name' => 'remove', 'param' => '<id>', 'needForce' => true, 'title' => '移除'],
                    ['name' => 'purge', 'param' => '<id>', 'needForce' => true, 'title' => '清理'],
                    ['name' => 'help', 'param' => '', 'needForce' => false, 'title' => '显示此帮助信息'],
                ],
                'options' => [
                    ['name' => 'page', 'desc' => '页码（默认 1）'],
                    ['name' => 'limit', 'desc' => '每页条数（默认 20）'],
                    ['name' => 'force', 'desc' => '危险操作确认'],
                    ['name' => 'json', 'desc' => 'JSON 机器可读输出'],
                    ['name' => '<field>', 'desc' => '按字段筛选（list）或设置字段值（add/edit）'],
                ],
            ]);
            return 0;
        }
        $output->writeln('');
        $output->writeln('<info>用法: php ' . $this->getName() . ' <action> [param] [选项]</info>');
        $output->writeln('');
        $output->writeln('子命令:');
        $output->writeln('  help             显示此帮助信息');
        $output->writeln('  list                列表');
        $output->writeln('  show         <id>   查看');
        $output->writeln('  add                 添加');
        $output->writeln('  edit         <id>   修改');
        $output->writeln('  delete       <id>   删除（需 --force）');
        $output->writeln('  recycle             回收站');
        $output->writeln('  restore      <id>   还原');
        $output->writeln('  remove       <id>   移除（需 --force）');
        $output->writeln('  purge        <id>   清理（需 --force）');
        $output->writeln('');
        $output->writeln('常用选项:');
        $output->writeln('  --page=<num>     页码（默认 1，配合 list 使用）');
        $output->writeln('  --limit=<num>    每页条数（默认 20，配合 list 使用）');
        $output->writeln('  --force          确认删除/移除/清理等危险操作');
        $output->writeln('  --json           输出 JSON 机器可读结果');
        $output->writeln('  --<field>=<val>  按字段筛选（list）或设置字段值（add/edit）');
        $output->writeln('');
        return 0;
    }
    //@gen:end help_method

    //@gen:block execList
    /**
     * CLI 列表命令方法
     * 类型 1：数据列表
     */
    protected function execList(Input $input, Output $output): int
    {
        $params = [];
        $params['page'] = (int) ($input->getOption('page') ?: 1);
        $params['limit'] = (int) ($input->getOption('limit') ?: 20);
        $where = [];
        if ($input->getOption('name')) {
            $where[] = ['name', 'like', '%' . $input->getOption('name') . '%'];
        }
        if ($input->getOption('status') !== null) {
            $where[] = ['status', '=', (int) $input->getOption('status')];
        }
        if ($input->getOption('is_sys') !== null) {
            $where[] = ['is_sys', '=', (int) $input->getOption('is_sys')];
        }
        if ($input->getOption('data_scope') !== null) {
            $where[] = ['data_scope', '=', (int) $input->getOption('data_scope')];
        }
        if (!empty($where)) {
            $params['where'] = $where;
        }

        $result = RoleService::indexList($params);
        $rows = array_map(function($item) {
            $r = $item->toArray();
            return $r;
        }, $result['rows']);
        return $this->respond($input, $output, 'list', true, 'ok', [
            'rows'  => $rows,
            'total' => $result['total'],
            'page'  => $params['page'],
            'limit' => $params['limit'],
        ], function() use ($rows, $result, $params, $output) {
            if (empty($rows)) {
                $output->writeln('<info>暂无数据</info>');
                return;
            }
            $this->formatTable(array_keys($rows[0]), $rows, $output);
            $output->writeln(sprintf('共%d 条，当前第%d 页', $result['total'], $params['page']));
        });
    }
    //@gen:end execList


    //@gen:block execShow
    /**
     * CLI 查看详情命令方法
     * 类型 5：查看详情
     */
    protected function execShow(Input $input, Output $output): int
    {
        $id = $input->getArgument('param');
        if (!$id) {
            return $this->respond($input, $output, 'show', false, '请指定记录ID');
        }
        // 主键可为 ULID：不得 (int) 强转（会截断成数字前缀）
        $info = RoleService::info($id);
        if (!$info) {
            return $this->respond($input, $output, 'show', false, '记录不存在');
        }
        $r = $info->toArray();
        return $this->respond($input, $output, 'show', true, 'ok', ['item' => $r],
            function() use ($r, $output) { $this->formatDetail($r, $output); });
    }
    //@gen:end execShow


    //@gen:block execAdd
    /**
     * CLI 添加命令方法
     * 类型 2：添加
     */
    protected function execAdd(Input $input, Output $output): int
    {
        $data = $input->getOptions();
        // 排除**系统选项**（2026-09-26 R11 · F2 实测补全）：
        //   · page/limit 为分页，force/json 仅为开关；
        //   · **version/quiet/verbose/ansi/no-ansi/no-interaction 是 TP 框架内置选项**，
        //     未传时其值是 **`false` 而非 null** → 若不一并排除，下面的 `array_filter($v !== null)`
        //     会**保留它们**，导致"空提交"永远判不出来（短路失效），且这些键会被当作业务字段传给 Service。
        unset(
            $data['page'], $data['limit'], $data['help'], $data['force'], $data['json'],
            $data['version'], $data['quiet'], $data['verbose'], $data['ansi'],
            $data['no-ansi'], $data['no-interaction']
        );
        // 仅插入显式传入的字段：未传 option 为 null，直接丢弃，避免覆盖列默认值
        $data = array_filter($data, fn($v) => $v !== null);
        // 空提交短路（2026-09-26 R11 · F2）：$data 为空 = **一个字段都没给**。
        // 历史实现在此直接落库 → 插入一条全默认值记录（`php think cli:user add --json` 实测复现，
        // 已清理）。CLI 通道没有表单层，这个短路是它唯一的前置防线。
        if ($data === []) {
            return $this->respond($input, $output, 'add', false,
                '未提供任何字段：请用 --字段名=值 传入；可先执行 help 查看本菜单可用选项');
        }
        // 必填校验（生成期落码；元数据源 `cd_field.not_empty`）：HTTP 侧由 TP Validate 承担，
        // CLI 通道没有表单层，故在此兜底；改元数据后需重新生成命令（同 type20/21/26 的落码范式）。
        $requiredFields = [];
        $missingFields  = [];
        foreach ($requiredFields as $rf) {
            if (!isset($data[$rf]) || $data[$rf] === '' || $data[$rf] === null) {
                $missingFields[] = $rf;
            }
        }
        if ($missingFields !== []) {
            return $this->respond($input, $output, 'add', false,
                '缺少必填字段：' . implode('、', $missingFields));
        }
        RoleService::add($data);
        return $this->respond($input, $output, 'add', true, '添加成功');
    }
    //@gen:end execAdd


    //@gen:block execEdit
    /**
     * CLI 修改命令方法
     * 类型 3：修改
     */
    protected function execEdit(Input $input, Output $output): int
    {
        $id = $input->getArgument('param');
        if (!$id) {
            return $this->respond($input, $output, 'edit', false, '请指定记录ID');
        }
        $data = $input->getOptions();
        // 主键可为 ULID：不得 (int) 强转（会截断成数字前缀）
        $data['role_id'] = $id;
        // 排除**系统选项**（2026-09-26 R11 · F2 实测补全）：page/limit 分页，force/json 仅开关；
        // version/quiet/verbose/ansi/no-ansi/no-interaction 是 **TP 框架内置选项**（未传时值为
        // `false` 而非 null）—— 不排除则 `array_filter($v !== null)` 会保留它们，这些键将被当作
        // 业务字段传给 Service（add 分支同源问题，见 methods/add.php 注释）。
        unset(
            $data['page'], $data['limit'], $data['help'], $data['force'], $data['json'],
            $data['version'], $data['quiet'], $data['verbose'], $data['ansi'],
            $data['no-ansi'], $data['no-interaction']
        );
        // 仅更新显式传入的字段：未传 option 为 null，直接丢弃，避免把其它字段清空
        $data = array_filter($data, function ($v) {
            return $v !== null;
        });
        // 0 行保护（2026-10-05，与 admin/layadmin/api 的 edit 模板同口径）：主键不存在 / 已被软删时
        // **不得**回"修改成功"。为什么不能靠返回值判断：数据层 `update()` 返回的是**主键**
        // （不是影响行数），而 `Model::save()` 在"0 行受影响"时同样返回 true —— 据此回成功就是假回执。
        // 故"到底改到了没有"必须自己先查一次（info() 走模型软删过滤，已软删的记录查不到）；
        // 判据与同目录 view.php（`$serviceName::info($id)` 为空即"记录不存在"）对齐。
        if (RoleService::info($data['role_id']) === null) {
            return $this->respond($input, $output, 'edit', false, '未匹配到可修改的记录（记录可能已被删除）');
        }
        RoleService::update($data);
        return $this->respond($input, $output, 'edit', true, '修改成功');
    }
    //@gen:end execEdit


    //@gen:block execDelete
    /**
     * CLI 软删除命令方法（移至回收站）
     * 类型 12：删除（软删除）
     */
    protected function execDelete(Input $input, Output $output): int
    {
        $id = $input->getArgument('param');
        if (!$id) {
            return $this->respond($input, $output, 'delete', false, '请指定记录ID');
        }
        // 危险操作需 --force 显式确认（与 execHelp 帮助文案一致）
        if (!$input->getOption('force')) {
            return $this->respond($input, $output, 'delete', false, '危险操作需 --force 确认');
        }
        // 主键可为 ULID：`(string) (int) $id` 会先截断再转串（最坏情况变成 "1"），必须直传
        // 接住服务层返回值：空 id / 无匹配行时返回 false，旧写法丢弃返回值无条件报成功＝假成功回执
        // 异常分级（与 admin/api 家族同口径）：业务异常回原因，系统异常只回通用文案（细节进运行日志）
        try {
            $ok = RoleService::delete($id);
        } catch (\RuntimeException $e) {
            // 业务规则失败（唯一冲突 / 密钥库未启用…）：原因可以直接回给调用方
            return $this->respond($input, $output, 'delete', false, $e->getMessage());
        } catch (\Throwable $e) {
            // 系统级异常（SQL / 框架）：细节进运行日志，不回显 SQL 片段给外部调用方
            \think\facade\Log::error('[{static::class}::execDelete] ' . get_class($e) . '：' . $e->getMessage());
            return $this->respond($input, $output, 'delete', false, '操作失败，详情见运行日志');
        }
        return $this->respond($input, $output, 'delete', $ok, $ok ? '已移至回收站' : '未匹配到可删除的记录');
    }
    //@gen:end execDelete


    //@gen:block execRecycle
    /**
     * CLI 回收站列表命令方法
     * 类型 13：回收站列表
     */
    protected function execRecycle(Input $input, Output $output): int
    {
        $params = [];
        $params['page'] = (int) ($input->getOption('page') ?: 1);
        $params['limit'] = (int) ($input->getOption('limit') ?: 20);
        $where = [];
        if ($input->getOption('name')) {
            $where[] = ['name', 'like', '%' . $input->getOption('name') . '%'];
        }
        if ($input->getOption('status') !== null) {
            $where[] = ['status', '=', (int) $input->getOption('status')];
        }
        if ($input->getOption('is_sys') !== null) {
            $where[] = ['is_sys', '=', (int) $input->getOption('is_sys')];
        }
        if ($input->getOption('data_scope') !== null) {
            $where[] = ['data_scope', '=', (int) $input->getOption('data_scope')];
        }
        if (!empty($where)) {
            $params['where'] = $where;
        }

        $result = RoleService::recycleList($params);
        $rows = array_map(function($item) {
            $r = $item->toArray();
            return $r;
        }, $result['rows']);
        return $this->respond($input, $output, 'recycle', true, 'ok', [
            'rows'  => $rows,
            'total' => $result['total'],
            'page'  => $params['page'],
            'limit' => $params['limit'],
        ], function() use ($rows, $result, $params, $output) {
            if (empty($rows)) {
                $output->writeln('<info>回收站暂无数据</info>');
                return;
            }
            $this->formatTable(array_keys($rows[0]), $rows, $output);
            $output->writeln(sprintf('共%d 条，当前第%d 页', $result['total'], $params['page']));
        });
    }
    //@gen:end execRecycle


    //@gen:block execRestore
    /**
     * CLI 回收站还原命令方法
     * 类型 15：还原
     */
    protected function execRestore(Input $input, Output $output): int
    {
        $id = $input->getArgument('param');
        if (!$id) {
            return $this->respond($input, $output, 'restore', false, '请指定记录ID');
        }
        // 主键可为 ULID：`(string) (int) $id` 会先截断再转串（最坏情况变成 "1"），必须直传
        // 接住服务层返回值：无匹配行时返回 false，旧写法丢弃返回值无条件报成功＝假成功回执
        // 异常分级（与 admin/api 家族同口径）：业务异常回原因，系统异常只回通用文案（细节进运行日志）
        try {
            $ok = RoleService::restore($id);
        } catch (\RuntimeException $e) {
            // 业务规则失败（唯一冲突 / 密钥库未启用…）：原因可以直接回给调用方
            return $this->respond($input, $output, 'restore', false, $e->getMessage());
        } catch (\Throwable $e) {
            // 系统级异常（SQL / 框架）：细节进运行日志，不回显 SQL 片段给外部调用方
            \think\facade\Log::error('[{static::class}::execRestore] ' . get_class($e) . '：' . $e->getMessage());
            return $this->respond($input, $output, 'restore', false, '操作失败，详情见运行日志');
        }
        return $this->respond($input, $output, 'restore', $ok, $ok ? '还原成功' : '未匹配到可还原的记录');
    }
    //@gen:end execRestore


    //@gen:block execRemove
    /**
     * CLI 硬删除命令方法（直接物理删除）
     * 类型 4：移除
     */
    protected function execRemove(Input $input, Output $output): int
    {
        $id = $input->getArgument('param');
        if (!$id) {
            return $this->respond($input, $output, 'remove', false, '请指定记录ID');
        }
        // 危险操作需 --force 显式确认（与 execHelp 帮助文案一致）
        if (!$input->getOption('force')) {
            return $this->respond($input, $output, 'remove', false, '危险操作需 --force 确认');
        }
        // 主键可为 ULID：`(string) (int) $id` 会先截断再转串（最坏情况变成 "1"），必须直传
        //
        // 2026-10-05 收口（与 soft_delete/force_delete 同口径）：接住返回值 —— 无匹配行时
        // 服务层返回 false，旧写法无条件报"已移除"；硬删除**不可逆**，"没删掉却报成功"尤其危险。
        // 异常同样分级：业务异常回原因，系统异常只记日志。
        try {
            $ok = RoleService::forceDelete($id);
        } catch (\RuntimeException $e) {
            return $this->respond($input, $output, 'remove', false, $e->getMessage());
        } catch (\Throwable $e) {
            \think\facade\Log::error('[{static::class}::execRemove] ' . get_class($e) . '：' . $e->getMessage());
            return $this->respond($input, $output, 'remove', false, '操作失败，详情见运行日志');
        }
        return $this->respond($input, $output, 'remove', $ok, $ok ? '已移除' : '未匹配到可移除的记录');
    }
    //@gen:end execRemove


    //@gen:block execPurge
    /**
     * CLI 回收站彻底删除命令方法
     * 类型 14：彻底删除（force_delete）
     */
    protected function execPurge(Input $input, Output $output): int
    {
        $id = $input->getArgument('param');
        if (!$id) {
            return $this->respond($input, $output, 'purge', false, '请指定记录ID');
        }
        // 危险操作需 --force 显式确认（与 execHelp 帮助文案一致）
        if (!$input->getOption('force')) {
            return $this->respond($input, $output, 'purge', false, '危险操作需 --force 确认');
        }
        // 主键可为 ULID：`(string) (int) $id` 会先截断再转串（最坏情况变成 "1"），必须直传
        // 接住服务层返回值：彻底删除不可逆，无匹配行时返回 false 必须如实报失败＝避免假成功回执
        // 异常分级（与 admin/api 家族同口径）：业务异常回原因，系统异常只回通用文案（细节进运行日志）
        try {
            $ok = RoleService::forceDelete($id);
        } catch (\RuntimeException $e) {
            // 业务规则失败（唯一冲突 / 密钥库未启用…）：原因可以直接回给调用方
            return $this->respond($input, $output, 'purge', false, $e->getMessage());
        } catch (\Throwable $e) {
            // 系统级异常（SQL / 框架）：细节进运行日志，不回显 SQL 片段给外部调用方
            \think\facade\Log::error('[{static::class}::execPurge] ' . get_class($e) . '：' . $e->getMessage());
            return $this->respond($input, $output, 'purge', false, '操作失败，详情见运行日志');
        }
        return $this->respond($input, $output, 'purge', $ok, $ok ? '已彻底删除' : '未匹配到可彻底删除的记录');
    }
    //@gen:end execPurge
    //@gen:block custom_methods
    //@gen:end custom_methods
}
