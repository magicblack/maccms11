<?php

declare(strict_types=1);

namespace app\common\service\collect;

use RuntimeException;

/**
 * `RemoteImageFetcher` 下载到的响应体不是受支持的真实图片类型
 * （jpeg/png/gif/webp，按内容判定，不信任 Content-Type/URL 后缀）时抛出。
 */
final class InvalidImageException extends RuntimeException
{
    public function __construct(string $url)
    {
        parent::__construct(sprintf('响应内容不是受支持的图片类型：%s', $url));
    }
}
