<?php

declare(strict_types=1);

namespace app\common\service\ai;

/**
 * AI 生成 Logo/头像失败：服务商返回错误、响应形状不对、图片下载被拒、
 * 图片超限等**确定性**失败（重试不会变好，任务直接落 `failed`）。`$reason` 是机器可读的
 * 原因，原样写进 `ai_task.error`（形如 `theme_image_failed: <reason>`），不含密钥与完整 URL。
 * 可重试的网络类失败（超时/连接失败/5xx）不走本异常，由客户端抛 `NetworkException`。
 */
final class ThemeAiImageException extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
