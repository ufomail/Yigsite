<?php

namespace app\admin\controller;

use think\facade\App;
use think\response\Json;
use think\response\View;
use data\model\UserQuickPref;

class Index extends Admin
{
	/**
	 * 后台主页面：加载左侧菜单树并渲染框架视图
	 */
	public function index(): View
	{
		$this->view->assign('menus', $this->getSubMenu(0));
		return view('index');
	}

	/**
	 * 欢迎页/控制台展示
	 * 注入登录用户、运行环境、元数据统计（空则隐藏统计区）、快捷入口（每用户可定制）四组数据
	 */
	public function main(): View
	{
		// 业务统计（账号/角色/操作日志，均为平台全局表；单表异常降级为 null，不阻断欢迎页）
		$counts = $this->dashboardCounts();
		// 快捷入口偏好只取一次：无偏好行 = 未定制 → 回落 quickMenus() 的默认口径；
		// 有偏好行（哪怕清单为空）= 已定制 → 按用户自选与顺序渲染（见 quickEntries 注释）
		$quickPref = $this->quickPrefRow();
		$appDir    = $this->dashboardAppDir();
		// 站群运营报表（2026-12-11）：线索来源转化 + 按站健康分（后者带 5 分钟文件缓存）
		$lead     = \data\service\SiteOpsReport::leadSources(30);
		$health   = \data\service\SiteOpsReport::siteHealth();
		$this->view->assign([
			// 运行环境信息（PHP/ThinkPHP/数据库/服务器等，与具体业务表无关）
			'env'       => $this->dashboardEnv(),
			// 顶部四个关键指标（账号/启用/角色/今日操作），视图按数组遍历渲染
			'kpis'      => $this->dashboardStats($counts),
			// 需要关注：非 0 才成条，全 0 时视图显示"暂无待处理"（不造假 0，见 G5）
			'alerts'    => $this->dashboardAlerts($counts),
			// 近 7 日操作量（末位为今天）
			'trend'     => $this->dashboardTrend($appDir),
			// 最近操作动态（最多 8 条；无数据时视图给空态）
			'recent'    => $this->dashboardRecent($appDir),
			// 有任一指标取不到（null）时给一行说明：视图显示“—”，不把未知伪装成 0（G5）
			'statsNote' => in_array(null, $counts, true) ? '部分统计未接，显示为 —' : '',
			// 快捷入口：本用户自选清单（含标题/图标/完整 URL），点击后由页面脚本按选项卡打开
			'quick'       => $quickPref
				? $this->resolveQuickItems($this->decodeQuickItems($quickPref), $this->quickCatalog())
				: $this->quickMenus(),
			// 是否已定制：视图据此显示「已定制」提示与空态文案
			'quickCustom' => $quickPref !== null,
			// 站群运营报表（2026-12-11）：线索来源转化 + 按站健康分（后者带 5 分钟文件缓存）
			'leadRows'    => $lead['rows'],
			'leadTotal'   => $lead['total'],
			'leadSince'   => $lead['since'],
			'healthSummary' => $health['summary'],
			'healthSites' => array_slice($health['sites'], 0, 6),
			'healthAt'    => $health['generated_at'],
			'healthCached' => !empty($health['cached']),
		]);
		return view('main');
	}

	/**
	 * 默认快捷入口（未定制时）：在候选清单上按「分组轮转」取前 12 个
	 *
	 * 口径变更（2026-11-24）：旧口径只取一级菜单并剔除容器菜单，可多数应用的一级菜单
	 * 全是容器（系统管理/基础资料/采购管理…），实际只剩「系统配置 + 修改密码」两个入口，
	 * 七列宽的面板只放两个块、右侧大半留白。改为在 quickCatalog()（已按权限过滤、已展平）
	 * 上轮转取样：每轮每组各取 1 个 ⇒ 每个模块都有入口露出，最多 12 个。
	 * 已定制用户的清单不走这里（逐字按用户顺序渲染）。
	 */
	protected function quickMenus(int $limit = 12): array
	{
		$groups = [];
		foreach ($this->quickCatalog() as $one) {
			$key = (string) ($one['group'] ?? '');
			$groups[$key === '' ? '一级菜单' : $key][] = $one;
		}
		$out  = [];
		$keys = array_keys($groups);
		while (count($out) < $limit && $keys) {
			$picked = false;
			foreach ($keys as $key) {
				if (empty($groups[$key])) {
					continue;
				}
				$out[] = array_shift($groups[$key]);
				$picked = true;
				if (count($out) >= $limit) {
					break;
				}
			}
			if (!$picked) {
				break;
			}
		}
		return $out;
	}

	/**
	 * ============ 我的快捷入口（每用户自定义，2026-09-30 新增） ============
	 *
	 * 背景：原「快捷入口」直接渲染左侧一级菜单，所有用户看到同一套且无法调整；
	 * 本特性把入口清单改为**按用户**存储与解析（cd_user_quick_pref，user_id + app_id 唯一）。
	 *
	 * 设计口径（与列偏好 ColumnPref / cd_user_column_pref 同源）：
	 *   · 只存「选了哪些入口 + 顺序」，菜单标题/图标/URL 每次按元数据实时解析
	 *     → 菜单改名、改地址、被删除、权限被回收后自动容错，不会留下死配置；
	 *   · 未定制（无偏好行）→ 逐字回落 quickMenus() 的旧口径（零回归）；
	 *   · 已定制（有偏好行，哪怕清单为空）→ 按用户清单渲染，空清单就是空面板（不回落）；
	 *   · 候选范围 = 当前应用内**当前用户有权限**的全部菜单（含二级/三级叶子与外链菜单），
	 *     权限过滤复用 getSubMenu()（与左侧菜单同一闸门，见 docs/admin-app-design.md §2.3）；
	 *   · 允许自填外链（仅 http/https），标题/图标落库前白名单清洗，挡 javascript:/data: 等危险协议。
	 *
	 * 落点：欢迎页「快捷入口」面板右上「定制」按钮 → layer 弹窗（勾选 + 排序 + 外链），
	 *      三个接口走本控制器的 quickOptions / quickSave / quickReset
	 *      （前两者已在 Admin 基类的个人偏好放行清单中放行，否则普通角色会被节点校验拦下）。
	 */

	/**
	 * 列表清单上限（防御性：避免单用户写入超长偏好把欢迎页拖慢）
	 */
	protected function quickMax(): int
	{
		return 30;
	}

	/**
	 * 当前登录用户主键（按应用登录配置的 login_pk 读取会话；主键可为 int 或 ULID）
	 */
	protected function quickUserId(): string
	{
		$cfg = app_login_cfg();
		// 主键可为 int 自增或 CHAR(26) ULID（2026-09-24）：统一按字符串返回，不得 (int) 强转
		return (string) session('admin.' . $cfg['login_pk']);
	}

	/**
	 * 读取当前用户在本应用的偏好行（未定制返回 null）
	 */
	protected function quickPrefRow(): ?UserQuickPref
	{
		$userId = $this->quickUserId();
		if ($userId === '') {
			return null;
		}
		return UserQuickPref::where('user_id', $userId)
			->where('app_id', (string) current_app_id())
			->find();
	}

	/**
	 * 偏好行 → 原始清单数组（结构见 encodeQuickItems 的产出）
	 */
	protected function decodeQuickItems(UserQuickPref $row): array
	{
		if (empty($row->pref)) {
			return [];
		}
		$decoded = json_decode((string) $row->pref, true);
		$items   = is_array($decoded) ? ($decoded['items'] ?? []) : [];
		return is_array($items) ? $items : [];
	}

	/**
	 * 候选入口清单：当前用户有权限的菜单（扁平化，附所属分组标题）
	 * 分组口径：一级菜单自身可打开时 group=''（前端显示为「一级菜单」），
	 *          子级统一归到**顶层父级**标题下（三级及更深不再加长分组名）。
	 */
	protected function quickCatalog(): array
	{
		$flat = [];
		foreach ($this->getSubMenu(0) as $item) {
			$this->collectQuickNode($item, '', $flat);
		}

		// 去重：同一 menu_id 只保留首见（父级可打开且子级也展开时可能重复出现）
		$seen = [];
		$out  = [];
		foreach ($flat as $one) {
			$key = (string) $one['menu_id'];
			if ($key === '' || isset($seen[$key])) {
				continue;
			}
			$seen[$key] = true;
			$out[]      = $one;
		}
		return $out;
	}

	/**
	 * 递归收集候选节点（容器菜单只作分组，自身不进候选）
	 */
	protected function collectQuickNode(array $item, string $group, array &$out): void
	{
		$children = (array) ($item['sub'] ?? []);
		$url      = (string) ($item['url'] ?? '');
		// 「可打开」口径与 quickMenus() 同源：有权限节点，或本身无子级（外链菜单）；
		// 纯容器（无节点但有子级）只作分组标题，自身不给落点
		$openable = ($item['node'] ?? '') !== '' || !$children;
		// 排除 controller_name='-' 的兜底坏链（形如 /{应用}/-/index.html，2026-09-11 实测）
		// 排除系统级「修改密码」（2026-12-02）：页头与侧栏「系统管理」都已提供，放进快捷入口
		// 只是重复占位（默认轮转还会把它挤进前 12，占掉一个业务入口的位置）。
		// 用**落点 URL** 判定而不是标题：标题会被改名/多语言化，`Base/password` 是稳定锚点。
		$isSystemOnly = str_contains($url, 'Base/password');
		if ($openable && $url !== '' && !str_contains($url, '/-/') && !$isSystemOnly) {
			$out[] = [
				'menu_id' => (string) ($item['menu_id'] ?? ''),
				'title'   => (string) ($item['title'] ?? ''),
				'icon'    => (string) ($item['icon'] ?? 'fa fa-clone'),
				'url'     => $url,
				'group'   => $group,
			];
		}

		$next = $group !== '' ? $group : (string) ($item['title'] ?? '');
		foreach ($children as $child) {
			$this->collectQuickNode($child, $next, $out);
		}
	}

	/**
	 * 用户清单 → 渲染用入口清单
	 *
	 * 逐项按当前元数据/权限实时解析：菜单已删、已回收权限、坏链一律**静默跳过**
	 * （宁可少一个入口，也不生成点不开的卡片）。
	 */
	protected function resolveQuickItems(array $items, array $catalog): array
	{
		$map = [];
		foreach ($catalog as $one) {
			$map[(string) $one['menu_id']] = $one;
		}

		$out = [];
		foreach ($items as $raw) {
			if (!is_array($raw)) {
				continue;
			}
			if (($raw['type'] ?? 'menu') === 'link') {
				$link = $this->normalizeQuickLink($raw);
				if ($link !== null) {
					$out[] = $link;
				}
				continue;
			}
			$mid = (string) ($raw['menu_id'] ?? '');
			if ($mid === '' || !isset($map[$mid])) {
				continue;
			}
			$one   = $map[$mid];
			$out[] = [
				'title'        => $one['title'],
				'icon'         => $one['icon'],
				'url'          => $one['url'],
				// 与 getSubMenu() 的形态字段对齐（视图/脚本按统一结构消费）
				'openMode'     => 'tab',
				'dialogWidth'  => '',
				'dialogHeight' => '',
			];
		}
		return $out;
	}

	/**
	 * 外链项清洗（仅 http/https；标题截断 20 字；图标白名单）
	 * 失败返回 null（调用方跳过该项）
	 */
	protected function normalizeQuickLink(array $raw): ?array
	{
		$title = trim((string) ($raw['title'] ?? ''));
		$url   = trim((string) ($raw['url'] ?? ''));
		if ($title === '' || $url === '') {
			return null;
		}
		// 协议白名单：用户自填项必须挡掉 javascript:/data:/vbscript: 等可执行协议
		if (!preg_match('#^https?://#i', $url)) {
			return null;
		}
		return [
			'title'        => mb_substr($title, 0, 20),
			'icon'         => $this->cleanQuickIcon((string) ($raw['icon'] ?? '')),
			'url'          => mb_substr($url, 0, 500),
			'openMode'     => 'tab',
			'dialogWidth'  => '',
			'dialogHeight' => '',
		];
	}

	/**
	 * 图标类名清洗：只允许 font-awesome 类名，非法值回落 fa fa-link
	 */
	protected function cleanQuickIcon(string $icon): string
	{
		$icon = trim($icon);
		return preg_match('/^fa[a-z0-9\- ]{0,30}$/i', $icon) ? $icon : 'fa fa-link';
	}

	/**
	 * 提交清单 → 存储清单（越权闸门 + 去重 + 截断）
	 *
	 * 越权闸门：menu 项只接受 quickCatalog() 里的 menu_id —— 该清单已按会话权限过滤，
	 * 故普通用户无法通过改包把"没权限的菜单"塞进自己的快捷入口。
	 */
	protected function encodeQuickItems(array $raw): array
	{
		$known = [];
		foreach ($this->quickCatalog() as $one) {
			$known[(string) $one['menu_id']] = true;
		}

		$out  = [];
		$seen = [];
		foreach ($raw as $item) {
			if (!is_array($item)) {
				continue;
			}
			if (($item['type'] ?? 'menu') === 'link') {
				$link = $this->normalizeQuickLink($item);
				if ($link === null) {
					continue;
				}
				$key = 'u:' . $link['url'];
				if (isset($seen[$key])) {
					continue;
				}
				$seen[$key] = true;
				$out[]      = ['type' => 'link', 'title' => $link['title'], 'url' => $link['url'], 'icon' => $link['icon']];
				continue;
			}
			$mid = (string) ($item['menu_id'] ?? '');
			if ($mid === '' || !isset($known[$mid])) {
				continue;
			}
			$key = 'm:' . $mid;
			if (isset($seen[$key])) {
				continue;
			}
			$seen[$key] = true;
			$out[]      = ['type' => 'menu', 'menu_id' => $mid];
		}
		return array_slice($out, 0, $this->quickMax());
	}

	/**
	 * 定制弹窗数据：候选清单 + 当前已选（未定制时以「当前默认生效的一级菜单」预填）
	 */
	public function quickOptions(): Json
	{
		$userId = $this->quickUserId();
		if ($userId === '') {
			return json(['status' => '01', 'msg' => '登录信息失效']);
		}

		$catalog = $this->quickCatalog();
		$row     = $this->quickPrefRow();
		if ($row !== null) {
			$items = $this->decodeQuickItems($row);
		} else {
			// 未定制：以当前默认口径（一级菜单）预填，用户在此基础上增减；
			// 过滤掉不在候选里的项（容器坏链），避免出现"选了但没有标题"的幽灵条目
			$known = [];
			foreach ($catalog as $one) {
				$known[(string) $one['menu_id']] = true;
			}
			$items = [];
			foreach ($this->quickMenus() as $one) {
				$mid = (string) ($one['menu_id'] ?? '');
				if ($mid !== '' && isset($known[$mid])) {
					$items[] = ['type' => 'menu', 'menu_id' => $mid];
				}
			}
		}

		return json([
			'status' => '00',
			'data'   => [
				'catalog' => $catalog,
				'items'   => $items,
				'max'     => $this->quickMax(),
				'custom'  => $row !== null,
			],
		]);
	}

	/**
	 * 保存我的快捷入口（全量覆盖；user_id 取会话，不信任客户端传参）
	 */
	public function quickSave(): Json
	{
		$userId = $this->quickUserId();
		if ($userId === '') {
			return json(['status' => '01', 'msg' => '登录信息失效']);
		}

		$raw = $this->request->post('items', '');
		// 全局输入过滤 html_in（app/Request.php 的 $filter=['html_in']）会把 JSON 文本里的
		// 双引号转成 &quot; 实体，直接 json_decode 必然失败（实测报"提交数据格式不正确"）；
		// 必须先 html_out 还原原文——与 type35 JSON 字段的控制器通道同源做法
		//（见 app/sys/controller/Interop/Api.php 的 test_params 还原注释）。
		$decoded = is_array($raw) ? $raw : json_decode(html_out((string) $raw), true);
		if (!is_array($decoded)) {
			return json(['status' => '01', 'msg' => '提交数据格式不正确']);
		}

		$items = $this->encodeQuickItems($decoded);
		$pref  = json_encode(['items' => $items], JSON_UNESCAPED_UNICODE);
		$row   = $this->quickPrefRow();
		if ($row !== null) {
			$row->save(['pref' => $pref, 'update_time' => time()]);
		} else {
			UserQuickPref::create([
				'user_id'     => $userId,
				// 每应用一份偏好（sys / admin / layadmin 的菜单树互不相同）
				'app_id'      => (string) current_app_id(),
				'pref'        => $pref,
				'update_time' => time(),
			]);
		}

		return json([
			'status' => '00',
			'msg'    => '已保存快捷入口（' . count($items) . ' 项）',
			'data'   => ['count' => count($items)],
		]);
	}

	/**
	 * 恢复默认快捷入口（物理删除偏好行 → 回落到「一级菜单」口径）
	 *
	 * 物理删除而非软删：pref 属配置数据，且表上有 (user_id, app_id) 唯一索引，
	 * 留软删残行会让同一用户再次保存时撞唯一键。
	 */
	public function quickReset(): Json
	{
		$userId = $this->quickUserId();
		if ($userId === '') {
			return json(['status' => '01', 'msg' => '登录信息失效']);
		}

		$row = $this->quickPrefRow();
		if ($row !== null) {
			$row->force()->delete();
		}

		return json(['status' => '00', 'msg' => '已恢复默认快捷入口']);
	}

	/**
	 * 业务统计取数（账号 / 角色 / 操作日志）
	 * 账号与日志是平台全局表；日志按应用名过滤（admin 占位符建应用时替换为 app_dir）。
	 * 任一表异常（缺表/连接失败）保持已取到的部分结果，不阻断欢迎页。
	 */
	protected function dashboardCounts(): array
	{
		// 单指标失败降级为 null（而不是 0）：视图显示“—”，避免把“取不到/未接”伪装成 0（G5）
		$safe = static function (callable $fn) {
			try { return (int) $fn(); } catch (\Throwable $e) { return null; }
		};

		// 站点运营口径（2026-12-02）：欢迎页不再展示“账号/角色/日志”，改为站点、内容、询盘。
		// 2026-12-02 追加行级数据权限：非超管只统计自己站点/内容/询盘。
		$sites        = $safe(fn() => $this->scopeQuery(\data\model\Site::where('status', '>=', 0), 'owner_id')->count());
		$sitesActive  = $safe(fn() => $this->scopeQuery(\data\model\Site::where('status', 1), 'owner_id')->count());
		$contents     = $safe(fn() => $this->scopeQuery(\data\model\SiteContent::where('status', 1), 'owner_id')->count());
		$leadsToday   = $safe(fn() => $this->scopeQuery(\data\model\SiteFormEntry::where('create_time', '>=', strtotime('today')), 'site_owner_id')->count());
		$leadsPending = $safe(fn() => $this->scopeQuery(\data\model\SiteFormEntry::where('status', 0), 'site_owner_id')->count());
		$leads7       = $safe(fn() => $this->scopeQuery(\data\model\SiteFormEntry::where('create_time', '>=', strtotime('today') - 6 * 86400), 'site_owner_id')->count());

		// 到期：已过期 / 30 天内到期（expire_at 为空 = 长期有效，不参与）
		$now       = date('Y-m-d H:i:s');
		$expired   = $safe(fn() => $this->scopeQuery(\data\model\Site::whereNotNull('expire_at')->where('expire_at', '<', $now), 'owner_id')->count());
		$expiring  = $safe(fn() => $this->scopeQuery(\data\model\Site::whereNotNull('expire_at')->whereBetween('expire_at', [$now, date('Y-m-d H:i:s', strtotime('+30 days'))]), 'owner_id')->count());

		return [
			'sites'          => $sites,
			'sites_active'   => $sitesActive,
			'contents'       => $contents,
			'leads_today'    => $leadsToday,
			'leads_pending'  => $leadsPending,
			'leads_7'        => $leads7,
			'expired'        => $expired,
			'expiring'       => $expiring,
		];
	}

	/**
	 * 给查询追加行级数据权限（owner 版）
	 *
	 * data_scope_where() 的返回值有三种：null（不限）/ 数组（= 用户或租户）/ Raw（本角色子查询）。
	 * 这里统一收口，避免每个统计各写一遍分支。
	 *
	 * @param mixed  $query
	 * @param string $field 归属列（站点/内容用 owner_id；线索用 site_owner_id）
	 * @return mixed
	 */
	protected function scopeQuery($query, string $field)
	{
		$scope = data_scope_where($field);
		if (is_array($scope)) {
			$query->where($scope[0], $scope[1], $scope[2]);
		} elseif ($scope !== null) {
			$query->whereRaw((string) $scope);
		}

		return $query;
	}

	/**
	 * 当前应用目录（cd_log.application_name 口径）
	 * 统计、近 7 日趋势、最近动态三处共用；缺表/异常回落空串（不阻断欢迎页）
	 */
	protected function dashboardAppDir(): string
	{
		try {
			return (string) \data\model\Application::where('app_id', current_app_id())->value('app_dir');
		} catch (\Throwable $e) {
			return '';
		}
	}

	/**
	 * 元数据索引：控制器名（小写、点分隔）→ 菜单标题 + 站内地址
	 *
	 * 两个用途：
	 *   ① KPI 落点改为**按菜单实时解析**——旧版硬编码 System.User / Ops.Log 这类跨应用地址，
	 *      在没有 System/Ops 控制器的应用里是死链（点了 404，属 R2 无效入口）；
	 *   ② 最近动态把 cd_log.controller_name（Base.Stock）还原成菜单标题（实时库存），
	 *      不向用户暴露英文控制器名。
	 */
	protected function dashboardMenuIndex(): array
	{
		static $cache = null;
		if ($cache !== null) {
			return $cache;
		}
		$cache = [];
		try {
			$rows = \think\facade\Db::name('menu')
				->where(['app_id' => current_app_id(), 'status' => 1])
				->whereNull('delete_time')
				->field('title,controller_name')
				->order('sortid asc')
				->select()->toArray();
		} catch (\Throwable $e) {
			return $cache;
		}
		$app = app('http')->getName();
		foreach ($rows as $row) {
			$raw = (string) ($row['controller_name'] ?? '');
			$ctl = strtolower(str_replace('/', '.', $raw));
			// 容器菜单（'-'）与无控制器行的外链没有可落点，不进索引
			if ($ctl === '' || $ctl === '-' || isset($cache[$ctl])) {
				continue;
			}
			$cache[$ctl] = [
				'title' => (string) ($row['title'] ?? ''),
				'url'   => url($app . '/' . str_replace('/', '.', $raw) . '/index'),
			];
		}
		return $cache;
	}

	/**
	 * 顶部关键指标（视图按数组遍历：label/value/url/hint/tone）
	 * url 为空 = 没有合法落点，视图渲染成纯文本（不造死链）
	 * tone = 指标身份色（users/active/roles/ops），只用于区分「这属于哪一族指标」，
	 *        不复用「需要关注」的 warn/danger 状态色（颜色各有角色，见 gtsys-color 约定）
	 */
	protected function dashboardStats(array $c): array
	{
		// null（该指标取数失败）→ “—”，不显示 0（G5：不造假 0）
		$v    = static fn($x) => $x === null ? '—' : (string) $x;
		$menu = $this->dashboardMenuIndex();
		$url  = static fn(string $ctl): string => (string) ($menu[$ctl]['url'] ?? '');
		return [
			['label' => '站点总数', 'value' => $v($c['sites']),         'url' => $url('site'),          'hint' => '进入站点管理',           'tone' => 'users'],
			['label' => '已发布内容', 'value' => $v($c['contents']),    'url' => $url('sitecontent'),   'hint' => '进入内容管理',           'tone' => 'active'],
			['label' => '今日询盘', 'value' => $v($c['leads_today']),   'url' => $url('siteformentry'), 'hint' => '今天收到的表单线索',     'tone' => 'roles'],
			['label' => '待处理询盘', 'value' => $v($c['leads_pending']), 'url' => $url('siteformentry'), 'hint' => '状态仍为“待处理”的线索', 'tone' => 'ops'],
		];
	}

	/**
	 * 需要关注（只收非 0 项；全 0 时视图给"暂无待处理"空态）
	 *
	 * 色调只表达**健康度**：danger=已出错 / warn=需处理 / muted=知会。
	 * 旧版按"第几张卡"分配颜色（今日操作染成危险红），颜色在描述位置而不是状态，已废弃。
	 */
	protected function dashboardAlerts(array $c): array
	{
		$out      = [];
		$menu     = $this->dashboardMenuIndex();
		$siteUrl  = (string) ($menu['site']['url'] ?? '');
		$leadUrl  = (string) ($menu['siteformentry']['url'] ?? '');

		if (($c['leads_pending'] ?? null) !== null && $c['leads_pending'] > 0) {
			$out[] = ['tone' => 'warn', 'label' => '待处理询盘', 'value' => (string) $c['leads_pending'], 'unit' => '条', 'note' => '超过 24 小时未联系的线索容易被抢走', 'url' => $leadUrl];
		}
		if (($c['expiring'] ?? null) !== null && $c['expiring'] > 0) {
			$out[] = ['tone' => 'warn', 'label' => '30 天内到期', 'value' => (string) $c['expiring'], 'unit' => '个站', 'note' => '到期次日起前台返回 404，记得提前续费', 'url' => $siteUrl];
		}
		if (($c['expired'] ?? null) !== null && $c['expired'] > 0) {
			$out[] = ['tone' => 'danger', 'label' => '已过期站点', 'value' => (string) $c['expired'], 'unit' => '个站', 'note' => '这些站点前台已停止访问', 'url' => $siteUrl];
		}
		$err = $this->dashboardErrorCount();
		if ($err > 0) {
			$out[] = ['tone' => 'danger', 'label' => '今日异常请求', 'value' => (string) $err, 'unit' => '条', 'note' => '请求报错已记入操作日志', 'url' => ''];
		}
		return $out;
	}

	/**
	 * 今日有异常信息的日志条数（cd_log.errmsg 非空）；取不到按 0 处理并静默
	 */
	protected function dashboardErrorCount(): int
	{
		$appDir = $this->dashboardAppDir();
		if ($appDir === '') {
			return 0;
		}
		try {
			return (int) \data\model\Log::where('application_name', $appDir)
				->where('create_time', '>=', strtotime('today'))
				->whereNotNull('errmsg')
				->where('errmsg', '<>', '')
				->count();
		} catch (\Throwable $e) {
			return 0;
		}
	}

	/**
	 * 近 7 日操作量（末位为今天）
	 *
	 * 逐日 count 而不是"取全量行再在 PHP 里聚合"：cd_log 是全局表，单应用 7 天也可能上万行；
	 * 逐日 count 在 MySQL / SQLite 下行为一致（不写 FROM_UNIXTIME 这类方言函数）。
	 * pct 为柱高百分比：非 0 最低 6%，0 值不画柱（视图只留基线），不把"没数据"画成"有数据"。
	 */
	protected function dashboardTrend(string $appDir): array
	{
		$out  = [];
		$max  = 0;
		$week = ['日', '一', '二', '三', '四', '五', '六'];
		for ($i = 6; $i >= 0; $i--) {
			$dayStart = strtotime('today') - $i * 86400;
			$count    = 0;
			try {
				// 2026-12-02：趋势口径由“操作日志”改为“询盘”，直接回答“网站有没有带来客户”
				$count = (int) $this->scopeQuery(
					\data\model\SiteFormEntry::whereBetween('create_time', [$dayStart, $dayStart + 86399]),
					'site_owner_id'
				)->count();
			} catch (\Throwable $e) {
				$count = 0;
			}
			$out[] = [
				'date'  => date('m-d', $dayStart),
				'label' => $week[(int) date('w', $dayStart)],
				'count' => $count,
				'today' => $i === 0,
			];
			$max = max($max, $count);
		}
		foreach ($out as &$one) {
			$one['pct'] = ($max > 0 && $one['count'] > 0) ? max(6, (int) round($one['count'] * 100 / $max)) : 0;
		}
		unset($one);
		return $out;
	}

	/**
	 * 最近操作动态（最多 8 条）
	 *
	 * 只收"业务动作"：cd_log 里有大量 ColumnPref/get、chartXxx、checkUnique 这类技术轮询，
	 * 原样铺开就是噪音。口径 = 动作白名单（动词 + 色调）；目标名按菜单标题回填，
	 * 菜单已删或非菜单控制器一律跳过——宁缺，也不把 Base.Stock 这种英文名露给用户。
	 */
	protected function dashboardRecent(string $appDir): array
	{
		try {
			// 2026-12-02：由“操作日志流水”改为“最新询盘”，让首页回答“谁在咨询”。
			$rows = $this->scopeQuery(
				\data\model\SiteFormEntry::field('id,site_id,name,phone,form_key,status,create_time,utm_source'),
				'site_owner_id'
			)->order('id desc')
				->limit(8)
				->select()->toArray();
		} catch (\Throwable $e) {
			return [];
		}
		if ($rows === []) {
			return [];
		}

		$siteNames = [];
		try {
			$ids = array_values(array_unique(array_map(static fn($r) => (int) $r['site_id'], $rows)));
			$siteNames = \data\model\Site::whereIn('id', $ids)->column('name', 'id');
		} catch (\Throwable $e) {
			$siteNames = [];
		}

		$menu    = $this->dashboardMenuIndex();
		$leadUrl = (string) ($menu['siteformentry']['url'] ?? '');
		$out     = [];
		foreach ($rows as $row) {
			$raw = $row['create_time'] ?? 0;
			$ts  = is_numeric($raw) ? (int) $raw : (int) strtotime((string) $raw);
			$isToday = $ts > 0 && date('Y-m-d', $ts) === date('Y-m-d');
			$name    = trim((string) ($row['name'] ?? ''));
			$phone   = trim((string) ($row['phone'] ?? ''));
			$pending = (int) ($row['status'] ?? 0) === 0;

			$out[] = [
				'stamp'  => $ts > 0 ? ($isToday ? date('H:i', $ts) : date('m-d', $ts)) : '',
				'today'  => $isToday,
				'verb'   => $pending ? '待跟进' : '已联系',
				'tone'   => $pending ? 'in' : 'chg',
				'target' => ($name !== '' ? $name : '访客') . ($phone !== '' ? '（' . $phone . '）' : ''),
				'url'    => $leadUrl,
				'user'   => (string) ($siteNames[(int) $row['site_id']] ?? ''),
			];
		}

		return $out;
	}

	/**
	 * 收集运行环境信息，供欢迎页“运行环境”面板展示
	 */
	protected function dashboardEnv(): array
	{
		$default = (string) config('database.default');
		// 连接信息统一走 base\DataSource（连接名非法时不会静默丢前缀，见 DataSourceUsageGuardTest）
		$conn    = \base\DataSource::configOf($default);
		$driver  = \base\DataSource::driver($default);
		$dbName  = $driver === 'sqlite'
			? 'SQLite 文件库'
			: (string) ($conn['database'] ?? $default);

		return [
			// 站点名优先用应用配置 ui_site_title（新应用否则会把平台默认名"代码生成器管理后台"
			// 显示给客户；2026-11-18 真机评审发现），缺省才回落到全局 base.site_title
			'site_title'    => (string) (app_cfg(null, 'ui_site_title', '') ?: config('base.site_title')),
			'platform'      => \app\BaseController::VERSION, // 平台版本（app/BaseController）
			'php_version'   => PHP_VERSION,
			'think_version' => App::version(),
			'os'            => php_uname('s') . ' ' . php_uname('r'),
			'server'        => $_SERVER['SERVER_SOFTWARE'] ?? (PHP_SAPI . ' / ' . PHP_OS),
			'db_type'       => $default,
			'db_driver'     => $driver,
			'db_name'       => $dbName,
			'upload_max'    => ini_get('upload_max_filesize') ?: ((string) config('base.file_size') . 'M'),
			'week'          => '星期' . ['日', '一', '二', '三', '四', '五', '六'][(int) date('w')],
		];
	}

	/**
	 * 递归获取指定父级下的子菜单列表（含 URL、图标与权限节点）
	 *
	 * 权限规则：超管（is_super 或 role_id 含超管角色）可见全部；其余角色按
	 * session('admin.nodes') 节点白名单过滤；有子菜单但子级全被过滤时
	 * 父级整块隐藏（避免"点不进去的空壳"）。节点串统一由 menu_node() 构造，
	 * 与 Admin::initialize() 的后端校验同源（见 docs/admin-app-design.md §2.3）。
	 */
	public function getSubMenu($pid): array
	{
		// app_id 不写死（2026-09-24 ULID 迁移）：cd_application.app_id 已是 CHAR(26)；
		// current_app_id() 按 app_dir 反查，int/ULID 均透传。
		// ⚠️ 变量名不得含裸 `01M83HT3C57PG42K98B4WZWTPV` 子串：建应用时 ApplicationService 会对本文件
		// str_replace('01M83HT3C57PG42K98B4WZWTPV', 主键)，会把 $01M83HT3C57PG42K98B4WZWTPV 误换成非法变量名。
		$curAppId = current_app_id();
		// 软删过滤（2026-10-20）：cd_menu 走 delete_time 软删，而这里用的是 Db 查询（不经过模型
		// SoftDelete），原先只按 status/app_id 过滤 ⇒ 已进回收站的菜单仍会渲染在侧栏与快捷入口。
		$query = \think\facade\Db::name('menu')
			->where(['status' => 1, 'app_id' => $curAppId])
			->whereNull('delete_time');
		// 根级兼容两种主键时代（2026-09-24）：int 库根级 pid=0，ULID 库根级 pid IS NULL
		if ($pid === 0 || $pid === null || $pid === '' || $pid === '0') {
			$query->where(function ($q) {
				$q->whereNull('pid')->whereOr('pid', 0)->whereOr('pid', '');
			});
		} else {
			$query->where('pid', $pid);
		}
		$list = $query->order('sortid asc')
			->select()
			->toArray();

		if (!$list) {
			return [];
		}

		// 权限上下文：超管全通过；普通角色按节点白名单
		$app     = app('http')->getName();
		$isSuper = (bool) session('admin.is_super') || role_is_super(session('admin.role_ids'));
		$nodes   = session('admin.nodes') ?? [];

		$menus = [];
		foreach ($list as $val) {
			$node = menu_node($val, $app);

			// 无可推导节点的菜单（外链）跟随登录态显示；其余按节点白名单过滤
			if (!$isSuper && $node !== '' && !in_array($node, $nodes, true)) {
				continue;
			}

			// 子级 pid 恒为主键值（非根级），无需根兼容分支
			// 子级查询同源：同样排除软删，否则「父级已删、子级仍在」时树会缺父不断/串层
			$sublist = \think\facade\Db::name('menu')
				->where(['status' => 1, 'app_id' => $curAppId, 'pid' => $val['menu_id']])
				->whereNull('delete_time')
				->order('sortid asc')
				->select()
				->toArray();

			$sub = $sublist ? $this->getSubMenu($val['menu_id']) : [];
			// 纯容器菜单（无可推导节点）子级全部无权限时不渲染；
			// 父级自身持有节点权限时即使子级为空也保留（如只授权"菜单管理 index"）
			if ($sublist && !$sub && $node === '') {
				continue;
			}

						// 跳转链接的**形态前缀**解析（2026-09-21）：与 cell_click_url 同源语法 ——
			//   dialog[:宽,高]:路径 → 点击弹窗（视图打 data-open-mode，前端 contabs.js 走 layer）
			//   http(s):// 开头      → 外链（原样 href，浏览器新标签）
			//   其余                 → 站内路径（顶部选项卡）
			// 不解析的后果（实测）：`dialog[900px,100%]:Table/index` 会被 url() 当成路径的一部分，
			// 产出畸形 href `/dialog[900px,100%]:Table/index.html?…`（必然 404）；
			// 形态语法见 docs/cd_field-cell-click-design.md §3
			$linkRaw  = (string) ($val['url'] ?? '');
			$openMode = 'tab';
			$dlgW     = '';
			$dlgH     = '';
			if (preg_match('/^dialog(?:\[([^,\]]*),([^\]]*)\])?:(.*)$/s', $linkRaw, $pm)) {
				$openMode = 'dialog';
				$dlgW     = trim($pm[1]);
				$dlgH     = trim($pm[2]);
				$linkRaw  = trim($pm[3]);
			}

			$item = [
				// 菜单主键（2026-09-30 新增，供快捷入口定制按 menu_id 存储用户选择）：
				// cd_menu.menu_id 已是 CHAR(26) ULID，一律按字符串透传，禁止 (int) 强转
				//（强转会把 '01M38Z…' 截成 1，见 docs/_gtsys-易错点知识库.md §64）
				'menu_id' => (string) $val['menu_id'],
				// 菜单标题直读元数据 cd_menu.title（2026-09-19 起）：app_type=1（sys/admin/train）
				// 按用户口径**不再消费界面词条**，界面恒中文（历史词条表达式缺词条即回退原文，行为逐字一致）。
				'title' => (string) $val['title'],
				// 图标归一（2026-09-18）：兼容只写 'fa-xxx' 的存量菜单数据
				'icon'  => menu_icon_class($val['menu_icon'], 'fa fa-clone'),
				'node'  => $node,
				'url'   => $linkRaw !== ''
					? (str_contains($linkRaw, '://') ? $linkRaw : url($linkRaw))
					: url('admin/' . str_replace('/', '.', $val['controller_name']) . '/index'),
				'openMode'     => $openMode,
				'dialogWidth'  => $dlgW,
				'dialogHeight' => $dlgH,
			];
			if ($sub) {
				$item['sub'] = $sub;
			}
			$menus[] = $item;
		}

		return $menus;
	}
}
