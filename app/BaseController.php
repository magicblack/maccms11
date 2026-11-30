<?php

declare(strict_types=1);

namespace app;

use think\App;
use think\exception\ValidateException;
use think\Validate;

/**
 * 控制器基础类
 *
 * 规范新铁律 4：Controller 只做「入参校验 → 调 Service → 出参」。
 * 超过入参校验与调用编排即视为违规，业务逻辑一律放 app\common\service。
 */
abstract class BaseController
{
    /**
     * Request 实例。类型用本 app 命名空间下的 Request（即 \app\Request），
     * 不是 think\Request——app/provider.php 把容器里的 think\Request 绑定
     * 覆写成了 \app\Request（框架脚手架既有约定），运行时永远是这个子类，
     * 各控制器才能直接用 $this->request->traceId 等新增属性。
     */
    protected Request $request;

    /**
     * 应用实例
     */
    protected App $app;

    /**
     * 是否批量验证
     */
    protected bool $batchValidate = false;

    /**
     * 控制器中间件
     *
     * @var array<int|string, mixed>
     */
    protected array $middleware = [];

    public function __construct(App $app)
    {
        $this->app = $app;

        // $this->app->request 的静态类型是 think\Request（think\App 的 @property
        // 注解），但 app/provider.php 已把容器绑定覆写成 \app\Request，运行时
        // 类型必然是子类，这里显式标注给 PHPStan。
        /** @var Request $request */
        $request       = $this->app->request;
        $this->request = $request;

        // 控制器初始化
        $this->initialize();
    }

    protected function initialize(): void
    {
    }

    /**
     * 验证数据
     *
     * @param  array<string, mixed>        $data     数据
     * @param  string|array<string, mixed> $validate 验证器名或者验证规则数组
     * @param  array<string, string>       $message  提示信息
     * @param  bool                        $batch    是否批量验证
     * @return array<string, mixed>|string|bool
     *
     * @throws ValidateException
     */
    protected function validate(array $data, string|array $validate, array $message = [], bool $batch = false): array|string|bool
    {
        $scene = null;

        if (is_array($validate)) {
            $v = new Validate();
            $v->rule($validate);
        } else {
            if (str_contains($validate, '.')) {
                // 支持场景
                [$validate, $scene] = explode('.', $validate);
            }

            /** @var class-string<Validate> $class */
            $class = str_contains($validate, '\\') ? $validate : $this->app->parseClass('validate', $validate);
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
}
