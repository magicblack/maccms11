<?php

declare(strict_types=1);

namespace app;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\NotFoundPageService;
use app\common\service\StatusPageService;
use app\common\util\ApiResponse;
use app\common\util\TraceId;
use think\db\exception\DataNotFoundException;
use think\db\exception\ModelNotFoundException;
use think\exception\Handle;
use think\exception\HttpException;
use think\exception\HttpResponseException;
use think\exception\RouteNotFoundException;
use think\exception\ValidateException;
use think\Response;
use Throwable;

/**
 * 应用异常处理类
 *
 * admin / api 两个应用的全部异常统一渲染成失败信封（规范第十章、计划决策 2）；
 * web 应用出前台状态页（主题 404 / `StatusPageService`，），调试模式下非路由未命中的异常仍走框架开发者页。
 * APP_DEBUG 无论真假，信封里都不包含异常消息、文件路径、堆栈——不止是
 * debug=false 时不泄露，这里直接不做区分，更安全也更简单。
 */
class ExceptionHandle extends Handle
{
    /**
     * 不需要记录信息（日志）的异常类列表
     *
     * @var array<int, class-string<Throwable>>
     */
    protected $ignoreReport = [
        ApiException::class,
        HttpException::class,
        HttpResponseException::class,
        ModelNotFoundException::class,
        DataNotFoundException::class,
        ValidateException::class,
    ];

    /**
     * 记录异常信息（包括日志或者其它方式记录）
     *
     * 重写而不是直接调用 parent::report()：框架默认实现记的日志行里没有
     * trace_id，排查问题时没法把这条异常日志跟同一次请求的 TraceId 收尾日志、
     * 响应头 X-Trace-Id 串起来（审核第二轮 P2 决议第 8 条）。逻辑照抄父类
     * think\exception\Handle::report()，只在最终拼出来的日志行前面加
     * `trace_id=<id> ` 前缀。
     *
     * @access public
     * @param  Throwable $exception
     * @return void
     */
    public function report(Throwable $exception): void
    {
        if ($this->isIgnoreReport($exception)) {
            return;
        }

        if ($this->app->isDebug()) {
            $log = sprintf(
                '[%s]%s[%s:%d]',
                $this->getCode($exception),
                $this->getMessage($exception),
                $exception->getFile(),
                $exception->getLine(),
            );
        } else {
            $log = sprintf('[%s]%s', $this->getCode($exception), $this->getMessage($exception));
        }

        if ($this->app->config->get('log.record_trace')) {
            $log .= PHP_EOL . $exception->getTraceAsString();
        }

        $log = sprintf('trace_id=%s %s', $this->currentTraceId(), $log);

        try {
            $this->app->log->record($log, 'error');
        } catch (\Exception) {
        }
    }

    private function currentTraceId(): string
    {
        $request = $this->app->request;

        return ($request instanceof Request ? $request->traceId : null) ?? TraceId::generate();
    }

    /**
     * Render an exception into an HTTP response.
     *
     * @access public
     * @param \think\Request   $request
     * @param Throwable $e
     * @return Response
     */
    public function render($request, Throwable $e): Response
    {
        // 开发者显式想要的响应（如控制器里 abort()/HttpResponseException 承载的自定义
        // Response）：原样返回，不套用失败信封，也不受下面 admin/api 的应用范围限制。
        if ($e instanceof HttpResponseException) {
            return $e->getResponse();
        }

        $appName = $this->app->http->getName();

        // ：前台详情类页面取不到内容时用主题的自定义 404 模板（v10 `app.page_404`）。
        // ：主题 404 不接手的，路由未命中一律、其余异常在非调试模式下出前台状态页（不再落到框架默认页，
        // 那里有框架名与版本号）；调试模式的开发者页不变。
        if ($appName === 'web') {
            $page = $this->app->make(NotFoundPageService::class)->render($request, $e);
            if ($page === null && ($e instanceof RouteNotFoundException || !$this->app->isDebug())) {
                $page = $this->app->make(StatusPageService::class)->forException($request, $e);
            }
            if ($page !== null) {
                return $page;
            }
        }

        // 阶段 15「API 平台」计划任务包 15D 新增 `openapi` 应用
        // （`/openapi/v1/*`）：与 admin/api 一样是纯 JSON API，异常必须
        // 渲染成同一套失败信封，否则 `OpenApiAuthMiddleware`/
        // `OpenApiQuotaMiddleware` 抛出的 `ApiException`（401/403/429）会
        // 落到框架默认的 HTML/调试页渲染，直接破坏
        // `docs/contracts/conventions.md` 规定的统一失败信封契约。
        if (!in_array($appName, ['admin', 'api', 'openapi'], true)) {
            return parent::render($request, $e);
        }

        $traceId = ($request instanceof Request ? $request->traceId : null) ?? TraceId::generate();

        $code  = $this->resolveCode($e);
        $field = $e instanceof ApiException ? $e->field() : null;
        if ($e instanceof ApiException && $e->overrideMessage() !== null) {
            $message = $e->overrideMessage();
        } elseif ($field !== null && $code === ErrorCode::ValidationFailed) {
            // ：知道是哪个字段时，通用的「参数校验失败」带上字段名，否则站长看不出整页里是哪一项不合格
            $message = lang('error.validation_failed_field', ['field' => $field]);
        } else {
            $message = lang($code->messageKey());
        }

        $response = ApiResponse::error($code, $traceId, $message, $field);

        if ($e instanceof ApiException && $e->headers() !== []) {
            $response->header($e->headers());
        }

        return $response;
    }

    private function resolveCode(Throwable $e): ErrorCode
    {
        if ($e instanceof ApiException) {
            return $e->code();
        }

        if ($e instanceof ValidateException) {
            return ErrorCode::ValidationFailed;
        }

        if ($e instanceof ModelNotFoundException || $e instanceof DataNotFoundException) {
            return ErrorCode::NotFound;
        }

        if ($e instanceof HttpException) {
            return $this->mapHttpStatus($e->getStatusCode());
        }

        return ErrorCode::InternalError;
    }

    private function mapHttpStatus(int $status): ErrorCode
    {
        return match ($status) {
            401     => ErrorCode::Unauthenticated,
            403     => ErrorCode::Forbidden,
            404     => ErrorCode::NotFound,
            405     => ErrorCode::MethodNotAllowed,
            429     => ErrorCode::TooManyRequests,
            default => ErrorCode::InternalError,
        };
    }
}
