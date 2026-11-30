<?php

declare(strict_types=1);

namespace app\common\service\analytics;

use app\common\buffer\CounterBuffer;
use think\facade\Log;
use Throwable;

/**
 * 埋点会话触达写入端（阶段 16「AI 与数据分析」计划任务包 16A）。
 *
 * **不能让记录会话失败影响埋点上报本身**（同
 * `app\common\service\trade\PaymentCallbackLogger` 的既定口径）：`touch()`
 * 内部把整个编码 + `CounterBuffer::incr()` 调用包在 `try/catch (Throwable)`
 * 里，任何异常只记 warning 日志，不重新抛出。
 *
 * **写入走异步缓冲，不在请求内 `INSERT`**：本类只把一行编码好的 `member`
 * 累加进 Valkey 的 `stat_session` 计数哈希（`CounterBuffer::incr()`），
 * 真正的 `INSERT ... ON DUPLICATE KEY UPDATE` 由
 * `StatSessionFlusher::upsertChunk()` 在 `buffer:flush`/`buffer:flush-all`
 * 时完成。
 */
final class StatSessionLogger
{
    public function __construct(private readonly CounterBuffer $counterBuffer)
    {
    }

    /**
     * `$regionCode` 是省份简码。**为空串时 member 仍是
     * 改动前的 5 段、逐字节不变**；非空才追加第 6 段——这样默认关闭时缓冲内容与改动前完全一致，
     * 滚动发布期间旧节点的 flusher 也不会读到它不认识的第 6 段。
     *
     * `$ext`：`visitor_id`/`user_id`/`device_type`/`os`/`browser`/`app_version`，浏览触达另带 `path`。
     * 非空时第 6 段地区恒写出（可为空串），第 7 段为 `base64(json($ext))`；旧节点的 flusher 按 6 段切分，第 6 段成了
     * 「地区|扩展」不是合法省份简码而落空串，不会写脏数据。
     *
     * @param array<string, int|string> $ext
     */
    public function touch(string $sessionId, ?string $source, string $deviceCategory, string $ipTruncated, string $regionCode = '', array $ext = []): void
    {
        try {
            $parts = [
                $sessionId,
                sprintf('%.6f', microtime(true)),
                base64_encode((string) $source),
                $deviceCategory,
                $ipTruncated,
            ];
            if ($regionCode !== '' || $ext !== []) {
                $parts[] = $regionCode;
            }
            if ($ext !== []) {
                $parts[] = base64_encode(json_encode($ext, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            }
            $member = implode('|', $parts);

            $this->counterBuffer->incr('stat_session', $member, 'count', 1);
        } catch (Throwable $e) {
            Log::record(sprintf(
                'stat_session 记会话失败（不影响上报本身）：session_id=%s: %s',
                $sessionId,
                $e->getMessage(),
            ), 'warning');
        }
    }
}
