<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\service\sse\SseHub;
use app\common\service\UserAuthService;
use app\common\validate\SseStreamValidate;
use think\App;
use think\Response;

/**
 * SSE 实时推送端点（阶段 9 任务包 9A「SSE 基础设施」，
 * `docs/contracts/openapi.yaml` api-sse 标签，`docs/contracts/sse.md`）。
 * 不挂 `UserAuth` 中间件——公共房间频道允许游客订阅，登录态是可选的（用于
 * 个人频道鉴权），只做「校验形状 → 调用 Service → 出参」，全部业务逻辑
 * （频道鉴权、连接生命周期、续传、心跳）在 `SseHub`。
 */
final class Sse extends BaseController
{
    public function __construct(App $app, private readonly SseHub $hub, private readonly UserAuthService $userAuthService)
    {
        parent::__construct($app);
    }

    public function stream(): Response
    {
        $channelsParam = (string) $this->request->param('channels', '');
        $this->validate(['channels' => $channelsParam], SseStreamValidate::class);

        $channels = $this->parseChannels($channelsParam);
        $user     = $this->userAuthService->resolveRequestUser($this->request);

        $lastEventIdHeader = $this->request->header('Last-Event-ID');
        $lastEventId       = $lastEventIdHeader !== null && $lastEventIdHeader !== '' && ctype_digit($lastEventIdHeader)
            ? (int) $lastEventIdHeader
            : null;

        return $this->hub->stream($channels, $user?->id, $lastEventId, (string) $this->request->traceId);
    }

    /**
     * @return array<int, string>
     */
    private function parseChannels(string $param): array
    {
        $channels = array_map('trim', explode(',', $param));
        $channels = array_filter($channels, static fn (string $channel): bool => $channel !== '');

        return array_values(array_unique($channels));
    }
}
