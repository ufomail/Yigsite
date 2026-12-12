<?php
namespace taglib;

use base\DataSource;
use think\template\TagLib;

class FragmentTag extends TagLib
{

    protected $tags = [
        'sql'         => ['attr' => 'query,connect', 'alias' => 'iterate'],
        'relate'     => ['attr' => 'sqlstr', 'level' => 3],
        'query' => ['attr' => 'table,field,num,order,sqlstr,cache', 'level' => 3],
        'page' => ['attr' => 'table,field,num,order,sqlstr,cache', 'level' => 1],
        'input' => ['attr' => 'id,name,hidden,readonly,onclick,style', 'close' => 0],
        // 字段值→标签翻译：{label table="cd_menu" field="status" value="$vo.status" /}
        // menu_id（可选，2026-09-22）：精确定位本菜单的字段定义，缺省保持旧行为（见 tagLabel 注释）
        // sql（可选，2026-09-22）：生成期传入 cd_field.sql 原文，编译期切段（支持 `'.expr.'` 内嵌表达式）
        // connect（可选，2026-10-05）：字段 SQL 数据源所属连接（缺省=默认连接）。
        //   未声明时标签属性取不到值 → 恒走默认连接，多库下会从**错误的库**取选项（见 tagLabel 注释）
        // plain（可选，2026-11-24）：**只输出纯文本**。用于 HTML 属性位置（如 t17 表单的
        //   `<input value="{label …}">`）—— 本标签自 2026-11-18 起输出带色 `<span>`，
        //   嵌进属性会在第一个双引号处截断 value（实测 /sys/Menu/update「关联数据表」显示 `<span class=`）
        'label' => ['attr' => 'menu_id,table,field,value,sql,connect,cache,plain', 'close' => 0],
        // 按字段类型渲染展示值：{show table="cd_menu" field="status" value="$vo.status" /}
        'show' => ['attr' => 'menu_id,table,field,value,type,config,cache', 'close' => 0],
        // 渲染下拉选项：{options table="cd_menu" field="status" selected="$vo.status" /}
        'options' => ['attr' => 'menu_id,table,field,selected,sql,cache', 'close' => 0],
        // 元配置源下拉选项（cd_field config=@meta:* 的运行时渲染，方案 A）：
        // {metaOptions key="field_type" selected="$info.type" /}
        // 注：标签名在 TP 编译时统一小写化映射（tag + 全小写），注册键须为全小写单字；
        // 方法 tagMetaOptions 因 PHP 方法名大小写不敏感可被 'tagmetaoptions' 调用
        'metaoptions' => ['attr' => 'key,selected', 'close' => 0],
        // 元配置源值→名翻译（详情/只读展示）：{metaLabel key="field_type" value="$info.type" /}
        'metalabel' => ['attr' => 'key,value', 'close' => 0],
        // 元配置源列表翻译映射（置于 <script> 内，整体赋 window.FMTMAP[target]）：
        // {metaMap key="field_type" target="type" /}
        'metamap' => ['attr' => 'key,target', 'close' => 0],
    ];

    //元配置源下拉选项（方案 A，见 docs/superpowers/specs/2026-09-08-field-action-option-registry-design.md）
    //config=@meta:<key> 字段在 form/search 等场景运行时输出选项：{metaOptions key="field_type" selected="$info.type" /}
    public function tagMetaOptions($tag, $content)
    {
        $key = (string) ($tag['key'] ?? '');
        $key = preg_replace('/[^A-Za-z0-9_]/', '', $key);
        $selected = $tag['selected'] ?? '';
        if ($selected === '') {
            $selected = "''";
        } elseif (substr($selected, 0, 1) === '$' || substr($selected, 0, 1) === ':') {
            $selected = $this->autoBuildVar($selected);
        } else {
            $selected = "'" . $selected . "'";
        }
        // 空值兜底（2026-10-07 同族加固，与 tagLabel 同因）：$selected 展开可能是 $info['x']
        // 裸键，缺键先兜成空串 —— 下游 renderMetaOptions 带 string 类型约束，null 直接 TypeError
        return "<?php echo renderMetaOptions('{$key}', {$selected} ?? '');?>";
    }

    //元配置源值→显示名（详情/只读等展示）：{metaLabel key="field_type" value="$info.type" /}
    public function tagMetaLabel($tag, $content)
    {
        $key = (string) ($tag['key'] ?? '');
        $key = preg_replace('/[^A-Za-z0-9_]/', '', $key);
        $value = (string) ($tag['value'] ?? "''");
        if ($value !== "''" && (substr($value, 0, 1) === '$' || substr($value, 0, 1) === ':')) {
            $value = $this->autoBuildVar($value);
        } elseif ($value !== "''") {
            $value = "'" . $value . "'";
        }
        // 空值兜底（2026-10-07 同族加固，与 tagLabel 同因）：缺键兜空串，下游 renderMetaValue 对空值返空
        return "<?php echo renderMetaValue('{$key}', {$value} ?? '');?>";
    }

    //元配置源列表翻译映射（置于 <script> 内）：{metaMap key="field_type" target="type" /}
    //整体赋 window.FMTMAP[target]（json_encode 输出，gtsys.js formatter.label/badge 运行时消费）
    public function tagMetaMap($tag, $content)
    {
        $key = (string) ($tag['key'] ?? '');
        $key = preg_replace('/[^A-Za-z0-9_]/', '', $key);
        $target = (string) ($tag['target'] ?? '');
        $target = preg_replace('/[^A-Za-z0-9_]/', '', $target);
        return '<?php $_metaMapJson = json_encode(metaOptionsData(\'' . $key . '\'), JSON_UNESCAPED_UNICODE); ?>'
            . "window.FMTMAP['{$target}'] = <?php echo \$_metaMapJson; ?>;";
    }

    /**
     * 把 {sql} 标签 query 属性编译为 PHP 字符串表达式（2026-09-11 新增）
     *
     * 属性支持两种写法（可混用）：
     *   ① 纯字面 SQL：`SELECT id, name AS name FROM cd_field WHERE type = 'select'`
     *      → 单引号等特殊字符按 PHP 字面量转义，安全入参；
     *   ② 字面 SQL + 内嵌 PHP 表达式：`... and menu_id='.intval($info['menu_id']).' ORDER BY sortid,id`
     *      → 以 `'.` / `.'` 为分隔符，偶数段＝字面量（转义）、奇数段＝PHP 表达式（原样保留），
     *        编译为 `'... and menu_id=' . intval($info['menu_id']) . ' ORDER BY sortid,id'`。
     *
     * 为什么需要切段：历史上的「查 SQL 里有没有点号来决定要不要转引号」启发式，
     * 既治不了含表别名的带引号 SQL（漏网→编译期 ParseError），
     * 又会把内嵌表达式一起转义（→运行期 SQL 拿到字面量、MySQL 1064）。
     * 按分隔符切段后两种写法同时成立。
     *
     * @param string $sql 已做 pre_ 前缀替换的 query 属性原文
     * @return string 可直接嵌入 query(...) 的 PHP 字符串表达式
     */
    private static function compileSqlPhpString(string $sql): string
    {
        // `'.` 或 `.'`（允许两侧空白）为字面量/表达式的分隔符
        $parts = preg_split("/'\s*\.\s*|\s*\.\s*'/", $sql);
        if ($parts === false || count($parts) <= 1) {
            return "'" . addslashes($sql) . "'";
        }
        $segments = [];
        foreach ($parts as $i => $seg) {
            if ($i % 2 === 1) {
                // 奇数段＝内嵌 PHP 表达式：原样保留（勿转义），空段直接丢弃防空表达式语法错误
                $seg = trim($seg);
                if ($seg === '') {
                    continue;
                }
                $segments[] = $seg;
                continue;
            }
            // 偶数段＝字面量 SQL：转义后包单引号
            $segments[] = "'" . addslashes($seg) . "'";
        }
        return $segments ? implode(' . ', $segments) : "''";
    }

	public function tagSql($tag, $content)
    {   
        $result= !empty($tag['result'])?$tag['result']: 'sql';
		preg_match_all('/select(.*)from/iUs',$tag['query'],$all);
		if(!empty($all[1][0])){
			// 2026-09-11：原 explode(',') 会被**函数参数里的逗号**切坏（如 CONCAT(t.title,' (',t.b,')')），
			// 表现为 Undefined array key（把参数片段当成列名/%s 占位）；改为按顶层逗号切分。
			$sqlvalue = self::splitSqlTopLevel($all[1][0]);
		}
		// 连接名归一（2026-10-05）：走 `base\DataSource::resolveName()` 而非裸三元 —— 空串、
		// 默认连接名、带空白三种写法统一落到同一连接；非法连接名在**编译期**显式抛错
		// （原写法取到未声明的名字时，`DataSource::prefix()` 会静默返回空串 → `pre_` 被删成空
		//  → SQL 打到无前缀表上，报出与病根无关的"表不存在"）
		$connect = DataSource::resolveName(trim((string) ($tag['connect'] ?? '')));
		$tag['query'] = str_replace('pre_', DataSource::prefix($connect), $tag['query']);
		// 2026-09-11 二次修复：query 属性支持「字面 SQL + 内嵌 PHP 表达式」两段式混写
		// （历史约定，见 09-07「动作管理表单跨菜单上下文携带」批次），编译见 compileSqlPhpString()。
		// 前两版实现各有缺陷：①「SQL 不含点号才把单引号猜成双引号」对含表别名（t.id）的 SQL 漏网 →
		// 属性里的字符串字面量直接拼进 query('...') → 模板编译期 ParseError（整页 500）；
		// ②「统一 addslashes 整体包单引号」修好了字面量，却把**内嵌表达式转义成文本** →
		// 运行期 SQL 收到字面量 '.intval($info['menu_id']).' → MySQL 1064（整页 500）。
        $data ="\\think\\facade\\Db::connect('".$connect."')->query(".self::compileSqlPhpString($tag['query']).")";
		
        //下面拼接输出语句
        $parsestr  = '<?php $_result=htmlOutList('.$data.',false);';
		$parsestr .= 'if($_result)';
		if(!empty($sqlvalue[2])){
			// 第1/2列允许带 AS 别名（如 "menu_id AS id"）：提取别名作为组树的行键名，
			// 与查询结果键一致（否则匹配失败会回退平铺）。无 AS 保留原名不受影响。
			$colAlias = function ($expr) {
				$expr = trim($expr);
				if (preg_match('/\s+as\s+([a-zA-Z_][a-zA-Z0-9_]*)$/i', $expr, $m)) {
					return $m[1];
				}
				return $expr;
			};
			$sqlvalue[0] = $colAlias($sqlvalue[0]);
			$sqlvalue[1] = $colAlias($sqlvalue[1]);
			$sqlvalue[2] = $colAlias($sqlvalue[2]);
			$fieldConfig = $sqlvalue[0].','.$sqlvalue[2].','.$sqlvalue[1].','.$sqlvalue[1];
			$parsestr .= '$_result = formartList(explode(",","'.$fieldConfig.'"),$_result);';
		}
        $parsestr .= 'foreach($_result as $key=>$'.$result.'):?>';
        $parsestr .= $content;//解析在article标签中的内容
        $parsestr .= '<?php endforeach?>';
        return  $parsestr;
    }

	/**
	 * 按「顶层逗号」切分 SQL 片段（忽略括号内与引号内的逗号）—— tagSql 解析 SELECT 列表用
	 *
	 * 背景（2026-09-11）：原实现用 explode(',') 切 SELECT 列表，遇函数调用即被参数逗号切坏
	 * （如 `CONCAT(t.title, ' (', t.table_name, ')') AS name` → 参数片段被当成第 3 列，
	 * 触发组树分支并报 Undefined array key）。此处深度/引号感知切分让含逗号的表达式可用。
	 *
	 * @param string $sql SELECT 与 FROM 之间的片段
	 * @return string[] 顶层列表达式（已 trim、去空项）
	 */
	private static function splitSqlTopLevel(string $sql): array
	{
		$parts = [];
		$buf   = '';
		$depth = 0;
		$quote = null; // 当前所处引号（' 或 "），null=不在引号内
		$len   = strlen($sql);
		for ($i = 0; $i < $len; $i++) {
			$ch = $sql[$i];
			if ($quote !== null) {
				$buf .= $ch;
				if ($ch === '\\') {                       // 反斜杠转义：连下一个字符一起收
					if ($i + 1 < $len) { $buf .= $sql[++$i]; }
					continue;
				}
				if ($ch === $quote) { $quote = null; }
				continue;
			}
			if ($ch === '\'' || $ch === '"') { $quote = $ch; $buf .= $ch; continue; }
			if ($ch === '(') { $depth++; $buf .= $ch; continue; }
			if ($ch === ')') { $depth = $depth > 0 ? $depth - 1 : 0; $buf .= $ch; continue; }
			if ($ch === ',' && $depth === 0) {
				if (trim($buf) !== '') { $parts[] = trim($buf); }
				$buf = '';
				continue;
			}
			$buf .= $ch;
		}
		if (trim($buf) !== '') { $parts[] = trim($buf); }
		return $parts;
	}
	
	public function tagRelate($tag, $content)
    {   
        $result= !empty($tag['result'])?$tag['result']: 'relate';
		$sql = '';
		$sql.=($tag['cache'])?"cache(true,{$tag['cache']})->":"";
		$sql.= "\\think\\facade\\Db::query('{$tag['sqlstr']}')";
        //下面拼接输出语句
        $parsestr  = '<?php $_result=htmlOutList('.$sql.',false);';
		$parsestr .= 'if($_result)';
        $parsestr .= 'foreach($_result as $key=>$'.$result.'):?>';
        $parsestr .= $content;//解析在article标签中的内容
        $parsestr .= '<?php endforeach?>';
        return  $parsestr;
    }
	
	//数据查询标签
	public function tagQuery($tag,$content) {       
        $result= !empty($tag['result'])?$tag['result']: 'query';
		$map = '';
		$map.=($tag['sqlstr'])?"{$tag['sqlstr']} ":"1=1";
        $sql ="db('{$tag['table']}')->";
		$sql.=($tag['field'])?"field('{$tag['field']}')->":"";
		$sql.="where(\"{$map}\")->";
        $sql.=($tag['order'])?"order('{$tag['order']}')->":"";
		$sql.=($tag['group'])?"group('{$tag['group']}')->":"";
        $sql.=($tag['num'])?"limit({$tag['num']})->":"";
		$sql.=($tag['cache'])?"cache(true,{$tag['cache']})->":"";
        $sql.="select()->toArray()";
		$empty =    isset($tag['empty'])?$tag['empty']:'';

        //下面拼接输出语句

        $parsestr  = '<?php $_result=htmlOutList('.$sql.',false);';
		$parsestr .= 'if($_result)';
        $parsestr .= 'foreach($_result as $key=>$'.$result.'):?>';
        $parsestr .= $content;//解析在article标签中的内容
        $parsestr .= '<?php endforeach;else?>';
		$parsestr .='<?php echo "'.$empty.'";?>';
        return  $parsestr;
   }
   
   /**
     * 菜单定位 where 片段（{label}/{show}/{options} 三处同源，2026-09-26 抽出）
     *
     * 为什么必须按**字符串字面量**拼：主键可为 int 自增或 CHAR(26) ULID。
     * 原实现是三处各自 `"->where('f.menu_id'," . (string) $tag['menu_id'] . ")"`（裸拼）——
     * int 主键恰好合法，ULID 却会落成 `->where('f.menu_id',01M38Z3Q3C…)` 这种**未定义常量**，
     * 模板编译产物直接 ParseError → 整页 500。带引号后 int 主键拼成 `'1'`（MySQL 隐式转换等价），
     * 存量 int 库行为零变化。
     *
     * @param mixed $menuId 标签 menu_id 属性原值（缺省/空串/0 = 不定位，回退"主键最小行"旧行为）
     * @return string 形如 `->where('f.menu_id','01M38Z…')`；无有效值时返回空串
     */
    private static function menuIdWhere($menuId): string
    {
        // 非标量（数组等脏属性）一律视为未声明，避免 "Array to string" 警告
        if (!is_scalar($menuId)) {
            return '';
        }
        $id = trim((string) $menuId);
        if ($id === '' || $id === '0') {
            return '';
        }
        // addslashes：菜单 id 来自生成期模板属性，仍按字面量转义，防引号截断编译产物
        return "->where('f.menu_id','" . addslashes($id) . "')";
    }

   //字段值→标签翻译
    public function tagLabel($tag, $content)
    {
        $table = $tag['table'];
        $field = $tag['field'];
        $value = $tag['value'];
        if (substr($value, 0, 1) === '$') {
            $value = $this->autoBuildVar($value);
        } elseif (substr($value, 0, 1) === ':') {
            $value = $this->autoBuildVar($value);
        } else {
            $value = "'" . $value . "'";
        }
        // cd_menu 表没有 table_name 列（表归属由 cd_menu.table_id→cd_table.id 关联），
        // 故 join cd_table 按 cd_table.table_name 定位字段所属菜单
        $lookup = "db('field')->alias('f')"
            . "->join('menu m','f.menu_id=m.menu_id')"
            . "->join('cd_table t','m.table_id=t.id')"
            . "->where('t.table_name','{$table}')"
            . "->where('f.field','{$field}')";
        // 菜单定位（2026-09-22）：cd_field 按 menu_id 冗余存储 —— 同一物理表的同名字段在多个菜单下
        // 可以配置成完全不同的 config。不带 menu_id 的 JOIN 只能命中"主键最小的那一行"：
        // 实测 cd_action.type 在 9 个菜单下都有定义，命中的却是 menu 5 的「控件类型」(@meta:field_type)，
        // 于是「动作类型」用上了「字段类型」的配置（2026-09-22 /sys/Action/view?id=34010 实测缺陷）。
        // 生成器（字段模板）在生成期把本菜单 id 写进标签属性，此处按它收敛为唯一一行。
        // 拼法统一走 menuIdWhere（字符串字面量，兼容 ULID 主键，2026-09-26）
        $lookup .= self::menuIdWhere($tag['menu_id'] ?? null);
        // 软删字段定义不参与翻译：db('field') 是查询构造器、不经模型软删钩子，必须显式声明
        $lookup .= "->whereNull('f.delete_time')";
        if (!empty($tag['cache'])) {
            $lookup .= "->cache(true,{$tag['cache']})";
        }
        // 同时读取 config 与 sql：config 用于静态「名称|值」映射；sql 作为动态数据源
        $lookup .= "->field('f.config,f.sql')->find()";
        $parsestr = '<?php $_fieldMap=' . $lookup . ';';
        $parsestr .= '$_config = $_fieldMap ? ($_fieldMap[\'config\'] ?? \'\') : \'\';';
        // url 动态源 config（type=url/含 url 键的 JSON，2026-09-08 起）：仅供表单录入
        // select[data-url] 取选项用，非静态「名称|值」两段制；详情/只读展示的 {label} 翻译
        // 若该字段另带 sql 数据源则回退 sql 构建映射（2026-09-10：cd_field 262 关联字段集ID
        // 即 config=url + sql 双载：录入随所属菜单过滤、展示按全量 sql 翻译，二者并存）。
        // 注意：生成的 PHP 代码必须避免使用 {} 花括号块/闭包——模板引擎会二次解析
        // 花括号为变量/标签，故统一使用 if:/endif: 与 foreach:/endforeach: 替代语法。
        $parsestr .= 'if (strpos(ltrim($_config), \'{\') === 0):';
        $parsestr .= '$_urlCfg = json_decode($_config, true);';
        $parsestr .= 'if (is_array($_urlCfg) && (($_urlCfg[\'type\'] ?? \'\') === \'url\' || !empty($_urlCfg[\'url\']))): $_config = \'\'; endif;';
        $parsestr .= 'endif;';
        // config 为空但有 sql 数据源时，动态执行 SQL 构建 id→name 映射翻译存储值，
        // 实现 SQL 下拉框字段在详情/只读场景显示关联名称而非原始 id。
        // 注意：生成的 PHP 代码必须避免使用 {} 花括号块/闭包——模板引擎会二次解析
        // 花括号为变量/标签，故统一使用 if:/endif: 与 foreach:/endforeach: 替代语法。
        //
        // SQL 来源（2026-09-22 修复）：cd_field.sql 允许 `'.php表达式.'` 内嵌切段（见
        // compileSqlPhpString），但该约定此前只在**编译期** {sql} 标签路径生效；{label} 走的是
        // "运行时查 f.sql 原文再 Db::query()"——拿到含表达式的原文必然 1064（实测 menu6
        // `fields` 字段：`... and menu_id='.intval($info['menu_id']).' ORDER BY sortid,id`，
        // 放开详情页字段口径后整页 500）。故新增 sql 属性：字段模板在生成期把 $field['sql']
        // 传进来，此处编译期切段，与 {sql} 标签同源同口径；未传则回退旧的运行时查库（存量视图不变）。
        $sqlExpr = (isset($tag['sql']) && trim((string) $tag['sql']) !== '')
            ? self::compileSqlPhpString((string) $tag['sql'])
            : '$_fieldMap[\'sql\']';
        // 连接感知（2026-10-05 多库修复）：字段 SQL 此前恒走 `Db::query()`＝**默认连接**，
        // 于是给非默认连接的表配 SQL 下拉时，选项从**错误的库**取（同名表还会静默取到错库数据）。
        // 现按 `connect` 属性走 `Db::connect()`，并把 `pre_` 替换为该连接的真实前缀
        // —— 与 `tagSql()`（{sql} 标签）同口径，两处不再一有一无。
        // 连接名归一走 `base\DataSource::resolveName()`：空串/默认连接名/带空白都能落到同一结果，
        // 非法连接名显式抛错（而不是静默丢前缀打到无前缀表上）。
        $connectName = \base\DataSource::resolveName(trim((string) ($tag['connect'] ?? '')));
        $sqlExpr     = 'str_replace(\'pre_\', \'' . addslashes(\base\DataSource::prefix($connectName)) . '\', ' . $sqlExpr . ')';
        // 分项分隔符必须与 getFieldVal() 的解析入口 `split_option_lines()` 对齐（**换行，且只有换行**）：
        // 2026-09-30 提交 7ea21b67 把 cd_field.config 分项统一为换行制并删除「单行逗号分项」兼容分支，
        // 但漏改了本处 —— 这里仍按逗号拼接，于是「名称|id,名称|id,…」整串被当成**一行**，
        // explode('|') 只切出「首个名称 | 首个id+逗号+次个名称」这一对脏值，任何 id 都匹配不上
        // ⇒ {label} 的 SQL 翻译**全部**回退显示原始值（2026-10-01 实测：打印模板详情页
        // 「归属菜单」显示裸 ULID，全库 17 个字段受此影响：admin 6 / sys 10 / layadmin 1）。
        // 名称里的换行先折成空格：换行是分项符，名称为自由文本（自定义 SQL 可取任意列）时
        // 若原样带入会把一条选项劈成两截，产出半截脏选项。
        $parsestr .= 'if (empty($_config) && !empty(' . $sqlExpr . ')):';
        $parsestr .= '$_config = \'\';';
        // 按连接执行（2026-10-05 多库修复）：原为 `Db::query(...)` 恒走默认连接
        $parsestr .= 'foreach (\\think\\facade\\Db::connect(\'' . addslashes($connectName) . '\')->query(' . $sqlExpr . ') as $_sqlRow):';
        $parsestr .= '$_config .= str_replace(["\r","\n"], \' \', (string) $_sqlRow[\'name\']) . \'|\' . $_sqlRow[\'id\'] . "\n";';
        $parsestr .= 'endforeach;';
        $parsestr .= 'endif;';
        // 空值兜底（2026-10-07）：$value 展开后可能是 `$info['x']` 这类数组键访问 ——
        // 详情族页对无效 id 走控制器兜底数组时，is_field=0 虚拟字段（generateFieldDefaults
        // 跳过、物理表亦无此列）不在数组里，裸取即抛 PHP 8 `Undefined array key` → 500。
        // 统一 `?? ''`：缺键/未定义变量降级为空串交 getFieldVal()（字面量与函数调用形态同样合法）。
        // 2026-11-18 第 52 轮（V2 状态色统一）：输出改走 renderFieldLabel ——
        // 它按 config 第三段（名称|值|颜色）决定是否包一层带色 span，与列表 formatCss 同源。
        // 没配颜色的字段行为与旧版等价（纯文本），存量产物零回归。
        // 2026-11-24：`plain="1"` 时只出纯文本 —— HTML 属性位置专用（见 label 标签属性注释
        // 与 renderFieldLabel 的 `$plain` 参数说明）。
        $parsestr .= 'echo renderFieldLabel(' . $value . ' ?? \'\',$_config,'
            . (!empty($tag['plain']) ? 'true' : 'false') . ');?>';
        return $parsestr;
    }

    //按字段类型渲染展示值
    public function tagShow($tag, $content)
    {
        $value = $tag['value'];
        if (substr($value, 0, 1) === '$') {
            $value = $this->autoBuildVar($value);
        } elseif (substr($value, 0, 1) === ':') {
            $value = $this->autoBuildVar($value);
        } else {
            $value = "'" . $value . "'";
        }
        if (!empty($tag['table'])) {
            $table = $tag['table'];
            $field = $tag['field'];
// cd_menu 表没有 table_name 列（表归属由 cd_menu.table_id→cd_table.id 关联），
        // 故 join cd_table 按 cd_table.table_name 定位字段所属菜单
        $lookup = "db('field')->alias('f')"
            . "->join('menu m','f.menu_id=m.menu_id')"
            . "->join('cd_table t','m.table_id=t.id')"
            . "->where('t.table_name','{$table}')"
            . "->where('f.field','{$field}')";
            // 菜单定位 + 软删过滤（2026-09-22，与 tagLabel 同口径，见其注释）
            $lookup .= self::menuIdWhere($tag['menu_id'] ?? null);
            $lookup .= "->whereNull('f.delete_time')";
            if (!empty($tag['cache'])) {
                $lookup .= "->cache(true,{$tag['cache']})";
            }
            $lookup .= "->field('f.type,f.config')->find()";
            $parsestr = '<?php $_f=' . $lookup . ';';
            $parsestr .= 'echo renderFieldShow(' . $value . ' ?? \'\', $_f ? $_f[\'type\'] : 0, $_f ? $_f[\'config\'] : \'\');?>';
        } else {
            $type = $tag['type'];
            $config = $tag['config'] ?? '';
            if (!is_numeric($type)) {
                $type = "'" . $type . "'";
            }
            $parsestr = '<?php echo renderFieldShow(' . $value . ' ?? \'\', ' . $type . ', \'' . $config . '\');?>';
        }
        return $parsestr;
    }

    //渲染下拉/单选/多选选项
    public function tagOptions($tag, $content)
    {
        $table = $tag['table'];
        $field = $tag['field'];
        $selected = $tag['selected'] ?? '';
        if ($selected === '') {
            $selected = "''";
        } elseif (substr($selected, 0, 1) === '$') {
            $selected = $this->autoBuildVar($selected);
        } elseif (substr($selected, 0, 1) === ':') {
            $selected = $this->autoBuildVar($selected);
        } else {
            $selected = "'" . $selected . "'";
        }
        // cd_menu 表没有 table_name 列（表归属由 cd_menu.table_id→cd_table.id 关联），
        // 故 join cd_table 按 cd_table.table_name 定位字段所属菜单
        $lookup = "db('field')->alias('f')"
            . "->join('menu m','f.menu_id=m.menu_id')"
            . "->join('cd_table t','m.table_id=t.id')"
            . "->where('t.table_name','{$table}')"
            . "->where('f.field','{$field}')";
        // 菜单定位 + 软删过滤（2026-09-22，与 tagLabel 同口径，见其注释）
        $lookup .= self::menuIdWhere($tag['menu_id'] ?? null);
        $lookup .= "->whereNull('f.delete_time')";
        if (!empty($tag['cache'])) {
            $lookup .= "->cache(true,{$tag['cache']})";
        }
        $lookup .= "->field('f.config,f.sql')->find()";
        // SQL 来源同 tagLabel（2026-09-22）：sql 属性（生成期传入、编译期切段）优先，未传回退运行时查库
        $sqlExpr = (isset($tag['sql']) && trim((string) $tag['sql']) !== '')
            ? self::compileSqlPhpString((string) $tag['sql'])
            : '($_f ? $_f[\'sql\'] : \'\')';
        $parsestr = '<?php $_f=' . $lookup . ';';
        // 空值兜底（2026-10-07 同族加固，与 tagLabel 同因）：selected 缺键=无选中态，兜空串
        $parsestr .= 'echo renderFieldOptions($_f ? $_f[\'config\'] : \'\', ' . $sqlExpr . ', ' . $selected . ' ?? \'\');?>';
        return $parsestr;
    }

    //带分页的万能查询标签
    public function tagPage($tag, $content) {
        $result= !empty($tag['result'])?$tag['result']: 'page';
        $map = '';
        $map.=($tag['sqlstr'])?" {$tag['sqlstr']} ":"1=1";
        $sql ="db('{$tag['table']}')->";
		$sql.="where(\"{$map}\")->";
        $sql.=($tag['field'])?"field('{$tag['field']}')->":"";
        $sql.=($tag['order'])?"order('{$tag['order']}')->":"";
		if(empty($tag['num'])){
			$tag['num'] = 20;
		}
        $sql.=($tag['num'])?"limit((input('param.p',1,'intval')-1)*{$tag['num']},{$tag['num']})->":"";
		$sql.=($tag['cache'])?"cache(true,{$tag['cache']})->":"";
        $sql.="select()->toArray()";
        $parsestr  = '<?php $_result=htmlOutList('.$sql.',false);';
		$parsestr .= "\$count=db('{$tag['table']}')->where(\"{$map}\")->count();";
		$parsestr .=  '$Page=new \org\Page($count,'.$tag['num'].',["class_id"=>input("param.class_id")]);';
		$parsestr .=  '$showpage=$Page->show();';
        $parsestr .= 'foreach($_result as $key=>$'.$result.'):?>';
        $parsestr .= $content;//解析在article标签中的内容
        $parsestr .= '<?php endforeach?>';
        return  $parsestr;
   }
   
   }
?>
