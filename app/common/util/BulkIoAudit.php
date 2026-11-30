<?php

declare(strict_types=1);

namespace app\common\util;

use app\common\service\audit\AdminAuditRecorder;
use app\Request;
use think\facade\Log;
use think\Response;
use Throwable;

/**
 * 批量导出（GET，不在 `AdminAuditLogger` 只记写请求的覆盖范围内）的显式审计：复用 `AdminAuditRecorder::recordFromRequest()`，
 * 记 `<Controller>/<action>`、管理员、成功与否、截断 IP，请求体为空、**不含任何导出数据**。写入失败只记日志，绝不影响导出本身
 * （同 `AdminAuditLogger` 的口径）。
 */
final class BulkIoAudit
{
    private function __construct()
    {
    }

    public static function record(Request $request, Response $response): void
    {
        try {
            $recorder = app(AdminAuditRecorder::class);
            // ：总开关关时不记；开了「记录 GET」时中间件已经记过这次导出。
            if ($recorder->shouldRecordExport()) {
                $recorder->recordFromRequest($request, $response);
            }
        } catch (Throwable $e) {
            Log::warning('批量导出审计写入失败：' . $e::class . '：' . $e->getMessage());
        }
    }
}
