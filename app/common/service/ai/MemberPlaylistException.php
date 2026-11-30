<?php

declare(strict_types=1);

namespace app\common\service\ai;

/**
 * AI 片单生成的确定性失败：召回为空（`no_match`）、模型没给出可用的片单（`generation_failed`）等，重试不会变好，
 * 任务直接落 `failed` 并退还会员额度。可重试的网络类失败不走本异常（驱动抛 `NetworkException`）。
 */
final class MemberPlaylistException extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
