<?php

declare(strict_types=1);

namespace app\common\service\sse;

/**
 * `FrameSink` 的生产实现：调用一次 raw `header()` 立刻把响应头发给客户端，
 * 之后每帧都 `echo`+`flush()` 立刻发送，实现真正的实时推送（见接口文档）。
 *
 * `headers_sent()` 守卫：CLI/测试环境下 `header()` 本就是空操作，这里的
 * 守卫只是避免真实 HTTP 场景下（理论上不会发生，但防御一下）在已经有输出
 * 的情况下再次调用 `header()` 触发 PHP 警告。
 */
final class EchoFrameSink implements FrameSink
{
    private const OPEN_FRAME = ": hb\n\n";

    public function start(int $status, array $headers): void
    {
        if (headers_sent()) {
            return;
        }

        http_response_code($status);
        foreach ($headers as $name => $value) {
            header($name . ': ' . $value);
        }

        // 关闭隐式输出缓冲，保证下面的 write() 一 echo 就真的进了 TCP 缓冲区，
        // 而不是被 PHP/Web 服务器自身的输出缓冲攒住直到连接结束才发出去。
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        ignore_user_abort(false);
        // ：立即把状态行与响应头发出去。否则头要等第一帧（最长一个心跳间隔）才到，
        // 前台客户端在这段时间里判断不了「已连上」，只能继续轮询。
        // ：只调 flush() 不够——php-fpm 在还没有任何输出时不发 FastCGI 头（FrankenPHP 会发），
        // 所以先写一帧心跳注释（与 SseHub 的心跳帧相同，客户端按 SSE 规范忽略注释行）。
        echo self::OPEN_FRAME;
        flush();
    }

    public function write(string $frame): void
    {
        echo $frame;

        if (ob_get_level() > 0) {
            ob_flush();
        }
        flush();
    }

    public function body(): string
    {
        return '';
    }
}
