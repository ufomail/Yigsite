<?php

namespace app\admin\controller;
use app\admin\controller\Admin;
use think\facade\Validate;
use think\facade\Filesystem;
use think\exception\ValidateException;
use think\facade\Log;
use data\model\File as FileModel;

class Upload extends Admin{
	
	
	//上传文件检测hash唯一 不存在文件则上传 并且记录文件信息 存在文件信息 则先检测文件物理路径存在否 不存在也上传 否则返回文件路径
	private function upload($filekey){
		$file = $this->request->file($filekey);
		
		$file_type = upload_replace(config('base.file_type')); //上传黑名单过滤
		if(!Validate::fileExt($file,$file_type) || !Validate::fileSize($file,config('base.file_size') * 1024 * 1024)){
			throw new ValidateException('上传验证失败');
		}

		// 内容闸门（I3）：图片类扩展名必须“内容=后缀”，并按像素上限拒绝解压炸弹
		$ext = strtolower((string) $file->extension());
		if (\base\UploadGuard::isImageExt($ext)) {
			try {
				\base\UploadGuard::assertImage($file->getPathname(), $ext, \base\UploadGuard::maxPixels());
			} catch (\InvalidArgumentException $e) {
				throw new ValidateException($e->getMessage());
			}
			// 图片优化（2026-12-10）：**在算 hash 与落盘之前**就地压缩 + 限边 1920，
			// 这样去重 hash、cd_file.file_size、前台 URL 三者都以优化后的字节为准。
			// 失败静默跳过（优化是增益，不是上传前提）。
			\base\image\ImageOptimizer::optimize($file->getPathname(), $ext);
		}
		//检测图片路径已存在  true 检测 读取已有的图片路径 false不检测 每次都重新上传新的
		$upload_hash_status = !is_null(config('my.upload_hash_status')) ? config('my.upload_hash_status') : true;
		// 当前登录用户主键：本应用登录会话（admin 占位，建应用时替换为 app_dir）内
		// 按应用 config 的 login_pk 键名读取（app_login_cfg，见 app/common.php），与骨架
		// Base.php 修改密码取当前用户同源——不再硬编码 'sys'，保证新应用克隆后归属当前应用登录用户
		$loginCfg = app_login_cfg();
		$userId   = session('admin.' . $loginCfg['login_pk']);
		// 站点归属（2026-12-03）：请求参数 site_id 经可见性校验后落库（越权指定一律归 0 = 仅超管可见）
		$siteId   = \base\FileSite::validateUploadSite((int) $this->request->param('site_id', 0));
		// 唯一性检查依据：hash + 上传者 user_id + 站点（同人同图跨站各记一行；不同用户各自保留）
		$fileinfo = $upload_hash_status ? \base\FileRegistry::lookup($file->hash('md5'), (string) ($userId), $siteId) : false;
		// 命中判断：唯一性依据为 hash+user_id。OSS 模式下对象由 OSS 托管、命中即信任复用；
		// 本地模式下还需物理文件仍存在才复用，否则重新上传（防 hash 命中但文件已被删除/丢失）
		$reuse = $upload_hash_status && $fileinfo;
		if($reuse && !config('my.oss_status')){
			$reuse = file_exists(public_path().$fileinfo['filepath']);
		}
		if($reuse){
			$url = $fileinfo['filepath'];
		}else{
			$url = $this->up($file, $siteId);
		}
		return $url;
	}
	
	protected function up($file, int $siteId = 0){
		// 压缩后的真实字节（落盘前取；本地 putFile 会移走临时文件，之后取不到）
		$storeSize = (int) @filesize($file->getPathname()) ?: (int) $file->getSize();
		try{
			// 站点目录（2026-12-03）：有站点归属时按 `site/{code}/Ym` 落盘，与 api 上传同构
			// （便于按站点备份/迁移/清理，也让"按路径反推站点"对后台上传同样成立）；
			// 无归属（siteId=0，如非站点应用 / 未选站点）沿用旧的 `Ym` 目录，行为不变。
			$siteCode = $siteId > 0
				? (string) \data\model\Site::where('id', $siteId)->value('code')
				: '';
			$ym = \utils\oss\OssService::setFilepath();
			if(config('my.oss_status')){
				// OSS 对象键同构：`site/{code}/Ym/…`；无站点归属沿用 `Ymd/…`
				$prefix = $siteCode !== '' ? 'site/' . $siteCode . '/' . $ym : date('Ymd');
				$key    = \utils\oss\OssService::setKey($prefix, ['extension' => $file->extension()]);
				$url    = \utils\oss\OssService::putFile($key, $file->getPathname(), (string) $file->getMime());
			}else{
				$dir  = $siteCode !== '' ? 'site/' . $siteCode . '/' . $ym : $ym;
				$info = Filesystem::disk('public')->putFile($dir,$file,'uniqid');
				// 传完整相对路径（含子目录），避免 basename 丢失 setFilepath 生成的日期目录导致 URL 错位
				$url = \utils\oss\OssService::getAdminFileName($info);
			}
		}catch (\Throwable $e){
			abort(config('my.error_log_code'),$e->getMessage());
		}

		// WebP 兄弟文件（2026-12-10）：本地存储时生成 `同名.webp`，前台 `<picture>` 用它；
		// OSS 模式的键由对象存储决定，这里不猜（见 ImageOptimizer 文件头边界说明）。
		if (!config('my.oss_status') && \base\UploadGuard::isImageExt((string) $file->extension())) {
			$abs = rtrim(str_replace('\\', '/', public_path()), '/') . '/' . ltrim((string) $url, '/');
			if (is_file($abs)) {
				\base\image\ImageOptimizer::webpFor($abs);
			}
		}
		
		$upload_hash_status = !is_null(config('my.upload_hash_status')) ? config('my.upload_hash_status') : true; 
		// 当前登录用户主键（同 upload()：应用登录会话 admin 占位 + login_pk 键，见 app_login_cfg）
		$loginCfg = app_login_cfg();
		$userId   = session('admin.' . $loginCfg['login_pk']);
		// 记录文件信息并关联上传者（当前应用登录用户），实现统一文件管理。
		// 同时按扩展名自动填充 file_type 分类码（1=图片 2=视频 3=文件）、file_size 等元数据，
		// Web 上传为原子操作，status 恒为 1（已完成）
		if($upload_hash_status){
			try {
				$reg = \base\FileRegistry::register([
			'filepath'=>$url,
			'hash'=>$file->hash('md5'),
			'user_id'=>$userId,
			'site_id'=>$siteId,   // 站点归属（2026-12-03）：与查重同键，跨站各记一行
			'file_name'=>$file->getOriginalName(),
			'file_source_path'=>$file->getOriginalName(),
			'file_size'=>$storeSize,
			'file_type'=>self::fileType($file->extension()),
			'status'=>1,
			// 来源应用（app_dir）：文件管理列表据此按业务过滤；历史记录该列为空 = 未归属（各应用均可见）
			'app_dir'=>app('http')->getName(),
			'create_time'=>time()
				]);
			} catch (\Throwable $e) {
				\base\FileRegistry::discard($url);   // 记账失败：刚落的文件没有账本事实（I2）
				throw $e;
			}
			if($reg['reused'] && $reg['filepath'] !== $url){
				\base\FileRegistry::discard($url);   // 并发抢输：不留孤儿对象
				$url = $reg['filepath'];
			}
		}
		
		return $url;
	}

	//根据文件扩展名映射类型分类码：1=图片 2=视频 3=文件
	private static function fileType($ext){
		$ext = strtolower($ext);
		if(in_array($ext,['jpg','jpeg','gif','png','bmp','webp'])) return 1; // 图片
		if(in_array($ext,['mp4','mkv','avi','mov','wmv','flv','webm','rmvb'])) return 2; // 视频
		return 3; // 文件
	}
	
	//普通图片上传
	public function uploadImages()
	{
		// 先取本地临时文件：**必须在 upload() 之前**（本地盘模式下 putFile 会移走它），
		// OSS 服务端上传模式下这是唯一能拿到源图字节的途径，后处理离不开。
		$uploaded = $this->request->file('file');
		$localTmp = $uploaded ? (string) $uploaded->getPathname() : '';

		$url = $this->upload('file');
		if(!$url){
			return json(['code'=>0,'msg'=>'上传失败']);
		}
		// —— 上传后处理（抠图 / 套模板合成）：挂在**写入口**，不在读图入口产生副作用 ——
		// 指令来源：请求参数 `imgop`（形如 `matting:default;template:demo_product`）优先，
		// 否则取 `config/image.php` 的 `upload`（全局开关，默认两项皆空 = 不处理）。
		// 失败**不阻断上传**（文件已落盘，丢掉它才是真损失），但必须**显式回执**：
		// 返回 origin 与跳过原因，绝不学 qipeima「静默返回原图还照扣费」。
		// `class_exists` 守卫：本文件是**可移植蓝图**，目标项目未必带了图像能力，
		// 缺了就退化为原行为（仅上传），不是致命错误。
		if (!class_exists(\base\image\UploadPipeline::class)) {
			return json(['code' => 1, 'data' => $url]);
		}
		$res = \base\image\UploadPipeline::apply($url, [
			'local_path' => is_file($localTmp) ? $localTmp : '',
		] + \base\image\UploadPipeline::resolveOp((string) $this->request->get(\base\image\UploadPipeline::OP_PARAM, '')));
		$out = [
			'code'   => 1,
			'data'   => $res['url'],
			'origin' => $res['origin'],
			'op'     => $res['op'],
		];
		if (!$res['derived'] && $res['reason'] !== '') {
			$out['msg'] = $res['reason'];
		}
		return json($out);
	}
	
	
	//xheditor编辑器上传
	public function editorUpload() {
		// 同 uploadUeditor：裸 echo JS 字面量需非 html Content-Type，防调试 Trace 注入破坏前端解析
		header('Content-Type: text/javascript; charset=utf-8');
		$url = $this->upload('filedata');
		if($url){
			echo '{err: "", msg: {url: "!'.$url.'", localname: "", id: "1"}}';
			// 立即结束：阻止 TP 收尾以默认 text/html 覆盖上文声明的 Content-Type（否则调试 Trace 注入）
			exit;
		}
	}
	
	
	//百度编辑器上传
	public function uploadUeditor(){
		// 2026-09-09 修复「后台配置项返回格式出错」console 提示根因：本方法裸 echo 输出，
		// 缺省 Content-Type 为 text/html，而 app_debug=true 时 TP Trace 中间件会向 text/html
		// 响应注入页面 Trace HTML（响应尾带 thinkphp_show_page_trace 脚本）→ UEditor 前端
		// loadServerConfig 用 eval("("+responseText+")") 解析即语法失败，落入
		// loadconfigFormatError（文案「后台配置项返回格式出错」）。显式声明 application/json
		// 后 Trace 不再注入，响应为纯 JSON（不影响上传通路，仅消音）。
		header('Content-Type: application/json; charset=utf-8');
		// ueditor 后端动作参数配置文件（admin/js/ueditor/php/config.json，2026-09-09 修正：
		// 原写 static/js/ueditor/php/config.json 为旧静态目录死路径，新版资源已迁 public/admin/js）
		$cfgFile = public_path() . 'admin/js/ueditor/php/config.json';
		$cfg = file_exists($cfgFile)
			? json_decode(preg_replace("/\/\*[\s\S]+?\*\//", "", file_get_contents($cfgFile)), true)
			: null;
		$ueditor_config = is_array($cfg) ? $cfg : [];
        $action = $_GET['action'] ?? '';
        switch ($action) {
            case 'config':
                $result = json_encode($ueditor_config);
                break;
            /* 上传图片 */
            case 'uploadimage':
                /* 上传涂鸦 */
            case 'uploadscrawl':
                /* 上传视频 */
            case 'uploadvideo':
                /* 上传文件 */
            case 'uploadfile':
				$url = $this->upload('upfile');
				$result = json_encode(array(
					'url' => $url,
					'title' => htmlspecialchars($_POST['pictitle'] ?? '', ENT_QUOTES),
					'original' => basename($url),
					'state' => 'SUCCESS'
				));
                break;
            /* 在线图片管理：从 cd_file 表分页查询已上传的文件（UEditor 在线管理 Tab）
             * 搜索/筛选参数（白名单收敛，防注入与任意参数透传）：
             * - keyword：按原始文件名/存储路径模糊搜索（file_name LIKE 或 filepath LIKE，可空）
             * - days：时间范围（近 N 天，days>0 生效；0 或缺省不限）
             */
            case 'listimage':
                $start = (int) ($_GET['start'] ?? 0);
                $size  = min((int) ($_GET['size'] ?? 20), 100);
                $keyword = trim((string) ($_GET['keyword'] ?? ''));
                $days = (int) ($_GET['days'] ?? 0);
                // 归属过滤（I4）：规则收口在 base\FileScope —— 先按应用隔离，非超管再按上传人隔离，
                // 且“认不出本人是谁”时 fail-closed 返回空集（不再退化成“应用内全可见”）。
                // 此前只查 status=1 → 任意登录账号都能借在线管理枚举全站上传文件（IT-20261122-01-C）。
                $fileAppName = (string) app('http')->getName();
                $fileSess    = $fileAppName !== '' ? session($fileAppName) : null;
                $query = \base\FileScope::query('', is_array($fileSess) ? $fileSess : [], false);
                // 站点隔离（2026-12-03）：在线管理的可见性**只按站点**，与媒体库/选图器同源：
                //   · 第一个参数传空串 = 不再按 `app_dir` 收窄 —— 站点素材是 **api 应用**上传的，
                //     后台（admin）若仍按本应用过滤，这个入口会恒为空（既有口径不一致，本次一并收口）；
                //   · 第三个参数 false = 不再叠加"上传人"（客户要能看到运营代传的本站素材）；
                //   · 超管不传 site_id = 全部。
                $query = \base\FileSite::apply($query, (int) $this->request->get('site_id', 0));
                // 关键词模糊搜索：匹配原始文件名或存储路径
                if ($keyword !== '') {
                    $query->where(function ($q) use ($keyword) {
                        $q->whereLike('file_name', '%' . $keyword . '%')
                            ->whereOr('filepath', 'like', '%' . $keyword . '%');
                    });
                }
                // 时间范围筛选：create_time 近 N 天（days>0 生效）
                if ($days > 0) {
                    $query->where('create_time', '>=', time() - $days * 86400);
                }
                $total = $query->count();
                $list  = $query->order('create_time', 'desc')
                    ->limit($start, $size)
                    ->select();
                $items = [];
                foreach ($list as $row) {
                    $items[] = [
                        'url'      => $row['filepath'],
                        'mtime'    => $row['create_time'] ?? 0,
                        'original' => $row['file_name'] ?? basename($row['filepath']),
                    ];
                }
                $result = json_encode([
                    'state' => 'SUCCESS',
                    'list'  => $items,
                    'start' => $start,
                    'total' => $total,
                ]);
                break;
            default:
                $result = json_encode(array(
                    'state' => '请求地址出错'
                ));
                break;
        }
        /* 输出结果 */
        if (isset($_GET["callback"])) {
            if (preg_match("/^[\w_]+$/", $_GET["callback"])) {
                echo htmlspecialchars($_GET["callback"]) . '(' . $result . ')';
            } else {
                echo json_encode(array(
                    'state' => 'callback参数不合法'
                ));
            }
        } else {
            echo $result;
        }
        // 立即结束：阻止 TP 收尾以默认 text/html 覆盖上文声明的 application/json
        // Content-Type（否则调试模式 Trace 中间件向 text/html 注入页面 Trace HTML，
        // UEditor 前端 eval 解析失败报「后台配置项返回格式出错」）
        exit;
	}
	
	/**
	 * Pexels 图片搜索代理（ueditor 图片对话框"搜索图片"Tab 数据源）
	 *
	 * 前端只请求本域接口，API Key **不落配置文件、不进浏览器**：由对接中心「对接凭据」加密（AES-256-GCM）
	 * 持有，经端点 `pexels_search` 的认证方式自动注入 `Authorization` 头转发 api.pexels.com/v1/search。
	 * 同 uploadUeditor 显式声明 JSON Content-Type 并 exit，防调试模式 Trace 注入破坏前端 eval。
	 *
	 * @param string $query       搜索关键词（UTF-8，必填）
	 * @param int    $page        页码，默认 1
	 * @param string $color       主色调：空=全部 / red / orange / yellow / green / blue / violet / pink / brown / black / white / gray
	 */
	public function searchPexels()
	{
		header('Content-Type: application/json; charset=utf-8');
		$query = trim((string) $this->request->get('query', '', 'trim'));
		if ($query === '') {
			echo json_encode(['state' => 'ERROR', 'msg' => '请输入搜索关键词']);
			exit;
		}
		$page  = max(1, (int) $this->request->get('page', 1));
		$color = (string) $this->request->get('color', '');
		// 颜色白名单：非法的回落为"全部"，避免透传任意参数
		if (!in_array($color, ['', 'red', 'orange', 'yellow', 'green', 'blue', 'violet', 'pink', 'brown', 'black', 'white', 'gray'], true)) {
			$color = '';
		}
		$perPage = 15;

		// 走**对接中心**端点 `pexels_search`（2026-10-10 P4「旁路收敛」）：
		// 基址/超时/TLS 校验在「外部连接」上，`Authorization: <API Key>` 由「认证方式」按凭据注入 ——
		// 控制器**不再持有 API Key、不再裸 curl**（凭据经 Vault::pack 加密落 cd_interop_credential）。
		try {
			$raw = \base\interop\Interop::api('pexels_search')->call(array_filter([
				'query'    => $query,
				'page'     => $page,
				'per_page' => $perPage,
				'color'    => $color,   // 空串被 array_filter 剔除 ⇒ 不传该参数 = 全部颜色
			], static fn($v) => $v !== ''));
		} catch (\base\interop\Exception\InteropException $e) {
			// 配置类（未配端点/凭据）与远端故障分开提示 —— 保留原「Pexels 未配置」语义
			Log::error('[Pexels] 搜索失败 kind=' . $e->kind() . '：' . $e->getMessage());
			echo json_encode(['state' => 'ERROR', 'msg' => $e->kind() === 'config' ? 'Pexels 未配置' : '搜索服务暂不可用，请稍后重试']);
			exit;
		} catch (\Throwable $e) {
			Log::error('[Pexels] 搜索失败：' . $e->getMessage());
			echo json_encode(['state' => 'ERROR', 'msg' => '搜索服务暂不可用，请稍后重试']);
			exit;
		}
		if (!is_array($raw) || !isset($raw['photos'])) {
			echo json_encode(['state' => 'ERROR', 'msg' => '搜索服务返回异常']);
			exit;
		}
		echo json_encode([
			'state'         => 'SUCCESS',
			'photos'        => self::formatPexelsPhotos($raw['photos']),
			'page'          => $page,
			'total_results' => (int) ($raw['total_results'] ?? 0),
		]);
		exit;
	}

	/**
	 * 裁剪 Pexels photos 原始结构为前端插入所需字段
	 * （独立静态方法便于单元测试；缺 src.large 的条目跳过）
	 *
	 * @param array $photos Pexels 响应的 photos 数组
	 * @return array [{src,width,height,url,alt}]
	 */
	private static function formatPexelsPhotos(array $photos): array
	{
		$out = [];
		foreach ($photos as $p) {
			if (!is_array($p) || empty($p['src']['large'])) continue;
			$out[] = [
				'src'    => (string) $p['src']['large'],
				'width'  => (int) ($p['width'] ?? 0),
				'height' => (int) ($p['height'] ?? 0),
				'url'    => (string) ($p['url'] ?? ''),
				'alt'    => (string) ($p['alt'] ?? ''),
			];
		}
		return $out;
	}
	
	//markdown编辑器上传
	public function markDownUpload() {
		// 失败统一转 editor.md image-dialog 期望协议 {success:0,message}：
		// upload() 白名单/大小校验抛 ValidateException、OSS/本地保存异常抛 HttpException，
		// 兜底默认异常处理会返回 {status,msg} 或错误页，image-dialog 读 json.success + json.message
		// 会 alert(undefined) 或 JSON.parse 崩溃（https://github.com/pandao/editor.md 同源契约）
		try {
			$url = $this->upload('editormd-image-file');
		} catch (\Exception $e) {
			return json(['url'=>'','success'=>0,'message'=>$e->getMessage()]);
		}
		if($url){
			return json(['url'=>$url,'success'=>1,'message'=>'图片上传成功!']);
		}
		return json(['url'=>'','success'=>0,'message'=>'上传失败']);
	}
	
    
}