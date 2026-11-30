<?php

declare(strict_types=1);

namespace app\common\service\resourcehub;

use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkException;
use app\common\service\http\ResponseTooLargeException;
use app\common\service\http\SafeHttpClient;

/**
 * `ResourceHubCloudClientInterface` 的默认实现：经既有的出站安全防线
 * `SafeHttpClient` 拉取云端目录（阶段 18N-A 计划 §2.1）——即便
 * `api.maccms.ai` 是配置里的固定可信地址，服务端主动发起的出站请求仍然
 * 一律经 `SafeHttpClient`，不裸调 curl/file_get_contents（同
 * `CollectSourceClient` 的既有口径）。任何异常（网络层错误、响应体超限、
 * 被 SSRF 拦截）均视为"远端不可用"，交给
 * `ResourceHubCatalogService` 走备份缓存回退路径，不向上抛出。
 */
final class SafeHttpResourceHubCloudClient implements ResourceHubCloudClientInterface
{
    public function __construct(private readonly SafeHttpClient $httpClient = new SafeHttpClient())
    {
    }

    public function fetch(string $url): ?string
    {
        try {
            return $this->httpClient->get($url, SafeHttpClient::MAX_PAGE_BYTES)->body;
        } catch (BlockedUrlException|NetworkException|ResponseTooLargeException) {
            return null;
        }
    }
}
