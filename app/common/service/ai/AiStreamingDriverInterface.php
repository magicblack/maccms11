<?php

declare(strict_types=1);

namespace app\common\service\ai;

use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkException;

/**
 * 支持流式输出的 AI 驱动。单独成一个接口而不是往 `AiDriverInterface` 里加方法：既有调用方与
 * 测试里的假驱动只实现 `complete()`，不必为一个它们用不到的方法改动。生产实现仍是 `AiClient`，
 * 容器绑定见 `app\AppService::register()`。
 */
interface AiStreamingDriverInterface extends AiDriverInterface
{
    /**
     * 按到达顺序把 `AiStreamEvent` 交给 `$onEvent`，正常结束时最后一个事件是 `done`，返回汇总结果
     * （正文拼接、工具调用、用量、结束原因）。`$onEvent` 抛出的异常会中止传输并原样抛出。
     *
     * @param callable(AiStreamEvent): void $onEvent
     *
     * @throws AiCapabilityUnsupportedException 驱动不支持流式（出站之前）
     * @throws BlockedUrlException
     * @throws NetworkException                 还没收到任何事件就失败（含 4xx/5xx 状态码）
     * @throws AiStreamInterruptedException     收到部分事件后中断（`partial` 带已收到的用量）
     * @throws AiResponseInvalidException       上游在流里返回错误对象
     * @throws AiTestEnvironmentBlockedException
     */
    public function stream(AiCompletionRequest $request, callable $onEvent): AiCompletionResult;
}
