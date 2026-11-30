<?php

declare(strict_types=1);

namespace app\common\service\sse;

/**
 * `FrameSink` 的测试实现：不做任何真实 I/O，只在内存里把帧拼起来，供
 * `dispatchRequest()` 之后用 `$response->getContent()` 断言（见接口文档
 * 顶部关于双发问题的说明）。测试通过 `onRouteLoaded` 回调把
 * `FrameSink::class` 绑定成本类的实例（同仓库既有的 `SafeHttpClient` 假
 * transport 绑定手法）。
 */
final class BufferFrameSink implements FrameSink
{
    private string $buffer = '';

    /** @var array<string, string> */
    private array $headers = [];

    private int $status = 200;

    public function start(int $status, array $headers): void
    {
        $this->status  = $status;
        $this->headers = $headers;
    }

    public function write(string $frame): void
    {
        $this->buffer .= $frame;
    }

    public function body(): string
    {
        return $this->buffer;
    }

    public function status(): int
    {
        return $this->status;
    }

    /**
     * @return array<string, string>
     */
    public function headers(): array
    {
        return $this->headers;
    }
}
