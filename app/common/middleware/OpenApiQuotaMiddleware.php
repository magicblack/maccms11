<?php

declare(strict_types=1);

namespace app\common\middleware;

use app\common\service\ConfigService;
use app\common\service\openapi\OpenApiQuotaService;
use app\common\service\openapi\OpenAppService;
use app\Request;
use Closure;
use think\facade\Db;
use think\Response;

/**
 * 对外 API 配额 + 限流中间件（阶段 15「API 平台」计划任务包 15D「对外端点
 * 编排与文档」，v11 取舍 3）：把 15C 交付但当时尚未接入任何真实请求路径的
 * `OpenApiQuotaService::assertWithinLimits()` 真正挂到 `/openapi/v1/` 端点
 * 上——15C 只交付了 Service 本身与 `GET /admin/open-apps/{id}/usage` 只读
 * 端点，没有产生任何会写入配额计数的真实调用，15D 是第一批会打这份计数的
 * 端点。
 *
 * **必须排在 `OpenApiAuthMiddleware` 之后**（路由挂载顺序见
 * `app/openapi/route/route.php`）：配额/限流按 `app_id` 计数，如果排在
 * 鉴权之前，任何只知道他人 `X-App-Key`（不需要知道 `app_secret`、不需要
 * 算得出合法签名）的人都能对着这个端点疯狂请求，把该应用当天的配额/限流
 * 窗口刷穷——这是一种完全绕开签名校验的拒绝服务手段。排在鉴权之后，能
 * 走到本中间件的请求都已经证明了自己确实持有该应用的 `app_secret`。
 *
 * 本类不重新验证签名，也不缓存/记忆上一步鉴权的结果——按 `X-App-Key`
 * （已经被前一步中间件证明合法）重新查一次 `open_app.id`（唯一索引，
 * 代价可忽略），而不是让 `OpenApiAuthMiddleware` 往 `Request` 上多写一个
 * 属性再由本类读出来：15B 已交付且有完整测试覆盖的中间件契约文档明确
 * 写着"五个检查按固定顺序执行"，本包不改动那个类的任何一行，避免节外生枝
 * 影响其既有测试与文档描述。
 */
final class OpenApiQuotaMiddleware
{
    public function __construct(
        private readonly OpenApiQuotaService $quotaService,
        private readonly OpenAppService $openAppService,
        private readonly ConfigService $configService,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $appKey = $request->header('X-App-Key');
        $appKey = is_string($appKey) ? $appKey : '';

        $appId = Db::name('open_app')->where('app_key', $appKey)->value('id');
        if ($appId === null) {
            // 只有路由忘记把 OpenApiAuthMiddleware 挂在本中间件之前才会走到
            // 这里——正常请求流里，能到达本类说明上一步中间件已经证明
            // X-App-Key 对应一个真实存在的应用。这是编排错误，不是可能出现
            // 的正常请求状态，不用 ErrorCode（那是给客户端看的语义），用
            // RuntimeException 让问题在开发/测试阶段就暴露。
            throw new \RuntimeException('OpenApiQuotaMiddleware 必须挂载在 OpenApiAuthMiddleware 之后');
        }

        $effective = $this->openAppService->getEffective((int) $appId);
        $cfg       = $this->configService->get('open_app');

        $this->quotaService->assertWithinLimits(
            (int) $appId,
            $effective['daily_quota'],
            (int) $cfg['rate_limit_max'],
            (int) $cfg['rate_limit_window_seconds'],
        );

        return $next($request);
    }
}
