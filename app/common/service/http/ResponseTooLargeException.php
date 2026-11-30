<?php

declare(strict_types=1);

namespace app\common\service\http;

use RuntimeException;

/**
 * SafeHttpClient 响应体超过调用方声明的上限（阶段 8「采集与数据交换」计划
 * 8A，v11 取舍 4：页面 5 MB、图片 10 MB）时抛出。传输层在达到上限的瞬间就
 * 中止接收，不会先把超限内容整个下载完。
 */
final class ResponseTooLargeException extends RuntimeException
{
    public function __construct(string $url, int $maxBytes)
    {
        parent::__construct((string) lang('http.too_large', ['max' => $maxBytes, 'url' => $url]));
    }
}
