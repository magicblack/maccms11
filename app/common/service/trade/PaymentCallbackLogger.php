<?php

declare(strict_types=1);

namespace app\common\service\trade;

use app\common\buffer\CounterBuffer;
use think\facade\Log;
use Throwable;

/**
 * 支付回调流水写入端（阶段 15「API 平台」计划任务包 15E）。
 *
 * **绝不能让记流水失败影响回调本身**——支付回调失败会导致网关重试与对账
 * 问题，这条比"流水记录准确"优先级更高。因此 `log()` 内部把整个编码 +
 * `CounterBuffer::incr()` 调用包在 `try/catch (Throwable)` 里，任何异常
 * （含 `CounterBuffer` 自身在 sync 驱动/未预期场景下可能抛出的异常）只记
 * warning 日志，不重新抛出。调用方（`OrderService`）因此可以在
 * `finally`/两条分支里无条件调用本类，不需要自己再包一层。
 *
 * **写入走异步缓冲，不在回调请求内 `INSERT`**：本类只把一行编码好的
 * `member` 累加进 Valkey 的 `payment_callback_log` 计数哈希
 * （`CounterBuffer::incr()`），真正的 `INSERT` 由
 * `PaymentCallbackLogFlusher::upsertChunk()` 在 `buffer:flush`/
 * `buffer:flush-all` 时完成，与既有「可容错统计异步批量写」口径一致。
 *
 * **`raw_body` 不脱敏，只做防御性长度截断**：见迁移
 * `20260920000201_create_payment_callback_log_table.php` 顶部注释——
 * 六个驱动（阶段 19「支付驱动对齐 v10」计划任务包 19B 起）的
 * `verifyNotify()` 各自只解析订单号/金额/业务状态/签名这几类公开的
 * 交易标识字段（如 `out_trade_no`/`pay_id`/`mchOrderNo`、
 * `total_amount`/`total_fee`/`money`/`amount`、
 * `trade_status`/`return_code`+`result_code`/`state`、`sign`），从不
 * 包含私钥/API 密钥；重放功能（`OrderService::replayNotify()`）要求逐字节复原
 * 原始报文重新验签，脱敏或有损截断都会让"配置修正后重放补账"这个核心
 * 场景失效。`MAX_BODY_LENGTH` 只是防公开无鉴权的
 * `/api/trade/pay/notify/{driver}` 端点被灌入超大 body 的资源保护
 * （真实网关报文通常几百字节，远小于这个上限，不影响任何真实回调或
 * 重放场景）。
 */
final class PaymentCallbackLogger
{
    public const SOURCE_GATEWAY = 'gateway';
    public const SOURCE_REPLAY  = 'replay';

    /** 防御性长度上限，见类文档。真实网关报文远小于此值。 */
    private const MAX_BODY_LENGTH = 4000;

    public function __construct(private readonly CounterBuffer $counterBuffer)
    {
    }

    /**
     * @param string $source {@see self::SOURCE_GATEWAY} 或 {@see self::SOURCE_REPLAY}
     */
    public function log(
        string $source,
        string $driver,
        string $orderCode,
        string $rawBody,
        string $verifyResult,
        string $processResult,
        bool $idempotentHit,
        string $clientIp,
    ): void {
        try {
            $truncated = mb_substr($rawBody, 0, self::MAX_BODY_LENGTH);

            $member = implode('|', [
                $source,
                $driver,
                $orderCode,
                $verifyResult,
                $processResult,
                $idempotentHit ? '1' : '0',
                $clientIp,
                sprintf('%.6f', microtime(true)),
                base64_encode($truncated),
            ]);

            $this->counterBuffer->incr('payment_callback_log', $member, 'count', 1);
        } catch (Throwable $e) {
            // 记流水失败绝不能让回调本身失败——只记 warning，吞掉异常。
            Log::record(sprintf(
                'payment_callback_log 记流水失败（不影响回调本身）：driver=%s order_code=%s: %s',
                $driver,
                $orderCode,
                $e->getMessage(),
            ), 'warning');
        }
    }
}
