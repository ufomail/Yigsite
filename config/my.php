<?php
// 【交付包】本文件中的第三方凭据已在导出时清空，运行时请用 .env 注入（见 docs 部署说明）。
// +----------------------------------------------------------------------
// | ThinkPHP [ WE CAN DO IT JUST THINK ]
// +----------------------------------------------------------------------
// | Copyright (c) 2006~2018 http://thinkphp.cn All rights reserved.
// +----------------------------------------------------------------------
// | Licensed ( http://www.apache.org/licenses/LICENSE-2.0 )
// +----------------------------------------------------------------------
// | Author: liu21st <liu21st@gmail.com>
// +----------------------------------------------------------------------

// +----------------------------------------------------------------------
// | 自定义配置
// +----------------------------------------------------------------------
return [
	
	'config_module_id'  => 6,     				//系统配置业务模块ID  配置单独生成 不清楚勿动
	'max_dump_data'		=> 50000,  				//excel最大导出数据量
	'upload_dir'		=> './uploads',			//文件上传根目录
	'upload_subdir'		=> 'Ym',				//文件上传二级目录 标准的日期格式
	// CSRF 守卫开关（2026-10-24，P1 安全整改）：默认关 —— 上线前先用 .env 的 `CSRF_ENABLE = 1`
	// 打开做一轮真机回归（弹窗提交/批量/上传/导出）；校验逻辑见 app\middleware\CsrfGuard。
	// 前端注入：admin 走 Feng.sessionTimeoutRegistry 的 $.ajaxSetup，layadmin 走 gtsys-csrf.js。
	'csrf_enable'		=> (bool) env('CSRF_ENABLE', false),
	// 不需要验证权限的url
	// 2026-09-11 追加 Base 手写选择页三件套（popupSource / icon / cellClickUrl）：
	// 这三页由表单控件按钮（field/combo-textarea 的「选择弹窗源」、图标、单元格点击URL）经
	// data-picker-url 打开，**无 cd_menu/cd_action 落点** → 权限树里天然没有对应节点，
	// 非超管点按钮必被 Admin::initialize() 拦成「你没操作权限」（与 ColumnPref/password/
	// startImport 同类的"个人/辅助入口"，故同样走免校验，而非塞伪菜单节点）。
	// 三页均为只读选择器（只列菜单/动作/图标供挑选并回填表单），不产生写操作。
	// 2026-09-16 追加 AjaxReturn（type39「接口取值」虚拟字段的浏览器侧取数代理）：
	// 列表/详情渲染完占位后由页面脚本 POST {menu_id, field, pks} 取真值，
	// 同样**无 cd_menu/cd_action 落点**（字段级能力，不是菜单动作），故走免校验；
	// 准入判断下沉到控制器内（base\AjaxReturnResolver::canAccessMenu）：菜单须属当前应用
	// 且会话拥有该菜单任一动作节点，超管放行；只读（仅调端点取值回显，不落库）。
	// 2026-10-01 追加 Index/getSystemInit（layuimini 主框架的**必需**接口）：
	// layadmin 版主框架由前端 `miniAdmin.render()` 调它取菜单 JSON 后构建侧栏与选项卡
	// （admin 版是服务端渲染菜单，不需要该接口，故此前一直漏在免校验清单外）。
	// 漏掉的后果：**任何非超管账号登录 layadmin 都进不去** —— 该接口被节点校验拦成
	// `{"status":411,"msg":"你没操作权限"}`，前端拿不到 menuInfo，
	// 报 `Cannot read properties of undefined (reading 'href')` 并**永远停在加载动画**；
	// 而它**不在权限树里**（Index 不是业务菜单），管理员无法通过「权限分配」授出该节点 ⇒ 从界面无解。
	// 准入安全性：本接口数据源是 `Admin::getSubMenu()`，**本身已按会话节点白名单逐菜单过滤**
	// （`!$isSuper && $node !== '' && !in_array($node, $nodes, true)` 即 continue），
	// 故免校验不会泄露越权菜单；与同族已免校验的 Index/index、Index/main 口径一致。
	// 2026-10-19 追加 Notice/view、Notice/readAll（通知中心的「看详情」「全部标已读」）：
	// 两者**只作用于当前登录用户自己的**通知行 —— 服务端硬条件 `user_id = 会话用户`，
	// 且**不接受前端传 user_id**（改参数也翻不到别人的通知），与 ColumnPref（个人列偏好）、
	// password（改本人密码）同属"个人入口"，故走免校验而非伪造菜单节点。
	// 不追加的后果：cd_action 里没有这两个动作（通知中心是手写页 is_create=0），
	// 权限树里自然没有节点 ⇒ **任何非超管账号点标题看不了正文、点「全部标已读」被拦成
	// 「你没操作权限」**，而管理员在「权限分配」里也授不出来 ⇒ 从界面无解。
	// 准入安全性：越权面为 0（读=自己名下、写=自己名下且只把 is_read 0→1）。
	'nocheck'			=> ['admin/Login/lang','admin/Login/verify','admin/Login/index','admin/Index/index','admin/Index/main','admin/Index/getSystemInit','admin/Login/out','admin/Login/captcha','admin/Login/aliOssCallBack','admin/Base/popupSource','admin/Base/icon','admin/Base/cellClickUrl','admin/Base/tabOptions','admin/AjaxReturn/index','admin/Notice/view','admin/Notice/readAll'],
	// 需要登录、但不需要 cd_action 节点的动作（IT-20261122-01-C）：
	// 上传类动作从 nocheck 移出——未登录仍被登录闸门拦下；登录用户无需权限树节点即可上传
	// （业务页上传按钮本来就不在权限树里，授不出来）。
	'login_only'		=> ['admin/Upload/editorUpload','admin/Upload/uploadImages','admin/Upload/uploadUeditor'],
	'img_show_status'	=> true,				//图片输入框 鼠标移动上去 是否显示图片 true 显示 false 不显示
	'error_log_code'	=> 500,					//写入日志的状态码
	
	'export_per_num'	=> 50,					//excel每次导入的数据量 建议不要高于200
	'import_type'	=> 'xls',					//可选格式有 xls、xlsx、csv 
	
	// 密码历史兼容盐 + SecretBox 兜底密钥（IT-20261122-01-B 外置到 .env [APP] 段）
	// ⚠ 它同时是 extend/base/SecretBox 的兜底主密钥：迁移时**必须是原值**，改空会让已加密的对接凭据解不开。
	'password_secrect'	=> env('APP.PASSWORD_SECRET', ''),			//密码加密秘钥

	// 对接中心专用主密钥（SecretBox 加密凭据/令牌用，优先于上面的 password_secrect）
	// 由 .env [APP] SECRET_BOX_KEY 提供；**换值会导致已入库凭据解不开**，迁移时必须原值带走。
	'secret_box_key'	=> env('APP.SECRET_BOX_KEY', ''),
	
	//api基本配置
	'api_input_log'		=> true,				//api参数输入记录日志(全局)
	'successCode'		=> '200',				//成功返回码
	'errorCode'			=> '201',				//错误返回码
	'jwtExpireCode'		=> '101',				//jwt过期
	'jwtErrorCode'		=> '102',				//jwt无效
	
	//聚合短信配置（密钥外置到 .env [APP] 段，IT-20261122-01-B）
	'juhe_sms_key'		=> env('APP.JUHE_SMS_KEY', ''),		//key
	'juhe_sms_tempCode'	=> '11205725',									//短信验证码模板
	
	//极速短信配置（密钥外置到 .env [APP] 段）
	'jisu_sms_key'		=> env('APP.JISU_SMS_KEY', ''),							//key
	'jisu_sms_tempCode'	=> '20492',										//短信验证码模板
	//Pexels 图片搜索：2026-10-10 已迁入**对接中心**（P4「旁路收敛」）——
	//  外部连接 api_pexels_com + 对接凭据 pexels_key + 认证方式 pexels_header + 接口 pexels_search。
	//  原先此处的 `pexels_api_key`（明文落配置文件 = 密钥入库风险）与 `pexels_curl_verify_ssl` **随之作废**：
	//  密钥改由 Vault 以 AES-256-GCM 加密持有（界面/CLI 只回掩码），SSL 校验改在连接上配 verify_ssl，
	//  超时/重试也在端点行上。改 key 请到「对接中心 → 对接凭据 → Pexels 凭据」，**不要再往本文件写明文**。
	//call_http 动作（type23）请求 SSL 证书校验：默认开启；本机开发/内网自签证书置 false 放行（生产必须保持 true，防 MITM 窃取端点密钥）
	'http_curl_verify_ssl'	=> true,
	// 对接出网安全（IT-20261122-01-C）：
	// 默认**拦截**内网/保留地址（127/8、10/8、172.16/12、192.168/16、169.254/16 等），
	// 配置缺失不再等于"放行"。确需访问本机桩服务时用 interop_allow_hosts 显式放行 host，
	// 不要为了本机联调把总闸关掉（否则任何能配对接的人都能以内网身份探测）。
	'interop_block_private' => filter_var(env('APP.INTEROP_BLOCK_PRIVATE', 1), FILTER_VALIDATE_BOOLEAN),
	'interop_allow_hosts'   => (string) env('APP.INTEROP_ALLOW_HOSTS', ''),
	// HTTPS 根证书包（2026-11-26）：PHP 未配 curl.cainfo / openssl.cafile 的机器
	// （Windows 官方包默认不提供）一律 `cURL error 60: unable to get local issuer certificate`，
	// 表现为"凭据明明是对的却取不到令牌"。填**证书包文件绝对路径**即可让对接中心走 TLS 校验；
	// 留空 = 用 PHP/系统的默认口径（Linux 一般自带，无需配置）。
	// 文件不入库（放 runtime/certs/cacert.pem 即可，runtime/ 已被忽略）。
	'interop_ca_bundle'     => (string) env('APP.INTEROP_CA_BUNDLE', ''),
	// ops 形态是否保留演示/验证载体菜单（D 组）：默认关（客户侧栏不出现「测试」分组）；
	// 客户确需查看字段类型测试床等载体时置 1。
	'sys_mode_keep_demo'    => filter_var(env('APP.SYS_MODE_KEEP_DEMO', 0), FILTER_VALIDATE_BOOLEAN),
	
	//阿里云短信配置（2026-09-30：改用 qipeima 旧项目 git 历史里那套**仍有效**的凭据 ——

	'ali_sms_accessKeyId'		=> env('APP.ALI_SMS_ACCESS_KEY_ID', ''),			//阿里云短信 keyId
	'ali_sms_accessKeySecret'	=> env('APP.ALI_SMS_ACCESS_KEY_SECRET', ''),	//阿里云短信 keysecret
	'ali_sms_signname'			=> '',							//签名（已备案的签名名）
	'ali_sms_tempCode'			=> '',						//短信模板 Code（验证码类，变量名 code）
	
	//ThinkAPI（顶想云 API，2026-10-01 从 qipeima 旧项目 my.php **只取这一个 token**）
	//鉴权：请求头 `Authorization: AppCode {topapi_appCode}`；接口地址 https://api.topthink.com/{域}/{动作}
	//（域与动作用小写，如 ip/index、express/query；SDK 的 URI 由类名推导，见 think-api 的 Request::resolveUri）
	'topapi_appCode'		=> '',	// 运行时由 .env 注入；本包未预置
	
	//oss开启状态 以及配置指定oss
	'oss_status'			=> false,			//true启用  false 不启用
	'oss_upload_type'		=> 'server',		//client 客户端直传  server 服务端传
	'oss_default_type'		=> 'ali',			//oss使用类别 则使用ali的oss  qiniuyun 则使用七牛云oss
	
	//阿里云oss配置（密钥外置到 .env [APP] 段；缺省为空 → getOssToken 明确返回“未配置”）
	'ali_oss_accessKeyId'		=> env('APP.ALI_OSS_ACCESS_KEY_ID', ''),						//阿里云 OSS keyId
	'ali_oss_accessKeySecret'	=> env('APP.ALI_OSS_ACCESS_KEY_SECRET', ''),		//阿里云 OSS keysecret
	'ali_oss_endpoint'			=> '',	//建议填写自己绑定的域名
	'ali_oss_bucket'			=> '',
	
	//七牛云oss配置（密钥外置到 .env [APP] 段）
	'qny_oss_accessKey' 	=> env('APP.QNY_OSS_ACCESS_KEY', ''),  //access_key
	'qny_oss_secretKey' 	=> env('APP.QNY_OSS_SECRET_KEY', ''),     //secret_key
	'qny_oss_bucket'	  	=> '',							//bucket
	'qny_oss_domain'	  	=> '', 		//

	//站点域边缘缓存（CDN）刷新：留空 = 不启用（默认关闭，本地/单机部署不需要）
	//api 每次写操作（保存/发布/删除）经 SiteApiService::purgeCache 触发一次 GET。
	//占位符 {site_id} {site_code} 会被替换；token 以 query 参数追加（多数云厂商刷新接口可配）。
	//例：'https://cdn.example.com/api/purge?site={site_code}'
	'site_edge_purge_url'	=> env('APP.SITE_EDGE_PURGE_URL', ''),
	'site_edge_purge_token'	=> env('APP.SITE_EDGE_PURGE_TOKEN', ''),

	//admin 后台"只读动作"追加名单（逗号分隔，大小写不敏感）
	//默认内置 index/view/read/list/export/preview/... 一组；新增自定义只读动作
	//（如 getList）但发现它误清缓存时，在这里追加即可，不必改代码。
	'page_cache_read_actions'	=> env('APP.PAGE_CACHE_READ_ACTIONS', ''),
  
	//jwt鉴权配置
	'jwt_expire_time'		=> 3600*24,				//token过期时间（秒，24 小时）
	// 签名密钥：**必须 ≥32 字节**（当前 64 位十六进制 = 32 字节）。
	// firebase/php-jwt v7 对 HS256 有密钥长度硬校验（≥256 位），短密钥会让签发抛 DomainException、
	// JwtAuth 校验恒判"token失效"（2026-09-14 实测；见 docs/_gtsys-易错点知识库.md §20 坑 4）。
	// 应用级优先：cd_application.config 的 jwt_secret（建 api 应用时自动随机生成 64 位十六进制）覆盖本值。
	// 轮换本密钥会使"用旧密钥签发且未被应用级覆盖"的 token 立即失效（客户端需重新登录）。
	// IT-20261122-01-B：本值已外置到 .env [APP] 段 JWT_SECRET；为空时 api 应用拒绝签发/验签。
	'jwt_secrect'			=> env('APP.JWT_SECRET', ''),	//签名秘钥（≥32 字节，勿改短）
	'jwt_iss'				=> 'client.vueadmin',	//发送端
	'jwt_aud'				=> 'server.vueadmin',	//接收端
	
	//api上传配置
	'api_upload_domain'	=> '',						//如果做本地存储 请解析一个域名到/public/upload目录  也可以不解析
	'api_upload_ext'	=> 'jpg,jpeg,png,gif,webp,mp4',	//api允许上传文件（jpeg/webp 2026-11-04 补：iOS 临时文件常带 .jpeg）
	'api_upload_max'	=> 200 * 1024 * 1024,			//默认2M
	
	//小程序配置
	'mini_program'			=> [
		'app_id' => 'wxf77d319b',					//小程序appid
		'secret' => '23d7191f7eb4762c197b835d',		//小程序secret
	],
	
		//公众号配置
	'official_accounts'		=> [
		'app_id'        => 'wxa2c835664852',												//公众号appid
		'secret'		=> '2d7ef1db70dccd9e5e744',									//公众号secret
		'token'			=> 'chengdie',
	],
	
	'pay_display'	=> 1,
		
	//微信支付配置
	'wechart_pay'			=> [
		'mch_id'         => '1346201',															//商户号
		'key'            => 'e4a4ab530b3bec6734cdf52',										//微信支付32位秘钥
		'cert_path'      => app()->getRootPath().'extend/utils/wechart/zcerts/apiclient_cert.pem',	//证书路径
		'key_path'       => app()->getRootPath().'extend/utils/wechart/zcerts/apiclient_key.pem',	//证书路径
		'rsa_public_key_path'  => app()->getRootPath().'extend/utils/wechart/zcerts/public.pem',	//rsa公钥
	],
	
	'upload_hash_status'=>true,	//检测是否存在已上传的图片并返回原来的图片路径 true 检测 false 不检测  默认为true如果不设置
	'filed_name_status'=>false,		//true 设置字段时自动读取拼音作为字段名
	'captcha_master'	=> '',				//万能验证码：留空即关闭。实际闸门读的是 config('base.captcha_master')（.env 的 CAPTCHA_MASTER），本键为历史遗留、无人读取

	'reset_button_status'=> false,	//列表搜索重置按钮状态 true开启 false关闭 需要重新生成
	'api_upload_auth'=> true,	//api应用上传是否验证token  true 验证 false不验证 需要重新生成
	
	//文件注释
	'comment'=>[
		'api_comment'=>true,	//api接口详细注释 true生成 false不生成  
		'file_comment'=>true,	//文件头部注释  true生成 false不生成
		'author'=>'guangtui',
		'contact'=>'',
	],
	'layui'=>'v2.13.6',//layui 的版本号，用于更新
	
	//有道智云翻译（多语言维护「自动翻译」；控制台 https://ai.youdao.com）
	//2026-10-12 **完整配置化**：密钥与传输参数都已迁入对接中心，本文件只剩业务配置。
	//  · 签名密钥 appid/appkey → 「对接中心 → 对接凭据」的 `youdao_key`（AES-256-GCM 加密，界面/CLI 只回掩码）；
	//    翻译链路（`base\TranslateService` + 端点 `youdao_translate_v2` + `youdao` 签名器）一律从凭据取密钥，
	//    单条端点 `http_ep_c66tqxf0` 也已绑 `youdao_cred_holder`。**改密钥请到对接中心，不要再写回本文件。**
	//  · 接口地址 / 超时 / TLS 校验 → 「外部连接 youdao_translate」（原 `youdao_api_url`、`youdao_timeout`、
	//    `youdao_ssl_verify` 三个键**随之作废**；打桩改连接 base_url 即可）。
	'youdao_vocab_id'	=> '',	//账号私有的自定义词表（术语表）ID；qipeima 里那串勿照抄，留空即不传该参数

];
