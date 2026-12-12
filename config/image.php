<?php
/**
 * 图像能力配置（抠图引擎 / 合成限制 / 临时目录）
 *
 * 设计要点（对齐 `logdocs/works/2026-10/2026-10-05-qipeima图像能力提取与集成方案.md` §四/§七）：
 *   · **引擎可换、配置外置**：qipeima 把「URL + API Key + 超时 + 引擎选择」硬编码在方法体里，
 *     连"停服"都靠改代码（`ImageService.php:1834-1863`）。这里把引擎抽成注册表，换引擎=改一行配置。
 *   · **密钥永不进源码**：`api_code` 指向对接中心的外部接口（`cd_interop_api.code`，
 *     静态 APIKEY 放该接口所属连接的凭据 `cd_interop_credential`，由认证方式的 `inject` 注入头），
 *     动态令牌则由 `cd_interop_auth` / `cd_interop_state` 托管 —— 与对接中心内核同一套治理。
 *   · **两类服务商形态各一个驱动**（见下方 `driver` 说明）：
 *     `http` = JSON(base64) 进出（`Interop::api()->call()` 全链治理）；
 *     `multipart` = multipart 进 / 二进制出（走 `Interop::api()->raw()`，同一套接口治理，不碰 `call()`）。
 */
return [
    // ───────────── 缺省用哪个引擎 ─────────────
    //
    // CLI（`php gtsys image matting` 不带 `--engine`）、图片工作台、上传后处理、模板的 `matting` 图层
    // 都走这里。**填一个真能用的引擎名**（见 `php gtsys image engines`）。
    //
    // 为什么要单独一个键：原先各处把缺省写死成注册表键 `default`，而那条是 http 驱动的**占位条目**、
    // 端点为空 —— 结果"配好了 engines.tukeli 却怎么都抠不动"，报错还指向那个你根本没打算用的名字。
    'default_engine' => 'tukeli',

    // ───────────── 引擎注册表：键即 `cd_image_asset.params_hash` 里记的引擎名 ─────────────
    'engines' => [
        // JSON(base64) 形态的占位条目：**接口留空 = 不可用**，接好服务商后填 api_code 再改上面的缺省
        'default' => [
            'driver'        => 'http',
            // 对接中心接口 code（cd_interop_api.code）；留空 = 该引擎不可用，调用时 fail-closed 抛错
            'api_code'      => '',
            // 请求体里承载图片 base64 的键名（各家不同，如 image_base64 / image / img）
            'request_key'   => 'image_base64',
            // 额外固定请求参数（如 {"type":"product","crop":1}）；走内核的 $params（拼进 URL/表单）
            'request_extra' => [],
            // 响应取值方式：base64 = JSON 里取 base64 字符串；url = JSON 里取图片 URL（再由服务端拉回）
            'response_mode' => 'base64',
            // 响应里取值的点号路径（base64 模式取字符串；url 模式取 URL）
            'response_key'  => 'data.image',
            // 送引擎前的最长边（0=不缩放）；本地缩放而非交给 OSS —— qipeima 靠
            // `?x-oss-process=image/resize,w_2000/format,jpg` 前置处理，换存储即失效且丢透明通道
            'max_edge'      => 2000,
            // 送入引擎的字节上限（超出先缩放；缩放后仍超则拒绝，避免把内存打满）
            'max_bytes'     => 10485760,
        ],

        // 本地引擎示例（rembg 等支持 stdin/stdout 的 CLI）；默认不启用
        'local' => [
            'driver'   => 'local',
            // 命令模板：{in} / {out} 会被替换为临时文件绝对路径；两者都不写则走 stdin/stdout
            'command'  => '',
            'timeout'  => 60,
            'max_edge' => 2000,
            'max_bytes'=> 10485760,
        ],

        // ─── 真实抠图引擎：图克力 matting（qipeima 同款，multipart 进 / 二进制出） ───
        //
        // 来源：qipeima `extend/tui/ImageService.php:1832-1875`（`airemovebg`）。
        // 与本仓的差别（每一处都是刻意修正）：
        //   ① 源图**直接发字节**，不再把 OSS 外链交给服务商自己下载（它 `fopen($url.'?x-oss-process=…')`，
        //      要求源图公网可读、绑死阿里云 OSS、且依赖 `allow_url_fopen`）；
        //   ② 前置缩放走**本地** `Gd::fit()`（保透明通道），不用 `format,jpg`（有损 + 丢 alpha）；
        //   ③ 产物做**魔数校验** —— 这类服务在 HTTP 200 里塞 JSON 错误体是常态，
        //      qipeima 的 `if ($picstr === 0)` 恒不为真 → 错误体被当图片存库**并照扣费**；
        //   ④ 密钥在**对接中心凭据库**（`cd_interop_credential`，加密存储），不写进本文件。
        //
        // 想换档：qipeima 还有一档带 `crop`（其 `airemovebg` 的 `$type=1`），加 `extra_fields` 即可。
        'tukeli' => [
            'driver'        => 'multipart',
            // **对接中心接口标识**（阶段 1b，2026-10-08：由旧端点表迁到 `api_code`=cd_interop_api.code）。
            // 密钥不再散在配置行里，而由「外部连接 / 对接凭据」统一托管（加密存储）。
            // 阶段 1b（2026-10-08）：**已收到新内核** —— 走 `ApiClient::raw()`，
            // 认证注入 / 请求映射 / 签名 / 限速 / 并发闸门 / 重试 / 流水全在该层。
            // 配套两件事：① 该接口的 `body_type` = `raw`（内核 raw 分支不覆盖 Content-Type）；
            //             ② 认证 `tukeli_header_auth` 把凭据 `tukeli_apikey` 注入到 header `APIKEY`。
            'api_code'      => 'http_ep_csw6v6pg',
            // multipart 里承载图片的字段名（该服务商为 file）
            'file_field'    => 'file',
            'file_name'     => 'image.png',
            // 额外固定字段（该服务商的 crop=1 变体：{"crop":1}）
            'extra_fields'  => [],
            // 响应形态：binary = 响应体本身就是图片字节（该服务商）；另支持 base64 / url（响应为 JSON 时）
            'response_mode' => 'binary',
            'response_key'  => 'data.image',
            'max_edge'      => 2000,
            'max_bytes'     => 10485760,
        ],

        // 直通引擎（**联调/自检专用**：不做任何处理，原样返回输入）
        // 为什么留一个"假引擎"在配置里：抠图链路涉及 缓存/去重/状态机/落盘/CLI 五段，
        // 接真引擎前必须能**零成本、零外网**地把这五段跑通并回归（也用于 `image matting` 的冒烟）。
        // 它不做任何图像处理，**不要**在生产模板里选它。
        'passthru' => [
            'driver'   => 'local',
            'command'  => PHP_OS_FAMILY === 'Windows' ? 'cmd /c copy /y {in} {out}' : 'cp {in} {out}',
            'timeout'  => 20,
            'max_edge' => 2000,
            'max_bytes'=> 10485760,
        ],
    ],

    // ───────────── 全局限制（与引擎无关的兜底） ─────────────
    // 最大处理像素数（宽×高）：GD 是全图载入，不设上限会被超大图打爆内存
    'max_pixels'  => 40000000,   // 4000 万像素 ≈ 8000×5000
    // 临时目录（相对项目根）：**绝不使用 tempnam("/removebg")** —— qipeima 那种写法在目录
    // 不存在时静默回落到系统临时目录（实测见方案 §3.4 D5），运维无法预知、无法限额
    'tmp_dir'     => 'runtime/image-tmp',
    // 派生产物落盘目录（相对项目根，public 下便于直接访问）—— 这里放的是**付费抠图产物的本地快取**
    'out_dir'     => 'public/uploads/image',
    // 编辑**中间态**的落盘目录（web 相对路径，浏览器要能直接加载，故放在 public 下）
    //
    // 交互式编辑每点一步就产一张图，而其中只有最后一张有用 —— 所以中间态**不上 OSS**，
    // 由 `php gtsys image gc` 定时回收（默认保留 24 小时）。
    // 持久产物不在这里：抠图资产与「存入文件库」的结果都会上传 OSS 并登记 `cd_file`。
    'tmp_dir_web' => 'public/tmp/image',
    // 允许的字体扩展名（模板文字层用；防 qipeima 那种 `root_path().'/font/'.$font` 的路径穿越）
    'font_ext'    => ['ttf', 'otf', 'ttc'],
    // 字体主目录（相对项目根）：运维把自有字体放这里（含中文的 ttf/otf）
    'font_dir'    => 'public/static/fonts',
    // 字体兜底目录：主目录里找不到时来这里找。
    // 默认指向 composer 依赖自带的**中文字体**（think-captcha 的 zhttfs），
    // 好处是"开箱即有中文字体可用"，且不往仓库里塞字体二进制（8MB+）；
    // 生产环境请把字体放主目录并把这里留空。
    'font_fallback_dir' => 'vendor/topthink/think-captcha/assets/zhttfs',

    // 上传后处理（挂在上传写入口，不是读图入口）
    // 这是"配了就生效"的开关：填了 engine / code 之后，**每一次上传**都会走
    // `base\image\UploadPipeline`（先抠图 → 再合成），字段里存的是处理后的图。
    //
    // ⚠️ 三条须知：
    //   ① 默认**全空 = 不处理**，与改造前逐字节等价（零回归）；
    //   ② 它是**全局**开关（对所有上传生效，含头像/横幅等）。要按字段精细控制，
    //      需在字段控件的上传地址上带 `?imgop=matting:<引擎>;template:<code>`
    //      （生成器侧接线尚未落地，见存档 §遗留）；
    //   ③ 只在"文件经过服务端"的上传模式下有效（`my.oss_status=false` 或非客户端直传）；
    //      OSS 客户端直传时服务端收不到文件，会**显式回执**跳过原因，不会静默成功。
    'upload' => [
        'matting'  => '',   // 引擎名（见 php gtsys image engines）；空 = 上传后不抠图
        'template' => '',   // 模板 code（cd_image_template.code）；空 = 上传后不合成

        // I6（2026-11-25）：请求参数（字段控件的 `?imgop=matting:…`）是否允许触发**付费第三方**操作。
        // 默认 false —— 否则任何登录用户改一下上传 URL 就能让服务端替他调付费抠图（成本滥用面）。
        // 打开后，字段级 `matting` 配置才会从请求参数生效；全局 `upload.matting` 不受本开关影响。
        // 白底 / 裁剪 是本地 GD 计算，不收费，不受本开关限制。
        'allow_paid_from_request' => false,
    ],

    // ───────────── 图片查看/编辑台允许从哪些主机取图（防 SSRF） ─────────────
    //
    // 「通用图片查看/编辑台」（admin/Imageviewer）接受一个图片地址做编辑。
    // 若不做限制，登录用户就能拿它当**内网探测器**（传 `http://10.0.0.1/xxx` 让服务端去请求）。
    // 故只允许：① 本站 public 盘路径（`/uploads/...`，反解为本地文件，不经网络）；
    //          ② **本清单内主机**的 http(s) 地址；③ 当前 OSS 主机（自动并入，见控制器 `allowedHosts()`）。
    //
    // 换 OSS 只改 `config/my.php` 即可，**不必回来同步这里**（自动并入就是为了消灭这种"两处必须一致"）。
    // 若图片放在第三方 CDN，把它的主机名加进来。
    'src_allow_hosts' => [],
];
