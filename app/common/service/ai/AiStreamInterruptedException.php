<?php

declare(strict_types=1);

namespace app\common\service\ai;

use RuntimeException;
use Throwable;

/**
 * 流式响应在正常结束（`[DONE]` 或结束原因）之前中断：上游断开连接、空闲超时、整体超时等。
 * `partial` 是中断前已经收到的正文、工具调用与用量——调用方据此按已收到的用量记账（`AiStreamService`）。
 * 底层原因（如 `NetworkException` 超时）在 `getPrevious()`；没有底层异常时表示上游干净地关闭了连接却没给结束标记。
 */
final class AiStreamInterruptedException extends RuntimeException
{
    public function __construct(
        public readonly AiCompletionResult $partial,
        ?Throwable $previous = null,
    ) {
        parent::__construct('AI 流式响应中途中断', 0, $previous);
    }
}
