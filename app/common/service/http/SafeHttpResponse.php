<?php

declare(strict_types=1);

namespace app\common\service\http;

/**
 * SafeHttpClient 对调用方暴露的最终响应（重定向已跟随完毕）。
 */
final class SafeHttpResponse
{
    /**
     * @param array<string,string> $headers 响应头，键统一转小写
     * @param string                $finalUrl 跟随重定向后的最终 URL
     */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
        public readonly string $finalUrl,
    ) {
    }
}
