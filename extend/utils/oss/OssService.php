<?php
// +----------------------------------------------------------------------
// | 上传文件核心服务：统一封装本地与 OSS 的文件保存、文件名/键名生成、
// | 可访问 URL 前缀。本系统默认本地存储（my.oss_status=false），
// | OSS 分支仅在内置对象存储启用时走通，方法契约与 sys/api 控制器对齐。
// +----------------------------------------------------------------------
namespace utils\oss;

use OSS\OssClient;
use Qiniu\Auth;
use Qiniu\Storage\UploadManager;

/**
 * 文件上传服务（本地 / OSS 双分支）
 *
 * 契约来源：
 *  - app/sys/controller/Base.php        getOssToken()  调用 setKey()
 *  - app/sys/controller/Upload.php      up()           调用 setFilepath()/getAdminFileName()
 *  - app/api/controller/Base.php        up()           调用 setFilepath()/getApiFileName()/OssUpload()
 *  - app/sys/template 下 Upload 蓝图，与 sys Upload 部署版契约一致
 */
class OssService
{
	/**
	 * 本地保存子目录（相对 filesystem public 盘 root）
	 *
	 * 按 my.upload_subdir 的日期格式生成，默认 'Ym'（如 202609）。
	 * 配合 putFile() 形成 uploads/202609/uniqid.ext 的存储结构。
	 *
	 * @return string 子目录名
	 */
	public static function setFilepath()
	{
		$fmt = config('my.upload_subdir', 'Ym');
		return date($fmt);
	}

	/**
	 * 后台（sys）上传返回的可访问 URL：拼接盘 url 前缀与相对路径
	 *
	 * @param string $path 本地相对路径（含子目录，如 202609/abc.jpg）
	 * @return string 形如 /storage/202609/abc.jpg
	 */
	public static function getAdminFileName(string $path)
	{
		return self::urlPrefix() . '/' . ltrim($path, '/');
	}

	/**
	 * API 上传返回的可访问 URL：优先取 api_upload_domain，否则复用盘 url 前缀
	 *
	 * @param string $path 本地相对路径（含子目录）
	 * @return string
	 */
	public static function getApiFileName(string $path)
	{
		$domain = config('my.api_upload_domain');
		if ($domain) {
			return rtrim($domain, '/') . '/' . ltrim($path, '/');
		}
		return self::getAdminFileName($path);
	}

	/**
	 * 可访问 URL 前缀：取自 filesystem 的 public 盘 url 配置，默认 /storage。
	 * 保留前导斜杠，确保拼出的 URL 为根相对路径（如 /storage/...）。
	 *
	 * @return string
	 */
	private static function urlPrefix(): string
	{
		$prefix = (string) config('filesystem.disks.public.url', '/storage');
		return '/' . ltrim($prefix, '/');
	}

	/**
	 * 服务端直传 OSS（my.oss_status=true 时使用）
	 *
	 * 根据 oss_default_type 选择七牛云 / 阿里云，上传后返回可访问 URL。
	 *
	 * @param array $arr ['tmp_name'=>临时文件绝对路径, 'extension'=>扩展名]
	 * @return string 上传后的访问 URL
	 */
	public static function OssUpload(array $arr)
	{
		$tmpName = $arr['tmp_name'];
		$ext     = $arr['extension'] ?? 'jpg';
		$key     = self::setKey(date('Ymd'), ['extension' => $ext]);

		$type = config('my.oss_default_type', 'ali');
		if ($type === 'qiniuyun') {
			// 七牛云：生成上传凭证并直传
			$auth   = new Auth(config('my.qny_oss_accessKey'), config('my.qny_oss_secretKey'));
			$token  = $auth->uploadToken(config('my.qny_oss_bucket'));
			$upMgr  = new UploadManager();
			$upMgr->putFile($token, $key, $tmpName);
			$domain = rtrim(config('my.qny_oss_domain'), '/');
			return $domain . '/' . $key;
		}

		// 阿里云：初始化客户端并上传文件
		$endpoint  = config('my.ali_oss_endpoint');
		$bucket    = config('my.ali_oss_bucket');
		$accessId  = config('my.ali_oss_accessKeyId');
		$accessKey = config('my.ali_oss_accessKeySecret');
		// 阿里云客户端连接使用内部 endpoint（如 http://oss-cn-xxx.aliyuncs.com）
		$ossClient = new OssClient($accessId, $accessKey, $endpoint);
		$ossClient->uploadFile($bucket, $key, $tmpName);
		// 公开访问 URL：https://<bucket>.<endpoint>/<key>（bucket 需为公共读或配置外网 endpoint）
		$domain = rtrim(config('my.ali_oss_endpoint'), '/');
		// 若 endpoint 未含 bucket，拼上 <bucket>. 前缀生成标准 OSS 外网访问地址
		if (strpos($domain, $bucket . '.') === false) {
			$domain = 'https://' . $bucket . '.' . ltrim($domain, 'http://');
		}
		return $domain . '/' . $key;
	}

	/**
	 * 直接写入字符串内容到 OSS（2026-11-03，名片公开快照用）
	 *
	 * 与 `OssUpload()` 的分工：那个收"临时文件"，本方法收"已经拼好的内容"（JSON 快照），
	 * 免去"先写临时文件再删"的一次磁盘往返。键名由调用方决定（快照要求**带版本、不可变**，
	 * 不能用 `setKey()` 的时间戳随机名）。
	 *
	 * 仅支持阿里云（`oss_default_type=ali`）；七牛分支未接，配置成七牛时抛异常由调用方收口。
	 *
	 * @param string $key     对象键（如 card/01CARD.../v3.json，不带前导斜杠）
	 * @param string $content 文件内容（文本或二进制）
	 * @param string $contentType 内容类型（如 `image/png`；空=交给 OSS 推断）
	 * @return string 可访问 URL
	 */
	public static function putContent(string $key, string $content, string $contentType = ''): string
	{
		$key = ltrim(trim($key), '/');
		if ($key === '') {
			throw new \InvalidArgumentException('OSS 对象键不能为空');
		}
		$type = config('my.oss_default_type', 'ali');
		if ($type !== 'ali') {
			throw new \RuntimeException('putContent 目前只支持阿里云 OSS（当前：' . $type . '）');
		}

		$endpoint  = (string) config('my.ali_oss_endpoint');
		$bucket    = (string) config('my.ali_oss_bucket');
		$accessId  = (string) config('my.ali_oss_accessKeyId');
		$accessKey = (string) config('my.ali_oss_accessKeySecret');
		$ossClient = new OssClient($accessId, $accessKey, $endpoint);
		// 图片必须显式带 Content-Type：否则 putObject 落成 application/octet-stream，
		// 部分客户端（含 iOS 相册/小程序 image）会拒绝按图片渲染
		$options = $contentType !== '' ? [OssClient::OSS_CONTENT_TYPE => $contentType] : [];
		$ossClient->putObject($bucket, $key, $content, $options);

		// 与 OssUpload() 同口径拼公开访问地址（bucket 需为公共读）
		$domain = rtrim($endpoint, '/');
		if (strpos($domain, $bucket . '.') === false) {
			$domain = 'https://' . $bucket . '.' . ltrim($domain, 'http://');
		}
		return $domain . '/' . $key;
	}

	/**
	 * 按指定对象键上传本地文件（2026-12-02，站点媒体用）
	 *
	 * 与 `OssUpload()` 的区别：那个自己生成键（日期/随机数），适合后台通用上传；
	 * 站点素材需要**稳定的站点前缀**（`site/{code}/{Ym}/xxx.jpg`），才能按站点备份、
	 * 迁移、清理，所以键由调用方决定。
	 *
	 * @param string $key         对象键（不带前导斜杠，如 site/demo/202612/a.jpg）
	 * @param string $localPath   本地文件绝对路径
	 * @param string $contentType 内容类型（空=交给 OSS 按扩展名推断）
	 * @return string 可访问 URL
	 */
	public static function putFile(string $key, string $localPath, string $contentType = ''): string
	{
		$key = ltrim(trim($key), '/');
		if ($key === '') {
			throw new \InvalidArgumentException('OSS 对象键不能为空');
		}
		if (!is_file($localPath)) {
			throw new \InvalidArgumentException('待上传文件不存在：' . $localPath);
		}

		$type = config('my.oss_default_type', 'ali');
		if ($type === 'qiniuyun') {
			$auth  = new Auth(config('my.qny_oss_accessKey'), config('my.qny_oss_secretKey'));
			$token = $auth->uploadToken(config('my.qny_oss_bucket'));
			$upMgr = new UploadManager();
			$upMgr->putFile($token, $key, $localPath);

			return rtrim((string) config('my.qny_oss_domain'), '/') . '/' . $key;
		}

		$endpoint  = (string) config('my.ali_oss_endpoint');
		$bucket    = (string) config('my.ali_oss_bucket');
		$accessId  = (string) config('my.ali_oss_accessKeyId');
		$accessKey = (string) config('my.ali_oss_accessKeySecret');
		$ossClient = new OssClient($accessId, $accessKey, $endpoint);
		$options   = $contentType !== '' ? [OssClient::OSS_CONTENT_TYPE => $contentType] : [];
		$ossClient->uploadFile($bucket, $key, $localPath, $options);

		return self::publicUrl($key);
	}

	/**
	 * 对象键 → 公开访问 URL
	 *
	 * 与 `OssUpload()` / `putContent()` 的拼接口径保持一致（bucket 需为公共读）。
	 *
	 * @param string $key 对象键
	 * @return string
	 */
	public static function publicUrl(string $key): string
	{
		$domain = rtrim((string) config('my.ali_oss_endpoint'), '/');
		$bucket = (string) config('my.ali_oss_bucket');
		// endpoint 未含 bucket 时补 `<bucket>.` 前缀，生成标准外网访问地址
		if ($bucket !== '' && strpos($domain, $bucket . '.') === false) {
			$domain = 'https://' . $bucket . '.' . ltrim($domain, 'http://');
		}

		return $domain . '/' . ltrim($key, '/');
	}

	/**
	 * OSS 是否可用（开关 + 密钥齐全）
	 *
	 * `my.oss_status` 只是开关，密钥为空时上传必然失败；这里把两者一起判定，
	 * 让调用方能安全降级到本地，而不是把 500 抛给用户。
	 *
	 * @return bool
	 */
	public static function ready(): bool
	{
		if (!config('my.oss_status')) {
			return false;
		}
		if (config('my.oss_default_type', 'ali') === 'qiniuyun') {
			return (string) config('my.qny_oss_accessKey') !== ''
				&& (string) config('my.qny_oss_secretKey') !== ''
				&& (string) config('my.qny_oss_bucket') !== '';
		}

		return (string) config('my.ali_oss_accessKeyId') !== ''
			&& (string) config('my.ali_oss_accessKeySecret') !== ''
			&& (string) config('my.ali_oss_bucket') !== '';
	}

	/**
	 * 删除 OSS 对象（阿里云）
	 *
	 * 从可访问 URL 提取对象键（去掉 https://<bucket>.<endpoint>/ 前缀），
	 * 调用阿里云 deleteObject 删除，使 File 模块彻底删除时同步释放 OSS 存储，
	 * 避免库记录删光但对象永久残留。仅支持当前实际使用的阿里云（oss_default_type=ali）；
	 * 本地 URL（无 scheme）不做处理，由调用方另行 unlink 物理文件。
	 *
	 * @param string $url 可访问 URL（如 https://qipeima.oss-cn-shenzhen.aliyuncs.com/20260903/xxx.jpg）
	 * @return bool 是否成功删除（非阿里云 URL 视为无需处理，返回 true）
	 */
	public static function OssDelete(string $url): bool
	{
		// 仅处理阿里云对象存储 URL；本地路径（/storage 等）返回 true 交由调用方处理
		if (stripos($url, 'aliyuncs.com') === false) {
			return true;
		}
		$bucket   = config('my.ali_oss_bucket');
		$endpoint = config('my.ali_oss_endpoint');
		$accessId = config('my.ali_oss_accessKeyId');
		$accessKey = config('my.ali_oss_accessKeySecret');
		// 从 URL 取对象键：parse_url 的 path 即 /20260903/xxx.jpg，去前导斜杠为 key
		$parts = parse_url($url);
		$key   = ltrim((string) ($parts['path'] ?? ''), '/');
		if ($key === '') {
			return false;
		}
		$ossClient = new OssClient($accessId, $accessKey, $endpoint);
		$ossClient->deleteObject($bucket, $key);
		return true;
	}

	/**
	 * 生成 OSS 对象键（sys Base.getOssToken 凭证用）
	 *
	 * @param string $prefix 目录前缀（如 '01' 或日期）
	 * @param array  $arr    ['extension'=>扩展名]
	 * @return string OSS 对象键
	 */
	public static function setKey(string $prefix, array $arr)
	{
		$ext = ltrim((string) ($arr['extension'] ?? ''), '.');
		// 按日期+随机数生成唯一键名，避免同名覆盖
		return $prefix . '/' . date('YmdHis') . str_pad((string) mt_rand(0, 9999), 4, '0', STR_PAD_LEFT) . ($ext ? '.' . $ext : '');
	}
}
