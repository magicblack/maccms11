<?php

declare(strict_types=1);

namespace app\common\service\http;

/**
 * `HttpTransportInterface` 的可选扩展（阶段 19「支付驱动对齐」计划任务包
 * 19B）：带请求体的出站请求（微信支付 XML 统一下单、JeePay JSON 统一下单
 * 等）需要传一个字符串正文，而 `HttpTransportInterface::send()` 的签名
 * 已被全仓 20 余个假传输实现（SMS/OAuth/采集/图片本地化等既有测试）
 * 依赖——PHP 要求实现类的方法签名与接口完全兼容，即便新增参数带默认值，
 * 少一个参数的既有实现类也会在类加载时直接 Fatal error（已用
 * `docker run --rm php:8.3-cli` 实测确认，不是猜测）。直接给
 * `HttpTransportInterface::send()` 加参数会让那 20 余个与支付无关的文件
 * 全部编译失败，是与本任务包完全不相称的连带改动。
 *
 * 因此改用"标记接口"方案：只有真正需要发送带请求体请求的传输实现
 * （生产用 `CurlHttpTransport`、测试用的带 body 假传输）才额外实现本
 * 接口；`SafeHttpClient::post()` 在真正需要请求体时判定
 * `$this->transport instanceof self`，不支持则抛 `LogicException`
 * （属于开发期配置错误，不是运行期业务异常，故意不包成 `ApiException`）。
 * 其余不发 POST 的调用方（`get()` 及其全部既有消费者）完全不受影响。
 */
interface HttpBodyTransportInterface
{
    /**
     * @param array<string,string> $headers 请求头（不含 Host，同
     *                                       `HttpTransportInterface::send()`）
     *
     * @throws NetworkException 超时（kind=Timeout）或其它连接层失败
     *                          （kind=ConnectionFailed）
     */
    public function sendWithBody(
        string $method,
        string $url,
        string $host,
        string $ip,
        array $headers,
        string $body,
        float $connectTimeout,
        float $totalTimeout,
        int $maxBytes,
    ): HttpTransportResponse;
}
