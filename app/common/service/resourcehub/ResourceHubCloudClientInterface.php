<?php

declare(strict_types=1);

namespace app\common\service\resourcehub;

/**
 * 云端资源站目录 HTTP 拉取的可替换出口（阶段 18N-A 计划 §2.1，验收标准 2：
 * 「用例里不得真的请求外网，用可注入的 HTTP 客户端替身」）。
 *
 * 只有一个方法、只关心"拿到原始响应体还是拿不到"，不暴露 HTTP 状态码等
 * 细节——`ResourceHubCatalogService` 对"远端无响应"与"远端返回了错误
 * 状态码"一视同仁，均落回备份缓存（v10 `fetchCloudSites()` 同等语义）。
 */
interface ResourceHubCloudClientInterface
{
    /**
     * @return string|null 成功返回原始响应体；不可达/超时/非 2xx 均返回 null
     */
    public function fetch(string $url): ?string;
}
