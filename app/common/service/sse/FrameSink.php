<?php

declare(strict_types=1);

namespace app\common\service\sse;

/**
 * SSE 帧的实际输出通道（阶段 9 任务包 9A）。
 *
 * classic 模式下一条 SSE 长连接就是一次跑到很久以后才结束的 PHP 请求，真正
 * 的"实时"推送要求帧一产生就立刻用 `echo`+`flush()` 送到客户端，不能等
 * `SseHub::stream()` 整个方法返回后再由 ThinkPHP 的 `Response::send()` 一次性
 * 吐出去（那样客户端要等到连接结束/超时才会一次性收到全部事件，等于没有
 * 实时性）。生产绑定 `EchoFrameSink`。
 *
 * 但立刻 `echo` 出去的字节，`SseHub::stream()` 末尾构造的 `Response` 对象就
 * 不能再重复放一遍内容——`think\Response::send()` 最后仍会把 `getContent()`
 * 的返回值 `echo` 一次，两边都非空会导致客户端收到两份。`body()` 就是为此
 * 存在：`EchoFrameSink` 已经把字节实时发送出去，`body()` 恒返回空串，交给
 * `Response` 的内容留空；测试绑定的 `BufferFrameSink` 反过来只在内存里攒
 * 字符串、不做真实 I/O，`body()` 返回攒好的全部帧，供断言用。
 */
interface FrameSink
{
    /**
     * 连接建立、开始发送帧之前调用一次：写 HTTP 状态码与响应头。
     *
     * @param array<string, string> $headers
     */
    public function start(int $status, array $headers): void;

    public function write(string $frame): void;

    /**
     * 最终返回给 `think\Response` 的响应体，见类文档。
     */
    public function body(): string;
}
