<?php
/**
 * 骨架自带的上传/验证码控制器
 * ============================================================================
 * api 的媒体统一走「按站点隔离」的 `/Upload/image|file?site={code}`，
 * 键/路径为 `site/{code}/{Ym}/…` 并登记 `cd_file`：OSS 可用时上云（绝对 URL），
 * 否则落 `public/uploads/site/{code}/…`（相对 URL）。骨架原来的通用上传
 * （落 `uploads/{Ym}/`）已停用，避免"文件能传但站点素材库里找不到"。
 *
 * `captcha()` 仍保留：api 应用自带登录页需要它，且必须匿名。
 *
 * @author guangtui
 */

namespace app\api\controller;

class Base extends Common
{
    /**
     * 验证码必须匿名（登录页用）；上传已迁到 /Upload/*，同样要求 JWT。
     */
    protected $middleware = ['JwtAuth' => ['except' => ['captcha']]];

    /**
     * 停用骨架通用上传，引导到站点隔离上传
     *
     * @return \think\response\Json
     */
    public function upload()
    {
        return json([
            'status' => config('my.errorCode'),
            'msg'    => '请使用 POST /api/upload/image?site={code} 或 /api/upload/file?site={code} 上传',
        ]);
    }

    /**
     * 图片验证码
     *
     * @return mixed
     */
    public function captcha()
    {
        ob_clean();

        return captcha();
    }
}
