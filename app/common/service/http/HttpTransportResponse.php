<?php

declare(strict_types=1);

namespace app\common\service\http;

/**
 * 底层传输一次请求的原始结果，供 SafeHttpClient 做重定向跟随、状态码分类、
 * 大小裁定等上层判断。
 */
final class HttpTransportResponse
{
    /**
     * @param array<string,string> $headers 响应头，键统一转小写
     * @param bool                 $truncated 响应体是否因超过调用方声明的
     *        maxBytes 被中途截断——传输实现必须在达到上限的瞬间中止接收，
     *        不能先整个下载完再回填这个标记
     */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
        public readonly bool $truncated,
    ) {
    }
}
