<?php
declare (strict_types = 1);

namespace app;

use think\App;
use think\Request;
use think\View;
use think\exception\HttpException;
use think\exception\HttpResponseException;
use think\exception\ValidateException;
use think\Response;
use think\Validate;

/**
 * 控制器基础类
 */
abstract class BaseController
{
	
	const VERSION = '4.201015';
	
    /**
     * Request实例
     */
    protected Request $request;
	
    /**
     * 应用实例
     */
    protected App $app;
	

    /**
     * 是否批量验证
     * @var bool
     */
    protected $batchValidate = false;

    /**
     * 视图实例
     * @var \think\View
     */
    protected View $view;

    /**
     * 控制器中间件
     * @var array
     */
    protected $middleware = [];

    /**
     * 构造方法
     * @access public
     * @param  App  $app  应用对象
     */
     public function __construct(App $app,View $view)
    {
        $this->app     = $app;
        $this->request = $this->app->request;
		$this->view = $view;

        // 控制器初始化
        $this->initialize();
    }

    // 初始化
    protected function initialize(): void
    {
		
	}

    /**
     * 验证数据
     * @access protected
     * @param  array        $data     数据
     * @param  string|array $validate 验证器名或者验证规则数组
     * @param  array        $message  提示信息
     * @param  bool         $batch    是否批量验证
     * @return bool 校验通过返回 true，失败抛出 ValidateException
     * @throws ValidateException
     */
    protected function validate(array $data, string|array $validate, array $message = [], bool $batch = false): bool
    {
        // 场景名，仅在类验证器 + 点号语法时赋值
        $scene = '';

        if (is_array($validate)) {
            $v = new Validate();
            $v->rule($validate);
        } else {
            if (strpos($validate, '.')) {
                // 支持场景
                list($validate, $scene) = explode('.', $validate);
            }
            $class = false !== strpos($validate, '\\') ? $validate : $this->app->parseClass('validate', $validate);
            $v     = new $class();
            if (!empty($scene)) {
                $v->scene($scene);
            }
        }

        $v->message($message);

        // 是否批量验证
        if ($batch || $this->batchValidate) {
            $v->batch(true);
        }

        return $v->failException(true)->check($data);
    }
	
    /**
     * 操作成功跳转的快捷方法
     * @access protected
     * @param  mixed     $msg 提示信息
     * @param  string    $url 跳转的URL地址
     * @param  mixed     $data 返回的数据
     * @param  integer   $wait 跳转等待时间
     * @param  array     $header 发送的Header信息
     * @return never 该方法必然抛出 HttpResponseException 终止执行
     */
    protected function success(mixed $msg = '', ?string $url = null, mixed $data = '', int $wait = 3, array $header = []): never
    {
        if (is_null($url) && isset($_SERVER["HTTP_REFERER"])) {
            $url = $_SERVER["HTTP_REFERER"];
        } elseif ($url) {
            $url = (strpos($url, '://') || 0 === strpos($url, '/')) ? $url : app('route')->buildUrl($url);
        }

        $result = [
            'code' => 1,
            'msg'  => $msg,
            'data' => $data,
            'url'  => $url,
            'wait' => $wait,
        ];

        $type = $this->getResponseType();
        if ($type == 'html'){
            $response = view(config('app.dispatch_success_tmpl'), $result); 
        } else if ($type == 'json') {
            $response = json($result, 200, $header);
        }
		
		throw new HttpResponseException($response);
    }

    /**
     * 操作错误跳转的快捷方法
     * @access protected
     * @param  mixed     $msg 提示信息
     * @param  string    $url 跳转的URL地址
     * @param  mixed     $data 返回的数据
     * @param  integer   $wait 跳转等待时间
     * @param  array     $header 发送的Header信息
     * @return never 该方法必然抛出 HttpResponseException 终止执行
     */
    protected function error(mixed $msg = '', ?string $url = null, mixed $data = '', int $wait = 3, array $header = []): never
    {
        if (is_null($url)) {
            $url = $this->request->isAjax() ? '' : 'javascript:history.back(-1);';
        } elseif ($url) {
            $url = (strpos($url, '://') || 0 === strpos($url, '/')) ? $url : $this->app->route->buildUrl($url);
        }

        $result = [
            'code' => 0,
            'msg'  => $msg,
            'data' => $data,
            'url'  => $url,
            'wait' => $wait,
        ];

        $type = $this->getResponseType();
        if ($type == 'html'){
            $response = view(config('app.dispatch_success_tmpl'), $result); 
        } else if ($type == 'json') {
            $response = json($result, 200, $header);
        }
		
        throw new HttpResponseException($response);
    }
	
	
    /**
     * 获取当前的response 输出类型
     * @access protected
     * @return string json|html
     */
    protected function getResponseType(): string
    {
        return $this->request->isJson() || $this->request->isAjax() ? 'json' : 'html';
    }
	

    /**
     * 详情页日期归一：把 `YYYY-MM-DD 00:00:00` 截成 `YYYY-MM-DD`（2026-11-21 提升到公共基类）
     *
     * ## 为什么在这里
     *
     * `template/gen/admin/controller/methods/view.php`（详情页模板）在 assign 前调用
     * `self::normalizeShowDates($info)` —— 该调用是 2026-11-18 为「殡葬」详情页
     * "标签里全是 `2026-01-01 00:00:00` 这种带零点时分的长串、换行错位"加的。
     *
     * 但当时实现只加进了 `app/funeral/controller/Admin.php`，**模板是全局的** ⇒ 之后任何应用
     * 重生成详情页都会调用到不存在的方法。2026-11-21 实测：`sys/Field/view` 直接
     * `Call to undefined method app\sys\controller\Field::normalizeShowDates()`（500），
     * 同批受影响 6 个应用（sys/admin/bookstore/breedfarm/petfuneral/autorepair，91 个控制器）。
     *
     * 所有应用的 `Admin` 都继承本类，故把实现放在这里**一次**，全库详情页共用；
     * 各应用 Admin 里若还留着同名副本，行为与本实现一致（`funeral` 即如此），不影响。
     *
     * ⚠ 入参可能是 **Model 对象**（`Service::info()` 返回），不能直接 `$info[$k] = ...`
     *   （模型不支持数组式写入，会抛 Error → 详情页整页 500）。先转数组再处理，
     *   返回数组给视图（TP 模板的 `$info.x` 对数组同样适用）。
     * ⚠ 必须用 `toArray()` 而不是 `(array)` 强转：TP 的 Model 有 `protected $data`，
     *   强转出来是 `['data' => [...]]` 这种内部结构，视图按字段名取值全部落空。
     *
     * 口径：**只截 `YYYY-MM-DD 00:00:00` 形态**（真带时分/秒的值原样保留）。
     *
     * @param array|object $info 详情数据行（数组或模型）
     * @return array
     */
    protected static function normalizeShowDates($info): array
    {
        if (is_array($info)) {
            $arr = $info;
        } elseif (is_object($info) && method_exists($info, 'toArray')) {
            $arr = (array) $info->toArray();
        } else {
            $arr = (array) $info;
        }
        foreach ($arr as $k => $v) {
            if (is_string($v) && preg_match('/^(\d{4}-\d{2}-\d{2}) 00:00:00$/', $v, $m) === 1) {
                $arr[$k] = $m[1];
            }
        }
        return $arr;
    }

}
