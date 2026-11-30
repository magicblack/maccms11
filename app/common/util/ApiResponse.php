<?php

declare(strict_types=1);

namespace app\common\util;

use app\common\enum\ErrorCode;
use think\Response;

/**
 * 统一返回信封（规范第十章、计划决策 2）。
 *
 * 成功 {"status":"ok","data":…,"trace_id":"…"}
 * 失败 {"status":"error","error":"<code>","message":"<本地化>","trace_id":"…"}
 */
final class ApiResponse
{
    /**
     * @param mixed $data
     */
    public static function ok(mixed $data, string $traceId, int $httpStatus = 200): Response
    {
        return json([
            'status'   => 'ok',
            'data'     => $data,
            'trace_id' => $traceId,
        ], $httpStatus)->header(['X-Trace-Id' => $traceId]);
    }

    /**
     * 204 No Content：按 HTTP 语义不带响应体，因此不套用成功信封（阶段 2D
     * 「前台接口与计数」2D1：点击/播放失败上报两个端点的既定口径）。
     * `X-Trace-Id` 仍然写进响应头，保持与其它响应一致，便于排查。
     */
    public static function noContent(string $traceId): Response
    {
        return Response::create('', 'html', 204)->header(['X-Trace-Id' => $traceId]);
    }

    /**
     * @param string|null $field 校验失败的字段；非 null 时信封多一个可选键 `field`
     */
    public static function error(ErrorCode $code, string $traceId, ?string $message = null, ?string $field = null): Response
    {
        $body = [
            'status'   => 'error',
            'error'    => $code->value,
            'message'  => $message ?? lang($code->messageKey()),
            'trace_id' => $traceId,
        ];
        if ($field !== null) {
            $body['field'] = $field;
        }

        return json($body, $code->httpStatus())->header(['X-Trace-Id' => $traceId]);
    }

    /**
     * @param array<int, mixed> $items
     */
    public static function paginated(array $items, int $page, int $perPage, int $total, string $traceId): Response
    {
        $totalPages = $perPage > 0 ? (int) ceil($total / $perPage) : 0;

        return self::ok([
            'items'      => $items,
            'pagination' => [
                'page'        => $page,
                'per_page'    => $perPage,
                'total'       => $total,
                'total_pages' => $totalPages,
            ],
        ], $traceId);
    }
}
