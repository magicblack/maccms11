<?php

declare(strict_types=1);

namespace app\common\service\ai;

/**
 * `AiOutboundTransportInterface::send()` 的返回值（阶段 16「AI 与数据
 * 分析」计划任务包 16C），同
 * `app\common\service\seo\SeoPushHttpResponse` 的既定形状——只保留状态码
 * 与响应体，不含响应头（AI 服务商响应头目前没有需要读取的信息）。
 */
final class AiHttpResponse
{
    public function __construct(
        public readonly int $status,
        public readonly string $body,
    ) {
    }
}
