<?php

declare(strict_types=1);

namespace app\common\service\http;

/**
 * `HttpTransportInterface` 的可选扩展：把响应体逐块写进调用方给的流，而不是攒成字符串返回。
 *
 * 给体积远大于内存余量的下载用（AI 短视频成片上限 200MB，照 v10 `addons/mpt/service/Safety.php` 的 `MAX_DOWNLOAD_BYTES`）：
 * 整段读进内存会撑爆 CLI 的 `memory_limit`。与 {@see HttpBodyTransportInterface} 同样采用标记接口，既有 20 余个假传输实现不受影响；
 * `SafeHttpClient::download()` 在传输不支持时抛 `LogicException`（开发期配置错误）。
 */
interface HttpStreamTransportInterface
{
    /**
     * 响应体写入 `$sink`，返回值的 `body` 恒为空串；累计字节超过 `$maxBytes` 时立即中止并置 `truncated`。
     *
     * @param array<string,string> $headers 请求头（不含 Host，同 `HttpTransportInterface::send()`）
     * @param resource             $sink    可写流
     *
     * @throws NetworkException 超时（kind=Timeout）或其它连接层失败（kind=ConnectionFailed）
     */
    public function sendToStream(
        string $method,
        string $url,
        string $host,
        string $ip,
        array $headers,
        $sink,
        float $connectTimeout,
        float $totalTimeout,
        int $maxBytes,
    ): HttpTransportResponse;
}
