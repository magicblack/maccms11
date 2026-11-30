<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

use app\common\buffer\FlusherInterface;
use think\facade\Db;

/**
 * 支付回调流水刷写（阶段 15「API 平台」计划任务包 15E）。
 *
 * 与 `SearchQueryLogFlusher`/`UserAccessLogFlusher` 同一模型：
 * `payment_callback_log` 是逐条追加的日志表，不是累加计数，借道既有
 * counter 哈希——把一次回调（或一次站长手工重放）的全部维度编码进
 * `member`，`field` 固定用 `count` 记这个维度组合在本次刷写窗口内出现了
 * 多少次，刷写时按次数展开成对应行数 `INSERT`。
 *
 * **已知偏差与本类的一处刻意不同**：`SearchQueryLogFlusher`/
 * `UserAccessLogFlusher` 的 `created_at` 写的是刷写发生的时刻（CounterBuffer
 * 的 hIncrBy 计数模型本身丢失了"哪一次 incr 具体发生在什么时候"）。支付
 * 对账对事件发生时刻的准确性要求更高，本类把事件发生时刻（微秒级
 * `microtime(true)`）编码进 `member` 本身，刷写时原样解码写回
 * `created_at`——不依赖刷写时刻，且天然让同一毫秒内的两次不同回调编码出
 * 不同的 member（不会被误合并成一行 `count=2`）。
 *
 * **member 编码**（9 段，`|` 分隔，`explode('|', $member, 9)` 限制段数）：
 * `"<source>|<driver>|<order_code>|<verify_result>|<process_result>|
 * <idempotent_hit:0|1>|<client_ip>|<event_time微秒时间戳>|
 * <base64(raw_body)>"`。前 8 段均为本类/`PaymentCallbackLogger` 自己生成的
 * 受控枚举值或数字，不可能出现 `|`；`raw_body` 是网关回调报文（自由文本，
 * 理论上可能包含任意字符），因此单独 base64 编码并固定放最后一段
 * （同 `UserAccessLogFlusher::$userNameEncoded` 的处理方式），explode 限制
 * 段数进一步兜底。
 *
 * `raw_body` 是否脱敏见 `PaymentCallbackLogger` 类文档与迁移
 * `20260920000201_create_payment_callback_log_table.php` 顶部注释——
 * 结论是不脱敏、只做长度截断，因为回调报文里从不出现私钥/密钥，且重放
 * 功能要求逐字节复原原始报文。
 */
final class PaymentCallbackLogFlusher implements FlusherInterface
{
    public function name(): string
    {
        return 'payment_callback_log';
    }

    public function upsertChunk(array $rows): void
    {
        $data = [];

        foreach ($rows as $member => $fields) {
            $count = (int) ($fields['count'] ?? 0);
            if ($count <= 0) {
                continue;
            }

            $parts = explode('|', (string) $member, 9);
            if (count($parts) !== 9) {
                // 不认识的 member 格式（理论不可达，只有 PaymentCallbackLogger
                // 自己会生成 member）：防御性丢弃，不落脏数据、不中断整个 chunk。
                continue;
            }

            [$source, $driver, $orderCode, $verifyResult, $processResult, $idempotentHitRaw, $clientIp, $eventTimeRaw, $bodyEncoded] = $parts;

            $decodedBody = base64_decode($bodyEncoded, true);
            $rawBody     = is_string($decodedBody) ? $decodedBody : '';

            $eventTime = (float) $eventTimeRaw;
            $createdAt = $eventTime > 0
                ? date('Y-m-d H:i:s', (int) floor($eventTime))
                : date('Y-m-d H:i:s');

            $row = [
                'source'         => mb_substr($source, 0, 10),
                'driver'         => mb_substr($driver, 0, 20),
                'order_code'     => mb_substr($orderCode, 0, 30),
                'raw_body'       => $rawBody,
                'verify_result'  => mb_substr($verifyResult, 0, 20),
                'process_result' => mb_substr($processResult, 0, 30),
                'idempotent_hit' => $idempotentHitRaw === '1' ? 1 : 0,
                'client_ip'      => mb_substr($clientIp, 0, 45),
                'created_at'     => $createdAt,
            ];

            for ($i = 0; $i < $count; $i++) {
                $data[] = $row;
            }
        }

        if ($data === []) {
            return;
        }

        Db::name('payment_callback_log')->insertAll($data);
    }
}
