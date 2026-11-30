<?php

declare(strict_types=1);

namespace app\common\service\ai;

use app\common\service\http\NetworkException;

/**
 * 流式 POST 的底层传输。与 `AiOutboundTransportInterface` 分开：那份接口一次返回完整响应体，
 * 既有测试里的假传输都实现它，不必改动。
 */
interface AiStreamTransportInterface
{
    /**
     * 响应体按到达顺序分块交给 `$onChunk`（状态码 ≥ 400 时不转交，响应体丢弃），返回 HTTP 状态码。
     *
     * @param array<string,string>   $headers
     * @param float                  $totalTimeout 整体墙钟上限（秒）
     * @param float                  $idleTimeout  两次收到数据之间的空闲上限（秒），含首字节之前
     * @param callable(string): void $onChunk      抛出的异常中止传输并原样抛出
     *
     * @throws NetworkException 整体超时、空闲超时（均为 kind=Timeout）或其它连接层失败
     * @throws AiTestEnvironmentBlockedException 生产实现的测试环境护栏
     */
    public function stream(
        string $url,
        string $host,
        string $ip,
        array $headers,
        string $body,
        float $connectTimeout,
        float $totalTimeout,
        float $idleTimeout,
        callable $onChunk,
    ): int;
}
