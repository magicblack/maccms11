<?php

declare(strict_types=1);

namespace app\admin\middleware;

use app\common\model\Admin;
use app\common\service\audit\AdminAuditRecorder;
use app\Request;
use Closure;
use think\facade\Log;
use think\Response;
use Throwable;

/**
 * 后台写入类请求（POST/PUT/PATCH/DELETE）自动记录管理员审计（阶段 17
 * 「监控与安全」计划任务包 17A）。 起受 `security.admin_audit_*` 开关控制（照 v10 出厂关，
 * 开「记录 GET」时 GET 也记），判定见 `AdminAuditRecorder::shouldRecord()`。
 *
 * 注册在 `app/admin/middleware.php`（think-multi-app 'app' 分组），
 * 包住全部路由级中间件与控制器：先放行 `$next($request)` 拿到最终
 * `Response`（此时 `$request->authUser` 已由 `AdminAuth`/`LangResolver`
 * 写入，见 `app\common\util\LangResolver` 类文档——同一次请求内
 * `AdminAuthService::resolveRequestAdmin()` 只解析一次，`LangResolver`
 * 与 `AdminAuth` 共享同一份结果），再决定是否记审计；`$next()` 内部抛出
 * 的任何异常在更内层已经被 `think\Middleware::pipeline()`
 * 转成了失败信封 `Response`（见 `config/middleware.php` 类文档），本类
 * 拿到的永远是一个正常的 `Response` 对象，不需要自己 catch 业务异常。
 *
 * **写入必须不影响主流程**（验收标准 11）：`recordFromRequest()`
 * 整体包一层 `try/catch (Throwable)`，失败只记 warning 日志，`Response`
 * 原样返回给客户端。日志内容包含异常类名、controller/action、
 * `admin_id`、`trace_id`——只有 `$e->getMessage()` 不足以在生产环境定位
 * 是哪一次请求、哪个管理员触发的写入失败（独立审核 P1-3）。
 */
final class AdminAuditLogger
{
    public function __construct(private readonly AdminAuditRecorder $recorder)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // ：是否记录看 `security.admin_audit_*` 开关（读配置也可能失败，同样不影响主流程）。
        try {
            if ($this->recorder->shouldRecord($request)) {
                $this->recorder->recordFromRequest($request, $response);
            }
        } catch (Throwable $e) {
            $admin   = $request->authUser;
            $adminId = $admin instanceof Admin ? (string) $admin->id : 'unknown';

            Log::record(sprintf(
                '管理员审计写入失败（不影响本次请求）：exception=%s controller=%s action=%s admin_id=%s trace_id=%s message=%s',
                $e::class,
                $request->controller(),
                $request->action(),
                $adminId,
                (string) $request->traceId,
                $e->getMessage(),
            ), 'warning');
        }

        return $response;
    }
}
