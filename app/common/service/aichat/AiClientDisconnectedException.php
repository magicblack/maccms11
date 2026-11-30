<?php

declare(strict_types=1);

namespace app\common\service\aichat;

use RuntimeException;

/** 写出 SSE 帧后发现客户端已断开：`AiResponsesService` 据此停止后续模型调用并退还会员额度。 */
final class AiClientDisconnectedException extends RuntimeException
{
}
