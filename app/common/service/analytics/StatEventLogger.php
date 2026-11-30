<?php

declare(strict_types=1);

namespace app\common\service\analytics;

use app\common\buffer\CounterBuffer;
use think\facade\Log;
use Throwable;

/**
 * 埋点自定义事件写入端（阶段 16「AI 与数据分析」计划任务包 16A）。
 *
 * 与 `StatPvLogger` 同一容错口径：`log()` 整体 `try/catch (Throwable)`，
 * 记录失败只记 warning，不影响 `POST /api/events` 本身的成功返回。
 * `$propertiesJson` 由调用方（`AnalyticsIngestService`）负责先做白名单
 * 键过滤与字节数上限校验后 `json_encode()`，本类不重复校验，只负责编码
 * 进缓冲 member。写入走异步缓冲，真正的 `INSERT` 由
 * `StatEventFlusher::upsertChunk()` 完成。
 */
final class StatEventLogger
{
    public function __construct(private readonly CounterBuffer $counterBuffer)
    {
    }

    /**
     * `$ext`：`visitor_id`/`user_id`/`device_type`/`region_code`/`mid`/`rid`，离开页事件另带 `path`（停留回填用）。
     * 非空时作为第 5 段 `base64(json)` 追加；空时 member 与改动前逐字节相同。
     *
     * @param array<string, int|string> $ext
     */
    public function log(string $sessionId, string $eventName, string $propertiesJson, array $ext = []): void
    {
        try {
            $parts = [
                $sessionId,
                sprintf('%.6f', microtime(true)),
                base64_encode($eventName),
                base64_encode($propertiesJson),
            ];
            if ($ext !== []) {
                $parts[] = base64_encode(json_encode($ext, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            }
            $member = implode('|', $parts);

            $this->counterBuffer->incr('stat_event', $member, 'count', 1);
        } catch (Throwable $e) {
            Log::record(sprintf(
                'stat_event 记事件失败（不影响上报本身）：session_id=%s event_name=%s: %s',
                $sessionId,
                $eventName,
                $e->getMessage(),
            ), 'warning');
        }
    }
}
