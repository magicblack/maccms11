<?php

declare(strict_types=1);

namespace app\common\util;

use app\Request;
use Closure;
use think\Log;
use think\Response;

/**
 * 全局 trace_id 中间件（规范第十章、计划决策 2）。
 *
 * 请求头 X-Trace-Id 若已是合法的 32 位十六进制串则沿用，否则生成新的；
 * 写回响应头 X-Trace-Id，并写入一条带 trace_id 的日志。
 *
 * 必须注册为最早执行的中间件（config/middleware.php 的 priority 排在
 * think\app\MultiApp 之前，见该文件注释），使 request->traceId 在路由分发之前
 * 就已赋值，且无论异常发生在多应用解析阶段还是更深的中间件里，
 * app\ExceptionHandle::render() 与这里的收尾代码都能拿到同一个 trace_id。
 */
final class TraceId
{
    // \A...\z 而不是 ^...$：PCRE 的 $ 在没有 D 修饰符时会额外匹配「字符串末尾的
    // 换行符前」，'aaaa...a' . "\n" 这种带尾随换行的伪造值会被误判成合法
    // trace_id（审核 P2 决议第 6 条）。\A/\z 是字符串的绝对头尾，没有这个例外。
    private const PATTERN = '/\A[0-9a-f]{32}\z/';

    public function __construct(private readonly Log $log)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $traceId          = self::resolve($request);
        $request->traceId = $traceId;

        $response = $next($request);
        $response->header(['X-Trace-Id' => $traceId]);

        $this->log->record(
            sprintf(
                'trace_id=%s method=%s path=%s status=%d',
                $traceId,
                $request->method(),
                // path 是请求方可控内容（含解码后的 REQUEST_URI），直接拼进单行日志
                // 会有日志注入风险——比如路径里带 \n 可以伪造出额外的日志行。
                // json_encode() 把它变成一个转义过控制字符的带引号字符串，同时保留
                // 原始 REQUEST_URI（不是处理过的 pathinfo）方便排查（审核 P2 决议第 6 条）。
                // JSON_INVALID_UTF8_SUBSTITUTE：REQUEST_URI 可能含非法 UTF-8 字节
                // （畸形的 URL 编码解码后就可能出现），没有这个 flag 时 json_encode()
                // 遇到非法字节直接返回 false，这行日志就整个丢了；加上之后非法字节
                // 被替换成 U+FFFD，日志总能写出来（审核第二轮 P2 决议第 8 条）。
                json_encode(
                    (string) ($request->server('REQUEST_URI') ?? $request->pathinfo()),
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
                ),
                $response->getCode(),
            ),
            'info',
        );

        return $response;
    }

    public static function resolve(Request $request): string
    {
        $header = $request->header('X-Trace-Id');

        if (is_string($header) && preg_match(self::PATTERN, $header) === 1) {
            return $header;
        }

        return self::generate();
    }

    public static function generate(): string
    {
        return bin2hex(random_bytes(16));
    }
}
