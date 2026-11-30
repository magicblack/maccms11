<?php

declare(strict_types=1);

namespace app\common\service\analytics;

use app\common\buffer\CounterBuffer;
use think\facade\Log;
use Throwable;

/**
 * 埋点页面浏览写入端（阶段 16「AI 与数据分析」计划任务包 16A）。
 *
 * 与 `StatSessionLogger` 同一容错口径：`log()` 整体 `try/catch (Throwable)`，
 * 记录失败只记 warning，不影响 `POST /api/pv` 本身的成功返回。写入走异步
 * 缓冲，真正的 `INSERT` 由 `StatPvFlusher::upsertChunk()` 完成。
 */
final class StatPvLogger
{
    public function __construct(private readonly CounterBuffer $counterBuffer)
    {
    }

    /**
     * `$ext`：`visitor_id`/`user_id`/`type_id`/`referer_host`，调用方显式给了上一页时另带 `prev_path`。
     * 非空时作为第 5 段 `base64(json)` 追加；空时 member 与改动前逐字节相同。
     *
     * @param array<string, int|string> $ext
     */
    public function log(string $sessionId, string $route, string $contentRef, array $ext = []): void
    {
        try {
            $parts = [
                $sessionId,
                sprintf('%.6f', microtime(true)),
                base64_encode($route),
                base64_encode($contentRef),
            ];
            if ($ext !== []) {
                $parts[] = base64_encode(json_encode($ext, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            }
            $member = implode('|', $parts);

            $this->counterBuffer->incr('stat_pv', $member, 'count', 1);
        } catch (Throwable $e) {
            Log::record(sprintf(
                'stat_pv 记浏览失败（不影响上报本身）：session_id=%s: %s',
                $sessionId,
                $e->getMessage(),
            ), 'warning');
        }
    }
}
